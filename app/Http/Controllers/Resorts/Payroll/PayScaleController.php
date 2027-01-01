<?php

namespace App\Http\Controllers\Resorts\Payroll;

use App\Helpers\Common;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * NPC (National Pay Commission) pay scales — client CR item 8. HR types the scales in from the
 * Dhivehi NPC documents with Dhivehi and English labels side by side so the client can spot-check.
 *
 * ponytail: display/compare only. Payroll still pays employees.basic_salary; nothing here changes a
 * salary or a payroll calculation. Add "payroll pays from the assigned step" and automatic step
 * increments when the client confirms the scales are right.
 */
class PayScaleController extends Controller
{
    public $resort;

    public function __construct()
    {
        // Same gate as the rest of Payroll configuration (HR/Finance, master admin).
        $this->middleware('payroll.access');
        $this->resort = Auth::guard('resort-admin')->user();
    }

    public function index()
    {
        $resortId = $this->resort->resort_id;
        $settings = Common::getCachedResortSettings($resortId);
        $rate = (float) ($settings->DollertoMVR ?? 0) ?: 15.42;   // USD → MVR, invariant #4

        $scales = DB::table('pay_scales')->where('resort_id', $resortId)->orderBy('name')->get();
        $steps = DB::table('pay_scale_steps')->where('resort_id', $resortId)->orderBy('grade')->orderBy('step')->get()->groupBy('pay_scale_id');
        $allowances = DB::table('pay_scale_allowances')->where('resort_id', $resortId)->orderBy('name')->get()->groupBy('pay_scale_id');
        $assigned = DB::table('employees')->leftJoin('resort_admins', 'resort_admins.id', '=', 'employees.Admin_Parent_id')
            ->where('employees.resort_id', $resortId)->whereNotNull('employees.pay_scale_step_id')
            ->get(['employees.id', 'employees.Emp_id', 'employees.basic_salary', 'employees.pay_scale_step_id',
                'resort_admins.first_name', 'resort_admins.last_name'])
            ->map(function ($e) use ($rate) {
                $e->basic_mvr = round((float) $e->basic_salary * $rate, 2);   // basic_salary is stored USD
                return $e;
            })->groupBy('pay_scale_step_id');
        $employees = DB::table('employees')->leftJoin('resort_admins', 'resort_admins.id', '=', 'employees.Admin_Parent_id')
            ->where('employees.resort_id', $resortId)->where('employees.status', 'Active')->orderBy('employees.Emp_id')
            ->get(['employees.id', 'employees.Emp_id', 'resort_admins.first_name', 'resort_admins.last_name']);

        $page_title = 'NPC Pay Scales';
        return view('resorts.payroll.pay-scales', compact('page_title', 'scales', 'steps', 'allowances', 'assigned', 'employees'));
    }

    public function saveScale(Request $request)
    {
        $data = $request->validate([
            'id' => 'nullable|integer',
            'name' => 'required|string|max:255',
            'name_dv' => 'nullable|string|max:255',
            'source_document' => 'nullable|string|max:255',
            'effective_from' => 'nullable|date',
            'is_active' => 'nullable|boolean',
        ]);
        $row = collect($data)->except('id')->all();
        $row['is_active'] = $request->boolean('is_active', true);
        if (!empty($data['id'])) {
            $this->scale($data['id']);
            DB::table('pay_scales')->where('id', $data['id'])->update($row + ['updated_at' => now()]);
        } else {
            DB::table('pay_scales')->insert($row + ['resort_id' => $this->resort->resort_id, 'created_at' => now(), 'updated_at' => now()]);
        }
        return back()->with('success', 'Pay scale saved.');
    }

    public function saveStep(Request $request)
    {
        $data = $request->validate([
            'pay_scale_id' => 'required|integer',
            'grade' => 'required|string|max:50',
            'step' => 'required|integer|min:0|max:65535',
            'grade_dv' => 'nullable|string|max:255',
            'amount_mvr' => 'required|numeric|min:0|max:9999999999',
        ]);
        $this->scale($data['pay_scale_id']);
        // Same grade + step again = correct the amount/label (unique pay_scale_id+grade+step).
        DB::table('pay_scale_steps')->updateOrInsert(
            ['pay_scale_id' => $data['pay_scale_id'], 'grade' => $data['grade'], 'step' => $data['step']],
            ['resort_id' => $this->resort->resort_id, 'grade_dv' => $data['grade_dv'] ?? null, 'amount_mvr' => $data['amount_mvr'],
                'created_at' => now(), 'updated_at' => now()]
        );
        return back()->with('success', 'Grade/step saved.');
    }

    public function saveAllowance(Request $request)
    {
        $data = $request->validate([
            'pay_scale_id' => 'required|integer',
            'name' => 'required|string|max:255',
            'name_dv' => 'nullable|string|max:255',
            'kind' => 'required|in:fixed,percent',
            'value' => 'required|numeric|min:0|max:9999999999',
        ]);
        $this->scale($data['pay_scale_id']);
        DB::table('pay_scale_allowances')->insert($data + ['resort_id' => $this->resort->resort_id, 'created_at' => now(), 'updated_at' => now()]);
        return back()->with('success', 'Allowance saved.');
    }

    public function deleteStep($id)
    {
        $step = DB::table('pay_scale_steps')->where('resort_id', $this->resort->resort_id)->where('id', $id)->first() ?? abort(404);
        DB::transaction(function () use ($step) {
            DB::table('employees')->where('resort_id', $this->resort->resort_id)->where('pay_scale_step_id', $step->id)->update(['pay_scale_step_id' => null]);
            DB::table('pay_scale_steps')->where('id', $step->id)->delete();
        });
        return back()->with('success', 'Grade/step deleted.');
    }

    public function deleteAllowance($id)
    {
        DB::table('pay_scale_allowances')->where('resort_id', $this->resort->resort_id)->where('id', $id)->delete() ?: abort(404);
        return back()->with('success', 'Allowance deleted.');
    }

    public function assign(Request $request)
    {
        $data = $request->validate([
            'employee_id' => 'required|integer',
            'pay_scale_step_id' => 'nullable|integer',   // empty = unassign
        ]);
        $resortId = $this->resort->resort_id;
        if (!empty($data['pay_scale_step_id'])) {
            DB::table('pay_scale_steps')->where('resort_id', $resortId)->where('id', $data['pay_scale_step_id'])->exists() ?: abort(404);
        }
        $employee = DB::table('employees')->where('resort_id', $resortId)->where('id', $data['employee_id']);
        $employee->exists() ?: abort(404);
        $employee->update(['pay_scale_step_id' => $data['pay_scale_step_id'] ?: null]);
        return back()->with('success', 'Employee grade/step updated.');
    }

    /** A scale of the signed-in user's organization, or 404. */
    private function scale($id)
    {
        return DB::table('pay_scales')->where('resort_id', $this->resort->resort_id)->where('id', $id)->first() ?? abort(404);
    }
}

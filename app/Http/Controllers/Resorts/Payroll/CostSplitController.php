<?php

namespace App\Http\Controllers\Resorts\Payroll;

use App\Helpers\Common;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Client CR Part 2 — Group of Companies, cost sharing. An employee is paid by one organization (this one) from its own
 * payroll; part of their cost is charged to other organizations of the same group. Read-only on payroll: the report
 * only splits what the payroll already stored (payroll_reviews.total_earnings).
 */
class CostSplitController extends Controller
{
    public $resort;

    public function __construct()
    {
        $this->middleware('payroll.access');   // HR, Finance or master admin may view (P-01)
        $this->resort = Auth::guard('resort-admin')->user();
    }

    public function index(Request $request)
    {
        $page_title = 'Cost Sharing';
        $rid = (int) $this->resort->resort_id;
        $groupId = DB::table('resorts')->where('id', $rid)->value('company_group_id');
        if (!$groupId) {
            return view('resorts.payroll.cost-split', ['page_title' => $page_title, 'group' => null]);
        }

        $group = DB::table('company_groups')->where('id', $groupId)->value('name');
        $targets = $this->targets($rid, $groupId);
        $splits = DB::table('employee_cost_splits as s')
            ->join('employees as e', 'e.id', '=', 's.employee_id')
            ->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->join('resorts as t', 't.id', '=', 's.target_resort_id')
            ->where('s.resort_id', $rid)
            ->orderBy('ra.first_name')->orderBy('t.resort_name')
            ->get(['s.id', 's.employee_id', 's.target_resort_id', 's.percent', 'e.Emp_id', 't.resort_name as target',
                DB::raw("TRIM(CONCAT(COALESCE(ra.first_name,''),' ',COALESCE(ra.last_name,''))) as employee_name")]);
        $employees = DB::table('employees as e')
            ->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->where('e.resort_id', $rid)->where('e.status', 'Active')
            ->orderBy('ra.first_name')
            ->get(['e.id', 'e.Emp_id', DB::raw("TRIM(CONCAT(COALESCE(ra.first_name,''),' ',COALESCE(ra.last_name,''))) as employee_name")]);

        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month')) ? $request->query('month') : now()->subMonth()->format('Y-m');
        $report = $this->report($rid, $month);

        return view('resorts.payroll.cost-split', [
            'page_title' => $page_title, 'group' => $group, 'targets' => $targets, 'splits' => $splits,
            'employees' => $employees, 'month' => $month, 'report' => $report, 'canEdit' => Common::isHR(),
        ]);
    }

    /** Add a split, or change the percent of an existing one (same employee + target). */
    public function save(Request $request)
    {
        $rid = (int) $this->resort->resort_id;
        $groupId = $this->guardWrite($rid);
        $data = $request->validate([
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('resort_id', $rid)],
            'target_resort_id' => ['required', 'integer', Rule::in($this->targets($rid, $groupId)->pluck('id')->all())],
            'percent' => ['required', 'numeric', 'min:0.01', 'max:100'],
        ], ['target_resort_id.in' => 'The company charged must be another organization of your group.',
            'employee_id.exists' => 'The employee must belong to your organization.']);

        $others = (float) DB::table('employee_cost_splits')->where('employee_id', $data['employee_id'])
            ->where('target_resort_id', '!=', $data['target_resort_id'])->sum('percent');
        if (round($others + (float) $data['percent'], 2) > 100) {
            throw ValidationException::withMessages(['percent' => 'The employee\'s splits would total more than 100% (already ' . rtrim(rtrim(number_format($others, 2), '0'), '.') . '% charged elsewhere).']);
        }

        DB::table('employee_cost_splits')->updateOrInsert(
            ['employee_id' => $data['employee_id'], 'target_resort_id' => $data['target_resort_id']],
            ['resort_id' => $rid, 'percent' => $data['percent'], 'updated_at' => now(), 'created_at' => now()]
        );
        return redirect()->route('payroll.cost-split.index')->with('success', 'Cost split saved.');
    }

    public function destroy($id)
    {
        $rid = (int) $this->resort->resort_id;
        $this->guardWrite($rid);
        abort_unless(DB::table('employee_cost_splits')->where('id', $id)->where('resort_id', $rid)->delete(), 404);
        return redirect()->route('payroll.cost-split.index')->with('success', 'Cost split removed.');
    }

    /** Writes: HR only (Finance may view), and only when this organization is in a group. */
    private function guardWrite(int $rid): int
    {
        abort_unless(Common::isHR(), 403, 'Only HR can change cost sharing.');
        $groupId = (int) DB::table('resorts')->where('id', $rid)->value('company_group_id');
        abort_unless($groupId, 403, 'Your organization is not part of a group.');
        return $groupId;
    }

    private function targets(int $rid, int $groupId)
    {
        return DB::table('resorts')->where('company_group_id', $groupId)->where('id', '!=', $rid)->whereNull('deleted_at')
            ->orderBy('resort_name')->get(['id', 'resort_name']);
    }

    /**
     * Per company charged: the employees and amount = the employee's total earnings in this organization's payroll runs
     * whose period ends in the month (a run ends on the cutoff day) × percent. Splits as they stand today (no history). Amounts are in the currency the run was
     * computed in (the organization's currency setting), passed to formatCurrency as the source.
     */
    private function report(int $rid, string $month): array
    {
        $start = Carbon::createFromFormat('Y-m-d', $month . '-01')->startOfDay();
        $rows = DB::table('employee_cost_splits as s')
            ->join('payroll_reviews as pr', 'pr.employee_id', '=', 's.employee_id')
            ->join('payroll as pay', 'pay.id', '=', 'pr.payroll_id')
            ->join('resorts as t', 't.id', '=', 's.target_resort_id')
            ->where('s.resort_id', $rid)->where('pay.resort_id', $rid)
            ->whereBetween('pay.end_date', [$start->toDateString(), $start->copy()->endOfMonth()->toDateString()])
            ->groupBy('s.target_resort_id', 't.resort_name')
            ->orderBy('t.resort_name')
            ->get(['t.resort_name as target', DB::raw('COUNT(DISTINCT s.employee_id) as employees'),
                DB::raw('SUM(pr.total_earnings * s.percent / 100) as amount')]);

        $unit = DB::table('resort_site_settings')->where('resort_id', $rid)->value('currency') === 'MVR' ? 'MVR' : 'USD';
        return $rows->map(fn ($r) => ['target' => $r->target, 'employees' => (int) $r->employees,
            'amount' => Common::formatCurrency(round((float) $r->amount, 2), $unit)])->all();
    }
}

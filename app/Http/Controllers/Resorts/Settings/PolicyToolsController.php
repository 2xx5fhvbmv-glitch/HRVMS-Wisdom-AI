<?php

namespace App\Http\Controllers\Resorts\Settings;

use App\Helpers\Common;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Services\LabelOverrides;
use App\Services\Policy\PolicyAdmin;
use App\Services\Policy\PolicySimulator;
use App\Services\Policy\RuleEngine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Settings › Policies & Rules: policy values per scope + lineage, dry-run simulator, advanced rules and labels.
 * HR (Common::isHR) may look; only the HR head / master admin may change anything or simulate.
 */
class PolicyToolsController extends Controller
{
    private function user()
    {
        return Auth::guard('resort-admin')->user();
    }

    private function resortId(): int
    {
        return (int) $this->user()->resort_id;
    }

    private function mayView(): void
    {
        abort_unless(Common::isHR(), 403, 'Unauthorized action.');
    }

    private function mayEdit(): void
    {
        abort_unless(PolicyAdmin::isHrHead($this->user()), 403, 'Only the HR head can change policies and rules.');
    }

    public function index()
    {
        $this->mayView();
        $resortId = $this->resortId();
        return view('resorts.settings.policy-tools', [
            'page_title'   => 'Policies & Rules',
            'canEdit'      => PolicyAdmin::isHrHead($this->user()),
            'definitions'  => PolicyAdmin::definitions(),
            'values'       => PolicyAdmin::values($resortId),
            'scopes'       => PolicyAdmin::SCOPES,
            'departments'  => DB::table('resort_departments')->where('resort_id', $resortId)->orderBy('name')->get(['id', 'name']),
            'employees'    => Employee::with('resortAdmin')->where('resort_id', $resortId)->where('status', 'Active')->orderBy('Emp_id')->get(['id', 'Emp_id', 'Admin_Parent_id']),
            'rules'        => DB::table('automation_rules')->where('resort_id', $resortId)->orderBy('event')->orderBy('priority')->get(),
            'events'       => RuleEngine::EVENTS,
            'ranks'        => LabelOverrides::ranks($resortId),
            'menu'         => DB::table('modules as m')->where('m.status', 'Active')->orderBy('m.id')->get(['m.id', 'm.module_name']),
            'pages'        => DB::table('module_pages')->where('TypeOfPage', 'InsideOfMenu')->where('status', 'Active')->whereNull('deleted_at')
                ->orderBy('Module_Id')->orderBy('place_order')->get(['id', 'page_name', 'Module_Id']),
            'labelMap'     => LabelOverrides::map($resortId),
            'audits'       => DB::table('policy_tool_audits')->where('resort_id', $resortId)->orderByDesc('id')->limit(50)->get(),
        ]);
    }

    public function saveValue(Request $request)
    {
        $this->mayEdit();
        $id = PolicyAdmin::save($this->resortId(), $request->only(['policy_key', 'scope_type', 'scope_id', 'value', 'effective_from', 'effective_to']));
        return response()->json(['success' => true, 'message' => 'Policy value saved.', 'id' => $id]);
    }

    public function deleteValue($id)
    {
        $this->mayEdit();
        PolicyAdmin::delete($this->resortId(), (int) $id);
        return response()->json(['success' => true, 'message' => 'Policy value removed.']);
    }

    public function lineage(Request $request)
    {
        $this->mayView();
        $request->validate(['employee_id' => 'required|integer', 'date' => 'nullable|date_format:Y-m-d']);
        $employee = Employee::where('resort_id', $this->resortId())->findOrFail((int) $request->input('employee_id'));
        return response()->json(['success' => true, 'data' => PolicyAdmin::lineage($employee, $request->input('date'))]);
    }

    public function simulate(Request $request)
    {
        $this->mayEdit();
        $request->validate(['drafts' => 'nullable|array', 'chain' => 'nullable|array', 'employee_ids' => 'nullable|array']);
        return response()->json(['success' => true, 'data' => PolicySimulator::simulate($this->resortId(), (array) $request->input('drafts', []),
            $request->input('chain'), (array) $request->input('employee_ids', []))]);
    }

    public function saveRule(Request $request, $id = null)
    {
        $this->mayEdit();
        $id = RuleEngine::save($this->resortId(), $request->only(['name', 'event', 'condition', 'actions', 'is_active', 'priority']), $id ? (int) $id : null);
        return response()->json(['success' => true, 'message' => 'Rule saved.', 'id' => $id]);
    }

    public function deleteRule($id)
    {
        $this->mayEdit();
        RuleEngine::delete($this->resortId(), (int) $id);
        return response()->json(['success' => true, 'message' => 'Rule removed.']);
    }

    public function saveLabel(Request $request)
    {
        $this->mayEdit();
        $request->validate(['kind' => 'required|in:' . implode(',', LabelOverrides::KINDS), 'ref' => 'required|integer', 'label' => 'nullable|string|max:100']);
        LabelOverrides::set($this->resortId(), $request->kind, (int) $request->ref, $request->label);
        return response()->json(['success' => true, 'message' => 'Label saved.']);
    }
}

<?php

namespace App\Services\Policy;

use App\Helpers\Common;
use App\Models\Employee;
use App\Services\Approval\ApprovalChainResolver;
use App\Services\PeopleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Dry-run simulator (Phase 4): what draft policy values (and an optional draft leave approval chain) would change
 * for a sample of employees. The drafts are written inside a transaction that is always rolled back, the real
 * calculators run against them (PolicyResolver, FormulaEngine, EWT, accrual, notice period, approval chain), and the
 * before/after figures are returned. Nothing is ever persisted.
 */
class PolicySimulator
{
    public const MAX_EMPLOYEES = 25;
    public const MAX_DRAFTS = 20;

    /**
     * @param array $drafts [['policy_key', 'scope_type', 'scope_id', 'value', 'effective_from'?], ...]
     * @param array|null $chain ['mode' => legacy|steps, 'steps' => [['approver_type', 'approver_ref'?], ...]] for leave
     */
    public static function simulate(int $resortId, array $drafts, ?array $chain = null, array $employeeIds = []): array
    {
        if (count($drafts) > self::MAX_DRAFTS) {
            throw ValidationException::withMessages(['drafts' => 'At most ' . self::MAX_DRAFTS . ' draft values at once.']);
        }
        // Validate every draft first (same rules as saving), before touching the database.
        $rows = [];
        foreach ($drafts as $i => $d) {
            $key = (string) ($d['policy_key'] ?? '');
            $scope = (string) ($d['scope_type'] ?? 'tenant');
            $scopeId = $scope === 'tenant' ? null : (string) ($d['scope_id'] ?? '');
            if ($err = PolicyAdmin::scopeError($resortId, $scope, $scopeId)) {
                throw ValidationException::withMessages(["drafts.$i.scope_id" => $err]);
            }
            $rows[] = ['resort_id' => $resortId, 'policy_key' => $key, 'scope_type' => $scope, 'scope_id' => $scopeId,
                'value' => json_encode(PolicyAdmin::normalise($key, $d['value'] ?? null)), 'effective_from' => PolicyAdmin::date($d['effective_from'] ?? null, "drafts.$i.effective_from"),
                'version' => 1000000, 'created_at' => now(), 'updated_at' => now()];   // above any real version, so the draft wins its scope
        }
        if ($chain !== null) {
            $chain['mode'] = in_array($chain['mode'] ?? null, ['legacy', 'steps'], true) ? $chain['mode'] : 'legacy';
            foreach ((array) ($chain['steps'] ?? []) as $s) {
                if (!in_array($s['approver_type'] ?? null, ApprovalChainResolver::TYPES, true)) {
                    throw ValidationException::withMessages(['chain' => 'Unknown approver type.']);
                }
            }
        }

        $employees = self::sample($resortId, $employeeIds);
        $before = self::measure($resortId, $employees);

        DB::beginTransaction();
        try {
            if ($rows) {
                DB::table('policy_values')->insert($rows);
            }
            if ($chain !== null) {
                ApprovalChainResolver::save($resortId, 'leave', $chain['mode'], array_map(fn ($s) => ['approver_type' => $s['approver_type'],
                    'approver_ref' => $s['approver_ref'] ?? null, 'sla_hours' => $s['sla_hours'] ?? null], (array) ($chain['steps'] ?? [])));
            }
            PolicyResolver::flush();
            $after = self::measure($resortId, $employees);
        } finally {
            DB::rollBack();
            PolicyResolver::flush();
        }

        $result = [];
        foreach ($employees as $e) {
            $changes = [];
            foreach ($before[$e->id] as $metric => $was) {
                if ($was != $after[$e->id][$metric]) {
                    $changes[$metric] = ['before' => $was, 'after' => $after[$e->id][$metric]];
                }
            }
            $result[] = ['employee_id' => $e->id, 'emp_id' => $e->Emp_id, 'name' => $e->resortAdmin->full_name ?? null,
                'before' => $before[$e->id], 'after' => $after[$e->id], 'changes' => $changes];
        }
        return ['persisted' => false, 'employees' => $result, 'changed' => count(array_filter($result, fn ($r) => $r['changes']))];
    }

    private static function sample(int $resortId, array $ids)
    {
        $q = Employee::with('resortAdmin')->where('resort_id', $resortId);
        $ids = array_slice(array_filter(array_map('intval', $ids)), 0, self::MAX_EMPLOYEES);
        if ($ids) {   // chosen people: anyone not gone (incl. Onboarding / Offboarding)
            return $q->whereIn('id', $ids)->where(fn ($w) => $w->whereNull('status')->orWhereNotIn('status', ['Inactive', 'Terminated']))->get();
        }
        return $q->where(fn ($w) => $w->whereNull('status')->orWhereIn('status', ['Active', 'Probationary']))->orderBy('id')->limit(10)->get();
    }

    /** The figures each employee would get (USD unless the name says MVR). */
    private static function measure(int $resortId, $employees): array
    {
        $fx = (float) (DB::table('resort_site_settings')->where('resort_id', $resortId)->value('DollertoMVR') ?: 15.42);
        $annual = DB::table('leave_categories')->where('resort_id', $resortId)->where('leave_type', 'like', '%annual%')->first(['id', 'number_of_days']);
        $out = [];
        foreach ($employees as $e) {
            $basic = (float) $e->basic_salary;
            $perDay = (float) PolicyResolver::get('payroll.ot_hours_per_day', $e) ?: 8;
            $hourly = $basic / 30 / $perDay;
            $mult = (float) PolicyResolver::get('payroll.ot_multiplier_normal', $e);
            $rate = (float) PolicyResolver::get('payroll.pension_employee_rate', $e);
            $chain = ApprovalChainResolver::approversFor($e, 'leave');
            $out[$e->id] = [
                'ot_pay_per_hour' => round(Common::otPayFormula($e, $hourly, 1, $mult) ?? $hourly * $mult, 2),
                'pension_employee' => round(Common::pensionFormula($e, $basic, $basic) ?? $basic * $rate / 100, 2),
                'ewt_mvr' => round(Common::calculateEWT($basic * $fx, $resortId), 2),
                'annual_leave_accrued' => $annual && $e->joining_date
                    ? (Common::leaveAccrualFormula($annual->number_of_days, $e->joining_date, $annual->id) ?? 'built-in rule') : null,
                'probation_months' => PolicyResolver::get('people.probation_months', $e),
                'notice_last_working_day' => PeopleService::noticeLastWorkingDay($e, now())?->toDateString(),
                'leave_approvers' => $chain === null ? 'legacy chain' : implode(' → ', array_map(fn ($a) => $a['type'] . '#' . $a['id'], $chain)),
            ];
        }
        return $out;
    }
}

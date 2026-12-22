<?php

namespace App\Services\Policy;

use App\Services\Approval\ApprovalChainResolver;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Industry starter packs (Phase 4): policies, approval chains, leave categories and enabled modules applied to a
 * resort. plan() is the dry-run (what would change); apply() runs the same plan.
 *
 * Never overwrites what the resort already customised unless $force:
 *  - a policy the resort has any override for (any scope) is skipped;
 *  - an approval chain the resort already configured (approval_chains row) is skipped;
 *  - leave categories are only added when missing by name, never changed or removed (even with force);
 *  - modules: a resort that already has modules keeps them; with force the pack's missing modules are added and the
 *    ones outside the pack are switched off.
 * The Resort pack is today's exact state, so it changes nothing.
 */
class StarterPacks
{
    private const ALL_YEAR = ['eligibility' => '8,1,2,3,4,5,6,7', 'frequency' => 'Yearly', 'number_of_times' => '1'];

    /** Shared core modules for the non-resort packs. */
    private const CORE = ['People', 'Payroll', 'Time and Attendance', 'Leave', 'Performance', 'Learning', 'Reports', 'Support',
        'File Management', 'Grievance and Disciplinary', 'Compliance', 'Settings', 'Talent Acquisition', 'Workforce Planning'];

    /** Spec chain for new tenants (decision 1): reporting manager, then HR. */
    private const SPEC_CHAIN = ['mode' => 'steps', 'steps' => [['approver_type' => 'reporting_manager'], ['approver_type' => 'hr_department']]];

    public const PACKS = [
        'resort' => [
            'label' => 'Hospitality (today\'s setup — changes nothing)',
            'policies' => [], 'approval_chains' => [], 'leave_categories' => [], 'modules' => [],
        ],
        'construction' => [
            'label' => 'Construction',
            'policies' => [
                'payroll.ot_multiplier_normal' => 1.25, 'payroll.ot_multiplier_holiday' => 1.5, 'people.probation_months' => 3,
                'compliance.weekly_hours_limit' => 48, 'onboarding.readiness_checks' => ['bed', 'documents'],
                'people.notice_period_rules' => [['ranks' => [], 'min_tenure_months' => 0, 'days' => 30]],
            ],
            'approval_chains' => ['leave' => self::SPEC_CHAIN],
            'leave_categories' => [['Annual Leave', 30, 'paid'], ['Sick Leave', 30, 'paid'], ['Emergency Leave', 10, 'paid'], ['Unpaid Leave', 30, 'unpaid']],
            'modules' => [...self::CORE, 'Accommodation', 'Incident', 'Visa', 'SOS'],
        ],
        'retail_fnb' => [
            'label' => 'Retail & F&B',
            'policies' => [
                'payroll.ot_multiplier_normal' => 1.25, 'people.probation_months' => 3, 'auth.app_only_ranks' => [5, 6],
                'onboarding.readiness_checks' => ['documents'],
                'people.notice_period_rules' => [['ranks' => [], 'min_tenure_months' => 0, 'days' => 14], ['ranks' => [1, 2, 4], 'min_tenure_months' => 0, 'days' => 30]],
            ],
            'approval_chains' => ['leave' => self::SPEC_CHAIN],
            'leave_categories' => [['Annual Leave', 30, 'paid'], ['Sick Leave', 30, 'paid'], ['Unpaid Leave', 30, 'unpaid']],
            'modules' => [...self::CORE, 'Incident'],
        ],
        'banking' => [
            'label' => 'Banking',
            'policies' => [
                'people.probation_months' => 6, 'auth.app_only_ranks' => [], 'onboarding.readiness_checks' => ['documents'],
                'people.notice_period_rules' => [['ranks' => [], 'min_tenure_months' => 0, 'days' => 30], ['ranks' => [1, 2, 4], 'min_tenure_months' => 0, 'days' => 60]],
            ],
            'approval_chains' => ['leave' => ['mode' => 'steps', 'steps' => [['approver_type' => 'reporting_manager'], ['approver_type' => 'department_hod'], ['approver_type' => 'hr_department']]]],
            'leave_categories' => [['Annual Leave', 30, 'paid'], ['Sick Leave', 30, 'paid'], ['Maternity Leave', 60, 'paid'], ['Paternity Leave', 3, 'paid'], ['Unpaid Leave', 30, 'unpaid']],
            'modules' => self::CORE,
        ],
        'government' => [
            'label' => 'Government',
            'policies' => [
                'people.probation_months' => 12, 'auth.app_only_ranks' => [], 'onboarding.readiness_checks' => ['documents'],
                'people.notice_period_rules' => [['ranks' => [], 'min_tenure_months' => 0, 'days' => 30]],
            ],
            'approval_chains' => ['leave' => ['mode' => 'steps', 'steps' => [['approver_type' => 'reporting_manager'], ['approver_type' => 'department_hod'], ['approver_type' => 'hr_department']]]],
            'leave_categories' => [['Annual Leave', 30, 'paid'], ['Sick Leave', 30, 'paid'], ['Maternity Leave', 60, 'paid'], ['Paternity Leave', 3, 'paid'], ['Unpaid Leave', 30, 'unpaid']],
            'modules' => self::CORE,
        ],
    ];

    /**
     * Dry run. Each change: ['area', 'item', 'action' => add|overwrite|skip|unchanged, 'detail'].
     */
    public static function plan(int $resortId, string $pack, bool $force = false): array
    {
        $p = self::PACKS[$pack] ?? throw new InvalidArgumentException("Unknown starter pack [{$pack}].");
        $out = [];

        foreach ($p['policies'] as $key => $value) {
            FormulaEngine::assertValidPolicyValue($key, $value);
            $current = PolicyResolver::get($key, null, null, $resortId);
            $customised = DB::table('policy_values')->where('resort_id', $resortId)->where('policy_key', $key)->exists();
            $action = $current == $value ? 'unchanged' : ($customised ? ($force ? 'overwrite' : 'skip') : 'add');
            $out[] = ['area' => 'policy', 'item' => $key, 'action' => $action, 'detail' => ['from' => $current, 'to' => $value]];
        }

        foreach ($p['approval_chains'] as $module => $chain) {
            $existing = ApprovalChainResolver::chainFor($resortId, $module);
            $action = $existing ? ($force ? 'overwrite' : 'skip') : 'add';
            $out[] = ['area' => 'approval_chain', 'item' => $module, 'action' => $action,
                'detail' => ['from' => $existing ? $existing->mode : 'legacy', 'to' => $chain['mode'] . ': ' . implode(' → ', array_column($chain['steps'], 'approver_type'))]];
        }

        $have = DB::table('leave_categories')->where('resort_id', $resortId)->pluck('leave_type')->map(fn ($t) => mb_strtolower(trim($t)))->all();
        foreach ($p['leave_categories'] as [$name, $days, $paid]) {
            $out[] = ['area' => 'leave_category', 'item' => $name, 'action' => in_array(mb_strtolower($name), $have, true) ? 'unchanged' : 'add',
                'detail' => ['days' => $days, 'paid' => $paid]];
        }

        if ($p['modules']) {
            $enabled = DB::table('resort_pagewise_permissions as p')->join('modules as m', 'm.id', '=', 'p.Module_id')
                ->where('p.resort_id', $resortId)->distinct()->pluck('m.module_name')->all();
            $hasAny = (bool) $enabled;
            foreach (DB::table('modules')->where('status', 'Active')->pluck('module_name') as $name) {
                $in = in_array($name, $p['modules'], true);
                $on = in_array($name, $enabled, true);
                if ($in && !$on) {
                    $action = !$hasAny || $force ? 'add' : 'skip';
                } elseif (!$in && $on) {
                    $action = $force ? 'remove' : 'skip';
                } else {
                    $action = 'unchanged';
                }
                $out[] = ['area' => 'module', 'item' => $name, 'action' => $action, 'detail' => ['enabled' => $on, 'in_pack' => $in]];
            }
        }
        return $out;
    }

    /** Apply the plan (one transaction, audited). Returns the plan with what was done. */
    public static function apply(int $resortId, string $pack, bool $force = false): array
    {
        $plan = self::plan($resortId, $pack, $force);
        DB::transaction(function () use ($resortId, $pack, $plan) {
            $p = self::PACKS[$pack];
            $now = now();
            foreach ($plan as $c) {
                if (!in_array($c['action'], ['add', 'overwrite', 'remove'], true)) {
                    continue;
                }
                match ($c['area']) {
                    'policy' => DB::table('policy_values')->insert(['resort_id' => $resortId, 'policy_key' => $c['item'], 'scope_type' => 'tenant',
                        'scope_id' => null, 'value' => json_encode($p['policies'][$c['item']]), 'version' => 1 + (int) DB::table('policy_values')
                            ->where('resort_id', $resortId)->where('policy_key', $c['item'])->where('scope_type', 'tenant')->max('version'),
                        'created_by' => PolicyAdmin::actor()[1], 'created_at' => $now, 'updated_at' => $now]),
                    'approval_chain' => ApprovalChainResolver::save($resortId, $c['item'], $p['approval_chains'][$c['item']]['mode'],
                        array_map(fn ($s) => $s + ['approver_ref' => null, 'sla_hours' => null], $p['approval_chains'][$c['item']]['steps'])),
                    'leave_category' => DB::table('leave_categories')->insert(self::ALL_YEAR + ['resort_id' => $resortId, 'leave_type' => $c['item'],
                        'number_of_days' => $c['detail']['days'], 'is_paid' => $c['detail']['paid'], 'color' => '#' . substr(md5($c['item']), 0, 6),
                        'leave_category' => '', 'created_at' => $now, 'updated_at' => $now]),
                    'module' => self::setModule($resortId, $c['item'], $c['action'] === 'add'),
                };
            }
            PolicyAdmin::audit($resortId, 'starter_pack', $pack, 'apply', null, array_values(array_filter($plan, fn ($c) => in_array($c['action'], ['add', 'overwrite', 'remove'], true))));
        });
        PolicyResolver::flush();
        return $plan;
    }

    /** Switch a module on (every active page of it) or off for the resort. */
    private static function setModule(int $resortId, string $moduleName, bool $on): void
    {
        $moduleId = DB::table('modules')->where('module_name', $moduleName)->value('id');
        if (!$moduleId) {
            return;
        }
        DB::table('resort_pagewise_permissions')->where('resort_id', $resortId)->where('Module_id', $moduleId)->delete();
        if ($on) {
            $now = now();
            $rows = DB::table('module_pages')->where('Module_Id', $moduleId)->where('status', 'Active')->whereNull('deleted_at')->pluck('id')
                ->map(fn ($id) => ['resort_id' => $resortId, 'Module_id' => $moduleId, 'page_permission_id' => $id, 'created_at' => $now, 'updated_at' => $now])->all();
            if ($rows) {
                DB::table('resort_pagewise_permissions')->insert($rows);
            }
        }
    }
}

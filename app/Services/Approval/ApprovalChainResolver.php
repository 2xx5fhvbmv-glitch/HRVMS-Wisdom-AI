<?php

namespace App\Services\Approval;

use App\Helpers\Common;
use App\Models\Employee;
use Illuminate\Support\Facades\DB;

/**
 * F3: per-resort approval chain (decision 1). A resort with no approval_chains
 * row for a module, or mode 'legacy', keeps the module's built-in chain —
 * approversFor() then returns null and the caller runs its own code.
 */
class ApprovalChainResolver
{
    public const TYPES = ['reporting_manager', 'department_hod', 'hr_department', 'gm', 'finance', 'position', 'employee'];
    public const MAX_STEPS = 6;

    /** The active chain row with its ordered steps, or null (= legacy). */
    public static function chainFor(int $resortId, string $module): ?object
    {
        $chain = DB::table('approval_chains')->where('resort_id', $resortId)->where('module', $module)->first();
        if (!$chain) {
            return null;
        }
        $chain->steps = DB::table('approval_chain_steps')->where('approval_chain_id', $chain->id)
            ->orderBy('step_order')->orderBy('id')->get();
        return $chain;
    }

    public static function usesSteps(int $resortId, string $module): bool
    {
        $chain = self::chainFor($resortId, $module);
        return $chain && $chain->is_active && $chain->mode === 'steps';
    }

    /**
     * Ordered approvers for the requester, or null when the resort is on the
     * legacy chain. Each item: ['id', 'rank', 'type', 'sla_hours']. A step that
     * resolves to nobody falls through to the HR department; a step resolving
     * to the requester or to someone already in the chain is skipped.
     */
    public static function approversFor(Employee $requester, string $module): ?array
    {
        $resortId = (int) $requester->resort_id;
        if (!self::usesSteps($resortId, $module)) {
            return null;
        }

        $out = [];
        foreach (self::chainFor($resortId, $module)->steps as $step) {
            $approver = self::resolve($step->approver_type, $step->approver_ref, $requester)
                ?? self::hrHead($resortId, (int) $requester->id);
            if (!$approver || (int) $approver->id === (int) $requester->id || isset($out[$approver->id])) {
                continue;
            }
            $out[$approver->id] = [
                'id' => (int) $approver->id,
                'rank' => $approver->rank,
                'type' => $step->approver_type,
                'sla_hours' => $step->sla_hours,
            ];
        }
        return array_values($out);
    }

    /**
     * Upsert the resort's chain for a module. Steps are replaced only when
     * given in 'steps' mode, so switching to legacy keeps them for later.
     * Callers validate the steps first (ResortsController::updateApprovalFlow).
     */
    public static function save(int $resortId, string $module, string $mode, array $steps = []): void
    {
        DB::transaction(function () use ($resortId, $module, $mode, $steps) {
            $now = now();
            $chainId = DB::table('approval_chains')->where('resort_id', $resortId)->where('module', $module)->value('id');
            if ($chainId) {
                DB::table('approval_chains')->where('id', $chainId)->update(['mode' => $mode, 'is_active' => 1, 'updated_at' => $now]);
            } else {
                $chainId = DB::table('approval_chains')->insertGetId([
                    'resort_id' => $resortId, 'module' => $module, 'mode' => $mode, 'is_active' => 1,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            if ($mode !== 'steps') {
                return;
            }
            DB::table('approval_chain_steps')->where('approval_chain_id', $chainId)->delete();
            DB::table('approval_chain_steps')->insert(array_map(fn ($s, $i) => [
                'approval_chain_id' => $chainId,
                'step_order' => $i + 1,
                'approver_type' => $s['approver_type'],
                'approver_ref' => $s['approver_ref'] ?? null,
                'sla_hours' => $s['sla_hours'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ], array_values($steps), array_keys(array_values($steps))));
        });
    }

    /**
     * Head of the HR department (EXCOM, else HOD), never $excludeId. Used as
     * the fall-through approver for both chain modes.
     */
    public static function hrHead(int $resortId, ?int $excludeId = null): ?Employee
    {
        $hrDeptIds = Common::hrDepartmentIds($resortId);
        if (!$hrDeptIds) {
            return null;
        }
        return self::active($resortId)->whereIn('Dept_id', $hrDeptIds)->whereIn('rank', [1, 2])
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->orderByRaw("FIELD(`rank`, 1, 2)")->orderBy('id')->first();
    }

    private static function resolve(string $type, $ref, Employee $requester): ?Employee
    {
        $resortId = (int) $requester->resort_id;
        switch ($type) {
            case 'reporting_manager':
                return $requester->reporting_to ? self::active($resortId)->find($requester->reporting_to) : null;
            case 'department_hod':
                return $requester->Dept_id ? Common::FindResortHODDepartment($resortId, $requester->Dept_id) : null;
            case 'hr_department':
                return self::hrHead($resortId, (int) $requester->id);
            case 'gm':
                return self::active($resortId)->where('rank', 8)->orderBy('id')->first();
            case 'finance':
                $financeDeptIds = DB::table('resort_departments')->where('resort_id', $resortId)->pluck('id')
                    ->filter(fn ($id) => Common::isFinanceDepartment($id, $resortId))->values()->all();
                return $financeDeptIds
                    ? self::active($resortId)->whereIn('Dept_id', $financeDeptIds)->whereIn('rank', [1, 2])
                        ->orderByRaw("FIELD(`rank`, 1, 2)")->orderBy('id')->first()
                    : null;
            case 'position':
                return $ref ? self::active($resortId)->where('Position_id', $ref)->where('id', '!=', $requester->id)->orderBy('id')->first() : null;
            case 'employee':
                return $ref ? self::active($resortId)->find($ref) : null;
        }
        return null;
    }

    private static function active(int $resortId)
    {
        return Employee::select('id', 'rank', 'reporting_to', 'Dept_id', 'resort_id')->where('resort_id', $resortId)
            ->where(fn ($q) => $q->whereNull('status')->orWhereIn('status', ['Active', 'Probationary']));
    }
}

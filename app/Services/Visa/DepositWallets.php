<?php

namespace App\Services\Visa;

use App\Services\Policy\PolicyResolver;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * W3: Work Permit deposit wallets with fixed states, and the visa fee liability ledger. Deposits only — fees never
 * move through these wallets (they accrue in visa_liability_entries). Every write is a visa_deposit_movements row and
 * an update of the two wallet balances, in one transaction. Nothing here runs unless visa.wallet_ledger_enabled is on.
 */
class DepositWallets
{
    public const STATES = ['available', 'reserved', 'deposited', 'refund_pending'];
    public const LABELS = ['available' => 'Available', 'reserved' => 'Reserved', 'deposited' => 'Deposited', 'refund_pending' => 'Withdrawn / Refund pending'];
    public const FEE_TYPES = ['work_permit' => 'Work Permit fee', 'quota_slot' => 'Quota slot', 'medical' => 'Work Permit medical', 'insurance' => 'Insurance', 'visa' => 'Visa fee'];

    public static function enabled(int $resortId): bool
    {
        try {
            return (bool) PolicyResolver::get('visa.wallet_ledger_enabled', null, null, $resortId);
        } catch (\Throwable $e) {
            return false; // policy not seeded yet
        }
    }

    /** Record a movement and apply it to the balances. Returns false when the same source was already recorded. */
    public static function move(int $resortId, ?string $from, ?string $to, float $amount, string $reason, ?int $employeeId = null,
                                ?string $sourceTable = null, ?int $sourceId = null, ?int $createdBy = null): bool
    {
        foreach ([$from, $to] as $state) {
            if ($state !== null && !in_array($state, self::STATES, true)) {
                throw new InvalidArgumentException("Unknown deposit wallet state [{$state}].");
            }
        }
        if ($amount <= 0 || $from === $to) {
            return false;
        }
        return DB::transaction(function () use ($resortId, $from, $to, $amount, $reason, $employeeId, $sourceTable, $sourceId, $createdBy) {
            $inserted = DB::table('visa_deposit_movements')->insertOrIgnore([
                'resort_id' => $resortId, 'employee_id' => $employeeId, 'from_state' => $from, 'to_state' => $to,
                'amount' => round($amount, 2), 'reason' => $reason, 'source_table' => $sourceTable, 'source_id' => $sourceId,
                'created_by' => $createdBy, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if (!$inserted) {
                return false;
            }
            foreach ([[$from, -$amount], [$to, $amount]] as [$state, $delta]) {
                if ($state === null) {
                    continue;
                }
                DB::table('visa_deposit_wallets')->insertOrIgnore(['resort_id' => $resortId, 'state' => $state, 'balance' => 0, 'created_at' => now(), 'updated_at' => now()]);
                DB::table('visa_deposit_wallets')->where('resort_id', $resortId)->where('state', $state)
                    ->update(['balance' => DB::raw('balance + ' . round($delta, 2)), 'updated_at' => now()]);
            }
            return true;
        });
    }

    /** On hire: set the nationality deposit rate aside for this employee (Available -> Reserved). */
    public static function reserveForHire(int $resortId, int $employeeId, float $rate, ?string $sourceTable = null, ?int $sourceId = null): bool
    {
        if (!self::enabled($resortId)) {
            return false;
        }
        // Once per employee: an Xpat re-sync creates a fresh since-joining row, and an employee synced before the ledger
        // already has their deposit inside the opening Deposited balance — neither may reserve the rate again.
        $already = DB::table('visa_deposit_movements')->where('resort_id', $resortId)->where('employee_id', $employeeId)->exists()
            || ($sourceTable === 'total_expensess_since_joings' && $sourceId && DB::table('total_expensess_since_joings')
                ->where('resort_id', $resortId)->where('employees_id', $employeeId)->where('id', '<', $sourceId)->where('Deposit_Amt', '>', 0)->exists());
        if ($already) {
            return false;
        }
        return self::move($resortId, 'available', 'reserved', $rate, 'hire_reserve', $employeeId, $sourceTable ?? 'employees', $sourceId ?? $employeeId);
    }

    /**
     * Client CR 3: the deposit payment for this employee is confirmed — what is reserved for them moves Reserved ->
     * Deposited. Nothing reserved (hired before the ledger, or never reserved): $amount moves from Available instead.
     * Once per employee (source = employee id). Fees never come through here. Returns false when nothing moved.
     */
    public static function confirmDeposit(int $resortId, int $employeeId, ?float $amount = null, ?int $createdBy = null): bool
    {
        if (!self::enabled($resortId)) {
            return false;
        }
        $reserved = self::heldBy($resortId, $employeeId)['reserved'] ?? 0;
        return $reserved > 0
            ? self::move($resortId, 'reserved', 'deposited', $reserved, 'deposit_paid', $employeeId, 'employees', $employeeId, $createdBy)
            : self::move($resortId, 'available', 'deposited', (float) $amount, 'deposit_paid', $employeeId, 'employees', $employeeId, $createdBy);
    }

    /** Employees with money reserved and no deposit payment confirmed yet: [employee_id => reserved amount]. */
    public static function awaitingDeposit(int $resortId): array
    {
        $ids = DB::table('visa_deposit_movements')->where('resort_id', $resortId)->where('to_state', 'reserved')->distinct()->pluck('employee_id')->filter();
        return $ids->mapWithKeys(fn ($id) => [(int) $id => self::heldBy($resortId, (int) $id)['reserved'] ?? 0])->filter(fn ($v) => $v > 0)->all();
    }

    /**
     * On exit: what the employee still holds (reserved or deposited) becomes Refund pending. Employees from before the
     * ledger have no movements; their legacy deposit (total_expensess_since_joings.Deposit_Amt) is taken as Deposited.
     * ponytail: one exit per employee (source = employee id); a re-hire needs its own source id.
     */
    public static function releaseOnExit(int $resortId, int $employeeId): bool
    {
        if (!self::enabled($resortId)) {
            return false;
        }
        $held = self::heldBy($resortId, $employeeId);
        if (!$held) {
            $legacy = (float) DB::table('total_expensess_since_joings')->where('resort_id', $resortId)->where('employees_id', $employeeId)->value('Deposit_Amt');
            $held = $legacy > 0 ? ['deposited' => $legacy] : [];
        }
        $moved = false;
        foreach ($held as $state => $amount) {
            $moved = self::move($resortId, $state, 'refund_pending', $amount, "exit_release_{$state}", $employeeId, 'employees', $employeeId) || $moved;
        }
        return $moved;
    }

    /** ['reserved' => x, 'deposited' => y] the employee holds right now, from their movements. */
    public static function heldBy(int $resortId, int $employeeId): array
    {
        $net = [];
        foreach (DB::table('visa_deposit_movements')->where('resort_id', $resortId)->where('employee_id', $employeeId)->get() as $m) {
            if ($m->from_state) {
                $net[$m->from_state] = ($net[$m->from_state] ?? 0) - $m->amount;
            }
            if ($m->to_state) {
                $net[$m->to_state] = ($net[$m->to_state] ?? 0) + $m->amount;
            }
        }
        return array_filter(array_intersect_key($net, array_flip(['reserved', 'deposited'])), fn ($v) => $v > 0.004);
    }

    /** Balance per state (all four, zero when missing). */
    public static function balances(int $resortId): array
    {
        $rows = DB::table('visa_deposit_wallets')->where('resort_id', $resortId)->pluck('balance', 'state');
        return collect(self::STATES)->mapWithKeys(fn ($s) => [$s => (float) ($rows[$s] ?? 0)])->all();
    }

    /** Ledger totals per fee type: ['work_permit' => ['total'=>, 'paid'=>, 'balance'=>, 'count'=>], ...]. */
    public static function ledgerSummary(int $resortId): array
    {
        $rows = DB::table('visa_liability_entries')->where('resort_id', $resortId)
            ->selectRaw('fee_type, SUM(total) total, SUM(paid) paid, COUNT(*) n')->groupBy('fee_type')->get()->keyBy('fee_type');
        return collect(self::FEE_TYPES)->mapWithKeys(fn ($label, $type) => [$type => [
            'label' => $label,
            'total' => round((float) ($rows[$type]->total ?? 0), 2),
            'paid' => round((float) ($rows[$type]->paid ?? 0), 2),
            'balance' => round((float) ($rows[$type]->total ?? 0) - (float) ($rows[$type]->paid ?? 0), 2),
            'count' => (int) ($rows[$type]->n ?? 0),
        ]])->all();
    }
}

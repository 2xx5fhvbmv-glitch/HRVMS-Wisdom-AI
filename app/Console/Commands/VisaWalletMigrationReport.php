<?php

namespace App\Console\Commands;

use App\Helpers\Common;
use App\Services\Visa\DepositWallets;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * W3 review report (decision 3). Reads the old visa wallet history and sorts every row into a deposit or a fee
 * movement, without editing any old row. Prints, per resort, the totals before and after and every row it could
 * not classify. With --apply it writes the new tables (visa_deposit_wallets / visa_deposit_movements /
 * visa_liability_entries) — only for resorts whose visa.wallet_ledger_enabled policy is on. Safe to re-run:
 * opening balances are recorded once, ledger rows are upserted by their source row.
 */
class VisaWalletMigrationReport extends Command
{
    protected $signature = 'visa:wallet-migration-report {resort? : resort id (default: every resort with visa history)} {--apply : write the new tables for resorts with visa.wallet_ledger_enabled on}';
    protected $description = 'Classify old visa wallet/deposit/fee history into deposit vs fee movements (report; --apply writes the new ledger)';

    /** Old fee tables -> [fee_type, amount column(s), due column]. */
    private const FEE_SOURCES = [
        'work_permits' => ['work_permit', ['Amt'], 'Due_Date'],
        'quota_slot_renewals' => ['quota_slot', ['Amt'], 'Due_Date'],
        'work_permit_medical_renewals' => ['medical', ['Amt', 'Cost'], 'end_date'],
        'employee_insurances' => ['insurance', ['Premium'], 'insurance_end_date'],
        'visa_renewals' => ['visa', ['Amt'], 'end_date'],
    ];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $resortIds = $this->argument('resort') ? [(int) $this->argument('resort')] : $this->resortsWithHistory();
        if (!$resortIds) {
            $this->info('No resort has visa wallet or fee history.');
            return 0;
        }

        foreach ($resortIds as $resortId) {
            $plan = $this->classify($resortId);
            $this->printReport($resortId, $plan);

            if ($apply) {
                if (!DepositWallets::enabled($resortId)) {
                    $this->warn("  --apply skipped: visa.wallet_ledger_enabled is off for resort {$resortId}.");
                } else {
                    $this->write($resortId, $plan);
                    $this->info("  Applied. New tables now hold: " . json_encode(DepositWallets::balances($resortId)));
                }
            }
            $this->line('');
        }
        if (!$apply) {
            $this->comment('Dry run: nothing was written. Re-run with --apply after sign-off (and with the policy on).');
        }
        return 0;
    }

    private function resortsWithHistory(): array
    {
        $ids = collect(['visa_wallets', 'visa_transection_histories', 'total_expensess_since_joings'])
            ->merge(array_keys(self::FEE_SOURCES))
            ->flatMap(fn ($t) => DB::table($t)->distinct()->pluck('resort_id'));
        return $ids->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
    }

    /** Everything the report shows and --apply writes, computed from the old rows only. */
    private function classify(int $resortId): array
    {
        $rate = (float) (optional(Common::getCachedResortSettings($resortId))->DollertoMVR ?: 15.42);
        $plan = ['opening' => [], 'fee_wallets' => 0.0, 'transfers' => ['deposit' => 0, 'fee' => 0, 'refund' => 0],
                 'transfer_amounts' => ['deposit' => 0.0, 'fee' => 0.0, 'refund' => 0.0], 'ledger' => [], 'unclassified' => [],
                 'before' => ['wallets' => [], 'expenses' => []]];

        // 1. Old wallets: Available / Reserved / Deposited are deposit money and open the new wallet of that state.
        //    "Withdrawn" is where fees were paid from: fee money, not carried into the deposit wallets.
        $wallets = DB::table('visa_wallets')->where('resort_id', $resortId)->get();
        $class = [];
        foreach ($wallets as $w) {
            $name = strtolower(trim((string) $w->WalletName));
            $plan['before']['wallets'][$w->WalletName] = (float) $w->Amt;
            if (($w->Status ?? 'Active') !== 'Active') {
                $class[$w->id] = 'unknown';
                $plan['unclassified'][] = ['visa_wallets', $w->id, "inactive wallet \"{$w->WalletName}\"", (float) $w->Amt];
            } elseif (in_array($name, ['available', 'reserved', 'deposited'], true)) {
                $class[$w->id] = 'deposit';
                $plan['opening'][] = ['state' => $name, 'amount' => (float) $w->Amt, 'source_id' => $w->id];
            } elseif ($name === 'withdrawn') {
                $class[$w->id] = 'fee';
                $plan['fee_wallets'] += (float) $w->Amt;
            } else {
                $class[$w->id] = 'unknown';
                $plan['unclassified'][] = ['visa_wallets', $w->id, "wallet \"{$w->WalletName}\" is not one of Available/Reserved/Deposited/Withdrawn", (float) $w->Amt];
            }
        }

        // 2. Old transfers: report only (the wallet balances above already include them, so they are not re-posted).
        foreach (DB::table('visa_transection_histories')->where('resort_id', $resortId)->get() as $t) {
            $from = $class[$t->from_wallet] ?? null;
            $to = $class[$t->to_wallet] ?? null;
            $kind = null;
            if (stripos((string) $t->comments, 'deposit refund') !== false) {
                $kind = 'refund';
            } elseif ($from === 'deposit' && $to === 'deposit') {
                $kind = 'deposit';
            } elseif ($from === 'deposit' && $to === 'fee') {
                $kind = 'fee';
            }
            if ($kind) {
                $plan['transfers'][$kind]++;
                $plan['transfer_amounts'][$kind] += (float) $t->Amt;
            } else {
                $plan['unclassified'][] = ['visa_transection_histories', $t->id, 'transfer ' . ($from ?? 'none') . ' -> ' . ($to ?? 'none') . ' (' . ($t->comments ?: 'no comment') . ')', (float) $t->Amt];
            }
        }

        // 3. Per-employee totals since joining: report only (the fee rows below are the detail behind them).
        $plan['before']['expenses'] = (array) DB::table('total_expensess_since_joings')->where('resort_id', $resortId)->selectRaw(
            'COALESCE(SUM(Deposit_Amt),0) deposit, COALESCE(SUM(Total_work_permit),0) work_permit, COALESCE(SUM(Total_slot_Payment),0) quota_slot,
             COALESCE(SUM(Total_Work_Permit_Medical_Payment),0) medical, COALESCE(SUM(Total_insurance_Payment),0) insurance, COALESCE(SUM(Total_Visa_Payment),0) visa'
        )->first();

        // 4. Fee rows -> one ledger entry each (MVR; a USD row is converted with DollertoMVR).
        foreach (self::FEE_SOURCES as $table => [$type, $amountCols, $dueCol]) {
            foreach (DB::table($table)->where('resort_id', $resortId)->get() as $row) {
                $raw = null; // first column with an amount > 0, else 0 when a column holds a number (a fee not configured yet)
                foreach ($amountCols as $col) {
                    $v = str_replace(',', '', trim((string) ($row->$col ?? '')));
                    if (is_numeric($v) && ($raw === null || (float) $v > 0)) {
                        $raw = (float) $v;
                        if ($raw > 0) {
                            break;
                        }
                    }
                }
                if ($raw === null || empty($row->employee_id)) {
                    $plan['unclassified'][] = [$table, $row->id, $raw === null ? 'no usable amount' : 'no employee', $row->{$amountCols[0]} ?? null];
                    continue;
                }
                $usd = in_array(strtoupper(trim((string) ($row->Currency ?? 'MVR'))), ['USD', '$', 'DOLLAR'], true);
                $total = round($usd ? $raw * $rate : $raw, 2);
                $plan['ledger'][] = [
                    'resort_id' => $resortId, 'employee_id' => (int) $row->employee_id, 'fee_type' => $type, 'currency' => 'MVR',
                    'total' => $total, 'paid' => strcasecmp((string) $row->Status, 'Paid') === 0 ? $total : 0,
                    'due_date' => $row->$dueCol ?: null, 'source_table' => $table, 'source_id' => $row->id,
                ];
            }
        }
        return $plan;
    }

    private function printReport(int $resortId, array $plan): void
    {
        $mvr = fn ($v) => 'MVR ' . number_format((float) $v, 2);
        $this->info("Resort {$resortId}" . (DepositWallets::enabled($resortId) ? ' (policy on)' : ' (policy off)'));

        $this->line('  BEFORE — old wallets: ' . ($plan['before']['wallets'] ? collect($plan['before']['wallets'])->map(fn ($v, $k) => "{$k} " . $mvr($v))->implode(', ') : 'none'));
        $e = $plan['before']['expenses'];
        $this->line('  BEFORE — totals since joining: deposits ' . $mvr($e['deposit'] ?? 0) . ', work permit ' . $mvr($e['work_permit'] ?? 0)
            . ', quota slot ' . $mvr($e['quota_slot'] ?? 0) . ', medical ' . $mvr($e['medical'] ?? 0) . ', insurance ' . $mvr($e['insurance'] ?? 0) . ', visa ' . $mvr($e['visa'] ?? 0));
        $this->line("  Old transfers: {$plan['transfers']['deposit']} deposit moves (" . $mvr($plan['transfer_amounts']['deposit']) . "), "
            . "{$plan['transfers']['fee']} fee payments from deposit wallets (" . $mvr($plan['transfer_amounts']['fee']) . "), "
            . "{$plan['transfers']['refund']} deposit refunds (" . $mvr($plan['transfer_amounts']['refund']) . ')');

        $opening = collect(DepositWallets::STATES)->mapWithKeys(fn ($s) => [$s => collect($plan['opening'])->where('state', $s)->sum('amount')]);
        $this->line('  AFTER — deposit wallets: ' . $opening->map(fn ($v, $s) => DepositWallets::LABELS[$s] . ' ' . $mvr($v))->implode(', '));
        $this->line('  AFTER — fee money paid out of the old "Withdrawn" wallet (left out of the deposit wallets): ' . $mvr($plan['fee_wallets']));
        $this->line('  Reconciliation — employee deposits on record ' . $mvr($e['deposit'] ?? 0) . ' vs Reserved + Deposited ' . $mvr($opening['reserved'] + $opening['deposited']));

        $ledger = collect($plan['ledger'])->groupBy('fee_type');
        $this->table(['Fee (ledger)', 'Rows', 'Total', 'Paid', 'Balance', 'Counts as liability'],
            collect(DepositWallets::FEE_TYPES)->map(fn ($label, $type) => [
                $label, count($ledger[$type] ?? []), $mvr(collect($ledger[$type] ?? [])->sum('total')), $mvr(collect($ledger[$type] ?? [])->sum('paid')),
                $mvr(collect($ledger[$type] ?? [])->sum('total') - collect($ledger[$type] ?? [])->sum('paid')), $type === 'quota_slot' ? 'no (slot deposit)' : 'yes',
            ])->values()->all());

        if ($plan['unclassified']) {
            $this->warn('  Could not classify ' . count($plan['unclassified']) . ' row(s) — left out, decide by hand:');
            $this->table(['Table', 'Row id', 'Why', 'Amount'], $plan['unclassified']);
        } else {
            $this->line('  Every row classified.');
        }
    }

    private function write(int $resortId, array $plan): void
    {
        DB::transaction(function () use ($resortId, $plan) {
            foreach (DepositWallets::STATES as $state) {
                DB::table('visa_deposit_wallets')->insertOrIgnore(['resort_id' => $resortId, 'state' => $state, 'balance' => 0, 'created_at' => now(), 'updated_at' => now()]);
            }
            foreach ($plan['opening'] as $o) {
                DepositWallets::move($resortId, null, $o['state'], $o['amount'], 'opening_balance', null, 'visa_wallets', $o['source_id']);
            }
            $now = now();
            foreach (array_chunk($plan['ledger'], 500) as $chunk) {
                DB::table('visa_liability_entries')->upsert(
                    array_map(fn ($r) => $r + ['created_at' => $now, 'updated_at' => $now], $chunk),
                    ['source_table', 'source_id'],
                    ['employee_id', 'fee_type', 'currency', 'total', 'paid', 'due_date', 'updated_at']
                );
            }
        });
    }
}

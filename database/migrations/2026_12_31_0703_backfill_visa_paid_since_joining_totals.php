<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Visa audit H10 backfill: total_expensess_since_joings.Total_work_permit / Total_slot_Payment were running totals
 * (scheduled amounts added at sync / renewal, the paid amount added again on payment). They now hold what was
 * actually paid: the sum of the employee's Paid work-permit / slot rows in MVR (USD rows x DollertoMVR), on the
 * employee's first row, 0 on any later row. Same rule as TotalExpensessSinceJoing::syncFeeTotals().
 */
return new class extends Migration
{
    public function up(): void
    {
        $t = 'total_expensess_since_joings';
        if (!Schema::hasTable($t) || !Schema::hasTable('work_permits') || !Schema::hasTable('quota_slot_renewals')) {
            return;
        }
        $rates = Schema::hasTable('resort_site_settings')
            ? DB::table('resort_site_settings')->pluck('DollertoMVR', 'resort_id')->all() : [];
        $paid = function (string $table, int $resortId, int $employeeId) use ($rates): float {
            $rate = (float) ($rates[$resortId] ?? 0) ?: 15.42;
            return round((float) DB::table($table)->where('resort_id', $resortId)->where('employee_id', $employeeId)
                ->where('Status', 'Paid')->get(['Amt', 'Currency'])
                ->sum(fn ($r) => strtoupper(trim((string) ($r->Currency ?: 'MVR'))) === 'MVR' ? (float) $r->Amt : (float) $r->Amt * $rate), 2);
        };

        $groups = DB::table($t)->orderBy('id')->get(['id', 'resort_id', 'employees_id'])
            ->groupBy(fn ($r) => $r->resort_id . '|' . $r->employees_id);
        foreach ($groups as $rows) {
            $first = $rows->first();
            DB::table($t)->where('id', $first->id)->update([
                'Total_work_permit'  => $paid('work_permits', (int) $first->resort_id, (int) $first->employees_id),
                'Total_slot_Payment' => $paid('quota_slot_renewals', (int) $first->resort_id, (int) $first->employees_id),
            ]);
            $rest = $rows->slice(1)->pluck('id')->all();
            if ($rest) {
                DB::table($t)->whereIn('id', $rest)->update(['Total_work_permit' => 0, 'Total_slot_Payment' => 0]);
            }
        }
    }

    public function down(): void
    {
        // Not reversible: the old figures double-counted and cannot be rebuilt.
    }
};

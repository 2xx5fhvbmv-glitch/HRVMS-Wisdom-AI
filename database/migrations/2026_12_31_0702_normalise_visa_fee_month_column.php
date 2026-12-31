<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Visa audit L4: work_permits.Month / quota_slot_renewals.Month held "December 2026", "5" and "05" side by side.
 * The code now always writes the two-digit month; this brings the stored rows to the same format from their own
 * Due_Date. Rows without a Due_Date are left as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['work_permits', 'quota_slot_renewals'] as $table) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'Month') || !Schema::hasColumn($table, 'Due_Date')) {
                continue;
            }
            DB::table($table)
                ->whereNotNull('Due_Date')
                ->where(fn ($q) => $q->whereNull('Month')->orWhereRaw("Month NOT REGEXP '^[0-9]{2}$'"))
                ->update(['Month' => DB::raw("LPAD(MONTH(Due_Date), 2, '0')")]);
        }
    }

    public function down(): void
    {
        // Not reversible: the old mixed text carried no information beyond Due_Date.
    }
};

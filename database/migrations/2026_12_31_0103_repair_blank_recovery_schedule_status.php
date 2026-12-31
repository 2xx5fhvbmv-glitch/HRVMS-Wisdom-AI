<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll audit M9: final settlement wrote status 'Recovered' into payroll_recovery_schedule.status,
 * an enum('Pending','Paid'), so MySQL stored ''. Those instalments were recovered by the settlement: mark them Paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('payroll_recovery_schedule') || !Schema::hasColumn('payroll_recovery_schedule', 'recovered_via')) {
            return;
        }
        DB::table('payroll_recovery_schedule')
            ->where('status', '')
            ->where('recovered_via', 'final_settlement')
            ->update(['status' => 'Paid']);
    }

    public function down(): void
    {
        // Data repair only — '' was never a valid value.
    }
};

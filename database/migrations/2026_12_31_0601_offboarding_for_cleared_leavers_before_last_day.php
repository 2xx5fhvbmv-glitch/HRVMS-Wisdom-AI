<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Audit M6 H2 (rule 9): finishing exit clearance used to set the employee to 'Terminated'
 * at once. They now stay Offboarding until their last working day, when
 * employees:apply-last-working-day makes them Inactive and frees the seat.
 * Leavers already Terminated whose last day has passed are picked up by that daily job
 * (the resignation lookup now includes Completed); this moves the ones whose last day is
 * still ahead back to Offboarding.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('employees') || !Schema::hasTable('employee_resignation')) {
            return;
        }
        DB::table('employees')
            ->where('status', 'Terminated')
            ->whereExists(fn ($q) => $q->from('employee_resignation')
                ->whereColumn('employee_resignation.employee_id', 'employees.id')
                ->where('employee_resignation.status', 'Completed')
                ->whereDate('employee_resignation.last_working_day', '>=', now()->toDateString()))
            ->update(['status' => 'Offboarding']);
    }

    public function down(): void
    {
        // Not reversible: the daily job decides the final status from here on.
    }
};

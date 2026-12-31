<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Audit M6 L1: an exit interview (employee) form was assigned to the HR user who assigned it,
 * so the leaver's mobile submit (which matches assigned_to_id) never found it. Open employee
 * forms now point at the resigning employee; submitted ones are left as history.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('exit_clearance_form_assignments') || !Schema::hasTable('employee_resignation')) {
            return;
        }
        DB::table('exit_clearance_form_assignments as a')
            ->join('employee_resignation as r', function ($j) {
                $j->on('r.id', '=', 'a.emp_resignation_id')->on('r.resort_id', '=', 'a.resort_id');
            })
            ->where('a.assigned_to_type', 'employee')
            ->where('a.status', '!=', 'Completed')
            ->where(fn ($q) => $q->whereNull('a.assigned_to_id')->orWhereColumn('a.assigned_to_id', '!=', 'r.employee_id'))
            ->update(['a.assigned_to_id' => DB::raw('r.employee_id')]);
    }

    public function down(): void
    {
        // Not reversible: the old (wrong) assignee is not recorded.
    }
};

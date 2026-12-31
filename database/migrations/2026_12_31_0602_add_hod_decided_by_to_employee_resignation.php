<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audit M6 H3 (rule 8): who actually decided the HOD step (the HOD, their delegate or
 * the GM standing in), so the same person can never also decide the HR step.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('employee_resignation') && !Schema::hasColumn('employee_resignation', 'hod_decided_by')) {
            Schema::table('employee_resignation', function (Blueprint $table) {
                $table->unsignedBigInteger('hod_decided_by')->nullable()->after('hod_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('employee_resignation', 'hod_decided_by')) {
            Schema::table('employee_resignation', function (Blueprint $table) {
                $table->dropColumn('hod_decided_by');
            });
        }
    }
};

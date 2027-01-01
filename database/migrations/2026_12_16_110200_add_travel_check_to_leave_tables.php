<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W2 expat travel gate: leave_categories.requires_travel_check (backfilled true for annual / vacation / family
 * responsibility categories), employees_leaves.travel_warnings (what LeaveTravelGate found at submission, shown to
 * approvers) and the leave.travel_buffer_days policy (default 30).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('leave_categories', 'requires_travel_check')) {
            Schema::table('leave_categories', function (Blueprint $table) {
                $table->boolean('requires_travel_check')->default(false);
            });
        }
        DB::table('leave_categories')
            ->whereRaw("LOWER(leave_type) LIKE '%annual%' OR LOWER(leave_type) LIKE '%vacation%' OR LOWER(leave_type) LIKE '%family responsibilit%'")
            ->update(['requires_travel_check' => true]);

        if (!Schema::hasColumn('employees_leaves', 'travel_warnings')) {
            Schema::table('employees_leaves', function (Blueprint $table) {
                $table->json('travel_warnings')->nullable();
            });
        }

        $now = now();
        DB::table('policy_definitions')->insertOrIgnore([
            'key' => 'leave.travel_buffer_days', 'module' => 'leave', 'value_type' => 'number', 'default_value' => json_encode(30),
            'description' => 'Days after an expat\'s return from leave that the work permit, visa and passport must stay valid',
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::table('policy_definitions')->where('key', 'leave.travel_buffer_days')->delete();
        Schema::table('employees_leaves', fn (Blueprint $table) => $table->dropColumn('travel_warnings'));
        Schema::table('leave_categories', fn (Blueprint $table) => $table->dropColumn('requires_travel_check'));
    }
};

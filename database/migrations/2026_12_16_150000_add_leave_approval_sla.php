<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A1 leave approval SLA: employees_leaves_status.sla_reminded_at / sla_escalated_at (leave:sla-escalate sends each
 * once per step) and the leave.approval_sla_hours policy for resorts on the legacy chain (default empty = off; a
 * configured chain uses each step's own sla_hours).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('employees_leaves_status', 'sla_reminded_at')) {
            Schema::table('employees_leaves_status', function (Blueprint $table) {
                $table->timestamp('sla_reminded_at')->nullable();
                $table->timestamp('sla_escalated_at')->nullable();
            });
        }

        $now = now();
        DB::table('policy_definitions')->insertOrIgnore([
            'key' => 'leave.approval_sla_hours', 'module' => 'leave', 'value_type' => 'number', 'default_value' => json_encode(null),
            'description' => 'Hours a leave may wait at one approver before a reminder; the same again and the HR head is told. Empty = off. A configured chain uses its own step SLAs',
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::table('policy_definitions')->where('key', 'leave.approval_sla_hours')->delete();
        Schema::table('employees_leaves_status', fn (Blueprint $table) => $table->dropColumn(['sla_reminded_at', 'sla_escalated_at']));
    }
};

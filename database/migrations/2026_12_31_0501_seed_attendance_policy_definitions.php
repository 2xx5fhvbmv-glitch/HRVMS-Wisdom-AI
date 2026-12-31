<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * QA module 5 (N1, rules 1-2): per-organization Time & Attendance settings, read by Common::attendanceSettings()
 * (overtime calculation, the day's hours and payroll). Set them on Settings › Policies.
 */
return new class extends Migration
{
    private const DEFINITIONS = [
        ['attendance.break_included_in_shift', 'attendance', 'bool', true, 'Shift hours include the break (Yes) or are work only with the break on top (No). Overtime, the day\'s hours and payroll all follow this choice'],
        ['attendance.ot_minimum_minutes', 'attendance', 'number', 15, 'Minimum extra minutes before a check-out creates an overtime request. Less extra time than this is not overtime'],
    ];

    public function up(): void
    {
        if (!Schema::hasTable('policy_definitions')) {
            return;
        }
        $now = now();
        DB::table('policy_definitions')->insertOrIgnore(array_map(fn ($d) => [
            'key' => $d[0], 'module' => $d[1], 'value_type' => $d[2], 'default_value' => json_encode($d[3]),
            'description' => $d[4], 'created_at' => $now, 'updated_at' => $now,
        ], self::DEFINITIONS));
    }

    public function down(): void
    {
        if (Schema::hasTable('policy_definitions')) {
            DB::table('policy_definitions')->whereIn('key', array_column(self::DEFINITIONS, 0))->delete();
        }
    }
};

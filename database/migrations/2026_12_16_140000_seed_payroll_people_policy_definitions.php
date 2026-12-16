<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sprint 3 (payroll / people): settings for the attendance cut-off lock, the information-update split
 * and the promotion letter sent on the effective date.
 */
return new class extends Migration
{
    private const DEFINITIONS = [
        ['payroll.attendance_lock_grace_days', 'payroll', 'number', null, 'Optional: lock a cycle\'s attendance and overtime this many days after its payroll cut-off date. Empty (default) = no time-based lock; attendance then locks only once a payroll run covering it is sent for approval or locked'],
        ['people.info_update_sensitive_fields', 'people', 'json', ['first_name', 'middle_name', 'last_name', 'dob', 'passport_number'], 'Profile fields an employee change must wait for HR approval on; any other field from the app applies straight away'],
        ['people.promotion_letter_auto_send', 'people', 'bool', true, 'Email the promotion letter (from the Promotion letter template) automatically when a promotion takes effect'],
    ];

    public function up(): void
    {
        $now = now();
        DB::table('policy_definitions')->insertOrIgnore(array_map(fn ($d) => [
            'key' => $d[0], 'module' => $d[1], 'value_type' => $d[2], 'default_value' => json_encode($d[3]),
            'description' => $d[4], 'created_at' => $now, 'updated_at' => $now,
        ], self::DEFINITIONS));
    }

    public function down(): void
    {
        DB::table('policy_definitions')->whereIn('key', array_column(self::DEFINITIONS, 0))->delete();
    }
};

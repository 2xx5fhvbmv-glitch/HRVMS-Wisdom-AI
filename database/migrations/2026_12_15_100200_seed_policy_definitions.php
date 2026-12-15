<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Policy engine (F1): the rules that were hardcoded until now, with the exact values the code used,
 * so resolving a policy with no override changes nothing.
 */
return new class extends Migration
{
    private const DEFINITIONS = [
        ['payroll.ot_multiplier_normal', 'payroll', 'number', 1.25, 'Overtime rate on a normal day (× hourly pay)'],
        ['payroll.ot_multiplier_friday', 'payroll', 'number', 1.5, 'Overtime rate on a Friday (× hourly pay)'],
        ['payroll.ot_multiplier_holiday', 'payroll', 'number', 1.5, 'Overtime rate on a public holiday or day off (× hourly pay)'],
        ['payroll.ot_hours_per_day', 'payroll', 'number', 8, 'Hours in a day when turning daily pay into hourly pay for overtime'],
        ['payroll.pension_employee_rate', 'payroll', 'number', 7, 'Employee pension contribution, % of salary'],
        ['payroll.pension_employer_rate', 'payroll', 'number', 7, 'Employer pension contribution, % of salary'],
        ['compliance.min_wage_mvr', 'compliance', 'number', 8021, 'Monthly minimum basic salary in MVR'],
        ['compliance.min_wage_usd', 'compliance', 'number', 520, 'Monthly minimum basic salary in USD'],
        ['people.probation_months', 'people', 'number', 3, 'Probation length in months when no end date is set'],
        ['auth.app_only_ranks', 'auth', 'json', [5, 6], 'Ranks that may sign in to the mobile app only, not the web portal'],
        ['people.local_nationality', 'people', 'string', 'Maldivian', 'Nationality that counts as local (everyone else is expat)'],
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

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Wave A (people / onboarding) settings. Defaults keep today's behaviour: no notice-period rule means the last working
 * day the employee picks is kept.
 */
return new class extends Migration
{
    private const DEFINITIONS = [
        ['people.probation_reminder_days', 'people', 'number', 15, 'Remind the manager and HR this many days before an employee\'s probation ends'],
        ['people.notice_period_rules', 'people', 'json', [], 'Notice period by rank and tenure: list of {"ranks": [..] (empty = any rank), "min_tenure_months": n, "days": n}. The most senior matching rule wins and the server sets the last working day = resignation date + days. Empty = keep the date the employee picks'],
        ['onboarding.readiness_checks', 'onboarding', 'json', ['bed', 'pickup', 'documents'], 'What must be in place before HR can release a new hire\'s login credentials: bed, pickup, documents'],
        ['onboarding.required_documents', 'onboarding', 'json', ['expat' => ['passport', 'entry_pass', 'flight_ticket'], 'local' => []], 'Documents a new hire needs before credentials, per track. passport / entry_pass / flight_ticket are checked on the profile and itinerary; any other value is an employee document category'],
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

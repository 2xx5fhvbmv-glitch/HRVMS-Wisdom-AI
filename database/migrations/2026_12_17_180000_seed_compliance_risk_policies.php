<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Wave C 2b: compliance risk score = severity weight × age factor × repeat factor × legal exposure (App\Services\
 * Compliance\RiskScore). The weights and the rule → exposure map are policies a resort can change.
 */
return new class extends Migration
{
    private const DEFINITIONS = [
        ['compliance.risk_severity_weights', 'compliance', 'json', ['Critical' => 10, 'High' => 6, 'Medium' => 3, 'Low' => 1, 'Info' => 1], 'Risk score weight per severity'],
        ['compliance.risk_rule_exposure', 'compliance', 'json', [
            'Expired Visa Documents' => 1.5, 'Minimum Wage' => 1.5, 'Minimum Wage Compliance' => 1.5, 'Payroll Pension Compliance' => 1.5,
            'Pension Deduction Below 7%' => 1.5, 'Service Charge Compliance' => 1.5, 'Payroll EWT Compliance' => 1.5, 'Ministry is not Notified yet' => 1.5,
            'Weekly Working Hours Limit' => 1.25, 'Without Mandatory Break' => 1.25, 'Expat-Local Ratio' => 1.25,
        ], 'Legal exposure multiplier per rule (rules not listed count 1.0)'],
        ['compliance.risk_age_cap_days', 'compliance', 'number', 60, 'Days after which an open issue stops getting riskier with age (age factor 1 → 2)'],
        ['compliance.risk_top_n', 'compliance', 'number', 5, 'How many top-scored issues the weekly "top risks" summary looks at'],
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

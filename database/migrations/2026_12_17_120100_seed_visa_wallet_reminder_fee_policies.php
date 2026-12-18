<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Visa (wave B): the W3 ledger switch, the multi-stage reminder list and the one-place fee overrides.
 * Defaults keep today's behaviour: ledger off, no extra reminder stages, fees from the budget cost rows.
 */
return new class extends Migration
{
    private const DEFINITIONS = [
        ['visa.wallet_ledger_enabled', 'visa', 'bool', false, 'Use the new Work Permit deposit wallets and the visa fee liability ledger (turn on only after the owner signs off the visa:wallet-migration-report)'],
        ['visa.reminder_stages', 'visa', 'json', [], 'Days before a visa document expires to remind HR and the employee, e.g. [90,60,30,15]. Empty (default) = only the single reminder set on Visa > Configuration'],
        ['visa.fee_overrides', 'visa', 'json', [], 'Visa fees set on Visa > Fee configuration, keyed by fee name ({"VISA FEE":{"amount":750,"unit":"MVR"}}). A fee not listed comes from the budget cost rows as before'],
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

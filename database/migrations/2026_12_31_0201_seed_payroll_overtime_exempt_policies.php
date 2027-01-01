<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll QA H1 / rule 7 (product owner): manager and above get no overtime; each organization chooses which ranks
 * that covers and whether their Friday / holiday work is paid 1.5x or earns a replacement day off (the default).
 * Ranks: 1 EXCOM, 2 HOD, 4 MGR, 8 GM, 9 MD, 11 EDHOD. HR (3) and Finance (7) say nothing about seniority, so they
 * are left for the organization to add.
 */
return new class extends Migration
{
    private const DEFINITIONS = [
        ['payroll.ot_exempt_ranks', 'payroll', 'json', [1, 2, 4, 8, 9, 11], 'Ranks that get no overtime pay (manager and above). Rank numbers: 1 EXCOM, 2 HOD, 3 HR, 4 MGR, 5 SUP, 6 Line worker, 7 Finance, 8 GM, 9 MD, 11 Engineering HOD'],
        ['payroll.exempt_holiday_work', 'payroll', 'string', 'day_off', 'Friday / public holiday work by those ranks: "day_off" (a replacement day off, nothing paid in the run) or "pay" (paid at the Friday / holiday rate)'],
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

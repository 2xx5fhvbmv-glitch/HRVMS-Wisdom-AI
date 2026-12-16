<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Policy engine keys for the deterministic Accommodation alerts (inventory, bed buffer, maintenance SLA)
 * and the leave calendar's overlap marker. Resolved per resort (tenant layer) by PolicyResolver.
 */
return new class extends Migration
{
    private const DEFINITIONS = [
        ['accommodation.inventory_inspection_days', 'accommodation', 'number', 90, 'Days between stock counts of an inventory item before HR is reminded to inspect it'],
        ['accommodation.bed_buffer', 'accommodation', 'number', 2, 'Free beds to keep after housing planned arrivals; HR is alerted when fewer remain'],
        ['accommodation.arrival_lookahead_days', 'accommodation', 'number', 30, 'How many days ahead upcoming joiners count as planned arrivals for the bed buffer'],
        ['accommodation.maintenance_sla_hours_high', 'accommodation', 'number', 24, 'Hours a High priority maintenance request may stay open before it is escalated'],
        ['accommodation.maintenance_sla_hours_medium', 'accommodation', 'number', 72, 'Hours a Medium priority maintenance request may stay open before it is escalated'],
        ['accommodation.maintenance_sla_hours_low', 'accommodation', 'number', 168, 'Hours a Low priority maintenance request may stay open before it is escalated'],
        ['calendar.leave_overlap_threshold', 'leave', 'number', 1, 'Leave calendar marks a leave as a conflict when at least this many colleagues in the same department are off at the same time'],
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

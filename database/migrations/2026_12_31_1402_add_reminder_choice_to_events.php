<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module 15 H4 (rule 3): an event reminder is a fixed choice — none, 1h, 1d or 1w before — sent once
 * (reminder_sent_at; cleared when the event moves). The old integer reminder_days (days, never honoured)
 * is kept for older app builds and mapped once: 0 -> none, 1-6 -> 1d, 7+ -> 1w.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('events')) {
            return;
        }
        Schema::table('events', function (Blueprint $table) {
            if (!Schema::hasColumn('events', 'reminder')) {
                $table->string('reminder', 4)->nullable()->after('reminder_days');
            }
            if (!Schema::hasColumn('events', 'reminder_sent_at')) {
                $table->timestamp('reminder_sent_at')->nullable()->after('reminder');
            }
        });
        DB::table('events')->whereNull('reminder')->update(['reminder' => DB::raw(
            "CASE WHEN reminder_days IS NULL OR reminder_days <= 0 THEN 'none' WHEN reminder_days >= 7 THEN '1w' ELSE '1d' END"
        )]);
        // Past events must not fire a reminder when the job first runs.
        DB::table('events')->where('date', '<', now()->toDateString())->whereNull('reminder_sent_at')->update(['reminder_sent_at' => now()]);
    }

    public function down(): void
    {
        if (!Schema::hasTable('events')) {
            return;
        }
        Schema::table('events', function (Blueprint $table) {
            foreach (['reminder_sent_at', 'reminder'] as $col) {
                if (Schema::hasColumn('events', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};

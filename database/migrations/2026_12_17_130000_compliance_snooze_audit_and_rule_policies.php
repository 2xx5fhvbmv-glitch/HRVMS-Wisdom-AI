<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Wave B compliance: snooze (compliances.snoozed_until), an audit trail of every manual action (compliance_events:
 * who / when / why) and the rule thresholds the nightly run used to hardcode, as policies with today's values.
 */
return new class extends Migration
{
    private const DEFINITIONS = [
        ['compliance.weekly_hours_limit', 'compliance', 'number', 48, 'Most normal hours (breaks and approved overtime excluded) an employee may work in one week'],
        ['compliance.max_probation_months', 'compliance', 'number', 3, 'Longest probation period in months before the Extended Probation rule fires'],
        ['compliance.ministry_notify_hours', 'compliance', 'number', 48, 'Hours after a high-severity incident within which the ministry must be notified'],
        ['compliance.senior_hr_min_headcount', 'compliance', 'number', 50, 'Active headcount from which the senior HR post must be held by a local'],
    ];

    public function up(): void
    {
        if (!Schema::hasColumn('compliances', 'snoozed_until')) {
            Schema::table('compliances', function (Blueprint $table) {
                $table->dateTime('snoozed_until')->nullable();
            });
        }
        if (!Schema::hasTable('compliance_events')) {
            Schema::create('compliance_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('resort_id')->index();
                $table->unsignedBigInteger('compliance_id')->index();
                $table->string('action', 20);                       // snoozed | unsnoozed | resolved | dismissed | restored
                $table->string('reason', 255)->nullable();
                $table->dateTime('until')->nullable();              // snooze end
                $table->unsignedBigInteger('acted_by')->nullable(); // resort_admins.id
                $table->timestamp('created_at')->useCurrent();
            });
        }
        $now = now();
        DB::table('policy_definitions')->insertOrIgnore(array_map(fn ($d) => [
            'key' => $d[0], 'module' => $d[1], 'value_type' => $d[2], 'default_value' => json_encode($d[3]),
            'description' => $d[4], 'created_at' => $now, 'updated_at' => $now,
        ], self::DEFINITIONS));
    }

    public function down(): void
    {
        DB::table('policy_definitions')->whereIn('key', array_column(self::DEFINITIONS, 0))->delete();
        Schema::dropIfExists('compliance_events');
        if (Schema::hasColumn('compliances', 'snoozed_until')) {
            Schema::table('compliances', fn (Blueprint $table) => $table->dropColumn('snoozed_until'));
        }
    }
};

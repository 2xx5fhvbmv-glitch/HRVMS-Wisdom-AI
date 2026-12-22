<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Client change requests, phase 1 (2026-12-21):
 *  - resorts.is_hospitality: the clinic step on sick / maternity leave only exists for hospitality clients. Every
 *    existing client is a resort, so the default is 1; the super admin sets it on the client form.
 *  - employee_itineraries.credentials_verified_by/_at: a new hire's login details go out only after an HR manager
 *    clicks Verify & Confirm on the onboarding screen.
 *  - leave.passport_buffer_days policy: how long the passport must stay valid after an expat's return from leave.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('resorts', 'is_hospitality')) {
            Schema::table('resorts', function (Blueprint $table) {
                $table->boolean('is_hospitality')->default(true);
            });
        }
        if (!Schema::hasColumn('employee_itineraries', 'credentials_verified_by')) {
            Schema::table('employee_itineraries', function (Blueprint $table) {
                $table->unsignedBigInteger('credentials_verified_by')->nullable();
                $table->timestamp('credentials_verified_at')->nullable();
            });
        }

        $now = now();
        DB::table('policy_definitions')->insertOrIgnore([
            'key' => 'leave.passport_buffer_days', 'module' => 'leave', 'value_type' => 'number', 'default_value' => json_encode(180),
            'description' => 'Days after an expat\'s return from leave that the passport must stay valid',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('policy_definitions')->where('key', 'leave.travel_buffer_days')
            ->update(['description' => 'Days after an expat\'s return from leave that the work permit and visa must stay valid']);
    }

    public function down(): void
    {
        DB::table('policy_definitions')->where('key', 'leave.passport_buffer_days')->delete();
        Schema::table('employee_itineraries', fn (Blueprint $table) => $table->dropColumn(['credentials_verified_by', 'credentials_verified_at']));
        Schema::table('resorts', fn (Blueprint $table) => $table->dropColumn('is_hospitality'));
    }
};

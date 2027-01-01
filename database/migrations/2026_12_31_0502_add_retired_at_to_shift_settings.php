<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * QA module 5 (H7, rule 9): a shift in use is retired, never deleted — hidden from new rosters, kept for old days.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('shift_settings') && !Schema::hasColumn('shift_settings', 'retired_at')) {
            Schema::table('shift_settings', function (Blueprint $table) {
                $table->timestamp('retired_at')->nullable()->after('TotalHours');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('shift_settings', 'retired_at')) {
            Schema::table('shift_settings', function (Blueprint $table) {
                $table->dropColumn('retired_at');
            });
        }
    }
};

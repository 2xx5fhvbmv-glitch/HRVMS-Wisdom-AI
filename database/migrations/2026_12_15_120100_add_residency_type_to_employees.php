<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * F4: employees.residency_type ('local' | 'expat' | null). Backfill: nationality 'Maldivian' (trimmed, any case) = local,
 * any other non-empty nationality = expat, empty = null. From here on the Employee saving hook keeps it in step with the
 * resort's people.local_nationality policy.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('employees', 'residency_type')) {
            Schema::table('employees', function (Blueprint $table) {
                $table->string('residency_type', 10)->nullable()->after('nationality');
            });
        }
        DB::table('employees')->whereNull('residency_type')->update(['residency_type' => DB::raw(
            "CASE WHEN LOWER(TRIM(nationality)) = 'maldivian' THEN 'local'"
            . " WHEN TRIM(COALESCE(nationality, '')) <> '' THEN 'expat' ELSE NULL END"
        )]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('employees', 'residency_type')) {
            Schema::table('employees', function (Blueprint $table) {
                $table->dropColumn('residency_type');
            });
        }
    }
};

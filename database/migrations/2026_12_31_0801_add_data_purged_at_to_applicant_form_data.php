<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TA audit C1 / rule 5: marks an applicant whose files and personal fields were removed by the daily
 * applicants:purge-data job (the row stays as a stub: name, vacancy, decision, date).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('applicant_form_data') && !Schema::hasColumn('applicant_form_data', 'data_purged_at')) {
            Schema::table('applicant_form_data', function (Blueprint $table) {
                $table->timestamp('data_purged_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('applicant_form_data') && Schema::hasColumn('applicant_form_data', 'data_purged_at')) {
            Schema::table('applicant_form_data', function (Blueprint $table) {
                $table->dropColumn('data_purged_at');
            });
        }
    }
};

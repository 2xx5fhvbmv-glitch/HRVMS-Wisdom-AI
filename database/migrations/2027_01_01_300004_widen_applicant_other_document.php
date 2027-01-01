<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An applicant may upload five "other documents"; their path list was cut at 255 characters (three files), which broke its JSON. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('applicant_form_data', 'other_document') && Schema::getColumnType('applicant_form_data', 'other_document') === 'varchar') {
            Schema::table('applicant_form_data', fn (Blueprint $table) => $table->text('other_document')->nullable()->change());
        }
    }

    public function down(): void
    {
        // Not narrowed back: that would cut stored file lists.
    }
};

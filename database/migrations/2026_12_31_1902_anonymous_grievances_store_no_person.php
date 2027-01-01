<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** N6: an anonymous grievance has no employee at all; its filer keeps a code, of which only the hash is stored. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grivance_submission_models', function (Blueprint $table) {
            $table->integer('Employee_id')->nullable()->change();
            $table->string('case_code_hash', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        // Employee_id stays nullable: anonymous rows have no employee to put back.
        Schema::table('grivance_submission_models', fn (Blueprint $table) => $table->dropColumn('case_code_hash'));
    }
};

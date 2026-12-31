<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Benefit Grid: the Ramadan bonus's own currency (rule 11, payroll audit H4). Most organizations pay it in MVR. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('resort_benifit_grid') && !Schema::hasColumn('resort_benifit_grid', 'ramadan_bonus_currency')) {
            Schema::table('resort_benifit_grid', function (Blueprint $table) {
                $table->string('ramadan_bonus_currency', 3)->default('MVR')->after('ramadan_bonus');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('resort_benifit_grid', 'ramadan_bonus_currency')) {
            Schema::table('resort_benifit_grid', function (Blueprint $table) {
                $table->dropColumn('ramadan_bonus_currency');
            });
        }
    }
};

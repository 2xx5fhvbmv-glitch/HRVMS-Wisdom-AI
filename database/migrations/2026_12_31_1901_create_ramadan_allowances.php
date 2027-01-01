<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * N3: the Ramadan allowance HR confirms in a payroll run or a final settlement.
 * ramadan_allowances = who gets it (one row per employee per Ramadan, enforced by the unique key);
 * ramadan_allowance_confirmations = who confirmed / removed it for a run, with the filter used and who was left out.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('ramadan_allowances')) {
            Schema::create('ramadan_allowances', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('resort_id')->index();
                $t->unsignedBigInteger('employee_id');
                $t->unsignedSmallInteger('hijri_year');
                $t->unsignedBigInteger('payroll_id')->nullable()->index();
                $t->unsignedBigInteger('final_settlement_id')->nullable()->index();
                $t->decimal('amount', 12, 2);
                $t->string('currency', 3);
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamps();
                $t->unique(['employee_id', 'hijri_year'], 'ramadan_allowances_once_per_ramadan');
            });
        }
        if (!Schema::hasTable('ramadan_allowance_confirmations')) {
            Schema::create('ramadan_allowance_confirmations', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('resort_id')->index();
                $t->unsignedBigInteger('payroll_id')->index();
                $t->unsignedSmallInteger('hijri_year');
                $t->json('filters')->nullable();
                $t->json('left_out')->nullable();
                $t->unsignedBigInteger('confirmed_by')->nullable();
                $t->timestamp('confirmed_at')->nullable();
                $t->unsignedBigInteger('removed_by')->nullable();
                $t->timestamp('removed_at')->nullable();
            });
        }
        if (!Schema::hasColumn('final_settlements', 'ramadan_allowance')) {
            Schema::table('final_settlements', fn (Blueprint $t) => $t->decimal('ramadan_allowance', 12, 2)->default(0));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ramadan_allowance_confirmations');
        Schema::dropIfExists('ramadan_allowances');
        if (Schema::hasColumn('final_settlements', 'ramadan_allowance')) {
            Schema::table('final_settlements', fn (Blueprint $t) => $t->dropColumn('ramadan_allowance'));
        }
    }
};

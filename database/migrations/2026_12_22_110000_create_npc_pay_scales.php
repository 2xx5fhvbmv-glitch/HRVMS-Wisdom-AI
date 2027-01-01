<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Client CR item 8: NPC (National Pay Commission) pay framework. HR types the scales in from the
 * Dhivehi NPC documents, with Dhivehi and English labels side by side. Amounts are MVR as written
 * in the documents. Display/compare only — payroll does not read these tables yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('pay_scales')) {
            Schema::create('pay_scales', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('resort_id')->index();
                $table->string('name');
                $table->string('name_dv')->nullable();
                $table->string('source_document')->nullable();
                $table->date('effective_from')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('pay_scale_steps')) {
            Schema::create('pay_scale_steps', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('resort_id')->index();
                $table->unsignedBigInteger('pay_scale_id');
                $table->string('grade', 50);
                $table->unsignedSmallInteger('step');
                $table->string('grade_dv')->nullable();
                $table->decimal('amount_mvr', 12, 2);
                $table->timestamps();
                $table->unique(['pay_scale_id', 'grade', 'step']);
            });
        }

        if (!Schema::hasTable('pay_scale_allowances')) {
            Schema::create('pay_scale_allowances', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('resort_id')->index();
                $table->unsignedBigInteger('pay_scale_id')->index();
                $table->string('name');
                $table->string('name_dv')->nullable();
                $table->string('kind', 10)->default('fixed'); // fixed (MVR) | percent (of the step amount)
                $table->decimal('value', 12, 2);
                $table->timestamps();
            });
        }

        if (!Schema::hasColumn('employees', 'pay_scale_step_id')) {
            Schema::table('employees', function (Blueprint $table) {
                $table->unsignedBigInteger('pay_scale_step_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('employees', 'pay_scale_step_id')) {
            Schema::table('employees', fn (Blueprint $table) => $table->dropColumn('pay_scale_step_id'));
        }
        Schema::dropIfExists('pay_scale_allowances');
        Schema::dropIfExists('pay_scale_steps');
        Schema::dropIfExists('pay_scales');
    }
};

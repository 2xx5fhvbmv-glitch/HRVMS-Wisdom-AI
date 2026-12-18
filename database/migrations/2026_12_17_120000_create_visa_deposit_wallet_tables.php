<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W3 (decision 3, additive only): Work Permit deposit wallets with fixed states, their movements, a visa fee
 * liability ledger (Total / Paid / Balance) and the multi-stage reminder de-dupe log. Nothing reads these until a
 * resort turns on the visa.wallet_ledger_enabled policy; the old visa_wallets / visa_transection_histories rows are
 * never edited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visa_deposit_wallets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id');
            $table->string('state', 20); // available|reserved|deposited|refund_pending
            $table->decimal('balance', 15, 2)->default(0);
            $table->timestamps();
            $table->unique(['resort_id', 'state']);
        });

        Schema::create('visa_deposit_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id')->index();
            $table->unsignedBigInteger('employee_id')->nullable()->index();
            $table->string('from_state', 20)->nullable(); // null = money coming in
            $table->string('to_state', 20)->nullable();   // null = money going out
            $table->decimal('amount', 15, 2);
            $table->string('reason', 40); // opening_balance|hire_reserve|exit_release|...
            $table->string('source_table', 60)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['resort_id', 'reason', 'source_table', 'source_id'], 'visa_dep_mov_source_unique');
        });

        Schema::create('visa_liability_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id')->index();
            $table->unsignedBigInteger('employee_id')->nullable()->index();
            $table->string('fee_type', 20); // work_permit|quota_slot|medical|insurance|visa
            $table->string('currency', 3)->default('MVR');
            $table->decimal('total', 15, 2)->default(0);
            $table->decimal('paid', 15, 2)->default(0);
            $table->date('due_date')->nullable();
            $table->string('source_table', 60)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->timestamps();
            $table->unique(['source_table', 'source_id'], 'visa_liab_source_unique');
        });

        Schema::create('visa_reminder_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id');
            $table->unsignedBigInteger('employee_id');
            $table->string('document', 40);
            $table->date('expiry_date');
            $table->unsignedSmallInteger('stage');
            $table->timestamps();
            $table->unique(['resort_id', 'employee_id', 'document', 'expiry_date', 'stage'], 'visa_reminder_logs_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visa_reminder_logs');
        Schema::dropIfExists('visa_liability_entries');
        Schema::dropIfExists('visa_deposit_movements');
        Schema::dropIfExists('visa_deposit_wallets');
    }
};

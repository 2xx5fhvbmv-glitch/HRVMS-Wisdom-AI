<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Billing (module 6, decision 6: invoices + reminders only, no payment collection). Super-admin data:
 * one subscription per resort (price per active employee + per enabled module), monthly invoices and their lines.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id')->unique();
            $table->string('currency', 3)->default('USD');
            $table->decimal('price_per_employee', 10, 2)->default(0);
            $table->decimal('price_per_module', 10, 2)->default(0);
            $table->unsignedInteger('payment_terms_days')->default(15);
            $table->string('billing_email')->nullable();
            $table->string('status', 10)->default('active');     // active | paused
            $table->timestamps();
        });
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id')->index();
            $table->unsignedBigInteger('subscription_id');
            $table->string('number', 30)->unique();
            $table->date('period_start');
            $table->date('period_end');
            $table->date('issue_date');
            $table->date('due_date');
            $table->string('currency', 3);
            $table->decimal('total', 12, 2);
            $table->string('status', 10)->default('unpaid');     // unpaid | paid | void
            $table->dateTime('paid_at')->nullable();
            $table->string('payment_note')->nullable();
            $table->unsignedBigInteger('marked_paid_by')->nullable(); // admins.id
            $table->dateTime('last_reminder_at')->nullable();
            $table->unsignedInteger('reminder_count')->default(0);
            $table->timestamps();
            $table->unique(['resort_id', 'period_start']);
        });
        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id')->index();
            $table->unsignedBigInteger('invoice_id')->index();
            $table->string('description');
            $table->decimal('quantity', 10, 2);
            $table->decimal('unit_price', 10, 2);
            $table->decimal('amount', 12, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('subscriptions');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Advanced Rules (condition -> action) per resort, stored as data and evaluated by App\Services\Policy\RuleEngine
 * (condition = a FormulaEngine expression over whitelisted fields). automation_rule_runs logs every match (and
 * de-duplicates the daily events).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id')->index();
            $table->string('name', 150);
            $table->string('event', 40);                      // leave_applied | employee_created | document_expiring | attendance_anomaly
            $table->string('condition', 500)->nullable();     // empty = always
            $table->json('actions');
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('priority')->default(100);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index(['resort_id', 'event', 'is_active']);
        });

        Schema::create('automation_rule_runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id');
            $table->unsignedBigInteger('rule_id');
            $table->string('event', 40);
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->string('subject_key', 100);               // what fired it, e.g. leave:123, visa:45:2027-01-31
            $table->json('outcome')->nullable();
            $table->dateTime('created_at');
            $table->index(['rule_id', 'subject_key']);
            $table->index(['resort_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_rule_runs');
        Schema::dropIfExists('automation_rules');
    }
};

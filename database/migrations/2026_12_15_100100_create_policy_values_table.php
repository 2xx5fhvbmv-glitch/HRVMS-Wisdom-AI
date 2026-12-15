<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Policy engine (F1): per-resort overrides of a policy, scoped tenant → employee and effective-dated. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('policy_values')) {
            return;
        }
        Schema::create('policy_values', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id')->index();
            $table->string('policy_key', 120);
            $table->string('scope_type', 20); // tenant|site|division|department|rank|residency|employee
            $table->string('scope_id', 50)->nullable();
            $table->json('value');
            $table->date('effective_from')->nullable();
            $table->date('effective_to')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index(['resort_id', 'policy_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_values');
    }
};

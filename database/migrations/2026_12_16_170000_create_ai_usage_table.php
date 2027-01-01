<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One row per AI call (or AiProcessingCache hit) across every feature — App\Services\Ai\AiUsage; read by the super-admin AI usage report. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_usage')) {
            return;
        }
        Schema::create('ai_usage', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id')->nullable();
            $table->string('feature', 100);
            $table->string('provider', 20);
            $table->string('model')->nullable();
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('completion_tokens')->default(0);
            $table->unsignedInteger('cached_tokens')->default(0);
            $table->decimal('cost_usd', 12, 6)->nullable();
            $table->boolean('cache_hit')->default(false);
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('status', 10)->default('ok');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['resort_id', 'created_at']);
            $table->index('feature');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage');
    }
};

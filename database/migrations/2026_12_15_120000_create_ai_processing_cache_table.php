<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** F7: one AI extraction per (resort, file bytes, purpose) — App\Services\AiProcessingCache. Per resort on purpose: no cross-tenant sharing. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_processing_cache')) {
            return;
        }
        Schema::create('ai_processing_cache', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id');
            $table->char('sha256', 64);
            $table->string('purpose', 100);
            $table->string('model')->nullable();
            $table->longText('result');
            $table->timestamps();
            $table->unique(['resort_id', 'sha256', 'purpose']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_processing_cache');
    }
};

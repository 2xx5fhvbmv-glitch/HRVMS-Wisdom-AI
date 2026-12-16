<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F3: per-resort approval chain for a module (e.g. 'leave'). No row, or
 * mode 'legacy', means the module keeps its built-in rank-based chain.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('approval_chains')) {
            return;
        }
        Schema::create('approval_chains', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id');
            $table->string('module', 50);
            $table->string('mode', 20)->default('legacy'); // legacy|steps
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['resort_id', 'module']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_chains');
    }
};

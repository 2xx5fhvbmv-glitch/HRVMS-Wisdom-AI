<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Decision 7: ranks stay global (1-12), each tenant may rename labels only. Overrides for menu pages
 * (module_pages.id), modules (modules.id) and ranks (rank number). No row = today's label.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('resort_label_overrides', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id');
            $table->string('kind', 10);       // page | module | rank
            $table->unsignedBigInteger('ref');
            $table->string('label', 100);
            $table->timestamps();
            $table->unique(['resort_id', 'kind', 'ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resort_label_overrides');
    }
};

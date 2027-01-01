<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Policy engine (F1): the global list of configurable business rules and their default values. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('policy_definitions')) {
            return;
        }
        Schema::create('policy_definitions', function (Blueprint $table) {
            $table->id();
            $table->string('key', 120)->unique();
            $table->string('module', 50);
            $table->string('value_type', 10); // number|string|bool|json
            $table->json('default_value');
            $table->string('description')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_definitions');
    }
};

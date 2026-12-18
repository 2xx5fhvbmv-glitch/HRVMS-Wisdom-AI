<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wave D audit trail for the policy tools: policy value edits, starter packs, automation rules and label overrides.
 * One row per change with the before / after state.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('policy_tool_audits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id')->index();
            $table->string('actor_type', 15);                 // resort_admin | admin | system
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('entity', 30);                     // policy_value | starter_pack | rule | label
            $table->string('entity_id', 64)->nullable();
            $table->string('action', 20);                     // create | update | delete | apply
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_tool_audits');
    }
};

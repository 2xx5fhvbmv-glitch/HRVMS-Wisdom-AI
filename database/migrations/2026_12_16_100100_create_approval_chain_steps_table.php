<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** F3: ordered steps of an approval chain (used when approval_chains.mode = 'steps'). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('approval_chain_steps')) {
            return;
        }
        Schema::create('approval_chain_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('approval_chain_id')->constrained('approval_chains')->cascadeOnDelete();
            $table->unsignedTinyInteger('step_order');
            // reporting_manager|department_hod|hr_department|gm|finance|position|employee
            $table->string('approver_type', 30);
            $table->unsignedBigInteger('approver_ref')->nullable(); // resort_positions.id or employees.id
            $table->unsignedInteger('sla_hours')->nullable();
            $table->timestamps();
            $table->index(['approval_chain_id', 'step_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_chain_steps');
    }
};

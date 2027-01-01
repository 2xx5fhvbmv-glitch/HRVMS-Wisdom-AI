<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F6 task audit trail: one row per thing that happened to a task (created / assigned / status / comment / completed /
 * cancelled). Written only by App\Services\TaskService::logEvent(). employee_id = the actor (employees.id), null = system.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->unsignedBigInteger('resort_id')->index();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->string('event', 20);
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_events');
    }
};

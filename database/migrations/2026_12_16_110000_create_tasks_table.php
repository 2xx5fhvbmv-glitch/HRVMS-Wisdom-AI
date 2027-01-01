<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F6 task module: one row per piece of work assigned to an employee (employees.id), optionally raised by another
 * module (source_type/source_id, e.g. 'leave' + leave id). App\Services\TaskService is the only writer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('resort_id')->index();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('source_type', 50)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedBigInteger('assigned_to')->index();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->dateTime('due_at')->nullable();
            $table->string('priority', 10)->default('normal');   // low | normal | high | urgent
            $table->string('status', 15)->default('open');       // open | in_progress | done | cancelled
            $table->dateTime('completed_at')->nullable();
            $table->string('proof_path')->nullable();
            $table->date('reminded_on')->nullable();             // tasks:remind: day-before reminder sent
            $table->dateTime('escalated_at')->nullable();        // tasks:remind: overdue creator alert sent
            $table->timestamps();
            $table->index(['resort_id', 'source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tasks');
    }
};

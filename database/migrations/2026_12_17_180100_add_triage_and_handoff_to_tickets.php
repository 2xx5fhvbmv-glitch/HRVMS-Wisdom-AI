<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wave C 2b: ticket triage suggestion (json: category, priority, group, source rule|ai, reason, at) on HR tickets and
 * platform support tickets, HR's chosen priority / group on HR tickets, and the AI-to-human handoff summary (json:
 * question, answered, unresolved, ai) built from an opted-in Wisdom chat transcript.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_tickets', function (Blueprint $table) {
            $table->string('priority', 10)->default('normal');
            $table->string('assignee_group', 40)->nullable();
            $table->json('triage')->nullable();
            $table->mediumText('ai_transcript')->nullable();
            $table->json('ai_handoff_summary')->nullable();
        });
        Schema::table('support', function (Blueprint $table) {
            $table->json('triage')->nullable();
            $table->json('ai_handoff_summary')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('hr_tickets', fn (Blueprint $table) => $table->dropColumn(['priority', 'assignee_group', 'triage', 'ai_transcript', 'ai_handoff_summary']));
        Schema::table('support', fn (Blueprint $table) => $table->dropColumn(['triage', 'ai_handoff_summary']));
    }
};

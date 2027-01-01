<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * N4: every disciplinary action waits for HR and then the approver. The default 'approved' keeps every case that
 * already exists live; only StoreDisciplinary opens a case in a waiting state.
 * N3: when the due-date reminder and the GM escalation were sent, so each goes out once per case.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disciplinary_submits', function (Blueprint $table) {
            $has = fn ($c) => Schema::hasColumn('disciplinary_submits', $c);
            if (!$has('approval_status')) {
                $table->string('approval_status', 20)->default('approved')->index()->comment('awaiting_hr | awaiting_approval | approved | rejected');
            }
            if (!$has('hr_confirmed_by')) $table->unsignedInteger('hr_confirmed_by')->nullable()->comment('resort_admins.id');
            if (!$has('hr_confirmed_at')) $table->timestamp('hr_confirmed_at')->nullable();
            if (!$has('approval_decided_by')) $table->unsignedInteger('approval_decided_by')->nullable()->comment('resort_admins.id');
            if (!$has('approval_decided_at')) $table->timestamp('approval_decided_at')->nullable();
            if (!$has('approval_reason')) $table->text('approval_reason')->nullable();
            if (!$has('due_reminded_at')) $table->timestamp('due_reminded_at')->nullable();
        });
        Schema::table('grivance_submission_models', function (Blueprint $table) {
            if (!Schema::hasColumn('grivance_submission_models', 'due_reminded_at')) $table->timestamp('due_reminded_at')->nullable();
            if (!Schema::hasColumn('grivance_submission_models', 'escalated_at')) $table->timestamp('escalated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('disciplinary_submits', fn (Blueprint $t) => $t->dropColumn(['approval_status', 'hr_confirmed_by',
            'hr_confirmed_at', 'approval_decided_by', 'approval_decided_at', 'approval_reason', 'due_reminded_at']));
        Schema::table('grivance_submission_models', fn (Blueprint $t) => $t->dropColumn(['due_reminded_at', 'escalated_at']));
    }
};

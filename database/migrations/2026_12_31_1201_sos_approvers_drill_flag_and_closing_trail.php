<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SOS audit (consolidated-issues module 13):
 *  - sos_approvers: the people an organization names as SOS approvers (rule 1, C2).
 *  - sos_history.is_drill: a drill stays a drill to the end (rule 4, H4); status keeps the phase only.
 *  - sos_history.escalated_at: when an unanswered alert went to Security staff and the HR head (rule 2, H2).
 *  - sos_history.closed_by / closed_at / closing_note / archived_by: who closed or archived it (rule 6, M1, M9).
 *  - resort_site_settings.sos_escalation_minutes: the escalation delay (rule 2, default 2).
 *  - Backfills: is_drill from the Drill-* statuses; the timeline rows that were inserted with no created_at (M3).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('sos_approvers')) {
            Schema::create('sos_approvers', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('resort_id')->index();
                $table->unsignedBigInteger('employee_id');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->unique(['resort_id', 'employee_id']);
            });
        }

        Schema::table('sos_history', function (Blueprint $table) {
            if (!Schema::hasColumn('sos_history', 'is_drill')) $table->boolean('is_drill')->default(false)->after('status');
            if (!Schema::hasColumn('sos_history', 'escalated_at')) $table->dateTime('escalated_at')->nullable()->after('sos_approved_date');
            if (!Schema::hasColumn('sos_history', 'closed_by')) $table->unsignedBigInteger('closed_by')->nullable()->after('escalated_at');
            if (!Schema::hasColumn('sos_history', 'closed_at')) $table->dateTime('closed_at')->nullable()->after('closed_by');
            if (!Schema::hasColumn('sos_history', 'closing_note')) $table->text('closing_note')->nullable()->after('closed_at');
            if (!Schema::hasColumn('sos_history', 'archived_by')) $table->unsignedBigInteger('archived_by')->nullable()->after('closing_note');
        });

        if (Schema::hasTable('resort_site_settings') && !Schema::hasColumn('resort_site_settings', 'sos_escalation_minutes')) {
            Schema::table('resort_site_settings', function (Blueprint $table) {
                $table->unsignedSmallInteger('sos_escalation_minutes')->nullable();
            });
        }

        DB::table('sos_history')->where('status', 'like', 'Drill-%')->update(['is_drill' => 1]);

        // Timeline rows written by a raw insert never got a time; use the approval time they belong to.
        DB::table('child_sos_history_status as c')
            ->join('sos_history as h', 'h.id', '=', 'c.sos_history_id')
            ->whereNull('c.created_at')
            ->whereNotNull('h.sos_approved_date')
            ->whereNotNull('h.sos_approved_time')
            ->update([
                'c.created_at' => DB::raw("CONCAT(h.sos_approved_date, ' ', h.sos_approved_time)"),
                'c.updated_at' => DB::raw("CONCAT(h.sos_approved_date, ' ', h.sos_approved_time)"),
            ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('sos_approvers');
        Schema::table('sos_history', function (Blueprint $table) {
            foreach (['is_drill', 'escalated_at', 'closed_by', 'closed_at', 'closing_note', 'archived_by'] as $col) {
                if (Schema::hasColumn('sos_history', $col)) $table->dropColumn($col);
            }
        });
        if (Schema::hasColumn('resort_site_settings', 'sos_escalation_minutes')) {
            Schema::table('resort_site_settings', fn (Blueprint $table) => $table->dropColumn('sos_escalation_minutes'));
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reports QA (Module 20):
 *  M2 / rule 5-6 — saved custom reports belong to the person who made them (resort_reports.created_by,
 *                  a resort_admins.id). The old shared reports have no owner, so nobody sees them any more.
 *  M5 / rule 8   — every report download is logged in report_export_logs.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('resort_reports') && !Schema::hasColumn('resort_reports', 'created_by')) {
            Schema::table('resort_reports', function (Blueprint $table) {
                $table->unsignedInteger('created_by')->nullable()->after('resort_id');
                $table->index(['resort_id', 'created_by']);
            });
            // Rule 6: everyone starts fresh. Existing ownerless reports stay in the table with created_by NULL, which
            // ReportController::ownReports() never returns, so they are hidden without destroying anything.
        }

        if (!Schema::hasTable('report_export_logs')) {
            Schema::create('report_export_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('resort_id');
                $table->unsignedInteger('user_id')->nullable();   // resort_admins.id
                $table->string('report_name', 255);
                $table->string('source', 191)->nullable();       // custom:<id> or the predefined controller/report key
                $table->json('filters')->nullable();
                $table->string('format', 10);
                $table->unsignedInteger('row_count')->default(0);
                $table->string('ip', 45)->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['resort_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('report_export_logs');
        if (Schema::hasTable('resort_reports') && Schema::hasColumn('resort_reports', 'created_by')) {
            Schema::table('resort_reports', function (Blueprint $table) {
                $table->dropIndex(['resort_id', 'created_by']);
                $table->dropColumn('created_by');
            });
        }
    }
};

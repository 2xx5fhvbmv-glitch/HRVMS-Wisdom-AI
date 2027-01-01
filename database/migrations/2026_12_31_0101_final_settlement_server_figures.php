<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Final settlement figures are now worked out on the server (payroll audit H17) and frozen on the row:
 * earned salary, overtime, notice charge, employer pension (H6) and the instalments the loan recovery
 * covers (M9). worked_days holds fractions now (half days, part shifts — H16).
 * Also repairs settlements that store() left in 'review' with no approval rows (C1): back to draft so
 * HR can send them for approval.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('final_settlements')) {
            return;
        }
        Schema::table('final_settlements', function (Blueprint $table) {
            foreach (['earned_salary', 'ot_amount', 'notice_period_charge', 'employer_pension'] as $col) {
                if (!Schema::hasColumn('final_settlements', $col)) {
                    $table->decimal($col, 10, 2)->nullable()->after('basic_salary');
                }
            }
            if (!Schema::hasColumn('final_settlements', 'recovery_schedule_ids')) {
                $table->text('recovery_schedule_ids')->nullable()->after('loan_payment');
            }
        });
        if (Schema::hasColumn('final_settlements', 'worked_days')) {
            Schema::table('final_settlements', function (Blueprint $table) {
                $table->decimal('worked_days', 6, 2)->nullable()->change();
            });
        }

        if (Schema::hasTable('final_settlement_approvals')) {
            DB::table('final_settlements as fs')
                ->where('fs.status', 'review')
                ->whereNotExists(fn ($q) => $q->from('final_settlement_approvals as a')->whereColumn('a.final_settlement_id', 'fs.id'))
                ->update(['fs.status' => 'draft']);
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('final_settlements')) {
            return;
        }
        Schema::table('final_settlements', function (Blueprint $table) {
            foreach (['earned_salary', 'ot_amount', 'notice_period_charge', 'employer_pension', 'recovery_schedule_ids'] as $col) {
                if (Schema::hasColumn('final_settlements', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};

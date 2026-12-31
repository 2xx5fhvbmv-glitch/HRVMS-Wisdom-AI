<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Visa audit H9 / rule 2: a wallet balance typed by hand (reconciling with the Xpat portal) is logged in the
 * wallet history: entry_type 'adjustment' with the old and new balance and who made it. Transfers and deposit
 * refunds keep entry_type null (their meaning is unchanged).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('visa_transection_histories')) {
            return;
        }
        Schema::table('visa_transection_histories', function (Blueprint $table) {
            if (!Schema::hasColumn('visa_transection_histories', 'entry_type')) {
                $table->string('entry_type', 20)->nullable()->after('Employee_id');
            }
            if (!Schema::hasColumn('visa_transection_histories', 'old_amount')) {
                $table->decimal('old_amount', 15, 2)->nullable()->after('entry_type');
            }
            if (!Schema::hasColumn('visa_transection_histories', 'new_amount')) {
                $table->decimal('new_amount', 15, 2)->nullable()->after('old_amount');
            }
            if (!Schema::hasColumn('visa_transection_histories', 'created_by')) {
                $table->unsignedBigInteger('created_by')->nullable()->after('new_amount');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('visa_transection_histories')) {
            return;
        }
        Schema::table('visa_transection_histories', function (Blueprint $table) {
            foreach (['created_by', 'new_amount', 'old_amount', 'entry_type'] as $col) {
                if (Schema::hasColumn('visa_transection_histories', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};

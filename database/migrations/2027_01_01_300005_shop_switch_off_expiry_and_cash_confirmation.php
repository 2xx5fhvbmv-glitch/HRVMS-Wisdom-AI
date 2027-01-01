<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shop new features:
 *  N3: a consent request expires after 7 days, can be sent again once (resent_from), and a rejection may carry a reason.
 *  N4: cash the shopkeeper recorded waits in cash_pending until the employee confirms it.
 *  N5: products and shopkeepers are switched off instead of deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['products', 'shopkeepers'] as $name) {
            if (!Schema::hasColumn($name, 'is_active')) {
                Schema::table($name, fn (Blueprint $table) => $table->boolean('is_active')->default(true));
            }
        }

        DB::statement("ALTER TABLE payments MODIFY status ENUM('Consented','Pending Consent','Pending','Paid','Partial Paid','Rejected','Expired') NOT NULL DEFAULT 'Pending Consent'");
        Schema::table('payments', function (Blueprint $table) {
            if (!Schema::hasColumn('payments', 'reject_reason')) {
                $table->string('reject_reason', 500)->nullable()->after('consent_reason');
            }
            if (!Schema::hasColumn('payments', 'resent_from')) {
                $table->unsignedInteger('resent_from')->nullable()->unique()->after('reject_reason');   // unique: one re-send only
            }
            if (!Schema::hasColumn('payments', 'cash_pending')) {
                $table->decimal('cash_pending', 10, 2)->default(0)->after('cash_paid');
            }
        });
    }

    public function down(): void
    {
        DB::table('payments')->where('status', 'Expired')->update(['status' => 'Rejected']);
        DB::statement("ALTER TABLE payments MODIFY status ENUM('Consented','Pending Consent','Pending','Paid','Partial Paid','Rejected') NOT NULL DEFAULT 'Pending Consent'");
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['resent_from']);
            $table->dropColumn(['reject_reason', 'resent_from', 'cash_pending']);
        });
        foreach (['products', 'shopkeepers'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('is_active'));
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Accommodation audit M8 / H7 / M7:
 *  - maintanace_requests.status_before_hold: a held request returns to where it was (rule 2), not always to pending;
 *  - housekeeping_requests.status gains 'Cancelled' (the HOD cancels with a reason, rule 8).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('maintanace_requests') && !Schema::hasColumn('maintanace_requests', 'status_before_hold')) {
            Schema::table('maintanace_requests', function (Blueprint $t) {
                $t->string('status_before_hold', 30)->nullable()->after('hold_until');
            });
        }
        if (Schema::hasTable('housekeeping_requests') && Schema::hasColumn('housekeeping_requests', 'status')) {
            DB::statement("ALTER TABLE housekeeping_requests MODIFY status ENUM('Pending','Accepted','In-Progress','Completed','Not Completed','Cancelled') DEFAULT 'Pending'");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('maintanace_requests') && Schema::hasColumn('maintanace_requests', 'status_before_hold')) {
            Schema::table('maintanace_requests', fn (Blueprint $t) => $t->dropColumn('status_before_hold'));
        }
        if (Schema::hasTable('housekeeping_requests') && Schema::hasColumn('housekeeping_requests', 'status')) {
            DB::table('housekeeping_requests')->where('status', 'Cancelled')->update(['status' => 'Not Completed']);
            DB::statement("ALTER TABLE housekeeping_requests MODIFY status ENUM('Pending','Accepted','In-Progress','Completed','Not Completed') DEFAULT 'Pending'");
        }
    }
};

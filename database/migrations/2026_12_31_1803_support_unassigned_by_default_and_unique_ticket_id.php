<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Support H2 / rule 4: a new ticket starts Unassigned. The column defaulted to admin 1 (who may not
 * exist), so every ticket looked assigned and the Assign button never showed. Default is now NULL,
 * and tickets pointing at an admin that does not exist are cleared so they can be assigned.
 * Support L5: ticket numbers are unique.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('support')) {
            return;
        }
        if (Schema::hasColumn('support', 'assigned_to')) {
            DB::statement('ALTER TABLE support MODIFY assigned_to BIGINT UNSIGNED NULL DEFAULT NULL');
            DB::statement('UPDATE support SET assigned_to = NULL WHERE assigned_to IS NOT NULL AND assigned_to NOT IN (SELECT id FROM admins)');
        }
        if (empty(DB::select("SHOW INDEX FROM support WHERE Key_name = 'support_ticketid_unique'"))) {
            // Give any duplicate ticket number (none expected) a suffix instead of losing the ticket.
            DB::statement("UPDATE support a JOIN support b ON a.ticketID = b.ticketID AND a.id > b.id SET a.ticketID = CONCAT(a.ticketID, '-', a.id)");
            Schema::table('support', fn (Blueprint $t) => $t->unique('ticketID', 'support_ticketid_unique'));
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('support') && !empty(DB::select("SHOW INDEX FROM support WHERE Key_name = 'support_ticketid_unique'"))) {
            Schema::table('support', fn (Blueprint $t) => $t->dropUnique('support_ticketid_unique'));
        }
        // The default stays NULL: restoring "admin 1" would hide the Assign button again.
    }
};

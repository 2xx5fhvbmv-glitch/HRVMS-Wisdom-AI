<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Performance rule 2: a cycle with any submitted review is cancelled, never
 * erased. Adds 'Cancelled' to performance_cycles.status.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('performance_cycles') || !Schema::hasColumn('performance_cycles', 'status')) return;
        DB::statement("ALTER TABLE performance_cycles MODIFY status ENUM('Pending','OnGoing','Close','Cancelled') NOT NULL DEFAULT 'Pending'");
    }

    public function down(): void
    {
        if (!Schema::hasTable('performance_cycles') || !Schema::hasColumn('performance_cycles', 'status')) return;
        DB::table('performance_cycles')->where('status', 'Cancelled')->update(['status' => 'Close']);
        DB::statement("ALTER TABLE performance_cycles MODIFY status ENUM('Pending','OnGoing','Close') NOT NULL DEFAULT 'Pending'");
    }
};

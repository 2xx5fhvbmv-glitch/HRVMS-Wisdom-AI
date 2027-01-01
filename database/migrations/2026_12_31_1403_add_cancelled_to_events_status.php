<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Module 15 M8 (rule 2): an event can be cancelled (hidden from every calendar; the invited are told). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('events') && Schema::hasColumn('events', 'status')) {
            DB::statement("ALTER TABLE `events` MODIFY `status` ENUM('pending','accept','decline','cancelled') NOT NULL DEFAULT 'pending'");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('events') && Schema::hasColumn('events', 'status')) {
            DB::table('events')->where('status', 'cancelled')->update(['status' => 'decline']);
            DB::statement("ALTER TABLE `events` MODIFY `status` ENUM('pending','accept','decline') NOT NULL DEFAULT 'pending'");
        }
    }
};

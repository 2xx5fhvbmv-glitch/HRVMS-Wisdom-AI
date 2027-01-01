<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Some databases have employees.religion as NOT NULL DEFAULT '0', so an employee saved without a religion became
 * "Non-Muslim" and never showed up as missing for the Ramadan allowance. Existing '0' values stay: nobody can tell
 * a default from a real answer. '' (what a rejected value was stored as) becomes NULL.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE employees MODIFY religion ENUM('0','1') NULL DEFAULT NULL COMMENT '0 -> non-muslim, 1 -> muslim, NULL -> not recorded'");
        DB::table('employees')->where('religion', '')->update(['religion' => null]);
    }

    public function down(): void
    {
        // Nothing to undo: going back would turn every missing religion into "Non-Muslim".
    }
};

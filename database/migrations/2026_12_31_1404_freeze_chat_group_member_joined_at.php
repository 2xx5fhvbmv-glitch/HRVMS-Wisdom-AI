<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module 15 H3 (review): a group member now sees only messages since joined_at. MariaDB gave that first timestamp
 * column ON UPDATE CURRENT_TIMESTAMP, so any change to the member row (e.g. the heir promoted to admin when the
 * admin leaves, ChatMemberRemoved) moved joined_at to "now" and hid the whole history from them. Keep the default,
 * drop the on-update.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('chat_group_member') && Schema::hasColumn('chat_group_member', 'joined_at')) {
            DB::statement('ALTER TABLE `chat_group_member` MODIFY `joined_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
        }
    }

    public function down(): void
    {
        // Intentionally left as is: restoring the on-update would bring the bug back.
    }
};

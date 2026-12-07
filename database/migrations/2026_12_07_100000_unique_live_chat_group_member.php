<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * L2 (verify round 2): one live membership row per (chat_group_id, user_id).
 *
 * The table soft-deletes, so a plain unique (chat_group_id, user_id) would refuse re-adding a
 * removed member, and (chat_group_id, user_id, deleted_at) does not help because NULLs never
 * collide in a MySQL/MariaDB unique index. Instead a stored column `live_key` is 1 for a live row
 * and NULL for a soft-deleted one: unique (chat_group_id, user_id, live_key) then allows any
 * number of soft-deleted rows but only one live row.
 *
 * Existing live duplicates: the earliest row is kept (and becomes admin if any duplicate was
 * admin); the later ones are soft-deleted. Already soft-deleted rows are left untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        $dupes = DB::table('chat_group_member')
            ->whereNull('deleted_at')
            ->select('chat_group_id', 'user_id', DB::raw('MIN(id) as keep_id'), DB::raw("MAX(role = 'admin') as any_admin"))
            ->groupBy('chat_group_id', 'user_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($dupes as $d) {
            if ($d->any_admin) {
                DB::table('chat_group_member')->where('id', $d->keep_id)->update(['role' => 'admin']);
            }
            DB::table('chat_group_member')
                ->where('chat_group_id', $d->chat_group_id)
                ->where('user_id', $d->user_id)
                ->whereNull('deleted_at')
                ->where('id', '!=', $d->keep_id)
                ->update(['deleted_at' => now()]);
        }

        if (!Schema::hasColumn('chat_group_member', 'live_key')) {
            Schema::table('chat_group_member', function (Blueprint $table) {
                $table->unsignedTinyInteger('live_key')->nullable()->storedAs('IF(`deleted_at` IS NULL, 1, NULL)');
                $table->unique(['chat_group_id', 'user_id', 'live_key'], 'chat_group_member_live_unique');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('chat_group_member', 'live_key')) {
            Schema::table('chat_group_member', function (Blueprint $table) {
                $table->dropUnique('chat_group_member_live_unique');
                $table->dropColumn('live_key');
            });
        }
    }
};

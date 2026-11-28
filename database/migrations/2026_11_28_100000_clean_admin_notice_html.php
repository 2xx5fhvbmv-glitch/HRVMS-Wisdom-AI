<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Mews\Purifier\Facades\Purifier;

/**
 * Audit run-5 N13: admin notices were stored as typed and rendered as HTML in every
 * resort's notification bell. Clean what is already stored (the parent notifications
 * and their fanned-out 'Admin Notice' rows) the same way the controller now does on save.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('notifications')->select('id', 'name', 'content')->orderBy('id')->chunkById(500, function ($rows) {
            foreach ($rows as $r) {
                $name = strip_tags((string) $r->name);
                $content = Purifier::clean((string) $r->content);
                if ($name !== (string) $r->name || $content !== (string) $r->content) {
                    DB::table('notifications')->where('id', $r->id)->update(['name' => $name, 'content' => $content]);
                }
            }
        });

        DB::table('resort_notifications')->where('module', 'Admin Notice')->select('id', 'type', 'message')->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $r) {
                    $type = strip_tags((string) $r->type);
                    $message = Purifier::clean((string) $r->message);
                    if ($type !== (string) $r->type || $message !== (string) $r->message) {
                        DB::table('resort_notifications')->where('id', $r->id)->update(['type' => $type, 'message' => $message]);
                    }
                }
            });
    }

    public function down(): void
    {
        // Cleaning is one-way; the removed markup was never meant to run.
    }
};

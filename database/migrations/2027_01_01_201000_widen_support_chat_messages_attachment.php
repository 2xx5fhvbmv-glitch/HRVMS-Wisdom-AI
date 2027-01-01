<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Support H6: the file list of one chat message was cut at 191 characters (two or three files), which broke its JSON. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('support_chat_messages', 'attachment') && Schema::getColumnType('support_chat_messages', 'attachment') === 'varchar') {
            Schema::table('support_chat_messages', fn (Blueprint $table) => $table->text('attachment')->nullable()->change());
        }
    }

    public function down(): void
    {
        // Not narrowed back: that would cut stored file lists.
    }
};

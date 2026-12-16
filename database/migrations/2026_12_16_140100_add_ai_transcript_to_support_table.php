<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The user's Wisdom AI chat (role, resort, transcript) at the moment they raised the ticket, so support never asks again. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('support', 'ai_transcript')) {
            Schema::table('support', function (Blueprint $table) {
                $table->longText('ai_transcript')->nullable()->after('description');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('support', 'ai_transcript')) {
            Schema::table('support', function (Blueprint $table) {
                $table->dropColumn('ai_transcript');
            });
        }
    }
};

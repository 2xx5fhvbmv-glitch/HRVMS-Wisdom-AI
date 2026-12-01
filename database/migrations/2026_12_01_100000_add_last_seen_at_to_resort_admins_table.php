<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Chat "last seen": last authenticated request (mobile or web), written by EnsureAccountActive at most once a minute.
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('resort_admins', 'last_seen_at')) {
            Schema::table('resort_admins', function (Blueprint $table) {
                $table->timestamp('last_seen_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('resort_admins', 'last_seen_at')) {
            Schema::table('resort_admins', function (Blueprint $table) {
                $table->dropColumn('last_seen_at');
            });
        }
    }
};

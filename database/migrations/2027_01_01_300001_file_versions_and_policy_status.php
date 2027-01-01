<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** File management H6/N3: an older version keeps its own size. Wisdom AI M6: what happened to each policy file. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('file_versions', 'file_size')) {
            Schema::table('file_versions', fn (Blueprint $t) => $t->string('file_size', 30)->nullable()->after('file_path'));
        }
        if (!Schema::hasColumn('child_file_management', 'policy_status')) {
            Schema::table('child_file_management', function (Blueprint $t) {
                $t->string('policy_status', 20)->nullable();   // indexed | no_text | not_hr | replaced | failed
                $t->string('policy_path', 191)->nullable();    // File_Path that was last sent to Wisdom AI
            });
        }
    }

    public function down(): void
    {
        Schema::table('file_versions', fn (Blueprint $t) => $t->dropColumn('file_size'));
        Schema::table('child_file_management', fn (Blueprint $t) => $t->dropColumn(['policy_status', 'policy_path']));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * File Management H1 (rule 5): the audit log keeps the file's name on the row, so a deleted file's history (file_id
 * becomes NULL on delete) still says what it was. Backfills the rows whose file still exists.
 * M7 (rule 11): folder names are checked per parent — index that lookup.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('audit_logs') && !Schema::hasColumn('audit_logs', 'file_name')) {
            Schema::table('audit_logs', function (Blueprint $table) {
                $table->string('file_name')->nullable()->after('file_path');
            });
        }
        if (Schema::hasTable('audit_logs') && Schema::hasTable('child_file_management')) {
            DB::table('audit_logs as a')
                ->join('child_file_management as c', 'c.id', '=', 'a.file_id')
                ->whereNull('a.file_name')
                ->update(['a.file_name' => DB::raw('c.File_Name')]);
        }
        if (Schema::hasTable('filemangement_systems') && !$this->hasIndex('filemangement_systems', 'fms_resort_parent_name_idx')) {
            Schema::table('filemangement_systems', function (Blueprint $table) {
                $table->index(['resort_id', 'UnderON', 'Folder_Name'], 'fms_resort_parent_name_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('filemangement_systems') && $this->hasIndex('filemangement_systems', 'fms_resort_parent_name_idx')) {
            Schema::table('filemangement_systems', function (Blueprint $table) {
                $table->dropIndex('fms_resort_parent_name_idx');
            });
        }
        if (Schema::hasTable('audit_logs') && Schema::hasColumn('audit_logs', 'file_name')) {
            Schema::table('audit_logs', function (Blueprint $table) {
                $table->dropColumn('file_name');
            });
        }
    }

    private function hasIndex(string $table, string $name): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn ($i) => $i['name'] === $name);
    }
};

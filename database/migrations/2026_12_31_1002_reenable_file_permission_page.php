<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * File Management M4 (rule 8): the File Permission screen is re-enabled for the HR head, who sets which departments
 * and positions may read admin documents. Undoes 2026_05_10_225514_hide_file_manage_permission_submenu.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('module_pages')) {
            DB::table('module_pages')->where('internal_route', 'FileManage.Permission')
                ->update(['status' => 'Active', 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('module_pages')) {
            DB::table('module_pages')->where('internal_route', 'FileManage.Permission')
                ->update(['status' => 'Inactive', 'updated_at' => now()]);
        }
    }
};

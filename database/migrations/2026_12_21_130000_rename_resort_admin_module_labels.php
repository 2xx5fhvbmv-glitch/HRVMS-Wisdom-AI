<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Client CR 6: the product never says "Resort". Super Admin role-permission module labels (admin_modules.name) are
 * display only — access is checked by id (config settings.admin_modules) — so they are renamed in place.
 */
return new class extends Migration
{
    private const MAP = ['Resorts' => 'Organizations', 'Resort Modules' => 'Organization Modules', 'Resort Pages Module' => 'Organization Pages Module'];

    public function up(): void
    {
        foreach (self::MAP as $old => $new) {
            DB::table('admin_modules')->where('name', $old)->update(['name' => $new]);
        }
    }

    public function down(): void
    {
        foreach (self::MAP as $old => $new) {
            DB::table('admin_modules')->where('name', $new)->update(['name' => $old]);
        }
    }
};

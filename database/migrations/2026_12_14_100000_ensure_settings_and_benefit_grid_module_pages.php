<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Verify-4 W1-C: `resort.sitesettings` and `resort.benifitgrid.index` module_pages rows came only from
 * ResortModulePagesSeeder (which truncates the table), so a database migrated without that seeder had no page to
 * gate those routes with. Inserts each row only if it is missing (production already has both: left untouched).
 * Modules are resolved by name, not the seeder's hard-coded ids.
 */
return new class extends Migration
{
    public function up(): void
    {
        $pages = [
            // [internal_route, page_name, module name]
            ['resort.sitesettings', 'Setting', 'Settings'],
            ['resort.benifitgrid.index', 'Benefit Grid', 'Workforce Planning'],
        ];
        foreach ($pages as [$route, $name, $module]) {
            if (DB::table('module_pages')->where('internal_route', $route)->exists()) {
                continue;
            }
            $moduleId = DB::table('modules')->whereRaw('LOWER(TRIM(module_name)) = ?', [strtolower($module)])->value('id');
            if (!$moduleId) {
                Log::warning("2026_12_14_100000: module '{$module}' not found — module_pages row for {$route} NOT inserted.");
                fwrite(STDERR, "WARNING 2026_12_14_100000: module '{$module}' not found — {$route} page not inserted.\n");
                continue;
            }
            DB::table('module_pages')->insert([
                'page_name' => $name, 'Module_Id' => $moduleId, 'internal_route' => $route,
                'TypeOfPage' => 'InsideOfPage', 'type' => 'normal', 'status' => 'Active', 'place_order' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Data repair only: the rows may also have come from the seeder, so they are not removed.
    }
};

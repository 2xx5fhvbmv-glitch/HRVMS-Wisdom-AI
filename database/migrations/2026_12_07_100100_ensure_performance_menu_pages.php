<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Permission-blocking precondition (verify round 2): the Performance menu pages below existed only where
 * database/seeders/PerformanceMenuPagesSeeder.php had been run by hand, and route_permissions entries depend on them.
 * Inserts any row that is missing (same data as the seeder) and gives a newly inserted page the same position
 * permissions as the Performance Dashboard, as the seeder does. Rows that already exist are left alone. Idempotent.
 * The seeder's step 3 (view on My Reviews / Team Reviews for every position) is 2026_12_11_100000, which also covers a
 * database where this migration already ran in its first form.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        // Verify-3 L12: by name, not a hard-coded 7 (a fresh install has no row 7 yet; a drifted database may number it
        // differently). No Performance module = nothing to attach the pages to.
        $moduleId = DB::table('modules')->whereRaw('LOWER(TRIM(module_name)) = ?', ['performance'])->value('id')
            // Verify-4 W1-C: renamed module — the one that owns the Performance dashboard page.
            ?: DB::table('module_pages')->where('internal_route', 'Performance.Hrdashboard')->value('Module_Id');
        if (!$moduleId) {
            // Fresh install (modules are seeded later): nothing to attach to. Say so instead of doing nothing silently.
            \Illuminate\Support\Facades\Log::warning('2026_12_07_100100: no Performance module found (by name or by Performance.Hrdashboard page) — Performance menu pages NOT inserted; run database/seeders/PerformanceMenuPagesSeeder.php after seeding modules.');
            fwrite(STDERR, "WARNING 2026_12_07_100100: no Performance module found — Performance menu pages not inserted.\n");
            return;
        }
        $pages = [
            // [internal_route, page_name, place_order, shown in menu]
            ['Performance.Meeting.scheduled', 'Scheduled Meetings', 4, true],
            ['Performance.Review.mySelf', 'My Reviews', 8, true],
            ['Performance.Review.myTeam', 'Team Reviews', 9, true],
            ['Performance.pip.index', 'Performance Improvement Plan', 10, true],
            ['Performance.pdp.index', 'Professional Development Plan', 11, true],
            ['Performance.employees', 'Employees', 2, true],
            ['Performance.kpi.KpiList', 'KPI List', 3, true],
            ['Performance.kpi.create', 'Create KPI', 0, false],
            ['Performance.bonusConfig', 'Bonus Configuration', 12, true],
        ];

        $inserted = [];
        foreach ($pages as [$route, $name, $order, $inMenu]) {
            if (DB::table('module_pages')->where('internal_route', $route)->exists()) {
                continue;
            }
            if ($inMenu && $order > 0) {
                DB::table('module_pages')->where('Module_Id', $moduleId)->where('TypeOfPage', 'InsideOfMenu')
                    ->where('place_order', '>=', $order)->increment('place_order');
            }
            $inserted[] = DB::table('module_pages')->insertGetId([
                'page_name' => $name, 'Module_Id' => $moduleId, 'internal_route' => $route,
                'TypeOfPage' => 'InsideOfMenu', 'type' => 'normal', 'status' => 'Active',
                'place_order' => $order, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $dashboardPageId = DB::table('module_pages')->where('internal_route', 'Performance.Hrdashboard')->value('id');
        if (!$inserted || !$dashboardPageId) {
            return;
        }
        $pagewise = DB::table('resort_pagewise_permissions')->where('Module_id', $moduleId)->where('page_permission_id', $dashboardPageId)->get();
        $internal = DB::table('resort_interal_pages_permissions')->where('page_id', $dashboardPageId)->get();
        foreach ($inserted as $pageId) {
            foreach ($pagewise->unique('resort_id') as $src) {
                DB::table('resort_pagewise_permissions')->insert([
                    'resort_id' => $src->resort_id, 'Module_id' => $moduleId, 'page_permission_id' => $pageId,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            foreach ($internal as $src) {
                DB::table('resort_interal_pages_permissions')->insert([
                    'resort_id' => $src->resort_id, 'Dept_id' => $src->Dept_id, 'position_id' => $src->position_id,
                    'Permission_id' => $src->Permission_id, 'page_id' => $pageId, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Data repair only: the rows may also have come from the seeder, so they are not removed.
    }
};

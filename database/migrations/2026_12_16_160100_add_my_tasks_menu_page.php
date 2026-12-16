<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * F6: "My Tasks" (resort.tasks.index) as a People › My Tasks menu page. Tasks are self-scoped (TaskController narrows to
 * the user's own / created tasks), so like My Reviews (2026_12_11_100000) it is one of Common::SELF_SERVICE_PAGE_ROUTES:
 * every active position gets the View tick, and new positions get it from ResortPosition::booted.
 * The page is granted to a resort (resort_pagewise_permissions) only where the resort already has the People module —
 * adding a row elsewhere would switch People on for that resort (Common::moduleEnabled reads the same table).
 * Idempotent: the page is found by route, and only missing grants are inserted.
 */
return new class extends Migration
{
    private const ROUTE = 'resort.tasks.index';

    public function up(): void
    {
        $moduleId = DB::table('modules')->whereRaw('LOWER(TRIM(module_name)) = ?', ['people'])->value('id');
        $viewPerm = config('settings.resort_permissions.view');
        if (!$moduleId || !$viewPerm) {
            fwrite(STDERR, "WARNING 2026_12_16_160100: no People module / view permission — My Tasks menu page not added.\n");
            return;
        }
        $now = now();
        $pageId = DB::table('module_pages')->where('internal_route', self::ROUTE)->value('id');
        if (!$pageId) {
            $pageId = DB::table('module_pages')->insertGetId([
                'page_name' => 'My Tasks', 'Module_Id' => $moduleId, 'internal_route' => self::ROUTE, 'TypeOfPage' => 'InsideOfMenu',
                'type' => 'normal', 'status' => 'Active', 'place_order' => 2, 'created_by' => 1, 'modified_by' => 1,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $resortIds = DB::table('resort_pagewise_permissions')->where('Module_id', $moduleId)->distinct()->pluck('resort_id');
        foreach ($resortIds as $resortId) {
            $has = DB::table('resort_pagewise_permissions')->where('resort_id', $resortId)->where('Module_id', $moduleId)
                ->where('page_permission_id', $pageId)->exists();
            if (!$has) {
                DB::table('resort_pagewise_permissions')->insert([
                    'resort_id' => $resortId, 'Module_id' => $moduleId, 'page_permission_id' => $pageId, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        $granted = DB::table('resort_interal_pages_permissions')->where('page_id', $pageId)->where('Permission_id', $viewPerm)
            ->pluck('position_id')->flip();
        $rows = [];
        foreach (DB::table('resort_positions')->where('status', 'active')->get(['id', 'resort_id', 'dept_id']) as $pos) {
            if (!isset($granted[$pos->id])) {
                $rows[] = ['resort_id' => $pos->resort_id, 'Dept_id' => $pos->dept_id, 'position_id' => $pos->id,
                    'Permission_id' => $viewPerm, 'page_id' => $pageId, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('resort_interal_pages_permissions')->insert($chunk);
        }
    }

    public function down(): void
    {
        // Permission data: grants may since have been edited by HR, so none are removed. The page row stays too.
    }
};

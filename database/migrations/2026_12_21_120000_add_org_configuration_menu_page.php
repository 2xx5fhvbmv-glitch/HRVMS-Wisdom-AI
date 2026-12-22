<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Client CR 9: Organization Configuration (divisions, departments, sections, positions — resort.manning.index) gets its
 * own menu entry under People Management instead of living only behind Workforce Planning › Configuration. The old
 * links keep working (same route). Granted to resorts that have the People module, View for positions in HR
 * departments, like other HR set-up pages. Idempotent.
 */
return new class extends Migration
{
    private const ROUTE = 'resort.manning.index';

    public function up(): void
    {
        $moduleId = DB::table('modules')->whereRaw('LOWER(TRIM(module_name)) = ?', ['people'])->value('id');
        $viewPerm = config('settings.resort_permissions.view');
        if (!$moduleId || !$viewPerm) {
            fwrite(STDERR, "WARNING 2026_12_21_120000: no People module / view permission — Organization Configuration menu not added.\n");
            return;
        }
        $now = now();
        $pageId = DB::table('module_pages')->where('internal_route', self::ROUTE)->value('id');
        if (!$pageId) {
            $pageId = DB::table('module_pages')->insertGetId([
                'page_name' => 'Organization Configuration', 'Module_Id' => $moduleId, 'internal_route' => self::ROUTE, 'TypeOfPage' => 'InsideOfMenu',
                'type' => 'normal', 'status' => 'Active', 'place_order' => 19, 'created_by' => 1, 'modified_by' => 1,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        foreach (DB::table('resort_pagewise_permissions')->where('Module_id', $moduleId)->distinct()->pluck('resort_id') as $resortId) {
            if (!DB::table('resort_pagewise_permissions')->where('resort_id', $resortId)->where('page_permission_id', $pageId)->exists()) {
                DB::table('resort_pagewise_permissions')->insert(['resort_id' => $resortId, 'Module_id' => $moduleId,
                    'page_permission_id' => $pageId, 'created_at' => $now, 'updated_at' => $now]);
            }
            $hrDepts = \App\Helpers\Common::hrDepartmentIds($resortId);
            if (!$hrDepts) {
                continue;
            }
            $granted = DB::table('resort_interal_pages_permissions')->where('page_id', $pageId)->where('Permission_id', $viewPerm)
                ->pluck('position_id')->flip();
            $rows = [];
            foreach (DB::table('resort_positions')->where('resort_id', $resortId)->whereIn('dept_id', $hrDepts)->get(['id', 'dept_id']) as $pos) {
                if (!isset($granted[$pos->id])) {
                    $rows[] = ['resort_id' => $resortId, 'Dept_id' => $pos->dept_id, 'position_id' => $pos->id, 'Permission_id' => $viewPerm,
                        'page_id' => $pageId, 'created_at' => $now, 'updated_at' => $now];
                }
            }
            if ($rows) {
                DB::table('resort_interal_pages_permissions')->insert($rows);
            }
        }
    }

    public function down(): void
    {
        // Permission data may since have been edited by HR; nothing is removed.
    }
};

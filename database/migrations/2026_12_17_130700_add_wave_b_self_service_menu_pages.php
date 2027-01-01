<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Wave B menu pages, all self-service (Common::SELF_SERVICE_PAGE_ROUTES — every active position gets View; the
 * controllers scope the data): People › Calendar, Support › HR Tickets, Leave › Travel Requests. Like My Tasks
 * (2026_12_16_160100) a page is granted to a resort only where it already has that module. Idempotent.
 */
return new class extends Migration
{
    private const PAGES = [
        ['resort.calendar.index', 'Calendar', 'people', 3],
        ['resort.hr_tickets.index', 'HR Tickets', 'support', 2],
        ['leave.travel_requests.index', 'Travel Requests', 'leave', 9],
    ];

    public function up(): void
    {
        $viewPerm = config('settings.resort_permissions.view');
        $now = now();
        foreach (self::PAGES as [$route, $name, $module, $order]) {
            $moduleId = DB::table('modules')->whereRaw('LOWER(TRIM(module_name)) = ?', [$module])->value('id');
            if (!$moduleId || !$viewPerm) {
                fwrite(STDERR, "WARNING 2026_12_17_130700: no {$module} module / view permission — {$name} not added.\n");
                continue;
            }
            $pageId = DB::table('module_pages')->where('internal_route', $route)->value('id') ?: DB::table('module_pages')->insertGetId([
                'page_name' => $name, 'Module_Id' => $moduleId, 'internal_route' => $route, 'TypeOfPage' => 'InsideOfMenu',
                'type' => 'normal', 'status' => 'Active', 'place_order' => $order, 'created_by' => 1, 'modified_by' => 1,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach (DB::table('resort_pagewise_permissions')->where('Module_id', $moduleId)->distinct()->pluck('resort_id') as $resortId) {
                $has = DB::table('resort_pagewise_permissions')->where('resort_id', $resortId)->where('Module_id', $moduleId)->where('page_permission_id', $pageId)->exists();
                if (!$has) {
                    DB::table('resort_pagewise_permissions')->insert(['resort_id' => $resortId, 'Module_id' => $moduleId, 'page_permission_id' => $pageId, 'created_at' => $now, 'updated_at' => $now]);
                }
            }
            $granted = DB::table('resort_interal_pages_permissions')->where('page_id', $pageId)->where('Permission_id', $viewPerm)->pluck('position_id')->flip();
            $rows = [];
            foreach (DB::table('resort_positions')->where('status', 'active')->get(['id', 'resort_id', 'dept_id']) as $pos) {
                if (!isset($granted[$pos->id])) {
                    $rows[] = ['resort_id' => $pos->resort_id, 'Dept_id' => $pos->dept_id, 'position_id' => $pos->id, 'Permission_id' => $viewPerm, 'page_id' => $pageId, 'created_at' => $now, 'updated_at' => $now];
                }
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('resort_interal_pages_permissions')->insert($chunk);
            }
        }
    }

    public function down(): void
    {
        // Permission data may since have been edited by HR; nothing is removed.
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Verify-3 L12: My Reviews and Team Reviews are self-scoped pages (each controller narrows to the user's own / own
 * team's reviews), so every active position gets the View tick on them — PerformanceMenuPagesSeeder step 3, ported.
 * Without it, a module_pages row that 2026_12_07_100100 inserted hard-gates those pages (a mapped page is enforced
 * even with enforce_unmapped off) for every position that lacked the Performance Dashboard tick.
 * Pages are found by route (the seeder's hard-coded ids 120/121 do not match every database). Idempotent: only
 * missing grants are inserted, so it is safe on a database where the seeder or the first 12_07 run already ran.
 */
return new class extends Migration
{
    public function up(): void
    {
        $moduleId = DB::table('modules')->whereRaw('LOWER(TRIM(module_name)) = ?', ['performance'])->value('id')
            // Verify-4 W1-C: renamed module — the one that owns the My Reviews page.
            ?: DB::table('module_pages')->where('internal_route', 'Performance.Review.mySelf')->value('Module_Id');
        $viewPerm = config('settings.resort_permissions.view');
        if (!$moduleId || !$viewPerm) {
            \Illuminate\Support\Facades\Log::warning('2026_12_11_100000: no Performance module / view permission found — My Reviews / Team Reviews view NOT granted.');
            fwrite(STDERR, "WARNING 2026_12_11_100000: no Performance module found — My/Team Reviews view not granted.\n");
            return;
        }
        $pageIds = DB::table('module_pages')
            ->whereIn('internal_route', ['Performance.Review.mySelf', 'Performance.Review.myTeam'])
            ->pluck('id');
        if ($pageIds->isEmpty()) {
            return;
        }
        $now = now();
        $positions = DB::table('resort_positions')->where('status', 'active')->get(['id', 'resort_id', 'dept_id']);

        foreach ($pageIds as $pageId) {
            foreach ($positions->pluck('resort_id')->unique() as $resortId) {
                $has = DB::table('resort_pagewise_permissions')->where('resort_id', $resortId)
                    ->where('Module_id', $moduleId)->where('page_permission_id', $pageId)->exists();
                if (!$has) {
                    DB::table('resort_pagewise_permissions')->insert([
                        'resort_id' => $resortId, 'Module_id' => $moduleId, 'page_permission_id' => $pageId,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
            $granted = DB::table('resort_interal_pages_permissions')->where('page_id', $pageId)
                ->where('Permission_id', $viewPerm)->pluck('position_id')->flip();
            $rows = [];
            foreach ($positions as $pos) {
                if (!isset($granted[$pos->id])) {
                    $rows[] = [
                        'resort_id' => $pos->resort_id, 'Dept_id' => $pos->dept_id, 'position_id' => $pos->id,
                        'Permission_id' => $viewPerm, 'page_id' => $pageId, 'created_at' => $now, 'updated_at' => $now,
                    ];
                }
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('resort_interal_pages_permissions')->insert($chunk);
            }
        }
    }

    public function down(): void
    {
        // Permission data repair: grants may also have come from the seeder or from HR, so none are removed.
    }
};

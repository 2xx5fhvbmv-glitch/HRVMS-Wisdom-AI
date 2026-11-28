<?php

use App\Http\Controllers\Admin\PositionController;
use App\Http\Controllers\Admin\RolePermissionController;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Audit run-5 W1: the permission screens used to truncate and rebuild these tables on every
 * page view (a GET). They don't any more, so build them here once — only where they're empty
 * (a live install already has them from those page views; rebuilding would be the same rows).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!DB::table('admin_modules')->exists()) {
            app(RolePermissionController::class)->updatemodule();
        }
        if (!DB::table('resort_modules')->exists()) {
            app(PositionController::class)->updatemodule();
        }
    }

    public function down(): void
    {
    }
};

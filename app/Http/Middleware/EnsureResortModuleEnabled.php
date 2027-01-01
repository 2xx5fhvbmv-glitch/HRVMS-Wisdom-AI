<?php

namespace App\Http\Middleware;

use App\Helpers\Common;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * api.module:<key> — refuses a mobile route when the super admin hasn't given the caller's resort that module
 * (Admin > Resorts > Permissions). <key> is the slug of modules.module_name, see Common::moduleEnabled().
 */
class EnsureResortModuleEnabled
{
    public function handle(Request $request, Closure $next, string $moduleKey)
    {
        $user = Auth::guard('api')->user();
        if ($user && $user->resort_id && !Common::moduleEnabled((int) $user->resort_id, $moduleKey)) {
            return response()->json(['success' => false, 'message' => 'This module is not enabled for your organization.'], 403);
        }
        return $next($request);
    }
}

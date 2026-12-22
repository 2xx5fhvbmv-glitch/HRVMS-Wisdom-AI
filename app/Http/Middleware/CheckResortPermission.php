<?php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Auth;
use App\Models\ModulePages;
use Illuminate\Support\Facades\Route;
use App\Helpers\Common;

class CheckResortPermission
{
    public function handle(Request $request, Closure $next)
    {
        $resortAdmin = Auth::guard('resort-admin')->user();
        $currentRoute = Route::currentRouteName();

        // Client CR 11: a module the super admin switched off is closed to everyone in the resort — reading and writing —
        // including the resort's own super login, which the page checks below let through. The data stays in the database.
        if ($resortAdmin && $resortAdmin->resort_id && ($moduleId = Common::routeModuleId($currentRoute))
            && !in_array($moduleId, Common::enabledModuleIds((int) $resortAdmin->resort_id), true)) {
            abort(403, 'This module is not enabled for your organization.');
        }

        // Allow approvers to access payroll run page with viewonly/resume parameters
        // The controller handles its own access control for approvers
        if ($currentRoute === 'payroll.run' && ($request->has('viewonly') || $request->has('resume'))) {
            return $next($request);
        }

        $check = Common::checkRouteWisePermission($currentRoute, config('settings.resort_permissions.view'));

        // Check if the user is authenticated as a resort admin
        if ($check == false) {
            abort(403, 'Unauthorized access');
        }

        return $next($request);
    }
}

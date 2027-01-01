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

        // Payroll approvers (Finance EXCOM / HR EXCOM / GM) open a run they approve with ?resume={id}&viewonly=1 without
        // the page tick; anyone else still needs it (QA M2-L4). The controller re-checks approver access.
        if ($currentRoute === 'payroll.run' && ($request->has('viewonly') || $request->has('resume'))
            && $this->isApproverOfRun($resortAdmin, $request->input('resume'))) {
            return $next($request);
        }

        $check = Common::checkRouteWisePermission($currentRoute, config('settings.resort_permissions.view'));

        // Check if the user is authenticated as a resort admin
        if ($check == false) {
            abort(403, 'Unauthorized access');
        }

        return $next($request);
    }

    private function isApproverOfRun($resortAdmin, $payrollId): bool
    {
        $employee = $resortAdmin?->GetEmployee;
        if (!$employee || !$payrollId) {
            return false;
        }
        $rp = Common::getEmployeeRankPosition($employee);
        $step = match (true) {
            ($rp['rank'] ?? null) === 'EXCOM' && ($rp['position'] ?? null) === 'Finance' => 1,
            ($rp['rank'] ?? null) === 'EXCOM' && ($rp['position'] ?? null) === 'HR' => 2,
            ($rp['rank'] ?? null) === 'GM' => 3,
            default => null,
        };
        return $step && \App\Models\PayrollApproval::where('resort_id', $resortAdmin->resort_id)
            ->where('payroll_id', $payrollId)->where('step_order', $step)->exists();
    }
}

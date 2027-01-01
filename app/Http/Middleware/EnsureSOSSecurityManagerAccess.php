<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Gate for the SOS approver actions (approve/reject an SOS, dispatch response teams, mark drill vs real,
 * complete an incident, the manager dashboard): the organization's named SOS approvers, the HR head
 * (rule 2 — handleSOSActionWithTeam lets them act once the alert has escalated) and master admin,
 * via Common::isSosApprover(). Was the exact position title "Security Manager" (audit C2).
 */
class EnsureSOSSecurityManagerAccess
{
    public function handle(Request $request, Closure $next)
    {
        $resortAdmin = Auth::guard('api')->user();
        if (!$resortAdmin) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        // SOS rules 1-2 (audit C2): the organization's named SOS approvers, or the HR head; master admin too.
        // Who counts lives in Common::isSosApprover() only, shared with the web side.
        if (\App\Helpers\Common::isSosApprover($resortAdmin)) {
            return $next($request);
        }

        return response()->json(['success' => false, 'message' => 'Forbidden: SOS approvers only'], 403);
    }
}

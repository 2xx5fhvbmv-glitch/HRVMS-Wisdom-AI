<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Auth;
use App\Models\Employee;
use App\Helpers\Common;

/**
 * Per-request status re-check (S4-01 / S4-02).
 *
 * Revoking tokens / logging out at the moment status changes (see
 * Common::revokeAllApiTokens() call sites) only covers the paths that call
 * it today. This middleware is the catch-all: it re-checks the resort admin
 * account, its linked employee, and the resort itself on every request, so
 * a deactivated account is cut off immediately even from a path added later
 * that forgets to call the revoke helper.
 */
class EnsureAccountActive
{
    public const IMPERSONATION_MAX_SECONDS = 3600;   // "log in as resort" ends 60 minutes after it started

    public function handle(Request $request, Closure $next)
    {
        $isApi = $request->is('api/*');
        $guard = $isApi ? 'api' : 'resort-admin';
        $user  = Auth::guard($guard)->user();

        if (!$isApi && $user && $request->hasSession() && $request->session()->has('impersonated_by')) {
            if ($ended = $this->impersonationEnded($request)) {
                return $ended;
            }
        }

        if (!$user || $this->isAllowed($user)) {
            if ($user instanceof \App\Models\ResortAdmin && !($request->hasSession() && $request->session()->has('impersonated_by'))) {
                $this->touchLastSeen($user);
            }
            return $next($request);
        }

        if ($isApi) {
            try {
                Common::revokeAllApiTokens($user);
            } catch (\Exception $e) {
                \Log::warning('EnsureAccountActive: token revoke failed: ' . $e->getMessage());
            }
            return response()->json(['success' => false, 'message' => 'Account is deactivated'], 401);
        }

        Auth::guard('resort-admin')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('resort.loginindex')->with('error', 'Your account is deactivated.');
    }

    /** Chat "last seen": resort_admins.last_seen_at, written at most once a minute per user; never fails the request. */
    private function touchLastSeen($user): void
    {
        try {
            if (\Cache::add('last_seen_at:' . $user->id, 1, 60)) {
                \DB::table('resort_admins')->where('id', $user->id)->update(['last_seen_at' => now()]);
            }
        } catch (\Throwable $e) {
            \Log::warning('EnsureAccountActive: last_seen_at update failed: ' . $e->getMessage());
        }
    }

    /**
     * Audit run-3 §4 (impersonation): a super-admin's "log in as resort" session lives by the admin's rules — it ends
     * when the admin is signed out or deactivated, or after the admin console's 15-minute idle limit — and every
     * change made in it is written to admin_audit_logs under the impersonating admin.
     */
    private function impersonationEnded(Request $request)
    {
        $session = $request->session();
        $admin = Auth::guard('admin')->user();
        $last = $session->get('impersonation_last_activity', now()->getTimestamp());
        // Audit run-4: absolute lifetime too, however active the session stays.
        $started = $session->get('impersonation_started_at', $last);
        // Audit run-5 P14: an MFA reset (admin:2fa-reset) or re-enrolment since sign-in ends the impersonation too.
        $mfaChanged = $admin && $session->has('admin_mfa_stamp') && $session->get('admin_mfa_stamp') !== \App\Http\Middleware\AdminSecurity::mfaStamp($admin);
        if (!$admin || (int) $admin->id !== (int) $session->get('impersonated_by') || $admin->status !== 'active' || $mfaChanged
            || now()->getTimestamp() - $last > \App\Http\Middleware\AdminSecurity::IDLE_SECONDS
            || now()->getTimestamp() - $started > self::IMPERSONATION_MAX_SECONDS) {
            Auth::guard('resort-admin')->logout();
            $session->forget(['impersonated_by', 'impersonation_last_activity', 'impersonation_started_at', \App\Http\Controllers\Resorts\WisdomChatController::SESSION_KEY]);
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => 'The admin session for this organization has ended.'], 401)
                : redirect()->route('admin.loginindex');
        }
        $session->put('impersonation_last_activity', now()->getTimestamp());
        // Audit run-5 P16: every impersonated request is logged, reads included (who looked at what).
        try {
            \DB::table('admin_audit_logs')->insert([
                'admin_id' => $admin->id, 'admin_email' => $admin->email, 'method' => $request->method(),
                'route_name' => 'impersonating:' . ($request->route()?->getName() ?? ''), 'url' => substr($request->fullUrl(), 0, 2048),
                'payload' => '{}', 'status_code' => null, 'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 255), 'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            \Log::warning('impersonation audit log failed: ' . $e->getMessage());
        }
        return null;
    }

    private function isAllowed($user): bool
    {
        if (strtolower($user->status) !== 'active') {
            return false;
        }

        $employee = $user->getEmployee ?? null;
        if ($employee && !in_array($employee->status, Employee::LOGIN_ALLOWED_STATUSES, true)) {
            return false;
        }
        // A staff login whose employee row is deleted (soft-deleted rows don't load) is off (QA M2-M1).
        if (!$employee && ($user->type ?? null) === 'sub') {
            return false;
        }

        // Archived organization: soft-deleted, so ->resort is null (QA M3-C1).
        $resort = $user->resort;
        if (!$resort || strtolower($resort->status) !== 'active') {
            return false;
        }

        return true;
    }
}

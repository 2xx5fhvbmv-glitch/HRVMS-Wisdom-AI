<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Super-admin console guard rails (advisory 2026-09-29), run on every
 * authenticated /admin request after auth:admin:
 *  - F4: deactivated account is cut off mid-session (login check alone left
 *        a live session working until it expired);
 *  - D4: 15-minute idle timeout, tighter than the resort app's session;
 *  - A1: MFA enrolment is mandatory before anything else is reachable;
 *  - F3: every state-changing request is written to admin_audit_logs.
 */
class AdminSecurity
{
    public const IDLE_SECONDS = 900;   // also ends an impersonated resort session (EnsureAccountActive)

    /** Reachable before MFA enrolment: enrolment itself, logout, and the must_change_password flow (ForcePasswordChange runs first). */
    private const ALLOWED_BEFORE_MFA = ['admin.2fa.setup', 'admin.2fa.confirm', 'admin.logout', 'admin.profile', 'admin.changePassword'];

    /** GET routes that change state (legacy): block/active/massremove... by URI, plus these names. Audited like POST/DELETE. */
    private const STATE_CHANGING_GET_URI = '#(^|/)(massremove|mass-remove|block|active|inactive|restore|destroy|delete)(/|$)#';
    private const STATE_CHANGING_GETS = ['endImpersonation', 'admin.logout'];

    private const REDACT = ['password', 'password_confirmation', 'current_password', 'new_password', 'confirm_password', 'code', '_token'];

    public function handle(Request $request, Closure $next)
    {
        $admin = Auth::guard('admin')->user();
        if (!$admin) {
            return $next($request);
        }

        $now = time();
        $last = $request->session()->get('admin_last_activity');
        // Audit run-4: an MFA change since this session signed in (admin:2fa-reset, or a
        // re-enrolment elsewhere) ends it — a session from before a reset must not get to
        // enrol its own authenticator.
        $mfaChanged = $request->session()->has('admin_mfa_stamp') && $request->session()->get('admin_mfa_stamp') !== self::mfaStamp($admin);
        if ($admin->status !== 'active' || ($last && $now - $last > self::IDLE_SECONDS) || $mfaChanged) {
            Auth::guard('admin')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            $msg = $admin->status !== 'active' ? 'Your account is deactivated.'
                : ($mfaChanged ? 'Your two-factor settings changed. Please sign in again.' : 'Signed out after 15 minutes of inactivity.');
            return $request->expectsJson()
                ? response()->json(['success' => false, 'msg' => $msg], 401)
                : redirect()->route('admin.loginindex')->withErrors([$msg]);
        }
        $request->session()->put('admin_last_activity', $now);

        $routeName = $request->route()?->getName();
        if (!$admin->two_factor_confirmed_at && !in_array($routeName, self::ALLOWED_BEFORE_MFA, true)) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'msg' => 'Set up two-factor authentication first.', 'redirect_url' => route('admin.2fa.setup')], 403)
                : redirect()->route('admin.2fa.setup');
        }

        // These GETs carry no CSRF token, so only accept them from this site's own pages (Fetch Metadata, else Referer).
        // HEAD too: Laravel runs a GET route's action for a HEAD request (audit run-3 §4).
        // Audit run-5 P15: the named ones (logout, end impersonation) too — a cross-site <img src> must not sign the admin out.
        $stateGet = in_array($request->method(), ['GET', 'HEAD'], true)
            && (preg_match(self::STATE_CHANGING_GET_URI, (string) $request->route()?->uri()) || in_array($routeName, self::STATE_CHANGING_GETS, true));
        if ($stateGet) {
            $site = $request->header('Sec-Fetch-Site');
            $sameSite = $site ? in_array($site, ['same-origin', 'none'], true)
                : parse_url((string) $request->header('Referer'), PHP_URL_HOST) === $request->getHost();
            abort_unless($sameSite, 403);
        }

        $response = $next($request);

        if (!$request->isMethod('GET') || $stateGet || in_array($routeName, self::STATE_CHANGING_GETS, true)) {
            try {
                DB::table('admin_audit_logs')->insert([
                    'admin_id'    => $admin->id,
                    'admin_email' => $admin->email,
                    'method'      => $request->method(),
                    'route_name'  => $routeName,
                    'url'         => substr($request->fullUrl(), 0, 2048),
                    'payload'     => substr(json_encode(array_filter($request->except(self::REDACT), fn ($k) => !preg_match('/pass|secret|token/i', $k), ARRAY_FILTER_USE_KEY)) ?: '{}', 0, 60000),
                    'status_code' => $response->getStatusCode(),
                    'ip_address'  => $request->ip(),
                    'user_agent'  => substr((string) $request->userAgent(), 0, 255),
                    'created_at'  => now(),
                ]);
            } catch (\Throwable $e) {
                \Log::warning('admin audit log failed: ' . $e->getMessage());
            }
        }

        return $response;
    }

    /** Fingerprint of the account's MFA enrolment, stored in the session at sign-in / enrolment. */
    public static function mfaStamp($admin): string
    {
        return (string) $admin->two_factor_confirmed_at;
    }
}

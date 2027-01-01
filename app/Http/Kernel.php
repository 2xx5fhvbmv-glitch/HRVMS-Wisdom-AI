<?php

namespace App\Http;

use Illuminate\Foundation\Http\Kernel as HttpKernel;

class Kernel extends HttpKernel
{
    /**
     * The application's global HTTP middleware stack.
     *
     * These middleware are run during every request to your application.
     *
     * @var array<int, class-string|string>
     */
    protected $middleware = [
        // \App\Http\Middleware\TrustHosts::class,
        \App\Http\Middleware\TrustProxies::class,
        \Illuminate\Http\Middleware\HandleCors::class,
        \App\Http\Middleware\PreventRequestsDuringMaintenance::class,
        // Oversized posts get a clear 413 instead of arriving as an empty request.
        \Illuminate\Foundation\Http\Middleware\ValidatePostSize::class,
        \App\Http\Middleware\TrimStrings::class,
        \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
        \App\Http\Middleware\SecurityHeaders::class,
        // The session starts here, ONCE, before routing: ~190 controllers read Auth::guard(...)->user() in __construct,
        // and Laravel builds the controller before the route's group middleware runs. It must not ALSO be in the
        // 'web'/'api' groups (audit run-3): running it twice saved the session twice per request — the id changed every
        // request, an old id kept working after logout and flash data was lost. EncryptCookies comes first so the
        // session cookie is encrypted on the way out.
        \App\Http\Middleware\EncryptCookies::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Illuminate\Session\Middleware\StartSession::class,
    ];

    /**
     * The application's route middleware groups.
     *
     * @var array<string, array<int, class-string|string>>
     */
    protected $middlewareGroups = [
        'web' => [
            // EncryptCookies / AddQueuedCookiesToResponse / StartSession are global (see $middleware above).
            \Illuminate\Session\Middleware\AuthenticateSession::class, // a password change ends the account's other sessions
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \App\Http\Middleware\VerifyCsrfToken::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
        ],

        'api' => [
            // \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
           // 'throttle:api',
            // StartSession is global (see $middleware above).
            // Single shared bucket across the ENTIRE mobile API surface —
            // every screen's calls count against the same counter, not
            // just the one that happens to trip it. A single data-dense
            // screen load (onboarding acknowledgement's several
            // view-files calls, a dashboard firing off multiple aggregate
            // endpoints at once, pull-to-refresh) burns through 60/min
            // fast. Raised to 180/min; still a real ceiling, just sized
            // for how this app's screens actually behave.
            //
            // 'throttle:180,1' keyed on $request->ip() (it ran before any
            // auth middleware, so no user was resolved yet) — every
            // employee on the same resort's shared/NAT'd WiFi drew from ONE
            // bucket collectively. Named limiter below keys by the
            // authenticated employee instead (see RouteServiceProvider).
            \App\Http\Middleware\LogSlowApiRequests::class, // slow-api-*.log: routes over SLOW_API_MS, with query counts
            'throttle:mobile-api',
            \App\Http\Middleware\ApiResultKeys::class,   // every JSON answer carries both `success` and `status` (mobile QA #18)
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
        ],
    ];

    /**
     * The application's route middleware.
     *
     * These middleware may be assigned to groups or used individually.
     *
     * @var array<string, class-string|string>
     */
    protected $routeMiddleware = [
        'auth' => \App\Http\Middleware\Authenticate::class,
        'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
        'cache.headers' => \Illuminate\Http\Middleware\SetCacheHeaders::class,
        'can' => \Illuminate\Auth\Middleware\Authorize::class,
        'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
        'password.confirm' => \Illuminate\Auth\Middleware\RequirePassword::class,
        'signed' => \Illuminate\Routing\Middleware\ValidateSignature::class,
        'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
        'verified' => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
        'forcePasswordChange' => \App\Http\Middleware\ForcePasswordChange::class,
        'revalidate' => \App\Http\Middleware\RevalidateBackHistory::class,
        'hasModuleAccess' => \App\Http\Middleware\CheckAdminModuleAccess::class,
        'admin.security' => \App\Http\Middleware\AdminSecurity::class,
        'admin.reauth' => \App\Http\Middleware\AdminReauth::class,
        'redirectIfNotCorrect.dashboard' => \App\Http\Middleware\RedirectIfNotCorrectDashboard::class,
        'checkResortPermission' => \App\Http\Middleware\CheckResortPermission::class,
        'applyResortSmtp' => \App\Http\Middleware\ApplyResortSmtpConfig::class,
        'account.active' => \App\Http\Middleware\EnsureAccountActive::class,


        // Add rank-check middleware here
        'check.rank' => \App\Http\Middleware\CheckUserRankForAPI::class,
        'clinic.manager' => \App\Http\Middleware\EnsureClinicManagerAccess::class,
        'clinic.capability' => \App\Http\Middleware\EnsureClinicCapability::class,
        'ld.manager' => \App\Http\Middleware\EnsureLDManagerAccess::class,
        'sos.manager' => \App\Http\Middleware\EnsureSOSSecurityManagerAccess::class,
        'sos.security' => \App\Http\Middleware\EnsureSOSSecurityStaffAccess::class,
        'log.old.url' => \App\Http\Middleware\LogOldApiUrl::class,
        // Same class as sos.manager (Security Manager is one real-world
        // role used by both the SOS and Island Pass/Boarding Pass modules)
        // — a second, module-neutral alias so a boarding-pass route doesn't
        // read as gated by "sos.manager".
        'security.manager' => \App\Http\Middleware\EnsureSOSSecurityManagerAccess::class,
        'payroll.access' => \App\Http\Middleware\EnsurePayrollAccess::class,
        'visa.access' => \App\Http\Middleware\EnsureVisaAccess::class,
        'visa.write' => \App\Http\Middleware\EnsureVisaWriteAccess::class,
        'accommodation.hr' => \App\Http\Middleware\EnsureAccommodationHRAccess::class,
        'api.module' => \App\Http\Middleware\EnsureResortModuleEnabled::class,



    ];
}



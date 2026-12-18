<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use App\Services\RazorpayService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Pagination\Paginator;
use Carbon\Carbon;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {

        $this->app->singleton(RazorpayService::class, function ($app) {
            return new RazorpayService();
        });

        // On-prem adapter: mobile push driver (PUSH_DRIVER=fcm default | null | log). bind, not singleton, so a config change applies.
        $this->app->bind(\App\Services\Push\PushSender::class, fn () => in_array(config('services.push.driver', 'fcm'), ['null', 'log'], true)
            ? new \App\Services\Push\NullPushSender()
            : new \App\Services\Push\FcmPushSender());
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        Paginator::useBootstrap();

        // Demo ENV: the demo resort's email only ever reaches the demo inbox (no-op unless DEMO_MODE).
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, [\App\Support\Demo\DemoMail::class, 'redirect']);
        \Illuminate\Support\Facades\Queue::before(fn () => \App\Support\Demo\DemoMail::reset());
        // Per-request memos (PolicyResolver, once() in Common::moduleEnabled) must not outlive a job in a long-running worker.
        \Illuminate\Support\Facades\Queue::before(function () {
            \App\Services\Policy\PolicyResolver::flush();
            \Illuminate\Support\Once::flush();
        });
        // AuthenticateSession keys the stored password hash by guard, not user: drop it on every login so a new user in
        // the same session (re-login, switching impersonated resort) isn't compared with the previous user's hash.
        // Also drop the Wisdom chat history, so a new user never continues the previous user's conversation (L4).
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, fn ($e) => session()->forget(['password_hash_' . $e->guard, \App\Http\Controllers\Resorts\WisdomChatController::SESSION_KEY]));
        Schema::defaultStringLength(191);

        // Leader master dashboard: adds $leader (and GM's missing cards) without touching the
        // controller's own variables — LeaderDashboard only fills keys the controller didn't pass.
        \Illuminate\Support\Facades\View::composer('resorts.master-dashboard.leaderdashboard', function ($view) {
            if ($dashboard = \App\Services\LeaderDashboard::forCurrentUser()) {
                $view->with($dashboard->viewData($view->getData()));
            }
        });

        // Mobile personal access tokens defaulted to Passport's 1-year
        // lifetime (S4-04). Product-owner decision 2026-09-26: Option A,
        // 90 days — staff re-enter their password every 90 days.
        \Laravel\Passport\Passport::personalAccessTokensExpireIn(now()->addDays(90));

        // Audit log for the Employment tab. Without this observer the
        // change log only captured edits made through
        // EmployeeController::updateEmploymentData; updates from the
        // Promotion / Salary Increment / Exit Clearance / Activate
        // flows all bypassed it. The observer compares old vs new on
        // every Employee::updated and writes one log row per tracked
        // column that genuinely changed.
        \App\Models\Employee::observe(\App\Observers\EmployeeEmploymentAuditObserver::class);

        // Most timestamp models in this project (PublicHoliday,
        // ResortNotification, Incidents, Announcement, etc.) define
        // getCreatedAtAttribute / getUpdatedAtAttribute accessors that
        // FORMAT the value into the resort's display format
        // (e.g. "27/11/2025 21:49" — d/m/Y H:i). Carbon::parse can't read
        // d/m/Y, so blade code that does `Carbon::parse($x->created_at)`
        // crashes the entire view.
        //
        // `Carbon::flexible($value)` accepts:
        //   - an existing Carbon instance (returned as-is)
        //   - a raw DB timestamp ("Y-m-d H:i:s")
        //   - a formatted string in any of the common display formats
        // and falls back gracefully to "now()" rather than throwing.
        if (!Carbon::hasMacro('flexible')) {
            Carbon::macro('flexible', function ($value) {
                if ($value instanceof \DateTimeInterface) {
                    return Carbon::instance($value);
                }
                if ($value === null || $value === '') {
                    return null;
                }
                $value = (string) $value;

                // Cheap path: native Carbon::parse handles ISO/Y-m-d/etc.
                try {
                    return Carbon::parse($value);
                } catch (\Throwable $e) {
                    // fall through to format-by-format attempts below
                }

                // Formats observed in the codebase's accessor output.
                $formats = [
                    'd/m/Y H:i',
                    'd/m/Y H:i:s',
                    'd/m/Y h:i A',
                    'd/m/Y g:i A',
                    'd-m-Y H:i',
                    'd-m-Y h:i A',
                    'd/m/Y',
                    'd-m-Y',
                    'd M Y H:i',
                    'd M Y',
                    'm/d/Y H:i',
                    'm/d/Y',
                ];
                foreach ($formats as $fmt) {
                    try {
                        $c = Carbon::createFromFormat($fmt, $value);
                        if ($c) return $c;
                    } catch (\Throwable $e) {
                        // try next format
                    }
                }
                \Illuminate\Support\Facades\Log::warning("Carbon::flexible could not parse '{$value}'");
                return null;
            });
        }

    }
}

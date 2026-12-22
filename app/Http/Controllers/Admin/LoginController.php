<?php
namespace App\Http\Controllers\Admin;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Foundation\Auth\AuthenticatesUsers;
use DB;
use BrowserDetect;
use Route;
use App\Models\Resort;
use App\Models\ResortAdmin;
use App\Models\Admin;
use App\Helpers\Common;

class LoginController extends Controller
{
  /**
   * A fixed, valid bcrypt hash of a random string — never a real
   * password. Used as the Hash::check() target when no account exists, so
   * an unknown-email login costs the same CPU time as a real-account
   * wrong-password check (timing-based enumeration fix).
   */
  private const INVALID_CREDENTIALS_HASH = '$2y$10$wJ8k1Qm5X0aG5s3fV1jvbeYyq3H2W1rY7Z9nQxT4uK6oL2mN8pS1e';

  public function logout(Request $request)
  {
    Auth::guard('admin')->logout();
    $request->session()->invalidate(); // also ends a resort impersonation started from this session
    $request->session()->regenerateToken();
    return redirect()->route('admin.loginindex');
  }

  public function login(Request $request)
  {

    try {
      $admin = Admin::where('email', $request->email)->first();

      // Enumeration fix: account-active check used to run BEFORE the
      // password check, so a wrong password on a real email still leaked
      // "Account is deactivated" without ever proving the caller knew the
      // password. Password is now checked first, and an unknown email runs
      // a dummy hash so response time doesn't distinguish "no such
      // account" from "wrong password".
      // Hash::check() must run unconditionally — `!$x || !Hash::check()`
      // short-circuits on null $x, so the dummy hash above was never
      // actually reached and timing kept leaking which branch ran.
      $passwordValid = Hash::check(is_string($request->password) ? $request->password : '', $admin->password ?? self::INVALID_CREDENTIALS_HASH);

      // Lockout (S8 helpers shared with the resort portal): a locked account
      // is refused even with the right password. Same generic message as a
      // wrong password so the lock doesn't confirm the email exists — the
      // owner learns about the lock from the alert email instead.
      if ($admin && Common::isAccountLocked($admin)) {
        Common::logLoginAttempt('admin', $request->email, false, $request);
        $response['success'] = false;
        $response['msg'] = 'Invalid email or password.';
        return response()->json($response);
      }
      if (!$admin || !$passwordValid) {
        Common::logLoginAttempt('admin', $request->email, false, $request);
        if ($admin) {
          Common::registerFailedLogin($admin);
        }
        $response['success'] = false;
        $response['msg'] = 'Invalid email or password.';
        return response()->json($response);
      }

      if( $admin->status == "inactive")
      {
        $response['success'] = false;
        $response['msg'] = 'Account is deactivated';
        return response()->json($response);
      }

      // MFA (decision A1): an enrolled account only gets a pending marker
      // here — the guard login happens after TwoFactorController::verify().
      if ($admin->two_factor_confirmed_at) {
        $request->session()->regenerate();
        $request->session()->put('admin_2fa_pending', ['id' => $admin->id, 'at' => time()]);
        $response['success'] = true;
        $response['msg'] = 'Enter your authenticator code.';
        $response['redirect_url'] = route('admin.2fa.challenge');
        return response()->json($response);
      }

      // Only now, or after verify()/passkey login: resetting the counter at the password step let MFA guesses go on forever.
      Common::registerSuccessfulLogin($admin);
      self::completeLogin($request, $admin);

      // Security hardening (S4): a freshly-created admin account is
      // flagged must_change_password — the credential email sent that
      // password in plaintext, so force a change before the dashboard.
      if ($admin->must_change_password) {
        $response['success'] = true;
        $response['msg'] = 'Please set a new password before continuing.';
        $response['must_change_password'] = true;
        $response['redirect_url'] = route('admin.profile');
        return response()->json($response);
      }

      // Not enrolled yet: AdminSecurity middleware forces enrolment next.
      $response['success'] = true;
      $response['msg'] = 'Logged in';
      $response['redirect_url'] = route('admin.dashboard');
      return response()->json($response);
    } catch( \Exception $e ) {
      \Log::emergency( "File: ".$e->getFile() );
      \Log::emergency( "Line: ".$e->getLine() );
      \Log::emergency( "Message: ".$e->getMessage() );

      $response['success'] = false;
      $response['msg'] = 'An error occurred. Please try again later.';
      return response()->json($response);
    }
  }

  /**
   * Final step of every admin sign-in (password-only for not-yet-enrolled
   * accounts, or after the MFA challenge). Remember-me is deliberately never
   * set for this guard — a long-lived cookie would outlive the idle timeout.
   */
  public static function completeLogin(Request $request, Admin $admin): void
  {
    Auth::guard('admin')->login($admin, false);
    $request->session()->regenerate();
    $request->session()->put('admin_last_activity', time());
    $request->session()->put('admin_mfa_stamp', \App\Http\Middleware\AdminSecurity::mfaStamp($admin));

    // Decision E2: alert when this account signs in from an IP it has never
    // successfully used before. Checked before logging this attempt.
    $knownIp = DB::table('login_attempts')->where('portal', 'admin')->where('identifier', $admin->email)
      ->where('successful', true)->where('ip_address', $request->ip())->exists();
    Common::logLoginAttempt('admin', $admin->email, true, $request);
    if (!$knownIp) {
      Common::alertSuperAdmins($admin, 'Super-admin login from a new IP', $admin->email . ' signed in to the super-admin console from a new IP address: ' . $request->ip() . ' (' . substr((string) $request->userAgent(), 0, 150) . ') at ' . now()->toDateTimeString() . ' (' . config('app.timezone') . '). If this wasn\'t you, deactivate the account and rotate its password and MFA immediately.');
    }
  }

  public function showLoginForm()
  {
    if (Auth::guard('admin')->check()) {
      return redirect()->route('admin.dashboard');
    }
    return view('admin.auth.login');
  }

  public function permissionDenied()
  {
    $page_title = 'Permission Deny';
    $page_header = 'Permission Denied';

    return view('admin.permission_deny')->with(compact('page_title', 'page_header'));
  }

  /** Ends a "log in as resort" session started from this admin session; the admin stays signed in. */
  public function endImpersonation(Request $request)
  {
    if (session()->has('impersonated_by')) {
      Auth::guard('resort-admin')->logout();
      session()->forget(['impersonated_by', 'impersonation_last_activity', 'impersonation_started_at', \App\Http\Controllers\Resorts\WisdomChatController::SESSION_KEY]);
    }
    return redirect()->route('admin.resorts.index');
  }

  public function AdminToResort(Request $request)
  {
      abort_unless(Common::hasPermission(config('settings.admin_modules.resorts'), config('settings.permissions.edit')), 403);
      $resort_id = $request->resort_id;
      try {
        // Find active resort admin
        // Audit run-5 P16: the resort's own active master admin, never an arbitrary first row (could be any employee login).
        $resortAdmin = ResortAdmin::where('resort_id', $resort_id)
            ->where('is_master_admin', 1)
            ->whereIn('status', ['active', 'Active'])
            ->orderBy('id')
            ->whereHas('resort', function ($query) {
                $query->where('status', 'Active')
                      ->whereNull('deleted_at');
            })
            ->first();

        if (!$resortAdmin) {
            return response()->json([
                'success' => false,
                'msg' => 'Organization admin not found or Organization is In-Active right now'
            ]);
        }

        // Check if resort admin can be impersonated
        if (isset($resortAdmin->resort_id))
        {
          Auth::guard('resort-admin')->login($resortAdmin);
          if (Auth::guard('resort-admin')->check())
          {
            // Store original admin ID as the impersonator
            session(['impersonated_by' => Auth::guard('admin')->id(), 'impersonation_last_activity' => now()->getTimestamp(), 'impersonation_started_at' => now()->getTimestamp()]);
            // Determine redirect URL based on the impersonated user's role
            $role = $resortAdmin->GetEmployee->rank ?? null;
            $rankConfig = config('settings.Position_Rank');
            $availableRank = array_key_exists($role, $rankConfig) ? $rankConfig[$role] : '';
            // Set default dashboard route based on rank
            $redirectRoute = 'resort.workforceplan.dashboard'; // Default
            if ($availableRank === 'HOD') {
              $redirectRoute = 'resort.workforceplan.hoddashboard';
            } elseif ($availableRank === 'HR') {
              $redirectRoute = 'resort.workforceplan.dashboard';
            } elseif ($availableRank === 'Admin') {
              $redirectRoute = 'resort.workforceplan.admindashboard';
            }
            return response()->json([
              'success' => true,
              'msg' => 'Logged in',
              'redirect_url' => route($redirectRoute)
            ]);
          } 
          else {
            return response()->json([
                'success' => false,
                'msg' => 'Failed to impersonate user',
            ]);
          }
        }
        return response()->json([
          'success' => false,
          'msg' => 'Oops, something went wrong'
        ]);
      } catch (\Exception $e) {
        \Log::emergency("File: " . $e->getFile());
        \Log::emergency("Line: " . $e->getLine());
        \Log::emergency("Message: " . $e->getMessage());

        return response()->json([
            'success' => false,
            'msg' => 'An error occurred. Please try again later.',
        ]);
      }
  }

}
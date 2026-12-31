<?php

namespace App\Http\Controllers\Resorts;


use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Http\Request;
use Illuminate\Foundation\Auth\SendsPasswordResetEmails;
use App\Models\ResortAdmin;
use App\Models\Settings;
class ResortforgotPasswordController extends Controller
{
    use SendsPasswordResetEmails;

    public function __construct()
    {
    }

    public function requestPassword()
    {
      return view('resorts.auth.request-password', ['settings' => Settings::first()]);   // tagline in the shared left panel, as on login
    }

    public function requestPasswordSubmit(Request $request)
    {
      $this->validate($request, [
        'email' => 'required|email'
      ]);

      try {
        $this->sendResetLinkEmail($request);
      } catch (\Exception $e) {
        \Log::error('ResortforgotPasswordController::requestPasswordSubmit failed: ' . $e->getMessage());
      }

      // Always the same response regardless of whether the account exists,
      // is active, or belongs to an active resort — Laravel's own broker
      // already skips sending when it shouldn't; the caller never learns
      // which branch it took.
      return response()->json([
        'success' => true,
        'msg' => __('messages.passwordRequestSuccess', ['name' => 'Password Reset Request']),
        'redirect_url' => route('resort.password.request'),
      ]);
    }

    public function broker()
    {
      return Password::broker('resort-admin');
    }

    public function resetPassword($token, Request $request)
    {
        try {
            $user = ResortAdmin::where('email', $request->email)->first();

            // tokenExists() is Laravel's own check (age via config's
            // 'expire' => 60 minutes, plus hash match) — replaces the old
            // hand-rolled Hash::check() with no expiry at all.
            if (!$user || !$this->broker()->tokenExists($user, $token)) {
              return redirect(route('resort.password.request'))->withErrors(['error' => __('messages.invalidRequest')]);
            }

            return view('resorts.auth.reset-password', ['token' => $token, 'email' => $request->email, 'settings' => Settings::first()]);
          } catch( \Exception $e ) {
            \Log::emergency( "File: ".$e->getFile() );
            \Log::emergency( "Line: ".$e->getLine() );
            \Log::emergency( "Message: ".$e->getMessage() );
            return redirect(route('resort.password.request'))->withErrors(['error' => __('messages.invalidRequest')]);
          }
    }

    public function resetPasswordSubmit(Request $request)
    {
        $this->validate($request, [
          'token' => 'required',
          'email' => 'required|email',
          'password' => ['required', 'confirmed', PasswordRule::min(12)->mixedCase()->numbers()->uncompromised()],
        ]);

        // Password::broker()->reset() is Laravel's real implementation —
        // it validates token age + hash (the same tokenExists() check
        // above) AND deletes the token row on success, so it can't be
        // replayed. The old code hand-rolled only the Hash::check() half
        // and never deleted the row, so a used/expired token kept working.
        $status = $this->broker()->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($user, $password) {
                $user->password = Hash::make($password);
                // The account just chose its own password (e.g. the new-resort
                // "Set your password" link) — don't force a second change.
                $user->must_change_password = false;
                // A successful reset also unlocks the account (login QA rule 2).
                $user->failed_login_attempts = 0;
                $user->locked_until = null;
                $user->save();

                // The password is already changed at this point — a failure
                // below (SMTP down, etc.) must never propagate out of this
                // closure, or PasswordBroker::reset() never reaches its own
                // token-delete step and the reset token stays valid/replayable
                // for the rest of its ~60min window despite the password
                // having already changed.
                // Revoke the account's mobile API tokens first, so a failed email can't leave a
                // stolen token alive (S3; QA M2-M2). Then the confirmation email (no plaintext password, S4).
                try {
                    if (method_exists($user, 'tokens')) {
                        $user->tokens()->delete();
                    }
                } catch (\Throwable $e) {
                    \Log::error('Resort password reset: token revoke failed: ' . $e->getMessage());
                }
                try {
                    $user->sendPasswordResetSuccessNotification($user, null);
                } catch (\Throwable $e) {
                    \Log::error('Resort password reset: confirmation email failed: ' . $e->getMessage());
                }
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            return response()->json([
                'success' => true,
                'msg' => __('messages.passwordResetSuccess'),
                'redirect_url' => route('resort.loginindex'),
            ]);
        }

        return response()->json([
            'success' => false,
            'msg' => __('messages.invalidRequest'),
        ]);
    }
}

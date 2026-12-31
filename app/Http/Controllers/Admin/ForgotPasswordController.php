<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Http\Request;
use Illuminate\Foundation\Auth\SendsPasswordResetEmails;
use App\Models\Admin;

class ForgotPasswordController extends Controller
{
  use SendsPasswordResetEmails;

  public function __construct()
  {
  }

  public function requestPassword()
  {
    return view('admin.auth.request-password');
  }

  public function requestPasswordSubmit(Request $request)
  {
    $this->validate($request, [
      'email' => 'required|email'
    ]);

    try {
        $this->sendResetLinkEmail($request);
    } catch (\Exception $e) {
        \Log::error('Admin ForgotPasswordController::requestPasswordSubmit failed: ' . $e->getMessage());
    }

    // Always the same response regardless of whether the account exists —
    // Laravel's own broker already skips sending when it shouldn't.
    $response['success'] = true;
    $response['msg'] = __('messages.passwordRequestSuccess', ['name' => 'Password Reset Request']);
    $response['redirect_url'] = route('admin.password.request');
    return response()->json($response);
  }

  public function broker()
  {
    return Password::broker('admins');
  }

  public function resetPassword($token, Request $request)
  {
    try {
      $user = Admin::where('email', $request->email)->first();

      // tokenExists() is Laravel's own check (age via config's
      // 'expire' minutes, plus hash match) — replaces the old hand-rolled
      // Hash::check() with no expiry at all.
      if (!$user || !$this->broker()->tokenExists($user, $token)) {
        return redirect(route('admin.password.request'))->withErrors(['error' => __('messages.invalidRequest')]);
      }
      return view('admin.auth.reset-password', ['token' => $token, 'email' => $request->email]);
    } catch( \Exception $e ) {
      \Log::emergency( "File: ".$e->getFile() );
      \Log::emergency( "Line: ".$e->getLine() );
      \Log::emergency( "Message: ".$e->getMessage() );
      return redirect(route('admin.password.request'))->withErrors(['error' => __('messages.invalidRequest')]);
    }
  }

  public function resetPasswordSubmit(Request $request)
  {
    $this->validate($request, [
      'token' => 'required',
      'email' => 'required|email',
      'password' => ['required', 'confirmed', PasswordRule::min(12)->mixedCase()->numbers()->uncompromised()],
    ]);

    try {
      // Password::broker()->reset() validates token age + hash AND deletes
      // the token row on success, so it can't be replayed — the old code
      // hand-rolled only the Hash::check() half and never deleted the row.
      $status = $this->broker()->reset(
          $request->only('email', 'password', 'password_confirmation', 'token'),
          function ($user, $password) {
              $user->password = Hash::make($password);
              // A successful reset also unlocks the account (login QA rule 2).
              $user->failed_login_attempts = 0;
              $user->locked_until = null;
              $user->save();

              // The password is already changed at this point — a failure
              // below must never propagate out of this closure, or
              // PasswordBroker::reset() never reaches its own token-delete
              // step and the reset token stays valid despite the password
              // having already changed.
              // Tokens first, so a failed email can't leave them alive (QA M2-M2); then the confirmation.
              try {
                  if (method_exists($user, 'tokens')) {
                      $user->tokens()->delete();
                  }
              } catch (\Throwable $e) {
                  \Log::error('Admin password reset: token revoke failed: ' . $e->getMessage());
              }
              try {
                  $user->sendPasswordResetSuccessNotification($user, null);   // no plaintext password, confirmation only
              } catch (\Throwable $e) {
                  \Log::error('Admin password reset: confirmation email failed: ' . $e->getMessage());
              }
          }
      );

      if ($status === Password::PASSWORD_RESET) {
        $response['success'] = true;
        $response['msg'] = __('messages.passwordResetSuccess');
        $response['redirect_url'] = route('admin.loginindex');
        return response()->json($response);
      }

      $response['success'] = false;
      $response['msg'] = __('messages.invalidRequest');
      return response()->json($response);
    } catch( \Exception $e ) {
      \Log::emergency( "File: ".$e->getFile() );
      \Log::emergency( "Line: ".$e->getLine() );
      \Log::emergency( "Message: ".$e->getMessage() );
      return response()->json(['success' => false, 'msg' => 'An error occurred. Please try again later.']);
    }
  }
}


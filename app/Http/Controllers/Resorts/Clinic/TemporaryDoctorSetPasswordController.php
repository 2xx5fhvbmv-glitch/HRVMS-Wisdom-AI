<?php

namespace App\Http\Controllers\Resorts\Clinic;

use App\Http\Controllers\Controller;
use App\Models\Settings;
use App\Models\TemporaryClinicDoctor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;

/**
 * Public (no login) page behind the link in TemporaryClinicDoctorCredentials:
 * a temporary clinic doctor sets their own password, then logs in from the
 * mobile app. Token checks (age, hash, single use) are the 'temp-clinic-doctor'
 * password broker's own — same as ResortforgotPasswordController.
 */
class TemporaryDoctorSetPasswordController extends Controller
{
    private function broker()
    {
        return Password::broker('temp-clinic-doctor');
    }

    // Only an Active, unexpired doctor holding a live token may use the link. The email may belong to accounts at
    // several organizations (Clinic L3): the token says which account.
    private function validDoctor(?string $email, ?string $token)
    {
        if (!$email || !$token) {
            return null;
        }
        return TemporaryClinicDoctor::where('email', $email)->get()
            ->first(fn ($doctor) => $doctor->isActive() && $this->broker()->tokenExists($doctor, $token));
    }

    public function show($token, Request $request)
    {
        // ?email[]=x would be an array: treat anything but a string as no email.
        $email = is_string($request->query('email')) ? $request->query('email') : '';
        return view('resorts.auth.clinic-doctor-set-password', [
            'token' => $token,
            'email' => $email,
            'valid' => (bool) $this->validDoctor($email, $token),
            'settings' => Settings::first(),
        ]);
    }

    public function submit(Request $request)
    {
        $this->validate($request, [
            'token' => 'required|string',
            'email' => 'required|email',
            'password' => ['required', 'confirmed', PasswordRule::min(12)->mixedCase()->numbers()->uncompromised()],
        ]);

        $invalid = response()->json(['success' => false, 'msg' => 'This link is invalid or has expired. Please ask HR to send a new one.']);
        $doctor = $this->validDoctor($request->email, $request->token);
        if (!$doctor) {
            return $invalid;
        }

        // reset() re-checks the token and deletes it on success, so the link
        // can't be used twice.
        $status = $this->broker()->reset(
            ['id' => $doctor->id] + $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($doctor, $password) {
                $doctor->password = Hash::make($password);
                // A fresh password clears any login lockout from earlier wrong guesses.
                $doctor->failed_login_attempts = 0;
                $doctor->locked_until = null;
                $doctor->save();
                $doctor->tokens->each(function ($token) {
                    $token->revoke();
                });
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            return $invalid;
        }

        return response()->json(['success' => true, 'msg' => 'Your password is set. You can now log in from the mobile app.']);
    }
}

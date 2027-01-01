<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use App\Models\TemporaryClinicDoctor;
use App\Helpers\Common;
use Validator;

/**
 * Mirrors LoginController::apiLogin()'s token-issuance pattern
 * ($model->createToken()->accessToken — no OAuth password-grant flow exists
 * in this app) for the separate temp-clinic-doctor identity.
 */
class TemporaryClinicDoctorAuthController extends Controller
{
    public function login(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'password' => 'required',
            'resort_id' => 'nullable|integer',   // sent after the doctor picked one of several organizations
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()], 422);
        }

        try {
            // Clinic L3: one email may have an account at several organizations, each with its own password, lockout
            // and token. Every account is checked whatever resort_id says, and the refusal never depends on
            // resort_id, so without the right password nobody learns which organizations an email belongs to.
            $accounts = TemporaryClinicDoctor::where('email', $request->email)->get();
            // Per-account lockout, same shared helpers as the employee login (a locked account's password is not checked).
            [$locked, $open] = $accounts->partition(fn ($d) => Common::isAccountLocked($d));
            [$matched, $wrong] = $open->partition(fn ($d) => Hash::check((string) $request->password, $d->password));

            // Audit L2: a closed account gets the same reply as a wrong password, so the login never confirms its password.
            $matched = $matched->filter->isActive()
                ->when($request->filled('resort_id'), fn ($c) => $c->where('resort_id', (int) $request->resort_id))->values();
            if ($matched->count() > 1) {
                $matched = $matched->filter->resort->values();   // an archived organization cannot be chosen
            }

            if ($matched->isEmpty()) {
                // Audit run-4: failures land in login_attempts like the employee login.
                Common::logLoginAttempt('clinic-doctor', $request->email, false, $request);
                $wrong->each(fn ($d) => Common::registerFailedLogin($d));
                return response()->json(['success' => false, 'message' => $locked->isNotEmpty()
                    ? 'Too many failed login attempts. Please try again in a few minutes.'
                    : 'Invalid email or password.'], 200);
            }

            if ($matched->count() > 1) {
                return response()->json([
                    'success' => false,
                    'code' => 'CHOOSE_ORGANIZATION',
                    'message' => 'You work for more than one organization. Please choose one.',
                    'organizations' => $matched->map(fn ($d) => ['id' => $d->resort_id, 'name' => $d->resort->resort_name])->all(),
                ], 200);
            }
            $doctor = $matched->first();

            $token = $doctor->createToken('TemporaryClinicDoctorToken')->accessToken;
            Common::logLoginAttempt('clinic-doctor', $request->email, true, $request);
            Common::registerSuccessfulLogin($doctor);

            return response()->json([
                'success' => true,
                'message' => 'Login successful',
                'token' => $token,
                'doctor' => [
                    'id' => $doctor->id,
                    'name' => $doctor->name,
                    'email' => $doctor->email,
                    'agency_name' => $doctor->agency_name,
                    'permissions' => [
                        'can_view_appointments' => $doctor->can_view_appointments,
                        'can_manage_treatment' => $doctor->can_manage_treatment,
                        'can_view_medical_history' => $doctor->can_view_medical_history,
                        'can_issue_medical_certificate' => $doctor->can_issue_medical_certificate,
                    ],
                ],
            ]);
        } catch (\Exception $e) {
            \Log::emergency('File: ' . $e->getFile());
            \Log::emergency('Line: ' . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    // Doctor-facing "my profile" screen — the app gets this same shape from
    // the login response already, but has no way to re-fetch it (e.g. after
    // a silent token-based app reopen) without this.
    public function profile(Request $request)
    {
        $doctor = Auth::guard('temp-clinic-doctor')->user();
        if (!$doctor) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        return response()->json([
            'success' => true,
            'message' => 'Profile fetched successfully',
            'doctor' => [
                'id' => $doctor->id,
                'name' => $doctor->name,
                'email' => $doctor->email,
                'agency_name' => $doctor->agency_name,
                'contact_no' => $doctor->contact_no,
                'permissions' => [
                    'can_view_appointments' => $doctor->can_view_appointments,
                    'can_manage_treatment' => $doctor->can_manage_treatment,
                    'can_view_medical_history' => $doctor->can_view_medical_history,
                    'can_issue_medical_certificate' => $doctor->can_issue_medical_certificate,
                ],
            ],
        ]);
    }

    public function logout(Request $request)
    {
        $doctor = Auth::guard('temp-clinic-doctor')->user();
        if (!$doctor) {
            return response()->json(['success' => false, 'message' => 'No authenticated user'], 401);
        }

        $token = $request->user('temp-clinic-doctor')->token();
        if ($token) {
            $token->revoke();
        }

        return response()->json(['success' => true, 'message' => 'Logged out successfully']);
    }
}

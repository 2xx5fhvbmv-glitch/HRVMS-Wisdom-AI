<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password as PasswordRule;
use App\Models\Employee;
use App\Models\Resort;
use App\Models\ResortAdmin;
use App\Models\Country;
use App\Models\EmployeeInfoUpdateRequest;
use App\Models\EmployeeLanguage;
use App\Models\ResortNotification;
use App\Models\VisaEmployeeExpiryData;
use Illuminate\Support\Facades\Session;
use DB;
use File;
use App\Helpers\Common;
use DateTime;
use DateTimeZone;
use Validator;
use Storage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use App\Helpers\StorageHelper;

class ProfileController extends Controller
{

      protected $user;
      protected $resort_id;


  public function __construct()
  {
    if (Auth::guard('api')->check()) {
            $this->user = Auth::guard('api')->user();
            $this->resort_id = $this->user->resort_id;
        }
  }
    /**
     * Sends a real FCM push to every device token registered against every
     * active employee AT THE CALLER'S OWN RESORT (never cross-resort — this
     * app is multi-tenant) and returns the raw per-device result (FCM
     * credentials missing/invalid, no device token registered, or the
     * actual FCM send result per device) — a single call to confirm push
     * notifications are working end to end, not just that the DB insert
     * (Common::nofitication) succeeded. Hits every logged-in device at the
     * resort, so use deliberately, not as a routine health check.
     */
    public function testPushNotification(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        if (!Common::hasFullDataAccess($this->user->GetEmployee)) {
            return response()->json(['success' => false, 'message' => 'Only HR or the GM can send a resort-wide test push.'], 403);
        }

        return response()->json(Common::sendTestPushToResort($this->resort_id));
    }

  public function getProfile(Request $request)
  {
    if (!Auth::guard('api')->check()) {
      return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
    }

    try {
      // Get the authenticated user's details
      $user = Auth::guard('api')->user();

      // Fetch the user's complete profile from the ResortAdmin model
      $profile = ResortAdmin::with([
        'GetEmployee',
        'GetEmployee.reportingTo',
        'GetEmployee.resort_divisions',
        'GetEmployee.resort_positions',
        'GetEmployee.department',
        'GetEmployee.section',
        'GetEmployee.reportingToAdmin',
        // proficiency_level (Native/Fluent/Intermediate) exists on the web
        // Additional Information tab but was left out of this select list,
        // so the column was always silently dropped for mobile.
        'GetEmployee.employeeLanguage:id,employee_id,language,proficiency_level',
        // Web portal's Education/Qualification tab shows this data, but it
        // was never eager-loaded here, so the mobile app's Personal Info
        // screen always got a blank Education field regardless of what HR
        // had actually entered.
        'GetEmployee.education',
        'GetEmployee.experiance',
        // Employment Information tab on web also shows Salary/Allowances/
        // Bank Details — none of these were eager-loaded, so mobile's
        // Employment Information screen was missing them entirely.
        'GetEmployee.allowance.allowanceName:id,particulars',
        'GetEmployee.bankDetails',
      ])->find($user->id);

      if ($profile) {
        $profileArray     = $profile->toArray(); // Convert the Eloquent model to an array
        $profileArray['profile_picture'] = Common::getResortUserPicture($profileArray['id']);
        // Add rank_type to get_employee
        if (isset($profileArray['get_employee'])) {
          $empRank      = $profileArray['get_employee']['rank'] ?? null; // Employee's rank
          $rankConfig   = config('settings.Position_Rank'); // Fetch rank config
          $rankType     = array_key_exists($empRank, $rankConfig) ? $rankConfig[$empRank] : null;

          // Assign rank_type to the get_employee array
          $profileArray['get_employee']['rank_type'] = $rankType;

          // Wisdom AI mobile access architecture: rank + department alone
          // can't be guessed correctly for HR-assigned roles (Clinic
          // Manager, SOS response team, L&D Manager, Security Officer/
          // Manager, Engineering/Housekeeping HOD vs employee) — mobile
          // menus/screens are gated client-side off this payload, not by
          // any new API 403 here.
          $moduleAccessPayload = Common::buildModuleAccessPayload($profile, $profile->GetEmployee);
          $profileArray['get_employee']['department']      = $moduleAccessPayload['department'];
          $profileArray['get_employee']['access_groups']    = $moduleAccessPayload['access_groups'];
          $profileArray['get_employee']['module_access']    = $moduleAccessPayload['module_access'];
          foreach ($moduleAccessPayload['flat'] as $flatKey => $flatValue) {
              $profileArray['get_employee'][$flatKey] = $flatValue;
          }

          // religion is stored as "0"/"1" (see the web Employee create form's
          // <select id="religion">) — mobile only gets the raw code, so add
          // a human-readable companion field the same way rank_type is added
          // for rank above, rather than changing the raw `religion` value
          // and risking breaking whatever already reads it.
          $empReligion = $profileArray['get_employee']['religion'] ?? null;
          $profileArray['get_employee']['religion_type'] = ((string) $empReligion === '1') ? 'Muslim' : 'Non-Muslim';

          // Mobile's GetEmployee.fromJson casts `education`/`experiance` as
          // String? — sending the raw relation array (even an empty [])
          // crashes the whole Profile screen, since a List is never
          // assignable to String?. Collapse each relation down to one
          // human-readable summary string (or null) instead of the array.
          $educationRows = $profileArray['get_employee']['education'] ?? [];
          $profileArray['get_employee']['education'] = collect($educationRows)->map(function ($e) {
              $title = $e['degree'] ?: ($e['education_level'] ?? '');
              $summary = trim($title . (!empty($e['institution_name']) ? ' - ' . $e['institution_name'] : ''));
              return $summary . (!empty($e['attendance_period']) ? ' (' . $e['attendance_period'] . ')' : '');
          })->filter()->implode('; ') ?: null;

          $experianceRows = $profileArray['get_employee']['experiance'] ?? [];
          $profileArray['get_employee']['experiance'] = collect($experianceRows)->map(function ($e) {
              $summary = trim(($e['job_title'] ?? '') . (!empty($e['company_name']) ? ' at ' . $e['company_name'] : ''));
              return $summary . (!empty($e['duration']) ? ' (' . $e['duration'] . ')' : '');
          })->filter()->implode('; ') ?: null;

          // Employment Information tab (web) shows a human-readable Benefit
          // Grid Level label, not the raw grade code — falls back to rank
          // when benefit_grid_level isn't set, same as detail.blade.php.
          $eligibility = config('settings.eligibilty') ?? [];
          $effectiveBgl = $profileArray['get_employee']['benefit_grid_level'] ?? null;
          if (empty($effectiveBgl) && !empty($empRank) && isset($eligibility[$empRank])) {
              $effectiveBgl = $empRank;
          }
          $profileArray['get_employee']['benefit_grid_level_label'] = ($effectiveBgl && isset($eligibility[$effectiveBgl]))
              ? $eligibility[$effectiveBgl]
              : 'N/A';

          // Salary Details tab: total monthly earning (basic + allowances,
          // converted to MVR) and EWT status/indicative deduction — computed
          // in the web controller (EmployeeController::detail), never
          // exposed via API, so mobile only had the raw basic_salary figure.
          $employeeModel = $profile->GetEmployee;
          $conversionRate = optional(\App\Models\ResortSiteSettings::where('resort_id', $this->resort_id)->first())->DollertoMVR ?? 15.42;
          $basicSalary = (float) ($profileArray['get_employee']['basic_salary'] ?? 0);
          $basicMvr = ($profileArray['get_employee']['basic_salary_currency'] ?? null) === 'USD' ? $basicSalary * $conversionRate : $basicSalary;

          $allowanceRows = $employeeModel ? $employeeModel->allowance : collect();
          $totalAllowanceMvr = $allowanceRows->sum(function ($a) use ($conversionRate) {
              $amt = (float) ($a->amount ?? 0);
              return ($a->amount_unit ?? 'USD') === 'USD' ? $amt * $conversionRate : $amt;
          });
          $totalMonthlyEarningMvr = $basicMvr + $totalAllowanceMvr;
          $profileArray['get_employee']['total_monthly_earning_mvr'] = round($totalMonthlyEarningMvr, 2);

          $tin = $profileArray['get_employee']['tin'] ?? null;
          $ewtStatus = $profileArray['get_employee']['ewt_status'] ?? null;
          $profileArray['get_employee']['ewt_status_label'] = $tin
              ? 'Enrolled'
              : ($totalMonthlyEarningMvr >= 30000 ? 'Not Enrolled' : 'Not Required');
          $profileArray['get_employee']['indicative_ewt_deduction_mvr'] = ($ewtStatus === 'yes' && $totalMonthlyEarningMvr > 0)
              ? Common::computeEwtDeduction((float) $totalMonthlyEarningMvr)
              : null;

          // Allowances: flatten the eager-loaded relation down to what the
          // Allowances tab actually displays (particulars/amount/unit)
          // instead of the raw employees_allowance + nested allowance_name
          // relation shape.
          $profileArray['get_employee']['allowances'] = collect($profileArray['get_employee']['allowance'] ?? [])
              ->map(function ($a) {
                  return [
                      'id'          => $a['id'] ?? null,
                      'particulars' => $a['allowance_name']['particulars'] ?? null,
                      'amount'      => $a['amount'] ?? null,
                      'amount_unit' => $a['amount_unit'] ?? null,
                  ];
              })->values();
          unset($profileArray['get_employee']['allowance']);
        }

        // Info-update requests still waiting on HR, so the app can mark those sections "pending approval".
        $employeeId = optional($profile->GetEmployee)->id;
        $pendingChanges = $employeeId
          ? EmployeeInfoUpdateRequest::where('resort_id', $this->resort_id)->where('employee_id', $employeeId)
              ->where('status', 'Pending')->orderByDesc('id')->get(['title', 'created_at'])
              ->map(fn ($r) => ['section' => $r->title, 'requested_at' => optional($r->created_at)->toIso8601String()])->values()
          : collect();

        // Every active employee owns a categorized root folder (My Drive) — say so from the folder itself.
        $hasMyDrive = $employeeId && \App\Models\FilemangementSystem::where('resort_id', $this->resort_id)
          ->where('Folder_Name', $profile->GetEmployee->Emp_id)->where('Folder_Type', 'categorized')->where('UnderON', 0)->exists();

        return response()->json(['success' => true, 'profile' => $profileArray, 'pending_changes' => $pendingChanges, 'has_my_drive' => (bool) $hasMyDrive]);
      }

      if (!$profile) {
        return response()->json(['success' => false, 'message' => 'Profile not found'], 200);
      }
    } catch (\Exception $e) {
      \Log::emergency("File: " . $e->getFile());
      \Log::emergency("Line: " . $e->getLine());
      \Log::error($e->getMessage());
      return response()->json(['success' => false, 'message' => 'Server error'], 500);
    }
  }

  public function profilePersonalUpdate(Request $request)
  {
    // Verify-3 L14: only a changed name is checked, so a legacy stored name (saved before the rule) does not
    // block an unrelated save such as a new phone number.
    // Verify-4 W2-D: a non-string (array) value is a 400 from the 'string' rule, not a 500 from the (string) cast.
    $nameRule = fn ($field) => is_string($request->input($field)) && trim($request->input($field)) === trim((string) ($this->user->{$field} ?? ''))
      ? [] : [Common::PERSON_NAME_RULE];

    $validator = Validator::make($request->all(), [
      // PE-04 defence in depth: a name never needs <, >, or quote
      // characters — reject them here rather than relying only on every
      // rawColumn that later prints the name escaping it correctly.
      // Names: letters, spaces, dots, hyphens, apostrophes — so a phone number can't be saved as a name (mobile QA #13).
      'first_name'                                  => array_merge(['required', 'string', 'max:255'], $nameRule('first_name')),
      // middle_name isn't collected by the mobile app's Personal Info
      // screen today — the approval flow (InfoUpdateController) already
      // supports it end-to-end (routes it to ResortAdmin, shows it in the
      // Request Approval diff) if it's ever present in the payload, so
      // accepting it here (once the app starts sending it) needs no
      // further backend change.
      'middle_name'                                  => array_merge(['nullable', 'string', 'max:255'], $nameRule('middle_name')),
      'last_name'                                   => array_merge(['required', 'string', 'max:255'], $nameRule('last_name')),
      'personal_phone'                              => ['required', 'bail', 'string', function ($attr, $value, $fail) {
        if (Common::normalizePhone($value) === null) {
          $fail('Enter the phone number with its country code, e.g. +960 7654321.');
        }
      }],
      // Optional — same HR-approval flow as the fields above (InfoUpdateController writes them onto employees).
      'passport_number'                             => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9]+$/'],
      'present_address'                             => ['nullable', 'string', 'max:500', 'regex:/^[^<>]*$/'],
    ], [
      'passport_number.regex' => 'A passport number can only contain letters and digits.',
      'present_address.regex' => 'The address cannot contain < or > characters.',
      'first_name.regex'  => 'A name can only contain letters, spaces, dots, hyphens and apostrophes.',
      'middle_name.regex' => 'A name can only contain letters, spaces, dots, hyphens and apostrophes.',
      'last_name.regex'   => 'A name can only contain letters, spaces, dots, hyphens and apostrophes.',
    ]);

    if ($validator->fails()) {
      return response()->json($validator->errors(), 400);
    }


    try {
      // Only carry the fields this "Personal Information" flow is meant to
      // change into info_payload — never $request->all(). statusChange()
      // in InfoUpdateController blindly writes every payload key onto
      // Employee/ResortAdmin via getFillable(), so an unfiltered payload
      // let a mobile client smuggle in employment/compensation/security
      // fields (rank, Dept_id, basic_salary, status, ...) disguised as a
      // personal-info edit. This allow-list matches exactly the fields the
      // approval side (resortAdminFields + the dob date-normalize branch)
      // and show_details.blade.php already special-case for this request
      // type.
      $personalInfoFields = ['first_name', 'middle_name', 'last_name', 'personal_phone', 'dob', 'address_line_1', 'address_line_2', 'passport_number', 'present_address'];

      EmployeeInfoUpdateRequest::create([
        'resort_id'                                   => $this->resort_id,
        'title'                                       => 'Personal Information',
        'employee_id'                                 =>  $this->user->GetEmployee->id,
        'info_payload'                                => ['personal_phone' => Common::normalizePhone($request->personal_phone)] + $request->only($personalInfoFields)
      ]);

      // Was fully commented out — HR never found out a mobile user had
      // submitted a profile update request at all, and only found one by
      // manually opening the Info Update Requests list. FindResortHR()
      // also only matched HR-department rank 1/2, missing any resort
      // whose HR employee is literally rank 3 — getResortHrEmployeeIds()
      // covers both and notifies every HR employee, not just one.
      $empName = trim(($this->user->first_name ?? '') . ' ' . ($this->user->last_name ?? ''));
      $hrIds = Common::getResortHrEmployeeIds($this->resort_id);
      if (!empty($hrIds)) {
        foreach ($hrIds as $hrId) {
          event(new \App\Events\ResortNotificationEvent(Common::nofitication(
            $this->resort_id,
            10,
            'Profile Update Request',
            $empName . ' has submitted a profile update request.',
            0,
            $hrId,
            'People'
          )));
        }
        Common::sendMobileNotification(
          $this->resort_id,
          2,
          null,
          null,
          'Profile Update Request',
          $empName . ' has submitted a profile update request.',
          'People',
          $hrIds,
          null,
          false,
          'info-update-request'
        );
      }

      $response['status']      = true;
      $response['message']     = 'Profile Updated Request Sent to HR Successfully';

      return response()->json($response);
    } catch (\Exception $e) {
      \Log::emergency("File: " . $e->getFile());
      \Log::emergency("Line: " . $e->getLine());
      \Log::error($e->getMessage());
      return response()->json(['status' => false, 'message' => $e->getMessage()]);
    }
  }

  public function profileEmployeeUpdate(Request $request)
  {
    try {
      $user = Auth::guard('api')->user();

      $resortAdmin = ResortAdmin::with('GetEmployee')->find($user->id);

      if (!$resortAdmin) {
        return response()->json(['status' => false, 'message' => 'ResortAdmin not found'], 200);
      }
      // Update fields in the related Employee table
      $employee                                   = $resortAdmin->GetEmployee;
      if ($employee) {
        $skill                                    = $request->skill;
        $skillArray                               = is_array($skill) ? $skill : json_decode($skill, true) ?? [];
        $skillArray                               = array_map('strtolower', $skillArray);
        foreach ($skillArray as $key => $value) {
          EmployeeLanguage::create([
            'resort_id'                             =>  $this->resort_id,
            'employee_id'                           =>  $this->user->GetEmployee->id,
            'language'                              =>  $value,
          ]);
        }
      }
      $response['status']                         =   true;
      $response['message']                        =   'Profile Request updated';

      return response()->json($response);
    } catch (\Exception $e) {
      \Log::emergency("File: " . $e->getFile());
      \Log::emergency("Line: " . $e->getLine());
      \Log::error($e->getMessage());
      return response()->json(['status' => false, 'message' => $e->getMessage()]);
    }
  }

  public function changePassword(Request $request)
  {
    // `success` (like the other endpoints) plus `status` for app builds that still read it.
    // Failures may also carry a machine `code` the app can branch on; `message` stays the human text.
    $reply = fn (bool $ok, string $message, ?string $code = null) => response()->json(
      ['success' => $ok, 'status' => $ok, 'message' => $message] + ($code ? ['code' => $code] : [])
    );
    try {
      $employee = Auth::guard('api')->user();

      // The current password first, under the same lockout as login: a stolen app token must not allow unlimited
      // guesses at it (mobile QA #17). Locked accounts are refused before any password is checked.
      if (Common::isAccountLocked($employee)) {
        return $reply(false, 'Too many wrong passwords. Please try again in a few minutes.', 'account_locked');
      }
      if (!$request->filled('old_password') || !Hash::check((string) $request->old_password, $employee->password)) {
        Common::registerFailedLogin($employee);
        return Common::isAccountLocked($employee)
          ? $reply(false, 'Too many wrong passwords. Please try again in a few minutes.', 'account_locked')
          : $reply(false, 'Old password is incorrect', 'current_password_wrong');
      }
      Common::registerSuccessfulLogin($employee);

      if ($request->password == '') {
        return $reply(false, 'Password is required');
      }
      if ($request->confirm_password == '') {
        return $reply(false, 'Confirm password is required');
      }
      if ($request->password != $request->confirm_password) {
        return $reply(false, 'Confirm password does not match');
      }

      // No password history is kept — the only reuse we can detect is the current password itself.
      if (Hash::check((string) $request->password, $employee->password)) {
        return $reply(false, 'The new password must be different from your current password.', 'password_reused');
      }
      // Same policy as the web reset flows — this writes the same
      // resort_admins.password the web login checks.
      // Strength first, then the breach check separately, so each gets its own code.
      $validator = \Validator::make($request->only('password'), [
        'password' => [PasswordRule::min(12)->mixedCase()->numbers()],
      ]);
      if ($validator->fails()) {
        return $reply(false, $validator->errors()->first('password'), 'password_too_weak');
      }
      $validator = \Validator::make($request->only('password'), [
        'password' => [PasswordRule::min(12)->uncompromised()],
      ]);
      if ($validator->fails()) {
        return $reply(false, $validator->errors()->first('password'), 'password_breached');
      }

      if (\App\Models\ResortAdmin::isSharedDemoLogin($employee->email)) {
        return $reply(false, 'Demo logins share one password, so it cannot be changed.');
      }

      $employee->password = Hash::make($request->password);
      $employee->must_change_password = false;
      $employee->save();

      // Security-visibility: let the employee know their password changed,
      // in case it wasn't them.
      if ($employee->GetEmployee) {
        Common::notifyEmployees($this->resort_id, [$employee->GetEmployee->id], 'Password Changed', 'Your password was changed successfully. If this wasn\'t you, please contact HR immediately.', 'Profile');
      }

      // Revoke every live token, not just the one used for this request
      // (S4-03) — "change my password" is exactly what a user does when
      // they suspect someone else has their account, so every other
      // device/phone must be logged out too, the same as forgot-password.
      $employee->tokens()->update(['revoked' => true]);

      Auth::guard('employee')->logout();

      return $reply(true, 'Password updated');
    } catch (\Exception $e) {
      \Log::error('API changePassword failed: ' . $e->getMessage());
      return $reply(false, 'Something went wrong. Please try again.');   // never the raw exception text
    }
  }

  public function getnationality()
  {
    $employee           = Auth::guard('api')->user();
    if (!$employee) {
      return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
    }
    try {
      $nationality = Country::select('id', 'name')->get();

      $response['status']                             =   true;
      $response['message']                            =   'Successfully fetch countries';
      $response['accomodation_data']                  =   $nationality;
      return response()->json($response);
    } catch (\Exception $e) {
      \Log::emergency("File: " . $e->getFile());
      \Log::emergency("Line: " . $e->getLine());
      \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
    }
  }

  public function changeProfileImage(Request $request)
  {
    $user           = Auth::guard('api')->user();

    if (!$user) {
      return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
    }


      $validator = Validator::make($request->all(),
      [
        'profile_image' => 'required|file|mimes:jpg,jpeg,png,gif,svg,webp,heic,heif',
      ],
      [
        'profile_image.mimes' => 'The image must be a type of:jpg,jpeg,png,gif,svg,webp,heic,heif',
      ]);

    if ($validator->fails()) {
        return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
    }

    try {
      $profile    = $request->file('profile_image');

      if ($profile) {
          $resortAdmin        = ResortAdmin::find($user->id);

          $emp = Employee::where('Admin_Parent_id', $resortAdmin->id)->first();
          if (!$emp) {
              return response()->json(['success' => false, 'message' => 'Employee not found'], 200);
          }
          $main_folder = $resortAdmin->resort->resort_id;
          $basePath = 'app/'.$main_folder . '/public/categorized/' .$emp->Emp_id.'/Profile';
          $path     = Common::UploadProfileAwsPic($basePath,$request->profile_image);

          if($path['status'] == false)
          {
              return response()->json(['success' => false, 'msg' => $path['msg']]);
          }
          $resortAdmin->profile_picture =$path['path'];
          $saveResortAdmin                  = $resortAdmin->save();

          // Self-notify confirmation, same as changePassword() above.
          Common::notifyEmployees($this->resort_id, [$emp->id], 'Profile Photo Updated', 'Your profile photo was updated successfully.', 'Profile');

          $response['status']   = true;
          $response['message']  = 'Profile image uploaded successfully';
      } else {
          $response['status']   = false;
          $response['message']  = 'No profile image uploaded';
      }
      return response()->json($response);
    } catch (\Exception $e) {
      \Log::emergency("File: " . $e->getFile());
      \Log::emergency("Line: " . $e->getLine());
      \Log::error($e->getMessage());
      return response()->json(['success' => false, 'message' => 'Server error'], 500);
    }
  }

  /**
   * Step 1 of the signature capture flow (mobile + web, same spec): upload
   * the raw photo, get back a background-removed preview. Nothing is
   * saved as the real signature yet — that only happens on
   * signatureConfirm(), after the user has seen the processed result and
   * said it's clear. Near-copy of changeProfileImage()'s upload pattern,
   * with the background-removal step + a short-lived preview instead of
   * saving straight to signature_img.
   */
  public function signaturePreview(Request $request)
  {
    $user = Auth::guard('api')->user();
    if (!$user) {
      return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
    }

    $validator = Validator::make($request->all(), [
      'signature_image' => 'required|file|mimes:jpg,jpeg,png,gif,webp,heic,heif|max:10240',
    ], [
      'signature_image.mimes' => 'The image must be a type of:jpg,jpeg,png,gif,webp,heic,heif',
    ]);
    if ($validator->fails()) {
      return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
    }

    try {
      $resortAdmin = ResortAdmin::find($user->id);
      $emp = Employee::where('Admin_Parent_id', $resortAdmin->id)->first();
      if (!$emp) {
        return response()->json(['success' => false, 'message' => 'Employee not found'], 200);
      }

      $rawContents = file_get_contents($request->file('signature_image')->getRealPath());
      $processed = Common::removeSignatureBackground($rawContents);
      if ($problem = Common::signatureImageProblem($processed)) {
        return response()->json(['success' => false, 'message' => $problem], 422);
      }

      $token = Str::random(40);
      $mainFolder = $resortAdmin->resort->resort_id;
      $tempPath = $mainFolder . '/public/categorized/' . $emp->Emp_id . '/SignaturePreview/' . $token . '.png';
      StorageHelper::put($tempPath, Common::encryptFileBytes($processed));

      // 10-minute window to confirm — same "temp file, cleaned up whether
      // confirmed or abandoned" shape the spec calls for. Scoped to this
      // resort_admin so a leaked/guessed token can't be confirmed by
      // someone else's session.
      Cache::put('signature_preview_' . $token, [
        'resort_admin_id' => $resortAdmin->id,
        'temp_path' => $tempPath,
      ], now()->addMinutes(10));

      // $tempPath now holds encrypted bytes — a presigned URL straight to
      // it would serve ciphertext. Decrypt to a separate, short-lived
      // plaintext object just for this response, same pattern
      // FileManageController::ShareFile() uses.
      $viewPath = $mainFolder . '/public/categorized/' . $emp->Emp_id . '/SignaturePreview/view_' . $token . '.png';
      StorageHelper::put($viewPath, $processed);

      return response()->json([
        'success' => true,
        'preview_url' => StorageHelper::temporaryUrl($viewPath, 15),
        'preview_token' => $token,
      ]);
    } catch (\Exception $e) {
      \Log::emergency("File: " . $e->getFile());
      \Log::emergency("Line: " . $e->getLine());
      \Log::error($e->getMessage());
      return response()->json(['success' => false, 'message' => 'Server error'], 500);
    }
  }

  /**
   * Step 2 — user tapped "Yes, it's clear". Persists the previewed image
   * as the real signature_img. No reject endpoint exists by design (see
   * the mobile e-signature doc) — on "No" the app just discards the
   * preview and lets the user retry from step 1; the temp file behind an
   * abandoned preview simply expires with its cache entry.
   */
  public function signatureConfirm(Request $request)
  {
    $user = Auth::guard('api')->user();
    if (!$user) {
      return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
    }

    $validator = Validator::make($request->all(), [
      'preview_token' => 'required|string',
    ]);
    if ($validator->fails()) {
      return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
    }

    try {
      $resortAdmin = ResortAdmin::find($user->id);
      $cacheKey = 'signature_preview_' . $request->preview_token;
      $preview = Cache::get($cacheKey);

      if (!$preview || (int) $preview['resort_admin_id'] !== (int) $resortAdmin->id) {
        return response()->json(['success' => false, 'message' => 'Preview expired, please retake'], 200);
      }

      $emp = Employee::where('Admin_Parent_id', $resortAdmin->id)->first();
      if (!$emp) {
        return response()->json(['success' => false, 'message' => 'Employee not found'], 200);
      }

      $mainFolder = $resortAdmin->resort->resort_id;
      $finalPath = $mainFolder . '/public/categorized/' . $emp->Emp_id . '/Signature/signature.png';
      // temp_path already holds encrypted bytes (see signaturePreview()) —
      // straight copy, no decrypt/re-encrypt round trip needed since both
      // ends use the same key.
      $encryptedBytes = StorageHelper::get($preview['temp_path']);
      StorageHelper::put($finalPath, $encryptedBytes);

      $resortAdmin->signature_img = $finalPath;
      $resortAdmin->save();

      StorageHelper::delete($preview['temp_path']);
      $viewPath = $mainFolder . '/public/categorized/' . $emp->Emp_id . '/SignaturePreview/view_' . $request->preview_token . '.png';
      StorageHelper::delete($viewPath);
      Cache::forget($cacheKey);

      // Decrypt once for this response's URL — same reasoning as
      // signaturePreview()'s viewPath.
      $viewFinalPath = $mainFolder . '/public/categorized/' . $emp->Emp_id . '/Signature/view_signature.png';
      StorageHelper::put($viewFinalPath, Common::decryptFileBytes($encryptedBytes));

      return response()->json([
        'success' => true,
        'message' => 'Signature saved',
        'signature_url' => StorageHelper::temporaryUrl($viewFinalPath, 30),
      ]);
    } catch (\Exception $e) {
      \Log::emergency("File: " . $e->getFile());
      \Log::emergency("Line: " . $e->getLine());
      \Log::error($e->getMessage());
      return response()->json(['success' => false, 'message' => 'Server error'], 500);
    }
  }

  /** Current signature, or null if none uploaded yet — same shape the profile screen already uses for the profile photo. */
  public function getSignature(Request $request)
  {
    $user = Auth::guard('api')->user();
    if (!$user) {
      return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
    }

    $resortAdmin = ResortAdmin::find($user->id);
    $signatureUrl = null;
    if ($resortAdmin->signature_img) {
      try {
        // signature_img is encrypted at rest — decrypt to a short-lived
        // plaintext temp object before presigning, same pattern as
        // FileManageController::ShareFile(). One copy per signature file,
        // reused 25 min (URL lives 30); it used to write a new file on every
        // call. The decrypted_ prefix lets filemanagement:cleanup-temp-files
        // delete it after an hour.
        $sigPath = $resortAdmin->signature_img;
        $signatureUrl = \Cache::remember('sig_view_url_' . md5($sigPath), now()->addMinutes(25), function () use ($sigPath, $resortAdmin) {
          $viewPath = 'temp/decrypted_sig_view_' . $resortAdmin->id . '_' . md5($sigPath) . '.png';
          StorageHelper::put($viewPath, Common::decryptFileBytes(StorageHelper::get($sigPath)));
          return StorageHelper::temporaryUrl($viewPath, 30);
        });
      } catch (\Exception $e) {
        \Log::warning('getSignature: failed to decrypt signature for admin ' . $resortAdmin->id . ': ' . $e->getMessage());
      }
    }

    // When the signature file was last saved (no column of its own — resort_admins.updated_at moves on any profile edit).
    $updatedAt = null;
    if ($signatureUrl) {
      try {
        $updatedAt = \Carbon\Carbon::createFromTimestamp(StorageHelper::disk()->lastModified($resortAdmin->signature_img))->toIso8601String();
      } catch (\Throwable $e) {
        $updatedAt = null;
      }
    }

    return response()->json(['success' => true, 'signature_url' => $signatureUrl, 'updated_at' => $updatedAt]);
  }

  public function getVisaCategory()
  {
    if (!Auth::guard('api')->check()) {
      return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
    }

    try {
      $visaCategories                                   = config('settings.VisaCategory');
      $response['status']                               = true;
      $response['message']                              = 'Visa categories fetched successfully';
      $response['visa_category']                        = $visaCategories;
      // Which categories have a document, so the app needn't call visa-data per category (mobile QA #11).
      $filed = VisaEmployeeExpiryData::where('employee_id', Auth::guard('api')->user()->GetEmployee->id)->pluck('DocumentName')->all();
      $response['has_data']                             = collect($visaCategories)->map(fn ($label, $key) => in_array($key, $filed, true));
      $employee                                         = Auth::guard('api')->user()->GetEmployee;
      $response['dates']                                = collect($visaCategories)->map(fn ($label, $key) => $this->visaDates($employee, $key));
      $response['hr_contact']                           = $this->visaHrContact($employee);

      return response()->json($response);
    } catch (\Exception $e) {
      \Log::emergency("File: " . $e->getFile());
      \Log::emergency("Line: " . $e->getLine());
      \Log::error($e->getMessage());
      return response()->json(['success' => false, 'message' => 'Server error'], 500);
    }
  }

  public function getVisaData($categoryType)
  {
    if (!Auth::guard('api')->check()) {
      return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
    }

    try {
      $user                                             = Auth::guard('api')->user();
      $VisaEmployeeExpiryData                           = VisaEmployeeExpiryData::where('employee_id', $user->GetEmployee->id)
                                                              ->where('DocumentName', $categoryType)
                                                              ->first();
      if (!$VisaEmployeeExpiryData) {
        return response()->json(['success' => false, 'message' => 'No visa data found for this category', 'hr_contact' => $this->visaHrContact($user->GetEmployee)], 200);
      }

      $VisaEmployeeExpiryData->file_url                 = Common::GetAWSFile($VisaEmployeeExpiryData->File_child_id,$user->GetEmployee->resort_id);
      $dates                                            = $this->visaDates($user->GetEmployee, $categoryType);
      $VisaEmployeeExpiryData->issue_date               = $dates['issue_date'];
      $VisaEmployeeExpiryData->expiry_date              = $dates['expiry_date'];

      // Decode Ai_extracted_data JSON string to array
      if (!empty($VisaEmployeeExpiryData->Ai_extracted_data)) {
          $VisaEmployeeExpiryData->Ai_extracted_data    = json_decode($VisaEmployeeExpiryData->Ai_extracted_data, true);

          // Transform extracted_fields from key-value to array of Title-Value objects
            if (isset($VisaEmployeeExpiryData->Ai_extracted_data['extracted_fields']) &&
                is_array($VisaEmployeeExpiryData->Ai_extracted_data['extracted_fields'])) {

                $transformedFields = [];
                foreach ($VisaEmployeeExpiryData->Ai_extracted_data['extracted_fields'] as $key => $value) {
                    $transformedFields[] = [
                        // "passport no.:" -> "Passport no." (mobile QA #11)
                        'Title' => ucfirst(rtrim(trim($key), ': ')),
                        'Value' => $value
                    ];
                }

                // Set the transformed fields in the array
                $extractedData['extracted_fields'] = $transformedFields;

                // Replace the entire Ai_extracted_data property
                $VisaEmployeeExpiryData->Ai_extracted_data = $extractedData;
                // Replace the original extracted_fields with the transformed array
                // $VisaEmployeeExpiryData->Ai_extracted_data['extracted_fields'] = $transformedFields;
            }
      }
      return response()->json([
                'success'                               => true,
                'message'                               => 'Visa data fetched successfully',
                'visa_data'                             => $VisaEmployeeExpiryData,
                'hr_contact'                            => $this->visaHrContact($user->GetEmployee),
            ]);
    } catch (\Exception $e) {
      \Log::emergency("File: " . $e->getFile());
      \Log::emergency("Line: " . $e->getLine());
      \Log::error($e->getMessage());
      return response()->json(['success' => false, 'message' => 'Server error'], 500);
    }
  }

  /**
   * Who the employee should contact about visa documents: the resort's HR Manager. From the resort's HR
   * people (Common::getResortHrEmployeeIds), prefer a position titled "HR / Human Resources Manager", then
   * the most senior rank (1 EXCOM, 2 HOD, 3 HR), then the oldest record. Never the employee themselves.
   */
  private function visaHrContact($employee): ?array
  {
    if (!$employee) {
      return null;
    }
    $isManagerTitle = fn ($e) => (bool) preg_match('/\b(hr|human\s+resources?)\s+manager\b/i', optional($e->position)->position_title ?? '');
    $rankOrder = ['1' => 0, '2' => 1, '3' => 2];
    $hr = Employee::with(['resortAdmin', 'position'])
      ->where('resort_id', $employee->resort_id)
      ->whereIn('id', Common::getResortHrEmployeeIds($employee->resort_id))
      ->where('id', '!=', $employee->id)
      ->get()
      ->filter(fn ($e) => $e->resortAdmin)
      ->sortBy([
        fn ($a, $b) => (int) $isManagerTitle($b) <=> (int) $isManagerTitle($a),
        fn ($a, $b) => ($rankOrder[(string) $a->rank] ?? 9) <=> ($rankOrder[(string) $b->rank] ?? 9),
        ['id', 'asc'],
      ])
      ->first();
    if (!$hr) {
      return null;
    }
    return [
      'user_id'         => $hr->resortAdmin->id,
      'name'            => trim($hr->resortAdmin->first_name . ' ' . $hr->resortAdmin->last_name),
      'profile_picture' => Common::getResortUserPicture($hr->resortAdmin->id),
    ];
  }

  /**
   * issue_date / expiry_date (Y-m-d or null) for one visa category. Structured columns first — the same
   * ones the web visa screens read (employee_insurances, work_permit_medical_renewals via
   * Common::visaNextDue; employees.visa_expiry_date / work_permit_expiry_date) — and the AI-extracted
   * document fields only where no column exists (passport, entry pass, visa issue date).
   */
  private function visaDates($employee, string $category): array
  {
    $out = ['issue_date' => null, 'expiry_date' => null];
    if (!$employee) {
      return $out;
    }
    $rid = $employee->resort_id;
    $eid = $employee->id;
    $day = function ($v) {
      $v = trim((string) $v);
      if ($v === '' || str_starts_with($v, '0000') || in_array(strtolower($v), ['unavailable', 'n/a', 'na', 'not available', 'none', '-', '--'], true)) {
        return null;
      }
      try {
        return \Carbon\Carbon::parse($v)->toDateString();
      } catch (\Throwable $e) {
        return null;
      }
    };
    $ocr = function (string $doc, array $keys) use ($rid, $eid) {
      $raw = VisaEmployeeExpiryData::where('resort_id', $rid)->where('employee_id', $eid)->where('DocumentName', $doc)->latest('id')->value('Ai_extracted_data');
      $fields = (is_array($raw) ? $raw : (json_decode((string) $raw, true) ?: []))['extracted_fields'] ?? [];
      $fields = collect(is_array($fields) ? $fields : [])->mapWithKeys(fn ($v, $k) => [strtolower(rtrim(trim((string) $k), ': ')) => $v]);
      foreach ($keys as $k) {
        if (!empty($fields[strtolower($k)])) {
          return $fields[strtolower($k)];
        }
      }
      return null;
    };
    $renewal = function (string $model, string $start, string $end) use ($rid, $eid) {
      $expiry = Common::visaNextDue($model, $rid, $eid, $end, 'desc');
      $issue = $expiry ? $model::where('resort_id', $rid)->where('employee_id', $eid)->where($end, $expiry)->value($start) : null;
      return [$issue, $expiry];
    };

    switch ($category) {
      case 'Insurance':
        [$issue, $expiry] = $renewal(\App\Models\EmployeeInsurance::class, 'insurance_start_date', 'insurance_end_date');
        $out = ['issue_date' => $day($issue), 'expiry_date' => $day($expiry ?: $ocr('Other', ['Insurance Expiry Date']))];
        break;
      case 'Medical_Report':
        [$issue, $expiry] = $renewal(\App\Models\WorkPermitMedicalRenewal::class, 'start_date', 'end_date');
        $out = ['issue_date' => $day($issue), 'expiry_date' => $day($expiry)];
        break;
      case 'Visa':
        $out = ['issue_date' => $day($ocr('Other', ['Visa Issued Date'])), 'expiry_date' => $day($employee->visa_expiry_date ?: $ocr('Other', ['Visa Expiry Date']))];
        break;
      case 'Work_Permit_Card':
        $out = ['issue_date' => null, 'expiry_date' => $day($employee->work_permit_expiry_date ?: $ocr('Other', ['Work Permit Expiry Date (Expiry On)']))];
        break;
      case 'Passport_Copy':
        $out = ['issue_date' => $day($ocr('Passport_Copy', ['Date of Issue'])), 'expiry_date' => $day($ocr('Passport_Copy', ['Date of Expiry', 'Passport Expiry Date']))];
        break;
      case 'Work_Permit_Entry_Pass':
        $out = ['issue_date' => $day($ocr('Work_Permit_Entry_Pass', ['Entry Pass Issued Date'])), 'expiry_date' => $day($ocr('Work_Permit_Entry_Pass', ['Last Entry Allowed']))];
        break;
    }
    return $out;
  }

}

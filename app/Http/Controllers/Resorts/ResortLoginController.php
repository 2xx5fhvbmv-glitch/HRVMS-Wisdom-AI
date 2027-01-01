<?php
namespace App\Http\Controllers\Resorts;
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
use File;
use Illuminate\Support\Facades\Session;
use App\Helpers\Common;
use App\Services\Policy\PolicyResolver;
use App\Models\Resort;
use App\Models\Settings;
use App\Models\ResortAdmin;
use App\Models\ResortPagewisePermission;
use App\Models\ResortInteralPagesPermission;
use App\Models\Position; 
use App\Models\ResortPosition; 
use App\Models\Employee;
use Storage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use App\Helpers\StorageHelper;
use Illuminate\Validation\Rules\Password as PasswordRule;
class ResortLoginController extends Controller
{
    public function logout()
    {
      Auth::guard('resort-admin')->logout();
      session()->invalidate(); // nothing of this user's session (e.g. Wisdom chat history) survives for the next one
      session()->regenerateToken();
      return redirect()->route('resort.loginindex');
    }

    /**
     * A fixed, valid bcrypt hash of a random string — never a real
     * password. Used as the Hash::check() target when no account exists,
     * so an unknown-email login costs the same CPU time as a real-account
     * wrong-password check (timing-based enumeration fix).
     */
    private const INVALID_CREDENTIALS_HASH = '$2y$10$wJ8k1Qm5X0aG5s3fV1jvbeYyq3H2W1rY7Z9nQxT4uK6oL2mN8pS1e';

    public function login(Request $request)
    {
        try {
            $resort_admin = ResortAdmin::with(['GetEmployee', 'resort'])
                ->where('email', $request->email)
                ->whereNull('deleted_at')
                ->first();

            // S8 — account lockout: checked before the password hash so a
            // locked account can't be brute-forced during its lockout window
            // even if the attacker has the right password.
            if ($resort_admin && Common::isAccountLocked($resort_admin)) {
                Common::logLoginAttempt('resort', $request->email, false, $request);
                return response()->json([
                    'success' => false,
                    'msg' => 'Too many failed login attempts. Please try again in a few minutes.',
                ]);
            }

            // Enumeration fix: account-state checks (resort inactive,
            // employee inactive, admin inactive) used to run BEFORE the
            // password check, so a wrong password on a real email still
            // leaked which of those was true without ever proving the
            // caller knew the password. Password is now checked first, and
            // an unknown email runs a dummy hash so response time doesn't
            // distinguish "no such account" from "wrong password".
            // Hash::check() must run unconditionally — `!$x || !Hash::check()`
            // short-circuits on null $x, so the dummy hash above was never
            // actually reached and timing kept leaking which branch ran
            // (measured: ~7ms unknown-email vs ~75ms real-wrong-password).
            $passwordValid = Hash::check(is_string($request->password) ? $request->password : '', $resort_admin->password ?? self::INVALID_CREDENTIALS_HASH);
            if (!$resort_admin || !$passwordValid) {
                Common::logLoginAttempt('resort', $request->email, false, $request);
                if ($resort_admin) {
                    Common::registerFailedLogin($resort_admin);
                }
                return response()->json([
                    'success' => false,
                    'msg' => 'Invalid email or password.'
                ]);
            }

            // 2. Resort is inactive — or archived (soft-deleted, so ->resort is null; QA M3-C1).
            if (!$resort_admin->resort || $resort_admin->resort->status === 'inactive') {
                return response()->json([
                    'success' => false,
                    'msg' => 'Organization is inactive so you cannot login'
                ]);
            }
            if(!$resort_admin->GetEmployee){
                if($resort_admin->type == "super" && $resort_admin->is_master_admin == 1)
                {
                    if($resort_admin->status == "inactive"){
                        return response()->json([
                            'success' => false,
                            'msg' => 'Your account is inactive. Please contact your administrator.'
                        ]);
                    }
                }
            }
            // 2b. A staff login whose employee record is deleted (soft-deleted rows don't load) is off (QA M2-M1).
            if ($resort_admin->type === 'sub' && !$resort_admin->GetEmployee) {
                return response()->json([
                    'success' => false,
                    'msg' => 'Your account is inactive. Please contact your administrator.'
                ]);
            }
            // 3. Employee account is not in an allowed status (allow-list,
            // not a block-list — also blocks Terminated/Resigned/Suspended
            // and any future status not explicitly allowed, S4-02).
            if ($resort_admin->GetEmployee && !in_array($resort_admin->GetEmployee->status, \App\Models\Employee::LOGIN_ALLOWED_STATUSES, true)) {
                return response()->json([
                    'success' => false,
                    'msg' => 'Your account is inactive. Please contact your administrator.'
                ]);
            }

            // 4. Admin account is deactivated
            if ($resort_admin->status === 'inactive') {
                return response()->json([
                    'success' => false,
                    'msg' => 'Your account is inactive. Please contact your administrator.'
                ]);
            }

            // 5b. Web-portal access gate.
            //   LINE WORKERS (rank 6) and SUPERVISORS (rank 5) are mobile-app
            //   only. MGR / HOD / EXCOM / GM / HR / Finance can use both web
            //   and the API. Mobile API login (API\LoginController) is not
            //   affected by this check.
            //   Rank source: config('settings.Position_Rank').
            $loginEmployee = $resort_admin->GetEmployee;
            $empRank = $loginEmployee->rank ?? null;
            // Default [5, 6] = SUP, LINE WORKERS (auth.app_only_ranks policy).
            $appOnlyRanks = $empRank !== null ? array_map('intval', (array) PolicyResolver::get('auth.app_only_ranks', $loginEmployee)) : [];
            if ($empRank !== null && in_array((int) $empRank, $appOnlyRanks, true)) {
                return response()->json([
                    'success' => false,
                    'msg' => 'Web portal access is not available for this role. Please use the HRVMS-Wisdom AI mobile app to sign in.'
                ]);
            }

            // 6. Successful login
            Auth::guard('resort-admin')->login($resort_admin, $request->remember);
            Common::alertNewLoginLocation($resort_admin, 'resort', (string) $request->email, $request);
            Common::logLoginAttempt('resort', $request->email, true, $request);
            Common::registerSuccessfulLogin($resort_admin);

            // Security hardening (S4): a freshly-created account (via the
            // Add Employee wizard, bulk import, or a new resort) is flagged
            // must_change_password — the credential email sent that
            // password in plaintext, so force a change before letting them
            // into the normal dashboard flow, regardless of role.
            if ($resort_admin->must_change_password) {
                return response()->json([
                    'success' => true,
                    'msg' => 'Please set a new password before continuing.',
                    'must_change_password' => true,
                    'redirect_url' => route('resort.user.profile')
                ]);
            }

            // 7. Redirect based on type & rank
            if ($resort_admin->type === 'sub' && $resort_admin->is_employee === 1) {
                $employee = DB::table('employees')
                    ->where('Admin_Parent_id', $resort_admin->id)
                    ->first();

                if (!$employee) {
                    return response()->json([
                        'success' => false,
                        'msg' => 'No employee record found for this staff member'
                    ]);
                }

                $Rank = config('settings.Position_Rank');
                $AvailableRank = $Rank[$employee->rank] ?? '';
                $redirectRoute = $this->checkRankWiseRoute($resort_admin);

                if($redirectRoute) 
                {
                    return response()->json([
                        'success' => true,
                        'msg' => 'Logged in',
                        'redirect_url' => route($redirectRoute)
                    ]);
                }
                else
                {
                        $this->logout();

                      return response()->json([
                            'success' => false,
                            'msg' => 'No access found please contact your administrator'
                        ]);
                }
                   $this->logout();
                return response()->json([
                    'success' => false,
                    'msg' => 'No route mapped for this employee rank'
                ]);
            }

            // 8. Default route for super admins
            $defaultRedirect = ($resort_admin->type === 'super' && $resort_admin->is_employee === 0)
                ? 'resort.master.admin_dashboard'
                : 'resort.master.hr_dashboard';

            return response()->json([
                'success' => true,
                'msg' => 'Logged in',
                'redirect_url' => route($defaultRedirect)
            ]);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());

            return response()->json([
                'success' => false,
                'msg' => 'An error occurred. Please try again later.'
            ]);
        }
    }


    // public function GetAuthPermissions($Resort_id,$department_id,$Position_id)
    // {
    //       $accessible = ResortPagewisePermission::join('resort_interal_pages_permissions as t1', 't1.resort_id', '=', 'resort_pagewise_permissions.resort_id')
    //             ->where('resort_pagewise_permissions.resort_id', $Resort_id)
    //             ->where('t1.Dept_id', $department_id)
    //             ->where('t1.position_id', $Position_id)
    //             ->get(['resort_pagewise_permissions.Module_id','t1.page_id','t1.Permission_id','resort_pagewise_permissions.page_permission_id']);


    //     $permissions=array();
    //     if($accessible->isNotEmpty())
    //     {

    //         foreach ($accessible as $value) {
    //             if (!isset($permissions[$value->Module_id]))
    //             {
    //                  $permissions[$value->Module_id] = [];
    //             }


    //             if( !in_array($value->page_id, $permissions[$value->Module_id]))
    //             {
    //                 if( $value->page_permission_id == $value->page_id)
    //                 {
    //                     dd($value->getPagePermission);
    //                     $permissions[$value->Module_id][] = $value->getPagePermission->page_name;
    //                 }
    //             }

    //         }

    //     }
    //     return   $permissions;
    // //     //  $Permissions = ResortInteralPagesPermission::where("resort_id",$Resort_id)
    // //     //  ->whereHas('resort_internal_pages', function($q) use($Permission_id, $Position_id) {
    // //     //     $q->where('permission_id', $Permission_id)
    // //     //     ->where('position_id', $Position_id);// Poistion id to specific
    // //     // })
    // //     //     ->where('Dept_id', $department_id)
    // //     //     ->where('position_id', $Position_id)
    // //     //     ->get(['resort_id','Dept_id','position_id','page_id','Permission_id'])->toArray();
    // //     // return   $Permissions;

    // //     // return $accessible = ResortPagewisePermission::whereResortId($Resort_id)->get(['resort_id','Module_id'])->toArray();
    // }

    public function showLoginForm()
    {
      if (Auth::guard('resort-admin')->check())
      {
        // Same landing rule as login() (QA M2-L3); CR 11: never a module-bound page.
        $user = Auth::guard('resort-admin')->user();
        if ($user->type === 'sub' && $user->is_employee === 1) {
          return redirect()->route($this->checkRankWiseRoute($user) ?: 'resort.master.hr_dashboard');
        }
        return redirect()->route(($user->type === 'super' && $user->is_employee === 0) ? 'resort.master.admin_dashboard' : 'resort.master.hr_dashboard');
      }
      $settings = Settings::first();
       return view('resorts.auth.login', compact('settings'));
    }

    public function permissionDenied()
    {
      $page_title = 'Permission Deny';
      $page_header = 'Permission Denied';

      return view('admin.permission_deny')->with(compact('page_title', 'page_header'));
    }

    public function ResortProfile()
    {
        $page_title = 'Profile';
        $profile =  Auth::guard('resort-admin')->user();
        return view('resorts.workforce_planning.profile',compact('profile','page_title'));
    }

    public function UpdateResortProfile(Request $request)
    {
        // dd($request);
        $path_profile_image = config('settings.ResortProfile_folder');
        $path_signature_image = config('settings.Resortsignature_folder');
       
            // W1-4: names are shown across the app (notifications, chat, PDFs) — letters, spaces, dots, hyphens and apostrophes only.
            // Verify-3 L14: only a changed name is checked — a legacy stored name must not block an unrelated save.
            $me = Auth::guard('resort-admin')->user();
            // Verify-4 W2-D: an array value fails 'string' (422) instead of a 500 from the (string) cast.
            $nameRule = fn ($field) => is_string($request->input($field)) && trim($request->input($field)) === trim((string) ($me->{$field} ?? ''))
                ? [] : [Common::PERSON_NAME_RULE];
            $nameCheck = \Validator::make($request->all(), [
                'first_name'  => array_merge(['required', 'string', 'max:255'], $nameRule('first_name')),
                'middle_name' => array_merge(['nullable', 'string', 'max:255'], $nameRule('middle_name')),
                'last_name'   => array_merge(['nullable', 'string', 'max:255'], $nameRule('last_name')),
            ], [
                'regex' => 'A name can only contain letters, spaces, dots, hyphens and apostrophes.',
            ]);
            if ($nameCheck->fails()) {
                // 'errors' too: the profile form's error handler lists responseJSON.errors (Verify-2: the toast was empty).
                return response()->json(['success' => false, 'msg' => $nameCheck->errors()->first(), 'errors' => $nameCheck->errors()], 422);
            }

            $resortAdmin = Auth::guard('resort-admin')->user();
            $resortAdmin->first_name = $request->first_name;
            $resortAdmin->middle_name = $request->middle_name;
            $resortAdmin->last_name = $request->last_name;
            // Login email is not self-editable (the field is readonly on the form). Accepting it let a stolen
            // session switch the email and take the account over via "forgot password".
            $resortAdmin->personal_phone = $request->personal_phone;
            $resortAdmin->address_line_1 = $request->address_line_1;
            $resortAdmin->address_line_2 = $request->address_line_2;
            $resortAdmin->city = $request->city;
            $resortAdmin->state = $request->state;
            $resortAdmin->country = $request->country;
            $resortAdmin->zip = $request->zip;
            if ($request->file('profile_picture'))
            {

                if($resortAdmin->is_master_admin == 1)
                {
                    $response['success'] = false;
                    $response['html']= '' ;
                    $response['msg'] = __('Sorry Super Admin can not update profile picture');
                    return response()->json($response);
                }
                    $emp = Employee::where('Admin_Parent_id', $resortAdmin->id)->first();

                    $main_folder = $resortAdmin->resort->resort_id;
                    $basePath = $main_folder . '/public/categorized/' .$emp->Emp_id.'/Profile';
                    $path     = Common::UploadProfileAwsPic($basePath,$request->profile_picture);
        
                    if($path['status'] == false)
                    {
                        return response()->json(['success' => false, 'msg' => $path['msg']]);
                    }
                    $resortAdmin->profile_picture =$path['path'];
            }
            // Signature upload moved to its own preview/confirm flow
            // (signaturePreview()/signatureConfirm() below) — this form no
            // longer accepts a raw signature_img file directly. A plain
            // single-shot save-whatever-was-uploaded here would skip the
            // required background-removal + "is this clear?" confirm step
            // the spec requires, and would need re-running through that
            // flow anyway.

            // (a DB::commit() here had no matching beginTransaction — it committed whatever transaction the caller had open)
            $saveResortAdmin = $resortAdmin->save();
            $response['success'] = true;
            $response['html']= '' ;
            $response['msg'] = __('Profile Updated successfully');
            return response()->json($response);

        DB::beginTransaction();
        try
        { }
        catch (\Exception $e)
        {
            DB::rollBack();
            $response['success'] = false;
            $response['msg'] = __('Somthing Wrong ', ['name' => 'Wrong']);
            return response()->json($response);
        }

    }

    /**
     * Web counterpart of API\ProfileController::signaturePreview() — same
     * spec, same two-round-trip shape (see the e-signature docs), only the
     * guard differs (resort-admin session here instead of api/Passport).
     * Step 1: upload the raw photo, get back a background-removed preview.
     * Nothing is saved as the real signature until signatureConfirm().
     */
    public function signaturePreview(Request $request)
    {
        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'signature_image' => 'required|file|mimes:jpg,jpeg,png,gif,webp,heic,heif|max:10240',
        ], [
            'signature_image.mimes' => 'The image must be a type of:jpg,jpeg,png,gif,webp,heic,heif',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {
            $resortAdmin = Auth::guard('resort-admin')->user();
            $emp = Employee::where('Admin_Parent_id', $resortAdmin->id)->first();
            if (!$emp) {
                return response()->json(['success' => false, 'msg' => 'Employee not found'], 200);
            }

            $rawContents = file_get_contents($request->file('signature_image')->getRealPath());
            $processed = Common::removeSignatureBackground($rawContents);
            if ($problem = Common::signatureImageProblem($processed)) {
                return response()->json(['success' => false, 'msg' => $problem], 422);
            }

            $token = Str::random(40);
            $mainFolder = $resortAdmin->resort->resort_id;
            $tempPath = $mainFolder . '/public/categorized/' . $emp->Emp_id . '/SignaturePreview/' . $token . '.png';
            StorageHelper::put($tempPath, Common::encryptFileBytes($processed));

            // Same 10-minute window + resort_admin-scoped cache key as the
            // mobile endpoint — the two platforms share this exact flow.
            Cache::put('signature_preview_' . $token, [
                'resort_admin_id' => $resortAdmin->id,
                'temp_path' => $tempPath,
            ], now()->addMinutes(10));

            // $tempPath now holds encrypted bytes — same decrypt-to-temp
            // reasoning as the mobile endpoint (ProfileController).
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
            return response()->json(['success' => false, 'msg' => 'Server error'], 500);
        }
    }

    /**
     * Step 2 — user confirmed the processed preview looks right. Persists
     * it as the real signature_img. No reject endpoint by design — on "No"
     * the frontend just discards the preview and lets the user retry.
     */
    public function signatureConfirm(Request $request)
    {
        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'preview_token' => 'required|string',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {
            $resortAdmin = Auth::guard('resort-admin')->user();
            $cacheKey = 'signature_preview_' . $request->preview_token;
            $preview = Cache::get($cacheKey);

            if (!$preview || (int) $preview['resort_admin_id'] !== (int) $resortAdmin->id) {
                return response()->json(['success' => false, 'msg' => 'Preview expired, please retake'], 200);
            }

            $emp = Employee::where('Admin_Parent_id', $resortAdmin->id)->first();
            if (!$emp) {
                return response()->json(['success' => false, 'msg' => 'Employee not found'], 200);
            }

            $mainFolder = $resortAdmin->resort->resort_id;
            $finalPath = $mainFolder . '/public/categorized/' . $emp->Emp_id . '/Signature/signature.png';
            // temp_path already holds encrypted bytes (see
            // signaturePreview()) — straight copy, no decrypt/re-encrypt
            // round trip needed since both ends use the same key.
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
                'msg' => 'Signature saved',
                'signature_url' => StorageHelper::temporaryUrl($viewFinalPath, 30),
            ]);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'msg' => 'Server error'], 500);
        }
    }

    public function checkRankWiseRoute($admin)
    {
        $redirectRoute = null;
        
        // Initialize default route
        $defaultRoute = 'resort.master.hod_dashboard';
        
        // Check if admin is master admin
        switch (true) {
            case ($admin->is_master_admin == 1):
            $redirectRoute = 'resort.master.hr_dashboard';
            break;
            
            case ($admin->is_master_admin == 0):
            $position_name = $admin->GetEmployee->position->position_title ?? null;
            $resort_access = Resort::where('id', $admin->resort_id)->first('Position_access');
            // The HR department's HOD gets the HR Master Dashboard, Position_access configured or not.
            $employee = $admin->GetEmployee;
            $isHrDeptHod = $employee && (int) $employee->rank === 2 && \App\Helpers\Common::isHRDepartment($employee->Dept_id);

            if (!$resort_access) {
                $redirectRoute = $isHrDeptHod ? 'resort.master.hr_dashboard' : $defaultRoute;
                break;
            }
            
            $Access_position = Position::where('status', 'Active')
                ->where('id', $resort_access->Position_access)
                ->first();
                
            // The resort's designated HR position, or the HR department's HOD.
            if (($Access_position && $Access_position->position_title == $position_name) || $isHrDeptHod) {
                $redirectRoute = 'resort.master.hr_dashboard';
            } else {
                $redirectRoute = $defaultRoute;
            }
            break;
            
            default:
            $redirectRoute = $defaultRoute;
            break;
        }
        
        // Check position access if not already determined
        if (!$redirectRoute) {
            $Access_position = Position::where('status', 'Active')
            ->where('id', $admin->Position_access)
            ->first();
            
            switch (true) {
            case (!$Access_position):
                $redirectRoute = $defaultRoute;
                break;
                
            case (in_array($Access_position->position_title, [
                'Director Of Human Resources', 
                'Human Resources Manager',
                'General Manager',
                'Director Of Finance'
            ])):
                $redirectRoute = 'resort.master.hr_dashboard';
                break;
                
            default:
                $redirectRoute = $defaultRoute;
                break;
            }
        }
        
        
        // switch($Rank)

        // {
        //     case 'HOD':
        //         $redirectRoute = 'resort.master.hod_dashboard';
        //         break;

        //     case 'GM':
        //         $redirectRoute = 'resort.master.gm_dashboard';
        //         break;
           
        //     case 'HR':
        //         $redirectRoute = 'resort.master.hr_dashboard';
        //         break;
            
        //     case 'MGR':
        //         $redirectRoute = 'resort.master.hod_dashboard';
        //         break;

        //     case 'EXCOM':
        //         $redirectRoute = 'resort.master.hod_dashboard';
        //         break;
        //     case 'EDHOD':    // Engineering Department HOD Only
        //         $redirectRoute = 'resort.accommodation.hoddashboard';
        //         break;
        //     default:
        //         break;
        // }

        return  $redirectRoute;


    }

    public function changePassword(Request $request)
    {
        $user = auth()->guard('resort-admin')->user(); // Adjust guard if needed

        // Same policy as the web reset flow and the mobile change-password
        // endpoint (S8): min 12, mixed case, numbers, checked against known
        // breaches — this form was still on the old min:8 + regex rule.
        $validator = \Validator::make($request->all(), [
            'old_password' => ['required'],
            'password' => [
                'required',
                'different:old_password',
                PasswordRule::min(12)->mixedCase()->numbers()->uncompromised(),
            ],
            'confirmpassword' => ['required', 'same:password']
        ], [
            'password.different' => 'New password must be different from old password.',
            'confirmpassword.same' => 'Confirm password must match new password.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        // Wrong current passwords count toward the same lockout as login (the mobile endpoint already does this),
        // so a stolen session can't guess the password here without limit.
        if (Common::isAccountLocked($user)) {
            return response()->json(['success' => false, 'msg' => 'Too many wrong passwords. Please try again in a few minutes.']);
        }
        if (!Hash::check($request->old_password, $user->password)) {
            Common::registerFailedLogin($user);
            return response()->json([
                'success' => false,
                'msg' => 'Old password is incorrect.'
            ]);
        }
        Common::registerSuccessfulLogin($user);

        if (\App\Models\ResortAdmin::isSharedDemoLogin($user->email)) {
            return response()->json(['success' => false, 'msg' => 'Demo logins share one password, so it cannot be changed.']);
        }

        // ✅ Update password
        $user->password = Hash::make($request->password);
        $user->must_change_password = false;
        $user->save();

        // Revoke every live mobile token — the old password shouldn't keep
        // working on the phone after it's changed here (S4-03).
        try {
            Common::revokeAllApiTokens($user);
        } catch (\Exception $e) {
            \Log::warning('revokeAllApiTokens failed on self-service password change: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'msg' => 'Password changed successfully.'
        ]);
    }

    public function AccessDeined()
    {
        return view('notaccess');
    }
}

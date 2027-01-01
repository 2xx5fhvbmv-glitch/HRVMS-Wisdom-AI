<?php
namespace App\Helpers;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Facades\Mail;
use App\Models\AdminModule;
use App\Models\AdminModulePermission;
use App\Models\AdminRoleModulePermission;
use App\Models\AdminRoles;
use App\Models\Admin;
use App\Models\EmailTemplate;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Resort;
use App\Models\ResortAdmin;
use App\Models\Settings;
use App\Models\Notification;
use App\Jobs\TaEmailSent;
use NumberFormatter;

use DateTime;
use DateTimeZone;
use Log;
use File;
use Carbon\Carbon;
use App\Models\Vacancies;
use Illuminate\Support\Str;
use App\Models\ManningandbudgetingConfigfiles;
use App\Models\ModulePages;
use App\Models\ResortPagewisePermission;
use App\Models\ResortInteralPagesPermission;
use App\Models\Employee;
use App\Models\ResortsParentNotifications;
use App\Models\ResortsChildNotifications;
use App\Models\HrReminderRequestManning;
use App\Models\ResortSiteSettings;
use App\Models\BudgetStatus;
use App\Models\Questionnaire;
use App\Models\TaEmailTemplate;
use App\Models\HiringSource;
use App\Models\ApplicantInterViewDetails;
use URL;
use App\Models\ManningResponse;
use App\Models\JobAdvertisement;
use App\Models\ResortSmtpConfig;
use App\Models\PositionMonthlyData;
use App\Models\DutyRoster;
use App\Models\DutyRosterEntry;
use App\Models\ParentAttendace;
use App\Models\ChildAttendace;
use GuzzleHttp\Client;
use App\Models\EmployeeLeave;
use App\Models\LeaveCategory;
use App\Models\ResortBenifitGrid;
use App\Models\ColorTheme;
use App\Models\PublicHoliday;
use App\Models\PayrollServiceCharge;
use App\Models\GrivanceSubmissionModel;
use App\Models\GrievanceCommitteeMemberChild;
use App\Models\GrievanceCommitteeMemberParent;
use App\Models\GrivanceInvestigationChildModel;
use App\Models\GrivanceInvestigationModel;
use App\Models\ResortNotification;
use App\Models\ResortModule;
use App\Models\Modules;
use App\Models\FilemangementSystem;
use App\Models\ChildFileManagement;
use App\Models\Announcement;
use App\Models\FilePermissions;
use Illuminate\Support\Facades\Storage;
use App\Models\Incidents;
use App\Models\disciplinarySubmit;
use App\Models\DisciplinaryEmailmodel;
use Illuminate\Support\Facades\Http;
use App\Models\AuditLogs;
use App\Models\FileVersion;
use App\Models\MonthlyCheckingModel;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Models\ResortBudgetCost;
use App\Models\PaymentRequest;
use App\Models\ResortPosition;
use App\Models\Position;
use App\Models\User;

class Common
{
    /**
     * Next sequential employee id for a resort, e.g. "DR-32".
     *
     * Numbers off the highest EXISTING Emp_id for the resort (MAX of the
     * numeric suffix) + 1 — NOT the table primary key. Several hire paths used
     * `last employee row->id + 1`, which leaked the global auto-increment id
     * (producing e.g. DR-485 in a resort with ~30 staff). Includes soft-deleted
     * rows so a freed number is never reused (avoids Emp_id collisions), and
     * uses the resort's own prefix.
     */
    /**
     * Collapses employees.employment_type down to the 3 manning-budget
     * categories (Permanent/Casual/Intern). Not a stored column — derive
     * this everywhere the manning/budget/attendance code needs to know
     * which bucket an employee belongs to, so a later employment_type
     * change (e.g. Casual converted to Full-Time) moves them buckets
     * automatically instead of needing a second field kept in sync.
     */
    public static function manningCategory(string $employmentType): string
    {
        return match ($employmentType) {
            'Casual'     => 'Casual',
            'Internship' => 'Intern',
            default      => 'Permanent', // Full-Time, Part-Time, Contract, Probationary, Temporary
        };
    }

    /**
     * The literal employees.employment_type enum values that belong to one
     * manning category — the inverse of manningCategory(), for building a
     * ->whereIn('employment_type', ...) filter. Single source of truth so
     * a query filtering "just the Permanent employees for this position"
     * can't drift out of sync with what manningCategory() actually buckets.
     */
    public static function manningCategoryEmploymentTypes(string $category): array
    {
        return match ($category) {
            'Casual' => ['Casual'],
            'Intern' => ['Internship'],
            default  => ['Full-Time', 'Part-Time', 'Contract', 'Probationary', 'Temporary'],
        };
    }

    /**
     * Same 3-bucket mapping as manningCategory(), but for the separate,
     * differently-spelled enum on vacancies.employee_type /
     * offline_interviews.employee_type — NOT the employees.employment_type
     * value. Used to pick which manning_responses (Permanent/Casual/Intern)
     * row a vacancy's requested headcount should validate against.
     */
    public static function manningCategoryForVacancy(string $vacancyEmployeeType): string
    {
        $type = strtolower($vacancyEmployeeType);

        if (str_contains($type, 'intern') || str_contains($type, 'trainee')) {
            return 'Intern';
        }
        if (str_contains($type, 'casual') || str_contains($type, 'temporary')) {
            // 'Casual/Agency' and 'Temporary / Project' both draw from the
            // Casual manning pool — confirmed decision for the latter, it
            // doesn't cleanly fit the 3-bucket model otherwise.
            return 'Casual';
        }
        // 'Permanant' and 'Replacement' (backfilling a named permanent
        // employee) both draw from the Permanent pool.
        return 'Permanent';
    }

    /**
     * Shared by API\TimeAndAttendanceController::hodMarkAttendancePresent()
     * and Resorts\TimeAndAttendance\AttandanceRegisterController::nonPermanentMark()
     * so a Casual/Intern manual OT entry validates identically from mobile
     * and web. Returns an error message, or null when valid. Normal vs
     * holiday OT rate is NOT decided here — payroll derives that later with
     * the same rule the Permanent flow uses.
     */
    public static function validateOvertimeHours($value): ?string
    {
        if (!is_numeric($value)) {
            return 'ot_hours must be a number.';
        }
        $value = (float) $value;
        if ($value < 0 || $value > 12) {
            return 'ot_hours must be between 0 and 12.';
        }
        if (abs($value * 4 - round($value * 4)) > 1e-9) {
            return 'ot_hours must be in 0.25 hour increments.';
        }
        return null;
    }

    /**
     * parent_attendaces.OverTime/duty_roster_entries.OverTime store OT as an
     * "H:i" string everywhere else in this codebase (see ImportAttandance,
     * DutyRosterController::StoreOverTime) — never decimal hours. Convert
     * here so a manually entered 2.5 lands as "02:30", matching every other
     * writer of this column.
     */
    public static function decimalHoursToTimeString(float $hours): string
    {
        $totalMinutes = (int) round($hours * 60);
        return sprintf('%02d:%02d', intdiv($totalMinutes, 60), $totalMinutes % 60);
    }

    public static function nextEmployeeId($resortId): string
    {
        $prefix   = optional(Resort::find($resortId))->resort_prefix ?: 'DR';
        $startPos = strlen($prefix) + 2; // 1-indexed position of the number after "PREFIX-"

        $maxNum = Employee::withTrashed()
            ->where('resort_id', $resortId)
            ->where('Emp_id', 'like', $prefix . '-%')
            ->selectRaw("MAX(CAST(SUBSTRING(Emp_id, {$startPos}) AS UNSIGNED)) as max_num")
            ->value('max_num');

        return $prefix . '-' . (((int) $maxNum) + 1);
    }

    /**
     * License-cap check before adding a new employee. The super-admin resort
     * form carries an optional "No Of Users" cap (resorts.no_of_users);
     * 0 / NULL means unlimited. Counts every non-Terminated / non-Inactive
     * employee (Onboarding included — they occupy a seat).
     *
     * Returns NULL when one more employee may be added, or a human-readable
     * error message when the cap is already reached.
     */
    public static function employeeLimitError($resortId): ?string
    {
        $limit = (int) Resort::where('id', $resortId)->value('no_of_users');
        if ($limit <= 0) {
            return null;
        }

        $active = Employee::where('resort_id', $resortId)
            ->whereNotIn('status', ['Terminated', 'Inactive'])
            ->count();

        if ($active >= $limit) {
            return "Employee limit reached ({$active} / {$limit}). Contact the administrator to increase the organization's user limit.";
        }

        return null;
    }

    /**
     * Issue (or re-issue) an employee's first-time login credentials: fresh
     * password, revoke live API tokens, email it. Shared by the profile's
     * Send Credentials tab (People\Employee\EmployeeController::sendCredentials)
     * and the bulk SendPendingCredentialsJob so both behave identically.
     * Caller owns the resort scoping of $employee.
     */
    public static function issueLoginCredentials(Employee $employee, $resort): array
    {
        $resortAdmin = $employee->resortAdmin;
        if (!$resortAdmin || !$resortAdmin->email) {
            return ['ok' => false, 'message' => 'Employee does not have a valid email address.'];
        }

        // Casual/Intern staff get no mobile app access at all — their
        // reporting manager marks attendance/leave on their behalf.
        // Derived from employment_type rather than a stored flag so a
        // later conversion (e.g. Casual -> Full-Time) grants access
        // automatically. The ResortAdmin record itself still exists
        // (name/photo/email resolution throughout the app depends on
        // it) — only the credential dispatch is skipped.
        if (self::manningCategory($employee->employment_type) !== 'Permanent') {
            return ['ok' => false, 'message' => 'Mobile app credentials are not issued for Casual/Intern employees.'];
        }

        // W4: a new hire on an onboarding itinerary gets credentials only once bed / pickup / documents are ready
        // (missing items become HR tasks). Resets and employees without an itinerary are not affected.
        if ($hold = \App\Services\OnboardingService::credentialGate($employee)) {
            return ['ok' => false, 'message' => $hold];
        }

        $plainPassword = self::generateUniquePassword(8);
        $resortAdmin->password = \Hash::make($plainPassword);
        $resortAdmin->must_change_password = true; // it was emailed in clear
        $resortAdmin->failed_login_attempts = 0;   // a reset also unlocks the account (login QA rule 2)
        $resortAdmin->locked_until = null;
        $resortAdmin->save();
        // Revoke every live mobile token — a reset password means the
        // old one must stop working everywhere, same as self-service
        // password change (S4-03).
        try {
            self::revokeAllApiTokens($resortAdmin);
        } catch (\Exception $e) {
            \Log::warning('revokeAllApiTokens failed on HR password reset: ' . $e->getMessage());
        }
        // Hydrate GetEmployee so the notification template can read
        // Emp_id for the mobile-app login section of the email.
        $resortAdmin->setRelation('GetEmployee', $employee);
        $resortAdmin->sendResortemployee($resort, $resortAdmin, $plainPassword);

        return ['ok' => true, 'message' => 'Credentials sent successfully.'];
    }

    /**
     * Single write path for "create or update an employee's core profile,"
     * shared by the manual Add Employee wizard (People\Employee\
     * EmployeeController::store()) and the Master Import bulk importer
     * (App\Imports\EmployeeImport) so both go through the same mechanics
     * instead of two copies that can drift. Callers own duplicate-handling
     * POLICY (store() rejects duplicate emails before ever calling this;
     * the importer upserts by resolving $existingResortAdmin itself) — this
     * function only owns the mechanical writes: resolve/insert ResortAdmin,
     * resolve/insert Employee, assign Emp_id, and provision the categorized
     * folder row exactly once (guarded — Employee's own `created` hook may
     * have already inserted it).
     */
    public static function persistEmployeeProfile(array $resortAdminData, array $employeeData, int $resortId, ?ResortAdmin $existingResortAdmin = null): array
    {
        if ($existingResortAdmin) {
            $existingResortAdmin->update($resortAdminData);
            $resortAdmin = $existingResortAdmin;
        } else {
            $resortAdminData['resort_id'] = $resortId;
            $resortAdmin = ResortAdmin::create($resortAdminData);
            // Security hardening (S4): both callers of this shared helper
            // (single Add Employee wizard and the bulk EmployeeImport)
            // email this account's generated password in plaintext right
            // after this call — force a change at first login. Direct
            // property assignment, not mass assignment.
            $resortAdmin->must_change_password = true;
            $resortAdmin->save();
        }

        $employeeData['Admin_Parent_id'] = $resortAdmin->id;

        $employee = Employee::where('Admin_Parent_id', $resortAdmin->id)->first();
        if ($employee) {
            $employee->update($employeeData);
            $employeeCreated = false;
        } else {
            // Resort Data Setup migrates staff with the client's own IDs; every
            // other caller leaves Emp_id unset and gets the next generated one.
            $employeeData['Emp_id'] = $employeeData['Emp_id'] ?? self::nextEmployeeId($resortId);
            $employee = Employee::create($employeeData);

            $folderExists = FilemangementSystem::where('resort_id', $resortId)
                ->where('Folder_Name', $employee->Emp_id)
                ->where('Folder_Type', 'categorized')
                ->exists();
            if (!$folderExists) {
                self::createFolderByName($resortId, $employee->Emp_id, 'categorized');
            }
            $employeeCreated = true;
        }

        return ['resortAdmin' => $resortAdmin, 'employee' => $employee, 'employeeCreated' => $employeeCreated];
    }

    /**
     * The resort's HR head position: EXCOM rank in the Human Resources
     * department. Gets full page access by default (grantDefaultPageAccess)
     * so a new resort has one person who can work in every module and hand
     * out access to everyone else.
     */
    public static function isHrHeadPosition(int $resortId, $deptId, $rank): bool
    {
        if ((int) $rank !== 1) {
            return false;
        }
        // Verify-2 M5: same exact-alias rule as every other HR check (a name merely containing "Human Resource" is not HR).
        return self::isHRDepartment($deptId, $resortId);
    }

    /**
     * Full access — view/create/edit/delete on every page of every module the
     * resort has — exactly what "select all" on the Permission page saves
     * (ResortInternalPermission::UpdateInternalPermissions). Only when the
     * position has no permissions yet: access the resort set itself is never
     * overwritten. Returns true when granted.
     */
    /**
     * R11-D2: text a spreadsheet would run as a formula (starts with = + - @ tab CR). Numbers like -5 and bare dash
     * placeholders ("-", "--") are not. Shared by App\Exports\Concerns\EscapesFormulas and the raw CSV writers.
     */
    public static function isSpreadsheetFormula($value): bool
    {
        return is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) && !is_numeric($value) && !preg_match('/^[-+]+$/', $value);
    }

    /** R11-D2: a row for fputcsv with formula-like text prefixed by ' (OWASP CSV-injection rule). */
    public static function csvSafeRow(array $row): array
    {
        return array_map(fn ($v) => self::isSpreadsheetFormula($v) ? "'" . $v : $v, $row);
    }

    /** W1-C: self-scoped pages (each controller narrows to the user's own / own team's data) that every position may view. F6: + My Tasks. */
    public const SELF_SERVICE_PAGE_ROUTES = ['Performance.Review.mySelf', 'Performance.Review.myTeam', 'resort.tasks.index',
        'resort.calendar.index', 'resort.hr_tickets.index', 'leave.travel_requests.index']; // wave B self-service pages

    /**
     * W1-C: the View tick on the self-service pages for one position — what 2026_12_11_100000 gave every position that
     * existed then, for positions created later (ResortPosition::booted). Only missing ticks are inserted.
     */
    public static function grantSelfServicePageAccess(int $resortId, int $positionId): void
    {
        $viewPerm = config('settings.resort_permissions.view');
        $deptId = DB::table('resort_positions')->where('resort_id', $resortId)->where('id', $positionId)->value('dept_id');
        if (!$viewPerm || !$deptId) {
            return;
        }
        foreach (DB::table('module_pages')->whereIn('internal_route', self::SELF_SERVICE_PAGE_ROUTES)->pluck('id') as $pageId) {
            $has = DB::table('resort_interal_pages_permissions')->where('resort_id', $resortId)->where('position_id', $positionId)
                ->where('page_id', $pageId)->where('Permission_id', $viewPerm)->exists();
            if (!$has) {
                DB::table('resort_interal_pages_permissions')->insert([
                    'resort_id' => $resortId, 'Dept_id' => $deptId, 'position_id' => $positionId, 'page_id' => $pageId,
                    'Permission_id' => $viewPerm, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public static function grantDefaultPageAccess(int $resortId, int $positionId): bool
    {
        $deptId = DB::table('resort_positions')->where('resort_id', $resortId)->where('id', $positionId)->value('dept_id');
        // The self-service view ticks every new position gets (grantSelfServicePageAccess) don't count as "has access".
        $selfService = DB::table('module_pages')->whereIn('internal_route', self::SELF_SERVICE_PAGE_ROUTES)->pluck('id');
        if (!$deptId || DB::table('resort_interal_pages_permissions')->where('resort_id', $resortId)->where('position_id', $positionId)
                ->whereNotIn('page_id', $selfService)->exists()) {
            return false;
        }
        DB::table('resort_interal_pages_permissions')->where('resort_id', $resortId)->where('position_id', $positionId)->delete(); // replaced below

        $modules = DB::table('resort_pagewise_permissions')->where('resort_id', $resortId)->distinct()->pluck('Module_id');
        $pages = DB::table('module_pages')->whereIn('Module_Id', $modules)->where('status', 'Active')->whereNull('deleted_at')->pluck('id');
        $rows = [];
        foreach ($pages as $pageId) {
            foreach (config('settings.resort_permissions') as $permissionId) {
                $rows[] = ['resort_id' => $resortId, 'Dept_id' => $deptId, 'position_id' => $positionId, 'page_id' => $pageId,
                    'Permission_id' => $permissionId, 'created_at' => now(), 'updated_at' => now()];
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('resort_interal_pages_permissions')->insert($chunk);
        }
        self::grantSelfServicePageAccess($resortId, $positionId); // put back if the module isn't one the resort has
        return (bool) $rows;
    }

    public static function isHrAdmin(): bool
	{
		
	    $user = auth()->guard('resort-admin')->user();

	    if (!$user || !$user->GetEmployee) {
	        return false;
	    }

	    $employee = $user->GetEmployee;

	    return
	        (int) $employee->main_rank === 3 &&
	        (int) $employee->rank === 1;
	}
	/**
	 * settings is a single global row (branding + date/time format) read
	 * by ~20 helpers below, several of them now called per-row in
	 * DataTables columns / notification loops — memoize per request
	 * instead of re-querying on every call.
	 */
	protected static $settingsCache = null;

	public static function getSettings()
	{
		if (self::$settingsCache === null) {
			self::$settingsCache = Settings::first();
		}
		return self::$settingsCache;
	}

	public static function getWebsiteLogo()
	{
		$settings = self::getSettings();
		$logo = $settings->header_logo ? url(config('settings.site_logo_folder')).'/'.$settings->header_logo : url('admin_assets/images/logo.svg');
		return $logo;
	}

	public static function getWebsiteFavicon()
	{
		$settings = self::getSettings();
		$siteFavicon = $settings->site_favicon ? url(config('settings.site_favicon_folder'))."/".$settings->site_favicon : asset('front_assets/images/favicon.png');
		return $siteFavicon;
	}

	public static function getAdminLogo()
	{
		$settings = self::getSettings();
		$logo = $settings->admin_logo ? url(config('settings.site_logo_folder'))."/".$settings->admin_logo : url('admin_assets/images/logo.svg');
		return $logo;
	}

	public static function getWebsiteContact()
	{
		$settings = self::getSettings();
		$data = $settings->contact_number ? $settings->contact_number : '01223 322200';
		return $data;
	}

	public static function getWebsiteEmail()
	{
		$settings = self::getSettings();
		$data = $settings->email_address ? $settings->email_address : 'info@rutherfordspunting.com';
		return $data;
	}

	public static function getTwitterLink()
	{
		$settings = self::getSettings();
		$data = $settings->linkedin_link ? $settings->linkedin_link : '#';
		return $data;
	}

	public static function getFacebookLink()
	{
		$settings = self::getSettings();
		$data = $settings->facebook_link ? $settings->facebook_link : '#';
		return $data;
	}

	public static function getInstagramLink()
	{
		$settings = self::getSettings();
		$data = $settings->instagram_link ? $settings->instagram_link : '#';
		return $data;
	}

	public static function getYoutubeLink()
	{
		$settings = self::getSettings();
		$data = $settings->youtube_link ? $settings->youtube_link : '#';
		return $data;
	}

	public static function getWebsiteLink()
	{
		$settings = self::getSettings();
		$data = $settings->website ? $settings->website : 'https://projects.spaculus.live/3/wisdomAI/admin';
		return $data;
	}

	/**
	 * Canonical display format (settings-driven, e.g. "28-Jul-26") for any
	 * date value — DB raw string, Carbon instance, or null. Use this
	 * instead of printing a date column directly, which shows the raw
	 * stored format (e.g. "2026-08-25") unformatted.
	 */
	public static function formatDate($date, $default = 'N/A')
	{
		if (empty($date)) {
			return $default;
		}
		try {
			return Carbon::parse($date)->format(self::getDateFormateFromSettings());
		} catch (\Exception $e) {
			return $default;
		}
	}

	/**
	 * Canonical display format for a time-only value (settings-driven —
	 * "2:30 PM" when time_format is '12', "14:30" otherwise). Companion to
	 * formatDate() for notification/message strings that embed a time
	 * alongside a date.
	 */
	public static function formatDisplayTime($time, $default = '')
	{
		if (empty($time)) {
			return $default;
		}
		try {
			$timeFormat = self::getTimeFromSettings() == '12' ? 'h:i A' : 'H:i';
			return Carbon::parse($time)->format($timeFormat);
		} catch (\Exception $e) {
			return $default;
		}
	}

	public static function getDateFormateFromSettings()
	{
		$settings = self::getSettings();
		$format = $settings->date_format ? $settings->date_format : 'Y-m-d';
		return $format;
	}

	public static function convertDateFormatetoDatepicker($format)
	{
		$desiredformat = str_replace(
			['d', 'm', 'y', 'Y'],
			['dd', 'mm', 'yy', 'yy'],
			$format
		);
		return $desiredformat;
	}

	public static function getDateAndSetFormateToDatepicker()
	{
		$settings = self::getSettings();
		$format = $settings->date_format ? $settings->date_format : 'Y-m-d';
		$desiredformat = str_replace(
			['d', 'm', 'y', 'Y'],
			['dd', 'mm', 'yyyy', 'yyyy'],
			$format
		);
		return $desiredformat;
	}

	public static function getTimeFromSettings()
	{
		$settings = self::getSettings();
		$format = $settings->time_format ? $settings->time_format : '24';
		return $format;
	}

	public static function getDateTimeFormateFromSettings()
	{
		$timeformat = Common::getTimeFromSettings();
		$dateformat = Common::getDateFormateFromSettings();

		if( $timeformat == '12' ) {
			$format = $dateformat.' h:i:s A';
		} else {
			$format = $dateformat.' H:i:s';
		}
		return $format;
	}

    public static function getTimeFromSettingsResort()
	{
		$settings = self::getSettings();

		$format = $settings->time_format ? $settings->time_format : '24';
		return $format;
	}

	public static function getCurDate()
	{
		$format = Common::getDateTimeFormateFromSettings();
		return date($format);
	}

	public static function getCurDateOnly()
	{
		$format = Common::getDateFormateFromSettings();
		return date($format);
	}

	public static function getWebsiteHeaderLogo()
	{
		$settings = self::getSettings();
		$logo = $settings->header_logo ? url(config('settings.site_logo_folder'))."/".$settings->header_logo : url('front_assets/images/logo.svg');
		return $logo;
	}

	public static function getWebsiteFooterLogo()
	{
		$settings = self::getSettings();
		$logo = $settings->footer_logo ? url(config('settings.site_logo_folder'))."/".$settings->footer_logo : url('files/logo.png');
		return $logo;
	}

	public static function getUserPicture()
	{
		if(Auth::guard('admin')->check() && request()->route()->getPrefix() === '/admin') {
			$admin = Auth::guard('admin')->user();
			$profilePicture = $admin->admin_profile;
		} else if(Auth::guard('customer')->check() && request()->route()->getPrefix() === '/customer') {
			$customer = Auth::guard('customer')->user();

			$profilePicture = $customer->profile_pic;
		} else {
			$profilePicture = url(config('settings.default_picture'));
		}
		return $profilePicture;
	}

	public static function getLoggedAdminName()
	{
		$name = '';
		if( Auth::guard('admin')->check() ) {
			return Auth::guard('admin')->user()->full_name;
		}else if(Auth::guard('customer')->check()){
			return Auth::guard('customer')->user()->full_name;
		}
	}

	public static function getAdminFavicon()
	{
		$settings = self::getSettings();
		$siteFavicon = $settings->site_favicon ? url(config('settings.site_favicon_folder'))."/".$settings->site_favicon : asset('admin_assets/images/favicon.png');
		return $siteFavicon;
	}

	public static function getUserPictureById($id)
	{
		$user = Users::where('id', $id)->first();

		if( $user->profile_pic != '' ) {
			$profilePicture = url( config('settings.user_picture_folder'))."/".$user->id."/".$user->profile_pic;;
		} else {
			$profilePicture = asset('admin_assets/files/default-pic.jpg');
		}

		return $profilePicture;
	}

	public static function getDashboardLink()
	{
		if(Auth::guard('admin')->check() && request()->route()->getPrefix() == config('settings.route_prefix.admin')) {
			$route = route('admin.dashboard');
		}else if(Auth::guard('customer')->check() && request()->route()->getPrefix() == config('settings.route_prefix.customer')) {
			$route = route('customer.dashboard');
		} else {
			$route = "#";
		}
		return $route;
	}

	public static function getEditProfileLink()
	{
		if(Auth::guard('admin')->check() && request()->route()->getPrefix() == config('settings.route_prefix.admin')) {
			$route = route('admin.editProfile');
		} else if(Auth::guard('customer')->check() && request()->route()->getPrefix() == config('settings.route_prefix.customer')) {
			$route = route('customer.editProfile');
		} else {
			$route = "#";
		}
		return $route;
	}

	public static function getChangePasswordLink()
	{
		if(Auth::guard('admin')->check() && request()->route()->getPrefix() == config('settings.route_prefix.admin')) {
			$route = route('admin.changePassword');
		} else if(Auth::guard('customer')->check() && request()->route()->getPrefix() == config('settings.route_prefix.customer')) {
			$route = route('customer.changePassword');
		} else {
			$route = "#";
		}
		return $route;
	}

	public static function getLogoutLink()
	{
		if(Auth::guard('admin')->check() && (request()->route()->getPrefix() == config('settings.route_prefix.admin'))) {
			$route = route('admin.logout');
		} else if(Auth::guard('customer')->check() && (request()->route()->getPrefix() == config('settings.route_prefix.customer') || request()->route()->getName() == "home")) {
			$route = route('customer.logout');
		} else {
			$route = "#";
		}
		return $route;
	}

	public static function getUserName()
	{
		if(Auth::guard('admin')->check() && request()->route()->getPrefix() == config('settings.route_prefix.admin')) {
			$name = Auth::guard('admin')->user()->first_name;
		}else if(Auth::guard('customer')->check() && request()->route()->getPrefix() == config('settings.route_prefix.customer')) {
			$name = Auth::guard('customer')->user()->full_name;
		} else {
			$name = "Unknown";
		}
		return $name;
	}


	/**
	 * Extension for an uploaded image, read from its content (never the client's file name); anything that isn't a plain
	 * image is refused. uploadFile() writes under public/, where nginx runs .php files.
	 */
	public static function imageExtension($file): string
	{
		$ext = strtolower((string) $file->guessExtension());
		abort_unless(in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true), 422, 'Please upload a JPG, PNG, GIF or WEBP image.');
		return $ext;
	}

	public static function uploadFile($file, $name, $path)
	{
        // dd($file, $name, $path);
		try {
			// Normalize the path (especially for Windows)
			$path = str_replace('\\', '/', rtrim($path, DIRECTORY_SEPARATOR));

			if (!file_exists($path)) {
				if (!mkdir($path, 0755, true) && !is_dir($path)) {
					throw new \Exception("Failed to create directory: $path");
				}
			}
			// If $file is an instance of UploadedFile, move it
			if ($file instanceof \Illuminate\Http\UploadedFile) {
				$file->move($path, $name);
				return $path . '/' . $name; // Return the full path where the file is stored
			}

			// If $file is a string and exists, copy it
			if (is_string($file) && file_exists($file)) {
				$destination = $path . '/' . $name;

				if (copy($file, $destination)) {
					return $destination; // Return the destination path after copy
				} else {
					throw new \Exception("Failed to copy file to: $destination");
				}
			}

			throw new \InvalidArgumentException("Invalid file provided: Must be an UploadedFile instance or a valid file path.");

		} catch (\Exception $e) {
			\Log::error("File upload error: " . $e->getMessage());
			return false; // Indicate failure
		}
	}

	public static function deleteFile($path)
	{
		if (is_file($path)) {
			unlink($path);
			return true;
		}
		return false;
	}

	public static function getUserPictureHeader()
	{
		$profilePicture = "";
		if(Auth::guard('admin')->check() && request()->route()->getPrefix() == config('settings.route_prefix.admin')) {
			$admin = Admin::find(Auth::guard('admin')->user()->id);
			$profilePicture = $admin->admin_image_name_path ?? "";
		}
		return $profilePicture;
	}

	public static function makeDiractory($path)
	{
		if( !File::isDirectory($path) ) {
			File::makeDirectory($path, 0777, true, true);
		}
	}

	public static function cutString($string)
	{
		$settings = self::getSettings();
		$length = $settings->tour_title_length ? $settings->tour_title_length : 20;

		if (strlen($string) > $length) {
			$string = substr($string, 0, $length);
			$string .= "...";
		}

		return ucwords($string);
	}

	public static function readMoreString($string, $rating_id)
	{
		$settings = self::getSettings();
		$length = $settings->review_length ? $settings->review_length : 50;

		if (strlen($string) > $length) {
			$string = substr($string, 0, $length);
			$string .= "...";
			$string .= '<div class="show_more_review_div"><a class="show_review" data-id="'.$rating_id.'" href="javascript:void(0)">Show more <i class="fas fa-angle-right"></i></a></div>';
		}

		return ucfirst($string);
	}

	public static function isMobileDevice($userAgent)
	{
		$mobileAgents = [
			'Android',
			'webOS',
			'iPhone',
			'iPad',
			'iPod',
			'BlackBerry',
			'Windows Phone',
		];

  		// Check if the User Agent contains any of the mobile device agents
		foreach ($mobileAgents as $agent) {
			if (strpos($userAgent, $agent) !== false) {
				return true;
			}
		}

		return false;
	}

	public static function getAllowedFileType()
	{
		$data = config('settings.allowed_extensions');
		return $data;
	}

	public static function getAllowedFileTypeExtensions()
	{
		$file_types = Common::getAllowedFileType();

		$file_types_with_dot = array_map(function($type) {
			return '.' . $type;
		}, $file_types);

		$file_type = implode(",", $file_types_with_dot);

		return $file_type;
	}

	public static function getAllowedImageType()
	{
		$data = config('settings.allowed_image_types');
		return $data;
	}

	public static function getAllowedImageTypeExtensions()
	{
		$file_types = Common::getAllowedImageType();

		$file_types_with_dot = array_map(function($type) {
			return '.' . $type;
		}, $file_types);

		$file_type = implode(",", $file_types_with_dot);

		return $file_type;
	}


	public static function generateUniqueCode($length, $tablename, $column)
	{
		do {
			$timestamp = now()->format('YmdHis');
			$randomString = Str::random(4);
			$dataToHash = $timestamp . $randomString;
			$hashedData = hash('sha256', $dataToHash);
			$uniqueCode = substr($hashedData, 0, $length);
		} while (self::codeExistsInDB($tablename, $uniqueCode, $column));

		return $uniqueCode;
	}

	public static function codeExistsInDB($tablename, $code, $column)
	{
		$count = DB::table($tablename)->where($column, $code)->count();
		return $count > 0;
	}

	public static function getDateFormats()
	{
		$data = config('settings.date_formats');
		return $data;
	}

	public static function getTimeFormats()
	{
		$data = config('settings.time_formats');
		return $data;
	}

	public static function getCurrency()
	{
		$data = config('settings.currency');
		return $data;
	}

	public static function hasPermission($moduleId, $permissionId)
	{
		if(Auth::guard('admin')->user()->type === "super" && Auth::guard('admin')->check() && request()->route()->getPrefix() == config('settings.route_prefix.admin')) {
			$accessible = true;
		} elseif (Role::whereKey(Auth::guard('admin')->user()->role_id)->where('status', 'inactive')->exists()) {
			$accessible = false;   // a deactivated role grants nothing (super-admin QA M3-M2)
		} else {
			$accessible = AdminRoleModulePermission::whereRoleId(Auth::guard('admin')->user()->role_id)->whereHas('module_permission',function($q) use($moduleId, $permissionId) {
				$q->whereModuleId($moduleId)->wherePermissionId($permissionId);
			})->first();
		}
		return $accessible;
	}

	public static function generateUniqueDefaultID()
	{
		$date = date('Ymd');
		$maxInspectionId = TempCasingsInspection::where('inspectionId', 'like', $date . '%')->max('inspectionId');
		$inspectionId = (int) substr($maxInspectionId, -4);
		$inspectionId = ($inspectionId >= 9999) ? 1 : $inspectionId + 1;
		$inspectionId = str_pad($inspectionId, 4, '0', STR_PAD_LEFT);
		$uniqueID = $date . $inspectionId;
		return $uniqueID;
	}

	public static function getSingleFiledValue($tablename, $column)
	{
		$data = DB::table($tablename)->groupBy($column)->pluck($column)->toArray();
		return $data;
	}

	public static function getDateAndSetFormateToSql($date)
	{
		$settings = self::getSettings();
		$format = $settings->date_format ? $settings->date_format : 'Y-m-d';
		$parsedDate = Carbon::createFromFormat($format, $date);
		return $parsedDate->format('Y-m-d');
	}

	public static function getAndSetDateToFormate($date)
	{
		$dateformat = Common::getDateFormateFromSettings();
		return Carbon::parse($date)->format($dateformat);
	}

	public static function getAdminProfileImage()
	{
		$admin = Auth::guard('admin')->user();
		$logo = $admin->profile_picture ? url(config('settings.admin_folder'))."/".$admin->profile_picture : url('admin_assets/images/user-img.avif');
		return $logo;
	}

	public static function getCustomerProfileImage()
	{
		$customer = Auth::guard('customer')->user();
		$logo = $customer->profile_pic ? url(config('settings.customer_folder'))."/".$customer->profile_pic : url('admin_assets/images/user-img.avif');
		return $logo;
	}

	public static function getDays()
	{
		$data = config('settings.days');
		return $data;
	}

	public static function convertTimeToSql($time)
	{
		return Carbon::createFromFormat('h:i A', $time)->format('H:i:s');
	}

	public static function convertTimeFromSql($time)
	{
		return Carbon::createFromFormat('H:i:s', $time)->format('h:i A');
	}

	public static function getDateRange($startDate)
	{
		$carbonDate = Carbon::parse($startDate);
		$range = [];

		for ($i = 0; $i < 8; $i++) {
			$day = $carbonDate->format('D');
			$date = $carbonDate->format('jS');
			$datesql = $carbonDate->format('Y-m-d');
			$range[] = [
				'day' => $day,
				'date' => $date,
				'datesql' => $datesql,
			];
			$carbonDate->addDay();
		}

		return $range;
	}

	public static function getDayStringFromDate($dateString)
	{
		$dateTime = new DateTime($dateString);
		return $dateTime->format('l');
	}

	public static function convertTo24HourFormat($time)
	{
		$dateTime = DateTime::createFromFormat('h:i A', $time);
		$formattedTime = $dateTime->format('H:i');
		return $formattedTime;
	}

	public static function getAllAdmins()
	{
		$data = Admin::orderBy('first_name', 'ASC')->get();
		return $data;
	}

	public static function getActiveCustomers()
	{
		$data = Customers::where('status', 'active')->orderBy('full_name', 'ASC')->get();
		return $data;
	}

	public static function getCustomerById($id)
	{
		$data = Customers::where('id', $id)->first();
		return $data;
	}

	public static function formattedDate($date)
	{
		$carbonDate = Carbon::parse($date);
		$formattedDate = $carbonDate->format('D jS M Y');
		return $formattedDate;
	}

	public static function getWordpressUrl()
	{
		return env("WEB_URL");
	}

	public static function getStates()
    {
        $data = config('states.states');
        return $data;
    }

	public static function generateUniquePassword($length)
	{
		// Audit run-4: CSPRNG (Str::password uses random_int), at least 16 characters,
		// letters + digits only (it goes into emails and is typed by hand). Was a
		// truncated sha256 of a timestamp + 4 random chars.
		return Str::password(max((int) $length, 16), true, true, false);
	}

	public static function getAuthorizedSignature()
	{
		$settings = self::getSettings();
		$authSign = $settings->auth_sign ? url(config('settings.auth_sign_folder'))."/".$settings->auth_sign : asset('front_assets/images/PowerLabs-logo.png');
		return $authSign;
	}

	public static function numberToWords($number)
    {
        $words = new NumberFormatter("en", NumberFormatter::SPELLOUT);
        return $words->format($number);
    }

	public static function updateResortModules()
	{
		$getdata = ResortModule::whereDate('created_at', '=', now())->first();
        $getdata = '';
        if(empty($getdata->id)){
            ResortModule::truncate();
            ResortPermission::truncate();
            ResortModulePermission::truncate();

			$resortmodule_array = [
				'Workforce Planning',
				'Budget/Payroll',
				'Talent Acquisition',
				'People',
				'Time & Attendance',
				'Leave',
				'Performance',
				'Disciplinary',
				'Learning',
				'Accommodation',
				'Pension',
				'Incident',
				'Talent Pool',
				'Survey',
				'Reports',
				'Audit',
				'Documents',
				'Billing',
				'Visa',
				'Security',
				'Special Features',
				'Settings',
				'Organization Profile',
				'Roles And Permission'
			];

			foreach($resortmodule_array as $rsmodulearray){
				$rsmodule['name']   = $rsmodulearray;
				ResortModule::create($rsmodule);
			}

			$rspermission_array     = [
				['name' => 'View','order' => 1],
				['name' => 'Create','order' => 2],
				['name' => 'Edit','order' => 3],
				['name' => 'Delete','order' => 4],
			];

			foreach($rspermission_array as $rspermissionarray){
				$rspermission['name']   = $rspermissionarray['name'];
				$rspermission['order']  = $rspermissionarray['order'];
				ResortPermission::create($rspermission);
			}

			$rsmodule_permissions_array = [
				['module_id' => 1,  'permission_id' => 1],
				['module_id' => 1,  'permission_id' => 2],
				['module_id' => 1,  'permission_id' => 3],
				['module_id' => 1,  'permission_id' => 4],

				['module_id' => 2,  'permission_id' => 1],
				['module_id' => 2,  'permission_id' => 2],
				['module_id' => 2,  'permission_id' => 3],
				['module_id' => 2,  'permission_id' => 4],

				['module_id' => 3,  'permission_id' => 1],
				['module_id' => 3,  'permission_id' => 2],
				['module_id' => 3,  'permission_id' => 3],
				['module_id' => 3,  'permission_id' => 4],

				['module_id' => 4,  'permission_id' => 1],
				['module_id' => 4,  'permission_id' => 2],
				['module_id' => 4,  'permission_id' => 3],
				['module_id' => 4,  'permission_id' => 4],

				['module_id' => 5,  'permission_id' => 1],
				['module_id' => 5,  'permission_id' => 2],
				['module_id' => 5,  'permission_id' => 3],
				['module_id' => 5,  'permission_id' => 4],

				['module_id' => 6,  'permission_id' => 1],
				['module_id' => 6,  'permission_id' => 2],
				['module_id' => 6,  'permission_id' => 3],
				['module_id' => 6,  'permission_id' => 4],

				['module_id' => 7,  'permission_id' => 1],
				['module_id' => 7,  'permission_id' => 2],
				['module_id' => 7,  'permission_id' => 3],
				['module_id' => 7,  'permission_id' => 4],

				['module_id' => 8,  'permission_id' => 1],
				['module_id' => 8,  'permission_id' => 2],
				['module_id' => 8,  'permission_id' => 3],
				['module_id' => 8,  'permission_id' => 4],

				['module_id' => 9,  'permission_id' => 1],
				['module_id' => 9,  'permission_id' => 2],
				['module_id' => 9,  'permission_id' => 3],
				['module_id' => 9,  'permission_id' => 4],

				['module_id' => 10,  'permission_id' => 1],
				['module_id' => 10,  'permission_id' => 2],
				['module_id' => 10,  'permission_id' => 3],
				['module_id' => 10,  'permission_id' => 4],

				['module_id' => 11,  'permission_id' => 1],
				['module_id' => 11,  'permission_id' => 2],
				['module_id' => 11,  'permission_id' => 3],
				['module_id' => 11,  'permission_id' => 4],

				['module_id' => 12,  'permission_id' => 1],
				['module_id' => 12,  'permission_id' => 2],
				['module_id' => 12,  'permission_id' => 3],
				['module_id' => 12,  'permission_id' => 4],

				['module_id' => 13,  'permission_id' => 1],
				['module_id' => 13,  'permission_id' => 2],
				['module_id' => 13,  'permission_id' => 3],
				['module_id' => 13,  'permission_id' => 4],

				['module_id' => 14,  'permission_id' => 1],
				['module_id' => 14,  'permission_id' => 2],
				['module_id' => 14,  'permission_id' => 3],
				['module_id' => 14,  'permission_id' => 4],

				['module_id' => 15,  'permission_id' => 1],
				['module_id' => 15,  'permission_id' => 2],
				['module_id' => 15,  'permission_id' => 3],
				['module_id' => 15,  'permission_id' => 4],

				['module_id' => 16,  'permission_id' => 1],
				['module_id' => 16,  'permission_id' => 2],
				['module_id' => 16,  'permission_id' => 3],
				['module_id' => 16,  'permission_id' => 4],

				['module_id' => 17,  'permission_id' => 1],
				['module_id' => 17,  'permission_id' => 2],
				['module_id' => 17,  'permission_id' => 3],
				['module_id' => 17,  'permission_id' => 4],

				['module_id' => 18,  'permission_id' => 1],
				['module_id' => 18,  'permission_id' => 2],
				['module_id' => 18,  'permission_id' => 3],
				['module_id' => 18,  'permission_id' => 4],

				['module_id' => 19,  'permission_id' => 1],
				['module_id' => 19,  'permission_id' => 2],
				['module_id' => 19,  'permission_id' => 3],
				['module_id' => 19,  'permission_id' => 4],

				['module_id' => 20,  'permission_id' => 1],
				['module_id' => 20,  'permission_id' => 2],
				['module_id' => 20,  'permission_id' => 3],
				['module_id' => 20,  'permission_id' => 4],

				['module_id' => 21,  'permission_id' => 1],
				['module_id' => 21,  'permission_id' => 2],
				['module_id' => 21,  'permission_id' => 3],
				['module_id' => 21,  'permission_id' => 4],

				['module_id' => 22,  'permission_id' => 3],

				['module_id' => 23,  'permission_id' => 1],
				['module_id' => 23,  'permission_id' => 2],
				['module_id' => 23,  'permission_id' => 3],
				['module_id' => 23,  'permission_id' => 4],

				['module_id' => 24,  'permission_id' => 1],
				['module_id' => 24,  'permission_id' => 2],
				['module_id' => 24,  'permission_id' => 3],
				['module_id' => 24,  'permission_id' => 4],

			];

			foreach($rsmodule_permissions_array as $rsmodulepermissionsarray){
				$rsmodulepermission['module_id']        = $rsmodulepermissionsarray['module_id'];
				$rsmodulepermission['permission_id']    = $rsmodulepermissionsarray['permission_id'];
				ResortModulePermission::create($rsmodulepermission);
			}
        }
	}

    /// Ak
    public static function GetNotifications($resortId, $type,$Msgid= 0,$Budget_id=0)
    {


        $resort =     Auth::guard('resort-admin')->user();


        if($type==1)
        {
            $notifications = Notification::join("notification_resort as t1","t1.notification_id", "=","notifications.id")
            ->orderBy('created_at', 'DESC')
            ->latest()
            ->limit( 15)
            ->groupBy("notifications.id")
            ->whereIn('t1.resort_id',$resortId)
            ->get([
                'notifications.id', 'notifications.name', 'notifications.content', 'notifications.start_date', 'notifications.end_date', 'notifications.font_color',
                'notifications.notice_color', 'notifications.sticky', 'notifications.status', 'notifications.created_at', 'notifications.updated_at','notifications.created_by'
            ]);
        }
        elseif ($type==2)
        {

            $notifications   =ResortsParentNotifications::join('resort_admins as t1','t1.id', '=', 'resorts_parent_notifications.user_id')
                            ->leftjoin('employees as t2','t2.Admin_Parent_id',"=",'t1.id')
                            ->leftjoin('resort_departments as t3','t3.id',"=",'t2.Admin_Parent_id')

                            ->where('resorts_parent_notifications.message_id',$Msgid)
                            ->first(['t3.name as DepartmentName','t1.first_name','t1.middle_name','t1.last_name','t1.id as loginid','t1.resort_id','resorts_parent_notifications.message_subject','resorts_parent_notifications.message_id']);

        }
        elseif ($type==3)
        {

            $notifications = ResortsParentNotifications::join('resort_admins as t1', 't1.id', '=', 'resorts_parent_notifications.user_id')
            ->join('employees as t2', 't2.Admin_Parent_id', '=', 't1.id')
            ->leftJoin('resort_departments as t3', 't3.id', '=', 't2.Dept_id')
            ->join('resorts_child_notifications as t4', 't4.Parent_msg_id', '=', 'resorts_parent_notifications.message_id')
            ->join('hr_reminder_request_mannings as t5', 't5.message_id', '=', 'resorts_parent_notifications.message_id')
            ->where('t4.Parent_msg_id', $Msgid)
            ->where('t4.response', "No")
            ->orderBy('t5.id', 'desc')
            ->first([
                't3.name as DepartmentName',
                't1.first_name',
                't1.middle_name',
                't1.last_name',
                't1.id as loginid',
                't1.resort_id',
                't5.reminder_message_subject',
                'resorts_parent_notifications.message_id'
            ]);

        }
        elseif ($type == 4)
        {

            // return if some department   will send response then Hr Dashboard List will update
            $PendingDepartmentResoponse=array();
            if(isset($Msgid) &&   $resortId == $resortId)
            {

                $totalPendingResponse =ResortsChildNotifications::where("Parent_msg_id", $Msgid)->where("response","No")->groupBy('Department_id')->orderBy('created_at', 'desc')->get();

                $totalsendtoDepartment =ResortsChildNotifications::where("Parent_msg_id", $Msgid)->groupBy('Department_id')->orderBy('created_at', 'desc')->get();
                $ManningPendingRequestCount = count($totalsendtoDepartment);


                $departmentIds=array();


                foreach($totalPendingResponse as $Dep)
                {
                    $PendingDepartmentResoponse[$Dep->id][]= $Dep->department->name;
                }
                $totalPendingResponse=count($totalPendingResponse);
            }
            else
            {
                $totalPendingResponse=0;
                $ManningPendingRequestCount=0;
            }


            $DepartmentIds= $resort->with('ResortDepartment')->pluck('id')->toArray();


            $Auth_departmentId = $resort->GetEmployee->Dept_id;

            $DepartmentIds = $resort->resort->ResortDepartment
            ->reject(function ($department) use ($Auth_departmentId) {
                return $department->id == $Auth_departmentId;
            })
            ->pluck('id') ->toArray();
            $totalDepartmentscount= count($DepartmentIds);
            $HODpendingResponse=$totalPendingResponse;

            $totalDepartments=count($DepartmentIds);
            $notifications['totalDepartments']= $totalDepartments;
            $notifications['totalDepartmentscount']= $totalDepartmentscount;

            $notifications['HODpendingResponse']= $HODpendingResponse;
            $notifications['totalPendingResponse']= $totalPendingResponse;
            $notifications['ManningPendingRequestCount']= $ManningPendingRequestCount;

            $notifications['PendingDepartmentResoponse']= $PendingDepartmentResoponse;

        }
        else if($type == 5)
        {

            $manningResponse1 = ManningResponse::where('id', $Budget_id)->first();


            $BudgetStatus =  BudgetStatus::where('resort_id', $resortId)
                ->where( 'Department_id',$manningResponse1->dept_id)
                ->where( 'Budget_id', $manningResponse1->id)
                ->get()
                ->toArray();

            $notifications['year']=  $manningResponse1->year;
            $notifications['BudgetStatus']=  $BudgetStatus;
        }
        else if($type == 6 )
        {
            $manningResponse1 = ManningResponse::where('id', $Budget_id)->first();

                $ResortsParentNotifications = ResortsParentNotifications::join('resort_admins as t1', 't1.id', '=', 'resorts_parent_notifications.user_id')
                ->join('employees as t2', 't2.Admin_Parent_id', '=', 't1.id')
                ->leftJoin('resort_departments as t3', 't3.id', '=', 't2.Dept_id')
                ->join('resorts_child_notifications as t4', 't4.Parent_msg_id', '=', 'resorts_parent_notifications.message_id')
                ->join('budget_statuses as t5', 't5.message_id', '=', 'resorts_parent_notifications.message_id')
                ->where('t4.Parent_msg_id', $Msgid)
                ->where('t5.resort_id', $resortId)
                ->where('t5.Department_id', $manningResponse1->dept_id)
                ->where('t4.response', "Yes")
                ->orderBy('t5.id',  'desc')
                ->first([
                    't3.name as DepartmentName',
                    't1.first_name',
                    't1.middle_name',
                    't1.last_name',
                    't1.id as loginid',
                    't1.resort_id',
                    't5.OtherComments as reminder_message_subject',
                    'resorts_parent_notifications.message_id',
                    't5.Budget_id'
                ]);




            $notifications['BudgetStatus']=  $ResortsParentNotifications;
        }
        else if($type == 7) // Talent Acquisition Module start
        {
            $config = config('settings.Position_Rank');

            $rank= $config[1];

            $rank = $resort->GetEmployee->rank;

            $notifications['FreshVacancies']=    Common::GetTheFreshVacancies($resortId,"Active",  $rank);
        }

        else if($type == 8)
        {
            $rank = $resort->GetEmployee->rank;

            if($rank == 3) // HR
            {
                $rank = 7; // Finance
            }
            // if($rank == 7 )
            // {
            //     $rank =8;
            // }
            $notifications['FreshVacancies']=    Common::GetTheFreshVacancies($resortId,"Active",  $rank);
        }
        else if($type == 9)
        {
            $notifications =  Common::GmApprovedVacancy($resortId,3,$take=""); //Hr  To show to dolist
        }


        return $notifications;
    }
    public static function GetAdminResortProfile($resortadminid)
	{
        $ResortAdmin = ResortAdmin::find($resortadminid);

        if ($ResortAdmin->profile_picture == null || $ResortAdmin->profile_picture == 0)
        {
            $ResortAdmin = url( config('settings.default_picture'));

        }
        else
        {
            $ResortAdmin = url(config('settings.ResortProfile_folder'))."/".$ResortAdmin->profile_picture;
        }

        return $ResortAdmin;
	}


    public static function GetResortLogo($resortid)
	{
        $resort = Resort::find($resortid);
        if (!$resort || !$resort->logo) {
            return url(config('settings.default_picture'));
        }
        // Resolve via the same disk we upload to. Read from config so the
        // value survives `php artisan config:cache` on prod — env() returns
        // null in cached-config mode, which is exactly why live was
        // rendering /public/uploads/... instead of the Wasabi URL.
        $basePath = config('settings.brand_logo_folder');
        $driver   = config('settings.storage_driver');
        $relPath  = $basePath . '/' . $resort->logo;

        if ($driver === 'local') {
            // brand_logo_folder is stored as "public/uploads/brand_logos"
            // because Common::uploadFile() uses it as a filesystem path
            // (and the Laravel app sits in a sibling of public/). For the
            // PUBLIC URL we must strip the leading "public/" — the web
            // server's document root IS the public/ directory, so
            // /public/uploads/... 404s on any standard deployment.
            $urlPath = preg_replace('#^public/#', '', $relPath);
            $url = url($urlPath);
            $stamp = optional($resort->updated_at)->getTimestamp();
            return $stamp ? $url . '?v=' . $stamp : $url;
        }

        // Wasabi / S3 — generate a pre-signed (temporary) URL.
        //
        // Why not just build the bucket URL? The Wasabi account on prod
        // has *Public Use Of Objects* disabled — bucket-served URLs
        // return `AccessDenied: Public use of objects is not allowed by
        // this account`. A pre-signed URL is signed with the bucket
        // credentials, so the request is authenticated and Wasabi serves
        // it regardless of the public-use restriction.
        //
        // Tradeoff: signed URLs change every page render, so the browser
        // can't cache the image across navigations. For a small brand
        // logo this is fine; if it ever becomes a hot path we'd cache
        // the signed URL in memory for ~23h (within the 24h validity).
        try {
            $expiresAt = \Carbon\Carbon::now()->addDay();
            return \Storage::disk($driver)->temporaryUrl($relPath, $expiresAt);
        } catch (\Throwable $e) {
            \Log::warning('[GetResortLogo] temporaryUrl() failed, falling back to manual URL', [
                'driver'    => $driver,
                'rel_path'  => $relPath,
                'exception' => $e->getMessage(),
            ]);
        }

        // Manual URL builder — fires only when temporaryUrl() throws
        // (older flysystem-aws-s3 versions, mis-configured disk). If
        // your Wasabi account is later switched to allow public reads,
        // bucket policy applied, and credentials work — this is the URL
        // shape you want.
        $diskCfg = config('filesystems.disks.' . $driver);
        $explicitUrl = $diskCfg['url'] ?? null;
        if ($explicitUrl) {
            $url = rtrim($explicitUrl, '/') . '/' . ltrim($relPath, '/');
        } else {
            $endpoint = rtrim((string) ($diskCfg['endpoint'] ?? ''), '/');
            $bucket   = (string) ($diskCfg['bucket'] ?? '');
            $usePathStyle = (bool) ($diskCfg['use_path_style_endpoint'] ?? false);
            if ($endpoint && $bucket) {
                if ($usePathStyle) {
                    $url = $endpoint . '/' . $bucket . '/' . ltrim($relPath, '/');
                } else {
                    $parts = parse_url($endpoint);
                    $scheme = $parts['scheme'] ?? 'https';
                    $host   = $parts['host']   ?? '';
                    $url    = $scheme . '://' . $bucket . '.' . $host . '/' . ltrim($relPath, '/');
                }
            } else {
                $url = \Storage::disk($driver)->url($relPath);
            }
        }
        $stamp = optional($resort->updated_at)->getTimestamp();
        return $stamp ? $url . '?v=' . $stamp : $url;
	}

    /**
     * Minimum Maldivian (local) employee % the resort wants enforced.
     *
     * Source-of-truth chain:
     *   1. manningandbudgeting_configfiles.local for THIS resort (set
     *      by HR on /resort/budget/config — the Xpat/Local Ratio block).
     *   2. config('settings.workforce_planning.local_ratio_min_pct') —
     *      system-wide default for resorts that haven't configured yet.
     *
     * Returns a float in [0, 100]. Used by the WP Compliance Tracking
     * panel AND the rules engine ("Management Non-Maldivian" rule) so
     * the dashboard chip and the breach text are always consistent.
     *
     * @param  int|null  $resortId
     * @return float
     */
    public static function getResortLocalRatioTarget($resortId = null)
    {
        $fallback = (float) config('settings.workforce_planning.local_ratio_min_pct', 60);

        if (!$resortId) return $fallback;

        $cfg = ManningandbudgetingConfigfiles::where('resort_id', $resortId)
            ->orderByDesc('id')
            ->first(['local']);

        if (!$cfg || $cfg->local === null || $cfg->local === '') {
            return $fallback;
        }

        $val = (float) $cfg->local;
        // Clamp defensively — HR has historically typed values like
        // "120" or "-5" into the config screen and the column is just
        // an integer with no DB-side range check.
        if ($val < 0)   $val = 0.0;
        if ($val > 100) $val = 100.0;
        return $val;
    }

    /**
     * Resolve a Job Advertisement image URL the same way GetResortLogo
     * resolves the brand logo — driver-aware (local | wasabi | s3).
     *
     * The previous implementation used URL::asset($path) everywhere,
     * which only works for the 'local' driver. When STORAGE_DRIVER=wasabi
     * (which production does), the upload landed in Wasabi but the
     * read URL pointed at thewisdom.io/public/uploads/JobAdvertisement/...
     * — a path the web server has no file for, so the <img> rendered
     * broken in the templates list.
     *
     * @param int    $resortId
     * @param string $fileName   filename stored in job_advertisements.Jobadvimg
     * @return string  fully-qualified, browser-renderable URL
     */
    public static function GetJobAdvertisementImage($resortId, $fileName)
    {
        if (empty($fileName)) {
            return url(config('settings.default_picture2'));
        }
        $basePath = config('settings.Resort_JobAdvertisement');
        $driver   = config('settings.storage_driver');
        $relPath  = $basePath . '/' . $resortId . '/' . $fileName;

        if ($driver === 'local') {
            $urlPath = preg_replace('#^public/#', '', $relPath);
            return url($urlPath);
        }

        try {
            $expiresAt = \Carbon\Carbon::now()->addDay();
            return \Storage::disk($driver)->temporaryUrl($relPath, $expiresAt);
        } catch (\Throwable $e) {
            \Log::warning('[GetJobAdvertisementImage] temporaryUrl() failed', [
                'driver'    => $driver,
                'rel_path'  => $relPath,
                'exception' => $e->getMessage(),
            ]);
        }

        // Same manual fallback as GetResortLogo.
        $diskCfg = config('filesystems.disks.' . $driver);
        $explicitUrl = $diskCfg['url'] ?? null;
        if ($explicitUrl) {
            return rtrim($explicitUrl, '/') . '/' . ltrim($relPath, '/');
        }
        return \Storage::disk($driver)->url($relPath);
    }

    /**
     * Which poster a specific vacancy should show: its own
     * (job_advertisements.vacancy_id = $vacancyId), falling back to the
     * resort-wide default (vacancy_id IS NULL — the only kind of row that
     * existed before per-vacancy posters were added). Every
     * grid/dashboard/modal that shows a vacancy's poster should call this
     * instead of independently joining/fetching job_advertisements by
     * Resort_id alone, which is what made every vacancy show the same
     * poster in the first place.
     */
    public static function resolveVacancyPosterImage($resortId, $vacancyId)
    {
        $ad = JobAdvertisement::where('Resort_id', $resortId)
            ->where('vacancy_id', $vacancyId)
            ->first();

        if (!$ad) {
            $ad = JobAdvertisement::where('Resort_id', $resortId)
                ->whereNull('vacancy_id')
                ->first();
        }

        return self::GetJobAdvertisementImage($resortId, $ad->Jobadvimg ?? null);
    }

    /**
     * Batched resolveVacancyPosterImage(): one query for many vacancies.
     * Returns [vacancy_id => ['image' => url, 'has_job_ad' => bool]].
     * image falls back to the resort-level generic ad like the single
     * version; has_job_ad is true only when the vacancy has its OWN ad.
     */
    public static function vacancyPosterInfo($resortId, array $vacancyIds): array
    {
        $ads = JobAdvertisement::where('Resort_id', $resortId)
            ->where(function ($q) use ($vacancyIds) {
                $q->whereIn('vacancy_id', $vacancyIds)->orWhereNull('vacancy_id');
            })
            ->get();
        $generic = $ads->first(fn ($a) => $a->vacancy_id === null);
        $own = $ads->whereNotNull('vacancy_id')->keyBy('vacancy_id');

        $out = [];
        foreach ($vacancyIds as $vid) {
            $ad = $own->get($vid);
            $out[$vid] = [
                'image' => self::GetJobAdvertisementImage($resortId, ($ad ?? $generic)->Jobadvimg ?? null),
                'has_job_ad' => (bool) $ad,
            ];
        }
        return $out;
    }

    public static function nofitication($resortid,$type,$Msgid= 0,$Budget_id=0,$other='',$sendto='',$moduleName="",$pageId=null, array $pushData = [])
    {
        if($type==1)
        {
            $getNotifications = Common::GetNotifications($resortid,$type,$Msgid);

            $view = view('resorts.renderfiles.resortnotification',compact('getNotifications'))->render();

            // Persistent fan-out: write a per-employee row into
            // resort_notifications so the admin announcement survives page
            // reloads, appears on the bell-list page, and ships to mobile.
            // Only fires when called via the new admin pathway that passes
            // the notification id as $Msgid; callers using the legacy
            // signature (no id) keep the broadcast-only behaviour.
            if (!empty($Msgid)) {
                self::fanOutAdminNotice($resortid, (int) $Msgid);
            }
        }
        elseif($type==2)
        {
            $getNotifications = Common::GetNotifications($resortid,$type,$Msgid);
            $response['sendto'] =$sendto;
            $view = view('resorts.renderfiles.requestmanningmsg',compact('getNotifications'))->render();
        }
        elseif($type ==3)
        {
            $getNotifications = Common::GetNotifications($resortid,$type,$Msgid);

            $view = view('resorts.renderfiles.ReminnderRequestManning',compact('getNotifications'))->render();

            $PendingDepartmentId   = ResortsChildNotifications::where("Parent_msg_id", $Msgid)
            ->orderBy('created_at', 'desc')
            ->where('response','No')
            ->get(['Department_id']);

            $departmentIds = $PendingDepartmentId->map(function ($dep) {
                return $dep->Department_id;
            });

            $departmentIdsArray = $departmentIds->toArray();

            $response['PendingDepartment_id'] =$departmentIdsArray;
        }
        else if($type == 4)
        {
            $getNotifications = Common::GetNotifications($resortid,$type,$Msgid);

            $ManningPendingRequestCount =  $getNotifications['ManningPendingRequestCount'];
            $PendingDepartmentResoponse = $getNotifications['PendingDepartmentResoponse'];
            $HODpendingResponse =  $getNotifications['HODpendingResponse'];
            $totalDepartments = $getNotifications['totalDepartments'];
            $totalDepartmentscount = $getNotifications['totalDepartmentscount'];
            $totalPendingResponse = $getNotifications['totalPendingResponse'];

            $view = view('resorts.renderfiles.HrRequestCardView',
            compact('ManningPendingRequestCount','PendingDepartmentResoponse','HODpendingResponse','totalDepartments', 'totalPendingResponse'
            ))->render();
        }
        else if($type == 5) // Hr Review Done and sent to finace department
        {

            $getNotifications = Common::GetNotifications($resortid,$type,$Msgid,$Budget_id);
             $view = view('resorts.renderfiles.manninglifecycle', compact( 'getNotifications'))->render();
        }
        else if($type == 6 )
        {
            $getNotifications = Common::GetNotifications($resortid,$type,$Msgid,$Budget_id);
             $view = view('resorts.renderfiles.Revise_budget', compact( 'getNotifications'))->render();
        }

        else if($type == 7)
        {
            $getNotifications = Common::GetNotifications($resortid,$type);
            $view = view('resorts.renderfiles.FreshVacancies', compact( 'getNotifications'))->render();
            $response['sendto'] =$sendto;

        }
        else if($type == 8)
        {
            $getNotifications = Common::GetNotifications($resortid,$type);
            $view = view('resorts.renderfiles.FreshVacancies', compact( 'getNotifications'))->render();

        }
        else if($type == 9)
        {
            $TodoData = Common::GetNotifications($resortid,$type);
            $view = view('resorts.renderfiles.TaTodoList', compact( 'TodoData'))->render();
        }
        if($type==10)
        {

            $name = $Msgid;
            $message = $Budget_id;
            $request_id = $other ?? null;
            // Chat/notifications audit M4 (rule 9): only an employee of this organization who is still working.
            if (!empty($sendto) && !Employee::where('id', $sendto)
                    ->when($resortid && !is_array($resortid), fn ($q) => $q->where('resort_id', $resortid))
                    ->whereIn('status', Employee::LOGIN_ALLOWED_STATUSES)->exists()) {
                \Log::warning('nofitication() type=10 dropped: recipient is not a working employee of this organization', ['sendto' => $sendto, 'resort_id' => $resortid, 'module' => $moduleName]);
                return ['html' => '', 'type' => 10, 'sendto' => $sendto, 'resortid' => is_array($resortid) ? implode(',', $resortid) : (string) $resortid];
            }
            $message1 = ResortNotification::create([ 'type' =>  $name,'user_id'=>$sendto,'module'=>$moduleName, 'resort_id' => $resortid, 'message' => $message ,'request_id' => $request_id, 'page_id' => $pageId]);
            $view = view('resorts.renderfiles.birthday_notification',compact('name','message','other','message1'))->render();
            $response['sendto'] =$sendto;

            // Every one of this type's ~20+ call sites across the app only
            // ever did the DB insert above (plus a Pusher broadcast via
            // ResortNotificationEvent for the web bell) and never actually
            // pushed to the phone — the employee only ever saw it after
            // force-closing and reopening the app, since that's the only
            // time the in-app notification list gets fetched. Send the real
            // FCM push here once, so every existing and future type=10
            // caller gets it for free instead of each having to remember to
            // also call sendMobileNotification().
            if (!empty($sendto)) {
                try {
                    $recipient = Employee::find($sendto);
                    if ($recipient && !empty($recipient->device_token)) {
                        self::sendPushNotificationForMobile([$recipient->device_token], $name, $message, $moduleName, null, null, null, null, array_merge([
                            'notification_id' => $message1->id,
                            'category'        => self::notificationCategory($moduleName, $pageId, $name),
                            'request_id'      => $request_id,
                            'page_id'         => $pageId,
                        ], $pushData));
                    }
                } catch (\Exception $e) {
                    \Log::warning('nofitication() type=10 push failed: ' . $e->getMessage());
                }
            }
        }
        if($type == 11)
        {
            // $getNotifications = Common::GetNotifications($resortid,$type,$Msgid);
            $type = $type;
            $shopkeepr_id = $resortid;
            $content = $Msgid;
            $payment = $Budget_id;
            $name = "Conscent Approved";
            $view = view('shopkeeper.renderfiles.resortnotification',compact('shopkeepr_id','content','type','name'))->render();
        }


        $response['html'] = $view;
        $response['type'] =$type;
        // Admin-fan-out paths (e.g. type=1 from NotificationController@store)
        // pass an array of resort ids; broadcaster expects a scalar in the
        // payload. Join arrays into a CSV string instead of crashing on cast.
        $response['resortid'] = is_array($resortid)
            ? implode(',', array_map('strval', $resortid))
            : (string) $resortid;

        // Outbound push to the real-time notification service is optional —
        // if NOTIFICATION_URL isn't configured (local dev, etc.), skip it
        // rather than crashing every caller of Common::nofitication().
        $notificationUrl = env('NOTIFICATION_URL');
        if (!empty($notificationUrl)) {
            try {
                $client = new Client();
                $client->post($notificationUrl, ['json' => $response]);
            } catch (\Throwable $e) {
                \Log::warning('Notification push failed: ' . $e->getMessage());
            }
        }

        return $response;
    }
    public static function GetBudgetConfigLinks($resortid)
    {
        $links=array();
        $GetConfigLinks =ManningandbudgetingConfigfiles::where("resort_id", $resortid)->first();

        $resortFloder=  ResortAdmin::where("resort_id",$resortid)->first()->resort->resort_id;

        if (!isset($GetConfigLinks))
        {
                if ($GetConfigLinks == null )
                {
                    $links['consolidatdebudget'] = url( config('settings.Nodatafoundimage'));
                }
                if($GetConfigLinks== null)
                {
                    $links['benifitgrid'] = url( config('settings.Nodatafoundimage'));

                }
                if($GetConfigLinks == null)
                {
                    $links['XPAT']=0;
					$links['LOCAL']=0;

                }

        }
        else{
            $links['consolidatdebudget'] = url(config('settings.Resort_BudgetConfigFiles'))."/".$resortFloder."/".$GetConfigLinks->consolidatdebudget;
            $links['benifitgrid'] = url(config('settings.Resort_BudgetConfigFiles'))."/".$resortFloder."/".$GetConfigLinks->benifitgrid;
            $links['xpat']=$GetConfigLinks->xpat;
			$links['local']=$GetConfigLinks->local;
        }

        return $links;
    }

    ///Permission
    public static function GetModuleWisePages($Module_id)
    {
       return  $pages = ModulePages::where('Module_Id',$Module_id)->where('status','Active')->get();
    }

    public static function GetLastEmpId($resort_id)
    {
        $emp = Employee::orderBy("id","desc")->where('resort_id',$resort_id)->where('deleted_at',"=",null)->first('Emp_id');

        $newstring='';
        if(isset($emp))
        {
            $newstring = explode("-",$emp->Emp_id);

            if(!empty($newstring) && array_key_exists(1,$newstring) && !empty($newstring[1]))
            {
                $newstring = $newstring[1]+1;
            }
            else
            {
                $newstring= 1;
            }
        }else{
            $newstring = 1;
        }
        return $newstring;

    }

    public static function getResortUserPicture($userId ,$type = 0)
	{
        $defaultPicture = url(config('settings.default_picture'));

        if (!$userId) {
            return $defaultPicture;
        }

        $routePrefix = null;
        try {
            if (request()->route()) {
                $routePrefix = request()->route()->getPrefix();
            }
        } catch (\Throwable $e) {
            // Ignore when route is not available
        }
        $prefixMatch = $routePrefix === 'resort' || $routePrefix === '/resort';
        // Shopkeeper-guard pages (e.g. the payments dashboard) render
        // employee photos via this same helper — neither resort-admin nor
        // api guard is ever authenticated there, so it always fell through
        // to the default picture regardless of which id was passed. Same
        // gap for a third-party clinic doctor (temp-clinic-doctor guard,
        // never resolves through resort-admins/Employee) — every employee
        // photo in the Clinic doctor mobile screens fell back to default.
        $isResortContext = (Auth::guard('resort-admin')->check() && $prefixMatch) || Auth::guard('api')->check() || Auth::guard('shopkeeper')->check() || Auth::guard('temp-clinic-doctor')->check();

        if (!$isResortContext) {
            return $defaultPicture;
        }

        $admin = self::resortAdminPictureRow($userId);
        if (!$admin) {
            return $defaultPicture;
        }

        if ($type == 1) {
            if (empty($admin->signature_img)) {
                return $defaultPicture;
            }
            // signature_img is encrypted at rest — GetApplicantAWSFile()
            // just streams/presigns whatever bytes are at the given path,
            // so pointed at the encrypted path directly it would serve
            // ciphertext as an "image". Decrypt to a short-lived plaintext
            // temp object first (same pattern as
            // FileManageController::ShareFile()) and resolve that instead.
            try {
                $decrypted = self::decryptFileBytes(StorageHelper::get($admin->signature_img));
                $tempPath = 'temp/decrypted_sig_view_' . $admin->id . '_' . time() . '.png';
                StorageHelper::put($tempPath, $decrypted);
                $aws = Self::GetApplicantAWSFile($tempPath);
                if ($aws['success'] == true) {
                    return $aws['NewURLshow'];
                }
            } catch (\Throwable $e) {
                \Log::warning('getResortUserPicture: failed to decrypt signature for admin ' . $admin->id . ': ' . $e->getMessage());
            }
            return $defaultPicture;
        }

        if (empty($admin->profile_picture)) {
            return $defaultPicture;
        }

        $aws = Self::GetApplicantAWSFile($admin->profile_picture);
        if ($aws['success'] == true) {
            return $aws['NewURLshow'];
        }

        // Fallback: treat profile_picture as public path (e.g. uploads/resortprofile/filename.jpg)
        $path = $admin->profile_picture;
        if (strpos($path, 'http') === 0) {
            return $path;
        }
        $path = ltrim($path, '/');
        if (file_exists(public_path($path))) {
            return asset($path);
        }
        if (file_exists(public_path(config('settings.ResortProfile_folder', 'uploads/resortprofile') . '/' . basename($path)))) {
            return asset(config('settings.ResortProfile_folder', 'uploads/resortprofile') . '/' . basename($path));
        }

        return $defaultPicture;
	}

    /**
     * The id/profile_picture/signature_img row getResortUserPicture() needs. Pages show one avatar per row, so the
     * logged-in user's whole resort is loaded in one query and answered from memory (one query per page, not per avatar).
     * ponytail: per-process memo refreshed every 60s, so a changed photo can take up to a minute to show in a worker.
     */
    private static function resortAdminPictureRow($userId)
    {
        static $byResort = [];
        $resortId = Auth::guard('resort-admin')->user()?->resort_id ?? Auth::guard('api')->user()?->resort_id;
        if ($resortId) {
            if (!isset($byResort[$resortId]) || $byResort[$resortId]['at'] < time() - 60) {
                $byResort[$resortId] = ['at' => time(), 'rows' => ResortAdmin::where('resort_id', $resortId)->get(['id', 'profile_picture', 'signature_img'])->keyBy('id')];
            }
            if ($row = $byResort[$resortId]['rows']->get($userId)) {
                return $row;
            }
        }
        return ResortAdmin::find($userId); // another resort's user, or no resort guard (shopkeeper, clinic doctor)
    }

    /**
     * Batch version of getResortUserPicture() — resolves profile pictures
     * for many ResortAdmin ids in one query instead of one per id. Same
     * auth/route-context gate and same AWS/Wasabi + public-path fallback
     * resolution per admin, just fetched together up front. Introduced to
     * fix a real N+1 (search/index.blade.php called getResortUserPicture()
     * once per matched employee inside an unbounded @foreach).
     *
     * @param  array  $userIds
     * @param  int    $type  0 = profile_picture, 1 = signature_img
     * @return array  [userId => url]
     */
    public static function getResortUserPicturesBatch(array $userIds, $type = 0): array
    {
        $defaultPicture = url(config('settings.default_picture'));
        $userIds = array_values(array_unique(array_filter($userIds)));

        if (empty($userIds)) {
            return [];
        }

        $routePrefix = null;
        try {
            if (request()->route()) {
                $routePrefix = request()->route()->getPrefix();
            }
        } catch (\Throwable $e) {
            // Ignore when route is not available
        }
        $prefixMatch = $routePrefix === 'resort' || $routePrefix === '/resort';
        $isResortContext = (Auth::guard('resort-admin')->check() && $prefixMatch) || Auth::guard('api')->check() || Auth::guard('shopkeeper')->check() || Auth::guard('temp-clinic-doctor')->check();

        $result = array_fill_keys($userIds, $defaultPicture);
        if (!$isResortContext) {
            return $result;
        }

        $admins = ResortAdmin::whereIn('id', $userIds)->get();

        foreach ($admins as $admin) {
            $sourcePath = $type == 1 ? $admin->signature_img : $admin->profile_picture;
            if (empty($sourcePath)) {
                continue;
            }

            // Same encrypted-at-rest handling as getResortUserPicture()'s
            // type==1 branch — sibling duplicate of that same lookup, must
            // stay in sync with it.
            if ($type == 1) {
                try {
                    $decrypted = self::decryptFileBytes(StorageHelper::get($sourcePath));
                    $tempPath = 'temp/decrypted_sig_view_' . $admin->id . '_' . time() . '.png';
                    StorageHelper::put($tempPath, $decrypted);
                    $aws = Self::GetApplicantAWSFile($tempPath);
                    if ($aws['success'] == true) {
                        $result[$admin->id] = $aws['NewURLshow'];
                    }
                } catch (\Throwable $e) {
                    \Log::warning('getResortUserPicturesBatch: failed to decrypt signature for admin ' . $admin->id . ': ' . $e->getMessage());
                }
                continue; // signature has no public-path fallback in the single-id version either
            }

            $aws = Self::GetApplicantAWSFile($sourcePath);
            if ($aws['success'] == true) {
                $result[$admin->id] = $aws['NewURLshow'];
                continue;
            }

            if (strpos($sourcePath, 'http') === 0) {
                $result[$admin->id] = $sourcePath;
                continue;
            }
            $path = ltrim($sourcePath, '/');
            if (file_exists(public_path($path))) {
                $result[$admin->id] = asset($path);
                continue;
            }
            $folder = config('settings.ResortProfile_folder', 'uploads/resortprofile');
            if (file_exists(public_path($folder . '/' . basename($path)))) {
                $result[$admin->id] = asset($folder . '/' . basename($path));
            }
        }

        return $result;
    }

    /**
     * Resolve a ResortAdmin's profile picture without enforcing resort-route
     * context. Used in admin-side views (e.g. support chat) where the admin
     * legitimately needs to see the customer's avatar across tenants.
     *
     * Same resolution logic as getResortUserPicture(): tries the AWS/Wasabi
     * disk first, then public-path fallbacks, then a default image.
     *
     * @param  int|null  $userId  ResortAdmin id
     * @return string  Absolute URL to the image
     */
    public static function getUserPictureForAdmin($userId)
    {
        $defaultPicture = url(config('settings.default_picture'));

        if (!$userId) {
            return $defaultPicture;
        }

        $admin = ResortAdmin::find($userId);
        if (!$admin || empty($admin->profile_picture)) {
            return $defaultPicture;
        }

        $aws = self::GetApplicantAWSFile($admin->profile_picture);
        if (!empty($aws['success']) && !empty($aws['NewURLshow'])) {
            return $aws['NewURLshow'];
        }

        $path = $admin->profile_picture;
        if (strpos($path, 'http') === 0) {
            return $path;
        }
        $path = ltrim($path, '/');
        if (file_exists(public_path($path))) {
            return asset($path);
        }
        $folder = config('settings.ResortProfile_folder', 'uploads/resortprofile');
        if (file_exists(public_path($folder . '/' . basename($path)))) {
            return asset($folder . '/' . basename($path));
        }

        return $defaultPicture;
    }

    public static function CheckResortPermissions($module_id,$pageid,$Permission_id)
    {
        $Resort = Auth::guard('resort-admin')->user();

        if (Auth::guard('resort-admin')->user()->type === "super" && Auth::guard('resort-admin')->check() && request()->route()->getPrefix() == config('settings.route_prefix.resort-admin')) {
            return true;
        }
        else
        {

            $employee = $Resort->GetEmployee;
            if (!$employee) {
                return [];
            }
            $department_id = $employee->Dept_id;
            $Position_id = $employee->Position_id;
            $Resort_id = $employee->resort_id;

            $accessible = ResortPagewisePermission::join('resort_interal_pages_permissions as t1', 't1.resort_id', '=', 'resort_pagewise_permissions.resort_id')
            ->where('resort_pagewise_permissions.resort_id', $Resort_id)
            ->where('t1.Dept_id', $department_id)
            ->where('t1.position_id', $Position_id);
            if(!empty($module_id))
            {
                $accessible->where('resort_pagewise_permissions.Module_id', $module_id);
            }
            if(!empty($pageid))
            {
                $accessible->where('resort_pagewise_permissions.page_permission_id', $pageid);
            }
            $accessible_record = $accessible->orderBy('t1.id', 'ASC')
            ->get(['resort_pagewise_permissions.Module_id', 't1.page_id', 't1.Permission_id','resort_pagewise_permissions.page_permission_id']);

            $permissions = [];
            $Module = [];

            $permissions['Resort']=$Resort;
            if ($accessible_record->isNotEmpty()) {
                foreach ($accessible_record as $value) {
                    if (!isset($permissions['Access'][$value->Module_id]))
                    {
                        $permissions['Access'][$value->Module_id] = [];
                    }
                    if( $value->page_permission_id == $value->page_id)
                    {
                        $permissions['Access'][$value->Module_id][$value->page_id] = $value->Permission_id;
                    }

                }
            }

            return $permissions;
        }
    }

    public static function resortHasPermission($module_id='',$pageid='',$Permission_id='')
    {

        if(Auth::guard('resort-admin')->user()->type === "super" && Auth::guard('resort-admin')->check())
        {
            return true;
        }
        else
        {
            $Permissions = Common::CheckResortPermissions($module_id,$pageid,$Permission_id);

            if(array_key_exists('Access',$Permissions))
            {
                $ResortPermissions = [];
                foreach ($Permissions['Access'] as $moduleId => $pages) {
                    foreach ($pages as $pageId => $permissionArray) {
                        $ResortPermissions[$moduleId][$pageId] = $permissionArray;
                    }
                }

                $Resort = $Permissions['Resort'];

                $employee = $Resort->GetEmployee;
                if (!$employee) {
                    return false;
                }
                $Position_id = $employee->Position_id;
                $Resort_id = $employee->resort_id;

                foreach ($ResortPermissions as $moduleId => $pages) {
                    foreach ($pages as $pageId => $permissions) {
                        $accessible = ResortPagewisePermission::whereResortId($Resort_id);

                        if(!empty( $module_id))
                        {
                            $accessible->where('Module_id', $module_id);
                        }
                        if(!empty( $pageid))
                        {
                            $accessible->where('page_permission_id', $pageid);
                        }
                        $accessible_record =  $accessible->whereHas('Resort_internal_pages', function($q) use($Permission_id, $Position_id) {
                            $q->where('Permission_id', $Permission_id)
                            ->where('position_id', $Position_id);
                        })->first();

                        if ($accessible_record) {
                            return true;
                        }

                    }
                }
            }

        return false;
        }

    }


    public static function GetResortSiteSettings($resortid,$type)
	{
		if (Auth::guard('resort-admin')->check() && request()->route()->getPrefix() === '/resort')
        {

            $profilePicturePath = public_path(config('settings.Resort_SiteSettings')  . '/'.$resortid. '/' .$type);


            if(file_exists($profilePicturePath) && $type != '') {

                $profilePicture = url(config('settings.Resort_SiteSettings') . '/'.$resortid. '/' .$type);
            } else {

                $profilePicture = url(config('settings.default_picture'));
            }
        } else{
            $profilePicture = url(config('settings.default_picture'));
        }

        return $profilePicture;

	}

    /**
     * Request-scoped cache of resort_site_settings, keyed by resort_id.
     * Several call sites (currency display, MVR-rate conversion in the
     * budget aggregators) each independently re-queried this same
     * never-changing-within-a-request row — on Consolidated Budget alone
     * that was 500+ duplicate queries for one page load. Caching the
     * fetch changes WHEN it runs (once per resort per request), never
     * WHAT it returns — same Eloquent row, same columns, same values.
     */
    private static array $resortSettingsCache = [];

    public static function getCachedResortSettings($resortId)
    {
        if (!$resortId) return null;
        if (!array_key_exists($resortId, self::$resortSettingsCache)) {
            self::$resortSettingsCache[$resortId] = ResortSiteSettings::where('resort_id', $resortId)->first();
        }
        return self::$resortSettingsCache[$resortId];
    }

    /**
     * Request-scoped cache of the active resort_budget_costs list, keyed
     * by resort_id — annualBudgetForEmployee() previously re-fetched this
     * identical ~23-row list once per employee (26 identical queries on
     * Consolidated Budget alone). Same rationale as getCachedResortSettings().
     */
    private static array $activeResortCostsCache = [];

    /**
     * WP2 (D2) — $category picks the table: 'Permanent' (default, every
     * existing caller) reads resort_budget_costs unchanged;
     * 'Casual'/'Intern' reads resort_nonpermanent_budget_costs, scoped to
     * rows where applies_to matches that category or 'Both'. Casual/Intern
     * must NEVER be costed from the Permanent table — see
     * Common::annualBudgetForEmployee().
     */
    public static function getCachedActiveResortCosts($resortId, string $category = 'Permanent')
    {
        if (!$resortId) return collect();
        $cacheKey = $resortId . '_' . $category;
        if (!array_key_exists($cacheKey, self::$activeResortCostsCache)) {
            if ($category === 'Casual' || $category === 'Intern') {
                $costs = \DB::table('resort_nonpermanent_budget_costs')
                    ->where('resort_id', $resortId)
                    ->where('status', 'active')
                    ->where(function ($q) use ($category) {
                        $q->where('applies_to', $category)->orWhere('applies_to', 'Both');
                    })
                    ->get(['id', 'particulars', 'cost_title', 'amount', 'amount_unit', 'cost_type', 'frequency', 'details', 'applies_to']);

                // WP2 (D2) — attach this line's position ties (empty =
                // applies to every position of the category). Consumers
                // (computeAnnualCostFromData) check the employee's/vacant
                // slot's own Position_id against this list.
                $positionTies = \DB::table('resort_nonpermanent_budget_cost_positions')
                    ->whereIn('cost_id', $costs->pluck('id'))
                    ->get(['cost_id', 'position_id'])
                    ->groupBy('cost_id');
                $costs->each(function ($cost) use ($positionTies) {
                    $cost->applies_to_position_ids = ($positionTies->get($cost->id) ?? collect())->pluck('position_id')->all();
                });

                self::$activeResortCostsCache[$cacheKey] = $costs;
            } else {
                self::$activeResortCostsCache[$cacheKey] = \DB::table('resort_budget_costs')
                    ->where('resort_id', $resortId)
                    ->where('status', 'active')
                    ->get(['id', 'particulars', 'cost_title', 'amount', 'amount_unit', 'cost_type', 'frequency', 'details', 'benefit_grid_levels']);
            }
        }
        return self::$activeResortCostsCache[$cacheKey];
    }

    public static function GetResortCurrentCurrency()
    {
        $resortid = optional(Auth::guard('resort-admin')->user())->resort_id;
        if(!$resortid) return config('settings.currency.MVR');
        $resortexist =  self::getCachedResortSettings($resortid);
        if(isset($resortexist))
        {
            $resortexist = $resortexist->currency;
        }else{
            $resortexist = config('settings.currency.MVR');
        }
        return  $resortexist;

    }

    public static function getMenuTypeByUser(){
        $resort = Auth::guard('resort-admin')->user();
       $type = 'horizontal';
        if($resort->menu_type == 'horizontal'){
            $type = 'horizontal';
        }else if($resort->menu_type == 'vertical'){
            $type = 'vertical';
        }

        return $type;
    }

    public static function GetResortCurrencyLogo()
    {
        $resortid = optional(Auth::guard('resort-admin')->user())->resort_id;
        if(!$resortid) return URL::asset(config('settings.Resort_currency').'/maldives-currency-icon-new.svg');
        $resortexist =  ResortSiteSettings::where('resort_id', $resortid)->select('currency','MVR_img','Doller_img')->first();
        if(isset($resortexist))
        {
            $img = ($resortexist->currency === 'Dollar') ? $resortexist->Doller_img : $resortexist->MVR_img;
        }
        else{
            $img =  'maldives-currency-icon-new.svg';
        }
        $logo =  URL::asset(config('settings.Resort_currency').'/'.$img);
        return $logo;
    }

    public static function GetResortCurrencySymbol()
    {
        $currency = self::GetResortCurrentCurrency();
        return ($currency === 'Dollar') ? '$' : 'MVR';
    }

	public static function CheckemployeeBudgetCost($employeeType, $resort_id, $basic_salary,$getformated = 0) {
		// Start with basic salary as the base cost
		$totalCost = $basic_salary;

		$data = DB::table('resort_budget_costs')
			->where('resort_id', $resort_id)
			->where('status', 'active')
			->where("particulars", "!=", "Basic Salary")
			->where('cost_title', 'Operational Cost')
			->where(function ($query) use ($employeeType, $resort_id) {
				// $employeeType: 'local' / 'expat', or a nationality (checked against the resort's local_nationality policy).
				if ($employeeType !== 'local' && self::residencyTypeFor($employeeType, $resort_id) !== 'local') {
					$query->where('details', 'Xpat Only')
						->orWhere('details', 'Both');
				} else {
					$query->where('details', 'Locals Only')
						->orWhere('details', 'Both');
				}
			})
			->get();

		foreach ($data as $c) {
			$frequency = ucfirst(strtolower($c->frequency));
			$amount = $c->amount;
			$unit = $c->amount_unit;
			$headcount = 1;

            switch ($frequency) {
                case 'Monthly':
                    if ($unit == '%' && $basic_salary) {
                        $totalCost += (($basic_salary * $amount) / 100) * $headcount;
                    } elseif ($unit == 'USD' || $unit == 'MVR') {
                        // Convert currency if needed based on resort's base currency
                        $convertedAmount = $amount;
                        if ($unit == 'MVR' && $basic_salary) {
                            // Convert MVR to USD if resort base currency is USD
                            $convertedAmount = self::RateConversion('MVRToDoller', $amount, $resort_id);
                        } elseif ($unit == 'USD' && $basic_salary) {
                            // Convert USD to MVR if resort base currency is MVR
                            $convertedAmount = self::RateConversion('DollerToMVR', $amount, $resort_id);
                        }
                        $totalCost += $convertedAmount * $headcount;
                    } else {
                        $totalCost += $amount * $headcount;
                    }
                    break;

                case 'Yearly':
                    if ($unit == '%' && $basic_salary) {
                        $totalCost += ((($basic_salary * $amount) / 100) / 12) * $headcount;
                    } elseif ($unit == 'USD' || $unit == 'MVR') {
                        $convertedAmount = $amount;
                        if ($unit == 'MVR' && $basic_salary) {
                            $convertedAmount = self::RateConversion('MVRToDoller', $amount, $resort_id);
                        } elseif ($unit == 'USD' && $basic_salary) {
                            $convertedAmount = self::RateConversion('DollerToMVR', $amount, $resort_id);
                        }
                        $totalCost += ($convertedAmount / 12) * $headcount;
                    } else {
                        $totalCost += ($amount / 12) * $headcount;
                    }
                    break;

                case 'Quarterly':
                    if ($unit == '%' && $basic_salary) {
                        $totalCost += ((($basic_salary * $amount) / 100) / 3) * $headcount;
                    } elseif ($unit == 'USD' || $unit == 'MVR') {
                        $convertedAmount = $amount;
                        if ($unit == 'MVR' && $basic_salary) {
                            $convertedAmount = self::RateConversion('MVRToDoller', $amount, $resort_id);
                        } elseif ($unit == 'USD' && $basic_salary) {
                            $convertedAmount = self::RateConversion('DollerToMVR', $amount, $resort_id);
                        }
                        $totalCost += ($convertedAmount / 3) * $headcount;
                    } else {
                        $totalCost += ($amount / 3) * $headcount;
                    }
                    break;

                case 'Daily':
                    if ($unit == '%' && $basic_salary) {
                        $dailyRate = $basic_salary / 30;
                        $totalCost += (($dailyRate * $amount) / 100 * 30) * $headcount;
                    } elseif ($unit == 'USD' || $unit == 'MVR') {
                        $convertedAmount = $amount;
                        if ($unit == 'MVR' && $basic_salary) {
                            $convertedAmount = self::RateConversion('MVRToDoller', $amount, $resort_id);
                        } elseif ($unit == 'USD' && $basic_salary) {
                            $convertedAmount = self::RateConversion('DollerToMVR', $amount, $resort_id);
                        }
                        $totalCost += ($convertedAmount * 30) * $headcount;
                    } else {
                        $totalCost += ($amount * 30) * $headcount;
                    }
                    break;

                case 'One-time':
                    if ($unit == '%' && $basic_salary) {
                        $totalCost += (($basic_salary * $amount) / 100) / 12;
                    } elseif ($unit == 'USD' || $unit == 'MVR') {
                        $convertedAmount = $amount;
                        if ($unit == 'MVR' && $basic_salary) {
                            $convertedAmount = self::RateConversion('MVRToDoller', $amount, $resort_id);
                        } elseif ($unit == 'USD' && $basic_salary) {
                            $convertedAmount = self::RateConversion('DollerToMVR', $amount, $resort_id);
                        }
                        $totalCost += $convertedAmount / 12;
                    } else {
                        $totalCost += $amount / 12;
                    }
                    break;

                case 'Hourly':
                    $monthlyHours = 8 * 22; // Standard work hours per month
                    if ($unit == '%' && $basic_salary) {
                        $hourlyRate = $basic_salary / $monthlyHours;
                        $totalCost += ($hourlyRate * ($amount / 100)) * $monthlyHours;
                    } elseif ($unit == 'USD' || $unit == 'MVR') {
                        $convertedAmount = $amount;
                        if ($unit == 'MVR' && $basic_salary) {
                            $convertedAmount = self::RateConversion('MVRToDoller', $amount, $resort_id);
                        } elseif ($unit == 'USD' && $basic_salary) {
                            $convertedAmount = self::RateConversion('DollerToMVR', $amount, $resort_id);
                        }
                        $totalCost += $convertedAmount * $monthlyHours;
                    } else if (strpos($amount, "time of basic salary") !== false) {
                        if ($basic_salary) {
                            $multiplier = (strpos($amount, "1.25") !== false) ? 1.25 : 1.5;
                            $hourlyRate = $basic_salary / $monthlyHours;
                            $totalCost += ($hourlyRate * $multiplier) * $monthlyHours;
                        }
                    } else {
                        $totalCost += $amount * $monthlyHours;
                    }
                    break;
            }
		}

        if($getformated !=0)
        {
            return number_format($totalCost, 2);

        }
        else
        {
        	return $totalCost;
        }

	}

	public static function CheckVacantBudgetCost($vacantCount)
    {

			$resortId = Auth::guard('resort-admin')->user()->resort_id;
			$resortConfig = ManningandbudgetingConfigfiles::where('resort_id', $resortId)->first();


	    try {

			// $ratioTotal = $resortConfig->xpat + $resortConfig->local;
			// $xpatRatio = $resortConfig->xpat / $ratioTotal;
			// $localRatio = $resortConfig->local / $ratioTotal;

            // $ratioTotal = $resortConfig->xpat ;
			// $xpatRatio = $resortConfig->xpat;
			// $localRatio = $resortConfig->local ;


            $ratioTotal = $resortConfig->xpat + $resortConfig->local; // Total of xpat and local positions

            if ($ratioTotal > 0)
            {
                $xpatRatio = ($resortConfig->xpat / $ratioTotal) * 100;
                $localRatio = ($resortConfig->local / $ratioTotal) * 100;
            } else
            {
                $xpatRatio = 0;
                $localRatio = 0;
            }
			$employeeCounts = Employee::where('resort_id', $resortId)
				->selectRaw('
					COUNT(*) as total_count,
					SUM(CASE WHEN residency_type = "local" THEN 1 ELSE 0 END) as local_count,
					SUM(CASE WHEN residency_type = "expat" THEN 1 ELSE 0 END) as xpat_count
				')
				->first();
			$currentXpatRatio = $employeeCounts->xpat_count / max(1, $employeeCounts->total_count);
			$employeeType = $currentXpatRatio < $xpatRatio ? 'other' : 'Maldivian';
			$basicSalary = DB::table('resort_budget_costs')
				->where('resort_id', $resortId)
				->where('status', 'active')
				->where(function ($query) use ($employeeType)
                {
					if ($employeeType != 'Maldivian')
                    {
						$query->where('details', 'Xpat Only')->orWhere('details', 'Both');
					}
                    else
                    {
						$query->where('details', 'Locals Only')->orWhere('details', 'Both');
					}
				})
				->where('particulars', 'like', '%Basic Salary%')
				->value('amount') ?? 520;

			// Get all applicable costs
			$costs = DB::table('resort_budget_costs')
				->where('resort_id', $resortId)
				->where('status', 'active')
				->where(function ($query) use ($employeeType) {
					if ($employeeType != 'Maldivian') {
						$query->where('details', 'Xpat Only')
							  ->orWhere('details', 'Both');
					} else {
						$query->where('details', 'Locals Only')
							  ->orWhere('details', 'Both');
					}
				})
				->get();

			$totalCost = self::calculateTotalCost($costs, $basicSalary, $vacantCount);

			return [
				'total_cost' =>$totalCost,
				'employee_type' => $employeeType,
				'basic_salary' => $basicSalary
			];
        } catch (\Exception $e) {
			\Log::error('Error in CheckVacantBudgetCost: ' . $e->getMessage());
			return [
				'total_cost' => '0.00',
				'employee_type' => null,
				'error' => 'Failed to calculate vacant budget cost'
			];
		}
	}

	private static function calculateTotalCost($costs, $basicSalary, $vacantCount) {
		$totalCost = 0;

		foreach ($costs as $cost) {
			$amount = (float)$cost->amount;
			$isPercentage = $cost->amount_unit === '%';

			$monthlyAmount = self::convertToMonthlyAmount(
				$amount,
				$cost->frequency,
				$isPercentage,
				$basicSalary
			);

			$totalCost += $monthlyAmount * $vacantCount;
		}

		return $totalCost;
	}

	private static function convertToMonthlyAmount($amount, $frequency, $isPercentage, $basicSalary) {
		if ($isPercentage) {
			$amount = ($basicSalary * $amount) / 100;
		}

		switch (ucfirst(strtolower($frequency))) {
			case 'Monthly':
				return $amount;
			case 'Yearly':
				return $amount / 12;
			case 'Quarterly':
				return $amount / 3;
			case 'Daily':
				return $amount * 30; // Assuming 30 days per month
			case 'One-time':
				return $amount / 12;
			case 'Hourly':
				return $amount * (8 * 22); // 8 hours per day, 22 working days
			default:
				return 0;
		}
	}
    public static function SliceParegraph($string)
    {

        try
        {
            $string = strip_tags($string);
            $string = preg_replace('/\s+/', "\n", $string);
            $string = wordwrap($string, 100, "\n");
            $lines = explode("\n", $string);
            $firstThreeLines = array_slice($lines, 0, 3);
            return implode("\n", $firstThreeLines);
        }
        catch (\Exception $e) {
            return " ";
        }

    }

    // Common Code to use in more then one place
    public static function GetTheFreshVacancies($resortId,$status,$rank="",$takeData="")
    {
        $config = config('settings.Position_Rank');
        if($rank !="")
        {
            $rank = (int)$rank;
        }

        $VacanciesQuery = Vacancies::join('employees as t1','t1.id','=','vacancies.reporting_to')
                                    ->join('t_anotification_parents as t2','t2.V_id','=','vacancies.id')
                                    ->join('t_anotification_children as t3','t3.Parent_ta_id','=','t2.id')
                                    ->join('resort_departments as t4','t4.id','=','vacancies.department')
                                    ->join('resort_positions as t5','t5.id','=','vacancies.position')
                                    ->join('resort_admins as t6','t6.id','=','t1.Admin_Parent_id')
                                    ->leftJoin('resort_admins as creator','creator.id','=','vacancies.created_by')
                                    ->leftJoin('employees as creator_emp','creator_emp.Admin_Parent_id','=','creator.id')
                                    ->where('vacancies.Resort_id',$resortId);
        							// dd($rank , Common::TaFinalApproval($resortId));
                                    if ($rank == Common::TaFinalApproval($resortId))
                                    {


                                        $VacanciesQuery->whereIn('t3.Approved_By',[7,8])
                                        ->where('t3.status','Approved')
                                        ->where('t3.Approved_By', '!=', Common::TaFinalApproval($resortId));
                                    //   $VacanciesQuery->whereExists(function ($query) use ($resortId) {
                                    //         $query->select(DB::raw(1))
                                    //             ->from('t_anotification_children as other_approvals')
                                    //             ->join('t_anotification_parents as other_parent', 'other_parent.id', '=', 'other_approvals.Parent_ta_id')
                                    //             ->whereColumn('other_parent.V_id', 'vacancies.id')
                                    //             ->where('other_approvals.status', 'ForwardedToNext')
                                    //             ->where(function ($subQuery) use ($resortId) {
                                    //                 $subQuery->whereIn('other_approvals.Approved_By', [7, 8])
                                    //                         ->where('other_approvals.Approved_By', '!=', Common::TaFinalApproval($resortId));
                                    //             });
                                    //     });
                                    }
                                    else
                                    {

                                        if (isset($rank))
                                        {
                                            $VacanciesQuery->where(function ($query) use ($rank,$status) {
                                                if($rank == 3) //HR
                                                {
                                                    $query->where('t3.Approved_By', '=', $rank)
                                                    ->where('t3.status',$status);
                                                }
                                                elseif($rank == 9) //Todo
                                                {
                                                    $query->where('t3.Approved_By', '=',8)
                                                    ->where('t3.status',"Approved")
                                                    ->where('t3.Approved_By',"!=",8);
                                                }
                                                elseif($rank == 8)
                                                {
                                                    $query->where('t3.Approved_By', '=',7)
                                                    ->where('t3.status',"Approved")
                                                    ->where('t3.Approved_By',"!=",8);
                                                }
                                                elseif($rank == 7)
                                                {
                                                    $query->where('t3.Approved_By', 7)
                                                    ->where('t3.status', $status)
                                                    // Same rule as the approve endpoint: an earlier
                                                    // stage (HR) still open means Finance can't act yet.
                                                    ->whereNotExists(function ($q) {
                                                        $q->select(DB::raw(1))
                                                          ->from('t_anotification_children as lower')
                                                          ->whereColumn('lower.Parent_ta_id', 't3.Parent_ta_id')
                                                          ->where('lower.Approved_By', '<', 7)
                                                          ->whereNotIn('lower.status', ['Approved', 'ForwardedToNext']);
                                                    });
                                                }
												else
                                                {
                                                    // "Hire Requests Pending Your Approval" is only meaningful
                                                    // for the actual approvers in this workflow — HR HOD/XCOM,
                                                    // Finance HOD/XCOM, and GM. The caller already promotes a
                                                    // genuine HR/Finance HOD/XCOM to $rank 3/7 before calling
                                                    // this (effectiveRank), so anyone still arriving here as a
                                                    // plain rank (2=HOD, 1=EXCOM, etc. of any OTHER department —
                                                    // F&B, Engineering, Accounting-non-Finance-titled, ...) is
                                                    // a REQUESTER, not an approver, and must see nothing here.
                                                    // Previously this branch showed them every "pending HR
                                                    // approval" item in their own department, which is why an
                                                    // F&B HOD saw their own department's hire request under a
                                                    // "Pending YOUR Approval" heading despite having no approval
                                                    // role over it at all.
                                                    $query->whereRaw('1 = 0');
                                                }

                                            });
                                        }
                                    }
                                    if(empty($takeData))
                                    {
                                        $VacanciesQuery->take(8);
                                    }
                                    $VacanciesQuery->where('vacancies.status', '=', "Active");

               $Vacancies = $VacanciesQuery->latest('vacancies.created_at')

                ->get([
                    't3.reason',
                    't1.rank',
                    'vacancies.id as V_id',
                    't2.id as ta_id',
                    't3.id as Child_ta_id',
                    't5.position_title as Position',
                    't4.name as Department',
                    'vacancies.resort_id',
                    't6.id as user_id',
                    't6.first_name',
                    't6.last_name',
					'vacancies.Total_position_required as NoOfVacnacy',
                    'vacancies.required_starting_date as Required',
                    'vacancies.budgeted as Budget',
                    'vacancies.employee_type as EmployeeType',
                    'vacancies.required_starting_date as Required',
                    't3.status',
                    't3.Approved_By',
                    'vacancies.created_at',
                    DB::raw("CONCAT(creator.first_name, ' ', creator.last_name) as created_by_name"),
                    'creator_emp.rank as creator_rank',
                    'creator.id as creator_admin_id',
                    'creator.gender as creator_gender',

                ])
                ->unique('V_id')
                ->values()
                ->map(function ($vacancy) use ($config) {
                    $vacancy->rank_name = $config[$vacancy->rank] ?? 'Unknown Rank';
                    $vacancy->creator_rank_name = $config[$vacancy->creator_rank] ?? '';
                    $vacancy->ReportingTo =  $vacancy->first_name.'  ' .$vacancy->last_name;
                    $vacancy->Required = self::formatDate($vacancy->Required);
                    // Compute approval status from notification children.
                    // 'Active' means "awaiting action at Approved_By's rank" —
                    // which stage that actually is depends on Approved_By
                    // (3=HR, 7=Finance, 8=GM), not a single fixed label. This
                    // previously always showed "Pending HR" even for items
                    // genuinely awaiting Finance or GM, which is what made a
                    // Finance approver's own queue look like it wasn't their
                    // turn yet.
                    if ($vacancy->status === 'Active') {
                        $pendingLabels = [3 => 'Pending HR', 7 => 'Pending Finance', 8 => 'Pending GM'];
                        $vacancy->approval_status = $pendingLabels[(int) $vacancy->Approved_By] ?? 'Pending HR';
                    } else {
                        $statusMap = ['Approved' => 'In Progress', 'ForwardedToNext' => 'Forwarded', 'Rejected' => 'Rejected', 'Hold' => 'On Hold'];
                        $vacancy->approval_status = $statusMap[$vacancy->status] ?? $vacancy->status;
                    }
                    return $vacancy;
                });

			return   $Vacancies ;
        //     $VacanciesQuery = ResortAdmin::join("t_anotification_parents as t5", "t5.resort_id", "=", "resort_admins.id")
        //     ->join("t_anotification_children as t6", "t6.Parent_ta_id", "=", "t5.V_id")
        //     ->join("vacancies as t1", "t1.id", "=", "t5.V_id")
        //     ->join('resort_departments as t2', 't2.id', '=', 't1.department')
        //     ->join('resort_positions as t3', 't3.id', '=', 't1.position')
        //     // ->join('employees as t4', 't4.Admin_Parent_id', '=', 't1.reporting_to')
        //     ->where("t6.status", "Active")
        //     ->where('t1.resort_id', $resortId);

        // if (isset($rank))
        // {
        //     $VacanciesQuery->where(function ($query) use ($rank)
        //     {
        //         $query->where('t6.Approved_By', '!=', $rank)
        //             ->orWhereNull('t6.Approved_By');
        //     });
        // }

        //  $Vacancies = $VacanciesQuery->latest('t6.created_at')
        //     ->take(7)
        //     ->get([
        //         't6.reason',
        //         // 't4.rank',
        //         'resort_admins.id as admin_ui',
        //         't1.id as V_id',
        //         't6.id as ta_id',
        //         't3.position_title as Position',
        //         't2.name as Department',
        //         'resort_admins.id as resort_id',

        //         'resort_admins.first_name',
        //         'resort_admins.last_name',

        //         't1.required_starting_date as Required',
        //         't1.budgeted as Budget',
        //         't1.employee_type as EmployeeType',
        //         't1.required_starting_date as Required',
        //         't1.rank'
        //     ])
        //     ->map(function ($vacancy) use ($config) {
        //         $vacancy->rank_name = $config[$vacancy->rank] ?? 'Unknown Rank';
        //         $vacancy->ReportingTo =  $vacancy->first_name.'  ' .$vacancy->last_name;
        //         return $vacancy;
        //     });
    }

    /**
     * Audit W2-2: where a new hire sits. Only a vacancy that finished its approval chain (same rule as the Add
     * Employee picker: the final approver's row is ForwardedToNext), and the rank and department come from the
     * vacancy's position in this resort — never from the vacancy's own rank/department fields or the form.
     * Returns ['vacancy', 'position', 'dept_id', 'rank'] or null.
     */
    public static function approvedVacancyPlacement($resortId, $vacancyId): ?array
    {
        $vacancy = DB::table('vacancies')->where('id', $vacancyId)->where('Resort_id', $resortId)->first();
        if (!$vacancy) {
            return null;
        }
        // Verify-3 M3: and every earlier stage of that same request (lower rank code: 3 HR -> 7 Finance -> 8 GM)
        // is Approved/ForwardedToNext — a final row alone (e.g. Finance still on Hold) is not a finished chain.
        $final = self::TaFinalApproval($resortId);
        $approved = DB::table('t_anotification_parents as tap')
            ->join('t_anotification_children as tac', 'tac.Parent_ta_id', '=', 'tap.id')
            ->where('tap.V_id', $vacancy->id)
            ->where('tap.Resort_id', $resortId)
            ->where('tac.Approved_By', $final)
            ->where('tac.status', 'ForwardedToNext')
            ->whereNotExists(fn ($q) => $q->from('t_anotification_children as prev')
                ->whereColumn('prev.Parent_ta_id', 'tap.id')
                ->where('prev.Approved_By', '<', $final)
                ->whereNotIn('prev.status', ['Approved', 'ForwardedToNext']))
            ->exists();
        $position = $approved ? ResortPosition::where('id', $vacancy->position)->where('resort_id', $resortId)->first() : null;
        if (!$position || !$position->dept_id) {
            return null;
        }
        return ['vacancy' => $vacancy, 'position' => $position, 'dept_id' => (int) $position->dept_id, 'rank' => $position->Rank];
    }

    /**
     * W2-B (round 4): why a new hire into $vacancyId must be refused — the vacancy is Closed, or its headcount
     * (Total_position_required) is already filled; null = the hire may go ahead. Filled = the greater of active
     * employees linked by employees.vacancy_id and applicants at 'Contract Accepted' (same two sources as the
     * vacancy list's "X of Y hired"); $applicantId (the candidate being hired) is not counted against themselves.
     */
    public static function vacancyHireBlockReason($resortId, $vacancyId, $applicantId = null): ?string
    {
        $v = DB::table('vacancies')->where('id', $vacancyId)->where('Resort_id', $resortId)->first(['status', 'Total_position_required']);
        if (!$v) return null;   // callers already refuse a vacancy that isn't this resort's
        if ($v->status === 'Closed') {
            return 'This vacancy is closed. Reopen it before hiring into it.';
        }
        $required = (int) $v->Total_position_required;
        if ($required <= 0) return null;
        $employees = DB::table('employees')->where('resort_id', $resortId)->where('vacancy_id', $vacancyId)
            ->whereNotIn('status', ['Terminated', 'Inactive'])
            ->when($applicantId, fn ($q) => $q->where(fn ($w) => $w->whereNull('applicant_id')->orWhere('applicant_id', '!=', $applicantId)))
            ->count();
        $accepted = DB::table('applicant_wise_statuses as aws')->join('applicant_form_data as afd', 'afd.id', '=', 'aws.Applicant_id')
            ->where('afd.resort_id', $resortId)->where('afd.Parent_v_id', $vacancyId)->where('aws.status', 'Contract Accepted')
            ->when($applicantId, fn ($q) => $q->where('afd.id', '!=', $applicantId))
            ->distinct()->count('aws.Applicant_id');
        return max($employees, $accepted) >= $required
            ? 'This vacancy\'s headcount (' . $required . ') is already filled.'
            : null;
    }

    public static function TaFinalApproval($resort_id)
    {
        // Unconfigured resorts (no job_advertisements row, or FinalApproval
        // never set) must default to the full HR->Finance->GM chain (8),
        // same default already used in VacancyController's chain-creation
        // logic. Returning null here made every `Approved_By = TaFinalApproval()`
        // comparison in Common/TalentAcquisitionDashboardController/
        // MasterDashboardController silently match zero rows in SQL
        // (`x = NULL` is never true), so GM-approved vacancies never
        // reached HR's To Do List / Vacancies widgets on any resort that
        // hadn't explicitly configured FinalApproval.
        $final = JobAdvertisement::where("Resort_id",$resort_id)->first();

        return $final->FinalApproval ?? 8;
    }

    public static function getInterviewRoundsForPosition($vacancyRank)
    {
        $positionRounds = config('settings.PositionInterviewRounds');
        if ($vacancyRank && isset($positionRounds[(int)$vacancyRank])) {
            return $positionRounds[(int)$vacancyRank];
        }
        return config('settings.InterViewRound');
    }

    public static function getFinalRoundRank($vacancyRank)
    {
        $rounds = self::getInterviewRoundsForPosition($vacancyRank);
        $keys = array_keys($rounds);
        return (int) end($keys);
    }

    /**
     * Single source of truth for the applicant progress-ring calculation —
     * previously duplicated, drifted @php blocks in
     * TaUserApplicantsSideBar.blade.php and gridviwe.blade.php that
     * disagreed with each other for the same applicant (the grid card
     * showed a fully-hired, contract-accepted candidate at ~25% while the
     * sidebar correctly showed 100%, and had no Rejected handling at all).
     *
     * Total steps = 2 (application submitted + HR-shortlisted) + 2 per
     * interview round (started + completed) + 1 (Selected) + 4 (offer
     * sent/accepted, contract sent/accepted). Contract Accepted is the
     * only status that closes the ring — nothing in this pipeline goes
     * further (onboarding progress after that lives on employees.status,
     * a separate concern).
     *
     * $approvedBy is applicant_wise_statuses.As_ApprovedBy — the rank code
     * of the round currently under review (0 = pre-HR triage). Once
     * $status is one of the Offer/Contract family, As_ApprovedBy still
     * holds the FINAL interview round's rank (those transitions overwrite
     * the same row rather than appending a new one) — those four step
     * cases below deliberately never read it.
     */
    public static function applicantProgress($status, $approvedBy, $vacancyRank): array
    {
        $rounds     = self::getInterviewRoundsForPosition($vacancyRank);
        // array_keys() on config('settings.PositionInterviewRounds')'s '3'/'2'/'8'
        // string keys returns real ints (PHP auto-casts numeric-string array
        // keys) — normalize to strings so array_search below with strict
        // comparison actually matches against $approvedBy (a DB column value,
        // frequently a string) instead of silently returning false every time.
        $roundKeys  = array_map('strval', array_keys($rounds)); // e.g. ['3','2'] or ['3','2','8'] — HR, HOD, GM in order
        $roundCount = count($roundKeys);
        $totalSteps = 2 + ($roundCount * 2) + 1 + 4;
        $selectedStep = 2 + (2 * $roundCount) + 1;

        $roundIndexOf = function ($rankCode) use ($roundKeys) {
            $idx = array_search((string) $rankCode, $roundKeys, true);
            return $idx === false ? null : $idx;
        };

        $state = 'in_progress';
        $step  = 0;

        switch ($status) {
            case 'Sortlisted By Wisdom AI':
                $step = 1;
                break;

            case 'Rejected By Wisdom AI':
                // Dead status (never written), kept for old data — treat as
                // Rejected at the application-triage stage.
                $step = 1;
                $state = 'rejected';
                break;

            case 'Sortlisted':
                // Round-relative on purpose: booking the NEXT round after one
                // completes writes 'Sortlisted' with As_ApprovedBy already set
                // to that next round's rank — i=0 (HR-shortlisted right after
                // triage) is step 2, i=1 (HOD round about to start) is step 4,
                // matching the prior round's Complete step exactly.
                $i = $roundIndexOf($approvedBy) ?? 0;
                $step = 2 + (2 * $i);
                break;

            case 'Round':
                $i = $roundIndexOf($approvedBy) ?? 0;
                $step = 3 + (2 * $i);
                break;

            case 'Complete':
                $i = $roundIndexOf($approvedBy) ?? 0;
                $step = 4 + (2 * $i);
                break;

            case 'Rejected':
                // Same rank code (HR's) is written both for triage rejection
                // and for a rejection during the actual HR interview round —
                // the data doesn't distinguish these; treated as one step,
                // per the known ambiguity this formula deliberately accepts.
                $i = ((string) $approvedBy === '0') ? 0 : ($roundIndexOf($approvedBy) ?? 0);
                $step = 2 + (2 * $i);
                $state = 'rejected';
                break;

            case 'Selected':
                $step = $selectedStep;
                break;

            case 'Offer Letter Sent':
                $step = $selectedStep + 1;
                break;

            case 'Offer Letter Accepted':
                $step = $selectedStep + 2;
                break;

            case 'Offer Letter Rejected':
                // Reached "offer sent", then declined.
                $step = $selectedStep + 1;
                $state = 'rejected';
                break;

            case 'Contract Sent':
                $step = $selectedStep + 3;
                break;

            case 'Contract Accepted':
                // == $totalSteps — the only status that closes the ring.
                $step = $selectedStep + 4;
                $state = 'success';
                break;

            case 'Contract Rejected':
                // Reached "contract sent", then declined.
                $step = $selectedStep + 3;
                $state = 'rejected';
                break;

            default:
                // 'Pending' (the column's default, never actually written)
                // or anything unrecognized — pre-triage, step 0.
                $step = 0;
        }

        $percent = $totalSteps > 0 ? round(($step / $totalSteps) * 100, 2) : 0;

        return [
            'step'    => $step,
            'total'   => $totalSteps,
            'percent' => $percent,
            'state'   => $state,
        ];
    }

    public static function GmApprovedVacancy($resort_id,$rank,$take="")
    {

        $config = config('settings.Position_Rank');
        // $rank=6;


        if(3 == $rank  )
        {


            // $TodoData = ResortAdmin::join("t_anotification_parents as t5", "t5.resort_id", "=", "resort_admins.id")
            // ->join("t_anotification_children as t6", "t6.Parent_ta_id", "=", "t5.V_id")
            // ->join("vacancies as t1", "t1.id", "=", "t5.V_id")
            // ->join('resort_departments as t2', 't2.id', '=', 't1.department')
            // ->join('resort_positions as t3', 't3.id', '=', 't1.position')
            // ->join('employees as t4', 't4.Admin_Parent_id', '=', 't1.created_by')
            // ->join('job_advertisements as t7', 't7.Resort_id', '=', 'resort_admins.id')
            // ->leftjoin('application_links as t8', 't8.ta_child_id ', '=', 't6.id')
            // ->where("t6.status", "Approved")
            // ->where('t5.resort_id', $resort_id)
            // ->where('t6.Approved_By', '=', $rank)
            // ->latest('t6.created_at')
            // ->take(7)
            // ->get([
            //     't6.reason',
            //     't4.rank',
            //     't1.id as V_id',
            //     't6.id as ta_id',
            //     't3.position_title as Position',
            //     't2.name as Department',
            //     'resort_admins.id as user_id',
            //     't7.Jobadvimg',
            //     't7.link as adv_link',
            //     't7.link_Expiry_date as ExpiryDate'
            // ])->map(function ($vacancy) use ($config,$resort_id) {
            //     $vacancy->rank_name = $config[$vacancy->rank] ?? 'Unknown Rank';


            //     $resort_id_decode =base64_encode($resort_id.'/'.$vacancy->ta_id.'/'.$vacancy->V_id);
            //     $applicant_link = route('resort.applicantForm',$resort_id_decode);
            //     if(isset($vacancy->adv_link))
            //     {
            //         $vacancy->applicant_link =$vacancy->adv_link;

            //     }
            //     else
            //     {
            //         $vacancy->applicant_link = route('resort.applicantForm',$resort_id_decode);
            //     }

            //     $vacancy->applicationUrlshow = substr($applicant_link, 0, 30).'...';
            //     $vacancy->JobAdvertisement= URL::asset(config('settings.Resort_JobAdvertisement').'/'. Auth::guard('resort-admin')->user()->resort->resort_id."/".$vacancy->Jobadvimg);
            //     return $vacancy;
            // });

            $resort_Location =  Auth::guard('resort-admin')->user()->resort->resort_id;

            $VacanciesQuery = Vacancies::join('employees as t1','t1.id','=','vacancies.reporting_to')
                ->join('t_anotification_parents as t2','t2.V_id','=','vacancies.id')
                ->join('t_anotification_children as t3','t3.Parent_ta_id','=','t2.id')
                ->join('resort_departments as t4','t4.id','=','vacancies.department')
                ->join('resort_positions as t5','t5.id','=','vacancies.position')
                ->join('resort_admins as t6','t6.id','=','t1.Admin_Parent_id')
                ->join('job_advertisements as t7', 't7.Resort_id', '=', 'vacancies.Resort_id')
                ->leftjoin('application_links as t8', fn ($j) => $j->on('t8.ta_child_id', '=', 't3.id')->on('t8.Resort_id', '=', 'vacancies.Resort_id')) /* R11-L5 */
                ->leftjoin('applicant_form_data as t9', 't9.Parent_v_id', '=', 'vacancies.id')

                ->leftjoin('applicant_wise_statuses as t10', function ($join) {
                            $join->on('t10.Applicant_id', '=', 't9.id')
                                ->whereRaw('t10.id = (
                                    SELECT MAX(id)
                                    FROM applicant_wise_statuses
                                    WHERE Applicant_id = t9.id
                                )')
                                ->whereIn('t10.status', ['Sortlisted By Wisdom AI', 'Sortlisted', 'Complete']);


                })
                ->leftjoin('applicant_inter_view_details as t11', function ($join) {
                    $join->on('t11.Applicant_id', '=', 't9.id')
                        ->whereRaw('t11.id = (
                            SELECT MAX(id)
                            FROM applicant_inter_view_details
                            WHERE Applicant_id = t9.id
                        )');


                })
				->leftJoin('job_descriptions as jd', function ($join) {
				    $join->on('jd.Resort_id', '=', 'vacancies.Resort_id')
				        ->on('jd.Position_id', '=', 'vacancies.position');
				})
                ->where('vacancies.status', '=', "Active")
                ->where('vacancies.Resort_id',$resort_id)
                ->where('t3.status',"ForwardedToNext")
                ->where('vacancies.status', '=', "Active")
                ->where('t3.Approved_By', '=', Common::TaFinalApproval($resort_id))
                ->where(function($q) {
                    // No link yet (needs job advertisement) OR has HR-shortlisted applicant OR accepted invitation without meeting link
                    $q->where(function($q2) {
                        $q2->whereNull('t8.link')->orWhere('t8.link', '');
                    })->orWhereNotNull('t10.id')
                    ->orWhere(function($q3) {
                        $q3->where('t11.Status', 'Slot Booked')
                           ->where(function($q4) {
                               $q4->whereNull('t11.MeetingLink')->orWhere('t11.MeetingLink', '');
                           });
                    });
                })
                ->latest('t3.created_at');
            if(!isset($take))
            {
                $VacanciesQuery->take(7);
            }
                $Vacancies = $VacanciesQuery->get(
                [
                                't3.reason',
                                't1.rank',
                                't3.Approved_By',
                                'vacancies.id as V_id',
                                't3.id as ta_childid',

                                't5.position_title as Position',
								't5.id as Position_id',
                                't4.name as Department',
								't4.id as Deprt_id',
                                'vacancies.Resort_id',
                                't6.id as user_id',
                                't6.gender',
                                't6.first_name',
                                't6.last_name',

                                'vacancies.required_starting_date as Required',
                                'vacancies.budgeted as Budget',
                                'vacancies.employee_type as EmployeeType',
                                'vacancies.required_starting_date as Required',
                                't7.Jobadvimg',
                                't8.link as adv_link',
                                't8.link_Expiry_date as ExpiryDate',
                                // DB::raw('COUNT(t9.Parent_v_id) as applicant_count'),
                                't9.first_name',
                                't9.last_name',
                                't10.id as ApplicantStatus',
                                't9.passport_photo',
                                't9.id As ApplicantID',
                                't10.id as ApplicantStatus_id',
                                't11.Status as InterviewLinkStatus',
                                't11.MeetingLink as InterviewMeetingLink',
                                't11.id as InterviewId',
                                't10.status as ApplicationStatus',
                                't10.As_ApprovedBy',
								'jd.jobdescription as JobDescription',
                                'vacancies.rank as vacancy_rank'

                ])
                // ->map(function ($vacancy) use ($config,$resort_id,$resort_Location)
                // {
                //     $vacancy->rank_name = $config[$vacancy->rank] ?? 'Unknown Rank';


                //         $resort_id_decode =base64_encode($resort_id.'/'.$vacancy->ta_childid.'/'.$vacancy->V_id);
                //         $applicant_link = route('resort.applicantForm',$resort_id_decode);
                //         $vacancy->applicant_link = route('resort.applicantForm',$resort_id_decode);
                //         $vacancy->applicationUrlshow = substr($applicant_link, 0, 30).'...';
                //         $vacancy->JobAdvertisement= URL::asset(config('settings.Resort_JobAdvertisement').'/'. Auth::guard('resort-admin')->user()->resort->resort_id."/".$vacancy->Jobadvimg);
                //         $vacancy->profileImg = URL::asset( $vacancy->passport_photo);
                //         // $vacancy->InterviewLinkStatus =  $vacancy->InterviewLinkStatus == "null" ?  "Active": $vacancy->InterviewLinkStatuss;
                //         $vacancy->ApplicationStatus = $vacancy->ApplicationStatus == null ? " " : $vacancy-> ApplicationStatus;
                //         $vacancy->As_ApprovedBy = $vacancy->As_ApprovedBy == null ? 25 : $vacancy-> As_ApprovedBy;
				// 		$Questionnaire    = Questionnaire::where('Resort_id',$resort_id)
				// 											->where('Department_id',$vacancy->Deprt_id)
				// 											->where('Position_id',$vacancy->Position_id)
				// 											->first();

				// 		if(isset($Questionnaire->id))
				// 		{
				// 			$vacancy->LinkShareOrNot = "Yes";
				// 		}
				// 		else
				// 		{
				// 			$vacancy->LinkShareOrNot = "No";

				// 		}
                //         return $vacancy;
                // });
				->map(function ($vacancy) use ($config, $resort_id, $resort_Location) {
					$vacancy->rank_name = $config[$vacancy->Approved_By] ?? 'Unknown Rank';

					// Generate base applicant link
					$resort_id_decode = base64_encode($resort_id . '/' . $vacancy->ta_childid . '/' . $vacancy->V_id);
					$applicant_link_base = route('resort.applicantForm', $resort_id_decode);

					// Add source links
					$hiringSources = HiringSource::where('resort_id', $resort_id)->get();
					$sourceLinks = [];
					foreach ($hiringSources as $source) {
						$sourceIdEncoded = base64_encode($source->id);
						$sourceLinks[] = $applicant_link_base . '?source=' . $sourceIdEncoded;
					}

					$vacancy->source_links = $sourceLinks; // Store all source links

					// Default single applicant link (if needed)
					$vacancy->applicant_link = $applicant_link_base;

					// Shortened URL for display
					$vacancy->applicationUrlshow = substr($applicant_link_base, 0, 30) . '...';

					// Generate other links
					// Was building a URL straight from $vacancy->Jobadvimg (often
					// empty — most vacancies have no per-vacancy override), which
					// 404'd whenever there was no override. Separately,
					// allJobAdImages pulled EVERY JobAdvertisement row for the
					// whole resort with no vacancy_id scoping at all, so the
					// carousel mixed in every OTHER position's poster too —
					// fixed by scoping to this vacancy's own poster(s) plus the
					// resort-wide defaults (vacancy_id IS NULL) a resort can
					// upload more than one of, which is the actual multi-poster
					// picker this carousel is for.
					$posterRows = JobAdvertisement::where('Resort_id', $resort_id)
						->where(function($q) use ($vacancy) {
							$q->where('vacancy_id', $vacancy->V_id)->orWhereNull('vacancy_id');
						})
						->get();
					$posterUrls = $posterRows->map(function($ad) use ($resort_id) {
						return self::GetJobAdvertisementImage($resort_id, $ad->Jobadvimg ?? null);
					})->values()->toArray();
					// Raw filenames in the same order as allJobAdImages — the modal's
					// "pick a poster and submit" flow needs the actual filename to
					// save, not the resolved (and for Wasabi, presigned/expiring) URL.
					$posterFiles = $posterRows->pluck('Jobadvimg')->values()->toArray();
					if (empty($posterUrls)) {
						$posterUrls = [self::GetJobAdvertisementImage($resort_id, null)];
						$posterFiles = [null];
					}
					$vacancy->JobAdvertisement = $posterUrls[0];
					$vacancy->allJobAdImages = $posterUrls;
					$vacancy->allJobAdImageFiles = $posterFiles;
					$vacancy->profileImg = URL::asset($vacancy->passport_photo);
					$vacancy->ApplicationStatus = $vacancy->ApplicationStatus == null ? " " : $vacancy->ApplicationStatus;
					$vacancy->As_ApprovedBy = $vacancy->As_ApprovedBy == null ? 25 : $vacancy->As_ApprovedBy;

					// Check for questionnaire
					$Questionnaire = Questionnaire::where('Resort_id', $resort_id)
						->where('Department_id', $vacancy->Deprt_id)
						->where('Position_id', $vacancy->Position_id)
						->first();

					$vacancy->LinkShareOrNot = isset($Questionnaire->id) ? "Yes" : "No";

					return $vacancy;
				});
                // Add upcoming interviews to the todo list
                $upcomingInterviews = ApplicantInterViewDetails::join('applicant_form_data as af', 'af.id', '=', 'applicant_inter_view_details.Applicant_id')
                    ->join('vacancies as v', 'v.id', '=', 'af.Parent_v_id')
                    ->join('resort_positions as rp', 'rp.id', '=', 'v.position')
                    ->where('applicant_inter_view_details.resort_id', $resort_id)
                    ->whereIn('applicant_inter_view_details.Status', ['Pending Review', 'Invitation Sent', 'Slot Booked'])
                    ->where('applicant_inter_view_details.InterViewDate', '>=', Carbon::today()->format('Y-m-d'))
                    ->orderBy('applicant_inter_view_details.InterViewDate', 'asc')
                    ->take(5)
                    ->get([
                        'af.first_name', 'af.last_name', 'af.passport_photo', 'af.id as ApplicantID',
                        'v.id as V_id', 'rp.position_title as Position', 'v.Resort_id',
                        'applicant_inter_view_details.InterViewDate',
                        'applicant_inter_view_details.ResortInterviewtime',
                        'applicant_inter_view_details.Status as InterviewStatus',
                    ])
                    ->map(function ($item) {
                        $item->is_upcoming_interview = true;
                        $item->profileImg = URL::asset($item->passport_photo);
                        return $item;
                    });

                $Vacancies = $Vacancies->concat($upcomingInterviews);

				return $Vacancies;
        }
        elseif(in_array((int)$rank, [2, 8]))
        {
            // HOD (rank 2) or GM (rank 8) - show applicants awaiting their round action
            $resort_Location = Auth::guard('resort-admin')->user()->resort->resort_id;
            $employee = Auth::guard('resort-admin')->user()->GetEmployee;
            $userDeptId = $employee ? $employee->Dept_id : null;

            // For HOD: show applicants where HR (rank 3) round is Complete
            // For GM: show applicants where HOD (rank 2) round is Complete
            $previousRoundRank = ($rank == 2) ? 3 : 2;

            $VacanciesQuery = Vacancies::join('resort_positions as t5', 't5.id', '=', 'vacancies.position')
                ->join('resort_departments as t4', 't4.id', '=', 'vacancies.department')
                ->join('applicant_form_data as t9', 't9.Parent_v_id', '=', 'vacancies.id')
                ->join('applicant_wise_statuses as t10', function ($join) use ($previousRoundRank) {
                    $join->on('t10.Applicant_id', '=', 't9.id')
                        ->whereRaw('t10.id = (SELECT MAX(id) FROM applicant_wise_statuses WHERE Applicant_id = t9.id)')
                        ->where('t10.status', '=', 'Complete')
                        ->where('t10.As_ApprovedBy', '=', $previousRoundRank);
                })
                ->where('vacancies.status', 'Active')
                ->where('vacancies.Resort_id', $resort_id);

            // HOD only sees their department's applicants
            if ($rank == 2 && $userDeptId) {
                $VacanciesQuery->where('vacancies.department', $userDeptId);
            }

            $Vacancies = $VacanciesQuery->latest('t10.created_at')
                ->take(7)
                ->get([
                    'vacancies.id as V_id',
                    't5.position_title as Position',
                    't4.name as Department',
                    'vacancies.Resort_id',
                    't9.first_name',
                    't9.last_name',
                    't9.passport_photo',
                    't9.id as ApplicantID',
                    't10.id as ApplicantStatus_id',
                    't10.status as ApplicationStatus',
                    't10.As_ApprovedBy',
                    'vacancies.rank as vacancy_rank'
                ])
                ->map(function ($vacancy) use ($config, $resort_Location) {
                    $vacancy->rank_name = $config[$vacancy->As_ApprovedBy] ?? 'Unknown Rank';
                    if ($vacancy->passport_photo) {
                        $getFile = Common::GetApplicantAWSFile($vacancy->passport_photo);
                        $vacancy->profileImg = $getFile['NewURLshow'] ?? URL::asset($vacancy->passport_photo);
                    } else {
                        $vacancy->profileImg = null;
                    }
                    // Set fields that the blade template checks but aren't relevant for HOD/GM
                    $vacancy->InterviewLinkStatus = null;
                    $vacancy->InterviewMeetingLink = null;
                    return $vacancy;
                });

            // Add upcoming interviews for HOD/GM
            $interviewQuery = ApplicantInterViewDetails::join('applicant_form_data as af', 'af.id', '=', 'applicant_inter_view_details.Applicant_id')
                ->join('vacancies as v', 'v.id', '=', 'af.Parent_v_id')
                ->join('resort_positions as rp', 'rp.id', '=', 'v.position')
                ->where('applicant_inter_view_details.resort_id', $resort_id)
                ->whereIn('applicant_inter_view_details.Status', ['Pending Review', 'Invitation Sent', 'Slot Booked'])
                ->where('applicant_inter_view_details.InterViewDate', '>=', Carbon::today()->format('Y-m-d'));

            // HOD only sees their department interviews
            if ($rank == 2 && $userDeptId) {
                $interviewQuery->where('v.department', $userDeptId);
            }

            $upcomingInterviews = $interviewQuery->orderBy('applicant_inter_view_details.InterViewDate', 'asc')
                ->take(5)
                ->get([
                    'af.first_name', 'af.last_name', 'af.passport_photo', 'af.id as ApplicantID',
                    'v.id as V_id', 'rp.position_title as Position', 'v.Resort_id',
                    'applicant_inter_view_details.InterViewDate',
                    'applicant_inter_view_details.ResortInterviewtime',
                    'applicant_inter_view_details.Status as InterviewStatus',
                ])
                ->map(function ($item) {
                    $item->is_upcoming_interview = true;
                    $item->profileImg = URL::asset($item->passport_photo);
                    return $item;
                });

            $Vacancies = $Vacancies->concat($upcomingInterviews);

            return $Vacancies;
        }
        else
        {
            return collect();
        }
    }

	public static function getTimezoneByCountry($country) {
		// dd($country);
		$timezones = DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, $country);
		return $timezones ?: 'Unknown Timezone';
	}

	/**
	 * Single choke point every mail-sending path routes through: overrides
	 * the smtp mailer + from-address with the resort's own SMTP config, if
	 * one exists. No row for the resort = no-op, system default (.env)
	 * stays in effect. Laravel resolves the smtp mailer transport lazily,
	 * so calling this once before any Mail::send()/Mail::to() in the same
	 * request/job is enough — no per-caller changes needed.
	 */
	public static function applyResortSmtpConfig($resortId)
	{
		// Demo ENV: mail sent from here on belongs to this resort — redirect it if it's the demo.
		\App\Support\Demo\DemoMail::enterResort($resortId);

		if (empty($resortId)) {
			return;
		}

		$config = ResortSmtpConfig::where('resort_id', $resortId)->first();

		if (!$config) {
			Log::warning("No resort_smtp_configs row for resort_id {$resortId} — email falling back to system default (Wisdom) identity.");
			return;
		}

		config([
			'mail.mailers.smtp.host' => $config->host,
			'mail.mailers.smtp.port' => $config->port,
			'mail.mailers.smtp.username' => $config->username,
			'mail.mailers.smtp.password' => $config->password,
			'mail.mailers.smtp.encryption' => $config->encryption,
			'mail.from.address' => $config->from_address,
			'mail.from.name' => $config->from_name,
			'mail.reply_to.address' => $config->from_address, // replies go to the resort, not Wisdom
			'mail.reply_to.name' => $config->from_name,
		]);
	}

	/**
     * Send email using a template */
	public static function sendTemplateEmail($Module =null,$templateId, $recipientEmail, $dynamicData, $resortId = null)
	{

		try {
			// The template must belong to the caller's resort: its resort picks the
			// SMTP account, so an id from another resort must never be accepted.
			// Callers are resort-portal actions, so the logged-in resort is the default.
			$resortId = $resortId ?: optional(Auth::guard('resort-admin')->user())->resort_id;
			if (!$resortId) {
				throw new \Illuminate\Database\Eloquent\ModelNotFoundException('No resort for template ' . $templateId);
			}
			// Fetch the template
            if($Module == "Disciplinary")
            {
                $template =  DisciplinaryEmailmodel::where('resort_id', $resortId)->findOrFail($templateId);
            // Replace placeholders in the email body and subject
                $body = self::replacePlaceholders($template->content, $dynamicData);

                $subject = self::replacePlaceholders($template->subject, $dynamicData);
                $resortId = $template->resort_id;
            }
            if($Module=="TalentAcquisition")
            {
                $template = TaEmailTemplate::where('Resort_id', $resortId)->findOrFail($templateId);
                // Replace placeholders in the email body and subject
                $body = self::replacePlaceholders($template->MailTemplete, $dynamicData);

                $subject = self::replacePlaceholders($template->MailSubject, $dynamicData);
                $resortId = $template->Resort_id;
            }

			TaEmailSent::dispatch($recipientEmail, $subject, ['mainbody' => $body], $resortId ?? null);

			return true;
		} catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
			// Specific exception for when the template is not found
			\Log::error("Email template not found: " . $e->getMessage());
			return "Template not found.";
		} catch (\Exception $e) {
			// Catch all other exceptions
			\Log::error("Failed to send email: " . $e->getMessage());
			return "Failed to send email: " . $e->getMessage();
		}
	}

    /**
     * Replace placeholders in the template
     *
     * @param string $template
     * @param array $data
     * @return string
     */
    private static function replacePlaceholders($template, $data)
    {
        // Templates in the DB are inconsistent: some use {{candidate_name}},
        // some use {{candidate name}} (with a space, copy-pasted from a doc),
        // some use {{Candidate Name}} (title case). Replace all common
        // variants for each key so the email body never leaks raw placeholders.
        //
        // Word/Google Docs copy-paste also sneaks in non-breaking spaces
        // (U+00A0). Normalise them to regular spaces *inside the template*
        // before matching, so the regex below doesn't have to think about it.
        $template = str_replace("\xC2\xA0", ' ', (string) $template);

        foreach ($data as $key => $value) {
            // Every caller passes plain scalars (name, date, link) to be
            // interpolated into an HTML email body — none intentionally
            // carry markup. Left unescaped, an applicant-controlled value
            // (e.g. candidate_name) rendered raw HTML/JS in the recipient's
            // mail client. commonEmail.blade.php renders the whole body
            // with {!! !!}, so this is the one place to close it.
            $val          = htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
            $underscore   = $key;                                    // candidate_name
            $spaced       = str_replace('_', ' ', $key);             // candidate name
            $titleSpaced  = ucwords($spaced);                        // Candidate Name
            $titleSnake   = ucwords($underscore, '_');               // Candidate_Name

            foreach (array_unique([$underscore, $spaced, $titleSpaced, $titleSnake]) as $variant) {
                // Build a pattern that tolerates: any whitespace inside
                // {{ }}, multi-space gaps between the words of the
                // variant, and any case (the `i` flag). Each literal
                // space in the variant becomes `\s+` in the regex.
                $core = preg_quote($variant, '/');
                $core = preg_replace('/\\\\?\s+/', '\\\\s+', $core);
                $template = preg_replace(
                    '/\{\{\s*' . $core . '\s*\}\}/i',
                    $val,
                    $template
                );
            }
        }
        return $template;
    }

    /**
     * "First Last" of an Admin/ResortAdmin id, looked up once per id: models' created_by accessors run for every
     * serialized row (DataTables lists), which was one query per row.
     * ponytail: static per-process memo; a queue worker can show a renamed creator's old name until restart.
     */
    public static function personName(string $model, $id): string
    {
        static $names = [];
        if (!$id) {
            return '';
        }
        return $names[$model][$id] ??= (($a = $model::select('first_name', 'last_name')->find($id)) ? ucwords($a->first_name . ' ' . $a->last_name) : '');
    }

    /** Approved leaves overlapping $from..$to for these employees, grouped by emp_id: one query for a roster grid instead of one per employee per day. */
    public static function approvedLeavesByEmployee($empIds, $from, $to)
    {
        return EmployeeLeave::join('leave_categories as t4', 't4.id', '=', 'employees_leaves.leave_category_id')
            ->whereIn('employees_leaves.emp_id', collect($empIds)->filter()->unique()->values())
            ->where('employees_leaves.status', 'Approved')
            ->whereDate('employees_leaves.from_date', '<=', $to)
            ->whereDate('employees_leaves.to_date', '>=', $from)
            ->orderBy('employees_leaves.id')
            ->get(['employees_leaves.emp_id', 't4.color', 't4.leave_type', 't4.leave_category', 'employees_leaves.from_date', 'employees_leaves.to_date'])
            ->groupBy('emp_id');
    }

    public static function GetRosterdata($resort_id,$duty_roster_id,$Employee,$WeekstartDate, $WeekendDate, $startOfMonth,$endOfMonth,$flag)
    {

        if($flag =="weekly")
        {

            // Batch all approved leave rows for this employee covering the
            // whole week in one query instead of one EmployeeLeave query per
            // day (previously up to 7+ queries per call, x10 paginated rows
            // x N tabs on the duty-roster page).
            $approvedWeekLeaves = EmployeeLeave::join('leave_categories as t4', 't4.id', '=', 'employees_leaves.leave_category_id')
                ->where('employees_leaves.Emp_id', $Employee)
                ->where('employees_leaves.status', 'Approved')
                ->where('t4.resort_id', $resort_id)
                ->whereDate('employees_leaves.from_date', '<=', $WeekendDate)
                ->whereDate('employees_leaves.to_date', '>=', $WeekstartDate)
                ->get(['t4.color', 't4.leave_type', 't4.leave_category', 'employees_leaves.total_days', 'employees_leaves.from_date', 'employees_leaves.to_date']);

            $findApprovedLeaveForDate = function ($date) use ($approvedWeekLeaves) {
                $target = Carbon::parse($date);
                foreach ($approvedWeekLeaves as $leave) {
                    if (Carbon::parse($leave->from_date)->lte($target) && Carbon::parse($leave->to_date)->gte($target)) {
                        return $leave;
                    }
                }
                return null;
            };

            $DutyRoster = DutyRoster::join('duty_roster_entries as t2', 't2.Emp_id', '=', 'duty_rosters.Emp_id')
             ->join('shift_settings as t1','t1.id',"=","t2.Shift_id")
             ->whereBetween('t2.date',[$WeekstartDate, $WeekendDate])
             ->where('t1.resort_id','=',$resort_id)
             ->where('duty_rosters.id','=',$duty_roster_id)
            //  ->where('duty_rosters.Year','=',date('Y'))
             ->orderBy('t2.date','asc')
             ->get(['t2.Status','t2.id as Attd_id','t2.date','t2.Shift_id','t2.roster_id','duty_rosters.DayOfDate','t1.ShiftName','t2.OverTime','t1.StartTime','t1.EndTime','t2.DayWiseTotalHours'])
             ->map(function ($roster) use ($findApprovedLeaveForDate) {
                 if($roster->ShiftName =="First Shift")
                 {
                     $roster->ShiftNameColor = "createDuty-green";
                 }
                 if($roster->ShiftName =="Second Shift")
                 {
                     $roster->ShiftNameColor = "createDuty-yellow";
                 }
                 if($roster->ShiftName =="General Shift")
                 {
                     $roster->ShiftNameColor = "createDuty-skyBlue";
                 }
                 if($roster->ShiftName =="Night Shift")
                 {
                     $roster->ShiftNameColor = "createDuty-purple";
                 }

                 if($roster->DayOfDate == date('D',strtotime($roster->date)))
                 {
                     $roster->DayOfDate = $roster->DayOfDate;
                 }

                 $employeeLeave = $findApprovedLeaveForDate($roster->date);

                 $roster->LeaveType     = $employeeLeave->leave_type ?? $roster->Status;
                 $roster->LeaveCategory = $employeeLeave->leave_category ?? null;
                 $roster->LeaveDays     = $employeeLeave->total_days ?? null;
                 $roster->LeaveFromDate = $employeeLeave->from_date ?? null;
                 $roster->LeaveToDate   = $employeeLeave->to_date ?? null;
                 $roster->LeaveColor    = $employeeLeave->color ?? ($roster->Status ? "" : "#be09af");
                 $roster->LeaveFirstName = isset($employeeLeave->leave_type)
                     ? substr($employeeLeave->leave_type, 0, 1)
                     : (isset($roster->Status) ? substr($roster->Status, 0, 1) : "-");

                 return $roster;
             });

            // Same backfill as the Monthwise branch: a day with no
            // duty_roster_entries row at all must still surface an
            // approved leave covering it, not just be absent.
            if (!empty($Employee)) {
                $existingDates = $DutyRoster->pluck('date')->map(fn($d) => is_object($d) ? $d->format('Y-m-d') : (string) $d)->toArray();
                $dateIterator  = Carbon::parse($WeekstartDate);
                $weekEnd       = Carbon::parse($WeekendDate);
                while ($dateIterator->lte($weekEnd)) {
                    $date = $dateIterator->format('Y-m-d');
                    if (!in_array($date, $existingDates, true)) {
                        $placeholderLeave = $findApprovedLeaveForDate($date);
                        $DutyRoster->push((object)[
                            'Status'            => null,
                            'Attd_id'           => null,
                            'Emp_id'            => $Employee,
                            'date'              => $date,
                            'Shift_id'          => null,
                            'roster_id'         => null,
                            'DayOfDate'         => Carbon::parse($date)->format('D'),
                            'ShiftName'         => null,
                            'OverTime'          => null,
                            'StartTime'         => null,
                            'EndTime'           => null,
                            'DayWiseTotalHours' => null,
                            'ShiftNameColor'    => null,
                            'LeaveType'         => $placeholderLeave->leave_type ?? null,
                            'LeaveCategory'     => $placeholderLeave->leave_category ?? null,
                            'LeaveDays'         => $placeholderLeave->total_days ?? null,
                            'LeaveFromDate'     => $placeholderLeave->from_date ?? null,
                            'LeaveToDate'       => $placeholderLeave->to_date ?? null,
                            'LeaveColor'        => $placeholderLeave->color ?? "",
                            'LeaveFirstName'    => isset($placeholderLeave->leave_type) ? substr($placeholderLeave->leave_type, 0, 1) : "-",
                        ]);
                    }
                    $dateIterator->addDay();
                }
                $DutyRoster = $DutyRoster->sortBy('date')->values();
            }
        }
        if($flag =="Monthwise")
        {
                // Called once per employee on roster pages; the resort's leave colours are the same each time.
                // ponytail: per-process memo refreshed every 60s (only long-running workers keep it across requests).
                static $leaveColors = [];
                if (!isset($leaveColors[$resort_id]) || $leaveColors[$resort_id]['at'] < time() - 60) {
                    $leaveColors[$resort_id] = ['at' => time(), 'rows' => LeaveCategory::where('resort_id', $resort_id)->get(['leave_type', 'color'])];
                }
                $LeaveCategory = $leaveColors[$resort_id]['rows'];
                $leaveColorByType = $LeaveCategory->pluck('color', 'leave_type');
                // Use the EMPLOYEE id to scope the entries — the previous
                // filter `where('duty_rosters.id', '=', $duty_roster_id)`
                // broke when the calling controller's groupBy('employees.id')
                // happened to pick an old/different duty_rosters row for the
                // same employee. The date range already restricts to the
                // viewed month, so widening on Emp_id is safe.
                // Join duty_rosters via the entry's roster_id (proper FK)
                // instead of the employee id — the latter cross-multiplies
                // when an employee has multiple duty_rosters rows
                // (different periods).
                $DutyRoster = \App\Models\DutyRosterEntry::from('duty_roster_entries as t2')
                    ->leftJoin('duty_rosters', 'duty_rosters.id', '=', 't2.roster_id')
                    ->join('shift_settings as t1', 't1.id', '=', 't2.Shift_id')
                    ->whereBetween('t2.date', [$startOfMonth->format('Y-m-d'), $endOfMonth->format('Y-m-d')])
                    ->where('t1.resort_id', '=', $resort_id)
                    ->when(!empty($Employee), fn($q) => $q->where('t2.Emp_id', '=', $Employee))
                    ->orderBy('t2.date', 'asc')
                    ->get([
                        't2.Status', 't2.id as Attd_id', 't2.Emp_id', 't2.date', 't2.Shift_id', 't2.roster_id', 'duty_rosters.DayOfDate',
                        't1.ShiftName', 't2.OverTime', 't1.StartTime', 't1.EndTime', 't2.DayWiseTotalHours'
                    ]);

                // Batch all approved leave rows for every employee appearing
                // in this result set in one query, instead of one
                // EmployeeLeave query (plus a redundant leave_categories
                // color query) per row — previously up to 2 extra queries
                // per duty-roster-entry row for the whole visible month.
                $monthEmpIds = $DutyRoster->pluck('Emp_id')->filter()->unique()->values();
                if ($monthEmpIds->isEmpty() && !empty($Employee)) {
                    $monthEmpIds = collect([$Employee]);
                }
                $approvedMonthLeaves = $monthEmpIds->isEmpty()
                    ? collect()
                    : EmployeeLeave::join('leave_categories as t4', 't4.id', '=', 'employees_leaves.leave_category_id')
                        ->whereIn('employees_leaves.Emp_id', $monthEmpIds)
                        ->where('employees_leaves.status', 'Approved')
                        ->where('t4.resort_id', $resort_id)
                        ->whereDate('employees_leaves.from_date', '<=', $endOfMonth)
                        ->whereDate('employees_leaves.to_date', '>=', $startOfMonth)
                        ->get(['employees_leaves.Emp_id', 't4.color', 't4.leave_type', 't4.leave_category', 'employees_leaves.total_days', 'employees_leaves.from_date', 'employees_leaves.to_date', 'employees_leaves.leave_category_id'])
                        ->groupBy('Emp_id');

                $findApprovedLeaveForEmpDate = function ($empId, $date) use ($approvedMonthLeaves) {
                    $target = Carbon::parse($date);
                    foreach ($approvedMonthLeaves->get($empId, collect()) as $leave) {
                        if (Carbon::parse($leave->from_date)->lte($target) && Carbon::parse($leave->to_date)->gte($target)) {
                            return $leave;
                        }
                    }
                    return null;
                };

                $DutyRoster = $DutyRoster
                    ->map(function ($roster)    use ($LeaveCategory, $leaveColorByType, $findApprovedLeaveForEmpDate) {

                        // Matches real shift names (e.g. "Morning Shift") via
                        // keyword lookup instead of exact-matching only the
                        // old "First/Second/General/Night Shift" naming.
                        $roster->ShiftNameColor = self::shiftNameColor($roster->ShiftName);

                        $statusCount = [ ];

                        foreach ($LeaveCategory as $leave) {
                            $statusCount[$leave->leave_type] = 0;
                        }

                        // Get Employee Leave data
                        $EmployeeLeave = $findApprovedLeaveForEmpDate($roster->Emp_id, $roster->date);

                        $roster->LeaveType = $EmployeeLeave->leave_type ?? $roster->Status;
                        $roster->LeaveCategory = $EmployeeLeave->leave_category ?? null;
                        $roster->LeaveDays = $EmployeeLeave->total_days ?? null;
                        $roster->LeaveFromDate = $EmployeeLeave->from_date ?? null;
                        $roster->LeaveToDate = $EmployeeLeave->to_date ?? null;
                        $leaveCategoryColor = $leaveColorByType[$roster->Status] ?? null;

                        if (isset($roster->Status)) {
                            if (isset($EmployeeLeave->color)) {
                                $roster->LeaveColor = $EmployeeLeave->color;
                            } elseif ($leaveCategoryColor) {
                                $roster->LeaveColor = $leaveCategoryColor;
                            } else {

                                $roster->LeaveColor = "";
                            }
                        } else {
                            $roster->LeaveColor = "#be09af";
                        }


                            if (isset($statusCount[$roster->Status]))
                            {

                                $statusCount[$roster->Status] += 1;
                            }
                            if (isset($statusCount[$roster->leave_type]))
                            {
                                $statusCount[$roster->leave_type] += 1;
                            }

                        $roster->StatusCount = $statusCount;
                                if(isset($EmployeeLeave->leave_type)) {
                                    $roster->LeaveFirstName = substr($EmployeeLeave->leave_type, 0, 1);
                                }
                                elseif(isset($roster->Status))
                                {
                                    $roster->LeaveFirstName = substr($roster->Status, 0, 1);
                                }
                                else
                                {
                                    $roster->LeaveFirstName = "-";
                                }
                        return $roster;
                    });

            // Same gap as dutyRosterMonthAndWeekWise's Monthwise branch: a
            // day with no duty_roster_entries row at all (the common case
            // during a long approved leave like Maternity Leave, where no
            // shift is ever assigned) was simply absent from the result —
            // this is the employee's OWN dashboard/duty-roster view, so a
            // missing day here read as "nothing scheduled" instead of
            // showing the approved leave that actually covers it.
            if (!empty($Employee)) {
                $existingDates = $DutyRoster->pluck('date')->map(fn($d) => is_object($d) ? $d->format('Y-m-d') : (string) $d)->toArray();
                $dateIterator  = Carbon::parse($startOfMonth);
                $monthEnd      = Carbon::parse($endOfMonth);
                while ($dateIterator->lte($monthEnd)) {
                    $date = $dateIterator->format('Y-m-d');
                    if (!in_array($date, $existingDates, true)) {
                        $placeholderLeave = $findApprovedLeaveForEmpDate($Employee, $date);
                        $DutyRoster->push((object)[
                            'Status'            => null,
                            'Attd_id'           => null,
                            'Emp_id'            => $Employee,
                            'date'              => $date,
                            'Shift_id'          => null,
                            'roster_id'         => null,
                            'DayOfDate'         => Carbon::parse($date)->format('D'),
                            'ShiftName'         => null,
                            'OverTime'          => null,
                            'StartTime'         => null,
                            'EndTime'           => null,
                            'DayWiseTotalHours' => null,
                            'ShiftNameColor'    => null,
                            'LeaveType'         => $placeholderLeave->leave_type ?? null,
                            'LeaveCategory'     => $placeholderLeave->leave_category ?? null,
                            'LeaveDays'         => $placeholderLeave->total_days ?? null,
                            'LeaveFromDate'     => $placeholderLeave->from_date ?? null,
                            'LeaveToDate'       => $placeholderLeave->to_date ?? null,
                            'LeaveColor'        => $placeholderLeave->color ?? "",
                            'LeaveFirstName'    => isset($placeholderLeave->leave_type) ? substr($placeholderLeave->leave_type, 0, 1) : "-",
                        ]);
                    }
                    $dateIterator->addDay();
                }
                $DutyRoster = $DutyRoster->sortBy('date')->values();
            }
        }
        return $DutyRoster;
    }

    public static function GetOverTime($resort_id,$duty_roster_id,$Employee,$WeekstartDate, $WeekendDate,$startOfMonth ,$endOfMonth,$flag)
    {

        if($flag =="weekly")
        {
            $DutyRoster = DutyRoster::join('parent_attendaces as t2','t2.Emp_id',"=","duty_rosters.Emp_id")
             ->join('shift_settings as t1','t1.id',"=","t2.Shift_id")
            //  ->whereBetween('t2.date',[$WeekstartDate, $WeekendDate])
             ->where('t1.resort_id','=',$resort_id)
             ->where('duty_rosters.id','=',$duty_roster_id)
            //  ->where('duty_rosters.Year','=',date('Y'))
             ->orderBy('t2.date','asc')
             ->whereIn('t2.Status',['Present','Absent','DayOff'])

             ->get(['t2.Status','t2.id as Attd_id','t2.date','t2.Shift_id','duty_rosters.DayOfDate','t1.ShiftName','OverTime','t1.StartTime','t1.EndTime','t2.DayWiseTotalHours'])
             ->map(function ($roster)
             {

                 if($roster->ShiftName =="First Shift")
                 {
                     $roster->ShiftNameColor = "createDuty-green";
                 }
                 if($roster->ShiftName =="Second Shift")
                 {
                     $roster->ShiftNameColor = "createDuty-yellow";
                 }
                 if($roster->ShiftName =="General Shift")
                 {
                     $roster->ShiftNameColor = "createDuty-skyBlue";
                 }
                 if($roster->ShiftName =="Night Shift")
                 {
                     $roster->ShiftNameColor = "createDuty-purple";
                 }

                 if($roster->DayOfDate == date('D',strtotime($roster->date)))
                 {
                     $roster->DayOfDate = $roster->DayOfDate;
                 }


                 $PublicHoliday= PublicHoliday::where('holiday_date',date('d-m-Y',strtotime($roster->date)))->first();

                if(isset($PublicHoliday))
                {
                    $roster->publicholiday = "yes";
                }
                else
                {

                    $roster->publicholiday = "no";
                }
                 return $roster;
             });
        }

        if($flag =="Monthwise")
        {
            $startOfMonth = Carbon::now()->startOfMonth()->format('Y-m-d'); // First day of the month
            $endOfMonth = Carbon::now()->endOfMonth()->format('Y-m-d'); // Last day of the month

                $LeaveCategory = LeaveCategory::where('resort_id', $resort_id)->get(['leave_type']);
                $DutyRoster = DutyRoster::join('parent_attendaces as t2', 't2.Emp_id', '=', 'duty_rosters.Emp_id')
                    ->join('shift_settings as t1', 't1.id', '=', 't2.Shift_id')
                    ->whereBetween('t2.date', [$startOfMonth, $endOfMonth])
                    ->where('duty_rosters.Year', '=', date('Y'))
                    ->where('t1.resort_id', '=', $resort_id)
                    ->where('duty_rosters.id', '=', $duty_roster_id)
                    ->orderBy('t2.date', 'asc')

                    ->whereIn('t2.Status',['Present','Absent','DayOff'])
                    ->get([
                        't2.Status', 't2.id as Attd_id', 't2.Emp_id', 't2.date', 't2.Shift_id', 'duty_rosters.DayOfDate',
                        't1.ShiftName', 'OverTime', 't1.StartTime', 't1.EndTime', 't2.DayWiseTotalHours'
                    ])
                    ->map(function ($roster)    use ($LeaveCategory,$resort_id) {

                        $statusCount = [ ];

                        foreach ($LeaveCategory as $leave) {
                            $statusCount[$leave->leave_type] = 0;
                        }


                        // Get Employee Leave data
                        $EmployeeLeave = EmployeeLeave::join('leave_categories as t4', 't4.id', '=', 'employees_leaves.leave_category_id')
                            ->where('employees_leaves.Emp_id', $roster->Emp_id)
                            ->where('employees_leaves.status', 'Approved')
                            ->where(function ($query) use ($roster) {
                                $query->whereDate('employees_leaves.from_date', '<=', $roster->date)
                                    ->whereDate('employees_leaves.to_date', '>=', $roster->date);
                            })
                            ->first(['t4.color', 't4.leave_type', 'employees_leaves.total_days', 'employees_leaves.from_date', 'employees_leaves.to_date', 'employees_leaves.leave_category_id']);

                        $roster->LeaveType = $EmployeeLeave->leave_type ?? $roster->Status;
                        $roster->LeaveDays = $EmployeeLeave->total_days ?? null;
                        $roster->LeaveFromDate = $EmployeeLeave->from_date ?? null;
                        $roster->LeaveToDate = $EmployeeLeave->to_date ?? null;
                        $LeaveCategorycolur  = LeaveCategory::where('resort_id', $resort_id)->where("leave_type", $roster->Status)->first(['color']);

                         $roster->LeaveColor = isset($roster->Status) ?(isset($EmployeeLeave) ? $EmployeeLeave->color : '#9E5CF726') :'#9E5CF726';

                            if (isset($statusCount[$roster->Status]))
                            {
                                $statusCount[$roster->Status] += 1;
                            }
                            if (isset($statusCount[$roster->leave_type]))
                            {
                                $statusCount[$roster->leave_type] += 1;
                            }

                        $roster->StatusCount = $statusCount;

                        if(isset($EmployeeLeave->leave_type))
                        {
                            $roster->LeaveFirstName = substr($EmployeeLeave->leave_type, 0, 1);
                            $roster->LeaveFullName = $EmployeeLeave->leave_type;
                        }
                        elseif(isset($roster->Status))
                        {
                            $roster->LeaveFirstName = $roster->Status;
                            $roster->LeaveFullName = substr($roster->Status, 0, 1);
                        }
                        else
                        {
                            $roster->LeaveFirstName = "-";
                            $roster->LeaveFullName = "-";
                        }
                        $PublicHoliday= PublicHoliday::where('holiday_date',date('d-m-Y',strtotime($roster->date)))->first();

                        if(isset($PublicHoliday))
                        {
                            $roster->publicholiday = "yes";
                        }
                        else
                        {

                            $roster->publicholiday = "no";
                        }
                        return $roster;
                    });


        }
        return $DutyRoster;
    }

    /**
     * Safely parse a time string to Carbon instance
     * Validates that the time is in valid format (HH:MM or H:MM) and hours are 0-23
     */
    private static function safeParseTime($timeString)
    {
        if (empty($timeString)) {
            return null;
        }

        // Check if it's a valid time format (HH:MM or H:MM)
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', $timeString, $matches)) {
            return null;
        }

        $hours = (int)$matches[1];
        $minutes = (int)$matches[2];

        // Validate hours (0-23) and minutes (0-59)
        if ($hours < 0 || $hours > 23 || $minutes < 0 || $minutes > 59) {
            return null;
        }

        try {
            return Carbon::parse($timeString);
        } catch (\Exception $e) {
            return null;
        }
    }

    private static $attendanceCache = [];

    /**
     * No code path ever writes a parent_attendaces row with Status='Absent'
     * (every real check-in hardcodes 'Present'), so the register's
     * DutyRoster::join('parent_attendaces') queries above only ever return
     * punched days — a scheduled work day with no punch simply has no row,
     * so the cell renders blank instead of "Absent" (the blade already has
     * an Absent-status branch, it just never receives one). Synthesize an
     * Absent entry for every scheduled work day in range with no matching
     * punch and no approved leave, using the same rule as AbsentCount in
     * TimeAndAttendance/EmployeeController — so this stays consistent with
     * the Absent counts shown on the employee list/detail pages.
     */
    private static function getAbsentRegisterEntries($resortId, $empId, $startDate, $endDate)
    {
        $rows = DB::select("
            SELECT dre.date, dre.Shift_id, ss.ShiftName, ss.StartTime, ss.EndTime
            FROM duty_roster_entries dre
            JOIN shift_settings ss ON ss.id = dre.Shift_id
            WHERE dre.Emp_id = ?
            AND dre.resort_id = ?
            AND dre.Shift_id IS NOT NULL
            AND (dre.Status IS NULL OR dre.Status != 'DayOff')
            AND dre.date BETWEEN GREATEST(?, IFNULL((SELECT joining_date FROM employees WHERE id = ?), ?)) AND LEAST(?, CURDATE())
            AND NOT EXISTS (
                SELECT 1 FROM parent_attendaces pa2
                WHERE pa2.Emp_id = ? AND pa2.resort_id = ? AND pa2.date = dre.date
                AND pa2.Status IN ('Present','HalfDay','On-Time','Late','ShortLeave','HalfDayLeave')
                AND pa2.CheckingTime IS NOT NULL AND TRIM(IFNULL(pa2.CheckingTime,'')) NOT IN ('','00:00','00:00:00')
            )
            AND NOT EXISTS (
                SELECT 1 FROM employees_leaves el2
                WHERE el2.emp_id = ? AND el2.resort_id = ? AND el2.status = 'Approved'
                AND dre.date BETWEEN el2.from_date AND el2.to_date
            )
        ", [$empId, $resortId, $startDate, $empId, $startDate, $endDate, $empId, $resortId, $empId, $resortId]);

        return collect($rows)->map(function ($row) use ($empId) {
            return (object) [
                'date' => $row->date,
                'Status' => 'Absent',
                'Emp_id' => $empId,
                'Shift_id' => $row->Shift_id,
                'ShiftName' => $row->ShiftName,
                'StartTime' => $row->StartTime,
                'EndTime' => $row->EndTime,
                'StartTimeShow' => null,
                'EndTimeShow' => null,
                'CheckingTime' => null,
                'CheckingOutTime' => null,
                'CheckInTime' => null,
                'CheckOutTime' => null,
                'OverTime' => null,
                'DayWiseTotalHours' => null,
                'note' => null,
                'DayOfDate' => null,
                'InternalStatus' => null,
                'InTime_Location' => null,
                'OutTime_Location' => null,
                'InTime_Latitude' => null,
                'InTime_Longitude' => null,
                'InTime_Accuracy' => null,
                'OutTime_Latitude' => null,
                'OutTime_Longitude' => null,
                'OutTime_Accuracy' => null,
                'InTime_GeofenceName' => null,
                'OutTime_GeofenceName' => null,
                'Attd_id' => null,
                'OTStatus' => null,
                'OTstatus' => null,
                'OTApproved_By' => null,
                'ApprovedName' => '',
                'differenceInHours' => null,
                'msg' => null,
                'LeaveData' => [],
                'LeaveFirstName' => null,
                'LeaveColor' => null,
            ];
        });
    }

    /**
     * A day covered by an APPROVED leave with no punch was falling through
     * every path: the main register query inner-joins parent_attendaces (no
     * punch row = not in the result), and getAbsentRegisterEntries() above
     * explicitly excludes leave-covered dates (it only backfills genuine
     * absences) — so a leave date range with no punch simply vanished from
     * the register instead of showing a leave marker.
     */
    private static function getLeaveRegisterEntries($resortId, $empId, $startDate, $endDate)
    {
        $rows = DB::select("
            SELECT el.from_date, el.to_date, el.leave_category_id, el.total_days, lc.leave_type, lc.color
            FROM employees_leaves el
            JOIN leave_categories lc ON lc.id = el.leave_category_id
            WHERE el.Emp_id = ?
            AND el.resort_id = ?
            AND el.status = 'Approved'
            AND el.from_date <= ?
            AND el.to_date >= ?
        ", [$empId, $resortId, $endDate, $startDate]);

        $entries = collect();
        foreach ($rows as $row) {
            $rangeStart = max($row->from_date, $startDate);
            $rangeEnd = min($row->to_date, $endDate);
            $existingPunchDates = DB::table('parent_attendaces')
                ->where('Emp_id', $empId)
                ->where('resort_id', $resortId)
                ->whereBetween('date', [$rangeStart, $rangeEnd])
                ->pluck('date')
                ->map(fn($d) => \Carbon\Carbon::parse($d)->format('Y-m-d'))
                ->all();

            $cursor = \Carbon\Carbon::parse($rangeStart);
            $end = \Carbon\Carbon::parse($rangeEnd);
            while ($cursor->lte($end)) {
                $dateStr = $cursor->format('Y-m-d');
                if (!in_array($dateStr, $existingPunchDates, true)) {
                    $entries->push((object) [
                        'date' => $dateStr,
                        'Status' => 'On Leave',
                        'Emp_id' => $empId,
                        'Shift_id' => null,
                        'ShiftName' => null,
                        'StartTime' => null,
                        'EndTime' => null,
                        'StartTimeShow' => null,
                        'EndTimeShow' => null,
                        'CheckingTime' => null,
                        'CheckingOutTime' => null,
                        'CheckInTime' => null,
                        'CheckOutTime' => null,
                        'OverTime' => null,
                        'DayWiseTotalHours' => null,
                        'note' => null,
                        'DayOfDate' => null,
                        'InternalStatus' => null,
                        'InTime_Location' => null,
                        'OutTime_Location' => null,
                        'InTime_Latitude' => null,
                        'InTime_Longitude' => null,
                        'InTime_Accuracy' => null,
                        'OutTime_Latitude' => null,
                        'OutTime_Longitude' => null,
                        'OutTime_Accuracy' => null,
                        'InTime_GeofenceName' => null,
                        'OutTime_GeofenceName' => null,
                        'Attd_id' => null,
                        'OTStatus' => null,
                        'OTstatus' => null,
                        'OTApproved_By' => null,
                        'ApprovedName' => '',
                        'differenceInHours' => null,
                        'msg' => null,
                        // Kept in the same shape the array-of-leaves loop in
                        // getEmployeeMonthDataPreviewList() reads elsewhere
                        // (from_date/to_date/leave_cat_id/total_days), so a
                        // day with no underlying duty-roster/attendance row
                        // still resolves full leave_info instead of the
                        // scalar Leave*/empty-LeaveData shape below silently
                        // being ignored by that consumer.
                        'LeaveData' => [[
                            'leave_cat_id' => $row->leave_category_id ?? null,
                            'leave_type' => $row->leave_type ?? 'On Leave',
                            'from_date' => $row->from_date,
                            'to_date' => $row->to_date,
                            'total_days' => $row->total_days ?? null,
                            // The query above only ever selects rows where
                            // el.status = 'Approved', so this is the only
                            // value a row reaching this point can have.
                            'status' => 'Approved',
                        ]],
                        'LeaveFirstName' => substr($row->leave_type ?? 'On Leave', 0, 1),
                        'LeaveColor' => $row->color ?? '',
                        'LeaveType' => $row->leave_type ?? 'On Leave',
                    ]);
                }
                $cursor->addDay();
            }
        }

        return $entries;
    }

    public static function GetAttandanceRegister($resort_id,$duty_roster_id,$Employee,$WeekstartDate, $WeekendDate,$startOfMonth,$endOfMonth,$flag)
    {
        // Cache key to avoid duplicate queries for same employee/flag
        $cacheKey = "{$duty_roster_id}_{$Employee}_{$flag}";
        if (isset(self::$attendanceCache[$cacheKey])) {
            return self::$attendanceCache[$cacheKey];
        }

        if($flag =="weekly")
        {

            $WeekstartDate = $WeekstartDate->copy()->format('Y-m-d');
            $WeekendDate= $WeekendDate->format('Y-m-d');

            $DutyRoster = DutyRoster::join('parent_attendaces as t2', 't2.Emp_id', '=', 'duty_rosters.Emp_id')
            ->join('shift_settings as t1', 't1.id', '=', 't2.Shift_id')
            ->leftJoin('child_attendaces as t3', 't3.Parent_attd_id', '=', 't2.id')
            ->whereBetween('t2.date', [$WeekstartDate, $WeekendDate])
            ->where('t1.resort_id', '=', $resort_id)
            ->where('duty_rosters.id', '=', $duty_roster_id)
            ->orderBy('t2.date', 'asc')
            ->groupBy('t2.id')
            ->get([
                't2.OTStatus', 't2.OTApproved_By', 't3.id as Child_Attd_id', 't3.InTime_Location', 't3.OutTime_Location',
                't2.CheckingOutTime', 't2.CheckingTime', 't2.Status', 't2.id as Attd_id', 't2.Emp_id', 't2.date',
                't2.Shift_id', 'duty_rosters.DayOfDate', 't1.ShiftName', 'OverTime', 't1.StartTime', 't1.EndTime',
                't2.DayWiseTotalHours', 't2.note'
            ]);

            // Pre-fetch all approved names to avoid N+1 queries
            $approverIds = $DutyRoster->pluck('OTApproved_By')->filter()->unique()->values()->toArray();
            $approvedNames = collect([]);
            if (!empty($approverIds)) {
                $approvedNames = ResortAdmin::whereIn('id', $approverIds)->get(['id', 'first_name', 'last_name'])->keyBy('id');
            }

            // Pre-fetch all leave data for this employee in date range (single query)
            $empIds = $DutyRoster->pluck('Emp_id')->unique()->values()->toArray();
            $allLeaveData = collect([]);
            if (!empty($empIds)) {
                $allLeaveData = LeaveCategory::join('employees_leaves as t1', 't1.leave_category_id', '=', 'leave_categories.id')
                    ->whereIn('t1.Emp_id', $empIds)
                    ->where('leave_categories.resort_id', $resort_id)
                    ->where(function ($query) use ($WeekstartDate, $WeekendDate) {
                        $query->whereBetween('t1.from_date', [$WeekstartDate, $WeekendDate])
                            ->orWhereBetween('t1.to_date', [$WeekstartDate, $WeekendDate])
                            ->orWhere(function ($query) use ($WeekstartDate, $WeekendDate) {
                                $query->where('t1.from_date', '<', $WeekstartDate)
                                    ->where('t1.to_date', '>', $WeekendDate);
                            });
                    })
                    ->where('t1.status', 'Approved')
                    ->get(['t1.total_days','leave_categories.leave_type','leave_categories.id as leave_cat_id','t1.from_date','t1.to_date','t1.Emp_id','t1.status'])
                    ->groupBy('Emp_id');
            }

            $DutyRoster = $DutyRoster->map(function ($roster) use($WeekstartDate, $WeekendDate,$resort_id, $approvedNames, $allLeaveData) {
                // Format times
                $checkInTimeParsed = self::safeParseTime($roster->CheckingTime);
                $roster->CheckInTime = $checkInTimeParsed ? $checkInTimeParsed->format('h:i A') : null;

                $checkOutTimeParsed = self::safeParseTime($roster->CheckingOutTime);
                $roster->CheckOutTime = $checkOutTimeParsed ? $checkOutTimeParsed->format('h:i A') : null;

                // Use pre-fetched approved name
                $approved_name = $approvedNames->get($roster->OTApproved_By);
                $roster->ApprovedName = isset($approved_name) ? ucfirst($approved_name->first_name . ' ' . $approved_name->last_name): "";

                // Check internal status
                $startTimeParsed = self::safeParseTime($roster->StartTime);
                $checkInTimeParsed = self::safeParseTime($roster->CheckingTime);
                if ($checkInTimeParsed && $startTimeParsed) {
                    $difference = (int) $startTimeParsed->diffInMinutes($checkInTimeParsed, false);
                    $roster->InternalStatus = $difference <= 10 && $difference >= 0
                        ? 'OnTime'
                        : ($difference > 10 ? 'Late' : 'Early');
                }

                $roster->Status = in_array($roster->Status, ['ShortLeave', 'HalfDayLeave', 'FullDayLeave'])
                    ? 'FullDayLeave'
                    : $roster->Status;

                $roster->DayOfDate = $roster->DayOfDate == date('D', strtotime($roster->date))
                    ? $roster->DayOfDate
                    : null;

                    $startTimeParsed = self::safeParseTime($roster->StartTime);
                    $roster->StartTimeShow = $startTimeParsed ? $startTimeParsed->format('h:i A') : null;

                    $endTimeParsed = self::safeParseTime($roster->EndTime);
                    $roster->EndTimeShow = $endTimeParsed ? $endTimeParsed->format('h:i A') : null;

                    $endTime = $endTimeParsed;

                    $overTime = $roster->OverTime ?? "00:00";

                    if ($endTime) {
                        if (strpos($overTime, ':') !== false) {
                            list($hours, $minutes) = explode(':', $overTime);
                        } else {
                            $hours = intval($overTime);
                            $minutes = 0;
                        }
                        $updatedEndTime = $endTime->copy()->addHours((int) $hours)->addMinutes((int) $minutes); // Carbon 3 rejects numeric strings
                    } else {
                        $updatedEndTime = null;
                    }

                    // Convert to formatted time for display
                    $formattedUpdatedEndTime = $updatedEndTime ? $updatedEndTime->format('h:i A') : null;

                    $currentTime24 = Carbon::now();
                    $currentTime24 = Carbon::now()->setTime(15, 25, 0); // Sets the time to 1:00 PM

                    $roster->msg = "PleaseCheckout";
                    if ($updatedEndTime && $updatedEndTime->lessThan($currentTime24)) {


                        // Calculate the difference
                        $differenceInMinutes = (int) $updatedEndTime->diffInMinutes($currentTime24, true);
                        $roster->differenceInHours = $updatedEndTime->diff($currentTime24)->format('%h hours and %i minutes');

                    }
                    else
                    {
                        $roster->msg = "Continue";
                    }

                    // Use pre-fetched leave data
                    $Leavevcategory = $allLeaveData->get($roster->Emp_id, collect([]));
                    $transformedLeaveData = $Leavevcategory->map(function ($item) {
                                        return $item->only(['total_days', 'leave_type', 'leave_cat_id', 'from_date', 'to_date', 'Emp_id', 'status']);
                                    })->values()->toArray();
                                 $roster->LeaveData = $transformedLeaveData;

                    // D8.3 — "show it, not just store it": a FullDayLeave day
                    // now backed by a real attendance row (the leave-approval
                    // write-through) never got the LeaveType/LeaveFirstName
                    // badge fields — those were only ever set on the
                    // synthetic no-roster-row entries below
                    // (getLeaveRegisterEntries()). Reuses the same
                    // already-fetched $Leavevcategory, no extra query.
                    if ($roster->Status === 'FullDayLeave' && $Leavevcategory->isNotEmpty()) {
                        $rosterDate = Carbon::parse($roster->date)->format('Y-m-d');
                        $matchingLeave = $Leavevcategory->first(function ($item) use ($rosterDate) {
                            return $rosterDate >= Carbon::parse($item->from_date)->format('Y-m-d')
                                && $rosterDate <= Carbon::parse($item->to_date)->format('Y-m-d');
                        });
                        if ($matchingLeave) {
                            $roster->LeaveType = $matchingLeave->leave_type;
                            $roster->LeaveFirstName = substr($matchingLeave->leave_type, 0, 1);
                        }
                    }
                return $roster;
            });

            $absentEntries = self::getAbsentRegisterEntries($resort_id, $Employee, $WeekstartDate, $WeekendDate);
            $leaveEntries = self::getLeaveRegisterEntries($resort_id, $Employee, $WeekstartDate, $WeekendDate);
            $DutyRoster = $DutyRoster->concat($absentEntries)->concat($leaveEntries)->sortBy('date')->values();
        }

        if($flag =="Monthwise")
        {
            // $startOfMonth = Carbon::now()->startOfMonth()->format('Y-m-d'); // First day of the month
            // $endOfMonth = Carbon::now()->endOfMonth()->format('Y-m-d'); // Last day of the month


                $startStr = $startOfMonth->format('Y-m-d');
                $endStr = $endOfMonth->format('Y-m-d');

                $DutyRoster = DutyRoster::join('parent_attendaces as t2', 't2.Emp_id', '=', 'duty_rosters.Emp_id')
                    ->join('shift_settings as t1', 't1.id', '=', 't2.Shift_id')
                    ->leftJoin('child_attendaces as t3', 't3.Parent_attd_id', '=', 't2.id')
                    ->whereBetween('t2.date', [$startStr, $endStr])
                    ->where('t1.resort_id', '=', $resort_id)
                    ->where('duty_rosters.id', '=', $duty_roster_id)
                    ->orderBy('t2.date', 'asc')
                    ->groupBy('t2.id')
                    ->get([
                        't2.OTStatus', 't2.OTApproved_By', 't3.id as Child_Attd_id', 't3.InTime_Location', 't3.OutTime_Location',
                        // Location string alone (URL/JSON depending on app version) isn't
                        // something a map pin icon can plot reliably — the clean numeric
                        // lat/lng columns added for geofencing are what the icon needs.
                        't3.InTime_Latitude', 't3.InTime_Longitude', 't3.InTime_Accuracy',
                        't3.OutTime_Latitude', 't3.OutTime_Longitude', 't3.OutTime_Accuracy',
                        't3.InTime_GeofenceName', 't3.OutTime_GeofenceName',
                        't2.CheckingOutTime', 't2.CheckingTime', 't2.Status', 't2.id as Attd_id', 't2.Emp_id', 't2.date',
                        't2.Shift_id', 'duty_rosters.DayOfDate', 't1.ShiftName', 'OverTime', 't1.StartTime', 't1.EndTime',
                        't2.DayWiseTotalHours', 't2.note'
                    ]);

                // Pre-fetch all approved names to avoid N+1 queries
                $approverIds = $DutyRoster->pluck('OTApproved_By')->filter()->unique()->values()->toArray();
                $approvedNames = collect([]);
                if (!empty($approverIds)) {
                    $approvedNames = ResortAdmin::whereIn('id', $approverIds)->get(['id', 'first_name', 'last_name'])->keyBy('id');
                }

                // Pre-fetch all leave data for employees in date range (single query)
                $empIds = $DutyRoster->pluck('Emp_id')->unique()->values()->toArray();
                $allLeaveData = collect([]);
                if (!empty($empIds)) {
                    $allLeaveData = LeaveCategory::join('employees_leaves as t1', 't1.leave_category_id', '=', 'leave_categories.id')
                        ->whereIn('t1.Emp_id', $empIds)
                        ->where('leave_categories.resort_id', $resort_id)
                        ->where(function ($query) use ($startStr, $endStr) {
                            $query->whereBetween('t1.from_date', [$startStr, $endStr])
                                ->orWhereBetween('t1.to_date', [$startStr, $endStr])
                                ->orWhere(function ($query) use ($startStr, $endStr) {
                                    $query->where('t1.from_date', '<', $startStr)
                                        ->where('t1.to_date', '>', $endStr);
                                });
                        })
                        ->where('t1.status', 'Approved')
                        ->get(['t1.total_days','leave_categories.leave_type','leave_categories.id as leave_cat_id','t1.from_date','t1.to_date','t1.Emp_id','t1.status'])
                        ->groupBy('Emp_id');
                }

                $DutyRoster = $DutyRoster->map(function ($roster) use($resort_id,$startOfMonth,$endOfMonth, $approvedNames, $allLeaveData) {
                        // Format times
                        $checkInTimeParsed = self::safeParseTime($roster->CheckingTime);
                        $roster->CheckInTime = $checkInTimeParsed ? $checkInTimeParsed->format('h:i A') : null;

                        $checkOutTimeParsed = self::safeParseTime($roster->CheckingOutTime);
                        $roster->CheckOutTime = $checkOutTimeParsed ? $checkOutTimeParsed->format('h:i A') : null;

                        // Shift indicator for the calendar view — this
                        // branch never set it at all, so the mobile
                        // month-view calendar had no way to show which
                        // shift (morning/afternoon/evening) an employee
                        // was on for a given day.
                        $roster->ShiftNameColor = self::shiftNameColor($roster->ShiftName);

                        // Use pre-fetched approved name
                        $approved_name = $approvedNames->get($roster->OTApproved_By);
                        $roster->ApprovedName = isset($approved_name) ? ucfirst($approved_name->first_name . ' ' . $approved_name->last_name): "";

                        // Check internal status
                        $startTimeParsed = self::safeParseTime($roster->StartTime);
                        $checkInTimeParsed = self::safeParseTime($roster->CheckingTime);
                        if ($checkInTimeParsed && $startTimeParsed) {
                            $difference = (int) $startTimeParsed->diffInMinutes($checkInTimeParsed, false);
                            $roster->InternalStatus = $difference <= 10 && $difference >= 0
                                ? 'OnTime'
                                : ($difference > 10 ? 'Late' : 'Early');
                        }

                        $roster->Status = in_array($roster->Status, ['ShortLeave', 'HalfDayLeave', 'FullDayLeave','Abse'])
                            ? 'FullDayLeave'
                            : $roster->Status;

                        $roster->DayOfDate = $roster->DayOfDate == date('D', strtotime($roster->date))
                            ? $roster->DayOfDate
                            : null;

                            $startTimeParsed = self::safeParseTime($roster->StartTime);
                            $roster->StartTimeShow = $startTimeParsed ? $startTimeParsed->format('h:i A') : null;

                            $endTimeParsed = self::safeParseTime($roster->EndTime);
                            $roster->EndTimeShow = $endTimeParsed ? $endTimeParsed->format('h:i A') : null;

                            $endTime = $endTimeParsed;

                            $overTime = $roster->OverTime ?? "00:00";

                            if ($endTime) {
                                if (strpos($overTime, ':') !== false) {
                                    $parts = explode(':', $overTime);
                                    $hours = $parts[0] ?? 0;
                                    $minutes = $parts[1] ?? 0;
                                } else {
                                    $hours = intval($overTime);
                                    $minutes = 0;
                                }
                                $updatedEndTime = $endTime->copy()
                                    ->addHours((int)$hours)
                                    ->addMinutes((int)$minutes);
                            } else {
                                $updatedEndTime = null;
                            }

                            // Convert to formatted time for display
                            $formattedUpdatedEndTime = $updatedEndTime ? $updatedEndTime->format('h:i A') : null;

                            $currentTime24 = Carbon::now();
                            $currentTime24 = Carbon::now()->setTime(15, 25, 0); // Sets the time to 1:00 PM

                            $roster->msg = "PleaseCheckout";
                            if ($updatedEndTime && $updatedEndTime->lessThan($currentTime24)) {


                                // Calculate the difference
                                $differenceInMinutes = (int) $updatedEndTime->diffInMinutes($currentTime24, true);
                                $roster->differenceInHours = $updatedEndTime->diff($currentTime24)->format('%h hours and %i minutes');

                            }
                            else
                            {
                                $roster->msg = "Continue";
                            }

                            // Use pre-fetched leave data
                            $Leavevcategory = $allLeaveData->get($roster->Emp_id, collect([]));
                            $transformedLeaveData = $Leavevcategory->map(function ($item) {
                                        return $item->only(['total_days', 'leave_type', 'leave_cat_id', 'from_date', 'to_date', 'Emp_id', 'status']);
                                    })->values()->toArray();
                                 $roster->LeaveData = $transformedLeaveData;

                            // D8.3 — same badge-attachment fix as the
                            // "weekly" branch above; see its comment.
                            if ($roster->Status === 'FullDayLeave' && $Leavevcategory->isNotEmpty()) {
                                $rosterDate = Carbon::parse($roster->date)->format('Y-m-d');
                                $matchingLeave = $Leavevcategory->first(function ($item) use ($rosterDate) {
                                    return $rosterDate >= Carbon::parse($item->from_date)->format('Y-m-d')
                                        && $rosterDate <= Carbon::parse($item->to_date)->format('Y-m-d');
                                });
                                if ($matchingLeave) {
                                    $roster->LeaveType = $matchingLeave->leave_type;
                                    $roster->LeaveFirstName = substr($matchingLeave->leave_type, 0, 1);
                                }
                            }
                        return $roster;
                    });

            $absentEntries = self::getAbsentRegisterEntries($resort_id, $Employee, $startOfMonth->format('Y-m-d'), $endOfMonth->format('Y-m-d'));
            $leaveEntries = self::getLeaveRegisterEntries($resort_id, $Employee, $startOfMonth->format('Y-m-d'), $endOfMonth->format('Y-m-d'));
            $DutyRoster = $DutyRoster->concat($absentEntries)->concat($leaveEntries)->sortBy('date')->values();
        }
        self::$attendanceCache[$cacheKey] = $DutyRoster;
        return $DutyRoster;
    }
    public static function getWeekCountInMonth($startDate = null, $endDate = null)
    {
        if ($startDate && $endDate) {
            $start = Carbon::parse($startDate);
            $end = Carbon::parse($endDate);
        } else {
            $start = Carbon::now()->startOfMonth();
            $end = Carbon::now()->endOfMonth();
        }

        // Count Fridays (common day-off) in the period
        $count = 0;
        $current = $start->copy();
        while ($current->lte($end)) {
            if ($current->isFriday()) {
                $count++;
            }
            $current->addDay();
        }

        return $count;
    }


    public static function getSubordinates($employeeId, $subordinates = [], $visited = [], $resortId = null)
    {
        // No resort_id filter on `reporting_to` — safe today only because
        // reporting_to values happen to be set within a resort's own org
        // chart. Resolve the root employee's own resort_id once and pin
        // every level of the recursion to it, so a stray cross-resort
        // reporting_to value can't leak that employee's subordinate chain.
        if ($resortId === null) {
            $resortId = Employee::where('id', $employeeId)->value('resort_id');
        }

        // The resort's whole reporting map in one query (was one query per person in the tree), walked in memory.
        $childrenOf = Employee::where('resort_id', $resortId)
            ->whereNotNull('reporting_to')
            ->orderBy('id')
            ->get(['id', 'reporting_to'])
            ->groupBy('reporting_to')
            ->map(fn ($rows) => $rows->pluck('id')->all());

        return self::collectSubordinates($employeeId, $subordinates, $visited, $childrenOf);
    }

    /** Depth-first walk of getSubordinates(); $visited holds the current path, so circular reporting can't loop. */
    private static function collectSubordinates($employeeId, array $subordinates, array $visited, $childrenOf): array
    {
        if (in_array($employeeId, $visited)) {
            return $subordinates;
        }
        $visited[] = $employeeId;

        foreach ($childrenOf->get($employeeId, []) as $subordinateId) {
            if (!in_array($subordinateId, $subordinates)) {
                $subordinates[] = $subordinateId;
            }
            $subordinates = self::collectSubordinates($subordinateId, $subordinates, $visited, $childrenOf);
        }

        return $subordinates;
    }

    /**
     * Performance module — returns the list of employee IDs the logged-in
     * resort user is allowed to see, or NULL for unrestricted (all).
     *
     * Tiers:
     *   - Super admin / master admin / GM (rank 8) / HR (rank 3) → unrestricted (null)
     *   - Any user whose department is HR (incl. HR HOD rank 2, HR EXCOM rank 1) → unrestricted
     *   - EXCOM (rank 1) / HOD (rank 2) in non-HR dept → entire department (all employees in their Dept_id)
     *   - Manager (4) / Supervisor (5) / Line Workers (6) / others → subordinates + self
     */
    /**
     * Apply role-based visibility filtering to an Incidents query, mirroring
     * the visibility rules used by IncidentController@list. Centralised here
     * so every dashboard / listing / drill-down endpoint scopes the same
     * way and other departments can't see each other's incidents:
     *
     *  - Super admin / master admin   → unrestricted (resort_id only).
     *  - HR (rank "HR")               → unrestricted within the resort.
     *  - GM (rank "GM")               → only approved incidents (approval=1).
     *  - Everyone else                → only incidents assigned to one of
     *                                   their committees OR reported by
     *                                   someone in their own department.
     *  - No employee record           → no rows (treats as zero visibility
     *                                   rather than leaking).
     *
     * The query is mutated in place AND returned so it can be chained.
     */
    /**
     * Apply strict participant-only visibility to an incident-meeting
     * query. A meeting is visible to:
     *   - HR / GM / HR-dept HOD-EXCOM / master (privileged set)
     *   - Listed participants of the meeting (ONLY)
     * The original incident reporter does NOT get implicit access — if
     * they need to see this specific meeting they must be added as a
     * participant. This matches the project decision (2026-05-12) that
     * meetings are private to invitees.
     */
    public static function scopeMeetingsForViewer($query, string $alias = 'incidents_investigation_meetings')
    {
        $user = \Auth::guard('resort-admin')->user();
        if (!$user) return $query->whereRaw('0=1');

        // incidents_investigation_meetings has no resort_id column of its
        // own — it's tenant-scoped only via its parent incident. Was
        // missing entirely: hasFullDataAccess() (true for a resort's own
        // HR/GM, not just super/master admin) returned $query unmodified,
        // so any resort's HR/GM could view/reschedule/delete another
        // resort's investigation meeting by id.
        $resortId = $user->resort_id;
        $query->whereExists(function ($sub) use ($resortId, $alias) {
            $sub->selectRaw('1')
                ->from('incidents')
                ->whereColumn('incidents.id', $alias . '.incident_id')
                ->where('incidents.resort_id', $resortId);
        });

        if (self::hasFullDataAccess()) return $query;

        $emp = $user->GetEmployee ?? null;
        if (!$emp) return $query->whereRaw('0=1');
        $empId = (int) $emp->id;

        return $query->whereExists(function ($sub) use ($empId, $alias) {
            $sub->select(\DB::raw(1))
                ->from('incidents_investigation_meetings_participants as p')
                ->whereColumn('p.meeting_id', $alias . '.id')
                ->where('p.participant_id', $empId);
        });
    }

    public static function scopeIncidentsForViewer($query)
    {
        $user = \Auth::guard('resort-admin')->user();
        if (!$user) {
            return $query->whereRaw('0=1');
        }
        $resortId = $user->resort_id;
        $query->where('resort_id', $resortId);

        // Super / master admin bypass scoping
        if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) {
            return $query;
        }

        $emp = $user->GetEmployee ?? $user->getEmployee ?? null;
        if (!$emp) {
            return $query->whereRaw('0=1');
        }

        $rankMap = config('settings.Position_Rank');
        $rank = (int) ($emp->rank ?? 0);
        $availableRank = $rankMap[$emp->rank ?? null] ?? '';

        // Per the access-control spec: GM, HR, and HR-department HOD/EXCOM
        // get full resort-wide visibility. (Earlier the GM branch limited
        // to approval=1 — that contradicted the spec which says
        // "Full access across system" for GM.)
        if ($rank === 8 || $availableRank === 'GM') {
            return $query;
        }
        if ($availableRank === 'HR' || self::isHR($emp)) {
            return $query;
        }

        // Per the standing dept-scope spec: other-dept HOD/EXCOM see ONLY
        // their own department's incidents on the listing. Committee
        // membership does NOT widen the listing — that bypass was letting
        // a Security HOD assigned to a resort-wide committee see FNB /
        // Accounts incidents on the index and meetings list. Per-record
        // access (canViewIncidentInvestigation) still honours committee
        // membership so a committee member can open a case file outside
        // their own dept; only the LIST scope is tightened here.
        $departmentId = $emp->Dept_id ?? null;
        if (!$departmentId) {
            return $query->whereRaw('0=1');
        }

        return $query->whereHas('reporter', function ($subQ) use ($departmentId) {
            $subQ->where('Dept_id', $departmentId);
        });
    }

    /**
     * Incident settings access gate (security audit IN-03, same shape as
     * Disciplinary's isDisciplinaryHR()/D-04): HR has full access to all
     * Incident configuration (categories, sub-categories, committees,
     * follow-up actions, actions taken, outcome types, resolution
     * timelines, meeting reminders, severity levels, statuses). GM is
     * deliberately excluded — per the decided access rules, GM's role on
     * Incidents is view-all + approve/reject only (already correct via
     * approve()/approveOrReject()), never settings. Was completely
     * ungated: any resort-portal user of any rank could create/edit these.
     */
    public static function isIncidentHR($employee = null): bool
    {
        if ($employee === null) {
            $user = \Auth::guard('resort-admin')->user();
            if (!$user) return false;
            if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) {
                return true;
            }
            $employee = $user->GetEmployee ?? null;
        }
        if (!$employee) return false;

        return self::isHR($employee);
    }

    /**
     * Stricter per-record gate for the Incident Investigation page. The
     * listing scope (scopeIncidentsForViewer) lets a reporter's-dept user
     * see incidents on the index, but the investigation page contains the
     * full case file (statements, findings, follow-ups) and should be
     * restricted to: HR / HR-equivalent / GM / committee members assigned
     * to THIS specific incident.
     */
    public static function canViewIncidentInvestigation($incident): bool
    {
        $user = \Auth::guard('resort-admin')->user();
        if (!$user || !$incident) return false;
        if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) return true;

        $emp = $user->GetEmployee ?? $user->getEmployee ?? null;
        if (!$emp) return false;

        $rank = (int) ($emp->rank ?? 0);
        $rankMap = config('settings.Position_Rank');
        $availableRank = $rankMap[$emp->rank ?? null] ?? '';

        // HR (rank 3), GM (rank 8), and HR-dept HOD/EXCOM see everything.
        if ($availableRank === 'HR' || self::isHR($emp)) return true;
        if ($rank === 8 || $availableRank === 'GM') return true;

        // HOD/EXCOM of the same department that REPORTED this incident.
        // If the incident already shows up on their listing (per
        // scopeIncidentsForViewer's reporter-dept rule), they should also
        // be able to open the case file — otherwise the "View" button
        // throws 403 on rows the user can plainly see, which is confusing.
        if (in_array($rank, [1, 2], true) && !empty($emp->Dept_id)) {
            $reporterDeptId = optional($incident->reporter)->Dept_id
                ?? \App\Models\Employee::where('id', $incident->reporter_id)->value('Dept_id');
            if ($reporterDeptId && (int) $reporterDeptId === (int) $emp->Dept_id) {
                return true;
            }
        }

        // Committee members assigned to THIS incident.
        $assignedCommitteeIds = self::incidentAssignedCommitteeIds($incident);
        if (empty($assignedCommitteeIds)) return false;

        return \App\Models\IncidentCommitteeMember::where('member_id', $emp->id)
            ->whereIn('commitee_id', $assignedCommitteeIds)
            ->exists();
    }

    /**
     * Decode incidents.assigned_to (JSON array of incident_committee ids,
     * written by IncidentController::assign()) into a normalized int[].
     * Shared by canViewIncidentInvestigation() above and
     * IncidentController::storeInvestigation()'s write-gate (IN-02) so both
     * "can view" and "can write findings" agree on what "assigned to this
     * incident" means.
     */
    public static function incidentAssignedCommitteeIds($incident): array
    {
        $ids = [];
        $raw = $incident->assigned_to ?? null;
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) $ids = $decoded;
        } elseif (is_array($raw)) {
            $ids = $raw;
        }
        return array_map('intval', $ids);
    }

    /**
     * Persist a super-admin notifications row (table: notifications) into
     * resort_notifications, one row per employee in each targeted resort.
     *
     *  - Honours the parent's start_date/end_date window: skips the fan-out
     *    if today is before start_date or after end_date.
     *  - Honours the parent's `sticky` flag → is_sticky column on the new
     *    rows so Common::ResortNotification can pin them to the top.
     *  - Idempotent: an existing (request_id, user_id, module='Admin Notice')
     *    row is left in place so editing the parent notification can re-broadcast
     *    safely without duplicating bell entries.
     */
    public static function fanOutAdminNotice($resortIds, int $notificationId): void
    {
        $resortIds = is_array($resortIds) ? $resortIds : [$resortIds];
        $resortIds = array_values(array_filter(array_map('intval', $resortIds)));
        if (empty($resortIds) || $notificationId <= 0) return;

        $parent = \App\Models\Notification::find($notificationId);
        if (!$parent) return;

        // Window check: skip if outside [start_date, end_date].
        try {
            $today = Carbon::today();
            $start = $parent->start_date ? Carbon::parse($parent->start_date)->startOfDay() : null;
            $end   = $parent->end_date   ? Carbon::parse($parent->end_date)->endOfDay()     : null;
            if ($start && $today->lt($start)) return;
            if ($end && $today->gt($end))     return;
        } catch (\Exception $e) {
            \Log::warning('fanOutAdminNotice date parse: ' . $e->getMessage());
        }

        $isSticky = in_array(strtolower((string) $parent->sticky), ['yes', '1', 'true'], true) ? 1 : 0;
        $title    = $parent->name;
        $message  = $parent->content;

        foreach ($resortIds as $rid) {
            $employeeIds = \App\Models\Employee::where('resort_id', $rid)
                ->where('status', 'Active')
                ->pluck('id');

            foreach ($employeeIds as $empId) {
                $exists = ResortNotification::where('request_id', $notificationId)
                    ->where('user_id', $empId)
                    ->where('module', 'Admin Notice')
                    ->exists();
                if ($exists) continue;

                try {
                    ResortNotification::create([
                        'resort_id'  => $rid,
                        'user_id'    => $empId,
                        'module'     => 'Admin Notice',
                        'type'       => $title,
                        'message'    => $message,
                        'status'     => 'unread',
                        'request_id' => $notificationId,
                        'is_sticky'  => $isSticky,
                    ]);
                } catch (\Exception $e) {
                    \Log::warning("fanOutAdminNotice emp {$empId}: " . $e->getMessage());
                }
            }
        }
    }

    /**
     * PF-07: $module lets a caller opt into tightened Performance-module rules
     * without touching Learning/People/report callers that pass no $module
     * (their behavior is byte-for-byte unchanged below). $area='pdp' is the
     * one Performance sub-case that still needs L&D-leadership full access
     * (training plans); everything else Performance-related does not.
     */
    public static function getPerformanceScopedEmpIds($module = null, $area = null)
    {
        $user = \Auth::guard('resort-admin')->user();
        if (!$user) return [];

        // Super admin / master admin bypass scoping entirely
        if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) {
            return null;
        }

        $isPerformance = $module === 'performance';

        $emp = $user->GetEmployee ?? null;
        if (!$emp) {
            // PF-07: a portal account with no employee record used to get
            // resort-wide visibility via this unconditional `return null`.
            // Performance callers (pass $module='performance') get no access
            // instead; Learning/People/report callers (no $module) keep the
            // old behavior.
            return $isPerformance ? [] : null;
        }

        $rank = (int) $emp->rank;
        $positionTitle = optional($emp->position)->position_title;

        // GM (rank 8) sees everything
        if ($rank === 8) {
            return null;
        }

        if ($isPerformance) {
            // PF-07: L&D dept/leadership got unconditional resort-wide
            // visibility below for every caller (shared with Learning). For
            // Performance specifically: only the L&D Manager-equivalent
            // titles may read PDP (training plans) — everyone else in L&D,
            // including that same leadership outside the PDP area (review
            // scores, GM review, KPI, meetings, check-ins), is scoped to
            // their own record only.
            $isLdLeadership = in_array($positionTitle, self::ldLeadershipTitles(), true);
            $isLdStaff = $isLdLeadership || self::isLDDepartment($emp->Dept_id ?? null);
            if ($isLdStaff && !($area === 'pdp' && $isLdLeadership)) {
                return [(int) $emp->id];
            }
        }

        // Position titles that always get full resort-wide visibility for Learning /
        // Performance modules — L&D leadership, HR leadership, and General Manager
        // (covered by rank 8 too, kept here in case a record has the title without
        // the rank set correctly). For Performance, the L&D-leadership branch above
        // already intercepted the PDP carve-out, so reaching here with $isPerformance
        // true means this is an HR/GM title (L&D titles were handled above).
        $fullAccessTitles = self::fullAccessPositionTitles();
        if (in_array($positionTitle, $fullAccessTitles, true)) {
            return null;
        }

        // Anyone working in the L&D department gets full visibility for Learning
        // modules — title is often misconfigured (e.g. "Club Floor Manager"
        // assigned to the Learning and Development dept), so the dept itself is the
        // reliable signal for L&D-team membership. Performance already handled L&D
        // above, so this only applies to non-Performance ($isPerformance false) callers.
        if (!$isPerformance && self::isLDDepartment($emp->Dept_id ?? null)) {
            return null;
        }

        // HR rank (3) and HR-department HOD / EXCOM (rank 1 or 2 inside HR dept)
        // are treated as HR for the L&D / Performance modules and get full
        // resort-wide visibility — same as GM and L&D Manager.
        if (self::isHR($emp)) {
            return null;
        }

        // EXCOM (1) / HOD (2) → whole department
        if (in_array($rank, [1, 2]) && $emp->Dept_id) {
            $ids = \App\Models\Employee::where('resort_id', $emp->resort_id)
                ->where('Dept_id', $emp->Dept_id)
                ->pluck('id')
                ->toArray();
            $ids[] = $emp->id;
            return array_values(array_unique($ids));
        }

        // Everyone else is scoped to their subordinates + self
        $ids = self::getSubordinates($emp->id);
        if (!is_array($ids)) $ids = [];
        $ids[] = $emp->id;
        return array_values(array_unique($ids));
    }

    /**
     * L&D leadership titles — the subset of fullAccessPositionTitles() that is
     * L&D-specific (as opposed to HR/GM leadership). Used only by the
     * Performance-module tightening in getPerformanceScopedEmpIds() above.
     */
    public static function ldLeadershipTitles(): array
    {
        return ['Training Director', 'L&D Manager', 'Learning & Development Head'];
    }

    /**
     * Strict "HR" check — the single rule every HR gate uses:
     *  - HR generalist (rank 3),
     *  - HR-department HOD/EXCOM (rank 1/2 inside the HR department), or
     *  - the holder of the resort's designated HR position (resorts.Position_access,
     *    e.g. "Human Resources Manager") — the same people the dashboard
     *    routing (RedirectIfNotCorrectDashboard) sends to HR dashboards,
     *  - or super/master admin.
     * employees.rank is the LEVEL (an HR Director is rank 1); main_rank is not
     * used — it is set on non-HR staff in real data (chefs, managers).
     * Unlike hasFullDataAccess(), this deliberately EXCLUDES the GM (rank 8) —
     * for settings/config surfaces where GM can read everything but has no
     * settings access (PF-07 decided rules).
     */
    public static function isHR($employee = null)
    {
        if ($employee === null) {
            $user = \Auth::guard('resort-admin')->user();
            if (!$user) return false;
            if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) {
                return true;
            }
            $employee = $user->GetEmployee ?? null;
        }
        if (!$employee) return false;

        $rank = (int) $employee->rank;
        return $rank === 3
            || (in_array($rank, [1, 2], true) && self::isHRDepartment($employee->Dept_id ?? null))
            || self::holdsDesignatedHrPosition($employee);
    }

    /**
     * Client CR 4: who may Verify & Confirm a new hire's login details — an HR manager: HR staff per isHR() or a
     * manager (rank 4) of the HR department. An employee is required; the resort's master / super login is not an HR manager.
     */
    public static function isHrManager($employee = null): bool
    {
        $employee ??= \Auth::guard('resort-admin')->user()?->GetEmployee;
        if (!$employee || !in_array($employee->status, Employee::LOGIN_ALLOWED_STATUSES, true)) {
            return false;
        }
        return self::isHR($employee) || ((int) $employee->rank === 4 && self::isHRDepartment($employee->Dept_id ?? null));
    }

    /**
     * Moving or placing someone in the HR department grants them HR rights, so only the master admin or the HR head
     * (HOD/EXCOM of an HR department) may do it — the same people who may make a department the HR department
     * (W2-3, ResortDepartment). True for any other department, and for system changes with no portal user.
     */
    public static function canAssignToHrDepartment($deptId): bool
    {
        return !self::isHRDepartment($deptId) || self::mayGrantHrRights();
    }

    /**
     * Verify-2 M3/M5: placing someone in $position grants HR rights when the position sits in an HR department,
     * has rank 3 (HR) or is the resort's designated HR position — then only the HR head / master admin may do it.
     * $position is a ResortPosition (or its id); a missing position is left to the caller's own validation.
     */
    public static function canAssignToPosition($position): bool
    {
        if (is_numeric($position)) {
            $position = ResortPosition::find($position);
        }
        return !$position || !self::positionGrantsHrRights($position) || self::mayGrantHrRights();
    }

    public static function positionGrantsHrRights($position): bool
    {
        return self::isHRDepartment($position->dept_id ?? null, $position->resort_id ?? null)
            || (int) ($position->Rank ?? 0) === 3
            || self::isDesignatedHrPositionTitle($position->resort_id ?? null, $position->position_title ?? null);
    }

    /** $title is the resort's designated HR access position title (Admin → Resort → HR access position). */
    public static function isDesignatedHrPositionTitle($resortId, $title): bool
    {
        if (!$resortId || trim((string) $title) === '') return false;
        $hrTitle = DB::table('resorts as r')->join('positions as p', 'p.id', '=', 'r.Position_access')
            ->where('r.id', $resortId)->value('p.position_title');
        return $hrTitle && strcasecmp(trim($hrTitle), trim((string) $title)) === 0;
    }

    /** Master admin, HR head (HOD/EXCOM of an HR department), or no portal user (CLI, queue, super-admin console). */
    public static function mayGrantHrRights(): bool
    {
        $user = \Auth::guard('resort-admin')->user();
        if (!$user || ($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) return true;
        $emp = $user->GetEmployee ?? null;
        return $emp && in_array((int) $emp->rank, [1, 2], true) && self::isHRDepartment($emp->Dept_id ?? null);
    }

    /** Employee's position is the resort's designated HR position (Admin → Resort → HR access position). */
    private static function holdsDesignatedHrPosition($employee): bool
    {
        static $cache = [];
        $resortId = $employee->resort_id ?? null;
        $positionId = $employee->Position_id ?? null;
        if (!$resortId || !$positionId) return false;
        $key = $resortId . '|' . $positionId;
        if (!isset($cache[$key])) {
            $hrTitle = DB::table('resorts as r')->join('positions as p', 'p.id', '=', 'r.Position_access')
                ->where('r.id', $resortId)->value('p.position_title');
            $title = DB::table('resort_positions')->where('id', $positionId)->value('position_title');
            $cache[$key] = $hrTitle && $title && strcasecmp(trim($hrTitle), trim($title)) === 0;
        }
        return $cache[$key];
    }

    /**
     * SV-04 (decided): survey results/participant-list are HR + GM only —
     * narrower than hasFullDataAccess() (which also admits HR-dept HOD/EXCOM
     * and L&D leadership). Was SurveyController::isPrivilegedSurveyViewer()
     * (private); promoted here now that R-01's SurveyReportController needs
     * the identical rule, so the two can't drift apart (invariant #7).
     */
    public static function canAccessSurveyResults($employee = null): bool
    {
        if ($employee === null) {
            $user = \Auth::guard('resort-admin')->user();
            if (!$user) return false;
            if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) {
                return true;
            }
            $employee = $user->GetEmployee ?? null;
        }
        if (!$employee) return false;

        return (int) ($employee->rank ?? 0) === 8 || self::isHR($employee); // GM or HR
    }

    /**
     * SOS dashboard/history/report view access: the Security Manager
     * (by position title, same recognition mechanism as the mobile app's
     * EnsureSOSSecurityManagerAccess) OR HR/GM via hasFullDataAccess(). Was
     * SOS\DashboardController::hasSosHistoryAccess() (private); promoted
     * here now that R-01's SosReportController needs the identical rule.
     */
    public static function canAccessSOS($employee = null): bool
    {
        if ($employee === null) {
            $user = \Auth::guard('resort-admin')->user();
            if (!$user) return false;
            if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) {
                return true;
            }
            $employee = $user->GetEmployee ?? null;
        }
        if (!$employee) return false;

        // SOS rule 9: the named approvers (and the HR head) — no longer the exact job title (audit C2).
        $isSecurityManager = in_array((int) $employee->id, array_merge(self::sosApproverIds($employee->resort_id), self::sosHrHeadIds($employee->resort_id)), true);
        return $isSecurityManager || self::hasFullDataAccess($employee);
    }

    /**
     * File Management "sees everything" gate (security audit FM-04, decided
     * rule): ONLY the HR department's HOD (rank 2) or EXCOM (rank 1), plus
     * super/master admin. Deliberately narrower than isHR() above and the
     * old File Management privileged set — this REMOVES blanket access for
     * GM (rank 8), MD (rank 9), any MGR (rank 4) in any department, and
     * rank-3 HR generalists who aren't the HR department's HOD/EXCOM.
     * Single source of truth for every File Management privileged-group
     * check (Common::FilePermissions(), FileManageController's
     * visibleFolderIdsForCurrentUser()/StoreFolderFiles()/canManageFolder(),
     * FileShareController's ownsShareable(), FilePermissionController) so
     * they can't drift apart again (invariant #7).
     */
    public static function isFileManagementPrivileged($employee = null): bool
    {
        if ($employee === null) {
            $user = \Auth::guard('resort-admin')->user();
            if (!$user) return false;
            if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) {
                return true;
            }
            $employee = $user->GetEmployee ?? null;
        }
        if (!$employee) return false;

        // FM H5 (rule 1): exactly rank 1/2 of the HR department — not isHR(), which also admits rank 3 anywhere
        // and the designated HR position.
        return in_array((int) $employee->rank, [1, 2], true) && self::isHRDepartment($employee->Dept_id ?? null);
    }

    /**
     * FM-01: combined "can this portal user open this file" check — the
     * same Common::FilePermissions() rank/ownership gate
     * ShowthefolderWiseData()/canManageFile() already use, OR an explicit
     * FileShare grant (mirrors FileManageController::userHasReceivedShareForFile()).
     * Extracted here so XpactEmpFileDownload() (a different controller,
     * without access to FileManageController's protected helpers) can reuse
     * the exact same rule instead of re-deriving it.
     */
    public static function canAccessFile($file, $resort): bool
    {
        if (!$file || !$resort) return false;
        // FM H3: one rule for every path — FileAccess also honours a share of any folder above the file.
        return \App\Services\Files\FileAccess::canAccessFile($resort, $file);
    }

    /**
     * Learning module "full access" gate (security audit LR-06, product
     * decision 2026-09-30): HR and L&D Manager have full access to Learning
     * settings/programs/forms/attendance. Deliberately EXCLUDES the GM
     * (rank 8) — GM may view everything in the module but has no edit/
     * settings access, same shape as isHR() for Performance.
     */
    public static function canManageLearning($employee = null): bool
    {
        if ($employee === null) {
            $user = \Auth::guard('resort-admin')->user();
            if (!$user) return false;
            if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) {
                return true;
            }
            $employee = $user->GetEmployee ?? null;
        }
        if (!$employee) return false;

        $rank = (int) ($employee->rank ?? 0);
        if (self::isHR($employee)) {
            return true; // HR
        }

        $positionTitle = optional($employee->position)->position_title;
        $ldManagerTitles = self::ldLeadershipTitles();
        return in_array($positionTitle, $ldManagerTitles, true);
    }

    /**
     * Learning attendance-marking gate (security audit LR-02/LR-06, product
     * decision 2026-09-30): HR and L&D Manager (by title) may mark attendance
     * on ANY training schedule. Other L&D-department staff and the session's
     * own trainer (learning_programs.trainer) may only mark attendance for
     * THAT specific schedule — the schema has no separate "assigned staff"
     * table, so the program's trainer field is the closest real signal for
     * "assigned to this session". Everyone else — including GM and HOD/EXCOM,
     * who keep read-only request/progress visibility elsewhere in this
     * module — is denied. Caller is responsible for any super/master-admin
     * bypass (this only evaluates the employee record).
     */
    public static function canMarkLearningAttendance($employee, $trainingSchedule): bool
    {
        if (!$employee || !$trainingSchedule) return false;

        if (self::canManageLearning($employee)) return true;

        $learningProgram = $trainingSchedule->learningProgram
            ?? \App\Models\LearningProgram::find($trainingSchedule->training_id);
        $isTrainerOfSession = $learningProgram && (int) $learningProgram->trainer === (int) $employee->id;
        $isLdDeptStaff = self::isLDDepartment($employee->Dept_id ?? null);

        return $isTrainerOfSession || $isLdDeptStaff;
    }

    /**
     * Mobile notification category — approval | deadline | follow_up | update —
     * derived only from module + page_id + title (the notification's `type`),
     * never the free-text message. Rules run in order, first match wins:
     *   1. module Chat / Birthday / Announcement Wish / People - Announcement / Calendar / DutyRoster -> update
     *   2. reminder | overdue | expir | deadline                                   -> deadline
     *   3. statement required | scheduled | assigned | assignment | invitation | forwarded |
     *      survey request | kpi(s) created | manning request | ...case | appeal filed |
     *      task delegation | self review completed                                  -> follow_up
     *   4. approved | rejected | cancel | completed | finalized | confirm | accepted |
     *      paid | denied | on hold | progress | update(d) (not "update request")    -> update
     *   5. request | approval required | awaiting | needs | response received |
     *      re-submitted | exactly "Resignation"                                   -> approval
     *   6. anything else                                                           -> update
     * Shared by the in-app list (InAppNotificationController) and the FCM data payload.
     */
    public static function notificationCategory($module, $pageId = null, $title = null): string
    {
        if (in_array(trim((string) $module), ['Chat', 'Birthday', 'Announcement Wish', 'People - Announcement', 'Calendar', 'DutyRoster'], true)) {
            return 'update';
        }
        $s = strtolower(trim($title . ' ' . $pageId));
        if (preg_match('/reminder|overdue|expir|deadline/', $s)) return 'deadline';
        if (preg_match('/statement required|scheduled|sceduled|assigned|assignment|invitation|forwarded|survey request|kpis? created|manning request|case\b|appeal filed|task delegation|self review completed/', $s)) return 'follow_up';
        if (preg_match('/approved|rejected|cancel|completed|finalized|confirm|accepted|paid|denied|on hold|progress|updated?(?![ -]request)/', $s)) return 'update';
        if (preg_match('/request|approval required|awaiting|needs|response received|re-submitted|^resignation$/', $s)) return 'approval';
        return 'update';
    }

    /**
     * Fan-out a notification to a list of employee IDs. One resort_notifications row per
     * recipient (so the notification bell's user_id filter resolves it correctly) plus a
     * single mobile push to the whole list. Each DB write is isolated so one failure doesn't
     * block the rest. `$requestId` is the entity id (cycle id, KPI id, etc.) for deep-linking.
     */
    public static function notifyEmployees($resortId, array $empIds, $title, $message, $module = 'Performance', $requestId = null, $pageId = null, array $pushData = [])
    {
        $empIds = array_values(array_unique(array_filter($empIds)));
        if (empty($empIds)) return;

        // Same guard as sendMobileNotification() — $empIds must be
        // employees.id. A wrong id-domain here silently drops the
        // notification with no error anywhere.
        // SOS audit C1/H8: the ids must also belong to the organization the notice is for.
        // Chat/notifications audit M4 (rule 9): working staff only (Active, On Leave, Onboarding, Offboarding).
        $validIds = Employee::whereIn('id', $empIds)->when($resortId, fn ($q) => $q->where('resort_id', $resortId))
            ->whereIn('status', Employee::LOGIN_ALLOWED_STATUSES)->pluck('id')->all();
        $invalidIds = array_diff($empIds, $validIds);
        if (!empty($invalidIds)) {
            \Log::error('notifyEmployees: $empIds contains id(s) not present in employees table — likely a resort_admins.id or other wrong id-domain', [
                'module' => $module,
                'invalid_ids' => array_values($invalidIds),
                'resort_id' => $resortId,
            ]);
        }
        $empIds = $validIds;
        if (empty($empIds)) return;

        foreach ($empIds as $empId) {
            try {
                event(new \App\Events\ResortNotificationEvent(
                    self::nofitication($resortId, 10, $title, $message, $requestId, $empId, $module, $pageId, $pushData)
                ));
            } catch (\Exception $e) {
                \Log::warning("notifyEmployees emp {$empId} failed: " . $e->getMessage());
            }
        }

        try {
            // Pass skipDbInsert=true — Common::nofitication() above already wrote one
            // row per recipient AND sent its FCM push; with skipDbInsert
            // sendMobileNotification no longer pushes again (it used to: every
            // notifyEmployees recipient got the same push twice).
            self::sendMobileNotification($resortId, 2, null, null, $title, $message, $module, $empIds, $requestId, true, $pageId);
        } catch (\Exception $e) {
            \Log::warning('notifyEmployees mobile push failed: ' . $e->getMessage());
        }
    }

    /**
     * Notify the L&D Manager that a training was requested for an employee
     * from a Monthly Check-In. Never throws — a notification failure must not
     * roll back the check-in transaction.
     */
    public static function notifyLearningManagerOfCheckinRequest($resortId, $learningRequest, $requesterName, $employeeId)
    {
        try {
            $program = \App\Models\LearningProgram::find($learningRequest->learning_id);
            $emp     = Employee::with('resortAdmin')->find($employeeId);
            $empName = $emp && $emp->resortAdmin ? $emp->resortAdmin->full_name : 'an employee';
            self::notifyEmployees(
                $resortId,
                [$learningRequest->learning_manager_id],
                'New Training Request',
                $requesterName . ' has requested "' . ($program->name ?? 'a training program') . '" for ' . $empName . ' via Monthly Check-In.',
                'Learning',
                $learningRequest->id,
                'learning-request-created'
            );
        } catch (\Throwable $e) {
            \Log::warning('notifyLearningManagerOfCheckinRequest failed: ' . $e->getMessage());
        }
    }

    /**
     * Record one accommodation lifecycle event (initial assign, move, or
     * unassign) as a transfer_accommodations row. Centralized so every
     * write path (web assign, web move, web unassign, API assign) produces
     * the same history trail instead of each silently overwriting the live
     * assing_accommodations row with nothing left behind. Pass null for
     * $oldAccommodationId on a first-time assignment, or null for
     * $newAccommodationId on an unassign/vacate.
     */
    public static function recordAccommodationHistory($resortId, $empId, $oldAccommodationId, $newAccommodationId, $oldDate, $newDate, $reason)
    {
        \App\Models\TransferAccommodation::create([
            'resort_id'            => $resortId,
            'Emp_id'               => $empId,
            'OldAccommodation_id'  => $oldAccommodationId,
            'NewAccommodation_id'  => $newAccommodationId,
            'OldDate'              => $oldDate,
            'NewdDate'             => $newDate,
            'Reason'               => $reason,
        ]);
    }

    /**
     * Free every bed / room / villa an exiting employee still holds (all
     * unit types live in assing_accommodations, GM Villa included), so
     * occupancy stats update on their own. Same steps as the manual
     * unassign (InventoryController): history row,
     * emp_id=0 — in one transaction, so a unit is never half-released.
     * HR is notified after commit; a notice failure never undoes the release.
     * Throws on DB failure (caller logs it). Returns the freed unit labels.
     */
    public static function releaseAccommodationForEmployee(Employee $employee): array
    {
        $today = date('Y-m-d');
        $released = DB::transaction(function () use ($employee, $today) {
            $rows = \App\Models\AssingAccommodation::where('resort_id', $employee->resort_id)
                ->where('emp_id', $employee->id)
                ->with('availableAccommodation.accommodationType', 'availableAccommodation.building')
                ->lockForUpdate()
                ->get();

            $released = [];
            foreach ($rows as $row) {
                $unit = $row->availableAccommodation;
                // Inventory "In use" = units placed in rooms; releasing a person never changes it (accommodation rule 7).
                self::recordAccommodationHistory($employee->resort_id, $employee->id, $row->id, null, $row->effected_date, $today, 'Vacated - resignation/termination');
                $row->update(['emp_id' => 0, 'effected_date' => null]);

                $released[$row->id] = trim(implode(' ', array_filter([
                    $unit->accommodationType->AccommodationName ?? null,
                    $unit->building->BuildingName ?? null,
                    $unit && $unit->RoomNo ? 'Room ' . $unit->RoomNo : null,
                    $row->BedNo,
                ])));
            }
            return $released;
        });

        if ($released) {
            try {
                $name = $employee->resortAdmin->full_name ?? ('Employee #' . $employee->Emp_id);
                self::notifyEmployees(
                    $employee->resort_id,
                    self::getResortHrEmployeeIds($employee->resort_id),
                    'Accommodation Released',
                    $name . ' has exited. Freed on ' . date('d M Y', strtotime($today)) . ': ' . implode(', ', $released) . '. Available for next hire.',
                    'Accommodation',
                    array_key_first($released),
                    'accommodation-released'
                );
            } catch (\Throwable $e) {
                \Log::warning("releaseAccommodationForEmployee notify failed for emp #{$employee->id}: " . $e->getMessage());
            }
        }

        return array_values($released);
    }

    /**
     * Failed-login audit trail (security hardening review S10) — writes
     * one row per login attempt (success or failure) on any of the four
     * login surfaces. Wrapped in try/catch: a logging failure must never
     * block or fail an actual login attempt.
     */
    public static function logLoginAttempt($portal, $identifier, bool $successful, $request = null)
    {
        try {
            \DB::table('login_attempts')->insert([
                'portal'      => $portal,
                'identifier'  => is_scalar($identifier) ? (string) $identifier : '',
                'ip_address'  => $request ? $request->ip() : null,
                'user_agent'  => $request ? substr((string) $request->userAgent(), 0, 255) : null,
                'successful'  => $successful,
                'created_at'  => now(),
            ]);
        } catch (\Exception $e) {
            \Log::warning('logLoginAttempt failed: ' . $e->getMessage());
        }
    }

    /**
     * Email HR / GM / EXCOM accounts when they log in from an IP not seen on a successful login in the last 90 days
     * (the super-admin console already alerts this way). Call BEFORE logging the successful attempt. A very first
     * login sends nothing. Never throws — an alert must not break the login.
     */
    public static function alertNewLoginLocation(ResortAdmin $admin, string $portal, string $identifier, $request): void
    {
        try {
            $employee = \App\Models\Employee::where('Admin_Parent_id', $admin->id)->first();
            if (!$employee) return;
            $rank = strtoupper((string) (config('settings.Position_Rank')[$employee->rank ?? ''] ?? ''));
            if (!self::isHR($employee) && !in_array($rank, ['GM', 'EXCOM'], true)) return;

            $previous = \DB::table('login_attempts')->where('portal', $portal)->where('identifier', $identifier)
                ->where('successful', true)->where('created_at', '>=', now()->subDays(90))->pluck('ip_address');
            if ($previous->isEmpty() || $previous->contains($request->ip())) return;

            $name = trim($admin->first_name . ' ' . $admin->last_name) ?: $admin->email;
            self::applyResortSmtpConfig($admin->resort_id);
            Mail::to($admin->email)->send(new \App\Mail\IncidentNotificationMail(
                $name,
                'New sign-in to your account',
                'Your account was just signed in ' . ($portal === 'mobile' ? 'from the mobile app' : 'on the web portal')
                    . ' from a new location (IP ' . $request->ip() . ') at ' . now()->format('d M Y H:i') . '. If this wasn\'t you, change your password now and contact HR.',
                [],
                null,
                null,
                $admin->resort_id,
                false   // account alert, not an incident
            ));
        } catch (\Throwable $e) {
            \Log::warning('New-login alert failed for admin ' . $admin->id . ': ' . $e->getMessage());
        }
    }

    /** S8 — account lockout after repeated failed logins. */
    const LOGIN_LOCKOUT_THRESHOLD = 5;
    const LOGIN_LOCKOUT_MINUTES = 15;

    /**
     * S8 — both the web portal (ResortLoginController::login()) and the
     * mobile API (Logincontroller::apiLogin()) authenticate the same
     * resort_admins row (shared 'resort-admins' provider), so lockout state
     * lives here once and both call sites share this trio of helpers.
     */
    public static function isAccountLocked(ResortAdmin|Admin|\App\Models\TemporaryClinicDoctor $admin): bool
    {
        return $admin->locked_until && Carbon::parse($admin->locked_until)->isFuture();
    }

    public static function registerFailedLogin(ResortAdmin|Admin|\App\Models\TemporaryClinicDoctor $admin): void
    {
        $admin->failed_login_attempts = ($admin->failed_login_attempts ?? 0) + 1;

        if ($admin->failed_login_attempts >= self::LOGIN_LOCKOUT_THRESHOLD) {
            $admin->locked_until = now()->addMinutes(self::LOGIN_LOCKOUT_MINUTES);
            $admin->failed_login_attempts = 0;
            $admin->save();
            self::notifyAccountLocked($admin);
            return;
        }

        $admin->save();
    }

    public static function registerSuccessfulLogin(ResortAdmin|Admin|\App\Models\TemporaryClinicDoctor $admin): void
    {
        if ($admin->failed_login_attempts || $admin->locked_until) {
            $admin->failed_login_attempts = 0;
            $admin->locked_until = null;
            $admin->save();
        }
    }

    private static function notifyAccountLocked(ResortAdmin|Admin|\App\Models\TemporaryClinicDoctor $admin): void
    {
        // Super-admin console: cross-tenant reach, so alert every owner too.
        if ($admin instanceof Admin) {
            self::alertSuperAdmins($admin, 'Super-admin account locked', 'The super-admin account ' . $admin->email . ' was locked for ' . self::LOGIN_LOCKOUT_MINUTES . ' minutes after ' . self::LOGIN_LOCKOUT_THRESHOLD . ' failed login attempts (last from IP ' . request()->ip() . '). If this wasn\'t you, treat it as an attack.');
            return;
        }
        try {
            // Temporary clinic doctors have one `name` column (first/last_name accessors split it).
            if (empty($admin->email)) return;
            $name = trim($admin->first_name . ' ' . $admin->last_name) ?: $admin->email;
            self::applyResortSmtpConfig($admin->resort_id);
            Mail::to($admin->email)->send(new \App\Mail\IncidentNotificationMail(
                $name,
                'Your account has been locked',
                'Your account was locked for ' . self::LOGIN_LOCKOUT_MINUTES . ' minutes after ' . self::LOGIN_LOCKOUT_THRESHOLD . ' failed login attempts. If this wasn\'t you, please contact HR immediately.',
                [],
                null,
                null,
                $admin->resort_id,
                false   // account alert, not an incident
            ));
        } catch (\Throwable $e) {
            \Log::warning('Account-lock notification failed for ' . $admin->email . ': ' . $e->getMessage());
        }
    }

    /**
     * Security alert for the super-admin console (advisory decision E2):
     * emails the affected account plus every active `super` admin. Never
     * throws — an alert failure must not break the login it reports on.
     */
    public static function alertSuperAdmins(Admin $subject, string $title, string $body): void
    {
        try {
            $emails = Admin::where('type', 'super')->where('status', 'active')->pluck('email')
                ->push($subject->email)->unique()->filter();
            \Log::warning('[admin-security] ' . $title . ': ' . $body);
            foreach ($emails as $email) {
                Mail::to($email)->send(new \App\Mail\IncidentNotificationMail('Wisdom owner', $title, $body, [], null, null, null, false));
            }
        } catch (\Throwable $e) {
            \Log::warning('Super-admin alert failed: ' . $e->getMessage());
        }
    }

    /**
     * Revoke every live mobile/web API token for a resort-admin account (S4-01).
     * Called right after an employee/admin is deactivated so access is cut off
     * immediately instead of surviving up to the token's remaining lifetime.
     * Wrapped by the caller in try/catch — a revoke failure must never roll
     * back the status-change transaction it's attached to.
     */
    public static function revokeAllApiTokens(?ResortAdmin $admin): void
    {
        if (!$admin) {
            return;
        }
        $admin->tokens()->where('revoked', false)->update(['revoked' => true]);
    }

    /**
     * Resolve an Emp_main_id value (stored as numeric id, base64 id, or Emp_id
     * string like "DR-22") to a numeric employee primary key, or null if not found.
     * Legacy cycle rows stored the Emp_id string instead of the numeric key, so all
     * three formats need to be handled when comparing against Auth user's id.
     */
    public static function resolveEmpMainIdToNumeric($value, $resortId = null)
    {
        if ($value === null || $value === '') return null;

        // $resortId was accepted but silently ignored on these two
        // branches — every caller resolving a numeric/base64 Emp_main_id
        // inherited a gap where a cross-resort id would resolve without
        // any ownership check.
        if (is_numeric($value)) {
            $id = (int) $value;
            if ($resortId && !\App\Models\Employee::where('id', $id)->where('resort_id', $resortId)->exists()) {
                return null;
            }
            return $id;
        }

        $decoded = base64_decode($value, true);
        if ($decoded !== false && is_numeric($decoded)) {
            $id = (int) $decoded;
            if ($resortId && !\App\Models\Employee::where('id', $id)->where('resort_id', $resortId)->exists()) {
                return null;
            }
            return $id;
        }

        $query = \App\Models\Employee::where('Emp_id', $value);
        if ($resortId) $query->where('resort_id', $resortId);
        $emp = $query->first(['id']);
        return $emp ? (int) $emp->id : null;
    }

    /**
     * Returns the employee IDs in a resort that should receive HR-side notifications:
     * everyone with rank 3 (HR), plus the HOD / EXCOM (rank 1 or 2) of the HR department.
     * Used by Performance / Learning flows to fan out submission alerts to HR.
     */
    public static function getResortHrEmployeeIds($resortId)
    {
        $hrDeptIds = self::hrDepartmentIds($resortId);

        return \App\Models\Employee::where('resort_id', $resortId)
            ->where(function ($q) use ($hrDeptIds) {
                $q->where('rank', 3);
                if (!empty($hrDeptIds)) {
                    $q->orWhere(function ($qq) use ($hrDeptIds) {
                        $qq->whereIn('Dept_id', $hrDeptIds)
                           ->whereIn('rank', [1, 2]);
                    });
                }
            })
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', 'Active')->orWhere('status', 'Probationary');
            })
            ->pluck('id')
            ->map(fn($v) => (int) $v)
            ->all();
    }

    /**
     * Returns the employee IDs in a resort that should receive L&D Manager
     * notifications: anyone whose position title matches a known L&D Manager
     * title, plus everyone in the L&D department. Mirrors getResortHrEmployeeIds()
     * and EnsureLDManagerAccess's own access check — used to fan out
     * feedback/evaluation submission alerts to L&D leadership.
     */
    public static function getResortLdManagerEmployeeIds($resortId)
    {
        $ldDeptIds = \App\Models\ResortDepartment::where('resort_id', $resortId)
            ->pluck('id')
            ->filter(fn($id) => self::isLDDepartment($id))
            ->all();

        $ldManagerTitles = self::ldLeadershipTitles();

        return \App\Models\Employee::where('resort_id', $resortId)
            ->where(function ($q) use ($ldDeptIds, $ldManagerTitles) {
                $q->whereHas('position', function ($qq) use ($ldManagerTitles) {
                    $qq->whereIn('position_title', $ldManagerTitles);
                });
                if (!empty($ldDeptIds)) {
                    $q->orWhereIn('Dept_id', $ldDeptIds);
                }
            })
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', 'Active')->orWhere('status', 'Probationary');
            })
            ->pluck('id')
            ->map(fn($v) => (int) $v)
            ->all();
    }

    /**
     * Active employees in the resort's Finance / Accounting department(s).
     * Used to notify Finance of visa payment requests (they handle the actual
     * payments). Department matching reuses the same aliases as
     * isFinanceDepartment (Finance, Accounting, Accounts, Acc, Fin).
     */
    public static function getResortFinanceEmployeeIds($resortId)
    {
        $finDeptIds = \App\Models\ResortDepartment::where('resort_id', $resortId)
            ->pluck('id')
            ->filter(fn($id) => self::isFinanceDepartment($id))
            ->all();

        if (empty($finDeptIds)) {
            return [];
        }

        return \App\Models\Employee::where('resort_id', $resortId)
            ->whereIn('Dept_id', $finDeptIds)
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', 'Active')->orWhere('status', 'Probationary');
            })
            ->pluck('id')
            ->map(fn($v) => (int) $v)
            ->all();
    }

    /**
     * Active employees in the resort's Security department(s). Used to fan
     * out Island Pass Manifest creation notifications to Security, mirroring
     * getResortFinanceEmployeeIds. Department matching reuses the same
     * aliases as isSecurityDepartment.
     */
    public static function getResortSecurityEmployeeIds($resortId)
    {
        $secDeptIds = \App\Models\ResortDepartment::where('resort_id', $resortId)
            ->pluck('id')
            ->filter(fn($id) => self::isSecurityDepartment($id))
            ->all();

        if (empty($secDeptIds)) {
            return [];
        }

        return \App\Models\Employee::where('resort_id', $resortId)
            ->whereIn('Dept_id', $secDeptIds)
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', 'Active')->orWhere('status', 'Probationary');
            })
            ->pluck('id')
            ->map(fn($v) => (int) $v)
            ->all();
    }

    /**
     * Active GM (rank 8) employees in the resort. Mirrors getResortHrEmployeeIds/
     * getResortFinanceEmployeeIds for fanning out approval-chain notifications
     * (e.g. Salary Advance/Loan) to the GM as well as HR/Finance.
     */
    /**
     * Who hears about a budget at each stage (one notice per action, each person once,
     * never the person who clicked). HOD+XCOM = rank 2 / rank 1 of a department.
     *  - 'finance'  (HR → Finance):  Finance HOD+XCOM, and each forwarded department's HOD+XCOM
     *  - 'gm'       (Finance → GM):  the other Finance HOD/XCOM, the GM, HR HOD+XCOM, each department's HOD+XCOM
     *  - 'approved' (GM approved):   HR HOD+XCOM, Finance HOD+XCOM, each approved department's HOD+XCOM
     */
    public static function budgetStageRecipients(int $resortId, string $stage, array $deptIds, ?int $actorId = null): array
    {
        $departments = \App\Models\ResortDepartment::where('resort_id', $resortId)->pluck('id');
        $hrDepts = $departments->filter(fn ($id) => self::isHRDepartment($id))->all();
        $financeDepts = $departments->filter(fn ($id) => self::isFinanceDepartment($id))->all();
        $leaders = fn (array $ids) => $ids ? Employee::where('resort_id', $resortId)->whereIn('Dept_id', $ids)->whereIn('rank', [1, 2])
            ->where(fn ($q) => $q->whereNull('status')->orWhereIn('status', ['Active', 'Probationary']))->pluck('id')->all() : [];

        $ids = array_merge($leaders($deptIds), $leaders($financeDepts));
        if ($stage === 'gm') {
            $ids = array_merge($ids, self::getResortGmEmployeeIds($resortId), $leaders($hrDepts));
        } elseif ($stage === 'approved') {
            $ids = array_merge($ids, $leaders($hrDepts));
        }
        return array_values(array_diff(array_unique(array_map('intval', $ids)), [(int) $actorId]));
    }

    public static function getResortGmEmployeeIds($resortId)
    {
        return \App\Models\Employee::where('resort_id', $resortId)
            ->where('rank', 8)
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', 'Active')->orWhere('status', 'Probationary');
            })
            ->pluck('id')
            ->map(fn($v) => (int) $v)
            ->all();
    }

    /**
     * Chat Module Group Admin check — the group's creator, OR (HR
     * administrative override) any HR user (rank 3, or EXCOM/HOD inside the
     * HR department) when the group was itself created by an HR user. Both
     * HR HOD and HR XCOM can manage each other's HR-created groups, but get
     * no special access to a group some other department created. Shared
     * between ChatController (add/remove member, rename, delete) and
     * ConversationController (chatView's "can I manage this group" flag).
     */
    public static function isChatGroupAdmin($group, $resort): bool
    {
        if ((int) $group->created_by === (int) $resort->id) {
            return true;
        }

        // Explicit null checks: isHR(null) means "the logged-in user".
        $actor = $resort->GetEmployee ?? null;
        if (!$actor || !self::isHR($actor)) {
            return false;
        }

        $creator = \App\Models\ResortAdmin::find($group->created_by);
        $creatorEmployee = $creator->GetEmployee ?? null;

        return $creatorEmployee && self::isHR($creatorEmployee);
    }

    /**
     * Position titles that grant full resort-wide visibility for Learning / Performance
     * modules. Treated equivalently to GM (rank 8) and super/master admin.
     * Update this list when product confirms additional leadership roles need
     * cross-department visibility.
     */
    public static function fullAccessPositionTitles()
    {
        return [
            // L&D leadership
            'Training Director',
            'L&D Manager',
            'Learning & Development Head',
            // HR leadership
            'Human Resources Manager',
            'Director Of Human Resources',
            // GM (also covered by rank 8 — safety net for rows with title set but rank unset)
            'General Manager',
        ];
    }

    /**
     * Returns true when the given department id refers to the Learning & Development
     * department. Anyone in this department is considered an L&D Manager-equivalent
     * for module-wide visibility purposes (regardless of their actual position title).
     */
    public static function isLDDepartment($deptId)
    {
        if (!$deptId) return false;

        $dept = \App\Models\ResortDepartment::find($deptId);
        if (!$dept) return false;

        return self::isLDName($dept->name, $dept->short_name, $dept->code);
    }

    /** Verify-3 M5: L&D aliases (exact, after foldDeptName) — anyone in that department is an L&D manager. */
    public static function isLDName(...$values): bool
    {
        $aliases = ['l&d', 'l & d', 'l and d', 'learning and development', 'learning & development', 'training and development'];
        foreach ($values as $v) {
            if (in_array(self::foldDeptName($v), $aliases, true)) return true;
        }
        return false;
    }

    /**
     * Verify-3 M5: position titles that carry rights by title alone — full-access (L&D/HR leadership, GM), the
     * Finance approver titles of the People approval pools, and the SOS Security Manager — plus any title
     * containing "general manager" (Performance cycle GM routing). Case/accent-insensitive.
     */
    public static function isPrivilegedPositionTitle($title): bool
    {
        $t = self::foldDeptName($title);
        if ($t === '') return false;
        $titles = array_map([self::class, 'foldDeptName'],
            array_merge(self::fullAccessPositionTitles(), ['Director of Finance', 'Finance Manager', 'Security Manager', 'SM']));
        return in_array($t, $titles, true) || str_contains($t, 'general manager');
    }

    /** L&D Manager: an L&D leadership title, or anyone in the L&D department (the rule learning requests are approved under). */
    public static function isLdManager($employee): bool
    {
        if (!$employee) return false;
        return in_array(optional($employee->position)->position_title, self::ldLeadershipTitles(), true)
            || self::isLDDepartment($employee->Dept_id ?? null);
    }

    /**
     * Active admin-broadcast notifications the current resort-admin user
     * should see in the header banner. Filters by:
     *   - notification.status = 'active'
     *   - today between start_date and end_date (inclusive)
     *   - notification is targeted at the user's resort (notification_resort pivot)
     *   - the user has NOT dismissed it in the current session
     *
     * Dismissals are SESSION-scoped (not DB-backed): the user crosses the
     * banner and it's gone for the rest of that login, but on the next
     * login the banner returns. It only stops appearing when the
     * notification's end_date passes (or admin marks it inactive).
     */
    public static function getActiveAdminNotifications()
    {
        $user = \Auth::guard('resort-admin')->user();
        if (!$user) return collect();

        $today = \Carbon\Carbon::today()->toDateString();
        $dismissedIds = (array) session('dismissed_admin_notifications', []);

        // notifications.start_date / end_date are varchar — different
        // environments save them in different formats:
        //   - local DB had "07 May 2026" (d M Y, month name)
        //   - prod DB has  "10/05/2026" (d/m/Y, slash + numeric)
        // COALESCE tries each known format so the comparison works
        // regardless of which datepicker locale was active when the
        // admin saved the notification. NULL means STR_TO_DATE rejected
        // the format; the next one is tried.
        $startExpr = "COALESCE("
            . "STR_TO_DATE(n.start_date, '%d %M %Y'),"   // 07 May 2026
            . "STR_TO_DATE(n.start_date, '%d/%m/%Y'),"   // 10/05/2026
            . "STR_TO_DATE(n.start_date, '%Y-%m-%d'),"   // 2026-05-10
            . "STR_TO_DATE(n.start_date, '%d-%m-%Y')"    // 10-05-2026
            . ")";
        $endExpr   = str_replace('start_date', 'end_date', $startExpr);

        $query = \DB::table('notifications as n')
            ->join('notification_resort as nr', 'nr.notification_id', '=', 'n.id')
            ->where('nr.resort_id', $user->resort_id)
            ->where('n.status', 'active')
            ->whereRaw("{$startExpr} <= ?", [$today])
            ->whereRaw("{$endExpr}   >= ?", [$today]);

        if (!empty($dismissedIds)) {
            $query->whereNotIn('n.id', $dismissedIds);
        }

        return $query->orderByDesc('n.id')
            ->get(['n.id', 'n.name', 'n.content', 'n.notice_color', 'n.font_color']);
    }

    /**
     * Verify-2 M5: the department row for a department check, only when it belongs to $resortId, or — when no
     * resort id is passed — to the logged-in portal/mobile user's resort (another resort's "HR" department
     * must not count). With no logged-in user (CLI, queue, super-admin console) the row is returned as is.
     */
    private static function resortScopedDepartment($deptId, $resortId = null): ?\App\Models\ResortDepartment
    {
        if (!$deptId) return null;
        $dept = \App\Models\ResortDepartment::find($deptId);
        if (!$dept) return null;
        if ($resortId === null) {
            $user = \Auth::guard('resort-admin')->user() ?? \Auth::guard('api')->user();
            $resortId = $user->resort_id ?? null;
        }
        return ($resortId && (int) $dept->resort_id !== (int) $resortId) ? null : $dept;
    }

    /**
     * Verify-2 M5: true when any value CONTAINS an HR word — "hr" as a word (letters around it break it, so
     * "Chris" does not match but "HR Admin" / "hr1" do) or "human resource(s)". Used to stop a non-HR-head from
     * naming a department so it reads as HR; the HR-rights check itself (isHRDepartment) stays exact.
     */
    public static function containsHrWords(...$values): bool
    {
        foreach ($values as $v) {
            if (preg_match('/(?<![a-z])h\.?r\.?(?![a-z])|human\s*resource/u', self::foldDeptName($v))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Verify-3 M5: a department name as the name checks compare it — accents folded ("Résources" -> "resources",
     * as MySQL's utf8mb4_unicode_ci collation already does), invisible/zero-width characters removed, any run of
     * whitespace (incl. no-break spaces) made one space, lower-cased and trimmed.
     */
    public static function foldDeptName($value): string
    {
        $v = (string) $value;
        if (class_exists(\Normalizer::class)) {
            $v = \Normalizer::normalize($v, \Normalizer::FORM_KD) ?: $v;
        }
        // combining marks, format chars (zero-width space/joiners, BOM, bidi marks), non-whitespace controls
        $v = preg_replace('/[\p{Mn}\p{Me}\p{Cf}]|[^\P{Cc}\s]/u', '', $v) ?? $v;
        $v = preg_replace('/[\s\p{Z}]+/u', ' ', $v) ?? $v;
        return mb_strtolower(trim($v));
    }

    /** HR department aliases (exact, after foldDeptName): used by isHRDepartment, FindResortHR and the department hook. */
    public const HR_DEPT_ALIASES = ['hr', 'human resources', 'human resource'];

    public static function isHrAliasName(...$values): bool
    {
        foreach ($values as $v) {
            if (in_array(self::foldDeptName($v), self::HR_DEPT_ALIASES, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Verify-3 M5: Executive Office (code EO_1, or a name/short name containing "executive office") — its senior
     * staff get resort-wide T&A / survey scope, so the ResortDepartment hook protects these names like HR's.
     */
    public static function isExecutiveOfficeName(...$values): bool
    {
        foreach ($values as $v) {
            $val = self::foldDeptName($v);
            if ($val === 'eo_1' || str_contains($val, 'executive office')) {
                return true;
            }
        }
        return false;
    }

    public static function isExecutiveOfficeDepartment($deptId, $resortId = null): bool
    {
        $dept = self::resortScopedDepartment($deptId, $resortId);
        return $dept ? self::isExecutiveOfficeName($dept->name, $dept->short_name, $dept->code) : false;
    }

    /** Verify-3 M5: ids of the resort's HR departments (same alias rule as isHRDepartment), lowest id first. */
    public static function hrDepartmentIds($resortId): array
    {
        return \App\Models\ResortDepartment::where('resort_id', $resortId)->orderBy('id')
            ->get(['id', 'name', 'short_name', 'code'])
            ->filter(fn ($d) => self::isHrAliasName($d->name, $d->short_name, $d->code))
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /**
     * Returns true when the given department id refers to the HR / Human Resources department.
     * Used to grant HR HOD and HR EXCOM the same full-system visibility as GM.
     */
    public static function isHRDepartment($deptId, $resortId = null)
    {
        $dept = self::resortScopedDepartment($deptId, $resortId);
        if (!$dept) return false;

        return self::isHrAliasName($dept->name, $dept->short_name, $dept->code);
    }

    /**
     * True when the given department is the Finance department.
     * Matches common aliases — Finance, Accounting, Accounts, Acc, Fin —
     * because resorts use different names for the same function (e.g.
     * resort_id=26 calls it "Accounting" / short "Acc").
     *
     * Used to widen Finance approver pools so the Finance dept's HOD
     * (rank=2) and EXCOM (rank=1) qualify as Finance approvers in
     * Transfer / Promotion / Approval flows — not only Director of
     * Finance + Finance Manager + rank=Finance(7).
     */
    /**
     * F&F-settled employee classifier used across the Payroll module.
     *
     * An employee is "settled for a payroll period" when a final_settlements
     * row with status='finalized' exists AND the employee's effective
     * last_working_day falls inside the period.
     *
     * Effective LWD lookup priority (matches the F&F review page):
     *   1. final_settlements.last_working_date (HR-confirmed)
     *   2. employee_resignation.last_working_day (resignation record)
     *
     * Returns one of:
     *   'settled_in_period' — LWD inside the period → include + flag + lock SC + drop from cash/bank
     *   'settled_before'    — finalized but LWD < period start → exclude entirely
     *   null                 — no finalized F&F → treat normally
     *
     * Implementation note: callers typically batch this via the bulk
     * variant getFFSettlementStateMap() below to avoid an N+1 lookup
     * against final_settlements + employee_resignation.
     */
    public static function getFFSettlementState(int $employeeId, string $periodStart, string $periodEnd): ?string
    {
        $map = self::getFFSettlementStateMap([$employeeId], $periodStart, $periodEnd);
        return $map[$employeeId] ?? null;
    }

    /**
     * Bulk variant of getFFSettlementState — single query batch over a
     * list of employees. Returns [employeeId => 'settled_in_period' |
     * 'settled_before']. Employees with no finalized F&F are absent
     * from the map.
     */
    public static function getFFSettlementStateMap(array $employeeIds, string $periodStart, string $periodEnd): array
    {
        if (empty($employeeIds)) return [];

        $rows = \DB::table('final_settlements as fs')
            ->leftJoin('employee_resignation as er', 'er.employee_id', '=', 'fs.employee_id')
            ->whereIn('fs.employee_id', $employeeIds)
            ->where('fs.status', 'finalized')
            ->select(
                'fs.employee_id',
                \DB::raw('COALESCE(fs.last_working_date, er.last_working_day) as effective_lwd')
            )
            ->get();

        $out = [];
        foreach ($rows as $r) {
            if (empty($r->effective_lwd)) continue;
            $lwd = (string) $r->effective_lwd;
            if ($lwd >= $periodStart && $lwd <= $periodEnd) {
                $out[(int) $r->employee_id] = 'settled_in_period';
            } elseif ($lwd < $periodStart) {
                $out[(int) $r->employee_id] = 'settled_before';
            }
            // LWD > periodEnd → not yet settled vs. this period → leave unset
        }
        return $out;
    }

    public static function isFinanceDepartment($deptId, $resortId = null)
    {
        $dept = self::resortScopedDepartment($deptId, $resortId);
        return $dept ? self::isFinanceName($dept->name, $dept->short_name, $dept->code) : false;
    }

    /**
     * Finance aliases: exactly finance/accounting/accounts/account/acc/fin, or any value containing finance,
     * accounting or accounts ("Finance & Accounting"). A Finance department's HOD/EXCOM gets payroll, so the
     * ResortDepartment hook lets only the HR head / master admin give a department such a name.
     */
    public static function isFinanceName(...$values): bool
    {
        foreach ($values as $v) {
            $val = self::foldDeptName($v);
            if ($val === '') continue;
            if (in_array($val, ['finance', 'accounting', 'accounts', 'account', 'acc', 'fin'], true)) return true;
            foreach (['finance', 'accounting', 'accounts'] as $needle) {
                if (str_contains($val, $needle)) return true;
            }
        }
        return false;
    }

    /**
     * True when the given department id refers to the Security department.
     * Mirrors isFinanceDepartment/isHRDepartment's alias-matching approach.
     * Used to grant Security department employees (any rank) Island Pass
     * Manifest access — see BoardingPassController::userCanManageManifests().
     */
    public static function isSecurityDepartment($deptId)
    {
        if (!$deptId) return false;

        $dept = \App\Models\ResortDepartment::find($deptId);
        if (!$dept) return false;

        return self::isSecurityName($dept->name, $dept->short_name, $dept->code);
    }

    /** Security aliases: exactly 'security' / 'sec', or containing 'security' ("sec" alone not, so "Secretary" is not). */
    public static function isSecurityName(...$values): bool
    {
        foreach ($values as $v) {
            $val = self::foldDeptName($v);
            if ($val !== '' && (in_array($val, ['security', 'sec'], true) || str_contains($val, 'security'))) return true;
        }
        return false;
    }

    /**
     * Mirrors isLDDepartment/isSecurityDepartment's alias-matching approach.
     * Real resort data has this under several names ("Engineering",
     * "Engineering Maintenance", "ENGINEERING") and codes ("Eng", "EM") —
     * matched here for the mobile module_access.engineering_hod_xcom/
     * engineering_employee payload fields.
     */
    public static function isEngineeringDepartment($deptId, $resortId = null)
    {
        $dept = self::resortScopedDepartment($deptId, $resortId);
        return $dept ? self::isEngineeringName($dept->name, $dept->short_name, $dept->code) : false;
    }

    /** The resort's Engineering department ids (same alias rule as isEngineeringDepartment). */
    public static function engineeringDepartmentIds($resortId): array
    {
        return \App\Models\ResortDepartment::where('resort_id', $resortId)->get(['id', 'name', 'short_name', 'code'])
            ->filter(fn ($d) => self::isEngineeringName($d->name, $d->short_name, $d->code))
            ->pluck('id')->map(fn ($v) => (int) $v)->values()->all();
    }

    /**
     * Accommodation rule 1: the Engineering head who receives approved repair jobs = Active EXCOM / HOD (rank 1 / 2)
     * of the Engineering department, found automatically (no special rank). Legacy rank 11 (EDHOD) still counts.
     */
    public static function engineeringHeadIds($resortId): array
    {
        $deptIds = self::engineeringDepartmentIds($resortId);
        return \App\Models\Employee::where('resort_id', $resortId)->where('status', 'Active')
            ->where(fn ($q) => $q->where('rank', 11)->when($deptIds, fn ($w) => $w->orWhere(fn ($x) => $x->whereIn('Dept_id', $deptIds)->whereIn('rank', [1, 2]))))
            ->orderBy('rank')->orderBy('id')
            ->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /** Accommodation M5: an engineer a repair may be given to = an Active employee of the resort's Engineering department. */
    public static function isEngineeringStaff($resortId, $employeeId): bool
    {
        $deptIds = self::engineeringDepartmentIds($resortId);
        return $deptIds && \App\Models\Employee::where('resort_id', $resortId)->where('id', $employeeId)
            ->where('status', 'Active')->whereIn('Dept_id', $deptIds)->exists();
    }

    /**
     * Accommodation rule 8 / M6: an employee who leaves (Inactive / Terminated) gives back open work. Open housekeeping
     * tasks go back to Pending with no worker and the Housekeeping head is told; open repairs (Assigned / In-Progress)
     * go back to the Engineering head (status Open) who re-assigns them. Never throws.
     */
    public static function returnOpenWorkOfLeaver(Employee $employee): void
    {
        try {
            $rid = $employee->resort_id;
            $hk = \App\Models\HousekeepingRequest::where('resort_id', $rid)->where('assigned_to_employee_id', $employee->id)
                ->whereIn('status', ['Pending', 'Accepted', 'In-Progress', 'Not Completed'])->get();
            foreach ($hk as $task) {
                $task->update(['assigned_to_employee_id' => null, 'status' => 'Pending']);
            }
            $heads = self::engineeringHeadIds($rid);
            $repairs = \App\Models\MaintanaceRequest::where('resort_id', $rid)->where('Assigned_To', $employee->id)
                ->whereIn('Status', ['Open', 'Assigned', 'In-Progress'])->get();   // Open = held by a departing Engineering head
            foreach ($repairs as $r) {
                $r->update(['Status' => 'Open', 'Assigned_To' => $heads[0] ?? null]);
            }
            $name = $employee->resortAdmin->full_name ?? ('Employee #' . $employee->Emp_id);
            if ($hk->isNotEmpty()) {
                self::notifyEmployees($rid, self::getResortHousekeepingHodXcomEmployeeIds($rid), 'Housekeeping tasks returned',
                    "{$name} has left; {$hk->count()} open housekeeping task(s) are back with you to reassign.", 'Housekeeping Request', $hk->first()->id);
            }
            if ($repairs->isNotEmpty()) {
                self::notifyEmployees($rid, $heads, 'Maintenance jobs returned',
                    "{$name} has left; {$repairs->count()} open repair(s) are back with you to reassign.", 'Accommodation', $repairs->first()->id);
            }
        } catch (\Throwable $e) {
            \Log::warning("returnOpenWorkOfLeaver failed for emp #{$employee->id}: " . $e->getMessage());
        }
    }

    /**
     * Engineering aliases: exactly 'engineering' / 'eng' / 'em', or any value containing 'engineering'. Since
     * Engineering leaders see the maintenance calendar (M6), the ResortDepartment hook lets only the HR head /
     * master admin give a department such a name.
     */
    public static function isEngineeringName(...$values): bool
    {
        foreach ($values as $v) {
            $val = self::foldDeptName($v);
            if ($val !== '' && (in_array($val, ['engineering', 'eng', 'em'], true) || str_contains($val, 'engineering'))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Mirrors isLDDepartment/isSecurityDepartment's alias-matching approach.
     * Used for the mobile module_access.housekeeping_hod_xcom/
     * housekeeping_employee payload fields.
     */
    public static function isHousekeepingDepartment($deptId)
    {
        if (!$deptId) return false;

        $dept = \App\Models\ResortDepartment::find($deptId);
        if (!$dept) return false;

        $name  = strtolower(trim($dept->name ?? ''));
        $short = strtolower(trim($dept->short_name ?? ''));
        $code  = strtolower(trim($dept->code ?? ''));

        $aliases = ['housekeeping', 'hk'];
        $matches = function ($val) use ($aliases) {
            if ($val === '') return false;
            if (in_array($val, $aliases, true)) return true;
            if (strpos($val, 'housekeeping') !== false) return true;
            return false;
        };
        return $matches($name) || $matches($short) || $matches($code);
    }

    /**
     * Active employees in the resort's Housekeeping department who are HOD
     * or EXCOM (rank 1/2) — same access boundary buildModuleAccessPayload()
     * already computes as module_access.housekeeping_hod_xcom. Used to
     * notify the Housekeeping HOD/XCOM when HR raises a housekeeping
     * request, mirroring getResortFinanceEmployeeIds/
     * getResortSecurityEmployeeIds's department-scoped shape.
     */
    /**
     * True for a Housekeeping-department HOD/EXCOM. Housekeeping work
     * (schedules, requests) is *their* queue regardless of which
     * department the guest employee belongs to — scoping their list by the
     * requester's department (getScopedDepartmentIds) hid every request from
     * them unless the request happened to be for a Housekeeping employee.
     */
    public static function isHousekeepingHodXcom($employee): bool
    {
        return $employee
            && in_array((int) $employee->rank, [1, 2], true)
            && self::isHousekeepingDepartment($employee->Dept_id ?? null);
    }

    /**
     * A-04: generic version of getResortHousekeepingHodXcomEmployeeIds()
     * above — the HOD/EXCOM (rank 1/2) of a GIVEN department, not a
     * hardcoded one. Used to route a geofence-review notification to the
     * flagged employee's own department leadership.
     */
    public static function getDepartmentHodExcomEmployeeIds($resortId, $deptId)
    {
        if (!$deptId) {
            return [];
        }

        return \App\Models\Employee::where('resort_id', $resortId)
            ->where('Dept_id', $deptId)
            ->whereIn('rank', [1, 2])
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', 'Active')->orWhere('status', 'Probationary');
            })
            ->pluck('id')
            ->map(fn($v) => (int) $v)
            ->all();
    }

    /**
     * A-04 (decided 2026-09-27): a punch outside the assigned geofence is
     * allowed (never blocks check-in/out — GPS from a phone can be faked,
     * so this is a signal, not proof) but flagged for the employee's own
     * HOD/EXCOM (or HR, if the department has none) to confirm or reject.
     * Shared by manualCheckIn()/manualCheckOut() — both compute a fresh
     * geofence check per punch, so either can flag the same attendance day.
     * ponytail: always re-flags to 'pending' on a new out-of-zone punch,
     * even if a prior punch that day was already reviewed — re-review on
     * every new breach is the safer default; a "don't re-flag an already-
     * confirmed day" carve-out can be added if that turns out too noisy.
     */
    public static function flagGeofenceReviewIfNeeded($parentAttendance, $resortId, $employee, $withinGeofence)
    {
        if ($withinGeofence !== false || !$parentAttendance) {
            return;
        }

        $parentAttendance->geofence_review_status = 'pending';
        $parentAttendance->geofence_reviewed_by = null;
        $parentAttendance->save();

        $reviewerIds = self::getDepartmentHodExcomEmployeeIds($resortId, $employee->Dept_id ?? null);
        if (empty($reviewerIds)) {
            $reviewerIds = self::getResortHrEmployeeIds($resortId);
        }
        if (empty($reviewerIds)) {
            return;
        }

        $employeeName = trim(($employee->first_name ?? '') . ' ' . ($employee->last_name ?? '')) ?: 'An employee';
        self::notifyEmployees(
            $resortId,
            $reviewerIds,
            'Attendance Outside Geofence — Review Needed',
            $employeeName . '\'s attendance for ' . ($parentAttendance->date ?? 'today') . ' was punched outside the assigned zone and needs your confirmation.',
            'Attendance',
            $parentAttendance->id,
            'geofence-review'
        );
    }

    public static function getResortHousekeepingHodXcomEmployeeIds($resortId)
    {
        $hkDeptIds = \App\Models\ResortDepartment::where('resort_id', $resortId)
            ->pluck('id')
            ->filter(fn($id) => self::isHousekeepingDepartment($id))
            ->all();

        if (empty($hkDeptIds)) {
            return [];
        }

        return \App\Models\Employee::where('resort_id', $resortId)
            ->whereIn('Dept_id', $hkDeptIds)
            ->whereIn('rank', [1, 2])
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', 'Active')->orWhere('status', 'Probationary');
            })
            ->pluck('id')
            ->map(fn($v) => (int) $v)
            ->all();
    }

    /**
     * True for an active Housekeeping-department employee who is NOT
     * HOD/EXCOM (rank 1/2) — the "Line Worker" a housekeeping task should
     * actually be assignable to. HousekeepingRequestController@assign()
     * previously only checked isHousekeepingDepartment(), so a Housekeeping
     * HOD/EXCOM could be picked as the cleaner themselves (Trello: "Verify
     * recipient mapping ... not HOD/XCOM or unrelated employees").
     */
    public static function isHousekeepingLineWorker($employee): bool
    {
        return $employee
            && !in_array((int) $employee->rank, [1, 2], true)
            && self::isHousekeepingDepartment($employee->Dept_id ?? null)
            && in_array($employee->status, [null, 'Active', 'Probationary'], true);
    }

    /**
     * Active Housekeeping-department employees eligible to be assigned a
     * cleaning task (i.e. NOT the HOD/EXCOM) — same eligible-assignee set
     * isHousekeepingLineWorker() checks a single employee against, as a
     * list for populating an "Assign to" dropdown.
     */
    public static function getResortHousekeepingLineWorkers($resortId)
    {
        $hkDeptIds = \App\Models\ResortDepartment::where('resort_id', $resortId)
            ->pluck('id')
            ->filter(fn($id) => self::isHousekeepingDepartment($id))
            ->all();

        if (empty($hkDeptIds)) {
            return collect();
        }

        return \App\Models\Employee::with('resortAdmin')
            ->where('resort_id', $resortId)
            ->whereIn('Dept_id', $hkDeptIds)
            ->whereNotIn('rank', [1, 2])
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', 'Active')->orWhere('status', 'Probationary');
            })
            ->get();
    }

    /**
     * sos_history.status drifted across 3 migrations (Drill-active renamed
     * Drill-Active; Under-Control/Drill-Under-Control added then dropped
     * again) and several call sites were written against an earlier version
     * of this list and never updated. Single source of truth going forward
     * — don't hardcode a status list at a new call site, use these.
     *
     * Drill and Real are deliberately grouped together here per product:
     * "Drill and Real SOS are meant to behave identically everywhere except
     * reporting" — only SosReportController should ever split them apart.
     */
    public static function sosOpenStatuses(): array
    {
        return ['Active', 'Drill-Active', 'Real-Active', 'In-Progress'];
    }

    /**
     * The live SOS of a resort (SOS rule 3, audit H1): approved and still open. A Pending (not yet
     * approved) alert no longer blocks anything. Newest first so a stale older row can never shadow
     * the current one.
     */
    public static function activeSosForResort($resortId, bool $lock = false)
    {
        $q = \App\Models\SOSHistoryModel::where('resort_id', $resortId)
            ->whereIn('status', self::sosOpenStatuses())
            ->whereNotNull('sos_approved_by')
            ->orderByDesc('id');
        return ($lock ? $q->lockForUpdate() : $q)->first();
    }

    public static function sosClosedStatuses(): array
    {
        return ['Completed', 'Rejected', 'Drill-Completed', 'Drill-Rejected'];
    }

    /**
     * True if this resort admin (Employee::Admin_Parent_id, NOT
     * employees.id — see Employee::sosTeams()'s own comment on this exact
     * gotcha) is an active member of any SOS response team for this
     * resort. Used for module_access.sos_response_team — operational SOS
     * access is assignment-based, not derivable from rank/department.
     */
    public static function isSOSResponseTeamMember($resortId, $resortAdminId)
    {
        if (!$resortAdminId) return false;

        return \App\Models\SOSTeamMemeberModel::where('resort_id', $resortId)
            ->where('emp_id', $resortAdminId)
            ->exists();
    }

    /**
     * Builds the mobile module_access payload (Wisdom AI mobile access
     * architecture: rank + department alone can't be guessed correctly for
     * HR-assigned roles like Clinic Manager, SOS response team, L&D
     * Manager, or Security Officer/Manager — those need an explicit,
     * server-computed signal). Returns the exact shape requested for
     * ProfileController::getProfile()'s employee object:
     *   ['department' => [...], 'access_groups' => [...],
     *    'module_access' => [...], 'flat' => ['is_clinic_manager' => ..., ...]]
     *
     * $employee must have its 'position' and 'department' relations
     * already loaded (or loadable) — no new eager loads triggered here for
     * ones already available on the caller's model.
     */
    public static function buildModuleAccessPayload($resortAdmin, $employee)
    {
        $isMasterAdmin = (int) ($resortAdmin->is_master_admin ?? 0) === 1;
        $rank          = (int) ($employee->rank ?? 0);
        $deptId        = $employee->Dept_id ?? null;
        $positionTitle = optional(optional($employee)->position)->position_title;

        $isHodOrExcom = in_array($rank, [1, 2], true);

        // rank 12 = CLINIC_STAFF (config('settings.Position_Rank')) — same
        // check as EnsureClinicManagerAccess middleware.
        $isClinicManager = $isMasterAdmin || $rank === 12;

        $isSosResponseTeam = $isMasterAdmin
            || self::isSOSResponseTeamMember($employee->resort_id ?? null, $resortAdmin->id ?? null);

        // Same position-title check as EnsureLDManagerAccess middleware.
        $ldManagerTitles = self::ldLeadershipTitles();
        $isLdManager = $isMasterAdmin
            || in_array($positionTitle, $ldManagerTitles, true)
            || self::isLDDepartment($deptId);

        // Same position-title check as EnsureSOSSecurityManagerAccess middleware.
        // SOS audit C2: named approvers / HR head (Common::isSosApprover), not the exact job title.
        $isSecurityManager = $isMasterAdmin || self::isSosApprover($resortAdmin);
        // Broader — any Security department employee (matches
        // EnsureSOSSecurityStaffAccess's existing gate).
        $isSecurityOfficer = $isMasterAdmin || self::isSecurityDepartment($deptId);

        $isEngineeringDept = self::isEngineeringDepartment($deptId);
        // rank 11 = EDHOD (Engineering Department Head) — a distinct rank
        // code that exists specifically for this role regardless of
        // whether Dept_id also resolves as Engineering.
        $isEngineeringHodXcom = ($isEngineeringDept && $isHodOrExcom) || $rank === 11;
        $isEngineeringEmployee = $isEngineeringDept && !$isEngineeringHodXcom;

        $isHousekeepingDept = self::isHousekeepingDepartment($deptId);
        $isHousekeepingHodXcom = $isHousekeepingDept && $isHodOrExcom;
        $isHousekeepingEmployee = $isHousekeepingDept && !$isHousekeepingHodXcom;

        $moduleAccess = [
            'clinic_manager'        => $isClinicManager,
            'sos_response_team'     => $isSosResponseTeam,
            'ld_manager'            => $isLdManager,
            'security_manager'      => $isSecurityManager,
            'security_officer'      => $isSecurityOfficer,
            'engineering_hod_xcom'  => $isEngineeringHodXcom,
            'engineering_employee'  => $isEngineeringEmployee,
            'housekeeping_hod_xcom' => $isHousekeepingHodXcom,
            'housekeeping_employee' => $isHousekeepingEmployee,
        ];

        $accessGroups = ['everyone'];
        if ($isHodOrExcom) {
            $accessGroups[] = 'department_hod_xcom';
        }
        foreach ($moduleAccess as $group => $granted) {
            if ($granted) {
                $accessGroups[] = $group;
            }
        }

        $department = null;
        $dept = $employee->department ?? null;
        if ($dept) {
            $department = [
                'id'   => $dept->id,
                'name' => $dept->name,
                'code' => $dept->code,
                'slug' => $dept->slug,
            ];
        }

        return [
            'department'     => $department,
            'access_groups'  => $accessGroups,
            'module_access'  => $moduleAccess,
            'flat'           => [
                'is_clinic_manager'         => $isClinicManager,
                'is_sos_response_team'      => $isSosResponseTeam,
                'sos_team_member'           => $isSosResponseTeam,
                'is_ld_manager'             => $isLdManager,
                'is_security_manager'       => $isSecurityManager,
                'is_security_officer'       => $isSecurityOfficer,
                'is_engineering_hod'        => $isEngineeringHodXcom,
                'is_engineering_employee'   => $isEngineeringEmployee,
                'is_housekeeping_hod'       => $isHousekeepingHodXcom,
                'is_housekeeping_employee'  => $isHousekeepingEmployee,
            ],
        ];
    }

    /**
     * True if the logged-in resort user has unrestricted access to all departments
     * (Super admin, master admin, GM, or anyone in the HR department).
     *
     * Pass $employee explicitly for mobile/API-guard callers — the web
     * resort-admin session this defaults to is never authenticated there,
     * so every API controller would otherwise silently get "false" (see
     * getScopedDepartmentIds() below for the matching mobile check).
     */
    public static function hasFullDataAccess($employee = null)
    {
        if ($employee === null) {
            $user = \Auth::guard('resort-admin')->user();
            if (!$user) return false;

            // Explicit admin types — always full access regardless of employee link.
            if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) {
                return true;
            }

            $emp = $user->GetEmployee ?? null;
        } else {
            $emp = $employee;
        }

        // Beyond that, an employee record is required. Without one we can't
        // verify rank or department, so default to RESTRICTED (not permissive).
        if (!$emp) return false;

        $rank = (int) $emp->rank;

        // GM (8) and HR (rank 3, HR-dept HOD/EXCOM, designated HR position)
        if ($rank === 8 || self::isHR($emp)) return true;

        // L&D Managers (rank 4 / MGR with a learning-leadership position title)
        // need resort-wide visibility for training/attendance/schedule modules.
        $positionTitle = optional($emp->position)->position_title;
        $ldManagerTitles = self::ldLeadershipTitles();
        if (in_array($positionTitle, $ldManagerTitles, true)) {
            return true;
        }

        return false;
    }

    /**
     * Payroll access gate (security audit P-01, product decision 2026-09-26):
     * HR department, Finance department, or master admin only. Deliberately
     * narrower than hasFullDataAccess() — that one also admits the GM and
     * L&D managers, both explicitly excluded from payroll. The GM keeps
     * approval-only access through the existing per-step checks in
     * PayrollController::approvePayroll / PayslipController::approveFinalSettlement /
     * AdvanceSalaryController::updateStatus — this gate does not sit in front
     * of those, only in front of browsing/editing payroll data.
     */
    public static function canAccessPayroll($employee = null): bool
    {
        if ($employee === null) {
            $user = \Auth::guard('resort-admin')->user();
            if (!$user) return false;

            if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) {
                return true;
            }

            $employee = $user->GetEmployee ?? null;
        }

        if (!$employee) return false;

        if (self::isHR($employee)) return true;

        return self::isHRDepartment($employee->Dept_id ?? null)
            || self::isFinanceDepartment($employee->Dept_id ?? null);
    }

    /**
     * Visa module access gate (security audit V-02, product decision
     * 2026-09-26): HR full, Finance money+read, GM read-only. Was
     * completely ungated — any portal user could open expat passport/
     * visa/work-permit data and run visa payments/deposits/wallet transfers.
     */
    public static function canAccessVisa($employee = null): bool
    {
        if ($employee === null) {
            $user = \Auth::guard('resort-admin')->user();
            if (!$user) return false;
            if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) {
                return true;
            }
            $employee = $user->GetEmployee ?? null;
        }
        if (!$employee) return false;

        if (self::isHR($employee)) return true; // HR
        if ((int) $employee->rank === 8) return true; // GM (read-only, enforced by canWriteVisa)

        return self::isFinanceDepartment($employee->Dept_id ?? null); // Finance
    }

    /**
     * Island Pass approval chain (security audit L-06), order of insertion
     * SM, HR, HOD (executed HOD -> HR -> SM by id). The applicant is never
     * their own approver: SM/HR skip to the next eligible holder, HOD falls
     * back to reporting_to. Returns ['flow' => Collection, 'blocked' => ?string];
     * 'blocked' is set when the applicant is the ONLY holder of the SM/HR
     * role, so no non-self approver exists for that step (callers reject
     * the request rather than create a self-approvable stage).
     */
    public static function buildIslandPassApprovalChain($resortId, $applicant): array
    {
        $flow = collect();
        $blocked = null;

        $smPositionIds = \App\Models\ResortPosition::where('resort_id', $resortId)
            ->whereIn('position_title', ['Security Manager', 'SM'])->pluck('id');
        $steps = [
            ['SM', 'Security Manager', \App\Models\Employee::whereIn('Position_id', $smPositionIds)->where('resort_id', $resortId)],
            ['HR', 'HR', \App\Models\Employee::whereIn('id', self::getResortHrEmployeeIds($resortId))],
        ];
        foreach ($steps as [$role, $label, $query]) {
            $holders = $query->where('status', 'Active')->select('id', 'rank')->orderBy('id')->get();
            $approver = $holders->firstWhere(fn($e) => (int) $e->id !== (int) $applicant->id);
            if ($approver && $flow->contains('id', $approver->id)) {
                continue; // rule 13: one person holding two steps approves once
            }
            if ($approver) {
                $approver->approver_role = $role;
                $flow->push($approver);
            } elseif ($holders->isNotEmpty()) {
                $blocked = "You cannot request an Island Pass because you are the only {$label} and cannot approve your own request.";
            }
        }

        $hod = self::FindResortHODDepartment($resortId, $applicant->Dept_id);
        if ($hod && (int) $hod->id === (int) $applicant->id) {
            $hod = $applicant->reporting_to
                ? \App\Models\Employee::select('id', 'rank')->where('id', $applicant->reporting_to)
                    ->where('resort_id', $resortId)->where('status', 'Active')->first()
                : null;
        }
        if ($hod && !$flow->contains('id', $hod->id)) { // rule 13: already a step (SM / HR) => approves once
            $hod->approver_role = 'HOD';
            $flow->push($hod);
        }

        return ['flow' => $flow, 'blocked' => $blocked];
    }

    /**
     * Shared single-record read gate for a leave / island pass (security audit
     * L-01). $record needs ->emp_id (or ->employee_id) and ->resort_id; $approverTable/$approverFk
     * name the approval-chain table that holds approver_id for it.
     * Allowed: same resort AND (applicant | anyone in the approval chain |
     * HR/GM full access | HOD/EXCOM/MGR whose scoped depts include the
     * applicant's | island pass only: Security Manager).
     */
    private static function canViewRequestRecord($record, $employee, string $approverTable, string $approverFk, bool $allowSecurity = false): bool
    {
        if (!$record || !$employee) return false;
        $record->emp_id = $record->emp_id ?? $record->employee_id ?? null; // island pass uses employee_id
        if ((int) $record->resort_id !== (int) $employee->resort_id) return false;
        if ((int) $record->emp_id === (int) $employee->id) return true;

        if (\DB::table($approverTable)->where($approverFk, $record->id)->where('approver_id', $employee->id)->exists()) {
            return true;
        }
        if (self::hasFullDataAccess($employee)) return true;
        if ($allowSecurity && optional($employee->position)->position_title === 'Security Manager') return true;

        if (in_array((int) $employee->rank, [1, 2, 4], true)) {
            $deptId = \DB::table('employees')->where('id', $record->emp_id)->where('resort_id', $record->resort_id)->value('Dept_id');
            $scoped = self::getScopedDepartmentIds($employee);
            return $deptId !== null && ($scoped === null || in_array((int) $deptId, array_map('intval', $scoped), true));
        }
        return false;
    }

    public static function canViewLeave($leave, $employee): bool
    {
        return self::canViewRequestRecord($leave, $employee, 'employees_leaves_status', 'leave_request_id');
    }

    /** Person-level variant for leave-history endpoints that take an employee id, not a leave id. */
    public static function canViewEmployeeLeaves($empId, $employee): bool
    {
        if (!$employee) return false;
        $reportingTo = \DB::table('employees')->where('id', $empId)->where('resort_id', $employee->resort_id)->value('reporting_to');
        if ((int) $reportingTo === (int) $employee->id) return true;
        return self::canViewRequestRecord((object) ['id' => 0, 'emp_id' => $empId, 'resort_id' => $employee->resort_id], $employee, 'employees_leaves_status', 'leave_request_id');
    }

    public static function canViewIslandPass($pass, $employee): bool
    {
        return self::canViewRequestRecord($pass, $employee, 'employee_travel_pass_status', 'travel_pass_id', true);
    }

    /**
     * People-record write gate (security audit PE-01, decided HR-only):
     * HR (rank 3) or HR-department HOD/EXCOM, plus master admin/super.
     * Deliberately narrower than hasFullDataAccess() — GM and L&D managers
     * get read access elsewhere but not employee-record edits.
     */
    public static function canManageEmployeeRecords($employee = null): bool
    {
        if ($employee === null) {
            $user = \Auth::guard('resort-admin')->user();
            if (!$user) return false;
            if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) {
                return true;
            }
            $employee = $user->GetEmployee ?? null;
        }
        if (!$employee) return false;

        return self::isHR($employee);
    }

    /**
     * Visa write gate — HR or Finance only. GM has canAccessVisa() (read)
     * but never this, per the decided "GM read-only" split.
     */
    public static function canWriteVisa($employee = null): bool
    {
        if ($employee === null) {
            $user = \Auth::guard('resort-admin')->user();
            if (!$user) return false;
            if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) {
                return true;
            }
            $employee = $user->GetEmployee ?? null;
        }
        if (!$employee) return false;

        if (self::isHR($employee)) return true; // HR

        // Finance: only its EXCOM (1) / HOD (2) move visa money; other Finance
        // staff read only (Visa audit H2, rule 1). Was every Finance member.
        return in_array((int) $employee->rank, [1, 2], true)
            && self::isFinanceDepartment($employee->Dept_id ?? null);
    }

    /**
     * Accommodation settings/write gate (security audit AC-03, product
     * decision): HR only — no separate Accommodation-manager role exists.
     * Engineering HOD keeps their own existing app-side rank guard for
     * assigning/completing maintenance jobs (untouched by this gate).
     * HOD/EXCOM and GM are view-only for this module; everyone else is
     * restricted to their own room/requests — neither gets this gate.
     */
    public static function canWriteAccommodation($employee = null): bool
    {
        if ($employee === null) {
            $user = \Auth::guard('resort-admin')->user();
            if (!$user) return false;
            if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) {
                return true;
            }
            $employee = $user->GetEmployee ?? null;
        }
        // Was "rank === 3" only — matched nobody (an HR Director is rank 1), so every HR user was refused.
        return self::isHR($employee);
    }

    /**
     * W1-A / W2-D (round 4): the one rule for which maintenance requests a portal user may see, shared by every
     * list and the detail pages. HR department / rank 3 / GM / Engineering EXCOM-HOD-MGR (rank 11) / master admin:
     * all. Anyone else: requests they raised or
     * are assigned, requests assigned to someone in their reporting line, and for an HOD/EXCOM
     * (rank 1/2) requests raised by someone in their scoped departments.
     */
    public static function scopeMaintenanceRequestsForViewer($query, $me = null)
    {
        if ($me === null) {   // the logged-in portal user; the mobile app passes its employee
            $user = \Auth::guard('resort-admin')->user();
            if (!$user) return $query->whereRaw('1 = 0');
            if (($user->type ?? null) === 'super' || (int) ($user->is_master_admin ?? 0) === 1) return $query;
            $me = $user->GetEmployee;
            if (!$me) return $query->whereRaw('1 = 0');
        }
        if (self::isHRDepartment($me->Dept_id, $me->resort_id) || in_array((int) $me->rank, [3, 8, 11], true)) return $query;
        // Engineering EXCOM/HOD/Manager action every request (same people as the maintenance calendar, M6).
        if (in_array((int) $me->rank, [1, 2, 4], true) && self::isEngineeringDepartment($me->Dept_id, $me->resort_id)) return $query;

        $team = array_values(array_map('intval', (array) self::getSubordinates($me->id)));
        $deptScope = in_array((int) $me->rank, [1, 2], true) ? self::getScopedDepartmentIds($me) : [];
        if ($deptScope === null) return $query;
        return $query->where(function ($q) use ($me, $team, $deptScope) {
            $q->where('maintanace_requests.Raised_By', $me->id)
              ->orWhere('maintanace_requests.Assigned_To', $me->id);
            if ($team) {   // assigned to someone in their reporting line (what the HOD task lists show)
                $q->orWhereIn('maintanace_requests.Assigned_To', $team);
            }
            if ($deptScope) {
                $q->orWhereIn('maintanace_requests.Raised_By',
                    Employee::select('id')->where('resort_id', $me->resort_id)->whereIn('Dept_id', $deptScope));
            }
        });
    }

    /**
     * Disciplinary access gate (security audit D-04, product decision
     * 2026-09-27): HR full access (settings, create, edit, close, reports);
     * GM read-only on cases/reports, never settings — canAccessDisciplinary()
     * alone does not admit GM, unlike hasFullDataAccess(). HOD/EXCOM and
     * committee-member visibility is case-specific (own department, own
     * committee) and is checked per-row in DisciplinaryController, not here.
     * Was completely ungated — resort_id scoping only, any portal user of
     * any rank could open/create/close any case and edit every setting.
     */
    public static function isDisciplinaryHR($employee = null): bool
    {
        if ($employee === null) {
            $user = \Auth::guard('resort-admin')->user();
            if (!$user) return false;
            if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) {
                return true;
            }
            $employee = $user->GetEmployee ?? null;
        }
        if (!$employee) return false;

        return self::isHR($employee);
    }

    /**
     * GM read-only slice of Disciplinary access — reports and any case,
     * view only. Deliberately excludes master admin/HR (they already pass
     * isDisciplinaryHR()) so callers can tell the two apart.
     */
    public static function isDisciplinaryGM($employee = null): bool
    {
        if ($employee === null) {
            $user = \Auth::guard('resort-admin')->user();
            if (!$user) return false;
            if ($user->is_master_admin ?? 0) return false;
            $employee = $user->GetEmployee ?? null;
        }
        if (!$employee) return false;

        return (int) $employee->rank === 8;
    }

    /**
     * Manning & Budgeting access tiers (security audit W-03, product
     * decision 2026-09-26):
     *   - 'full'           HR / Finance / master admin — view all
     *                       departments, edit, configure costs, export.
     *   - 'approve'        GM — read-only consolidated view + approval
     *                       (see W-02's approveBudget/approveAllDepartmentBudgets).
     *   - 'own_department' HOD/EXCOM of any other department — their own
     *                       department's manning request/budget only.
     *   - 'none'           everyone else, including L&D managers.
     *
     * Deliberately not hasFullDataAccess()/getScopedDepartmentIds(): those
     * admit L&D managers into "full", which this decision excludes, and
     * give every ordinary employee their whole department rather than
     * "none". GM detection uses 'rank' (config('settings.eligibilty')'s
     * 8 => 'GM' label) — 'position' only matches when the department is
     * literally named "General Manager"/"GM", which real GM records aren't.
     */
    /**
     * Request Manning year lock (founder spec 2026-11-03): pressing it in year Y asks for year Y+1's
     * manning/budget; once the GM has approved Y+1's budget it stays closed until 1 Jan, when it moves
     * on to Y+2. "Approved" = the same test as BudgetController's Revise-Budget lock (any department).
     */
    public static function manningRequestLock($resortId): array
    {
        $year = now()->year + 1;
        $locked = DB::table('manning_responses as mr')->where('mr.resort_id', $resortId)->where('mr.year', $year)
            ->where(fn ($q) => $q->whereIn('mr.budget_process_status', ['Approved', 'Completed', 'GM_Approved'])
                ->orWhereExists(fn ($s) => $s->from('budget_statuses as bs')->whereColumn('bs.Budget_id', 'mr.id')
                    ->where('bs.resort_id', $resortId)->whereIn('bs.status', ['Approved', 'Completed'])))
            ->exists();

        return ['year' => $year, 'locked' => $locked,
            'message' => $locked ? "The {$year} budget has already been approved. You cannot request again." : null];
    }

    /** Stages that mean the GM has approved a department budget (same set as manningRequestLock / BudgetController). */
    const BUDGET_APPROVED_STAGES = ['Approved', 'Completed', 'GM_Approved'];

    /**
     * Workforce planning audit C1 (rule 1): an approved department budget is locked — figures, totals, headcount and
     * resubmission are refused until the GM reopens it (ReviseBudget by the GM, with a reason). Pass the
     * manning_responses id, or department + year (+ employment type).
     */
    public static function budgetIsLocked($resortId, $budgetId = null, $deptId = null, $year = null, $employmentType = null): bool
    {
        if (!$budgetId && (!$deptId || !$year)) {
            return false;
        }
        return ManningResponse::where('resort_id', $resortId)
            ->when($budgetId, fn ($q) => $q->where('id', $budgetId))
            ->when(!$budgetId, fn ($q) => $q->where('dept_id', $deptId)->where('year', $year))
            ->when(!$budgetId && $employmentType, fn ($q) => $q->where('employment_type', $employmentType))
            ->whereIn('budget_process_status', self::BUDGET_APPROVED_STAGES)
            ->exists();
    }

    public static function budgetAccessLevel($employee = null): string
    {
        if ($employee === null) {
            $user = \Auth::guard('resort-admin')->user();
            if (!$user) return 'none';

            if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) {
                return 'full';
            }

            $employee = $user->GetEmployee ?? null;
        }

        if (!$employee) return 'none';

        if (self::canAccessPayroll($employee)) {
            return 'full';
        }

        $rankPosition = self::getEmployeeRankPosition($employee);

        if (($rankPosition['rank'] ?? null) === 'GM') {
            return 'approve';
        }

        if (in_array($rankPosition['rank'] ?? null, ['HOD', 'EXCOM'], true)) {
            return 'own_department';
        }

        return 'none';
    }

    /**
     * A-01/A-02/A-06 (Time & Attendance audit): who may approve/edit another
     * employee's attendance record (check-in/out, overtime approval,
     * rosters). A-06's decision text, received later than A-01/A-02 but
     * covering the whole T&A module, is explicit: "HR: ...attendance
     * corrections and overtime approval for anyone except themselves. GM:
     * view the whole resort; no settings, no edits. HOD/EXCOM/MGR: ...for
     * their own department only, never for themselves." Every caller of
     * this method (OT approval, attendance-history rewrite, duty rosters)
     * is a T&A write path the decision covers, so GM is excluded uniformly
     * — not just hasFullDataAccess()'s broader HR+GM bucket used before
     * A-06's text arrived. Never the target themselves, even if they hold
     * HOD/EXCOM rank in that department ("decided: never allowed", same
     * rule already applied for PE-07/L-06 self-approval).
     */
    public static function canManageAttendanceFor($targetEmployeeId, $callerEmployee = null): bool
    {
        if ($callerEmployee === null) {
            $user = \Auth::guard('resort-admin')->user();
            if (!$user) return false;

            if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) {
                return true;
            }

            $callerEmployee = $user->GetEmployee ?? null;
        }

        if (!$callerEmployee) return false;

        // Never self, regardless of rank.
        if ((int) $targetEmployeeId === (int) $callerEmployee->id) return false;

        if (self::isHR($callerEmployee)) return true;

        $rankPosition = self::getEmployeeRankPosition($callerEmployee);
        if (!in_array($rankPosition['rank'] ?? null, ['HOD', 'EXCOM'], true)) return false;

        $targetDeptId = \App\Models\Employee::where('id', $targetEmployeeId)->value('Dept_id');
        return $targetDeptId !== null && (int) $targetDeptId === (int) ($callerEmployee->Dept_id ?? 0);
    }

    /**
     * Strict "HR HOD only" check — used by the few admin tools that should be
     * locked down to the head of the HR department (e.g. KPI Config). Does NOT
     * include GM, HR XCOM, or generic rank-3 HR users.
     */
    public static function isHRHOD()
    {
        $user = \Auth::guard('resort-admin')->user();
        if (!$user) return false;

        $emp = $user->GetEmployee ?? null;
        if (!$emp) return false;

        return ((int) $emp->rank) === 2 && self::isHRDepartment($emp->Dept_id ?? null);
    }

    /**
     * Returns the department ids the logged-in resort user is allowed to see, or NULL
     * for unrestricted (all departments). Mirrors getPerformanceScopedEmpIds() but at
     * the department level — use it to filter department-keyed tables / dropdowns.
     *
     * Pass $employee explicitly for mobile/API-guard callers — see
     * hasFullDataAccess() above for why the resort-admin default can't work there.
     */
    public static function getScopedDepartmentIds($employee = null)
    {
        if (self::hasFullDataAccess($employee)) return null;

        if ($employee === null) {
            $user = \Auth::guard('resort-admin')->user();
            if (!$user) return [];
            $employee = $user->GetEmployee ?? null;
        }

        if (!$employee || !$employee->Dept_id) return [];

        return [(int) $employee->Dept_id];
    }

    /**
     * R-01 (Reports security audit): report-builder/predefined-report access
     * gate, keyed by the 'access' tag on a config/report_fields.php entity
     * (or passed directly by a predefined report controller). Returns:
     *   null  => unrestricted — may run/see the whole resort's data
     *   array => allowed department ids — narrow the query to these
     *   false => no report access to this data source at all
     *
     * Reuses each module's already-decided access rule instead of the
     * generic hasFullDataAccess()/getScopedDepartmentIds() baseline, which
     * wrongly admitted e.g. L&D managers to Payroll reports and gave every
     * HOD their own department's data regardless of whether their
     * department should see that module's reports at all:
     *   - payroll: HR + Finance HOD/EXCOM only (R11-D1: canViewSalaryReportColumns()), whole
     *     resort (not narrowed to their own department — payroll isn't
     *     organised by the viewer's department). GM/HOD get no access.
     *   - visa: HR full, Finance (money + read), GM (read-only) — the same
     *     canAccessVisa() gate already decided for the module (V-02).
     *     Read-only is moot for a report (reports never write), so GM gets
     *     the same null as HR/Finance.
     *   - budget: same 'full'/'approve' tiers as budgetAccessLevel() (W-03)
     *     — HR/Finance/master admin and GM get whole-resort report access,
     *     an 'own_department' HOD/EXCOM gets none (that tier exists for the
     *     manning/budget screens, not reports).
     *   - grievance / disciplinary / incident: no case-level "assigned
     *     investigator" scope exists for these aggregate reports, so it's
     *     HR/GM/master-admin (hasFullDataAccess()) or nothing — matching
     *     what GrievanceReportController/IncidentReportController already
     *     enforce in their constructors.
     *   - everything else ('general', 'people', ...): no bespoke decision:
     *     falls back to the resort-wide baseline (CLAUDE.md invariant #5) —
     *     full for HR/GM/L&D/master admin, own department for HOD/EXCOM,
     *     none otherwise.
     */
    public static function canRunReport(string $access)
    {
        // R11-D1 (founder 2026-12-13): L&D leadership no longer gets resort-wide reports through
        // hasFullDataAccess() — whole resort is HR (isHR, incl. master admin) or the GM; anyone else their own
        // department. Grievance follows the grievance rule (W2-F).
        $emp = optional(\Auth::guard('resort-admin')->user())->GetEmployee;
        $wholeResort = self::isHR() || ($emp && (int) $emp->rank === 8);
        return match ($access) {
            'payroll' => self::canViewSalaryReportColumns() ? null : false,   // R11-D1: pay data = HR/Finance HOD/EXCOM
            'visa' => self::canAccessVisa() ? null : false,
            'budget' => in_array(self::budgetAccessLevel(), ['full', 'approve'], true) ? null : false,
            'grievance' => self::isGrievanceHR() ? null : false,
            'disciplinary', 'incident' => $wholeResort ? null : false,
            default => $wholeResort ? null : (($emp && $emp->Dept_id) ? [(int) $emp->Dept_id] : false),
        };
    }

    /**
     * Reports rule 8 / QA M5: record one report download (who, when, which report, filters, rows).
     * Shared by the custom builder and every predefined report. A logging failure never blocks the download.
     */
    public static function logReportExport(string $reportName, ?string $source, array $filters, string $format, int $rowCount): void
    {
        try {
            $user = \Auth::guard('resort-admin')->user();
            if (!$user || !\Illuminate\Support\Facades\Schema::hasTable('report_export_logs')) {
                return;
            }
            DB::table('report_export_logs')->insert([
                'resort_id'   => (int) $user->resort_id,
                'user_id'     => (int) $user->id,
                'report_name' => mb_substr($reportName, 0, 255),
                'source'      => $source ? mb_substr($source, 0, 191) : null,
                'filters'     => json_encode($filters, JSON_UNESCAPED_UNICODE),
                'format'      => mb_substr($format, 0, 10),
                'row_count'   => $rowCount,
                'ip'          => request()->ip(),
                'created_at'  => now(),
            ]);
        } catch (\Throwable $e) {
            \Log::warning('Report export log failed: ' . $e->getMessage());
        }
    }

    /** R11-D1 (founder 2026-12-13): salary report columns — HR or Finance department HOD/EXCOM, master admin. */
    public static function canViewSalaryReportColumns(): bool
    {
        $user = \Auth::guard('resort-admin')->user();
        if (!$user) return false;
        if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) return true;
        $emp = $user->GetEmployee;
        return $emp && in_array((int) $emp->rank, [1, 2], true)
            && (self::isHRDepartment($emp->Dept_id, $emp->resort_id) || self::isFinanceDepartment($emp->Dept_id, $emp->resort_id));
    }

    /** R11-D1: passport / personal-data report columns — HR department EXCOM, HOD or Manager, master admin. */
    public static function canViewPersonalReportColumns(): bool
    {
        $user = \Auth::guard('resort-admin')->user();
        if (!$user) return false;
        if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) return true;
        $emp = $user->GetEmployee;
        return $emp && in_array((int) $emp->rank, [1, 2, 4], true) && self::isHRDepartment($emp->Dept_id, $emp->resort_id);
    }

    /** R11-D1: a config/report_fields.php field tagged 'restrict' => 'salary'|'personal' needs that right. */
    public static function mayViewReportField(array $fieldDef): bool
    {
        return match ($fieldDef['restrict'] ?? null) {
            'salary'   => self::canViewSalaryReportColumns(),
            'personal' => self::canViewPersonalReportColumns(),
            default    => true,
        };
    }

    /**
     * R-04 item 3 (Reports security audit): strip PII/financial columns from
     * report data before it is sent to the external AI-insights service —
     * regardless of whether the viewer is entitled to see them on screen,
     * bank/passport numbers have no business leaving the system for a
     * narrative summary, and raw per-employee salary figures are withheld
     * from below-HR-level viewers (e.g. Finance, who can see payroll
     * reports on screen per canAccessPayroll() but aren't "HR-level" for
     * this stricter external-sharing rule). Matched by report column label
     * substring, case-insensitive. Returns [columns, rows] with the matched
     * columns removed from both; aggregate reports with no such columns are
     * returned unchanged.
     */
    public static function stripSensitiveReportColumnsForAi(array $columns, array $rows, $resortAdminUser = null): array
    {
        $user = $resortAdminUser ?? \Auth::guard('resort-admin')->user();
        $isHRLevel = $user && (
            ($user->type ?? null) === 'super'
            || ($user->is_master_admin ?? 0)
            || self::isHR($user->GetEmployee ?? null)
        );

        $patterns = ['passport', 'account number', 'account no', 'bank account', 'iban', 'swift'];
        if (!$isHRLevel) {
            $patterns = array_merge($patterns, ['salary', 'earnings', 'net pay', 'basic pay', 'kpi bonus', 'allowance', 'deduction']);
        }

        $drop = [];
        foreach ($columns as $label) {
            foreach ($patterns as $needle) {
                if (stripos((string) $label, $needle) !== false) { $drop[$label] = true; break; }
            }
        }
        if (empty($drop)) {
            return [$columns, $rows];
        }

        $columns = array_values(array_filter($columns, fn ($c) => !isset($drop[$c])));
        $rows = array_map(function ($row) use ($drop) {
            foreach (array_keys($drop) as $label) { unset($row[$label]); }
            return $row;
        }, $rows);

        return [$columns, $rows];
    }

    /**
     * Average number of days between an onboarding itinerary being created
     * (HR/L&D building the arrival logistics) and the employee's
     * arrival_date. Backs the "Average Time (days)" tile on both the HR and
     * L&D Manager mobile onboarding dashboards. Reads the raw
     * employee_itineraries.created_at column via the query builder (not the
     * Eloquent model) because EmployeeItineraries re-formats created_at into
     * a display string via an accessor — the raw DB column is a normal
     * datetime and parses safely.
     */
    public static function averageOnboardingLeadDays($resortId)
    {
        $rows = \DB::table('employee_itineraries')
            ->where('resort_id', $resortId)
            ->whereNotNull('arrival_date')
            ->get(['created_at', 'arrival_date']);

        if ($rows->isEmpty()) return 0;

        $totalDays = $rows->sum(function ($row) {
            return abs((int) \Carbon\Carbon::parse($row->created_at)->startOfDay()
                ->diffInDays(\Carbon\Carbon::parse($row->arrival_date)->startOfDay(), true));
        });

        return round($totalDays / $rows->count(), 1);
    }

    /**
     * Great-circle distance between two lat/long points, in meters. Free —
     * no external API call, just arithmetic. Used to check a punch-in/out
     * location against a circle geofence's center+radius.
     */
    public static function haversineDistanceMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadiusMeters = 6371000;
        $latDelta = deg2rad($lat2 - $lat1);
        $lngDelta = deg2rad($lng2 - $lng1);
        $a = sin($latDelta / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($lngDelta / 2) ** 2;
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
        return $earthRadiusMeters * $c;
    }

    /**
     * Ray-casting point-in-polygon check — also free, no external API call.
     * $point = ['lat' => .., 'lng' => ..]; $polygon = array of same-shaped points.
     */
    public static function pointInPolygon(array $point, array $polygon): bool
    {
        $inside = false;
        $count = count($polygon);
        for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
            $xi = (float) ($polygon[$i]['lng'] ?? $polygon[$i]['lat'] ?? 0);
            $yi = (float) ($polygon[$i]['lat'] ?? 0);
            $xj = (float) ($polygon[$j]['lng'] ?? $polygon[$j]['lat'] ?? 0);
            $yj = (float) ($polygon[$j]['lat'] ?? 0);
            $px = (float) ($point['lng'] ?? 0);
            $py = (float) ($point['lat'] ?? 0);

            $intersects = (($yi > $py) != ($yj > $py))
                && ($px < ($xj - $xi) * ($py - $yi) / (($yj - $yi) ?: PHP_FLOAT_EPSILON) + $xi);
            if ($intersects) {
                $inside = !$inside;
            }
        }
        return $inside;
    }

    /**
     * Checks a punch lat/long against a resort_geofences row's stored
     * coordinates (circle: {lat,lng,radius} in meters; polygon: array of
     * {lat,lng} vertices). Returns null if the geofence/coordinates are
     * missing/malformed (caller should treat null as "couldn't verify",
     * not as "outside") rather than true/false.
     */
    public static function isWithinGeofence(float $lat, float $lng, $geofence): ?bool
    {
        if (!$geofence || empty($geofence->coordinates)) return null;

        $coordinates = json_decode($geofence->coordinates, true);
        if (!is_array($coordinates)) return null;

        if (($geofence->shape_type ?? 'polygon') === 'circle') {
            // The stored shape is {"center":{"lat":...,"lng":...},"radius":...}
            // (see Geofence Zone Manager's save payload) — reading 'lat'/'lng'
            // at the top level always missed, so centerLat/centerLng were
            // always 0 and this returned null for every circle zone,
            // regardless of the actual point. Every circle geofence — the
            // only shape type in real use — was effectively unusable.
            $center = $coordinates['center'] ?? $coordinates;
            $centerLat = (float) ($center['lat'] ?? 0);
            $centerLng = (float) ($center['lng'] ?? 0);
            $radiusMeters = (float) ($coordinates['radius'] ?? 0);
            if (!$centerLat || !$centerLng || !$radiusMeters) return null;
            return self::haversineDistanceMeters($lat, $lng, $centerLat, $centerLng) <= $radiusMeters;
        }

        // polygon
        $vertices = $coordinates['points'] ?? $coordinates;
        if (!is_array($vertices) || count($vertices) < 3) return null;
        return self::pointInPolygon(['lat' => $lat, 'lng' => $lng], $vertices);
    }

    /**
     * duty_rosters.geofence_zone_id holds a JSON-encoded array of zone ids
     * (Assign Geo-Fence Zone is a multi-select checkbox list) — resolves it
     * to the actual active ResortGeofence rows. Falls back to treating the
     * raw value as a single legacy int id for any row saved before this was
     * stored as JSON.
     */
    public static function resolveDutyRosterGeofences($rawValue)
    {
        if (empty($rawValue)) return collect();
        $ids = json_decode($rawValue, true);
        if (!is_array($ids)) $ids = [(int) $rawValue];
        $ids = array_filter($ids);
        if (empty($ids)) return collect();
        return \App\Models\ResortGeofence::whereIn('id', $ids)->where('status', 'active')->get();
    }

    /**
     * Resolves which Benefit Grid grade a rank currently belongs to, for
     * this resort. Used to be a hardcoded rank -> fixed-key switch (1/2/4/5/6),
     * which broke the moment Benefit Grid grades became resort-customizable
     * (e.g. "HOD L1") — resort_benifit_grid.emp_grade now stores a
     * resort_benefit_grade_levels id, not one of those old fixed keys, so
     * every caller needs the CURRENT mapping for this resort, not a
     * hardcoded guess. Returns null if this resort hasn't mapped this rank
     * to any grade — callers should treat that as "no benefit grid for
     * this rank" rather than falling back to a guess.
     */
    public static function getEmpGrade($resortId, $rank){
        // Multiple grades can now share a rank (see resolveEmpGrade()) — when
        // a rank matches more than one grade, orderBy('id') keeps this
        // deterministic and picks the oldest/originally-assigned grade, so
        // resorts that never create a second grid on a shared rank see zero
        // behavior change.
        return \App\Models\ResortBenefitGradeLevelRank::where('resort_id', $resortId)
            ->where('rank', $rank)
            ->orderBy('id')
            ->value('grade_level_id');
    }

    /**
     * Resolves the grade level to use for a SPECIFIC employee: their own
     * explicit benefit_grid_level wins if it's still a real, active grade
     * for this resort — otherwise falls back to the rank-based default
     * (getEmpGrade()). The "still real and active" check is what makes it
     * safe to trust benefit_grid_level again: it silently ignores rows
     * poisoned by the pre-refactor backfill (2026_04_22_030000_backfill_employee_benefit_grid_level.php,
     * which wrote raw rank ids like 1/2/6 into this column before
     * resort_benefit_grade_levels existed) and any grade since renamed/deleted
     * out from under the employee — both of which made trusting this
     * column unsafe before. Every call site that resolves a grade FOR A
     * SPECIFIC EMPLOYEE should use this instead of getEmpGrade() directly;
     * getEmpGrade() alone is still correct for position-only lookups where
     * no specific employee exists yet.
     */
    // Precedence: employee's own override > position's own grade > rank
    // default. $positionId is optional and backward-compatible — omitted
    // (the overwhelming majority of existing call sites), this behaves
    // exactly as before (employee override, else rank default). Only
    // callers that pass it get the new per-position layer, so two
    // positions sharing one rank (e.g. Finance Director and Finance
    // Manager, both rank HOD) can sit on different grades.
    public static function resolveEmpGrade($resortId, $rank, $benefitGridLevel = null, $positionId = null)
    {
        // WP1 — rank 0 is the Casual/Intern sentinel (D1: no Permanent
        // employee legitimately has rank 0; every rank-mapping screen only
        // ever offers 1-12). Short-circuit before the benefit_grid_level/
        // positionId overrides below, which would otherwise still resolve
        // a real grade for a Casual/Intern employee carrying a stale or
        // accidental override — Casual/Intern must never reach a benefit
        // grid, full stop, regardless of what else is set on the row.
        if ((int) $rank === 0) {
            return null;
        }

        if (!empty($benefitGridLevel)) {
            $stillValid = \App\Models\ResortBenefitGradeLevel::where('id', $benefitGridLevel)
                ->where('resort_id', $resortId)
                ->where('status', 'active')
                ->exists();

            // Guards against the 2026_04_22_030000_backfill_employee_benefit_grid_level
            // artifact: that one-time migration wrote the employee's raw
            // rank NUMBER straight into benefit_grid_level for any employee
            // who had it empty, before this grade-level system existed. No
            // UI flow lets a human pick a grade level by typing a bare rank
            // number (it's always chosen by name), so a value that still
            // exactly equals the employee's own rank — while the resort has
            // since mapped that SAME rank to a genuinely different grade
            // level via Benefit Grade Levels > Map Ranks — can only be that
            // stale backfill artifact, silently overriding the intended
            // rank default (this broke OT eligibility for a batch of
            // rank-6 employees whose value coincidentally still matched a
            // real, active "GM" grade after the resort remapped rank 6 to
            // "LINE WORKERS"). Treat it as untrustworthy and fall through
            // to the rank/position default instead of trusting it forever.
            $looksLikeStaleRankBackfill = $stillValid
                && (string) $benefitGridLevel === (string) (int) $rank
                && \App\Models\ResortBenefitGradeLevelRank::where('resort_id', $resortId)
                    ->where('rank', (int) $rank)
                    ->where('grade_level_id', '!=', $benefitGridLevel)
                    ->exists();

            if ($stillValid && !$looksLikeStaleRankBackfill) {
                return $benefitGridLevel;
            }
        }

        if (!empty($positionId)) {
            $positionGrade = \App\Models\ResortPosition::where('id', $positionId)
                ->where('resort_id', $resortId)
                ->value('benefit_grid_level');
            if (!empty($positionGrade)) {
                $stillValid = \App\Models\ResortBenefitGradeLevel::where('id', $positionGrade)
                    ->where('resort_id', $resortId)
                    ->where('status', 'active')
                    ->exists();
                if ($stillValid) {
                    return $positionGrade;
                }
            }
        }

        return self::getEmpGrade($resortId, $rank);
    }

    /**
     * The Benefit Grid's Salary Paid In is the authoritative source for
     * which currency an employee's basic_salary is actually paid/displayed
     * in — not a value copied onto employees.basic_salary_currency at one
     * point in time (which only ever synced once, at grid-assignment time,
     * and only when basic_salary was previously unset, so it could go
     * stale the moment the grid changed or was assigned after a salary
     * already existed). Always resolves the employee's CURRENT grid live,
     * so a grid edit takes effect everywhere immediately with nothing to
     * keep in sync. Falls back to 'USD' if no active grid resolves.
     */
    public static function resolveEmpSalaryCurrency($resortId, $rank, $benefitGridLevel = null)
    {
        $empGrade = self::resolveEmpGrade($resortId, $rank, $benefitGridLevel);
        if (!$empGrade) {
            return 'USD';
        }

        $salaryPaidIn = \App\Models\ResortBenifitGrid::where('resort_id', $resortId)
            ->where('emp_grade', $empGrade)
            ->where('status', 'Active')
            ->value('salary_paid_in');

        return $salaryPaidIn ?: 'USD';
    }

    /**
     * Approver employees (with name and position) keyed by id. Approval-flow builders run once per row on lists
     * and the same few approvers repeat, so each one is loaded once.
     * ponytail: static per-process memo; a long-running worker can show an approver's old name/position.
     */
    private static function approversById($ids)
    {
        static $cache = [];
        $missing = collect($ids)->filter()->unique()->reject(fn ($id) => array_key_exists($id, $cache));
        if ($missing->isNotEmpty()) {
            $found = \App\Models\Employee::with(['resortAdmin', 'position'])->whereIn('id', $missing)->get()->keyBy('id');
            foreach ($missing as $id) {
                $cache[$id] = $found->get($id);
            }
        }
        return collect($cache)->filter();
    }

    /**
     * Builds the standardized multi-step approval payload for a single
     * Leave request, for mobile's timeline UI. Pure read-side — does not
     * change how approve/reject is enforced (that stays in
     * handleLeaveAction()), just normalizes what already exists into one
     * consistent shape every Leave endpoint returns.
     *
     * overall_status is read directly off employees_leaves.status — never
     * re-derived — so the clinic-staff-reject-doesn't-flip-parent rule and
     * the HR/GM immediate-approve shortcut (both already correct in
     * handleLeaveAction()) are reflected automatically with zero
     * special-casing here.
     *
     * "Current step" = the first stage row, in submission order (ascending
     * id — matches handleLeaveAction()'s own unordered ->first() pick made
     * explicit), whose status is still Pending — but only meaningful while
     * the parent itself is still Pending; a resolved parent means nothing
     * is actionable regardless of any stage row left un-updated by a
     * terminal-rank shortcut.
     *
     * @return array{approval_flow: object, can_approve: bool, can_reject: bool, current_pending_rank: ?string, overall_status: string}
     */
    /**
     * Leaves of this resort waiting for THIS employee's decision right now: the parent is Pending and its current step
     * (the first stage row still Pending, by id — the same pick as buildLeaveApprovalFlow() and handleLeaveAction())
     * is theirs. Returns [leave_id => that stage's approver_rank]. Every "leave requests for you to act on" list uses
     * this, so the leave dashboard, the request list and the T&A dashboards can't disagree (mobile QA #6).
     */
    public static function leavesAwaitingApprover(int $resortId, int $employeeId): array
    {
        return DB::table('employees_leaves_status as els')
            ->join('employees_leaves as el', 'el.id', '=', 'els.leave_request_id')
            ->where('el.resort_id', $resortId)->where('el.status', 'Pending')
            ->where('els.status', 'Pending')->where('els.approver_id', $employeeId)
            ->whereRaw('els.id = (SELECT MIN(x.id) FROM employees_leaves_status x WHERE x.leave_request_id = els.leave_request_id AND x.status = ?)', ['Pending'])
            ->pluck('els.approver_rank', 'el.id')
            ->all();
    }

    /**
     * W1: may this employee approve/reject the leave right now? Same rule as
     * the web and API handleLeaveAction: the first Pending stage (lowest id)
     * is theirs, or they cover for its approver today, or (A7) it is a clinic
     * step nobody can sign in for and they are HR. Callers check the leave
     * itself is still Pending.
     */
    public static function canActOnLeaveNow(int $leaveId, ?int $employeeId, int $resortId): bool
    {
        $step = \App\Models\EmployeeLeaveStatus::where('leave_request_id', $leaveId)
            ->where('status', 'Pending')->orderBy('id')->first(['approver_id', 'approver_rank']);
        $approverId = (int) ($step->approver_id ?? 0);
        return $employeeId && $approverId
            && ($approverId === (int) $employeeId || self::hasDelegationAuthority($employeeId, $approverId, $resortId)
                || self::canOverrideClinicStep($step, $employeeId, $resortId));
    }

    public static function buildLeaveApprovalFlow(int $leaveId, ?int $viewerEmployeeId): array
    {
        $overallStatus = \App\Models\EmployeeLeave::where('id', $leaveId)->value('status') ?? 'Pending';

        $stages = \App\Models\EmployeeLeaveStatus::where('leave_request_id', $leaveId)
            ->orderBy('id')
            ->get(['id', 'approver_id', 'approver_rank', 'status', 'comments', 'approved_at']);

        $approvers = self::approversById($stages->pluck('approver_id'));

        $rankConfig = config('settings.Position_Rank', []);

        $currentStageId = null;
        if ($overallStatus === 'Pending') {
            $currentStage = $stages->firstWhere('status', 'Pending');
            $currentStageId = $currentStage ? $currentStage->id : null;
        }

        $flow = [];
        $currentPendingRank = null;
        foreach ($stages->values() as $index => $stage) {
            $isCurrentStep = $currentStageId !== null && $stage->id === $currentStageId;
            $approver = $approvers->get($stage->approver_id);
            $rankType = $rankConfig[$stage->approver_rank] ?? 'Unknown';

            if ($isCurrentStep) {
                $currentPendingRank = $rankType;
            }

            $flow[(string) $index] = [
                'step'            => $index,
                'approver_id'     => $stage->approver_id,
                'name'            => $approver ? (trim(($approver->resortAdmin->first_name ?? '') . ' ' . ($approver->resortAdmin->last_name ?? '')) ?: null) : null,
                'position'        => optional(optional($approver)->position)->position_title,
                'rank_type'       => $rankType,
                'status'          => $stage->status,
                'comment'         => $stage->comments,
                'approved_at'     => $stage->approved_at,
                // Clinic-staff (rank 12) can comment/approve but a reject
                // from them never flips the leave — never expose
                // can_reject=true for that stage.
                'can_approve'     => $isCurrentStep,
                'can_reject'      => $isCurrentStep && (string) $stage->approver_rank !== '12',
                'is_current_step' => $isCurrentStep,
            ];
        }

        $viewerIsCurrentApprover = $currentStageId !== null
            && $viewerEmployeeId !== null
            && (string) optional($stages->firstWhere('id', $currentStageId))->approver_id === (string) $viewerEmployeeId;

        return [
            'approval_flow'         => (object) $flow,
            'can_approve'           => $viewerIsCurrentApprover,
            'can_reject'            => $viewerIsCurrentApprover,
            'current_pending_rank'  => $currentPendingRank,
            'overall_status'        => $overallStatus,
        ];
    }

    /**
     * Same contract as buildLeaveApprovalFlow(), for Island Pass. The real
     * approval order is HOD -> HR -> SM — the highest-id (last-inserted)
     * stage row acts FIRST, matching boardingPassApprovedAction()'s own
     * orderBy('id','desc')->first() pick exactly. rank_type prefers
     * approver_role (the functional stage) over approver_rank (personal
     * rank, which can coincidentally also read "HOD" for an HR/SM
     * approver) — falling back to approver_rank only for legacy rows that
     * predate the approver_role column.
     */
    public static function buildIslandPassApprovalFlow(int $passId, ?int $viewerEmployeeId): array
    {
        $rawStatus = \App\Models\EmployeeTravelPass::where('id', $passId)->value('status') ?? 'Pending';
        $overallStatus = $rawStatus === 'Cancel' ? 'Cancelled' : $rawStatus;

        $stages = \App\Models\EmployeeTravelPassStatus::where('travel_pass_id', $passId)
            ->orderBy('id', 'desc')
            ->get(['id', 'approver_id', 'approver_rank', 'approver_role', 'status', 'comments', 'approved_at']);

        $approvers = self::approversById($stages->pluck('approver_id'));

        $rankConfig = config('settings.Position_Rank', []);

        $currentStageId = null;
        if ($overallStatus === 'Pending') {
            $currentStage = $stages->firstWhere('status', 'Pending');
            $currentStageId = $currentStage ? $currentStage->id : null;
        }

        $flow = [];
        $currentPendingRank = null;
        foreach ($stages->values() as $index => $stage) {
            $isCurrentStep = $currentStageId !== null && $stage->id === $currentStageId;
            $approver = $approvers->get($stage->approver_id);
            $rankType = $stage->approver_role ?: ($rankConfig[$stage->approver_rank] ?? 'Unknown');

            if ($isCurrentStep) {
                $currentPendingRank = $rankType;
            }

            $flow[(string) $index] = [
                'step'            => $index,
                'approver_id'     => $stage->approver_id,
                'name'            => $approver ? (trim(($approver->resortAdmin->first_name ?? '') . ' ' . ($approver->resortAdmin->last_name ?? '')) ?: null) : null,
                'position'        => optional(optional($approver)->position)->position_title,
                'rank_type'       => $rankType,
                'status'          => $stage->status,
                'comment'         => $stage->comments,
                'approved_at'     => $stage->approved_at,
                'can_approve'     => $isCurrentStep,
                'can_reject'      => $isCurrentStep,
                'is_current_step' => $isCurrentStep,
            ];
        }

        $viewerIsCurrentApprover = $currentStageId !== null
            && $viewerEmployeeId !== null
            && (string) optional($stages->firstWhere('id', $currentStageId))->approver_id === (string) $viewerEmployeeId;

        return [
            'approval_flow'         => (object) $flow,
            'can_approve'           => $viewerIsCurrentApprover,
            'can_reject'            => $viewerIsCurrentApprover,
            'current_pending_rank'  => $currentPendingRank,
            'overall_status'        => $overallStatus,
        ];
    }

    /**
     * Employee's real leave balance per category, Benefit Grid as the single
     * source of truth (leave_categories.number_of_days is only a default).
     * Same steps as the web apply-leave check (Leave\LeaveController):
     * grade -> grid allocated days for grade+rank -> eligibility -> prorate
     * by joining date -> work-year / calendar-year buckets (leaveBucket) ->
     * minus days used in the period. Only categories the
     * employee is eligible for AND has a grid row for are returned (no row
     * = no entitlement), keyed by leave_cat_id.
     * $opt: as_of (date the request falls on, default today), include_pending
     * (subtract Pending requests too — apply checks), exclude_leave_id.
     */
    public static function getEmployeeLeaveBalance($empId, $resortId, $categoryId = null, array $opt = []): array
    {
        // Memoised per request so a dashboard looping a whole department
        // doesn't re-read the same grid/category rows per employee.
        static $gridCache = [], $catCache = [];

        $emp = DB::table('employees')->where('id', $empId)->where('resort_id', $resortId)
            ->first(['id', 'rank', 'benefit_grid_level', 'joining_date', 'created_at']);
        if (!$emp) {
            return [];
        }
        $grade = self::resolveEmpGrade($resortId, $emp->rank, $emp->benefit_grid_level);
        if ($grade === null || $grade === '') {
            return [];
        }

        $gridKey = $resortId . '|' . $grade . '|' . $emp->rank;
        $gridCache[$gridKey] ??= DB::table('resort_benifit_grid as rbg')
            ->join('resort_benefit_grid_child as rbgc', 'rbg.id', '=', 'rbgc.benefit_grid_id')
            ->where('rbg.resort_id', $resortId)
            ->where('rbg.emp_grade', $grade)
            ->where('rbgc.rank', $emp->rank)
            ->orderBy('rbgc.id')
            ->get(['rbgc.leave_cat_id', 'rbgc.allocated_days'])
            ->unique('leave_cat_id')   // same first() row the apply check picks
            ->pluck('allocated_days', 'leave_cat_id');
        $catCache[$resortId] ??= DB::table('leave_categories')->where('resort_id', $resortId)
            ->get(['id', 'leave_type', 'eligibility', 'carry_forward', 'carry_max'])->keyBy('id');

        $catIds = $gridCache[$gridKey]->keys()
            ->when($categoryId, fn($c) => $c->intersect([(int) $categoryId]))
            ->filter(function ($id) use ($catCache, $resortId, $emp) {
                $cat = $catCache[$resortId][$id] ?? null;
                return $cat && (!$cat->eligibility || in_array((string) $emp->rank, explode(',', $cat->eligibility)));
            })->values();
        if ($catIds->isEmpty()) {
            return [];
        }

        $asOf = Carbon::parse($opt['as_of'] ?? 'today')->startOfDay();
        $leaves = DB::table('employees_leaves')
            ->where('emp_id', $empId)->where('resort_id', $resortId)
            ->whereIn('status', !empty($opt['include_pending']) ? ['Approved', 'Pending'] : ['Approved'])
            ->whereIn('leave_category_id', $catIds)
            ->when(!empty($opt['exclude_leave_id']), fn($q) => $q->where('id', '!=', (int) $opt['exclude_leave_id']))
            ->when(!empty($opt['leaves_until']), fn($q) => $q->where('from_date', '<=', $opt['leaves_until']))   // final settlement
            ->get(['leave_category_id', 'from_date', 'to_date', 'total_days', 'status'])
            ->groupBy('leave_category_id');

        $out = [];
        foreach ($catIds as $id) {
            $cat = $catCache[$resortId][$id];
            $allocated = (float) $gridCache[$gridKey][$id];
            $b = self::leaveBucket($emp, $resortId, (int) $id, $cat, $allocated, $asOf, $leaves[$id] ?? collect());
            $out[$id] = [
                'leave_cat_id'  => (int) $id,
                'leave_type'    => $cat->leave_type,
                'grade'         => $grade,
                'rank'          => $emp->rank,
                'allocated'     => $allocated,
                'prorated'      => $b['earned'],
                'used'          => $b['used'],
                'pending'       => $b['pending'],
                'carry_forward' => $b['carry_in'],
                'period_start'  => $b['start'],
                'period_end'    => $b['end'],
                'balance'       => round($b['carry_in'] + $b['earned'] - $b['used'] - $b['pending'], 1),
            ];
        }
        return $out;
    }

    /**
     * One leave category's numbers for the period $asOf falls in (leave rules 1-4).
     * Annual Leave runs on work years (joining date -> day before the anniversary);
     * other types on calendar years. Days used are counted in the period the leave's
     * dates fall in (a leave crossing two periods is split by working days). Walking
     * the periods oldest first, older days are used first: Annual Leave earned in one
     * work year stays usable through the next work year, then lapses unless the leave
     * type has carry forward on; other types only carry when carry forward is on.
     * carry_max caps what is carried beyond that. Earned: past periods = full
     * allocation (calendar: prorated in the joining year), the current period =
     * prorateLeaveByJoiningDate (earned so far), future work years = 0, future
     * calendar years = full.
     */
    private static function leaveBucket($emp, $resortId, int $catId, $cat, float $allocated, Carbon $asOf, $leaves): array
    {
        $today = Carbon::today();
        $joining = !empty($emp->joining_date) ? Carbon::parse($emp->joining_date)->startOfDay() : null;
        $annual = $joining && self::isAnnualLeaveCategory($catId);
        $carryOn = !empty($cat->carry_forward) && $cat->carry_forward != '0';
        $cap = fn($x) => ($cat->carry_max !== null && $cat->carry_max !== '') ? min($x, (float) $cat->carry_max) : $x;

        // Period k: annual = joining + k years; calendar = year k.
        $startOf = fn(int $k) => $annual ? $joining->copy()->addYearsNoOverflow($k) : Carbon::create($k, 1, 1)->startOfDay();
        $endOf = fn(int $k) => $startOf($k + 1)->subDay();
        $indexOf = fn(Carbon $d) => $annual ? (int) floor($joining->diffInYears($d, false)) : (int) $d->year;
        $last = $indexOf($asOf->gt($today) ? $asOf : $today);
        $asOfK = $indexOf($asOf);
        // History starts at the employee's first period, but never more than one period before
        // the system knew them (created_at) — older usage isn't recorded, so walking further
        // back would carry forward years that never happened in the system.
        // ponytail: walk is per call; fine for one employee, cache per request if a report loops thousands.
        $first = $annual ? 0 : ($joining ? $joining->year : $asOfK - 1);
        $known = $indexOf(Carbon::parse($emp->created_at ?? 'today'));
        $first = max($first, min($known, $asOfK, $indexOf($today)) - 1);
        if ($asOfK < $first) {
            $first = $asOfK;
        }

        $used = $pending = [];
        foreach ($leaves as $l) {
            $from = Carbon::parse($l->from_date)->startOfDay();
            $to = Carbon::parse($l->to_date)->startOfDay();
            $k = $indexOf($from);
            $parts = [$k => (float) $l->total_days];
            if ($to->gt($endOf($k))) {
                $firstPart = min((float) $l->total_days, (float) self::calculateLeaveWorkingDays($from, $endOf($k), $resortId));
                $parts = [$k => $firstPart, $k + 1 => (float) $l->total_days - $firstPart];
            }
            foreach ($parts as $pk => $days) {
                if ($l->status === 'Pending') {
                    $pending[$pk] = ($pending[$pk] ?? 0) + $days;
                } else {
                    $used[$pk] = ($used[$pk] ?? 0) + $days;
                }
            }
        }

        $carryIn = 0.0;
        $row = null;
        for ($k = $first; $k <= max($last, $asOfK); $k++) {
            $s = $startOf($k);
            $e = $endOf($k);
            if ($e->lt($joining ?? $s)) {
                continue;
            }
            if ($s->lte($today) && $e->gte($today)) {
                $earned = (float) self::prorateLeaveByJoiningDate($allocated, $emp->joining_date, $catId);
            } elseif ($e->lt($today)) {
                $earned = (!$annual && $joining && $joining->year === $k) ? round(($allocated / 12) * (13 - $joining->month), 1) : $allocated;
                // A period before the system knew the employee counts only when it is the one
                // right before today's (rule 3 / one year of carry); an older one would stack
                // invented unused days through carry forward (reviewer: Unpaid 15 -> 45).
                if ($k < $known && $k !== $indexOf($today) - 1) {
                    $earned = 0.0;
                }
            } else {
                $earned = $annual ? 0.0 : $allocated;
            }
            $u = $used[$k] ?? 0.0;
            $p = $pending[$k] ?? 0.0;
            if ($k === $asOfK) {
                $row = ['earned' => $earned, 'used' => $u, 'pending' => $p, 'carry_in' => round($carryIn, 1),
                    'start' => $s->toDateString(), 'end' => $e->toDateString()];
            }
            $spent = $u + $p;
            $fromCarry = min($spent, $carryIn);
            $leftEarned = max(0, $earned - ($spent - $fromCarry));
            $leftCarry = $carryIn - $fromCarry;
            $carryIn = $annual
                ? $leftEarned + ($carryOn ? $cap($leftCarry) : 0)
                : ($carryOn ? $cap($leftEarned + $leftCarry) : 0);
        }

        return $row ?? ['earned' => 0.0, 'used' => 0.0, 'pending' => 0.0, 'carry_in' => 0.0,
            'start' => $startOf($asOfK)->toDateString(), 'end' => $endOf($asOfK)->toDateString()];
    }

    /**
     * Shared apply-time leave checks (web + phone, new and edited requests).
     * Returns an error message, or null when the request may go ahead:
     * - Annual Leave only after 6 completed months of service (rule 2);
     * - the category's "number of times per period" limit (Pending + Approved);
     * - no day in the range already marked present;
     * - enough balance in the period the dates fall in, Pending requests counted (rules 1-4).
     * $excludeLeaveId = the leave being edited (not counted against itself).
     */
    public static function leaveApplyError($emp, $resortId, $category, $fromDate, $toDate, float $totalDays, $excludeLeaveId = null): ?string
    {
        $from = Carbon::parse($fromDate)->startOfDay();
        $to = Carbon::parse($toDate)->startOfDay();

        if (!empty($emp->joining_date) && self::isAnnualLeaveCategory($category->id)) {
            $eligibleFrom = Carbon::parse($emp->joining_date)->startOfDay()->addMonthsNoOverflow(6);
            if ($from->lt($eligibleFrom) || Carbon::today()->lt($eligibleFrom)) {
                return 'Annual Leave can be applied for after 6 months of service, from ' . $eligibleFrom->format('d M Y') . '.';
            }
        }

        $limit = (int) ($category->number_of_times ?? 0);
        if ($limit > 0) {
            $frequency = $category->frequency ?? 'Yearly';
            $unit = ['Weekly' => 'Week', 'Monthly' => 'Month', 'Quarterly' => 'Quarter'][$frequency] ?? 'Year';
            $periodStart = $from->copy()->{'startOf' . $unit}()->toDateString();
            $periodEnd = $from->copy()->{'endOf' . $unit}()->toDateString();
            $count = DB::table('employees_leaves')
                ->where('emp_id', $emp->id)->where('resort_id', $resortId)
                ->where('leave_category_id', $category->id)
                ->whereIn('status', ['Pending', 'Approved'])
                ->when($excludeLeaveId, fn($q) => $q->where('id', '!=', $excludeLeaveId))
                ->where('from_date', '<=', $periodEnd)->where('to_date', '>=', $periodStart)
                ->count();
            if ($count >= $limit) {
                return "You have reached the maximum number of applications ({$limit}) for {$category->leave_type} per {$frequency}. You cannot apply again in this period.";
            }
        }

        $present = DB::table('parent_attendaces')
            ->where('Emp_id', $emp->id)->where('resort_id', $resortId)
            ->whereIn('Status', ['Present', 'On-Time', 'Late', 'HalfDay', 'ShortLeave'])
            ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())
            ->whereNotNull('CheckingTime')->where('CheckingTime', '!=', '')->where('CheckingTime', '!=', '00:00:00')
            ->pluck('date')->map(fn($d) => Carbon::parse($d)->format('d/m/Y'))->implode(', ');
        if ($present !== '') {
            return "Cannot apply leave. Employee is already marked present on: {$present}";
        }

        $bal = self::getEmployeeLeaveBalance($emp->id, $resortId, $category->id,
            ['as_of' => $from->toDateString(), 'include_pending' => true, 'exclude_leave_id' => $excludeLeaveId])[$category->id] ?? null;
        if ($bal && $totalDays > $bal['balance']) {
            return "You cannot apply for more days than your remaining balance in the {$category->leave_type} category. Available: " . max(0, $bal['balance']) . ' days.';
        }
        return null;
    }

    /** Final approval re-check (web + phone): the leave still fits the Approved balance of its own period. */
    public static function leaveFinalBalanceError($leave): ?string
    {
        $bal = self::getEmployeeLeaveBalance($leave->emp_id, $leave->resort_id, $leave->leave_category_id,
            ['as_of' => Carbon::parse($leave->from_date)->toDateString(), 'exclude_leave_id' => $leave->id])[$leave->leave_category_id] ?? null;
        if ($bal && (float) $leave->total_days > $bal['balance']) {
            return 'This leave can no longer be approved: only ' . max(0, $bal['balance']) . ' day(s) of ' . $bal['leave_type'] . ' are left for that period.';
        }
        return null;
    }

    /**
     * Sick leave rules 7-8 (Employment Act s.42), one rule for web and phone: a medical
     * certificate is needed when the spell — this request joined with Pending/Approved
     * sick leave right before/after it (only Fridays and holidays between) — reaches 3
     * counted days, or when the 15 certificate-free sick days of the work year are used.
     * Certificate-free = sick leave with no attachment, no clinic step and no clinic
     * certificate linked. Work year = the Annual Leave cycle of the start date (calendar
     * year when no joining date).
     */
    public static function sickLeaveNeedsCertificate($emp, $resortId, $category, $fromDate, $toDate, float $totalDays, $excludeLeaveId = null): bool
    {
        if (stripos((string) $category->leave_type, 'sick') === false) {
            return false;
        }
        $from = Carbon::parse($fromDate)->startOfDay();
        $to = Carbon::parse($toDate)->startOfDay();
        $holidays = self::leaveHolidayDates($resortId);
        $sickIds = DB::table('leave_categories')->where('resort_id', $resortId)->where('leave_type', 'like', '%sick%')->pluck('id');
        $sick = DB::table('employees_leaves')->where('emp_id', $emp->id)->where('resort_id', $resortId)
            ->whereIn('leave_category_id', $sickIds)->whereIn('status', ['Pending', 'Approved'])
            ->when($excludeLeaveId, fn($q) => $q->where('id', '!=', $excludeLeaveId))
            ->get(['id', 'from_date', 'to_date', 'total_days', 'attachments']);

        // The spell: walk outwards over non-counted days (Friday / holiday) to touching leaves.
        $skip = fn(Carbon $d) => $d->isFriday() || isset($holidays[$d->toDateString()]);
        $spell = $totalDays;
        $used = [];
        foreach ([-1, 1] as $dir) {
            $edge = $dir < 0 ? $from->copy() : $to->copy();
            while (true) {
                $d = $edge->copy()->addDays($dir);
                while ($skip($d)) {
                    $d->addDays($dir);
                }
                $hit = $sick->first(fn($l) => !isset($used[$l->id]) && Carbon::parse($l->from_date)->startOfDay()->lte($d) && Carbon::parse($l->to_date)->startOfDay()->gte($d));
                if (!$hit) {
                    break;
                }
                $used[$hit->id] = true;
                $spell += (float) $hit->total_days;
                $edge = Carbon::parse($dir < 0 ? $hit->from_date : $hit->to_date)->startOfDay();
            }
        }
        if ($spell >= 3) {
            return true;
        }

        $cycle = !empty($emp->joining_date) ? self::annualLeaveCycle($emp->joining_date, $from) : null;
        $yStart = $cycle ? $cycle['start'] : $from->copy()->startOfYear();
        $yEnd = $cycle ? $cycle['end'] : $from->copy()->endOfYear();
        $inYear = $sick->filter(fn($l) => empty($l->attachments)
            && Carbon::parse($l->from_date)->betweenIncluded($yStart, $yEnd))->pluck('id');
        $withCert = $inYear->isEmpty() ? collect() : DB::table('employees_leaves_status')->whereIn('leave_request_id', $inYear)->where('approver_rank', 12)->pluck('leave_request_id')
            ->merge(DB::table('clinic_medical_certificate')->whereIn('leave_request_id', $inYear)->pluck('leave_request_id'));
        $freeUsed = $sick->whereIn('id', $inYear->diff($withCert)->all())->sum('total_days');
        return $freeUsed + $totalDays > 15;
    }

    /**
     * Allocated leave days the employee has earned so far.
     *
     * Annual Leave (founder, 2026-10-15) accrues on the employee's own anniversary
     * cycle: allocated ÷ 12 per full month worked since the most recent anniversary
     * of the joining date (2.5 days/month for a 30-day grid), resetting each
     * anniversary — see annualLeaveCycle(). Every other leave type stays calendar-year:
     * joined before this 1 Jan → full allocation; joined this year → prorated by the
     * months from the joining month to December. Pass $leaveCategoryId so Annual Leave
     * is recognised; without it the calendar-year rule applies (old behaviour).
     */
    public static function prorateLeaveByJoiningDate($allocatedDays, $joiningDate, $leaveCategoryId = null)
    {
        if (empty($joiningDate) || empty($allocatedDays)) {
            return $allocatedDays;
        }
        if ($leaveCategoryId && ($accrued = self::leaveAccrualFormula($allocatedDays, $joiningDate, $leaveCategoryId)) !== null) {
            return $accrued; // the resort's leave.accrual_formulas entry for this category (wave A); none = rules below
        }
        if ($leaveCategoryId && self::isAnnualLeaveCategory($leaveCategoryId)) {
            $cycle = self::annualLeaveCycle($joiningDate);
            if (!$cycle) {
                return 0; // joins in the future
            }
            $months = (int) $cycle['start']->diffInMonths(\Carbon\Carbon::today(), true);
            return round(min($allocatedDays, ($allocatedDays / 12) * $months), 1);
        }

        $joining = \Carbon\Carbon::parse($joiningDate);
        $currentYearStart = \Carbon\Carbon::now()->startOfYear();
        $currentYearEnd = \Carbon\Carbon::now()->endOfYear();

        // If joined before current year, full allocation
        if ($joining->lt($currentYearStart)) {
            return $allocatedDays;
        }

        // If joined after current year end (future), no allocation
        if ($joining->gt($currentYearEnd)) {
            return 0;
        }

        // Prorated: count months from joining month to December (inclusive)
        $monthsWorked = 12 - $joining->month + 1;
        $prorated = round(($allocatedDays / 12) * $monthsWorked, 1);

        return $prorated;
    }

    /** The employee's current Annual Leave cycle: [start = latest anniversary on/before $today, end = day before the next]; null before joining. */
    public static function annualLeaveCycle($joiningDate, $today = null): ?array
    {
        $joining = \Carbon\Carbon::parse($joiningDate)->startOfDay();
        $today = $today ? \Carbon\Carbon::parse($today)->startOfDay() : \Carbon\Carbon::today();
        if ($joining->gt($today)) {
            return null;
        }
        $start = $joining->copy()->addYearsNoOverflow((int) $joining->diffInYears($today, true));
        return ['start' => $start, 'end' => $start->copy()->addYearNoOverflow()->subDay()];
    }

    /**
     * Flight-ticket tracking: the employee's current Annual Leave cycle and HR's answer to "has the company provided
     * this cycle's round-trip ticket?" (company_provided null = not answered yet). Null before the employee joins.
     */
    public static function annualTicketState($employee): ?array
    {
        $cycle = !empty($employee?->joining_date) ? self::annualLeaveCycle($employee->joining_date) : null;
        if (!$cycle) {
            return null;
        }
        $record = \App\Models\EmployeeAnnualTicketRecord::where('employee_id', $employee->id)->whereDate('cycle_start_date', $cycle['start'])->first();
        $decider = $record?->decided_by ? \App\Models\ResortAdmin::find($record->decided_by) : null;
        return [
            'employee_id' => $employee->id,
            'cycle_start' => $cycle['start']->toDateString(),
            'cycle_end' => $cycle['end']->toDateString(),
            'company_provided' => $record?->company_provided,
            'decided_at' => $record?->decided_at?->toDateTimeString(),
            'decided_by' => $decider ? trim($decider->first_name . ' ' . $decider->last_name) : null,
        ];
    }

    /** Records HR's answer for the employee's current cycle; it can be changed any time within the cycle. */
    public static function saveAnnualTicket($employee, bool $companyProvided, $deciderAdminId): ?array
    {
        $cycle = !empty($employee?->joining_date) ? self::annualLeaveCycle($employee->joining_date) : null;
        if (!$cycle) {
            return null;
        }
        \App\Models\EmployeeAnnualTicketRecord::updateOrCreate(
            ['employee_id' => $employee->id, 'cycle_start_date' => $cycle['start']->toDateString()],
            ['resort_id' => $employee->resort_id, 'cycle_end_date' => $cycle['end']->toDateString(), 'company_provided' => $companyProvided,
                'decided_by' => $deciderAdminId, 'decided_at' => now()]
        );
        return self::annualTicketState($employee);
    }

    /** Whether a leave category is the resort's Annual Leave (the only anniversary-accrued type). */
    public static function isAnnualLeaveCategory($leaveCategoryId): bool
    {
        static $cache = [];
        return $cache[$leaveCategoryId] ??= strcasecmp(trim((string) \App\Models\LeaveCategory::where('id', $leaveCategoryId)->value('leave_type')), 'Annual Leave') === 0;
    }

    /**
     * Groups combined-leave submissions (2 leave categories submitted
     * together via the combine feature, see API\LeaveController::leaveAdd())
     * so the "flagged" half of the pair renders attached to its sibling
     * instead of being silently dropped or shown as a disconnected row.
     *
     * `employees_leaves.flag`, when set, holds the PAIRED category's
     * `leave_category_id` — the only signal anywhere in the schema that two
     * rows belong to the same combined submission (no shared submission id).
     *
     * Pass in every leave row the caller is otherwise entitled to see for
     * its list (build the query with no `flag` filtering at all). Does not
     * touch total_days/available_balance — each row keeps its own,
     * already-computed values.
     *
     * Returns the same collection, but:
     *  - a row keeps (or gains) ->combined_siblings: an array of the other
     *    row(s) from the same combined submission (empty for a standalone
     *    leave).
     *  - a row that is itself the "flagged half" of a pair already attached
     *    to its sibling is dropped from the top-level collection — it's
     *    only reachable via its sibling's combined_siblings, not duplicated
     *    as its own entry.
     */
    public static function groupCombinedLeaves($leaves)
    {
        $leaves = collect($leaves);
        $mergedIds = [];

        foreach ($leaves as $leave) {
            if (empty($leave->flag)) {
                continue;
            }
            $candidates = $leaves->filter(function ($candidate) use ($leave) {
                return $candidate->id != $leave->id
                    && $candidate->leave_category_id == $leave->flag
                    && $candidate->emp_id == $leave->emp_id
                    && $candidate->resort_id == $leave->resort_id;
            });
            $sibling = self::nearestByCreatedAt($candidates, $leave);
            if (!$sibling) {
                continue;
            }
            $sibling->combined_siblings = array_merge($sibling->combined_siblings ?? [], [$leave]);
            $mergedIds[] = $leave->id;
        }

        return $leaves->reject(function ($leave) use ($mergedIds) {
            return in_array($leave->id, $mergedIds, true);
        })->map(function ($leave) {
            if (!isset($leave->combined_siblings)) {
                $leave->combined_siblings = [];
            }
            return $leave;
        })->values();
    }

    /**
     * The two rows of one combined submission are inserted back-to-back in
     * the same request (see LeaveController::leaveAdd()), so their
     * created_at values are always the closest pair among same-category
     * candidates — a repeat submission of the same category pair months
     * apart lands far away in time. Matching on category/emp/resort alone
     * (the only fields the `flag` relationship carries) picks an arbitrary
     * candidate when an employee has submitted the same pair more than
     * once; this picks the one actually created together.
     */
    private static function nearestByCreatedAt($candidates, $leave)
    {
        $candidates = collect($candidates)->values();
        if ($candidates->isEmpty()) {
            return null;
        }
        if ($candidates->count() === 1 || empty($leave->created_at)) {
            return $candidates->first();
        }
        $leaveTime = strtotime($leave->created_at);
        return $candidates->sortBy(function ($candidate) use ($leaveTime) {
            return empty($candidate->created_at) ? PHP_INT_MAX : abs(strtotime($candidate->created_at) - $leaveTime);
        })->first();
    }

    /**
     * Single-row equivalent of groupCombinedLeaves() for detail views that
     * already have one specific leave record and need just its sibling —
     * same disambiguated match, without pulling the whole list through
     * grouping. $leave can be the flagged or the unflagged half of the pair.
     */
    public static function findCombinedSibling($leave)
    {
        if (empty($leave->flag) && empty($leave->id)) {
            return null;
        }
        $candidates = DB::table('employees_leaves')
            ->where('emp_id', $leave->emp_id)
            ->where('resort_id', $leave->resort_id)
            ->where('id', '!=', $leave->id)
            ->where(function ($q) use ($leave) {
                $q->where('leave_category_id', $leave->flag ?? 0)
                    ->orWhere('flag', $leave->leave_category_id);
            })
            ->get();

        return self::nearestByCreatedAt($candidates, $leave);
    }

    public static function getBenefitGrid($emp_grade,$resort_id){
        $benefit_grid = ResortBenifitGrid::where('emp_grade', $emp_grade)
            ->where('resort_id', $resort_id)
            ->where('status', 'active')
            ->first();
        return $benefit_grid;
    }

    /**
     * WP1 (D1) — Casual/Intern never have a Permanent rank (1-12; 0 is the
     * sentinel), never look up a benefit grid, and are labelled "Casual"/
     * "Intern" everywhere a rank label would appear. Two small helpers so
     * every consumer asks the same question the same way instead of each
     * re-deriving "is this employee non-permanent" from raw employment_type
     * strings.
     */
    public static function isNonPermanentEmployee($employee): bool
    {
        if (!$employee) {
            return false;
        }
        return self::manningCategory($employee->employment_type ?? '') !== 'Permanent';
    }

    /**
     * "Casual" / "Intern" for a non-permanent employee, the real
     * config('settings.Position_Rank') label for a Permanent one. Never
     * returns a raw rank number or blank — every view that shows a rank
     * badge should read this instead of indexing Position_Rank directly.
     */
    public static function rankLabel($employee): string
    {
        if (!$employee) {
            return '';
        }
        if (self::isNonPermanentEmployee($employee)) {
            return self::manningCategory($employee->employment_type ?? '');
        }
        $rankConfig = config('settings.Position_Rank', []);
        return $rankConfig[$employee->rank ?? ''] ?? '';
    }

    /**
     * Entry point for "does this EMPLOYEE have a benefit grid" — returns
     * null immediately for Casual/Intern without ever touching
     * resolveEmpGrade()/ResortBenifitGrid, rather than relying on rank 0
     * happening to resolve to nothing. Prefer this over calling
     * getBenefitGrid()/resolveEmpGrade() directly with a raw rank when an
     * Employee model is already in hand.
     */
    public static function getBenefitGridForEmployee($employee)
    {
        if (self::isNonPermanentEmployee($employee)) {
            return null;
        }
        $empGrade = self::resolveEmpGrade(
            $employee->resort_id,
            $employee->rank ?? 0,
            $employee->benefit_grid_level ?? null,
            $employee->Position_id ?? null
        );
        return $empGrade ? self::getBenefitGrid($empGrade, $employee->resort_id) : null;
    }

    /**
     * Working days between two dates, inclusive, excluding Fridays (resort
     * weekly off) and active public holidays. This is the single source of
     * truth for leave total_days — web (Resorts/Leave/LeaveController) and
     * mobile (API/LeaveController) must both call this so a submission's
     * persisted total_days always matches what the UI/app showed the user.
     * public_holidays.holiday_date is a string column in mixed formats, so
     * whereDate()/whereYear() would silently return zero rows — normalise
     * every active row to Y-m-d in PHP first.
     */
    /**
     * Active public holidays as a set of 'Y-m-d' => true. public_holidays.holiday_date
     * is a string in mixed formats (dd-mm-YYYY in practice), so a plain where() on a
     * formatted date silently matches nothing — payroll compared 'd M Y' and holiday
     * OT never paid. Normalise here; callers check isset($set[$date]).
     */
    public static function publicHolidayDates(): array
    {
        return PublicHoliday::where('status', 'active')->pluck('holiday_date')
            ->map(function ($d) {
                $d = trim((string) $d);
                if ($d === '') return null;
                foreach (['d-m-Y', 'd/m/Y', 'Y-m-d', 'Y/m/d', 'd-m-y', 'd/m/y'] as $fmt) {
                    try {
                        $c = \Carbon\Carbon::createFromFormat('!' . $fmt, $d);
                        if ($c && $c->format($fmt) === $d) return $c->format('Y-m-d');
                    } catch (\Exception $e) { /* try next */ }
                }
                try { return \Carbon\Carbon::parse($d)->format('Y-m-d'); }
                catch (\Exception $e) { return null; }
            })
            ->filter()->flip()->map(fn () => true)->all();
    }

    /**
     * Holidays that don't count as leave days for one organization (leave rule 6):
     * the organization's own list (Time & Attendance, resortholidays) wins; the
     * Super-admin list is used only for a year in which the organization has added none.
     * No $resortId = Super-admin list (old behaviour). 'Y-m-d' => true.
     */
    public static function leaveHolidayDates($resortId = null): array
    {
        $global = self::publicHolidayDates();
        if (!$resortId) {
            return $global;
        }
        $own = DB::table('resortholidays')->where('resort_id', $resortId)->pluck('PublicHolidaydate')
            ->map(function ($d) {
                try { return \Carbon\Carbon::parse(trim((string) $d))->format('Y-m-d'); } catch (\Exception $e) { return null; }
            })->filter()->flip()->map(fn () => true)->all();
        $ownYears = array_flip(array_map(fn ($d) => substr($d, 0, 4), array_keys($own)));
        foreach ($global as $d => $_) {
            if (!isset($ownYears[substr($d, 0, 4)])) {
                $own[$d] = true;
            }
        }
        return $own;
    }

    public static function calculateLeaveWorkingDays($fromDate, $toDate, $resortId = null): int
    {
        $fromDate = $fromDate instanceof \Carbon\Carbon ? $fromDate : \Carbon\Carbon::parse($fromDate);
        $toDate = $toDate instanceof \Carbon\Carbon ? $toDate : \Carbon\Carbon::parse($toDate);

        $rangeStart = $fromDate->format('Y-m-d');
        $rangeEnd = $toDate->format('Y-m-d');
        $holidayLookup = array_filter(self::leaveHolidayDates($resortId), fn ($d) => $d >= $rangeStart && $d <= $rangeEnd, ARRAY_FILTER_USE_KEY);

        $totalDays = 0;
        $cursor = $fromDate->copy();
        while ($cursor->lte($toDate)) {
            $isFriday = $cursor->isFriday();
            $isHoliday = isset($holidayLookup[$cursor->format('Y-m-d')]);
            if (!$isFriday && !$isHoliday) {
                $totalDays++;
            }
            $cursor->addDay();
        }

        return $totalDays;
    }

    /**
     * Live "Day Off" balance for the CURRENT calendar year only — credits
     * from duty_roster weeks with zero DayOff entries, minus Day Off leave
     * already used. Scoping to the current year is what makes unused
     * day-offs not carry into next year: once the year turns over both the
     * credit count and the debit count are naturally scoped to the new
     * year, so the balance starts back at 0 with no reset job needed.
     *
     * $approvedOnly=false (default) counts both Approved and Pending usage
     * as a debit — same convention as every other leave category's balance
     * check (see the $allocatedDays - $usedDays - $pendingDays pattern in
     * API/LeaveController::leaveAdd()), so an employee can't submit two
     * applications that both claim the same accumulated days before either
     * is approved. Pass $approvedOnly=true only from Final Settlement — a
     * resigning employee's still-pending Day Off request hasn't actually
     * been consumed and shouldn't reduce their payout.
     */
    public static function getDayOffBalance($empId, $resortId, $approvedOnly = false): float
    {
        $yearStart = now()->startOfYear()->format('Y-m-d');
        $yearEnd = now()->endOfYear()->format('Y-m-d');

        $credits = DB::table('employee_day_off_credits')
            ->where('emp_id', $empId)
            ->where('resort_id', $resortId)
            ->whereBetween('week_start_date', [$yearStart, $yearEnd])
            ->count();

        $dayOffCategoryId = DB::table('leave_categories')
            ->where('resort_id', $resortId)
            ->where('leave_type', 'Day Off')
            ->value('id');

        $debits = DB::table('employees_leaves')
            ->where('emp_id', $empId)
            ->where('resort_id', $resortId)
            ->where('leave_category_id', $dayOffCategoryId)
            ->when($approvedOnly, function ($q) {
                $q->where('status', 'Approved');
            }, function ($q) {
                $q->whereIn('status', ['Approved', 'Pending']);
            })
            ->whereBetween('from_date', [$yearStart, $yearEnd])
            ->sum('total_days');

        return max(0, $credits - (float) $debits);
    }

    /**
     * WP3 (D3) — the ONE salary source for Casual/Intern: custom per-person
     * override (casual_employee_pay_overrides) if one is set, else the
     * position rate (casual_position_pay_configs). Never
     * employees.basic_salary for this population — that column is written
     * at hire time for historical/display reasons only and must not be
     * trusted as current pay.
     *
     * Returns ['amount' => float, 'currency' => 'USD'|'MVR', 'source' =>
     * 'custom'|'position'|'unconfigured']. 'unconfigured' (amount 0) means
     * neither a position rate nor an override exists yet — callers should
     * treat this the same as "not set up", not "genuinely paid $0".
     */
    public static function casualInternBasicSalary($employee): array
    {
        $empId = (int) ($employee->id ?? 0);
        if ($empId) {
            $override = \App\Models\CasualEmployeePayOverride::where('employee_id', $empId)->first();
            if ($override) {
                return ['amount' => (float) $override->basic_salary, 'currency' => $override->basic_salary_currency, 'source' => 'custom'];
            }
        }

        $positionId = (int) ($employee->Position_id ?? $employee->position_id ?? 0);
        if ($positionId) {
            $config = \App\Models\CasualPositionPayConfig::where('position_id', $positionId)->first();
            if ($config) {
                return ['amount' => (float) $config->basic_salary, 'currency' => $config->basic_salary_currency, 'source' => 'position'];
            }
        }

        return ['amount' => 0.0, 'currency' => 'USD', 'source' => 'unconfigured'];
    }

    public static function GetThemeColor($status)
    {
        $color = ColorTheme::where('name', $status)->first();
        if(isset($color->color))
        {
            return $color->color;
        }
        else
        {
            return "#FED049";
        }
    }



    public static function GetEmployeeDetails($emp_id, $resortId = null)
    {
        // $emp_id values passed in today all originate from an
        // already-resort-scoped row (Assigned_To/Raised_By/ApprovedBy on a
        // resort-filtered maintenance query), so this is safe by
        // construction under normal data — but the helper itself had no
        // defensive tenant boundary. $resortId is optional so existing
        // callers keep working; pass it to close the gap defense-in-depth.
        $query = ResortAdmin::join('employees as t1', 't1.Admin_Parent_id', '=', 'resort_admins.id')
            ->leftJoin('resort_positions as t2', 't2.id', '=', 't1.Position_id')
            ->leftJoin('resort_departments as t3', 't3.id', '=', 't1.Dept_id')
            ->where('t1.id', $emp_id);
        if ($resortId !== null) {
            $query->where('t1.resort_id', $resortId);
        }
        return $query->first([
            'resort_admins.id as Parent_id',
            'resort_admins.first_name',
            'resort_admins.last_name',
            'resort_admins.personal_phone',
            't1.Emp_id',
            't2.position_title',
            't3.name as department_name',
        ]);
    }
    private function getNextApprover($leave)
    {
        $approverHierarchy = [
            '2' => '1',
            '1' => '3',
            '3' => '7',
            '7' => '8',
        ];

        $currentRank = $leave->current_approver_rank;
        $nextRank = $approverHierarchy[$currentRank] ?? null;

        if ($nextRank) {
            $nextApprover = Employee::where('rank', $nextRank)->first(); // Adjust query based on your hierarchy logic
            return [
                'id' => $nextApprover->id ?? null,
                'rank' => $nextRank,
            ];
        }

        return null; // No next approver
    }
    public static function dutyRosterMonthAndWeekWise($resort_id,$duty_roster_id,$Employee,$WeekstartDate, $WeekendDate,$startOfMonth,$endOfMonth,$year,$month,$flag)
    {
        if($flag =="weekly")
        {
            $WeekstartDate      = $WeekstartDate->copy()->format('Y-m-d');
            $WeekendDate        = $WeekendDate->format('Y-m-d');

            $datesInWeek        = [];
            $dateIterator       = Carbon::parse($WeekstartDate);
            while ($dateIterator->lte(Carbon::parse($WeekendDate))) {
                $datesInWeek[]  = $dateIterator->format('Y-m-d');
                $dateIterator->addDay();
            }
                $LeaveCategory          = LeaveCategory::where('resort_id', $resort_id)->get(['leave_type']);
                $DutyRoster             = DutyRoster::join('parent_attendaces as t2', 't2.Emp_id', '=', 'duty_rosters.Emp_id')
                                            ->join('shift_settings as t1', 't1.id', '=', 't2.Shift_id')
                                            ->join('child_attendaces as t3', 't3.Parent_attd_id', '=', 't2.id')
                                            ->whereBetween('t2.date', [$WeekstartDate, $WeekendDate])
                                            // ->where('duty_rosters.Year', '=', $startOfMonth->format('Y'))
                                            ->where('t1.resort_id', '=', $resort_id)
                                            ->where('duty_rosters.id', '=', $duty_roster_id)
                                            ->orderBy('t2.date', 'asc')
                                            ->get([
                                                't2.Status', 't2.CheckInCheckOut_Type','t2.id as Attd_id', 't2.Emp_id', 't2.date', 't2.Shift_id', 'duty_rosters.DayOfDate',
                                                't1.ShiftName', 'OverTime', 't1.StartTime', 't1.EndTime', 't2.DayWiseTotalHours','t2.CheckingTime','t2.CheckingOutTime','t3.InTime_Location','t3.OutTime_Location'
                                            ])
                                            ->map(function ($roster)    use ($LeaveCategory,$resort_id) {

                                                $roster->TotalTime = static::calculateTotalTime($roster->OverTime, $roster->CheckingTime, $roster->CheckingOutTime);

                                                if ($roster->ShiftName == "Afternoon") {
                                                    $roster->ShiftColor             = "#FED049";
                                                } elseif ($roster->ShiftName == "Morning") {
                                                    $roster->ShiftColor             = "#014653";
                                                } elseif ($roster->ShiftName == "Evening") {
                                                    $roster->ShiftColor             = "#2EACB3";
                                                } elseif ($roster->ShiftName == "Night") {
                                                    $roster->ShiftColor             = "#9E5CF7";
                                                } else {
                                                    $roster->ShiftColor             = '';
                                                }

                                                if (!empty($roster->InTime_Location) && preg_match('/center=(-?\d+\.\d+),(-?\d+\.\d+)/', $roster->InTime_Location, $matches)) {
                                                    $roster->inTime_lat             = $matches[1];  // Latitude
                                                    $roster->inTime_long            = $matches[2]; // Longitude
                                                } else {
                                                    $roster->inTime_lat             = null;
                                                    $roster->inTime_long            = null;
                                                }

                                                // Extract coordinates from OutTime_Location
                                                if (!empty($roster->OutTime_Location) && preg_match('/center=(-?\d+\.\d+),(-?\d+\.\d+)/', $roster->OutTime_Location, $matches)) {
                                                    $roster->outTime_lat            = $matches[1];  // Latitude
                                                    $roster->outTime_long           = $matches[2]; // Longitude
                                                } else {
                                                    $roster->outTime_lat            = null;
                                                    $roster->outTime_long           = null;
                                                }

                $statusCount            = [ ];

                foreach ($LeaveCategory as $leave) {
                    $statusCount[$leave->leave_type] = 0;
                }


                // Get Employee Leave data
                $EmployeeLeave          = EmployeeLeave::join('leave_categories as t4', 't4.id', '=', 'employees_leaves.leave_category_id')
                                            ->where('employees_leaves.Emp_id', $roster->Emp_id)
                                            ->where('employees_leaves.status', 'Approved')
                                            ->where(function ($query) use ($roster) {
                                                $query->whereDate('employees_leaves.from_date', '<=', $roster->date)
                                                    ->whereDate('employees_leaves.to_date', '>=', $roster->date);
                                            })
                                            ->first(['t4.color', 't4.leave_type', 'employees_leaves.total_days', 'employees_leaves.from_date', 'employees_leaves.to_date', 'employees_leaves.leave_category_id']);

                $roster->LeaveType      = $EmployeeLeave->leave_type ?? $roster->Status;
                $roster->LeaveDays      = $EmployeeLeave->total_days ?? null;
                $roster->LeaveFromDate  = $EmployeeLeave->from_date ?? null;
                $roster->LeaveToDate    = $EmployeeLeave->to_date ?? null;
                $LeaveCategorycolur     = LeaveCategory::where('resort_id', $resort_id)->where("leave_type", $roster->Status)->first(['color']);

                if (isset($roster->Status)) {
                    if (isset($EmployeeLeave->color)) {
                        $roster->LeaveColor     = $EmployeeLeave->color;
                    } elseif (isset($LeaveCategorycolur->color)) {
                        $roster->LeaveColor     = $LeaveCategorycolur->color;
                    } else {

                        $roster->LeaveColor     = "";
                    }
                } else {
                    $roster->LeaveColor         = "#be09af";
                }

                if (isset($statusCount[$roster->Status]))
                {
                    $statusCount[$roster->Status] += 1;
                }
                if (isset($statusCount[$roster->leave_type]))
                {
                    $statusCount[$roster->leave_type] += 1;
                }

                $roster->StatusCount    = $statusCount;
                    if(isset($EmployeeLeave->leave_type)) {
                        $roster->LeaveFirstName     = substr($EmployeeLeave->leave_type, 0, 1);
                    }
                    elseif(isset($roster->Status))
                    {
                        $roster->LeaveFirstName     = substr($roster->Status, 0, 1);
                    }
                    else
                    {
                        $roster->LeaveFirstName     = "-";
                    }
                    return $roster;
                });

            $existingDates = $DutyRoster->pluck('date')->toArray();
            foreach ($datesInWeek as $date) {
                if (!in_array($date, $existingDates)) {
                    // Days with no duty_roster_entries row (e.g. an employee
                    // on long leave who was never given a shift for that
                    // day) used to hardcode LeaveType/LeaveFirstName to
                    // null/"-" here, so an approved Maternity/Annual leave
                    // never showed on exactly the days it was needed most.
                    $placeholderLeave              = static::lookupApprovedLeaveForDate($resort_id, $Employee, $date);
                    $DutyRoster->push((object)[
                        'Status'            => null,
                        'Attd_id'           => null,
                        'Emp_id'            => null,
                        'date'              => $date,
                        'Shift_id'          => null,
                        'DayOfDate'         => Carbon::parse($date)->format('D'),
                        'ShiftName'         => null,
                        'OverTime'          => null,
                        'StartTime'         => null,
                        'EndTime'           => null,
                        'DayWiseTotalHours' => null,
                        'LeaveType'         => $placeholderLeave->leave_type ?? null,
                        'LeaveDays'         => $placeholderLeave->total_days ?? null,
                        'LeaveFromDate'     => $placeholderLeave->from_date ?? null,
                        'LeaveToDate'       => $placeholderLeave->to_date ?? null,
                        'LeaveColor'        => $placeholderLeave->color ?? "",
                        'LeaveFirstName'    => isset($placeholderLeave->leave_type) ? substr($placeholderLeave->leave_type, 0, 1) : "-",
                    ]);
                }
            }
            $DutyRoster = $DutyRoster->sortBy('date')->values();


        }

        if($flag =="Monthwise")
        {
            if($year && $month){
                $startOfMonth           = Carbon::create($year, $month, 1)->startOfMonth()->format('Y-m-d');
                $endOfMonth             = Carbon::create($year, $month, 1)->endOfMonth()->format('Y-m-d');
            } else {
                $startOfMonth           =    $startOfMonth->format('Y-m-d');
                $endOfMonth             =    $endOfMonth->format('Y-m-d');
            }
            $datesInMonth               = [];
            $dateIterator               = Carbon::parse($startOfMonth);
            while ($dateIterator->lte($endOfMonth)) {
                $datesInMonth[]         = $dateIterator->format('Y-m-d');
                $dateIterator->addDay();
            }

                // End of the previous month
                $LeaveCategory          = LeaveCategory::where('resort_id', $resort_id)->get(['leave_type']);
                $DutyRoster             = DutyRoster::join('duty_roster_entries as t2', 't2.Emp_id', '=', 'duty_rosters.Emp_id')
                                            ->join('shift_settings as t1', 't1.id', '=', 't2.Shift_id')
                                            // punches hang on parent_attendaces, not on the roster row: matching t2.id showed another person's location
                                            ->leftJoin('parent_attendaces as pa', function ($join) {
                                                $join->on('pa.Emp_id', '=', 't2.Emp_id')->on('pa.date', '=', 't2.date');
                                            })
                                            ->leftJoin('child_attendaces as t3', 't3.Parent_attd_id', '=', 'pa.id')
                                            ->whereBetween('t2.date', [$startOfMonth, $endOfMonth])
                                            // ->where('duty_rosters.Year', '=', $startOfMonth->format('Y'))
                                            ->where('t1.resort_id', '=', $resort_id)
                                            ->where('duty_rosters.id', '=', $duty_roster_id)
                                            ->orderBy('t2.date', 'asc')
                                            ->groupBy('t2.id')
                                            ->get([
                                                't2.Status', 't2.CheckInCheckOut_Type','t2.id as Attd_id', 't2.Emp_id', 't2.date', 't2.Shift_id', 'duty_rosters.DayOfDate',
                                                't1.ShiftName', 't2.OverTime', 't1.StartTime', 't1.EndTime', 't2.DayWiseTotalHours','t2.CheckingTime','t2.CheckingOutTime','t3.InTime_Location','t3.OutTime_Location'
                                            ])
                                            ->map(function ($roster)    use ($LeaveCategory,$resort_id) {

                                                $roster->TotalTime = static::calculateTotalTime($roster->OverTime, $roster->CheckingTime, $roster->CheckingOutTime);

                                                if ($roster->ShiftName == "Afternoon") {
                                                    $roster->ShiftColor             = "#FED049";
                                                } elseif ($roster->ShiftName == "Morning") {
                                                    $roster->ShiftColor             = "#014653";
                                                } elseif ($roster->ShiftName == "Evening") {
                                                    $roster->ShiftColor             = "#2EACB3";
                                                } elseif ($roster->ShiftName == "Night") {
                                                    $roster->ShiftColor             = "#9E5CF7";
                                                } else {
                                                    $roster->ShiftColor             = '';
                                                }

                                                if (!empty($roster->InTime_Location) && preg_match('/center=(-?\d+\.\d+),(-?\d+\.\d+)/', $roster->InTime_Location, $matches)) {
                                                    $roster->inTime_lat             = $matches[1];  // Latitude
                                                    $roster->inTime_long            = $matches[2]; // Longitude
                                                } else {
                                                    $roster->inTime_lat             = null;
                                                    $roster->inTime_long            = null;
                                                }

                                                // Extract coordinates from OutTime_Location
                                                if (!empty($roster->OutTime_Location) && preg_match('/center=(-?\d+\.\d+),(-?\d+\.\d+)/', $roster->OutTime_Location, $matches)) {
                                                    $roster->outTime_lat            = $matches[1];  // Latitude
                                                    $roster->outTime_long           = $matches[2]; // Longitude
                                                } else {
                                                    $roster->outTime_lat            = null;
                                                    $roster->outTime_long           = null;
                                                }

                $statusCount            = [ ];

                foreach ($LeaveCategory as $leave) {
                    $statusCount[$leave->leave_type] = 0;
                }


                        // Get Employee Leave data
                $EmployeeLeave          = EmployeeLeave::join('leave_categories as t4', 't4.id', '=', 'employees_leaves.leave_category_id')
                                            ->where('employees_leaves.Emp_id', $roster->Emp_id)
                                            ->where('employees_leaves.status', 'Approved')
                                            ->where(function ($query) use ($roster) {
                                                $query->whereDate('employees_leaves.from_date', '<=', $roster->date)
                                                    ->whereDate('employees_leaves.to_date', '>=', $roster->date);
                                            })
                                            ->first(['t4.color', 't4.leave_type', 'employees_leaves.total_days', 'employees_leaves.from_date', 'employees_leaves.to_date', 'employees_leaves.leave_category_id']);

                $roster->LeaveType      = $EmployeeLeave->leave_type ?? $roster->Status;
                $roster->LeaveDays      = $EmployeeLeave->total_days ?? null;
                $roster->LeaveFromDate  = $EmployeeLeave->from_date ?? null;
                $roster->LeaveToDate    = $EmployeeLeave->to_date ?? null;
                $LeaveCategorycolur     = LeaveCategory::where('resort_id', $resort_id)->where("leave_type", $roster->Status)->first(['color']);

                if (isset($roster->Status)) {
                    if (isset($EmployeeLeave->color)) {
                        $roster->LeaveColor     = $EmployeeLeave->color;
                    } elseif (isset($LeaveCategorycolur->color)) {
                        $roster->LeaveColor     = $LeaveCategorycolur->color;
                    } else {

                        $roster->LeaveColor     = "";
                    }
                } else {
                    $roster->LeaveColor         = "#be09af";
                }

                if (isset($statusCount[$roster->Status]))
                {
                    $statusCount[$roster->Status] += 1;
                }
                if (isset($statusCount[$roster->leave_type]))
                {
                    $statusCount[$roster->leave_type] += 1;
                }

                $roster->StatusCount    = $statusCount;
                    if(isset($EmployeeLeave->leave_type)) {
                        $roster->LeaveFirstName     = substr($EmployeeLeave->leave_type, 0, 1);
                    }
                    elseif(isset($roster->Status))
                    {
                        $roster->LeaveFirstName     = substr($roster->Status, 0, 1);
                    }
                    else
                    {
                        $roster->LeaveFirstName     = "-";
                    }
                    return $roster;
                });

            $existingDates = $DutyRoster->pluck('date')->toArray();
            foreach ($datesInMonth as $date) {
                if (!in_array($date, $existingDates)) {
                    // Same gap as the weekly branch above — a day with no
                    // duty_roster_entries row (mid-Maternity-Leave, no shift
                    // ever assigned) must still report the approved leave.
                    $placeholderLeave              = static::lookupApprovedLeaveForDate($resort_id, $Employee, $date);
                    $DutyRoster->push((object)[
                        'Status'            => null,
                        'Attd_id'           => null,
                        'Emp_id'            => null,
                        'date'              => $date,
                        'Shift_id'          => null,
                        'DayOfDate'         => Carbon::parse($date)->format('D'),
                        'ShiftName'         => null,
                        'OverTime'          => null,
                        'StartTime'         => null,
                        'EndTime'           => null,
                        'DayWiseTotalHours' => null,
                        'LeaveType'         => $placeholderLeave->leave_type ?? null,
                        'LeaveDays'         => $placeholderLeave->total_days ?? null,
                        'LeaveFromDate'     => $placeholderLeave->from_date ?? null,
                        'LeaveToDate'       => $placeholderLeave->to_date ?? null,
                        'LeaveColor'        => $placeholderLeave->color ?? "",
                        'LeaveFirstName'    => isset($placeholderLeave->leave_type) ? substr($placeholderLeave->leave_type, 0, 1) : "-",
                    ]);
                }
            }
            $DutyRoster = $DutyRoster->sortBy('date')->values();
        }
        return $DutyRoster;
    }

    /**
     * Approved leave (if any) covering $date for $empId — used to fill in
     * LeaveType/LeaveColor on duty-roster/register days that have no
     * duty_roster_entries row at all (the common case for multi-day leave
     * such as Maternity Leave, where no shift is ever assigned).
     */
    private static function lookupApprovedLeaveForDate($resort_id, $empId, $date)
    {
        return EmployeeLeave::join('leave_categories as t4', 't4.id', '=', 'employees_leaves.leave_category_id')
            ->where('employees_leaves.Emp_id', $empId)
            ->where('employees_leaves.status', 'Approved')
            ->where('t4.resort_id', $resort_id)
            ->whereDate('employees_leaves.from_date', '<=', $date)
            ->whereDate('employees_leaves.to_date', '>=', $date)
            ->first(['t4.color', 't4.leave_type', 'employees_leaves.total_days', 'employees_leaves.from_date', 'employees_leaves.to_date']);
    }

    private static function calculateTotalTime($overTime, $checkingTime, $checkingOutTime)
    {
        $totalMinutes = 0;

        // Calculate difference between CheckingOutTime and CheckingTime
        if ($checkingTime && $checkingOutTime) {
            [$checkInHours, $checkInMinutes]            = explode(':', $checkingTime);
            [$checkOutHours, $checkOutMinutes]          = explode(':', $checkingOutTime);

            $checkInTotal                               = ((int)$checkInHours * 60) + (int)$checkInMinutes;
            $checkOutTotal                              = ((int)$checkOutHours * 60) + (int)$checkOutMinutes;

            // If CheckingOutTime is on the next day
            if ($checkOutTotal < $checkInTotal) {
                $checkOutTotal                          += 24 * 60; // Add 24 hours
            }

            $totalMinutes                               += $checkOutTotal - $checkInTotal;
        }

        $totalHours                                      = floor($totalMinutes / 60);
        $remainingMinutes                                = $totalMinutes % 60;

        return sprintf('%02d:%02d', $totalHours, $remainingMinutes);
    }

    /**
     * Shift color for the duty roster / attendance calendar views on
     * mobile — the only consumer (GetRosterdata/GetOverTime/
     * GetAttandanceRegister, all called exclusively from the API
     * controller; no web controller references this). Originally returned
     * a "createDuty-*" CSS class name, meaningless to the mobile app, and
     * only recognised 4 keyword patterns — any custom/resort-specific
     * shift name (e.g. "Dev test shift", "Asters Shift") fell through to
     * '', so every custom-named shift looked identical (blank/default) on
     * the app regardless of how many distinct shifts existed. Now always
     * returns a real hex color: the 4 keyword patterns keep their
     * original semantic colors, anything else gets a stable color hashed
     * from the shift name — same name always maps to the same color, and
     * different custom names spread across a wider palette instead of all
     * collapsing to the same blank fallback.
     */
    public static function shiftNameColor(?string $shiftName): string
    {
        $name = strtolower((string) $shiftName);
        if ($name === '') {
            return '';
        }
        if (str_contains($name, 'morning') || str_contains($name, 'first')) {
            return '#3B82F6'; // blue
        }
        if (str_contains($name, 'afternoon') || str_contains($name, 'second')) {
            return '#EAB308'; // yellow
        }
        if (str_contains($name, 'evening') || str_contains($name, 'general')) {
            return '#38BDF8'; // sky blue
        }
        if (str_contains($name, 'night')) {
            return '#A855F7'; // purple
        }
        $palette = ['#EF4444', '#F97316', '#22C55E', '#14B8A6', '#6366F1', '#EC4899', '#84CC16', '#0EA5E9', '#F59E0B', '#8B5CF6'];
        return $palette[crc32($name) % count($palette)];
    }

     public static function calculateEWT($taxableIncomeMVR, ?int $resortId = null)
    {
        $brackets = self::ewtBrackets($resortId); // resort's payroll.ewt_brackets policy, else the shared table
        $ewt = 0;

        foreach ($brackets as $bracket) {
            $min = $bracket->min_salary;
            $max = is_null($bracket->max_salary) ? PHP_INT_MAX : $bracket->max_salary;
            $rate = $bracket->tax_rate;

            // Log::info("Bracket: min=$min, max=$max, rate=$rate");

            if ($taxableIncomeMVR > $min) {
                $taxableAmount = min($taxableIncomeMVR, $max) - $min;
                if ($taxableAmount > 0) {
                    $ewt += $taxableAmount * ($rate / 100);
                }
            }
        }

        return max($ewt, 0); // floor at 0
    }

    /** $pensionRate null = the resort's payroll.pension_employee_rate policy (default 7). */
    public static function calculatePension($salaryInMVR, $pensionRate = null, ?int $resortId = null)
    {
        $pensionRate ??= \App\Services\Policy\PolicyResolver::get('payroll.pension_employee_rate', null, null, $resortId);
        return round(($salaryInMVR * $pensionRate) / 100, 2);
    }

    /**
     * Convert amount from stored currency (USD) to display currency based on resort settings.
     * @param float $amount Amount in source currency
     * @param string $sourceCurrency 'USD' or 'MVR' — the currency the amount is stored in
     * @return float Converted amount in the resort's display currency
     */
    public static function convertToDisplayCurrency($amount, $sourceCurrency = 'USD')
    {
        // Sanitize: remove commas and cast to float
        $amount = (float) str_replace(',', '', (string) $amount);

        $resortId = auth()->guard('resort-admin')->user()->resort_id ?? null;
        if (!$resortId) return $amount;

        $settings = self::getCachedResortSettings($resortId);
        if (!$settings) return $amount;

        $displayCurrency = $settings->currency; // 'MVR' or 'Dollar'

        // Per the FX-rate developer reference (May 2026): DollertoMVR
        // (canonical 15.42) is the only stored rate. The MVR→USD direction
        // MUST be derived by division — not by multiplying a stored inverse
        // — to avoid float-truncation drift. The doc's worked example is
        // exactly this case: 7710 × 0.06484 = $499.92 (wrong, what users saw)
        // vs 7710 ÷ 15.42 = $500.00 (correct).
        $dollarToMvr = (float) ($settings->DollertoMVR ?: 15.42);
        if ($dollarToMvr <= 0) $dollarToMvr = 15.42;

        if ($displayCurrency === 'MVR' && strtoupper($sourceCurrency) === 'USD') {
            return round($amount * $dollarToMvr, 2);
        } elseif ($displayCurrency !== 'MVR' && strtoupper($sourceCurrency) === 'MVR') {
            return round($amount / $dollarToMvr, 2);
        }

        return round($amount, 2);
    }

    /**
     * Inverse of convertToDisplayCurrency(): convert an amount the user typed
     * in the resort's *display* currency back into the currency it is *stored*
     * in. Use this when persisting a value from a form whose input was shown
     * in the live display currency.
     *
     * @param float  $displayAmount   Amount as entered in the display currency.
     * @param string $storageCurrency 'MVR' or 'USD' — the currency the column stores.
     * @return float Amount in the storage currency.
     */
    public static function convertToStorageCurrency($displayAmount, $storageCurrency = 'MVR')
    {
        $displayAmount = (float) str_replace(',', '', (string) $displayAmount);

        $resortId = auth()->guard('resort-admin')->user()->resort_id ?? null;
        if (!$resortId) return round($displayAmount, 2);

        $settings = \App\Models\ResortSiteSettings::where('resort_id', $resortId)->first();
        if (!$settings) return round($displayAmount, 2);

        $displayCurrency = $settings->currency; // 'MVR' or 'Dollar'

        // Same canonical-rate rule as convertToDisplayCurrency: derive MVR
        // ↔ USD from a single DollertoMVR (15.42), never from a stored
        // inverse. Without this, round-tripping a value through
        // display→storage loses cents to truncation drift.
        $dollarToMvr = (float) ($settings->DollertoMVR ?: 15.42);
        if ($dollarToMvr <= 0) $dollarToMvr = 15.42;

        // Shown in USD, column stores MVR → USD → MVR.
        if ($displayCurrency !== 'MVR' && strtoupper($storageCurrency) === 'MVR') {
            return round($displayAmount * $dollarToMvr, 2);
        }
        // Shown in MVR, column stores USD → MVR → USD.
        if ($displayCurrency === 'MVR' && strtoupper($storageCurrency) === 'USD') {
            return round($displayAmount / $dollarToMvr, 2);
        }

        // Display currency already equals storage currency — no conversion.
        return round($displayAmount, 2);
    }

    /**
     * Format a date as "d M Y" (e.g. 02 Dec 2025), returning "N/A" for null,
     * empty, or zero dates (0000-00-00) so the UI never shows raw/garbage dates.
     */
    public static function prettyDate($date, $format = 'd M Y')
    {
        if (empty($date) || in_array((string) $date, ['0000-00-00', '0000-00-00 00:00:00'], true)) {
            return 'N/A';
        }
        try {
            return \Carbon\Carbon::parse($date)->format($format);
        } catch (\Throwable $e) {
            return 'N/A';
        }
    }

    /**
     * Single source of truth for a visa fee's "next outstanding" date, so every
     * visa page (Xpat list/details, Renewal, Payment Request) shows the SAME date
     * for the same fee. Prefers the most relevant UNPAID row; when everything is
     * settled it falls back to the latest row so overview columns never go blank.
     *
     *   Work Permit / Quota Slot : ('Due_Date', 'asc')  -> earliest unpaid month
     *   Insurance / Medical      : ('insurance_end_date'|'end_date', 'desc') -> latest unpaid policy
     *
     * @param string $modelClass  Fully-qualified Eloquent model (e.g. \App\Models\WorkPermit::class)
     * @param int    $resortId
     * @param int    $empId
     * @param string $dateCol     Date column to read/order on
     * @param string $order       'asc' (earliest) or 'desc' (latest)
     * @return string|null        The date value, or null when no rows exist
     */
    public static function visaNextDue(string $modelClass, $resortId, $empId, string $dateCol = 'Due_Date', string $order = 'asc')
    {
        $base = $modelClass::where('resort_id', $resortId)
            ->where('employee_id', $empId)
            ->whereNotNull($dateCol);

        $unpaid = (clone $base)
            ->whereRaw("LOWER(COALESCE(Status, '')) <> 'paid'")
            ->orderBy($dateCol, $order)
            ->value($dateCol);
        if (!empty($unpaid)) {
            return $unpaid;
        }
        // Everything is settled (or there's no Status column) — show the latest
        // known date so the overview column still reflects the current expiry.
        return (clone $base)->orderBy($dateCol, 'desc')->value($dateCol);
    }

    /**
     * visaNextDue() for many employees at once: [employee_id => date|null], two grouped queries instead of two per
     * employee. Same rule: earliest ('asc') / latest ('desc') unpaid date, else the latest date of any status.
     */
    public static function visaNextDueMany(string $modelClass, $resortId, array $empIds, string $dateCol = 'Due_Date', string $order = 'asc'): array
    {
        $empIds = array_values(array_unique(array_map('intval', $empIds)));
        if (!$empIds) {
            return [];
        }
        $base = fn () => $modelClass::query()->where('resort_id', $resortId)->whereIn('employee_id', $empIds)->whereNotNull($dateCol)
            ->groupBy('employee_id');
        $pick = $order === 'asc' ? 'MIN' : 'MAX';
        $unpaid = $base()->whereRaw("LOWER(COALESCE(Status, '')) <> 'paid'")
            ->selectRaw("employee_id, {$pick}(`{$dateCol}`) as d")->pluck('d', 'employee_id');
        $latest = $base()->selectRaw("employee_id, MAX(`{$dateCol}`) as d")->pluck('d', 'employee_id');

        $out = [];
        foreach ($empIds as $id) {
            $out[$id] = !empty($unpaid[$id]) ? $unpaid[$id] : ($latest[$id] ?? null);
        }
        return $out;
    }

    /**
     * issue_date / expiry_date (Y-m-d or null) for one visa category (Insurance, Medical_Report, Visa, Work_Permit_Card,
     * Passport_Copy, Work_Permit_Entry_Pass). Structured columns first — the same ones the web visa screens read
     * (employee_insurances, work_permit_medical_renewals via visaNextDue; employees.visa_expiry_date /
     * work_permit_expiry_date) — and the AI-extracted document fields only where no column exists (passport, entry
     * pass, visa issue date). Moved from API ProfileController::visaDates; also used by Leave\LeaveTravelGate.
     */
    public static function visaDocumentDates($employee, string $category): array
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
            $raw = \App\Models\VisaEmployeeExpiryData::where('resort_id', $rid)->where('employee_id', $eid)->where('DocumentName', $doc)->latest('id')->value('Ai_extracted_data');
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
            $expiry = self::visaNextDue($model, $rid, $eid, $end, 'desc');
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

    /**
     * Format amount with currency symbol and conversion.
     * Converts from the stored source currency to the resort's active display
     * currency, then prefixes the current symbol ($ / MVR).
     *
     * @param mixed $amount         Numeric amount (null/empty renders as '-').
     * @param string $sourceCurrency 'USD' or 'MVR' — the currency the amount is stored in.
     * @param int $decimals         Number of decimals to render (payroll uses 2; KPI usually 0).
     */
    public static function formatCurrency($amount, $sourceCurrency = 'USD', $decimals = 2)
    {
        if ($amount === null || $amount === '' || $amount === false) {
            return '-';
        }
        $converted = self::convertToDisplayCurrency($amount, $sourceCurrency);
        return self::GetResortCurrencySymbol() . ' ' . number_format($converted, $decimals);
    }

    /**
     * Format a stored-MVR amount as raw MVR with NO conversion and NO resort
     * currency symbol. The visa module deals in Maldivian rufiyaa (deposits and
     * government fees are paid in MVR), so its figures must always read "MVR …"
     * regardless of the resort's display currency. Use this instead of
     * formatCurrency($x,'MVR') anywhere in the visa module.
     */
    public static function formatMvr($amount, $decimals = 2)
    {
        if ($amount === null || $amount === '' || $amount === false) {
            return '-';
        }
        return 'MVR ' . number_format((float) $amount, $decimals);
    }

    /**
     * Format an amount in whatever currency the REQUEST ITSELF was made in
     * (e.g. payroll_advance.currency, where the employee explicitly picked
     * MVR or USD as the unit they want the advance paid out in) — NO
     * conversion, NO resort display-currency substitution. This is
     * different from formatCurrency(): that helper assumes the amount is
     * stored in a fixed source currency and converts it to whatever the
     * resort displays; here the amount genuinely IS denominated in the
     * requester's chosen currency, so showing anything other than that
     * literal currency's own symbol would misrepresent the amount (128
     * MVR shown as "$128" reads as $128, not the ~$8 it's actually worth).
     */
    public static function formatRequestCurrency($amount, $currency = 'USD', $decimals = 2)
    {
        if ($amount === null || $amount === '' || $amount === false) {
            return '-';
        }
        $currency = strtoupper((string) $currency) === 'MVR' ? 'MVR' : 'USD';
        $symbol = $currency === 'MVR' ? 'MVR' : '$';
        return $symbol . ' ' . number_format((float) $amount, $decimals);
    }

    /**
     * Constrain a query so a nationality column matches a given nationality
     * value even when one side is a demonym and the other a country name —
     * employees store "Indian"/"Russian" while the visa deposit-rate config
     * often holds "India"/"Russia". Matches case-insensitively and allows
     * either side to be a prefix of the other (Indian<->India, Oman<->Omani).
     * $column is supplied by trusted callers only (never user input).
     */
    public static function applyNationalityMatch($query, $nationality, string $column = 'nationality')
    {
        $n = strtolower(trim((string) $nationality));
        return $query->where(function ($w) use ($n, $column) {
            $w->whereRaw("LOWER(TRIM($column)) = ?", [$n])
              ->orWhereRaw("LOWER(TRIM($column)) LIKE CONCAT(?, '%')", [$n])
              ->orWhereRaw("? LIKE CONCAT(LOWER(TRIM($column)), '%')", [$n]);
        });
    }

    /**
     * Live fallback for a single resort_budget_cost row for one month —
     * mirrors BudgetController::computeBudgetCostMonthlyValue so the
     * Liability page can replicate the view-budget "no saved override
     * means compute from template" rule.
     *
     * Inputs: $cost is a row/object from resort_budget_costs.
     * Output: USD amount this cost contributes to the given month.
     */
    public static function computeBudgetCostMonthlyValue($cost, int $month, int $year, bool $isLocal, bool $isMuslim, float $basicSalary, ?int $benefitGridLevel = null, ?string $manningCategory = null): float
    {
        $details = trim((string) ($cost->details ?? 'Both'));
        if ($details === 'Locals Only' && !$isLocal)  return 0.0;
        if ($details === 'Xpat Only'   &&  $isLocal)  return 0.0;
        if ($details === 'Muslim Only' && !$isMuslim) return 0.0;

        // applies_to only exists on resort_nonpermanent_budget_costs rows
        // (Casual & Intern Cost Configuration) — a plain resort_budget_costs
        // row has no such property and $cost->applies_to reads as null,
        // so this is a no-op for every existing Permanent-cost caller.
        // $manningCategory is likewise only passed by callers iterating
        // Casual/Intern employees.
        $appliesTo = $cost->applies_to ?? null;
        if ($appliesTo && $appliesTo !== 'Both' && $manningCategory && $appliesTo !== $manningCategory) {
            return 0.0;
        }

        // Benefit-grade scope (new in 2026-06). When a template is scoped
        // to specific benefit_grid_levels (e.g. Medical Insurance Int'l
        // → "1,8" = EXCOM + GM; OT → "5,6" = SUP + Line Workers), apply
        // it only to employees whose level matches. NULL/empty means
        // "all grades" — backward-compatible with rows that pre-date
        // this column.
        $gridScope = trim((string) ($cost->benefit_grid_levels ?? ''));
        if ($gridScope !== '') {
            $allowed = array_filter(array_map(
                fn($v) => (int) trim($v),
                explode(',', $gridScope)
            ));
            if (!empty($allowed) && !in_array((int) ($benefitGridLevel ?? 0), $allowed, true)) {
                return 0.0;
            }
        }

        $amount = (float) ($cost->amount ?? 0);
        $unit   = strtoupper(trim((string) ($cost->amount_unit ?? 'USD')));
        $freq   = strtolower(trim((string) ($cost->frequency ?? 'Month')));

        // Percentage costs (e.g. Pension 7%) are a % of basic salary.
        $base = ($unit === '%') ? ($basicSalary * $amount / 100) : $amount;

        if (str_contains($freq, 'year'))     return round($base / 12, 2);
        if (str_contains($freq, 'quarter'))  return round($base / 3, 2);
        if (str_contains($freq, 'dai')) {
            $daysInMonth = (int) date('t', mktime(0, 0, 0, $month, 1, $year));
            return round($base * $daysInMonth, 2);
        }
        if (str_contains($freq, 'one time')) {
            return $month === 1 ? round($base, 2) : 0.0;
        }
        // Default: a monthly cost.
        return round($base, 2);
    }

    /**
     * Annual total of one cost (from resort_budget_costs) for one employee —
     * combines explicit saved per-month overrides from
     * resort_employee_budget_cost_configurations with the live fallback
     * (computeBudgetCostMonthlyValue) for any month that has no saved row.
     * Mirrors how Budget → View Budget renders the cell.
     */
    /** Saved budget-cost months per employee, filled only inside withBudgetConfigCache() (null = off). */
    private static ?array $budgetConfigCache = null;

    /**
     * Run a read-only render with saved budget configs loaded once per employee instead of once per employee x cost
     * (annualCostForEmployee is called for every cost column of every row). Never wrap code that saves configs.
     */
    public static function withBudgetConfigCache(callable $fn)
    {
        $previous = self::$budgetConfigCache;
        self::$budgetConfigCache = [];
        try {
            return $fn();
        } finally {
            self::$budgetConfigCache = $previous;
        }
    }

    public static function annualCostForEmployee($resortId, int $year, $cost, $employee): float
    {
        if (self::$budgetConfigCache !== null) {
            $key = "{$resortId}:{$year}:{$employee->id}";
            self::$budgetConfigCache[$key] ??= \DB::table('resort_employee_budget_cost_configurations')
                ->where('employee_id', $employee->id)
                ->where('resort_id', $resortId)
                ->where('year', $year)
                ->get(['resort_budget_cost_id', 'month', 'value'])
                ->groupBy('resort_budget_cost_id')
                ->map(fn ($rows) => $rows->pluck('value', 'month'));
            $savedByMonth = self::$budgetConfigCache[$key]->get($cost->id) ?? collect();
        } else {
            $savedByMonth = \DB::table('resort_employee_budget_cost_configurations')
                ->where('employee_id', $employee->id)
                ->where('resort_id', $resortId)
                ->where('year', $year)
                ->where('resort_budget_cost_id', $cost->id)
                ->pluck('value', 'month');
        }

        // Cost TEMPLATES with amount_unit='MVR' return live-fallback values
        // in MVR; per project convention we always emit USD totals so the
        // display layer can do MVR display at render time. Multiply MVR
        // template values by 1/DollertoMVR to convert to USD before
        // summing — same rule view-budget JS applies via mvrToUsdRate.
        // Saved overrides are USD already and aren't touched.
        $isMvrTemplate = strtoupper(trim((string) ($cost->amount_unit ?? 'USD'))) === 'MVR';
        $mvrToUsdRate  = 1.0;
        if ($isMvrTemplate) {
            $dollarToMvr = (float) (optional(self::getCachedResortSettings($resortId))->DollertoMVR ?: 15.42);
            if ($dollarToMvr <= 0) $dollarToMvr = 15.42;
            $mvrToUsdRate = 1.0 / $dollarToMvr;
        }

        return self::computeAnnualCostFromData($year, $cost, $employee, $savedByMonth->toArray(), $mvrToUsdRate);
    }

    /**
     * Pure (no DB) tail of annualCostForEmployee() — extracted so a
     * batched caller that has already pre-fetched $savedByMonth for many
     * employees at once (see BudgetController::getAllBudgetTotals) can
     * reuse the exact same arithmetic without re-querying per employee.
     * $savedByMonth is [month => value] for this one employee+cost pair.
     */
    public static function computeAnnualCostFromData(int $year, $cost, $employee, array $savedByMonth, float $mvrToUsdRate = 1.0): float
    {
        $isLocal  = self::isLocal($employee);
        $isMuslim = strtolower(trim((string) ($employee->religion    ?? ''))) === 'muslim';
        $basicForPercent = (float) ($employee->basic_salary ?? 0);
        $benefitGridLevel = isset($employee->benefit_grid_level) ? (int) $employee->benefit_grid_level : null;
        $isMvrTemplate = strtoupper(trim((string) ($cost->amount_unit ?? 'USD'))) === 'MVR';
        // WP2 (D2) — Casual/Intern cost lines carry applies_to; this is
        // what lets computeBudgetCostMonthlyValue() actually enforce it,
        // matching LiabilityEstimationController's already-correct pattern.
        $manningCategory = self::manningCategory($employee->employment_type ?? '');

        // WP2 (D2) — a cost line tied to specific positions (see
        // getCachedActiveResortCosts()) never live-computes for an
        // employee outside that list. A saved override always wins
        // regardless (HR entered it explicitly for this person).
        $positionTies = $cost->applies_to_position_ids ?? [];
        $employeePositionId = (int) ($employee->Position_id ?? $employee->position_id ?? 0);
        $ownsThisTie = empty($positionTies) || in_array($employeePositionId, $positionTies, true);

        $total = 0.0;
        for ($m = 1; $m <= 12; $m++) {
            if (isset($savedByMonth[$m])) {
                $total += (float) $savedByMonth[$m];
            } elseif ($ownsThisTie) {
                $val = self::computeBudgetCostMonthlyValue($cost, $m, $year, $isLocal, $isMuslim, $basicForPercent, $benefitGridLevel, $manningCategory);
                if ($isMvrTemplate) $val *= $mvrToUsdRate;
                $total += $val;
            }
        }
        return $total;
    }

    /**
     * Highest budgeted MONTHLY basic salary for a position in this resort —
     * shared by Promotion (warns when new salary exceeds budget) and Salary
     * Increment (same warning when increment + current > budget). Picks the
     * max of (proposed-if-set, else current) across every salary source for
     * that position — active employees, vacant rows, and per-month overrides.
     */
    public static function computeBudgetedSalaryForPosition($resortId, int $positionId, $position = null): float
    {
        if (!$position) {
            $position = \DB::table('resort_positions')->where('id', $positionId)->first(['id', 'dept_id']);
        }
        if (!$position) return 0.0;

        $year   = (int) now()->year;
        $deptId = (int) ($position->dept_id ?? 0);
        $candidates = [];

        // 1. Active employees in this position
        $employees = \DB::table('employees')
            ->where('resort_id', $resortId)
            ->where('Position_id', $positionId)
            ->where('status', 'Active')
            ->get(['id', 'basic_salary', 'proposed_salary']);

        foreach ($employees as $emp) {
            $effective = (float) ($emp->proposed_salary > 0 ? $emp->proposed_salary : ($emp->basic_salary ?? 0));
            if ($effective > 0) $candidates[] = $effective;
        }
        // Per-month overrides of all those employees in one query (only the max is used, so order doesn't matter).
        $monthly = $employees->isEmpty() ? collect() : \DB::table('resort_employee_monthly_salaries')
            ->whereIn('employee_id', $employees->pluck('id'))
            ->where('resort_id', $resortId)
            ->where('year', $year)
            ->get(['current_salary', 'proposed_salary']);
        foreach ($monthly as $m) {
            $eff = (float) ($m->proposed_salary > 0 ? $m->proposed_salary : ($m->current_salary ?? 0));
            if ($eff > 0) $candidates[] = $eff;
        }

        // 2. Vacant budget rows for this position
        $vacants = \DB::table('resort_vacant_budget_costs')
            ->where('resort_id', $resortId)
            ->where('position_id', $positionId)
            ->where('department_id', $deptId)
            ->where('year', $year)
            ->get(['vacant_index', 'basic_salary', 'current_salary']);

        foreach ($vacants as $v) {
            $effective = (float) ($v->current_salary > 0 ? $v->current_salary : ($v->basic_salary ?? 0));
            if ($effective > 0) $candidates[] = $effective;
        }
        $monthly = $vacants->isEmpty() ? collect() : \DB::table('resort_vacant_monthly_salaries')
            ->where('resort_id', $resortId)
            ->where('position_id', $positionId)
            ->where('department_id', $deptId)
            ->where('year', $year)
            ->whereIn('vacant_index', $vacants->pluck('vacant_index'))
            ->get(['current_salary', 'proposed_salary']);
        foreach ($monthly as $m) {
            $eff = (float) ($m->proposed_salary > 0 ? $m->proposed_salary : ($m->current_salary ?? 0));
            if ($eff > 0) $candidates[] = $eff;
        }

        return $candidates ? (float) max($candidates) : 0.0;
    }

    /**
     * Total annual budget across the resort — the canonical "Total Estimated
     * Liability" figure used wherever the headline appears (Initial Liability
     * Estimation page, People Dashboard Liability Tracker card, etc.).
     *
     * Source data MUST match what HR sees on Budget → View Budget:
     *   per-month employee salaries  (override → employees.proposed > current)
     * + per-month employee costs     (saved overrides ∪ live fallback from templates)
     * + per-month vacant salaries    (override → resort_vacant_budget_costs.current > basic)
     * + per-month vacant costs       (resort_vacant_budget_cost_configurations)
     *
     * Both salary buckets prefer the Proposed value when non-zero, falling
     * back to the Current value — mirrors the view-budget render logic.
     */
    /**
     * Canonical per-employee annual budget total in USD.
     *
     * Single source of truth — called by:
     *   • BudgetController::buildLiveConsolidatedArrays   (consolidated-budget page)
     *   • BudgetController::getEmployeeMonthlyData        (view-budget AJAX endpoint)
     *   • Common::computeYearlyBudgetTotal                 (Liability page + headline)
     *
     * Returns the same number regardless of caller, so the three pages
     * can't drift. Before this helper existed, each page had its own
     * aggregator and they kept diverging every time a new cost source
     * was added (allowances, MVR templates, per-month overrides, etc.).
     *
     * Components summed (all USD per project convention):
     *   1. Salary leg — resort_employee_monthly_salaries override per month,
     *      falling back to proposed_salary > 0 then current_salary then
     *      employees.basic_salary.
     *   2. Cost-template leg — saved overrides in
     *      resort_employee_budget_cost_configurations (USD), with live
     *      fallback from resort_budget_costs through
     *      computeBudgetCostMonthlyValue. MVR-unit templates converted to
     *      USD via 1/DollertoMVR.
     *   3. Per-employee allowance leg — employees_allowance rows. MVR rows
     *      converted to USD inside the SUM. Treated as monthly (matches
     *      PayrollController::fetchTimeAttendance) → added once per month.
     *
     * $employee is expected to have: id, basic_salary, proposed_salary,
     * nationality, religion. Pass a stdClass / model row from any source.
     */
    public static function annualBudgetForEmployee($resortId, int $year, $employee): float
    {
        $empId = (int) ($employee->id ?? 0);
        if (!$empId) return 0.0;

        // WP2 (D2/D3) — Casual/Intern are costed ONLY from their applicable
        // Cost Configuration for Casuals & Interns lines. No separate
        // salary leg (the line amount already includes salary — D2) and no
        // Permanent-style allowance leg (employees_allowance is a benefit-
        // grid-driven concept; Casual/Intern never have one — WP1/D1).
        $manningCategory = self::manningCategory($employee->employment_type ?? '');
        if ($manningCategory !== 'Permanent') {
            $nonPermanentCosts = self::getCachedActiveResortCosts($resortId, $manningCategory);
            $total = 0.0;
            foreach ($nonPermanentCosts as $cost) {
                $total += self::annualCostForEmployee($resortId, $year, $cost, $employee);
            }
            return $total;
        }

        // Used by the allowance leg below. The cost-template leg gets its
        // own MVR→USD conversion internally via annualCostForEmployee().
        $dollarToMvr = (float) (optional(self::getCachedResortSettings($resortId))->DollertoMVR ?: 15.42);
        if ($dollarToMvr <= 0) $dollarToMvr = 15.42;

        // -- 1. Salary leg ---------------------------------------------------
        $sharedFallback = (float) (($employee->proposed_salary ?? 0) > 0
            ? $employee->proposed_salary
            : ($employee->basic_salary ?? 0));

        $monthlySalaries = \DB::table('resort_employee_monthly_salaries')
            ->where('employee_id', $empId)
            ->where('resort_id', $resortId)
            ->where('year', $year)
            ->get(['month', 'current_salary', 'proposed_salary'])
            ->keyBy('month');

        $salaryTotal = self::computeAnnualSalaryFromMonthlyOverrides($monthlySalaries->toArray(), $sharedFallback);

        // -- 2. Cost-template leg --------------------------------------------
        // Same active-template list for every employee in this resort —
        // cached the same way as resort_site_settings above rather than
        // re-querying it once per employee.
        $resortCosts = self::getCachedActiveResortCosts($resortId);

        $costTotal = 0.0;
        foreach ($resortCosts as $cost) {
            $costTotal += self::annualCostForEmployee($resortId, $year, $cost, $employee);
        }

        // -- 3. Per-employee allowance leg -----------------------------------
        $allowanceMonthly = (float) \DB::table('employees_allowance')
            ->where('employee_id', $empId)
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN amount_unit = 'MVR' "
              . "THEN amount * (1.0 / {$dollarToMvr}) ELSE amount END), 0) as total"
            )
            ->value('total');
        $allowanceTotal = $allowanceMonthly * 12;

        return $salaryTotal + $costTotal + $allowanceTotal;
    }

    /**
     * Canonical per-vacant-slot annual budget total in USD.
     *
     * Vacant slots have no per-employee allowance leg (they don't exist
     * as employees yet). Salary + cost configs only.
     *
     * $vacant is expected to have: id, position_id, department_id,
     * vacant_index, basic_salary, current_salary. Typically a row from
     * resort_vacant_budget_costs.
     */
    public static function annualBudgetForVacantSlot($resortId, int $year, $vacant): float
    {
        $vacantId = (int) ($vacant->id ?? 0);
        $positionId   = (int) ($vacant->position_id ?? 0);
        $departmentId = (int) ($vacant->department_id ?? 0);
        $vacantIndex  = (int) ($vacant->vacant_index ?? 0);
        if (!$vacantId || !$positionId || !$departmentId) return 0.0;

        // WP2.2 — vacant Casual/Intern slots were always costed via
        // resort_vacant_budget_cost_configurations.resort_budget_cost_id,
        // which only ever points at Permanent cost lines (no UI or schema
        // support exists to save a Casual/Intern-specific per-slot
        // override, and using the same numeric id space would collide with
        // an unrelated Permanent cost line anyway). D2/D3: Casual/Intern
        // have no separate salary leg (line amount already includes
        // salary) — computed directly from the applicable cost lines,
        // position-tied, same as annualBudgetForEmployee()'s non-Permanent
        // branch.
        // resort_positions.employee_category is already the canonical
        // 'Casual'/'Intern'/null (Permanent) — same values
        // getCachedActiveResortCosts()/forCategory() expect directly, no
        // employment_type-string mapping needed here.
        $vacantManningCategory = \DB::table('resort_positions')->where('id', $positionId)->value('employee_category') ?: 'Permanent';
        if ($vacantManningCategory !== 'Permanent') {
            $nonPermanentCosts = self::getCachedActiveResortCosts($resortId, $vacantManningCategory);
            $total = 0.0;
            foreach ($nonPermanentCosts as $cost) {
                $ties = $cost->applies_to_position_ids ?? [];
                if (!empty($ties) && !in_array($positionId, $ties, true)) {
                    continue;
                }
                $isMvrTemplate = strtoupper(trim((string) ($cost->amount_unit ?? 'USD'))) === 'MVR';
                $mvrToUsdRate = 1.0;
                if ($isMvrTemplate) {
                    $dollarToMvr = (float) (optional(self::getCachedResortSettings($resortId))->DollertoMVR ?: 15.42);
                    if ($dollarToMvr <= 0) $dollarToMvr = 15.42;
                    $mvrToUsdRate = 1.0 / $dollarToMvr;
                }
                for ($m = 1; $m <= 12; $m++) {
                    $val = self::computeBudgetCostMonthlyValue($cost, $m, $year, false, false, 0.0, null, $vacantManningCategory);
                    $total += $isMvrTemplate ? $val * $mvrToUsdRate : $val;
                }
            }
            return $total;
        }

        // -- 1. Salary leg ---------------------------------------------------
        // Per legacy ResortVacantBudgetCost mapping:
        //   basic_salary  = Current
        //   current_salary = Proposed
        $sharedFallback = (float) (($vacant->current_salary ?? 0) > 0
            ? $vacant->current_salary
            : ($vacant->basic_salary ?? 0));

        $monthlySalaries = \DB::table('resort_vacant_monthly_salaries')
            ->where('resort_id', $resortId)
            ->where('position_id', $positionId)
            ->where('department_id', $departmentId)
            ->where('vacant_index', $vacantIndex)
            ->where('year', $year)
            ->get(['month', 'current_salary', 'proposed_salary'])
            ->keyBy('month');

        $salaryTotal = self::computeAnnualSalaryFromMonthlyOverrides($monthlySalaries->toArray(), $sharedFallback);

        // -- 2. Cost-template leg --------------------------------------------
        // Vacant cost configs are SAVED rows only — there's no live-template
        // fallback because the slot has no employee context (nationality /
        // religion) for the Locals/Xpat/Muslim filter. Matches view-budget's
        // getVacantMonthlyData behaviour.
        $costTotal = (float) \DB::table('resort_vacant_budget_cost_configurations')
            ->where('resort_id', $resortId)
            ->where('year', $year)
            ->where('vacant_budget_cost_id', $vacantId)
            ->sum('value');

        return $salaryTotal + $costTotal;
    }

    /**
     * Pure (no DB) salary-leg loop shared by annualBudgetForEmployee() and
     * annualBudgetForVacantSlot() — previously duplicated identically in
     * both. Extracted so (a) there's only one copy to maintain, and (b) a
     * batched caller that has already pre-fetched $monthlySalariesByMonth
     * for many employees/vacants at once (see
     * BudgetController::getAllBudgetTotals) can reuse the exact same
     * arithmetic without re-querying per employee/vacant.
     *
     * $monthlySalariesByMonth is [month => row] where row has
     * ->proposed_salary / ->current_salary (or is absent for that month).
     * $sharedFallback is the value to use for any month with no override —
     * callers compute this from their own proposed/current-salary
     * precedence (employee: proposed_salary ?? basic_salary; vacant:
     * current_salary ?? basic_salary — see each caller for the exact
     * legacy column mapping).
     */
    public static function computeAnnualSalaryFromMonthlyOverrides(array $monthlySalariesByMonth, float $sharedFallback): float
    {
        $total = 0.0;
        for ($m = 1; $m <= 12; $m++) {
            $row = $monthlySalariesByMonth[$m] ?? null;
            if ($row) {
                $total += (float) (($row->proposed_salary ?? 0) > 0
                    ? $row->proposed_salary
                    : (($row->current_salary ?? 0) > 0
                        ? $row->current_salary
                        : $sharedFallback));
            } else {
                $total += $sharedFallback;
            }
        }
        return $total;
    }

    public static function computeYearlyBudgetTotal($resortId, int $year): float
    {
        // -- 1. Employee salaries --------------------------------------------
        // Pull nationality + religion alongside salary fields so annualCostForEmployee()
        // below can correctly apply Locals/Xpat/Muslim filtering on the template fallback.
        $activeEmployees = \DB::table('employees')
            ->where('resort_id', $resortId)
            ->where('status', 'Active')
            ->get(['id', 'basic_salary', 'proposed_salary', 'nationality', 'religion', 'benefit_grid_level']);

        $empMonthlyOverrides = \DB::table('resort_employee_monthly_salaries')
            ->where('resort_id', $resortId)
            ->where('year', $year)
            ->get(['employee_id', 'month', 'current_salary', 'proposed_salary'])
            ->groupBy('employee_id');

        $employeeSalaryTotal = 0.0;
        foreach ($activeEmployees as $emp) {
            $sharedFallback = (float) ($emp->proposed_salary > 0
                ? $emp->proposed_salary
                : ($emp->basic_salary ?? 0));

            $monthsByMonth = $empMonthlyOverrides->get($emp->id, collect())->keyBy('month');
            for ($m = 1; $m <= 12; $m++) {
                $monthly = $monthsByMonth->get($m);
                if ($monthly) {
                    $effective = (float) ($monthly->proposed_salary > 0
                        ? $monthly->proposed_salary
                        : ($monthly->current_salary > 0
                            ? $monthly->current_salary
                            : $sharedFallback));
                } else {
                    $effective = $sharedFallback;
                }
                $employeeSalaryTotal += $effective;
            }
        }

        // -- 2. Employee per-month cost configurations -----------------------
        // Sum saved overrides + live fallback (per template definition) the
        // same way view-budget renders each cell. The simple
        // sum('value') previously missed every employee × cost × month with
        // no explicit override, so the headline was massively understated.
        $resortCosts = \DB::table('resort_budget_costs')
            ->where('resort_id', $resortId)
            ->where('status', 'active')
            ->get(['id', 'particulars', 'cost_title', 'amount', 'amount_unit', 'cost_type', 'frequency', 'details']);

        $employeeCostTotal = 0.0;
        foreach ($activeEmployees as $emp) {
            foreach ($resortCosts as $cost) {
                $employeeCostTotal += self::annualCostForEmployee($resortId, $year, $cost, $emp);
            }
        }

        // -- 3. Vacant salaries ----------------------------------------------
        $vacants = \DB::table('resort_vacant_budget_costs')
            ->where('resort_id', $resortId)
            ->where('year', $year)
            ->get(['id', 'position_id', 'department_id', 'vacant_index', 'basic_salary', 'current_salary']);

        // Stale-vacant filter REMOVED at user's request to align Liability
        // headline with the Consolidated Budget total. The two pages now
        // share the same semantic: "full budgeted commitment for the
        // year" — every resort_vacant_budget_costs row HR ever created
        // counts toward the total. Stale rows (slot filled after the
        // vacant row was created) inflate the headline by their salary +
        // cost configs, which matches what consolidated already shows.
        //
        // If a user reports a vacant they expected to be dropped, the
        // resolution is to delete that orphaned resort_vacant_budget_costs
        // row at source rather than filtering it out of aggregators. The
        // consolidated view exposes the per-row breakdown so HR can drill
        // in and clean up.

        $vacantMonthlyOverrides = \DB::table('resort_vacant_monthly_salaries')
            ->where('resort_id', $resortId)
            ->where('year', $year)
            ->get(['position_id', 'department_id', 'vacant_index', 'month', 'current_salary', 'proposed_salary'])
            ->groupBy(fn($r) => $r->position_id . '|' . $r->department_id . '|' . $r->vacant_index);

        $vacantSalaryTotal = 0.0;
        foreach ($vacants as $v) {
            // Per legacy ResortVacantBudgetCost mapping: basic_salary = Current,
            // current_salary = Proposed.
            $sharedFallback = (float) ($v->current_salary > 0
                ? $v->current_salary
                : ($v->basic_salary ?? 0));

            $key = $v->position_id . '|' . $v->department_id . '|' . $v->vacant_index;
            $monthsByMonth = $vacantMonthlyOverrides->get($key, collect())->keyBy('month');
            for ($m = 1; $m <= 12; $m++) {
                $monthly = $monthsByMonth->get($m);
                if ($monthly) {
                    $effective = (float) ($monthly->proposed_salary > 0
                        ? $monthly->proposed_salary
                        : ($monthly->current_salary > 0
                            ? $monthly->current_salary
                            : $sharedFallback));
                } else {
                    $effective = $sharedFallback;
                }
                $vacantSalaryTotal += $effective;
            }
        }

        // -- 4. Vacant per-month cost configurations -------------------------
        // Same stale-filter as above — only sum configs whose parent
        // vacant row survived the headcount check.
        $survivingVacantIds = $vacants->pluck('id')->all();
        $vacantCostTotal = empty($survivingVacantIds) ? 0.0 : (float) \DB::table('resort_vacant_budget_cost_configurations')
            ->where('resort_id', $resortId)
            ->where('year', $year)
            ->whereIn('vacant_budget_cost_id', $survivingVacantIds)
            ->sum('value');

        // -- 5. Per-employee allowance leg -----------------------------------
        // Matches annualBudgetForEmployee()'s third leg. Without this, the
        // Liability headline diverges from view-budget / consolidated-budget
        // by the sum of every active employee's employees_allowance × 12.
        $dollarToMvr = (float) (\DB::table('resort_site_settings')
            ->where('resort_id', $resortId)
            ->value('DollertoMVR') ?: 15.42);
        if ($dollarToMvr <= 0) $dollarToMvr = 15.42;
        $empIds = $activeEmployees->pluck('id')->all();
        $allowanceMonthlySum = empty($empIds) ? 0.0 : (float) \DB::table('employees_allowance')
            ->whereIn('employee_id', $empIds)
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN amount_unit = 'MVR' "
              . "THEN amount * (1.0 / {$dollarToMvr}) ELSE amount END), 0) as total"
            )
            ->value('total');
        $allowanceTotal = $allowanceMonthlySum * 12;

        return $employeeSalaryTotal + $employeeCostTotal + $vacantSalaryTotal + $vacantCostTotal + $allowanceTotal;
    }

    public static function getDisplayCurrency()
    {
        $resortId = auth()->guard('resort-admin')->user()->resort_id ?? null;
        if (!$resortId) return 'USD';
        $settings = \App\Models\ResortSiteSettings::where('resort_id', $resortId)->first();
        return ($settings && $settings->currency === 'MVR') ? 'MVR' : 'USD';
    }

    public static function getUsdToMvrRate()
    {
        $resortId = auth()->guard('resort-admin')->user()->resort_id ?? null;
        if (!$resortId) return 15.42;
        $settings = \App\Models\ResortSiteSettings::where('resort_id', $resortId)->first();
        return $settings ? (float) $settings->DollertoMVR : 15.42;
    }

    // Month picker options for the advance-salary "move this installment"
    // dropdown (AdvanceSalaryController::show and
    // AdvanceSalaryRepaymentTrackerController::show, both feeding the same
    // AdvanceSalaryRepaymentTrackerController::update endpoint). Always
    // starts from today unless a still-Pending installment's repayment_date
    // is already in the past — an overdue Pending row must stay selectable
    // instead of falling outside a "today forward" window.
    public static function advanceSalaryAvailableMonths($payrollAdvanceId, $futureMonths = 36)
    {
        $currentMonth = Carbon::now()->startOfMonth();

        $earliestPending = \App\Models\PayrollRecoverySchedule::where('payroll_advance_id', $payrollAdvanceId)
            ->where('status', 'Pending')
            ->orderBy('repayment_date')
            ->value('repayment_date');

        $startMonth = $earliestPending ? Carbon::parse($earliestPending)->startOfMonth() : $currentMonth;
        if ($startMonth->gt($currentMonth)) {
            $startMonth = $currentMonth;
        }

        $totalMonths = (int) $startMonth->diffInMonths($currentMonth, true) + $futureMonths;

        $availableMonths = [];
        for ($i = 0; $i < $totalMonths; $i++) {
            $availableMonths[] = $startMonth->copy()->addMonths($i)->format('F Y');
        }
        return $availableMonths;
    }

    /**
     * Overlay AI-written body + recommendation onto pre-computed dashboard
     * insight cards (FastAPI /dashboard_insights, or /ta_insights). Numbers stay
     * authoritative (computed by the caller); the LLM only narrates them.
     *
     * People AI §2: no AI call inside a page GET. The AI answer is stored in the
     * Cache keyed by resort + sha256 of the exact card payload. A hit overlays it
     * now; a miss queues App\Jobs\GenerateDashboardInsightsAi and returns the
     * computed bodies with an '_ai_pending' marker, which applyDashboardAi()
     * resolves on a later page load once the job has stored the answer.
     *
     * @param array  $insights  keyed by card key; each ['title','body','details'?]
     * @param string $domain    analyst persona, e.g. 'leave management', 'payroll' ('' for ta_insights)
     * @param array  $cardKeys  which keys to enrich
     */
    public static function enrichDashboardInsights(array $insights, string $domain, array $cardKeys, string $endpoint = 'dashboard_insights'): array
    {
        $cards = [];
        foreach ($cardKeys as $k) {
            if (!isset($insights[$k])) continue;
            $cards[] = [
                'key'     => $k,
                'title'   => $insights[$k]['title'] ?? '',
                'body'    => $insights[$k]['body'] ?? '',
                'details' => $insights[$k]['details'] ?? (object) [],
            ];
        }
        if (empty($cards)) return $insights;

        // USD by default (figures stored in USD); MVR when the resort switched.
        $currency = 'USD';
        try { $currency = self::getDisplayCurrency() ?: 'USD'; } catch (\Throwable $e) {}

        $payload = ($domain !== '' ? ['domain' => $domain] : []) + [
            'resort_country' => 'Maldives',
            'currency'       => $currency,
            'cards'          => $cards,
        ];

        $resortId = (int) (auth()->guard('resort-admin')->user()->resort_id ?? 0);
        $cacheKey = 'dashboard_ai:' . $resortId . ':' . hash('sha256', $endpoint . json_encode($payload));

        $aiCards = \Cache::get($cacheKey);
        if (is_array($aiCards)) {
            return self::overlayDashboardAi($insights, $aiCards, $cardKeys);
        }
        $pending = ['key' => $cacheKey, 'cards' => $cardKeys, 'resort_id' => $resortId, 'endpoint' => $endpoint, 'payload' => $payload];
        self::queueDashboardAi($pending);
        $insights['_ai_pending'] = $pending;
        return $insights;
    }

    /** One queued job per payload, however many page loads see the miss; a failed run is retried after the lock expires. */
    private static function queueDashboardAi(array $p): void
    {
        if (\Cache::add($p['key'] . ':queued', 1, now()->addMinutes(15))) {
            \App\Jobs\GenerateDashboardInsightsAi::dispatch((int) $p['resort_id'], (string) $p['endpoint'], (array) $p['payload'], (string) $p['key']);
        }
    }

    /** Overlay a stored dashboard AI answer queued by enrichDashboardInsights(); drops the marker either way. */
    public static function applyDashboardAi(array $insights): array
    {
        $pending = $insights['_ai_pending'] ?? null;
        unset($insights['_ai_pending']);
        if (!is_array($pending) || empty($pending['key'])) {
            return $insights;
        }
        $aiCards = \Cache::get($pending['key']);
        if (is_array($aiCards)) {
            return self::overlayDashboardAi($insights, $aiCards, (array) ($pending['cards'] ?? []));
        }
        if (isset($pending['payload'], $pending['endpoint'])) {
            self::queueDashboardAi($pending);
        }
        return $insights;
    }

    private static function overlayDashboardAi(array $insights, array $aiCards, array $cardKeys): array
    {
        foreach ($cardKeys as $k) {
            if (!isset($insights[$k]) || empty($aiCards[$k]) || !is_array($aiCards[$k])) continue;
            $body = trim((string) ($aiCards[$k]['body'] ?? ''));
            $rec  = trim((string) ($aiCards[$k]['recommendation'] ?? ''));
            if ($body !== '') $insights[$k]['body'] = $body;
            if ($rec !== '')  $insights[$k]['recommendation'] = $rec;
            $insights[$k]['ai'] = ($body !== '' || $rec !== '');
        }
        return $insights;
    }

    /** ai_usage row for a call to the Python AI service (no token counts there). */
    public static function recordAiServiceUsage(?int $resortId, string $endpoint, float $startedAt, bool $ok): void
    {
        \App\Services\Ai\AiUsage::record([
            'resort_id'   => $resortId,
            'feature'     => 'ai_service.' . $endpoint,
            'provider'    => 'ai_service',
            'model'       => null,
            'duration_ms' => (int) ((microtime(true) - $startedAt) * 1000),
            'status'      => $ok ? 'ok' : 'error',
        ]); // user_id: AiUsage takes the signed-in resort admin (null in a job)
    }

    /**
     * Compute the Employee Withholding Tax (EWT) deduction for a single
     * month, given the employee's monthly gross remuneration in MVR.
     *
     * Progressive — the tax is the sum of (slice × bracket rate) for
     * each band the salary crosses, NOT a flat rate on the whole amount.
     *
     * Returns 0 if salary is below the first taxable band, or if the
     * `ewt_brackets_mvr` config is empty / malformed (defensive — better
     * to deduct nothing than to error out the payroll calc).
     *
     * Currently INFORMATIONAL only — surfaced on the Employee profile
     * as an indicative figure. Payroll does not yet deduct EWT
     * automatically; wire this into PayrollController::fetchTimeAttendance
     * once the user confirms the bracket figures against the latest MIRA
     * notice and signs off on the deduction line item rendering.
     *
     * @param float $monthlyGrossMvr Employee's monthly gross salary in MVR.
     * @return float Monthly EWT deduction in MVR.
     */
    public static function computeEwtDeduction(float $monthlyGrossMvr): float
    {
        if ($monthlyGrossMvr <= 0) return 0.0;

        $brackets = config('settings.ewt_brackets_mvr', []);
        if (empty($brackets) || !is_array($brackets)) return 0.0;

        $tax = 0.0;
        $previousCeiling = 0.0;
        foreach ($brackets as $bracket) {
            $ceiling = $bracket['upto'] ?? null; // null = open-ended top band
            $rate    = (float) ($bracket['rate'] ?? 0);

            if ($ceiling === null) {
                // Top band — anything still uncovered.
                $sliceAmount = $monthlyGrossMvr - $previousCeiling;
                if ($sliceAmount > 0) {
                    $tax += $sliceAmount * $rate;
                }
                break;
            }

            $sliceTop = min((float) $ceiling, $monthlyGrossMvr);
            $sliceAmount = $sliceTop - $previousCeiling;
            if ($sliceAmount > 0) {
                $tax += $sliceAmount * $rate;
            }
            $previousCeiling = (float) $ceiling;
            if ($monthlyGrossMvr <= $ceiling) break;
        }
        return round($tax, 2);
    }

    /**
     * employees.id of those due a share of the month's service-charge pool: Permanent (never Intern/Casual), not
     * already paid out in a finalized F&F settlement, on an active benefit grid with service charge. Used by the
     * payroll calculation (PayrollController::computePayroll) and the demo payroll seeder.
     */
    /**
     * The AES-256 key for tenant document encryption (raw SHA-256 of ENCRYPTION_KEY). Audit run-3 §4: with the key
     * empty every document was encrypted with a publicly known key (sha256 of ''), so refuse instead.
     */
    public static function fileEncryptionKey(): string
    {
        $secret = (string) config('app.file_encryption_key');
        if (trim($secret) === '') {
            throw new \RuntimeException('ENCRYPTION_KEY is not set — documents cannot be encrypted or opened.');
        }
        return hash('sha256', $secret, true);
    }

    public static function serviceChargeEligibleIds($resortId, array $employeeIds): array
    {
        $employees = \App\Models\Employee::where('resort_id', $resortId)->whereIn('id', $employeeIds)->get(['id', 'rank', 'benefit_grid_level', 'Position_id', 'employment_type']);
        $settled = DB::table('final_settlements')->whereIn('employee_id', $employees->pluck('id')->all())
            ->where('status', 'finalized')->pluck('employee_id')->flip()->all();
        $ids = [];
        foreach ($employees as $employee) {
            if (isset($settled[$employee->id]) || self::manningCategory($employee->employment_type ?? '') !== 'Permanent') {
                continue;
            }
            $grade = self::resolveEmpGrade($resortId, $employee->rank, $employee->benefit_grid_level, $employee->Position_id);
            if (\App\Models\ResortBenifitGrid::where('resort_id', $resortId)->where('emp_grade', $grade)->where('service_charge', 1)->where('status', 'Active')->exists()) {
                $ids[] = (int) $employee->id;
            }
        }
        return $ids;
    }

    public static function getServiceCharge($employee_id, $resortId, $payrollId, $employee = null){
        // $resortId was accepted but never used — payroll_service_charges
        // has no resort_id column of its own, so ownership is verified via
        // its parent payroll row instead.

        // §34 — Interns never get service charge. Guarded here (not just at
        // the write side) so a stale row saved before this guard existed
        // can't still pay out through any of this function's callers
        // (earnings fold-in, pension/EWT calc).
        // WP9 — both live callers already hold this employee in memory
        // (looping a payroll run of N employees); re-querying it here was a
        // redundant N+1. Pass it in via $employee to skip the lookup.
        $employee = $employee ?? Employee::find($employee_id);
        if ($employee && self::manningCategory($employee->employment_type ?? '') === 'Intern') {
            return 0;
        }

        $service_charge = PayrollServiceCharge::join('payroll', 'payroll.id', '=', 'payroll_service_charges.payroll_id')
            ->where('payroll_service_charges.payroll_id', $payrollId)
            ->where('payroll_service_charges.employee_id', $employee_id)
            ->where('payroll.resort_id', $resortId)
            ->first(['payroll_service_charges.*']);

        return $service_charge ? (float) $service_charge['service_charge_amount'] : 0;
    }

    public static function getMonthlyAllowances($employeeType, $resort_id, $basic_salary,$frequency,$getformated = 0) {
		// Start with basic salary as the base cost
		$totalCost = $basic_salary;

		$data = DB::table('resort_budget_costs')
			->where('resort_id', $resort_id)
			->where('status', 'active')
			->where("particulars", "!=", "Basic Salary")
			->where('cost_title', 'Operational Cost')
            ->where('frequency',$frequency)
			->where(function ($query) use ($employeeType, $resort_id) {
				// $employeeType: 'local' / 'expat', or a nationality (checked against the resort's local_nationality policy).
				if ($employeeType !== 'local' && self::residencyTypeFor($employeeType, $resort_id) !== 'local') {
					$query->where('details', 'Xpat Only')
						->orWhere('details', 'Both');
				} else {
					$query->where('details', 'Locals Only')
						->orWhere('details', 'Both');
				}
			})
			->get();
        // dd($data);

		foreach ($data as $c) {
			$frequency = ucfirst(strtolower($c->frequency));
			$amount = $c->amount;
			$unit = $c->amount_unit;
			$headcount = 1;

			switch ($frequency) {
				case 'Monthly':
					if ($unit == '%' && $basic_salary) {
						$totalCost += (($basic_salary * $amount) / 100) * $headcount;
					} else {
						$totalCost += $amount * $headcount;
					}
					break;
			}
		}

        if($getformated !=0)
        {
            return number_format($totalCost, 2);
        }
        else
        {
        	return $totalCost;
        }
	}
    /**
     * Audit 2026-12-23 C2 (rule 9): the next case number counts every row ever written — soft-deleted ones too
     * (the unique index covers them) — so a number is never handed out twice; was "newest visible row + 1",
     * which re-issued a deleted case's number and failed every filing after it. lockForUpdate serialises two
     * filings when the caller is inside a transaction (both callers are). One sequence across organizations:
     * the unique index and the string lookups on these numbers (witnesses, investigation entries) are global.
     */
    public static function getGriveanceID()
    {
        $last = (int) GrivanceSubmissionModel::withTrashed()->lockForUpdate()
            ->max(DB::raw("CAST(SUBSTRING_INDEX(Grivance_id, '-', -1) AS UNSIGNED)"));
        return "GR-" . str_pad($last + 1, 4, "0", STR_PAD_LEFT);
    }

    public static function getDisciplinaryID()
    {
        $last = (int) disciplinarySubmit::withoutGlobalScopes()->lockForUpdate()   // cases still waiting for approval count too
            ->max(DB::raw("CAST(SUBSTRING_INDEX(Disciplinary_id, '-', -1) AS UNSIGNED)"));
        return "Disciplinary-" . str_pad($last + 1, 4, "0", STR_PAD_LEFT);
    }
    public static function PartOfCommitteeMember($id,$resort_id)
    {

        $data = GrivanceInvestigationModel::join('grievance_committee_member_parents as t1','t1.id',"=","grivance_investigation_models.Committee_id")
                                            ->join('grievance_committee_member_children as t2','t2.Parent_id',"=","t1.id")
                                            ->where('t1.resort_id',$resort_id)
                                            ->where("t2.Committee_Member_Id",$id)
                                            ->get(['t1.id']);
                            $array=[];
                                            foreach($data as $d)
                                            {
                                                $array[]= $d->id;
                                            }

                                            return $array;
    }

    /**
     * W2-F (founder rule 2026-12-12): who reviews grievances. Master admin, rank 3 (HR), anyone in the HR
     * department, or the designated HR position. Page permission is checked separately (the resort's choice).
     * Not the GM — the GM only sees cases escalated to them ({@see scopeGrievancesForViewer}).
     */
    public static function isGrievanceHR($employee = null): bool
    {
        if ($employee === null) {
            $user = \Auth::guard('resort-admin')->user();
            if (!$user) return false;
            if (($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)) {
                return true;
            }
            $employee = $user->GetEmployee ?? null;
        }
        if (!$employee) return false;
        $rank = (int) $employee->rank;
        $hrDept = $rank !== 8 && self::isHRDepartment($employee->Dept_id ?? null, $employee->resort_id ?? null);
        if (($hrDept && in_array($rank, [1, 2, 4], true)) || self::holdsDesignatedHrPosition($employee)) {
            return true;
        }
        if ($rank !== 3 && !$hrDept) return false;
        // Rank 3 and other HR-department staff: on the portal the resort's Grievance page permission decides;
        // the mobile app has no page grid (no portal login there).
        $me = optional(\Auth::guard('resort-admin')->user())->GetEmployee;
        if ($me && (int) $me->id === (int) $employee->id) {
            return self::checkRouteWisePermission('GrievanceAndDisciplinery.grivance.GrivanceIndex', config('settings.resort_permissions.view'));
        }
        return !\Auth::guard('resort-admin')->check();
    }

    /**
     * W2-F: limit a grievance_submission_models query to the cases $employee may see — all for grievance HR,
     * escalated (SentToGM) ones for the GM, and those assigned to a committee $employee sits on.
     * $employee null = the logged-in portal user.
     */
    public static function scopeGrievancesForViewer($query, $employee = null)
    {
        if ($employee === null) {
            if (self::isGrievanceHR()) return $query;
            $employee = optional(\Auth::guard('resort-admin')->user())->GetEmployee;
        } elseif (self::isGrievanceHR($employee)) {
            return $query;
        }
        $empId = $employee->id ?? 0;
        $isGm = $employee && (int) $employee->rank === 8;
        $committeeIds = GrievanceCommitteeMemberChild::where('Committee_Member_Id', $empId)->pluck('Parent_id');
        // Audit 2026-12-23 H6 (rule 3): the complainant never opens their own case through a committee seat.
        $query->where(fn ($q) => $q->whereNull('grivance_submission_models.Employee_id')
            ->orWhere('grivance_submission_models.Employee_id', '!=', $empId));
        return $query->where(function ($q) use ($isGm, $committeeIds) {
            $q->whereIn('grivance_submission_models.id', GrivanceInvestigationModel::whereIn('Committee_id', $committeeIds)->select('Grievance_s_id'))
              ->orWhereIn('grivance_submission_models.Committee_id', $committeeIds);
            if ($isGm) {
                $q->orWhere('grivance_submission_models.SentToGM', 'Yes');
            }
        });
    }

    /** W2-F / R11-M3: one grievance case, same rule as {@see scopeGrievancesForViewer}. */
    public static function canAccessGrievance($grievance, $employee = null): bool
    {
        if (!$grievance) return false;
        return self::scopeGrievancesForViewer(
            GrivanceSubmissionModel::where('grivance_submission_models.id', $grievance->id), $employee
        )->exists();
    }

    /** W2-F: may $viewerEmployeeId see who filed this grievance (confidential/anonymous unless disclosed to them). */
    public static function canViewGrievanceIdentity($grievance, $viewerEmployeeId): bool
    {
        $to = $grievance->Identity_Disclosed_To ?? [];
        if (!is_array($to)) $to = json_decode($to ?: '[]', true) ?: [];
        return !in_array($grievance->Grivance_Submission_Type, ['Yes', 'No'], true)
            || in_array($viewerEmployeeId, $to);
    }

    public static function ResortNotification($user_id,$resort_id)
    {
        // Notifications are always scoped to the explicit recipient (user_id).
        // Broadcasts (e.g. HR/EXCOM/GM) must be created as per-recipient rows by the sender
        // so that other departments don't see notifications addressed to someone else.
        $query = ResortNotification::join('employees as t1',"t1.id","=","resort_notifications.user_id")
        ->join('resort_admins as t2',"t2.id","=","t1.Admin_Parent_id")
        ->where("resort_notifications.resort_id", $resort_id)
        ->where('resort_notifications.status', 'unread')
        ->where("resort_notifications.user_id", $user_id)
        // Shopkeeper notifications share user_id but hold a shopkeeper id — never an employee's.
        ->where(fn ($q) => $q->whereNull('resort_notifications.module')->orWhere('resort_notifications.module', '!=', 'Staff Shop'));

        // Sticky admin notices pinned to the top of the bell.
        $r = $query
            ->orderByDesc('resort_notifications.is_sticky')
            ->orderByDesc('resort_notifications.created_at')
            ->take(10)
            ->get(['resort_notifications.*','t2.id as Parentid']);
        $string='';

        if($r->isNotEmpty())
        {
            foreach($r as $ak)
            {
                $notifUrl = Common::getNotificationUrl($ak);
                // ResortNotification::getCreatedAtAttribute already formats
                // the timestamp into the resort's display format (e.g.
                // "30/04/2026 20:57"). Carbon::parse can't read d/m/Y, which
                // crashed the bell dropdown — pull the raw DB value via
                // getRawOriginal so we always have a parseable timestamp.
                $rawCreatedAt = method_exists($ak, 'getRawOriginal')
                    ? $ak->getRawOriginal('created_at')
                    : $ak->getOriginal('created_at');
                try {
                    $timeAgo = $rawCreatedAt
                        ? Carbon::parse($rawCreatedAt)->diffForHumans()
                        : '';
                } catch (\Exception $e) {
                    \Log::warning('ResortNotification time parse: ' . $e->getMessage());
                    $timeAgo = '';
                }

                    $stickyClass = !empty($ak->is_sticky) ? ' notification-sticky' : '';
                    $stickyBadge = !empty($ak->is_sticky) ? '<span class="badge badge-warning ms-1">Pinned</span>' : '';
                    $isSos = strtolower(trim($ak->module ?? '')) === 'sos';
                    $sosClass = $isSos ? ' notification-critical' : '';
                    $sosTag = $isSos ? ' <span class="ntf-sos-tag">SOS</span>' : '';
                    $avatarHtml = Common::notificationAvatar($ak, $isSos);
                    $string .= ' <div class="notification-box active'.$stickyClass.$sosClass.' class_remove_me_'.$ak->id.'">
                                    <a href="'.$notifUrl.'" class="d-flex profile-dropdown">
                                        '.$avatarHtml.'
                                        <div class="flex-grow-1">
                                            <h5>'.e($ak->type).' '.$stickyBadge.$sosTag.'</h5>
                                            <p>' .\Mews\Purifier\Facades\Purifier::clean((string) $ak->message).' </p>
                                            <span>'.$timeAgo.'</span>
                                        </div>
                                    </a>
                                    <a href="javascript:void(0);" class="btn-lg-icon btn-light-grey MarkNotification" data-id="'.$ak->id .'" title="Mark as read">
                                        <i class="fas fa-envelope-open" aria-hidden="true"></i>
                                    </a>
                            </div>';
            }
            return $string;
        }else{
            return view('partials._notifications_empty')->render();
        }
    }

    /**
     * Bell-row avatar: SOS gets the red alert tile, a system-generated
     * notification (no acting resort_admin — queued/console jobs, or any
     * guard the model's boot() doesn't check) gets the Wisdom AI mark, and
     * a person-created one gets that admin's real photo, falling back to
     * initials only when getResortUserPicture() has nothing but the app
     * default to show.
     */
    public static function notificationAvatar($notification, $isSos)
    {
        if ($isSos) {
            $sosIcon = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M12 9v4M12 17h.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/></svg>';
            return '<div class="ntf-av ntf-av-sos">'.$sosIcon.'</div>';
        }

        $rawCreatedBy = method_exists($notification, 'getRawOriginal')
            ? $notification->getRawOriginal('created_by')
            : ($notification->getAttributes()['created_by'] ?? null);

        // Same allow-list as the mobile `actor`: a grievance/disciplinary/survey/... row's creator can be
        // the confidential or anonymous reporter, so any module not listed shows the Wisdom mark (old rows too).
        if (empty($rawCreatedBy)
            || !in_array($notification->module, \App\Http\Controllers\API\InAppNotificationController::ACTOR_MODULES, true)) {
            return '<div class="ntf-av ntf-av-wisdom"><span class="ntf-mk"></span></div>';
        }

        $photoUrl = Common::getResortUserPicture($rawCreatedBy);
        $defaultPicture = url(config('settings.default_picture'));
        if ($photoUrl && $photoUrl !== $defaultPicture) {
            return '<div class="ntf-av"><img src="'.htmlspecialchars($photoUrl).'" alt="" loading="lazy"></div>';
        }

        $nameParts = preg_split('/\s+/', trim($notification->created_by));
        $initials = '';
        if (!empty($nameParts[0])) {
            $initials .= mb_strtoupper(mb_substr($nameParts[0], 0, 1));
        }
        if (count($nameParts) > 1 && !empty(end($nameParts))) {
            $initials .= mb_strtoupper(mb_substr(end($nameParts), 0, 1));
        }
        return '<div class="ntf-av ntf-av-person">'.htmlspecialchars($initials).'</div>';
    }

    public static function getNotificationUrl($notification)
    {
        $module = strtolower(trim($notification->module ?? ''));
        $requestId = $notification->request_id ?? null;

        switch ($module) {
            case 'leave':
                if ($requestId) {
                    return url('resort/leave/details/' . base64_encode($requestId));
                }
                return url('resort/leave/request');

            case 'boarding pass':
                if ($requestId) {
                    return url('resort/leaves/boarding-pass/details/' . base64_encode($requestId));
                }
                return url('resort/leaves/boarding-pass');

            case 'resignation':
                if ($requestId) {
                    return url('resort/people/resignation/details/' . base64_encode($requestId));
                }
                return url('resort/people/resignation');

            case 'people management (minimum wage)':
                return url('resort/people/compliances');

            case 'people - announcement':
                return url('resort/people/announcement');

            case 'workforce planning':
                // Budget stage notices (page_id 'budget', request_id = manning_responses.id) open that year's budget.
                if (($notification->page_id ?? null) === 'budget' && $requestId
                    && ($year = \App\Models\ManningResponse::where('id', $requestId)->value('year'))) {
                    return route('resort.budget.viewbudget', ['year' => $year]);
                }
                return url('resort/workforce-planning/hr-dashboard');

            case 'payroll':
                if (($notification->page_id ?? null) === 'ramadan-religion' && $requestId) {
                    return route('payroll.ramadan.missing-religion', $requestId);
                }
                return url('resort/payroll/hr-dashboard');

            case 'payroll approval':
                if ($requestId) {
                    return url('resort/payroll/run-payroll?resume=' . $requestId . '&viewonly=1');
                }
                return url('resort/payroll/hr-dashboard');

            // These four modules fire real notifications (maintenance
            // escalation, wallet transfers, offer/contract sends, survey
            // reminders, and others already in production) but had no case
            // here at all — every one of them silently fell through to the
            // generic notification list instead of the module itself.
            case 'accommodation':
                if (($notification->page_id ?? null) === 'accommodation-release') {
                    return route('resort.accommodation.release-decisions');
                }
                return url('resort/accommodation/maintenance-request/list');

            case 'visa':
                return url('resort/visa/hr-dashboard');

            case 'talent acquisition':
                return url('resort/talent-acquisition/view-vacancies');

            // Job Description issuance/decline pings (module 'TalentAcquisition',
            // no space) — land HR on the JD list, not the generic notification list.
            case 'talentacquisition':
                if (str_starts_with((string) ($notification->page_id ?? ''), 'job-description')) {
                    return url('resort/talent-acquisition/get/job-description');
                }
                return url('resort/talent-acquisition/view-vacancies');

            // Job Description issue/decline notifications (module is sent
            // without a space, so it never matched 'talent acquisition').
            case 'talentacquisition':
                if (in_array($notification->page_id ?? null, ['job-description-declined', 'job-description-employee-record'], true)) {
                    return url('resort/talent-acquisition/get/job-description');
                }
                return url('resort/talent-acquisition/view-vacancies');

            case 'survey':
                return url('resort/survey/list');

            case 'disciplinary':
                // N4: a case to confirm/approve, or a decision on one — open the case itself.
                if (($notification->page_id ?? null) === 'disciplinary-approval' && $requestId) {
                    return route('GrievanceAndDisciplinery.Disciplinary.Investigation', base64_encode($requestId));
                }
                return route('GrievanceAndDisciplinery.Disciplinary.DisciplinaryIndex');

            default:
                return url('resort/mark/notification-list');
        }
    }

    public static function GetResortMenu($resort_id,$active_url)
    {

        $data = Modules::get(['id as ModuleId','module_name as ModuleName']);
        $menu=[];
        foreach($data as $m)
        {
            if(!in_array($m->ModuleName,   $menu))
            {

                $PageIsexit =  ModulePages::where("Module_Id",$m->ModuleId)->where("internal_route",$active_url)->first();
                if(isset($PageIsexit))
                {
                    $PageIsActive = 'active';
                }
                else{
                    $PageIsActive = 'inactive';
                }
                $menu[] =  ["ModuleId"=>$m->ModuleId,"ModuleName"=> $m->ModuleName,'PageIsActive'=>$PageIsActive];
            }
        }

       return ["menu"=>$menu,"resort_id"=>$resort_id];
    }

    /**
     * Has the super admin given this resort the module (Admin > Resorts > Permissions)? A module is on when the resort
     * holds at least one resort_pagewise_permissions row for it — the same storage the web menu reads.
     * $moduleKey = Str::slug(modules.module_name): workforce-planning, payroll, talent-acquisition, people,
     * time-and-attendance, leave, performance, learning, accommodation, incident, survey, reports, support, visa,
     * grievance-and-disciplinary, file-management, sos, compliance, settings. Memoised per request (once()).
     */
    public static function moduleEnabled(int $resortId, string $moduleKey): bool
    {
        $enabled = once(function () use ($resortId) {
            return DB::table('resort_pagewise_permissions as p')
                ->join('modules as m', 'm.id', '=', 'p.Module_id')
                ->where('p.resort_id', $resortId)
                ->distinct()
                ->pluck('m.module_name')
                ->map(fn ($name) => Str::slug($name))
                ->all();
        });
        return in_array($moduleKey, $enabled, true);
    }

    /**
     * Client CR 11: ids of the modules the super admin gave the resort (Admin > Resorts > Permissions), plus Settings
     * and Support, which hold the organization set-up and help pages and are never switched off.
     */
    public static function enabledModuleIds(int $resortId): array
    {
        return once(fn () => DB::table('resort_pagewise_permissions')->where('resort_id', $resortId)->distinct()->pluck('Module_id')
            ->merge(DB::table('modules')->whereIn('module_name', ['Settings', 'Support'])->pluck('id'))
            ->map(fn ($id) => (int) $id)->unique()->values()->all());
    }

    /**
     * Client CR 11: the module a portal route belongs to — its own module_pages row, else the page that
     * config/route_permissions.php maps it to. null = not bound to a module (login, notifications, master dashboards).
     */
    public static function routeModuleId(?string $routeName): ?int
    {
        if (!$routeName) {
            return null;
        }
        $pages = once(fn () => DB::table('module_pages')->pluck('Module_Id', 'internal_route')->all());
        $page = $routeName;
        if (!isset($pages[$page])) {
            $page = config('route_permissions.map')[$routeName][0] ?? null;
        }
        return $page !== null && isset($pages[$page]) ? (int) $pages[$page] : null;
    }

    /**
     * 'local' | 'expat' | null for a nationality, against the resort's people.local_nationality policy (default
     * 'Maldivian'). Empty nationality = null (unknown).
     */
    public static function residencyTypeFor(?string $nationality, $resortId): ?string
    {
        $nationality = trim((string) $nationality);
        if ($nationality === '') {
            return null;
        }
        try {
            $local = (string) \App\Services\Policy\PolicyResolver::get('people.local_nationality', null, null, $resortId ? (int) $resortId : null);
        } catch (\Throwable $e) {
            $local = 'Maldivian'; // policy tables not migrated yet
        }
        return strcasecmp($nationality, trim($local)) === 0 ? 'local' : 'expat';
    }

    /** The employee's residency: employees.residency_type, else derived from nationality (rows that didn't select the column). */
    public static function residencyType($employee): ?string
    {
        if (!$employee) {
            return null;
        }
        $employee = is_array($employee) ? (object) $employee : $employee;
        if (!empty($employee->residency_type)) {
            return strtolower($employee->residency_type);
        }
        return self::residencyTypeFor($employee->nationality ?? null, $employee->resort_id ?? null);
    }

    public static function isExpat($employee): bool
    {
        return self::residencyType($employee) === 'expat';
    }

    public static function isLocal($employee): bool
    {
        return self::residencyType($employee) === 'local';
    }

    /**
     * The navbar exactly as this resort-admin user sees it: every module with the
     * menu pages their position has View permission on (super resorts see all).
     * Shared by the navbar (MasterDashboardController::getMenuData) and Wisdom AI's
     * how-to guide, so WAI never points a user at a page their menu doesn't show.
     *
     * @return array [['ModuleId', 'ModuleName', 'submenu' => [['Page_id','PageName','route','Type','TypeOfPage'], ...]], ...]
     */
    public static function visibleResortMenu($resortAdmin): array
    {
        $resort_id = $resortAdmin->resort_id;
        $modules = Modules::get(['id as ModuleId', 'module_name as ModuleName']);
        $allPages = ModulePages::where('TypeOfPage', 'InsideOfMenu')
            ->where('type', 'normal')
            ->where('status', 'Active')
            ->whereNull('deleted_at')
            ->orderBy('place_order', 'asc')
            ->get(['page_name', 'id as Page_id', 'Module_Id', 'internal_route', 'type', 'TypeOfPage'])
            ->groupBy('Module_Id');

        $Position_id = $resortAdmin->GetEmployee->Position_id ?? null;
        $Permission_id = config('settings.resort_permissions.view');
        $allowedPages = [];
        if ($Position_id) {
            $allowedPages = \App\Models\ResortPagewisePermission::where('resort_id', $resort_id)
                ->whereHas('resort_internal_pages', function ($query) use ($Permission_id, $Position_id) {
                    $query->where('permission_id', $Permission_id)
                        ->where('position_id', $Position_id);
                })
                ->get(['Module_id', 'page_permission_id'])
                ->map(fn ($p) => $p->Module_id . '_' . $p->page_permission_id)
                ->toArray();
        }

        // §35 — Casual Payroll only makes sense once a resort has opted
        // into paying Casuals directly (the page itself already redirects
        // away otherwise, but the doc calls for it not to appear in the
        // menu at all under the lump-sum model, not just redirect-on-click).
        $casualPaymentModel = \App\Models\ResortSiteSettings::where('resort_id', $resort_id)->value('casual_payment_model') ?? 'lump_sum';
        $isSuperAdmin = ($resortAdmin->type === 'super');
        // M6: the maintenance calendar is HR / Engineering leaders only — off the menu (navbar and WAI's ModuleGuide) for others.
        $mayViewCalendar = \App\Http\Controllers\Resorts\Accommodation\EventController::mayViewCalendar($resortAdmin);

        $enabledModules = self::enabledModuleIds((int) $resort_id); // CR 11: the super login used to see switched-off modules too
        $menu = [];
        foreach ($modules as $m) {
            if (!in_array((int) $m->ModuleId, $enabledModules, true)) {
                continue;
            }
            $submenu = [];
            foreach ($allPages->get($m->ModuleId, collect()) as $page) {
                if ($page->internal_route === 'resort.casualPayroll.index' && $casualPaymentModel !== 'direct_pay') {
                    continue;
                }
                if ($page->internal_route === 'resort.accommodation.event' && !$mayViewCalendar) {
                    continue;
                }
                if ($isSuperAdmin || in_array($m->ModuleId . '_' . $page->Page_id, $allowedPages)) {
                    $submenu[] = [
                        'Page_id' => $page->Page_id,
                        'PageName' => $page->page_name,
                        'route' => $page->internal_route,
                        'Type' => $page->type,
                        'TypeOfPage' => $page->TypeOfPage,
                    ];
                }
            }
            $menu[] = ['ModuleId' => $m->ModuleId, 'ModuleName' => $m->ModuleName, 'submenu' => $submenu];
        }
        // Decision 7: the resort's own page / module names, if it renamed any.
        return \App\Services\LabelOverrides::applyToMenu((int) $resort_id, $menu);
    }

    public static function GetResortMenuPage($ModuleId)
    {
        $pagesList  = ModulePages::where("Module_Id",$ModuleId)
            ->where('TypeOfPage','InsideOfMenu')
            ->where('type','normal')
            ->where('status','Active')
            ->whereNull('deleted_at')
            ->orderBy('place_order','asc')
            ->get(['page_name','id as Page_id','internal_route','type','TypeOfPage'])->toArray();
        $newpagelist=[] ;
        foreach($pagesList as $p)
        {
            $newpagelist[] = [
                "Page_id"=>$p['Page_id'],
                "PageName"=>$p['page_name'],
                'route'=>$p['internal_route'],
                'Type'=>$p['type'],
                'TypeOfPage'=>$p['TypeOfPage']
            ];
        }
        return $newpagelist;
    }
    public static function GetrouteWiseModuleDetails($route)
    {
        $pagesList  = ModulePages::where("internal_route",$route)->first();

        return   $pagesList;

    }
    public static function FindResortHR($resort)
    {
        $resort_id = is_object($resort) ? $resort->resort_id : $resort;

        // Verify-3 M5: HR departments by the isHRDepartment alias rule (accent-safe, this resort only), not a
        // collation-dependent SQL name match; ordered by id so the same person is picked every time (also stored
        // as a resignation's hr_id).
        $hrDeptIds = self::hrDepartmentIds($resort_id);
        if (!$hrDeptIds) {
            return null;
        }
        return Employee::where('resort_id', $resort_id)
            ->whereIn('Dept_id', $hrDeptIds)
            ->whereIn('rank', [1, 2])
            ->where('status', 'Active')   // W2-C round 4: never a departed HR head
            ->orderBy('id')
            ->first();
    }


    public static function CreateEmployeeFolder( $resortId ,$main_folder,$Folder_Name)
    {

        $main_folder = $main_folder;

        $resortId =  $resortId;


            $uniqueString = substr(md5(uniqid($Folder_Name, true)), 0, 10);


                $UnderON = 0;


                FilemangementSystem::Create([
                        'resort_id' =>$resortId ,
                        'Folder_Name' => $Folder_Name,
                        'Folder_unique_id' => $uniqueString,
                        'UnderON'=>$UnderON,
                        'Folder_Type' => 'categorized'
                ]);

                $folderPath = $main_folder . '/public/categorized/' . $uniqueString . '/.gitkeep';


                StorageHelper::disk()->put($folderPath, '');
                DB::commit();

               return true;
               DB::beginTransaction();
               try{   }
        catch (\Exception $e)
        {
                \Log::emergency("File: ".$e->getFile());
                \Log::emergency("Line: ".$e->getLine());
                \Log::emergency("Message: ".$e->getMessage());

                return  false;
        }

    }


    public static function CreateFirstTimeEmployeeFolders($resortId, $main_folder, $Folder_Name)
    {
        try {
            DB::beginTransaction();

            $uniqueString = substr(md5(uniqid($Folder_Name, true)), 0, 10);
            $UnderON = 0;

            // Define the main folder path
            $basePath = 'public/categorized/' . $uniqueString;
            $Emp_main_folder = $main_folder . '/' . $basePath . '/.gitkeep';

            // Check and create main folder in S3
            if (!StorageHelper::disk()->exists($Emp_main_folder)) {
                $s3Result = StorageHelper::disk()->put($Emp_main_folder, '');
            } else {
                $s3Result = true;
            }

            if (!$s3Result) {
                throw new \Exception("Failed to create main folder in S3");
            }

            // Create the main folder DB record
            $fileFolder = FilemangementSystem::Create([
                'resort_id' => $resortId,
                'Folder_Name' => $Folder_Name,
                'Folder_unique_id' => $uniqueString,
                'UnderON' => $UnderON,
                'Folder_Type' => 'categorized'
            ]);

            if (!$fileFolder) {
                throw new \Exception("Failed to create main folder record");
            }

            // Subfolders to create
            $folders_array = [
                'Contract_Signed',
                'Benefit_Grid_Received',
                'Job_Description_Received',
                'Work_Permit',
                'Flight_Ticket_Received',
                'Profile',
                'Signature',
                'LeaveAttachments',
                'MaintanceRequest',
                'IncidentAttatchements',
                'GrivanceAttachments',
                'DisciplinaryAttachments',
                'HousekeepingImages',
                'employeeSelfie',
                'ResignationAttachments',
                'RequestAttachments',
                'clinicMedicalCertificateAttachments',
                'clinicTreatmentAttachment',
                'clinicAttachments',
                'EmployeesDocument',
                'EmployeesChatAttachments'
            ];

            foreach ($folders_array as $folder) {
                $cleanFolder = str_replace(' ', '_', $folder); // normalize folder name
                $subFolderPath = $main_folder . '/' . $basePath . '/' . $cleanFolder . '/.gitkeep';

                // Check if subfolder already exists
                if (!StorageHelper::disk()->exists($subFolderPath)) {
                    $s3SubResult = StorageHelper::disk()->put($subFolderPath, '');

                    if (!$s3SubResult) {
                        throw new \Exception("Failed to create subfolder {$folder} in S3");
                    }

                    // Create subfolder DB record only if not exists
                    $newUniqueString = substr(md5(uniqid($folder, true)), 0, 10);
                    $subFolder = FilemangementSystem::Create([
                        'resort_id' => $resortId,
                        'Folder_Name' => $cleanFolder,
                        'Folder_unique_id' => $newUniqueString,
                        'UnderON' => $fileFolder->id,
                        'Folder_Type' => 'categorized'
                    ]);

                    if (!$subFolder) {
                        throw new \Exception("Failed to create record for subfolder {$folder}");
                    }
                }
            }

            DB::commit();
            return true;

        } catch (\Exception $e) {
            \Log::error("Error creating employee folders: " . $e->getMessage());
            DB::rollBack();
            return false;
        }
    }






    public static function FilePermissions($File_id,$resort,$TypeOfFolder =null)
    {
        $array=[];
        // R11-M1: whatever the caller's rank, the file must belong to their resort.
        if (!ChildFileManagement::where('unique_id', $File_id)->where('resort_id', $resort->resort_id ?? null)->exists()) {
            return false;
        }
        if($resort->type == "Supper")
        {
            $hr = $this->FindResortHR($resort->resort->resort);
            $department = $hr->Dept_id;
               $Employee = Employee::where("Dept_id", $department)
                        ->where("Position_id",$hr->Position_id)
                        ->where("resort_id",$resort->resort_id)
                        ->get(['Admin_Parent_id'])->map(function($i)
                        {
                            $i->profile =  Common::getResortUserPicture($i->Admin_Parent_id);
                            return $i;
                        })->toArray();

                        $array['type']=true;
                        $array['emp']=$Employee;
            return $array;
        }
        elseif($resort->type == "sub")
        {

            // Privileged set (FM-04 decided rule): ONLY the HR department's
            // HOD (rank 2) or EXCOM (rank 1) — see
            // Common::isFileManagementPrivileged() for the single source of
            // truth this now defers to. Previously also included GM (8),
            // HR-rank-3 anywhere, and MGR (4) anywhere; that blanket access
            // was removed per the FM-04 audit decision.
            $isPrivileged = self::isFileManagementPrivileged($resort->GetEmployee ?? null);
            if ($isPrivileged)
            {

                $Department_id = $resort->GetEmployee->Dept_id;
                $Position_id = $resort->GetEmployee->Position_id;

                $filePermission = FilePermissions::where("file_id",$File_id)
                                                ->first();

               if(self::isHR($resort->GetEmployee) && isset($filePermission))
               {
                $Emp_id = $resort->GetEmployee->Emp_id;

                $FilePermissions = FilePermissions::where("file_id", $File_id)->get();

                // Initialize collection for Employee1
                $Employee1 = collect();

                foreach ($FilePermissions as $f) {
                    $employees = Employee::where("Dept_id", $f->Department_id)
                        ->where("Position_id", $f->Position_id)
                        ->where("resort_id", $resort->resort_id)
                        ->get(['Admin_Parent_id'])
                        ->map(function($i) {
                            $i->profile = Common::getResortUserPicture($i->Admin_Parent_id);
                            return $i;
                        });

                    // Merge this batch into the main collection
                    $Employee1 = $Employee1->merge($employees);
                }

                // Get the single employee
                $Employee2 = Employee::where("Emp_id", $Emp_id)
                    ->get(['Admin_Parent_id'])
                    ->map(function($i) {
                        $i->profile = Common::getResortUserPicture($i->Admin_Parent_id);
                        return $i;
                    });


                $Employee = $Employee1->merge($Employee2)->unique('Admin_Parent_id')->values()->toArray();

               }
               else
               {
                    $Employee = Employee::where("Dept_id",$Department_id)
                                ->where("Position_id",$Position_id)
                                ->where("resort_id",$resort->resort_id)
                                ->get(['Admin_Parent_id'])->map(function($i)
                                {
                                    $i->profile =  Common::getResortUserPicture($i->Admin_Parent_id);
                                    return $i;
                                })->toArray();
               }

                            $array['type']=true;
                            $array['emp']=$Employee;

               return $array;
            }
            elseif($resort->GetEmployee->rank)
            {


                if($TypeOfFolder == 'uncategorized')
                {

                    $Department_id = $resort->GetEmployee->Dept_id;
                    $Position_id = $resort->GetEmployee->Position_id;


                    $filePermission = FilePermissions::where("Department_id",$Department_id)
                                                    ->where("Position_id",$Position_id)
                                                    ->where("file_id",$File_id)
                                                    ->first();
                    $Employee = Employee::where("Dept_id",$Department_id)
                                            ->where("Position_id",$Position_id)
                                            ->where("resort_id",$resort->resort_id)
                                            ->get(['Admin_Parent_id'])->map(function($i)
                                            {
                                                $i->profile =  Common::getResortUserPicture($i->Admin_Parent_id);
                                                return $i;
                                            })->toArray();

                    if(isset($filePermission))
                    {
                        $array['type']=true;
                        $array['emp']=$Employee;

                        return $array;
                    }
                    else
                    {
                        return $array['type']=false;
                    }
                }
                else
                {

                    $Department_id = $resort->GetEmployee->Dept_id;
                    $Position_id = $resort->GetEmployee->Position_id;
                    $Emp_id = $resort->GetEmployee->Emp_id;
                    // W2-A: the owner is whoever's root (UnderON 0, categorized, named their Emp_id) the file sits
                    // under at any depth — not whoever a sub-folder happens to be named after.
                    $FolderExits = FilemangementSystem::where('resort_id', $resort->resort_id)
                        ->where('id', ChildFileManagement::where('resort_id', $resort->resort_id)->where('unique_id', $File_id)->value('Parent_File_ID'))
                        ->first();
                    for ($depth = 0; $FolderExits && (int) $FolderExits->UnderON !== 0 && $depth < 50; $depth++) {
                        $FolderExits = FilemangementSystem::where('resort_id', $resort->resort_id)->where('id', $FolderExits->UnderON)->first();
                    }
                        if(isset($FolderExits) && (int) $FolderExits->UnderON === 0 && $FolderExits->Folder_Type === 'categorized'
                            && !empty($Emp_id) && $Emp_id == $FolderExits->Folder_Name)
                        {
                            $Employee = Employee::where("Dept_id",$Department_id)
                                        ->where("Position_id",$Position_id)
                                        ->where("resort_id",$resort->resort_id)
                                        ->where('Emp_id',$Emp_id)
                                        ->get(['Admin_Parent_id'])->map(function($i)
                                        {
                                            $i->profile =  Common::getResortUserPicture($i->Admin_Parent_id);
                                            return $i;
                                        })->toArray();

                            $array['type']=true;
                            $array['emp']=$Employee;
                            return $array;
                        }
                        else
                        {
                            return $array['type']= false;
                        }

                }
            }
            else
            {
                return $array['type']= false;
            }


        }
        else
        {
            return $array['type']=false;
        }

    }
    public static function generateIncidentID()
    {
        $letters = strtoupper(Str::random(4));

        $numbers = str_pad(mt_rand(0, 9999), 4, '0', STR_PAD_LEFT);

        return $letters . $numbers;
    }

    public static function sendMobileNotification($resortId,$type,$feedbackFormId,$trainingId,$title,$message,$module,$sendto,$request_id = null, $skipDbInsert = false, $pageId = null, array $pushData = [])
    {
        // $sendto must be employees.id. Passing a resort_admins.id (or any
        // other id-domain) here fails completely silently downstream — no
        // exception, nothing delivered — which is exactly how the chat
        // wrong-recipient bug went unnoticed for weeks. Strip and log
        // anything that doesn't resolve to a real employee instead of
        // dropping the whole batch.
        // Chat/notifications audit M4 (rule 9): and only employees of this organization who are still working.
        $validIds = Employee::whereIn('id', (array) $sendto)
            ->when($resortId && !is_array($resortId), fn ($q) => $q->where('resort_id', $resortId))
            ->whereIn('status', Employee::LOGIN_ALLOWED_STATUSES)
            ->pluck('id')->all();
        $invalidIds = array_diff((array) $sendto, $validIds);
        if (!empty($invalidIds)) {
            \Log::error('sendMobileNotification: $sendto contains id(s) that are not working employees of this organization (wrong id-domain, other organization, or left)', [
                'module' => $module,
                'invalid_ids' => array_values($invalidIds),
                'resort_id' => $resortId,
            ]);
        }
        $sendto = $validIds;
        if (empty($sendto)) return [];

        // Initialised up-front so an unrecognised $type can't leave $payload
        // undefined and fatal-error at the Http::post() call below.
        $payload = [];

        // Only store in ResortNotification if type is NOT 3, AND the caller didn't
        // already insert via Common::nofitication() (which would double the DB rows).
        $rowIdByEmp                     =   [];   // employees.id => resort_notifications.id, for the push's notification_id
        if ($type != 3 && !$skipDbInsert) {
            $ids                        =   [];
            $statusData                 =   [];
            $time                       =   [];

            foreach($sendto as $send) {
                $resNotification        =   ResortNotification::create([
                    'type'              =>  $title,
                    'user_id'           =>  $send,
                    'module'            =>  $module,
                    'page_id'           =>  $pageId,
                    'resort_id'         =>  $resortId,
                    'message'           =>  $message,
                    'status'            => 'unread',
                    'request_id'        =>  $request_id,
                ]);

                $ids[]                  =   $resNotification->id;
                $rowIdByEmp[$send]      =   $resNotification->id;
                $statusData[]           =   $resNotification->status;
                $time[]                 =   $resNotification->created_at;
            }
        } else {
            // Caller pre-inserted via nofitication() — fetch the freshly-created rows
            // so the mobile push payload still has ids/status/time to send.
            $ids                        =   [];
            $statusData                 =   [];
            $time                       =   [];
            $rows = ResortNotification::where('resort_id', $resortId)
                ->where('module', $module)
                ->where('request_id', $request_id)
                ->whereIn('user_id', $sendto)
                ->latest('id')
                ->take(count($sendto))
                ->get();
            foreach ($rows as $r) {
                $ids[] = $r->id;
                $statusData[] = $r->status;
                $time[] = $r->created_at;
            }
        }

        //Feedback form Assign Participant notification
        if($type == 1) {
            $payload                =   [
                'id'                =>  $ids,
                'resortid'          =>  (string) $resortId,
                'feedback_form_id'  =>  (string) $feedbackFormId,
                'title'             =>  $title,
                'message'           =>  $message,
                'status'            =>  $statusData,
                'module'            =>  $module,
                'sendto'            =>  $sendto,
                'user_id'           =>  $trainingId,
                'created_at'        =>  $time
            ];
        }

        //SOS,Resignation,Request,Monthly check-in Meeting,sos Employee and Team member,Survey,Incident request
        if($type == 2) {
            // Was missing request_id entirely — every call site already
            // passes the real record id as $request_id (island pass id,
            // payroll advance id, etc.) and it's stored correctly on the
            // ResortNotification row, but the outbound push payload (what
            // the mobile app actually receives to deep-link into the
            // record) only ever carried page_id. Type 2 covers the large
            // majority of app modules (Boarding Pass, Request, SOS,
            // Resignation, Survey, Incident, Monthly Check-in), so this was
            // the single root cause behind "no object id in notifications"
            // across nearly every module, not a per-module bug.
            $payload                =   [
                'id'                =>  $ids,
                'resortid'          =>  (string) $resortId,
                'title'             =>  $title,
                'message'           =>  $message,
                'status'            =>  $statusData,
                'module'            =>  $module,
                'page_id'           =>  $pageId,
                'request_id'        =>  $request_id,
                'sendto'            =>  $sendto,
                'created_at'        =>  $time
            ];
        }
        //Announcement Congratulation Notification
        if($type == 3) {

            $employee_id            =   $trainingId;
            $rawPayload             =   Announcement::join('announcement_notification as an','an.announcement_id','=','announcement.id')
                                            ->where('announcement.employee_id', $employee_id)
                                            ->where('announcement.resort_id', $resortId)
                                            ->where('an.status', '!=', 'deleted')
                                            ->orderBy('an.created_at', 'desc')
                                            ->get(['announcement.*', 'an.status', 'an.id','an.employee_id']);

                $mappedPayload      =   $rawPayload->map(function ($payload) {
                $employee           =   Employee::join('resort_admins as ra', 'ra.id', '=', 'employees.Admin_Parent_id')
                                            ->where('employees.id', $payload->employee_id)
                                            ->select('ra.first_name', 'ra.last_name')
                                            ->first();

                                        // $employee was read with no null check — if the
                                        // sender's Employee/ResortAdmin join ever fails to
                                        // resolve (e.g. a stale/edited record), accessing
                                        // ->first_name on null throws an uncaught \Error
                                        // (not an \Exception), which skips the caller's
                                        // catch block entirely and surfaces as a raw 500
                                        // with no logged message — exactly the symptom
                                        // reported for the Announcement "Congratulate"
                                        // button, without a server log line to confirm it.
                                        $senderName         =   $employee
                                                                    ? trim($employee->first_name . ' ' . $employee->last_name)
                                                                    : 'Someone';

                                        // $payload->created_at is Announcement::getCreatedAtAttribute()'s
                                        // already-formatted display string (e.g. "26/07/2026 03:20"),
                                        // not the raw DB value — Carbon::parse() can't read d/m/Y and
                                        // threw here, an uncaught error since the display string only
                                        // gets built AFTER the constructor's format lookup succeeds.
                                        // Same bug/fix already applied to the notification-bell
                                        // renderer — use getRawOriginal() for a parseable timestamp.
                                        $rawCreatedAt = method_exists($payload, 'getRawOriginal')
                                            ? $payload->getRawOriginal('created_at')
                                            : $payload->getOriginal('created_at');

                                        return [
                                            'id'            => $payload->id,
                                            'resortid'      => $payload->resort_id,
                                            'title'         => 'You have a new message',
                                            'message'       => $senderName . ' says Congratulation',
                                            'status'        => $payload->status,
                                            'module'        => 'Announcement Wish',
                                            'sendto'        => $payload->employee_id,
                                            'created_at'    => $rawCreatedAt ? Carbon::parse($rawCreatedAt)->format('d M Y h:i A') : ''
                                        ];
            });

            // Build final merged payload
            $payload =
                [
                    'id'            =>  $mappedPayload->pluck('id')->toArray(),
                    'resortid'      =>  $mappedPayload->first()['resortid'] ?? null,
                    'title'         =>  $mappedPayload->first()['title'] ?? null,
                    'message'       =>  $mappedPayload->first()['message'] ?? null,
                    'status'        =>  [$mappedPayload->first()['status'] ?? null],
                    'module'        =>  $mappedPayload->first()['module'] ?? null,
                    'sendto'        =>  [$mappedPayload->first()['sendto'] ?? null],
                    'created_at'    =>  [$mappedPayload->first()['created_at'] ?? null],
                ];
        }

        //Send the maintance request notification when maintance request is created by employee and approved by
        if($type == 4) {
            $payload                =   [
                'id'                =>  $ids,
                'resortid'          =>  (string) $resortId,
                'title'             =>  $title,
                'message'           =>  $message,
                'status'            =>  $statusData,
                'module'            =>  $module,
                'sendto'            =>  $sendto,
                'request_id'        =>  $request_id,
                'created_at'        =>  $time
            ];
        }

        // No payload was built for this $type — nothing to push. Bail
        // cleanly instead of POSTing an empty body to the mobile service.
        if (empty($payload)) {
            return null;
        }

        // Real push delivery. BASE_URL is unset in every env file in this
        // repo (checked .env/.env.staging/.env.example), so the legacy
        // /mob-send-notification leg below has always been a silent no-op
        // for every one of this function's 30+ callers — that's the actual
        // root cause behind "push notifications don't arrive" reports
        // app-wide, not a per-module bug. sendPushNotificationForMobile()
        // hits FCM directly and IS configured (FCM_PROJECT_ID etc. are set)
        // — already used by SOS/Announcement/Maintenance and confirmed
        // working there, so route every caller's push through it too.
        //
        // skipDbInsert=true means the caller already ran nofitication(type 10),
        // which wrote the rows AND sent the FCM push — pushing here too
        // delivered every such notification twice (notifyEmployees + the KPI
        // callers). One push per device per notification.
        try {
            if (!$skipDbInsert) {
                $base = ['category' => self::notificationCategory($module, $pageId, $title), 'request_id' => $request_id, 'page_id' => $pageId];
                // One send per recipient so each phone gets its own in-app row id.
                foreach (Employee::whereIn('id', (array) $sendto)->whereNotNull('device_token')->get(['id', 'device_token']) as $emp) {
                    self::sendPushNotificationForMobile([$emp->device_token], $title, $message, $module, null, null, null, null,
                        array_merge($base, ['notification_id' => $rowIdByEmp[$emp->id] ?? null], $pushData));
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('sendMobileNotification FCM push failed: ' . $e->getMessage());
        }

        // BASE_URL is optional (unset on local/dev). Skip the outbound push
        // rather than calling Http::post() with a null base — Guzzle would
        // throw an invalid-URI exception and 500 the whole request.
        $baseURL = env('BASE_URL');
        if (empty($baseURL)) {
            return null;
        }

        try {
            $response = Http::post(rtrim($baseURL, '/') . '/mob-send-notification', $payload);
            return $response->json();
        } catch (\Throwable $e) {
            \Log::warning('sendMobileNotification push failed: ' . $e->getMessage());
            return null;
        }
    }

    public static function getMonthlyCheckIn()
    {
        $predefinedCode = 0;
        $MonthlyCheckingModel = MonthlyCheckingModel::orderBy('id', 'desc')->first();
        if (!$MonthlyCheckingModel)
        {
            $predefinedCode = 1;
        }
        else
        {
            $lastCode = explode("-", $MonthlyCheckingModel->Checkin_id);
            $predefinedCode = (int)$lastCode[3] + 1;
        }
        $Grivance = "M-C-I-" . str_pad($predefinedCode, 4, "0", STR_PAD_LEFT);
        return $Grivance;
    }

    public static function ordinal($number) {
        $suffixes = ['th','st','nd','rd','th','th','th','th','th','th'];
        if ((($number % 100) >= 11) && (($number % 100) <= 13))
            return $number . 'th';
        else
            return $number . $suffixes[$number % 10];
    }


    // public static function AWSEmployeeFileUpload($resort_id, $FolderFiles, $FolderName)
    // {

    //     try
    //     {
    //         $data= array();
    //         $Resort = Resort::where("id", $resort_id)->first();
    //         if(!$Resort)
    //         {
    //             return $data['status']=false;
    //         }
    //         $main_folder = $Resort->resort_id;
    //         ini_set('memory_limit', '-1');
    //         $file = $FolderFiles;
    //         $My_file_key = config('app.file_encryption_key');

    //         if (!$My_file_key)
    //         {
    //             return $data['status']=false;
    //         }
    //         $File_structure = FilemangementSystem::where('resort_id', $resort_id)
    //             ->where('Folder_Name', $FolderName)
    //             ->first();
    //         if(!$File_structure)
    //         {
    //             $data['status']=false;
    //             $data['msg']="Folder does not exist";
    //             return $data;
    //         }
    //         $originalName = $file->getClientOriginalName();
    //         $extension = strtolower($file->getClientOriginalExtension());
    //         $fileSizeMB = round($file->getSize() / 1024, 2); // Convert to KB
    //         $isImage = in_array($extension, ['jpg', 'jpeg', 'png']);

    //         $tempImagePath = null;
    //         $fullImagePath = null;
    //         $tempPdfPath = null;

    //         if($isImage)
    //         {
    //             $tempImagePath = $file->store('temp', 'local');
    //             $fullImagePath = storage_path('app/' . $tempImagePath);
    //             if (file_exists($fullImagePath))
    //             {
    //                 $imageData = file_get_contents($fullImagePath);
    //                 $mimeType = mime_content_type($fullImagePath);
    //                 $base64Image = 'data:' . $mimeType . ';base64,' . base64_encode($imageData);

    //                 $pdf = Pdf::loadView('resorts.FileManagment.scan', [
    //                     'imageBase64' => $base64Image
    //                 ])->setPaper('a4', 'portrait');

    //                 // Save PDF to temporary file
    //                 $tempPdfPath = storage_path('app/temp/') . uniqid('pdf_') . '.pdf';
    //                 $pdf->save($tempPdfPath);

    //                 // Use the PDF file for further processing
    //                 $fileContent = file_get_contents($tempPdfPath);
    //                 $originalName = pathinfo($originalName, PATHINFO_FILENAME) . '.pdf';
    //                 $extension = 'pdf';
    //                 $fileSizeMB = round(strlen($fileContent) / 1024, 2);

    //             }
    //             else
    //             {
    //                 return $data['status']=false;
    //             }
    //         }
    //         else
    //         {
    //             $fileContent = file_get_contents($file->getRealPath());
    //             if ($fileContent === false)
    //             {
    //                 return $data['status']=false;
    //             }
    //         }
    //         $uniqueString = substr(md5(uniqid($originalName, true)), 0, 10);
    //         $newFileName = $uniqueString . '.' . $extension . '.enc'; // Add .enc extension to indicate encrypted
    //         if ($File_structure->UnderON != 0)
    //         {
    //             $parentPath = FilemangementSystem::where('resort_id', $resort_id)
    //                 ->where('id', $File_structure->UnderON)
    //                 ->first();
    //             if (!$parentPath)
    //             {
    //                 return $data['status']=false;
    //             }
    //             $path = $main_folder . '/public/' . $File_structure->Folder_Type . '/' . $parentPath->Folder_unique_id . '/' . $File_structure->Folder_unique_id . '/' . $newFileName;
    //         }
    //         else
    //         {
    //             $path = $main_folder . '/public/' . $File_structure->Folder_Type . '/' . $File_structure->Folder_unique_id . '/' . $newFileName;
    //         }



    //         // AES-256-CBC Encryption setup
    //         $key = \App\Helpers\Common::fileEncryptionKey(); // AES-256 key
    //         $iv = random_bytes(16); // Generate IV (16 bytes for AES-256-CBC)
    //         // For image files that were converted to PDF, use the PDF content
    //         // For other files, use the original file content
    //         $dataToEncrypt = $isImage ? $fileContent : file_get_contents($file->getRealPath());

    //         // Encrypt the file content
    //         $encrypted = $iv . openssl_encrypt(
    //             $dataToEncrypt,
    //             'aes-256-cbc',
    //             $key,
    //             OPENSSL_RAW_DATA,
    //             $iv
    //         );

    //             if ($encrypted === false)
    //             {
    //                 $data['msg']="Encryption failed: " ;
    //                 $data['status']=false;
    //                 return $data;
    //             }

    //         $uploadResult = StorageHelper::disk()->put($path, $encrypted, [
    //             'ContentType' => 'application/octet-stream',
    //             'ContentDisposition' => 'attachment; filename="' . $originalName . '"'
    //         ]);
    //         if (!$uploadResult)
    //         {
    //             return $data['status']=false;
    //         }
    //         $existingFile = ChildFileManagement::where('resort_id', $Resort->resort_id)
    //             ->where('Parent_File_ID', $File_structure->id)
    //             ->where(function ($query) use ($originalName) {
    //                 $query->where('File_Name', $originalName)
    //                     ->orWhere('NewFileName', $originalName);
    //             })
    //             ->orderBy('id', 'desc')
    //             ->first();


    //         $fileRecord = ChildFileManagement::create([
    //             'resort_id' => $resort_id,
    //             'unique_id' => $uniqueString,
    //             'Parent_File_ID' => $File_structure->id,
    //             'Folder_id' => $FolderName,
    //             'File_Name' => $originalName,
    //             'File_Type' => $extension,
    //             'File_Size' => $fileSizeMB,
    //             'File_Path' => $path,
    //             'File_Extension' => $extension,
    //         ]);

    //         if (!isset($fileRecord->id))
    //         {
    //             return $data['status']=false;
    //         }
    //         AuditLogs::create([
    //             'resort_id' => $resort_id,
    //             "file_id" => $fileRecord->id,
    //             "TypeofAction" => "Create",
    //             "file_path" => $path
    //         ]);

    //         if ($isImage)
    //         {
    //             if ($fullImagePath && file_exists($fullImagePath)) {
    //                 unlink($fullImagePath);
    //             }
    //             if ($tempPdfPath && file_exists($tempPdfPath)) {
    //                 unlink($tempPdfPath);
    //             }
    //         }
    //         $data['status']=true;
    //         $data['Chil_file_id']=$fileRecord->id;
    //         $data['path']=$path;
    //         return $data;
    //       }
    //       catch (\Exception $e)
    //       {

    //         // Log the error if needed
    //         \Log::error('AWSEmployeeFileUpload failed: ' . $e->getMessage());

    //         // Clean up temporary files in case of error
    //         if (isset($fullImagePath) && $fullImagePath && file_exists($fullImagePath)) {
    //             unlink($fullImagePath);
    //         }
    //         if (isset($tempPdfPath) && $tempPdfPath && file_exists($tempPdfPath)) {
    //             unlink($tempPdfPath);
    //         }
    //         $data['msg']=$e->getMessage() ;

    //         $data['status']=false;
    //         $data['path']="";
    //         return $data;
    //     }
    // }

    // Every upload is encrypted (File management rule 9). Only profile and chat-group pictures pass false: they show
    // on every list, in the portal and the app, and are not documents.
    public static function AWSEmployeeFileUpload($resort_id, $FolderFiles, $FolderName, $SubFolder=null, $is_secure = true)
    {
        $is_secure = $is_secure === false ? 0 : 1;

        $Resort = Resort::where("id", $resort_id)->first();
        if (!$Resort) return ['status' => false, 'msg' => 'Organization not found'];

        $main_folder = $Resort->resort_id;
        ini_set('memory_limit', '-1');
        $file = $FolderFiles;

        $tempPdfPath = null;
        $fullImagePath = null;

        // A file rejected by php.ini's upload_max_filesize (silently,
        // before Laravel/Symfony even see it) or otherwise invalid leaves
        // an UploadedFile whose temp path is empty/unreadable —
        // file_get_contents() on that resolves to the CWD and blows up
        // with a confusing "Is a directory" error instead of a clean one.
        // This is the shared upload path for every module's attachments,
        // so guard it here once rather than per caller.
        if (!$file || !$file->isValid()) {
            return ['status' => false, 'msg' => 'Invalid or missing file upload — it may exceed the server\'s upload size limit.'];
        }

        try {
            // Backfill folder row + placeholder for employees who pre-date the file-management feature.
            // Verify-2 L3: the ROOT folder only (UnderON = 0) — a sub-folder someone named like this Emp_id must
            // never be picked as the employee's root.
            $File_structure = FilemangementSystem::firstOrCreate(
                [
                    'resort_id'   => $resort_id,
                    'Folder_Name' => $FolderName,
                    'Folder_Type' => 'categorized',
                    'UnderON'     => 0,
                ],
                [
                    'Folder_unique_id' => substr(md5(uniqid($FolderName, true)), 0, 10),
                ]
            );
            if ($File_structure->wasRecentlyCreated) {
                StorageHelper::disk()->put($main_folder . '/public/categorized/' . $File_structure->Folder_unique_id . '/.gitkeep', '');
            }

            $originalName = $file->getClientOriginalName();
            // Audit N1: the stored extension decides how the file is served (html/svg/js would run script on the
            // local disk), so only document/media types are kept; otherwise take the type from the content.
            $extension = strtolower($file->getClientOriginalExtension());
            if (!in_array($extension, self::UPLOAD_EXTENSIONS, true)) {
                $extension = strtolower((string) $file->guessExtension());
                if (!in_array($extension, self::UPLOAD_EXTENSIONS, true)) {
                    return ['status' => false, 'msg' => 'This file type is not allowed.'];
                }
            }
            // Rule 9: 20 MB at most, no empty files, from every screen.
            if ($file->getSize() <= 0) {
                return ['status' => false, 'msg' => 'This file is empty.'];
            }
            if ($file->getSize() > self::UPLOAD_MAX_KB * 1024) {
                return ['status' => false, 'msg' => 'Files may be at most ' . (self::UPLOAD_MAX_KB / 1024) . ' MB.'];
            }
            $fileSizeMB = round($file->getSize() / 1024, 2);

            // Images used to be force-converted to PDF here via dompdf
            // (embed as base64 <img>, render to PDF) — dompdf's image
            // backend can't decode CMYK-color-space JPEGs (a common
            // camera/scan-app output) and silently renders a blank page
            // instead of erroring, which is exactly the "color photos
            // becoming blank PDFs" report. Store the original file as-is,
            // same as every other file type. This is the shared upload path
            // for every module's mobile attachments (Grievance, etc.), not
            // just File Management, so this fixes all of them at once.
            $fileContent = file_get_contents($file->getRealPath());
            if ($fileContent === false) {
                return ['status' => false, 'msg' => 'Failed to read file'];
            }

            $uniqueString = substr(md5(uniqid($originalName, true)), 0, 10);
            $finalExtension = $extension;
            $uploadContent = $fileContent;

            if ($is_secure == 1) {
                $key = \App\Helpers\Common::fileEncryptionKey();
                $iv = random_bytes(16);
                $encrypted = $iv . openssl_encrypt(
                    $fileContent,
                    'aes-256-cbc',
                    $key,
                    OPENSSL_RAW_DATA,
                    $iv
                );

                if ($encrypted === false) {
                    return ['status' => false, 'msg' => 'Encryption failed'];
                }

                $uploadContent = $encrypted;
                $finalExtension .= '.enc';
            }

            $newFileName = $uniqueString . '.' . $finalExtension;

            if ($SubFolder != null && $SubFolder != '') {
                // Sub-folders (e.g. "EmployeesDocument", "RequestAttachments") are never
                // seeded anywhere — only the root categorized folder is auto-created on
                // employee insert. Auto-create the sub-folder here too, same as the root.
                $parentPath = FilemangementSystem::firstOrCreate(
                    [
                        'resort_id'   => $resort_id,
                        'UnderON'     => $File_structure->id,
                        'Folder_Name' => $SubFolder,
                    ],
                    [
                        'Folder_unique_id' => substr(md5(uniqid($SubFolder, true)), 0, 10),
                        'Folder_Type'      => 'categorized',
                        // Flags this as a backend attachment folder (Maintenance
                        // Request, Grievance, Request, Housekeeping, etc.), not
                        // one the employee created themselves — My Drive hides
                        // these so employees only see their own folders/files.
                        'is_system_generated' => true,
                    ]
                );
                if ($parentPath->wasRecentlyCreated) {
                    StorageHelper::disk()->put($main_folder . '/public/categorized/' . $File_structure->Folder_unique_id . '/' . $parentPath->Folder_unique_id . '/.gitkeep', '');
                }

                $path = $main_folder . '/public/' . $File_structure->Folder_Type . '/' . $File_structure->Folder_unique_id . '/' . $parentPath->Folder_unique_id . '/' . $newFileName;
                $NewFolder_id = $parentPath->id;
                $NewFile_structure = $parentPath->id;
            } else {
                $path = $main_folder . '/public/' . $File_structure->Folder_Type . '/' . $File_structure->Folder_unique_id . '/' . $newFileName;
                $NewFolder_id = $File_structure->id;
                $NewFile_structure = $File_structure->id;
            }

            $uploadResult = StorageHelper::disk()->put($path, $uploadContent, [
                'ContentType' => 'application/octet-stream',
                'ContentDisposition' => 'inline; filename="' . str_replace(['"', "\r", "\n", '\\'], '', $originalName) . '"' // FM L3
            ]);

            if (!$uploadResult) {
                return ['status' => false, 'msg' => 'Upload to S3 failed'];
            }

            $fileRecord = ChildFileManagement::create([
                'resort_id' => $resort_id,
                'unique_id' => $uniqueString,
                'Parent_File_ID' => $NewFile_structure,
                'Folder_id' => $NewFolder_id,
                'File_Name' => $originalName,
                'File_Type' => $extension,
                'File_Size' => $fileSizeMB,
                'File_Path' => $path,
                'File_Extension' => $extension,
                'is_secure' => $is_secure,
            ]);

            if (!isset($fileRecord->id)) {
                return ['status' => false, 'msg' => 'DB save failed'];
            }

            AuditLogs::create([
                'resort_id' => $resort_id,
                "file_id" => $fileRecord->id,
                "TypeofAction" => "Create",
                "file_path" => $path
            ]);

            return [
                'status' => true,
                'Chil_file_id' => $fileRecord->id,
                'path' => $path
            ];
        } catch (\Exception $e) {
            \Log::error('AWSEmployeeFileUpload failed: ' . $e->getMessage());
            return [
                'status' => false,
                'msg' => $e->getMessage(),
                'path' => ""
            ];
        } finally {
            if ($fullImagePath && file_exists($fullImagePath)) @unlink($fullImagePath);
            if ($tempPdfPath && file_exists($tempPdfPath)) @unlink($tempPdfPath);
        }
    }

    /**
     * Turn whatever is stored in employees_leaves.attachments into a URL the
     * caller can open. Historical rows hold three shapes: a plain relative
     * path (old public_path()/->move() writes, web and mobile both used
     * this before L-07), a json_encode()d path string, or the StorageHelper
     * shape {"Filename":...,"Child_id":...} both sides write today.
     * Shared by web and mobile (L-07) — was API\LeaveController-only.
     */
    public static function resolveLeaveAttachmentUrl($raw)
    {
        if (empty($raw)) {
            return '';
        }

        $value   = trim((string) $raw);
        $decoded = json_decode($value, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            if (is_string($decoded)) {
                $value = $decoded;
            } elseif (is_array($decoded)) {
                $childId = $decoded['Child_id'] ?? null;
                if ($childId) {
                    $fileRecord = \App\Models\ChildFileManagement::find($childId);
                    if ($fileRecord && $fileRecord->File_Path) {
                        try {
                            return \App\Helpers\StorageHelper::temporaryUrl($fileRecord->File_Path);
                        } catch (\Exception $e) {
                            \Log::error('resolveLeaveAttachmentUrl: ' . $e->getMessage());
                        }
                    }
                }
                return '';
            }
        }

        // Defensive: strip any stray quotes left by older double-encoded rows.
        $value = trim($value, "\"' \t");
        if ($value === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $value)) {
            return $value;
        }

        return url('/') . '/' . ltrim($value, '/');
    }

    public static function GetAWSFile($id, $resort_id, $is_secure = null)
    {
        $ChildFiles = ChildFileManagement::where("id", $id)
            ->where("resort_id", $resort_id)
            ->first();

        if (!$ChildFiles) {
            return ['success' => false, 'NewURLshow' => null, 'mimeType' => null];
        }
        if (config('settings.storage_driver') === 'local') {
            return self::resolveAWSFile($ChildFiles, $id, $resort_id, $is_secure);
        }

        // Same link cache as GetApplicantAWSFile(): skips the Wasabi exists() call and, for encrypted files, the
        // download/decrypt/re-upload on every view. Keyed by path (StorageHelper::forgetUrl clears it).
        $key = 'storage_file:' . md5($ChildFiles->File_Path) . ':' . (empty($is_secure) ? 0 : 1);
        if (($cached = \Illuminate\Support\Facades\Cache::get($key)) !== null) {
            return $cached;
        }
        $result = self::resolveAWSFile($ChildFiles, $id, $resort_id, $is_secure);
        \Illuminate\Support\Facades\Cache::put($key, $result, $result['success'] ? now()->addMinutes(20) : now()->addMinutes(2));
        return $result;
    }

    private static function resolveAWSFile($ChildFiles, $id, $resort_id, $is_secure)
    {
        if (!StorageHelper::disk()->exists($ChildFiles->File_Path)) {
            return ['success' => false, 'NewURLshow' => null, 'mimeType' => null];
        }

        $filePath = $ChildFiles->File_Path;

        // Check if file should be decrypted. `.enc` suffix is the actual
        // on-disk proof of encryption — some upload paths (web portal
        // StoreFolderFiles) always encrypt but never set is_secure=1, so
        // trusting only the flag left those files handed back raw/encrypted.
        if ($ChildFiles->is_secure == 1 || (!empty($is_secure) && $is_secure != null) || substr($filePath, -4) === '.enc') {


            $key = \App\Helpers\Common::fileEncryptionKey();
            $encryptedData = StorageHelper::disk()->get($ChildFiles->File_Path);

            if (empty($encryptedData) || strlen($encryptedData) < 16) {
                \Log::error("GetAWSFile: invalid/corrupted encrypted data for child_file_management id {$id}, resort {$resort_id}, path {$ChildFiles->File_Path}");
                return ['success' => false, 'NewURLshow' => null, 'mimeType' => null];
            }

            $iv = substr($encryptedData, 0, 16);
            $cipherText = substr($encryptedData, 16);
            // Flush any stale queued OpenSSL error (e.g. left behind by an
            // unrelated PEM/JWT operation earlier in the same FPM worker)
            // so a real failure below reports its own actual error, not
            // noise from something else entirely.
            while (openssl_error_string() !== false);
            $decryptedData = openssl_decrypt($cipherText, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);

            if ($decryptedData === false) {
                // A single corrupted/undecryptable attachment used to throw
                // here uncaught, 500-ing the entire page that was showing
                // it (e.g. clinic appointment-details) instead of just
                // that one file. Log and skip it like the other failure
                // paths in this method already do.
                \Log::error("GetAWSFile: decryption failed for child_file_management id {$id}, resort {$resort_id}, path {$ChildFiles->File_Path}: " . openssl_error_string());
                return ['success' => false, 'NewURLshow' => null, 'mimeType' => null];
            }

            $decryptedFileName = str_replace('.enc', '', basename($ChildFiles->File_Path));
            $extension = strtolower(pathinfo($decryptedFileName, PATHINFO_EXTENSION));

            $mimeType = self::guessMimeType($extension, $decryptedData);

            $tempFilePath = "temp/decrypted_" . time() . "_{$decryptedFileName}";

            StorageHelper::disk()->put($tempFilePath, $decryptedData, [
                'ContentType' => $mimeType
            ]);

            $newUrl = StorageHelper::temporaryUrl($tempFilePath, 30);
            if (empty($newUrl)) {
                return ['success' => false, 'NewURLshow' => null, 'mimeType' => null];
            }
            return [
                'success' => true,
                'NewURLshow' => $newUrl,
                'mimeType' => $mimeType
            ];
        }

        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $mimeType = self::guessMimeType($extension);

        $temporaryUrl = StorageHelper::isCloud()
            ? StorageHelper::disk()->temporaryUrl(
                $filePath,
                now()->addMinutes(30),
                [
                    'ResponseContentDisposition' => 'inline',
                    'ResponseContentType' => $mimeType,
                ]
            )
            : StorageHelper::url($filePath);

        return [
            'success' => true,
            'NewURLshow' => $temporaryUrl,
            'mimeType' => $mimeType,
        ];
    }

    /**
     * Resolves a maintanace_requests.Image/Completed_Image (or any column
     * with the same dual convention) value into a real, viewable URL.
     *
     * The stored value comes from two genuinely different upload paths that
     * both write into the same column:
     *  - Web portal (MaintananceContorller::CreateMaintenanceRequest) stores
     *    a plain filename under uploads/MaintanceRequest/{resort_id}/.
     *  - Mobile app (StaffAccommodationController) stores
     *    json_encode(['Filename'=>.., 'Child_id'=>ChildFileManagement id])
     *    via AWSEmployeeFileUpload() — the real file lives wherever that
     *    ChildFileManagement row's File_Path says, NOT under
     *    uploads/MaintanceRequest/ at all.
     * Every render call site used to blindly concatenate the raw column
     * value into a path, which for the mobile/JSON case produced a URL
     * with a literal `{"Filename":"...","Child_id":123}` path segment —
     * always 404/SignatureDoesNotMatch, never viewable.
     */
    public static function resolveMaintenanceAttachmentUrl($value, $resortId)
    {
        // json_encode(null) produces the literal string "null" (not a real SQL
        // NULL) — existing rows written before this was fixed at the source
        // still have that value stored; empty() doesn't catch a non-empty
        // 4-character string, so it must be checked explicitly.
        if (empty($value) || $value === 'null') {
            return null;
        }

        // GetAWSFile() throws a raw \Exception on corrupted/undecryptable
        // stored data — with 5+ call sites across the app (dashboard cards,
        // list views), one bad attachment on one request among many would
        // otherwise 500 the entire response instead of just that one image.
        try {
            $decoded = json_decode($value, true);
            if (is_array($decoded) && !empty($decoded['Child_id'])) {
                $aws = self::GetAWSFile($decoded['Child_id'], $resortId);
                return $aws['success'] ? $aws['NewURLshow'] : null;
            }

            $path_path = config('settings.MaintanceRequest') . '/' . $resortId;
            return StorageHelper::temporaryUrl($path_path . '/' . $value);
        } catch (\Throwable $e) {
            \Log::warning('resolveMaintenanceAttachmentUrl failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * grivance_submission_models.Attachements holds EITHER a comma-joined
     * list of plain filenames (web submission, GrivanceController::store())
     * or a JSON array of {"Filename":..,"Child_id":..} (mobile submission,
     * via AWSEmployeeFileUpload) — same dual-format situation as
     * resolveMaintenanceAttachmentUrl(), but this column can hold several
     * files at once, so this returns a list of [filename, url] pairs
     * instead of a single url.
     */
    /**
     * Investigation-report evidence files (GrivanceInvestigationModel::
     * investigation_files) used to be written to one flat per-resort
     * folder shared by every grievance, so two grievances uploading a
     * same-named file overwrote each other. New uploads now go to a
     * per-grievance folder ($newBasePath); this resolves each stored
     * filename against the new path first, falling back to the old flat
     * path for files that were uploaded before that change — no data
     * migration needed, and no broken links for files already on disk.
     */
    public static function resolveInvestigationFiles($investigationFilesCsv, $newBasePath, $oldBasePath)
    {
        if (empty($investigationFilesCsv)) return [];

        return collect(explode(',', $investigationFilesCsv))->filter()->map(function ($filename) use ($newBasePath, $oldBasePath) {
            $path = StorageHelper::exists($newBasePath . '/' . $filename) ? $newBasePath : $oldBasePath;
            return ['filename' => $filename, 'url' => StorageHelper::temporaryUrl($path . '/' . $filename)];
        })->values()->all();
    }

    public static function resolveGrievanceAttachments($value, $basePath, $resortId)
    {
        if (empty($value)) return [];

        $decoded = json_decode($value, true);
        if (is_array($decoded)) {
            return collect($decoded)->map(function ($item) use ($resortId) {
                $url = null;
                if (!empty($item['Child_id'])) {
                    $aws = self::GetAWSFile($item['Child_id'], $resortId);
                    if (!empty($aws['success'])) $url = $aws['NewURLshow'];
                }
                return ['filename' => $item['Filename'] ?? null, 'url' => $url];
            })->values()->all();
        }

        return collect(explode(',', $value))->filter()->map(function ($filename) use ($basePath) {
            return ['filename' => $filename, 'url' => StorageHelper::temporaryUrl($basePath . '/' . $filename)];
        })->values()->all();
    }

    /**
     * Viewable URL for a stored file. On Wasabi/S3 every call cost a network round trip (exists() before signing the link),
     * about 100 ms per file, 4+ seconds on a dashboard full of photos. The result is cached per path for 20 minutes; signed
     * links last 30, so a cached link always has at least 10 minutes left. Local storage is not cached (no network).
     */
    public static function GetApplicantAWSFile($path)
    {
        if (empty($path)) {   // applicant without a photo
            return ['success' => false, 'NewURLshow' => null, 'mimeType' => null];
        }
        // Encrypted photos on portal pages (applicant lists): the browser loads each through files.photo, so a list
        // does not wait for every photo to be fetched and decrypted.
        if (str_ends_with($path, '.enc') && Auth::guard('resort-admin')->check()
            && str_starts_with($mime = self::mimeForPath($path), 'image/')) {
            return StorageHelper::existsCached($path)
                ? ['success' => true, 'mimeType' => $mime, 'NewURLshow' => route('files.photo', [
                    't' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode([$path, now()->addMinutes(30)->timestamp]))])]
                : ['success' => false, 'NewURLshow' => null, 'mimeType' => null];
        }
        if (config('settings.storage_driver') === 'local') {
            return self::resolveApplicantAWSFile($path);
        }
        $key = 'storage_url:' . md5($path);   // StorageHelper forgets it when the file is written, moved or deleted
        if (($cached = \Illuminate\Support\Facades\Cache::get($key)) !== null) {
            return $cached;
        }
        $result = self::resolveApplicantAWSFile($path);
        // A missing file is remembered for a day: each check is a Wasabi round trip (0.1-0.6 s), and lists re-asked
        // it for every missing avatar every 2 minutes. Safe because StorageHelper::put/move/delete forget the key.
        \Illuminate\Support\Facades\Cache::put($key, $result, $result['success'] ? now()->addMinutes(20) : now()->addDay());
        return $result;
    }

    /** Mime type of a stored path, ignoring the .enc suffix. */
    public static function mimeForPath(string $path): string
    {
        return self::guessMimeType(strtolower(pathinfo(preg_replace('/\.enc$/', '', $path), PATHINFO_EXTENSION)));
    }

    private static function resolveApplicantAWSFile($path)
    {
        // Read from config (env() returns null when prod runs
        // `php artisan config:cache`, which made every upload helper
        // silently fall back to the broken 's3' default).
        $storageDriver = config('settings.storage_driver');

        // Determine which disk to use
        $diskName = 's3'; // default
        if ($storageDriver === 'local') {
            $diskName = 'local';
        } elseif ($storageDriver === 'wasabi') {
            $diskName = 'wasabi';
        }

        $disk = Storage::disk($diskName);

        if (!$disk->exists($path)) {
            // Fallback: check if file exists as a local public asset
            if (file_exists(public_path($path))) {
                return ['success' => true, 'NewURLshow' => URL::asset($path), 'mimeType' => null];
            }
            // Also check in storage/app/public path
            if (Storage::disk('local')->exists('public/' . $path)) {
                return ['success' => true, 'NewURLshow' => url('storage/' . $path), 'mimeType' => null];
            }
            return ['success' => false, 'NewURLshow' => null, 'mimeType' => null];
        }

        if (str_ends_with($path, '.enc')) {
            return ['success' => true, 'NewURLshow' => StorageHelper::temporaryUrl($path), 'mimeType' => self::mimeForPath($path)];
        }

        $filePath = $path;
        $fileName = basename($filePath);
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        // Handle non-encrypted file
        $mimeType = self::guessMimeType($extension);

        try {
            // For local storage, return direct URL; for S3/Wasabi, use temporary URL
            if ($storageDriver === 'local') {
                // For local storage, create a public symlink if needed and return URL
                $publicPath = 'public/' . $filePath;
                if (!$disk->exists($publicPath)) {
                    // Try to copy to public storage for local access
                    $publicDisk = Storage::disk('public');
                    $directory = dirname($publicPath);
                    if (!$publicDisk->exists($directory)) {
                        $publicDisk->makeDirectory($directory);
                    }
                    $publicDisk->put($publicPath, $disk->get($filePath));
                }
                $temporaryUrl = url('storage/' . $filePath);
            } else {
                $temporaryUrl = $disk->temporaryUrl(
                    $filePath,
                    now()->addMinutes(30),
                    [
                        'ResponseContentDisposition' => 'inline',
                        'ResponseContentType' => $mimeType,
                    ]
                );
            }

            return [
                'success' => true,
                'NewURLshow' => $temporaryUrl,
                'mimeType' => $mimeType,
            ];
        } catch (\Exception $e) {
            \Log::error('Error generating temporary URL: ' . $e->getMessage());
            return ['success' => false, 'NewURLshow' => null, 'mimeType' => null];
        }
    }
    private static function guessMimeType(string $extension, string $fileContent = null): string
    {
        $mimeTypes = [
            'pdf' => 'application/pdf',
            'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xls' => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'ppt' => 'application/vnd.ms-powerpoint',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'txt' => 'text/plain',
            'csv' => 'text/csv',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'bmp' => 'image/bmp',
            'svg' => 'image/svg+xml',
            'webp' => 'image/webp',
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
            'ogg' => 'audio/ogg',
            'flac' => 'audio/flac',
            'aac' => 'audio/aac',
            'mp4' => 'video/mp4',
            'mov' => 'video/quicktime',
            'avi' => 'video/x-msvideo',
            'mkv' => 'video/x-matroska',
            'webm' => 'video/webm',
            'wmv' => 'video/x-ms-wmv',
            'flv' => 'video/x-flv',
            'zip' => 'application/zip',
            'rar' => 'application/x-rar-compressed',
            'tar' => 'application/x-tar',
            'gz' => 'application/gzip',
            '7z' => 'application/x-7z-compressed',
            'html' => 'text/html',
            'css' => 'text/css',
            'js' => 'application/javascript',
            'json' => 'application/json',
            'xml' => 'application/xml'
        ];

        if (isset($mimeTypes[$extension])) {
            return $mimeTypes[$extension];
        }

        // Fallback to detect from content
        if (!empty($fileContent)) {
            if (function_exists('mime_content_type')) {
                $tempFile = tempnam(sys_get_temp_dir(), 'mime');
                file_put_contents($tempFile, $fileContent);
                $mime = mime_content_type($tempFile);
                unlink($tempFile);
                return $mime ?: 'application/octet-stream';
            }

            if (class_exists('finfo')) {
                $finfo = new \finfo(FILEINFO_MIME_TYPE);
                return $finfo->buffer($fileContent) ?: 'application/octet-stream';
            }
        }

        return 'application/octet-stream';
    }

    // public static function GetAWSFile($id,$resort_id)
    // {
    //     $ChildFiles = ChildFileManagement::where("id",$id)->where("resort_id"   ,$resort_id)->first();
    //     if (isset($ChildFiles) && StorageHelper::disk()->exists($ChildFiles->File_Path))
    //     {
    //         $key = \App\Helpers\Common::fileEncryptionKey();

    //         $encryptedData = StorageHelper::disk()->get($ChildFiles->File_Path);

    //         if (empty($encryptedData) || strlen($encryptedData) < 16) {
    //             throw new \Exception('Invalid or corrupted encrypted data');
    //         }
    //             $iv = substr($encryptedData, 0, 16);
    //             $cipherText = substr($encryptedData, 16);
    //             $decryptedData = openssl_decrypt(
    //                 $cipherText,
    //                 'aes-256-cbc',
    //                 $key,
    //                 OPENSSL_RAW_DATA,  // Critical for handling binary data properly
    //                 $iv
    //             );

    //             if ($decryptedData === false) {
    //                 $error = openssl_error_string();
    //                 throw new \Exception("Decryption failed: {$error}");
    //             }

    //             $decryptedFileName = str_replace('.enc', '', basename($ChildFiles->File_Path));
    //             $tempFilePath = "temp/decrypted_" . time() . "_{$decryptedFileName}";
    //             $extension = strtolower(pathinfo($decryptedFileName, PATHINFO_EXTENSION));
    //             $mimeTypes = [
    //                 'pdf' => 'application/pdf',
    //                 'doc' => 'application/msword',
    //                 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    //                 'xls' => 'application/vnd.ms-excel',
    //                 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    //                 'ppt' => 'application/vnd.ms-powerpoint',
    //                 'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    //                 'txt' => 'text/plain',
    //                 'csv' => 'text/csv',

    //                 'jpg' => 'image/jpeg',
    //                 'jpeg' => 'image/jpeg',
    //                 'png' => 'image/png',
    //                 'gif' => 'image/gif',
    //                 'bmp' => 'image/bmp',
    //                 'svg' => 'image/svg+xml',
    //                 'webp' => 'image/webp',

    //                 'mp3' => 'audio/mpeg',
    //                 'wav' => 'audio/wav',
    //                 'ogg' => 'audio/ogg',
    //                 'flac' => 'audio/flac',
    //                 'aac' => 'audio/aac',

    //                 'mp4' => 'video/mp4',
    //                 'mov' => 'video/quicktime',
    //                 'avi' => 'video/x-msvideo',
    //                 'mkv' => 'video/x-matroska',
    //                 'webm' => 'video/webm',
    //                 'wmv' => 'video/x-ms-wmv',
    //                 'flv' => 'video/x-flv',

    //                 'zip' => 'application/zip',
    //                 'rar' => 'application/x-rar-compressed',
    //                 'tar' => 'application/x-tar',
    //                 'gz' => 'application/gzip',
    //                 '7z' => 'application/x-7z-compressed',
    //                 'html' => 'text/html',
    //                 'css' => 'text/css',
    //                 'js' => 'application/javascript',
    //                 'json' => 'application/json',
    //                 'xml' => 'application/xml'
    //             ];

    //             // Set MIME type based on extension or detect if not in our map
    //             if (isset($mimeTypes[$extension])) {
    //                 $mimeType = $mimeTypes[$extension];

    //             } else {
    //                 // Fallback to file detection - may not be accurate for all file types
    //                 // but better than nothing for unknown extensions
    //                 if (function_exists('mime_content_type')) {
    //                     // Create a temporary file to use mime_content_type
    //                     $tempFile = tempnam(sys_get_temp_dir(), 'file');
    //                     file_put_contents($tempFile, $decryptedData);
    //                     $mimeType = mime_content_type($tempFile);
    //                     unlink($tempFile); // Clean up
    //                 } else if (class_exists('finfo')) {
    //                     $finfo = new \finfo(FILEINFO_MIME_TYPE);
    //                     $mimeType = $finfo->buffer($decryptedData);
    //                 } else {
    //                     // If all detection methods fail, use binary as default
    //                     $mimeType = 'application/octet-stream';
    //                 }
    //             }

    //             // Store the decrypted file with proper content type
    //             StorageHelper::disk()->put($tempFilePath, $decryptedData, [
    //                 'ContentType' => $mimeType
    //             ]);

    //             // Generate a temporary URL with sufficient time window
    //             $fileExtension = pathinfo($ChildFiles->File_Path, PATHINFO_EXTENSION);
    //             // Get MIME type dynamically

    //             $mimeType = match (strtolower($extension)) {
    //                 'mp4'  => 'video/mp4',
    //                 'mov'  => 'video/quicktime',
    //                 'avi'  => 'video/x-msvideo',
    //                 'pdf'  => 'application/pdf',
    //                 'txt'  => 'text/plain',
    //                 'jpg'  => 'image/jpeg',
    //                 'jpeg' => 'image/jpeg',
    //                 'png'  => 'image/png',
    //                 'gif'  => 'image/gif',
    //                 'doc', 'docx' => 'application/msword',
    //                 'xls', 'xlsx' => 'application/vnd.ms-excel',
    //                 'zip'  => 'application/zip',
    //                 default => 'application/octet-stream' // Fallback for unknown types
    //             };
    //             $newUrl = StorageHelper::disk()->temporaryUrl($tempFilePath, now()->addMinutes(30));
    //         } else {
    //             $mimeType='';
    //         $newUrl = "No";
    //     }
    //     return ['success' => true,  'NewURLshow' => $newUrl,'mimeType' => $mimeType];

    // }


    // public static function AWSEmployeeFacilityCategoryImageUpload($resort_id, $FolderFiles, $FolderName)
    // {
    //     $data= array();
    //     $Resort = Resort::where("id", $resort_id)->first();
    //         if(!$Resort)
    //         {
    //             return $data['status']=false;
    //         }

    //         $main_folder = $Resort->resort_id;
    //         ini_set('memory_limit', '-1');
    //         $file = $FolderFiles;
    //         $My_file_key = config('app.file_encryption_key');

    //         if (!$My_file_key)
    //         {
    //             return $data['status']=false;
    //         }
    //         $File_structure = FilemangementSystem::where('resort_id', $resort_id)
    //             ->where('Folder_Name', $FolderName)
    //             ->first();
    //         if(!$File_structure)
    //         {
    //             $data['status']=false;
    //             $data['msg']="Folder does not exist";
    //             return $data;
    //         }
    //         $extension = strtolower($file->getClientOriginalExtension());
    //         $fileSizeMB = round($file->getSize() / 1024, 2); // Convert to KB
    //         $isImage = in_array($extension, ['jpg', 'jpeg', 'png']);

    //         $tempImagePath = null;
    //         $fullImagePath = null;
    //         $tempPdfPath = null;

    //         if($isImage)
    //         {
    //             $tempImagePath = $file->store('temp', 'local');
    //             $fullImagePath = storage_path('app/' . $tempImagePath);
    //             if (file_exists($fullImagePath))
    //             {
    //                 // Just use the original image file without PDF conversion
    //                 $fileContent = file_get_contents($fullImagePath);
    //                 $originalName = $file->getClientOriginalName(); // Keep original name with original extension
    //                 // Keep original extension, no need to change to PDF
    //                 $fileSizeMB = round(strlen($fileContent) / 1024, 2);
    //             }
    //             else
    //             {
    //                 return $data['status']=false;
    //             }
    //         }
    //         else
    //         {
    //             $fileContent = file_get_contents($file->getRealPath());
    //             if ($fileContent === false)
    //             {
    //                 return $data['status']=false;
    //             }
    //         }
    //         $uniqueString = substr(md5(uniqid($originalName, true)), 0, 10);
    //         $newFileName = $uniqueString . '.' . $extension . '.enc'; // Add .enc extension to indicate encrypted
    //         if ($File_structure->UnderON != 0)
    //         {
    //             $parentPath = FilemangementSystem::where('resort_id', $resort_id)
    //                 ->where('id', $File_structure->UnderON)
    //                 ->first();
    //             if (!$parentPath)
    //             {
    //                 return $data['status']=false;
    //             }
    //             $path = $main_folder . '/public/' . $File_structure->Folder_Type . '/' . $parentPath->Folder_unique_id . '/' . $File_structure->Folder_unique_id . '/' . $newFileName;
    //         }
    //         else
    //         {
    //             $path = $main_folder . '/public/' . $File_structure->Folder_Type . '/' . $File_structure->Folder_unique_id . '/' . $newFileName;
    //         }



    //         // AES-256-CBC Encryption setup
    //         $key = \App\Helpers\Common::fileEncryptionKey(); // AES-256 key
    //         $iv = random_bytes(16); // Generate IV (16 bytes for AES-256-CBC)
    //         // For image files that were converted to PDF, use the PDF content
    //         // For other files, use the original file content
    //         $dataToEncrypt = $isImage ? $fileContent : file_get_contents($file->getRealPath());

    //         // Encrypt the file content
    //         $encrypted = $iv . openssl_encrypt(
    //             $dataToEncrypt,
    //             'aes-256-cbc',
    //             $key,
    //             OPENSSL_RAW_DATA,
    //             $iv
    //         );

    //         if ($encrypted === false)
    //         {
    //             return $data['status']=false;
    //         }

    //         $uploadResult = StorageHelper::disk()->put($path, $encrypted, [
    //             'ContentType' => 'application/octet-stream',
    //             'ContentDisposition' => 'attachment; filename="' . $originalName . '"'
    //         ]);
    //         if (!$uploadResult)
    //         {
    //             return $data['status']=false;
    //         }
    //         $existingFile = ChildFileManagement::where('resort_id', $Resort->resort_id)
    //             ->where('Parent_File_ID', $File_structure->id)
    //             ->where(function ($query) use ($originalName) {
    //                 $query->where('File_Name', $originalName)
    //                     ->orWhere('NewFileName', $originalName);
    //             })
    //             ->orderBy('id', 'desc')
    //             ->first();


    //         $fileRecord = ChildFileManagement::create([
    //             'resort_id' => $resort_id,
    //             'unique_id' => $uniqueString,
    //             'Parent_File_ID' => $File_structure->id,
    //             'Folder_id' => $FolderName,
    //             'File_Name' => $originalName,
    //             'File_Type' => $extension,
    //             'File_Size' => $fileSizeMB,
    //             'File_Path' => $path,
    //             'File_Extension' => $extension,
    //         ]);

    //         if (!isset($fileRecord->id))
    //         {
    //             return $data['status']=false;
    //         }
    //         AuditLogs::create([
    //             'resort_id' => $resort_id,
    //             "file_id" => $fileRecord->id,
    //             "TypeofAction" => "Create",
    //             "file_path" => $path
    //         ]);

    //         if ($isImage)
    //         {
    //             if ($fullImagePath && file_exists($fullImagePath)) {
    //                 unlink($fullImagePath);
    //             }
    //             if ($tempPdfPath && file_exists($tempPdfPath)) {
    //                 unlink($tempPdfPath);
    //             }
    //         }
    //         $data['status']=true;
    //         $data['Chil_file_id']=$fileRecord->id;
    //         $data['path']=$path;
    //         return $data;
    //       try
    //     { }
    //       catch (\Exception $e)
    //       {

    //         // Log the error if needed
    //         \Log::error('AWSEmployeeFileUpload failed: ' . $e->getMessage());

    //         // Clean up temporary files in case of error
    //         if (isset($fullImagePath) && $fullImagePath && file_exists($fullImagePath)) {
    //             unlink($fullImagePath);
    //         }
    //         if (isset($tempPdfPath) && $tempPdfPath && file_exists($tempPdfPath)) {
    //             unlink($tempPdfPath);
    //         }

    //         $data['status']=false;
    //         $data['path']="";
    //         return $data;
    //     }
    // }

    public static function AWSEmployeeFacilityCategoryImageUpload($resort_id, $FolderFiles, $FolderName)
    {
        $data = [];

        try {
            $Resort = Resort::where("id", $resort_id)->first();
            if (!$Resort) {
                return ['status' => false];
            }

            $main_folder = $Resort->resort_id;
            $file = $FolderFiles;

            // Validate folder structure
            $File_structure = FilemangementSystem::where('resort_id', $resort_id)
                ->where('Folder_Name', $FolderName)
                ->first();

            if (!$File_structure) {
                return [
                    'status' => false,
                    'msg' => "Folder does not exist"
                ];
            }

            // File details
            $originalName = $file->getClientOriginalName();
            $extension = strtolower($file->getClientOriginalExtension());
            $fileSizeKB = round($file->getSize() / 1024, 2); // Size in KB
            $mimeType = $file->getMimeType();

            // Generate unique file name
            $uniqueString = substr(md5(uniqid($originalName, true)), 0, 10);
            $newFileName = $uniqueString . '.' . $extension;

            // Build S3 path
            if ($File_structure->UnderON != 0) {
                $parentPath = FilemangementSystem::where('resort_id', $resort_id)
                    ->where('id', $File_structure->UnderON)
                    ->first();

                if (!$parentPath) {
                    return ['status' => false];
                }

                $path = $main_folder . '/public/' . $File_structure->Folder_Type . '/' . $parentPath->Folder_unique_id . '/' . $File_structure->Folder_unique_id . '/' . $newFileName;
            } else {
                $path = $main_folder . '/public/' . $File_structure->Folder_Type . '/' . $File_structure->Folder_unique_id . '/' . $newFileName;
            }

            // Upload directly to S3
            $uploadResult = StorageHelper::disk()->put($path, file_get_contents($file), [
                'ContentType' => $mimeType,
                'ContentDisposition' => 'attachment; filename="' . $originalName . '"',
            ]);



            if (!$uploadResult) {
                return ['status' => false];
            }

            // Save metadata
            $fileRecord = ChildFileManagement::create([
                'resort_id' => $resort_id,
                'unique_id' => $uniqueString,
                'Parent_File_ID' => $File_structure->id,
                'Folder_id' => $FolderName,
                'File_Name' => $originalName,
                'File_Type' => $extension,
                'File_Size' => $fileSizeKB,
                'File_Path' => $path,
                'File_Extension' => $extension,
                'is_secure' => 0,
            ]);

            if (!isset($fileRecord->id)) {
                return ['status' => false];
            }

            // Audit log
            AuditLogs::create([
                'resort_id' => $resort_id,
                "file_id" => $fileRecord->id,
                "TypeofAction" => "Create",
                "file_path" => $path
            ]);

            return [
                'status' => true,
                'Chil_file_id' => $fileRecord->id,
                'path' => $path
            ];

        } catch (\Exception $e) {
            \Log::error('AWSEmployeeFileUpload failed: ' . $e->getMessage());

            return [
                'status' => false,
                'path' => ''
            ];
        }
    }


    public static function createFolderByName($resort_id, $folderName, $folderType)
    {
        $resort = Resort::find($resort_id);
        if($folderType =='categorized'){
            $emp_id = Auth::guard('resort-admin')->user()->GetEmployee->Emp_id;
            if(!$emp_id) {
                return ['status' => false, 'message' => 'Employee not found'];
            }
        }

        if (!$resort)
            {
            return ['status' => false, 'message' => 'Organization not found'];
        }

            $main_folder = $resort->resort_id;

            $uniqueString = substr(md5(uniqid($folderName, true)), 0, 10);

            $fileManagement = FilemangementSystem::create([
                'resort_id' => $resort->id,
                'Folder_unique_id' =>  $uniqueString,
                'Folder_Name' => $folderName,
                'UnderON' => 0,
                'Folder_Type' => $folderType,
            ]);

            $base_path = $main_folder . '/public'.'/'.$folderType . '/';

            if($fileManagement->UnderON !=0)
            {
                if($fileManagement->Folder_Type == 'categorized') {
                    $folderPath = $base_path .'/'.$emp_id .'/'.$fileManagement->Folder_unique_id . '/' ;
                }else{
                    $folderPath = $base_path .$fileManagement->Folder_unique_id . '/' . $uniqueString . '/';
                }
            }else
            {
                if($fileManagement->Folder_Type == 'categorized') {
                    $folderPath = $base_path .'/'.$emp_id .'/'.$uniqueString . '/';
                }else{
                    $folderPath = $base_path . $uniqueString . '/';
                }
            }
            StorageHelper::disk()->put($folderPath, '');
            DB::commit();

        return $fileManagement;
    }

    /**
     * employees.device_token stores a JSON-encoded array of FCM tokens — an
     * employee can be logged into the app on more than one device, and
     * overwriting a single scalar value on every login/add-device-token call
     * silently killed push delivery to whichever device logged in first.
     * Decodes that into a flat array of token strings. Also accepts a bare
     * single-token string (non-JSON) for backward compatibility with any
     * pre-existing legacy value.
     */
    public static function decodeDeviceTokens($raw): array
    {
        if (empty($raw)) {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return array_values(array_filter($decoded));
        }
        return [$raw];
    }

    /**
     * Adds $token to $employee's device token list if not already present.
     * Used at login and by add-device-token — never overwrites another
     * device's token.
     */
    public static function addDeviceToken($employee, $token): void
    {
        if (!$employee || empty($token)) {
            return;
        }
        $tokens = self::decodeDeviceTokens($employee->device_token);
        if (!in_array($token, $tokens, true)) {
            $tokens[] = $token;
        }
        $employee->device_token = json_encode(array_values($tokens));
        $employee->save();
    }

    /**
     * Removes $token from $employee's device token list (e.g. on logout) —
     * leaves any other device's token untouched, unlike the old behavior of
     * nulling the whole column on any single device logging out.
     */
    public static function removeDeviceToken($employee, $token): void
    {
        if (!$employee) {
            return;
        }
        $tokens = self::decodeDeviceTokens($employee->device_token);
        $tokens = array_values(array_filter($tokens, fn($t) => $t !== $token));
        $employee->device_token = $tokens ? json_encode($tokens) : null;
        $employee->save();
    }

    public static function FCMTokenPushNotification()
    {
        // Google OAuth tokens are valid 3600s (see 'exp' below) but this was
        // hitting oauth2.googleapis.com fresh on EVERY push send — every
        // chat message, every notification, every recipient batch — adding
        // a full synchronous OAuth round trip on top of the FCM send itself.
        // Cached for 55 minutes (safety margin under the 60-minute expiry).
        return \Cache::remember('fcm_oauth_access_token', 3300, function () {
            return self::fetchFCMOAuthToken();
        });
    }

    private static function fetchFCMOAuthToken()
    {
        // Was env(), not config() — silently returns null in production
        // whenever `php artisan config:cache` has run (Laravel stops reading
        // .env entirely once the config cache exists). Routed through
        // config/services.php's 'fcm' block instead, same pattern already
        // used for every other credential in this file.
        $pri_key = config('services.fcm.private_key');
        if (empty($pri_key) || empty(config('services.fcm.service_account_email')) || empty(config('services.fcm.project_id'))) {
            \Log::error('FCM credentials missing (services.fcm.project_id/service_account_email/private_key) — push notification not sent.');
            return null;
        }

        $payload = [
            'iss' => config('services.fcm.service_account_email'),
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => 'https://oauth2.googleapis.com/token',
            'exp' => time() + 3600,
            'iat' => time(),
        ];

        $jwtHeader = json_encode(['alg' => 'RS256', 'typ' => 'JWT']);
        $jwtHeader = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($jwtHeader));
        $jwtPayload = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode(json_encode($payload)));

        $signature = '';
        // Return value was never checked — a malformed/empty private key
        // makes openssl_sign() fail silently, leaving $signature empty and
        // producing a JWT with a bogus signature that Google rejects with no
        // indication anywhere except a generic downstream FCM log line.
        $signed = openssl_sign($jwtHeader . '.' . $jwtPayload, $signature, $pri_key, OPENSSL_ALGO_SHA256);
        if (!$signed) {
            \Log::error('FCM JWT signing failed — FCM_PRIVATE_KEY is malformed or unreadable by openssl_sign().');
            return null;
        }
        $base64UrlSignature = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($signature));

        $jwt = $jwtHeader.'.'. $jwtPayload.'.'.$base64UrlSignature;

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL,'https://oauth2.googleapis.com/token');
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
         curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_POSTFIELDS,http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt,
        ]));

        $response = curl_exec($ch);
        curl_close($ch);

        $decoded = json_decode($response, true);
        if (!isset($decoded['access_token'])) {
            \Log::error('FCM OAuth token request failed: ' . ($response ?: 'no response'));
            return null;
        }

        return $decoded['access_token'];
    }

    /**
     * FCM v1 `data` must be a map of strings. Every value is cast: null -> '',
     * arrays -> JSON. `$extra` keys (notification_id, category, request_id,
     * page_id, chat keys, ...) are added on top of the base keys.
     */
    public static function fcmDataPayload(array $base, array $extra = []): array
    {
        return array_map(
            fn ($v) => is_array($v) ? json_encode($v) : (is_bool($v) ? ($v ? 'true' : 'false') : (string) ($v ?? '')),
            array_merge($base, $extra)
        );
    }

    /**
     * True when FCM v1 says the token itself is dead: errorCode UNREGISTERED
     * (404), or INVALID_ARGUMENT whose message is about the registration
     * token (a malformed payload is also INVALID_ARGUMENT — never prune for that).
     */
    public static function isDeadFcmTokenResponse(int $httpCode, ?array $response): bool
    {
        $error = $response['error'] ?? null;
        if (!is_array($error)) {
            return false;
        }
        $codes = collect($error['details'] ?? [])->pluck('errorCode')->filter()->all();
        if (in_array('UNREGISTERED', $codes, true) || in_array($error['message'] ?? '', ['NotRegistered', 'InvalidRegistration'], true)) {
            return true;
        }
        $invalid = in_array('INVALID_ARGUMENT', $codes, true) || ($error['status'] ?? null) === 'INVALID_ARGUMENT';
        return $invalid && stripos((string) ($error['message'] ?? ''), 'registration token') !== false;
    }

    /** Every mobile push goes through here; the driver (PUSH_DRIVER: fcm default, null/log on-prem) does the delivery. */
    public static function sendPushNotificationForMobile($deviceTokens, $title, $body, $module, $status, $sound, $custom_sound_channel, $mass, array $extra = [])
    {
        return app(\App\Services\Push\PushSender::class)->send($deviceTokens, $title, $body, $module, $status, $sound, $custom_sound_channel, $mass, $extra);
    }

    /** FCM v1 delivery (App\Services\Push\FcmPushSender). Call sendPushNotificationForMobile() instead. */
     public static function fcmSendPushNotification($deviceTokens, $title, $body, $module, $status, $sound,$custom_sound_channel,$mass, array $extra = [])
    {
        // Convert to array if it's a collection
        $tokens = is_array($deviceTokens) ? $deviceTokens : $deviceTokens->toArray();

        // Every caller (14+ across the app) passes a raw employees.device_token
        // column value per employee, e.g. [$employee->device_token] or a plain
        // pluck('device_token') collection — one entry per employee, not per
        // device. Now that the column stores a JSON-encoded array (an
        // employee can be logged in on more than one device), decode+flatten
        // here once so every existing caller gets multi-device push for free
        // without having to be rewritten individually.
        $tokens = collect($tokens)
            ->flatMap(fn($raw) => self::decodeDeviceTokens($raw))
            ->unique()
            ->values()
            ->all();

        // Remove nulls and duplicates
        $tokens = array_filter($tokens);
        $tokens = array_unique($tokens);

        $token = Common::FCMTokenPushNotification();
        if (!$token) {
            // FCMTokenPushNotification() already logged the specific reason
            // (missing credentials / signing failure / OAuth error) — fail
            // clean here instead of sending every device an "Authorization:
            // Bearer " request with an empty token.
            return [['status' => false, 'message' => 'FCM auth token unavailable, see log for cause']];
        }
        $url = 'https://fcm.googleapis.com/v1/projects/' . config('services.fcm.project_id') . '/messages:send';
        $responses = [];

        foreach ($tokens as $deviceToken) {
            $data = [
                'message' => [
                    'token' => $deviceToken,
                    'notification' => [
                        'title' => $title,
                        'body'  => $body,
                    ],
                    // Without this, FCM defaults Android to normal priority,
                    // which Doze/App-Standby can defer by several minutes —
                    // iOS (APNs) isn't affected by this field, which is why
                    // delivery was instant on iOS but delayed ~3min on
                    // Android for the exact same call.
                    'android' => [
                        'priority' => 'high',
                    ],
                    // No apns block at all — FCM will best-effort translate
                    // the bare 'notification' key into an APNs alert, but
                    // without an explicit aps.sound and apns-priority this
                    // is unreliable (silent delivery, no sound, sometimes no
                    // banner depending on app/OS state). This was likely the
                    // real reason "no push notifications arrive on iOS"
                    // while Android worked for the same call.
                    'apns' => [
                        'headers' => [
                            'apns-priority' => '10',
                        ],
                        'payload' => [
                            'aps' => [
                                'alert' => [
                                    'title' => $title,
                                    'body'  => $body,
                                ],
                                'sound' => 'default',
                            ],
                        ],
                    ],
                    'data' => self::fcmDataPayload([
                        'title'  => $title,
                        'module' => $module,
                        'body'   => $body,
                        'status' => $status,
                        'sound'  => $sound,
                        'type'  => $mass,
                        'channel_id' => $custom_sound_channel,
                    ], $extra),
                ],
            ];

            $headers                    = [
                                            'Authorization: Bearer ' . $token,
                                            'Content-Type: application/json',
            ];

            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            $response = curl_exec($ch);

            if (curl_errno($ch)) {
                $error_msg = curl_error($ch);
                \Log::error('FCM cURL Error: ' . $error_msg);
                $responses[] = [
                    'deviceToken' => $deviceToken,
                    'status' => false,
                    'message' => 'cURL Error: ' . $error_msg
                ];
                continue;
            }

            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            $response_arr = json_decode($response, true);

            // Log the full FCM response for debugging
            \Log::info('FCM Response:', ['http_code' => $http_code, 'response' => $response_arr]);

            if ($http_code !== 200) {
                $errorMsg = isset($response_arr['error']['message']) ? $response_arr['error']['message'] : $response;
                \Log::error('FCM Error: ' . $errorMsg);

                // FCM confirming the token is dead (v1: UNREGISTERED, or
                // INVALID_ARGUMENT about the registration token — the old
                // check compared the legacy-API strings NotRegistered/
                // InvalidRegistration against v1's error.message, which never
                // matched, so nothing was ever pruned) means this
                // token is permanently dead (app uninstalled/reinstalled,
                // logged out) — every future push to whichever employee owns
                // it, from ANY module, would keep silently failing forever
                // otherwise. Prune it now. Wrapped defensively so a lookup
                // failure here never breaks sending to the other tokens in
                // this same batch.
                if (self::isDeadFcmTokenResponse((int) $http_code, is_array($response_arr) ? $response_arr : null)) {
                    try {
                        \App\Models\Employee::where('device_token', $deviceToken)
                            ->orWhereJsonContains('device_token', $deviceToken)
                            ->get()
                            ->each(fn ($emp) => self::removeDeviceToken($emp, $deviceToken));
                    } catch (\Throwable $e) {
                        \Log::warning('Failed to prune dead FCM token: ' . $e->getMessage());
                    }
                }

                $responses[] = [
                    'deviceToken' => $deviceToken,
                    'status' => false,
                    'message' => 'HTTP Error: ' . $http_code,
                    'fcm_error' => $errorMsg
                ];
                continue;
            }

            if (isset($response_arr['error'])) {
                $responses[] = [
                    'deviceToken' => $deviceToken,
                    'status' => false,
                    'message' => $response_arr['error']
                ];
                continue;
            }
            $responses[] = [
                'deviceToken' => $deviceToken,
                'status' => true,
                'response' => $response_arr
            ];

        }
            // Return success and FCM response
            // return response()->json(['status' => true, 'message' => 'Notification sent successfully.', 'response' => $response_arr], 200);

            // Return all responses
        return response()->json([
            'status' => true,
            'message' => 'Notifications sent.',
            'response' => $responses
        ], 200);
    }

    /**
     * Sends a real FCM test push to every device token registered against
     * every active employee at $resortId and returns a single normalized
     * result shape. Shared by the mobile test-push API endpoint
     * (ProfileController::testPushNotification) and the web-side one
     * (ResortAllNotificationController), so both call sites agree on what
     * "success" means and neither has to know that
     * sendPushNotificationForMobile() returns a plain array on one failure
     * path (FCM auth token unavailable) but a full JsonResponse object on
     * its normal path — that inconsistency is normalized here, once.
     */
    public static function sendTestPushToResort($resortId): array
    {
        $tokens = \App\Models\Employee::where('resort_id', $resortId)
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', 'Active')->orWhere('status', 'Probationary');
            })
            ->whereNotNull('device_token')
            ->pluck('device_token')
            ->flatMap(fn ($raw) => self::decodeDeviceTokens($raw))
            ->unique()
            ->values()
            ->all();

        if (empty($tokens)) {
            return [
                'success' => false,
                'message' => 'No device tokens registered for this organization — at least one employee needs to have logged into the app first.',
                'device_count' => 0,
                'success_count' => 0,
                'results' => [],
            ];
        }

        // FCMTokenPushNotification() (the real send path) returns null for
        // ALL THREE of these causes indistinguishably and only logs which
        // one to storage/logs/laravel.log — not much use to whoever's
        // sitting at this test endpoint without server/log access. Check
        // the same three things here, up front, so the response itself
        // says which one it is.
        $missingCreds = array_filter([
            'FCM_PROJECT_ID' => empty(config('services.fcm.project_id')),
            'FCM_SERVICE_ACCOUNT_EMAIL' => empty(config('services.fcm.service_account_email')),
            'FCM_PRIVATE_KEY' => empty(config('services.fcm.private_key')),
        ]);
        if (!empty($missingCreds)) {
            return [
                'success' => false,
                'message' => 'FCM credentials missing from config/env: ' . implode(', ', array_keys($missingCreds))
                    . '. Set these in the server .env, then (if config is cached) run `php artisan config:clear`.',
                'device_count' => count($tokens),
                'success_count' => 0,
                'results' => [],
            ];
        }

        $raw = self::sendPushNotificationForMobile(
            $tokens,
            'Test Push Notification',
            'If you can see this, push notifications are working.',
            'Test',
            null,
            null,
            null,
            null
        );

        $results = $raw instanceof \Illuminate\Http\JsonResponse
            ? ($raw->getData(true)['response'] ?? [])
            : (array) $raw;

        // All three credentials are present but the send still failed with
        // "FCM auth token unavailable" — narrow it down further: either the
        // private key is malformed (openssl_sign() failed) or Google
        // rejected the resulting JWT/OAuth request. Neither is checkable
        // without actually attempting the signed request, which
        // FCMTokenPushNotification() already just did (inside
        // sendPushNotificationForMobile() above) — point at the log line
        // it wrote instead of guessing further here.
        $authUnavailable = collect($results)->contains(fn ($r) => ($r['message'] ?? '') === 'FCM auth token unavailable, see log for cause');
        if ($authUnavailable) {
            return [
                'success' => false,
                'message' => 'FCM credentials are present in config, but requesting an FCM auth token still failed — check storage/logs/laravel.log '
                    . 'on this server for "FCM JWT signing failed" (malformed FCM_PRIVATE_KEY) or "FCM OAuth token request failed" (Google rejected the request — '
                    . 'check the logged response for the exact reason, e.g. wrong project_id/service_account_email or a revoked key).',
                'device_count' => count($tokens),
                'success_count' => 0,
                'results' => $results,
            ];
        }

        $successCount = collect($results)->filter(fn ($r) => ($r['status'] ?? false) === true)->count();

        return [
            'success' => $successCount > 0,
            'message' => $successCount > 0
                ? "Push sent to {$successCount}/" . count($tokens) . ' device(s) — check those devices for the test notification.'
                : 'Push send failed for every device — see results for the reason (FCM credentials, invalid/stale tokens, etc).',
            'device_count' => count($tokens),
            'success_count' => $successCount,
            'results' => $results,
        ];
    }

    /**
     * Department head resolution — rank 2 (HOD) first, falls back to rank 1
     * (EXCOM) when the department has no HOD. Previously rank-2-only, which
     * meant an EXCOM-only department had no resolvable department head at
     * all: this is the actual write-path source of EmployeeResignation's
     * hod_id, so that gap hard-blocked resignation submission (422 "No HOD
     * configured") for anyone in such a department, and left every
     * approval-flow step / notification fan-out built from this helper
     * silently EXCOM-blind. Same return shape (single Employee|null) — no
     * caller needs to change.
     */
    public static function FindResortHODDepartment($resort_id,$department_id)
    {
        $emp = Employee::where('resort_id',$resort_id)->where('Dept_id',$department_id)->where("rank",2)->where('status','Active')->first();
        if ($emp) {
            return $emp;
        }
        return Employee::where('resort_id',$resort_id)->where('Dept_id',$department_id)->where("rank",1)->where('status','Active')->first();
    }

    /**
     * WP5 — the real message_id (an FK to resorts_child_notifications /
     * resorts_parent_notifications, e.g. "DR...") for a manning budget,
     * traced back to the FIRST budget_statuses row ever written for this
     * Budget_id — that's ManningResponseController::store()'s "Respond to
     * HR" row, the only write site that ever stores the true message_id.
     * Every later stage (SendToFinance, ReviseBudget) used to overwrite
     * message_id with a bogus literal from config('settings.Notifications')
     * (a flat array of stringified numbers, never an actual message id),
     * which broke every downstream dashboard query joining back to
     * resorts_parent_notifications on message_id. Use this instead of
     * touching that config array for anything id-shaped.
     */
    public static function resolveMessageIdForBudget($budgetId): ?string
    {
        return \App\Models\BudgetStatus::where('Budget_id', $budgetId)
            ->whereNotNull('message_id')
            ->where('message_id', '!=', '')
            ->orderBy('id')
            ->value('message_id');
    }

    /**
     * Valid "Reporting Manager" candidates for the Reporting Person dropdown
     * (Employee create + Employment Data edit + Visa document wizard).
     * Scopes by rank per the hierarchy: GM has none, EXCOM reports only to
     * GM (resort-wide, no dept filter — same pattern as the GM lookup in
     * Leave approval), HOD reports to GM or their own dept's EXCOM, everyone
     * else reports to HOD/EXCOM/MGR/SUP within their own department.
     */
    public static function getValidReportingManagers($resort_id, $employeeRank, $deptId, $excludeEmployeeId = null)
    {
        $rank = (string) $employeeRank;

        if ($rank === '8') {
            return collect();
        }

        if ($rank === '1') {
            $targetRanks = ['8'];
            $scopeToDept = false;
        } elseif ($rank === '2') {
            $targetRanks = ['8', '1'];
            $scopeToDept = 'excom_only';
        } else {
            $targetRanks = ['2', '1', '4', '5'];
            $scopeToDept = true;
        }

        $query = DB::table('employees')
            ->join('resort_admins', 'employees.Admin_Parent_id', '=', 'resort_admins.id')
            ->where('employees.resort_id', $resort_id)
            ->where('employees.status', '!=', 'Inactive')
            ->whereIn('employees.rank', $targetRanks);

        if ($scopeToDept === true) {
            $query->where('employees.Dept_id', $deptId);
        } elseif ($scopeToDept === 'excom_only') {
            $query->where(function ($q) use ($deptId) {
                $q->where('employees.rank', '8')
                  ->orWhere(function ($q2) use ($deptId) {
                      $q2->where('employees.rank', '1')->where('employees.Dept_id', $deptId);
                  });
            });
        }

        if ($excludeEmployeeId) {
            $query->where('employees.id', '!=', $excludeEmployeeId);
        }

        return $query->select(
                'employees.*',
                'resort_admins.first_name as first_name',
                'resort_admins.last_name as last_name',
                'resort_admins.email as admin_email'
            )
            ->orderBy('employees.rank', 'asc')
            ->orderBy('resort_admins.first_name', 'asc')
            ->get();
    }

    /**
     * Every active HOD (rank 2) and EXCOM (rank 1) employee id in a
     * department — for notification fan-outs / assignee-contact lists that
     * need "everyone who counts as this department's head", not just one.
     * Same shape as getResortHrEmployeeIds()/getResortFinanceEmployeeIds().
     */
    public static function getDepartmentApproverIds($resort_id, $department_id)
    {
        return Employee::where('resort_id', $resort_id)
            ->where('Dept_id', $department_id)
            ->whereIn('rank', [1, 2])
            ->where('status', 'Active')
            ->pluck('id')
            ->map(fn($v) => (int) $v)
            ->all();
    }

    /**
     * The active Security Manager for a resort, resolved by position title
     * (not rank — no Security Manager record actually carries a dedicated
     * rank, the real seeded example is rank 2/HOD, same gotcha SOSController
     * already worked around once). Used by every SOS notification path that
     * needs to reach "the" SM: panic-button trigger, unsafe self-report,
     * SOS chat replies.
     */
    public static function findActiveSecurityManager($resort_id)
    {
        $sm = Employee::join('resort_positions as rp', 'employees.Position_id', '=', 'rp.id')
            ->where('employees.resort_id', $resort_id)
            ->where('employees.status', 'Active')
            ->where('rp.position_title', 'Security Manager')
            ->select('employees.id', 'employees.Admin_Parent_id', 'employees.Emp_id', 'employees.Position_id', 'employees.device_token')
            ->first();

        return $sm ? $sm->toArray() : null;
    }

    /**
     * SOS approvers (SOS rule 1, audit C2): the active employees an organization named in SOS configuration
     * (sos_approvers). Until it names any, everyone whose position title contains "security manager" in any
     * case (e.g. "SAFETY & SECURITY MANAGER"), so an organization is never left with nobody. employees.id list.
     * The single source for the trigger alert, the sos.manager middleware, and the web/report checks.
     */
    public static function sosApproverIds($resortId): array
    {
        if (!$resortId) return [];
        $ids = \Illuminate\Support\Facades\Schema::hasTable('sos_approvers')
            ? DB::table('sos_approvers as a')->join('employees as e', 'e.id', '=', 'a.employee_id')
                ->where('a.resort_id', $resortId)->where('e.resort_id', $resortId)->where('e.status', 'Active')
                ->pluck('e.id')->all()
            : [];
        if (!$ids) {
            $ids = Employee::join('resort_positions as rp', 'employees.Position_id', '=', 'rp.id')
                ->where('employees.resort_id', $resortId)->where('employees.status', 'Active')
                ->whereRaw('LOWER(rp.position_title) LIKE ?', ['%security manager%'])
                ->pluck('employees.id')->all();
        }
        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** HR head = HOD/EXCOM of the HR department; SOS rule 2 gives them approve rights once an alert escalates. */
    public static function sosHrHeadIds($resortId): array
    {
        $hrDepts = $resortId ? self::hrDepartmentIds($resortId) : [];
        return $hrDepts ? Employee::where('resort_id', $resortId)->whereIn('Dept_id', $hrDepts)->whereIn('rank', [1, 2])
            ->where('status', 'Active')->pluck('id')->map(fn ($id) => (int) $id)->all() : [];
    }

    /**
     * May act on an SOS (approve/reject/dispatch/close, archive, mass instruction): master/super admin,
     * a named approver, or the HR head. $includeHrHead=false = named approvers only (configuration screen).
     */
    public static function isSosApprover($resortAdmin, bool $includeHrHead = true): bool
    {
        if (!$resortAdmin) return false;
        if (($resortAdmin->type ?? null) === 'super' || (int) ($resortAdmin->is_master_admin ?? 0) === 1) return true;
        $employee = $resortAdmin->GetEmployee ?? null;
        if (!$employee) return false;
        $ids = self::sosApproverIds($employee->resort_id);
        if ($includeHrHead) $ids = array_merge($ids, self::sosHrHeadIds($employee->resort_id));
        return in_array((int) $employee->id, $ids, true);
    }

    /**
     * SOS rule 8: an employee's live position during an SOS is visible only to approvers, Security staff,
     * the HR head and the GM (plus master/super admin).
     */
    public static function canSeeSosPositions($resortAdmin): bool
    {
        if (self::isSosApprover($resortAdmin)) return true;
        $employee = $resortAdmin->GetEmployee ?? null;
        return $employee && ((int) $employee->rank === 8 || self::isSecurityDepartment($employee->Dept_id ?? null));
    }

    /** An approved SOS that is still open — the "live" SOS of rules 3, 5 and 7. */
    public static function isSosLive($sos): bool
    {
        return $sos && $sos->sos_approved_by && in_array($sos->status, self::sosOpenStatuses(), true);
    }

    /** Closing status for an SOS: a drill stays a drill to the end (rule 4). */
    public static function sosClosedStatusFor($sos, bool $rejected = false): string
    {
        $drill = (bool) ($sos->is_drill ?? false);
        return $rejected ? ($drill ? 'Drill-Rejected' : 'Rejected') : ($drill ? 'Drill-Completed' : 'Completed');
    }

    /**
     * Notify every approver in a boarding-pass approval flow that a request
     * is awaiting them — same flow/notify logic BoardingPassController's own
     * boardingPassAdd() uses, extracted so LeaveController's identical
     * "boarding pass created alongside a leave request" path (which built
     * the same $passApprovalFlow but never notified anyone) can call it too
     * instead of duplicating the notify block a second time.
     */
    public static function notifyBoardingPassApprovalFlow($resort_id, $passApprovalFlow, $boardingPass, $employee, $submitterName)
    {
        foreach ($passApprovalFlow as $approver) {
            $sendto = [$approver->id];
            if (($approver->approver_role ?? null) === 'HOD') {
                $sendto = array_unique(array_merge(
                    $sendto,
                    self::getDepartmentApproverIds($resort_id, $employee->Dept_id)
                ));
            }

            self::sendMobileNotification(
                $resort_id,
                2,
                null,
                null,
                'Boarding Pass Request',
                'A boarding pass request has been submitted by ' . $submitterName . '.',
                'Boarding Pass',
                $sendto,
                $boardingPass->id,
                false,
                'boarding-pass-request'
            );
        }
    }


    public static function RateConversion($type, $amt, $resort_id)
    {
        // Single source of truth: DollertoMVR (e.g. 15.42). The stored inverse
        // (MVRtoDoller ≈ 0.0648) is lossy and must NEVER be used — always derive
        // from DollertoMVR: USD→MVR = ×rate, MVR→USD = ÷rate. The old code
        // divided by the inverse (350 MVR → 5397) for MVR→USD, and read a
        // wrong-cased attribute (→ 0) for USD→MVR. Type match is case-insensitive
        // because callers pass "MVRToDoller", "MVRtoDoller" and "DollerToMVR".
        $rate = (float) (ResortSiteSettings::where('resort_id', $resort_id)->value('DollertoMVR') ?: 15.42);
        if ($rate <= 0) {
            $rate = 15.42;
        }

        $t = strtolower(trim((string) $type));
        if ($t === 'mvrtodoller') {   // MVR → USD
            return round(((float) $amt) / $rate, 2);
        }
        if ($t === 'dollertomvr') {   // USD → MVR
            return round(((float) $amt) * $rate, 2);
        }

        return (float) $amt;
    }

    public static function VisaRenewalCost($resort_id)
    {


        // Resorts label these cost rows inconsistently (wording + casing), and a
        // cost tagged "Both" applies to expats too — so match leniently by a
        // canonical-name alias map across both "Xpat Only" and "Both" rows
        // (the old exact-name + "Xpat Only"-only filter silently returned 0 for
        // slot / insurance / medical, breaking the liabilities + sync amounts).
        // Amounts are returned in their CONFIGURED currency; callers convert as
        // needed. (NOTE: the old code ran amounts through Common::RateConversion,
        // which is itself broken — DollerToMVR returns 0, MVRToDoller multiplies
        // ×rate — so it produced garbage like 5397 from a 350 MVR fee.)
        $aliases = [
            'visa fee'                          => 'VISA FEE',
            'quota slot deposit'                => 'QUOTA SLOT DEPOSIT',
            'quota slot payment'                => 'QUOTA SLOT DEPOSIT',
            'work permit fee'                   => 'WORK PERMIT FEE',
            'work visa medical test fee'        => 'WORK VISA MEDICAL TEST FEE',
            'work visa medical test'            => 'WORK VISA MEDICAL TEST FEE',
            // The expat insurance liability must come from the DEDICATED expat
            // insurance row ("Expat Insurance" / "Xpat Insurance", details
            // 'Xpat Only'), NOT the generic "Medical Insurance - International" /
            // "Medical Insurance" operational costs (details 'Both'), which were
            // wrongly inflating the figure. The canonical key name is kept as
            // 'MEDICAL INSURANCE - INTERNATIONAL' so every existing caller that
            // reads that key transparently receives the expat-insurance amount.
            'expat insurance'                   => 'MEDICAL INSURANCE - INTERNATIONAL',
            'xpat insurance'                    => 'MEDICAL INSURANCE - INTERNATIONAL',
        ];

        $rows = ResortBudgetCost::whereIn('details', ['Xpat Only', 'Both'])
            ->where('status', 'active')
            ->where('resort_id', $resort_id)
            ->orderBy('updated_at', 'DESC')
            ->get(['particulars', 'amount', 'amount_unit']);

        $ResortBudgetCost = [];
        foreach ($rows as $item) {
            $canonical = $aliases[strtolower(trim($item->particulars))] ?? null;
            // Skip unknown costs, or a key already set by a more-recent row.
            if (!$canonical || isset($ResortBudgetCost[$canonical])) {
                continue;
            }
            $ResortBudgetCost[$canonical] = [
                'amount' => (float) $item->amount,
                'unit'   => in_array($item->amount_unit, ['$', 'USD'], true) ? '$' : 'MVR',
            ];
        }

        // Guarantee every key the callers access exists, so a resort that hasn't
        // configured a given Xpat cost doesn't trigger "Undefined array key"
        // (which is promoted to an ErrorException / 500 in web requests). Real
        // configured values still override these zero defaults.
        $defaults = [
            'VISA FEE'                          => ['amount' => 0, 'unit' => 'MVR'],
            'QUOTA SLOT DEPOSIT'                => ['amount' => 0, 'unit' => 'MVR'],
            'WORK PERMIT FEE'                   => ['amount' => 0, 'unit' => 'MVR'],
            'WORK VISA MEDICAL TEST FEE'        => ['amount' => 0, 'unit' => 'MVR'],
            'MEDICAL INSURANCE - INTERNATIONAL' => ['amount' => 0, 'unit' => 'MVR'],
        ];

        // Visa > Fee configuration (visa.fee_overrides policy): a fee set there wins over the budget cost row.
        return array_merge($defaults, $ResortBudgetCost, self::visaFeeOverrides($resort_id));
    }

    public static function PaymentRequest($resort_id)
    {


        $paymentRequest = PaymentRequest::where('resort_id', $resort_id)->orderBy("id","desc")->first('Requestd_id');
        $newstring='';
        if(isset($paymentRequest))
        {
            $newstring = explode("-",$paymentRequest->Requestd_id);


            if(!empty($newstring) && array_key_exists(1,$newstring) && !empty($newstring[2]))
            {

                $newstring = $newstring[2]+1;

            }
            else
            {
                $newstring= 1;
            }
        }else{
            $newstring = 1;
        }
        return $newstring;

    }

    /**
     * Clinic staff (rank 12) for the leave chain's clinic stage. A7: only someone who can sign in — with nobody,
     * callers skip the stage instead of leaving sick / maternity leave Pending forever.
     */
    public static function findClinicStaff($resort_id)
    {
        // Client CR 1: the clinic step on sick / maternity leave exists for hospitality clients only.
        if (!DB::table('resorts')->where('id', $resort_id)->value('is_hospitality')) {
            return null;
        }
        return self::whereCanSignIn(Employee::where('resort_id', $resort_id)->where('rank', 12))
            ->select('id', 'rank')->orderBy('id')->first();
    }

    /** A7: employees who can sign in (web and app logins both need a login-allowed status and an active resort_admins row). */
    public static function whereCanSignIn($employeeQuery)
    {
        return $employeeQuery->whereIn('employees.status', Employee::LOGIN_ALLOWED_STATUSES)
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('resort_admins')
                ->whereColumn('resort_admins.id', 'employees.Admin_Parent_id')->whereNull('resort_admins.deleted_at')
                ->whereRaw('LOWER(resort_admins.status) = ?', ['active']));
    }

    public static function hasActiveLogin(int $employeeId): bool
    {
        return self::whereCanSignIn(Employee::whereKey($employeeId))->exists();
    }

    /** A7: HR may act on a clinic (rank 12) leave step whose approver cannot sign in. */
    public static function canOverrideClinicStep($step, ?int $employeeId, int $resortId): bool
    {
        return $step && $employeeId && (string) $step->approver_rank === '12'
            && (int) $step->approver_id !== (int) $employeeId
            && !self::hasActiveLogin((int) $step->approver_id)
            && ($hr = Employee::where('resort_id', $resortId)->find($employeeId)) // never isHR(null): that reads the session user
            && self::isHR($hr);
    }

    // Resort page wise Permissions
    public static function resortHasPermissions($module_id = '', $pageid = '', $Permission_id = '')
    {
       $Resort = Auth::guard('resort-admin')->user();


        // Super admins always have access
        if ($Resort->type === "super" && Auth::guard('resort-admin')->check()) {
            return true;
        }

        // Basic validation
        if (empty($module_id) || empty($pageid) || empty($Permission_id)) {
            return false;
        }

        $employee = $Resort->GetEmployee;
        if (!$employee) {
            return false;
        }

        $Position_id = $employee->Position_id;
        $Resort_id   = $employee->resort_id;

        // Optimized: check if such permission exists directly
        return ResortPagewisePermission::where('resort_pagewise_permissions.resort_id', $Resort_id)
            ->where('resort_pagewise_permissions.Module_id', $module_id)
            ->where('resort_pagewise_permissions.page_permission_id', $pageid)
            ->whereHas('resort_internal_pages', function ($query) use ($Permission_id, $Position_id) {
                $query->where('permission_id', $Permission_id)
                    ->where('position_id', $Position_id);
            })->exists();
    }


    public static function createFolderByResort($resort_id)
    {

            $resort = Resort::find($resort_id);
            $main_folder = $resort->resort_id;
            if (!$resort) {
                return false;
            }


            $s3 = StorageHelper::disk();

            $basePath = $main_folder;
            $publicPath = $basePath . '/public';
            $categorizedPath = $publicPath . '/categorized';
            $uncategorizedPath = $publicPath . '/uncategorized';


            try
            {
                $s3->put($basePath . '/', '');
                $s3->put($publicPath . '/', '');
                $s3->put($categorizedPath . '/', '');
                $s3->put($uncategorizedPath . '/.gitkeep', '');
                $s3->put($uncategorizedPath . '/Employee_Handbook', '');

            return true;
            } catch (Exception $e) {
                \Log::error('Failed to create S3 folder structure for resort ' . $resort_id . ': ' . $e->getMessage());
                return false;
            }
    }

    public static function TalentAcquisitionFolder($resort_id,$vacancy_id,$file_name)
    {

        $data = [];

                 $resort = Resort::find($resort_id);
            if (!$resort) {
                return false;
                 $data['status'] = false;
            }
            $main_folder = $resort->resort_id;
            $s3 = StorageHelper::disk();

            // Define the base path for talent acquisition
            $basePath = $main_folder . '/public/talent_acquisition/'.base64_encode($vacancy_id);

            // Check if folder exists by listing objects with this prefix
            try { $folderExists = $s3->exists($basePath . '/.gitkeep');

            // If folder doesn't exist, create it
            if (!$folderExists) {
                // Create folder by putting an empty .gitkeep file
                $s3->put($basePath . '/.gitkeep', '');
            }

            // Store the original file object
            $uploadedFile = $file_name;

            // Generate new filename — extension() sniffs the actual file
            // content's MIME type (Symfony's guesser), unlike
            // getClientOriginalExtension() which trusts whatever
            // extension the uploader's browser sent (T-03: a ".php" file
            // renamed to look like a video would otherwise land on disk
            // with a ".php" extension).
            $newFileName = uniqid('video_', true) . '.' . ($uploadedFile->extension() ?: 'bin');

            // Now upload the file to the folder
            $filePath = $basePath . '/' . $newFileName;
            $s3->put($filePath, file_get_contents($uploadedFile->getRealPath()));

            // Store file path in data array
            $data['status'] = true;
            $data['path'] = $filePath;
            $data['filename'] = $newFileName;

            return $data;
        }
        catch (\Exception $e)
        {
            \Log::error('S3 upload failed, falling back to local storage: ' . $e->getMessage());

            // Fallback to local storage
            try {
                $localBasePath = 'public/talent_acquisition/' . $main_folder . '/' . base64_encode($vacancy_id);
                $uploadedFile = $file_name;
                $newFileName = uniqid('video_', true) . '.' . ($uploadedFile->extension() ?: 'bin');
                $filePath = $uploadedFile->storeAs($localBasePath, $newFileName, 'local');

                $data['status'] = true;
                $data['path'] = $filePath;
                $data['filename'] = $newFileName;

                return $data;
            } catch (\Exception $localException) {
                \Log::error('Local storage fallback also failed: ' . $localException->getMessage());
                return false;
            }
        }

    }

    public static function ApplicantWiseStorefileaws($resort_id, $vacancy_id, $file_name)
    {
        $data = [];
        try {
            $resort = Resort::find($resort_id);

            if (!$resort) {
                return ['status' => false];
            }
            $main_folder = $resort->resort_id;

            // Generate new filename
            $uploadedFile = $file_name;
            $prefix = 'applicant_';
            $randomPart = Str::random(8);
            $timestamp = time();
            $newFileName = $prefix . $timestamp . '_' . $randomPart . '.' . ($uploadedFile->extension() ?: 'bin') . '.enc';

            // TA audit M12: private and encrypted; open only through StorageHelper / GetApplicantAWSFile().
            $basePath = $main_folder . '/private/talent_acquisition/' . base64_encode($vacancy_id);

            // Was: picked the disk off config('filesystems.default')
            // (FILESYSTEM_DRIVER) with a raw public_path()/move() local
            // fallback whenever that wasn't exactly 's3' — a DIFFERENT env
            // var than Common::GetApplicantAWSFile() (the download/render
            // side) uses to pick a disk (settings.storage_driver /
            // STORAGE_DRIVER). Once the two env vars diverged in prod
            // (FILESYSTEM_DRIVER=local, STORAGE_DRIVER=wasabi), every
            // upload silently landed on local disk while every download
            // looked on Wasabi — "File Not Found!" and the applicant photo
            // placeholder, and dead after any redeploy/restart wipes that
            // local file. StorageHelper::disk() resolves from the SAME
            // config as the download side, so upload and download always
            // agree on where the file actually lives.
            $filePath = $basePath . '/' . $newFileName;
            \App\Models\ApplicantOfferContract::putPrivate($filePath, file_get_contents($uploadedFile->getRealPath()));

            $data['status'] = true;
            $data['path'] = $filePath;
            $data['filename'] = $newFileName;

            return $data;
        } catch (\Exception $e) {
            \Log::error('Failed to create talent acquisition folder or upload file: ' . $e->getMessage());
            return ['status' => false];
        }
    }

    /**
     * Which of these route names the signed-in portal user may VIEW — the answer checkRouteWisePermission() gives one
     * route at a time, for any number of routes, without its UNMAPPED_ROUTE logging. Built for the WAI Guide, which
     * offers help for ~160 screens on every page: it decides which guides are offered, it is not access control (the
     * route middleware still is).
     *
     * Same rules: super admin → everything; the Page Permission bypass routes → allowed; a route with a module_pages
     * row (its menu page preferred over an in-page one) → allowed only with this position's view tick; a route with
     * no row → the route_permissions map's default (allowed unless enforce_unmapped is on).
     *
     * Cost: 2 queries on a cache miss (every page + this position's ticks), 0 on a hit. Cached 5 minutes per resort
     * and position; ResortInternalPermission::UpdateInternalPermissions clears it (forgetAllowedRoutes).
     */
    public static function allowedRouteNames(array $routeNames): array
    {
        $user = Auth::guard('resort-admin')->user();
        if (!$user) {
            return [];
        }
        $routeNames = array_values(array_unique(array_filter($routeNames, 'is_string')));
        if ($user->type === 'super') {
            return $routeNames;
        }
        $employee = $user->GetEmployee;
        if (!$employee) {
            return [];
        }

        $byRoute = \Cache::remember(self::allowedRoutesCacheKey($employee->resort_id, $employee->Position_id), 300, function () use ($employee) {
            $ticks = ResortPagewisePermission::where('resort_id', $employee->resort_id)
                ->whereHas('Resort_internal_pages', fn ($q) => $q->where('Permission_id', config('settings.resort_permissions.view'))
                    ->where('position_id', $employee->Position_id))
                ->get(['Module_id', 'page_permission_id'])
                ->mapWithKeys(fn ($t) => [$t->Module_id . '|' . $t->page_permission_id => true])->all();
            $routes = [];
            foreach (ModulePages::where('type', 'normal')->whereIn('TypeOfPage', ['InsideOfMenu', 'InsideOfPage'])->whereNotNull('internal_route')
                ->orderByRaw("TypeOfPage = 'InsideOfMenu' DESC")->get(['id', 'Module_Id', 'internal_route']) as $page) {
                $routes[$page->internal_route] ??= isset($ticks[$page->Module_Id . '|' . $page->id]);   // menu page wins, as in checkRouteWisePermission
            }
            return $routes;
        });

        $bypass = ['resort.Page.Permission', 'resort.getMenuData'];
        $map = config('route_permissions.map', []);
        $enforce = (bool) config('route_permissions.enforce_unmapped', false);
        return array_values(array_filter($routeNames, function ($route) use ($byRoute, $bypass, $map, $enforce) {
            if (in_array($route, $bypass, true)) {
                return true;
            }
            if (array_key_exists($route, $byRoute)) {
                return $byRoute[$route];
            }
            if (!$enforce) {
                return true;   // unmapped routes are allowed today (report-only), just not logged from here
            }
            [$owner, $required] = $map[$route] ?? [null, null];
            return $owner === '*' && $required === 'any_authenticated' ? true : (bool) ($byRoute[$owner] ?? false);
        }));
    }

    public static function allowedRoutesCacheKey($resortId, $positionId): string
    {
        return "wai-guide-allowed-{$resortId}-{$positionId}";
    }

    /** Call after a position's Page Permission ticks change, so allowedRouteNames() reflects them at once. */
    public static function forgetAllowedRoutes($resortId, $positionId): void
    {
        \Cache::forget(self::allowedRoutesCacheKey($resortId, $positionId));
    }

    public static function checkRouteWisePermission($routeName,$permission_id){


        $Resort = Auth::guard('resort-admin')->user();
        if($Resort->type === "super" && Auth::guard('resort-admin')->check()) {
            return true;
        }

        $employee = $Resort->GetEmployee;
        if (!$employee) {
            return false;
        }
        // FM M4 (rule 8): the File Permission screen belongs to the HR head whatever the page ticks say (its controller
        // refuses everyone else).
        if (in_array($routeName, ['FileManage.Permission', 'FileManage.GetPermissionfile', 'FileManage.StoreFilePermission', 'FileManage.SearchPermissionfile'], true)
            && self::isFileManagementPrivileged($employee)) {
            return true;
        }
        $Position_id = $employee->Position_id;
        $Resort_id   = $employee->resort_id;
        $permission_id = $permission_id;

        $pagesList = ModulePages::where('internal_route',$routeName)
        ->where('TypeOfPage','InsideOfMenu')->where('type','normal')->first();
        $bypassRoutes = [
            'resort.Page.Permission',
            'resort.getMenuData',
        ];

       if(in_array($routeName,$bypassRoutes)){
            return true; // Bypass routes do not require permission check
       }

       if($pagesList){
           $hasViewPermission = Common::resortHasPermission($pagesList->Module_Id, $pagesList->id, $permission_id);
        }else{
            $pagesList = ModulePages::where('internal_route',$routeName)
                    ->where('TypeOfPage','InsideOfPage')->where('type','normal')->first();
            if(!$pagesList){
                // X-01: this used to be a bare `return true` — any route not
                // seeded as a module_pages row (≈91% of portal routes) was
                // open to any logged-in portal user of any rank. Extend
                // coverage via config/route_permissions.php before falling
                // back to the old permissive default.
                return self::checkRoutePermissionsMap($routeName, $Resort_id, $employee);
            }
            $hasViewPermission = Common::resortHasPermission($pagesList->Module_Id, $pagesList->id, $permission_id);;
        }

        if($hasViewPermission){
            return true;
        }else{
            return false;
        }
    }

    /**
     * X-01: second layer of route coverage, checked only when a route has
     * no module_pages row at all. config/route_permissions.php maps a route
     * to the page whose permission tick should gate it (and which tick —
     * view/create/edit/delete, not always "view" the way the middleware's
     * default check is). A route in neither place is report-only: logged
     * and still allowed, so adding the map/this method changes nothing on
     * its own — see config/route_permissions.php's own doc comment for the
     * rollout plan before 'enforce_unmapped' is ever flipped to true.
     */
    private static function checkRoutePermissionsMap($routeName, $resortId, $employee)
    {
        $config = config('route_permissions', []);
        $enforceUnmapped = $config['enforce_unmapped'] ?? false;
        $entry = $config['map'][$routeName] ?? null;

        if ($entry === null) {
            \Log::warning('UNMAPPED_ROUTE', ['route' => $routeName, 'resort_id' => $resortId, 'employee_id' => $employee->id ?? null]);
            return $enforceUnmapped ? false : true;
        }

        [$ownerPage, $required] = $entry;

        if ($ownerPage === '*' && $required === 'any_authenticated') {
            return true;
        }

        $pagesList = ModulePages::where('internal_route', $ownerPage)->first();
        if (!$pagesList) {
            // The map points at a page that doesn't exist — fail toward the
            // existing default rather than silently trusting a typo.
            \Log::warning('ROUTE_PERMISSIONS_BAD_OWNER_PAGE', ['route' => $routeName, 'owner_page' => $ownerPage]);
            return $enforceUnmapped ? false : true;
        }

        $permissionId = match ($required) {
            'create' => config('settings.resort_permissions.create'),
            'edit'   => config('settings.resort_permissions.edit'),
            'delete' => config('settings.resort_permissions.delete'),
            default  => config('settings.resort_permissions.view'),
        };

        $allowed = (bool) Common::resortHasPermission($pagesList->Module_Id, $pagesList->id, $permissionId);
        if (!$allowed && !$enforceUnmapped) {
            // Report-only applies here too: almost no resort has explicit
            // ticks configured for these newly-mapped pages yet (this audit
            // found ~9% coverage overall), so enforcing a real "deny" the
            // moment a route is added to the map would 403 legitimate
            // HR/GM users the in-method check already allows — a functional
            // regression, not a security fix. Log so HR can review/
            // configure ticks before 'enforce_unmapped' ever flips to true.
            \Log::warning('ROUTE_PERMISSIONS_WOULD_DENY', ['route' => $routeName, 'resort_id' => $resortId, 'employee_id' => $employee->id ?? null]);
            return true;
        }

        return $allowed;
    }

    public static function getCurrentCutoffPeriod($cutoff_day)
    {
        $today = now();

        // Cutoff day = last day of previous period
        // Period starts on cutoff_day + 1 and ends on next month's cutoff_day
        // e.g., if cutoff=25: period = 26th prev month to 25th current month
        if ($today->day > $cutoff_day) {
            // We're past the cutoff — current period started on cutoff+1 of this month
            $cutoffStart = $today->copy()->day($cutoff_day)->addDay(); // 26th this month
            $cutoffEnd = $today->copy()->addMonthNoOverflow()->day(min($cutoff_day, $today->copy()->addMonthNoOverflow()->daysInMonth));
        } else {
            // We're before or on the cutoff — current period started on cutoff+1 of last month
            $cutoffStart = $today->copy()->subMonthNoOverflow()->day(min($cutoff_day, $today->copy()->subMonthNoOverflow()->daysInMonth))->addDay();
            $cutoffEnd = $today->copy()->day(min($cutoff_day, $today->daysInMonth));
        }

        return [
            'start' => $cutoffStart->startOfDay(),
            'end' => $cutoffEnd->endOfDay()
        ];
    }

    /**
     * Why attendance / overtime dated $date can no longer be edited, or null while it can (People AI sprint 3).
     * Closed as soon as a payroll run covering $date has gone for approval or been locked; and, only when a resort sets
     * payroll.attendance_lock_grace_days (empty by default), once its cycle's cut-off is more than that many days ago.
     * Enforced on every edit path by the ParentAttendace / EmployeeOvertime model guards + assertAttendanceOpen().
     */
    public static function attendanceLockReason($resortId, $date): ?string
    {
        if (!$resortId || empty($date)) {
            return null;
        }
        try {
            $day = Carbon::parse($date)->startOfDay();
        } catch (\Throwable $e) {
            return null;
        }
        $cutoffDay = max(1, (int) (\App\Models\PayrollConfig::where('resort_id', $resortId)->value('cutoff_day') ?? 1));
        // Same cycle rule as getCurrentCutoffPeriod(): a cycle runs cutoff+1 of one month to the cutoff day of the next.
        $cycleEnd = $day->day <= min($cutoffDay, $day->daysInMonth) ? $day->copy() : $day->copy()->startOfMonth()->addMonthNoOverflow();
        $cycleEnd->day(min($cutoffDay, $cycleEnd->daysInMonth));
        // Time-based lock is opt-in per resort: empty policy = off (HR often fixes attendance days after cut-off, before the run).
        $grace = \App\Services\Policy\PolicyResolver::get('payroll.attendance_lock_grace_days', null, null, (int) $resortId);
        if ($grace !== null && $grace !== '' && Carbon::today()->gt($cycleEnd->copy()->addDays(max(0, (int) $grace)))) {
            return 'Attendance for ' . $day->format('d M Y') . ' belongs to a closed payroll cycle (cut-off ' . $cycleEnd->format('d M Y') . ') and can no longer be changed.';
        }
        $inRun = DB::table('payroll')->where('resort_id', $resortId)
            ->whereIn('status', ['pending_approval', 'approved', 'locked'])
            ->whereDate('start_date', '<=', $day)->whereDate('end_date', '>=', $day)->exists();
        return $inRun ? 'Payroll covering ' . $day->format('d M Y') . ' has been sent for approval or locked, so its attendance and overtime can no longer be changed.' : null;
    }

    /** Throws AttendancePeriodLockedException (rendered as a 422 with the reason) when attendanceLockReason() is set. */
    public static function assertAttendanceOpen($resortId, $date): void
    {
        if ($reason = self::attendanceLockReason($resortId, $date)) {
            throw new \App\Exceptions\AttendancePeriodLockedException($reason);
        }
    }

    public static function convertToWords($amount)
    {
        $fmt = new NumberFormatter('en', NumberFormatter::SPELLOUT);
        return ucfirst($fmt->format($amount));
    }

    public static function getNotificationCount($resort_id,$user_id){

        // Always scope notifications to the explicit recipient — see ResortNotification()
        // for the rationale. Broadcasts must be created as per-recipient rows.
        $query = ResortNotification::where('resort_id', $resort_id)
                ->where('status', 'unread')
                ->where('user_id', $user_id)
                ->where(fn ($q) => $q->whereNull('module')->orWhere('module', '!=', 'Staff Shop'));   // shopkeeper rows share user_id

        $resortNotificationCount = $query->count();

        if($resortNotificationCount > 100){
            return '99+';
        }else if($resortNotificationCount == 0){
            return '';
        }else{
            return $resortNotificationCount;
        }
    }


    /**
     * Check if $delegateEmpId has delegation authority for $absentEmpId right now.
     * Returns true if $absentEmpId has an Approved leave covering today
     * with task_delegation = $delegateEmpId.
     *
     * @param int $delegateEmpId  The employee claiming delegation power
     * @param int $absentEmpId    The employee who is on leave (the original approver)
     * @param int|null $resortId  Optional resort filter
     * @return bool
     */
    public static function hasDelegationAuthority($delegateEmpId, $absentEmpId, $resortId = null)
    {
        if (empty($delegateEmpId) || empty($absentEmpId) || $delegateEmpId == $absentEmpId) {
            return false;
        }

        $today = \Carbon\Carbon::today()->format('Y-m-d');

        $query = \App\Models\EmployeeLeave::where('emp_id', $absentEmpId)
            ->where('task_delegation', $delegateEmpId)
            ->where('status', 'Approved')
            ->where('from_date', '<=', $today)
            ->where('to_date', '>=', $today);

        if ($resortId) {
            $query->where('resort_id', $resortId);
        }

        return $query->exists();
    }

    /**
     * The signed-in employee, then everyone they are covering for today (approved
     * leave with task_delegation = them). Approval endpoints accept the first of
     * these who passes their own role check, so a delegate can act — and the
     * Approvals inbox lists exactly what those endpoints will accept.
     */
    public static function actingEmployees($employee, $resortId): \Illuminate\Support\Collection
    {
        if (!$employee) {
            return collect();
        }
        $ids = self::getDelegatedEmployeeIds($employee->id, $resortId);
        return collect([$employee])->merge($ids ? Employee::where('resort_id', $resortId)->whereIn('id', $ids)->get() : []);
    }

    /** getEmployeeRankPosition() of the first acting employee $qualifies accepts (self first), or null. */
    public static function actingRankPosition($employee, $resortId, callable $qualifies): ?array
    {
        foreach (self::actingEmployees($employee, $resortId) as $candidate) {
            $rankPosition = self::getEmployeeRankPosition($candidate);
            if ($qualifies($rankPosition, $candidate)) {
                return $rankPosition;
            }
        }
        return null;
    }

    /**
     * Get all employee IDs that the given delegate is currently acting on behalf of.
     * Returns array of employee IDs who are on approved leave with task_delegation = $delegateEmpId.
     *
     * @param int $delegateEmpId
     * @param int|null $resortId
     * @return array
     */
    public static function getDelegatedEmployeeIds($delegateEmpId, $resortId = null)
    {
        if (empty($delegateEmpId)) {
            return [];
        }

        $today = \Carbon\Carbon::today()->format('Y-m-d');

        $query = \App\Models\EmployeeLeave::where('task_delegation', $delegateEmpId)
            ->where('status', 'Approved')
            ->where('from_date', '<=', $today)
            ->where('to_date', '>=', $today);

        if ($resortId) {
            $query->where('resort_id', $resortId);
        }

        return $query->pluck('emp_id')->unique()->toArray();
    }

    public static function GetResortPositionWiseRank($position_id,$position_rank, $resort_id)
    {

        // 'Rank' was not selected, so the "not a GM position" check below was always true.
        $ResortPosition = ResortPosition::where('resort_id', $resort_id)->where('id', $position_id)->first(['position_title', 'employee_category', 'Rank']);
        if($ResortPosition)
        {
            // WP1 — a Casual/Intern position must never be reassigned a
            // real rank by title-string match (e.g. a Casual "Security
            // Officer" hire would otherwise silently become rank 10 here).
            if (!empty($ResortPosition->employee_category)) {
                return 0;
            }
            // W2-C (round 4): the title stamps below hand out HR (3), Finance (7), Security (10), Engineering-head
            // (11) and Clinic (12) rights — only the HR head / master admin may grant them; anyone else keeps the
            // position's own rank.
            if (!self::mayGrantHrRights()) {
                return $position_rank;
            }
            if($ResortPosition->Rank != 8)   // not a gm rank
            {
                if($ResortPosition->position_title == "Security Officer") // SO
                {
                    return 10;
                }
                elseif($ResortPosition->position_title == "Director Of Finance") // DOF
                {
                    return 7;
                }
                elseif($ResortPosition->position_title == "Director Of Engineering") // DOE
                {
                    return 11;
                }
                elseif($ResortPosition->position_title == "Clinic Staff") // Clinic Staff
                {
                    return 12;
                }
                else
                {
                    if($ResortPosition)
                    {
                        $position = Position::where('position_title', $ResortPosition->position_title)->where('status', 'active')->first();
                        if($position)
                        {
                            return 3;
                        }
                        else
                        {
                            return $position_rank; // Return the original rank if no specific rank is found
                        }
                    }
                    else
                    {
                        return $position_rank; // Return the original rank if no specific rank is found
                    }
                }
            }
            else
            {
                return  $position_rank;
            }
        }
    }
    /**
     * Strips the background off a photographed signature so only the ink
     * strokes remain, for the capture -> preview -> confirm e-signature
     * upload flow (mobile + web, same server-side step per the shared
     * spec). Threshold-based, not AI background removal — intervention/
     * image (^2.7) is already a project dependency and this server only
     * has GD (no Imagick), so a plain "near-white becomes transparent"
     * pass needs no new dependency or external API call. Works well for
     * a signature on plain white/light paper; a messier photo (shadows,
     * off-white paper) would need a third-party API instead — not built
     * here, flagged as the documented tradeoff.
     *
     * @param string $rawImageContents Raw bytes of the uploaded photo.
     * @return string Raw PNG bytes with background pixels made transparent.
     */
    /**
     * A phone number in one stored format (E.164: "+9607654321"), or null when it isn't a valid number. Needs the
     * country code ("+" and 8-15 digits in total); a Maldives number (+960) must have exactly 7 local digits.
     * Spaces, dashes and brackets as typed are ignored.
     */
    public static function normalizePhone($value): ?string
    {
        $raw = trim((string) $value);
        if ($raw === '' || $raw[0] !== '+') {
            return null;
        }
        $digits = preg_replace('/[\s\-().]/', '', substr($raw, 1));
        if (!preg_match('/^\d{8,15}$/', $digits)) {
            return null;
        }
        if (str_starts_with($digits, '960') && strlen($digits) !== 10) {
            return null;
        }
        return '+' . $digits;
    }

    /** FM rule 9: largest upload (KB) on web and mobile File Management; empty (0-byte) files are refused too. */
    public const UPLOAD_MAX_KB = 20480;

    /**
     * File types any employee may upload as a document/attachment: no HTML, SVG, XML, scripts or executables.
     * Verify-2: + drawings/maps/diagrams (dwg, dxf, kmz, vsd, vsdx), Apple/Open office (pages, numbers, key, odp)
     * and phone audio/video (amr, m4v) that modules (maintenance, incidents, file management) receive.
     * Not kml: it is plain XML, which a browser can render (and run script in) when the link is opened inline;
     * kmz is the zipped form Google Earth / Maps export by default and is never rendered.
     */
    public const UPLOAD_EXTENSIONS = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'ppt', 'pptx', 'txt', 'rtf', 'odt', 'ods', 'odp',
        'pages', 'numbers', 'key', 'dwg', 'dxf', 'kmz', 'vsd', 'vsdx',
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif', 'bmp', 'tif', 'tiff', 'mp4', 'm4v', 'mov', 'avi', '3gp', 'webm', 'mp3', 'm4a', 'wav', 'aac', 'ogg', 'amr', 'zip'];

    /**
     * Validation rule for a person's name: letters (any language), spaces, dots, hyphens and apostrophes (' and ’,
     * e.g. D'Souza, O’Neil) — no digits, double quotes or <>. Verify-2: apostrophes were refused.
     */
    public const PERSON_NAME_RULE = "regex:/^[\pL\pM][\pL\pM\s.\-'\x{2019}]*$/u";

    /**
     * Why a background-removed image doesn't look like a signature, or null when it does. A signature on paper leaves
     * a small share of dark, mostly colourless ink after removeSignatureBackground(); a photo (grass, a face, a room)
     * leaves most of the picture, or lots of colour. Shown to the user as-is.
     */
    public static function signatureImageProblem(string $processedPng): ?string
    {
        $gd = @imagecreatefromstring($processedPng);
        if (!$gd) {
            return 'This file could not be read as an image.';
        }
        $w = imagesx($gd);
        $h = imagesy($gd);
        $step = max(1, (int) floor(sqrt(($w * $h) / 40000)));   // sample ~40k pixels whatever the size
        $total = $ink = $coloured = 0;
        for ($y = 0; $y < $h; $y += $step) {
            for ($x = 0; $x < $w; $x += $step) {
                $total++;
                $rgba = imagecolorat($gd, $x, $y);
                if ((($rgba >> 24) & 0x7F) >= 120) {
                    continue;   // transparent background
                }
                $ink++;
                $r = ($rgba >> 16) & 0xFF;
                $g = ($rgba >> 8) & 0xFF;
                $b = $rgba & 0xFF;
                // Blue / black pen is normal ink; strongly coloured non-blue pixels (grass, skin, a flower) are not.
                if (max($r, $g, $b) - min($r, $g, $b) > 80 && !($b >= $r && $b >= $g)) {
                    $coloured++;
                }
            }
        }
        imagedestroy($gd);
        $inkShare = $total ? $ink / $total : 0;
        if ($inkShare < 0.003) {
            return 'No signature was found in this photo. Sign in dark ink on plain white paper and try again.';
        }
        if ($inkShare > 0.35 || ($ink && $coloured / $ink > 0.3)) {
            return 'This does not look like a signature. Photograph only your signature, in dark ink on plain white paper.';
        }
        return null;
    }

    public static function removeSignatureBackground(string $rawImageContents): string
    {
        $image = \Intervention\Image\Laravel\Facades\Image::read($rawImageContents);

        // Bound the pixel-loop cost below — a signature doesn't need to be
        // huge, and this runs synchronously in the request. scaleDown()
        // never upsizes (matches the old resize()+upsize() constraint).
        if ($image->width() > 900) {
            $image->scaleDown(width: 900);
        }

        $gd = $image->core()->native();
        imagealphablending($gd, false);
        imagesavealpha($gd, true);
        $width = imagesx($gd);
        $height = imagesy($gd);
        $transparent = imagecolorallocatealpha($gd, 255, 255, 255, 127);
        // 0 (opaque) .. 255 (white) brightness scale — pixels brighter than
        // this become fully transparent. Ink (dark strokes) stays opaque.
        $threshold = 200;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $rgb = imagecolorat($gd, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $brightness = (int) round(($r + $g + $b) / 3);
                if ($brightness >= $threshold) {
                    imagesetpixel($gd, $x, $y, $transparent);
                }
            }
        }

        ob_start();
        imagepng($gd);
        return ob_get_clean();
    }

    /**
     * AES-256-CBC encrypt raw bytes before they're written to storage —
     * same scheme FileManageController::StoreFolderFiles() already uses
     * for regular document uploads (IV prepended to the ciphertext, same
     * key derivation). Centralized here because the e-signature feature
     * needs this exact block at 4 write sites; a copy-pasted crypto
     * primitive is the wrong kind of duplication to carry across 4 files.
     */
    public static function encryptFileBytes(string $plaintext): string
    {
        $key = \App\Helpers\Common::fileEncryptionKey();
        $iv = random_bytes(16);
        $encrypted = $iv . openssl_encrypt($plaintext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if ($encrypted === false) {
            throw new \Exception('Encryption failed: ' . openssl_error_string());
        }
        return $encrypted;
    }

    /**
     * Reverses encryptFileBytes() — same IV-prefix convention as
     * FileManageController::ShareFile()'s decrypt block.
     */
    public static function decryptFileBytes(string $encryptedData): string
    {
        if (empty($encryptedData) || strlen($encryptedData) < 16) {
            throw new \Exception('Invalid or corrupted encrypted data');
        }
        $key = \App\Helpers\Common::fileEncryptionKey();
        $iv = substr($encryptedData, 0, 16);
        $cipherText = substr($encryptedData, 16);
        $decryptedData = openssl_decrypt($cipherText, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if ($decryptedData === false) {
            throw new \Exception('Decryption failed: ' . openssl_error_string());
        }
        return $decryptedData;
    }

    /**
     * True if $bytes decrypts to something that looks like a real image
     * (PNG/JPEG/GIF magic header) under encryptFileBytes()'s scheme. Used
     * by the signature backfill command to make itself safely re-runnable
     * — already-encrypted rows/files must not be re-encrypted.
     */
    public static function looksLikeEncryptedImage(string $bytes): bool
    {
        try {
            $decrypted = self::decryptFileBytes($bytes);
        } catch (\Throwable $e) {
            return false;
        }
        return self::looksLikeImageBytes($decrypted);
    }

    public static function looksLikeImageBytes(string $bytes): bool
    {
        if (strlen($bytes) < 8) {
            return false;
        }
        $png = "\x89PNG\r\n\x1a\n";
        $jpg = "\xFF\xD8\xFF";
        $gif87 = 'GIF87a';
        $gif89 = 'GIF89a';
        return str_starts_with($bytes, $png)
            || str_starts_with($bytes, $jpg)
            || str_starts_with($bytes, $gif87)
            || str_starts_with($bytes, $gif89);
    }

    /**
     * Days in [$start, $end] with no attendance status marked (nobody
     * recorded Present/Absent/DayOff/leave). Future days are excluded.
     * Payroll shows this next to present/day-off/unpaid so the gap to the
     * period's total days is explained; mirrors the register's `not_marked`.
     * $records: attendance rows (models/objects/arrays with date + Status) for ONE employee.
     */
    /**
     * [start, end] of the payroll period holding $date: cutoff+1 of one month to the cutoff of the next, the
     * cutoff clamped to the month's length — the rule the payroll run's period list uses. Final settlement
     * uses it too so a leaver's month is the same window the run pays (was cutoff → cutoff−1, and addMonth()
     * overflowed a month-end date into a 59-day window).
     */
    public static function payrollPeriodContaining($date, int $cutoffDay): array
    {
        $cut = fn (Carbon $month) => $month->copy()->day(min($cutoffDay, $month->daysInMonth));
        $d = Carbon::parse($date)->startOfDay();
        $end = $cut($d->copy()->startOfMonth());
        if ($d->gt($end)) {
            $end = $cut($d->copy()->startOfMonth()->addMonthNoOverflow());
        }
        $start = $cut($end->copy()->startOfMonth()->subMonthNoOverflow())->addDay();
        return [$start, $end];
    }

    /**
     * Roster lookups a payroll calculation needs, loaded once per run.
     * A check-in always writes 'Present' and nothing writes DayOff/Absent
     * attendance rows, so pay code that counted only those rows never paid a
     * day off nor saw a no-show; the roster (duty_roster_entries) has both.
     * $attendanceIds: the run's parent_attendaces ids (for their breaks).
     */
    public static function payrollRosterContext($resortId, $empIds, $start, $end, $attendanceIds): array
    {
        $toMinutes = function ($hm) {
            [$h, $m] = array_pad(explode(':', (string) $hm), 2, 0);
            return (int) $h * 60 + (int) $m;
        };
        return [
            'roster' => DB::table('duty_roster_entries')->whereIn('Emp_id', $empIds)
                ->whereBetween('date', [Carbon::parse($start)->format('Y-m-d'), Carbon::parse($end)->format('Y-m-d')])
                ->get(['Emp_id', 'date', 'Status'])->groupBy('Emp_id'),
            'shift_minutes' => DB::table('shift_settings')->where('resort_id', $resortId)->pluck('TotalHours', 'id')->map($toMinutes),
            'break_minutes' => DB::table('break_attendaces')->whereIn('Parent_attd_id', $attendanceIds)->where('Total_Break_Time', '!=', '')
                ->get(['Parent_attd_id', 'Total_Break_Time'])->groupBy('Parent_attd_id')
                ->map(fn ($rows) => $rows->sum(fn ($b) => $toMinutes($b->Total_Break_Time))),
            'break_included' => self::attendanceSettings($resortId)['break_included_in_shift'], // QA M5-H4 (rule 1)
        ];
    }

    /**
     * One employee's paid day-offs and no-shows in a run, from attendance
     * rows plus the roster. Day off = marked DayOff anywhere, unless they
     * worked it (then it's a present day). No-show = a rostered workday that
     * has passed with no attendance row at all (approved leave writes its
     * own FullDayLeave row), returned shaped like an Absent attendance row.
     */
    public static function payrollDayMarks(array $records, array $context, $empId): array
    {
        $ymd = fn ($d) => Carbon::parse($d)->format('Y-m-d');
        $present = ['Present', 'On-Time', 'Late', 'ShortLeave', 'HalfDay'];
        $records = collect($records);
        $marked = $records->map(fn ($r) => $ymd(data_get($r, 'date')))->flip();
        $worked = $records->whereIn('Status', $present)->map(fn ($r) => $ymd(data_get($r, 'date')))->flip();
        $roster = collect($context['roster'][$empId] ?? []);
        $today = Carbon::today()->format('Y-m-d');

        return [
            'day_off_dates' => $records->where('Status', 'DayOff')->pluck('date')->merge($roster->where('Status', 'DayOff')->pluck('date'))
                ->map($ymd)->unique()->reject(fn ($d) => isset($worked[$d]))->values(),
            'no_shows' => $roster->where('Status', '!=', 'DayOff')->pluck('date')->map($ymd)->unique()
                ->reject(fn ($d) => isset($marked[$d]) || $d >= $today)
                ->map(fn ($d) => (object) ['date' => $d, 'Status' => 'Absent', 'note' => null])->values(),
        ];
    }

    /**
     * Share of a day's pay one present attendance row earns. DayWiseTotalHours
     * is net of breaks while a shift's length includes its break, so time on
     * shift (net + breaks) is compared with the shift itself: a completed
     * shift is a full day. No recorded hours = a data gap, paid as a full day.
     */
    public static function payrollDayFraction($rec, array $context): float
    {
        $hours = data_get($rec, 'DayWiseTotalHours');
        if (empty($hours) || in_array($hours, ['0', '0:0', '0:00', '00:00'], true)) {
            return 1.0;
        }
        [$h, $m] = array_pad(explode(':', (string) $hours), 2, 0);
        // Shift hours include the break (rule 1, default): time on shift = net + breaks. Otherwise the shift is work only.
        $onShift = (int) $h * 60 + (int) $m + (($context['break_included'] ?? true) ? ($context['break_minutes'][data_get($rec, 'id')] ?? 0) : 0);
        return min(1.0, $onShift / max(1, $context['shift_minutes'][data_get($rec, 'Shift_id')] ?? 480));
    }

    public static function unaccountedDays($records, $start, $end): int
    {
        $marked = [];
        foreach ($records as $r) {
            if (!empty(data_get($r, 'Status'))) {
                $marked[Carbon::parse(data_get($r, 'date'))->format('Y-m-d')] = true;
            }
        }

        $last = Carbon::parse($end)->min(Carbon::today());
        $count = 0;
        for ($d = Carbon::parse($start)->startOfDay(); $d->lte($last); $d->addDay()) {
            if (!isset($marked[$d->format('Y-m-d')])) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Payroll rule 5: 'friday' for a Friday, 'holiday' for a national public holiday or the organization's own
     * declared holiday, otherwise null. Shared by the Permanent run, the Casual run and the dashboard estimate.
     */
    public static function payrollPremiumDay(int $resortId, $date): ?string
    {
        $d = Carbon::parse($date);
        if ($d->isFriday()) {
            return 'friday';
        }
        // Called for every attendance row of a run: load the holiday lists once per application instance (one request,
        // one test) instead of two queries per row.
        static $cache = null;
        $cache ??= new \WeakMap();
        $c = $cache[app()] ?? ['national' => self::publicHolidayDates(), 'own' => []];
        $c['own'][$resortId] ??= DB::table('resortholidays')->where('resort_id', $resortId)->whereNotNull('PublicHolidaydate')
            ->pluck('PublicHolidaydate')->mapWithKeys(fn ($h) => [Carbon::parse($h)->format('Y-m-d') => true])->all();
        $cache[app()] = $c;
        $ymd = $d->format('Y-m-d');
        return isset($c['national'][$ymd]) || isset($c['own'][$resortId][$ymd]) ? 'holiday' : null;
    }

    /**
     * Payroll rules 5-7, 13 and 16 (product owner) for one employee:
     * - overtime: approved overtime is paid. The Benefit Grid wins over the profile's entitled_overtime switch
     *   (a grade whose grid says overtime 'n/a' gets none); ranks in payroll.ot_exempt_ranks (manager and above by
     *   default) get none either.
     * - premium_day: a worked Friday / declared holiday earns the extra 0.5x on the shift (salary already pays 1x).
     *   Exempt ranks only when payroll.exempt_holiday_work is 'pay' (default 'day_off' = replacement day, not paid).
     * - premium_rates: overtime on a Friday / holiday is paid at the Friday / holiday rate. Casuals and interns are
     *   outside the 1.5x rule (rule 6), so both premium flags are false for them.
     *
     * @return array{overtime: bool, premium_day: bool, premium_rates: bool}
     */
    public static function payrollOtEntitlement($employee): array
    {
        $permanent = self::manningCategory((string) ($employee->employment_type ?? '')) === 'Permanent';
        $grade = self::resolveEmpGrade($employee->resort_id, $employee->rank, $employee->benefit_grid_level ?? null);
        $gridOvertime = $grade ? \App\Models\ResortBenifitGrid::where('resort_id', $employee->resort_id)
            ->where('emp_grade', $grade)->where('status', 'Active')->value('overtime') : null;
        $exempt = in_array((int) $employee->rank, array_map('intval', (array) \App\Services\Policy\PolicyResolver::get('payroll.ot_exempt_ranks', $employee)), true);

        return [
            'overtime' => !$exempt && ($gridOvertime === null || $gridOvertime === 'yes'),
            'premium_day' => $permanent && (!$exempt || \App\Services\Policy\PolicyResolver::get('payroll.exempt_holiday_work', $employee) === 'pay'),
            'premium_rates' => $permanent,
        ];
    }

    /**
     * Advance / loan instalments a payroll run may recover (rules 2 and 3): still Pending, due on or before the
     * period end (a month with no run is collected by the next one), from advances HR, Finance and GM have all
     * approved. Oldest first. `currency` is payroll_advance.currency — empty means USD, the rule the reschedule
     * screen already uses. payroll_recovery_schedule has no resort_id: callers pass their own resort's employee ids.
     */
    public static function recoverableInstalments(array $employeeIds, string $periodEnd): \Illuminate\Support\Collection
    {
        return DB::table('payroll_recovery_schedule as rs')
            ->join('payroll_advance as pa', 'pa.id', '=', 'rs.payroll_advance_id')
            ->whereIn('rs.employee_id', $employeeIds ?: [0])
            ->where('rs.status', 'Pending')
            ->whereDate('rs.repayment_date', '<=', $periodEnd)
            ->where('pa.hr_status', 'Approved')->where('pa.finance_status', 'Approved')->where('pa.gm_status', 'Approved')
            ->orderBy('rs.repayment_date')->orderBy('rs.id')
            ->get(['rs.id', 'rs.employee_id', 'rs.amount', 'rs.repayment_date',
                DB::raw("COALESCE(NULLIF(pa.currency, ''), 'USD') as currency")]);
    }

    /**
     * Copies whatever signature is CURRENTLY on an approver's profile into
     * a permanent, immutable location tied to one specific approval/
     * consent record, and returns the frozen name/path/timestamp for the
     * caller to store on that record. Never re-derive a past approval's
     * signature from ResortAdmin.signature_img later — that's the live
     * value, not the historical one; a re-upload or profile change must
     * never alter what a past approval shows.
     *
     * Call this ONCE, at the exact moment an approval/consent action is
     * recorded (e.g. inside API\LeaveController::handleLeaveAction()),
     * after confirming signature_img is non-empty (same "Authorized
     * signature is missing" gate already proven in
     * InterviewAssessmentController et al.).
     *
     * @param int $resortAdminId The approver — Auth::guard('api'|'resort-admin')->user()->id.
     * @param string $approvalContext Short slug identifying the module, e.g. 'leave'.
     * @param int|string $recordId The approval record's own id (folder-scopes the snapshot).
     * @return array{name: ?string, signature_img: ?string, timestamp: ?\Illuminate\Support\Carbon}
     */
    public static function snapshotSignature(int $resortAdminId, string $approvalContext, $recordId): array
    {
        $admin = ResortAdmin::with('resort')->find($resortAdminId);
        $timestamp = now();

        if (!$admin || empty($admin->signature_img)) {
            $sig = ['name' => $admin ? trim($admin->first_name . ' ' . $admin->last_name) : null, 'signature_img' => null, 'timestamp' => $timestamp];
        } else {
            $name = trim($admin->first_name . ' ' . $admin->last_name);
            $resortFolder = optional($admin->resort)->resort_id ?: $admin->resort_id;
            $ext = pathinfo($admin->signature_img, PATHINFO_EXTENSION) ?: 'png';
            $snapshotPath = $resortFolder . '/public/approvals/' . $approvalContext . '/' . $recordId . '/signature.' . $ext;

            try {
                $contents = StorageHelper::get($admin->signature_img);
                StorageHelper::put($snapshotPath, $contents);
                $sig = ['name' => $name, 'signature_img' => $snapshotPath, 'timestamp' => $timestamp];
            } catch (\Throwable $e) {
                \Log::warning('snapshotSignature: failed to copy signature for approver ' . $resortAdminId . ' (' . $approvalContext . '/' . $recordId . '): ' . $e->getMessage());
                $sig = ['name' => $name, 'signature_img' => null, 'timestamp' => $timestamp];
            }
        }

        // F8: every frozen signature also lands in the acknowledgement ledger (IP, user agent, channel). Never throws.
        \App\Services\AcknowledgementService::fromSnapshot($resortAdminId, $approvalContext, $recordId, $sig);

        return $sig;
    }

    /**
     * Resolves a StorageHelper-relative path (local disk today, Wasabi in
     * prod — see CLAUDE.md storage rules) to a base64 data: URI, for
     * embedding directly in a PDF template via <img src="...">. Used by
     * the shared signature-block partial (resources/views/resorts/
     * pdf_partials/_signature_block.blade.php) instead of a local
     * filesystem path or a public URL — Dompdf can't reliably fetch a
     * remote Wasabi URL mid-render, and a local path breaks the moment
     * storage isn't local (the exact bug LetterheadSetting::
     * imageAbsolutePath() already has via public_path()).
     */
    public static function signatureImageDataUri(?string $path): ?string
    {
        if (empty($path)) {
            return null;
        }
        try {
            if (!StorageHelper::disk()->exists($path)) {
                return null;
            }
            $contents = self::decryptFileBytes(StorageHelper::get($path));
            // A plaintext (never-encrypted) or corrupt file either fails to
            // decrypt above or decrypts to garbage — never treat it as a
            // usable signature.
            if (@getimagesizefromstring($contents) === false) {
                return null;
            }
            // Not StorageHelper::disk()->mimeType($path) — that sniffs the
            // on-disk (encrypted) bytes, which no longer have a real image
            // header to detect. Every signature write path saves a .png.
            return 'data:image/png;base64,' . base64_encode($contents);
        } catch (\Throwable $e) {
            \Log::warning('signatureImageDataUri failed for path ' . $path . ': ' . $e->getMessage());
            return null;
        }
    }

    /**
     * The resort's HR Director — employer signatory on Job Descriptions,
     * independent of whoever presses Issue. Active EXCOM (rank 1) of the
     * HR department or anyone titled Director of HR / HR Director /
     * Director of Human Resources / Human Resources Director; falls back
     * to the HR department's HOD (rank 2). HR department matching mirrors
     * getResortHrEmployeeIds(). Multiple matches: prefer rank 1 + title,
     * then lowest employee id, and return a warning naming who was chosen.
     *
     * @return array{employee: ?\App\Models\Employee, warning: ?string}
     */
    public static function resolveHrDirector($resortId): array
    {
        $hrDeptIds = self::hrDepartmentIds($resortId);

        $active = fn($q) => $q->where(fn($qq) => $qq->whereNull('status')->orWhere('status', 'Active')->orWhere('status', 'Probationary'));
        $isDirectorTitle = fn($e) => (bool) preg_match(
            '/^\s*(director\s+of\s+(hr|human\s+resources?)|(hr|human\s+resources?)\s+director)\s*$/i',
            optional($e->position)->position_title ?? ''
        );

        $candidates = \App\Models\Employee::with('position')->where('resort_id', $resortId)->tap($active)->get()
            ->filter(fn($e) => (in_array($e->Dept_id, $hrDeptIds) && (int) $e->rank === 1) || $isDirectorTitle($e))
            ->sortBy([fn($a, $b) => (int) ($isDirectorTitle($b) && (int) $b->rank === 1) <=> (int) ($isDirectorTitle($a) && (int) $a->rank === 1), ['id', 'asc']])
            ->values();

        if ($candidates->isEmpty() && !empty($hrDeptIds)) {
            $candidates = \App\Models\Employee::with('position')->where('resort_id', $resortId)
                ->whereIn('Dept_id', $hrDeptIds)->where('rank', 2)->tap($active)->orderBy('id')->get();
        }

        $chosen = $candidates->first();
        $warning = null;
        if ($chosen && $candidates->count() > 1) {
            $names = $candidates->map(fn($e) => optional($e->resortAdmin)->first_name . ' ' . optional($e->resortAdmin)->last_name)->implode(', ');
            $warning = 'Multiple HR Director candidates found (' . $names . '); used ' . trim(optional($chosen->resortAdmin)->first_name . ' ' . optional($chosen->resortAdmin)->last_name) . '.';
        }
        return ['employee' => $chosen, 'warning' => $warning];
    }

    /**
     * Renders the per-employee Job Description PDF from a
     * job_description_employee_records row and (re)saves it into the
     * employee's File Management categorized folder — mirrors
     * TransferController::saveTransferLetterToFileManagement()'s
     * encrypted-upload pattern. Called both when HR first issues the JD
     * (Pending, no employee signature yet) and again after the employee
     * consents (Signed, both signatures present), so it always renders
     * whatever is currently on the record's snapshot columns.
     *
     * The storage path is deterministic (keyed by record id), so a
     * re-render overwrites the same object instead of piling up a new
     * file per resend/consent — same for the ChildFileManagement row,
     * looked up by File_Path and updated in place rather than duplicated.
     */
    public static function generateAndStoreJobDescriptionPdf(\App\Models\JobDescriptionEmployeeRecord $record): ?string
    {
        try {
            $jobDescription = $record->jobDescription;
            $employee = $record->employee;
            if (!$jobDescription || !$employee) {
                \Log::warning('generateAndStoreJobDescriptionPdf: missing job description or employee for record #' . $record->id);
                return null;
            }

            $folder = \App\Models\FilemangementSystem::where('resort_id', $record->resort_id)
                ->where('Folder_Name', $employee->Emp_id)
                ->where('Folder_Type', 'categorized')
                ->where('UnderON', 0)
                ->first();

            if (!$folder) {
                \Log::warning('generateAndStoreJobDescriptionPdf: no File Management folder for employee ' . $employee->Emp_id);
                return null;
            }

            $resortData = Resort::find($record->resort_id);
            $sitesettings = ResortSiteSettings::where('resort_id', $record->resort_id)->first(['resort_id', 'header_img', 'footer_img', 'Footer']);

            $pdf = \PDF::loadView('resorts.talentacquisition.jobdescription.employee_download', [
                'record' => $record,
                'j' => $jobDescription,
                'sitesettings' => $sitesettings,
                'ResortData' => $resortData,
            ]);
            $pdf->setPaper('a4', 'portrait');
            $pdfBinary = $pdf->output();

            $resortFolder = optional($resortData)->resort_id ?: $record->resort_id;
            $path = $resortFolder . '/public/categorized/' . $folder->Folder_unique_id . '/jd_' . $record->id . '.pdf.enc';

            $key = \App\Helpers\Common::fileEncryptionKey();
            $iv  = random_bytes(16);
            $encrypted = $iv . openssl_encrypt($pdfBinary, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
            if ($encrypted === false) {
                throw new \Exception('Encryption failed: ' . openssl_error_string());
            }

            StorageHelper::disk()->put($path, $encrypted, [
                'ContentType'        => 'application/octet-stream',
                'ContentDisposition' => 'attachment; filename="Job Description.pdf"',
            ]);

            $existing = \App\Models\ChildFileManagement::where('resort_id', $record->resort_id)
                ->where('Parent_File_ID', $folder->id)
                ->where('File_Path', $path)
                ->first();

            if ($existing) {
                $existing->File_Size = round(strlen($pdfBinary) / 1024, 2);
                $existing->save();
            } else {
                \App\Models\ChildFileManagement::create([
                    'resort_id'      => $record->resort_id,
                    'unique_id'      => substr(md5(uniqid('jd-employee', true)), 0, 10),
                    'Parent_File_ID' => $folder->id,
                    'File_Name'      => 'Job Description',
                    'NewFileName'    => 'Job Description',
                    'File_Type'      => 'pdf',
                    'File_Size'      => round(strlen($pdfBinary) / 1024, 2),
                    'File_Path'      => $path,
                    'File_Extension' => 'pdf',
                ]);
            }

            $record->pdf_path = $path;
            $record->save();

            return $path;
        } catch (\Throwable $e) {
            \Log::error('generateAndStoreJobDescriptionPdf failed for record #' . $record->id . ': ' . $e->getMessage());
            return null;
        }
    }

    public static function UploadProfileAwsPic($basePath,$file)
    {
        // Same write as every other upload. The old copy here ignored put()'s result, so a refused write (e.g. the
        // storage account blocked) still reported success and saved a picture that was never stored.
        $result = StorageHelper::uploadImage($basePath, $file);
        if (!$result['status']) {
            return ['status' => false, 'msg' => 'The profile picture could not be stored. Please try again.'];
        }
        return $result;
    }



    /**
     * Determine employee rank and whether user belongs to HR.
     *
     * @param  \App\Models\Employee|int|null  $employee
     * @return array  ['rank' => string|null, 'isHR' => bool]
     */
    public static function getEmployeeRank($employee = null)
    {
        // Handle employee instance or ID
        if (is_numeric($employee)) {
            $employee = Employee::find($employee);
        }

        if (!$employee) {
            return ['rank' => null, 'isHR' => false];
        }

        // === Department-based HR detection ===
        $department = $employee->department ?? null;
        $isHR = false;

        if ($department) {
            $isHR = self::isHrAliasName($department->name, $department->short_name, $department->code);
        }

        // === Optional: rank logic (if config still used) ===
        $rankMap = config('settings.eligibilty', []);
        $rankKey = $employee->rank ?? null;
        $rankValue = $rankMap[$rankKey] ?? null;

        return [
            'rank' => $title ?? $rankValue,
            'isHR' => $isHR,
        ];
    }

    /**
     * Determine employee rank and position (HR, Finance, GM).
     *
     * @param  \App\Models\Employee|int|null  $employee
     * @return array  [
     *     'rank' => string|null,
     *     'position' => 'HR'|'Finance'|'GM'|null,
     * ]
     */
    public static function getEmployeeRankPosition($employee = null)
    {
        // If ID is passed, fetch employee
        if (is_numeric($employee)) {
            $employee = Employee::find($employee);
        }

        if (!$employee) {
            return [
                'rank' => null,
                'position' => null
            ];
        }

        // ===== Determine role =====
        // Verify-3 M5: the shared department rules (accent-safe, this resort, names protected by the department
        // hook) and, for GM, rank 8 as hasFullDataAccess decides it — never a department name.
        $deptId = $employee->Dept_id ?? null;
        $resortId = $employee->resort_id ?? null;
        $position = null;

        if (self::isHRDepartment($deptId, $resortId)) {
            $position = 'HR';
        }
        elseif (self::isFinanceDepartment($deptId, $resortId)) {
            $position = 'Finance';
        }
        elseif ((int) ($employee->rank ?? 0) === 8) {
            $position = 'GM';
        }

        // ===== Get Rank from config =====
        $rankMap = config('settings.eligibilty', []);
        $rankKey = $employee->rank ?? null;
        $rankValue = $rankMap[$rankKey] ?? null;

        return [
            'rank' => $rankValue,
            'position' => $position,
        ];
    }

    /**
     * Calculate position total budget from employees and vacant positions
     *
     * @param array $positionData Position data with employees and vacant configurations
     * @param object $resortCosts Collection of resort budget costs
     * @param int $resortId Resort ID for currency conversion
     * @return float Total budget for the position
     */
    public static function calculatePositionTotal($positionData, $resortCosts, $resortId)
    {
        // Canonical path: per-employee and per-vacant yearly_total have been
        // pre-computed by BudgetController::viewConsolidatedBudget via
        // annualBudgetForEmployee / annualBudgetForVacantSlot. Summing those
        // here keeps the consolidated badges aligned with view-budget. We
        // still fall back to the legacy aggregation for any caller that
        // doesn't set yearly_total on the rows.

        $grandTotal = 0.0;
        $missingYearlyTotal = false;

        if (!empty($positionData['employees'])) {
            foreach ($positionData['employees'] as $employee) {
                if (isset($employee->yearly_total)) {
                    $grandTotal += (float) $employee->yearly_total;
                } else {
                    $missingYearlyTotal = true;
                    break;
                }
            }
        }

        if (!$missingYearlyTotal &&
            !empty($positionData['max_counts']['max_vacantcount']) &&
            $positionData['max_counts']['max_vacantcount'] > 0) {
            for ($i = 1; $i <= $positionData['max_counts']['max_vacantcount']; $i++) {
                $vacantConfig = $positionData['vacant_configurations'][$i] ?? null;
                if ($vacantConfig) {
                    if (isset($vacantConfig['yearly_total'])) {
                        $grandTotal += (float) $vacantConfig['yearly_total'];
                    } else {
                        $missingYearlyTotal = true;
                        break;
                    }
                }
            }
        }

        if (!$missingYearlyTotal) {
            return $grandTotal;
        }

        // -- Legacy fallback (only when canonical yearly_total absent) -------
        $mvrToDollarRate = 0.065;
        $resortSettings = ResortSiteSettings::where('resort_id', $resortId)->first();
        if ($resortSettings && $resortSettings->MVRtoDoller) {
            $mvrToDollarRate = $resortSettings->MVRtoDoller;
        }

        $totalBasicSalary = 0;
        $totalCurrentSalary = 0;
        $costTotals = [];

        foreach ($resortCosts as $cost) {
            $costTotals[$cost->id] = 0;
        }

        if (!empty($positionData['employees'])) {
            foreach ($positionData['employees'] as $employee) {
                $totalBasicSalary += $employee->configured_basic_salary ?? 0;
                $totalCurrentSalary += $employee->configured_current_salary ?? 0;

                if (isset($employee->budget_configurations) && $employee->budget_configurations->isNotEmpty()) {
                    foreach ($employee->budget_configurations as $config) {
                        $valueInUSD = $config->currency === 'MVR'
                            ? $config->value * $mvrToDollarRate
                            : $config->value;
                        $costTotals[$config->resort_budget_cost_id] = ($costTotals[$config->resort_budget_cost_id] ?? 0) + $valueInUSD;
                    }
                }
            }
        }

        if (!empty($positionData['max_counts']['max_vacantcount']) && $positionData['max_counts']['max_vacantcount'] > 0) {
            for ($i = 1; $i <= $positionData['max_counts']['max_vacantcount']; $i++) {
                $vacantConfig = $positionData['vacant_configurations'][$i] ?? null;
                if ($vacantConfig) {
                    $totalBasicSalary += $vacantConfig['vacant_budget_cost']->basic_salary ?? 0;
                    $totalCurrentSalary += $vacantConfig['vacant_budget_cost']->current_salary ?? 0;

                    if (isset($vacantConfig['configurations'])) {
                        foreach ($vacantConfig['configurations'] as $config) {
                            $valueInUSD = $config->currency === 'MVR'
                                ? $config->value * $mvrToDollarRate
                                : $config->value;
                            $costTotals[$config->resort_budget_cost_id] = ($costTotals[$config->resort_budget_cost_id] ?? 0) + $valueInUSD;
                        }
                    }
                }
            }
        }

        return $totalBasicSalary + $totalCurrentSalary + array_sum($costTotals);
    }

    /**
     * Calculate section total budget from all positions in the section
     *
     * @param array $sectionData Section data with positions
     * @param object $resortCosts Collection of resort budget costs
     * @param int $resortId Resort ID for currency conversion
     * @return float Total budget for the section
     */
    public static function calculateSectionTotal($sectionData, $resortCosts, $resortId)
    {
        $sectionTotal = 0;

        if (!empty($sectionData['positions'])) {
            foreach ($sectionData['positions'] as $positionName => $positionData) {
                $sectionTotal += self::calculatePositionTotal($positionData, $resortCosts, $resortId);
            }
        }

        return $sectionTotal;
    }

    /**
     * Calculate department total budget from sections and direct positions
     *
     * @param array $departmentData Department data with sections and positions
     * @param object $resortCosts Collection of resort budget costs
     * @param int $resortId Resort ID for currency conversion
     * @return float Total budget for the department
     */
    public static function calculateDepartmentTotal($departmentData, $resortCosts, $resortId)
    {
        $departmentTotal = 0;

        // Sum totals from sections
        if (!empty($departmentData['sections'])) {
            foreach ($departmentData['sections'] as $sectionName => $sectionData) {
                $departmentTotal += self::calculateSectionTotal($sectionData, $resortCosts, $resortId);
            }
        }

        // Sum totals from direct positions (not in sections)
        if (!empty($departmentData['positions'])) {
            foreach ($departmentData['positions'] as $positionName => $positionData) {
                $departmentTotal += self::calculatePositionTotal($positionData, $resortCosts, $resortId);
            }
        }

        return $departmentTotal;
    }

    /**
     * Calculate division total budget from all departments
     *
     * @param array $divisionData Division data with departments
     * @param object $resortCosts Collection of resort budget costs
     * @param int $resortId Resort ID for currency conversion
     * @return float Total budget for the division
     */
    public static function calculateDivisionTotal($divisionData, $resortCosts, $resortId)
    {
        $divisionTotal = 0;

        if (!empty($divisionData['departments'])) {
            foreach ($divisionData['departments'] as $departmentName => $departmentData) {
                $divisionTotal += self::calculateDepartmentTotal($departmentData, $resortCosts, $resortId);
            }
        }

        return $divisionTotal;
    }

    /**
     * Calculate yearly total for an employee or vacant position
     * This includes: Basic Salary + Current Salary + Sum of all cost configurations (converted to USD)
     *
     * @param object $employeeOrVacant Employee or Vacant object with configured salaries and budget_configurations
     * @param int $resortId Resort ID for currency conversion
     * @return float Yearly total in USD
     */
    public static function calculateYearlyTotal($employeeOrVacant, $resortId)
    {
        // Get MVR to Dollar conversion rate
        $mvrToDollarRate = 0.065; // Default value (1 MVR = 0.065 USD)
        $resortSettings = ResortSiteSettings::where('resort_id', $resortId)->first();
        if ($resortSettings && $resortSettings->MVRtoDoller) {
            $mvrToDollarRate = $resortSettings->MVRtoDoller;
        }

        // Get salaries (yearly totals)
        $basicSalary = $employeeOrVacant->configured_basic_salary ??
                      (isset($employeeOrVacant->basic_salary) ? $employeeOrVacant->basic_salary : 0);
        $currentSalary = $employeeOrVacant->configured_current_salary ??
                        (isset($employeeOrVacant->current_salary) ? $employeeOrVacant->current_salary : 0);

        // Sum all cost configurations (already yearly aggregated)
        $totalCosts = 0;
        if (isset($employeeOrVacant->budget_configurations) && $employeeOrVacant->budget_configurations->isNotEmpty()) {
            foreach ($employeeOrVacant->budget_configurations as $config) {
                // Convert to USD if needed (value is already yearly total)
                $valueInUSD = $config->currency === 'MVR'
                    ? $config->value * $mvrToDollarRate
                    : $config->value;
                $totalCosts += $valueInUSD;
            }
        }

        // Calculate yearly total: Basic Salary + Current Salary + All Costs
        $yearlyTotal = $basicSalary + $currentSalary + $totalCosts;

        return $yearlyTotal;
    }

    /**
     * Calculate yearly total for a vacant position from vacant_configurations array
     *
     * @param array $vacantConfig Vacant configuration array with vacant_budget_cost and configurations
     * @param int $resortId Resort ID for currency conversion
     * @return float Yearly total in USD
     */
    public static function calculateVacantYearlyTotal($vacantConfig, $resortId)
    {
        if (!$vacantConfig || !isset($vacantConfig['vacant_budget_cost'])) {
            return 0;
        }

        // Get MVR to Dollar conversion rate
        $mvrToDollarRate = 0.065; // Default value
        $resortSettings = ResortSiteSettings::where('resort_id', $resortId)->first();
        if ($resortSettings && $resortSettings->MVRtoDoller) {
            $mvrToDollarRate = $resortSettings->MVRtoDoller;
        }

        // Get salaries (yearly totals)
        $basicSalary = $vacantConfig['vacant_budget_cost']->basic_salary ?? 0;
        $currentSalary = $vacantConfig['vacant_budget_cost']->current_salary ?? 0;

        // Sum all cost configurations (already yearly aggregated)
        $totalCosts = 0;
        if (isset($vacantConfig['configurations']) && $vacantConfig['configurations']->isNotEmpty()) {
            foreach ($vacantConfig['configurations'] as $config) {
                // Convert to USD if needed (value is already yearly total)
                $valueInUSD = $config->currency === 'MVR'
                    ? $config->value * $mvrToDollarRate
                    : $config->value;
                $totalCosts += $valueInUSD;
            }
        }

        // Calculate yearly total: Basic Salary + Current Salary + All Costs
        $yearlyTotal = $basicSalary + $currentSalary + $totalCosts;

        return $yearlyTotal;
    }

    /**
     * Calculate overtime entries based on check-in, check-out, shift times, and breaks
     * Handles all scenarios:
     * 1. Overtime before shift (check-in before shift start)
     * 2. Overtime after shift (check-out after shift end)
     * 3. Early check-out scenarios
     * 4. Late check-in scenarios
     * 5. Split overtime (before and after shift)
     *
     * @param string $checkInTime Check-in time (H:i format)
     * @param string $checkOutTime Check-out time (H:i format)
     * @param string $shiftStartTime Shift start time (H:i format)
     * @param string $shiftEndTime Shift end time (H:i format)
     * @param string $date Attendance date (Y-m-d format)
     * @param array $breakData Array of break records with Break_OutTime, Break_InTime, Total_Break_Time
     * @param string $expectedOvertime Expected overtime from roster (HH:MM format, e.g., "02:00")
     * @return array Array of overtime entries to be created
     */
    public static function calculateOvertimeEntries($checkInTime, $checkOutTime, $shiftStartTime, $shiftEndTime, $date, $breakData = [], $expectedOvertime = '00:00', $resortId = null)
    {
        // QA M5-H4/M3 (rules 1-2): the organization's break rule and minimum overtime (see attendanceSettings()).
        $settings = self::attendanceSettings($resortId);
        if ($settings['break_included_in_shift']) {
            $breakData = []; // the break is part of the shift's hours, so it doesn't reduce time worked against the shift
        }

        $overtimeEntries = [];

        // CheckingTime/checkout/shift values are sometimes 'H:i:s' (with
        // seconds) and sometimes 'H:i' depending on caller — every
        // createFromFormat below hardcodes 'H:i', so an 'H:i:s' value
        // (e.g. "14:23:05") throws Carbon's "Trailing data" error. Strip
        // to HH:MM up front so the rest of this function can rely on a
        // single consistent format.
        $checkInTime = substr($checkInTime, 0, 5);
        $checkOutTime = substr($checkOutTime, 0, 5);
        $shiftStartTime = substr($shiftStartTime, 0, 5);
        $shiftEndTime = substr($shiftEndTime, 0, 5);

        // Parse times to Carbon instances
        $checkInCarbon = Carbon::createFromFormat('H:i', $checkInTime);
        $checkOutCarbon = Carbon::createFromFormat('H:i', $checkOutTime);
        $shiftStartCarbon = Carbon::createFromFormat('H:i', $shiftStartTime);
        $shiftEndCarbon = Carbon::createFromFormat('H:i', $shiftEndTime);

        // Combine with date for proper day handling
        $checkInDateTime = Carbon::createFromFormat('Y-m-d H:i', $date . ' ' . $checkInTime);
        $checkOutDateTime = Carbon::createFromFormat('Y-m-d H:i', $date . ' ' . $checkOutTime);
        $shiftStartDateTime = Carbon::createFromFormat('Y-m-d H:i', $date . ' ' . $shiftStartTime);
        $shiftEndDateTime = Carbon::createFromFormat('Y-m-d H:i', $date . ' ' . $shiftEndTime);

        // Handle overnight shifts (end time < start time means next day)
        $overnightShift = $shiftEndCarbon->lt($shiftStartCarbon);
        if ($overnightShift) {
            $shiftEndDateTime->addDay();
            // QA M5-H3 (rule 4): the day is the date the shift starts, so a check-in after midnight (before the
            // night shift's end) is a late arrival on that night, not hours before the day's shift.
            if ($checkInCarbon->lt($shiftStartCarbon) && $checkInCarbon->lte($shiftEndCarbon)) {
                $checkInDateTime->addDay();
                $checkOutDateTime->addDay();
            }
        }

        // Handle check-out on next day
        if ($checkOutDateTime->lt($checkInDateTime)) {
            $checkOutDateTime->addDay();
        }

        // Calculate expected shift duration in minutes
        $shiftDurationMinutes = (int) $shiftStartDateTime->diffInMinutes($shiftEndDateTime, true);

        // Parse expected overtime
        $expectedOvertimeMinutes = 0;
        if (!empty($expectedOvertime) && $expectedOvertime != '00:00') {
            $otParts = explode(':', $expectedOvertime);
            $expectedOvertimeMinutes = (isset($otParts[0]) ? (int)$otParts[0] : 0) * 60 + (isset($otParts[1]) ? (int)$otParts[1] : 0);
        }

        // Calculate total break time in minutes
        $totalBreakMinutes = 0;
        $breakPeriods = [];
        if (!empty($breakData)) {
            foreach ($breakData as $break) {
                $break = (object) $break; // callers pass models' toArray() rows as well as objects
                if (!empty($break->Break_OutTime) && !empty($break->Break_InTime)) {
                    $breakOutTime = substr($break->Break_OutTime, 0, 5);
                    $breakInTime = substr($break->Break_InTime, 0, 5);
                    $breakOut = Carbon::createFromFormat('Y-m-d H:i', $date . ' ' . $breakOutTime);
                    $breakIn = Carbon::createFromFormat('Y-m-d H:i', $date . ' ' . $breakInTime);
                    if ($breakOut->lt($checkInDateTime)) { // a break after midnight on a night shift (QA M5-H3)
                        $breakOut->addDay();
                        $breakIn->addDay();
                    }

                    // Handle break spanning to next day
                    if ($breakIn->lt($breakOut)) {
                        $breakIn->addDay();
                    }

                    $breakMinutes = (int) $breakOut->diffInMinutes($breakIn, true);
                    $totalBreakMinutes += $breakMinutes;

                    $breakPeriods[] = [
                        'start' => $breakOut,
                        'end' => $breakIn,
                        'minutes' => $breakMinutes
                    ];
                } elseif (!empty($break->Total_Break_Time)) {
                    // Fallback to Total_Break_Time if individual times not available
                    $breakParts = explode(':', $break->Total_Break_Time);
                    $totalBreakMinutes += (isset($breakParts[0]) ? (int)$breakParts[0] : 0) * 60 + (isset($breakParts[1]) ? (int)$breakParts[1] : 0);
                }
            }
        }

        // Calculate actual worked time (check-out - check-in - breaks)
        $actualWorkMinutes = (int) $checkInDateTime->diffInMinutes($checkOutDateTime, true) - $totalBreakMinutes;
        if ($actualWorkMinutes < 0) {
            $actualWorkMinutes = 0;
        }


        // Calculate normal shift time (shift end - shift start)
        $normalShiftMinutes = $shiftDurationMinutes;

        // SCENARIO 1: Overtime before shift (check-in before shift start)
        // Handle work that happens entirely before shift start OR work that starts before shift
        $workEntirelyBeforeShift = false; // Initialize flag
        if ($checkInDateTime->lt($shiftStartDateTime)) {
            // Case 1: Work entirely before shift (check-out before or at shift start)
            if ($checkOutDateTime->lte($shiftStartDateTime)) {

                // All work time is overtime before shift
                $overtimeBeforeStart = $actualWorkMinutes;

                // Adjust for breaks that occurred before shift start
                foreach ($breakPeriods as $break) {
                    if ($break['start']->lt($shiftStartDateTime) && $break['end']->lte($shiftStartDateTime)) {
                        $overtimeBeforeStart -= $break['minutes'];
                    }
                }

                if ($overtimeBeforeStart > 0) {
                    $overtimeStart = $checkInDateTime->format('H:i');
                    $overtimeEnd = $checkOutDateTime->format('H:i');

                    $overtimeEntries[] = [
                        'start_time' => $overtimeStart,
                        'end_time' => $overtimeEnd,
                        'total_time' => self::minutesToTimeFormat($overtimeBeforeStart),
                        'overtime_type' => 'before_shift',
                        'start_location' => null,
                        'end_location' => null,
                    ];

                    // Mark that we've handled work entirely before shift - SCENARIO 3 should not interfere
                    $workEntirelyBeforeShift = true;
                }
            }
            // Case 2: Work starts before shift and continues to/after shift end
            elseif ($checkOutDateTime->gte($shiftEndDateTime)) {
                // Normal case: check-in before shift, check-out at or after shift end
                // Calculate time before shift start
                $overtimeBeforeStart = (int) $checkInDateTime->diffInMinutes($shiftStartDateTime, true);

                // Adjust for breaks that occurred before shift start
                foreach ($breakPeriods as $break) {
                    if ($break['start']->lt($shiftStartDateTime) && $break['end']->lte($shiftStartDateTime)) {
                        $overtimeBeforeStart -= $break['minutes'];
                    }
                }

                // Calculate excess time worked
                $excessTime = $actualWorkMinutes - $normalShiftMinutes;

                // Overtime before shift = min(time before shift, excess time)
                // This ensures we don't count more overtime than actually worked
                $actualOvertimeBefore = min($overtimeBeforeStart, max(0, $excessTime));

                if ($actualOvertimeBefore > 0) {
                    $overtimeStart = $checkInDateTime->format('H:i');
                    $overtimeEnd = $shiftStartDateTime->format('H:i');

                    $overtimeEntries[] = [
                        'start_time' => $overtimeStart,
                        'end_time' => $overtimeEnd,
                        'total_time' => self::minutesToTimeFormat($actualOvertimeBefore),
                        'overtime_type' => 'before_shift',
                        'start_location' => null,
                        'end_location' => null,
                    ];
                }
            }
            // Case 3: Work starts before shift but ends during shift (handled in SCENARIO 3)
        }

        // SCENARIO 2: Overtime after shift (check-out after shift end)
        // This will be refined in SCENARIO 4 for late check-in cases
        if ($checkOutDateTime->gt($shiftEndDateTime) && $checkInDateTime->lte($shiftStartDateTime)) {
            // Normal case: check-in at or before shift start, check-out after shift end
            // Calculate time after shift end
            $overtimeAfterEnd = (int) $shiftEndDateTime->diffInMinutes($checkOutDateTime, true);

            // Adjust for breaks that occurred after shift end
            foreach ($breakPeriods as $break) {
                if ($break['start']->gte($shiftEndDateTime) && $break['end']->gt($shiftEndDateTime)) {
                    $overtimeAfterEnd -= $break['minutes'];
                }
            }

            // Calculate excess time worked (already calculated above)
            // Subtract any overtime before shift that we already calculated
            $overtimeBeforeMinutes = 0;
            foreach ($overtimeEntries as $entry) {
                if ($entry['overtime_type'] === 'before_shift') {
                    $overtimeBeforeMinutes = self::timeFormatToMinutes($entry['total_time']);
                    break;
                }
            }

            // Remaining excess time for after shift overtime
            $remainingExcess = $actualWorkMinutes - $normalShiftMinutes - $overtimeBeforeMinutes;

            // Overtime after shift = min(time after shift, remaining excess)
            $actualOvertimeAfter = min($overtimeAfterEnd, max(0, $remainingExcess));

            if ($actualOvertimeAfter > 0) {
                $overtimeStart = $shiftEndDateTime->format('H:i');
                $overtimeEnd = $checkOutDateTime->format('H:i');

                $overtimeEntries[] = [
                    'start_time' => $overtimeStart,
                    'end_time' => $overtimeEnd,
                    'total_time' => self::minutesToTimeFormat($actualOvertimeAfter),
                    'overtime_type' => 'after_shift',
                    'start_location' => null,
                    'end_location' => null,
                ];
            }
        }

        // SCENARIO 3: Early check-out handling
        // If check-out is before shift end and check-in was before shift start
        // BUT only if work extends into the shift (check-out is after shift start)
        // AND work entirely before shift was NOT already handled
        // Work entirely before shift is handled in SCENARIO 1 Case 1

        if (!$workEntirelyBeforeShift) {
            if ($checkOutDateTime->lt($shiftEndDateTime) && $checkOutDateTime->gt($shiftStartDateTime) && $checkInDateTime->lt($shiftStartDateTime)) {

            // Calculate total time worked (check-out - check-in - breaks)
            $totalTimeWorked = (int) $checkInDateTime->diffInMinutes($checkOutDateTime, true) - $totalBreakMinutes;
            if ($totalTimeWorked < 0) {
                $totalTimeWorked = 0;
            }

            // Calculate time before shift start
            $overtimeBeforeStart = (int) $checkInDateTime->diffInMinutes($shiftStartDateTime, true);

            // If total time worked is less than normal shift, no overtime before shift
            // The time before shift is just part of normal attendance to make up for early check-out
            if ($totalTimeWorked < $normalShiftMinutes) {

                // Remove any before_shift overtime entries we might have added
                $overtimeEntries = array_filter($overtimeEntries, function($entry) {
                    return $entry['overtime_type'] !== 'before_shift';
                });
                $overtimeEntries = array_values($overtimeEntries); // Re-index
            } else {
                // They worked at least normal shift time
                // Calculate excess time (time worked beyond normal shift)
                $excessTime = $totalTimeWorked - $normalShiftMinutes;

                // Overtime before shift = min(time before shift, excess time)
                // Example: Check-in 2:00 AM, shift 4:00-11:00 AM, check-out 10:00 AM
                // Total worked = 8 hours, normal shift = 7 hours, excess = 1 hour
                // Time before shift = 2 hours, so overtime = min(2, 1) = 1 hour
                $actualOvertimeBefore = min($overtimeBeforeStart, $excessTime);


                if ($actualOvertimeBefore > 0) {
                    // Update or add before_shift entry
                    $found = false;
                    foreach ($overtimeEntries as &$entry) {
                        if ($entry['overtime_type'] === 'before_shift') {
                            $entry['total_time'] = self::minutesToTimeFormat($actualOvertimeBefore);
                            $found = true;
                            break;
                        }
                    }
                    if (!$found) {
                        $overtimeEntries[] = [
                            'start_time' => $checkInDateTime->format('H:i'),
                            'end_time' => $shiftStartDateTime->format('H:i'),
                            'total_time' => self::minutesToTimeFormat($actualOvertimeBefore),
                            'overtime_type' => 'before_shift',
                            'start_location' => null,
                            'end_location' => null,
                        ];
                    }
                } else {
                    // Remove before_shift entry if no overtime
                    $overtimeEntries = array_filter($overtimeEntries, function($entry) {
                        return $entry['overtime_type'] !== 'before_shift';
                    });
                    $overtimeEntries = array_values($overtimeEntries);
                }
            }
            }
        }

        // SCENARIO 4: Late check-in handling
        // If check-in is after shift start and check-out is after shift end
        if ($checkInDateTime->gt($shiftStartDateTime) && $checkOutDateTime->gt($shiftEndDateTime)) {

            $timeWorkedDuringShift = (int) $checkInDateTime->diffInMinutes($shiftEndDateTime, true);
            $overtimeAfterEnd = (int) $shiftEndDateTime->diffInMinutes($checkOutDateTime, true);

            // If they worked less than normal shift during shift time, adjust overtime
            if ($timeWorkedDuringShift < $normalShiftMinutes) {
                $shortfall = $normalShiftMinutes - $timeWorkedDuringShift;


                // Adjust after_shift overtime entries
                foreach ($overtimeEntries as &$entry) {
                    if ($entry['overtime_type'] === 'after_shift') {
                        $entryMinutes = self::timeFormatToMinutes($entry['total_time']);
                        if ($entryMinutes > $shortfall) {
                            $entry['total_time'] = self::minutesToTimeFormat($entryMinutes - $shortfall);
                        } else {
                            // Remove this entry as it's just making up for late check-in
                            $entry = null;
                        }
                    }
                }
                $overtimeEntries = array_filter($overtimeEntries);
                $overtimeEntries = array_values($overtimeEntries);
            }
        }

        // QA M5-M3 (rule 2): extra time below the organization's minimum creates no overtime request.
        $totalOvertime = array_sum(array_map(fn ($e) => self::timeFormatToMinutes($e['total_time']), $overtimeEntries));
        if ($totalOvertime < $settings['ot_minimum_minutes']) {
            return [];
        }

        // Mark as split if both before and after shift overtime exist
        if (count($overtimeEntries) > 1) {
            foreach ($overtimeEntries as &$entry) {
                $entry['overtime_type'] = 'split';
            }
        }


        return $overtimeEntries;
    }

    /**
     * Convert minutes to HH:MM time format
     *
     * @param int $minutes Total minutes
     * @return string Time in HH:MM format
     */
    private static function minutesToTimeFormat($minutes)
    {
        if ($minutes < 0) {
            $minutes = 0;
        }
        $hours = floor($minutes / 60);
        $mins = $minutes % 60;
        return sprintf('%02d:%02d', $hours, $mins);
    }

    /**
     * Convert HH:MM time format to minutes
     *
     * @param string $time Time in HH:MM format
     * @return int Total minutes
     */
    private static function timeFormatToMinutes($time)
    {
        if (empty($time) || $time == '00:00') {
            return 0;
        }
        $parts = explode(':', $time);
        return (isset($parts[0]) ? (int)$parts[0] : 0) * 60 + (isset($parts[1]) ? (int)$parts[1] : 0);
    }

    /**
     * Create overtime entries in database
     *
     * @param int $resortId Resort ID
     * @param int $empId Employee ID
     * @param int $shiftId Shift ID
     * @param int|null $rosterId Roster ID
     * @param int|null $parentAttendanceId Parent attendance ID
     * @param string $date Date (Y-m-d format)
     * @param array $overtimeEntries Array of overtime entry data
     * @return array Array of created EmployeeOvertime models
     */
    public static function createOvertimeEntries($resortId, $empId, $shiftId, $rosterId, $parentAttendanceId, $date, $overtimeEntries)
    {
        $createdEntries = [];

        foreach ($overtimeEntries as $entry) {
            $overtime = \App\Models\EmployeeOvertime::create([
                'resort_id' => $resortId,
                'Emp_id' => $empId,
                'Shift_id' => $shiftId,
                'roster_id' => $rosterId,
                'parent_attendance_id' => $parentAttendanceId,
                'date' => $date,
                'start_time' => $entry['start_time'],
                'end_time' => $entry['end_time'],
                'total_time' => $entry['total_time'],
                'status' => 'pending',
                'overtime_type' => $entry['overtime_type'] ?? null,
                'start_location' => $entry['start_location'] ?? null,
                'end_location' => $entry['end_location'] ?? null,
                'notes' => $entry['notes'] ?? null,
            ]);

            $createdEntries[] = $overtime;
        }

        return $createdEntries;
    }

    /**
     * Reverse of syncAttendanceOvertime(): a decision taken on the attendance
     * row (mobile approve-reject-ot, web OTStatusUpdate) is copied onto that
     * punch's still-pending employee_overtimes entries — the T&A overtime
     * screens read those — then synced back so both tables agree.
     * $status = 'Approved' | 'Rejected'; $approverAdminId = resort_admins.id.
     */
    public static function mirrorAttendanceOvertimeDecision($parentAttendanceId, string $status, $approverAdminId, $note = null): void
    {
        $day = \App\Models\ParentAttendace::whereKey($parentAttendanceId)->first(['resort_id', 'date']);
        if ($day) {
            self::assertAttendanceOpen($day->resort_id, $day->date); // mass update below skips the model guard
        }
        $update = ['status' => strtolower($status)];
        if ($status === 'Approved') {
            $update += ['approved_by' => $approverAdminId, 'approved_at' => now()];
        } else {
            $update['rejection_reason'] = $note;
        }
        if (\App\Models\EmployeeOvertime::where('parent_attendance_id', $parentAttendanceId)->where('status', 'pending')->update($update)) {
            self::syncAttendanceOvertime($parentAttendanceId, $approverAdminId);
        }
    }

    /**
     * QA M5-N1: the organization's Time & Attendance rules (Settings › Policies, module "attendance").
     * break_included_in_shift: true = a shift's hours include the break (time on shift counts), false = the shift
     * is work only and the break comes on top. ot_minimum_minutes: less extra time than this is not overtime.
     * Overtime, the day's hours (payrollDayFraction) and payroll all read this one place.
     */
    public static function attendanceSettings($resortId = null): array
    {
        $get = function ($key, $default) use ($resortId) {
            try {
                $v = \App\Services\Policy\PolicyResolver::get($key, null, null, $resortId ? (int) $resortId : null);
            } catch (\Throwable $e) {
                return $default; // definition not migrated yet
            }
            return ($v === null || $v === '') ? $default : $v;
        };
        return [
            'break_included_in_shift' => filter_var($get('attendance.break_included_in_shift', true), FILTER_VALIDATE_BOOLEAN),
            'ot_minimum_minutes'      => max(0, (int) $get('attendance.ot_minimum_minutes', 15)),
        ];
    }

    /**
     * QA M5-M2 (rule 6): the employee punched this day themselves (the row was created under their own login), so a
     * manager may not overwrite it by marking it — real times are fixed with "edit times".
     */
    public static function attendanceIsOwnPunch($parentAttendance): bool
    {
        if (!$parentAttendance || empty($parentAttendance->CheckingTime) || empty($parentAttendance->created_by)) {
            return false;
        }
        return (int) $parentAttendance->created_by === (int) \App\Models\Employee::whereKey($parentAttendance->Emp_id)->value('Admin_Parent_id');
    }

    /** Attendance statuses that mean the day was not worked, so it carries no payable overtime (QA M5-C2). */
    public const ATTENDANCE_NOT_WORKED = ['Absent', 'FullDayLeave', 'Sick'];

    /**
     * Payroll pays overtime from parent_attendaces.OverTime/OTStatus, but the
     * T&A overtime screens approve employee_overtimes rows — so OT approved
     * there was never paid. Call after any status decision on the entries a
     * punch generated: mirrors them onto that attendance day. Approved total
     * → 'Approved'; all decided, none approved → rejected total, 'Rejected';
     * nothing decided yet → left blank, as before. Pre-planned entries (no
     * parent_attendance_id) are a plan, not worked time, and never count.
     */
    public static function syncAttendanceOvertime($parentAttendanceId, $approverAdminId, bool $clearWhenEmpty = false): void
    {
        if (!$parentAttendanceId) {
            return;
        }
        $clear = fn () => \App\Models\ParentAttendace::where('id', $parentAttendanceId)->update(['OverTime' => null, 'OTStatus' => null, 'OTApproved_By' => null]);
        // QA M5-C2 (rule 6): a day that is no longer worked (Absent, full-day leave, sick) has no overtime to pay.
        // DayOff is kept: work on a day off is paid as holiday overtime (payroll classifies it that way).
        if (in_array(\App\Models\ParentAttendace::whereKey($parentAttendanceId)->value('Status'), self::ATTENDANCE_NOT_WORKED, true)) {
            \App\Models\EmployeeOvertime::where('parent_attendance_id', $parentAttendanceId)->where('status', 'pending')
                ->update(['status' => 'rejected', 'rejection_reason' => 'The day was not worked (absent or on leave).']);
            $clear();
            return;
        }
        $entries = \App\Models\EmployeeOvertime::where('parent_attendance_id', $parentAttendanceId)->get(['status', 'total_time']);
        if ($entries->isEmpty()) {
            // Callers that just deleted this day's entries pass $clearWhenEmpty: the old approved total must go with them.
            // Otherwise OT on this day, if any, came from the older attendance-row flows — leave it to them.
            if ($clearWhenEmpty) {
                $clear();
            }
            return;
        }
        $minutes = fn ($status) => $entries->where('status', $status)->sum(function ($e) {
            [$h, $m] = array_pad(explode(':', (string) $e->total_time), 2, 0);
            return (int) $h * 60 + (int) $m;
        });
        $approved = $minutes('approved');
        $ot = null;
        $status = null;
        if ($approved > 0) {
            [$ot, $status] = [$approved, 'Approved'];
        } elseif (!$entries->contains('status', 'pending')) {
            [$ot, $status] = [$minutes('rejected'), 'Rejected'];
        }
        \App\Models\ParentAttendace::where('id', $parentAttendanceId)->update([
            'OverTime' => $ot === null ? null : sprintf('%02d:%02d', intdiv($ot, 60), $ot % 60),
            'OTStatus' => $status,
            'OTApproved_By' => $status ? $approverAdminId : null,
        ]);
    }

    /**
     * Resolve all template placeholders for offer letter / contract
     */
    public static function resolveTemplatePlaceholders($applicantId, $resortId)
    {
        $applicant = \App\Models\Applicant_form_data::find($applicantId);
        if (!$applicant) return [];

        $resort = \App\Models\Resort::find($resortId);

        // Vacancy + position + department
        $vacancy = \App\Models\Vacancies::join('resort_positions as rp', 'rp.id', '=', 'vacancies.position')
            ->leftJoin('resort_departments as rd', 'rd.id', '=', 'rp.dept_id')
            ->where('vacancies.id', $applicant->Parent_v_id)
            ->selectRaw('vacancies.*, rp.position_title, rp.rank as position_rank, rd.name as department_name')
            ->first();

        // Reporting manager info
        $reportingManagerName = '';
        $reportingManagerTitle = '';
        if ($vacancy && $vacancy->reporting_to) {
            $manager = \App\Models\Employee::join('resort_admins as ra', 'ra.id', '=', 'employees.Admin_Parent_id')
                ->leftJoin('resort_positions as rp2', 'rp2.id', '=', 'employees.Position_id')
                ->where('employees.id', $vacancy->reporting_to)
                ->where('employees.resort_id', $resortId)   // TA audit H10: never another organization's employee
                ->selectRaw("CONCAT(ra.first_name, ' ', ra.last_name) as manager_name, rp2.position_title as manager_title")
                ->first();
            if ($manager) {
                $reportingManagerName = $manager->manager_name ?? '';
                $reportingManagerTitle = $manager->manager_title ?? '';
            }
        }

        // Extra fields from ta_template_extra_fields
        $extraFields = \App\Models\TaTemplateExtraField::where('resort_id', $resortId)
            ->pluck('field_value', 'field_key')
            ->toArray();

        // Resolve country ID to country name
        $candidateCountryName = '';
        if ($applicant->country) {
            $countryRecord = \DB::table('countries')->where('id', $applicant->country)->first();
            $candidateCountryName = $countryRecord->name ?? $applicant->country;
        }

        // Build candidate address
        $addressParts = array_filter([
            $applicant->address_line_one,
            $applicant->address_line_two,
            $applicant->city,
            $applicant->state,
            $applicant->pin_code,
            $candidateCountryName,
        ]);
        $candidateAddress = implode(', ', $addressParts);

        // Build company address
        $companyAddressParts = array_filter([
            $resort->address1 ?? '',
            $resort->address2 ?? '',
            $resort->city ?? '',
            $resort->state ?? '',
            $resort->zip ?? '',
            $resort->country ?? '',
        ]);
        $companyAddress = implode(', ', $companyAddressParts);

        // Fetch applicant salary allocation if available
        $salaryAllocation = \App\Models\ApplicantSalaryAllocation::where('applicant_id', $applicantId)
            ->where('resort_id', $resortId)
            ->first();

        $allocatedSalary = ($salaryAllocation && $salaryAllocation->basic_salary > 0)
            ? $salaryAllocation->basic_salary
            : ($vacancy->propsed_salary ?? $vacancy->salary ?? '');

        $allocatedCurrency = ($salaryAllocation && $salaryAllocation->currency)
            ? $salaryAllocation->currency
            : ($extraFields['currency'] ?? '');

        $allocatedAllowancesTotal = 0;
        if ($salaryAllocation && is_array($salaryAllocation->allowances)) {
            foreach ($salaryAllocation->allowances as $al) {
                $allocatedAllowancesTotal += (float)($al['value'] ?? 0);
            }
        }
        $allowancesTotal = $allocatedAllowancesTotal > 0 ? $allocatedAllowancesTotal : ($vacancy->allowance ?? '');

        $grossSalary = (is_numeric($allocatedSalary) && is_numeric($allowancesTotal))
            ? ((float)$allocatedSalary + (float)$allowancesTotal)
            : ($vacancy->salary ?? '');

        $placeholders = [
            // Personal Information
            '{{candidate_full_name}}' => ucfirst($applicant->first_name) . ' ' . ucfirst($applicant->last_name),
            '{{candidate_first_name}}' => ucfirst($applicant->first_name ?? ''),
            '{{candidate_last_name}}' => ucfirst($applicant->last_name ?? ''),
            '{{candidate_gender}}' => ucfirst($applicant->gender ?? ''),
            '{{candidate_date_of_birth}}' => $applicant->dob ?? '',
            '{{candidate_nationality}}' => $candidateCountryName,
            '{{candidate_passport_number}}' => $applicant->passport_no ?? '',
            '{{candidate_national_id_number}}' => $extraFields['candidate_national_id_number'] ?? '',
            '{{candidate_address}}' => $candidateAddress,
            '{{candidate_email}}' => $applicant->email ?? '',
            '{{candidate_phone_number}}' => ($applicant->country_phone_code ?? '') . ' ' . ($applicant->mobile_number ?? ''),

            // Job Details
            '{{job_title}}' => $vacancy->position_title ?? '',
            '{{department_name}}' => $vacancy->department_name ?? '',
            '{{reporting_manager_name}}' => $reportingManagerName,
            '{{reporting_manager_title}}' => $reportingManagerTitle,
            '{{employment_type}}' => $vacancy->employee_type ?? '',
            '{{work_location_name}}' => $resort->resort_name ?? '',
            '{{work_location_address}}' => $companyAddress,
            '{{probation_period_months}}' => $extraFields['probation_period_months'] ?? '',
            '{{employment_start_date}}' => $vacancy->required_starting_date ?? '',
            '{{contract_end_date}}' => $extraFields['contract_end_date'] ?? '',

            // Company Details
            '{{company_name}}' => $resort->resort_name ?? '',
            '{{company_registration_number}}' => $extraFields['company_registration_number'] ?? '',
            '{{company_address}}' => $companyAddress,

            // Working Hours
            '{{working_hours_per_day}}' => $extraFields['working_hours_per_day'] ?? '',
            '{{working_days_per_week}}' => $extraFields['working_days_per_week'] ?? '',
            '{{weekly_off_days}}' => $extraFields['weekly_off_days'] ?? '',
            '{{overtime_rate}}' => $extraFields['overtime_rate'] ?? '',
            '{{benefit_grid_list}}' => $extraFields['benefit_grid_list'] ?? '',
            '{{termination_notice_period_days}}' => $extraFields['termination_notice_period_days'] ?? '',
            '{{termination_notice_during_probation_days}}' => $extraFields['termination_notice_during_probation_days'] ?? '',

            // Compensation
            '{{basic_salary_amount}}' => $allocatedSalary,
            '{{currency}}' => $allocatedCurrency,
            '{{salary_frequency}}' => $extraFields['salary_frequency'] ?? 'Monthly',
            '{{service_charge_eligible}}' => $extraFields['service_charge_eligible'] ?? '',
            '{{estimated_service_charge_range}}' => $extraFields['estimated_service_charge_range'] ?? '',
            '{{allowances_total}}' => $allowancesTotal,
            '{{gross_salary_amount}}' => $grossSalary,
            '{{offer_issue_date}}' => now()->format('d/m/Y'),
            '{{offer_expiry_date}}' => '',
            '{{background_verification_required}}' => $extraFields['background_verification_required'] ?? '',
            '{{medical_clearance_required}}' => $extraFields['medical_clearance_required'] ?? '',
            '{{work_permit_required}}' => $extraFields['work_permit_required'] ?? '',
            '{{documents_required_list}}' => $extraFields['documents_required_list'] ?? '',
            '{{accommodation_provided}}' => ($vacancy->accomodation ?? '') == 'yes' ? 'Yes' : ($extraFields['accommodation_provided'] ?? ''),
            '{{meals_provided}}' => ($vacancy->food ?? '') == 'yes' ? 'Yes' : ($extraFields['meals_provided'] ?? ''),
            '{{uniform_provided}}' => $extraFields['uniform_provided'] ?? '',
            '{{offer_acceptance_deadline}}' => '',
            '{{candidate_signature_placeholder}}' => '____________________________',
            '{{offer_signature_date}}' => '____________________________',
        ];

        return $placeholders;
    }

    /**
     * Letterhead & E-signature data for a resort's document/letter PDFs.
     *
     * Returns a normalised array that letter PDF templates (Transfer today;
     * Probation / Promotion later) can consume directly. Image values are
     * ABSOLUTE filesystem paths (DomPDF embeds local files reliably this way)
     * or null when not configured / missing.
     *
     * When no letterhead row exists for the resort, `configured` is false and
     * the caller should fall back to the legacy logo + typed-signature layout.
     *
     * @param  int  $resortId  resorts.id
     * @return array{
     *   configured: bool, headerImage: ?string, footerImage: ?string,
     *   signatureImage: ?string, signatoryName: ?string, signatoryTitle: ?string,
     *   addressLine1: ?string, addressLine2: ?string, contactPhone: ?string,
     *   contactEmail: ?string, website: ?string
     * }
     */
    /**
     * Safely parse a date string returned by the AI extraction service.
     *
     * The OCR pipeline returns sentinel strings ("Unavailable",
     * "Not Exit", "N/A") when it can't read a field, or a real date in
     * one of several formats (d/m/Y, d-m-Y, Y-m-d, etc.). Calling
     * Carbon::parse() on a sentinel throws
     *   "A two digit day could not be found"
     * and bubbles a 500 to the user (live: /visa/passport-expiry,
     * /visa/store, RenewalController insurance/medical/visa flows).
     *
     * Returns a Carbon instance when the input is a real date, or null
     * when the input is a sentinel / empty / unparseable.
     *
     * Use it everywhere the AI response is read into a date field:
     *   $end = Common::safeAiDate($AI_Data['extracted_fields']['Insurance Expiry Date']);
     *   if ($end) { ...store $end->format('Y-m-d')... }
     */
    public static function safeAiDate($raw)
    {
        $sentinels = ['', 'Unavailable', 'Not Exit', 'N/A', 'NA', 'null', 'None', '-', '—'];
        if ($raw === null) return null;
        $raw = trim((string) $raw);
        if (in_array($raw, $sentinels, true)) return null;
        foreach (['d/m/Y H:i', 'd/m/Y H:i:s', 'd/m/Y', 'd-m-Y H:i', 'd-m-Y', 'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d', 'd M Y', 'd-M-Y'] as $fmt) {
            try {
                $c = \Carbon\Carbon::createFromFormat($fmt, $raw);
                if ($c && $c->format($fmt) === $raw) return $c;
            } catch (\Throwable $e) { /* try next format */ }
        }
        // Last resort: let Carbon try (it succeeds for ISO-ish strings).
        try {
            return \Carbon\Carbon::parse($raw);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function getLetterheadData($resortId)
    {
        $setting = \App\Models\LetterheadSetting::where('resort_id', $resortId)->first();

        if (!$setting) {
            return [
                'configured'     => false,
                'headerImage'    => null,
                'footerImage'    => null,
                'signatureImage' => null,
                'signatoryName'  => null,
                'signatoryTitle' => null,
                'addressLine1'   => null,
                'addressLine2'   => null,
                'contactPhone'   => null,
                'contactEmail'   => null,
                'website'        => null,
            ];
        }

        return [
            'configured'     => true,
            'headerImage'    => $setting->imageDataUri('header_image'),
            'footerImage'    => $setting->imageDataUri('footer_image'),
            'signatureImage' => $setting->imageDataUri('signature_image'),
            'signatoryName'  => $setting->signatory_name,
            'signatoryTitle' => $setting->signatory_title,
            'addressLine1'   => $setting->address_line1,
            'addressLine2'   => $setting->address_line2,
            'contactPhone'   => $setting->contact_phone,
            'contactEmail'   => $setting->contact_email,
            'website'        => $setting->website,
        ];
    }

    /**
     * SV-01: survey respondent masking ("Anonymous/Confidential Respondent
     * #N") was numbering masked rows by their position in the invite-order
     * query result — stable and reconstructable (the create-survey
     * participant list preserves that same order), so anyone who could
     * reconstruct the invite order could map "#N" straight back to a named
     * employee. Returns [originalKey => shuffled ordinal] for just the rows
     * that need masking, so the number carries no invite-order information.
     */
    public static function shuffledMaskOrdinals($maskedKeys): array
    {
        $keys = collect($maskedKeys)->values()->shuffle();
        $map = [];
        foreach ($keys as $ordinal => $key) {
            $map[$key] = $ordinal + 1;
        }
        return $map;
    }

    /**
     * NORMAL minutes worked per employee per Mon–Sat working week (Sunday is
     * not counted): check-in → check-out (overnight-safe) minus completed
     * breaks minus Approved overtime. Days still on shift are skipped.
     * Shared by the 48-hour compliance rule and the T&A dashboard insight.
     * Break_OutTime = break start, Break_InTime = break end ('' while open).
     *
     * @return array<int, array<string, int>> [Emp_id => [week-start Y-m-d => minutes]]
     */
    public static function weeklyNormalMinutes($resortId, array $empIds, string $from, string $to): array
    {
        $clock = function ($time): ?int {
            if (!is_string($time) || !preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', trim($time), $m)) {
                return null;
            }
            [$h, $min] = [(int) $m[1], (int) $m[2]];
            return ($h > 24 || $min > 59 || ($h === 24 && $min > 0)) ? null : $h * 60 + $min;
        };
        $span = fn (int $a, int $b) => $b >= $a ? $b - $a : $b + 1440 - $a;

        $days = ParentAttendace::where('resort_id', $resortId)->whereIn('Emp_id', $empIds)
            ->whereNotNull('CheckingTime')->where('Status', 'Present')
            ->whereBetween('date', [$from, $to])
            ->get(['id', 'Emp_id', 'date', 'CheckingTime', 'CheckingOutTime', 'OverTime', 'OTStatus']);
        $breakMinutes = \App\Models\BreakAttendaces::whereIn('Parent_attd_id', $days->pluck('id'))
            ->get(['Parent_attd_id', 'Break_InTime', 'Break_OutTime'])
            ->groupBy('Parent_attd_id')
            ->map(fn ($breaks) => $breaks->sum(function ($b) use ($clock, $span) {
                $start = $clock($b->Break_OutTime);
                $end = $clock($b->Break_InTime);
                return $start === null || $end === null ? 0 : $span($start, $end);
            }));

        $result = [];
        foreach ($days as $day) {
            $date = Carbon::parse($day->date);
            $in = $clock($day->CheckingTime);
            $out = $clock($day->CheckingOutTime);
            if ($date->isSunday() || $in === null || $out === null) {
                continue;
            }
            $worked = $span($in, $out) - ($breakMinutes[$day->id] ?? 0);
            $overtime = $day->OTStatus === 'Approved' ? ($clock($day->OverTime) ?? 0) : 0;
            $week = $date->startOfWeek()->format('Y-m-d');
            $result[$day->Emp_id][$week] = ($result[$day->Emp_id][$week] ?? 0) + max(0, $worked - $overtime);
        }
        return $result;
    }

    /**
     * Last day an employee may submit a training's feedback form: the
     * training's end date + the resort's "Feedback form expiry" setting
     * (Learning Configuration, attendance_parameters.feedback_expiry_days),
     * 7 days when unset. Null when the training has no end date.
     */
    public static function trainingFeedbackDueDate(int $resortId, $endDate): ?string
    {
        if (empty($endDate)) {
            return null;
        }
        $days = (int) (\App\Models\AttendanceParameters::where('resort_id', $resortId)->value('feedback_expiry_days') ?: 7);
        return Carbon::parse($endDate)->addDays($days)->format('Y-m-d');
    }

    /**
     * Training attendance per employee for one schedule. Only Present and
     * Late count as attended (Absent/Pending don't). sessions_total = the
     * training's days, start..end inclusive. attendance_marked = any
     * non-Pending row exists. sessions = each training day with present
     * true/false, or null when that day isn't marked.
     * Returns [] when the schedule isn't in this resort.
     */
    public static function trainingAttendanceCounts(int $resortId, int $scheduleId, array $employeeIds): array
    {
        $schedule = \App\Models\TrainingSchedule::where('resort_id', $resortId)->find($scheduleId, ['id', 'start_date', 'end_date']);
        if (!$schedule || empty($employeeIds)) {
            return [];
        }

        $days = [];
        if ($schedule->start_date && $schedule->end_date) {
            $day = Carbon::parse($schedule->start_date)->startOfDay();
            $end = Carbon::parse($schedule->end_date)->startOfDay();
            for (; $day->lte($end); $day->addDay()) {
                $days[] = $day->format('Y-m-d');
            }
        }

        $rows = \App\Models\TrainingAttendance::where('training_schedule_id', $schedule->id)
            ->whereIn('employee_id', $employeeIds)
            ->get(['employee_id', 'attendance_date', 'status'])
            ->groupBy('employee_id');

        $result = [];
        foreach ($employeeIds as $empId) {
            $byDate = [];
            foreach ($rows->get($empId, collect()) as $row) {
                $byDate[Carbon::parse($row->attendance_date)->format('Y-m-d')] = $row->status;
            }
            $result[$empId] = [
                'sessions_attended' => count(array_filter($byDate, fn ($s) => in_array($s, ['Present', 'Late'], true))),
                'sessions_total' => count($days),
                'attendance_marked' => count(array_filter($byDate, fn ($s) => $s !== 'Pending')) > 0,
                'sessions' => array_map(fn ($d) => [
                    'date' => $d,
                    'present' => !isset($byDate[$d]) || $byDate[$d] === 'Pending' ? null : in_array($byDate[$d], ['Present', 'Late'], true),
                ], $days),
            ];
        }
        return $result;
    }

    /**
     * L&D rule 6: programs each employee has completed. A schedule of program P is complete for an
     * employee when the days marked Present or Late reach the organization's attendance threshold %
     * (Learning Configuration) of the schedule's days; every day when no threshold is set.
     * Returns [employee_id => [program_id, ...]] (only employees with at least one completion).
     */
    public static function learningProgramCompletions(int $resortId, array $employeeIds, ?array $programIds = null): array
    {
        if (empty($employeeIds) || ($programIds !== null && empty($programIds))) {
            return [];
        }
        $threshold = (float) (\App\Models\AttendanceParameters::where('resort_id', $resortId)->value('threshold_percentage') ?: 100);

        $rows = DB::table('training_attendance as ta')
            ->join('training_schedules as ts', 'ts.id', '=', 'ta.training_schedule_id')
            ->where('ts.resort_id', $resortId)
            ->whereIn('ta.employee_id', $employeeIds)
            ->whereIn('ta.status', ['Present', 'Late'])
            ->when($programIds !== null, fn ($q) => $q->whereIn('ts.training_id', $programIds))
            ->groupBy('ta.employee_id', 'ts.id', 'ts.training_id', 'ts.start_date', 'ts.end_date')
            ->selectRaw('ta.employee_id, ts.training_id, ts.start_date, ts.end_date, COUNT(DISTINCT ta.attendance_date) as attended')
            ->get();

        $done = [];
        foreach ($rows as $r) {
            $days = ($r->start_date && $r->end_date)
                ? max(1, (int) Carbon::parse($r->start_date)->startOfDay()->diffInDays(Carbon::parse($r->end_date)->startOfDay(), false) + 1)
                : 1;
            if ($r->attended * 100 >= $threshold * $days) {
                $done[(int) $r->employee_id][(int) $r->training_id] = (int) $r->training_id;
            }
        }
        return array_map('array_values', $done);
    }

    /**
     * L&D rule 7: a mandatory training's clock starts at the joining date for new joiners and at
     * the rule's creation date for staff who joined before the rule existed.
     */
    public static function mandatoryTrainingStart($joiningDate, $ruleCreatedAt): Carbon
    {
        $joined = $joiningDate ? Carbon::parse($joiningDate)->startOfDay() : Carbon::today();
        $created = $ruleCreatedAt ? Carbon::parse($ruleCreatedAt)->startOfDay() : null;
        return ($created && $created->gt($joined)) ? $created : $joined;
    }

    /**
     * L&D rule 5: the one attendance-date rule for all four marking screens (web bulk, web per-day,
     * trainer phone, L&D manager phone). The day must be inside the training dates and not in the
     * future; marking after the training has ended is a correction that needs HR / the L&D manager
     * (canManageLearning, or the master admin) and a reason. Returns the refusal text, or null if allowed.
     */
    public static function learningAttendanceDateError($schedule, string $date, $employee, ?string $reason, bool $isAdmin = false): ?string
    {
        $start = $schedule->start_date ? Carbon::parse($schedule->start_date)->format('Y-m-d') : null;
        $end = $schedule->end_date ? Carbon::parse($schedule->end_date)->format('Y-m-d') : null;
        $today = Carbon::today()->format('Y-m-d');

        if (($start && $date < $start) || ($end && $date > $end)) {
            return 'Attendance can only be marked for a day within the training dates.';
        }
        if ($date > $today) {
            return 'Attendance cannot be marked for a future day.';
        }
        if ($end && $end < $today) {
            if (!$isAdmin && !self::canManageLearning($employee)) {
                return 'The training has ended. Only the L&D manager or HR can correct its attendance.';
            }
            if (trim((string) $reason) === '') {
                return 'A reason is required to correct attendance after the training has ended.';
            }
        }
        return null;
    }


    // ---- People AI wave A: payroll rates / formulas (F2) ----

    /**
     * One OT bucket's pay from the payroll.ot_pay_formula policy, or null when the resort has no formula (the caller
     * then keeps its own hourly × multiplier × hours, so figures stay identical to before).
     */
    public static function otPayFormula($employee, float $perHour, float $hours, float $multiplier, array $extra = []): ?float
    {
        if ($hours <= 0) {
            return null;
        }
        return \App\Services\Policy\FormulaEngine::policy('payroll.ot_pay_formula',
            ['hourly_rate' => $perHour, 'hours' => $hours, 'multiplier' => $multiplier] + $extra, $employee);
    }

    /** Employee pension from payroll.pension_employee_formula, or null when none is set (caller keeps earned × rate ÷ 100). */
    public static function pensionFormula($employee, float $earned, float $basic = 0.0): ?float
    {
        return \App\Services\Policy\FormulaEngine::policy('payroll.pension_employee_formula', [
            'earned' => $earned, 'basic' => $basic,
            'rate' => (float) \App\Services\Policy\PolicyResolver::get('payroll.pension_employee_rate', $employee),
        ], $employee);
    }

    /**
     * EWT brackets for a resort (rows with min_salary / max_salary / tax_rate, MVR per month): the resort's
     * payroll.ewt_brackets policy when set, otherwise the shared ewt_tax_brackets table (today's behaviour).
     */
    public static function ewtBrackets(?int $resortId = null): \Illuminate\Support\Collection
    {
        $custom = $resortId ? \App\Services\Policy\PolicyResolver::get('payroll.ewt_brackets', null, null, $resortId) : null;
        $brackets = is_array($custom) && $custom
            ? collect($custom)->map(fn ($b) => (object) [
                'min_salary' => (float) ($b['min'] ?? $b['min_salary'] ?? 0),
                'max_salary' => isset($b['max']) || isset($b['max_salary']) ? (float) ($b['max'] ?? $b['max_salary']) : null,
                'tax_rate' => (float) ($b['rate'] ?? $b['tax_rate'] ?? 0),
            ])->sortBy('min_salary')->values()
            : DB::table('ewt_tax_brackets')->orderBy('min_salary')->get();
        // Payroll QA L3: brackets are written 0-60,000 / 60,001-100,000, which left the rufiyaa between them untaxed
        // (and every higher bracket short by one). A bracket that starts within 1 of the previous one's end starts
        // exactly there, so the bands are continuous. Real gaps (> 1) are left as entered.
        $prevMax = null;
        foreach ($brackets as $bracket) {
            if ($prevMax !== null && $bracket->min_salary > $prevMax && $bracket->min_salary - $prevMax <= 1) {
                $bracket->min_salary = $prevMax;
            }
            $prevMax = $bracket->max_salary === null ? null : (float) $bracket->max_salary;
        }
        return $brackets;
    }

    /**
     * Accrued leave days from the resort's leave.accrual_formulas policy for this category, or null when the
     * category has no formula (prorateLeaveByJoiningDate then applies its built-in rule). Tenant-scoped.
     * ponytail: resort-level only (callers pass no employee); per-rank/department formulas need the employee passed in.
     */
    public static function leaveAccrualFormula($allocatedDays, $joiningDate, $leaveCategoryId): ?float
    {
        static $resortOf = [];
        $resortOf[$leaveCategoryId] ??= (int) DB::table('leave_categories')->where('id', $leaveCategoryId)->value('resort_id');
        if (!$resortOf[$leaveCategoryId]) {
            return null;
        }
        $joining = Carbon::parse($joiningDate)->startOfDay();
        $today = Carbon::today();
        if ($joining->gt($today)) {
            return null;
        }
        $yearFrom = $joining->gt($today->copy()->startOfYear()) ? $joining : $today->copy()->startOfYear();
        $days = \App\Services\Policy\FormulaEngine::policy('leave.accrual_formulas', [
            'allocated_days' => (float) $allocatedDays,
            'months_worked' => (int) $joining->diffInMonths($today, true),
            'months_this_year' => (int) $yearFrom->diffInMonths($today, true),
            'days_worked' => (int) $joining->diffInDays($today, true),
            'service_years' => (int) $joining->diffInYears($today, true),
        ], null, null, $resortOf[$leaveCategoryId], (string) $leaveCategoryId);
        return $days === null ? null : round(max($days, 0), 1);
    }


    /**
     * Visa fees set on Visa > Fee configuration (policy visa.fee_overrides), in the VisaRenewalCost() shape:
     * ['VISA FEE' => ['amount' => 750.0, 'unit' => 'MVR'], ...]. Only the five known fee names; empty = none set.
     */
    public static function visaFeeOverrides($resortId): array
    {
        try {
            $raw = \App\Services\Policy\PolicyResolver::get('visa.fee_overrides', null, null, (int) $resortId);
        } catch (\Throwable $e) {
            return []; // policy not seeded yet
        }
        $known = ['VISA FEE', 'QUOTA SLOT DEPOSIT', 'WORK PERMIT FEE', 'WORK VISA MEDICAL TEST FEE', 'MEDICAL INSURANCE - INTERNATIONAL'];
        $out = [];
        foreach ((array) $raw as $name => $fee) {
            if (in_array($name, $known, true) && is_array($fee) && is_numeric($fee['amount'] ?? null)) {
                $out[$name] = ['amount' => (float) $fee['amount'], 'unit' => in_array($fee['unit'] ?? 'MVR', ['$', 'USD'], true) ? '$' : 'MVR'];
            }
        }
        return $out;
    }

    /* ---------------- Wave B (Developer 4): roster ↔ leave warnings, manager-marked overtime ---------------- */

    /**
     * Leave (Pending or Approved) of these employees (employees.id) overlapping a roster period, as warnings for the
     * person building the roster: approved days get no shift, pending days are rostered and need a look.
     */
    public static function rosterLeaveWarnings(int $resortId, array $empIds, string $from, string $to): array
    {
        if (!$empIds) {
            return [];
        }
        return DB::table('employees_leaves as l')
            ->join('employees as e', 'e.id', '=', 'l.emp_id')
            ->join('resort_admins as a', 'a.id', '=', 'e.Admin_Parent_id')
            ->leftJoin('leave_categories as c', 'c.id', '=', 'l.leave_category_id')
            ->where('l.resort_id', $resortId)->whereIn('l.emp_id', $empIds)->whereIn('l.status', ['Pending', 'Approved'])
            ->where('l.from_date', '<=', $to)->where('l.to_date', '>=', $from)
            ->orderBy('l.from_date')
            ->get(['l.status', 'l.from_date', 'l.to_date', 'c.leave_type', 'a.first_name', 'a.last_name'])
            ->map(fn ($l) => trim($l->first_name . ' ' . $l->last_name) . ': ' . strtolower($l->status) . ' ' . ($l->leave_type ?: 'leave')
                . ' ' . \Carbon\Carbon::parse($l->from_date)->format('d M') . '–' . \Carbon\Carbon::parse($l->to_date)->format('d M Y')
                . ($l->status === 'Approved' ? ' (no shift on those days)' : ' (still rostered — check before approving)'))
            ->all();
    }

    /**
     * Overtime a manager marks on an attendance row goes through the approval step instead of being approved on the
     * spot: it becomes one pending after-shift employee_overtimes entry (notes = MANAGER_OT_NOTE, replacing an earlier still-pending one)
     * linked to the attendance row, which then carries no paid OT until someone approves it on the overtime screens /
     * approval inbox (syncAttendanceOvertime keeps both tables in step). $hours = decimal hours; null/0 = none.
     */
    public const MANAGER_OT_NOTE = 'Marked by a manager on the attendance sheet';

    public static function submitManagerOvertime($parentAttendance, $hours, $approverAdminId): void
    {
        \App\Models\EmployeeOvertime::where('parent_attendance_id', $parentAttendance->id)
            ->where('notes', self::MANAGER_OT_NOTE)->where('status', 'pending')->delete();
        // The manager marks the day's TOTAL overtime: record only the time beyond OT already logged for this punch
        // (a late checkout, or an earlier manager entry that was already approved; rejected entries don't count, the
        // pending manager entry was just deleted), so approving pays the marked total, never the sum.
        // Nothing beyond it = no manager entry.
        $existing = (int) \App\Models\EmployeeOvertime::where('parent_attendance_id', $parentAttendance->id)->where('status', '!=', 'rejected')
            ->get(['total_time'])->sum(function ($e) {
                [$h, $m] = array_pad(explode(':', (string) $e->total_time), 2, 0);
                return (int) $h * 60 + (int) $m;
            });
        $minutes = (int) round(((float) $hours) * 60) - $existing;
        if ($minutes > 0) {
            $shiftEnd = \App\Models\ShiftSettings::where('id', $parentAttendance->Shift_id)->value('EndTime') ?: ($parentAttendance->CheckingOutTime ?: '00:00');
            $start = \Carbon\Carbon::createFromFormat('H:i', substr($shiftEnd, 0, 5))->addMinutes($existing);
            self::createOvertimeEntries($parentAttendance->resort_id, $parentAttendance->Emp_id, $parentAttendance->Shift_id, $parentAttendance->roster_id,
                $parentAttendance->id, \Carbon\Carbon::parse($parentAttendance->date)->toDateString(), [[
                    'start_time' => $start->format('H:i'), 'end_time' => $start->copy()->addMinutes($minutes)->format('H:i'),
                    'total_time' => sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60), 'overtime_type' => 'after_shift',
                    'notes' => self::MANAGER_OT_NOTE,
                ]]);
        }
        self::syncAttendanceOvertime($parentAttendance->id, $approverAdminId);
    }
}

?>

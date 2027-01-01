<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Departmen;
use App\Models\Position;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\SoftDeletes;
use Auth;
use Carbon\Carbon;
use App\Helpers\Common;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Employee extends Model
{
    // Allow-list, not a block-list: any status not in here is blocked from
    // logging in (mobile or web), including a new status enum value added
    // later without an explicit decision (S4-02). Product-owner decision
    // 2026-09-26: On Leave / Onboarding / Offboarding keep access; Inactive,
    // Terminated, Resigned, Suspended do not.
    const LOGIN_ALLOWED_STATUSES = ['Active', 'On Leave', 'Onboarding', 'Offboarding'];
    /** Statuses that mean the person has left: their device token and chat memberships are cleared (cutOffLeaver). */
    const LEAVER_STATUSES = ['Inactive', 'Terminated'];

    use HasFactory,Notifiable;
    use SoftDeletes;
    protected $table="employees";
    protected $fillable = [
        'passport_number',
        'title',
        'resort_id', //unique resort id which take form the resort
        'Resort_role_id',
        'Emp_id',
        'applicant_id',
        'device_token',
        'Dept_id',
        'Section_id',
        'Position_id',
        'reporting_to',
        'first_name',
        'middle_name',
        'last_name',
        'email',
        'password',
        'remember_token',
        'is_employee',
        // address_line_1/address_line_2 were dropped from the employees
        // table (2024_09_26_110903_add_employeefields.php) — the real
        // Permanent Address columns live on ResortAdmin. Leaving these in
        // $fillable let Employee::update() silently no-op on them (or
        // throw an "Unknown column" SQL error, depending on write path)
        // whenever an info-update-request payload targeted the wrong model.
        'city',
        'state',
        'zip',
        'country',
        'rank',
        'profile_photo',
        'created_by',
        'modified_by',
        'Admin_Parent_id',
        'nationality',
        'location',
        'dob',
        'marital_status',
        'blood_group',
        'joining_date',
        'employment_type',
        'nid',
        'present_address',
        'permanent_address',
        'current_address',
        'biometric_file',
        'tin',
        'contract_type',
        'termination_date',
        'payment_mode',
        'bank_name','bank_branch','account_type',
        'IFSC_BIC','account_holder_name','account_no',
        'currency','IBAN',
        'probation_end_date',
        'probation_status','probation_review_date','probation_confirmed_by','probation_remarks',
        'probation_letter_path','confirmation_date',
        'contract_end_date',
        'basic_salary','basic_salary_currency','proposed_salary',
        'proposed_salary_unit',
        'incremented_date',
        'last_increment_salary_amount',
        'last_salary_increment_type',
        'notes',
        'division_id',
        'emg_cont_first_name',
        'emg_cont_last_name',
        'emg_cont_no',
        'emg_cont_alt_no',
        'emg_cont_relationship',
        'emg_cont_email',
        'emg_cont_nationality',
        'emg_cont_dob',
        'emg_cont_age',
        'emg_cont_education',
        'emg_cont_passport_no',
        'emg_cont_passport_expiry_date',
        'emg_cont_current_address',
        'emg_cont_permanent_address',
        'work_location',
        'status',
        'religion','resign_effective_date','last_working_day',
        'leave_destination',
        'selfie_image',
        'latitude',
        'longitude',
        'main_rank',
        'benefit_grid_level',
        'vacancy_id',
        'college_institute_name',
        'service_provider_name',
        'visa_expiry_date',
        'work_permit_expiry_date',
        'residency_type',
    ];

    public static function boot(){
        parent::boot();

        self::saving(function ($model) {
            // Was missing the same ->check() guard the modified_by branch
            // below already has — creating an Employee outside a
            // resort-admin session (migration, CLI, queue job) made
            // ->user() null, and ->id on null threw (fatal on any server
            // that escalates PHP warnings to exceptions).
            if (!$model->exists && Auth::guard('resort-admin')->check()) {
                $model->created_by = Auth::guard('resort-admin')->user()->id;
            }

            if(Auth::guard('resort-admin')->check()) {
                $model->modified_by = Auth::guard('resort-admin')->user()->id;
            }

            // F4: residency follows nationality (resort's people.local_nationality policy) unless set explicitly.
            if ($model->isDirty('nationality') && !$model->isDirty('residency_type')) {
                $model->residency_type = \App\Helpers\Common::residencyTypeFor($model->nationality, $model->resort_id);
            }
        });

        // Advanced Rules: "employee created" rules (tasks / notifications) for user actions only; never blocks the insert.
        self::created(function ($model) {
            if (\App\Services\Policy\RuleEngine::userAction()) {   // not for imports / queue / console
                \App\Services\Policy\RuleEngine::fire('employee_created', $model, [], 'employee:' . $model->id);
            }
        });

        // A deleted employee's login is switched off, web and mobile (login QA rule 3). Never blocks the delete.
        self::deleted(function ($model) {
            try {
                if ($model->Admin_Parent_id && !self::where('Admin_Parent_id', $model->Admin_Parent_id)->exists()) {
                    DB::table('resort_admins')->where('id', $model->Admin_Parent_id)->where('type', 'sub')->update(['status' => 'inactive']);
                    \App\Helpers\Common::revokeAllApiTokens(ResortAdmin::find($model->Admin_Parent_id));
                }
            } catch (\Throwable $e) {
                \Log::warning('Employee deleted: login switch-off failed: ' . $e->getMessage());
            }
        });

        // Several emergency contacts: the flat emg_cont_* columns stay the primary contact (row 0) — keep it in step.
        self::saved(function ($model) {
            \App\Services\PeopleService::syncPrimaryContact($model);
        });

        // Accommodation rule 8 / M6: a leaver's open housekeeping tasks and repairs go back to their heads. Never throws.
        self::updated(function ($model) {
            if ($model->wasChanged('status') && in_array($model->status, ['Inactive', 'Terminated'], true)) {
                \App\Helpers\Common::returnOpenWorkOfLeaver($model);
            }
        });

        // Every active employee needs a categorized folder in the file-
        // management system. Historically it was created lazily on the
        // first leave-attachment upload — which meant employees who never
        // uploaded anything were invisible to HR on the File Management
        // page. Create it eagerly on row insert so the folder always
        // exists for every new hire. Backfill migration handles legacy.
        self::created(function ($model) {
            if (empty($model->Emp_id) || empty($model->resort_id)) {
                return;
            }
            $rootId = DB::table('filemangement_systems')
                ->where('resort_id', $model->resort_id)
                ->where('Folder_Name', $model->Emp_id)
                ->where('Folder_Type', 'categorized')
                ->where('UnderON', 0)
                ->value('id');
            if (!$rootId) {
                $rootId = DB::table('filemangement_systems')->insertGetId([
                    'resort_id'        => $model->resort_id,
                    'Folder_unique_id' => Str::random(10),
                    'UnderON'          => 0,
                    'Folder_Name'      => $model->Emp_id,
                    'Folder_Type'      => 'categorized',
                    'created_by'       => null,
                    'modified_by'      => null,
                    'created_at'       => now(),
                    'updated_at'       => now(),
                ]);
            }
            // Wave B: the full standard subfolder tree, as system folders (the same rows
            // Common::AWSEmployeeFileUpload would otherwise create on first upload). Missing ones only.
            $have = DB::table('filemangement_systems')->where('resort_id', $model->resort_id)->where('UnderON', $rootId)
                ->pluck('Folder_Name')->all();
            $rows = [];
            foreach (array_diff(FilemangementSystem::STANDARD_EMPLOYEE_SUBFOLDERS, $have) as $name) {
                $rows[] = [
                    'resort_id' => $model->resort_id, 'Folder_unique_id' => substr(md5(uniqid($name, true)), 0, 10),
                    'UnderON' => $rootId, 'Folder_Name' => $name, 'Folder_Type' => 'categorized', 'is_system_generated' => 1,
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
            if ($rows) {
                DB::table('filemangement_systems')->insert($rows);
            }
        });

        // Audit N2: someone who can no longer log in stops getting chat pushes and leaves every chat group. Done when
        // the request/command ends, so a final exit notice sent after the status change still reaches the phone.
        // ponytail: terminating() never fires inside a long-running queue worker; no deactivation runs there today.
        // Verify-2: only a real leaver (Inactive / Terminated) — not Probationary, Resigned or Suspended — and keyed on
        // the NEW status only, so a save from a partial select (no original status loaded) still runs it.
        // Reinstating does NOT restore what was cleared: chat memberships stay removed (HR re-adds them to the
        // groups), and the phone token comes back when the app logs in again (apiLogin stores device_token,
        // add-device-token too) — the login tokens were revoked on deactivation, so a fresh login is needed anyway.
        self::updated(function ($model) {
            if ($model->wasChanged('status') && in_array($model->status, self::LEAVER_STATUSES, true)) {
                $id = $model->id;
                app()->terminating(fn () => self::cutOffLeaver($id));
            }
        });
    }

    /** Clears the phone token and soft-removes the chat memberships of an employee who may no longer log in. */
    public static function cutOffLeaver($employeeId): void
    {
        try {
            $emp = self::find($employeeId);
            if (!$emp || !in_array($emp->status, self::LEAVER_STATUSES, true)) {
                return; // reinstated in the meantime
            }
            DB::table('employees')->where('id', $emp->id)->update(['device_token' => null]);
            if ($emp->Admin_Parent_id) {
                // Verify-3 L2: also hands an orphaned group to a remaining member and tells open tabs to unsubscribe.
                \App\Events\ChatMemberRemoved::removeFromAllGroups((int) $emp->Admin_Parent_id, \App\Helpers\Common::isHR($emp));
            }
        } catch (\Throwable $e) {
            \Log::warning("cutOffLeaver failed for emp #{$employeeId}: " . $e->getMessage());
        }
    }

    public function getCreatedAtAttribute($value): ?string {
      if($value == '') {
        return '';
      } else {
        $dateFormat = Common::getDateFormateFromSettings();
        $timezone = config('app.timezone');
        $timeFormat = Common::getTimeFromSettings() == '12' ? 'h:i A' : 'H:i';
        $format = $dateFormat . ' ' . $timeFormat;
        return Carbon::parse($value)->setTimezone($timezone)->format($format);
      }
    }

    public function getUpdatedAtAttribute($value): ?string {
      if($value == '') {
        return '';
      } else {
        $dateFormat = Common::getDateFormateFromSettings();
        $timezone = config('app.timezone');
        $timeFormat = Common::getTimeFromSettings() == '12' ? 'h:i A' : 'H:i';
        $format = $dateFormat . ' ' . $timeFormat;
        return Carbon::parse($value)->setTimezone($timezone)->format($format);
      }
    }

    public function getCreatedByAttribute($value): ?string {
        return \App\Helpers\Common::personName(Admin::class, $this->attributes['created_by'] ?? null);
    }

    public function position()
    {
        return $this->belongsTo(ResortPosition::class, 'Position_id', 'id');
    }

    public function division()
    {
        return $this->belongsTo(ResortDivision::class, 'division_id', 'id');
    }

    public function section()
    {
        return $this->belongsTo(ResortSection::class, 'Section_id', 'id');
    }

    public function resortAdmin()
    {
        return $this->belongsTo(ResortAdmin::class, 'Admin_Parent_id', 'id');
    }

    /**
     * WP3 (D3) — Level 2 custom salary override, Casual/Intern only.
     */
    public function payOverride()
    {
        return $this->hasOne(\App\Models\CasualEmployeePayOverride::class, 'employee_id', 'id');
    }

    public function department()
    {
        return $this->belongsTo(ResortDepartment::class, 'Dept_id', 'id');
    }

    public function education()
    {
        return $this->hasMany(EmployeeEducation::class);
    }

    public function experiance()
    {
        return $this->hasMany(EmployeeExperiance::class);
    }

    public function allowance()
    {
        return $this->hasMany(EmployeeAllowance::class);
    }

    public function document()
    {
        return $this->hasMany(EmployeesDocument::class);
    }

    public function language()
    {
        return $this->hasMany(EmployeeLanguage::class);
    }

    public function sosTeamMemberships()
    {
        return $this->hasMany(SOSTeamMemeberModel::class, 'emp_id', 'id');
    }
    
    public function sosTeams()
    {
        // SOS convention (matches ResortAdmin::sosTeamMemberships and the SOS
        // Configuration / Dashboard modules): sos_team_members.emp_id stores
        // the resort_admins.id, which on the Employee model is the
        // Admin_Parent_id column. Using Employee.id here meant the Teams row
        // on the employee detail page never matched assignments made via
        // either the SOS module or the "Assign to Team" modal.
        return $this->belongsToMany(
            SOSTeamManagementModel::class,
            'sos_team_members',
            'emp_id',              // FK on pivot → resort_admins.id
            'team_id',             // FK on pivot → sos_teams.id
            'Admin_Parent_id',     // Local key on employees
            'id'                   // Local key on sos_teams
        )->withPivot('role_id')->withTimestamps();
    }
    

    public function resort_divisions()
    {
        return $this->hasOne(ResortDivision::class, 'id', 'division_id');
    }

    public function resort_positions()
    {
      return $this->hasOne(ResortPosition::class, 'id', 'Position_id');
    }

    public function reportingTo()
    {
        return $this->belongsTo(Employee::class, 'reporting_to', 'id');
    }

    public function reportingToAdmin()
    {
        return $this->hasOneThrough(
            ResortAdmin::class,
            Employee::class,     // Intermediate model
            'id',                   // Foreign key on GetEmployee table (reporting_to)
            'id',                   // Foreign key on ResortAdmin table (Admin_Parent_id)
            'reporting_to',         // Local key on GetEmployee table
            'Admin_Parent_id'       // Local key on Employee table
        );
    }

    public function timeAndAttendances()
    {
        return $this->hasMany(PayrollTimeAndAttendance::class);
    }

    public function serviceCharges()
    {
        return $this->hasMany(PayrollServiceCharge::class);
    }

    public function deductions()
    {
        return $this->hasMany(PayrollDeduction::class);
    }

    public function committeeMemberships()
    {
        return $this->hasMany(IncidentCommitteeMember::class, 'member_id', 'id');
    }

    public function sosInitiatedBy()
    {
        return $this->hasMany(SOSHistoryModel::class, 'emp_initiated_by', 'id');
    }

    public function employeeLanguage()
    {
        return $this->hasMany(EmployeeLanguage::class, 'employee_id', 'id');
    }

    public function disciplinarySubmits()
    {
        return $this->hasMany(\App\Models\disciplinarySubmit::class, 'Employee_id', 'id');
    }
    public function trainingParticipants()
    {
        return $this->hasMany(TrainingParticipant::class, 'employee_id', 'id');
    }
    public function promotions()
    {
        return $this->hasMany(EmployeePromotion::class, 'employee_id', 'id');
    }
    public function finalSettlements()
    {
        return $this->hasMany(FinalSettlement::class, 'employee_id', 'id');
    }
    public function resignation()
    {
        // The employee's current separation: Approved, or Completed once exit clearance is done
        // (clearance comes before the final settlement, which must keep finding it — audit M6 C1).
        return $this->hasOne(EmployeeResignation::class, 'employee_id', 'id')
                    ->whereIn('status', ['Approved', 'Completed'])
                    ->orderByDesc('id');
    }

    public function VisaExpiryDetails()
    {
        return $this->hasOne(VisaEmployeeExpiryData::class, 'employee_id', 'id');
    }
    /**
     * Who the Visa module covers (Visa audit M1, rules 7 and 9): expats on a
     * permanent employment type (the Xpat Employees page's list) who have not
     * left. Offboarding stays in until they are made Inactive. Used by the visa
     * reminder / breach jobs and the fee lists.
     */
    public function scopeVisaCovered($query)
    {
        return $query->where('residency_type', 'expat')
            ->whereIn('employment_type', \App\Helpers\Common::manningCategoryEmploymentTypes('Permanent'))
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', self::LEAVER_STATUSES));
    }

    public function WorkPermitMedicalRenewal()
    {
        return $this->hasOne(WorkPermitMedicalRenewal::class, 'employee_id', 'id');
    }
    public function QuotaSlotRenewal()
    {
        return $this->hasMany(QuotaSlotRenewal::class, 'employee_id', 'id');
    }

    public function VisaRenewal()
    {
        return $this->hasOne(VisaRenewal::class, 'employee_id', 'id');
    }

    public function WorkPermit()
    {
        return $this->hasMany(WorkPermit::class, 'employee_id', 'id');
    }

    public function bankDetails()
    {
        return $this->hasMany(EmployeeBankDetails::class, 'employee_id', 'id');
    }
    
    public function EmployeeInsurance()
    {
        return $this->hasOne(EmployeeInsurance::class, 'employee_id', 'id');
    }

    public function advancedPaymentRecovey(){
        return $this->hasMany(PayrollRecoverySchedule::class, 'employee_id', 'id');
    }
    public function EmployeeAttandance(){
        return $this->hasMany(ParentAttendace::class, 'Emp_id', 'id');
    }

    public function OnboardingAcknowledgements(){
        return $this->hasMany(EmployeeOnboardingAcknowledgements::class, 'employee_id', 'id');
    }

    public function EmployeeLeave()
    {
        return $this->hasMany(EmployeeLeave::class, 'emp_id', 'id');
    }

    public function EmployeeResignation()
    {
        return $this->hasMany(EmployeeResignation::class, 'employee_id', 'id');
    }

}

<?php
namespace App\Http\Controllers\Resorts\People\Onboarding;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Validator;
use App\Events\ResortNotificationEvent;
use App\Models\ItineraryTemplate;
use App\Models\OnboardingEvents;
use App\Models\EmployeeItineraries;
use App\Models\EmployeeItinerariesMeeting;
use App\Models\Resort;
use App\Models\Employee;
use App\Models\ResortAdmin;
use App\Models\Applicant_form_data;
use App\Models\CulturalInsights;
use App\Models\ResortTransportation;
use Auth;
use Config;
use Common;
use DB;
use Carbon\Carbon;
class OnboardingController extends Controller
{
    public $resort;
    public function __construct()
    {
        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;
    }

    public function index()
    {
        $page_title ='Create Onboarding';
        $resort_id = $this->resort->resort_id;
        $scopedDeptIds = \App\Helpers\Common::getScopedDepartmentIds();
        $employees = Employee::with(['resortAdmin', 'department', 'position'])
            ->where('resort_id', $resort_id)->where('status','Active')
            ->where('rank', 6)
            ->when(is_array($scopedDeptIds), fn($q) => $q->whereIn('Dept_id', $scopedDeptIds))
            ->get();
        $participants = Employee::with(['resortAdmin', 'department', 'position'])
            ->where('resort_id', $resort_id)->where('status','Active')
            ->whereIn('rank', [1, 2, 3, 8])
            ->when(is_array($scopedDeptIds), fn($q) => $q->whereIn('Dept_id', $scopedDeptIds))
            ->get();
        $transportations = ResortTransportation::where('resort_id', $resort_id)
            ->whereNotIn('transportation_option', ['International Flight'])
            ->pluck('transportation_option', 'id')
            ->toArray();

        // Pre-fill source — resorts reuse the same partner hotel, medical
        // centre and transportation across onboardings, so default those
        // (stable) fields from the most recent itinerary. Per-trip fields
        // (dates, times, booking reference, files) are NOT pre-filled.
        $lastItinerary = EmployeeItineraries::where('resort_id', $resort_id)
            ->latest('id')
            ->first();

        return view('resorts.people.onboarding.index',compact('page_title','resort_id','employees','participants','transportations','lastItinerary'));
    }

    public function getupcomingEmployees(Request $request)
    {
        $resort_id = $this->resort->resort_id;
        $search = $request->search;

        // Step 1 must list the selected candidates from the Talent Acquisition
        // module — i.e. applicants whose LATEST status is 'Contract Accepted' —
        // not the employees table. This is what surfaces every accepted hire
        // regardless of collar type (blue collar / Headhunting / agency etc.),
        // because the TA pipeline tracks all of them while the employees table
        // only ever held a subset.
        //
        // The downstream onboarding itinerary flow (storeItinerary, getEmployee
        // Details, sendOnboardingNotifications, EmployeeItineraries.employee_id
        // FK, joining-date validation) is strictly coupled to an Employee row,
        // so we only allow SELECTING applicants that already have a matching
        // Employee record. Applicants without one are still shown but disabled
        // with a hint (the employee record must be created first).
        $scopedDeptIds = \App\Helpers\Common::getScopedDepartmentIds();

        $applicants = DB::table('applicant_wise_statuses as t1')
            ->join('applicant_form_data as t2', 't2.id', '=', 't1.Applicant_id')
            ->leftJoin('vacancies as v', 'v.id', '=', 't2.Parent_v_id')
            ->leftJoin('resort_positions as p', 'p.id', '=', 'v.position')
            ->leftJoin('resort_departments as d', 'd.id', '=', 'v.department')
            ->where('t2.resort_id', $resort_id)
            ->where('t1.status', 'Contract Accepted')
            // Only the latest status row per applicant must be 'Contract Accepted'.
            ->whereRaw('t1.id = (SELECT MAX(s.id) FROM applicant_wise_statuses s WHERE s.Applicant_id = t1.Applicant_id)')
            ->when(is_array($scopedDeptIds), fn($q) => $q->whereIn('v.department', $scopedDeptIds))
            ->when($search, function ($q) use ($search) {
                $q->where(function ($w) use ($search) {
                    $w->where('t2.first_name', 'like', "%$search%")
                        ->orWhere('t2.last_name', 'like', "%$search%")
                        ->orWhere('p.position_title', 'like', "%$search%")
                        ->orWhere('d.name', 'like', "%$search%");
                });
            })
            ->groupBy('t1.Applicant_id')
            ->select(
                't2.id as applicant_id',
                't2.first_name',
                't2.last_name',
                't2.passport_no',
                't2.email',
                't2.passport_photo',
                't2.Joining_availability',
                'p.position_title',
                'd.name as department_name'
            )
            ->get();

        // Match each accepted applicant to an existing Employee record so the
        // downstream itinerary flow (which needs employees.id) keeps working.
        $upcoming_candidates = $applicants->map(function ($a) use ($resort_id) {
            $employee = null;
            // Prefer the explicit applicant_id link — once a candidate has
            // been auto-converted (convertApplicant) this is the reliable
            // match even if passport/email later change.
            $employee = Employee::with(['resortAdmin', 'department', 'position'])
                ->where('resort_id', $resort_id)
                ->where('applicant_id', $a->applicant_id)
                ->first();
            if (!$employee && !empty($a->passport_no)) {
                $employee = Employee::with(['resortAdmin', 'department', 'position'])
                    ->where('resort_id', $resort_id)
                    ->where('passport_number', $a->passport_no)
                    ->whereNotIn('status', Employee::LEAVER_STATUSES)   // re-hire = new record (audit M6 M5)
                    ->first();
            }
            if (!$employee && !empty($a->email)) {
                // employees has no `email` column — the email lives on the
                // linked ResortAdmin record, so match through that relation.
                $employee = Employee::with(['resortAdmin', 'department', 'position'])
                    ->where('resort_id', $resort_id)
                    ->whereHas('resortAdmin', fn($q) => $q->where('email', $a->email))
                    ->whereNotIn('status', Employee::LEAVER_STATUSES)
                    ->first();
            }

            $a->employee = $employee;
            $a->employee_id = $employee->id ?? null;
            $a->full_name = trim(($a->first_name ?? '') . ' ' . ($a->last_name ?? ''));
            return $a;
        });

        // Drop candidates who already have an Onboarding Itinerary so HR
        // doesn't accidentally create a second one. The list page
        // (/onboarding/itinerary/list) is the place to edit existing
        // itineraries.
        $alreadyOnboardedIds = EmployeeItineraries::where('resort_id', $resort_id)
            ->whereNotNull('employee_id')
            ->pluck('employee_id')
            ->map(fn($v) => (int) $v)
            ->all();

        $upcoming_candidates = $upcoming_candidates
            ->reject(function ($a) use ($alreadyOnboardedIds) {
                return $a->employee_id && in_array((int) $a->employee_id, $alreadyOnboardedIds, true);
            })
            ->values();

        $view = view('resorts.renderfiles.upcoming-employees', compact('upcoming_candidates'))->render();

        return response()->json(['html' => $view]);
    }

    /**
     * Auto-create (or reuse) the Employee record for an accepted Talent
     * Acquisition applicant so that onboarding Step 1 can proceed.
     *
     * The whole downstream onboarding itinerary flow (getEmployeeDetails,
     * storeItinerary, EmployeeItineraries.employee_id FK, joining-date
     * validation) is coupled to an `employees.id`. Accepted applicants who
     * were never converted to employees previously blocked onboarding; this
     * endpoint bridges that gap on demand.
     *
     * Idempotent: if an Employee already exists for the applicant (linked via
     * employees.applicant_id, or matched by passport / ResortAdmin email) it
     * is returned as-is and nothing new is created.
     */
    public function convertApplicant(Request $request)
    {
        // Audit run-3 §5: onboarding (and turning an applicant into an employee) is HR's.
        if (!(\App\Helpers\Common::canManageEmployeeRecords())) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        $request->validate([
            'applicant_id'   => 'required|integer|exists:applicant_form_data,id',
            // Frontend supplies this on retry after an email_collision prompt.
            // Validated separately below so we can return a structured error.
            'override_email' => 'nullable|email|max:255',
        ]);

        $resort_id = $this->resort->resort_id;

        $applicant = Applicant_form_data::with('GetVacancies')
            ->where('id', $request->input('applicant_id'))
            ->where('resort_id', $resort_id)
            ->first();

        if (!$applicant) {
            return response()->json([
                'success' => false,
                'message' => 'Applicant not found for this organization.',
            ], 404);
        }

        // The applicant must actually be an accepted hire — guard against the
        // endpoint being called for any other applicant id.
        $latestStatus = DB::table('applicant_wise_statuses')
            ->where('Applicant_id', $applicant->id)
            ->orderByDesc('id')
            ->value('status');
        if ($latestStatus !== 'Contract Accepted') {
            return response()->json([
                'success' => false,
                'message' => 'This candidate has not accepted their contract.',
            ], 422);
        }

        // ---- Idempotency: reuse an existing Employee if we already have one.
        $employee = $this->findExistingEmployeeForApplicant($applicant, $resort_id);
        if ($employee) {
            // Backfill the link if this employee was matched by passport/email
            // but predates the applicant_id column.
            if (empty($employee->applicant_id)) {
                $employee->applicant_id = $applicant->id;
                $employee->save();
            }
            return response()->json([
                'success'     => true,
                'employee_id' => $employee->id,
                'created'     => false,
                'message'     => 'Employee record already exists.',
            ]);
        }

        $vacancy = $applicant->GetVacancies;
        // W2-2: an approved vacancy of this resort; rank and department come from its position.
        $placement = $vacancy ? \App\Helpers\Common::approvedVacancyPlacement($resort_id, $vacancy->id) : null;
        if (!$placement) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot create the employee: the vacancy for this candidate is not approved or is missing a department or position.',
            ], 422);
        }
        // W2-B round 4: never into a Closed vacancy or beyond its headcount (this candidate not counted).
        if ($why = \App\Helpers\Common::vacancyHireBlockReason($resort_id, $vacancy->id, $applicant->id)) {
            return response()->json(['success' => false, 'message' => $why], 422);
        }
        // Verify-2 M3: hiring into an HR-rights position is HR head / master admin only.
        if (!\App\Helpers\Common::canAssignToPosition($placement['position'])) {
            return response()->json([
                'success' => false,
                'message' => 'Only the HR head or the master admin can hire into this HR position.',
            ], 403);
        }

        // Email-collision guard — resort_admins.email is UNIQUE. A TA applicant
        // can carry an email that already belongs to another account (shared /
        // placeholder emails are common in applicant data). Creating the
        // ResortAdmin would otherwise fail with a raw SQL integrity-constraint
        // 500. Surface a structured error so the frontend can prompt HR for a
        // replacement email and retry via `override_email`. (An email that
        // belongs to an existing *employee* was already reused above by
        // findExistingEmployeeForApplicant, so any hit here is a non-employee
        // account — never silently link a new hire to someone else's record.)
        $applicantName = trim($applicant->first_name . ' ' . $applicant->last_name);
        $overrideEmail = trim((string) $request->input('override_email'));
        $applicantEmail = $overrideEmail !== '' ? $overrideEmail : trim((string) $applicant->email);

        $releaseEmailOf = null;
        if ($applicantEmail !== '') {
            $emailOwner = ResortAdmin::where('email', $applicantEmail)->first();
            // Rule 12 (audit M6 M5): the email of a former employee of this organization (every
            // employee record on that login has left) moves to the new record; the old login keeps
            // its history under a parked address.
            if ($emailOwner && (int) $emailOwner->resort_id === (int) $resort_id
                && Employee::where('Admin_Parent_id', $emailOwner->id)->exists()
                && !Employee::where('Admin_Parent_id', $emailOwner->id)->whereNotIn('status', Employee::LEAVER_STATUSES)->exists()) {
                $releaseEmailOf = $emailOwner;
                $emailOwner = null;
            }
            if ($emailOwner) {
                // Distinguish "the TA email itself collides" from "the HR-typed
                // replacement also collides" so the prompt copy can adapt.
                $isOverride = $overrideEmail !== '';
                // R11-L7: name the holder only when the account is in this resort — never reveal who uses an email elsewhere.
                $ownerName = (int) $emailOwner->resort_id === (int) $resort_id
                    ? trim($emailOwner->first_name . ' ' . $emailOwner->last_name) : null;
                $usedBy = $ownerName !== null ? $ownerName : 'another account';
                return response()->json([
                    'success'           => false,
                    'code'              => 'email_collision',
                    'applicant_name'    => $applicantName,
                    'conflicting_email' => $applicantEmail,
                    'owner_name'        => $ownerName,
                    'is_override'       => $isOverride,
                    'message'           => $isOverride
                        ? 'The email "' . $applicantEmail . '" is also taken (used by ' . $usedBy . '). Try a different one.'
                        : 'Cannot create an employee record for ' . $applicantName
                            . ' — the email "' . $applicantEmail . '" is already used by ' . $usedBy . '.',
                ], 422);
            }
        }

        // License cap — resorts.no_of_users set on the super-admin resort
        // form. Blocks the conversion once the cap is reached.
        $limitError = \App\Helpers\Common::employeeLimitError($resort_id);
        if ($limitError) {
            return response()->json([
                'success' => false,
                'message' => $limitError,
            ], 422);
        }

        try {
            DB::beginTransaction();

            if ($releaseEmailOf) {
                // email is NOT NULL + UNIQUE: park the old address under a prefixed, undeliverable form.
                $releaseEmailOf->forceFill(['email' => substr('former-' . $releaseEmailOf->id . '-' . $releaseEmailOf->email, 0, 255)])->save();
            }

            // ResortAdmin (the person / login record). An empty applicant
            // email is stored as null — '' would itself collide on the unique
            // index once a second emailless candidate is converted.
            $resortAdmin = ResortAdmin::create([
                'resort_id'      => $resort_id,
                'first_name'     => $applicant->first_name,
                'last_name'      => $applicant->last_name,
                'email'          => $applicantEmail !== '' ? $applicantEmail : null,
                'personal_phone' => $applicant->mobile_number,
                'gender'         => $applicant->gender,
                'address_line_1' => $applicant->address_line_one,
                'address_line_2' => $applicant->address_line_two,
                'city'           => $applicant->city,
                'state'          => $applicant->state,
                'zip'            => $applicant->pin_code,
                'country'        => $applicant->country,
                'is_employee'    => 1,
                'status'         => 'active',
            ]);

            // Next sequential employee id per resort (prefix-aware, off the
            // highest existing Emp_id — NOT the table primary key).
            $emp_id = \App\Helpers\Common::nextEmployeeId($resort_id);

            // Normalise DOB (applicant_form_data.dob is a free-form string).
            $dob = null;
            if (!empty($applicant->dob)) {
                try {
                    $dob = Carbon::parse($applicant->dob)->format('Y-m-d');
                } catch (\Exception $e) {
                    $dob = null;
                }
            }

            // Joining date: applicant_form_data has no firm joining date
            // (Joining_availability is free text), so leave it null here. HR
            // sets it later; the onboarding arrival-date validation only runs
            // once joining_date is populated.
            $joining_date = null;

            // marital_status: applicant enum is married/unmarried, employees
            // enum is Single/Married/Divorced/Widowed.
            $maritalStatus = ($applicant->marital_status === 'married') ? 'Married' : 'Single';

            // title: employees enum is Mr/Miss/Mrs.
            $title = ($applicant->gender === 'female') ? 'Miss' : 'Mr';

            // employment_type: vacancy.employee_type (Permanant / Trainee /
            // Intern / Replacement) does not map onto the employees enum
            // (Full-Time, Part-Time, Contract, Casual, Probationary,
            // Internship, Temporary), so map sensibly with a safe default.
            $employmentType = 'Full-Time';
            $vacType = strtolower((string) $vacancy->employee_type);
            if (str_contains($vacType, 'intern') || str_contains($vacType, 'trainee')) {
                $employmentType = 'Internship';
            } elseif (str_contains($vacType, 'replace')) {
                $employmentType = 'Contract';
            }

            $employee = Employee::create([
                'resort_id'             => $resort_id,
                'Emp_id'                => $emp_id,
                'applicant_id'          => $applicant->id,
                'Admin_Parent_id'       => $resortAdmin->id,
                'title'                 => $title,
                'Dept_id'               => $placement['dept_id'],
                'Section_id'            => $vacancy->section ?: null,
                'Position_id'           => $placement['position']->id,
                'division_id'           => $vacancy->division ?: 0,
                'reporting_to'          => $vacancy->reporting_to ?: 0,
                // Casual/Intern never carry a Permanent rank (WP1, as OfflineInterviewController).
                'rank'                  => \App\Helpers\Common::manningCategory($employmentType) !== 'Permanent' ? 0 : $placement['rank'],
                'is_employee'           => 1,
                // Not 'Active' — a converted applicant has not physically
                // joined yet. They stay 'Onboarding' (excluded from payroll /
                // attendance / headcount) until HR completes onboarding and
                // uses "Activate Employee" to set the joining date + flip to
                // Active.
                'status'                => 'Onboarding',
                'dob'                   => $dob,
                'marital_status'        => $maritalStatus,
                'joining_date'          => $joining_date,
                'employment_type'       => $employmentType,
                'passport_number'       => $applicant->passport_no,
                'present_address'       => trim(implode(', ', array_filter([
                                                $applicant->address_line_one,
                                                $applicant->address_line_two,
                                                $applicant->city,
                                                $applicant->state,
                                                $applicant->pin_code,
                                                $applicant->country,
                                            ]))),
                'basic_salary'          => $vacancy->salary,
                'basic_salary_currency' => in_array($vacancy->amount_unit, ['USD', 'MVR']) ? $vacancy->amount_unit : 'USD',
            ]);

            DB::commit();

            // Note: the Employee::created model hook provisions the
            // categorized file-management folder, so we do not create it here.

            // Best-effort: file the applicant's offer letter + contract into
            // the new employee's folder (idempotent; never throws).
            \App\Helpers\EmployeeDocumentFiler::fileApplicantOnboardingDocs($employee, $applicant->id);

            // Was silent — HR had no signal that a new employee record now
            // exists and onboarding (itinerary, activation, etc.) is ready to proceed.
            try {
                Common::notifyEmployees(
                    $resort_id,
                    Common::getResortHrEmployeeIds($resort_id),
                    'New Employee Onboarding',
                    $applicantName . ' has been converted to an employee record (' . $emp_id . ') and is ready for onboarding.',
                    'People Management',
                    $employee->id
                );
            } catch (\Exception $e) {
                \Log::warning('convertApplicant notification failed: ' . $e->getMessage());
            }

            return response()->json([
                'success'     => true,
                'employee_id' => $employee->id,
                'created'     => true,
                'message'     => 'Employee record created from candidate.',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Failed to create the employee record: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Locate an Employee that already represents this applicant. Matches by
     * the explicit applicant_id link first, then falls back to passport
     * number and ResortAdmin email (the same heuristics getupcomingEmployees
     * uses to mark a candidate as "already an employee").
     */
    private function findExistingEmployeeForApplicant($applicant, $resort_id)
    {
        $employee = Employee::with(['resortAdmin'])
            ->where('resort_id', $resort_id)
            ->where('applicant_id', $applicant->id)
            ->first();
        if ($employee) {
            return $employee;
        }

        if (!empty($applicant->passport_no)) {
            // Rule 12 (audit M6 M5): a former employee (Inactive / Terminated) is re-hired as a
            // new record, so only a current record counts as "already exists".
            $employee = Employee::with(['resortAdmin'])
                ->where('resort_id', $resort_id)
                ->where('passport_number', $applicant->passport_no)
                ->whereNotIn('status', Employee::LEAVER_STATUSES)
                ->first();
            if ($employee) {
                return $employee;
            }
        }

        if (!empty($applicant->email)) {
            $employee = Employee::with(['resortAdmin'])
                ->where('resort_id', $resort_id)
                ->whereHas('resortAdmin', fn($q) => $q->where('email', $applicant->email))
                ->whereNotIn('status', Employee::LEAVER_STATUSES)
                ->first();
            if ($employee) {
                return $employee;
            }
        }

        return null;
    }

    public function getTemplatesForEmployees(Request $request)
    {
        $employeeId = $request->input('employee_id');
        // Was unscoped — minimal exposure (only rank/position drives the
        // template picked, nothing echoed back), but scope anyway.
        $employee = Employee::with('position')->where('resort_id', $this->resort->resort_id)->find($employeeId);
        if (!$employee) {
            return response()->json(['templates' => []]);
        }

        // Rank source — the resort_positions column is `Rank` (capital R);
        // `$employee->position->rank` (lowercase) silently returned null, so
        // EVERY employee fell through to the `else` branch and was handed the
        // manager_above template. Prefer the position's Rank, fall back to
        // the employee's own rank column (lowercase, set on the employees
        // table) so the classification still works if the relation is missing.
        $grade = $employee->position->Rank ?? $employee->rank ?? null;

        // Rank config: 8=GM 1=EXCOM 2=HOD 3=HR 4=MGR 5=SUP 6=LINE WORKERS 7=Finance.
        // Supervisors (5) and line workers (6) get the supervisor_line form;
        // everyone manager-and-above gets manager_above.
        if (in_array((int) $grade, [5, 6], true)) {
            $type = 'supervisor_line';
        } else {
            $type = 'manager_above';
        }

        $template = ItineraryTemplate::where('template_type', $type)
            ->where('resort_id', $this->resort->resort_id)
            ->first();

        // No template configured for this band — surface a clear message
        // instead of a 500 on $template->id.
        if (!$template) {
            return response()->json([
                'success' => false,
                'message' => 'No "' . ($type === 'supervisor_line' ? 'Supervisor / Line' : 'Manager & Above')
                    . '" itinerary template is configured for this organization.',
            ], 404);
        }

        return response()->json([
            'id'          => $template->id,
            'name'        => $template->name,
            'description' => $template->description,
            'type'        => $template->template_type,
        ]);
    }

    public function config()
    {
        $page_title ='Onboarding Configuration';
        $resort_id = $this->resort->resort_id;
        $notificationTimings = config('settings.notificationTiming'); // access the config array
        // Load the saved Cultural Insights so it pre-fills the editor. The
        // view reads $termsAndCondition->cultural_insights; without this the
        // variable was undefined and the saved text "disappeared" on reload.
        $termsAndCondition = CulturalInsights::where('resort_id', $resort_id)->first();
        $dosDonts = \App\Services\OnboardingService::dosDonts((int) $resort_id);
        return view('resorts.people.onboarding.config',compact('page_title','resort_id','notificationTimings','termsAndCondition','dosDonts'));
    }

    public function create()
    {
        $page_title ='Onboarding Itinerary Template';
        $resort_id = $this->resort->resort_id;
        return view('resorts.people.onboarding.create-template',compact('page_title','resort_id'));
    }

    public function store(Request $request)
    {
        // Audit run-3 §5: onboarding (and turning an applicant into an employee) is HR's.
        if (!(\App\Helpers\Common::canManageEmployeeRecords())) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        $validatedData = $request->validate([
            'template_type' => 'required|in:supervisor_line,manager_above',
            'template_name' => 'required|string|max:255',
            'description' => 'required|string|max:255',
            'form_structure' => 'required|json', // If it's sent as JSON string
        ]);

        $template = ItineraryTemplate::updateOrCreate(
            [
                'resort_id' => $this->resort->resort_id,
                'template_type' => $validatedData['template_type'],
            ],
            [
                'name' => $validatedData['template_name'],
                'description' => $validatedData['description'],
                'fields' => $validatedData['form_structure'],
            ]
        );

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Itinerary Template ' . ($template->wasRecentlyCreated ? 'Created' : 'Updated') . ' Successfully.',
            'redirect_url' => route('onboarding.itinerary-template.list'),
        ]);
    }

    public function list(Request $request){
        $page_title ='Itinerary Template List';
        if($request->ajax())        
        {
            $query = ItineraryTemplate::where('resort_id', $this->resort->resort_id);

            if ($request->filled('searchTerm')) {
                $searchTerm = $request->searchTerm;

                $query->where(function ($q) use ($searchTerm) {
                    $q->where('name', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('template_type', 'LIKE', "%{$searchTerm}%"); // ✅ FIXED HERE
                });
            }

            $templates = $query->get();


            return datatables()->of($templates)
                ->addColumn('action', function ($row) {
                     $id = base64_encode($row->id);
                    $edit_url = route('onboarding.itinerary-template.edit', $id);
                    $editimg = asset('resorts_assets/images/edit.svg');
                    $deleteimg = asset('resorts_assets/images/trash-red.svg');
        
                    return "<a href='$edit_url' class='edit-row-btn'><img src='$editimg' alt='Edit'></a>
                            <a href='#' class='delete-row-btn' data-id='$id'><img src='$deleteimg' alt='Delete'></a>";
                })
                ->rawColumns(['action']) // Ensure buttons are rendered as HTML
                ->make(true);
        }
        return view('resorts.people.onboarding.template-list',compact('page_title'));
    }

    public function edit($id){
        $page_title ='Edit Itinerary Template';
        $resort_id = $this->resort->resort_id;

        $templates = ItineraryTemplate::where('resort_id', $resort_id)->find(base64_decode($id));
        if(!$templates){
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Template not found.',
            ]);

        }
        return view('resorts.people.onboarding.edit-template',compact('page_title','templates'));
    }

    public function update(Request $request,$id){
        // Audit run-3 §5: onboarding (and turning an applicant into an employee) is HR's.
        if (!(\App\Helpers\Common::canManageEmployeeRecords())) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        if(!is_numeric($id)){
            $id = base64_decode($id);
        }
        $template = ItineraryTemplate::where('resort_id', $this->resort->resort_id)->find($id);

        if($template){
            $template->template_type = $request->template_type;
            $template->name = $request->template_name;
            $template->description = $request->description;
            $template->fields = $request->form_structure;
            $template->save();
        }

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Template updated successfully.',
            'redirect_url' => route('onboarding.itinerary-template.list'),
        ]);
    }
   
    public function destroy($id)
    {
        // Audit run-3 §5: onboarding (and turning an applicant into an employee) is HR's.
        if (!(\App\Helpers\Common::canManageEmployeeRecords())) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        if(!is_numeric($id)){
            $id = base64_decode($id);
        }
        $template = ItineraryTemplate::where('resort_id', $this->resort->resort_id)->find($id);

        if ($template) {
            $template->delete();
            return response()->json([
                'success' => true,
                'status' => 'success',
                'message' => 'Template deleted successfully.',
            ]);
        }
        return response()->json([
            'success' => false,
            'status' => 'error',
            'message' => 'Template not found.',
        ]);
    }

    public function events(Request $request){
        
        $page_title ='Onboarding Events List';
        $notificationTimings = config('settings.notificationTiming'); // access the config array

        if($request->ajax())        
        {
            $query = OnboardingEvents::where('resort_id', $this->resort->resort_id);

            if ($request->filled('searchTerm')) {
                $searchTerm = $request->searchTerm;

                $query->where(function ($q) use ($searchTerm) {
                    $q->where('event_name', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('notification_time', 'LIKE', "%{$searchTerm}%"); // ✅ FIXED HERE
                });
            }

            $events = $query->orderBy('created_at','desc')->get();


            return datatables()->of($events)
                ->addColumn('action', function ($row) {
                    $id = base64_encode($row->id);
                    $editimg = asset('resorts_assets/images/edit.svg');
                    $deleteimg = asset('resorts_assets/images/trash-red.svg');
        
                    return "<a href='#' data-id=".$id." class='edit-row-btn'><img src='$editimg' alt='Edit'></a>
                            <a href='#' class='delete-row-btn' data-id='$id'><img src='$deleteimg' alt='Delete'></a>";
                })
                ->rawColumns(['action']) // Ensure buttons are rendered as HTML
                ->make(true);
        }
        return view('resorts.people.onboarding.event-list',compact('page_title','notificationTimings'));

    }

    public function storeEvents(Request $request)
    {
        // Audit run-3 §5: onboarding (and turning an applicant into an employee) is HR's.
        if (!(\App\Helpers\Common::canManageEmployeeRecords())) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        $this->validate($request, [
            'events' => 'required|array',
            'events.*' => 'required|string|max:255',
            'notification_timing' => 'required|array',
            'notification_timing.*' => 'nullable|string|max:255'
        ]);

        // Validate ALL events for duplicates BEFORE creating any — the loop
        // previously returned on the first duplicate after already having
        // created the events before it, leaving a partial save.
        $existing = OnboardingEvents::where('resort_id', $this->resort->resort_id)
            ->whereIn('event_name', $request->events)
            ->pluck('event_name')
            ->all();

        if (!empty($existing)) {
            return response()->json([
                'success' => false,
                'message' => 'Event "' . implode('", "', $existing) . '" already exists.',
            ], 400);
        }

        // Reject duplicates inside the submitted batch too.
        $dupeInBatch = array_diff_assoc($request->events, array_unique($request->events));
        if (!empty($dupeInBatch)) {
            return response()->json([
                'success' => false,
                'message' => 'Duplicate event name in the submitted list: "' . implode('", "', array_unique($dupeInBatch)) . '".',
            ], 400);
        }

        DB::transaction(function () use ($request) {
            foreach ($request->events as $key => $eventName) {
                OnboardingEvents::create([
                    'resort_id' => $this->resort->resort_id,
                    'event_name' => $eventName,
                    'notification_time' => $request->notification_timing[$key] ?? null,
                ]);
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Events created successfully.',
            'redirect_url' => route('onboarding.events'),
        ]);
    }

    public function updateEvent(Request $request, $id)
    {
        // Audit run-3 §5: onboarding (and turning an applicant into an employee) is HR's.
        if (!(\App\Helpers\Common::canManageEmployeeRecords())) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        if(!is_numeric($id)){
            $id = base64_decode($id);
        }
        $event = OnboardingEvents::where('resort_id', $this->resort->resort_id)->findOrFail($id);
        $event->update([
            'event_name' => $request->event_name,
            'notification_time' => $request->notification_timing
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Event updated successfully.'
        ]);
    }

    public function destroyEvent($id)
    {
        // Audit run-3 §5: onboarding (and turning an applicant into an employee) is HR's.
        if (!(\App\Helpers\Common::canManageEmployeeRecords())) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        if(!is_numeric($id)){
            $id = base64_decode($id);
        }
        $event = OnboardingEvents::where('resort_id', $this->resort->resort_id)->findOrFail($id);
        $event->delete();

        return response()->json([
            'success' => true,
            'message' => 'Event deleted successfully.'
        ]);
    }

    /** W4: the resort's structured do's & don'ts (one per line in each box), replaced as a whole. HR only. */
    public function storeDosDonts(Request $request)
    {
        if (!(\App\Helpers\Common::canManageEmployeeRecords())) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        $request->validate(['do_lines' => 'nullable|string|max:20000', 'dont_lines' => 'nullable|string|max:20000']);
        $items = [];
        foreach (['do' => 'do_lines', 'dont' => 'dont_lines'] as $kind => $field) {
            foreach (preg_split('/\r\n|\r|\n/', (string) $request->input($field)) as $line) {
                $items[] = ['kind' => $kind, 'text' => $line];
            }
        }
        \App\Services\OnboardingService::saveDosDonts((int) $this->resort->resort_id, $items);
        return response()->json(['success' => true, 'message' => "Do's & don'ts saved."]);
    }

    public function storeOrUpdateCI(Request $request)
    {
        // Audit run-3 §5: onboarding (and turning an applicant into an employee) is HR's.
        if (!(\App\Helpers\Common::canManageEmployeeRecords())) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        // Validate the input
        $request->validate([
            'cultural_insights' => 'required|string|max:65535',
        ]);

        try {
            // Retrieve or create the TermsAndCondition record for the logged-in resort admin
            $CI = CulturalInsights::updateOrCreate(
                ['resort_id' => $this->resort->resort_id], // Find by Resort_id
                ['cultural_insights' => $request->input('cultural_insights')] // Update or create this field
            );

            return response()->json([
                'success' => true,
                'message' => 'Cultural Insights saved successfully!',
                'data' => $CI,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while saving Cultural Insights.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function getEmployeeDetails(Request $request)
    {
        try {
            $employeeId = $request->input('employee_id');
            
            // Adjust this query based on your actual database structure
            // Was unscoped — returned name, emp_id, position, department,
            // profile photo, joining date for any employee id, any resort.
            $employee = Employee::with(['resortAdmin','position', 'department'])
                ->where('id', $employeeId)
                ->where('resort_id', $this->resort->resort_id)
                ->first();
            
            if (!$employee) {
                return response()->json(['error' => 'Employee not found'], 404);
            }
            
            // Adjust field names based on your actual database structure
            $employeeData = [
                'id' => $employee->id,
                'emp_id' => $employee->Emp_id ?? 'N/A',
                'full_name' => $employee->resortAdmin->full_name ?? 'Unknown',
                'position' => $employee->position->position_title ?? 'Unknown Position',
                'department' => $employee->department->name ?? 'Unknown Department',
                'profile_image' => Common::getResortUserPicture($employee->Admin_Parent_id ?? null),
                'admin_parent_id' => $employee->resortAdmin->id ?? null,
                'joining_date' => $employee->joining_date, // Make sure this is included
                // W4: onboarding track from residency; a local hire skips entry pass / flight ticket / do's & don'ts.
                'track' => \App\Services\OnboardingService::track($employee),
                'skipped_steps' => \App\Services\OnboardingService::skippedSteps($employee),
            ];
            
            return response()->json($employeeData);
            
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to fetch employee details'], 500);
        }
    }
    
    /**
     * Get participant details for meetings
     */
    public function getParticipantDetails(Request $request)
    {
        try {
            $participantIds = $request->input('participant_ids', []);
            
            if (empty($participantIds)) {
                return response()->json([]);
            }
            
            // Adjust this query based on your actual database structure
            // Was unscoped — same leak as getEmployeeDetails, plural form.
            $participants = Employee::with(['resortAdmin', 'position', 'department'])
                ->whereIn('id', $participantIds)
                ->where('resort_id', $this->resort->resort_id)
                ->get();
            
            $participantsData = $participants->map(function ($participant) {
                return [
                    'id' => $participant->id,
                    'emp_id' => $participant->Emp_id ?? 'N/A',
                    'full_name' => $participant->resortAdmin->full_name ?? 'Unknown',
                    'position' => $participant->position->position_title ?? 'Unknown Position',
                    'department' => $participant->department->name ?? 'Unknown Department',
                    'profile_image' => Common::getResortUserPicture($participant->Admin_Parent_id ?? null)
                ];
            });
            
            return response()->json($participantsData);
            
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to fetch participant details'], 500);
        }
    }

    // public function storeItinerary(Request $request)
    // {
    //     // Remove this line once testing is complete
    //     // dd($request->all());
        
    //     try {
    //         $employee = Employee::find($request->input('employee_id')); // Changed from 'selected_employee'

    //         if (!$employee) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Employee not found.',
    //             ], 404);
    //         }

    //         // Custom validation for participants structure
    //         $request->validate([
    //             'participants' => 'required|array',
    //             'participants.*' => 'required|array|min:1',
    //             'participants.*.*' => 'required|exists:employees,id',
    //         ], [
    //             'participants.required' => 'Meeting participants are required.',
    //             'participants.*.required' => 'Each meeting must have participants.',
    //             'participants.*.min' => 'Each meeting must have at least one participant.',
    //             'participants.*.*.exists' => 'One or more selected participants do not exist.',
    //         ]);

    //         $validatedData = $request->validate([
    //             'employee_id' => 'required|exists:employees,id', // Changed from 'selected_employee'
    //             'template_id' => 'required|exists:itinerary_templates,id',
    //             'greeting_message' => 'required|string|max:500',

    //             'arrival_date' => ['required', 'date_format:d/m/Y', function ($attribute, $value, $fail) use ($employee) {
    //                 // Check if value is empty or null
    //                 if (empty($value) || $value === null) {
    //                     $fail('Arrival date is required and cannot be empty.');
    //                     return;
    //                 }
                    
    //                 try {
    //                     $arrivalDate = Carbon::createFromFormat('d/m/Y', $value);
    //                     if (!$arrivalDate) {
    //                         $fail('Arrival date must be in dd/mm/yyyy format.');
    //                         return;
    //                     }
                        
    //                     if ($arrivalDate->gte(Carbon::parse($employee->joining_date))) {
    //                         $fail('Arrival date must be before the joining date (' . Carbon::parse($employee->joining_date)->format('d/m/Y') . ').');
    //                     }
    //                 } catch (\Exception $e) {
    //                     $fail('Invalid arrival date format. Please use dd/mm/yyyy format.');
    //                 }
    //             }],

    //             'domestic_flight_date' => ['nullable|date_format:d/m/Y', function ($attribute, $value, $fail) use ($employee) {
    //                 // Check if value is empty or null
                    
    //                 try {
    //                     $domesticDate = Carbon::createFromFormat('d/m/Y', $value);
    //                     if (!$domesticDate) {
    //                         $fail('Domestic flight date must be in dd/mm/yyyy format.');
    //                         return;
    //                     }
                        
    //                     if ($domesticDate->gte(Carbon::parse($employee->joining_date))) {
    //                         $fail('Flight date must be before the joining date (' . Carbon::parse($employee->joining_date)->format('d/m/Y') . ').');
    //                     }
    //                 } catch (\Exception $e) {
    //                     $fail('Invalid domestic flight date format. Please use dd/mm/yyyy format.');
    //                 }
    //             }],

    //             'speedboat_date' => ['nullable|date_format:d/m/Y', function ($attribute, $value, $fail) use ($employee) {
    //                 // Check if value is empty or null
                    
    //                 try {
    //                     $speedboatDate = Carbon::createFromFormat('d/m/Y', $value);
    //                     if (!$speedboatDate) {
    //                         $fail('Speedboat date must be in dd/mm/yyyy format.');
    //                         return;
    //                     }
                        
    //                     if ($speedboatDate->gte(Carbon::parse($employee->joining_date))) {
    //                         $fail('Speedboat date must be before the joining date (' . Carbon::parse($employee->joining_date)->format('d/m/Y') . ').');
    //                     }
    //                 } catch (\Exception $e) {
    //                     $fail('Invalid Speedboat flight date format. Please use dd/mm/yyyy format.');
    //                 }
    //             }],

    //             'seaplane_date' => ['nullable|date_format:d/m/Y', function ($attribute, $value, $fail) use ($employee) {
    //                 // Check if value is empty or null
                    
    //                 try {
    //                     $seaplaneDate = Carbon::createFromFormat('d/m/Y', $value);
    //                     if (!$seaplaneDate) {
    //                         $fail('Seaplane date must be in dd/mm/yyyy format.');
    //                         return;
    //                     }
                        
    //                     if ($seaplaneDate->gte(Carbon::parse($employee->joining_date))) {
    //                         $fail('Seaplane date must be before the joining date (' . Carbon::parse($employee->joining_date)->format('d/m/Y') . ').');
    //                     }
    //                 } catch (\Exception $e) {
    //                     $fail('Invalid Seaplane flight date format. Please use dd/mm/yyyy format.');
    //                 }
    //             }],

    //             // Also update the meeting date validation:
    //             'meeting_date.*' => ['required', 'date_format:d/m/Y', function ($attribute, $value, $fail) {
    //                 if (empty($value) || $value === null) {
    //                     $fail('Meeting date is required and cannot be empty.');
    //                     return;
    //                 }
                    
    //                 try {
    //                     $meetingDate = Carbon::createFromFormat('d/m/Y', $value);
    //                     if (!$meetingDate) {
    //                         $fail('Meeting date must be in dd/mm/yyyy format.');
    //                     }
    //                 } catch (\Exception $e) {
    //                     $fail('Invalid meeting date format. Please use dd/mm/yyyy format.');
    //                 }
    //             }],


    //             'arrival_time' => 'required|date_format:H:i',
    //             'domestic_departure_time' => 'nullable|date_format:H:i',
    //             'domestic_arrival_time' => 'nullable|date_format:H:i',
    //             'domestic_arrival_time' => 'nullable|date_format:H:i',

    //             'resort_transportaion_id' => 'required|exists:resort_transportations,id',
    //             'speedboat_name' => 'nullable|string|max:255',
    //             'speedboat_departure_time'=>'nullable|date_format:H:i',
    //             'speedboat_arrival_time'=>'nullable|date_format:H:i',
    //             'captain_number' => 'nullable|string|max:255',
    //             'location' => 'nullable|string|max:255',

    //             'seaplane_name' => 'nullable|string|max:255',
    //             'seaplane_departure_time'   => 'nullable|date_format:H:i',
    //             'seaplane_arrival_time'  => 'nullable|date_format:H:i',

    //             'hotel_id' => 'required|string|max:255',
    //             'hotel_name' => 'required|string|max:255',
    //             'hotel_contact_no' => 'required|string|max:20',
    //             'booking_reference' => 'required|string|max:255',
    //             'hotel_address' => 'required|string|max:1000',

    //             'medical_center_name' => 'required|string|max:255',
    //             'medical_center_contact_no' => 'required|string|max:20',
    //             'medical_type' => 'required|string|max:255',
    //             'medical_time' => 'required|string|max:255',
    //             'approx_time' => 'required|date_format:H:i',

    //             'pickup_employee_id' => 'required|exists:employees,id',
    //             'accompany_medical_employee_id' => 'required|exists:employees,id',

    //             'entry_pass_file' => 'required|file|mimes:pdf|max:5120',
    //             'flight_ticket_file' => 'required|file|mimes:pdf|max:5120',
    //             'domestic_flight_ticket'=> 'required|file|mimes:pdf|max:5120',

    //             'meeting_title.*' => 'required|string|max:255',
    //             'meeting_time.*' => 'required|date_format:H:i',
    //             'meeting_link.*' => 'required|string|max:500',
    //         ], [
    //             'arrival_date.date_format' => 'Arrival date must be in dd/mm/yyyy format.',
    //             'domestic_flight_date.date_format' => 'Domestic flight date must be in dd/mm/yyyy format.',
    //             'arrival_time.date_format' => 'Arrival time must be in HH:MM format.',
    //             'domestic_departure_time.date_format' => 'Domestic departure time must be in HH:MM format.',
    //             'domestic_arrival_time.date_format' => 'Domestic arrival time must be in HH:MM format.',
    //             'approx_time.date_format' => 'Approximate time must be in HH:MM format.',
                
    //             'employee_id.required' => 'Employee selection is required.',
    //             'employee_id.exists' => 'Selected employee does not exist.',
    //             'template_id.required' => 'Template selection is required.',
    //             'template_id.exists' => 'Selected template does not exist.',
    //             'greeting_message.required' => 'Greeting message is required.',
    //             'greeting_message.max' => 'Greeting message cannot exceed 500 characters.',
                
    //             'entry_pass_file.required' => 'Entry pass file is required.',
    //             'entry_pass_file.mimes' => 'Entry pass file must be a PDF.',
    //             'entry_pass_file.max' => 'Entry pass file cannot exceed 5MB.',
    //             'flight_ticket_file.required' => 'Flight ticket file is required.',
    //             'flight_ticket_file.mimes' => 'Flight ticket file must be a PDF.',
    //             'flight_ticket_file.max' => 'Flight ticket file cannot exceed 5MB.',
                
    //             'pickup_employee_id.required' => 'Pickup employee is required.',
    //             'pickup_employee_id.exists' => 'Selected pickup employee does not exist.',
    //             'accompany_medical_employee_id.required' => 'Medical accompaniment employee is required.',
    //             'accompany_medical_employee_id.exists' => 'Selected medical accompaniment employee does not exist.',
                
    //             'meeting_title.*.required' => 'Meeting title is required for all meetings.',
    //             'meeting_time.*.required' => 'Meeting time is required for all meetings.',
    //             'meeting_time.*.date_format' => 'Meeting time must be in HH:MM format.',
    //             'meeting_link.*.required' => 'Meeting link is required for all meetings.',
    //         ]);

    //         DB::beginTransaction();
         
    //         // Convert dates from d/m/Y to Y-m-d format
    //         $arrivalDate = Carbon::createFromFormat('d/m/Y', $validatedData['arrival_date'])->format('Y-m-d');
    //         $domesticFlightDate = Carbon::createFromFormat('d/m/Y', $validatedData['domestic_flight_date'])->format('Y-m-d');

    //         // Create the main itinerary record
    //         $onboardingItinerary = EmployeeItineraries::create([
    //             'resort_id' => $employee->resort_id,
    //             'employee_id' => $validatedData['employee_id'], // Updated field name
    //             'template_id' => $validatedData['template_id'],
    //             'greeting_message' => $validatedData['greeting_message'],
    //             'arrival_date' => $arrivalDate,
    //             'arrival_time' => $validatedData['arrival_time'],
    //             'domestic_flight_date' => $domesticFlightDate,
    //             'domestic_departure_time' => $validatedData['domestic_departure_time'],
    //             'domestic_arrival_time' => $validatedData['domestic_arrival_time'],
    //             'resort_transportation' => $validatedData['resort_transportaion'],
    //             'speedboat_name' => $validatedData['transporation_name'],
    //             'captain_number' => $validatedData['captain_number'],
    //             'location' => $validatedData['location'],

    //             'hotel_id' => $validatedData['hotel_id'],
    //             'hotel_name' => $validatedData['hotel_name'],
    //             'hotel_contact_no' => $validatedData['hotel_contact_no'],
    //             'booking_reference' => $validatedData['booking_reference'],
    //             'hotel_address' => $validatedData['hotel_address'],

    //             'medical_center_name' => $validatedData['medical_center_name'],
    //             'medical_center_contact_no' => $validatedData['medical_center_contact_no'],
    //             'medical_type' => $validatedData['medical_type'],
    //             'approx_time' => $validatedData['approx_time'],

    //             'pickup_employee_id' => $validatedData['pickup_employee_id'],
    //             'accompany_medical_employee_id' => $validatedData['accompany_medical_employee_id'],
    //         ]);

    //         $entryPassPath = $request->file('entry_pass_file');
    //         $awsPassPath =  Common::AWSEmployeeFileUpload($this->resort->resort_id,$entryPassPath,$employee->Emp_id); 

    //         if($awsPassPath['status'] == true)
    //         {
    //             $onboardingItinerary->entry_pass_file =$awsPassPath['path'];
    //         }

    //         $flightTicketPath = $request->file('flight_ticket_file');
    //         $awsflightTicketPath =  Common::AWSEmployeeFileUpload($this->resort->resort_id,$flightTicketPath,$employee->Emp_id); 

    //         if($awsflightTicketPath['status'] == true)
    //         {
    //             $onboardingItinerary->flight_ticket_file =$awsflightTicketPath['path'];
    //         }

    //         // Create meeting records with proper participant handling
    //         if (isset($validatedData['meeting_title']) && is_array($validatedData['meeting_title'])) {
    //             foreach ($validatedData['meeting_title'] as $index => $meetingTitle) {
    //                 $meetingDate = Carbon::createFromFormat('d/m/Y', $validatedData['meeting_date'][$index])->format('Y-m-d');
                    
    //                 // Handle participants properly
    //                 $participants = $request->input("participants.{$index}", []);
    //                 $participantIds = '';
                    
    //                 if (is_array($participants) && !empty($participants)) {
    //                     // Remove any empty values and ensure all are valid
    //                     $validParticipants = array_filter($participants, function($id) {
    //                         return !empty($id) && is_numeric($id);
    //                     });
                        
    //                     if (!empty($validParticipants)) {
    //                         $participantIds = implode(',', $validParticipants);
    //                     }
    //                 }

    //                 // Log for debugging
    //                 \Log::info("Creating meeting {$index}", [
    //                     'title' => $meetingTitle,
    //                     'date' => $meetingDate,
    //                     'time' => $validatedData['meeting_time'][$index],
    //                     'participants_raw' => $participants,
    //                     'participants_processed' => $participantIds
    //                 ]);

    //                 EmployeeItinerariesMeeting::create([
    //                     'employee_itinerary_id' => $onboardingItinerary->id,
    //                     'meeting_title' => $meetingTitle,
    //                     'meeting_date' => $meetingDate,
    //                     'meeting_time' => $validatedData['meeting_time'][$index],
    //                     'meeting_link' => $validatedData['meeting_link'][$index],
    //                     'meeting_participant_ids' => $participantIds, // This should now have comma-separated IDs
    //                 ]);
    //             }
    //         }

    //         DB::commit();

    //         // Send notifications (assuming this method exists)
    //         if (method_exists($this, 'sendOnboardingNotifications')) {
    //             $this->sendOnboardingNotifications($onboardingItinerary);
    //         }

    //         // Log successful creation
    //         \Log::info('Onboarding itinerary created successfully', [
    //             'itinerary_id' => $onboardingItinerary->id,
    //             'employee_id' => $validatedData['employee_id'],
    //             'template_id' => $validatedData['template_id'],
    //             'meetings_created' => isset($validatedData['meeting_title']) ? count($validatedData['meeting_title']) : 0,
    //         ]);

    //         return response()->json([
    //             'success' => true,
    //             'message' => 'Onboarding itinerary created successfully!',
    //             'data' => [
    //                 'id' => $onboardingItinerary->id,
    //                 'employee_name' => $onboardingItinerary->employee->resortAdmin->full_name ?? 
    //                                 $onboardingItinerary->employee->full_name ?? 'Unknown',
    //                 'arrival_date' => $arrivalDate,
    //                 'domestic_flight_date' => $domesticFlightDate,
    //                 'meetings_count' => isset($validatedData['meeting_title']) ? count($validatedData['meeting_title']) : 0,
    //             ]
    //         ], 201);

    //     } catch (\Illuminate\Validation\ValidationException $e) {
    //         DB::rollBack();
            
    //         // Log validation errors for debugging
    //         \Log::warning('Validation failed for onboarding itinerary', [
    //             'errors' => $e->errors(),
    //             'input' => $request->except(['entry_pass_file', 'flight_ticket_file']) // Exclude files from log
    //         ]);
            
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Validation failed',
    //             'errors' => $e->errors(),
    //         ], 422);

    //     } catch (\Exception $e) {
    //         DB::rollBack();
            
    //         // Delete uploaded files if they exist
    //         if (isset($entryPassPath) && Storage::disk('public')->exists($entryPassPath)) {
    //             Storage::disk('public')->delete($entryPassPath);
    //         }
    //         if (isset($flightTicketPath) && Storage::disk('public')->exists($flightTicketPath)) {
    //             Storage::disk('public')->delete($flightTicketPath);
    //         }

    //         \Log::error('Onboarding itinerary creation failed: ' . $e->getMessage(), [
    //             'employee_id' => $request->input('employee_id'),
    //             'template_id' => $request->input('template_id'),
    //             'trace' => $e->getTraceAsString(),
    //         ]);

    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Failed to create onboarding itinerary. Please try again.',
    //             'error' => config('app.debug') ? $e->getMessage() : 'Internal server error',
    //         ], 500);
    //     }
    // }

    public function storeItinerary(Request $request)
    {
        // Audit run-3 §5: onboarding (and turning an applicant into an employee) is HR's.
        if (!(\App\Helpers\Common::canManageEmployeeRecords())) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        try {
            // dd($request->all()); // For debugging purposes, remove this line in production
            // Was unscoped — the itinerary created below is tagged with
            // $employee->resort_id (whatever resort the attacker-supplied
            // employee belongs to, not the caller's own), letting an
            // attacker attach a bogus onboarding itinerary to another
            // resort's employee.
            $employee = Employee::where('id', $request->input('employee_id'))
                ->where('resort_id', $this->resort->resort_id)
                ->first();

            if (!$employee) {
                return response()->json([
                    'success' => false,
                    'message' => 'Employee not found.',
                ], 404);
            }

            // Custom validation for participants structure
            $request->validate([
                'participants' => 'required|array',
                'participants.*' => 'required|array|min:1',
                'participants.*.*' => ['required', Rule::exists('employees', 'id')->where('resort_id', $this->resort->resort_id)],
            ], [
                'participants.required' => 'Meeting participants are required.',
                'participants.*.required' => 'Each meeting must have participants.',
                'participants.*.min' => 'Each meeting must have at least one participant.',
                'participants.*.*.exists' => 'One or more selected participants do not exist.',
            ]);

            // Audit M6 H11: this organization's own option ids, matched by the option's name
            // (not the fixed ids 1-4 from config), against the field the form really sends.
            $transportIds = $this->transportOptionIds();

            // Main validation rules
            $validatedData = $request->validate([
                'employee_id' => ['required', Rule::exists('employees', 'id')->where('resort_id', $this->resort->resort_id)],
                'template_id' => ['required', Rule::exists('itinerary_templates', 'id')->where('resort_id', $this->resort->resort_id)],
                'greeting_message' => 'required|string|max:500',
                'resort_transportaion_id' => ['required', Rule::exists('resort_transportations', 'id')->where('resort_id', $this->resort->resort_id)], // Fixed spelling

                // Arrival details (always required). The arrival date is no
                // longer forced to be before the joining date — that constraint
                // blocked HR whenever the joining date was today/past (and
                // Carbon::parse(null) made it compare against "now" when the
                // joining date was unset). It just has to be a valid date.
                'arrival_date' => ['required', 'date_format:d/m/Y'],
                'arrival_time' => 'required|date_format:H:i',

                // Domestic flight details (conditionally required)
                'domestic_flight_date' => [
                    'nullable',
                    'date_format:d/m/Y',
                    function ($attribute, $value, $fail) use ($request, $transportIds) {
                        if ($request->input('resort_transportaion_id') == $transportIds['domestic_flight'] && empty($value)) {
                            $fail('Domestic flight date is required for this transportation type.');
                        }
                    }
                ],
                'domestic_departure_time' => 'nullable|date_format:H:i|required_if:resort_transportaion_id,'.$transportIds['domestic_flight'],
                'domestic_arrival_time' => 'nullable|date_format:H:i|required_if:resort_transportaion_id,'.$transportIds['domestic_flight'],

                // Speedboat details (conditionally required)
                'speedboat_date' => [
                    'nullable',
                    'date_format:d/m/Y',
                    function ($attribute, $value, $fail) use ($request, $transportIds) {
                        if ($request->input('resort_transportaion_id') == $transportIds['speedboat'] && empty($value)) {
                            $fail('Speedboat date is required for this transportation type.');
                        }
                    }
                ],
                'speedboat_name' => 'nullable|string|max:255|required_if:resort_transportaion_id,'.$transportIds['speedboat'],
                'speedboat_departure_time' => 'nullable|date_format:H:i|required_if:resort_transportaion_id,'.$transportIds['speedboat'],
                'speedboat_arrival_time' => 'nullable|date_format:H:i|required_if:resort_transportaion_id,'.$transportIds['speedboat'],
                'captain_number' => 'nullable|string|max:255|required_if:resort_transportaion_id,'.$transportIds['speedboat'],

                // Seaplane details (conditionally required)
                'seaplane_date' => [
                    'nullable',
                    'date_format:d/m/Y',
                    function ($attribute, $value, $fail) use ($request, $transportIds) {
                        if ($request->input('resort_transportaion_id') == $transportIds['seaplane'] && empty($value)) {
                            $fail('Seaplane date is required for this transportation type.');
                        }
                    }
                ],
                'seaplane_name' => 'nullable|string|max:255',   // no such field on the form
                'seaplane_departure_time' => 'nullable|date_format:H:i|required_if:resort_transportaion_id,'.$transportIds['seaplane'],
                'seaplane_arrival_time' => 'nullable|date_format:H:i|required_if:resort_transportaion_id,'.$transportIds['seaplane'],

                // Hotel details — hotel_id field is hidden on the form, so it is
                // no longer a required input; the rest stay required.
                'hotel_id' => 'nullable|string|max:255',
                'hotel_name' => 'required|string|max:255',
                'hotel_contact_no' => 'required|string|max:20',
                'booking_reference' => 'required|string|max:255',
                'hotel_address' => 'required|string|max:1000',

                // Medical details (always required). No longer forced before
                // the joining date — same reasoning as arrival_date above.
                'medical_date' => ['required', 'date_format:d/m/Y'],
                'medical_center_name' => 'required|string|max:255',
                'medical_center_contact_no' => 'required|string|max:20',
                'medical_type' => 'required|string|max:255',
                // Medical/approx time are free-typed text fields (no native
                // picker) — accept any string rather than enforcing H:i.
                'medical_time' => 'required|string|max:255',
                'approx_time' => 'required|string|max:255',

                // Employee assignments (always required)
                // R11-L8: escorts must be this resort's employees.
                'pickup_employee_id' => ['required', Rule::exists('employees', 'id')->where('resort_id', $this->resort->resort_id)],
                'accompany_medical_employee_id' => ['required', Rule::exists('employees', 'id')->where('resort_id', $this->resort->resort_id)],

                // Files — entry pass and flight ticket are the expat track only (W4: local hires skip them).
                'entry_pass_file' => (\App\Services\OnboardingService::track($employee) === 'local' ? 'nullable' : 'required') . '|file|mimes:pdf',
                'flight_ticket_file' => (\App\Services\OnboardingService::track($employee) === 'local' ? 'nullable' : 'required') . '|file|mimes:pdf',
                'pickup_chat_link' => 'nullable|url:http,https|max:500',
                'domestic_flight_ticket' => 'nullable|file|mimes:pdf|required_if:resort_transportaion_id,'.$transportIds['domestic_flight'],

                // Meetings
                'meeting_date.*' => ['required', 'date_format:d/m/Y'],
                'meeting_title.*' => 'required|string|max:255',
                'meeting_time.*' => 'required|date_format:H:i',
                'meeting_link.*' => 'required|string|max:500',
            ]);

            DB::beginTransaction();
            // Audit M6 M3: one itinerary per new hire (the picker hides onboarded people, a
            // repeated or direct post must not create a second one and a second set of notices).
            Employee::whereKey($employee->id)->lockForUpdate()->first();
            if (EmployeeItineraries::where('resort_id', $this->resort->resort_id)->where('employee_id', $employee->id)->exists()) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'An itinerary already exists for this employee. Edit it instead.'], 422);
            }
            // Create the main itinerary record
            $onboardingItinerary = EmployeeItineraries::create([
                'resort_id' => $employee->resort_id,
                'employee_id' => $validatedData['employee_id'],
                'template_id' => $validatedData['template_id'],
                'greeting_message' => $validatedData['greeting_message'],
                
                // Arrival details
                'arrival_date' => Carbon::createFromFormat('d/m/Y', $validatedData['arrival_date'])->format('Y-m-d'),
                'arrival_time' => $validatedData['arrival_time'],
                
                // Transportation details
                'resort_transportation_id' => $validatedData['resort_transportaion_id'],
                
                // Domestic flight details (if provided)
                'domestic_flight_date' => isset($validatedData['domestic_flight_date']) 
                    ? Carbon::createFromFormat('d/m/Y', $validatedData['domestic_flight_date'])->format('Y-m-d') 
                    : null,
                'domestic_departure_time' => $validatedData['domestic_departure_time'] ?? null,
                'domestic_arrival_time' => $validatedData['domestic_arrival_time'] ?? null,
                
                // Speedboat details (if provided)
                'speedboat_name' => $validatedData['speedboat_name'] ?? null,
                'speedboat_date' => isset($validatedData['speedboat_date']) 
                    ? Carbon::createFromFormat('d/m/Y', $validatedData['speedboat_date'])->format('Y-m-d') 
                    : null,
                'speedboat_departure_time' => $validatedData['speedboat_departure_time'] ?? null,
                'speedboat_arrival_time' => $validatedData['speedboat_arrival_time'] ?? null,
                'captain_number' => $validatedData['captain_number'] ?? null,
                
                // Seaplane details (if provided)
                'seaplane_name' => $validatedData['seaplane_name'] ?? null,
                'seaplane_date' => isset($validatedData['seaplane_date']) 
                    ? Carbon::createFromFormat('d/m/Y', $validatedData['seaplane_date'])->format('Y-m-d') 
                    : null,
                'seaplane_departure_time' => $validatedData['seaplane_departure_time'] ?? null,
                'seaplane_arrival_time' => $validatedData['seaplane_arrival_time'] ?? null,
                
                // Hotel details — hotel_id is now optional (field hidden on form).
                'hotel_id' => $validatedData['hotel_id'] ?? null,
                'hotel_name' => $validatedData['hotel_name'],
                'hotel_contact_no' => $validatedData['hotel_contact_no'],
                'booking_reference' => $validatedData['booking_reference'],
                'hotel_address' => $validatedData['hotel_address'],
                
                // Medical details
                'medical_center_name' => $validatedData['medical_center_name'],
                'medical_center_contact_no' => $validatedData['medical_center_contact_no'],
                'medical_type' => $validatedData['medical_type'],
                'medical_date' => isset($validatedData['medical_date']) 
                    ? Carbon::createFromFormat('d/m/Y', $validatedData['medical_date'])->format('Y-m-d') 
                    : null,
                'medical_time' => $validatedData['medical_time'],
                'approx_time' => $validatedData['approx_time'],
                
                // Employee assignments
                'pickup_employee_id' => $validatedData['pickup_employee_id'],
                'accompany_medical_employee_id' => $validatedData['accompany_medical_employee_id'],
                'pickup_chat_link' => $validatedData['pickup_chat_link'] ?? null,
            ]);

            // dd($request->file('entry_pass_file'));

            // Handle file uploads
            $entryPassPath = $this->uploadFile($request->file('entry_pass_file'), $employee);

            $flightTicketPath = $this->uploadFile($request->file('flight_ticket_file'), $employee);
            $domestic_flight_ticket_path = $request->hasFile('domestic_flight_ticket') 
                ? $this->uploadFile($request->file('domestic_flight_ticket'), $employee)
                : null;
            // dd($validatedData);
            $onboardingItinerary->update([
                'entry_pass_file' => $entryPassPath,
                'flight_ticket_file' => $flightTicketPath,
                'domestic_flight_ticket' => $domestic_flight_ticket_path,
            ]);
            // Create meeting records
            if (isset($validatedData['meeting_title']) && is_array($validatedData['meeting_title'])) {
                foreach ($validatedData['meeting_title'] as $index => $meetingTitle) {
                    $meetingDate = Carbon::createFromFormat('d/m/Y', $validatedData['meeting_date'][$index])->format('Y-m-d');
                    
                    // Handle participants properly
                    $participants = $request->input("participants.{$index}", []);
                    $participantIds = '';
                    
                    if (is_array($participants) && !empty($participants)) {
                        // Remove any empty values and ensure all are valid
                        $validParticipants = array_filter($participants, function($id) {
                            return !empty($id) && is_numeric($id);
                        });
                        
                        if (!empty($validParticipants)) {
                            $participantIds = implode(',', $validParticipants);
                        }
                    }

                    // Log for debugging
                    \Log::info("Creating meeting {$index}", [
                        'title' => $meetingTitle,
                        'date' => $meetingDate,
                        'time' => $validatedData['meeting_time'][$index],
                        'participants_raw' => $participants,
                        'participants_processed' => $participantIds
                    ]);

                    EmployeeItinerariesMeeting::create([
                        'employee_itinerary_id' => $onboardingItinerary->id,
                        'meeting_title' => $meetingTitle,
                        'meeting_date' => $meetingDate,
                        'meeting_time' => $validatedData['meeting_time'][$index],
                        'meeting_link' => $validatedData['meeting_link'][$index],
                        'meeting_participant_ids' => $participantIds, // This should now have comma-separated IDs
                    ]);
                }
            }

            DB::commit();

            // Send notifications
            $this->sendOnboardingNotifications($onboardingItinerary);

            return response()->json([
                'success' => true,
                'message' => 'Onboarding itinerary created successfully!',
                'data' => [
                    'id' => $onboardingItinerary->id,
                    'employee_name' => $employee->full_name,
                    'arrival_date' => $validatedData['arrival_date'],
                ]
            ], 201);

        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Itinerary creation failed: '.$e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to create itinerary. Please try again.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Audit M6 H11: map seaplane / speedboat / domestic_flight / international_flight to this
     * organization's resort_transportations ids by option name (ids differ per organization).
     * An unmatched type maps to 0, which no posted id equals, so its fields stay optional.
     */
    private function transportOptionIds(): array
    {
        $ids = array_fill_keys(array_keys(config('settings.ReverseTransportations')), 0);
        foreach (\DB::table('resort_transportations')->where('resort_id', $this->resort->resort_id)->get(['id', 'transportation_option']) as $opt) {
            $key = str_replace(' ', '_', strtolower(trim((string) $opt->transportation_option)));
            if (array_key_exists($key, $ids) && !$ids[$key]) {
                $ids[$key] = (int) $opt->id;
            }
        }
        return $ids;
    }

    private function uploadFile($file, $employee)
    {
        // dd($employee,$file);
        if (!$file) {
            return null;
        }
        // dd( $employee->resort_id, $file, $employee->Emp_id);
        $path = Common::AWSEmployeeFileUpload(
            $employee->resort_id,
            $file,
            $employee->Emp_id
        );

        // Audit M6 M3: a failed upload is an error (the caller rolls back), never a silent null.
        if (empty($path['status']) || empty($path['Chil_file_id'])) {
            throw new \RuntimeException('File upload failed: ' . ($path['msg'] ?? 'unknown error'));
        }
        return $path['Chil_file_id'];
    }

    private function sendOnboardingNotifications($onboardingItinerary, $isUpdate = false)
    {
        try {
            $verb = $isUpdate ? 'updated' : 'created';

            // Notify the main onboarded employee
            $employee = $onboardingItinerary->employee;
            if ($employee && $employee->resortAdmin) {
                $msg = "📢 Your onboarding itinerary has been {$verb}.\n" .
                    "👤 Name: {$employee->resortAdmin->full_name}\n" .
                    "📅 Arrival Date: " . Common::formatDate($onboardingItinerary->arrival_date) . "\n" .
                    "🕒 Arrival Time: " . Common::formatDisplayTime($onboardingItinerary->arrival_time) . "\n";

                Common::notifyEmployees(
                    $this->resort->resort_id,
                    [$employee->id],
                    $isUpdate ? 'Your Onboarding Itinerary was Updated' : 'Your Onboarding Itinerary is Ready',
                    $msg,
                    'People',
                    $onboardingItinerary->id
                );
            }

            // Notify pickup assigned employee
            $pickupEmployee = Employee::where('resort_id', $this->resort->resort_id)->find($onboardingItinerary->pickup_employee_id);
            if ($pickupEmployee && $pickupEmployee->resortAdmin) {
                $msg = "🚐 The onboarding itinerary for your pickup assignment has been {$verb}.\n" .
                    "👤 Employee: {$employee->resortAdmin->full_name}\n" .
                    "📅 Arrival Date: " . Common::formatDate($onboardingItinerary->arrival_date) . "\n" .
                    "🕒 Arrival Time: " . Common::formatDisplayTime($onboardingItinerary->arrival_time) . "\n";

                Common::notifyEmployees(
                    $this->resort->resort_id,
                    [$pickupEmployee->id],
                    $isUpdate ? 'Pickup Assignment Updated' : 'Pickup Assignment Notification',
                    $msg,
                    'People',
                    $onboardingItinerary->id
                );
            }

            // Notify medical accompany employee
            $medicalEmployee = Employee::where('resort_id', $this->resort->resort_id)->find($onboardingItinerary->accompany_medical_employee_id);
            if ($medicalEmployee && $medicalEmployee->resortAdmin) {
                $msg = "🏥 The onboarding itinerary for your medical accompaniment assignment has been {$verb}.\n" .
                    "👤 Employee: {$employee->resortAdmin->full_name}\n" .
                    "📅 Arrival Date: " . Common::formatDate($onboardingItinerary->arrival_date) . "\n" .
                    "🕒 Arrival Time: " . Common::formatDisplayTime($onboardingItinerary->arrival_time) . "\n";

                Common::notifyEmployees(
                    $this->resort->resort_id,
                    [$medicalEmployee->id],
                    $isUpdate ? 'Medical Accompaniment Assignment Updated' : 'Medical Accompaniment Assignment',
                    $msg,
                    'People',
                    $onboardingItinerary->id
                );
            }

            // Notify meeting participants (from comma-separated string)
            $meetings = $onboardingItinerary->meetings;
            foreach ($meetings as $meeting) {
                $participantIds = explode(',', $meeting->meeting_participant_ids); // assuming participants are stored as comma-separated IDs

                foreach ($participantIds as $participantId) {
                    $participant = Employee::find($participantId);
                    if ($participant && $participant->resortAdmin) {
                        $msg = ($isUpdate ? "📅 A meeting you are invited to has been updated.\n" : "📅 You are invited to a meeting.\n") .
                            "📝 Title: {$meeting->meeting_title}\n" .
                            "📆 Date: " . Common::formatDate($meeting->meeting_date) . "\n" .
                            "⏰ Time: " . Common::formatDisplayTime($meeting->meeting_time) . "\n" .
                            "🔗 Link: {$meeting->meeting_link}";

                        Common::notifyEmployees(
                    $this->resort->resort_id,
                    [$participant->id],
                    $isUpdate ? 'Onboarding Meeting Updated' : 'Onboarding Meeting Invitation',
                    $msg,
                    'People',
                    $onboardingItinerary->id
                );
                    }
                }
            }

        } catch (\Exception $e) {
            \Log::error('Failed to send onboarding notifications: ' . $e->getMessage());
        }
    }

    /**
     * Get file URL for display
     */
    public function getFileUrl($filePath)
    {
        if (!$filePath) {
            return null;
        }

        return asset('storage/' . $filePath);
    }

    public function checkMeetingConflicts(Request $request)
    {
        $request->validate([
            'participant_ids' => 'required|array',
            'participant_ids.*' => Rule::exists('employees', 'id')->where('resort_id', $this->resort->resort_id),
            'meeting_date' => 'required|date_format:Y-m-d',
            'meeting_time' => 'required|date_format:H:i',
            'current_meeting_id' => 'nullable|exists:employee_itineraries_meetings,id'
        ]);

        $conflicts = [];
        $meetingDate = $request->meeting_date;
        $meetingTime = $request->meeting_time;

        foreach ($request->participant_ids as $participantId) {
            // Was unscoped — since employee ids are global, submitting
            // another resort's employee id as a participant could return
            // that resort's meeting title/time as a "conflict." Grouped the
            // OR into one clause so meeting_date/meeting_time apply to both
            // branches, and required each branch's itinerary to belong to
            // the caller's resort.
            $query = EmployeeItinerariesMeeting::where(function ($outer) use ($participantId) {
                    $outer->whereHas('itinerary', function($q) use ($participantId) {
                            $q->where('resort_id', $this->resort->resort_id)
                              ->where(function ($qq) use ($participantId) {
                                  $qq->where('pickup_employee_id', $participantId)
                                     ->orWhere('accompany_medical_employee_id', $participantId);
                              });
                        })
                        ->orWhere(function ($q) use ($participantId) {
                            $q->whereRaw("FIND_IN_SET(?, meeting_participant_ids)", [$participantId])
                              ->whereHas('itinerary', function ($iq) {
                                  $iq->where('resort_id', $this->resort->resort_id);
                              });
                        });
                })
                ->where('meeting_date', $meetingDate)
                ->where('meeting_time', $meetingTime);

            // Exclude current meeting if editing
            if ($request->current_meeting_id) {
                $query->where('id', '!=', $request->current_meeting_id);
            }

            $existingMeetings = $query->get();

            foreach ($existingMeetings as $meeting) {
                $conflicts[] = [
                    'employee_id' => $participantId,
                    'employee_name' => Employee::where('id', $participantId)->where('resort_id', $this->resort->resort_id)->first()->full_name ?? 'Unknown',
                    'date' => $meeting->meeting_date,
                    'time' => $meeting->meeting_time,
                    'existing_meeting' => $meeting->meeting_title,
                    'itinerary_id' => $meeting->employee_itinerary_id
                ];
            }
        }

        return response()->json([
            'has_conflicts' => !empty($conflicts),
            'conflicts' => $conflicts
        ]);
    }

    public function itiernaries(Request $request)
    {
        
        $page_title = 'Onboarding Itineraries List';

        if ($request->ajax()) {
            $query = EmployeeItineraries::with(['meetings', 'employee.resortAdmin'])
                ->where('resort_id', $this->resort->resort_id);

            if ($request['searchTerm']&& !empty($request['searchTerm'])) {
                $search = $request['searchTerm'];
                $query->whereHas('employee.resortAdmin', function ($q) use ($search) {
                    $q->where('first_name', 'like', '%' . $search . '%')
                        ->orWhere('last_name', 'like', '%' . $search . '%')
                        ->orWhere(DB::raw('CONCAT(first_name, " ", last_name)'), 'like', '%' . $search . '%')
                        ->orWhere('Emp_id', 'like', '%' . $search . '%');
                });
            }
            
            $itineraries = $query->get();

                $edit_class = '';
                $delete_class = '';

                if(Common::checkRouteWisePermission('people.onboarding.itinerary.list',config('settings.resort_permissions.edit')) == false){
                    $edit_class = 'd-none';
                }
                if(Common::checkRouteWisePermission('people.onboarding.itinerary.list',config('settings.resort_permissions.delete')) == false){
                    $delete_class = 'd-none';
                }


                return datatables()->of($itineraries)
                ->addColumn('employee_name', function ($row) {
                    $image = Common::getResortUserPicture($row->employee->resortAdmin->id ?? null);
                    $name = $row->employee->resortAdmin->full_name ?? 'Unknown';

                    return '<div class="tableUser-block">
                                <div class="img-circle"><img src="' . $image . '" alt="user"></div>
                                <span class="userApplicants-btn">' . e($name) . '</span>
                            </div>';
                })
                ->addColumn('arrival_date', function ($row) {
                    return Common::formatDate($row->arrival_date);
                })
                ->addColumn('arrival_time', function ($row) {
                    return Common::formatDisplayTime($row->arrival_time);
                })
                ->addColumn('action', function ($row) use ($edit_class, $delete_class) {
                    $id = base64_encode($row->id);
                    $editimg = asset('resorts_assets/images/edit.svg');
                    $deleteimg = asset('resorts_assets/images/trash-red.svg');
                    $viewUrl = route('people.onboarding.itinerary.viewDetails', $id);
                    $editUrl = route('people.onboarding.itinerary.edit', $id);
                    return '<a href="' . $viewUrl . '" class="edit-row-btn"><i class="fa fa-eye"></i></a>
                            <a href="'.$editUrl.'" class="edit-row-btn '.$edit_class.'"><img src="' . $editimg . '" alt="Edit"></a>
                            <a href="#" class="delete-row-btn '.$delete_class.'" data-id="' . $id . '"><img src="' . $deleteimg . '" alt="Delete"></a>';
                })
                ->rawColumns(['action', 'employee_name'])
                ->make(true);
        }

        return view('resorts.people.onboarding.onboarding-list', compact('page_title'));
    }

    public function viewItineraryDetails($id)
    {
        if(Common::checkRouteWisePermission('people.onboarding.itinerary.list',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized action.');
        }
        try {

            // Decode ID if it’s base64-encoded
            $decodedId = base64_decode($id);

            // Fetch itinerary with relationships
            $itinerary = EmployeeItineraries::with(['employee.resortAdmin', 'meetings','template','pickupemployee.resortAdmin', 'accompanyMedicalEmployee.resortAdmin'])
                ->where('resort_id', $this->resort->resort_id)
                ->findOrFail($decodedId);
            // dd($itinerary);

            $page_title = 'View Itinerary Details';
            // W4: track, readiness before credentials, team, roommates, do's & don'ts, pickup chat.
            $pack = $itinerary->employee ? \App\Services\OnboardingService::pack($itinerary->employee) : null;

            return view('resorts.people.onboarding.itinerary-details', compact('itinerary', 'page_title', 'pack'));
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Unable to find itinerary.');
        }
    }

    /** Client CR 4: an HR manager verifies the hire's onboarding and confirms — the login details go out now. */
    public function verifyCredentials(Request $request)
    {
        $verifier = $this->resort->GetEmployee ?? null;
        if (!Common::isHrManager($verifier)) {
            return response()->json(['success' => false, 'message' => 'Only an HR manager can verify and confirm login details.'], 403);
        }
        $employee = Employee::with('resortAdmin')->where('resort_id', $this->resort->resort_id)->find((int) $request->employee_id);
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Employee not found.'], 404);
        }
        $result = \App\Services\OnboardingService::verifyAndRelease($employee, $verifier, $this->resort->resort);
        return response()->json(['success' => $result['ok'], 'message' => $result['message']]);
    }

    public function editItinerary($id)
    {
        if(Common::checkRouteWisePermission('people.onboarding.itinerary.list',config('settings.resort_permissions.edit')) == false){
            $edit_class = 'd-none';
        }
        try {
            // Decode ID if it’s base64-encoded
            $decodedId = base64_decode($id);
            $resort_id = $this->resort->resort_id;
            $employees = Employee::with(['resortAdmin', 'department', 'position'])
            ->where('resort_id', $resort_id)->where('status','Active')
            ->where('rank', 6)
            ->get();
            $participants = Employee::with(['resortAdmin', 'department', 'position'])
            ->where('resort_id', $resort_id)->where('status','Active')
            ->whereIn('rank', [1, 2, 3, 8])
            ->get();
            // Fetch itinerary with relationships
            $itinerary = EmployeeItineraries::with(['employee.resortAdmin', 'meetings','template','pickupemployee.resortAdmin', 'accompanyMedicalEmployee.resortAdmin'])
                ->where('resort_id', $this->resort->resort_id)
                ->findOrFail($decodedId);
            $entry_pass_file = null;
            $flight_ticket_file = null;
            $domestic_flight_ticket = null;
            if (!empty($itinerary->entry_pass_file)) {
                $entry_pass_file = Common::GetAWSFile($itinerary->entry_pass_file, $itinerary->resort_id);
            }
            if (!empty($itinerary->flight_ticket_file)) {
                $flight_ticket_file = Common::GetAWSFile($itinerary->flight_ticket_file, $itinerary->resort_id);
            }
            if (!empty($itinerary->domestic_flight_ticket)) {
                $domestic_flight_ticket = Common::GetAWSFile($itinerary->domestic_flight_ticket, $itinerary->resort_id);
            }
            $transportations = ResortTransportation::where('resort_id', $resort_id)
            ->whereNotIn('transportation_option', ['International Flight'])
            ->pluck('transportation_option', 'id')
            ->toArray();

            $page_title = 'Edit Itinerary';

            return view('resorts.people.onboarding.itinerary-edit', compact('itinerary', 'page_title','employees','participants','entry_pass_file','flight_ticket_file','domestic_flight_ticket','transportations'));
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Unable to find itinerary.');
        }
    }

    public function updateItinerary(Request $request, $id)
    {
        // Audit run-3 §5: onboarding (and turning an applicant into an employee) is HR's.
        if (!(\App\Helpers\Common::canManageEmployeeRecords())) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        try {
            // Was unscoped — same cross-tenant itinerary-write gap as
            // storeItinerary.
            $employee = Employee::where('id', $request->input('employee_id'))
                ->where('resort_id', $this->resort->resort_id)
                ->first();

            if (!$employee) {
                return response()->json([
                    'success' => false,
                    'message' => 'Employee not found.',
                ], 404);
            }

            // Custom validation for participants structure
            $request->validate([
                'participants' => 'required|array',
                'participants.*' => 'required|array|min:1',
                'participants.*.*' => ['required', Rule::exists('employees', 'id')->where('resort_id', $this->resort->resort_id)],
            ], [
                'participants.required' => 'Meeting participants are required.',
                'participants.*.required' => 'Each meeting must have participants.',
                'participants.*.min' => 'Each meeting must have at least one participant.',
                'participants.*.*.exists' => 'One or more selected participants do not exist.',
            ]);

            $transportIds = $this->transportOptionIds();   // audit M6 H11

            // Main validation rules
            $validatedData = $request->validate([
                'greeting_message' => 'required|string|max:500',
                'resort_transportaion_id' => ['required', Rule::exists('resort_transportations', 'id')->where('resort_id', $this->resort->resort_id)],
                
                // Arrival details (always required)
                'arrival_date' => ['required', 'date_format:Y-m-d', function ($attribute, $value, $fail) use ($employee) {
                    try {
                        $arrivalDate = Carbon::createFromFormat('Y-m-d', $value);
                        if ($arrivalDate->gte(Carbon::parse($employee->joining_date))) {
                            $fail('Arrival date must be before the joining date (' . 
                                Carbon::parse($employee->joining_date)->format('Y-m-d') . ').');
                        }
                    } catch (\Exception $e) {
                        $fail('Invalid arrival date format. Please use YYYY-MM-DD format.');
                    }
                }],
                'arrival_time' => 'required',

                // Domestic flight details (conditionally required)
                'domestic_flight_date' => [
                    'nullable', 
                    'date_format:Y-m-d', 
                    function ($attribute, $value, $fail) use ($employee, $request, $transportIds) {
                        if ($request->input('resort_transportaion_id') == $transportIds['domestic_flight'] && empty($value)) {
                            $fail('Domestic flight date is required for this transportation type.');
                            return;
                        }
                        
                        if (!empty($value)) {
                            try {
                                $date = Carbon::createFromFormat('Y-m-d', $value);
                                if ($date->gte(Carbon::parse($employee->joining_date))) {
                                    $fail('Domestic flight date must be before joining date.');
                                }
                            } catch (\Exception $e) {
                                $fail('Invalid domestic flight date format.');
                            }
                        }
                    }
                ],
                'domestic_departure_time' => 'nullable|required_if:resort_transportaion_id,'.$transportIds['domestic_flight'],
                'domestic_arrival_time' => 'nullable|required_if:resort_transportaion_id,'.$transportIds['domestic_flight'],

                // Speedboat details (conditionally required)
                'speedboat_date' => [
                    'nullable', 
                    'date_format:Y-m-d', 
                    function ($attribute, $value, $fail) use ($employee, $request, $transportIds) {
                        if ($request->input('resort_transportaion_id') == $transportIds['speedboat'] && empty($value)) {
                            $fail('Speedboat date is required for this transportation type.');
                            return;
                        }
                        
                        if (!empty($value)) {
                            try {
                                $date = Carbon::createFromFormat('Y-m-d', $value);
                                if ($date->gte(Carbon::parse($employee->joining_date))) {
                                    $fail('Speedboat date must be before joining date.');
                                }
                            } catch (\Exception $e) {
                                $fail('Invalid speedboat date format.');
                            }
                        }
                    }
                ],
                'speedboat_name' => 'nullable|string|max:255|required_if:resort_transportaion_id,'.$transportIds['speedboat'],
                'speedboat_departure_time' => 'nullable|required_if:resort_transportaion_id,'.$transportIds['speedboat'],
                'speedboat_arrival_time' => 'nullable|required_if:resort_transportaion_id,'.$transportIds['speedboat'],
                'captain_number' => 'nullable|string|max:255|required_if:resort_transportaion_id,'.$transportIds['speedboat'],
                'location' => 'nullable|string|max:255|required_if:resort_transportaion_id,'.$transportIds['speedboat'],

                // Seaplane details (conditionally required)
                'seaplane_date' => [
                    'nullable',
                    'date_format:Y-m-d',
                    function ($attribute, $value, $fail) use ($employee, $request, $transportIds) {
                        if ($request->input('resort_transportaion_id') == $transportIds['seaplane'] && empty($value)) {
                            $fail('Seaplane date is required for this transportation type.');
                            return;
                        }
                        
                        if (!empty($value)) {
                            try {
                                $date = Carbon::createFromFormat('Y-m-d', $value);
                                if ($date->gte(Carbon::parse($employee->joining_date))) {
                                    $fail('Seaplane date must be before joining date.');
                                }
                            } catch (\Exception $e) {
                                $fail('Invalid seaplane date format.');
                            }
                        }
                    }
                ],
                'seaplane_departure_time' => 'nullable|required_if:resort_transportaion_id,'.$transportIds['seaplane'],
                'seaplane_arrival_time' => 'nullable|required_if:resort_transportaion_id,'.$transportIds['seaplane'],

                // Hotel details — hotel_id field is hidden on the form, so it is
                // no longer a required input; the rest stay required.
                'hotel_id' => 'nullable|string|max:255',
                'hotel_name' => 'required|string|max:255',
                'hotel_contact_no' => 'required|string|max:20',
                'booking_reference' => 'required|string|max:255',
                'hotel_address' => 'required|string|max:1000',

                // Medical details (always required)
                'medical_date' => [
                    'required', 
                    'date_format:Y-m-d', 
                    function ($attribute, $value, $fail) use ($employee) {                        
                        try {
                            $date = Carbon::createFromFormat('Y-m-d', $value);
                            if ($date->gte(Carbon::parse($employee->joining_date))) {
                                $fail('Medical date must be before joining date.');
                            }
                        } catch (\Exception $e) {
                            $fail('Invalid medical date format.');
                        }
                    }
                ],
                'medical_center_name' => 'required|string|max:255',
                'medical_center_contact_no' => 'required|string|max:20',
                'medical_type' => 'required|string|max:255',
                'medical_time' => 'required|string|max:255',
                'approx_time' => 'required',

                // Employee assignments (always required)
                // R11-L8: escorts must be this resort's employees.
                'pickup_employee_id' => ['required', Rule::exists('employees', 'id')->where('resort_id', $this->resort->resort_id)],
                'accompany_medical_employee_id' => ['required', Rule::exists('employees', 'id')->where('resort_id', $this->resort->resort_id)],

                // Files (conditionally required)
                'entry_pass_file' => 'sometimes|file|mimes:pdf',
                'flight_ticket_file' => 'sometimes|file|mimes:pdf',
                'pickup_chat_link' => 'nullable|url:http,https|max:500',
                // A ticket already on file counts; only a missing one must be uploaded.
                'domestic_flight_ticket' => 'nullable|file|mimes:pdf' . (EmployeeItineraries::where('resort_id', $this->resort->resort_id)->whereKey($id)->value('domestic_flight_ticket') ? '' : '|required_if:resort_transportaion_id,'.$transportIds['domestic_flight']),

                // Meetings
                'meeting_date.*' => ['required', 'date_format:Y-m-d'],
                'meeting_title.*' => 'required|string|max:255',
                'meeting_time.*' => 'required',
                'meeting_link.*' => 'required|string|max:500',
            ]);

            DB::beginTransaction();
            
            // Find the itinerary — was unscoped, cross-tenant write of
            // hotel/medical/pickup/escort/files.
            $itinerary = EmployeeItineraries::where('resort_id', $this->resort->resort_id)->findOrFail($id);

            // Handle file uploads - only if new files are provided
            $entryPassFile = $request->hasFile('entry_pass_file') 
                ? $this->handleFileUpload($request, 'entry_pass_file', $itinerary->entry_pass_file)
                : $itinerary->entry_pass_file;
                
            $flightTicketFile = $request->hasFile('flight_ticket_file') 
                ? $this->handleFileUpload($request, 'flight_ticket_file', $itinerary->flight_ticket_file)
                : $itinerary->flight_ticket_file;
                
            $domesticFlightTicket = $request->hasFile('domestic_flight_ticket') 
                ? $this->handleFileUpload($request, 'domestic_flight_ticket', $itinerary->domestic_flight_ticket)
                : $itinerary->domestic_flight_ticket;

            // Update itinerary
            $updateData = [
                'greeting_message' => $request->greeting_message,
                'arrival_date' => $request->arrival_date,
                'arrival_time' => $request->arrival_time,
                'resort_transportation_id' => $request->resort_transportaion_id,
                'hotel_id' => $request->hotel_id,
                'hotel_name' => $request->hotel_name,
                'hotel_contact_no' => $request->hotel_contact_no,
                'booking_reference' => $request->booking_reference,
                'hotel_address' => $request->hotel_address,
                'medical_center_name' => $request->medical_center_name,
                'medical_center_contact_no' => $request->medical_center_contact_no,
                'medical_type' => $request->medical_type,
                'medical_date' => $request->medical_date,
                'medical_time' => $request->medical_time,
                'approx_time' => $request->approx_time,
                'pickup_employee_id' => $request->pickup_employee_id,
                'accompany_medical_employee_id' => $request->accompany_medical_employee_id,
                'entry_pass_file' => $entryPassFile,
                'flight_ticket_file' => $flightTicketFile,
            ];
            if ($request->has('pickup_chat_link')) {
                $updateData['pickup_chat_link'] = $request->pickup_chat_link ?: null;
            }

            // Add transportation-specific fields
            $transportationType = $request->resort_transportaion_id;
            
            if ($transportationType == $transportIds['domestic_flight']) {
                $updateData['domestic_flight_date'] = $request->domestic_flight_date;
                $updateData['domestic_departure_time'] = $request->domestic_departure_time;
                $updateData['domestic_arrival_time'] = $request->domestic_arrival_time;
                $updateData['domestic_flight_ticket'] = $domesticFlightTicket;
            } 
            elseif ($transportationType == $transportIds['speedboat']) {
                $updateData['speedboat_name'] = $request->speedboat_name;
                $updateData['captain_number'] = $request->captain_number;
                $updateData['location'] = $request->location;
                $updateData['speedboat_date'] = $request->speedboat_date;
                $updateData['speedboat_departure_time'] = $request->speedboat_departure_time;
                $updateData['speedboat_arrival_time'] = $request->speedboat_arrival_time;
            }
            elseif ($transportationType == $transportIds['seaplane']) {
                $updateData['seaplane_date'] = $request->seaplane_date;
                $updateData['seaplane_departure_time'] = $request->seaplane_departure_time;
                $updateData['seaplane_arrival_time'] = $request->seaplane_arrival_time;
            }

            $itinerary->update($updateData);

            // Handle meetings
            $this->handleMeetings($request, $itinerary);

            DB::commit();

            // Send notifications — publishing already notifies via
            // sendOnboardingNotifications(); editing after publication didn't.
            $this->sendOnboardingNotifications($itinerary, true);

            return response()->json([
                'success' => true,
                'message' => 'Itinerary updated successfully!'
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'An error occurred: ' . $e->getMessage(),
                'trace' => $e->getTraceAsString() // Only for debugging, remove in production
            ], 500);
        }
    }

    // Helper method to get file icon based on extension
    private function getFileIcon($filename)
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        
        switch ($extension) {
            case 'pdf':
                return 'fas fa-file-pdf text-danger';
            case 'doc':
            case 'docx':
                return 'fas fa-file-word text-primary';
            case 'jpg':
            case 'jpeg':
            case 'png':
                return 'fas fa-file-image text-success';
            default:
                return 'fas fa-file text-secondary';
        }
    }

    private function handleFileUpload($request, $fieldName, $currentFile)
    {
        if ($request->hasFile($fieldName)) {
            // Delete old file if exists
            if ($currentFile && Storage::exists($currentFile)) {
                Storage::delete($currentFile);
            }
            // Store new file
            return $request->file($fieldName)->store('itinerary_files');
        }
        return $currentFile;
    }

    private function handleMeetings($request, $itinerary)
    {
        // Handle deleted meetings — was Meeting::whereIn() (undefined class,
        // always crashed) with no itinerary scope; both fixed by scoping
        // through the itinerary's own relation.
        if ($request->has('deleted_meetings')) {
            $itinerary->meetings()->whereIn('id', $request->deleted_meetings)->delete();
        }

        // Update or create meetings
        if ($request->has('meeting_title')) {
            foreach ($request->meeting_title as $index => $title) {
                $meetingData = [
                    'title' => $title,
                    'meeting_date' => $request->meeting_date[$index],
                    'meeting_time' => $request->meeting_time[$index],
                    'meeting_link' => $request->meeting_link[$index],
                    'meeting_participant_ids' => implode(',', $request->participants[$index]),
                ];

                if (!empty($request->meeting_id[$index])) {
                    // Update existing meeting — was EmployeeItinerariesMeeting::find()
                    // with no check the meeting belongs to this itinerary, letting
                    // another resort's onboarding meeting be overwritten.
                    $meeting = $itinerary->meetings()->whereKey($request->meeting_id[$index])->first();
                    if ($meeting) {
                        $meeting->update($meetingData);
                    }
                } else {
                    // Create new meeting
                    $itinerary->meetings()->create($meetingData);
                }
            }
        }
    }
}
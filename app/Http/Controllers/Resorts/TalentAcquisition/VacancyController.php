<?php
namespace App\Http\Controllers\Resorts\TalentAcquisition;

use Illuminate\Validation\Rule;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Auth;
use App\Models\ResortDivision;
use App\Models\ResortDepartment;
use App\Models\ResortSection;
use App\Models\ResortPosition;
use App\Models\Resort;
use App\Models\ResortAdmin;
use App\Models\Employee;
use App\Models\Vacancies;
use App\Models\ApplicationLink;
use App\Models\JobAdvertisement;
use App\Models\ApplicantInterViewDetails;
use App\Models\Compliance;
use Validator;
use DB;
use Schema;
use App\Models\TAnotificationChild;
use App\Models\TAnotificationParent;
use App\Models\ServiceProvider;
use App\Models\PositionMonthlyData;
use App\Models\ManningResponse;
use App\Models\StoreManningResponseParent;
use App\Models\StoreManningResponseChild;
use App\Models\ResortBudgetCost;
use App\Models\TaEmailTemplate;
use App\Events\ResortNotificationEvent;
use App\Helpers\Common;
use App\Services\Policy\PolicyResolver;
use Carbon\Carbon;
use URL;
use Barryvdh\DomPDF\Facade\Pdf;

class VacancyController extends Controller
{
    public $resort;
    protected $type;

    public function __construct()
    {
        $this->type = config('settings.Notifications');

        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;
    }

    // Every in-app link to "View Vacancies" (dashboard cards, sidebar) goes
    // to GetViewVacancies()'s hrAllBacancies view, which already has real
    // department/position/search filtering wired through GridViewData().
    // This route was a separate, never-linked page still rendering static
    // mock rows — delegate to the real one instead of maintaining two.
    public function index()
    {
        return $this->GetViewVacancies();
    }

    public function create()
    {

        try {
            $page_title = 'Add New Vacancy';
            $resort= Auth::guard('resort-admin')->user();
            $resort_id =$resort->resort_id;
            $id = Auth::guard('resort-admin')->user()->id;
            $position_id = $resort->GetEmployee->Position_id;
            $Dept_id = $resort->GetEmployee->Dept_id;
            $emp_details = Employee::where('Admin_Parent_id',$id)->get();
            $department_details = ResortDepartment::where('id',$emp_details[0]->Dept_id)->get();
            $resort_divisions = ResortDivision::where('id',$department_details[0]->division_id)->get();
            $resort_sections = ResortSection::where('dept_id',$Dept_id)->get();
            $sectionName = isset($resort_sections[0]) ? $resort_sections[0]->name : '';
            $sectionId = isset($resort_sections[0]) ? $resort_sections[0]->id : '';
            // Form opens on Permanent by default; the employee_type change
            // handler reloads this list via getPositionsByVacancyType() when
            // the user picks Casual/Agency or Trainee/Intern.
            $resort_positions = ResortPosition::where('dept_id',$Dept_id)->permanent()->get();

            // Get budgeted position IDs and available slots per position
            $budgetedPositionIds = [];
            $positionAvailableSlots = [];
            $currentYear = \Carbon\Carbon::now()->year;
            $currentMonth = \Carbon\Carbon::now()->month;
            $manningresponse = ManningResponse::where('resort_id', $resort_id)
                ->where('dept_id', $Dept_id)
                ->where('year', $currentYear)
                ->where('budget_process_status', 'Approved')
                ->first();
            if ($manningresponse) {
                $budgetedPositionIds = PositionMonthlyData::where('manning_response_id', $manningresponse->id)
                    ->select('position_id')
                    ->groupBy('position_id')
                    ->havingRaw('MAX(vacantcount) > 0')
                    ->pluck('position_id')
                    ->toArray();

                // Calculate available slots per position (vacant - active vacancies)
                $positionMonthlyData = PositionMonthlyData::where('manning_response_id', $manningresponse->id)
                    ->where('month', $currentMonth)
                    ->get();
                foreach ($positionMonthlyData as $pmd) {
                    $existingVacancies = Vacancies::where('Resort_id', $resort_id)
                        ->where('position', $pmd->position_id)
                        ->whereNotIn('status', ['Closed', 'Cancelled', 'Draft'])
                        ->sum('Total_position_required') ?? 0;
                    $positionAvailableSlots[$pmd->position_id] = max(0, ($pmd->vacantcount ?? 0) - $existingVacancies);
                }
            }

            // Get department employees for replacement dropdown
            $departmentEmployees = DB::table('employees')
                ->join('resort_admins', 'employees.Admin_Parent_id', '=', 'resort_admins.id')
                ->leftJoin('resort_positions', 'employees.Position_id', '=', 'resort_positions.id')
                ->where('employees.resort_id', $resort_id)
                ->where('employees.Dept_id', $Dept_id)
                ->where('employees.status', 'Active')
                ->select(
                    'employees.id',
                    'resort_admins.first_name',
                    'resort_admins.last_name',
                    'resort_positions.position_title'
                )
                ->orderBy('resort_admins.first_name')
                ->get();

            // Was unscoped — every resort's service providers showed up in
            // every other resort's Add Vacancy dropdown.
            $serviceProviders = ServiceProvider::where('resort_id', $resort_id)->orderBy('name')->get();
            // Define the rank values for SUP, HOD, MGR, EXCOM, GM from settings config
            $targetRanks = [
                array_search('SUP', config('settings.Position_Rank')),
                array_search('HOD', config('settings.Position_Rank')),
                array_search('MGR', config('settings.Position_Rank')),
                array_search('EXCOM', config('settings.Position_Rank')),
                array_search('GM', config('settings.Position_Rank'))
            ];
            // Query for employees in the same resort with target ranks
            // SUP and HOD are restricted to same department; MGR, EXCOM, GM shown from any department
            $deptRanks = [
                array_search('SUP', config('settings.Position_Rank')),
                array_search('HOD', config('settings.Position_Rank')),
            ];
            $reportingEmployees = DB::table('employees')
                ->join('resort_admins', 'employees.Admin_Parent_id', '=', 'resort_admins.id')
                ->where('employees.resort_id', $resort_id)
                ->where('employees.status', 'Active')
                ->whereIn('employees.rank', $targetRanks)
                ->where(function ($query) use ($Dept_id, $deptRanks) {
                    $query->whereIn('employees.rank', $deptRanks)
                          ->where('employees.Dept_id', $Dept_id)
                          ->orWhereNotIn('employees.rank', $deptRanks);
                })
                ->select(
                    'employees.*',
                    'resort_admins.first_name as first_name',
                    'resort_admins.last_name as last_name',
                    'resort_admins.email as admin_email'
                )
                ->get();

            // dd($reportingEmployees);
            return view('resorts.talentacquisition.vacancies.create', compact('page_title','position_id', 'Dept_id', 'emp_details', 'department_details','resort_positions','budgetedPositionIds','positionAvailableSlots','departmentEmployees','resort_divisions','resort_sections','sectionName','sectionId','reportingEmployees','serviceProviders'));
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return back()->with('error', 'Error loading vacancy creation page.');
        }
    }

    /**
     * Vacant slots left for a position this month: approved headcount minus
     * whatever's already tied up by other active (non closed/cancelled/
     * draft) vacancies for it. Same calc getVacancyStatus() already does
     * for its live status widget — reused here so store()/update() gate on
     * the identical number the form shows the user, instead of a second,
     * possibly-drifting copy of the same math.
     */
    private function computeAvailableSlots($manningresponse, $positionId, $resort_id)
    {
        $currentMonth = Carbon::now()->month;
        $positionData = PositionMonthlyData::where('position_id', $positionId)
            ->where('month', $currentMonth)
            ->where('manning_response_id', $manningresponse->id)
            ->first();
        $vacantCount = $positionData->vacantcount ?? 0;

        $existingVacancies = Vacancies::where('Resort_id', $resort_id)
            ->where('position', $positionId)
            ->whereNotIn('status', ['Closed', 'Cancelled', 'Draft'])
            ->sum('Total_position_required') ?? 0;

        return max(0, $vacantCount - $existingVacancies);
    }

    /**
     * Audit W2-2: saving a vacancy needs the Vacancies page tick (same one that shows "New Hire"), a department of
     * this resort the user may act for (own department unless full data access) and a position of that department.
     * Returns [refusal|null, position].
     */
    private function vacancyGuard(string $permission, $deptId, $positionId): array
    {
        if (Common::checkRouteWisePermission('resort.vacancies.FreshApplicant', config('settings.resort_permissions.' . $permission)) == false) {
            return [response()->json(['success' => false, 'msg' => 'Unauthorized action.', 'message' => 'Unauthorized action.'], 403), null];
        }
        $resortId = $this->resort->resort_id;
        $scoped = Common::getScopedDepartmentIds();
        $deptOk = ResortDepartment::where('id', $deptId)->where('resort_id', $resortId)->exists()
            && (!is_array($scoped) || in_array((int) $deptId, $scoped, true));
        $position = $deptOk
            ? ResortPosition::where('id', $positionId)->where('resort_id', $resortId)->where('dept_id', $deptId)->first()
            : null;
        if (!$position) {
            return [response()->json(['success' => false, 'msg' => 'Pick a department and a position of that department.', 'message' => 'Pick a department and a position of that department.'], 422), null];
        }
        return [null, $position];
    }

    /** TA audit M4: the employee types the Add/Edit Vacancy form offers. */
    private const EMPLOYEE_TYPES = ['Permanant', 'Casual/Agency', 'Trainee / Intern', 'Replacement', 'Temporary / Project'];

    /**
     * TA audit H3: the manning budget row of this position (one of its employees in the approved budget), not the
     * department's first row. Same lookup getVacancyStatus() shows on the form.
     */
    private function positionManningRow($manningresponse, $positionId, $resort_id, string $manningCategory)
    {
        $smrParent = $manningresponse ? StoreManningResponseParent::where('Budget_id', $manningresponse->id)->first() : null;
        if (!$smrParent) {
            return null;
        }
        $positionEmpIds = Employee::where('resort_id', $resort_id)
            ->where('Position_id', $positionId)
            ->whereIn('employment_type', Common::manningCategoryEmploymentTypes($manningCategory))
            ->pluck('id')
            ->toArray();
        return StoreManningResponseChild::where('Parent_SMRP_id', $smrParent->id)->whereIn('Emp_id', $positionEmpIds)->first();
    }

    /**
     * TA audit M6: minimum-wage alert on the salary this vacancy carries (proposed, else the position's budgeted
     * salary; budget figures are USD), against the organization's policy amount, raised once per vacancy.
     */
    private function minimumWageCheck(Vacancies $vacancy, $notify_person): void
    {
        $offered = (float) $vacancy->propsed_salary > 0 ? (float) $vacancy->propsed_salary : (float) $vacancy->budgeted_salary;
        if (!$notify_person || $offered <= 0) {
            return;
        }
        $minWage = $vacancy->amount_unit === 'MVR'
            ? PolicyResolver::get('compliance.min_wage_mvr', null, null, $this->resort->resort_id)
            : PolicyResolver::get('compliance.min_wage_usd', null, null, $this->resort->resort_id);
        if (!$minWage || $offered >= (float) $minWage) {
            return;
        }
        $title = $vacancy->Getposition->position_title ?? 'position';
        $description = "Vacancy {$title} (#{$vacancy->id}) has a salary of {$vacancy->amount_unit} " . number_format($offered, 2) . ' below the minimum wage.';
        $compliance = Compliance::firstOrCreate(
            [
                'resort_id' => $this->resort->resort_id,
                'module_name' => 'Talent Acquisition',
                'compliance_breached_name' => 'Minimum Wage',
                'description' => $description,
            ],
            ['employee_id' => $this->resort->GetEmployee->id, 'reported_on' => Carbon::now(), 'status' => 'Breached']
        );
        if ($compliance->wasRecentlyCreated) {
            event(new ResortNotificationEvent(Common::nofitication(
                $this->resort->resort_id, 10, 'Talent Acquisition (Minimum Wage)', $description, 0, $notify_person->id, 'Telent Acquisition (Minimum Wage)'
            )));
        }
    }

    public function store(Request $request)
    {

        // Inactive gets the same treatment as Draft — saved silently, no
        // compliance checks/approval chain/HR notification, resumable later.
        $isDraft = in_array($request->input('status'), ['Draft', 'Inactive'], true);

        $validatedData = $request->validate([
            // TA audit H2 (rule 2): Closed / Cancelled only through their own buttons, never typed in.
            'status' => 'required|string|in:Draft,Inactive,Active',
            'budgeted' => 'required|string',
            'dept_id' => 'required|integer',
            'position' => 'required|string|max:255',
            // TA audit H10: the reporting manager is an employee of this organization.
            'reporting_to' => ['nullable', 'integer', Rule::exists('employees', 'id')->where('resort_id', Auth::guard('resort-admin')->user()->resort_id)],
            'division_id' => 'nullable|integer',
            'section_id' => 'nullable|integer',
            // TA audit M4: a known employee type and at least one position.
            'employee_type' => 'nullable|string|in:' . implode(',', self::EMPLOYEE_TYPES),
            'Total_position_required' => 'required|integer|min:1',
            // TA audit L2: a real d/m/Y start date, today or later (a draft may leave it empty).
            'required_starting_date' => 'nullable|required_unless:status,Draft,Inactive|date_format:d/m/Y|after_or_equal:today',
            'new_service_provider' => 'nullable|string|max:255',
            'service_provider' => 'nullable|string|max:255',
            'salary' => 'nullable|numeric',
            'food' => 'nullable|string|max:255',
            'accommodation' => 'nullable|string|max:255',
            'transportation' => 'nullable|string|max:255',
            'budget_salary' => 'nullable|numeric',
            'proposed_salary' => 'nullable|numeric',
            'budgeted_accommodation' => 'nullable|numeric',
            'allowance' => 'nullable|numeric',
            'service_charge' => 'nullable|string|in:YES,NO',
            'uniform' => 'nullable|string|in:YES,NO',
            'medical' => 'nullable|numeric',
            'insurance' => 'nullable|numeric',
            'pension' => 'nullable|numeric',
            'recruitement' => 'nullable|array',
            'employee_name' => 'nullable|string|max:255',
            'duration' => 'nullable|string|max:255',
            'amount_unit'=> 'nullable|string|in:MVR,USD',
            'is_required_local' => 'required|string|in:Yes,No',
            'justification' => 'nullable|string|max:2000',
            'is_replacement' => 'nullable|boolean',
            'replacement_employee_id' => 'nullable|integer|exists:employees,id',
        ]);
        $resort = Auth::guard('resort-admin')->user();
        $resort_id = $resort->resort_id;
        [$deny, $vacancyPosition] = $this->vacancyGuard('create', $validatedData['dept_id'], $validatedData['position']);
        if ($deny) {
            return $deny;
        }
        $recruitment = !empty($validatedData['recruitement']) ? implode(",", $validatedData['recruitement']) : '';
            if (!empty($validatedData['new_service_provider'])) 
            {
                $serviceProvider = ServiceProvider::firstOrCreate(['name' => $validatedData['new_service_provider'],'resort_id' => $resort_id]);
                $validatedData['service_provider'] = $serviceProvider->name;
            }
            elseif (!empty($validatedData['service_provider'])) 
            {
                $serviceProvider = ServiceProvider::where('name', $validatedData['service_provider'])->where('resort_id', $resort_id)->first();
            } 
            else
            {
                $serviceProvider = null;
            }

            // Check for duplicate (skip for drafts)
            if (!$isDraft) {
                $duplicate = Vacancies::where('Resort_id', $resort_id)
                    ->where('department', $validatedData['dept_id'])
                    ->where('position', $validatedData['position'])
                    ->where('employee_type', $validatedData['employee_type'])
                    ->where('service_provider_name', $serviceProvider ? $serviceProvider->name : null)
                    ->whereDate('required_starting_date', Carbon::createFromFormat('d/m/Y', $request['required_starting_date'])->format('Y-m-d'))
                    ->exists();

                if ($duplicate)
                {
                    return response()->json([
                                                'success' => false,
                                                'msg' => 'Duplicate vacancy found with the same position, department, and service provider.',
                                            ]);
                }
            }
            // Auto-populate budget fields from manning data
            $currentYear = Carbon::now()->year;
            $dept_id = $validatedData['dept_id'];
            $positionId = $validatedData['position'];
            // Which manning budget pool this vacancy draws from — a Casual/
            // Agency or Trainee/Intern vacancy must validate against that
            // category's own manning_responses row, not always Permanent's.
            $manningCategory = Common::manningCategoryForVacancy($validatedData['employee_type'] ?? 'Permanant');

            $manningresponse = ManningResponse::where('resort_id', $resort_id)
                ->where('year', $currentYear)
                ->where('dept_id', $dept_id)
                ->where('employment_type', $manningCategory)
                ->where('budget_process_status', 'Approved')
                ->first();

            // A Draft/Inactive save is allowed through with no approved budget
            // yet (same "not final" treatment the duplicate-check above
            // already gives drafts) — only a real submission needs an
            // Approved manning budget to exist for this dept/year at all.
            if (!$isDraft && !$manningresponse) {
                return response()->json([
                    'success' => false,
                    'msg' => 'Manning budget for this department has not been approved yet for this year. A vacancy cannot be created until the budget is approved.',
                ]);
            }

            // Casual/Intern-only: a genuine replacement for someone leaving
            // doesn't consume NEW approved headcount — the departing
            // person's seat is what's being filled — so it must be
            // validated (a real current Casual/Intern employee in this
            // exact position, not just a trusted checkbox) and then
            // short-circuit PAST the over-budget comparison below
            // entirely, rather than computing it and overriding the
            // result after.
            $isReplacement = false;
            $replacementEmployeeId = null;
            if (!empty($validatedData['is_replacement']) && in_array($manningCategory, ['Casual', 'Intern'], true)) {
                $replacementEmployeeId = $validatedData['replacement_employee_id'] ?? null;
                $validReplacement = $replacementEmployeeId && Employee::where('id', $replacementEmployeeId)
                    ->where('resort_id', $resort_id)
                    ->where('Position_id', $positionId)
                    ->whereIn('employment_type', Common::manningCategoryEmploymentTypes($manningCategory))
                    ->exists();
                if (!$validReplacement) {
                    return response()->json([
                        'success' => false,
                        'msg' => 'Select a current Casual/Intern employee in this position to record this as a replacement.',
                    ]);
                }
                $isReplacement = true;
            }

            // Approved budget exists, but the requested count itself may
            // still exceed what's actually vacant — previously purely
            // informational (the form just showed an "Out of Budget"
            // warning and let the request through with no reason captured).
            // Now requires a justification, and the vacancy is held at
            // out_of_budget_status='Pending' for Finance/GM review instead
            // of silently proceeding as if it were within budget.
            $outOfBudgetStatus = null;
            $justification = null;
            if (!$isDraft && $manningresponse && !$isReplacement) {
                $availableSlots = $this->computeAvailableSlots($manningresponse, $positionId, $resort_id);
                $requestedCount = (int) $validatedData['Total_position_required'];
                if ($requestedCount > $availableSlots) {
                    if (empty($validatedData['justification'])) {
                        return response()->json([
                            'success' => false,
                            'msg' => 'This request exceeds the approved headcount for this position (' . $availableSlots . ' available). Please provide a justification to submit it for Finance/GM review.',
                        ]);
                    }
                    $justification = $validatedData['justification'];
                    $outOfBudgetStatus = 'Pending';
                }
            }

            $budgeted_salary = 0;
            $proposed_salary = 0;
            $budgetCosts = ['pension' => 0, 'allowance' => 0, 'medical' => 0, 'accommodation' => 0, 'insurance' => 0];
            $hasServiceCharge = 'NO';
            $hasUniform = 'NO';
            $amountUnit = 'USD';   // TA audit M6: the manning budget salary is stored in USD (was labelled MVR)

            if ($manningresponse) {
                $manning_data = $this->positionManningRow($manningresponse, $positionId, $resort_id, $manningCategory);   // TA audit H3

                $budgeted_salary = $manning_data ? $manning_data->Current_Basic_salary : 0;
                $proposed_salary = $manning_data ? $manning_data->Proposed_Basic_salary : 0;

                // Get cost items from resort budget costs
                $searchPatterns = [
                    'pension' => '%pension%',
                    'allowance' => '%allowance%',
                    'medical' => 'medical%',
                    'accommodation' => ['%accomodation%', '%accommodation%'],
                    'insurance' => '%insurance%'
                ];

                foreach ($searchPatterns as $key => $pattern) {
                    $query = ResortBudgetCost::where('resort_id', $resort_id);
                    if (is_array($pattern)) {
                        $query->where(function($q) use ($pattern) {
                            foreach ($pattern as $subPattern) {
                                $q->orWhere('particulars', 'LIKE', $subPattern);
                            }
                        });
                    } else {
                        $query->where('particulars', 'LIKE', $pattern);
                    }
                    $costData = $query->first();
                    if ($costData) {
                        $amount = $costData->amount;
                        $unit = $costData->amount_unit;
                        $budgetCosts[$key] = ($unit === '%') ? ($amount / 100) * $budgeted_salary : $amount;
                    }
                }

                // Check if service charge exists in budget costs
                $serviceChargeCost = ResortBudgetCost::where('resort_id', $resort_id)
                    ->where('particulars', 'LIKE', '%service charge%')
                    ->first();
                if ($serviceChargeCost && $serviceChargeCost->amount > 0) {
                    $hasServiceCharge = 'YES';
                }

                // Check if uniform exists in budget costs
                $uniformCost = ResortBudgetCost::where('resort_id', $resort_id)
                    ->where('particulars', 'LIKE', '%uniform%')
                    ->first();
                if ($uniformCost && $uniformCost->amount > 0) {
                    $hasUniform = 'YES';
                }
            }

            // TA audit M11: the vacancy, its approval chain and compliance rows are saved together or not at all.
            DB::beginTransaction();
            try {
            // Save vacancy
            $vacancy = new Vacancies();
            $vacancy->Resort_id = $resort_id;
            $vacancy->budgeted = $validatedData['budgeted'];
            $vacancy->department = $validatedData['dept_id'];
            $vacancy->required_starting_date = !empty($request['required_starting_date']) ? Carbon::createFromFormat('d/m/Y', $request['required_starting_date'])->format('Y-m-d') : Carbon::now()->format('Y-m-d');
            $vacancy->position = $validatedData['position'];
            $vacancy->reporting_to = $validatedData['reporting_to'];
            $vacancy->rank = $vacancyPosition->Rank; // the position's rank, never a posted one (W2-2)
            $vacancy->division = $validatedData['division_id'];
            $vacancy->section = $validatedData['section_id'] ?? null;
            $vacancy->employee_type = $validatedData['employee_type'];
            $vacancy->duration = $validatedData['duration'] ?? null;
            $vacancy->Total_position_required = $validatedData['Total_position_required'];
            $vacancy->service_provider_name = $serviceProvider ? $serviceProvider->name : null;
            $vacancy->salary = $budgeted_salary;
            $vacancy->food = $validatedData['food'] ?? null;
            $vacancy->accomodation = $budgetCosts['accommodation'];
            $vacancy->transportation = $validatedData['transportation'] ?? null;
            $vacancy->employee = $validatedData['employee_name'] ?? null;
            $vacancy->budgeted_salary = $budgeted_salary;
            $vacancy->budgeted_accomodation = $budgetCosts['accommodation'];
            $vacancy->service_charge = $hasServiceCharge;
            $vacancy->propsed_salary = $proposed_salary;
            $vacancy->allowance = $budgetCosts['allowance'];
            $vacancy->uniform = $hasUniform;
            $vacancy->medical = $budgetCosts['medical'];
            $vacancy->insurance = $budgetCosts['insurance'];
            $vacancy->pension = $budgetCosts['pension'];
            $vacancy->recruitment = $recruitment;
            $vacancy->status = $validatedData['status'];
            $vacancy->amount_unit = $amountUnit;
            $vacancy->is_required_local = $request->is_required_local;
            $vacancy->justification = $justification;
            $vacancy->out_of_budget_status = $outOfBudgetStatus;
            $vacancy->is_replacement = $isReplacement;
            $vacancy->replacement_employee_id = $replacementEmployeeId;
            $vacancy->save();

            if ($outOfBudgetStatus === 'Pending') {
                try {
                    Common::notifyEmployees(
                        $resort_id,
                        Common::getResortHrEmployeeIds($resort_id),
                        'Out-of-Budget Vacancy Needs Review',
                        'A vacancy request exceeds the approved headcount and needs justification review.',
                        'WorkForce Planning',
                        $vacancy->id
                    );
                } catch (\Exception $notifErr) {
                    \Log::warning('Out-of-budget vacancy notify failed: ' . $notifErr->getMessage());
                }
            }

            // Skip notifications, compliance checks, and approval flow for Draft
            if (!$isDraft) {
                // Raw rank='3' excludes any resort whose actual HR employee(s)
                // aren't literally rank 3 (e.g. an HR-department employee
                // ranked HOD/EXCOM) — same bug class as the hiring-request
                // notification below. getResortHrEmployeeIds() matches both
                // rank=3 and HR-department rank 1/2, same as the dashboard.
                $notifyPersonId = Common::getResortHrEmployeeIds($this->resort->resort_id)[0] ?? null;
                $notify_person = $notifyPersonId ? Employee::find($notifyPersonId) : null;
                $this->minimumWageCheck($vacancy, $notify_person);   // TA audit M6

                $position = ResortPosition::find($vacancy->position);

                if($notify_person && $position && $position->is_reserved == 'Yes' && $vacancy->is_required_local == 'No') {
                        event(new ResortNotificationEvent(Common::nofitication(
                            $this->resort->resort_id,
                            10,
                            'Talent Acquisition (Reserved Position For Local Candidates)',
                            "Vacancy {$vacancy->Getposition->position_title} is a reserved position for local candidates.",
                            0,
                            $notify_person->id,
                            'Telent Acquisition (Reserved Position For Local Candidates)'
                        )));

                        event(new ResortNotificationEvent(Common::nofitication(
                            $this->resort->resort_id,
                            10,
                            'Talent Acquisition (Reserved Position For Local Candidates)',
                            "Vacancy {$vacancy->Getposition->position_title} is a reserved position for local candidates.",
                            0,
                            $this->resort->GetEmployee->id,
                            'Telent Acquisition (Reserved Position For Local Candidates)'
                        )));


                      $compli =  Compliance::Create([
                            'resort_id' => $this->resort->resort_id,
                            'employee_id' => $this->resort->GetEmployee->id,
                            'module_name' => 'Talent Acquisition',
                            'compliance_breached_name' => 'Reserved Position ',
                            'description' =>"Vacancy {$vacancy->Getposition->position_title} is a reserved position for local candidates.",
                            'reported_on' => Carbon::now(),
                            'status' => 'Breached'
                        ]);
                }

                // Save notifications
                    $t1 = TAnotificationParent::create([
                        'Resort_id' => $resort_id,
                        'V_id' => $vacancy->id,
                    ]);


                     $FainalKey = Common::TaFinalApproval($resort_id);
                    $position_rank = config('settings.final_rank');


                    // Build the FULL chain from HR up to and including this
                    // resort's configured final-approval rank (3=HR, 7=Finance,
                    // or 8=GM). The old `<` + hardcoded {"3":"HR","8":"GM"}
                    // union always force-added a GM row and never added Finance
                    // itself — so a resort configured with Finance(7) as final
                    // approval got {HR, GM} instead of {HR, Finance}, silently
                    // skipping the Finance approval stage entirely for every
                    // vacancy (e.g. the Electrician request never got a
                    // Finance notification row, so it never appeared in
                    // Finance's "Hire Requests Pending Your Approval" queue).
                    $CycleOfRequest = array_filter($position_rank, function ($value, $key) use ($FainalKey) {
                        return (int) $key <= (int) $FainalKey;
                    }, ARRAY_FILTER_USE_BOTH);

                    foreach ($CycleOfRequest as $key => $value) {
                        TAnotificationChild::create([
                            'Parent_ta_id' => $t1->id,
                            'status' => 'Active',
                            'Approved_By' =>  $key,
                        ]);
                    }

                // Send push notification (non-blocking)
                try {
                    $msg = 'HOD Created new hiring request';
                    $title = ' Hiring Request';
                    $ModuleName = "Talent Acquisition  ";
                    // FindResortHR() only matches HR-dept employees ranked 1/2 —
                    // this resort's dashboard (TalentAcquisitionDashboardController::
                    // hr_dashboard()) treats rank=3 OR HR-department as "HR" for
                    // exactly this hiring-request queue, so FindResortHR() silently
                    // excluded rank-3 HR employees and this notification never fired
                    // for them. getResortHrEmployeeIds() matches both.
                    $hrIds = Common::getResortHrEmployeeIds($this->resort->resort_id);
                    foreach ($hrIds as $hr_id) {
                        event(new ResortNotificationEvent(Common::nofitication(
                            $this->resort->resort_id,
                            $this->type[6],
                            // Copy-pasted from an unrelated Investigation
                            // Meeting notification template — this is a
                            // hiring-request alert, the title should say so.
                            'Hiring Request',
                            $msg,
                            0,
                            $hr_id,
                            $ModuleName
                        )));
                    }

                    if (!empty($hrIds)) {
                        // ResortNotificationEvent above only broadcasts over
                        // Pusher for the web bell icon (ShouldBroadcast, no
                        // persistence, no push) — it never reached the
                        // mobile app. This is the actual mobile push HR was
                        // missing when a HOD submits a new hiring request.
                        Common::sendMobileNotification(
                            $this->resort->resort_id,
                            1,
                            null,
                            null,
                            $title,
                            $msg,
                            'Talent Acquisition (Hiring Request)',
                            $hrIds,
                            $vacancy->id,
                            false,
                            'talent-acquisition-hiring-request'
                        );
                    }
                } catch (\Exception $e) {
                    \Log::warning('Vacancy notification failed: ' . $e->getMessage());
                }
            }

            DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();
                \Log::error('Error adding vacancy', [
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'message' => $e->getMessage(),
                ]);
                return response()->json(['success' => false, 'msg' => 'The vacancy could not be saved. Please try again.']);
            }

            return response()->json([
                'success' => true,
                'msg' => $validatedData['status'] === 'Draft' ? 'Vacancy saved as draft.'
                    : ($validatedData['status'] === 'Inactive' ? 'Vacancy saved. Switch it to Active and resubmit when you\'re ready to send it for approval.'
                    : 'Vacancy added successfully.'),
            ]);
    }
    public function edit($id)
    {
        try {
            $page_title = 'Edit Vacancy';
            $resort = Auth::guard('resort-admin')->user();
            $resort_id = $resort->resort_id;
            $Dept_id = $resort->GetEmployee->Dept_id;

            // Inactive is a not-yet-submitted state too, same as Draft —
            // resumable through this same edit/resubmit flow.
            $vacancy = Vacancies::where('id', $id)
                ->where('Resort_id', $resort_id)
                ->whereIn('status', ['Draft', 'Inactive'])
                ->firstOrFail();

            $emp_details = Employee::where('Admin_Parent_id', $resort->id)->get();
            $department_details = ResortDepartment::where('id', $emp_details[0]->Dept_id)->get();
            $resort_divisions = ResortDivision::where('id', $department_details[0]->division_id)->get();
            $resort_sections = ResortSection::where('dept_id', $Dept_id)->get();
            $sectionName = isset($resort_sections[0]) ? $resort_sections[0]->name : '';
            $sectionId = isset($resort_sections[0]) ? $resort_sections[0]->id : '';
            // Scoped to whichever category this draft vacancy already is —
            // getPositionsByVacancyType() reloads it if the type is changed.
            $resort_positions = ResortPosition::where('dept_id', $Dept_id)
                ->forCategory(Common::manningCategoryForVacancy($vacancy->employee_type ?? 'Permanant'))
                ->get();

            $budgetedPositionIds = [];
            $positionAvailableSlots = [];
            $currentYear = Carbon::now()->year;
            $currentMonth = Carbon::now()->month;
            $manningresponse = ManningResponse::where('resort_id', $resort_id)
                ->where('dept_id', $Dept_id)
                ->where('year', $currentYear)
                ->where('budget_process_status', 'Approved')
                ->first();
            if ($manningresponse) {
                $budgetedPositionIds = PositionMonthlyData::where('manning_response_id', $manningresponse->id)
                    ->select('position_id')
                    ->groupBy('position_id')
                    ->havingRaw('MAX(vacantcount) > 0')
                    ->pluck('position_id')
                    ->toArray();

                $positionMonthlyData = PositionMonthlyData::where('manning_response_id', $manningresponse->id)
                    ->where('month', $currentMonth)
                    ->get();
                foreach ($positionMonthlyData as $pmd) {
                    $existingVacancies = Vacancies::where('Resort_id', $resort_id)
                        ->where('position', $pmd->position_id)
                        ->whereNotIn('status', ['Closed', 'Cancelled', 'Draft'])
                        ->sum('Total_position_required') ?? 0;
                    $positionAvailableSlots[$pmd->position_id] = max(0, ($pmd->vacantcount ?? 0) - $existingVacancies);
                }
            }

            $departmentEmployees = DB::table('employees')
                ->join('resort_admins', 'employees.Admin_Parent_id', '=', 'resort_admins.id')
                ->leftJoin('resort_positions', 'employees.Position_id', '=', 'resort_positions.id')
                ->where('employees.resort_id', $resort_id)
                ->where('employees.Dept_id', $Dept_id)
                ->where('employees.status', 'Active')
                ->select('employees.id', 'resort_admins.first_name', 'resort_admins.last_name', 'resort_positions.position_title')
                ->orderBy('resort_admins.first_name')
                ->get();

            // Was unscoped — every resort's service providers showed up in
            // every other resort's Add Vacancy dropdown.
            $serviceProviders = ServiceProvider::where('resort_id', $resort_id)->orderBy('name')->get();

            $targetRanks = [
                array_search('HOD', config('settings.Position_Rank')),
                array_search('MGR', config('settings.Position_Rank')),
                array_search('GM', config('settings.Position_Rank'))
            ];
            $reportingEmployees = DB::table('employees')
                ->join('resort_admins', 'employees.Admin_Parent_id', '=', 'resort_admins.id')
                ->where('employees.resort_id', $resort_id)
                ->where('employees.status', 'Active')
                ->whereIn('employees.rank', $targetRanks)
                ->where(function ($query) use ($Dept_id) {
                    $query->where('employees.rank', array_search('HOD', config('settings.Position_Rank')))
                          ->where('employees.Dept_id', $Dept_id)
                          ->orWhere('employees.rank', '<>', array_search('HOD', config('settings.Position_Rank')));
                })
                ->select('employees.*', 'resort_admins.first_name as first_name', 'resort_admins.last_name as last_name', 'resort_admins.email as admin_email')
                ->get();

            // Get rank name for the vacancy position
            $rankName = '';
            $positionModel = ResortPosition::find($vacancy->position);
            if ($positionModel) {
                $rankName = config("settings.Position_Rank.{$positionModel->Rank}") ?? '';
            }

            $position_id = $resort->GetEmployee->Position_id;

            return view('resorts.talentacquisition.vacancies.edit', compact(
                'page_title', 'vacancy', 'position_id', 'Dept_id', 'emp_details', 'department_details',
                'resort_positions', 'budgetedPositionIds', 'positionAvailableSlots', 'departmentEmployees', 'resort_divisions',
                'resort_sections', 'sectionName', 'sectionId', 'reportingEmployees', 'serviceProviders', 'rankName'
            ));
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return back()->with('error', 'Error loading draft vacancy.');
        }
    }

    public function update(Request $request, $id)
    {
        // Inactive gets the same treatment as Draft — saved silently, no
        // compliance checks/approval chain/HR notification, resumable later.
        $isDraft = in_array($request->input('status'), ['Draft', 'Inactive'], true);

        $validatedData = $request->validate([
            // TA audit H2 (rule 2): Closed / Cancelled only through their own buttons, never typed in.
            'status' => 'required|string|in:Draft,Inactive,Active',
            'budgeted' => 'required|string',
            'dept_id' => 'required|integer',
            'position' => 'required|string|max:255',
            // TA audit H10: the reporting manager is an employee of this organization.
            'reporting_to' => ['nullable', 'integer', Rule::exists('employees', 'id')->where('resort_id', Auth::guard('resort-admin')->user()->resort_id)],
            'division_id' => 'nullable|integer',
            'section_id' => 'nullable|integer',
            // TA audit M4: a known employee type and at least one position.
            'employee_type' => 'nullable|string|in:' . implode(',', self::EMPLOYEE_TYPES),
            'Total_position_required' => 'required|integer|min:1',
            // TA audit L2: a real d/m/Y start date, today or later (a draft may leave it empty).
            'required_starting_date' => 'nullable|required_unless:status,Draft,Inactive|date_format:d/m/Y|after_or_equal:today',
            'new_service_provider' => 'nullable|string|max:255',
            'service_provider' => 'nullable|string|max:255',
            'salary' => 'nullable|numeric',
            'food' => 'nullable|string|max:255',
            'accommodation' => 'nullable|string|max:255',
            'transportation' => 'nullable|string|max:255',
            'budget_salary' => 'nullable|numeric',
            'proposed_salary' => 'nullable|numeric',
            'budgeted_accommodation' => 'nullable|numeric',
            'allowance' => 'nullable|numeric',
            'service_charge' => 'nullable|string|in:YES,NO',
            'uniform' => 'nullable|string|in:YES,NO',
            'medical' => 'nullable|numeric',
            'insurance' => 'nullable|numeric',
            'pension' => 'nullable|numeric',
            'recruitement' => 'nullable|array',
            'employee_name' => 'nullable|string|max:255',
            'duration' => 'nullable|string|max:255',
            'amount_unit' => 'nullable|string|in:MVR,USD',
            'is_required_local' => 'required|string|in:Yes,No',
            'justification' => 'nullable|string|max:2000',
            'is_replacement' => 'nullable|boolean',
            'replacement_employee_id' => 'nullable|integer|exists:employees,id',
        ]);

        $resort = Auth::guard('resort-admin')->user();
        $resort_id = $resort->resort_id;
        [$deny, $vacancyPosition] = $this->vacancyGuard('edit', $validatedData['dept_id'], $validatedData['position']);
        if ($deny) {
            return $deny;
        }

        // Same not-yet-submitted scope as edit() above — Inactive resumes
        // through this exact route too, not just Draft.
        $vacancy = Vacancies::where('id', $id)
            ->where('Resort_id', $resort_id)
            ->whereIn('status', ['Draft', 'Inactive'])
            ->firstOrFail();

        $recruitment = !empty($validatedData['recruitement']) ? implode(",", $validatedData['recruitement']) : '';

        if (!empty($validatedData['new_service_provider'])) {
            $serviceProvider = ServiceProvider::firstOrCreate(['name' => $validatedData['new_service_provider'], 'resort_id' => $resort_id]);
            $validatedData['service_provider'] = $serviceProvider->name;
        } elseif (!empty($validatedData['service_provider'])) {
            $serviceProvider = ServiceProvider::where('name', $validatedData['service_provider'])->where('resort_id', $resort_id)->first();
        } else {
            $serviceProvider = null;
        }

        // Auto-populate budget fields from manning data
        $currentYear = Carbon::now()->year;
        $dept_id = $validatedData['dept_id'];
        $positionId = $validatedData['position'];
        // Same category resolution as store() — see there for rationale.
        $manningCategory = Common::manningCategoryForVacancy($validatedData['employee_type'] ?? 'Permanant');

        $manningresponse = ManningResponse::where('resort_id', $resort_id)
            ->where('year', $currentYear)
            ->where('dept_id', $dept_id)
            ->where('employment_type', $manningCategory)
            ->where('budget_process_status', 'Approved')
            ->first();

        // Same gate as store() — a Draft/Inactive resume doesn't need an
        // approved budget yet, only actually submitting does.
        if (!$isDraft && !$manningresponse) {
            return response()->json([
                'success' => false,
                'msg' => 'Manning budget for this department has not been approved yet for this year. A vacancy cannot be created until the budget is approved.',
            ]);
        }

        // Same replacement short-circuit as store() — see there for the
        // full rationale.
        $isReplacement = false;
        $replacementEmployeeId = null;
        if (!empty($validatedData['is_replacement']) && in_array($manningCategory, ['Casual', 'Intern'], true)) {
            $replacementEmployeeId = $validatedData['replacement_employee_id'] ?? null;
            $validReplacement = $replacementEmployeeId && Employee::where('id', $replacementEmployeeId)
                ->where('resort_id', $resort_id)
                ->where('Position_id', $positionId)
                ->whereIn('employment_type', Common::manningCategoryEmploymentTypes($manningCategory))
                ->exists();
            if (!$validReplacement) {
                return response()->json([
                    'success' => false,
                    'msg' => 'Select a current Casual/Intern employee in this position to record this as a replacement.',
                ]);
            }
            $isReplacement = true;
        }

        // Same over-budget justification gate as store() — see there for
        // the full rationale.
        $outOfBudgetStatus = null;
        $justification = null;
        if (!$isDraft && $manningresponse && !$isReplacement) {
            $availableSlots = $this->computeAvailableSlots($manningresponse, $positionId, $resort_id);
            $requestedCount = (int) $validatedData['Total_position_required'];
            if ($requestedCount > $availableSlots) {
                if (empty($validatedData['justification'])) {
                    return response()->json([
                        'success' => false,
                        'msg' => 'This request exceeds the approved headcount for this position (' . $availableSlots . ' available). Please provide a justification to submit it for Finance/GM review.',
                    ]);
                }
                $justification = $validatedData['justification'];
                $outOfBudgetStatus = 'Pending';
            }
        }

        $budgeted_salary = 0;
        $proposed_salary = 0;
        $budgetCosts = ['pension' => 0, 'allowance' => 0, 'medical' => 0, 'accommodation' => 0, 'insurance' => 0];
        $hasServiceCharge = 'NO';
        $hasUniform = 'NO';
        $amountUnit = 'USD';   // TA audit M6: the manning budget salary is stored in USD (was labelled MVR)

        if ($manningresponse) {
            $manning_data = $this->positionManningRow($manningresponse, $positionId, $resort_id, $manningCategory);   // TA audit H3
            $budgeted_salary = $manning_data ? $manning_data->Current_Basic_salary : 0;
            $proposed_salary = $manning_data ? $manning_data->Proposed_Basic_salary : 0;

            $searchPatterns = [
                'pension' => '%pension%',
                'allowance' => '%allowance%',
                'medical' => 'medical%',
                'accommodation' => ['%accomodation%', '%accommodation%'],
                'insurance' => '%insurance%'
            ];

            foreach ($searchPatterns as $key => $pattern) {
                $query = ResortBudgetCost::where('resort_id', $resort_id);
                if (is_array($pattern)) {
                    $query->where(function($q) use ($pattern) {
                        foreach ($pattern as $subPattern) {
                            $q->orWhere('particulars', 'LIKE', $subPattern);
                        }
                    });
                } else {
                    $query->where('particulars', 'LIKE', $pattern);
                }
                $costData = $query->first();
                if ($costData) {
                    $amount = $costData->amount;
                    $unit = $costData->amount_unit;
                    $budgetCosts[$key] = ($unit === '%') ? ($amount / 100) * $budgeted_salary : $amount;
                }
            }

            $serviceChargeCost = ResortBudgetCost::where('resort_id', $resort_id)->where('particulars', 'LIKE', '%service charge%')->first();
            if ($serviceChargeCost && $serviceChargeCost->amount > 0) {
                $hasServiceCharge = 'YES';
            }
            $uniformCost = ResortBudgetCost::where('resort_id', $resort_id)->where('particulars', 'LIKE', '%uniform%')->first();
            if ($uniformCost && $uniformCost->amount > 0) {
                $hasUniform = 'YES';
            }
        }

        // TA audit M11: the vacancy, its approval chain and compliance rows are saved together or not at all.
        DB::beginTransaction();
        try {
        // Update vacancy fields
        $vacancy->budgeted = $validatedData['budgeted'];
        $vacancy->department = $validatedData['dept_id'];
        $vacancy->required_starting_date = !empty($request['required_starting_date']) ? Carbon::createFromFormat('d/m/Y', $request['required_starting_date'])->format('Y-m-d') : $vacancy->required_starting_date;
        $vacancy->position = $validatedData['position'];
        $vacancy->reporting_to = $validatedData['reporting_to'];
        $vacancy->rank = $vacancyPosition->Rank; // the position's rank, never a posted one (W2-2)
        $vacancy->division = $validatedData['division_id'];
        $vacancy->section = $validatedData['section_id'] ?? null;
        $vacancy->employee_type = $validatedData['employee_type'];
        $vacancy->duration = $validatedData['duration'] ?? null;
        $vacancy->Total_position_required = $validatedData['Total_position_required'];
        $vacancy->service_provider_name = $serviceProvider ? $serviceProvider->name : null;
        $vacancy->salary = $budgeted_salary;
        $vacancy->food = $validatedData['food'] ?? null;
        $vacancy->accomodation = $budgetCosts['accommodation'];
        $vacancy->transportation = $validatedData['transportation'] ?? null;
        $vacancy->employee = $validatedData['employee_name'] ?? null;
        $vacancy->budgeted_salary = $budgeted_salary;
        $vacancy->budgeted_accomodation = $budgetCosts['accommodation'];
        $vacancy->service_charge = $hasServiceCharge;
        $vacancy->propsed_salary = $proposed_salary;
        $vacancy->allowance = $budgetCosts['allowance'];
        $vacancy->uniform = $hasUniform;
        $vacancy->medical = $budgetCosts['medical'];
        $vacancy->insurance = $budgetCosts['insurance'];
        $vacancy->pension = $budgetCosts['pension'];
        $vacancy->recruitment = $recruitment;
        $vacancy->status = $validatedData['status'];
        $vacancy->amount_unit = $amountUnit;
        $vacancy->is_required_local = $request->is_required_local;
        $vacancy->justification = $justification;
        $vacancy->out_of_budget_status = $outOfBudgetStatus;
        $vacancy->is_replacement = $isReplacement;
        $vacancy->replacement_employee_id = $replacementEmployeeId;
        $vacancy->save();

        if ($outOfBudgetStatus === 'Pending') {
            try {
                Common::notifyEmployees(
                    $resort_id,
                    Common::getResortHrEmployeeIds($resort_id),
                    'Out-of-Budget Vacancy Needs Review',
                    'A vacancy request exceeds the approved headcount and needs justification review.',
                    'WorkForce Planning',
                    $vacancy->id
                );
            } catch (\Exception $notifErr) {
                \Log::warning('Out-of-budget vacancy notify failed: ' . $notifErr->getMessage());
            }
        }

        // If submitted (not draft), run the approval workflow
        if (!$isDraft) {
            // Duplicate check
            $duplicate = Vacancies::where('Resort_id', $resort_id)
                ->where('department', $validatedData['dept_id'])
                ->where('position', $validatedData['position'])
                ->where('employee_type', $validatedData['employee_type'])
                ->where('service_provider_name', $serviceProvider ? $serviceProvider->name : null)
                ->whereDate('required_starting_date', $vacancy->required_starting_date)
                ->where('id', '!=', $vacancy->id)
                ->exists();

            if ($duplicate) {
                // Revert to draft
                $vacancy->status = 'Draft';
                $vacancy->save();
                DB::commit();
                return response()->json([
                    'success' => false,
                    'msg' => 'Duplicate vacancy found with the same position, department, and service provider.',
                ]);
            }

            // Same fix as store(): raw rank='3' excludes HR employees whose
            // actual rank isn't literally 3.
            $notifyPersonId = Common::getResortHrEmployeeIds($this->resort->resort_id)[0] ?? null;
            $notify_person = $notifyPersonId ? Employee::find($notifyPersonId) : null;
            $this->minimumWageCheck($vacancy, $notify_person);   // TA audit M6

            $position = ResortPosition::find($vacancy->position);
            if ($notify_person && $position && $position->is_reserved == 'Yes' && $vacancy->is_required_local == 'No') {
                event(new ResortNotificationEvent(Common::nofitication(
                    $this->resort->resort_id, 10, 'Talent Acquisition (Reserved Position For Local Candidates)',
                    "Vacancy {$vacancy->Getposition->position_title} is a reserved position for local candidates.",
                    0, $notify_person->id, 'Telent Acquisition (Reserved Position For Local Candidates)'
                )));
                event(new ResortNotificationEvent(Common::nofitication(
                    $this->resort->resort_id, 10, 'Talent Acquisition (Reserved Position For Local Candidates)',
                    "Vacancy {$vacancy->Getposition->position_title} is a reserved position for local candidates.",
                    0, $this->resort->GetEmployee->id, 'Telent Acquisition (Reserved Position For Local Candidates)'
                )));
                Compliance::Create([
                    'resort_id' => $this->resort->resort_id,
                    'employee_id' => $this->resort->GetEmployee->id,
                    'module_name' => 'Talent Acquisition',
                    'compliance_breached_name' => 'Reserved Position ',
                    'description' => "Vacancy {$vacancy->Getposition->position_title} is a reserved position for local candidates.",
                    'reported_on' => Carbon::now(),
                    'status' => 'Breached'
                ]);
            }

            // Create notification parent/children for approval workflow
            $t1 = TAnotificationParent::create([
                'Resort_id' => $resort_id,
                'V_id' => $vacancy->id,
            ]);

            // Same fix as store(): build the FULL chain from HR up to and
            // including this resort's configured final-approval rank
            // (3=HR, 7=Finance, or 8=GM). The old `<` + hardcoded
            // {"3":"HR","8":"GM"} union always force-added a GM row and
            // never added Finance itself, so a resort configured with
            // Finance(7) as final approval had Finance silently skipped
            // from the chain every time a vacancy was edited/resubmitted
            // via this method (store() got this fix already; update() did
            // not).
            $FainalKey = Common::TaFinalApproval($resort_id);
            $position_rank = config('settings.final_rank');
            $CycleOfRequest = array_filter($position_rank, function ($value, $key) use ($FainalKey) {
                return (int) $key <= (int) $FainalKey;
            }, ARRAY_FILTER_USE_BOTH);

            foreach ($CycleOfRequest as $key => $value) {
                TAnotificationChild::create([
                    'Parent_ta_id' => $t1->id,
                    'status' => 'Active',
                    'Approved_By' => $key,
                ]);
            }

            // Send push notification
            try {
                $msg = 'HOD Created new hiring request';
                $title = 'Hiring Request';
                $ModuleName = "Talent Acquisition  ";
                // Same fix as store(): FindResortHR() excludes rank-3 HR
                // employees, which is exactly who this resort's dashboard
                // treats as "HR" for this hiring-request queue.
                $hrIds = Common::getResortHrEmployeeIds($this->resort->resort_id);
                foreach ($hrIds as $hr_id) {
                    event(new ResortNotificationEvent(Common::nofitication(
                        $this->resort->resort_id, $this->type[6], 'Hiring Request',
                        $msg, 0, $hr_id, $ModuleName
                    )));
                }

                if (!empty($hrIds)) {
                    // Same gap as store(): the event above only broadcasts
                    // to the web bell icon, never reaches the mobile app.
                    Common::sendMobileNotification(
                        $this->resort->resort_id,
                        1,
                        null,
                        null,
                        $title,
                        $msg,
                        'Talent Acquisition (Hiring Request)',
                        $hrIds,
                        $vacancy->id,
                        false,
                        'talent-acquisition-hiring-request'
                    );
                }
            } catch (\Exception $e) {
                \Log::warning('Vacancy notification failed: ' . $e->getMessage());
            }
        }
        DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error('Error updating vacancy', ['vacancy_id' => $vacancy->id, 'line' => $e->getLine(), 'message' => $e->getMessage()]);
            return response()->json(['success' => false, 'msg' => 'The vacancy could not be saved. Please try again.']);
        }

        return response()->json([
            'success' => true,
            'msg' => $validatedData['status'] === 'Draft' ? 'Draft updated successfully.'
                : ($validatedData['status'] === 'Inactive' ? 'Vacancy saved. Switch it to Active and resubmit when you\'re ready to send it for approval.'
                : 'Vacancy submitted successfully.'),
        ]);
    }

    /**
     * Reloads the Add/Edit Vacancy position dropdown when employee_type
     * changes — same tab-switch-reload pattern §27b used for the manning
     * grid. Without this the dropdown was one static Permanent-dept list,
     * so a Casual/Intern-only position never appeared (or, before the
     * whereNull scoping above, every category appeared mixed together).
     */
    public function getPositionsByVacancyType(Request $request)
    {
        $resort_id = Auth::guard('resort-admin')->user()->resort_id;
        $deptId = $request->query('deptId');
        $employeeType = $request->query('employeeType', 'Permanant');
        $manningCategory = Common::manningCategoryForVacancy($employeeType);

        $positions = ResortPosition::where('resort_id', $resort_id)
            ->where('dept_id', $deptId)
            ->where('status', 'active')
            ->forCategory($manningCategory)
            ->orderBy('position_title')
            ->get(['id', 'position_title', 'code']);

        return response()->json(['success' => true, 'positions' => $positions]);
    }

    public function getRank(Request $request)
    {
        $positionId = $request->query('positionId');
        $position = ResortPosition::where('resort_id', $this->resort->resort_id)->find($positionId);   // TA audit L6

        if ($position) {
            $rankId = $position->Rank; // Assume 'rank' field stores the rank ID
            // WP1 (D1) — a Casual/Intern position's Rank is 0 (no
            // Position_Rank config key), which would otherwise return a
            // blank rank name here instead of a real label.
            $rankName = !empty($position->employee_category)
                ? $position->employee_category
                : (config("settings.Position_Rank.$rankId") ?? null);

            return response()->json(['rank' => $rankName,'rank_id'=> $rankId ]);
        } else {
            return response()->json(['rank' => null]);
        }
    }

    /**
     * Powers the "Is this a replacement?" dropdown — current Casual/Intern
     * employees actually in the requested position, so the selection is
     * real (validated again server-side in store()/update(), never
     * trusted from just this list).
     */
    public function getReplacementCandidates(Request $request)
    {
        $resort_id = Auth::guard('resort-admin')->user()->resort_id;
        $positionId = $request->query('positionId');
        $employeeType = $request->query('employeeType', '');
        $manningCategory = Common::manningCategoryForVacancy($employeeType);

        if (!in_array($manningCategory, ['Casual', 'Intern'], true) || !$positionId) {
            return response()->json(['employees' => []]);
        }

        $employees = Employee::with('resortAdmin:id,first_name,last_name')
            ->where('resort_id', $resort_id)
            ->where('Position_id', $positionId)
            ->where('status', 'Active')
            ->whereIn('employment_type', Common::manningCategoryEmploymentTypes($manningCategory))
            ->get(['id', 'Admin_Parent_id'])
            ->map(fn($e) => [
                'id' => $e->id,
                'name' => trim(($e->resortAdmin->first_name ?? '') . ' ' . ($e->resortAdmin->last_name ?? '')),
            ])
            ->values();

        return response()->json(['employees' => $employees]);
    }

    public function GetViewVacancies()
    {

        if(Common::checkRouteWisePermission('resort.vacancies.FreshApplicant',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized action.');
        }
        $page_title = 'View All Vacancies';
        return view("resorts.talentacquisition.vacancies.hrAllBacancies",compact('page_title'));
    }

    /**
     * §22 — dedicated Casual/Interns submenu. Same list/columns/permission/
     * department-scoping as GetViewVacancies() above (reuses the exact
     * same view and DataTable), just pre-filtered to Casual/Agency and
     * Trainee/Intern via the casual_intern_only flag getAllVacancies()
     * already reads.
     */
    public function CasualInternVacancies()
    {
        if(Common::checkRouteWisePermission('resort.vacancies.FreshApplicant',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized action.');
        }
        $page_title = 'Casual & Intern Vacancies';
        $casualInternOnly = true;
        return view("resorts.talentacquisition.vacancies.hrAllBacancies",compact('page_title','casualInternOnly'));
    }

    /**
     * §23 — options to populate the "Mark as Recruited/Hired" modal for one
     * Casual/Intern vacancy: read-only prefill (department/position/rank/
     * employee type) plus the two pickers the modal needs live data for
     * (reporting manager, vendor). Reporting-manager query mirrors create()
     * above exactly (same SUP/HOD-own-department, MGR/EXCOM/GM-any-department
     * rule), scoped to the vacancy's own department instead of the logged-in
     * admin's.
     */
    public function getRecruitFormOptions($id)
    {
        $vacancy = Vacancies::with(['Getdepartment', 'Getposition'])
            ->where('Resort_id', $this->resort->resort_id)
            ->findOrFail($id);

        if (!in_array($vacancy->employee_type, ['Casual/Agency', 'Trainee / Intern'], true)) {
            return response()->json(['success' => false, 'message' => 'Not a Casual/Intern vacancy.'], 422);
        }
        if (!Common::approvedVacancyPlacement($this->resort->resort_id, $vacancy->id)) {
            return response()->json(['success' => false, 'message' => 'This vacancy has not completed its approval chain yet.'], 422);
        }

        $targetRanks = [
            array_search('SUP', config('settings.Position_Rank')),
            array_search('HOD', config('settings.Position_Rank')),
            array_search('MGR', config('settings.Position_Rank')),
            array_search('EXCOM', config('settings.Position_Rank')),
            array_search('GM', config('settings.Position_Rank')),
        ];
        $deptRanks = [
            array_search('SUP', config('settings.Position_Rank')),
            array_search('HOD', config('settings.Position_Rank')),
        ];
        $reportingEmployees = DB::table('employees')
            ->join('resort_admins', 'employees.Admin_Parent_id', '=', 'resort_admins.id')
            ->where('employees.resort_id', $this->resort->resort_id)
            ->where('employees.status', 'Active')
            ->whereIn('employees.rank', $targetRanks)
            ->where(function ($query) use ($vacancy, $deptRanks) {
                $query->whereIn('employees.rank', $deptRanks)
                      ->where('employees.Dept_id', $vacancy->department)
                      ->orWhereNotIn('employees.rank', $deptRanks);
            })
            ->select('employees.id', 'resort_admins.first_name', 'resort_admins.last_name')
            ->get();

        $serviceProviders = ServiceProvider::where('resort_id', $this->resort->resort_id)
            ->orderBy('name')->pluck('name');

        return response()->json([
            'success' => true,
            'vacancy' => [
                'id' => $vacancy->id,
                'department_name' => $vacancy->Getdepartment->name ?? '',
                'position_title' => $vacancy->Getposition->position_title ?? '',
                'employee_type' => $vacancy->employee_type,
                'is_intern' => $vacancy->employee_type === 'Trainee / Intern',
                'reporting_to' => $vacancy->reporting_to,
                'service_provider_name' => $vacancy->service_provider_name,
            ],
            'reporting_managers' => $reportingEmployees,
            'service_providers' => $serviceProviders,
        ]);
    }

    /**
     * §23 — creates the Employee (+ login-less ResortAdmin identity record,
     * since employees.Admin_Parent_id is how every name display in this app
     * resolves an employee's name) for a Casual/Intern vacancy, the same way
     * OfflineInterviewController::convertToEmployee() does for the offline-
     * interview hiring path. No email/password is collected or set here —
     * this hire gets no portal login, matching §24's "visibility only"
     * scope for Casual/Intern staff.
     *
     * No separate "close vacancy" step: filled-vs-vacant counts everywhere
     * already read live off employees.Dept_id + employment_type (the §13
     * category-scoping fix), so this Employee row alone is what moves a
     * position from vacant to filled.
     */
    public function markAsRecruited(Request $request, $id)
    {
        // Audit run-3 §5: marking recruited creates the employee and their login — HR's.
        if (!(\App\Helpers\Common::canManageEmployeeRecords())) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        $vacancy = Vacancies::where('Resort_id', $this->resort->resort_id)->findOrFail($id);

        if (!in_array($vacancy->employee_type, ['Casual/Agency', 'Trainee / Intern'], true)) {
            return response()->json(['success' => false, 'message' => 'Not a Casual/Intern vacancy.'], 422);
        }
        // Verify-3 M3: the same approved-chain rule as every other hire path (all stages, any parent of this
        // vacancy), department/position from the vacancy's position in this resort, and an HR position only by the
        // HR head / master admin.
        $placement = Common::approvedVacancyPlacement($this->resort->resort_id, $vacancy->id);
        if (!$placement) {
            return response()->json(['success' => false, 'message' => 'This vacancy has not completed its approval chain yet.'], 422);
        }
        if (!Common::canAssignToPosition($placement['position'])) {
            return response()->json(['success' => false, 'message' => 'Only the HR head or the master admin can hire into an HR position.'], 403);
        }
        // W2-B round 4: never into a Closed vacancy or beyond its headcount.
        if ($why = Common::vacancyHireBlockReason($this->resort->resort_id, $vacancy->id)) {
            return response()->json(['success' => false, 'message' => $why], 422);
        }

        $isIntern = $vacancy->employee_type === 'Trainee / Intern';

        $validated = $request->validate([
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'passport_number' => 'required|string|max:255',
            'nationality' => 'required|string|max:255',
            'reporting_to' => ['required', 'integer', Rule::exists('employees', 'id')->where('resort_id', $this->resort->resort_id)],   // audit run-3 §5
            'college_institute_name' => $isIntern ? 'required|string|max:255' : 'nullable|string|max:255',
            'service_provider' => 'nullable|string|max:255',
            'new_service_provider' => 'nullable|string|max:255',
        ]);

        $limitError = Common::employeeLimitError($this->resort->resort_id);
        if ($limitError) {
            return response()->json(['success' => false, 'message' => $limitError], 422);
        }

        $serviceProviderName = null;
        if (!empty($validated['new_service_provider'])) {
            ServiceProvider::firstOrCreate([
                'name' => $validated['new_service_provider'],
                'resort_id' => $this->resort->resort_id,
            ]);
            $serviceProviderName = $validated['new_service_provider'];
        } elseif (!empty($validated['service_provider'])) {
            $serviceProviderName = $validated['service_provider'];
        }

        DB::beginTransaction();
        try {
            $resortAdmin = ResortAdmin::create([
                'resort_id' => $this->resort->resort_id,
                'first_name' => $validated['first_name'],
                'last_name' => $validated['last_name'],
                'is_employee' => 1,
                'status' => 'active',
            ]);

            // Same enum mapping OfflineInterviewController::convertToEmployee()
            // uses — must stay consistent with Common::manningCategoryForVacancy().
            $employmentType = $isIntern ? 'Internship' : 'Casual';

            $employee = Employee::create([
                'resort_id' => $this->resort->resort_id,
                'Emp_id' => Common::nextEmployeeId($this->resort->resort_id),
                'Admin_Parent_id' => $resortAdmin->id,
                'Dept_id' => $placement['dept_id'],
                'Position_id' => $placement['position']->id,
                'division_id' => DB::table('resort_departments')->where('id', $placement['dept_id'])->value('division_id') ?: ($vacancy->division ?: 0),
                'Section_id' => $vacancy->section ?: null,
                'reporting_to' => $validated['reporting_to'],
                // WP1 (D1) — forced 0 regardless of what's stored on the
                // vacancy row (a vacancy created before this fix could
                // still carry a stale non-zero rank); main_rank explicitly
                // set too rather than left null, so nothing downstream
                // needs to treat "null" as a second Casual/Intern sentinel.
                'rank' => 0,
                'main_rank' => 0,
                'is_employee' => 1,
                'status' => 'Onboarding',
                'employment_type' => $employmentType,
                'passport_number' => $validated['passport_number'],
                'nationality' => $validated['nationality'],
                'college_institute_name' => $isIntern ? $validated['college_institute_name'] : null,
                'service_provider_name' => $serviceProviderName,
                // WP3 (D3) — this whole method only ever hires Casual/
                // Intern (guarded at the top of the method). Their one
                // salary source is the Casual Payment Model screen, not a
                // value copied from the vacancy at hire time — leave unset
                // (0/null) rather than seed a stale figure nothing reads.
                'vacancy_id' => $vacancy->id,
            ]);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error('markAsRecruited failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Could not create the employee record.'], 500);
        }

        return response()->json(['success' => true, 'employee_id' => $employee->id]);
    }

    public function getAllVacancies()
    {

        $config = config('settings.Position_Rank');
        $employee = $this->resort->GetEmployee;
        $rank = $employee->rank;
        // A Finance/HR-department HOD or EXCOM (raw rank 1/2) is a real
        // approver in this workflow, not a plain department HOD — same
        // effectiveRank promotion hr_dashboard()/hod_dashboard() already
        // apply. Without it, this View All page always took the
        // own-department-only branch below for them, hiding every other
        // department's pending-Finance/HR request (the actual thing a
        // Finance/HR approver needs to see and act on here).
        $rank = (int) $rank;
        if (!in_array($rank, [3, 7, 8], true)) {
            // Verify-3 M5: Finance by the department rule only (not the position title or a name substring).
            if (Common::isFinanceDepartment($employee->Dept_id ?? null)) {
                $rank = 7;
            } elseif (Common::isHRDepartment($employee->Dept_id)) {
                $rank = 3;
            }
        }
        if(in_array($rank, [1, 2]))
        {
            $query = Vacancies::with(['Getdepartment','Getposition',
                'TAnotificationParent.TAnotificationChildren'])
                ->where('Resort_id', $this->resort->resort_id)
                ->where('status', 'Active');

            // EXCOM (rank 1) was unconditionally given all-department access
            // here, but Common::hasFullDataAccess() only grants EXCOM that
            // when they're in the HR department — an EXCOM in any other
            // department (e.g. Engineering) should be scoped to their own
            // department same as a HOD, which this let slip through.
            $scopedDeptIds = Common::getScopedDepartmentIds();
            if (is_array($scopedDeptIds)) {
                $query->whereIn('department', $scopedDeptIds);
            }

            $Vacancies = $query->latest('created_at')
                ->get()
                ->map(function ($vacancy) use ($config) {
                    $vacancy->Position = $vacancy->Getposition->position_title ?? '';
                    $vacancy->Department = $vacancy->Getdepartment->name ?? '';
                    $vacancy->NoOfVacnacy = $vacancy->Total_position_required;
                    $vacancy->Required = Common::formatDate($vacancy->required_starting_date);
                    $vacancy->Budget = $vacancy->budgeted;
                    $vacancy->EmployeeType = $vacancy->employee_type;
                    $reportTo = \App\Models\Employee::find($vacancy->reporting_to);
                    $admin = $reportTo ? \App\Models\ResortAdmin::find($reportTo->Admin_Parent_id) : null;
                    $vacancy->ReportingTo = $admin ? $admin->first_name . '  ' . $admin->last_name : '';
                    $vacancy->rank_name = $config[$reportTo->rank ?? ''] ?? 'Unknown Rank';

                    // Compute approval status
                    $excomSt = $hodSt = $hrSt = $finSt = $gmSt = null;
                    if($vacancy->TAnotificationParent->isNotEmpty()) {
                        foreach ($vacancy->TAnotificationParent->first()->TAnotificationChildren as $ch) {
                            if ($ch->Approved_By == 1) $excomSt = $ch->status;
                            elseif ($ch->Approved_By == 2) $hodSt = $ch->status;
                            elseif ($ch->Approved_By == 3) $hrSt = $ch->status;
                            elseif ($ch->Approved_By == 7) $finSt = $ch->status;
                            elseif ($ch->Approved_By == 8) $gmSt = $ch->status;
                        }
                    }
                    $allStatuses = array_filter([$excomSt, $hodSt, $hrSt, $finSt, $gmSt]);
                    if (in_array('Rejected', $allStatuses)) {
                        $vacancy->approval_status = 'Rejected';
                    } elseif ($gmSt == 'Approved' || $gmSt == 'ForwardedToNext') {
                        $vacancy->approval_status = 'Approved';
                    } elseif ($finSt == 'Approved' || $finSt == 'ForwardedToNext') {
                        $vacancy->approval_status = 'Pending GM';
                    } elseif (in_array('Hold', $allStatuses)) {
                        $vacancy->approval_status = 'On Hold';
                    } elseif ($hrSt == 'Approved' || $hrSt == 'ForwardedToNext' || $excomSt == 'Approved' || $excomSt == 'ForwardedToNext' || $hodSt == 'Approved' || $hodSt == 'ForwardedToNext') {
                        $vacancy->approval_status = 'Pending Finance';
                    } else {
                        $vacancy->approval_status = 'Pending HR';
                    }
                    return $vacancy;
                });
        }
        else{
            $Vacancies = Common::GetTheFreshVacancies($this->resort->resort_id,"Active",$rank);
        }

        // §22: dedicated Casual/Interns submenu — same list, same columns,
        // pre-filtered. Post-filters the already-built collection instead
        // of threading a new parameter through Common::GetTheFreshVacancies()
        // (a widely-shared helper with several other callers) — every row
        // here already carries EmployeeType regardless of which branch
        // built it, so this one filter covers both.
        if (request()->boolean('casual_intern_only')) {
            $Vacancies = $Vacancies->whereIn('EmployeeType', ['Casual/Agency', 'Trainee / Intern'])->values();
        }

        return datatables()->of($Vacancies)
          ->addColumn('action', function ($row) {
              $editUrl = asset('resorts_assets/images/edit.svg');
              $deleteUrl = asset('resorts_assets/images/trash-red.svg');

              return '
                  <div class="d-flex align-items-center">
                      <a href="" class="btn-lg-icon icon-bg-green me-1 edit-row-btn"
                      data-dept-id="' . htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '">
                          <img src="' . $editUrl . '" alt="Edit" class="img-fluid" />
                      </a>
                      <a href="#" class="btn-lg-icon icon-bg-red delete-row-btn"
                     data-Parent-id="'. htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '" data-dept-id="' . htmlspecialchars($row->child_id, ENT_QUOTES, 'UTF-8') . '">
                          <img src="' . $deleteUrl . '" alt="Delete" class="img-fluid" />
                      </a>
                  </div>';
          })
           ->addColumn('Budget', function ($row) {

                    if($row->Budget == "Budgeted") {
                        return '<span class="badge bg-info">' . htmlspecialchars($row->Budget, ENT_QUOTES, 'UTF-8') . '</span>';
                    } else{
                        return '<span class="badge bg-danger">' . htmlspecialchars($row->Budget, ENT_QUOTES, 'UTF-8') . '</span>';
                    }

                })

                ->addColumn('EmployeeType', function ($row) {

                        return '<span class="badge bg-info">' . htmlspecialchars($row->EmployeeType, ENT_QUOTES, 'UTF-8') . '</span>';

                })

                ->addColumn('rank_name', function ($row) {

                        return '<span class="badge bg-primary">' . htmlspecialchars($row->rank_name, ENT_QUOTES, 'UTF-8') . '</span>';
                })
                ->addColumn('approval_status', function ($row) {
                    $status = $row->approval_status ?? 'N/A';
                    $colors = [
                        'Rejected' => 'bg-danger',
                        'On Hold' => 'bg-warning text-dark',
                        'Approved' => 'bg-success',
                        'Pending GM' => 'bg-info',
                        'Pending Finance' => 'bg-primary',
                        'Pending HR' => 'bg-secondary',
                    ];
                    $badgeClass = $colors[$status] ?? 'bg-secondary';
                    return '<span class="badge ' . $badgeClass . '">' . htmlspecialchars($status, ENT_QUOTES, 'UTF-8') . '</span>';
                })
                ->addColumn('recruit_action', function ($row) {
                    // §23 — only Casual/Intern vacancies that have cleared
                    // approval get the button; the CasualInternVacancies
                    // page is the only caller that renders this column.
                    $status = $row->approval_status ?? '';
                    $type = $row->employee_type ?? ($row->EmployeeType ?? '');
                    if ($status !== 'Approved' || !in_array($type, ['Casual/Agency', 'Trainee / Intern'], true)) {
                        return '';
                    }
                    return '<button type="button" class="btn ta-btn-primary btn-sm mark-recruited-btn" data-vacancy-id="'
                        . htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '">Mark as Recruited</button>';
                })
          ->rawColumns(['Department', 'Position', 'EmployeeType','Required','Budget','ReportingTo','rank_name','approval_status','recruit_action'])
          ->make(true);



    }

    public function ViewAllToDo(Request $request)
    {
        $config = config('settings.Position_Rank');
        $employee = $this->resort->GetEmployee;
        $rank = (int) $employee->rank;
        // Same effectiveRank promotion as the dashboard's to-do widget this page is "View all" of — an HR or
        // Finance HOD/EXCOM (raw rank 1/2) approves as 3/7, so their approved vacancies are filed under that rank.
        if (!in_array($rank, [3, 7, 8], true)) {
            // Verify-3 M5: Finance by the department rule only (not the position title or a name substring).
            if (Common::isFinanceDepartment($employee->Dept_id ?? null)) {
                $rank = 7;
            } elseif (Common::isHRDepartment($employee->Dept_id)) {
                $rank = 3;
            }
        }

        $resort_id = $this->resort->resort_id;
        $Vacancies  = Vacancies::join('employees as t1','t1.id','=','vacancies.reporting_to')
        ->join('t_anotification_parents as t2','t2.V_id','=','vacancies.id')
        ->join('t_anotification_children as t3','t3.Parent_ta_id','=','t2.id')
        ->join('resort_departments as t4','t4.id','=','vacancies.department')
        ->join('resort_positions as t5','t5.id','=','vacancies.position')
        ->join('resort_admins as t6','t6.id','=','t1.Admin_Parent_id')
        ->leftjoin('application_links as t8', fn ($j) => $j->on('t8.ta_child_id', '=', 't3.id')->on('t8.Resort_id', '=', 'vacancies.Resort_id')) /* R11-L5 */
        ->leftjoin('applicant_form_data as t9', 't9.Parent_v_id', '=', 'vacancies.id')
        ->where('vacancies.Resort_id',$resort_id)
        ->whereIn('t3.status',["Approved","ForwardedToNext"])
        ->where('t3.Approved_By', '=', $rank)
        ->whereNull('t9.id')
        ->where('vacancies.status', '=', "Active")
        ->latest('t3.created_at')->get([
                        't3.reason',
                        't1.rank',
                        'vacancies.id as V_id',
                        't3.id as ta_childid',
                        't5.position_title as Position',
                        't4.name as Department',
                        'vacancies.Resort_id',
                        't6.id as user_id',
                        't6.first_name',
                        't6.last_name',
                        'vacancies.required_starting_date',
                        'vacancies.budgeted as Budget',
                        'vacancies.employee_type as EmployeeType',
                        't8.link as adv_link',
                        't8.link_Expiry_date as ExpiryDate',
                        // DB::raw('SUM(t9.id) as t9_id_sum')
        ])
        ->map(function ($vacancy) use ($config,$resort_id)
        {
            $vacancy->rank_name = $config[$vacancy->rank] ?? 'Unknown Rank';


                $resort_id_decode =base64_encode($resort_id.'/'.$vacancy->ta_childid.'/'.$vacancy->V_id);
                $applicant_link = route('resort.applicantForm',$resort_id_decode);
                if(isset($vacancy->adv_link))
                {
                    $vacancy->applicant_link =$vacancy->adv_link;
                }
                else
                {
                    $vacancy->applicant_link = route('resort.applicantForm',$resort_id_decode);
                }

                $resort_id =  Auth::guard('resort-admin')->user()->resort->resort_id;
                $vacancy->Required = Carbon::createFromFormat('Y-m-d', $vacancy->required_starting_date)->format('Y-m-d');
                $vacancy->ReportingTo =  ucfirst($vacancy->first_name.'  ' .$vacancy->last_name);
                $vacancy->applicationUrlshow = substr($applicant_link, 0, 30).'...';
                $vacancy->JobAdvertisement = Common::resolveVacancyPosterImage($resort_id, $vacancy->V_id);
                return $vacancy;
        });
        $page_title = 'View All To Do';
        if($request->ajax())
        {

            return datatables()->of($Vacancies)
            ->addColumn('action', function ($row) {
                $editUrl = asset('resorts_assets/images/edit.svg');
                $deleteUrl = asset('resorts_assets/images/trash-red.svg');

                return '
                    <div class="d-flex align-items-center">
                        <a href="" class="btn-lg-icon icon-bg-green me-1 edit-row-btn"
                        data-dept-id="' . htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '">
                            <img src="' . $editUrl . '" alt="Edit" class="img-fluid" />
                        </a>
                        <a href="#" class="btn-lg-icon icon-bg-red delete-row-btn"
                       data-Parent-id="'. htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '" data-dept-id="' . htmlspecialchars($row->child_id, ENT_QUOTES, 'UTF-8') . '">
                            <img src="' . $deleteUrl . '" alt="Delete" class="img-fluid" />
                        </a>
                    </div>';
            })
             ->addColumn('Budget', function ($row) {

                      if($row->Budget == "Budgeted") {
                          return '<span class="badge bg-info">' . htmlspecialchars($row->Budget, ENT_QUOTES, 'UTF-8') . '</span>';
                      } else{
                          return '<span class="badge bg-danger">' . htmlspecialchars($row->Budget, ENT_QUOTES, 'UTF-8') . '</span>';
                      }
                      //
                  })

                  ->addColumn('EmployeeType', function ($row) {

                          return '<span class="badge bg-info">' . htmlspecialchars($row->EmployeeType, ENT_QUOTES, 'UTF-8') . '</span>';

                  })

                  ->addColumn('rank_name', function ($row) {

                          return '<span class="badge bg-primary">' . htmlspecialchars($row->rank_name, ENT_QUOTES, 'UTF-8') . '</span>';
                  })
                //   ->addColumn('Required', function ($row) {
                //     try {
                //         $formattedDate =
                //         return '<span>' . htmlspecialchars($formattedDate, ENT_QUOTES, 'UTF-8') . '</span>';
                //     } catch (\Exception $e) {
                //         return '<span class="text-danger">Invalid Date</span>';
                //     }
                // })
                ->rawColumns(['action', 'Budget', 'EmployeeType', 'rank_name', 'Required'])
            ->make(true);
        }

        return view("resorts.talentacquisition.vacancies.alltodoList",compact('page_title'));
    }

    /** Public application URL — same format the job-ad link is generated with (resort/ta_child/vacancy). */
    private function vacancyPublicLink($resort_id, $taChildId, $vacancyId): ?string
    {
        return $taChildId
            ? route('resort.applicantForm', base64_encode($resort_id . '/' . $taChildId . '/' . $vacancyId))
            : null;
    }

    /** application_links rows belonging to one vacancy (vacancy -> notification parent -> child -> link). */
    private function vacancyLinks($vacancyId)
    {
        return ApplicationLink::where('Resort_id', $this->resort->resort_id)
            ->whereIn('ta_child_id', DB::table('t_anotification_children as c')
                ->join('t_anotification_parents as p', 'p.id', '=', 'c.Parent_ta_id')
                ->where('p.V_id', $vacancyId)
                ->select('c.id'));
    }

    /**
     * Close a vacancy: status Closed + application link(s) expired today so the
     * public form stops accepting applicants. Existing applicants/interviews are
     * untouched. The previous expiry is kept in expiry_before_close so
     * reopenVacancy() can restore it (Old_ExpiryDate is a DATE column the
     * extend-expiry flow already uses, so it is deliberately left alone).
     */
    public function closeVacancy(Request $request, $id)
    {
        if (!Common::hasFullDataAccess($this->resort->GetEmployee ?? null)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        $vacancy = Vacancies::where('Resort_id', $this->resort->resort_id)->find($id);
        if (!$vacancy) {
            return response()->json(['success' => false, 'message' => 'Vacancy not found.'], 404);
        }
        if ($vacancy->status !== 'Active') {
            return response()->json(['success' => false, 'message' => 'Only an Active vacancy can be closed.'], 422);
        }

        DB::transaction(function () use ($vacancy) {
            foreach ($this->vacancyLinks($vacancy->id)->get() as $link) {
                $link->update([
                    'expiry_before_close' => $link->link_Expiry_date, // null = it had no expiry
                    'link_Expiry_date' => Carbon::today()->subDay()->format('Y-m-d'), // expired as of today
                ]);
            }
            $vacancy->update(['status' => 'Closed']);
        });

        return response()->json(['success' => true, 'message' => 'Vacancy closed. The application link no longer accepts applicants.']);
    }

    public function reopenVacancy(Request $request, $id)
    {
        if (!Common::hasFullDataAccess($this->resort->GetEmployee ?? null)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        $vacancy = Vacancies::where('Resort_id', $this->resort->resort_id)->find($id);
        if (!$vacancy) {
            return response()->json(['success' => false, 'message' => 'Vacancy not found.'], 404);
        }
        if ($vacancy->status !== 'Closed') {
            return response()->json(['success' => false, 'message' => 'Only a Closed vacancy can be reopened.'], 422);
        }

        DB::transaction(function () use ($vacancy) {
            foreach ($this->vacancyLinks($vacancy->id)->get() as $link) {
                $link->update(['link_Expiry_date' => $link->expiry_before_close, 'expiry_before_close' => null]);
            }
            $vacancy->update(['status' => 'Active']);
        });

        return response()->json(['success' => true, 'message' => 'Vacancy reopened.']);
    }

    /** Applicant photo URL via the disk-aware helper (URL::asset breaks on wasabi). */
    private function applicantPhotoUrl($path): ?string
    {
        return $path ? (Common::GetApplicantAWSFile($path)['NewURLshow'] ?? null) : null;
    }

    /** [vacancy_id => hired count] — shared by the list and grid views. */
    private function hiredByVacancy($resort_id, array $vacancyIds): array
    {
        // Hired-count lookup. Two sources, in order of preference:
        //   1. employees.vacancy_id — set when a new hire is created
        //      via /people/employees/create (mandatory vacancy pick).
        //      The most accurate signal because it ties the actual
        //      employee record to the vacancy. Requires the 2026_06_01
        //      migration; guarded with Schema::hasColumn.
        //   2. applicant_wise_statuses.status='Contract Accepted' on
        //      applicant_form_data.Parent_v_id — the TA-flow definition
        //      of "hired" the dashboard already counts. Works on every
        //      environment, captures historical hires that pre-date the
        //      vacancy_id column.
        // The greater of the two per vacancy is reported so neither
        // path can under-count.
        $hiredByVacancy = [];
        if (!empty($vacancyIds)) {
            if (Schema::hasColumn('employees', 'vacancy_id')) {
                $empCounts = DB::table('employees')
                    ->where('resort_id', $resort_id)
                    ->whereIn('vacancy_id', $vacancyIds)
                    ->whereNotIn('status', ['Terminated', 'Inactive'])
                    ->groupBy('vacancy_id')
                    ->select('vacancy_id', DB::raw('COUNT(*) as n'))
                    ->pluck('n', 'vacancy_id')
                    ->toArray();
                foreach ($empCounts as $vid => $n) {
                    $hiredByVacancy[$vid] = max($hiredByVacancy[$vid] ?? 0, (int) $n);
                }
            }
            $taCounts = DB::table('applicant_wise_statuses as aws')
                ->join('applicant_form_data as afd', 'afd.id', '=', 'aws.Applicant_id')
                ->where('afd.resort_id', $resort_id)
                ->whereIn('afd.Parent_v_id', $vacancyIds)
                ->where('aws.status', 'Contract Accepted')
                ->groupBy('afd.Parent_v_id')
                ->select('afd.Parent_v_id as vacancy_id', DB::raw('COUNT(DISTINCT aws.Applicant_id) as n'))
                ->pluck('n', 'vacancy_id')
                ->toArray();
            foreach ($taCounts as $vid => $n) {
                $hiredByVacancy[$vid] = max($hiredByVacancy[$vid] ?? 0, (int) $n);
            }
        }

        return $hiredByVacancy;
    }

    public function GetAllApplicatioWiseVacancies(Request $request)
    {
        $page_title  = "Vacancies";
        $searchTerm = $request->get('searchTerm');
        $Department = $request->get('Department');
        $Postision = $request->get('Positions');
        $resort_id = $this->resort->resort_id;
        $view = $request->frontview;



            // Determine user role for department filtering
            $employee = $this->resort->GetEmployee ?? null;
            $userDeptId = $employee ? $employee->Dept_id : null;
            $userDeptName = $userDeptId ? ResortDepartment::where('id', $userDeptId)->value('name') : '';
            $employeeRank = $employee ? $employee->rank : null;
            $isHrUser = Common::isHRDepartment($userDeptId);
            $isGM = (int)$employeeRank === 8;
            $canSeeAllDepts = $isHrUser || $isGM;

            $NewVacancies = Vacancies::join("resort_departments as t1", "t1.id", "=", "vacancies.department")
            ->join("resort_positions as t2", "t2.id", "=", "vacancies.position")
            ->join("t_anotification_parents as t3", "t3.V_id", "=", "vacancies.id")
            ->join("t_anotification_children as t4", "t4.Parent_ta_id", "=", "t3.id")
            ->join('application_links as t5', fn ($j) => $j->on('t5.ta_child_id', '=', 't4.id')->on('t5.Resort_id', '=', 'vacancies.Resort_id')) /* R11-L5 */
            ->leftjoin("applicant_form_data as t6", function($join) {
                $join->on("t6.Parent_v_id", "=", "vacancies.id")
                    ->whereNotExists(function($q) {
                        $q->select(DB::raw(1))
                            ->from('applicant_wise_statuses as check_aws')
                            ->whereRaw('check_aws.Applicant_id = t6.id')
                            ->whereRaw('check_aws.id = (SELECT MAX(id) FROM applicant_wise_statuses WHERE Applicant_id = t6.id)')
                            ->where('check_aws.status', 'Rejected');
                    });
            })
            ->where("vacancies.resort_id", $resort_id)
            ->where("t4.Approved_By", Common::TaFinalApproval($resort_id))
            ->where('t4.status','ForwardedToNext');

            // Filter by department for non-HR/non-GM users
            if (!$canSeeAllDepts && $userDeptId) {
                $NewVacancies->where("vacancies.department", $userDeptId);
            }
            if (!empty($searchTerm))
            {
                $Department ='';
                $Postision ='';
                $NewVacancies->where(function ($query) use ($searchTerm) {
                    $query->where("t1.name", "like", "%$searchTerm%")
                        ->orWhere("t1.code", "like", "%$searchTerm%")
                        ->orWhere("t2.position_title", "like", "%$searchTerm%")
                        ->orWhere("t2.code", "like", "%$searchTerm%")
                        ->orWhere("vacancies.id", $searchTerm);
                    // Check if the searchTerm is a date
                    try 
                    {
                        $date = Carbon::createFromFormat('d-m-Y', $searchTerm)->format('Y-m-d');
                        $query->orWhere("t6.Application_date", "like", "%$date%")->orWhere("t5.link_Expiry_date", "like", "%$date%");
                    } catch (\Exception $e) {

                    }
                });
            }
            if (!empty($Department)) {
                $NewVacancies->where("vacancies.Department", $Department);
            }

            if (!empty($Postision)) {
                $NewVacancies->where("vacancies.position", $Postision);
            }



            // Add selected fields and fetch results
            $NewVacancies = $NewVacancies->selectRaw("
            vacancies.id AS vacancy_id,
            vacancies.position,
            t2.position_title AS positionTitle,
            t2.id AS PositionID,
            t2.code AS PositionCode,
            t1.name AS Department,
            t1.code AS DepartmentCode,
            COUNT(DISTINCT t6.id) AS NoOfApplication,
            MAX(t5.link_Expiry_date) AS link_Expiry_date,
            MAX(t6.Application_date) AS Application_date,
            MAX(vacancies.created_at) AS posted_date,
            MAX(t5.id) as application_id,
            MAX(t5.link) as jobAdLink,
            MAX(t5.ta_child_id) as ta_child_id,
            MAX(vacancies.status) as vacancy_status,
            vacancies.Total_position_required
            ")
            ->groupBy("vacancies.id", "t2.position_title", "t2.id", "t2.code", "t1.name", "t1.code", "vacancies.Total_position_required")
            ->get();
        $ResortDepartment = ResortDepartment::where('resort_id', $resort_id)->get();

        // GM: show department filter + all positions
        // HR: no department filter, only HR positions
        // Other departments: no department filter, only their department's positions
        if ($isGM) {
            $showDeptFilter = true;
            $filterPositions = ResortPosition::where('resort_id', $resort_id)->get();
        } elseif ($isHrUser) {
            $showDeptFilter = false;
            $hrDeptId = $ResortDepartment->first(fn ($d) => Common::isHRDepartment($d->id));
            $filterPositions = $hrDeptId ? ResortPosition::where('dept_id', $hrDeptId->id)->get() : collect();
        } else {
            $showDeptFilter = false;
            $filterPositions = $employee ? ResortPosition::where('dept_id', $employee->Dept_id)->get() : collect();
        }
        $hiredByVacancy = $this->hiredByVacancy($resort_id, $NewVacancies->pluck('vacancy_id')->filter()->all());

        $posters = Common::vacancyPosterInfo($resort_id, $NewVacancies->pluck('vacancy_id')->all());

        foreach($NewVacancies  as $v)
        {
            // $applicationdata =$v->TAnotificationParent[0]->TaNotificationChildren->where("Approved_By",Common::TaFinalApproval($resort_id))->first();
            // $ApplicationLink = ApplicationLink::where('ta_child_id',$applicationdata->id)->first();
            $v->positionTitle;
            $v->PositionCode;
            $v->Department;
            $v->DepartmentCode;
            $v->NoOfVacnacy = $v->Total_position_required; // No of positions
            $v->NoOfApplication;
            $v->ApplicationDate = $v->Application_date ? Carbon::parse($v->Application_date)->format('d M Y') : null;
            $v->ExpiryDate = $v->link_Expiry_date ? Carbon::parse($v->link_Expiry_date)->format('d M Y') : null;
            $v->PostedDate = $v->posted_date ? Carbon::parse($v->posted_date)->format('d M Y') : null;
            $v->ApplicationId= $v->application_id;
            $v->allJobAdImages = json_encode([$posters[$v->vacancy_id]['image']]);
            $v->has_job_ad = $posters[$v->vacancy_id]['has_job_ad'];
            $v->public_link = $this->vacancyPublicLink($resort_id, $v->ta_child_id, $v->vacancy_id);
            $v->is_closed = $v->vacancy_status === 'Closed';

            // Hired status — drives the new "Hired" column. Three states:
            //   • filled = required → "1 of 1" green
            //   • filled < required → "0 of 1" / "1 of 2" amber
            //   • filled > required (over-hire) → "3 of 2" blue
            $required = (int) ($v->Total_position_required ?? 0);
            $hired    = (int) ($hiredByVacancy[$v->vacancy_id] ?? 0);
            $badgeClass = $hired === 0 ? 'badge-themeWarning'
                : ($hired >= $required ? 'badge-themeSuccess' : 'badge-themeWarning');
            $v->HiredCount  = $hired;
            $v->HiredLabel  = '<span class="badge ' . $badgeClass . '">'
                . $hired . ' of ' . max($required, 1) . ' hired</span>';
        }

        $config = config('settings.Position_Rank');

        $canSeeAction = $isHrUser || $isGM;

        if($request->ajax())
        {


              return datatables()->of($NewVacancies)

              ->addColumn('action', function ($row) use ($canSeeAction) {
                $route = route("resort.ta.Applicants", base64_encode($row->vacancy_id));
                $actions = '<a href="'.$route.'" class="btn btn-sm ta-btn-secondary me-1" data-bs-toggle="tooltip" data-bs-placement="top" title="View Applicants"><i class="fa-solid fa-eye"></i></a>';

                if ($canSeeAction) {
                    if (!$row->is_closed) {
                        $actions .= '<a href="javascript:void(0)" class="btn btn-sm ta-btn-attention ExtendJobLink" data-ExpiryDate="'.$row->ExpiryDate.'" data-ApplicationId="'.$row->ApplicationId.'" data-bs-toggle="tooltip" data-bs-placement="top" title="Extend The Job Ad Link"><i class="fa-solid fa-link"></i></a>';
                    }
                    $actions .= '<a href="javascript:void(0)" class="btn btn-sm ta-btn-secondary viewJobAd ms-1" data-vacancy-id="'.e($row->vacancy_id).'" data-position="'.e($row->positionTitle).'" data-joblink="'.htmlspecialchars($row->public_link ?? $row->jobAdLink ?? '', ENT_QUOTES, 'UTF-8').'" data-alljobimages=\''.htmlspecialchars($row->allJobAdImages, ENT_QUOTES, 'UTF-8').'\' data-bs-toggle="tooltip" data-bs-placement="top" title="View Job Advertisement"><i class="fa-solid fa-image"></i></a>';
                    if ($row->public_link) {
                        $actions .= '<a href="javascript:void(0)" class="btn btn-sm ta-btn-secondary copyApplyLink ms-1" data-link="'.e($row->public_link).'" data-bs-toggle="tooltip" data-bs-placement="top" title="Copy application link"><i class="fa-solid fa-copy"></i></a>';
                    }
                    $actions .= $row->is_closed
                        ? '<a href="javascript:void(0)" class="btn btn-sm ta-btn-attention reopenVacancyBtn ms-1" data-id="'.e($row->vacancy_id).'" data-bs-toggle="tooltip" data-bs-placement="top" title="Reopen vacancy"><i class="fa-solid fa-lock-open"></i></a>'
                        : '<a href="javascript:void(0)" class="btn btn-sm ta-btn-secondary closeVacancyBtn ms-1" data-id="'.e($row->vacancy_id).'" data-bs-toggle="tooltip" data-bs-placement="top" title="Close vacancy"><i class="fa-solid fa-lock"></i></a>';
                }

                return $actions;
                        })
                    ->addColumn('Position', function ($row) {
                        return $row->positionTitle.' '.'<span class="badge badge-themeLight">' . htmlspecialchars($row->PositionCode  , ENT_QUOTES, 'UTF-8') . '</span>' . ($row->is_closed ? ' <span class="badge badge-themeDanger">Closed</span>' : '');
                    })

                    ->addColumn('Department', function ($row)
                    {
                        return $row->Department.' '.'<span class="badge badge-themeLight">' . htmlspecialchars($row->DepartmentCode  , ENT_QUOTES, 'UTF-8') . '</span>';
                    })

                    // Hired status — pre-computed above as a coloured
                    // "X of Y hired" badge. Counted by employees.vacancy_id
                    // joining back to this vacancy, excluding Terminated
                    // / Inactive rows so churn doesn't inflate it.
                    ->addColumn('Hired', function ($row) {
                        return $row->HiredLabel ?? '';
                    })

                    ->rawColumns(['Position', 'Department','NoOfVacnacy','NoOfApplication','ApplicationDate','ExpiryDate','Hired','action'])
                    ->make(true);

                    
        }
        return view("resorts.talentacquisition.vacancies.allApplicationWiseVacancies",compact('page_title','ResortDepartment','canSeeAction','filterPositions','showDeptFilter'));
    }

    public function GridViewData(Request $request)
    {

        $searchTerm = $request->get('searchTerm');
        $Department = $request->get('Department');
        $Postision = $request->get('Positions');
        $resort_id = $this->resort->resort_id;
        $view = $request->frontview;
        //      $NewVacancies = Vacancies::join("resort_departments as t1", "t1.id", "=", "vacancies.department")
        //     ->join("resort_positions as t2", "t2.id", "=", "vacancies.position")
        //     ->join("t_anotification_parents as t3", "t3.V_id", "=", "vacancies.id")
        //     ->join("t_anotification_children as t4", "t4.Parent_ta_id", "=", "t3.id")
        //     ->join('application_links as t5', fn ($j) => $j->on('t5.ta_child_id', '=', 't4.id')->on('t5.Resort_id', '=', 'vacancies.Resort_id')) /* R11-L5 */
        //     ->join("applicant_form_data as t6", "t6.Parent_v_id", "=", "vacancies.id")
        //     ->join('job_advertisements as t7', 't7.Resort_id', '=', 'vacancies.Resort_id')
        //     ->where("vacancies.resort_id", $resort_id)
        //     ->where("t4.Approved_By", Common::TaFinalApproval($resort_id));

        // // Apply search filters
        // if (!empty($searchTerm)) {
        //     $NewVacancies->where(function ($query) use ($searchTerm) {
        //         $query->where("t1.name", "like", "%$searchTerm%")
        //             ->orWhere("t1.code", "like", "%$searchTerm%")
        //             ->orWhere("t2.position_title", "like", "%$searchTerm%")
        //             ->orWhere("t2.code", "like", "%$searchTerm%")
        //             ->orWhere("vacancies.id", $searchTerm);

        //         // Check if the searchTerm is a date
        //         try {
        //             $date = Carbon::createFromFormat('d-m-Y', $searchTerm)->format('Y-m-d');
        //             $query->orWhere("t6.Application_date", "like", "%$date%")
        //                 ->orWhere("t5.link_Expiry_date", "like", "%$date%");
        //         } catch (\Exception $e) {
        //             // Ignore invalid date format
        //         }
        //     });
        // }

        // // Filter by department and position
        // if (!empty($Department)) {
        //     $NewVacancies->where("vacancies.Department", $Department);
        // }

        // if (!empty($Postision)) {
        //     $NewVacancies->where("vacancies.position", $Postision);
        // }
        //     $NewVacancies = $NewVacancies->get();

        // Determine user role for department filtering
        $employee = $this->resort->GetEmployee ?? null;
        $userDeptId = $employee ? $employee->Dept_id : null;
        $userDeptName = $userDeptId ? ResortDepartment::where('id', $userDeptId)->value('name') : '';
        $employeeRank = $employee ? $employee->rank : null;
        $isHrUser = Common::isHRDepartment($userDeptId);
        $isGM = (int)$employeeRank === 8;
        $canSeeAllDepts = $isHrUser || $isGM;

        $NewVacancies = Vacancies::join("resort_departments as t1", "t1.id", "=", "vacancies.department")
            ->join("resort_positions as t2", "t2.id", "=", "vacancies.position")
            ->join("t_anotification_parents as t3", "t3.V_id", "=", "vacancies.id")
            ->join("t_anotification_children as t4", "t4.Parent_ta_id", "=", "t3.id")
            ->join('application_links as t5', fn ($j) => $j->on('t5.ta_child_id', '=', 't4.id')->on('t5.Resort_id', '=', 'vacancies.Resort_id')) /* R11-L5 */
            ->leftjoin("applicant_form_data as t6", "t6.Parent_v_id", "=", "vacancies.id")
            ->where("vacancies.resort_id", $resort_id)
            ->where("t4.Approved_By", Common::TaFinalApproval($resort_id))
            ->where('t4.status','ForwardedToNext');

            // Filter by department for non-HR/non-GM users
            if (!$canSeeAllDepts && $userDeptId) {
                $NewVacancies->where("vacancies.department", $userDeptId);
            }

            if (!empty($searchTerm))
            {
                $Department ='';
                $Postision ='';
                $NewVacancies->where(function ($query) use ($searchTerm) {
                    $query->where("t1.name", "like", "%$searchTerm%")
                        ->orWhere("t1.code", "like", "%$searchTerm%")
                        ->orWhere("t2.position_title", "like", "%$searchTerm%")
                        ->orWhere("t2.code", "like", "%$searchTerm%")
                        ->orWhere("vacancies.id", $searchTerm);
                    // Check if the searchTerm is a date
                    try
                    {
                        $date = Carbon::createFromFormat('d-m-Y', $searchTerm)->format('Y-m-d');
                        $query->orWhere("t6.Application_date", "like", "%$date%")->orWhere("t5.link_Expiry_date", "like", "%$date%");
                    } catch (\Exception $e) {

                    }
                });
            }
            if (!empty($Department)) {
                $NewVacancies->where("vacancies.Department", $Department);
            }

            if (!empty($Postision)) {
                $NewVacancies->where("vacancies.position", $Postision);
            }

            // Add selected fields and fetch results
        $NewVacancies = $NewVacancies->selectRaw("
                            vacancies.id AS vacancy_id,
                            vacancies.position,
                            t2.position_title AS positionTitle,
                            t2.id AS PositionID,
                            t2.code AS PositionCode,
                            t1.name AS Department,
                            t1.code AS DepartmentCode,
                            COUNT(DISTINCT t6.id) AS NoOfApplication,
                            MAX(t5.link_Expiry_date) AS link_Expiry_date,
                            MAX(t6.Application_date) AS Application_date,
                            MAX(vacancies.created_at) AS posted_date,
                            MAX(t5.id) as application_id,
                            MAX(t5.link) as jobAdLink,
                            MAX(t5.ta_child_id) as ta_child_id,
                            MAX(vacancies.status) as vacancy_status,
                            vacancies.Total_position_required as NoOfVacnacy
                        ")
                        ->groupBy(
                                    "vacancies.id",
                                    "vacancies.position",
                                    "t2.position_title",
                                    "t2.id",
                                    "t2.code",
                                    "t1.name",
                                    "t1.code",
                                    "vacancies.Total_position_required"
                                )->paginate(10);


                    $gridIds = $NewVacancies->getCollection()->pluck('vacancy_id')->all();
                    $posters = Common::vacancyPosterInfo($resort_id, $gridIds);
                    $hiredByVacancy = $this->hiredByVacancy($resort_id, array_filter($gridIds));

                    $NewVacancies->getCollection()->transform(function ($vacancy) use ($posters, $hiredByVacancy, $resort_id) {
                        $vacancy->public_link = $this->vacancyPublicLink($resort_id, $vacancy->ta_child_id, $vacancy->vacancy_id);
                        $vacancy->is_closed = $vacancy->vacancy_status === 'Closed';
                        $vacancy->image = $posters[$vacancy->vacancy_id]['image'];
                        $vacancy->has_job_ad = $posters[$vacancy->vacancy_id]['has_job_ad'];
                        $vacancy->allJobAdImages = [$vacancy->image];
                        $vacancy->HiredCount = (int) ($hiredByVacancy[$vacancy->vacancy_id] ?? 0);
                        $vacancy->ApplicationDate = $vacancy->Application_date ? Carbon::parse($vacancy->Application_date)->format('d M Y') : null;
                        $vacancy->PostedDate = $vacancy->posted_date ? Carbon::parse($vacancy->posted_date)->format('d M Y') : null;
                        $vacancy->ExpiryDate = $vacancy->link_Expiry_date ? Carbon::parse($vacancy->link_Expiry_date)->format('d M Y') : null;
                        return $vacancy;
                    });

            $canSeeAction = $isHrUser || $isGM;
            $view = view('resorts.renderfiles.VacanciesGridView',compact('NewVacancies','canSeeAction'))->render();
                $pagination =  $NewVacancies->links()->render();

            return response()->json(['view' => $view,  'pagination'=>$pagination,   'success' => true]);


    }

    public function getVacancyStatus(Request $request)
    {
        $positionId = $request->position_id;
        $requestedVacancy = $request->requested_vacancy;
        $currentMonth = Carbon::now()->month;
        $currentYear = Carbon::now()->year;
        $resort_id = Auth::guard('resort-admin')->user()->resort_id;

        // Get the department of the selected position (this organization's only — TA audit L6)
        $position = ResortPosition::where('resort_id', $resort_id)->find($positionId);
        $dept_id = $position ? $position->dept_id : -1;   // unknown position: match no budget (was: any department's)
        // Which pool the live "Budgeted"/"Out of Budget" verdict reads —
        // the Add Vacancy form must send the employee_type it currently has
        // selected, same resolution as store()/update().
        $manningCategory = Common::manningCategoryForVacancy($request->employee_type ?? 'Permanant');

        $manningresponse = ManningResponse::where('resort_id', $resort_id)
            ->where('year', $currentYear)
            ->where('employment_type', $manningCategory)
            ->where('budget_process_status', 'Approved')
            ->when($dept_id, function($q) use ($dept_id) {
                $q->where('dept_id', $dept_id);
            })
            ->first();

        // Count existing active vacancies for this position
        $existingVacancies = Vacancies::where('Resort_id', $resort_id)
            ->where('position', $positionId)
            ->whereNotIn('status', ['Closed', 'Cancelled', 'Draft'])
            ->sum('Total_position_required') ?? 0;

        if (!$manningresponse) {
            return response()->json([
                'status' => 'Out of Budget',
                'headcount' => 0,
                'filledcount' => 0,
                'vacantCount' => 0,
                'existingVacancies' => $existingVacancies,
                'availableSlots' => 0,
                'budgeted_salary' => 0,
                'proposed_salary' => 0,
                'accommodation' => 0,
                'allowance' => 0,
                'medical' => 0,
                'insurance' => 0,
                'pension' => 0,
            ]);
        }

        // Fetch manning data for the position in current month
        $positionData = PositionMonthlyData::where('position_id', $positionId)
            ->where('month', $currentMonth)->where('manning_response_id',$manningresponse->id)
            ->first();

        $headcount = $positionData->headcount ?? 0;
        $filledcount = $positionData->filledcount ?? 0;
        $vacantCount = $positionData->vacantcount ?? 0;

        // Available slots = vacant count minus already-created vacancies
        $availableSlots = max(0, $vacantCount - $existingVacancies);

        // Salary data for the specific position (same lookup store()/update() save — TA audit H3).
        $manning_data = $this->positionManningRow($manningresponse, $positionId, $resort_id, $manningCategory);

        // Determine if the requested vacancy is within budget — against the slots still free after the existing
        // vacancies, the same figure store()/update() use to demand a justification (TA audit M7).
        $status = $requestedVacancy <= $availableSlots ? 'Budgeted' : 'Out of Budget';
        $budgeted_salary = $manning_data ? $manning_data->Current_Basic_salary : 0;
        $proposed_salary = $manning_data ? $manning_data->Proposed_Basic_salary : 0;

        $searchPatterns = [
            'pension' => '%pension%',
            'allowance' => '%allowance%',
            'medical' => 'medical%',
            'accommodation' => ['%accomodation%', '%accommodation%'], // Handle both spellings
            'insurance' => '%insurance%'
        ];

        $costs = [];

        foreach ($searchPatterns as $key => $pattern) {
            $query = ResortBudgetCost::where('resort_id', $resort_id);

            if (is_array($pattern)) {
                // Handle multiple patterns with grouped OR
                $query->where(function($q) use ($pattern) {
                    foreach ($pattern as $subPattern) {
                        $q->orWhere('particulars', 'LIKE', $subPattern);
                    }
                });
            } else {
                $query->where('particulars', 'LIKE', $pattern);
            }

            $costData = $query->first();
            if ($costData) {
                $amount = $costData->amount;
                $unit = $costData->amount_unit;

                // Calculate final cost based on unit
                $costs[$key] = ($unit === '%') ? ($amount / 100) * $budgeted_salary : $amount;
            } else {
                $costs[$key] = 0; // Default to 0 if no data found
            }
        }

        // Get all payroll allowances for this resort
        $allAllowances = ResortBudgetCost::where('resort_id', $resort_id)
            ->where('is_payroll_allowance', 1)
            ->get()
            ->map(function ($item) use ($budgeted_salary) {
                $calculatedAmount = ($item->amount_unit === '%')
                    ? round(($item->amount / 100) * $budgeted_salary, 2)
                    : $item->amount;
                return [
                    'name' => $item->particulars,
                    'amount' => $calculatedAmount,
                    'unit' => $item->amount_unit,
                    'raw_amount' => $item->amount,
                ];
            });

        return response()->json([
            'status' => $status,
            'headcount' => $headcount,
            'filledcount' => $filledcount,
            'vacantCount' => $vacantCount,
            'existingVacancies' => $existingVacancies,
            'availableSlots' => $availableSlots,
            'budgeted_salary' => $budgeted_salary,
            'proposed_salary' => $proposed_salary,
            'accommodation' => $costs['accommodation'],
            'allowance' => $costs['allowance'],
            'medical' => $costs['medical'],
            'insurance' => $costs['insurance'],
            'pension' => $costs['pension'],
            'all_allowances' => $allAllowances,
        ]);
    }
    public function shortlisted(Request $request,$id)
    {
     
        if(Common::checkRouteWisePermission('resort.ta.shortlistedapplicants',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized action.');
        }

        $resort_id = $this->resort->resort_id;
            if($request->ajax())
            {

                $searchTerm =  $request->searchTerm;
                $Department = $request->Department;
                $config = config('settings.Position_Rank');
                $rank = $this->resort->GetEmployee->rank;


                $SorlistedApplicants = Vacancies::join("applicant_form_data as t1", "t1.Parent_v_id", "=", "vacancies.id")
                ->join("countries as t2", "t2.id", "=", "t1.country")
                ->join('applicant_wise_statuses as t4', function ($join) {
                    $join->on('t4.Applicant_id', '=', 't1.id')
                        ->whereRaw('t4.id = (
                            SELECT MAX(id)
                            FROM applicant_wise_statuses
                            WHERE Applicant_id = t1.id
                        )')
                        ->where('t4.status', '=', 'Sortlisted');
                })
                ->leftjoin('applicant_inter_view_details as t3', function ($join) {
                    $join->on('t3.Applicant_id', '=', 't1.id')
                        ->whereRaw('t3.id = (
                            SELECT MAX(id)
                            FROM applicant_inter_view_details
                            WHERE Applicant_id = t1.id
                        )');
                        // ->where('t3.MeetingLink','=',"");

                })
                ->leftjoin("resort_positions as t5", "t5.id", "=", "vacancies.position")
                ->leftjoin("resort_departments as t6", "t6.id", "=", "t5.dept_id")
                ->where('vacancies.Resort_id', $resort_id)
                ->where('vacancies.id', base64_decode($id));
                if ($searchTerm) {
                    $SorlistedApplicants->where(function ($query) use ($searchTerm) {
                        $query->where('t1.first_name', 'LIKE', "%$searchTerm%")
                            ->orWhere('t1.last_name', 'LIKE', "%$searchTerm%")
                            ->orWhere('t1.email', 'LIKE', "%$searchTerm%")
                            ->orWhere('t2.name', 'LIKE', "%$searchTerm%")
                            ->orWhere('t5.position_title', 'LIKE', "%$searchTerm%");
                    });
                }
                if ($Department) {
                    $SorlistedApplicants->where('t6.id', $Department);

                }
                $SorlistedApplicants = $SorlistedApplicants->selectRaw('
                            t1.id as Applicant_id,
                            t1.Application_date,
                            t1.passport_photo,
                            t1.first_name,
                            t1.last_name,
                            t1.gender,
                            t1.mobile_number as Contact,
                            t1.email as Email,
                            t1.created_at,
                            t2.name AS Nation,
                            t2.flag_url,
                            t3.InterViewDate,
                            t3.ApplicantInterviewtime,
                            t3.ResortInterviewtime,
                            t3.Status AS InterviewStatus,
                            t3.MeetingLink,
                            t4.As_ApprovedBy AS ApprovedBy,
                            t4.status AS ApplicationStatus,
                            t5.position_title as Position,
                            t4.id as ApplicantStatus_id,
                            t3.id as Interview_id,
                            t6.name as Department
                    ')

            ->get();
                    $SorlistedApplicants->map(function ($item) use($config) {
                        $item->applied_date_raw = $item->Application_date; // sortable; AppliedDate below is d M Y text
                        $item->AppliedDate = Carbon::parse($item->Application_date)->format('d M Y');
                        $item->Rank =$item->As_ApprovedBy;
                        $item->AppliedDate = Carbon::parse($item->Application_date)->format('d M Y');
                        $item->Score = 90 ;
                        $item->InterViewDate = $item->InterViewDate ? Carbon::parse($item->InterViewDate)->format('d M Y') : '-';
                        $item->MalidivanTime = $item->ResortInterviewtime ?? '-';
                        $item->ApplicantTime = $item->ApplicantInterviewtime ?? '-';
                        $item->InterviewStatus = $item->InterviewStatus ?? 'Slot Not Booked';
                        return $item;
                    });

                    return datatables()->of($SorlistedApplicants)
                    ->addColumn('Applicants', function ($row){
                        $userName = htmlspecialchars(ucfirst($row->first_name . ' ' . $row->last_name), ENT_QUOTES, 'UTF-8');
                        $photo = $this->applicantPhotoUrl($row->passport_photo);
                        // Must match ApplicantStatus_id, not Applicant_id — TaUserApplicantsSideBar
                        // filters by applicant_wise_statuses.id, same fix as shortlistedapplicantsShareLink.
                        $string = '<div class="tableUser-block">
                            <div class="img-circle"><img src="'.$photo.'" alt="user"></div>
                            <span class="userApplicants-btn" data-id="' . base64_encode($row->ApplicantStatus_id) . '">' . $userName . '</span>
                        </div>';
                    return $string;
                    })
                    ->addColumn('Stage', function ($row) use ($config) {
                        $rankName = $config[$row->ApprovedBy] ?? 'HR';
                        $string = '<span class="badge badge-themeBlue">' . $rankName . ' Shortlisted</span>';
                        return $string;
                    })



                    ->addColumn('Action', function ($row) {
                        $editUrl = asset('resorts_assets/images/edit.svg');
                        $deleteUrl = asset('resorts_assets/images/trash-red.svg');
                        $dropdownId = htmlspecialchars($row->Applicant_id, ENT_QUOTES, 'UTF-8');
                        $notes = htmlspecialchars($row->Notes ?? '', ENT_QUOTES, 'UTF-8'); // Handle null `Notes`
                        $applicantid = htmlspecialchars(base64_encode($row->Applicant_id), ENT_QUOTES, 'UTF-8');
                        $sendInterviewRequest = '';

                        if (!in_array($row->InterviewStatus, ['Slot Booked', 'Invitation Sent', 'Pending Review'])) {
                            $sendInterviewRequest = '<li><a class="dropdown-item userApplicants-btn SortlistedEmployee"
                            data-resort_id="' . $this->resort->resort_id . '"
                            data-applicantstatus_id="'. $row->ApplicantStatus_id.'"
                            data-applicantid="' . base64_encode($row->Applicant_id) . '" href="#">Send Interview Request</a></li>';
                        }

                        $shareLink = '';
                        if ($row->InterviewStatus == "Slot Booked") {
                            $shareLink = '<li>
                                <a class="dropdown-item ApplicantShareLink" data-Interview_id="' . base64_encode($row->Interview_id) . '" href="javascript:void(0)">Add Interview Link</a>
                            </li>';
                        }

                        $viewApplicant = '<li><a class="dropdown-item userApplicants-btn" data-id="' . base64_encode($row->ApplicantStatus_id) . '" href="javascript:void(0)">View Applicant</a></li>';

                        return '
                            <div class="dropdown table-dropdown">
                                <button class="btn btn-secondary dropdown-toggle dots-link" type="button" id="dropdownMenuButton' . $dropdownId . '" data-bs-toggle="dropdown" aria-expanded="false">
                                    <i class="fa-solid fa-ellipsis"></i>
                                </button>
                                <ul class="dropdown-menu " aria-labelledby="dropdownMenuButton' . $dropdownId . '">
                                    ' . $viewApplicant . '
                                    ' . $sendInterviewRequest . '
                                    ' . $shareLink . '
                                </ul>
                            </div>';

                        return $string;
                    })

                        ->rawColumns(['Applicants','Action', 'Stage', 'rank_name', 'Required'])
                    ->make(true);
            }

        $page_title = "Shortlisted Applicants";
        $department_details = ResortDepartment::where('resort_id',$resort_id)->get();

    //   return view("resorts.talentacquisition.vacancies.shortlisted",compact('page_title','id','department_details'));
      return view("resorts.talentacquisition.vacancies.shortlisted",compact('page_title','id','department_details'));

    }

    public function shortlistedapplicantsShareLink(Request $request)
    {

        
        $config = config('settings.Position_Rank');
        $rank = $this->resort->GetEmployee->rank ?? '';

        $resort_id = $this->resort->resort_id;

        // Check if user belongs to HR department — treat them as HR (rank 3) regardless of actual rank
        $employee = $this->resort->GetEmployee ?? null;
        $effectiveRank = $rank;
        if ($employee) {
            $userDeptName = ResortDepartment::where('id', $employee->Dept_id)->value('name') ?? '';
            if (Common::isHRDepartment($employee->Dept_id)) {
                $effectiveRank = 3;
            }
        }

        $SorlistedApplicants = Vacancies::join("applicant_form_data as t1", "t1.Parent_v_id", "=", "vacancies.id")
        ->join("countries as t2", "t2.id", "=", "t1.country")
        ->join('applicant_wise_statuses as t4', function ($join)use($effectiveRank) {
            $join->on('t4.Applicant_id', '=', 't1.id')
                ->whereRaw('t4.id = (
                    SELECT MAX(id)
                    FROM applicant_wise_statuses
                    WHERE Applicant_id = t1.id
                )');
                if($effectiveRank == 3)
                {
                    $join->whereIn('t4.status', ['Sortlisted', 'Sortlisted By Wisdom AI']);
                }
                elseif($effectiveRank == 2)
                {
                    $join->where('t4.status', '=', 'Round');
                    $join->where('t4.As_ApprovedBy', '=', $effectiveRank);
                }
                else
                {
                    $join->where('t4.As_ApprovedBy', '=', $effectiveRank);
                }
        })
        ->leftjoin('applicant_inter_view_details as t3', function ($join) {
            $join->on('t3.Applicant_id', '=', 't1.id')
                ->whereRaw('t3.id = (
                    SELECT MAX(id)
                    FROM applicant_inter_view_details
                    WHERE Applicant_id = t1.id
                )');
                // ->where('t3.MeetingLink','=',"");

        })
        ->leftjoin("resort_positions as t5", "t5.id", "=", "vacancies.position")
        ->where('vacancies.Resort_id', $resort_id)
        // HR and GM see every department's shortlisted applicants; a HOD/XCOM
        // only heads one department and must not see other departments'
        // vacancies. This was missing entirely — any HOD saw every OTHER
        // HOD-approved shortlist resort-wide (e.g. Engineering HOD seeing a
        // Waitress applicant approved by the F&B HOD).
        ->where(function ($q) use ($effectiveRank, $rank, $employee) {
            $hasFullAccess = ($effectiveRank == 3) || ((int) $rank === 8);
            if (!$hasFullAccess) {
                $q->where('t5.dept_id', $employee->Dept_id ?? 0);
            }
        })
        ->selectRaw('
            t1.id as Applicant_id,
            t1.Application_date,
            t1.passport_photo,
            t1.first_name,
            t1.last_name,
            t1.gender,
            t1.created_at,
            t1.mobile_number as Contact,
            t1.email as Email,
            t2.name AS Nationality,
            t2.flag_url,
            t3.InterViewDate,
            t3.ApplicantInterviewtime,
            t3.ResortInterviewtime,
            t3.Status AS InterviewStatus,
            t3.MeetingLink,
            t4.As_ApprovedBy AS ApprovedBy,
            t4.status AS ApplicationStatus,
            t5.position_title as Position,
            t4.id as ApplicantStatus_id,
            t3.id as Interview_id,
            t3.invitation_token
        ')
        ->get()
        ->map(function ($item) {
            $item->applied_date_raw = $item->Application_date; // sortable; AppliedDate below is d M Y text
            $item->AppliedDate = Carbon::parse($item->Application_date)->format('d M Y');

            // Raw date so the table can sort chronologically (formatted d M Y sorts as text).
            $item->interview_date_raw = $item->InterViewDate;
            $item->InterViewDate = $item->InterViewDate ? Carbon::parse($item->InterViewDate)->format('d M Y') : '-';

            $item->MalidivanTime = $item->ResortInterviewtime ?? '-';

            $item->ApplicantTime = $item->ApplicantInterviewtime ?? '-';

            $item->InterviewStatus = $item->InterviewStatus ?? 'Slot Not Booked';

            // Applicant's slot-booking page, same URL the invitation email carries.
            $item->booking_url = $item->invitation_token ? route('resort.interview.invitation.show', $item->invitation_token) : null;

            return $item;
            });
            if($request->ajax())
            {


                    return datatables()->of($SorlistedApplicants)
                    ->addColumn('Applicants', function ($row){
                        $userName = htmlspecialchars(ucfirst($row->first_name . ' ' . $row->last_name), ENT_QUOTES, 'UTF-8');
                            if($row->passport_photo)
                            {
                            $getFileapplicant = Common::GetApplicantAWSFile($row->passport_photo);

                            $getFileapplicant =  $getFileapplicant['NewURLshow'];
                            }
                            else
                            {
                                $getFileapplicant = null;
                            }
                        // data-id must be ApplicantStatus_id (applicant_wise_statuses.id),
                        // not Applicant_id (applicant_form_data.id) — TaUserApplicantsSideBar
                        // filters by the former. This mismatch made clicking the applicant's
                        // name here 404 ("Applicant record not found") while the eye-icon
                        // in the Action column (which already used ApplicantStatus_id) worked.
                        $string = '<div class="tableUser-block">
                            <div class="img-circle"><img src="'.$getFileapplicant.'" alt="user"></div>
                            <span class="userApplicants-btn" data-id="' . base64_encode($row->ApplicantStatus_id) . '">' . $userName . '</span>
                        </div>';
                    return $string;
                    })
                    ->addColumn('Stage', function ($row) use ($config) {
                        $rankName = $config[$row->ApprovedBy] ?? 'HR';
                        $string = '<span class="badge badge-themeBlue">' . $rankName . ' Shortlisted</span>';
                        return $string;
                    })



                    ->addColumn('Action', function ($row) {
                        $ApplicantStatus_id = htmlspecialchars(base64_encode($row->ApplicantStatus_id), ENT_QUOTES, 'UTF-8');
                        $sendInterviewBtn = '';

                        if ($row->InterviewStatus == "Slot Booked")
                        {
                            $sendInterviewBtn = '<a href="'.htmlspecialchars($row->MeetingLink, ENT_QUOTES, 'UTF-8').'" target="_blank" class="btn btn-sm ta-btn-attention me-1" data-bs-toggle="tooltip" data-bs-placement="top" title="Start Interview"><i class="fa-solid fa-video"></i></a>';
                        }
                        elseif ($row->InterviewStatus == "Pending Review")
                        {
                            $sendInterviewBtn = '<a href="javascript:void(0)" class="btn btn-sm ta-badge-muted me-1" data-bs-toggle="tooltip" data-bs-placement="top" title="Pending Review - Email Not Sent Yet"><i class="fa-solid fa-hourglass-half"></i></a>';
                        }
                        elseif ($row->InterviewStatus == "Invitation Sent")
                        {
                            $sendInterviewBtn = '<a href="javascript:void(0)" class="btn btn-sm ta-badge-muted me-1" data-bs-toggle="tooltip" data-bs-placement="top" title="Invitation Sent - Awaiting Response"><i class="fa-solid fa-clock"></i></a>';
                        }
                        elseif ($row->InterviewStatus == "Invitation Rejected")
                        {
                            $sendInterviewBtn = '<a href="javascript:void(0)" class="btn btn-sm ta-badge-muted me-1" data-bs-toggle="tooltip" data-bs-placement="top" title="Invitation Declined by Candidate"><i class="fa-solid fa-xmark"></i></a>';
                        }
                        else
                        {
                            $sendInterviewBtn = '<a href="javascript:void(0)" class="btn btn-sm ta-badge-muted me-1" data-bs-toggle="tooltip" data-bs-placement="top" title="No Slot Found"><i class="fa-solid fa-calendar-xmark"></i></a>';
                        }

                        $extra = '';
                        // Reschedule: any interview that already has a slot (same row is reused server-side).
                        if ($row->Interview_id && in_array($row->InterviewStatus, ['Pending Review', 'Invitation Sent', 'Slot Booked', 'Invitation Rejected'], true)) {
                            $extra .= '<a href="javascript:void(0)" class="btn btn-sm ta-btn-secondary RescheduleInterview ms-1" data-interview_id="'.e(base64_encode($row->Interview_id)).'" data-bs-toggle="tooltip" data-bs-placement="top" title="Reschedule Interview"><i class="fa-solid fa-calendar-days"></i></a>';
                        }
                        // Booking link the candidate uses to accept/decline the slot.
                        if ($row->booking_url && in_array($row->InterviewStatus, ['Pending Review', 'Invitation Sent'], true)) {
                            $extra .= '<a href="javascript:void(0)" class="btn btn-sm ta-btn-secondary CopyBookingLink ms-1" data-link="'.e($row->booking_url).'" data-bs-toggle="tooltip" data-bs-placement="top" title="Copy Booking Link"><i class="fa-solid fa-link"></i></a>';
                        }
                        $extra .= '<a href="javascript:void(0)" class="btn btn-sm ta-btn-secondary RemoveFromShortlist ms-1" data-id="'.$ApplicantStatus_id.'" data-bs-toggle="tooltip" data-bs-placement="top" title="Remove from Shortlist"><i class="fa-solid fa-user-xmark"></i></a>';

                        return $sendInterviewBtn . '<a href="javascript:void(0)" class="btn btn-sm ta-btn-secondary userApplicants-btn" data-id="'.$ApplicantStatus_id.'" data-bs-toggle="tooltip" data-bs-placement="top" title="View Applicant"><i class="fa-solid fa-eye"></i></a>' . $extra;
                    })

                        ->rawColumns(['Applicants','Action', 'Stage', 'rank_name', 'Required'])
                    ->make(true);
            }
       $EmailTamplete = TaEmailTemplate::where('Resort_id',$this->resort->resort_id)->orderByDesc("id")->get();
        $page_title = "Shortlisted Applicants To Share Link";
      return view("resorts.talentacquisition.vacancies.SortlistedapplicantLinkShare",compact('page_title','EmailTamplete'));
    }

    public function UpcomingApplicants(Request $request)
    {
        if($request->ajax())
        {

                $config = config('settings.Position_Rank');
                $rank = $this->resort->GetEmployee->rank;

                $resort_id = $this->resort->resort_id;

                // Check if user belongs to HR department — treat them as HR (rank 3) regardless of actual rank
                $employee = $this->resort->GetEmployee ?? null;
                $effectiveRank = $rank;
                if ($employee) {
                    $userDeptName = ResortDepartment::where('id', $employee->Dept_id)->value('name') ?? '';
                    if (Common::isHRDepartment($employee->Dept_id)) {
                        $effectiveRank = 3;
                    }
                }

                        $UplcomingApplicants = Vacancies::join("applicant_form_data as t1", "t1.Parent_v_id", "=", "vacancies.id")
                            ->join("countries as t2", "t2.id", "=", "t1.country")
                            ->join('applicant_wise_statuses as t4', function ($join) use($effectiveRank) {
                                $join->on('t4.Applicant_id', '=', 't1.id')
                                    ->whereRaw('t4.id = (
                                        SELECT MAX(id)
                                        FROM applicant_wise_statuses
                                        WHERE Applicant_id = t1.id
                                    )')
                                    ->whereIn('t4.status', ['Sortlisted','Complete','Round']);

                                // HR sees all, others only see their own round
                                if ($effectiveRank != 3) {
                                    $join->where('t4.As_ApprovedBy', '=', $effectiveRank);
                                }
                            })
                            ->join('applicant_inter_view_details as t3', function ($join) {
                                $join->on('t3.Applicant_id', '=', 't1.id')
                                    ->whereRaw('t3.id = (
                                        SELECT MAX(id)
                                        FROM applicant_inter_view_details
                                        WHERE Applicant_id = t1.id
                                    )');
                            })

                            ->join("resort_positions as t5", "t5.id", "=", "vacancies.position")
                            ->where('t3.MeetingLink','!=',null)
                            ->where('t3.Status', 'Slot Booked')
                            ->whereBetween('t3.InterViewDate', [Carbon::today(), Carbon::today()->addDays(7)]) // Upcoming 7 days
                            ->where('vacancies.Resort_id', $resort_id)
                            ->selectRaw('
                                t1.id as Applicant_id,
                                t1.Application_date,
                                t1.passport_photo,
                                t1.first_name,
                                t1.last_name,
                                t1.gender,
                                t1.created_at,
                                t1.mobile_number as Contact,
                                t1.email as Email,
                                t2.name AS Nationality,
                                t3.InterViewDate,
                                t3.ApplicantInterviewtime,
                                t3.ResortInterviewtime,
                                t3.Status AS InterviewStatus,
                                t3.MeetingLink,
                                t4.As_ApprovedBy AS ApprovedBy,
                                t4.status AS ApplicationStatus,
                                t5.position_title as Position,
                                t4.id as ApplicantStatus_id,
                                t3.id as Interview_id
                            ')
                            ->get()
                            ->map(function ($item) use($config) {
                                $item->profileImg = $this->applicantPhotoUrl($item->passport_photo);
                                // Raw dates so the table can sort chronologically (formatted d M Y sorts as text).
                                $item->applied_date_raw = $item->Application_date;
                                $item->AppliedDate = Carbon::parse($item->Application_date)->format('d M Y');

                                $item->interview_date_raw = $item->InterViewDate;
                                $item->InterViewDate = $item->InterViewDate ? Carbon::parse($item->InterViewDate)->format('d M Y') : '-';

                                $item->MalidivanTime = $item->ResortInterviewtime ?? '-';

                                $item->ApplicantTime = $item->ApplicantInterviewtime ?? '-';

                                $item->InterviewStatus = $item->InterviewStatus ?? 'Slot Not Booked';
                                $item->rank_name = $config[$item->ApprovedBy] ?? 'Unknown Rank';
                                return $item;
                                });

                return datatables()->of($UplcomingApplicants)
                ->addColumn('Applicants', function ($row){
                    $userName = htmlspecialchars(ucfirst($row->first_name . ' ' . $row->last_name), ENT_QUOTES, 'UTF-8');
                    $photo = $this->applicantPhotoUrl($row->passport_photo);
                    $string = '<div class="tableUser-block">
                        <div class="img-circle"><img src="'.$photo.'" alt="user"></div>
                        <span class="userApplicants-btn" data-id="' . base64_encode($row->ApplicantStatus_id) . '">' . $userName . '</span>
                    </div>';
                return $string;
                })
                ->addColumn('Stage', function ($row) {
                    // Define badge themes for each applicant status
                    $badgeThemes = [
                        'Sortlisted' => 'badge-themeBlue',
                        'Round' => [
                            2 => 'badge-themePurple', // GM Round
                            3 => 'badge-themeBlue',   // HR Round
                            8 => 'badge-themePink',   // Final Round
                        ],
                        'Selected' => 'badge-themeSuccess',
                        'Rejected' => 'badge-themeDanger',
                        'Complete' => 'badge-themeGreen',
                        'Pending' => 'badge-themeOrange',
                    ];

                    // Determine the badge theme based on status and approved level
                    if (isset($badgeThemes[$row->ApplicationStatus])) {
                        if (is_array($badgeThemes[$row->ApplicationStatus])) {
                            // Fetch theme based on approved level for 'Round'
                            $theme = $badgeThemes[$row->ApplicationStatus][$row->ApprovedBy] ?? 'badge-themeDefault';
                        } else {
                            // Fetch static theme for other statuses
                            $theme = $badgeThemes[$row->ApplicationStatus];
                        }
                    } else {
                        // Default badge theme
                        $theme = 'badge-themeDefault';
                    }

                    // Generate the badge HTML
                    $badgeText = $row->rank_name . ' ' . ucfirst($row->ApplicationStatus);
                    $string = "<span class='badge $theme'>$badgeText</span>";

                    return $string;
                })



                ->addColumn('Link', function ($row) {

                        $string = '<a target="_blank" href="' . $row->MeetingLink . '"> <span class="badge badge-success">Link</span></a>';

                    return $string;
                })

                    ->rawColumns(['Applicants','Link', 'Stage', 'rank_name', 'Required'])
                ->make(true);
        }
        $page_title = "Upcoming Interview";
        return view("resorts.talentacquisition.vacancies.UpcomingInterview",compact('page_title'));
    }


    public function RejactedApplicants(Request $request)
    {

        if($request->ajax())
        {
                $config = config('settings.Position_Rank');
                $rank = $this->resort->GetEmployee->rank;

                $resort_id = $this->resort->resort_id;
                        $UplcomingApplicants = Vacancies::join("applicant_form_data as t1", "t1.Parent_v_id", "=", "vacancies.id")
                            ->join("countries as t2", "t2.id", "=", "t1.country")
                            ->join('applicant_wise_statuses as t4', function ($join) {
                                $join->on('t4.Applicant_id', '=', 't1.id')
                                    ->whereRaw('t4.id = (
                                        SELECT MAX(id)
                                        FROM applicant_wise_statuses
                                        WHERE Applicant_id = t1.id
                                    )')
                                    ->where('t4.status', '=', 'Sortlisted');
                            })
                            ->join('applicant_inter_view_details as t3', function ($join) {
                                $join->on('t3.Applicant_id', '=', 't1.id')
                                    ->whereRaw('t3.id = (
                                        SELECT MAX(id)
                                        FROM applicant_inter_view_details
                                        WHERE Applicant_id = t1.id
                                    )');
                            })

                            ->join("resort_positions as t5", "t5.id", "=", "vacancies.position")
                            ->where('t3.MeetingLink','!=',null)
                            ->where('t3.Status', 'Slot Booked')
                            ->whereBetween('t3.InterViewDate', [Carbon::today(), Carbon::today()->addDays(7)]) // Upcoming 7 days
                            ->where('vacancies.Resort_id', $resort_id)
                            ->selectRaw('
                                t1.id as Applicant_id,
                                t1.Application_date,
                                t1.passport_photo,
                                t1.first_name,
                                t1.last_name,
                                t1.gender,
                                t1.mobile_number as Contact,
                                t1.email as Email,
                                t2.name AS Nationality,
                                t3.InterViewDate,
                                t3.ApplicantInterviewtime,
                                t3.ResortInterviewtime,
                                t3.Status AS InterviewStatus,
                                t3.MeetingLink,
                                t4.As_ApprovedBy AS ApprovedBy,
                                t4.status AS ApplicationStatus,
                                t5.position_title as Position,
                                t4.id as ApplicantStatus_id,
                                t3.id as Interview_id
                            ')
                            ->get()
                            ->map(function ($item) {
                                $item->applied_date_raw = $item->Application_date; // sortable; AppliedDate below is d M Y text
                                $item->AppliedDate = Carbon::parse($item->Application_date)->format('d M Y');

                                $item->InterViewDate = $item->InterViewDate ? Carbon::parse($item->InterViewDate)->format('d M Y') : '-';

                                $item->MalidivanTime = $item->ResortInterviewtime ?? '-';

                                $item->ApplicantTime = $item->ApplicantInterviewtime ?? '-';

                                $item->InterviewStatus = $item->InterviewStatus ?? 'Slot Not Booked';

                                return $item;
                                });

                return datatables()->of($UplcomingApplicants)
                ->addColumn('Applicants', function ($row){
                    $userName = htmlspecialchars(ucfirst($row->first_name . ' ' . $row->last_name), ENT_QUOTES, 'UTF-8');
                    $photo = $this->applicantPhotoUrl($row->passport_photo);
                    $string = '<div class="tableUser-block">
                        <div class="img-circle"><img src="'.  $photo.'" alt="user"></div>
                        <span class="userApplicants-btn" data-id="' . base64_encode($row->ApplicantStatus_id) . '">' . $userName . '</span>
                    </div>';
                return $string;
                })
                ->addColumn('Stage', function ($row){
                    $userName = htmlspecialchars(ucfirst($row->first_name . ' ' . $row->last_name), ENT_QUOTES, 'UTF-8');

                    $string = ' <span class="badge badge-themeBlue">HR Sortlisted</span>';
                return $string;
                })



                ->addColumn('Link', function ($row) 
                {

                    $string = '<a target="_blank" href="' . $row->MeetingLink . '"> <span class="badge badge-success">Link</span></a>';
                    return $string;
                })
                ->rawColumns(['Applicants','Link', 'Stage', 'rank_name', 'Required'])
                ->make(true);
        }
        $page_title = "Rejected Applicants";
        return view("resorts.talentacquisition.vacancies.UpcomingInterview",compact('page_title'));
    }

    public function AddInterViewLink(Request $request)
    {
       
            DB::beginTransaction();
            $resort_id =$this->resort->resort_id;
            $Interview_id = base64_decode($request->Interview_id);
            $round = $request->Round;
            $Interview_type = $request->InterviewType;

            // Scope by resort_id — this previously matched on id alone, so a
            // client could write a meeting link onto any other resort's
            // interview record (and it would emit the email below using the
            // victim's applicant data).
            $ApplicantInterViewDetails = ApplicantInterViewDetails::where('id', $Interview_id)
                ->where('resort_id', $resort_id)
                ->first();
            if (!$ApplicantInterViewDetails) {
                DB::rollBack();
                return response()->json(['error' => 'Interview record not found'], 404);
            }
            // Audit run-5 N3/W7: the interview's applicant and status row must match, and only HR,
            // the assigned interviewer or the holder of that round may change its link.
            $linkApplicant = \App\Models\Applicant_form_data::where('id', $ApplicantInterViewDetails->Applicant_id)->where('resort_id', $resort_id)->first();
            $linkStatus = $linkApplicant ? \App\Models\ApplicantWiseStatus::where('id', $ApplicantInterViewDetails->ApplicantStatus_id)
                ->where('Applicant_id', $linkApplicant->id)->first() : null;
            if (!$linkStatus) {
                DB::rollBack();
                return response()->json(['error' => 'Interview record not found'], 404);
            }
            if (!Common::canManageEmployeeRecords() && (int) $ApplicantInterViewDetails->interviewer_id !== (int) $this->resort->id
                && !ApplicantsController::holdsRound($this->resort, $linkStatus->As_ApprovedBy, $linkApplicant)) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'You are not authorized to change this interview.'], 403);
            }
            // Only https:// links (T-07): rendered later as a raw <a href>.
            $ApplicantInterViewDetails->update(['MeetingLink' => str_starts_with((string) $request->MeetingLink, 'https://') ? $request->MeetingLink : '']);
            DB::commit();

            $resort_details = Resort::find($resort_id); // Use find() instead of where()->get() for a single result.
            // dd($resort_details);
            if (!$resort_details) {
                return response()->json(['error' => 'Organization not found'], 404);
            }
            // End mail code

            $Final_response_data = Vacancies::join("applicant_form_data as t1", "t1.Parent_v_id", "=", "vacancies.id")
            ->join("countries as t2", "t2.id", "=", "t1.country")
            ->join('applicant_wise_statuses as t4', function ($join) 
            {
                $join->on('t4.Applicant_id', '=', 't1.id');
            })

            ->Join('applicant_inter_view_details as t3', function ($join) {
                $join->on('t3.Applicant_id', '=', 't1.id')
                    ->whereRaw('t3.id = (
                        SELECT MAX(id)
                        FROM applicant_inter_view_details
                        WHERE Applicant_id = t1.id
                    )');
            })
            ->join("resort_positions as t5", "t5.id", "=", "vacancies.position")
            ->join("resort_departments as t6", "t6.id", "=", "t5.dept_id")
            ->where('t1.id',$ApplicantInterViewDetails->Applicant_id)
            ->where('t4.id',$ApplicantInterViewDetails->ApplicantStatus_id)
            ->selectRaw('
                t1.id as Applicant_id,
                t1.Application_date,
                t1.passport_photo,
                t1.first_name,
                t1.last_name,
                t1.gender,
                t1.mobile_number as Contact,
                t1.email as Email,
                t2.name AS Nationality,
                t3.InterViewDate,
                t3.ApplicantInterviewtime,
                t3.ResortInterviewtime,
                t3.Status AS InterviewStatus,
                t3.MeetingLink,
                t4.As_ApprovedBy AS ApprovedBy,
                t4.status AS ApplicationStatus,
                t5.position_title as Position,
                t4.id as ApplicantStatus_id,
                t6.name as Department
            ')
            ->first();
            if (!$Final_response_data) {
                return response()->json(['success' => false, 'message' => 'Interview details not found.'], 404);
            }
            $InterViewDate = Carbon::parse($Final_response_data->InterViewDate)->format('Y-m-d');
            $FianlResponse ='';
            if($Final_response_data)
            {
                $FianlResponse ='<tr>
                <th>Name:</th>
                <td>'.e(ucfirst($Final_response_data->first_name.' '.$Final_response_data->last_name)).'</td>
            </tr>
            <tr>
                <th>Position:</th>
                <td>'.$Final_response_data->Position.'</td>
            </tr>
            <tr>
                <th>Department:</th>
                <td>'.$Final_response_data->Department.'</td>
            </tr>
            <tr>
                <th>Interview Date:</th>
                <td>'.$InterViewDate.'</td>
            </tr>
            <tr>
                <th>Malidivan Time:</th>
                <td>'.$Final_response_data->ResortInterviewtime.'</td>
            </tr>
             <tr>
                <th>Applicant Time:</th>
                <td>'.$Final_response_data->ApplicantInterviewtime.'</td>
            </tr><tr>
                <th>Interview Link:</th>
                <td>'.$Final_response_data->MeetingLink.'</td>
            </tr>';
            }
           
            $dynamic_data = [
                'candidate_name' => $Final_response_data->first_name . ' ' . $Final_response_data->last_name,
                'position_title' => $Final_response_data->Position,
                'department' => $Final_response_data->Department,
                'resort_name' => $resort_details->resort_name,
                'interview_date' => Carbon::parse($InterViewDate)->format('d M Y'),
                'interview_time' => $Final_response_data->ApplicantInterviewtime,
                'interview_link' => $Final_response_data->MeetingLink,  // Can be added based on your logic
                'interview_type' =>  $Interview_type,
                'interview_round'=> $round,
            ];
            // dd($Final_response_data);
            $recipientEmail = $Final_response_data->Email;
            $templateId = $request->EmailTemplate;

            $emailWarning = '';
            try {
                $result = Common::sendTemplateEmail("TalentAcquisition",$templateId, $recipientEmail, $dynamic_data);
                if ($result !== true) {
                    $emailWarning = ' (Email could not be sent)';
                    \Log::warning("Interview link email failed: " . $result);
                }
            } catch (\Exception $e) {
                $emailWarning = ' (Email could not be sent)';
                \Log::warning("Interview link email exception: " . $e->getMessage());
            }

            // Get effective rank for Todo data (EXCOM in HR → rank 3, etc.)
            $rank = $this->resort->GetEmployee->rank ?? null;
            $effectiveRank = $rank;
            if ($rank && !in_array($rank, [3, 7, 8])) {
                $empDeptName = \App\Models\ResortDepartment::where('id', $this->resort->GetEmployee->Dept_id)->value('name');
                if (Common::isHRDepartment($this->resort->GetEmployee->Dept_id)) {
                    $effectiveRank = 3;
                }
            }
            $TodoDataview = null;
            if ($effectiveRank) {
                $TodoData = Common::GmApprovedVacancy($resort_id, $effectiveRank);
                $TodoDataview = view('resorts.renderfiles.TaTodoList', compact('TodoData'))->render();
            }

            return response()->json(['success' =>true,'Final_response_data'=>$FianlResponse, 'TodoDataview' => $TodoDataview, 'message' => 'Meeting Link Added successfully!' . $emailWarning], 200);
            
         try
        {}
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Upload  data'], 500);
        }
    }

    /**
     * Advance a vacancy's out-of-budget justification through the same
     * HR -> Finance -> GM chain manning budgets already use (see
     * ResortAllNotificationController::SendToFinance()/ReviseBudget() and
     * BudgetController::approveBudget() — same role gating and status
     * vocabulary, applied to a single vacancy instead of a whole
     * department's manning_responses rows for a year).
     *
     * Body: vacancy_id, action ('forward'|'reject'|'approve'), comment (optional).
     * - forward: HR moves Pending -> Finance; Finance moves Finance -> GM.
     * - reject: any non-GM stage sends it back to the requesting HOD with a
     *   comment (mirrors ReviseBudget) — out_of_budget_status = 'Rejected'.
     * - approve: GM only, terminal — out_of_budget_status = 'Approved', the
     *   vacancy proceeds as if it were within budget.
     */
    public function processOutOfBudgetReview(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'vacancy_id' => 'required|integer',
            'action' => 'required|string|in:forward,reject,approve',
            'comment' => 'nullable|string|max:2000',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'msg' => $validator->errors()->first()], 400);
        }

        $resort = Auth::guard('resort-admin')->user();
        $resort_id = $resort->resort_id;
        $action = $request->action;

        $vacancy = Vacancies::where('id', $request->vacancy_id)
            ->where('Resort_id', $resort_id)
            ->whereNotNull('out_of_budget_status')
            ->first();
        if (!$vacancy) {
            return response()->json(['success' => false, 'msg' => 'Vacancy with a pending out-of-budget review not found.'], 404);
        }

        $employeeRankPosition = Common::getEmployeeRankPosition($resort->GetEmployee);
        $role = $employeeRankPosition['position'] ?? null;

        // TA audit M10: Pending (HR) -> Finance -> GM -> Approved / Rejected. Each stage is acted on by its own role
        // only, and Approved / Rejected are final.
        $stageOwner = ['Pending' => 'HR', 'Finance' => 'Finance', 'GM' => 'GM'][$vacancy->out_of_budget_status] ?? null;
        if ($stageOwner === null) {
            return response()->json(['success' => false, 'msg' => 'This out-of-budget review is already decided.'], 422);
        }
        if ($role !== $stageOwner) {
            return response()->json(['success' => false, 'msg' => 'This request is not awaiting your review stage.'], 403);
        }

        if ($action === 'approve') {
            if ($role !== 'GM') {
                return response()->json(['success' => false, 'msg' => 'Only GM can approve an out-of-budget request.'], 403);
            }
            $vacancy->out_of_budget_status = 'Approved';
            $vacancy->out_of_budget_comment = $request->comment;
            $vacancy->save();

            try {
                $hod = Common::FindResortHODDepartment($resort_id, $vacancy->department);
                Common::notifyEmployees(
                    $resort_id,
                    $hod ? [$hod->id] : [],
                    'Out-of-Budget Vacancy Approved',
                    'Your out-of-budget vacancy request has been approved by GM.',
                    'WorkForce Planning',
                    $vacancy->id
                );
            } catch (\Exception $e) {
                \Log::warning('Out-of-budget approve notify failed: ' . $e->getMessage());
            }

            return response()->json(['success' => true, 'msg' => 'Out-of-budget request approved.']);
        }

        if ($action === 'reject') {
            if (!in_array($role, ['HR', 'Finance', 'GM'], true)) {
                return response()->json(['success' => false, 'msg' => 'Not authorised to reject this request.'], 403);
            }
            $vacancy->out_of_budget_status = 'Rejected';
            $vacancy->out_of_budget_comment = $request->comment;
            $vacancy->save();

            try {
                $hod = Common::FindResortHODDepartment($resort_id, $vacancy->department);
                Common::notifyEmployees(
                    $resort_id,
                    $hod ? [$hod->id] : [],
                    'Out-of-Budget Vacancy Rejected',
                    'Your out-of-budget vacancy request was rejected' . ($request->comment ? (': ' . $request->comment) : '.'),
                    'WorkForce Planning',
                    $vacancy->id
                );
            } catch (\Exception $e) {
                \Log::warning('Out-of-budget reject notify failed: ' . $e->getMessage());
            }

            return response()->json(['success' => true, 'msg' => 'Out-of-budget request rejected.']);
        }

        // forward
        if ($role === 'HR' && $vacancy->out_of_budget_status === 'Pending') {
            $vacancy->out_of_budget_status = 'Finance';
            $vacancy->save();
            $recipientIds = Common::getResortFinanceEmployeeIds($resort_id);
            $nextStage = 'Finance';
        } elseif ($role === 'Finance' && $vacancy->out_of_budget_status === 'Finance') {
            $vacancy->out_of_budget_status = 'GM';
            $vacancy->save();
            $recipientIds = Common::getResortGmEmployeeIds($resort_id);
            $nextStage = 'GM';
        } else {
            return response()->json([
                'success' => false,
                'msg' => 'This request is not awaiting your review stage.',
            ], 403);
        }

        try {
            Common::notifyEmployees(
                $resort_id,
                $recipientIds,
                'Out-of-Budget Vacancy Needs Review',
                'An out-of-budget vacancy request has been forwarded to ' . $nextStage . ' for review.',
                'WorkForce Planning',
                $vacancy->id
            );
        } catch (\Exception $e) {
            \Log::warning('Out-of-budget forward notify failed: ' . $e->getMessage());
        }

        return response()->json(['success' => true, 'msg' => 'Forwarded to ' . $nextStage . '.']);
    }

    /**
     * Per-stage signature blocks for the hiring approval letter — one
     * entry per approval-chain stage that recorded a frozen signature
     * (Common::snapshotSignature(), captured in
     * ConfigController::TaApprovedVcanciesNotification() at the moment
     * each rank approved). Never re-derives from the live
     * ResortAdmin.signature_img. Same pattern as
     * TransferController::buildTransferSignatures().
     *
     * $vacancy->children() joins on the wrong key (parent_ta_id compared
     * directly against vacancies.id, which is never correct — it should
     * go through t_anotification_parents.V_id first) so this queries the
     * correct path directly instead of relying on that relation.
     *
     * Falls back to a single letterhead-style entry (no image, typed name
     * only) so the letter's signature section is never silently blank.
     */
    private function buildVacancySignatures(Vacancies $vacancy, array $letterhead): array
    {
        // vacancies.Resort_id — capital R, unlike most other tables in
        // this app. $vacancy->resort_id (lowercase) silently reads as
        // null instead of erroring, so this is easy to get wrong.
        $parentIds = TAnotificationParent::where('V_id', $vacancy->id)
            ->where('Resort_id', $vacancy->Resort_id)
            ->pluck('id');

        $signatures = TAnotificationChild::whereIn('Parent_ta_id', $parentIds)
            ->whereNotNull('signature_name')
            ->orderBy('Approved_By')
            ->get()
            ->map(fn ($child) => [
                'name'          => $child->signature_name,
                'signature_img' => $child->signature_img,
                'timestamp'     => $child->signed_at,
            ])
            ->values()
            ->all();

        if (empty($signatures)) {
            $signatures[] = [
                'name'          => $letterhead['signatoryName'] ?: 'Human Resources Department',
                'signature_img' => null,
                'timestamp'     => null,
            ];
        }

        return $signatures;
    }

    /**
     * Download the hiring request's approval letter — only once the
     * request has completed its full approval chain (the final-rank child
     * row was actually forwarded, i.e. Common::TaFinalApproval() was
     * reached — same condition ConfigController::
     * TaApprovedVcanciesNotification() uses to decide "isFinalApproval").
     */
    public function downloadHiringApprovalLetter($id)
    {
        // vacancies.Resort_id — capital R (see buildVacancySignatures()).
        $vacancy = Vacancies::with(['Getposition', 'Getdepartment', 'resortAdmin'])
            ->where('Resort_id', $this->resort->resort_id)
            ->find($id);

        if (!$vacancy) {
            abort(404);
        }

        $resortId = $vacancy->Resort_id;

        $parentIds = TAnotificationParent::where('V_id', $vacancy->id)
            ->where('Resort_id', $resortId)
            ->pluck('id');

        $finalRank = Common::TaFinalApproval($resortId);
        $fullyApproved = TAnotificationChild::whereIn('Parent_ta_id', $parentIds)
            ->where('Approved_By', $finalRank)
            ->where('status', 'ForwardedToNext')
            ->exists();

        if (!$fullyApproved) {
            abort(403, 'This hiring request has not completed its approval chain yet.');
        }

        $resort = Resort::find($resortId);
        $letterhead = Common::getLetterheadData($resortId);

        $pdf = Pdf::loadView('resorts.talentacquisition.vacancies.hiring_approval_pdf', [
            'vacancy'        => $vacancy,
            'resort'         => $resort,
            'resortLogo'     => Common::GetResortLogo($resortId),
            'letterhead'     => $letterhead,
            'signatures'     => $this->buildVacancySignatures($vacancy, $letterhead),
        ])->setPaper('a4', 'portrait');
        $pdf->getDomPDF()->getOptions()->set('isRemoteEnabled', true);

        return $pdf->download('Hiring_Approval_' . $vacancy->id . '.pdf');
    }

}

<?php
namespace App\Http\Controllers\Resorts;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Models\ManningandbudgetingConfigfiles;
use App\Jobs\ConsolidateBudgetImportJob;
use App\Imports\ConsolidateBudgetImport;
use Maatwebsite\Excel\Facades\Excel;
use App\Models\StoreConsolidateBudgetParent;
use App\Models\StoreConsolidateBudgetChild;
use App\Models\StoreManningResponseParent;
use App\Models\StoreManningResponseChild;
use App\Models\ResortDivision;
use App\Models\Employee;
use App\Models\ResortDepartment;
use App\Models\ResortPosition;
use App\Models\ResortBudgetCost;
use App\Models\EmployeeAllowance;
use App\Helpers\Common;
use App\Models\ManningResponse;
use App\Models\PositionMonthlyData;
use URL;
use DB;
use Validator;
use Auth;
use Carbon\Carbon;
use App\Models\BudgetStatus;
use App\Models\ResortsChildNotifications;
use App\Models\ResortVacantBudgetCostAssignment;
use App\Models\ResortSection;
use App\Models\ResortEmployeeBudgetCostConfiguration;
use App\Models\ResortVacantBudgetCost;
use App\Models\ResortVacantBudgetCostConfiguration;
use App\Models\ResortSiteSettings;
use App\Models\PublicHoliday;
use App\Models\Resort;
use Barryvdh\DomPDF\Facade\Pdf;


class BudgetController extends Controller
{
    protected $resort;

    public function __construct()
    {
        $this->resort = $resortId = auth()->guard('resort-admin')->user();
        if(!$this->resort) return;
    }

    public function ViewManning(Request $request)
    {
        $page_title = 'View Manning';
        $year = $request->input('year') ?? date('Y');
        $resortId = auth()->guard('resort-admin')->user()->resort_id;
        $employeeRankPosition = Common::getEmployeeRankPosition( $this->resort->getEmployee);

        // Tab key (permanent / nonpermanent / all), not a raw category — each
        // maps to the set of employment_type categories that tab's content
        // needs. See build spec item 2.1. Only manning.blade.php's tab bar
        // links here, so no back-compat needed for the old employment_type
        // param name.
        $categoryView = $request->input('category_view', 'permanent');
        $categories = match ($categoryView) {
            'nonpermanent' => ['Casual', 'Intern'],
            'all'          => ['Permanent', 'Casual', 'Intern'],
            default        => ['Permanent'],
        };

        $dataByCategory = [];
        foreach ($categories as $cat) {
            $dataByCategory[$cat] = $this->resolveManningCategoryData($cat, $year, $resortId, $employeeRankPosition);
        }

        // Flat back-compat variables for the 'permanent' tab — identical
        // shape/behavior to what this method always returned for a single
        // category, so nothing downstream that only ever renders Permanent
        // needs to change.
        $primary           = $dataByCategory[$categories[0]];
        $departmentsData   = $primary['departmentsData'];
        $summary           = $primary['summary'];
        $isBudgetCompleted = $primary['isBudgetCompleted'];
        $Budget_id         = $primary['Budget_id'];
        $Message_id        = $primary['Message_id'];
        $employmentType    = $categories[0];

        return view('resorts.budget.manning', compact(
            'page_title',
            'Budget_id',
            'Message_id',
            'resortId',
            'departmentsData',
            'summary',
            'year',
            'employeeRankPosition',
            'isBudgetCompleted',
            'employmentType',
            'dataByCategory',
            'categories',
            'categoryView'
        ));
    }

    /**
     * Single-category worker behind ViewManning() — extracted verbatim
     * (see build spec item 2.1) so the "3 tabs → up to 3 categories" fan-out
     * can call this once per category instead of duplicating ~400 lines of
     * batch-prefetch logic per tab.
     */
    private function resolveManningCategoryData($employmentType, $year, $resortId, $employeeRankPosition)
    {
        $Budget_id = $data['manning_response_id'] ?? null;
        $Message_id = $data['Message_id'] ?? null;
        $departmentsData = collect();
        $rank = config('settings.Position_Rank');

        if(($employeeRankPosition['position'] != "HR" && ($employeeRankPosition['rank'] != "HOD" || $employeeRankPosition['rank'] != "XCOM" )) && ($employeeRankPosition['position'] != "GM" && ($employeeRankPosition['rank'] != "HOD" || $employeeRankPosition['rank'] != "XCOM" )) && ($employeeRankPosition['position'] != "Finance" && ($employeeRankPosition['rank'] != "HOD" || $employeeRankPosition['rank'] != "XCOM" ))) {
            $departments = ResortDepartment::where('id',$this->resort->getEmployee->Dept_id)->where('resort_id', $resortId)->get();
        }elseif($employeeRankPosition['position'] == "Finance" && ($employeeRankPosition['rank'] == "HOD" || $employeeRankPosition['rank'] == "XCOM" )){
            $employeeDeptId = $this->resort->getEmployee->Dept_id;
            // Get all Finance/GM approved dept ids
            // Scoped to the same employment_type as the rest of this page —
            // otherwise a dept could appear in this Finance-role list off
            // the back of, say, its Casual budget reaching Finance, while
            // the page then renders that dept's (unrelated) Permanent
            // content. Product may eventually want "any type reaching
            // Finance/GM" to surface the dept regardless of which tab is
            // open — flagged, not decided here.
            $manningResponseDeptsId = ManningResponse::where('year', $year)
                ->where('resort_id', $resortId)
                ->where('employment_type', $employmentType)
                ->whereIn('budget_process_status', ['Finance', 'GM'])
                ->pluck('dept_id')
                ->toArray();

            // If no finance/GM dept found → fallback to employee dept
            $deptIds = !empty($manningResponseDeptsId)
                ? $manningResponseDeptsId
                : [$employeeDeptId];

            // Final optimized department fetch
            $departments = ResortDepartment::where('resort_id', $resortId)
                ->whereIn('id', $deptIds)
                ->get();

        }elseif($employeeRankPosition['position'] == "GM" && ($employeeRankPosition['rank'] == "HOD" || $employeeRankPosition['rank'] == "XCOM" )){
            $employeeDeptId = $this->resort->getEmployee->Dept_id;
            // Get all Finance/GM approved dept ids
            // Same employment_type scoping/caveat as the Finance branch above.
            $manningResponseDeptsId = ManningResponse::where('year', $year)
                ->where('resort_id', $resortId)
                ->where('employment_type', $employmentType)
                ->where('budget_process_status', 'GM')
                ->pluck('dept_id')
                ->toArray();

            // If no finance/GM dept found → fallback to employee dept
            $deptIds = !empty($manningResponseDeptsId)
                ? $manningResponseDeptsId
                : [$employeeDeptId];

            // Final optimized department fetch
            $departments = ResortDepartment::where('resort_id', $resortId)
                ->whereIn('id', $deptIds)
                ->get();
        }
        else
        {
            $departments = ResortDepartment::where('resort_id', $resortId)->get();
        }

        // Batch-prefetch every relation the inner loop needs ONCE per request
        // (was firing 4–5 queries per position × N positions × N departments,
        // which made the page sit on a "loading…" spinner for 30–60 s+).
        $departmentIds = $departments->pluck('id')->all();

        // Restrict pmd join to ONLY this year's manning_responses. Without
        // this, MAX(pmd.vacantcount/headcount) below aggregates across pmd
        // rows for every year the position has ever existed in — so a
        // position with vacantcount=10 in 2025 and 2 in 2027 returns 10
        // when viewing year=2027.
        $manningResponseIdsForYear = ManningResponse::where('year', $year)
            ->where('resort_id', $resortId)
            ->where('employment_type', $employmentType)
            ->whereIn('dept_id', $departmentIds)
            ->pluck('id')
            ->all();

        $allPositionsRaw = DB::table('resort_positions as p')
            ->leftJoin('position_monthly_data as pmd', function ($join) use ($manningResponseIdsForYear) {
                $join->on('p.id', '=', 'pmd.position_id');
                if (!empty($manningResponseIdsForYear)) {
                    $join->whereIn('pmd.manning_response_id', $manningResponseIdsForYear);
                } else {
                    // No manning_responses for this year → pmd contributes nothing
                    $join->whereRaw('1 = 0');
                }
            })
            ->leftJoin('manning_responses as mr', function ($join) use ($year, $resortId, $employmentType) {
                $join->on('pmd.manning_response_id', '=', 'mr.id')
                    ->where('mr.year', '=', $year)
                    ->where('mr.resort_id', '=', $resortId)
                    ->where('mr.employment_type', '=', $employmentType);
            })
            ->where('p.resort_id', '=', $resortId)
            ->whereIn('p.dept_id', $departmentIds)
            // WP6(D6) — without this, every position of the department
            // appeared on every category's tab (with headcount 0 for the
            // categories it doesn't belong to) — a Casual position visible
            // on the Permanent tab and vice versa.
            ->where(function ($q) use ($employmentType) {
                if ($employmentType === 'Permanent') {
                    $q->whereNull('p.employee_category');
                } else {
                    $q->where('p.employee_category', $employmentType);
                }
            })
            // WP6(D6) — for a PAST year, only positions that were actually
            // part of that year's submitted manning belong on this page;
            // for the current/future planning year, every position of the
            // category still needs to show (so a newly-added position can
            // be given a headcount for the first time).
            ->when($year < (int) date('Y'), fn($q) => $q->whereNotNull('mr.id'))
            ->select(
                'p.id',
                'mr.id as Budget_id',
                'p.position_title',
                'p.dept_id',
                DB::raw('COALESCE(MAX(pmd.vacantcount), 0) as vacantcount'),
                DB::raw('COALESCE(MAX(pmd.headcount), 0) as headcount')
            )
            ->groupBy('p.id', 'p.position_title', 'mr.id', 'p.dept_id')
            ->get();
        $positionsByDept = $allPositionsRaw->groupBy('dept_id');
        $positionIds = $allPositionsRaw->pluck('id')->unique()->all();

        // 1) Active employees for every position in a single query.
        //    Tight filter: same resort + dept + status='Active' AND not past
        //    their last_working_day. Without these guards stale rows leak in
        //    (transferred-out, resigned, terminated employees still tagged
        //    with the old position_id) which inflated filled counts and made
        //    vacantcount appear to be 0.
        $today = \Carbon\Carbon::today()->toDateString();
        $employeesByPosition = empty($positionIds) ? collect() : DB::table('employees as e')
            ->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->whereIn('e.position_id', $positionIds)
            ->where('e.resort_id', $resortId)
            ->whereIn('e.Dept_id', $departmentIds)
            ->where('e.status', 'Active')
            // Same category match as ViewBudget's employees query — a
            // Casual/Intern employee shouldn't fill the Permanent tab's
            // headcount for the same position.
            ->whereIn('e.employment_type', Common::manningCategoryEmploymentTypes($employmentType))
            ->where(function ($q) use ($today) {
                $q->whereNull('e.last_working_day')
                  ->orWhereDate('e.last_working_day', '>', $today);
            })
            ->get([
                'e.position_id',
                'e.resort_id',
                'e.id as Empid',
                'ra.first_name',
                'ra.last_name',
                'ra.gender',
                'e.Admin_Parent_id',
                'e.rank',
                'e.Dept_id',
                'e.nationality',
                'e.basic_salary',
                'e.joining_date',
            ])->groupBy('position_id');

        // Seat avatars on the manning page: one batched photo lookup.
        $manningPhotos = Common::getResortUserPicturesBatch(
            $employeesByPosition->flatten()->pluck('Admin_Parent_id')->all()
        );
        foreach ($employeesByPosition->flatten() as $e) {
            $e->photo = $manningPhotos[$e->Admin_Parent_id] ?? null;
        }

        // 2) BudgetStatus rows keyed by Budget_id.
        $budgetIds = $allPositionsRaw->pluck('Budget_id')->filter()->unique()->all();
        $budgetStatusByBudgetId = empty($budgetIds) ? collect() : BudgetStatus::whereIn('Budget_id', $budgetIds)
            ->get()->keyBy('Budget_id');

        // 3) Child notifications keyed by (message_id|position_id|department_id).
        $messageIds = $budgetStatusByBudgetId->pluck('message_id')->filter()->unique()->all();
        $childNotificationsLookup = collect();
        if (!empty($messageIds)) {
            ResortsChildNotifications::whereIn('Parent_msg_id', $messageIds)
                ->whereIn('Position_id', $positionIds)
                ->whereIn('Department_id', $departmentIds)
                ->get()
                ->each(function ($row) use ($childNotificationsLookup) {
                    $childNotificationsLookup[$row->Parent_msg_id . '|' . $row->Position_id . '|' . $row->Department_id] = $row;
                });
        }

        // 4) Position monthly data grouped by (position_id, manning_response_id).
        $monthlyDataLookup = empty($positionIds) ? collect() : PositionMonthlyData::whereIn('position_id', $positionIds)
            ->whereIn('manning_response_id', $budgetIds ?: [0])
            ->get()
            ->groupBy(function ($row) {
                return $row->position_id . '|' . $row->manning_response_id;
            });

        // 5) Vacant budget cost rows for the year, grouped by (position_id, department_id).
        $vacantRecordsLookup = empty($positionIds) ? collect() : ResortVacantBudgetCost::whereIn('position_id', $positionIds)
            ->whereIn('department_id', $departmentIds)
            ->where('resort_id', $resortId)
            ->where('year', $year)
            ->orderBy('vacant_index')
            ->get()
            ->groupBy(function ($row) {
                return $row->position_id . '|' . $row->department_id;
            });

        foreach ($departments as $department) {
            // Pull the department's positions out of the prefetched bucket.
            $departmentPositions = collect($positionsByDept->get($department->id, collect()))->values();

            foreach ($departmentPositions as $position) {
                $position->employees = collect($employeesByPosition->get($position->id, collect()))->values();

                // Compute vacantcount in real time = headcount − active filled.
                // The stored pmd.vacantcount lags behind transfers/resignations
                // until the manning scheduler catches up — so we recompute from
                // the actually-active employee count above. This is what makes
                // a position with 6 budgeted / 3 filled correctly render 3
                // "Vacant" rows instead of relying on a stored 1.
                $headcount = (int) ($position->headcount ?? 0);
                $filled    = $position->employees->count();
                $position->vacantcount = max(0, $headcount - $filled);

                // When more Active employees are assigned to this position
                // than the manning budget allows (a real overstaffing
                // situation, e.g. two people assigned against a 1-headcount
                // budget), flag whoever's beyond the budgeted count so HR
                // can see who's the discrepancy without cross-checking
                // numbers by eye. Earliest joiners are treated as the
                // originally-budgeted seats; whoever joined that position
                // LATEST is the one flagged as over-budget.
                if ($filled > $headcount) {
                    $position->employees = $position->employees
                        ->sortBy('joining_date')
                        ->values()
                        ->map(function ($employee, $index) use ($headcount) {
                            $employee->out_of_budget = $index >= $headcount;
                            return $employee;
                        });
                } else {
                    $position->employees->each(function ($employee) {
                        $employee->out_of_budget = false;
                    });
                }

                // Initialise vacant position properties.
                $position->proper_vacant_count = 0;
                $position->is_in_manning_request = false;
                $position->vacant_details = [];

                $budgetStatus = $budgetStatusByBudgetId->get($position->Budget_id);
                if (!$budgetStatus) continue;

                $childKey = $budgetStatus->message_id . '|' . $position->id . '|' . $position->dept_id;
                if (!isset($childNotificationsLookup[$childKey])) continue;

                $position->is_in_manning_request = true;

                // Vacant count = MAX(vacantcount) across the position's monthly data.
                $monthlyKey = $position->id . '|' . $position->Budget_id;
                $monthlyRows = $monthlyDataLookup->get($monthlyKey, collect());
                $maxVacantCount = $monthlyRows->max('vacantcount') ?? 0;
                $position->proper_vacant_count = $maxVacantCount;

                // Fallback to distinct vacant_index count from the cost rows
                // when monthly data has no vacant entry. We can derive both
                // the count and the details from the same prefetched bucket.
                $vacantKey = $position->id . '|' . $position->dept_id;
                $vacantRecords = $vacantRecordsLookup->get($vacantKey, collect());
                if ($position->proper_vacant_count == 0 && $vacantRecords->isNotEmpty()) {
                    $position->proper_vacant_count = $vacantRecords->pluck('vacant_index')->unique()->count();
                }

                if ($position->proper_vacant_count > 0 && $vacantRecords->isNotEmpty()) {
                    foreach ($vacantRecords as $vacantBudgetCost) {
                        $position->vacant_details[$vacantBudgetCost->vacant_index] = $vacantBudgetCost;
                    }
                }
            }


            // Store manning response parent for department
            if ($Budget_id) {
                $smrp = StoreManningResponseParent::updateOrCreate(
                    [
                        "Resort_id" => $resortId,
                        "Department_id" => $department->id,
                        "Budget_id" => $Budget_id
                    ],
                    [
                        "Resort_id" => $resortId,
                        "Department_id" => $department->id,
                        "Budget_id" => $Budget_id
                    ]
                );

                // Store manning response children
                foreach ($departmentPositions as $position) {
                    foreach ($position->employees as $employee)
                    {
                        StoreManningResponseChild::updateOrCreate(
                            [
                                "Parent_SMRP_id" => $smrp->id,
                                'Emp_id' => $employee->Empid
                            ],
                            [
                                "Parent_SMRP_id" => $smrp->id,
                                'Emp_id' => $employee->Empid,
                                'Current_Basic_salary' => $employee->basic_salary ?? 0,
                            ]
                        );
                    }
                }
            }

            // Get vacant positions for department
            $vacant_positions = null;
            if ($Budget_id) {
                $vacant_positions = DB::table('store_manning_response_parents as t1')
                    ->join("store_manning_response_children as t2", "t2.Parent_SMRP_id", "=", "t1.id")
                    ->join('employees as t3', 't3.id', "=", "t2.Emp_id")
                    ->join('resort_positions as t4', 't4.id', "=", "t3.Position_id")
                    ->leftJoin('position_monthly_data as pmd', 't4.id', '=', 'pmd.position_id')
                    ->leftJoin('manning_responses as mr', function($join) use ($resortId, $year, $employmentType) {
                        $join->on('pmd.manning_response_id', '=', 'mr.id')
                            ->where('mr.year', '=', $year)
                            ->where('mr.employment_type', '=', $employmentType);
                    })
                    ->where('t1.resort_id', '=', $resortId)
                    ->where('t1.Department_id', '=', $department->id)
                    ->where('t1.Budget_id', '=', $Budget_id)
                    ->select(
                        't1.id as smrp_id',
                        't2.id as smrp_child_id',
                        't2.Current_Basic_salary as basic_salary',
                        't4.id',
                        'mr.id as Budget_id',
                        't4.position_title',
                        't4.dept_id',
                        't2.Proposed_Basic_salary',
                        DB::raw('COALESCE(MAX(pmd.vacantcount), 0) as vacantcount'),
                        DB::raw('COALESCE(MAX(pmd.headcount), 0) as headcount')
                    )
                    ->groupBy('t4.id', 't4.position_title')
                    ->get();

                foreach ($vacant_positions as $position) {
                    $position->employees = DB::table('employees as e')
                        ->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                        ->where('position_id', $position->id)
                        ->get([
                            'e.resort_id',
                            'e.id as Empid',
                            'ra.first_name',
                            'ra.last_name', 'ra.gender',
                            'e.Admin_Parent_id',
                            'e.rank',
                            'e.Dept_id',
                            'e.nationality',
                            'e.basic_salary'
                        ]);
                }
            }

            // IMPORTANT: do NOT reuse $Budget_id here — the outer-scope variable
            // is checked at the top of the next loop iteration. Stomping it
            // with a Model instance makes line 216/251's `if ($Budget_id)`
            // fire with a Model (not an ID), which corrupts the WHERE clauses
            // on subsequent iterations (and was a major reason the page hung).
            $latestBudget = ManningResponse::where('year', $year)
                ->where('resort_id', $resortId)
                ->where('dept_id', $department->id)
                ->where('employment_type', $employmentType)
                ->latest()
                ->first();

            if ($latestBudget) {
                $departmentsData->push([
                    'department' => $department,
                    'positions' => $departmentPositions,
                    'vacant_positions' => $vacant_positions,
                    'Budget_id' => $latestBudget->id ?? null,
                ]);
            }
        }

        // Calculate summary statistics
        $summary = [
            'total_positions' => 0,
            'total_employees' => 0,
            'total_vacant' => 0,
            'total_budget' => 0
        ];

        foreach ($departmentsData as $deptData) {
            foreach ($deptData['positions'] as $position) {
                $summary['total_positions']++;
                $summary['total_employees'] += count($position->employees);
                $summary['total_vacant'] += $position->vacantcount;
                foreach ($position->employees as $employee) {
                    // WP3 — employees.basic_salary is always null for
                    // Casual/Intern; resolve via the Casual Payment Model
                    // (D3) instead of silently contributing $0.
                    $summary['total_budget'] += Common::manningCategory($employee->employment_type ?? '') !== 'Permanent'
                        ? Common::casualInternBasicSalary($employee)['amount']
                        : $employee->basic_salary;
                }
            }
        }


        $resortDepartmentsCount = ResortDepartment::where('resort_id', $resortId)->count();
        // Distinct depts, not raw row count, AND scoped to this page's
        // employment_type — up to 3 manning_responses rows can now exist
        // per dept (one per category), so counting rows would make this
        // triple the dept count and "isBudgetCompleted" could never be true.
        $resortManningResponseCount = ManningResponse::where('year', $year)
            ->where('resort_id', $resortId)
            ->where('employment_type', $employmentType)
            ->distinct('dept_id')
            ->count('dept_id');
            if($resortDepartmentsCount == $resortManningResponseCount){
                $isBudgetCompleted = true;
            }else{
                $isBudgetCompleted = false;
            }
            // dd($departmentsData);

            return compact('departmentsData', 'summary', 'isBudgetCompleted', 'Budget_id', 'Message_id');
    }

    public function CompareBudget($deptID, $budgetId, ?Request $request = null)
    {
        if (Common::checkRouteWisePermission('resort.budget.comparebudget', config('settings.resort_permissions.view')) == false) {
            return abort(403, 'Unauthorized access');
        }

        $page_title     = 'Compare Budget';
        $rank           = config('settings.Position_Rank');
        $current_rank   = $this->resort->getEmployee->rank ?? null;
        $available_rank = $rank[$current_rank] ?? '';

        // Always pre-populate to safe empties so the view never sees undefined.
        $positions       = collect();
        $department      = null;
        $manningResponse = null;
        $aiSuggestions   = [];
        $aiStatus        = null;
        $aiGeneratedAt   = null;
        $totalHodHeadcount  = 0;
        $totalHodBudget     = 0.0;
        $totalAiHeadcount   = 0;
        $totalAiBudget      = 0.0;
        // Vacant (planned-but-unfilled) positions. The HOD budget below counts
        // only filled salaries, so the manning-plan total is higher by the
        // vacant-position cost. We surface this so the difference reads as
        // "vacant positions", not an error.
        $totalVacant        = 0;
        $totalVacantCost    = 0.0;
        $currencySymbol     = Common::GetResortCurrencySymbol();

        if ($deptID && $budgetId) {
            $department      = ResortDepartment::where('id', $deptID)->where('resort_id', $this->resort->resort_id)->first();
            $manningResponse = ManningResponse::where('id', $budgetId)
                ->where('resort_id', $this->resort->resort_id)
                ->where('dept_id', $deptID)
                ->first();

            // Positions for this department with head/vacant counts. The two
            // leftJoins keep the row even when no position_monthly_data /
            // manning_responses entry exists yet — useful for new depts.
            $positions = DB::table('resort_positions as p')
                ->leftJoin('position_monthly_data as pmd', 'p.id', '=', 'pmd.position_id')
                ->leftJoin('manning_responses as mr', function ($join) use ($deptID, $budgetId) {
                    $join->on('pmd.manning_response_id', '=', 'mr.id')
                        ->where('mr.resort_id', '=', $this->resort->resort_id)
                        ->where('mr.dept_id', '=', $deptID)
                        ->where('mr.id', '=', $budgetId);
                })
                // Belt-and-braces: even if the $deptID URL parameter is
                // a department from another resort, p.resort_id stops
                // that resort's positions from rendering on our page.
                ->where('p.resort_id', '=', $this->resort->resort_id)
                ->where('p.dept_id', '=', $deptID)
                // WP6(D6) — $budgetId belongs to one category only; without
                // this, positions of the OTHER categories in the same dept
                // still rendered here (with 0 headcount).
                ->when($manningResponse, function ($q) use ($manningResponse) {
                    $manningResponse->employment_type === 'Permanent'
                        ? $q->whereNull('p.employee_category')
                        : $q->where('p.employee_category', $manningResponse->employment_type);
                })
                ->select(
                    'p.id',
                    'p.position_title',
                    'p.dept_id',
                    'mr.id as Budget_id',
                    DB::raw('COALESCE(MAX(pmd.vacantcount), 0) as vacantcount'),
                    DB::raw('COALESCE(MAX(pmd.headcount),  0) as headcount')
                )
                ->groupBy('p.id', 'p.position_title', 'p.dept_id')
                ->get();

            // Hydrate the active-employee list (and the per-position current
            // total basic salary) for each position. This drives the HOD-side
            // numbers in the table and the input the AI sees.
            foreach ($positions as $p) {
                $emps = DB::table('employees as e')
                    ->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                    ->where('e.position_id', $p->id)
                    ->where('e.resort_id', $this->resort->resort_id)
                    ->whereNotIn('e.status', ['Terminated', 'Inactive', 'Offboarding'])
                    ->select('e.id as Empid', 'ra.first_name', 'ra.last_name', 'ra.gender', 'e.Admin_Parent_id',
                             'e.rank', 'e.Dept_id', 'e.nationality', 'e.basic_salary', 'e.incremented_date')
                    ->get();
                $p->employees = $emps;
                // Headcount: pmd-derived value if present, else fall back to
                // the count of active employees — gives a sensible HOD figure
                // even before manning is filled.
                $p->headcount       = (int) ($p->headcount > 0 ? $p->headcount : $emps->count());
                // HOD budget = actual current spend (sum of active employees'
                // basic salaries). This is the true filled-position cost and
                // keeps this view reconciled with the manning-plan total.
                $p->current_budget  = (float) $emps->sum('basic_salary');
                $totalHodHeadcount += $p->headcount;
                $totalHodBudget    += $p->current_budget;
                // Planned vacant slots for this position (from position_monthly_data).
                $totalVacant       += (int) ($p->vacantcount ?? 0);
            }

            // Use the stored AI recommendation. None yet: queue it (People AI §2 — no AI call
            // inside this page load; the chip shows 'AI generating…' until the job stores it).
            // Only an explicit Regenerate (?regenerate=1) calls the FastAPI service in-request.
            $regenerate = $request && $request->query('regenerate') === '1'
                && Common::checkRouteWisePermission('resort.budget.comparebudget', config('settings.resort_permissions.edit')); // audit run-5 W19
            if ($manningResponse && !$regenerate && empty($manningResponse->ai_suggestions)) {
                // One queued run per budget per 15 min, however many times the page is opened.
                if (\Cache::add('budget_ai_queued:' . $manningResponse->id, 1, now()->addMinutes(15))) {
                    $manningResponse->ai_suggestions_status = 'pending';
                    $manningResponse->save();
                    \App\Jobs\GenerateBudgetRecommendations::dispatch((int) $manningResponse->id, $this->budgetAiPayload($positions, $department));
                }
                $aiSuggestions = [];
                $aiStatus      = $manningResponse->ai_suggestions_status;
                $aiGeneratedAt = $manningResponse->ai_suggestions_at;
            } elseif ($manningResponse && $regenerate) {
                $cached = $this->fetchAiBudgetRecommendations($manningResponse, $positions, $department);
                $aiSuggestions = $cached['recommendations'] ?? [];
                $aiStatus      = $cached['status'] ?? null;
                $aiGeneratedAt = $cached['generated_at'] ?? null;

                // When the user clicked Regenerate, redirect back to the
                // canonical URL so a refresh doesn't auto-fire another
                // (potentially expensive) AI call AND so the user sees a
                // flash toast confirming what happened. Without this the
                // page just renders with the old cached suggestions and
                // a small "AI failed" chip — easy to miss.
                if ($regenerate) {
                    $flashKind = $aiStatus === 'ready' ? 'success'
                              : ($aiStatus === 'timeout' ? 'warning' : 'error');
                    $flashMsg  = $aiStatus === 'ready'
                        ? 'AI workforce-planning analysis regenerated.'
                        : ($aiStatus === 'timeout'
                            ? 'The AI service did not respond in time. Showing the previously cached suggestions.'
                            : 'AI workforce-planning analysis failed — check that the AI service is reachable. Showing the previously cached suggestions.');
                    return redirect()
                        ->route('resort.budget.comparebudget', ['id' => $deptID, 'budgetid' => $budgetId])
                        ->with('ai_flash_kind', $flashKind)
                        ->with('ai_flash_msg', $flashMsg);
                }
            } elseif ($manningResponse) {
                $aiSuggestions = json_decode($manningResponse->ai_suggestions, true) ?: [];
                $aiStatus      = $manningResponse->ai_suggestions_status;
                $aiGeneratedAt = $manningResponse->ai_suggestions_at;
            }

            // Roll AI totals up for the table footer.
            foreach ($positions as $p) {
                $rec = $aiSuggestions[(string) $p->id] ?? null;
                if ($rec) {
                    $p->ai_headcount    = (int) ($rec['suggested_headcount'] ?? 0);
                    $p->ai_budget       = (float) ($rec['suggested_budget']  ?? 0);
                    $p->ai_justification = (string) ($rec['justification']    ?? '');
                    $totalAiHeadcount += $p->ai_headcount;
                    $totalAiBudget    += $p->ai_budget;
                } else {
                    $p->ai_headcount    = null;
                    $p->ai_budget       = null;
                    $p->ai_justification = '';
                }
            }
        }

        // Cost the vacant positions the same way the manning plan does, so the
        // note on this page reconciles with the manning-plan total.
        if ($totalVacant > 0) {
            try {
                $vacantCostArr   = Common::CheckVacantBudgetCost($totalVacant);
                $totalVacantCost = (float) ($vacantCostArr['total_cost'] ?? 0);
            } catch (\Throwable $e) {
                // Don't let a budget-config issue break the page — the count
                // still highlights the vacancy even if the cost can't compute.
                \Log::warning('CompareBudget vacant-cost calc failed: ' . $e->getMessage());
                $totalVacantCost = 0.0;
            }
        }

        return view('resorts.budget.compare', compact(
            'page_title', 'available_rank',
            'positions', 'department', 'manningResponse',
            'aiSuggestions', 'aiStatus', 'aiGeneratedAt',
            'totalHodHeadcount', 'totalHodBudget',
            'totalAiHeadcount', 'totalAiBudget',
            'totalVacant', 'totalVacantCost',
            'currencySymbol'
        ));
    }

    /**
     * AJAX-only Regenerate AI: fires the FastAPI call, persists the
     * new suggestions on manning_responses, and returns JSON the
     * compare-budget table can use to re-render in place.
     *
     * Previously the page used a hard-link to `?regenerate=1` which
     * caused a FULL page navigation (visible flash, scroll position
     * lost, slow on mobile). The new flow: button click → AJAX POST →
     * JS swaps the AI columns in the existing table.
     */
    public function CompareBudgetRegenerateAi($deptID, $budgetId, Request $request)
    {
        // Audit run-5 W19: a paid AI call that overwrites the stored suggestions — edit right on the Compare Budget page.
        abort_unless(Common::checkRouteWisePermission('resort.budget.comparebudget', config('settings.resort_permissions.edit')), 403, 'Unauthorized access');
        // Same auth/permission posture as CompareBudget.
        $manningResponse = ManningResponse::find($budgetId);
        if (!$manningResponse || (int) $manningResponse->resort_id !== (int) $this->resort->resort_id) {
            return response()->json(['success' => false, 'message' => 'Not found'], 404);
        }
        $department = ResortDepartment::where('id', $deptID)
            ->where('resort_id', $this->resort->resort_id)
            ->first();
        if (!$department) {
            return response()->json(['success' => false, 'message' => 'Department not found'], 404);
        }

        // Scope both the position list and the employees by this manning
        // budget's own category — without it, a Casual/Intern-only position
        // leaked into a Permanent budget's AI context (and vice versa), and
        // the "current headcount/budget" blended categories for the same
        // position id regardless of which category's budget this is.
        $employmentType = $manningResponse->employment_type ?? 'Permanent';

        // Replicate the position + employee fetch used by CompareBudget
        // so the AI sees the same context.
        $positions = ResortPosition::where('dept_id', $deptID)
            ->where('resort_id', $this->resort->resort_id)
            ->where('status', 'active')
            ->forCategory($employmentType)
            ->get();
        foreach ($positions as $p) {
            $emps = Employee::where('Position_id', $p->id)
                ->where('Dept_id', $deptID)
                ->whereIn('employment_type', Common::manningCategoryEmploymentTypes($employmentType))
                ->whereIn('status', ['Active', 'Probationary'])
                ->get(['id', 'basic_salary']);
            $p->headcount      = $emps->count();
            $p->current_budget = (float) $emps->sum('basic_salary');
        }

        $cached = $this->fetchAiBudgetRecommendations($manningResponse, $positions, $department);
        $aiSuggestions = $cached['recommendations'] ?? [];
        $aiStatus      = $cached['status'] ?? null;
        $aiGeneratedAt = $cached['generated_at'] ?? null;

        // Flatten the per-position recommendations + roll totals so the
        // JS can swap the table in one pass.
        $rows = [];
        $totalAiHc = 0;
        $totalAiBudget = 0.0;
        foreach ($positions as $p) {
            $rec = $aiSuggestions[(string) $p->id] ?? null;
            $row = [
                'position_id'    => (int) $p->id,
                'position_title' => $p->position_title,
                'ai_headcount'   => null,
                'ai_budget'      => null,
                'ai_annual'      => null,
                'ai_justification' => '',
            ];
            if ($rec) {
                $row['ai_headcount']     = (int) ($rec['suggested_headcount'] ?? 0);
                $row['ai_budget']        = (float) ($rec['suggested_budget'] ?? 0);
                $row['ai_annual']        = $row['ai_budget'] * 12;
                $row['ai_justification'] = (string) ($rec['justification'] ?? '');
                $totalAiHc     += $row['ai_headcount'];
                $totalAiBudget += $row['ai_budget'];
            }
            $rows[] = $row;
        }

        return response()->json([
            'success'         => $aiStatus === 'ready',
            'status'          => $aiStatus,
            'generated_at'    => $aiGeneratedAt ? (string) $aiGeneratedAt : null,
            'message'         => $aiStatus === 'ready'
                ? 'AI workforce-planning analysis regenerated.'
                : ($aiStatus === 'timeout'
                    ? 'The AI service did not respond in time. Try again in a moment.'
                    : 'AI workforce-planning analysis failed — check that the AI service is reachable.'),
            'rows'            => $rows,
            'total_headcount' => $totalAiHc,
            'total_budget'    => $totalAiBudget,
            'total_annual'    => $totalAiBudget * 12,
        ]);
    }

    /**
     * Per-position headcount + budget recommendations, called now (Regenerate). Stored on the
     * manning_responses row by GenerateBudgetRecommendations, which the page load queues instead.
     */
    private function fetchAiBudgetRecommendations($manningResponse, $positions, $department): array
    {
        return (new \App\Jobs\GenerateBudgetRecommendations((int) $manningResponse->id, $this->budgetAiPayload($positions, $department)))->handle();
    }

    private function budgetAiPayload($positions, $department): array
    {
        $payloadPositions = [];
        foreach ($positions as $p) {
            $payloadPositions[] = [
                'position_id'                 => (int) $p->id,
                'position_title'              => (string) $p->position_title,
                'current_headcount'           => (int) $p->headcount,
                'current_total_basic_salary'  => (float) $p->current_budget,
            ];
        }
        return [
            'department_name' => optional($department)->name ?: 'Department',
            'currency'        => 'USD',
            'positions'       => $payloadPositions,
        ];
    }

    /**
     * Rank-scoped department ID list for the currently logged-in employee.
     * Mechanically extracted from ViewBudget()'s inline block (unchanged
     * logic, same branching) so getAllBudgetTotals() can apply the exact
     * same scoping a single-shot badge-totals endpoint needs without a
     * second, separately-maintained copy — a HOD/XCOM scoped to their own
     * department must not see other departments' totals in that response,
     * same as they never see them in the page's rendered DOM today.
     */
    private function getRankWiseDepartmentIds($resortId, $year, $employmentType = 'Permanent')
    {
        $employeeRankPosition = Common::getEmployeeRankPosition($this->resort->getEmployee);

        // config('settings.eligibilty') (the map getEmployeeRankPosition()
        // reads 'rank' from) has no entry for rank 3 (HR) or rank 8 (GM) —
        // both resolve to a null rank label, so isHodOrXcom below is always
        // false for them and they fell into the "own dept only" branch.
        // Common::hasFullDataAccess() is the canonical rank-3/rank-8/HR-HOD
        // full-access check (see CLAUDE.md invariant #5) and catches both
        // correctly without touching the shared eligibilty config used by
        // 20+ other controllers.
        if ($this->resort->is_master_admin == 0 && !Common::hasFullDataAccess()) {
            $isHodOrXcom = in_array($employeeRankPosition['rank'], ['HOD', 'XCOM'], true);
            if (!($isHodOrXcom && in_array($employeeRankPosition['position'], ['HR', 'GM', 'Finance'], true))) {
                $rank_wise_departments = ResortDepartment::where('id', $this->resort->getEmployee->Dept_id)
                    ->where('resort_id', $resortId)
                    ->pluck('id')->toArray();
            }
            elseif ($employeeRankPosition['position'] == "Finance" && ($employeeRankPosition['rank'] == "HOD" || $employeeRankPosition['rank'] == "XCOM")) {
                $employeeDeptId = $this->resort->getEmployee->Dept_id;
                // Get all Finance/GM approved dept ids — scoped to the
                // caller's employment_type, same caveat as ViewManning's
                // identical branch (flagged, not decided: whether a dept
                // should surface here off ANY category reaching Finance/GM
                // is a product call, not made here).
                $manningResponseDeptsId = ManningResponse::where('year', $year)
                    ->where('resort_id', $resortId)
                    ->where('employment_type', $employmentType)
                    ->whereIn('budget_process_status', ['Finance', 'GM'])
                    ->pluck('dept_id')
                    ->toArray();

                // If no finance/GM dept found → fallback to employee dept
                $deptIds = !empty($manningResponseDeptsId)
                    ? $manningResponseDeptsId
                    : [$employeeDeptId];

                // Final optimized department fetch
                $rank_wise_departments = ResortDepartment::where('resort_id', $resortId)
                    ->whereIn('id', $deptIds)
                    ->pluck('id')
                    ->toArray();

            } elseif ($employeeRankPosition['position'] == "GM" && ($employeeRankPosition['rank'] == "HOD" || $employeeRankPosition['rank'] == "XCOM")) {
                $employeeDeptId = $this->resort->getEmployee->Dept_id;
                // Same employment_type scoping/caveat as the Finance branch above.
                $manningResponseDeptsId = ManningResponse::where('year', $year)
                    ->where('resort_id', $resortId)
                    ->where('employment_type', $employmentType)
                    ->where('budget_process_status', 'GM')
                    ->pluck('dept_id')
                    ->toArray();

                // If no finance/GM dept found → fallback to employee dept
                $deptIds = !empty($manningResponseDeptsId)
                    ? $manningResponseDeptsId
                    : [$employeeDeptId];

                // Final optimized department fetch
                $rank_wise_departments = ResortDepartment::where('resort_id', $resortId)
                    ->whereIn('id', $deptIds)
                    ->pluck('id')
                    ->toArray();
            }
            else {
                $rank_wise_departments = ResortDepartment::where('resort_id', $resortId)
                    ->pluck('id')->toArray();
            }
        } else {
            $rank_wise_departments = ResortDepartment::where('resort_id', $resortId)
                    ->pluck('id')->toArray();
        }

        return $rank_wise_departments;
    }

    public function ViewBudget(Request $request)
    {
        if(Common::checkRouteWisePermission('resort.budget.viewbudget',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized access');
        }

        $page_title = 'View Budget';

        // Use requested year or fallback to current year
        $year = $request->input('year') ?? date('Y');

        $resortId = auth()->guard('resort-admin')->user()->resort_id;
        $employeeRankPosition = Common::getEmployeeRankPosition( $this->resort->getEmployee);

        // Tab key (permanent / nonpermanent / all) — see build spec item
        // 2.1 and ViewManning()'s identical pattern. Only view_budget_
        // hierarchical.blade.php's tab bar links here, so no back-compat
        // needed for the old employment_type param name.
        //
        // Unlike Manning's simple JSON-templated grid, this page's
        // department/section/position/employee detail loads lazily via 6
        // separate AJAX endpoints wired to ONE global accordion controller
        // (loadedDepartments{}, window.budgetTotals, one nav card) — not
        // designed for two categories rendered simultaneously. Rather than
        // duplicating that whole controller, "Casual & Intern" reuses the
        // exact same single-accordion machinery pointed at whichever of
        // the two is picked via `sub` (defaulting to Casual), with its own
        // small in-page toggle. "All Combined" instead uses the literal
        // sentinel employment_type='all', which the 6 AJAX endpoints
        // already know how to blend (see getDepartmentHierarchy() /
        // getPositionEmployees() / getAllBudgetTotals()).
        $categoryView = $request->input('category_view', 'permanent');
        $categories = match ($categoryView) {
            'nonpermanent' => ['Casual', 'Intern'],
            'all'          => ['Permanent', 'Casual', 'Intern'],
            default        => ['Permanent'],
        };

        $dataByCategory = [];
        foreach ($categories as $cat) {
            $dataByCategory[$cat] = $this->resolveViewBudgetCategoryData($cat, $year, $resortId, $employeeRankPosition);
        }

        if ($categoryView === 'nonpermanent') {
            $activeSub               = in_array($request->input('sub'), ['Casual', 'Intern'], true) ? $request->input('sub') : 'Casual';
            $primary                 = $dataByCategory[$activeSub];
            $divisions               = $primary['divisions'];
            $manningResponses        = $primary['manningResponses'];
            $departments             = $primary['departments'];
            $approvedBudgetIdsLookup = $primary['approvedBudgetIdsLookup'];
            $employmentType          = $activeSub;
        } elseif ($categoryView === 'all') {
            // Merge department "slots" across the 3 categories by dept_id
            // (first-found wins: Permanent, then Casual, then Intern) so a
            // department with ONLY a Casual/Intern manning response still
            // appears here instead of being silently skipped — the actual
            // position/employee/vacant figures are blended live by the AJAX
            // endpoints per department, this merge only decides which
            // department slots exist to expand.
            $mergedByDept = [];
            foreach (['Permanent', 'Casual', 'Intern'] as $cat) {
                foreach ($dataByCategory[$cat]['departments'] as $dept) {
                    if (!isset($mergedByDept[$dept->dept_id])) {
                        $mergedByDept[$dept->dept_id] = $dept;
                    }
                }
            }
            $departments = collect(array_values($mergedByDept));
            $manningResponses = $departments;

            $approvedBudgetIdsLookup = collect();
            foreach (['Permanent', 'Casual', 'Intern'] as $cat) {
                $approvedBudgetIdsLookup = $approvedBudgetIdsLookup->merge($dataByCategory[$cat]['approvedBudgetIdsLookup']);
            }

            // Division scoping (rank_wise_departments) doesn't differ by
            // category for normal users — only the rare Finance/GM
            // forwarding edge case does, which 'all' doesn't specially
            // resolve (same simplification as getAllBudgetTotals' dept
            // scoping fallback). Permanent's already-hydrated division
            // tree is reused rather than re-querying a 4th time.
            $divisions = $dataByCategory['Permanent']['divisions'];
            $employmentType = 'all';
        } else {
            $primary                 = $dataByCategory['Permanent'];
            $divisions               = $primary['divisions'];
            $manningResponses        = $primary['manningResponses'];
            $departments             = $primary['departments'];
            $approvedBudgetIdsLookup = $primary['approvedBudgetIdsLookup'];
            $employmentType          = 'Permanent';
        }
        $available_rank = $employeeRankPosition['position'];
        // Which of Casual/Intern the "Casual & Intern" tab's in-page toggle
        // currently shows — only meaningful when $categoryView is
        // 'nonpermanent', but always defined so the view can safely check it.
        $activeSub = $employmentType === 'Casual' || $employmentType === 'Intern' ? $employmentType : null;

        // WP2 (D2) — was unconditionally resort_budget_costs (Permanent)
        // regardless of which tab was active; Casual/Intern must read only
        // their own Cost Configuration lines.
        $resortCosts = Common::getCachedActiveResortCosts($resortId, $employmentType);

        return view('resorts.budget.view_budget_hierarchical')->with(compact(
            'page_title',
            'divisions',
            'resortId',
            'year',
            'employeeRankPosition',
            'available_rank',
            'manningResponses',
            'departments',
            'resortCosts',
            'approvedBudgetIdsLookup',
            'employmentType',
            'dataByCategory',
            'categories',
            'categoryView',
            'activeSub'
        ));
    }

    /**
     * Single-category worker behind ViewBudget() — extracted verbatim
     * (build spec item 2.1), same pattern as resolveManningCategoryData().
     */
    private function resolveViewBudgetCategoryData($employmentType, $year, $resortId, $employeeRankPosition)
    {
        // Extracted into getRankWiseDepartmentIds() (unchanged logic) so
        // getAllBudgetTotals() can apply the exact same rank-based scoping
        // without a second, separately-maintained copy of this branching.
        $rank_wise_departments = $this->getRankWiseDepartmentIds($resortId, $year, $employmentType);

        // Iterate ALL active departments (subject to role scope), then
        // look up the optional matching ManningResponse + non-terminal
        // BudgetStatus for metadata. Iterating manning_responses directly
        // (as the prior code did) silently DROPPED departments that
        // hadn't been put through a manning cycle yet — exactly the
        // Exec Office / L&D / Security gap on live.
        //
        // Scoped to one employment_type — without this, once a dept has up
        // to 3 manning_responses rows (Permanent/Casual/Intern for the same
        // year), keyBy('dept_id') below would silently keep only whichever
        // row the DB happened to return last for that dept, discarding the
        // other 1-2 categories from the entire dashboard.
        $manningByDept = ManningResponse::with('department')
            ->where('manning_responses.year', $year)
            ->where('manning_responses.resort_id', $resortId)
            ->where('manning_responses.employment_type', $employmentType)
            ->whereIn('dept_id', $rank_wise_departments)
            ->leftJoin('budget_statuses as bs', function ($join) {
                $join->on('bs.Budget_id', '=', 'manning_responses.id');
            })
            ->whereIn('bs.id', function ($query) {
                $query->select(DB::raw('MAX(id)'))
                    ->from('budget_statuses')
                    ->groupBy('Budget_id');
            })
            ->whereNotIn('bs.status', ['Rejected', 'Accepted', 'Approved'])
            ->get(['bs.Budget_id', 'bs.message_id as Message_id', 'manning_responses.*'])
            ->keyBy('dept_id');

        $catalogDepartments = ResortDepartment::where('resort_id', $resortId)
            ->whereIn('id', $rank_wise_departments)
            ->where('status', 'active')
            ->get();

        // Synthesize the "$departments" the rest of the method expects:
        // a collection of objects with `dept_id`, `Budget_id`, `Message_id`
        // and the manning-response columns. Depts without a manning get
        // null Budget_id / Message_id but still flow through the loop.
        $departments = $catalogDepartments->map(function ($dept) use ($manningByDept) {
            $manning = $manningByDept->get($dept->id);
            if ($manning) {
                $manning->dept_id = $dept->id;
                return $manning;
            }
            // Stub object with the minimum fields the downstream code reads.
            return (object) [
                'id'                   => null,
                'dept_id'              => $dept->id,
                'Budget_id'            => null,
                'Message_id'           => null,
                'department'           => $dept,
                'year'                 => $dept->year ?? null,
                'resort_id'            => $dept->resort_id ?? null,
                'total_headcount'      => 0,
                'total_filled_positions' => 0,
                'total_vacant_positions' => 0,
            ];
        });

        foreach ($departments as $department) {
            // Ensure we get vacant count from manning_responses properly filtered by position, dept_id, year, resort_id
            $department->departmentPositions = DB::table('resort_positions as p')
                ->leftJoin('employees as e', 'e.Position_id', '=', 'p.id')
                ->leftJoin('position_monthly_data as pmd', 'p.id', '=', 'pmd.position_id')
                ->leftJoin('manning_responses as mr', function($join) use ($year, $resortId, $department, $employmentType) {
                    $join->on('pmd.manning_response_id', '=', 'mr.id')
                         ->where('mr.year', '=', $year)
                         ->where('mr.resort_id', '=', $resortId)
                         ->where('mr.dept_id', '=', $department->dept_id)
                         ->where('mr.employment_type', '=', $employmentType);
                })
                ->where('p.resort_id', '=', $resortId)
                ->where('p.dept_id', '=', $department->dept_id)
                // WP6(D6) — same fix as resolveManningCategoryData(): scope
                // the position catalog itself to the selected category, not
                // just the pmd/mr headcount join.
                ->where(function ($q) use ($employmentType) {
                    if ($employmentType === 'Permanent') {
                        $q->whereNull('p.employee_category');
                    } else {
                        $q->where('p.employee_category', $employmentType);
                    }
                })
                // WP6(D6) — past-year row rule, same as resolveManningCategoryData().
                ->when($year < (int) date('Y'), fn($q) => $q->whereNotNull('mr.id'))
                ->select(
                    'p.id',
                    'mr.id as Budget_id',
                    'p.position_title',
                    'p.id as Position_id',
                    'p.dept_id',
                    DB::raw('COALESCE(MAX(pmd.vacantcount), 0) as vacantcount'),
                    DB::raw('COALESCE(MAX(pmd.headcount), 0) as headcount')
                )
                // employment_type is now pinned in the join itself (one mr
                // row max per dept+year+type), so grouping by mr.id can't
                // multiply a position into duplicate rows the way it could
                // when up to 3 untyped mr rows could all join the same pmd.
                ->groupBy('p.id', 'p.position_title', 'mr.id')
                ->get();

            if ($department->departmentPositions->isNotEmpty()) {
                foreach ($department->departmentPositions as $position) {
                    $employees = DB::table('employees as e')
                        ->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                        ->where('position_id', $position->Position_id)
                        ->where('Dept_id', $position->dept_id)
                        ->where('e.status', 'Active')
                        // Match the dashboard's selected manning category —
                        // without this, a Casual/Intern employee in the same
                        // physical position slot as a Permanent one would
                        // show up filling the Permanent tab's headcount too.
                        ->whereIn('e.employment_type', Common::manningCategoryEmploymentTypes($employmentType))
                        ->get([
                            'e.resort_id',
                            'e.id as Empid',
                            'ra.first_name',
                            'ra.last_name', 'ra.gender',
                            'e.Position_id',
                            'e.Admin_Parent_id',
                            'e.rank',
                            'e.Dept_id',
                            'e.nationality',
                            'e.basic_salary',
                            'e.incremented_date',
                            DB::raw('0 as Proposed_Basic_salary')
                        ]);

                    $position->employees = $employees;

                    // Initialize vacant position properties
                    $position->proper_vacant_count = 0;
                    $position->is_in_manning_request = false;
                    $position->vacant_details = [];

                    // Get vacant count using resorts_child_notifications table (joined with manning_responses)
                    // resorts_child_notifications -> budget_statuses -> manning_responses -> position_monthly_data
                    $budgetStatus = BudgetStatus::where('Budget_id', $position->Budget_id)->first();

                    if ($budgetStatus) {
                        // Check if THIS specific position is in the manning request via resorts_child_notifications
                        $childNotification = ResortsChildNotifications::where('Parent_msg_id', $budgetStatus->message_id)
                            ->where('Position_id', $position->id)
                            ->where('Department_id', $position->dept_id)
                            ->first();

                        if ($childNotification) {
                            $position->is_in_manning_request = true;

                            // Real-time vacant = max(0, budgeted headcount − Active filled).
                            // pmd.vacantcount is a denormalized field that lags
                            // behind reality (it isn't updated when employees
                            // are assigned/removed), so reading it directly was
                            // showing "Vacant 1 / Vacant 2" even after a seat
                            // had been filled. Use the same headcount-minus-
                            // active-filled formula as Workforce + view-manning.
                            $positionMonthlyData = PositionMonthlyData::where('position_id', $position->id)
                                ->where('manning_response_id', $position->Budget_id)
                                ->get();

                            $maxHeadcount = 0;
                            foreach ($positionMonthlyData as $monthlyData) {
                                $maxHeadcount = max($maxHeadcount, (int) ($monthlyData->headcount ?? 0));
                            }

                            $today = \Carbon\Carbon::today()->toDateString();
                            // Scoped to this tab's own category — the budget
                            // figure above already reads $employmentType
                            // correctly, but this "how many already fill
                            // it" count didn't, so the two numbers on the
                            // same tab could disagree.
                            $activeFilled = \App\Models\Employee::where('resort_id', $resortId)
                                ->where('Position_id', $position->id)
                                ->where('Dept_id', $position->dept_id)
                                ->where('status', 'Active')
                                ->whereIn('employment_type', Common::manningCategoryEmploymentTypes($employmentType))
                                ->where(function ($q) use ($today) {
                                    $q->whereNull('last_working_day')
                                      ->orWhereDate('last_working_day', '>', $today);
                                })
                                ->count();

                            $position->proper_vacant_count = max(0, $maxHeadcount - $activeFilled);

                            // If headcount is unknown (no manning row), fall back
                            // to resort_vacant_budget_costs as the legacy hint —
                            // but clamp to (budgeted - filled) wouldn't apply
                            // here since we don't know the budget. Keep the
                            // legacy count only when we genuinely have no signal.
                            if ($maxHeadcount === 0 && $position->proper_vacant_count == 0) {
                                $actualVacantCount = DB::table('resort_vacant_budget_costs')
                                    ->where('position_id', $position->id)
                                    ->where('department_id', $position->dept_id)
                                    ->where('resort_id', $resortId)
                                    ->where('year', $year)
                                    ->distinct('vacant_index')
                                    ->count('vacant_index');

                                if ($actualVacantCount > 0) {
                                    $position->proper_vacant_count = $actualVacantCount;
                                }
                            }

                            // Get vacant details from resort_vacant_budget_costs for each vacant index
                            if ($position->proper_vacant_count > 0) {
                                $vacantRecords = ResortVacantBudgetCost::where('position_id', $position->id)
                                    ->where('department_id', $position->dept_id)
                                    ->where('resort_id', $resortId)
                                    ->where('year', $year)
                                    ->orderBy('vacant_index')
                                    ->get();

                                foreach ($vacantRecords as $vacantBudgetCost) {
                                    $position->vacant_details[$vacantBudgetCost->vacant_index] = $vacantBudgetCost;
                                }
                            }
                        }
                    }

                    if ($employees->isNotEmpty() && $position->Budget_id != "") {
                        $smrp = StoreManningResponseParent::updateOrCreate(
                            [
                                "Resort_id" => $resortId,
                                "Department_id" => $position->dept_id,
                                "Budget_id" => $position->Budget_id
                            ],
                            [
                                "Resort_id" => $resortId,
                                "Department_id" => $position->dept_id,
                                "Budget_id" => $position->Budget_id
                            ]
                        );

                        foreach ($employees as $emp) {
                            $basic_salary = ((float)$emp->basic_salary > 0.0) ? $emp->basic_salary : 0.0;

                            $budgetData = StoreManningResponseChild::updateOrCreate(
                                [
                                    "Parent_SMRP_id" => $smrp->id,
                                    'Emp_id' => $emp->Empid
                                ],
                                [
                                    "Parent_SMRP_id" => $smrp->id,
                                    'Emp_id' => $emp->Empid,
                                    'Current_Basic_salary' => $basic_salary,
                                ]
                            );

                            $vacant_positions = DB::table('store_manning_response_parents as t1')
                                ->join("store_manning_response_children as t2", "t2.Parent_SMRP_id", "=", "t1.id")
                                ->join('employees as t3', 't3.id', "=", "t2.Emp_id")
                                ->join('resort_positions as t4', 't4.id', "=", "t3.Position_id")
                                ->leftJoin('position_monthly_data as pmd', 't4.id', '=', 'pmd.position_id')
                                ->leftJoin('manning_responses as mr', function ($join) use ($resortId, $year) {
                                    $join->on('pmd.manning_response_id', '=', 'mr.id')
                                        ->where('mr.year', '=', $year);
                                })
                                ->where('t1.resort_id', '=', $resortId)
                                ->where('t1.Department_id', '=', $position->dept_id)
                                ->where('t3.Position_id', '=', $emp->Position_id)
                                ->where('t2.Emp_id', '=', $emp->Empid)
                                ->where('t1.Budget_id', '=', $position->Budget_id)
                                ->select(
                                    't1.id as smrp_id',
                                    't2.id as smrp_child_id',
                                    't2.Current_Basic_salary as basic_salary',
                                    't4.id',
                                    'mr.id as Budget_id',
                                    't4.position_title',
                                    't4.dept_id',
                                    't2.Emp_id',
                                    't2.Proposed_Basic_salary',
                                    't2.Months',
                                    DB::raw('COALESCE(MAX(pmd.vacantcount), 0) as vacantcount'),
                                    DB::raw('COALESCE(MAX(pmd.headcount), 0) as headcount')
                                )
                                ->groupBy('t4.id', 't4.position_title')
                                ->first();

                            $emp->vacantData = $vacant_positions;
                        }
                    }
                }
            }
        }

        // Get divisions with departments for hierarchical view. The nested
        // `departments` eager-load below was already correctly scoped to
        // $rank_wise_departments — a division outside the user's scope
        // ended up with an empty departments collection — but the division
        // ROW ITSELF was never filtered out, so a scoped F&B HOD still saw
        // every OTHER division's card/name (with $0.00, since it had no
        // visible departments underneath, but still visibly present).
        // whereHas enforces the same scope on the division query itself.
        $divisions = ResortDivision::where('resort_id', $resortId)
            ->where('status', 'active')
            ->whereHas('departments', function($query) use ($rank_wise_departments, $resortId) {
                $query->where('resort_id', $resortId)
                    ->whereIn('id', $rank_wise_departments)
                    ->where('status', 'active');
            })
            ->with(['departments' => function($query) use ($rank_wise_departments, $resortId, $year) {
                $query->where('resort_id', $resortId)
                    ->whereIn('id', $rank_wise_departments)
                    ->where('status', 'active')
                    ->with(['sections' => function($q) use ($resortId) {
                        $q->where('resort_id', $resortId)->where('status', 'active');
                    }]);
            }])
            ->get();

        // Use the $departments variable that already has vacant logic applied
        // (prepared in lines 492-669 with proper vacant_details and is_in_manning_request)
        $manningResponses = $departments;

        // Build a Budget_id → is-locked map. Once GM has approved the budget
        // (status='Approved' OR budget_process_status='Approved'/'Completed')
        // the Revise Budget button must disable for that department, so HR
        // can't reopen something the GM already signed off on.
        $budgetIdsForYear = $departments->pluck('Budget_id')->filter()->unique()->all();
        $approvedBudgetIds = empty($budgetIdsForYear)
            ? collect()
            : DB::table('budget_statuses')
                ->whereIn('Budget_id', $budgetIdsForYear)
                ->where('resort_id', $resortId)
                ->whereIn('status', ['Approved', 'Completed'])
                ->pluck('Budget_id')
                ->unique();
        // Also treat manning_responses.budget_process_status as authoritative
        // (when Finance/GM marks it Approved, that flips this flag too).
        $approvedByProcess = empty($budgetIdsForYear)
            ? collect()
            : ManningResponse::whereIn('id', $budgetIdsForYear)
                ->whereIn('budget_process_status', ['Approved', 'Completed', 'GM_Approved'])
                ->pluck('id');
        $approvedBudgetIds = $approvedBudgetIds->merge($approvedByProcess)->unique()->values();
        $approvedBudgetIdsLookup = $approvedBudgetIds->flip(); // O(1) `isset` checks

        return compact('divisions', 'manningResponses', 'departments', 'approvedBudgetIdsLookup');
    }

    public function ConsolidateBudget(Request $request)
    {
        if(Common::checkRouteWisePermission('resort.budget.consolidatebudget',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized access');
        }

        $page_title = 'Consolidated Budget';
        try {
            $resortId = auth()->guard('resort-admin')->user()->resort_id;
            // Honour the year selector on the page. Was hardcoded to
            // now()->year, which is why every selection on the dropdown
            // produced the SAME numbers (whichever year you pick, the
            // controller still computed the current one).
            $requested = $request->input('year');
            $year = (is_numeric($requested) && (int) $requested >= 2000 && (int) $requested <= 2100)
                ? (int) $requested
                : (int) now()->year;

            // The initial render used to eagerly compute the same live
            // arrays as below via buildLiveConsolidatedArrays() (~700
            // queries), but the Blade view no longer renders $MainArray/
            // $DepartmentTotal/$header at all — the page now always
            // auto-loads the richer AJAX view (viewConsolidatedBudget())
            // on page-ready instead, which computes and displays its own
            // totals. Computing this data here was pure wasted work
            // contributing to the page's initial load time.
            $employeeRankPosition = Common::getEmployeeRankPosition( $this->resort->getEmployee);

            return view('resorts.budget.consolidated')->with(compact('page_title','resortId','employeeRankPosition','year'));
        } catch( \Exception $e ) {
            \Log::emergency("File: ".$e->getFile ());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
        }
    }

    /**
     * Build the consolidated-budget arrays LIVE so the per-dept totals
     * match the Liability page and view-budget.
     *
     * Returns [$MainArray, $DepartmentTotal, $header] in the exact shape
     * resources/views/resorts/budget/consolidated.blade.php expects:
     *
     *   $MainArray = [
     *       'Dept Name' => [
     *           [position_title, employee_count, rank, nationality,
     *            current_basic_salary, jan_total, feb_total, ..., dec_total],
     *           ...
     *       ],
     *       ...
     *   ];
     *   $DepartmentTotal = ['Dept Name' => annual_total, ...];
     *   $header          = ['Jan 2026', 'Feb 2026', ..., 'Dec 2026'];
     *
     * Each monthly column for a position group = sum of (salary_m + sum
     * of cost_configs_m) across every employee in that position group.
     * Salary uses the same override-then-fallback chain
     * Common::computeYearlyBudgetTotal walks; cost configs use saved
     * resort_employee_budget_cost_configurations overrides ∪ live
     * fallback from resort_budget_costs templates (via
     * Common::computeBudgetCostMonthlyValue).
     */
    private function buildLiveConsolidatedArrays(int $resortId, int $year): array
    {
        $header = [];
        for ($m = 1; $m <= 12; $m++) {
            $header[] = Carbon::create($year, $m, 1)->format('M Y');
        }

        // Per-employee saved overrides (resort_employee_budget_cost_configurations)
        // are stored as USD per project convention — no conversion needed.
        //
        // Cost TEMPLATES (resort_budget_costs) however have an `amount_unit`
        // column that can be 'MVR', 'USD', or '%'. When the live fallback
        // formula (Common::computeBudgetCostMonthlyValue) returns the value
        // for an MVR template, that value is denominated in MVR — view-budget's
        // JS multiplies by mvrToUsdRate (1/15.42) before summing. Mirror
        // that here. e.g. "Ramadan Bonus = 3000 MVR/year" should add
        // $194.55/year per applicable Maldivian, not $3,000.
        $dollarToMvr = (float) (DB::table('resort_site_settings')
            ->where('resort_id', $resortId)
            ->value('DollertoMVR') ?: 15.42);
        if ($dollarToMvr <= 0) $dollarToMvr = 15.42;
        $mvrToUsdRate = 1.0 / $dollarToMvr;

        $departments = ResortDepartment::where('resort_id', $resortId)
            ->where('status', 'active')
            ->get(['id', 'name']);

        $resortCosts = DB::table('resort_budget_costs')
            ->where('resort_id', $resortId)
            ->where('status', 'active')
            ->get(['id', 'particulars', 'cost_title', 'amount', 'amount_unit', 'cost_type', 'frequency', 'details']);

        // Pre-fetch all per-month salary overrides once, keyed by employee.
        $empMonthlyOverrides = DB::table('resort_employee_monthly_salaries')
            ->where('resort_id', $resortId)
            ->where('year', $year)
            ->get(['employee_id', 'month', 'current_salary', 'proposed_salary'])
            ->groupBy('employee_id');

        // Pre-fetch all saved cost-config overrides once, keyed by
        // (employee_id, resort_budget_cost_id, month). All values are
        // stored in USD per project convention.
        $savedCostOverrides = DB::table('resort_employee_budget_cost_configurations')
            ->where('resort_id', $resortId)
            ->where('year', $year)
            ->get(['employee_id', 'resort_budget_cost_id', 'month', 'value']);
        $savedByKey = [];
        foreach ($savedCostOverrides as $row) {
            $savedByKey[$row->employee_id][$row->resort_budget_cost_id][$row->month] = (float) $row->value;
        }

        // Pre-fetch every employee's assigned allowances (the per-employee
        // assignments from the Employee Detail page → Allowances section,
        // backed by `employees_allowance`). These were missing from the
        // budget aggregator entirely — only the Payroll module read them.
        // That meant the consolidated/view-budget totals diverged from
        // payroll by exactly the sum of every employee's allowance lines.
        //
        // Convention:
        //   amount_unit 'MVR' → convert to USD via 1/DollertoMVR
        //   amount_unit 'USD' (or anything else) → keep as USD
        //   Allowance is paid monthly → divide annual by 12 at use, OR
        //     treat as a monthly figure depending on stored convention.
        // The Payroll calc treats `amount` as a MONTHLY figure (see
        // PayrollController::fetchTimeAttendance around line 2172), so
        // we mirror that here: each row contributes `amount` per month.
        $employeeAllowancesMonthlyUsd = DB::table('employees_allowance as ea')
            ->join('employees as e', 'e.id', '=', 'ea.employee_id')
            ->where('e.resort_id', $resortId)
            ->select(
                'ea.employee_id',
                DB::raw(
                    "SUM(CASE WHEN ea.amount_unit = 'MVR' "
                  . "THEN ea.amount * {$mvrToUsdRate} ELSE ea.amount END) as monthly_usd"
                )
            )
            ->groupBy('ea.employee_id')
            ->pluck('monthly_usd', 'ea.employee_id');

        $MainArray = [];
        $DepartmentTotal = [];

        foreach ($departments as $dept) {
            $employees = DB::table('employees')
                ->where('resort_id', $resortId)
                ->where('Dept_id', $dept->id)
                ->where('status', 'Active')
                ->get(['id', 'Position_id', 'nationality', 'religion', 'basic_salary', 'proposed_salary', 'benefit_grid_level']);

            if ($employees->isEmpty()) continue;

            $byPosition = $employees->groupBy('Position_id');
            $deptTotal  = 0.0;

            foreach ($byPosition as $positionId => $emps) {
                if (!$positionId) continue;

                $position = DB::table('resort_positions')
                    ->where('id', $positionId)
                    ->first(['position_title', 'Rank']);
                if (!$position) continue;

                // Aggregate monthly totals across every employee in this
                // position group.
                $monthly = array_fill(1, 12, 0.0);

                foreach ($emps as $emp) {
                    // CANONICAL aggregator — same call view-budget makes via
                    // getEmployeeMonthlyData below and the same call Liability's
                    // Common::computeYearlyBudgetTotal will be migrated to.
                    // Computes (per the helper's docblock): per-month salary
                    // override or fallback + cost-template legs (with MVR→USD)
                    // + per-employee allowance leg. Returns annual USD total.
                    //
                    // Replaces the inline loop above so the three pages
                    // (consolidated-budget, view-budget, Liability) are
                    // FORCED to produce the same number — no more drift
                    // from any single page adding a new leg the others miss.
                    $annualUsd = Common::annualBudgetForEmployee($resortId, $year, $emp);
                    // Distribute evenly across the 12 monthly cells for the
                    // per-position breakdown row. The cell-by-cell view
                    // still uses Common::annualCostForEmployee per cost +
                    // per month, but the row total is what drives the
                    // dept badge so this is what matters for matching.
                    $perMonth = $annualUsd / 12;
                    for ($m = 1; $m <= 12; $m++) {
                        $monthly[$m] += $perMonth;
                    }
                }

                // Display values for the row header columns. The first
                // employee in the group seeds nation + basic salary; the
                // count goes in column 1 (No. of position).
                $first = $emps->first();
                $rankLabel = $position->Rank ?? '—';
                $nation    = $first->nationality ?? '—';

                // Currency-bearing cells (basic salary + 12 monthly totals)
                // are pre-rendered through Common::formatCurrency so they
                // switch symbol + value when the resort display currency
                // toggles between Dollar and MVR. Was emitted as raw
                // number_format strings before — the badge total swapped
                // currency at render time but the inner table cells stayed
                // in raw USD numbers, which is what the user reported.
                $basicCell = Common::formatCurrency((float) $first->basic_salary, 'USD');

                $rowArr = [
                    $position->position_title,
                    $emps->count(),
                    $rankLabel,
                    $nation,
                    $basicCell,
                ];
                for ($m = 1; $m <= 12; $m++) {
                    $rowArr[] = Common::formatCurrency($monthly[$m], 'USD');
                }

                $MainArray[$dept->name][] = $rowArr;
                $deptTotal += array_sum($monthly);
            }

            // -- vacant salaries + vacant cost configs for this dept --
            // view-budget rolls vacant slots into the per-dept badge
            // total (each vacant_index counts as another budgeted
            // position). Mirror that here so the consolidated dept
            // total = view-budget's dept total.
            //
            // CRITICAL: resort_vacant_budget_costs can carry STALE rows
            // from before a slot was filled (e.g. HRM has a vacant row
            // worth $7,893.75 but headcount=1 and the slot is now
            // filled). view-budget's getPositionEmployees endpoint
            // recomputes the live vacancy count as
            //   max(0, maxHeadcount - activeFilled)
            // (see BudgetController:2287-2303) and only loads vacant
            // indexes <= that count. Apply the same filter here so
            // orphaned vacant rows don't inflate the dept total.
            $realVacantCountByPosition = []; // populated below if vacants exist
            $vacants = DB::table('resort_vacant_budget_costs')
                ->where('resort_id', $resortId)
                ->where('department_id', $dept->id)
                ->where('year', $year)
                ->get(['id', 'position_id', 'department_id', 'vacant_index', 'basic_salary', 'current_salary']);

            if ($vacants->isNotEmpty()) {
                // Real-vacancy count per position (max budgeted headcount
                // minus currently-Active filled). Keep only vacants whose
                // vacant_index falls inside that range.
                $vacantPositionIds = $vacants->pluck('position_id')->unique()->all();
                $maxHeadByPosition = DB::table('position_monthly_data')
                    ->whereIn('position_id', $vacantPositionIds)
                    ->selectRaw('position_id, MAX(COALESCE(headcount, 0)) as max_head')
                    ->groupBy('position_id')
                    ->pluck('max_head', 'position_id')
                    ->toArray();
                $today = Carbon::today()->toDateString();
                $filledByPosition = DB::table('employees')
                    ->where('resort_id', $resortId)
                    ->where('Dept_id', $dept->id)
                    ->whereIn('Position_id', $vacantPositionIds)
                    ->where('status', 'Active')
                    ->where(function ($q) use ($today) {
                        $q->whereNull('last_working_day')
                          ->orWhereDate('last_working_day', '>', $today);
                    })
                    ->selectRaw('Position_id, COUNT(*) as filled')
                    ->groupBy('Position_id')
                    ->pluck('filled', 'Position_id')
                    ->toArray();
                $realVacantCountByPosition = [];
                foreach ($vacantPositionIds as $pid) {
                    $maxHead = (int) ($maxHeadByPosition[$pid] ?? 0);
                    $filled  = (int) ($filledByPosition[$pid] ?? 0);
                    $realVacantCountByPosition[$pid] = max(0, $maxHead - $filled);
                }
                $vacants = $vacants->filter(function ($v) use ($realVacantCountByPosition) {
                    $real = $realVacantCountByPosition[$v->position_id] ?? 0;
                    return (int) $v->vacant_index <= $real;
                })->values();
            }

            // CANONICAL vacant aggregation — call Common::annualBudgetForVacantSlot
            // for each surviving vacant. Replaces the legacy salary+cost dual
            // loops below. By going through the same helper view-budget calls
            // via getVacantMonthlyData, the two pages can no longer disagree
            // on vacant slots.
            $vacantTotal = 0.0;
            foreach ($vacants as $v) {
                $vacantTotal += Common::annualBudgetForVacantSlot($resortId, $year, $v);
            }
            $deptTotal += $vacantTotal;

            if (!empty($MainArray[$dept->name])) {
                $DepartmentTotal[$dept->name] = $deptTotal;
            } elseif ($vacantTotal > 0) {
                // Dept has no filled employees but does have vacant
                // budget — keep it visible with the vacant-only total.
                $DepartmentTotal[$dept->name] = $deptTotal;
                $MainArray[$dept->name] = []; // no display rows yet
            }
        }

        return [$MainArray, $DepartmentTotal, $header];
    }

    public function viewConsolidatedBudget(Request $request, $resortId)
    {
        // {resortId} is a client-supplied URL segment — checkResortPermission
        // only validates page-level permission, never that this segment
        // matches the logged-in admin's own resort. Without this guard any
        // resort-admin could read another resort's full consolidated budget
        // by editing the URL.
        if ((int) $resortId !== (int) $this->resort->resort_id) {
            abort(403, 'You do not have access to this organization.');
        }

        // This URL is the AJAX data endpoint of the Consolidated Budget
        // page; a plain browser GET has no view of its own ('budget.consolidated'
        // never existed) — send it to the real page instead of a 500.
        if (!$request->ajax()) {
            return redirect()->route('resort.budget.consolidatebudget');
        }

        $selectedYear = $request->get('year', Carbon::now()->year);
        $employeeRankPosition = Common::getEmployeeRankPosition( $this->resort->getEmployee);

        // Resort-wide setting, same value for every employee/vacant row on
        // this page — fetch once here instead of position_tree_item.blade.php
        // re-querying it per employee/vacant/totals-row (previously ~600
        // duplicate queries across a 19-position page, most of this
        // endpoint's 1500+ query count). Display-only conversion rate used
        // by the blade's own cost-cell currency formatting — does not feed
        // Common::annualBudgetForEmployee/VacantSlot's calculated totals,
        // which fetch their own resort settings internally.
        $mvrToDollarRate = 1 / 15.42;
        $resortSettingsForRate = ResortSiteSettings::where('resort_id', $resortId)->first();
        if ($resortSettingsForRate && $resortSettingsForRate->DollertoMVR) {
            $mvrToDollarRate = 1 / $resortSettingsForRate->DollertoMVR;
        }

        // Tab key (permanent / nonpermanent / all) — same model as
        // ViewManning()/ViewBudget() (build spec item 2.1). Unlike those,
        // this endpoint already builds one big in-memory tree per category
        // (not a lazy per-node AJAX system), so "All Combined" merges the
        // 3 categories' trees for real (mergeConsolidatedBudgetTrees()
        // below) instead of the reduced-risk representative-fallback used
        // on View Budget's deep drill-down. "Casual & Intern" still uses
        // the `sub` in-page toggle (Casual XOR Intern rendered at a time)
        // — this page's markup/JS wasn't built for two full trees stacked
        // in one card, and duplicating that is out of scope here.
        $categoryView = $request->get('category_view', 'permanent');
        $categoriesNeeded = match ($categoryView) {
            'nonpermanent' => ['Casual', 'Intern'],
            'all'          => ['Permanent', 'Casual', 'Intern'],
            default        => ['Permanent'],
        };

        // Single-category tree builder extracted into
        // resolveConsolidatedCategoryTree() (below) — called once per needed
        // category, and reused as-is by assembleConsolidatedExportData() for
        // the Excel export instead of being copy-pasted there.

        // Non-ajax direct-URL access never participates in the tab
        // feature (the page's own JS always calls this via $.ajax with a
        // category_view) — preserve the exact original single-category
        // (Permanent) behavior/response shape for that path untouched.
        $categoryResults = [];
        foreach ($categoriesNeeded as $cat) {
            $categoryResults[$cat] = $this->resolveConsolidatedCategoryTree($cat, $selectedYear, $resortId, $employeeRankPosition, $mvrToDollarRate, $request->ajax());
        }

        if ($categoryView === 'nonpermanent') {
            $activeSub = in_array($request->input('sub'), ['Casual', 'Intern'], true) ? $request->input('sub') : 'Casual';
            $consolidatedBudget = $categoryResults[$activeSub]['consolidatedBudget'];
            $header = $categoryResults[$activeSub]['header'];
            $resortCosts = $categoryResults[$activeSub]['resortCosts'];
        } elseif ($categoryView === 'all') {
            // Real merge (not a representative-fallback) — this endpoint
            // builds one in-memory nested array per category rather than
            // View Budget's lazy per-node AJAX system, so combining the up
            // to 3 trees here is tractable: same division/department/
            // section/position NAMES recur across categories (they're the
            // same catalog entities), so matching on those names and
            // summing each level's already-computed calculated_total
            // (rather than re-deriving it) is correct and doesn't risk
            // double-counting.
            $merged = $this->mergeConsolidatedBudgetTrees(array_map(fn ($r) => $r['consolidatedBudget'], $categoryResults));
            $consolidatedBudget = $merged;
            $header = $categoryResults['Permanent']['header'];
            // WP2.1 — "All Combined" blends employees of every category in
            // one tree, so the cost-line columns must cover all 3
            // categories' cost lines too (union by id+category so
            // Permanent/Casual/Intern lines with colliding ids don't
            // collapse into each other); a given row only has values under
            // its own category's columns, which is correct here, not a bug.
            $resortCosts = collect($categoryResults)->flatMap(fn ($r) => $r['resortCosts'])->values();
        } else {
            $consolidatedBudget = $categoryResults['Permanent']['consolidatedBudget'];
            $header = $categoryResults['Permanent']['header'];
            $resortCosts = $categoryResults['Permanent']['resortCosts'];
        }

        $html = view('resorts.renderfiles.consolidated', compact(
            'consolidatedBudget',
            'header',
            'resortCosts',
            'selectedYear',
            'employeeRankPosition',
            'mvrToDollarRate'
        ))->render();

        // WP7(D4) — Send To Finance/Send To GM must enable only once every
        // department has submitted (for every category the current tab
        // covers — 'all' needs all 3, 'nonpermanent' needs both Casual and
        // Intern, 'permanent' needs just Permanent). This used to be
        // hardcoded true, so the buttons' enabled state never reflected
        // reality; the JS also had the true/false meaning backwards (see
        // consolidated.blade.php fetchConsolidatedBudget()), so in practice
        // the buttons were simply always disabled.
        // WP7.1/WP7.3 — inactive depts must not count toward the total, and
        // a draft (or a row sent back to draft by ReviseBudget() — A3) must
        // not count as submitted, same fix as SendToFinance()'s own gate.
        $allDepartments = ResortDepartment::where('resort_id', $resortId)->where('status', 'active')->get(['id', 'name']);
        $submittedDeptIdsByCategory = [];
        foreach ($categoriesNeeded as $cat) {
            $submittedDeptIdsByCategory[$cat] = ManningResponse::where('year', $selectedYear)
                ->where('resort_id', $resortId)
                ->where('employment_type', $cat)
                ->where('status', 'submitted')
                ->pluck('dept_id')
                ->unique()
                ->all();
        }
        $missingDepartments = [];
        foreach ($allDepartments as $dept) {
            foreach ($categoriesNeeded as $cat) {
                if (!in_array($dept->id, $submittedDeptIdsByCategory[$cat], true)) {
                    $missingDepartments[] = $dept->name;
                    break;
                }
            }
        }
        $totalDepartments = $allDepartments->count();
        $missingDepartments = array_values(array_unique($missingDepartments));

        return response()->json([
            'html' => $html,
            'isBudgetCompleted' => empty($missingDepartments),
            'totalDepartments' => $totalDepartments,
            'submittedDepartments' => $totalDepartments - count($missingDepartments),
            'missingDepartments' => $missingDepartments,
        ]);
    }

    /**
     * Builds the full division/department/section/position tree for one
     * employment-type category (Permanent/Casual/Intern), batch-fetching
     * everything up front. Extracted out of viewConsolidatedBudget() (its
     * sole caller before this) so assembleConsolidatedExportData() can call
     * it too, instead of duplicating this ~700-line closure into the
     * Excel export path. $ajaxLike takes the place of $request->ajax() —
     * every real caller already resolves that to true before this runs.
     */
    protected function resolveConsolidatedCategoryTree($employmentType, $selectedYear, $resortId, $employeeRankPosition, $mvrToDollarRate, bool $ajaxLike = true)
    {
        // Retrieve manning responses by resort and year
        if(($employeeRankPosition['position'] != "HR" && ($employeeRankPosition['rank'] != "HOD" || $employeeRankPosition['rank'] != "XCOM" )) && ($employeeRankPosition['position'] != "GM" && ($employeeRankPosition['rank'] != "HOD" || $employeeRankPosition['rank'] != "XCOM" )) && ($employeeRankPosition['position'] != "Finance" && ($employeeRankPosition['rank'] != "HOD" || $employeeRankPosition['rank'] != "XCOM" ))) {
            $yearlyBudgets = ManningResponse::where('year', $selectedYear)
                                ->where('resort_id', $resortId)
                                ->where('dept_id', $this->resort->getEmployee->Dept_id)
                                ->where('employment_type', $employmentType)
                                ->with(['positionMonthlyData', 'GetBudgetStatus'])
                                ->get();
        }elseif($employeeRankPosition['position'] == "Finance" && ($employeeRankPosition['rank'] == "HOD" || $employeeRankPosition['rank'] == "XCOM" )){
            $yearlyBudgets = ManningResponse::where('year', $selectedYear)
                            ->where('resort_id', $resortId)
                            ->where('employment_type', $employmentType)
                            ->whereIn('budget_process_status', ['Finance', 'GM'])
                            ->with(['positionMonthlyData', 'GetBudgetStatus'])
                            ->get();
        }elseif($employeeRankPosition['position'] == "GM" && ($employeeRankPosition['rank'] == "HOD" || $employeeRankPosition['rank'] == "XCOM" )){
            $yearlyBudgets = ManningResponse::where('year', $selectedYear)
                            ->where('resort_id', $resortId)
                            ->where('employment_type', $employmentType)
                            ->where('budget_process_status', 'GM')
                            ->with(['positionMonthlyData', 'GetBudgetStatus'])
                            ->get();
        }
        else
        {
            $yearlyBudgets = ManningResponse::where('year', $selectedYear)
            ->where('resort_id', $resortId)
            ->where('employment_type', $employmentType)
            ->with(['positionMonthlyData', 'GetBudgetStatus'])
            ->get();
        }

        // Department iteration source-of-truth: ALL active resort_departments
        // (subject to the role scope above), NOT just departments with a
        // matching manning response. The prior implementation iterated
        // `foreach ($yearlyBudgets as $response)` — so a department that
        // hadn't been put through manning yet (e.g. Executive Office,
        // Learning and Development, Security) silently vanished from the
        // consolidated view even though it had active employees and
        // vacant slots that DID exist in the canonical aggregator.
        //
        // Now: we fetch `$inScopeDeptIds` from the same role rules, then
        // iterate those departments. The manning response (if any) is
        // looked up by dept_id for metadata only.
        $manningByDept = $yearlyBudgets->keyBy('dept_id');

        if (($employeeRankPosition['position'] != "HR" && ($employeeRankPosition['rank'] != "HOD" || $employeeRankPosition['rank'] != "XCOM")) && ($employeeRankPosition['position'] != "GM" && ($employeeRankPosition['rank'] != "HOD" || $employeeRankPosition['rank'] != "XCOM")) && ($employeeRankPosition['position'] != "Finance" && ($employeeRankPosition['rank'] != "HOD" || $employeeRankPosition['rank'] != "XCOM"))) {
            // Non-HR/GM/Finance HOD: own department only.
            $inScopeDeptIds = [$this->resort->getEmployee->Dept_id];
        } elseif ($employeeRankPosition['position'] == "Finance" && ($employeeRankPosition['rank'] == "HOD" || $employeeRankPosition['rank'] == "XCOM")) {
            // Finance: depts whose manning has reached Finance / GM stage.
            $inScopeDeptIds = $yearlyBudgets->pluck('dept_id')->all();
        } elseif ($employeeRankPosition['position'] == "GM" && ($employeeRankPosition['rank'] == "HOD" || $employeeRankPosition['rank'] == "XCOM")) {
            // GM: depts whose manning has reached GM stage.
            $inScopeDeptIds = $yearlyBudgets->pluck('dept_id')->all();
        } else {
            // HR / master admin / catchall: ALL active departments of the
            // resort, even those without a manning response yet.
            $inScopeDeptIds = ResortDepartment::where('resort_id', $resortId)
                ->where('status', 'active')
                ->pluck('id')
                ->all();
        }

        $departmentsInScope = ResortDepartment::with('division', 'sections')
            ->whereIn('id', $inScopeDeptIds)
            ->where('resort_id', $resortId)
            ->get();

        // Multi-category ("All Combined"/"Casual & Intern") calls this
        // closure once per category — a category can legitimately have
        // zero in-scope departments (e.g. Intern manning never done for
        // this resort) where the single-category flow below assumes at
        // least the legacy non-ajax $MainArray branch is reachable. Short-
        // circuit with an empty tree instead of falling into that branch,
        // which doesn't handle ajax requests at all.
        if ($ajaxLike && $departmentsInScope->isEmpty()) {
            return ['consolidatedBudget' => [], 'header' => []];
        }

        if ($departmentsInScope->isNotEmpty())
        {
            // Initialize the consolidated budget array and retrieve unique headers.
            // WP2 (D2) — this closure runs once per category (see comment
            // above), so $employmentType here is always one concrete
            // category, never 'All' — Casual/Intern headers must come from
            // their own Cost Configuration, never resort_budget_costs.
            $consolidatedBudget = [];
            $header = Common::getCachedActiveResortCosts($resortId, $employmentType)
                ->pluck('particulars')
                ->filter()
                ->unique()
                ->values()
                ->toArray();

            // ---- Batch-fetch per-employee/per-vacant calculation inputs
            // BEFORE the department/position loop below, instead of one
            // query per employee — and, for cost templates, one query per
            // employee PER TEMPLATE — inside it (previously ~620 of this
            // endpoint's ~1500 queries). The pure
            // Common::computeAnnualCostFromData() / computeAnnualSalaryFromMonthlyOverrides()
            // helpers do the exact same arithmetic as the unbatched
            // Common::annualBudgetForEmployee() / annualBudgetForVacantSlot()
            // — this only changes how their inputs are fetched (same
            // pattern already proven by BudgetController::getAllBudgetTotals()
            // for View Budget's badge endpoint). Employees/vacants don't
            // need the department loop's position-catalog logic to be
            // located — they carry their own Position_id/position_id
            // columns directly — so all of this can be fetched resort-wide
            // (scoped to in-scope departments) up front.
            $inScopeDeptIdsForBatch = $departmentsInScope->pluck('id')->all();
            // Section 9 audit — was missing $employmentType, so every
            // category (including Casual/Intern) got PERMANENT cost lines
            // here (computeEmployeeYearlyTotalBatched()'s own comment
            // wrongly assumed this was already category-scoped). This
            // closure runs once per category (see $resolveCategory above),
            // so $employmentType is exactly the category being rendered.
            $activeResortCostsForBatch = Common::getCachedActiveResortCosts($resortId, $employmentType);

            // Resort-wide, not scoped to $inScopeDeptIdsForBatch: the
            // per-position employee fetch below (unchanged) filters by
            // Position_id only, not by the employee's own Dept_id — an
            // employee's Dept_id isn't guaranteed to match their
            // position's department (legacy data). Scoping this pre-fetch
            // by Dept_id could silently exclude such an employee's cost
            // data. Fetching resort-wide costs a handful of extra rows in
            // memory but can never under-fetch relative to the original
            // per-position query's own actual scope.
            $allActiveEmployeeIds = DB::table('employees')
                ->where('resort_id', $resortId)
                ->where('status', 'Active')
                ->pluck('id')
                ->all();

            // Cost-config rows for those employees. No department/position
            // filter here — annualCostForEmployee()'s own query doesn't
            // filter by those either, preserved exactly for the
            // CALCULATION grouping. The DISPLAY grouping (per-cell values
            // in the table) is scoped by dept+position, matching the
            // original per-employee display query's exact WHERE clause.
            $empCostConfigsRaw = ResortEmployeeBudgetCostConfiguration::whereIn('employee_id', $allActiveEmployeeIds)
                ->where('resort_id', $resortId)
                ->where('year', $selectedYear)
                ->get();

            $empCostByEmpCostMonth = [];   // [employee_id][cost_id][month] = value
            $empCostByEmpDeptPosCost = []; // ["employee:dept:position"][cost_id] = aggregated object
            foreach ($empCostConfigsRaw as $cfg) {
                $empCostByEmpCostMonth[$cfg->employee_id][$cfg->resort_budget_cost_id][$cfg->month] = $cfg->value;

                $dKey = $cfg->employee_id . ':' . $cfg->department_id . ':' . $cfg->position_id;
                if (!isset($empCostByEmpDeptPosCost[$dKey][$cfg->resort_budget_cost_id])) {
                    $empCostByEmpDeptPosCost[$dKey][$cfg->resort_budget_cost_id] = (object) [
                        'resort_budget_cost_id' => $cfg->resort_budget_cost_id,
                        'value' => 0,
                        'currency' => $cfg->currency,
                        'hours' => 0,
                    ];
                }
                $empCostByEmpDeptPosCost[$dKey][$cfg->resort_budget_cost_id]->value += $cfg->value;
                $empCostByEmpDeptPosCost[$dKey][$cfg->resort_budget_cost_id]->hours += $cfg->hours ?? 0;
            }

            $empMonthlySalariesByEmployee = []; // [employee_id][month] = row
            foreach (DB::table('resort_employee_monthly_salaries')
                ->whereIn('employee_id', $allActiveEmployeeIds)
                ->where('resort_id', $resortId)
                ->where('year', $selectedYear)
                ->get(['employee_id', 'month', 'current_salary', 'proposed_salary']) as $row) {
                $empMonthlySalariesByEmployee[$row->employee_id][$row->month] = $row;
            }

            $empAllowanceByEmployee = DB::table('employees_allowance')
                ->whereIn('employee_id', $allActiveEmployeeIds)
                ->selectRaw("employee_id, COALESCE(SUM(CASE WHEN amount_unit = 'MVR' THEN amount * ? ELSE amount END), 0) as total", [$mvrToDollarRate])
                ->groupBy('employee_id')
                ->pluck('total', 'employee_id');

            // Vacant slots across every in-scope department.
            $allVacantRowsForBatch = ResortVacantBudgetCost::where('resort_id', $resortId)
                ->where('year', $selectedYear)
                ->whereIn('department_id', $inScopeDeptIdsForBatch)
                ->orderBy('vacant_index')
                ->get();
            $vacantRowsByPositionDept = []; // "position:department" => [rows]
            foreach ($allVacantRowsForBatch as $v) {
                $vacantRowsByPositionDept[$v->position_id . ':' . $v->department_id][] = $v;
            }
            $allVacantIdsForBatch = $allVacantRowsForBatch->pluck('id')->all();

            $vacantCostSumByVacantId = []; // [vacant_budget_cost_id] = total (matches ->sum('value'), calculation path)
            $vacantCostByVacantId = [];    // [vacant_budget_cost_id][cost_id] = aggregated object (display path)
            foreach (ResortVacantBudgetCostConfiguration::whereIn('vacant_budget_cost_id', $allVacantIdsForBatch)->get() as $cfg) {
                $vacantCostSumByVacantId[$cfg->vacant_budget_cost_id] = ($vacantCostSumByVacantId[$cfg->vacant_budget_cost_id] ?? 0) + $cfg->value;

                if (!isset($vacantCostByVacantId[$cfg->vacant_budget_cost_id][$cfg->resort_budget_cost_id])) {
                    $vacantCostByVacantId[$cfg->vacant_budget_cost_id][$cfg->resort_budget_cost_id] = (object) [
                        'resort_budget_cost_id' => $cfg->resort_budget_cost_id,
                        'value' => 0,
                        'currency' => $cfg->currency,
                        'hours' => 0,
                    ];
                }
                $vacantCostByVacantId[$cfg->vacant_budget_cost_id][$cfg->resort_budget_cost_id]->value += $cfg->value;
                $vacantCostByVacantId[$cfg->vacant_budget_cost_id][$cfg->resort_budget_cost_id]->hours += $cfg->hours ?? 0;
            }

            $vacantMonthlySalariesByKey = []; // "position:department:vacant_index"[month] = row
            foreach (DB::table('resort_vacant_monthly_salaries')
                ->where('resort_id', $resortId)
                ->where('year', $selectedYear)
                ->whereIn('department_id', $inScopeDeptIdsForBatch)
                ->get(['position_id', 'department_id', 'vacant_index', 'month', 'current_salary', 'proposed_salary']) as $row) {
                $vacantMonthlySalariesByKey[$row->position_id . ':' . $row->department_id . ':' . $row->vacant_index][$row->month] = $row;
            }

            foreach ($departmentsInScope as $department) {
                // Optional metadata — null when this dept hasn't been put
                // through manning for the year yet.
                $response = $manningByDept->get($department->id);

                $divisionName = $department->division ? $department->division->name : 'No Division';
                $divisionId = $department->division ? $department->division->id : 0;
                $departmentName = $department->name;
                $departmentId = $department->id;

                // Initialize division if not exists
                if (!isset($consolidatedBudget[$divisionName])) {
                    $consolidatedBudget[$divisionName] = [
                        'division_id' => $divisionId,
                        'departments' => []
                    ];
                }

                // Initialize department if not exists. Manning-response
                // metadata is optional — depts without a manning row yet
                // show zero headcounts but still render their employees
                // and vacant slots from the canonical helpers.
                if (!isset($consolidatedBudget[$divisionName]['departments'][$departmentName])) {
                    $consolidatedBudget[$divisionName]['departments'][$departmentName] = [
                        'department_id' => $departmentId,
                        'manning_response_id' => $response ? $response->id : null,
                        'total_headcount'     => $response ? $response->total_headcount : 0,
                        'filled_positions'    => $response ? $response->total_filled_positions : 0,
                        'vacant_positions'    => $response ? $response->total_vacant_positions : 0,
                        'sections' => [],
                        'positions' => []
                    ];
                }

                // Position-set source-of-truth: align with ViewBudget. That
                // method iterates ALL resort_positions for the department
                // (LEFT-joined to position_monthly_data), so a position with
                // no PMD row still shows up. The previous implementation here
                // looped over $response->positionMonthlyData->unique() which
                // silently DROPPED any position not yet registered in PMD —
                // producing a smaller consolidated total than view-budget for
                // the same department (HR / A&G were each $24,114.52 short
                // because of this).
                //
                // We also union in any position that has an active employee in
                // this department even if it isn't catalogued under
                // resort_positions.dept_id (legacy data), again matching
                // view-budget's effective coverage.
                // WP6(D6) — same fix as ViewBudget/ViewManning: this closure
                // runs once per category, so the catalog itself must be
                // scoped to it, not just the headcount data below.
                $catalogPositions = ResortPosition::where('resort_id', $resortId)
                    ->where('dept_id', $departmentId)
                    ->forCategory($employmentType)
                    ->get();

                // WP7 issue #1 — the row-rule below (a position only
                // belongs to this year+dept+category if a
                // position_monthly_data row ties it to THIS year's
                // manning_response, same rule GetYearBasePositions()
                // uses) used to apply only when $selectedYear was in the
                // past. A Casual/Intern position is created ad hoc per
                // manning submission (unlike Permanent positions, which
                // are structural/evergreen) and its resort_positions row
                // persists afterwards — so leaving the current/future-year
                // branch unfiltered let a position created for e.g. 2027
                // keep leaking into every other year's tab, including the
                // current year and any future year. Apply the same strict
                // row rule unconditionally; only the active-employee
                // carve-out (a real employee sitting in a position the
                // manning data hasn't caught up to yet) stays limited to
                // the current/future-year branch.
                $yearPositionIds = $response
                    ? DB::table('position_monthly_data')
                        ->where('manning_response_id', $response->id)
                        ->distinct()
                        ->pluck('position_id')
                        ->all()
                    : [];
                $catalogPositions = $catalogPositions->whereIn('id', $yearPositionIds)->values();

                if ($selectedYear >= (int) date('Y')) {
                    $employeePositionIds = DB::table('employees')
                        ->where('resort_id', $resortId)
                        ->where('Dept_id', $departmentId)
                        ->where('status', 'Active')
                        ->whereNotNull('Position_id')
                        ->pluck('Position_id')
                        ->unique()
                        ->all();

                    $missingEmployeePositionIds = array_diff(
                        $employeePositionIds,
                        $catalogPositions->pluck('id')->all()
                    );
                    if (!empty($missingEmployeePositionIds)) {
                        $extra = ResortPosition::where('resort_id', $resortId)
                            ->whereIn('id', $missingEmployeePositionIds)
                            ->forCategory($employmentType)
                            ->get();
                        $catalogPositions = $catalogPositions->concat($extra);
                    }
                }

                foreach ($catalogPositions as $position) {
                    $positionName = $position->position_title;
                    $positionRank = $position->Rank;
                    $positionId = $position->id;
                    $sectionId = $position->section_id ?? null;

                    // Get vacant count from resorts_child_notifications through manning_response
                    // resorts_child_notifications -> budget_statuses -> manning_responses -> position_monthly_data
                    $budgetStatus = $response ? BudgetStatus::where('Budget_id', $response->id)->first() : null;
                    $isPositionInManningRequest = false;

                    // Initialize max counts
                    $maxHeadcount = 0;
                    $maxFilledcount = 0;
                    $maxVacantFromMonthly = 0;
                    $maxVacantcount = 0;

                    // Get position monthly data for this specific position from the manning_response.
                    // Empty collection when this dept has no manning yet — the
                    // canonical helpers below still aggregate employees and
                    // vacants from their respective tables.
                    $positionMonthlyDataForPosition = $response
                        ? $response->positionMonthlyData->where('position_id', $positionId)
                        : collect();

                    // Calculate max counts across all months for this position
                    foreach ($positionMonthlyDataForPosition as $dataByMonth) {
                        $headcount = $dataByMonth->headcount ?? 0;
                        $filledcount = $dataByMonth->filledcount ?? 0;
                        $vacantcount = $dataByMonth->vacantcount ?? 0;

                        // Calculate max counts for the current position
                        $maxHeadcount = max($maxHeadcount, $headcount);
                        $maxFilledcount = max($maxFilledcount, $filledcount);
                        $maxVacantFromMonthly = max($maxVacantFromMonthly, $vacantcount);
                    }

                    if ($budgetStatus) {
                        // Check if THIS specific position is in the manning request via resorts_child_notifications
                        $childNotification = ResortsChildNotifications::where('Parent_msg_id', $budgetStatus->message_id)
                            ->where('Position_id', $positionId)
                            ->where('Department_id', $departmentId)
                            ->first();

                        if ($childNotification) {
                            $isPositionInManningRequest = true;

                            // Priority 1: Use vacant count from position_monthly_data (from manning_responses)
                            // This comes from manning_responses.total_vacant_positions properly filtered by position, dept_id, year
                            $maxVacantcount = $maxVacantFromMonthly;

                        } else {
                            // Position not in resorts_child_notifications, use calculated value from position_monthly_data
                            $maxVacantcount = $maxVacantFromMonthly > 0 ? $maxVacantFromMonthly : max(0, $maxHeadcount - $maxFilledcount);
                        }
                    } else {
                        // No budget status, calculate from position_monthly_data if available
                        $maxVacantcount = $maxVacantFromMonthly > 0 ? $maxVacantFromMonthly : max(0, $maxHeadcount - $maxFilledcount);
                    }

                    // Get employees for this position. Selecting `e.id` (no
                    // alias) in addition to `emp_id` so Common::annualBudgetForEmployee()
                    // can read $employee->id, and adding nationality+religion
                    // for that helper's Locals/Xpat/Muslim cost-template filter.
                    $employees = DB::table('employees as e')
                        ->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                        ->where('e.Position_id', $positionId)
                        ->where('e.status', 'Active')
                        ->where('e.resort_id', $resortId)
                        // Same category match as ViewBudget/ViewManning's
                        // employees queries — without this, a Casual/Intern
                        // employee in this position slot would count (and
                        // cost) toward whichever category tab is open.
                        ->whereIn('e.employment_type', Common::manningCategoryEmploymentTypes($employmentType))
                        ->select(
                            'e.id as emp_id',
                            'e.id',
                            'e.Admin_Parent_id',
                            'ra.first_name',
                            'ra.last_name', 'ra.gender',
                            'e.rank',
                            'e.employment_type',
                            'e.nationality',
                            'e.religion',
                            'e.basic_salary',
                            'e.proposed_salary'
                        )
                        ->get();

                    // Cost configs + yearly total now come from the maps
                    // batch-fetched before this loop instead of one query
                    // per employee (display aggregation) plus one query per
                    // employee-per-cost-template (Common::annualBudgetForEmployee's
                    // internal queries). Same arithmetic, same scoping —
                    // see the batch-fetch block above for exactly how each
                    // map mirrors the query it replaces.
                    foreach ($employees as $employee) {
                        // Round profile photo on Consolidated Budget's employee
                        // rows, same source as View Budget's leaf rows.
                        $employee->picture = Common::getResortUserPicture($employee->Admin_Parent_id);

                        // Calculate yearly totals for salaries
                        // For consolidated budget: Always use employees table values * 12 (same as budget view)
                        // WP3 — Casual/Intern: employees.basic_salary is
                        // always null (D3's resolver is the one source).
                        // Display-only, matches getEmployeeMonthlyData()'s
                        // same fix; doesn't feed the row total (already
                        // excludes a separate salary leg for non-Permanent).
                        if (Common::manningCategory($employee->employment_type ?? '') !== 'Permanent') {
                            $resolvedSalary = Common::casualInternBasicSalary($employee)['amount'] * 12;
                            $employee->configured_basic_salary = $resolvedSalary;
                            $employee->configured_current_salary = $resolvedSalary;
                        } else {
                            $employee->configured_basic_salary = ($employee->basic_salary ?? 0) * 12;
                            $employee->configured_current_salary = ($employee->proposed_salary ?? 0) * 12;
                        }

                        // Display aggregation — matches the original
                        // ->where('employee_id',...)->where('department_id',...)->where('position_id',...)
                        // scope exactly, just looked up instead of queried.
                        $dKey = $employee->emp_id . ':' . $departmentId . ':' . $positionId;
                        $employee->budget_configurations = collect(array_values($empCostByEmpDeptPosCost[$dKey] ?? []));

                        // Yearly total — same arithmetic as
                        // Common::annualBudgetForEmployee(), fed from the
                        // batch-fetched maps instead of re-querying.
                        $employee->yearly_total = $this->computeEmployeeYearlyTotalBatched(
                            $employee,
                            (int) $selectedYear,
                            $activeResortCostsForBatch,
                            $empCostByEmpCostMonth[$employee->emp_id] ?? [],
                            $mvrToDollarRate,
                            $empMonthlySalariesByEmployee[$employee->emp_id] ?? [],
                            (float) ($empAllowanceByEmployee[$employee->emp_id] ?? 0)
                        );
                        // Annual allowance leg (employees_allowance), broken
                        // out separately from yearly_total — the Consolidated
                        // Budget export needs this as its own visible,
                        // editable column so its row Total can reconstruct
                        // (and stay reconcilable with) yearly_total via a
                        // live formula instead of a baked-in number.
                        $employee->allowance_yearly = (float) ($empAllowanceByEmployee[$employee->emp_id] ?? 0) * 12;
                    }

                    // Load vacant budget cost configurations - SUM FOR ENTIRE YEAR.
                    //
                    // Previously this iterated `for ($i = 1; $i <= $maxVacantcount;
                    // $i++)` where $maxVacantcount came from position_monthly_data
                    // (i.e. manning response). That silently DROPPED every
                    // vacant row in resort_vacant_budget_costs whose position
                    // had no PMD entry — exactly the F&B $6,628 gap we saw on
                    // live (and the $20,350 HR gap, and $76,144 Accounting gap).
                    //
                    // Now we iterate the persisted vacant rows directly so
                    // every vacant slot HR created for this (dept, position,
                    // year) shows up regardless of manning state.
                    $vacantConfigurations = [];
                    // Pre-fetched above (batch-fetch block) instead of one
                    // query per position.
                    $vacantRowsForPosition = collect($vacantRowsByPositionDept[$positionId . ':' . $departmentId] ?? [])
                        ->sortBy('vacant_index')
                        ->values();
                    // Bump $maxVacantcount so calculatePositionTotal's loop
                    // (which still iterates by index) sees every slot.
                    $maxVacantcount = max($maxVacantcount, $vacantRowsForPosition->count());
                    foreach ($vacantRowsForPosition as $vacantBudgetCost) {
                        $i = (int) $vacantBudgetCost->vacant_index ?: 1;

                        // Configs for this vacant slot — looked up instead
                        // of queried (batch-fetched above).
                        $aggregatedVacantConfigs = $vacantCostByVacantId[$vacantBudgetCost->id] ?? [];

                        // For consolidated budget: Always use base values from resort_vacant_budget_costs * 12 (same as budget view)
                        $yearlyBasicSalary = ($vacantBudgetCost->basic_salary ?? 0) * 12;
                        $yearlyCurrentSalary = ($vacantBudgetCost->current_salary ?? 0) * 12;

                        // Update the vacant budget cost with yearly totals
                        $vacantBudgetCost->basic_salary = $yearlyBasicSalary;
                        $vacantBudgetCost->current_salary = $yearlyCurrentSalary;

                        $vacantConfigurations[$i] = [
                            'vacant_budget_cost' => $vacantBudgetCost,
                            'configurations' => collect(array_values($aggregatedVacantConfigs))
                        ];

                        // Yearly total: same arithmetic as
                        // Common::annualBudgetForVacantSlot(), fed from the
                        // batch-fetched maps instead of re-querying. Note we
                        // pass the ORIGINAL monthly basic_salary/current_salary
                        // (reversing the ×12 above), matching the unbatched
                        // helper's own salary-leg fallback exactly.
                        $vacantForHelper = (object) [
                            'id'             => $vacantBudgetCost->id,
                            'position_id'    => $vacantBudgetCost->position_id,
                            'department_id'  => $vacantBudgetCost->department_id,
                            'vacant_index'   => $vacantBudgetCost->vacant_index,
                            'basic_salary'   => $yearlyBasicSalary / 12,
                            'current_salary' => $yearlyCurrentSalary / 12,
                        ];
                        $vacantConfigurations[$i]['yearly_total'] = $this->computeVacantYearlyTotalBatched(
                            $vacantForHelper,
                            $vacantCostSumByVacantId,
                            $vacantMonthlySalariesByKey,
                            $employmentType,
                            (int) $selectedYear,
                            $activeResortCostsForBatch
                        );
                    }

                    $positionData = [
                        'position_id' => $positionId,
                        'rank' => $positionRank,
                        // WP1 — rank label for a vacant Casual/Intern slot
                        // (rank 0); this position is already scoped to
                        // $employmentType by the catalog filter above.
                        'employment_type' => $employmentType,
                        'max_counts' => [
                            'max_headcount' => $maxHeadcount,
                            'max_vacantcount' => $maxVacantcount,
                            'max_filledcount' => $maxFilledcount,
                        ],
                        'employees' => $employees,
                        'vacant_count' => $maxVacantcount,
                        'vacant_configurations' => $vacantConfigurations
                    ];

                    // If position belongs to a section
                    if ($sectionId) {
                        $section = ResortSection::find($sectionId);
                        $sectionName = $section ? $section->name : 'Unknown Section';

                        if (!isset($consolidatedBudget[$divisionName]['departments'][$departmentName]['sections'][$sectionName])) {
                            $consolidatedBudget[$divisionName]['departments'][$departmentName]['sections'][$sectionName] = [
                                'section_id' => $sectionId,
                                'positions' => []
                            ];
                        }

                        $consolidatedBudget[$divisionName]['departments'][$departmentName]['sections'][$sectionName]['positions'][$positionName] = $positionData;
                    } else {
                        // Position directly under department
                        $consolidatedBudget[$divisionName]['departments'][$departmentName]['positions'][$positionName] = $positionData;
                    }
                }
            }

            // Get additional resort costs by particular cost title.
            // WP2 (D2) — category-scoped, same reasoning as $header above.
            $resortCosts = Common::getCachedActiveResortCosts($resortId, $employmentType);

            // Calculate and store totals for all levels (Position, Section, Department, Division)
            if (!empty($consolidatedBudget)) {
                foreach ($consolidatedBudget as $divisionName => &$divisionData) {
                    $divisionTotal = 0;

                    foreach ($divisionData['departments'] as $departmentName => &$departmentData) {
                        $departmentTotal = 0;

                        // Calculate totals for sections
                        if (!empty($departmentData['sections'])) {
                            foreach ($departmentData['sections'] as $sectionName => &$sectionData) {
                                $sectionTotal = 0;

                                // Calculate totals for positions in section
                                if (!empty($sectionData['positions'])) {
                                    foreach ($sectionData['positions'] as $positionName => &$positionData) {
                                        $positionTotal = Common::calculatePositionTotal($positionData, $resortCosts, $resortId);
                                        $positionData['calculated_total'] = $positionTotal;
                                        $sectionTotal += $positionTotal;
                                    }
                                }

                                $sectionData['calculated_total'] = $sectionTotal;
                                $departmentTotal += $sectionTotal;
                            }
                        }

                        // Calculate totals for direct positions (not in sections)
                        if (!empty($departmentData['positions'])) {
                            foreach ($departmentData['positions'] as $positionName => &$positionData) {
                                $positionTotal = Common::calculatePositionTotal($positionData, $resortCosts, $resortId);
                                $positionData['calculated_total'] = $positionTotal;
                                $departmentTotal += $positionTotal;
                            }
                        }

                        $departmentData['calculated_total'] = $departmentTotal;
                        $divisionTotal += $departmentTotal;
                    }

                    $divisionData['calculated_total'] = $divisionTotal;
                }
                unset($divisionData, $departmentData, $sectionData, $positionData); // Clean up references
            }

                $resortDepartmentsCount = ResortDepartment::where('resort_id', $resortId)->count();
                // Distinct depts + employment_type-scoped — same fix and
                // same reasoning as ViewManning's identical count above.
                $resortManningResponseCount = ManningResponse::where('year', $selectedYear)
                    ->where('resort_id', $resortId)
                    ->where('employment_type', $employmentType)
                    ->distinct('dept_id')
                    ->count('dept_id');

                    if($resortDepartmentsCount == $resortManningResponseCount){
                        $isBudgetCompleted = true;
                    }else{
                        $isBudgetCompleted = false;
                    }
            // Multi-category calls: hand the (already fully-totaled) tree
            // back to the caller instead of rendering here — "All
            // Combined" still needs to MERGE up to 3 of these trees before
            // there's anything to render, and rendering 3 separate HTML
            // fragments here would be thrown away anyway.
            // WP2.1 — 'resortCosts' (already category-scoped, line ~2317)
            // must travel with it: without this the AJAX path fell back to
            // a fresh, always-Permanent-only fetch below, so a Casual/
            // Intern tab rendered Permanent-shaped cost cells (all blank)
            // while the row total was correctly computed from the real
            // category — cells summed to less than the total.
            if ($ajaxLike) {
                return compact('consolidatedBudget', 'header', 'resortCosts');
            }
        }
        else{
            $resortId = auth()->guard('resort-admin')->user()->resort_id;
            $parent_Consolidate = StoreConsolidateBudgetParent::where('Resort_id',auth()->guard('resort-admin')->user()->resort_id)->where('year',$selectedYear)->latest()->first();
            $MainArray=array();
            $DepartmentTotal=array();
            $DepartmentArray=array();

            if(isset($parent_Consolidate))
            {
                $child_Consolidate = StoreConsolidateBudgetChild::where("Parent_SCB_id",$parent_Consolidate->id)->latest()->first();
                $header = json_decode($child_Consolidate->header);
                $data = json_decode($child_Consolidate->Data);
                $header = array_slice($header, 7);
                if(!empty($data))
                {
                    foreach($data as $k=>$p)
                    {
                        $internalArray=array();
                        $division = $p[0];
                        $Department = $p[1];
                        $Position = $p[2];
                        $NoOfPosition = $p[3];
                        $Rank = $p[4];
                        $Nation= $p[5];
                        $Salary = $p[6];
                        $Resortdepartment = ResortDepartment::where('resort_id', $this->resort->resort_id)->where('slug',$Department)->first();
                        $Resortposition = ResortPosition::where('resort_id', $this->resort->resort_id)
                                        ->where('slug', $Position)->first();
                        $remainingValues = array_slice($p, 6);

                        if(!in_array($Resortdepartment->id,$DepartmentArray) || array_key_exists($Resortdepartment->name, $MainArray))
                        {
                            $entry = [
                                $Resortposition->position_title,
                                $NoOfPosition,
                                $Rank,
                                $Nation,
                            ];
                            $MainArray[$Resortdepartment->name][] = array_merge($entry, $remainingValues);
                            $oldArray_value = array_key_exists($Resortdepartment->name, $DepartmentTotal)  ?  $DepartmentTotal[$Resortdepartment->name] : 0;
                            $DepartmentTotal[$Resortdepartment->name]= array_sum($remainingValues) + $oldArray_value ;
                            $DepartmentArray[] = $Resortdepartment->id;
                        }
                    }
                }
            }
            else
            {
                $header  = [];
                $data  = [];
                $Resortposition =     collect();
                $DepartmentTotal=[];
            }

            if ($ajaxLike) {
                return view('resorts.renderfiles.consolidatedold', compact('MainArray','header','DepartmentTotal','resortId'));
            }
        }

        // Non-AJAX requests never reach here (redirected at the top of viewConsolidatedBudget()).
    }

    /**
     * Assembles the data for all 5 Consolidated Budget export sheets
     * (Permanent, Casual, Intern, Casual & Intern, Consolidated) in one
     * call, for ConsolidateBudgetController::ExportBudget(). Reuses
     * resolveConsolidatedCategoryTree() (the same tree builder the on-screen
     * page uses) and mergeConsolidatedBudgetTrees() (unchanged) rather than
     * duplicating either. Unlike the on-screen page, which only resolves
     * whichever category tab is active, the export always needs all 3 raw
     * categories regardless of which tab was open when Export was clicked.
     */
    public function assembleConsolidatedExportData(Request $request): array
    {
        $resortId = $this->resort->resort_id;

        $requested = $request->input('year');
        $year = (is_numeric($requested) && (int) $requested >= 2000 && (int) $requested <= 2100)
            ? (int) $requested
            : (int) now()->year;

        $employeeRankPosition = Common::getEmployeeRankPosition($this->resort->getEmployee);

        $mvrToDollarRate = 1 / 15.42;
        $resortSettingsForRate = ResortSiteSettings::where('resort_id', $resortId)->first();
        if ($resortSettingsForRate && $resortSettingsForRate->DollertoMVR) {
            $mvrToDollarRate = 1 / $resortSettingsForRate->DollertoMVR;
        }

        $categoryResults = [];
        foreach (['Permanent', 'Casual', 'Intern'] as $cat) {
            $categoryResults[$cat] = $this->resolveConsolidatedCategoryTree($cat, $year, $resortId, $employeeRankPosition, $mvrToDollarRate, true);
        }

        // Casual and Permanent cost tables are separate, independently
        // auto-incrementing tables (resort_budget_costs vs
        // resort_nonpermanent_budget_costs) — their ->id values can
        // legitimately collide across categories. Tagging each cost with
        // the category it came from lets the export sheet key its columns
        // by (category, id) on merged sheets instead of id alone, so an
        // employee's cost_breakdown (itself keyed by their own category's
        // cost ids) never gets read into the wrong category's column.
        $tagCostsWithCategory = fn (string $cat, $costs) => collect($costs)->map(function ($cost) use ($cat) {
            $cost->export_category = $cat;
            return $cost;
        });

        // resolveConsolidatedCategoryTree()'s empty-department-scope early
        // return only carries 'consolidatedBudget'/'header' (no
        // 'resortCosts') — pre-existing, unrelated to this export, but the
        // export must not fatal on it. Default to empty rather than assume
        // the key exists.
        $costsFor = fn (string $cat) => $categoryResults[$cat]['resortCosts'] ?? collect();

        $casualAndIntern = $this->mergeConsolidatedBudgetTrees([
            $categoryResults['Casual']['consolidatedBudget'],
            $categoryResults['Intern']['consolidatedBudget'],
        ]);
        $casualAndInternCosts = collect(['Casual', 'Intern'])
            ->flatMap(fn ($cat) => $tagCostsWithCategory($cat, $costsFor($cat)))
            ->values();

        $consolidated = $this->mergeConsolidatedBudgetTrees(array_map(fn ($r) => $r['consolidatedBudget'], $categoryResults));
        $consolidatedCosts = collect(['Permanent', 'Casual', 'Intern'])
            ->flatMap(fn ($cat) => $tagCostsWithCategory($cat, $costsFor($cat)))
            ->values();

        return [
            'year' => $year,
            'mvrToDollarRate' => $mvrToDollarRate,
            'sheets' => [
                'Permanent' => [
                    'tree' => $categoryResults['Permanent']['consolidatedBudget'],
                    'resortCosts' => $costsFor('Permanent'),
                ],
                'Casual' => [
                    'tree' => $categoryResults['Casual']['consolidatedBudget'],
                    'resortCosts' => $costsFor('Casual'),
                ],
                'Intern' => [
                    'tree' => $categoryResults['Intern']['consolidatedBudget'],
                    'resortCosts' => $costsFor('Intern'),
                ],
                'Casual & Intern' => [
                    'tree' => $casualAndIntern,
                    'resortCosts' => $casualAndInternCosts,
                ],
                'Consolidated' => [
                    'tree' => $consolidated,
                    'resortCosts' => $consolidatedCosts,
                ],
            ],
        ];
    }

    /**
     * Merges up to 3 categories' already-fully-totaled consolidatedBudget
     * trees (see viewConsolidatedBudget()) into one blended tree for the
     * "All Combined" tab — matched by division/department/section/position
     * NAME (the same catalog entities recur across categories). Employees
     * are unioned (a position can have Permanent AND Casual staff in the
     * same slot); vacant_configurations are NOT summed — resort_vacant_
     * budget_costs has no employment_type column, so every category's copy
     * is identical, and taking the first-seen one avoids double-counting
     * the same persisted vacant row 3 times. calculated_total at every
     * level is summed directly from each category's already-computed
     * figure rather than re-derived, since Common::calculatePositionTotal()
     * has already run once per category on its own employees/vacants.
     */
    private function mergeConsolidatedBudgetTrees(array $trees): array
    {
        $merged = [];
        foreach ($trees as $tree) {
            foreach ($tree as $divisionName => $divisionData) {
                if (!isset($merged[$divisionName])) {
                    $merged[$divisionName] = [
                        'division_id' => $divisionData['division_id'],
                        'departments' => [],
                        'calculated_total' => 0,
                    ];
                }
                $merged[$divisionName]['calculated_total'] += (float) ($divisionData['calculated_total'] ?? 0);

                foreach ($divisionData['departments'] as $departmentName => $departmentData) {
                    if (!isset($merged[$divisionName]['departments'][$departmentName])) {
                        $merged[$divisionName]['departments'][$departmentName] = [
                            'department_id'        => $departmentData['department_id'],
                            'manning_response_id'   => $departmentData['manning_response_id'],
                            'total_headcount'       => 0,
                            'filled_positions'      => 0,
                            'vacant_positions'      => 0,
                            'sections'              => [],
                            'positions'             => [],
                            'calculated_total'      => 0,
                        ];
                    }
                    $mergedDept =& $merged[$divisionName]['departments'][$departmentName];
                    $mergedDept['total_headcount']  += (int) ($departmentData['total_headcount'] ?? 0);
                    $mergedDept['filled_positions'] += (int) ($departmentData['filled_positions'] ?? 0);
                    $mergedDept['vacant_positions'] += (int) ($departmentData['vacant_positions'] ?? 0);
                    $mergedDept['calculated_total'] += (float) ($departmentData['calculated_total'] ?? 0);

                    foreach (($departmentData['sections'] ?? []) as $sectionName => $sectionData) {
                        if (!isset($mergedDept['sections'][$sectionName])) {
                            $mergedDept['sections'][$sectionName] = [
                                'section_id' => $sectionData['section_id'],
                                'positions' => [],
                                'calculated_total' => 0,
                            ];
                        }
                        $mergedDept['sections'][$sectionName]['calculated_total'] += (float) ($sectionData['calculated_total'] ?? 0);
                        foreach (($sectionData['positions'] ?? []) as $positionName => $positionData) {
                            $mergedDept['sections'][$sectionName]['positions'][$positionName] =
                                $this->mergeConsolidatedPositionData($mergedDept['sections'][$sectionName]['positions'][$positionName] ?? null, $positionData);
                        }
                    }

                    foreach (($departmentData['positions'] ?? []) as $positionName => $positionData) {
                        $mergedDept['positions'][$positionName] =
                            $this->mergeConsolidatedPositionData($mergedDept['positions'][$positionName] ?? null, $positionData);
                    }
                    unset($mergedDept);
                }
            }
        }

        return $merged;
    }

    /**
     * Merges one category's positionData into an accumulator (null on the
     * first category seen for this position). See mergeConsolidatedBudgetTrees().
     */
    private function mergeConsolidatedPositionData(?array $accumulator, array $positionData): array
    {
        if ($accumulator === null) {
            $accumulator = $positionData;
            $accumulator['employees'] = collect($positionData['employees'] ?? [])->values();
            return $accumulator;
        }

        $accumulator['employees'] = collect($accumulator['employees'] ?? [])
            ->concat(collect($positionData['employees'] ?? []))
            ->values();

        $accumulator['max_counts']['max_headcount']  = (int) ($accumulator['max_counts']['max_headcount'] ?? 0) + (int) ($positionData['max_counts']['max_headcount'] ?? 0);
        $accumulator['max_counts']['max_filledcount'] = (int) ($accumulator['max_counts']['max_filledcount'] ?? 0) + (int) ($positionData['max_counts']['max_filledcount'] ?? 0);
        // Vacant data (max_vacantcount, vacant_count, vacant_configurations)
        // is identical across categories (shared, category-agnostic table)
        // — deliberately NOT summed, so the accumulator's first-seen copy
        // is kept as-is rather than re-assigned here.

        $accumulator['calculated_total'] = (float) ($accumulator['calculated_total'] ?? 0) + (float) ($positionData['calculated_total'] ?? 0);

        return $accumulator;
    }

    /**
     * Same arithmetic as Common::annualBudgetForEmployee(), fed from data
     * already batch-fetched by viewConsolidatedBudget() instead of
     * re-querying per employee (and, for the cost-template leg, per
     * employee PER TEMPLATE). Reuses the exact same pure
     * Common::computeAnnualCostFromData() / computeAnnualSalaryFromMonthlyOverrides()
     * helpers annualBudgetForEmployee() itself calls — this function does
     * not reimplement any calculation, only the fetching around it.
     *
     * $savedByEmpCostMonth: [cost_id][month] = value (this employee's slice
     * of the batch-fetched resort_employee_budget_cost_configurations).
     * $monthlySalariesByMonth: [month] = row (this employee's slice of
     * resort_employee_monthly_salaries).
     * $allowanceMonthly: this employee's pre-summed employees_allowance total.
     */
    private function computeEmployeeYearlyTotalBatched($employee, int $year, $activeResortCosts, array $savedByEmpCostMonth, float $mvrToUsdRate, array $monthlySalariesByMonth, float $allowanceMonthly): float
    {
        $empId = (int) ($employee->id ?? 0);
        if (!$empId) return 0.0;

        // WP2.1 — per-cost annual value, keyed by cost id, so the
        // Consolidated Budget row can render each cell from the same
        // live-fallback-aware source the total is computed from, instead
        // of only ever showing a saved override (or a blank cell when
        // none exists — the "cells don't sum to the total" bug).
        $employee->cost_breakdown = [];
        $costTotal = 0.0;
        foreach ($activeResortCosts as $cost) {
            $isMvrTemplate = strtoupper(trim((string) ($cost->amount_unit ?? 'USD'))) === 'MVR';
            $savedByMonth = $savedByEmpCostMonth[$cost->id] ?? [];
            $costValue = Common::computeAnnualCostFromData($year, $cost, $employee, $savedByMonth, $isMvrTemplate ? $mvrToUsdRate : 1.0);
            $employee->cost_breakdown[$cost->id] = $costValue;
            $costTotal += $costValue;
        }

        // WP2 (D2/D3) — mirrors Common::annualBudgetForEmployee(): Casual/
        // Intern are costed ONLY from their applicable cost lines (already
        // the sole content of $activeResortCosts when $employmentType is
        // Casual/Intern — see the batch-fetch above). No separate salary
        // leg, no Permanent-style allowance leg.
        if (Common::manningCategory($employee->employment_type ?? '') !== 'Permanent') {
            return $costTotal;
        }

        $sharedFallback = (float) (($employee->proposed_salary ?? 0) > 0
            ? $employee->proposed_salary
            : ($employee->basic_salary ?? 0));
        $salaryTotal = Common::computeAnnualSalaryFromMonthlyOverrides($monthlySalariesByMonth, $sharedFallback);

        $allowanceTotal = $allowanceMonthly * 12;

        return $salaryTotal + $costTotal + $allowanceTotal;
    }

    /**
     * Same arithmetic as Common::annualBudgetForVacantSlot(), fed from
     * data already batch-fetched by viewConsolidatedBudget() instead of
     * re-querying per vacant slot.
     *
     * $vacantCostSumByVacantId: [vacant_budget_cost_id] = summed value
     * (matches annualBudgetForVacantSlot's own ->sum('value')).
     * $vacantMonthlySalariesByKey: ["position:department:vacant_index"][month] = row.
     */
    private function computeVacantYearlyTotalBatched($vacant, array $vacantCostSumByVacantId, array $vacantMonthlySalariesByKey, string $employmentType = 'Permanent', int $year = 0, $activeResortCosts = null): float
    {
        $vacantId = (int) ($vacant->id ?? 0);
        $positionId = (int) ($vacant->position_id ?? 0);
        $departmentId = (int) ($vacant->department_id ?? 0);
        $vacantIndex = (int) ($vacant->vacant_index ?? 0);
        if (!$vacantId || !$positionId || !$departmentId) return 0.0;

        // WP2.2 — same fix as Common::annualBudgetForVacantSlot(): a
        // Casual/Intern vacant slot has no way to hold a saved override in
        // resort_vacant_budget_cost_configurations (its
        // resort_budget_cost_id only ever points at Permanent cost lines),
        // so this whole closure's positions/vacants are already scoped to
        // $employmentType — compute directly from the category's own
        // active cost lines instead. D2/D3: no separate salary leg.
        if ($employmentType !== 'Permanent') {
            $total = 0.0;
            foreach ($activeResortCosts ?? [] as $cost) {
                $ties = $cost->applies_to_position_ids ?? [];
                if (!empty($ties) && !in_array($positionId, $ties, true)) {
                    continue;
                }
                $isMvrTemplate = strtoupper(trim((string) ($cost->amount_unit ?? 'USD'))) === 'MVR';
                $mvrToUsdRate = 1.0;
                if ($isMvrTemplate) {
                    $dollarToMvr = (float) (optional(Common::getCachedResortSettings($this->resort->resort_id))->DollertoMVR ?: 15.42);
                    if ($dollarToMvr <= 0) $dollarToMvr = 15.42;
                    $mvrToUsdRate = 1.0 / $dollarToMvr;
                }
                for ($m = 1; $m <= 12; $m++) {
                    $val = Common::computeBudgetCostMonthlyValue($cost, $m, $year, false, false, 0.0, null, $employmentType);
                    $total += $isMvrTemplate ? $val * $mvrToUsdRate : $val;
                }
            }
            return $total;
        }

        // Per legacy ResortVacantBudgetCost mapping:
        //   basic_salary  = Current
        //   current_salary = Proposed
        $sharedFallback = (float) (($vacant->current_salary ?? 0) > 0
            ? $vacant->current_salary
            : ($vacant->basic_salary ?? 0));

        $monthlySalaries = $vacantMonthlySalariesByKey[$positionId . ':' . $departmentId . ':' . $vacantIndex] ?? [];
        $salaryTotal = Common::computeAnnualSalaryFromMonthlyOverrides($monthlySalaries, $sharedFallback);

        $costTotal = (float) ($vacantCostSumByVacantId[$vacantId] ?? 0);

        return $salaryTotal + $costTotal;
    }

    public function config()
    {
        try
        {
            if(Common::checkRouteWisePermission('resort.budget.config',config('settings.resort_permissions.view')) == false){
                return abort(403, 'Unauthorized access');
            }
            $page_title = 'Configuration';
            return view('resorts.budget.config')->with(compact('page_title'));
        } catch( \Exception $e ) {
            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
        }
    }

    public function UploadconfigFiles(Request $request)
    {
        // W-03: replaces the whole resort's budget configuration — HR/Finance only.
        if (Common::budgetAccessLevel($this->resort->getEmployee) !== 'full') {
            return response()->json(['success' => false, 'msg' => 'Unauthorized access'], 403);
        }

        $consolidatdebudget_Year = $request->consolidatdebudget_Year;
        $hasFile = $request->hasFile('consolidatedbudget');

        // Validate xpat/local always
        $rules = [
            'xpat'  => 'required|numeric|min:0',
            'local' => 'required|numeric|min:0',
        ];
        $messages = [
            'xpat.required'  => 'The Xpat Value is required.',
            'local.required' => 'The Local Value is required.',
        ];

        // If a file is being uploaded, also validate it and require year
        if ($hasFile) {
            $rules['consolidatedbudget']       = 'required|file|mimes:xls,xlsx|max:2048';
            $rules['consolidatdebudget_Year']  = 'required';
            $messages['consolidatedbudget.mimes'] = 'The consolidated budget file must be an Excel file (.xls, .xlsx).';
            $messages['consolidatedbudget.max']   = 'The consolidated budget file may not be greater than 2MB.';
            $messages['consolidatdebudget_Year.required'] = 'Please select a year when uploading a file.';
        }

        $validator = Validator::make($request->all(), $rules, $messages);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'msg' => $validator->errors()->first()], 422);
        }
        // $path_path = config( 'settings.Resort_BudgetConfigFiles')."/".Auth::guard('resort-admin')->user()->resort->resort_id;

        try {
            //   $criteria = [];
            $attributes = [
                'xpat' => $request->xpat,
                'local' => $request->local,
                'consolidatdebudget' => null,
                'benifitgrid' => null,
            ];

            //   // Resort Id throw make folders
            //   if (isset($request->consolidatdebudget)) {
            //       $fileName = "Consolidation_Budget" . '.' . $request->consolidatdebudget->getClientOriginalExtension();
            //       Common::uploadFile($request->consolidatdebudget, $fileName, $path_path);
            //       $attributes['consolidatdebudget'] = $fileName;
            //   }

            // if (isset($request->benifitgrid))
            // {
            //     $fileName = "Benifit_Grid" . '.' . $request->benifitgrid->getClientOriginalExtension();
            //     Common::uploadFile($request->benifitgrid, $fileName, $path_path);
            //     $attributes['benifitgrid'] = $fileName;
            // }


            $configurationBudget = ManningandbudgetingConfigfiles::updateOrCreate(["resort_id"=> Auth::guard('resort-admin')->user()->resort_id], $attributes);
                //   $consolidatdebudget =   (isset($configurationBudget->consolidatdebudget))
                //                                 ? url($path_path.'/'.$configurationBudget->consolidatdebudget)
                //                                      :url(config('settings.default_picture'));
                // //   $benifitgrid = (isset($configurationBudget->benifitgrid))
                //                         ? url($path_path.'/'.$configurationBudget->benifitgrid)
                //                          :url(config('settings.default_picture'));

            if($hasFile)
            {
                $data = [
                    "Year"=>$request->consolidatdebudget_Year,
                    "Resort_id"=>$this->resort->resort_id,
                    "file"=>$request->file('consolidatedbudget')->getClientOriginalName()
                ];
                try {
                    $filePath = $request->file('consolidatedbudget')->store('imports');
                    Excel::import(new ConsolidateBudgetImport($data), $filePath);
                    // W-06: a successful import was never cleaned up — only
                    // deleted on failure below.
                    \Storage::delete($filePath);
                }
                catch (\Exception $e)
                {
                    if (isset($filePath)) {
                        \Storage::delete($filePath);
                    }
                    $response['msg'] = $e->getMessage() ?: 'Something went wrong. Please check the Excel file format and ensure headers match the template.';
                    $response['success'] = false;
                    return response()->json($response, 422);
                }
            }

            $benifitgrid='';
            $consolidatdebudget='';
            $page_title = 'Configuration';
            $response['success'] = true;
            $response['data'] = [$consolidatdebudget,$benifitgrid];
            $response['msg'] ="Configuration saved successfully";
            return response()->json($response);
        }
        catch( \Exception $e ) {
          \Log::emergency("File: ".$e->getFile());
          \Log::emergency("Line: ".$e->getLine());
          \Log::emergency("Message: ".$e->getMessage());
          $response['success'] = false;
          $response['data'] = [];
          $response['msg'] ="Somthing Wrong";
          return response()->json($response);
        }
    }

    public function UpdateResortBudgetPositionWise(Request $request)
    {
        // W-03: replaces resort-wide, position-wise budget data — HR/Finance only.
        if (Common::budgetAccessLevel($this->resort->getEmployee) !== 'full') {
            return response()->json(['success' => false, 'msg' => 'Unauthorized access'], 403);
        }

        // WFP audit H4 (rule 6): every figure 0 or more, months 1-12.
        $validator = Validator::make($request->all(), [
            'basic_salary' => 'required|array',
            'basic_salary.*.smrpChildId' => 'required|integer',
            'basic_salary.*.value' => 'required|numeric|min:0',
            'ProposedBasicsalary' => 'required|array',
            'ProposedBasicsalary.*.value' => 'required|numeric|min:0',
            'month_data' => 'required|array',
            'month_data.*.*.month' => 'sometimes|integer|between:1,12',
            'month_data.*.*.salary' => 'sometimes|nullable|numeric|min:0',
            'grand_total' => 'nullable|numeric|min:0',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        try
        {
            $ProposedBasicsalary= $request->ProposedBasicsalary;
            $basic_salary= $request->basic_salary;
            $monthdata= $request->month_data;
            $Total_Department_budget= $request->grand_total;
            $parent_id =0;
            $parentIds = [];
            // Sibling of ManningResponseController::updateBudgetData/
            // updateParentTotal — same StoreManningResponseChild/Parent
            // entities, same missing-filter shape: smrpChildId was a bare
            // client id with no resort check, letting a caller rewrite
            // another resort's budget line item.
            $resortId = $this->resort->resort_id;

            // WFP audit C1 (rule 1): refuse before writing anything if any of these lines is in an approved budget.
            $lockBudgetIds = StoreManningResponseParent::where('Resort_id', $resortId)
                ->whereIn('id', StoreManningResponseChild::whereIn('id', collect($basic_salary)->pluck('smrpChildId'))->pluck('Parent_SMRP_id'))
                ->pluck('Budget_id');
            foreach ($lockBudgetIds as $lockBudgetId) {
                if (Common::budgetIsLocked($resortId, $lockBudgetId)) {
                    return response()->json(['success' => false, 'message' => 'This budget has been approved by the GM and is locked. Only the GM can reopen it.'], 423);
                }
            }

            foreach($basic_salary as $key=>$basic)
            {


                if(array_key_exists($key, $ProposedBasicsalary) && array_key_exists($basic['smrpChildId'], $monthdata))
                {
                    // echo  $ProposedBasicsalary[$key]['value'];
                    // echo "<pre>";
                        $StoreManningResponseChild = StoreManningResponseChild::where("id",$basic['smrpChildId'])
                            ->whereIn('Parent_SMRP_id', function ($q) use ($resortId) {
                                $q->select('id')->from('store_manning_response_parents')->where('Resort_id', $resortId);
                            })
                            ->first();
                        if (!$StoreManningResponseChild) {
                            continue;
                        }
                        $StoreManningResponseChild->Current_Basic_salary  =  $basic['value'];
                        $StoreManningResponseChild->Proposed_Basic_salary =  $ProposedBasicsalary[$key]['value'];
                        $StoreManningResponseChild->Months =  json_encode($monthdata[$basic['smrpChildId']]) ;// $monthdata[$basic['smrpChildId']];
                        $StoreManningResponseChild->save();

                        $parent_id = $StoreManningResponseChild->Parent_SMRP_id;
                        $parentIds[$parent_id] = true;
                    }
            }

            // WFP audit H4: every parent touched (was only the last one seen). The posted total is the page's own
            // sum of the rows it shows (salaries + vacant months); a server-side total is new feature N4.
            if (!empty($parentIds) && $Total_Department_budget !== null) {
                StoreManningResponseParent::whereIn("id", array_keys($parentIds))
                    ->where('Resort_id', $resortId)
                    ->update(["Total_Department_budget"=>$Total_Department_budget]);
            }

            try {
                Common::notifyEmployees(
                    $resortId,
                    Common::getResortHrEmployeeIds($resortId),
                    'Budget Updated',
                    // WFP audit L4: say who changed which department's budget, and the new total.
                    'Position-wise budget figures of ' . (optional(\App\Models\ResortDepartment::find(StoreManningResponseParent::where('id', $parent_id)->value('Department_id')))->name ?? 'a department')
                        . ' were edited by ' . ($this->resort->full_name ?? 'someone')
                        . ($Total_Department_budget !== null ? '; new department total ' . Common::formatCurrency($Total_Department_budget, 'USD') : '') . '.',
                    'WorkForce Planning',
                    $parent_id ?: null
                );
            } catch (\Exception $ne) {
                \Log::warning('Position-wise budget update notification failed: ' . $ne->getMessage());
            }

            return response()->json(['success' => true, 'message' => 'Budget updated successfully']);
        }
        catch   (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function approveBudget(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'budget_id' => 'required|integer',
                'department_id' => 'required|integer',
                'year' => 'required|integer',
            ]);

            if ($validator->fails()) {
                return response()->json(['success' => false, 'message' => $validator->errors()->first()], 400);
            }

            $budgetId = $request->input('budget_id');
            $departmentId = $request->input('department_id');
            $year = $request->input('year');

            // Sibling of the other ManningResponse lookups in this file —
            // dept_id/year alone don't prove the row belongs to the caller's
            // resort, letting a resort-admin approve another resort's budget
            // by guessing budget_id/department_id/year.
            $manningResponse = ManningResponse::where('id', $budgetId)
                                            ->where('dept_id', $departmentId)
                                            ->where('year', $year)
                                            ->where('resort_id', $this->resort->resort_id)
                                            ->first();

            if (!$manningResponse) {
                return response()->json(['success' => false, 'message' => 'Budget not found.'], 404);
            }

            // W-02 — only the GM approves; the button was already
            // GM-only in the blade, but nothing on the server stopped a
            // HOD/HR/Finance/anyone from sending this request directly.
            // Deliberately checking 'rank' (config('settings.eligibilty')'s
            // 8 => 'GM' label), not 'position' — position only resolves to
            // 'GM' when the employee's department is literally named
            // "General Manager"/"GM", which real GM records in this dataset
            // aren't (e.g. "Executive Office"), so position always came
            // back null for them. Same field PayrollController's own
            // approval-step resolution already trusts for "is this the GM".
            // The GM, or whoever is covering for the GM today (task delegation).
            $pos = Common::actingRankPosition($this->resort->getEmployee, $this->resort->resort_id, fn ($rp) => ($rp['rank'] ?? null) === 'GM');
            if (($pos['rank'] ?? null) !== 'GM') {
                return response()->json(['success' => false, 'message' => 'Only the GM can approve budgets.'], 403);
            }

            // Also refuse an approval that would skip the HR -> Finance
            // steps — the GM can only act once the chain has actually
            // reached them.
            if ($manningResponse->budget_process_status !== 'GM') {
                return response()->json(['success' => false, 'message' => 'This budget is not yet at the GM approval stage.'], 400);
            }

            // Was: budget_process_status save fired BEFORE the BudgetStatus
            // insert, and the insert crashed on five NOT NULL columns
            // (resort_id / Department_id / message_id / OtherComments /
            // created_by) that this method wasn't providing. End result was
            // a half-approved budget: manning_responses said Approved but no
            // BudgetStatus row existed. Wrap both writes in a transaction
            // and supply every required column so the approval is atomic
            // and the Revise-Budget lockout downstream actually triggers.
            DB::beginTransaction();
            try {
                $manningResponse->budget_process_status = 'Approved';
                $manningResponse->save();

                $userId = Auth::guard('resort-admin')->user()->id ?? null;

                // Signature snapshot — GM's final approval click IS the
                // consent/approval moment for this department's budget.
                // Frozen HERE (Common::snapshotSignature()) — never
                // re-derived later from the live ResortAdmin.signature_img.
                $signatureFields = $userId ? Common::snapshotSignature($userId, 'budget-approval', $budgetId . '-' . $departmentId . '-GM') : [];

                BudgetStatus::create([
                    'resort_id'      => $manningResponse->resort_id,
                    'Department_id'  => $departmentId,
                    'message_id'     => $manningResponse->message_id ?? ('BUDGET_'.$budgetId),
                    'Budget_id'      => $budgetId,
                    'status'         => 'Approved',
                    'comments'       => 'Budget approved by GM.',
                    'OtherComments'  => 'Budget approved by GM.',
                    'created_by'     => $userId,
                    'modified_by'    => $userId,
                    'signature_img'  => $signatureFields['signature_img'] ?? null,
                    'signature_name' => $signatureFields['name'] ?? null,
                    'signed_at'      => $signatureFields['timestamp'] ?? null,
                ]);
                DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();
                throw $e;
            }

            try {
                // HR, Finance and the department's HOD+XCOM (Common::budgetStageRecipients 'approved').
                // F4 — names the category too: an HR/HOD with more than one category's budget in
                // flight for the same year had no way to tell which one this was about.
                $categoryLabel = $manningResponse->employment_type ?? 'Permanent';
                $departmentName = ResortDepartment::where('id', $departmentId)->value('name');
                Common::notifyEmployees(
                    $manningResponse->resort_id,
                    Common::budgetStageRecipients($manningResponse->resort_id, 'approved', [$departmentId], $this->resort->getEmployee->id ?? null),
                    'Budget Approved',
                    "{$categoryLabel} budget {$year} for {$departmentName} has been approved by the GM and locked.",
                    'WorkForce Planning',
                    $budgetId,
                    'budget'
                );
            } catch (\Exception $e) {
                \Log::warning('Budget approval notification failed: ' . $e->getMessage());
            }

            return response()->json(['success' => true, 'message' => 'Budget approved successfully!']);

        } catch (\Exception $e) {

            \Log::emergency("File: " . $e->getFile(). " | Line: " . $e->getLine() . " | Message: " . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'An error occurred while approving the budget.'], 500);
        }
    }

    /**
     * GM's "Approve Budget" on the Consolidated Budget page — unlike
     * approveBudget() above (one department at a time, from View Manning/
     * View Budget), this page shows every department's budget for the
     * whole resort+year at once with no single-department context, so
     * approval here is bulk: every ManningResponse for this resort+year
     * gets approved in one action. Same underlying per-row writes as
     * approveBudget(), just looped, with ONE signature snapshot for the
     * whole batch (same actor, same moment — matches
     * ResortAllNotificationController::SendToFinance()'s identical
     * per-request-not-per-row snapshot pattern).
     */
    public function approveAllDepartmentBudgets(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'year' => 'required|integer',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 400);
        }

        // W-02 — only the GM approves (see the 'rank' vs 'position' note
        // in approveBudget() above).
        $pos = Common::actingRankPosition($this->resort->getEmployee, $this->resort->resort_id, fn ($rp) => ($rp['rank'] ?? null) === 'GM');
        if (($pos['rank'] ?? null) !== 'GM') {
            return response()->json(['success' => false, 'message' => 'Only the GM can approve budgets.'], 403);
        }

        $year = $request->input('year');
        $resortId = $this->resort->resort_id;
        $userId = Auth::guard('resort-admin')->user()->id ?? null;

        // Only budgets that have actually reached the GM stage — same rule
        // as approveBudget() above, so bulk-approve can't skip HR/Finance
        // for a department that hasn't been forwarded yet.
        $budgets = ManningResponse::where('resort_id', $resortId)
            ->where('year', $year)
            ->where('budget_process_status', 'GM')
            ->get();

        if ($budgets->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'No budgets at the GM approval stage for this year.'], 404);
        }

        $signatureFields = $userId ? Common::snapshotSignature($userId, 'budget-approval', $resortId . '-' . $year . '-GM-all') : [];

        DB::beginTransaction();
        try {
            foreach ($budgets as $budget) {
                $budget->budget_process_status = 'Approved';
                $budget->save();

                BudgetStatus::create([
                    'resort_id'      => $resortId,
                    'Department_id'  => $budget->dept_id,
                    'message_id'     => $budget->message_id ?? ('BUDGET_' . $budget->id),
                    'Budget_id'      => $budget->id,
                    'status'         => 'Approved',
                    'comments'       => 'Budget approved by GM.',
                    'OtherComments'  => 'Budget approved by GM.',
                    'created_by'     => $userId,
                    'modified_by'    => $userId,
                    'signature_img'  => $signatureFields['signature_img'] ?? null,
                    'signature_name' => $signatureFields['name'] ?? null,
                    'signed_at'      => $signatureFields['timestamp'] ?? null,
                ]);
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile() . " | Line: " . $e->getLine() . " | Message: " . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'An error occurred while approving the budget.'], 500);
        }

        try {
            Common::notifyEmployees(
                $resortId,
                Common::budgetStageRecipients($resortId, 'approved', $budgets->pluck('dept_id')->unique()->all(), $this->resort->getEmployee->id ?? null),
                'Budget Approved',
                "All departments' budgets for {$year} have been approved by the GM and locked.",
                'WorkForce Planning',
                $budgets->first()->id,
                'budget'
            );
        } catch (\Exception $e) {
            \Log::warning('Bulk budget approval notification failed: ' . $e->getMessage());
        }

        return response()->json(['success' => true, 'message' => 'All department budgets approved successfully!']);
    }

    /**
     * Minimal budget approval PDF — per the e-signature spec's own note,
     * exact layout is a later requirement; this is the plumbing (per-stage
     * approval trail + frozen signatures), reusing budget_statuses rows
     * rather than a new table.
     */
    public function downloadBudgetApprovalPdf($budgetId)
    {
        $manningResponse = ManningResponse::where('id', $budgetId)
            ->where('resort_id', $this->resort->resort_id)
            ->firstOrFail();

        // W-03: 'full'/'approve' see any department's approval PDF;
        // 'own_department' only their own department's; 'none' → 403.
        $accessLevel = Common::budgetAccessLevel($this->resort->getEmployee);
        if ($accessLevel === 'none' || (
            $accessLevel === 'own_department'
            && (int) $manningResponse->dept_id !== (int) ($this->resort->getEmployee->Dept_id ?? 0)
        )) {
            abort(403, 'Unauthorized access');
        }

        $department = ResortDepartment::where('id', $manningResponse->dept_id)
            ->where('resort_id', $this->resort->resort_id)
            ->first();

        $statusRows = BudgetStatus::where('Budget_id', $budgetId)
            ->where('resort_id', $this->resort->resort_id)
            ->orderBy('created_at')
            ->get();

        $signatures = $statusRows
            ->whereNotNull('signature_name')
            ->map(fn ($row) => [
                'name'          => $row->signature_name,
                'signature_img' => $row->signature_img,
                'timestamp'     => $row->signed_at,
            ])
            ->values()
            ->all();

        $letterhead = Common::getLetterheadData($this->resort->resort_id);
        if (empty($signatures)) {
            $signatures[] = [
                'name'          => $letterhead['signatoryName'] ?: 'Human Resources Department',
                'signature_img' => null,
                'timestamp'     => null,
            ];
        }

        $resort = Resort::find($this->resort->resort_id);

        $pdf = Pdf::loadView('resorts.budget.budget_approval_pdf', [
            'manningResponse' => $manningResponse,
            'department'      => $department,
            'statusRows'      => $statusRows,
            'resort'          => $resort,
            'resortLogo'      => Common::GetResortLogo($this->resort->resort_id),
            'letterhead'      => $letterhead,
            'signatures'      => $signatures,
        ])->setPaper('a4', 'portrait');
        $pdf->getDomPDF()->getOptions()->set('isRemoteEnabled', true);

        return $pdf->download('Budget_Approval_' . $budgetId . '.pdf');
    }

    /**
     * Save budget cost configuration via AJAX
     */
    public function saveBudgetCostAssignment(Request $request, $resortId)
    {
        // {resortId} is a client-supplied URL segment — never compared to
        // the logged-in admin's own resort. Without this guard any
        // resort-admin could write another resort's budget-cost
        // configuration by editing the URL.
        if ((int) $resortId !== (int) $this->resort->resort_id) {
            return response()->json(['success' => false, 'message' => 'You do not have access to this organization.'], 403);
        }

        // W-03: cost configuration is explicitly excluded from the
        // own_department tier in the 2026-09-26 decision — HR/Finance only,
        // even a HOD editing their own department's cost items is refused.
        if (Common::budgetAccessLevel($this->resort->getEmployee) !== 'full') {
            return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
        }

        try {
            // Validate the incoming request
            // W-05: exists:resort_budget_costs,id only proves the row
            // exists somewhere, never that it belongs to this resort —
            // scope it, same as employee_id/position_id below.
            $validator = Validator::make($request->all(), [
                'department_id' => [
                    'required', 'integer',
                    Rule::exists('resort_departments', 'id')->where('resort_id', $this->resort->resort_id),
                ],
                'position_id' => [
                    'required', 'integer',
                    Rule::exists('resort_positions', 'id')->where('resort_id', $this->resort->resort_id),
                ],
                'table_type' => 'required|in:employee,vacant',
                'employee_id' => [
                    'nullable', 'integer',
                    Rule::exists('employees', 'id')->where('resort_id', $this->resort->resort_id),
                ],
                'vacant_index' => 'nullable|integer',
                'basic_salary' => 'nullable|numeric|min:0',
                'current_salary' => 'nullable|numeric|min:0',
                'budget_costs' => 'required|array',
                'budget_costs.*.cost_id' => [
                    'required', 'integer',
                    Rule::exists('resort_budget_costs', 'id')->where('resort_id', $this->resort->resort_id),
                ],
                'budget_costs.*.value' => 'required|numeric|min:0',
                'budget_costs.*.currency' => 'required|in:USD,MVR'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            $departmentId = $request->input('department_id');
            $positionId = $request->input('position_id');
            $tableType = $request->input('table_type');
            $employeeId = $request->input('employee_id');
            $vacantIndex = $request->input('vacant_index', 1);
            $basicSalary = $request->input('basic_salary');
            $currentSalary = $request->input('current_salary');
            $budgetCosts = $request->input('budget_costs');
            $selectedYear = $request->input('year', Carbon::now()->year);

            // Get the actual department_id from manning_responses table
            // (scoped — $departmentId here is actually a manning_response id,
            // and without the resort_id filter a caller could pass another
            // resort's manning_response id and have its dept_id/resort mixed
            // into their own resort's budget-cost-config rows below).
            $manningResponse = ManningResponse::where('id', $departmentId)
                ->where('resort_id', $resortId)
                ->first();
            if (!$manningResponse) {
                return response()->json([
                    'success' => false,
                    'message' => 'Department not found'
                ], 404);
            }

            $actualDepartmentId = $manningResponse->dept_id;

            // Get MVR to Dollar conversion rate
            $resortSettings = ResortSiteSettings::where('resort_id', $resortId)->first();
            $mvrToDollarRate = $resortSettings ? 1/$resortSettings->DollertoMVR : 15.42;

            DB::beginTransaction();

            if ($tableType === 'employee') {
                // Handle Employee Budget Cost Configuration
                if (!$employeeId) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Employee ID is required for employee type'
                    ], 400);
                }

                // Delete existing configurations for this employee
                ResortEmployeeBudgetCostConfiguration::where('employee_id', $employeeId)
                    ->where('department_id', $actualDepartmentId)
                    ->where('position_id', $positionId)
                    ->where('resort_id', $resortId)
                    ->where('year', $selectedYear)
                    ->delete();

                // Check if "Overtime - Holiday" is selected
                $overtimeHolidayConfig = null;
                $overtimeHolidayCostId = null;
                foreach ($budgetCosts as $cost) {
                    // W-05: resort-scoped — a bare find() would pull in another resort's cost item.
                    $budgetCost = ResortBudgetCost::where('resort_id', $this->resort->resort_id)->find($cost['cost_id']);
                    if ($budgetCost && $this->isOvertimeHoliday($budgetCost)) {
                        $overtimeHolidayConfig = $cost;
                        $overtimeHolidayCostId = $cost['cost_id'];
                        break;
                    }
                }

                // Insert new configurations
                foreach ($budgetCosts as $cost) {
                    // W-05: resort-scoped — a bare find() would pull in another resort's cost item.
                    $budgetCost = ResortBudgetCost::where('resort_id', $this->resort->resort_id)->find($cost['cost_id']);
                    $isOvertimeHoliday = $budgetCost && $this->isOvertimeHoliday($budgetCost);

                    if ($isOvertimeHoliday) {
                        // For overtime holiday, create month-wise entries for all 12 months
                        for ($month = 1; $month <= 12; $month++) {
                            // Calculate holiday hours for this month
                            $holidayHours = $this->calculateHolidayHoursForMonth($selectedYear, $month);

                            // Calculate overtime holiday value based on basic salary and multiplier
                            // Formula: (Basic Salary ÷ Days in Month ÷ 8) × Multiplier × Hours
                            $daysInMonth = Carbon::create($selectedYear, $month, 1)->daysInMonth;
                            $dailySalary = $basicSalary / $daysInMonth;
                            $hourlyRate = $dailySalary / 8;
                            $multiplier = $budgetCost->amount ?? 1.5; // Default 1.5 for holiday OT
                            $overtimeHourlyRate = $hourlyRate * $multiplier;
                            $calculatedValue = $overtimeHourlyRate * $holidayHours;

                            ResortEmployeeBudgetCostConfiguration::create([
                                'employee_id' => $employeeId,
                                'resort_budget_cost_id' => $cost['cost_id'],
                                'value' => $calculatedValue,
                                'currency' => $cost['currency'],
                                'hours' => $holidayHours,
                                'department_id' => $actualDepartmentId,
                                'position_id' => $positionId,
                                'resort_id' => $resortId,
                                'year' => $selectedYear,
                                'month' => $month,
                                'basic_salary' => $basicSalary,
                                'current_salary' => $currentSalary
                            ]);
                        }
                    } else {
                        // For non-overtime-holiday items, create without month (legacy behavior)
                        ResortEmployeeBudgetCostConfiguration::create([
                            'employee_id' => $employeeId,
                            'resort_budget_cost_id' => $cost['cost_id'],
                            'value' => $cost['value'],
                            'currency' => $cost['currency'],
                            'department_id' => $actualDepartmentId,
                            'position_id' => $positionId,
                            'resort_id' => $resortId,
                            'year' => $selectedYear,
                            'basic_salary' => $basicSalary,
                            'current_salary' => $currentSalary
                        ]);
                    }
                }

                $savedConfigurations = ResortEmployeeBudgetCostConfiguration::where('employee_id', $employeeId)
                    ->where('resort_id', $resortId)
                    ->where('year', $selectedYear)
                    ->get();

            } else {
                // Handle Vacant Budget Cost Configuration

                // Get details from request
                $details = $request->input('details');

                // First, create or update the vacant budget cost record
                $vacantBudgetCost = ResortVacantBudgetCost::updateOrCreate(
                    [
                        'position_id' => $positionId,
                        'department_id' => $actualDepartmentId,
                        'resort_id' => $resortId,
                        'year' => $selectedYear,
                        'vacant_index' => $vacantIndex
                    ],
                    [
                        'basic_salary' => $basicSalary,
                        'current_salary' => $currentSalary,
                        'details' => $details
                    ]
                );

                // Delete existing configurations for this vacant position
                ResortVacantBudgetCostConfiguration::where('vacant_budget_cost_id', $vacantBudgetCost->id)
                    ->delete();

                // Check if "Overtime - Holiday" is selected
                $overtimeHolidayConfig = null;
                $overtimeHolidayCostId = null;
                foreach ($budgetCosts as $cost) {
                    // W-05: resort-scoped — a bare find() would pull in another resort's cost item.
                    $budgetCost = ResortBudgetCost::where('resort_id', $this->resort->resort_id)->find($cost['cost_id']);
                    if ($budgetCost && $this->isOvertimeHoliday($budgetCost)) {
                        $overtimeHolidayConfig = $cost;
                        $overtimeHolidayCostId = $cost['cost_id'];
                        break;
                    }
                }

                // Insert new configurations
                foreach ($budgetCosts as $cost) {
                    // W-05: resort-scoped — a bare find() would pull in another resort's cost item.
                    $budgetCost = ResortBudgetCost::where('resort_id', $this->resort->resort_id)->find($cost['cost_id']);
                    $isOvertimeHoliday = $budgetCost && $this->isOvertimeHoliday($budgetCost);

                    if ($isOvertimeHoliday) {
                        // For overtime holiday, create month-wise entries for all 12 months
                        for ($month = 1; $month <= 12; $month++) {
                            // Calculate holiday hours for this month
                            $holidayHours = $this->calculateHolidayHoursForMonth($selectedYear, $month);

                            // Calculate overtime holiday value based on basic salary and multiplier
                            // Formula: (Basic Salary ÷ Days in Month ÷ 8) × Multiplier × Hours
                            $daysInMonth = Carbon::create($selectedYear, $month, 1)->daysInMonth;
                            $dailySalary = $basicSalary / $daysInMonth;
                            $hourlyRate = $dailySalary / 8;
                            $multiplier = $budgetCost->amount ?? 1.5; // Default 1.5 for holiday OT
                            $overtimeHourlyRate = $hourlyRate * $multiplier;
                            $calculatedValue = $overtimeHourlyRate * $holidayHours;

                            ResortVacantBudgetCostConfiguration::create([
                                'vacant_budget_cost_id' => $vacantBudgetCost->id,
                                'resort_budget_cost_id' => $cost['cost_id'],
                                'value' => $calculatedValue,
                                'currency' => $cost['currency'],
                                'hours' => $holidayHours,
                                'department_id' => $actualDepartmentId,
                                'position_id' => $positionId,
                                'resort_id' => $resortId,
                                'year' => $selectedYear,
                                'month' => $month
                            ]);
                        }
                    } else {
                        // For non-overtime-holiday items, create without month (legacy behavior)
                        ResortVacantBudgetCostConfiguration::create([
                            'vacant_budget_cost_id' => $vacantBudgetCost->id,
                            'resort_budget_cost_id' => $cost['cost_id'],
                            'value' => $cost['value'],
                            'currency' => $cost['currency'],
                            'department_id' => $actualDepartmentId,
                            'position_id' => $positionId,
                            'resort_id' => $resortId,
                            'year' => $selectedYear
                        ]);
                    }
                }

                $savedConfigurations = ResortVacantBudgetCostConfiguration::where('vacant_budget_cost_id', $vacantBudgetCost->id)
                    ->get();
            }

            DB::commit();

            try {
                Common::notifyEmployees(
                    $resortId,
                    Common::getResortHrEmployeeIds($resortId),
                    'Budget Cost Configuration Updated',
                    "Budget cost configuration for year {$selectedYear} was updated.",
                    'WorkForce Planning',
                    $employeeId ?? $positionId
                );
            } catch (\Exception $ne) {
                \Log::warning('Budget cost configuration notification failed: ' . $ne->getMessage());
            }

            return response()->json([
                'success' => true,
                'message' => 'Budget cost configuration saved successfully!',
                'data' => [
                    'table_type' => $tableType,
                    'employee_id' => $employeeId,
                    'vacant_index' => $vacantIndex,
                    'position_id' => $positionId,
                    'basic_salary' => $basicSalary,
                    'current_salary' => $currentSalary,
                    'costs' => $savedConfigurations,
                    'mvr_to_dollar_rate' => $mvrToDollarRate
                ]
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile() . " | Line: " . $e->getLine() . " | Message: " . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while saving the budget cost configuration.'
            ], 500);
        }
    }

    /**
     * Get existing budget cost configuration
     */
    public function getConfiguration(Request $request, $resortId)
    {
        // {resortId} is a client-supplied URL segment — never compared to
        // the logged-in admin's own resort. Without this guard any
        // resort-admin could read another resort's budget-cost
        // configuration by editing the URL.
        if ((int) $resortId !== (int) $this->resort->resort_id) {
            return response()->json(['success' => false, 'message' => 'You do not have access to this organization.'], 403);
        }

        // W-03: cost configuration is HR/Finance only — see saveBudgetCostAssignment() above.
        if (Common::budgetAccessLevel($this->resort->getEmployee) !== 'full') {
            return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
        }

        try {
            $validator = Validator::make($request->all(), [
                'department_id' => 'required|integer',
                'position_id' => 'required|integer',
                'table_type' => 'required|in:employee,vacant',
                'employee_id' => 'nullable|integer',
                'vacant_index' => 'nullable|integer'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            $departmentId = $request->input('department_id');
            $positionId = $request->input('position_id');
            $tableType = $request->input('table_type');
            $employeeId = $request->input('employee_id');
            $vacantIndex = $request->input('vacant_index', 1);
            $selectedYear = $request->input('year', Carbon::now()->year);

            // Get the actual department_id from manning_responses table
            // (scoped — see saveBudgetCostAssignment for why).
            $manningResponse = ManningResponse::where('id', $departmentId)
                ->where('resort_id', $resortId)
                ->first();
            if (!$manningResponse) {
                return response()->json([
                    'success' => false,
                    'message' => 'Department not found'
                ], 404);
            }

            $actualDepartmentId = $manningResponse->dept_id;

            $configuration = null;

            if ($tableType === 'employee' && $employeeId) {
                // Get employee configuration
                $configs = ResortEmployeeBudgetCostConfiguration::where('employee_id', $employeeId)
                    ->where('department_id', $actualDepartmentId)
                    ->where('position_id', $positionId)
                    ->where('resort_id', $resortId)
                    ->where('year', $selectedYear)
                    ->get();

                if ($configs->isNotEmpty()) {
                    $configuration = [
                        'basic_salary' => $configs->first()->basic_salary,
                        'current_salary' => $configs->first()->current_salary,
                        'costs' => $configs->map(function($config) {
                            return [
                                'resort_budget_cost_id' => $config->resort_budget_cost_id,
                                'value' => $config->value,
                                'currency' => $config->currency
                            ];
                        })
                    ];
                }
            } else {
                // Get vacant configuration
                $vacantBudgetCost = ResortVacantBudgetCost::where('position_id', $positionId)
                    ->where('department_id', $actualDepartmentId)
                    ->where('resort_id', $resortId)
                    ->where('year', $selectedYear)
                    ->where('vacant_index', $vacantIndex)
                    ->first();

                if ($vacantBudgetCost) {
                    $configs = ResortVacantBudgetCostConfiguration::where('vacant_budget_cost_id', $vacantBudgetCost->id)
                        ->get();

                    $configuration = [
                        'basic_salary' => $vacantBudgetCost->basic_salary,
                        'current_salary' => $vacantBudgetCost->current_salary,
                        'costs' => $configs->map(function($config) {
                            return [
                                'resort_budget_cost_id' => $config->resort_budget_cost_id,
                                'value' => $config->value,
                                'currency' => $config->currency
                            ];
                        })
                    ];
                }
            }

            return response()->json([
                'success' => true,
                'configuration' => $configuration
            ]);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile() . " | Line: " . $e->getLine() . " | Message: " . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while fetching the configuration.'
            ], 500);
        }
    }

    /**
     * Get positions and sections for a department
     */
    public function getDepartmentHierarchy(Request $request)
    {
        try {
            $departmentId = $request->input('department_id');
            $year = $request->input('year', date('Y'));
            $employmentType = $request->input('employment_type', 'Permanent');
            $resortId = auth()->guard('resort-admin')->user()->resort_id;

            // W-03: 'full'/'approve' see any department; 'own_department'
            // only their own; 'none' → 403.
            $budgetLevel = Common::budgetAccessLevel($this->resort->getEmployee);
            if ($budgetLevel === 'none' || (
                $budgetLevel === 'own_department'
                && (int) $departmentId !== (int) ($this->resort->getEmployee->Dept_id ?? 0)
            )) {
                return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
            }

            // Get manning response for this department — OPTIONAL. The
            // previous build returned `success: false` when the dept had
            // no manning row yet, which silently zero'd out the dept's
            // sub-tree (sections + positions + employee badges) in the
            // view-budget JS. The "No budget found for this department"
            // banner came from here. The dept catalog itself — sections,
            // positions, employees — exists independently of manning, so
            // we return the structure regardless. Manning is only needed
            // for the workflow-state metadata which we leave null.
            //
            // employment_type filter: without it, once a dept has up to 3
            // manning_responses rows (one per category), ->first() with no
            // ordering arbitrarily returns whichever the DB happens to
            // return first — silently swapping which category's
            // workflow-state metadata this drill-down modal shows.
            //
            // 'all' ("All Combined" tab) has no single row to point at —
            // this metadata object only drives the dept-level workflow
            // status badge, not the actual position/employee figures
            // (those are correctly blended per-position in
            // getPositionEmployees()), so a representative row (any
            // category, unfiltered) is an acceptable simplification here.
            $manningResponseQuery = ManningResponse::where('dept_id', $departmentId)
                ->where('year', $year)
                ->where('resort_id', $resortId);
            if ($employmentType !== 'all') {
                $manningResponseQuery->where('employment_type', $employmentType);
            }
            $manningResponse = $manningResponseQuery->first();

            // Get sections
            $sections = ResortSection::where('dept_id', $departmentId)
                ->where('resort_id', $resortId)
                ->where('status', 'active')
                ->get();

            // Get positions without section
            // 'all' ("All Combined" tab) blends every category, same as the
            // manning-response guard above; any real category scopes to it
            // so a Casual/Intern-only position doesn't leak into a
            // Permanent department's drill-down (or vice versa).
            $positionsWithoutSection = ResortPosition::where('dept_id', $departmentId)
                ->where('resort_id', $resortId)
                ->whereNull('section_id')
                ->where('status', 'active')
                ->when($employmentType !== 'all', fn($q) => $q->forCategory($employmentType))
                ->get();

            // Get positions grouped by section
            $positionsBySection = [];
            foreach ($sections as $section) {
                $positions = ResortPosition::where('dept_id', $departmentId)
                    ->where('section_id', $section->id)
                    ->where('resort_id', $resortId)
                    ->where('status', 'active')
                    ->when($employmentType !== 'all', fn($q) => $q->forCategory($employmentType))
                    ->get();

                $positionsBySection[$section->id] = $positions;
            }

            return response()->json([
                'success' => true,
                'sections' => $sections,
                'positions_without_section' => $positionsWithoutSection,
                'positions_by_section' => $positionsBySection,
                'manning_response' => $manningResponse
            ]);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile() . " | Line: " . $e->getLine() . " | Message: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while fetching department hierarchy.'
            ], 500);
        }
    }

    /**
     * Get employees and vacancies for a position
     */
    public function getPositionEmployees(Request $request)
    {
        try {
            $positionId = $request->input('position_id');
            $year = $request->input('year', date('Y'));
            $employmentType = $request->input('employment_type', 'Permanent');
            $resortId = auth()->guard('resort-admin')->user()->resort_id;

            $position = ResortPosition::where('resort_id', $resortId)->find($positionId);
            if (!$position) {
                return response()->json(['success' => false, 'message' => 'Position not found']);
            }

            // W-03: see getDepartmentHierarchy() above.
            $budgetLevel = Common::budgetAccessLevel($this->resort->getEmployee);
            if ($budgetLevel === 'none' || (
                $budgetLevel === 'own_department'
                && (int) $position->dept_id !== (int) ($this->resort->getEmployee->Dept_id ?? 0)
            )) {
                return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
            }

            // "All Combined" tab: $employmentType arrives as the literal
            // string 'all' (see view_budget_hierarchical.blade.php) — not a
            // real manning_responses.employment_type value. There can be up
            // to 3 manning_response rows (one per real category) for this
            // dept/year; combine their position_monthly_data for the
            // headcount/vacant math below instead of picking just one.
            // Per-employee "proposed salary" override enrichment further
            // down still needs exactly ONE manning_response id to look up
            // StoreManningResponseParent against, so it's intentionally
            // skipped for 'all' (flagged simplification, not a silent gap:
            // base salary still shows, just not the proposed override).
            $isAllCategories = $employmentType === 'all';

            // Get manning response — OPTIONAL. The previous build 403'd the
            // request when no manning row existed, which silently zero'd
            // out the view-budget badges for every dept that hadn't been
            // put through manning yet (Executive Office, L&D, Security
            // and POM on live — all rendering as $0.00). The canonical
            // helpers and employee tables don't depend on a manning row,
            // so we proceed even when it's missing and source the
            // metadata (vacant count, monthly data) from the persisted
            // budget tables instead.
            //
            // employment_type filter: without it, ->first() would
            // arbitrarily return whichever of up to 3 rows (one per
            // category) the DB happens to pick, mixing that category's
            // vacant counts/proposed salaries into whatever tab is open.
            $manningResponseQuery = ManningResponse::where('dept_id', $position->dept_id)
                ->where('year', $year)
                ->where('resort_id', $resortId);
            if (!$isAllCategories) {
                $manningResponseQuery->where('employment_type', $employmentType);
            }
            $manningResponses = $isAllCategories ? $manningResponseQuery->get() : $manningResponseQuery->get();
            // Single representative row for the "one manning_response_id"
            // enrichment paths below — null under 'all' so that enrichment
            // (which needs exactly one id) is skipped, per the note above.
            $manningResponse = $isAllCategories ? null : $manningResponses->first();
            $manningResponseIds = $manningResponses->pluck('id')->all();

            // Get employees — scoped to the same category as the manning
            // response above, same reasoning as ViewBudget/ViewManning.
            // 'all' means every category, so the filter is simply omitted
            // (an employee's own employment_type already disambiguates
            // which real category they belong to; no blending needed here).
            $employees = DB::table('employees as e')
                ->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                ->where('e.Position_id', $positionId)
                ->where('e.Dept_id', $position->dept_id)
                ->where('e.resort_id', $resortId)
                ->where('e.status', 'Active')
                ->when(!$isAllCategories, function ($q) use ($employmentType) {
                    $q->whereIn('e.employment_type', Common::manningCategoryEmploymentTypes($employmentType));
                })
                ->get([
                    'e.resort_id',
                    'e.id as Empid',
                    'ra.first_name',
                    'ra.last_name', 'ra.gender',
                    'e.Position_id',
                    'e.Admin_Parent_id',
                    'e.rank',
                    'e.employment_type',
                    'e.Dept_id',
                    'e.nationality',
                    'e.basic_salary',
                    'e.incremented_date'
                ]);

            // Get position monthly data — empty collection when there's no
            // manning response (downstream loops handle empty gracefully).
            $monthlyData = !empty($manningResponseIds)
                ? PositionMonthlyData::where('position_id', $positionId)
                    ->whereIn('manning_response_id', $manningResponseIds)
                    ->get()
                : collect();

            // 'all' can now have up to 3 rows per month (one per category).
            // The rest of this method's per-month math (below) was written
            // for exactly one row per month — collapse to one SUMMED row
            // per month first (total headcount/vacant across categories),
            // so "All Combined" adds the categories together rather than
            // reading an arbitrary single one via ->first()/max().
            if (count($manningResponseIds) > 1) {
                $monthlyData = $monthlyData->groupBy('month')->map(function ($rows, $month) {
                    return (object) [
                        'month' => $month,
                        'headcount' => $rows->sum('headcount'),
                        'vacantcount' => $rows->sum('vacantcount'),
                    ];
                })->values();
            }

            // Get vacant position counts
            $vacantCounts = [];
            for ($i = 1; $i <= 12; $i++) {
                $monthData = $monthlyData->where('month', $i)->first();
                $vacantCounts[$i] = $monthData ? $monthData->vacantcount : 0;
            }

            // Process employee budget data — only meaningful when there IS
            // a manning response. For depts without one, the
            // StoreManningResponseParent / Child rows don't exist, and the
            // canonical helpers (called downstream in getEmployeeMonthlyData)
            // fall back to the employee's basic_salary anyway.
            if ($manningResponse) {
                foreach ($employees as $employee) {
                    $smrp = StoreManningResponseParent::where('Resort_id', $resortId)
                        ->where('Department_id', $position->dept_id)
                        ->where('Budget_id', $manningResponse->id)
                        ->first();

                    if ($smrp) {
                        $budgetChild = StoreManningResponseChild::where('Parent_SMRP_id', $smrp->id)
                            ->where('Emp_id', $employee->Empid)
                            ->first();

                        if ($budgetChild) {
                            $employee->smrp_child_id = $budgetChild->id;
                            $employee->proposed_basic_salary = $budgetChild->Proposed_Basic_salary ?? 0;
                            $employee->months_data = json_decode($budgetChild->Months, true) ?? [];
                        }
                    }
                }
            }

            // Real-time vacant = max(0, budgeted headcount − Active filled).
            // pmd.vacantcount is a stored field that lags behind reality (not
            // refreshed when employees are assigned/removed), which is why
            // Accounting Clerk was rendering Vacant 1 + Vacant 2 even after
            // a seat was filled. Same formula as Workforce + view-manning +
            // ViewBudget() page-load logic.
            $maxHeadcount = 0;
            foreach ($monthlyData as $monthlyDataItem) {
                $maxHeadcount = max($maxHeadcount, (int) ($monthlyDataItem->headcount ?? 0));
            }

            $today = \Carbon\Carbon::today()->toDateString();
            $activeFilled = \App\Models\Employee::where('resort_id', $resortId)
                ->where('Position_id', $positionId)
                ->where('Dept_id', $position->dept_id)
                ->where('status', 'Active')
                ->when(!$isAllCategories, function ($q) use ($employmentType) {
                    $q->whereIn('employment_type', Common::manningCategoryEmploymentTypes($employmentType));
                })
                ->where(function ($q) use ($today) {
                    $q->whereNull('last_working_day')
                      ->orWhereDate('last_working_day', '>', $today);
                })
                ->count();

            // Avatar for the drill-down nav card — real photo when set,
            // else Common's own default placeholder URL (frontend detects
            // "no real photo" by comparing against that same URL).
            foreach ($employees as $employee) {
                $employee->picture = Common::getResortUserPicture($employee->Admin_Parent_id);
            }

            $totalVacantPositions = max(0, $maxHeadcount - $activeFilled);

            // Fallback for depts without a manning response: count
            // persisted vacant rows in resort_vacant_budget_costs for
            // this (position, year). PMD-driven max(0, headcount-filled)
            // returns 0 when PMD is empty, so without this the view-budget
            // JS would render no Vacant rows for Executive Office / L&D /
            // Security even when HR has actual vacant slot data.
            if (!$manningResponse || $totalVacantPositions === 0) {
                $persistedVacantCount = ResortVacantBudgetCost::where('position_id', $positionId)
                    ->where('department_id', $position->dept_id)
                    ->where('resort_id', $resortId)
                    ->where('year', $year)
                    ->count();
                $totalVacantPositions = max($totalVacantPositions, $persistedVacantCount);
            }

            return response()->json([
                'success' => true,
                'employees' => $employees,
                'vacant_counts' => $vacantCounts,
                'total_vacant_positions' => $totalVacantPositions,
                'manning_response_id' => $manningResponse ? $manningResponse->id : null,
                'position' => $position
            ]);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile() . " | Line: " . $e->getLine() . " | Message: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while fetching position employees.'
            ], 500);
        }
    }

    /**
     * Get employee monthly budget breakdown
     */
    public function getEmployeeMonthlyData(Request $request)
    {
        try {
            $employeeId = $request->input('employee_id');
            $positionId = $request->input('position_id');
            $year = $request->input('year', date('Y'));
            $resortId = auth()->guard('resort-admin')->user()->resort_id;

            // Get employee details
            $employee = DB::table('employees as e')
                ->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                ->where('e.id', $employeeId)
                ->where('e.resort_id', $resortId)
                ->first([
                    'e.*',
                    'ra.first_name',
                    'ra.last_name'
                ]);

            if (!$employee) {
                return response()->json(['success' => false, 'message' => 'Employee not found']);
            }

            $position = ResortPosition::where('resort_id', $resortId)->find($positionId);
            if (!$position) {
                return response()->json(['success' => false, 'message' => 'Position not found']);
            }

            // W-03: see getDepartmentHierarchy() above.
            $budgetLevel = Common::budgetAccessLevel($this->resort->getEmployee);
            if ($budgetLevel === 'none' || (
                $budgetLevel === 'own_department'
                && (int) $employee->Dept_id !== (int) ($this->resort->getEmployee->Dept_id ?? 0)
            )) {
                return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
            }

            // WP2 (D2) — this employee's own category, not always Permanent.
            $resortCosts = Common::getCachedActiveResortCosts($resortId, Common::manningCategory($employee->employment_type ?? ''));

            // Get employee budget cost configurations for all months
            $employeeBudgetConfigs = ResortEmployeeBudgetCostConfiguration::where('employee_id', $employeeId)
                ->where('resort_id', $resortId)
                ->where('year', $year)
                ->get();

            // Shared salary defaults from the employees table — used as the
            // fallback when a particular month has no override.
            // WP3 — employees.basic_salary is always null for Casual/
            // Intern (D3: the ONE salary source is the Casual Payment
            // Model resolver). Read-only display here, matching D3's
            // "not added to totals" — the budget total already excludes a
            // separate salary leg for non-Permanent (see
            // annualBudgetForEmployee()/computeEmployeeYearlyTotalBatched()).
            if (Common::manningCategory($employee->employment_type ?? '') !== 'Permanent') {
                $currentBasicSalary = Common::casualInternBasicSalary($employee)['amount'];
                $proposedBasicSalary = $currentBasicSalary;
            } else {
                $currentBasicSalary = $employee->basic_salary ?? 0;
                $proposedBasicSalary = $employee->proposed_salary ?? 0;
            }

            // Per-month salary overrides. Build a [month => {current, proposed}]
            // lookup so the table can render different salaries per month.
            $monthlySalaryOverrides = DB::table('resort_employee_monthly_salaries')
                ->where('employee_id', $employeeId)
                ->where('resort_id', $resortId)
                ->where('year', $year)
                ->get(['month', 'current_salary', 'proposed_salary'])
                ->keyBy('month');

            $monthlySalaries = [];
            for ($m = 1; $m <= 12; $m++) {
                $override = $monthlySalaryOverrides->get($m);
                $monthlySalaries[$m] = [
                    'current_salary'  => $override && $override->current_salary  !== null ? (float) $override->current_salary  : (float) $currentBasicSalary,
                    'proposed_salary' => $override && $override->proposed_salary !== null ? (float) $override->proposed_salary : (float) $proposedBasicSalary,
                ];
            }

            // Get DollertoMVR conversion rate for converting USD to MVR
            $resortSettings = ResortSiteSettings::where('resort_id', $resortId)->first();
            $dollarToMvrRate = $resortSettings ? ($resortSettings->DollertoMVR ?? 15.42) : 15.42;

            // Create month-wise and cost-wise lookup array [month][cost_id] = config
            // If no data exists, this will be an empty array and will show 0 values in the table
            $monthCostLookup = [];
            if ($employeeBudgetConfigs->isNotEmpty()) {
                foreach ($employeeBudgetConfigs as $config) {
                    if (!isset($monthCostLookup[$config->month])) {
                        $monthCostLookup[$config->month] = [];
                    }

                    // Data from config tables is stored in USD
                    // If currency is MVR, convert USD value to MVR
                    $value = $config->value ?? 0;
                    $currency = $config->currency ?? 'USD';

                    // If currency is MVR, convert USD to MVR
                    if ($currency === 'MVR' && $value > 0) {
                        $value = $value * $dollarToMvrRate;
                    }

                    $monthCostLookup[$config->month][$config->resort_budget_cost_id] = [
                        'value' => $value,
                        'currency' => $currency,
                        'hours' => $config->hours ?? 0
                    ];
                }
            }

            // --- Live fallback from the Budget → Cost definitions -------------
            // When the employee has no saved per-month override for a cost, the
            // table used to show 0. Instead, compute the value straight from the
            // ResortBudgetCost definition (amount + frequency + %/fixed +
            // Locals/Xpat/Muslim applicability) so the table reflects the
            // configured costs. HR's explicit overrides (already in
            // $monthCostLookup) always win — we only fill the gaps.
            $isLocal  = Common::isLocal($employee);
            $isMuslim = strtolower(trim((string) ($employee->religion ?? '')))   === 'muslim';
            $basicForPercent = (float) ($currentBasicSalary ?: 0);
            $benefitGridLevel = isset($employee->benefit_grid_level) ? (int) $employee->benefit_grid_level : null;
            // WP2 (D2) — this employee's own category, threaded into
            // Common::computeBudgetCostMonthlyValue() so a Casual/Intern
            // cost line's applies_to is actually enforced here too.
            $empManningCategory = Common::manningCategory($employee->employment_type ?? '');
            $empPositionIdForTies = (int) ($employee->Position_id ?? $positionId ?? 0);

            for ($m = 1; $m <= 12; $m++) {
                foreach ($resortCosts as $cost) {
                    if (isset($monthCostLookup[$m][$cost->id])) {
                        continue; // explicit override — leave it untouched
                    }
                    // WP2 (D2) — same position-tie check as
                    // Common::computeAnnualCostFromData(): a cost line
                    // restricted to specific positions shows 0 for an
                    // employee outside that list.
                    $ties = $cost->applies_to_position_ids ?? [];
                    $value = (empty($ties) || in_array($empPositionIdForTies, $ties, true))
                        ? Common::computeBudgetCostMonthlyValue($cost, $m, (int) $year, $isLocal, $isMuslim, $basicForPercent, $benefitGridLevel, $empManningCategory)
                        : 0.0;
                    $monthCostLookup[$m][$cost->id] = [
                        'value'    => $value,
                        'currency' => $cost->amount_unit,
                        'hours'    => 0,
                        'computed' => true, // value derived from the cost config, not a saved override
                    ];
                }
            }

            // Per-employee allowances (employees_allowance) — same source
            // the consolidated aggregator and the payroll module read. The
            // value returned here is USD/month for ALL the employee's
            // assigned allowances combined, so the JS can simply add it
            // to each month's running total.
            $employeeAllowanceMonthlyUsd = (float) DB::table('employees_allowance')
                ->where('employee_id', $employeeId)
                ->selectRaw(
                    "COALESCE(SUM(CASE WHEN amount_unit = 'MVR' "
                  . "THEN amount * (1.0 / {$dollarToMvrRate}) ELSE amount END), 0) as total"
                )
                ->value('total');

            // CANONICAL annual total — same number consolidated-budget reads
            // for this employee. JS just uses this; doesn't re-sum month_cost_data.
            // Guarantees view-budget and consolidated produce identical
            // per-position totals because they're now calling the same helper.
            $annualBudgetUsd = Common::annualBudgetForEmployee($resortId, (int) $year, $employee);

            return response()->json([
                'success' => true,
                'employee' => $employee,
                'resort_costs' => $resortCosts,
                'month_cost_data' => $monthCostLookup,
                'employee_id' => $employeeId,
                'position_id' => $positionId,
                'department_id' => $position->dept_id,
                'year' => $year,
                'current_basic_salary' => $currentBasicSalary,
                'proposed_basic_salary' => $proposedBasicSalary,
                'monthly_salaries' => $monthlySalaries,
                // Monthly per-employee allowance total in USD — added to
                // every month by the JS aggregator so the page matches
                // the consolidated and payroll figures.
                'employee_allowance_monthly_usd' => $employeeAllowanceMonthlyUsd,
                // Canonical annual total — JS uses this directly.
                'annual_total_usd' => $annualBudgetUsd,
            ]);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile() . " | Line: " . $e->getLine() . " | Message: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while fetching employee monthly data: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get vacant position monthly budget breakdown
     */
    public function getVacantMonthlyData(Request $request)
    {
        try {
            $vacantIndex = $request->input('vacant_index');
            $positionId = $request->input('position_id');
            $year = $request->input('year', date('Y'));
            $resortId = auth()->guard('resort-admin')->user()->resort_id;

            $position = ResortPosition::where('resort_id', $resortId)->find($positionId);
            if (!$position) {
                return response()->json(['success' => false, 'message' => 'Position not found']);
            }

            // W-03: see getDepartmentHierarchy() above.
            $budgetLevel = Common::budgetAccessLevel($this->resort->getEmployee);
            if ($budgetLevel === 'none' || (
                $budgetLevel === 'own_department'
                && (int) $position->dept_id !== (int) ($this->resort->getEmployee->Dept_id ?? 0)
            )) {
                return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
            }

            // WP2 (D2) — a vacant slot's category comes from its position
            // (resort_positions.employee_category), the only place that
            // information exists for a slot with no employee yet.
            $vacantCategory = $position->employee_category ?: 'Permanent';
            $resortCosts = Common::getCachedActiveResortCosts($resortId, $vacantCategory);

            // Get or create vacant budget cost record
            $vacantBudgetCost = ResortVacantBudgetCost::firstOrCreate(
                [
                    'position_id' => $positionId,
                    'department_id' => $position->dept_id,
                    'resort_id' => $resortId,
                    'year' => $year,
                    'vacant_index' => $vacantIndex
                ],
                [
                    'basic_salary' => 0,
                    'current_salary' => 0
                ]
            );

            // Get vacant budget cost configurations for all months
            $vacantBudgetConfigs = ResortVacantBudgetCostConfiguration::where('vacant_budget_cost_id', $vacantBudgetCost->id)
                ->where('resort_id', $resortId)
                ->where('year', $year)
                ->get();

            // Shared salary fallback from resort_vacant_budget_costs.
            $currentBasicSalary = $vacantBudgetCost->basic_salary ?? 0;
            $proposedBasicSalary = $vacantBudgetCost->current_salary ?? 0;

            // Per-month overrides from resort_vacant_monthly_salaries.
            $monthlySalaryOverrides = DB::table('resort_vacant_monthly_salaries')
                ->where('resort_id', $resortId)
                ->where('position_id', $positionId)
                ->where('department_id', $position->dept_id)
                ->where('year', $year)
                ->where('vacant_index', $vacantIndex)
                ->get(['month', 'current_salary', 'proposed_salary'])
                ->keyBy('month');

            $monthlySalaries = [];
            for ($m = 1; $m <= 12; $m++) {
                $override = $monthlySalaryOverrides->get($m);
                $monthlySalaries[$m] = [
                    'current_salary'  => $override && $override->current_salary  !== null ? (float) $override->current_salary  : (float) $currentBasicSalary,
                    'proposed_salary' => $override && $override->proposed_salary !== null ? (float) $override->proposed_salary : (float) $proposedBasicSalary,
                ];
            }

            // Get DollertoMVR conversion rate for converting USD to MVR
            $resortSettings = ResortSiteSettings::where('resort_id', $resortId)->first();
            $dollarToMvrRate = $resortSettings ? ($resortSettings->DollertoMVR ?? 15.42) : 15.42;

            // Create month-wise and cost-wise lookup array [month][cost_id] = config
            // If no data exists, this will be an empty array and will show 0 values in the table
            $monthCostLookup = [];
            if ($vacantBudgetConfigs->isNotEmpty()) {
                foreach ($vacantBudgetConfigs as $config) {
                    if (!isset($monthCostLookup[$config->month])) {
                        $monthCostLookup[$config->month] = [];
                    }

                    // Data from config tables is stored in USD
                    // If currency is MVR, convert USD value to MVR
                    $value = $config->value ?? 0;
                    $currency = $config->currency ?? 'USD';

                    // If currency is MVR, convert USD to MVR
                    if ($currency === 'MVR' && $value > 0) {
                        $value = $value * $dollarToMvrRate;
                    }

                    $monthCostLookup[$config->month][$config->resort_budget_cost_id] = [
                        'value' => $value,
                        'currency' => $currency,
                        'hours' => $config->hours ?? 0
                    ];
                }
            }

            // CANONICAL annual total for this vacant slot — same number
            // consolidated-budget computes, so view-budget JS just uses it.
            $vacantAnnualUsd = Common::annualBudgetForVacantSlot(
                $resortId, (int) $year, $vacantBudgetCost
            );

            return response()->json([
                'success' => true,
                'vacant_index' => $vacantIndex,
                'vacant_budget_cost_id' => $vacantBudgetCost->id,
                'resort_costs' => $resortCosts,
                'month_cost_data' => $monthCostLookup,
                'position_id' => $positionId,
                'department_id' => $position->dept_id,
                'year' => $year,
                'details' => $vacantBudgetCost->details ?? null,
                'current_basic_salary' => $currentBasicSalary,
                'proposed_basic_salary' => $proposedBasicSalary,
                'monthly_salaries' => $monthlySalaries,
                // Canonical annual total — JS uses this directly.
                'annual_total_usd' => $vacantAnnualUsd,
            ]);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile() . " | Line: " . $e->getLine() . " | Message: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while fetching vacant position monthly data: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Batched replacement for the client-side eager badge-total loader
     * (formerly a 3-level waterfall of one AJAX call per department, then
     * per position, then per employee/vacant — hundreds of requests for a
     * real resort). Computes every in-scope position's annual budget
     * total in a fixed number of queries using the same canonical
     * arithmetic as Common::annualBudgetForEmployee() /
     * annualBudgetForVacantSlot() (via the pure helpers extracted
     * alongside this endpoint — computeAnnualSalaryFromMonthlyOverrides(),
     * computeAnnualCostFromData()), so these numbers can never drift from
     * what the drill-down table, Consolidated Budget, or Liability
     * Tracker show for the same employee/vacant slot.
     *
     * Response shape matches exactly what the client's
     * updateAllBadgesFromTotals() / updateDepartmentDivisionBadgesFromStored()
     * already expect in window.budgetTotals.positions — nothing else on
     * the client needed to change.
     */
    public function getAllBudgetTotals(Request $request)
    {
        try {
            $resortId = auth()->guard('resort-admin')->user()->resort_id;
            $year = (int) $request->input('year', date('Y'));
            $employmentType = $request->input('employment_type', 'Permanent');
            $isAllCategories = $employmentType === 'all';

            // W-03: getRankWiseDepartmentIds() relies on the older
            // hasFullDataAccess(), which grants L&D managers unrestricted
            // (every department) access — exactly what the 2026-09-26
            // budget decision excludes. Using budgetAccessLevel() directly
            // here instead, scoped to just this endpoint (the shared
            // getRankWiseDepartmentIds() helper is left untouched — it's
            // also used by ViewManning/ViewBudget/etc., outside this fix).
            $budgetLevel = Common::budgetAccessLevel($this->resort->getEmployee);
            if ($budgetLevel === 'none') {
                return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
            }
            $rankWiseDepartments = $budgetLevel === 'own_department'
                ? [(int) ($this->resort->getEmployee->Dept_id ?? 0)]
                : ResortDepartment::where('resort_id', $resortId)->pluck('id')->toArray();

            // ---- Resort-wide lookups, once ----
            $dollarToMvr = (float) (DB::table('resort_site_settings')
                ->where('resort_id', $resortId)
                ->value('DollertoMVR') ?: 15.42);
            if ($dollarToMvr <= 0) $dollarToMvr = 15.42;

            // WP2 (D2) — single-category mode gets that category's own cost
            // list. 'All Combined' can't use one flat list (a Casual cost
            // row has no meaning for a Permanent employee and vice versa —
            // computeBudgetCostMonthlyValue()'s applies_to check only
            // guards resort_nonpermanent_budget_costs rows, so blending the
            // two tables here would re-apply every Permanent template to
            // every Casual/Intern employee too); each employee below picks
            // their own list by their own employment_type instead.
            $resortCostsByCategory = [
                'Permanent' => Common::getCachedActiveResortCosts($resortId, 'Permanent'),
                'Casual' => Common::getCachedActiveResortCosts($resortId, 'Casual'),
                'Intern' => Common::getCachedActiveResortCosts($resortId, 'Intern'),
            ];
            $resortCosts = $isAllCategories ? $resortCostsByCategory['Permanent'] : $resortCostsByCategory[$employmentType];

            // ---- Positions in scope ----
            // Consistent with getDepartmentHierarchy()'s same 'all'/category
            // guard — the employee/manning-response totals below are
            // already correctly category-scoped regardless, this just stops
            // the wrong-category positions from adding harmless-but-wasted
            // $0 rows to the response.
            $positions = ResortPosition::where('resort_id', $resortId)
                ->where('status', 'active')
                ->whereIn('dept_id', $rankWiseDepartments)
                ->when(!$isAllCategories, fn($q) => $q->forCategory($employmentType))
                ->get(['id', 'dept_id', 'section_id']);
            $positionIds = $positions->pluck('id');

            $positionTotals = []; // position_id => float

            // ================================================================
            // EMPLOYEES — batch-fetch everything annualBudgetForEmployee()
            // would otherwise re-query per employee, then run the exact same
            // arithmetic (via the extracted pure helpers) in a PHP loop.
            // ================================================================
            $employees = DB::table('employees')
                ->where('resort_id', $resortId)
                ->where('status', 'Active')
                ->whereIn('Position_id', $positionIds)
                // Scoped to the requested category — without this, a
                // Casual/Intern employee's salary/cost total would blend
                // into the resort-wide Permanent budget total badge.
                // 'all' ("All Combined") omits the filter entirely — every
                // category's employees legitimately contribute to a
                // blended total there.
                ->when(!$isAllCategories, function ($q) use ($employmentType) {
                    $q->whereIn('employment_type', Common::manningCategoryEmploymentTypes($employmentType));
                })
                ->get(['id', 'Position_id', 'employment_type', 'basic_salary', 'proposed_salary', 'nationality', 'religion', 'benefit_grid_level']);
            $employeeIds = $employees->pluck('id');

            $monthlySalariesByEmployee = DB::table('resort_employee_monthly_salaries')
                ->where('resort_id', $resortId)
                ->where('year', $year)
                ->whereIn('employee_id', $employeeIds)
                ->get(['employee_id', 'month', 'current_salary', 'proposed_salary'])
                ->groupBy('employee_id');

            // Nested employee_id => cost_id => month => value. No ORDER BY —
            // matches today's per-employee pluck('value','month') behaviour,
            // which has no defined tie-break for duplicate rows either.
            $costConfigsByEmployee = [];
            DB::table('resort_employee_budget_cost_configurations')
                ->where('resort_id', $resortId)
                ->where('year', $year)
                ->whereIn('employee_id', $employeeIds)
                ->get(['employee_id', 'resort_budget_cost_id', 'month', 'value'])
                ->each(function ($row) use (&$costConfigsByEmployee) {
                    $costConfigsByEmployee[$row->employee_id][$row->resort_budget_cost_id][$row->month] = $row->value;
                });

            $allowanceTotals = DB::table('employees_allowance')
                ->whereIn('employee_id', $employeeIds)
                ->selectRaw("employee_id, COALESCE(SUM(CASE WHEN amount_unit = 'MVR' THEN amount * (1.0 / {$dollarToMvr}) ELSE amount END), 0) as total")
                ->groupBy('employee_id')
                ->pluck('total', 'employee_id');

            foreach ($employees as $emp) {
                // Matches BudgetController::buildLiveConsolidatedArrays'
                // `if (!$positionId) continue;` — an employee with no
                // position assigned contributes to no position's total.
                if (!$emp->Position_id) continue;

                // WP2 (D2/D3) — each employee's OWN category picks the
                // cost list (matters for 'All Combined', where employees
                // span all three); Casual/Intern skip the salary/allowance
                // legs entirely, same rule as Common::annualBudgetForEmployee().
                $empCategory = Common::manningCategory($emp->employment_type ?? '');
                $empCosts = $isAllCategories ? $resortCostsByCategory[$empCategory] : $resortCosts;

                $costTotal = 0.0;
                foreach ($empCosts as $cost) {
                    $savedByMonth = $costConfigsByEmployee[$emp->id][$cost->id] ?? [];
                    $isMvrTemplate = strtoupper(trim((string) ($cost->amount_unit ?? 'USD'))) === 'MVR';
                    $mvrToUsdRate = $isMvrTemplate ? (1.0 / $dollarToMvr) : 1.0;
                    $costTotal += Common::computeAnnualCostFromData($year, $cost, $emp, $savedByMonth, $mvrToUsdRate);
                }

                if ($empCategory !== 'Permanent') {
                    $positionTotals[$emp->Position_id] = ($positionTotals[$emp->Position_id] ?? 0) + $costTotal;
                    continue;
                }

                $sharedFallback = (float) (($emp->proposed_salary ?? 0) > 0
                    ? $emp->proposed_salary
                    : ($emp->basic_salary ?? 0));
                $empMonthly = ($monthlySalariesByEmployee[$emp->id] ?? collect())->keyBy('month')->toArray();
                $salaryTotal = Common::computeAnnualSalaryFromMonthlyOverrides($empMonthly, $sharedFallback);

                $allowanceTotal = (float) ($allowanceTotals[$emp->id] ?? 0) * 12;

                $positionTotals[$emp->Position_id] = ($positionTotals[$emp->Position_id] ?? 0)
                    + $salaryTotal + $costTotal + $allowanceTotal;
            }

            // ================================================================
            // VACANT SLOTS — count exactly as getPositionEmployees() does
            // (max(0, maxHeadcount - activeFilled), falling back to the
            // persisted resort_vacant_budget_costs count when there's no
            // manning response or that formula yields 0), then total only
            // the slots that have a persisted row. A vacant slot beyond the
            // persisted count has never been drilled into — it has no saved
            // salary/cost data anywhere, so it contributes $0, matching
            // getVacantMonthlyData()'s firstOrCreate(...) default of 0/0.
            // ================================================================
            $today = Carbon::today()->toDateString();

            if ($isAllCategories) {
                // "All Combined": sum headcount ACROSS categories for the
                // same position+month first (a position can have separate
                // Permanent/Casual/Intern manning_response rows contributing
                // to the same month), then take the max across months —
                // same "peak headcount across the year" semantic as the
                // single-category query below, just applied to the summed
                // total instead of one category's own figure.
                $monthTotals = DB::table('position_monthly_data')
                    ->join('manning_responses', 'position_monthly_data.manning_response_id', '=', 'manning_responses.id')
                    ->where('manning_responses.resort_id', $resortId)
                    ->where('manning_responses.year', $year)
                    ->whereIn('position_monthly_data.position_id', $positionIds)
                    ->groupBy('position_monthly_data.position_id', 'position_monthly_data.month')
                    ->selectRaw('position_monthly_data.position_id as position_id, SUM(position_monthly_data.headcount) as month_total');
                $maxHeadcountByPosition = DB::query()->fromSub($monthTotals, 't')
                    ->groupBy('position_id')
                    ->selectRaw('position_id, MAX(month_total) as max_headcount')
                    ->pluck('max_headcount', 'position_id');
            } else {
                $maxHeadcountByPosition = DB::table('position_monthly_data')
                    ->join('manning_responses', 'position_monthly_data.manning_response_id', '=', 'manning_responses.id')
                    ->where('manning_responses.resort_id', $resortId)
                    ->where('manning_responses.year', $year)
                    // Without this, once a position has up to 3 manning_responses
                    // rows (one per category) feeding pmd rows, MAX(headcount)
                    // mixes across all of them instead of just this category's.
                    ->where('manning_responses.employment_type', $employmentType)
                    ->whereIn('position_monthly_data.position_id', $positionIds)
                    ->groupBy('position_monthly_data.position_id')
                    ->selectRaw('position_monthly_data.position_id as position_id, MAX(position_monthly_data.headcount) as max_headcount')
                    ->pluck('max_headcount', 'position_id');
            }

            $deptsWithManning = DB::table('manning_responses')
                ->where('resort_id', $resortId)
                ->where('year', $year)
                ->pluck('dept_id')
                ->flip();

            $activeFilledByPositionDept = [];
            DB::table('employees')
                ->where('resort_id', $resortId)
                ->where('status', 'Active')
                ->where(function ($q) use ($today) {
                    $q->whereNull('last_working_day')->orWhereDate('last_working_day', '>', $today);
                })
                ->when(!$isAllCategories, function ($q) use ($employmentType) {
                    $q->whereIn('employment_type', Common::manningCategoryEmploymentTypes($employmentType));
                })
                ->whereIn('Position_id', $positionIds)
                ->groupBy('Position_id', 'Dept_id')
                ->selectRaw('Position_id, Dept_id, COUNT(*) as cnt')
                ->get()
                ->each(function ($row) use (&$activeFilledByPositionDept) {
                    $activeFilledByPositionDept[$row->Position_id . '_' . $row->Dept_id] = $row->cnt;
                });

            $vacantRows = DB::table('resort_vacant_budget_costs')
                ->where('resort_id', $resortId)
                ->where('year', $year)
                ->whereIn('position_id', $positionIds)
                ->get(['id', 'position_id', 'department_id', 'vacant_index', 'basic_salary', 'current_salary']);
            $vacantRowsByPositionDept = $vacantRows->groupBy(fn($v) => $v->position_id . '_' . $v->department_id);
            $persistedVacantCountByPositionDept = $vacantRowsByPositionDept->map->count();

            $vacantIds = $vacantRows->pluck('id');
            $monthlySalariesByVacant = DB::table('resort_vacant_monthly_salaries')
                ->where('resort_id', $resortId)
                ->where('year', $year)
                ->whereIn('position_id', $positionIds)
                ->get(['position_id', 'department_id', 'vacant_index', 'month', 'current_salary', 'proposed_salary'])
                ->groupBy(fn($r) => $r->position_id . '_' . $r->department_id . '_' . $r->vacant_index);

            $costTotalByVacantId = DB::table('resort_vacant_budget_cost_configurations')
                ->where('resort_id', $resortId)
                ->where('year', $year)
                ->whereIn('vacant_budget_cost_id', $vacantIds)
                ->groupBy('vacant_budget_cost_id')
                ->selectRaw('vacant_budget_cost_id, SUM(value) as total')
                ->pluck('total', 'vacant_budget_cost_id');

            foreach ($positions as $pos) {
                $deptId = $pos->dept_id;
                $key = $pos->id . '_' . $deptId;

                $maxHeadcount = (int) ($maxHeadcountByPosition[$pos->id] ?? 0);
                $activeFilled = (int) ($activeFilledByPositionDept[$key] ?? 0);
                $totalVacantPositions = max(0, $maxHeadcount - $activeFilled);

                $persistedCount = (int) ($persistedVacantCountByPositionDept[$key] ?? 0);
                if (!isset($deptsWithManning[$deptId]) || $totalVacantPositions === 0) {
                    $totalVacantPositions = max($totalVacantPositions, $persistedCount);
                }

                if ($totalVacantPositions <= 0) continue;

                foreach (($vacantRowsByPositionDept[$key] ?? collect()) as $v) {
                    $sharedFallback = (float) (($v->current_salary ?? 0) > 0
                        ? $v->current_salary
                        : ($v->basic_salary ?? 0));
                    $vKey = $v->position_id . '_' . $v->department_id . '_' . $v->vacant_index;
                    $vMonthly = ($monthlySalariesByVacant[$vKey] ?? collect())->keyBy('month')->toArray();
                    $salaryTotal = Common::computeAnnualSalaryFromMonthlyOverrides($vMonthly, $sharedFallback);
                    $costTotal = (float) ($costTotalByVacantId[$v->id] ?? 0);

                    $positionTotals[$pos->id] = ($positionTotals[$pos->id] ?? 0) + $salaryTotal + $costTotal;
                }
                // Phantom slots beyond the persisted rows contribute $0 —
                // nothing to add for them.
            }

            // ---- Build response — iterate the position list itself so
            // positions with zero employees/vacants still appear at $0
            // rather than being silently omitted.
            //
            // Deliberately NOT rounding here: the client sums these
            // per-position totals up through department/division/section
            // (updateAllBadgesFromTotals(), unchanged), the same way the
            // old per-entity endpoints' unrounded annual_total_usd values
            // always did — only formatAmount() rounds, at final display.
            // Rounding per-position here first would round-then-sum
            // instead of sum-then-round, which can land a cent off at
            // higher rollup levels (verified: summing this test resort's
            // rounded position totals gave $193,612.07 vs the correct
            // $193,612.08 from summing unrounded values first). ----
            $result = [];
            foreach ($positions as $pos) {
                $result[$pos->id] = [
                    'total' => $positionTotals[$pos->id] ?? 0,
                    'departmentId' => $pos->dept_id,
                    'sectionId' => $pos->section_id,
                ];
            }

            return response()->json(['success' => true, 'positions' => $result]);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile() . " | Line: " . $e->getLine() . " | Message: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while loading budget totals.'
            ], 500);
        }
    }

    /**
     * Update employee monthly budget configuration
     */
    public function updateEmployeeMonthlyBudget(Request $request)
    {
        // W-03: changes an employee's budgeted salary figures directly —
        // HR/Finance only (not the HOD/EXCOM own_department tier: the
        // 2026-09-26 decision limits HOD/EXCOM to filling in their manning
        // request, not editing hierarchy figures directly; not the GM
        // either — "the GM doesn't edit figures").
        if (Common::budgetAccessLevel($this->resort->getEmployee) !== 'full') {
            return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
        }

        try {
            // WFP audit H4 (rule 6): months 1-12, salaries and cost values 0 or more.
            $validator = Validator::make($request->all(), [
                'employee_id' => 'required|integer',
                'position_id' => 'required|integer',
                'department_id' => 'required|integer',
                'year' => 'required|integer',
                'monthly_data' => 'required|array',
                'monthly_data.*.month' => 'required|integer|between:1,12',
                'monthly_data.*.current_salary' => 'nullable|numeric|min:0',
                'monthly_data.*.proposed_salary' => 'nullable|numeric|min:0',
                'monthly_data.*.cost_configurations.*.value' => 'nullable|numeric|min:0',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()->first()
                ], 422);
            }

            $employeeId = $request->employee_id;
            $positionId = $request->position_id;
            $departmentId = $request->department_id;
            $year = $request->year;
            $resortId = auth()->guard('resort-admin')->user()->resort_id;

            // employee_id was never checked against the caller's resort —
            // a crafted request could write budget-cost-config rows (tagged
            // with the caller's own resort_id) that reference another
            // resort's employee. Confirm the employee belongs to this resort
            // before writing anything.
            if (!Employee::where('id', $employeeId)->where('resort_id', $resortId)->exists()) {
                return response()->json(['success' => false, 'message' => 'Employee not found'], 404);
            }
            // WFP audit C1 (rule 1): locked once the GM approved this department's budget.
            if (Common::budgetIsLocked($resortId, null, $departmentId, $year, 'Permanent')) {
                return response()->json(['success' => false, 'message' => 'This budget has been approved by the GM and is locked. Only the GM can reopen it.'], 423);
            }

            // Per-month salary override — write to resort_employee_monthly_salaries
            // for the specific month being saved. The employees.basic_salary /
            // proposed_salary record is left alone; the View Budget read path
            // falls back to it only when no per-month override exists.
            // (Previous behaviour overwrote the shared employee record and
            // propagated the edit to every other month on refresh.)
            if (!empty($request->monthly_data)) {
                foreach ($request->monthly_data as $monthData) {
                    if (!isset($monthData['month'])) continue;
                    $monthNum = (int) $monthData['month'];
                    $currentSalary  = $monthData['current_salary']  ?? null;
                    $proposedSalary = $monthData['proposed_salary'] ?? null;

                    if ($currentSalary === null && $proposedSalary === null) continue;

                    $updatePayload = [];
                    if ($currentSalary  !== null) $updatePayload['current_salary']  = $currentSalary;
                    if ($proposedSalary !== null) $updatePayload['proposed_salary'] = $proposedSalary;
                    if (empty($updatePayload)) continue;

                    DB::table('resort_employee_monthly_salaries')->updateOrInsert(
                        [
                            'employee_id' => $employeeId,
                            'resort_id'   => $resortId,
                            'year'        => $year,
                            'month'       => $monthNum,
                        ],
                        array_merge($updatePayload, ['updated_at' => now()])
                    );
                }
            }

            // Insert new month-wise cost configurations (without storing salary data).
            // cost_configurations may be omitted (e.g. salary-only update) —
            // skip cost handling in that case to avoid wiping existing rows.
            foreach ($request->monthly_data as $monthData) {
                $month = $monthData['month'];
                if (!array_key_exists('cost_configurations', $monthData)) {
                    continue;
                }
                $costConfigurations = $monthData['cost_configurations'] ?? [];

                // Delete existing configurations for this employee, year, and specific month
                ResortEmployeeBudgetCostConfiguration::where('employee_id', $employeeId)
                    ->where('resort_id', $resortId)
                    ->where('year', $year)
                    ->where('month', $month)
                    ->delete();

                // Check if "Overtime - Normal" is selected
                $overtimeNormalConfig = null;
                $overtimeHolidayConfig = null;
                $overtimeHolidayCostId = null;
                foreach ($costConfigurations as $costConfig) {
                    // W-05: resort-scoped — see saveBudgetCostAssignment() above.
                    $budgetCost = ResortBudgetCost::where('resort_id', $this->resort->resort_id)->find($costConfig['resort_budget_cost_id']);
                    if ($budgetCost && $this->isOvertimeNormal($budgetCost)) {
                        $overtimeNormalConfig = $costConfig;
                    }
                    if ($budgetCost && $this->isOvertimeHoliday($budgetCost)) {
                        $overtimeHolidayConfig = $costConfig;
                        $overtimeHolidayCostId = $costConfig['resort_budget_cost_id'];
                    }
                }

                // Insert configurations for this month (without salary fields)
                foreach ($costConfigurations as $costConfig) {
                    // W-05: resort-scoped — see saveBudgetCostAssignment() above.
                    $budgetCost = ResortBudgetCost::where('resort_id', $this->resort->resort_id)->find($costConfig['resort_budget_cost_id']);
                    $isOvertimeHoliday = $budgetCost && $this->isOvertimeHoliday($budgetCost);

                    // Skip overtime holiday here - we'll handle it separately for all 12 months
                    if (!$isOvertimeHoliday) {
                        ResortEmployeeBudgetCostConfiguration::create([
                            'employee_id' => $employeeId,
                            'resort_budget_cost_id' => $costConfig['resort_budget_cost_id'],
                            'value' => $costConfig['value'],
                            'currency' => $costConfig['currency'] ?? 'USD',
                            'hours' => $costConfig['hours'] ?? 0,
                            'department_id' => $departmentId,
                            'position_id' => $positionId,
                            'resort_id' => $resortId,
                            'year' => $year,
                            'month' => $month
                        ]);
                    }
                }

                // If "Overtime - Holiday" is selected, automatically calculate and add it for all 12 months
                if ($overtimeHolidayConfig && $overtimeHolidayCostId) {
                    // Get employee basic salary for calculation
                    $employee = DB::table('employees')->where('id', $employeeId)->where('resort_id', $resortId)->first();
                    $employeeBasicSalary = $employee->basic_salary ?? 0;
                    // W-05: resort-scoped — see saveBudgetCostAssignment() above.
                    $budgetCost = ResortBudgetCost::where('resort_id', $this->resort->resort_id)->find($overtimeHolidayCostId);
                    $multiplier = $budgetCost->amount ?? 1.5; // Default 1.5 for holiday OT

                    // Delete existing overtime holiday configurations for all months
                    ResortEmployeeBudgetCostConfiguration::where('employee_id', $employeeId)
                        ->where('resort_id', $resortId)
                        ->where('year', $year)
                        ->where('resort_budget_cost_id', $overtimeHolidayCostId)
                        ->delete();

                    // Create overtime holiday entries for all 12 months
                    for ($targetMonth = 1; $targetMonth <= 12; $targetMonth++) {
                        // Calculate holiday hours for this month
                        $holidayHours = $this->calculateHolidayHoursForMonth($year, $targetMonth);

                        // Calculate overtime holiday value
                        $daysInMonth = Carbon::create($year, $targetMonth, 1)->daysInMonth;
                        $dailySalary = $employeeBasicSalary / $daysInMonth;
                        $hourlyRate = $dailySalary / 8;
                        $overtimeHourlyRate = $hourlyRate * $multiplier;
                        $calculatedValue = $overtimeHourlyRate * $holidayHours;

                        ResortEmployeeBudgetCostConfiguration::create([
                            'employee_id' => $employeeId,
                            'resort_budget_cost_id' => $overtimeHolidayCostId,
                            'value' => $calculatedValue,
                            'currency' => $overtimeHolidayConfig['currency'] ?? 'USD',
                            'hours' => $holidayHours,
                            'department_id' => $departmentId,
                            'position_id' => $positionId,
                            'resort_id' => $resortId,
                            'year' => $year,
                            'month' => $targetMonth
                        ]);
                    }
                }

                // If "Overtime - Normal" is selected, automatically add it for the next 6 months
                // (Current month is already added above, so we add the next 5 months to make 6 total)
                if ($overtimeNormalConfig) {
                    $startMonth = $month;
                    $endMonth = min(12, $startMonth + 5); // Add for next 5 months (total 6 months including current)

                    for ($targetMonth = $startMonth + 1; $targetMonth <= $endMonth; $targetMonth++) {
                        // Check if overtime normal configuration already exists for this month
                        $existingOvertimeNormal = ResortEmployeeBudgetCostConfiguration::where('employee_id', $employeeId)
                            ->where('resort_id', $resortId)
                            ->where('year', $year)
                            ->where('month', $targetMonth)
                            ->where('resort_budget_cost_id', $overtimeNormalConfig['resort_budget_cost_id'])
                            ->first();

                        // Only create if it doesn't already exist (to avoid overwriting manual entries)
                        if (!$existingOvertimeNormal) {
                            ResortEmployeeBudgetCostConfiguration::create([
                                'employee_id' => $employeeId,
                                'resort_budget_cost_id' => $overtimeNormalConfig['resort_budget_cost_id'],
                                'value' => $overtimeNormalConfig['value'],
                                'currency' => $overtimeNormalConfig['currency'] ?? 'USD',
                                'hours' => $overtimeNormalConfig['hours'] ?? 0,
                                'department_id' => $departmentId,
                                'position_id' => $positionId,
                                'resort_id' => $resortId,
                                'year' => $year,
                                'month' => $targetMonth
                            ]);
                        }
                    }
                }
            }

            try {
                Common::notifyEmployees(
                    $resortId,
                    Common::getResortHrEmployeeIds($resortId),
                    'Budget Cell Updated',
                    // WFP audit L4: who and which department/employee.
                    "Employee monthly budget for year {$year} (" . (optional(\App\Models\ResortDepartment::find($departmentId))->name ?? 'department') . ', ' . (optional(Employee::with('resortAdmin')->find($employeeId)?->resortAdmin)->full_name ?? 'employee') . ') was updated by ' . ($this->resort->full_name ?? 'someone') . '.',
                    'WorkForce Planning',
                    $employeeId
                );
            } catch (\Exception $ne) {
                \Log::warning('Budget cell edit notification failed: ' . $ne->getMessage());
            }

            return response()->json([
                'success' => true,
                'message' => 'Employee monthly budget updated successfully'
            ]);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile() . " | Line: " . $e->getLine() . " | Message: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while updating employee budget: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update vacant position monthly budget configuration
     */
    public function updateVacantMonthlyBudget(Request $request)
    {
        // W-03: HR/Finance only — see updateEmployeeMonthlyBudget() above.
        if (Common::budgetAccessLevel($this->resort->getEmployee) !== 'full') {
            return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
        }

        try {
            $validator = Validator::make($request->all(), [
                'vacant_budget_cost_id' => 'required|integer',
                'position_id' => 'required|integer',
                'department_id' => 'required|integer',
                'year' => 'required|integer',
                'monthly_data' => 'required|array',
                'monthly_data.*.month' => 'required|integer|between:1,12',
                'monthly_data.*.current_salary' => 'nullable|numeric|min:0',
                'monthly_data.*.proposed_salary' => 'nullable|numeric|min:0',
                'monthly_data.*.cost_configurations.*.value' => 'nullable|numeric|min:0',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()->first()
                ], 422);
            }

            $vacantBudgetCostId = $request->vacant_budget_cost_id;
            $positionId = $request->position_id;
            $departmentId = $request->department_id;
            $year = $request->year;
            $resortId = auth()->guard('resort-admin')->user()->resort_id;
            $details = $request->input('details');

            // WFP audit C1 (rule 1): locked once the GM approved this department's budget.
            if (Common::budgetIsLocked($resortId, null, $departmentId, $year, 'Permanent')) {
                return response()->json(['success' => false, 'message' => 'This budget has been approved by the GM and is locked. Only the GM can reopen it.'], 423);
            }

            // Update vacant budget cost record with details if provided
            if ($details) {
                $vacantBudgetCost = ResortVacantBudgetCost::where('resort_id', $resortId)->find($vacantBudgetCostId);
                if ($vacantBudgetCost) {
                    $vacantBudgetCost->details = $details;
                    $vacantBudgetCost->save();
                }
            }

            // Per-month vacant salary override — write to
            // resort_vacant_monthly_salaries for the specific month being saved.
            // resort_vacant_budget_costs.basic_salary / .current_salary is the
            // shared fallback used when no per-month override exists.
            $vacantBudgetCostRow = ResortVacantBudgetCost::where('resort_id', $resortId)->find($vacantBudgetCostId);
            $vacantIndex = $vacantBudgetCostRow ? (int) $vacantBudgetCostRow->vacant_index : (int) $request->input('vacant_index', 0);

            if (!empty($request->monthly_data) && $vacantIndex > 0) {
                foreach ($request->monthly_data as $monthData) {
                    if (!isset($monthData['month'])) continue;
                    $monthNum = (int) $monthData['month'];
                    // saveVacantMonthBudget() now sends salaries straight (no
                    // historical column swap), so request[current_salary] is
                    // the Current Basic Salary and [proposed_salary] is the
                    // Proposed Basic Salary.
                    $currentSalary  = $monthData['current_salary']  ?? null;
                    $proposedSalary = $monthData['proposed_salary'] ?? null;
                    if ($currentSalary === null && $proposedSalary === null) continue;

                    $updatePayload = [];
                    if ($currentSalary  !== null) $updatePayload['current_salary']  = $currentSalary;
                    if ($proposedSalary !== null) $updatePayload['proposed_salary'] = $proposedSalary;
                    if (empty($updatePayload)) continue;

                    DB::table('resort_vacant_monthly_salaries')->updateOrInsert(
                        [
                            'resort_id'     => $resortId,
                            'position_id'   => $positionId,
                            'department_id' => $departmentId,
                            'year'          => $year,
                            'vacant_index'  => $vacantIndex,
                            'month'         => $monthNum,
                        ],
                        array_merge($updatePayload, ['updated_at' => now()])
                    );
                }
            }

            // (Legacy shared-record write removed — it propagated the first
            // month's salary to all 12 months on refresh. Per-month overrides
            // above are now the source of truth.)

            // Insert new month-wise cost configurations (without storing salary data).
            // cost_configurations may be omitted (e.g. when the request only
            // updates per-month salary) — skip cost handling in that case so we
            // don't wipe existing cost rows.
            foreach ($request->monthly_data as $monthData) {
                $month = $monthData['month'];
                if (!array_key_exists('cost_configurations', $monthData)) {
                    continue;
                }
                $costConfigurations = $monthData['cost_configurations'] ?? [];

                // Delete existing configurations for this vacant position, year, and specific month
                ResortVacantBudgetCostConfiguration::where('vacant_budget_cost_id', $vacantBudgetCostId)
                    ->where('resort_id', $resortId)
                    ->where('year', $year)
                    ->where('month', $month)
                    ->delete();

                // Check if "Overtime - Normal" is selected
                $overtimeNormalConfig = null;
                $overtimeHolidayConfig = null;
                $overtimeHolidayCostId = null;
                foreach ($costConfigurations as $costConfig) {
                    // W-05: resort-scoped — see saveBudgetCostAssignment() above.
                    $budgetCost = ResortBudgetCost::where('resort_id', $this->resort->resort_id)->find($costConfig['resort_budget_cost_id']);
                    if ($budgetCost && $this->isOvertimeNormal($budgetCost)) {
                        $overtimeNormalConfig = $costConfig;
                    }
                    if ($budgetCost && $this->isOvertimeHoliday($budgetCost)) {
                        $overtimeHolidayConfig = $costConfig;
                        $overtimeHolidayCostId = $costConfig['resort_budget_cost_id'];
                    }
                }

                // Insert configurations for this month (without salary fields)
                foreach ($costConfigurations as $costConfig) {
                    // W-05: resort-scoped — see saveBudgetCostAssignment() above.
                    $budgetCost = ResortBudgetCost::where('resort_id', $this->resort->resort_id)->find($costConfig['resort_budget_cost_id']);
                    $isOvertimeHoliday = $budgetCost && $this->isOvertimeHoliday($budgetCost);

                    // Skip overtime holiday here - we'll handle it separately for all 12 months
                    if (!$isOvertimeHoliday) {
                        ResortVacantBudgetCostConfiguration::create([
                            'vacant_budget_cost_id' => $vacantBudgetCostId,
                            'resort_budget_cost_id' => $costConfig['resort_budget_cost_id'],
                            'value' => $costConfig['value'],
                            'currency' => $costConfig['currency'] ?? 'USD',
                            'hours' => $costConfig['hours'] ?? 0,
                            'department_id' => $departmentId,
                            'position_id' => $positionId,
                            'resort_id' => $resortId,
                            'year' => $year,
                            'month' => $month
                        ]);
                    }
                }

                // If "Overtime - Holiday" is selected, automatically calculate and add it for all 12 months
                if ($overtimeHolidayConfig && $overtimeHolidayCostId) {
                    // Get vacant budget cost basic salary for calculation
                    $vacantBudgetCost = ResortVacantBudgetCost::where('resort_id', $resortId)->find($vacantBudgetCostId);
                    $vacantBasicSalary = $vacantBudgetCost->basic_salary ?? 0;
                    // W-05: resort-scoped — see saveBudgetCostAssignment() above.
                    $budgetCost = ResortBudgetCost::where('resort_id', $this->resort->resort_id)->find($overtimeHolidayCostId);
                    $multiplier = $budgetCost->amount ?? 1.5; // Default 1.5 for holiday OT

                    // Delete existing overtime holiday configurations for all months
                    ResortVacantBudgetCostConfiguration::where('vacant_budget_cost_id', $vacantBudgetCostId)
                        ->where('resort_id', $resortId)
                        ->where('year', $year)
                        ->where('resort_budget_cost_id', $overtimeHolidayCostId)
                        ->delete();

                    // Create overtime holiday entries for all 12 months
                    for ($targetMonth = 1; $targetMonth <= 12; $targetMonth++) {
                        // Calculate holiday hours for this month
                        $holidayHours = $this->calculateHolidayHoursForMonth($year, $targetMonth);

                        // Calculate overtime holiday value
                        $daysInMonth = Carbon::create($year, $targetMonth, 1)->daysInMonth;
                        $dailySalary = $vacantBasicSalary / $daysInMonth;
                        $hourlyRate = $dailySalary / 8;
                        $overtimeHourlyRate = $hourlyRate * $multiplier;
                        $calculatedValue = $overtimeHourlyRate * $holidayHours;

                        ResortVacantBudgetCostConfiguration::create([
                            'vacant_budget_cost_id' => $vacantBudgetCostId,
                            'resort_budget_cost_id' => $overtimeHolidayCostId,
                            'value' => $calculatedValue,
                            'currency' => $overtimeHolidayConfig['currency'] ?? 'USD',
                            'hours' => $holidayHours,
                            'department_id' => $departmentId,
                            'position_id' => $positionId,
                            'resort_id' => $resortId,
                            'year' => $year,
                            'month' => $targetMonth
                        ]);
                    }
                }

                // If "Overtime - Normal" is selected, automatically add it for the next 6 months
                // (Current month is already added above, so we add the next 5 months to make 6 total)
                if ($overtimeNormalConfig) {
                    $startMonth = $month;
                    $endMonth = min(12, $startMonth + 5); // Add for next 5 months (total 6 months including current)

                    for ($targetMonth = $startMonth + 1; $targetMonth <= $endMonth; $targetMonth++) {
                        // Check if overtime normal configuration already exists for this month
                        $existingOvertimeNormal = ResortVacantBudgetCostConfiguration::where('vacant_budget_cost_id', $vacantBudgetCostId)
                            ->where('resort_id', $resortId)
                            ->where('year', $year)
                            ->where('month', $targetMonth)
                            ->where('resort_budget_cost_id', $overtimeNormalConfig['resort_budget_cost_id'])
                            ->first();

                        // Only create if it doesn't already exist (to avoid overwriting manual entries)
                        if (!$existingOvertimeNormal) {
                            ResortVacantBudgetCostConfiguration::create([
                                'vacant_budget_cost_id' => $vacantBudgetCostId,
                                'resort_budget_cost_id' => $overtimeNormalConfig['resort_budget_cost_id'],
                                'value' => $overtimeNormalConfig['value'],
                                'currency' => $overtimeNormalConfig['currency'] ?? 'USD',
                                'hours' => $overtimeNormalConfig['hours'] ?? 0,
                                'department_id' => $departmentId,
                                'position_id' => $positionId,
                                'resort_id' => $resortId,
                                'year' => $year,
                                'month' => $targetMonth
                            ]);
                        }
                    }
                }
            }

            try {
                Common::notifyEmployees(
                    $resortId,
                    Common::getResortHrEmployeeIds($resortId),
                    'Budget Cell Updated',
                    "Vacant position monthly budget for year {$year} (" . (optional(\App\Models\ResortDepartment::find($departmentId))->name ?? 'department') . ') was updated by ' . ($this->resort->full_name ?? 'someone') . '.',
                    'WorkForce Planning',
                    $vacantBudgetCostId
                );
            } catch (\Exception $ne) {
                \Log::warning('Vacant budget cell edit notification failed: ' . $ne->getMessage());
            }

            return response()->json([
                'success' => true,
                'message' => 'Vacant position monthly budget updated successfully'
            ]);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile() . " | Line: " . $e->getLine() . " | Message: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while updating vacant budget: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Check if a budget cost is "Overtime - Normal"
     * Uses the same detection logic as in the modal blade file
     */
    private function isOvertimeNormal($budgetCost)
    {
        if (!$budgetCost) {
            return false;
        }

        $particularsOriginal = $budgetCost->particulars ?? '';
        $costTitle = $budgetCost->cost_title ?? '';
        $particularsLower = strtolower(trim($particularsOriginal));
        $costTitleLower = strtolower(trim($costTitle));
        $particularsClean = strtolower(preg_replace('/[\s\-_]+/', '', $particularsOriginal));
        $costTitleClean = strtolower(preg_replace('/[\s\-_]+/', '', $costTitle));

        // Known overtime normal names (excluding holiday)
        $knownOvertimeNormalNames = [
            'overtime - normal',
            'overtime-normal',
            'ot - normal',
            'ot-normal',
            'overtime normal'
        ];

        // Check for exact matches
        if (in_array($particularsLower, $knownOvertimeNormalNames) || in_array($costTitleLower, $knownOvertimeNormalNames)) {
            return true;
        }

        // Check if it contains "overtime" or "ot" AND "normal" but NOT "holiday"
        if ((strpos($particularsLower, 'overtime') !== false || strpos($particularsClean, 'overtime') !== false ||
             strpos($costTitleLower, 'overtime') !== false || strpos($costTitleClean, 'overtime') !== false ||
             strpos($particularsLower, ' ot ') !== false || strpos($costTitleLower, ' ot ') !== false) &&
            (strpos($particularsLower, 'normal') !== false || strpos($costTitleLower, 'normal') !== false) &&
            strpos($particularsLower, 'holiday') === false && strpos($costTitleLower, 'holiday') === false) {
            return true;
        }

        // Pattern matching for OT normal variations
        if (preg_match('/\b(ot|overtime)[\s\-_]*normal\b/i', $particularsOriginal) ||
            preg_match('/\b(ot|overtime)[\s\-_]*normal\b/i', $costTitle)) {
            // Make sure it's not holiday
            if (stripos($particularsOriginal, 'holiday') === false && stripos($costTitle, 'holiday') === false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if a budget cost is "Overtime - Holiday"
     * Uses the same detection logic as in the modal blade file
     */
    private function isOvertimeHoliday($budgetCost)
    {
        if (!$budgetCost) {
            return false;
        }

        $particularsOriginal = $budgetCost->particulars ?? '';
        $costTitle = $budgetCost->cost_title ?? '';
        $particularsLower = strtolower(trim($particularsOriginal));
        $costTitleLower = strtolower(trim($costTitle));
        $particularsClean = strtolower(preg_replace('/[\s\-_]+/', '', $particularsOriginal));
        $costTitleClean = strtolower(preg_replace('/[\s\-_]+/', '', $costTitle));

        // Known overtime holiday names
        $knownOvertimeHolidayNames = [
            'overtime - holiday',
            'overtime-holiday',
            'ot - holiday',
            'ot-holiday',
            'overtime holiday'
        ];

        // Check for exact matches
        if (in_array($particularsLower, $knownOvertimeHolidayNames) || in_array($costTitleLower, $knownOvertimeHolidayNames)) {
            return true;
        }

        // Check if it contains "overtime" or "ot" AND "holiday"
        if ((strpos($particularsLower, 'overtime') !== false || strpos($particularsClean, 'overtime') !== false ||
             strpos($costTitleLower, 'overtime') !== false || strpos($costTitleClean, 'overtime') !== false ||
             strpos($particularsLower, ' ot ') !== false || strpos($costTitleLower, ' ot ') !== false) &&
            (strpos($particularsLower, 'holiday') !== false || strpos($costTitleLower, 'holiday') !== false)) {
            return true;
        }

        // Pattern matching for OT holiday variations
        if (preg_match('/\b(ot|overtime)[\s\-_]*holiday\b/i', $particularsOriginal) ||
            preg_match('/\b(ot|overtime)[\s\-_]*holiday\b/i', $costTitle)) {
            return true;
        }

        return false;
    }

    /**
     * Calculate holiday hours for a specific month
     * Formula: (Fridays + Public Holidays - Fridays that are also Public Holidays) × 10 hours
     *
     * @param int $year
     * @param int $month (1-12)
     * @return int Total holiday hours for the month
     */
    private function calculateHolidayHoursForMonth($year, $month)
    {
        // Create Carbon instance for the first day of the month
        $startDate = Carbon::create($year, $month, 1);
        $endDate = $startDate->copy()->endOfMonth();

        // Count Fridays in the month
        $fridays = [];
        $currentDate = $startDate->copy();
        while ($currentDate->lte($endDate)) {
            if ($currentDate->dayOfWeek === Carbon::FRIDAY) {
                // Format as 'dd-mm-yyyy' to match database format
                $fridays[] = $currentDate->format('d M Y');
            }
            $currentDate->addDay();
        }

        $fridayCount = count($fridays);

        // Get public holidays for this month from database
        // Public holidays are stored in format 'dd-mm-yyyy'
        $allPublicHolidays = PublicHoliday::where('status', 'active')->get();

        \Log::info("Holiday Calculation Debug - Looking for holidays in {$year}-{$month}");
        \Log::info("Total active holidays in database: " . $allPublicHolidays->count());

        $publicHolidays = $allPublicHolidays->filter(function($holiday) use ($year, $month) {
                // Parse the holiday_date (format: dd-mm-yyyy)
                $holidayDateRaw = trim($holiday->holiday_date);

                // Try to parse the date - handle multiple formats
                $dateParts = [];
                if (strpos($holidayDateRaw, '-') !== false) {
                    // Format: dd-mm-yyyy or d-m-yyyy
                    $dateParts = explode('-', $holidayDateRaw);
                } elseif (strpos($holidayDateRaw, '/') !== false) {
                    // Format: dd/mm/yyyy or d/m/yyyy
                    $dateParts = explode('/', $holidayDateRaw);
                } else {
                    \Log::warning("Unrecognized date format for holiday ID {$holiday->id}: '{$holidayDateRaw}'");
                    return false;
                }

                \Log::info("Processing holiday: ID={$holiday->id}, Name={$holiday->name}, Date={$holidayDateRaw}, Parts=" . json_encode($dateParts));

                if (count($dateParts) === 3) {
                    // Remove any whitespace and convert to integers
                    $holidayDay = (int)trim($dateParts[0]);
                    $holidayMonth = (int)trim($dateParts[1]);
                    $holidayYear = (int)trim($dateParts[2]);

                    \Log::info("Parsed: Day={$holidayDay}, Month={$holidayMonth}, Year={$holidayYear} | Looking for: Month={$month}, Year={$year}");
                    \Log::info("Type check - HolidayMonth type: " . gettype($holidayMonth) . ", value: " . var_export($holidayMonth, true));
                    \Log::info("Type check - Month type: " . gettype($month) . ", value: " . var_export($month, true));
                    \Log::info("Type check - HolidayYear type: " . gettype($holidayYear) . ", value: " . var_export($holidayYear, true));
                    \Log::info("Type check - Year type: " . gettype($year) . ", value: " . var_export($year, true));

                    // Validate parsed values
                    if ($holidayDay < 1 || $holidayDay > 31 || $holidayMonth < 1 || $holidayMonth > 12 || $holidayYear < 2000 || $holidayYear > 2100) {
                        \Log::warning("Invalid date values for holiday ID {$holiday->id}: Day={$holidayDay}, Month={$holidayMonth}, Year={$holidayYear}");
                        return false;
                    }

                    // Check if this holiday falls in the specified month and year
                    // Use loose comparison first to debug, then strict
                    $monthMatch = ($holidayMonth == $month);
                    $yearMatch = ($holidayYear == $year);
                    $monthStrictMatch = ($holidayMonth === $month);
                    $yearStrictMatch = ($holidayYear === $year);

                    \Log::info("Comparison results - Month loose: " . ($monthMatch ? 'true' : 'false') . ", strict: " . ($monthStrictMatch ? 'true' : 'false'));
                    \Log::info("Comparison results - Year loose: " . ($yearMatch ? 'true' : 'false') . ", strict: " . ($yearStrictMatch ? 'true' : 'false'));

                    $matches = ($holidayMonth == $month && $holidayYear == $year);

                    if ($matches) {
                        \Log::info("✓ Holiday '{$holiday->name}' ({$holidayDateRaw}) MATCHES {$year}-{$month}");
                    } else {
                        \Log::info("✗ Holiday '{$holiday->name}' ({$holidayDateRaw}) does NOT match {$year}-{$month}");
                        \Log::info("  Month comparison: {$holidayMonth} " . ($monthMatch ? '==' : '!=') . " {$month}");
                        \Log::info("  Year comparison: {$holidayYear} " . ($yearMatch ? '==' : '!=') . " {$year}");
                    }

                    return $matches;
                } else {
                    \Log::warning("Invalid date format for holiday ID {$holiday->id}: '{$holidayDateRaw}' (expected dd-mm-yyyy or dd/mm/yyyy, got " . count($dateParts) . " parts)");
                }
                return false;
            })
            ->map(function($holiday) {
                // Normalize the date format to 'dd-mm-yyyy' for comparison
                $holidayDateRaw = trim($holiday->holiday_date);
                $dateParts = [];

                // Handle both - and / separators
                if (strpos($holidayDateRaw, '-') !== false) {
                    $dateParts = explode('-', $holidayDateRaw);
                } elseif (strpos($holidayDateRaw, '/') !== false) {
                    $dateParts = explode('/', $holidayDateRaw);
                }

                if (count($dateParts) === 3) {
                    // Ensure consistent format: dd-mm-yyyy
                    $normalized = sprintf('%02d-%02d-%04d', (int)trim($dateParts[0]), (int)trim($dateParts[1]), (int)trim($dateParts[2]));
                    \Log::info("Normalized holiday date: '{$holidayDateRaw}' -> '{$normalized}'");
                    return $normalized;
                }
                \Log::warning("Could not normalize holiday date: '{$holidayDateRaw}'");
                return $holidayDateRaw;
            })
            ->toArray();

        $publicHolidayCount = count($publicHolidays);

        \Log::info("Filtered public holidays for {$year}-{$month}: " . json_encode($publicHolidays));

        // Normalize Friday dates for comparison
        $normalizedFridays = array_map(function($friday) {
            $dateParts = explode('-', $friday);
            if (count($dateParts) === 3) {
                return sprintf('%02d-%02d-%04d', (int)$dateParts[0], (int)$dateParts[1], (int)$dateParts[2]);
            }
            return $friday;
        }, $fridays);

        // Count how many Fridays are also public holidays (to avoid double counting)
        $fridaysThatArePublicHolidays = 0;
        foreach ($normalizedFridays as $friday) {
            if (in_array($friday, $publicHolidays)) {
                $fridaysThatArePublicHolidays++;
            }
        }

        // Calculate total holiday days
        // Total = Fridays + Public Holidays - Fridays that are also Public Holidays
        $totalHolidayDays = $fridayCount + $publicHolidayCount - $fridaysThatArePublicHolidays;

        // Calculate total holiday hours (10 hours per day)
        $totalHolidayHours = $totalHolidayDays * 10;

        \Log::info("Holiday Calculation Summary for {$year}-{$month}:");
        \Log::info("  - Fridays: {$fridayCount}");
        \Log::info("  - Public Holidays: {$publicHolidayCount} " . json_encode($publicHolidays));
        \Log::info("  - Fridays that are also Public Holidays (Overlap): {$fridaysThatArePublicHolidays}");
        \Log::info("  - Total Holiday Days: {$totalHolidayDays}");
        \Log::info("  - Total Holiday Hours: {$totalHolidayHours}");

        return $totalHolidayHours;
    }

    /**
     * Get holiday hours for a specific month
     * Used by frontend to auto-populate overtime holiday hours
     */
    public function getHolidayHoursForMonth(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'year' => 'required|integer|min:2000|max:2100',
                'month' => 'required|integer|min:1|max:12'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            $year = $request->input('year');
            $month = $request->input('month');

            // Get all holidays for debugging
            $allHolidays = PublicHoliday::where('status', 'active')
                ->get()
                ->map(function($holiday) {
                    return [
                        'id' => $holiday->id,
                        'name' => $holiday->name,
                        'date' => $holiday->holiday_date,
                        'status' => $holiday->status
                    ];
                });

            $holidayHours = $this->calculateHolidayHoursForMonth($year, $month);

            return response()->json([
                'success' => true,
                'year' => $year,
                'month' => $month,
                'holiday_hours' => $holidayHours,
                'debug' => [
                    'all_active_holidays' => $allHolidays,
                    'check_logs' => 'Check Laravel logs for detailed calculation breakdown'
                ]
            ]);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile() . " | Line: " . $e->getLine() . " | Message: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while calculating holiday hours: ' . $e->getMessage()
            ], 500);
        }
    }
}

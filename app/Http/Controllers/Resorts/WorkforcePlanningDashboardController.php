<?php

namespace App\Http\Controllers\Resorts;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\ValidationException;
use App\Models\ResortAdmin;
use App\Models\Resort;
use App\Models\Division;
use App\Models\Department;
use App\Models\Section;
use App\Models\Position;
use App\Models\ResortDivision;
use App\Models\ResortDepartment;
use App\Models\ResortSection;
use App\Models\ResortPosition;
use App\Models\Employee;
use App\Models\Settings;
use App\Models\ResortSiteSettings;
use App\Models\Role;
use App\Helpers\Common;
use App\Services\Policy\PolicyResolver;
use Carbon\Carbon;
use DB;
use App\Models\Notification;
use  App\Models\Occuplany;

use App\Models\ResortsParentNotifications;
use App\Models\ResortsChildNotifications;
use App\Models\PositionMonthlyData;
use App\Models\ManningResponse;
use App\Models\BudgetStatus;
use App\Models\StoreManningResponseParent;
use App\Models\StoreManningResponseChild;
class WorkforcePlanningDashboardController extends Controller
{
    public $globalUser='';
    public $currency = '';
    public $currencylogo = '';
    public function __construct()
    {

        $this->globalUser = Auth::guard('resort-admin')->user();
        if(!$this->globalUser) return;
        $this->currency = Common::GetResortCurrentCurrency();
        $this->currencylogo = Common::GetResortCurrencyLogo();

    }
    /** WFP audit M2 (rule 5): null = every department (HR, Finance, GM, master admin); else the caller's own. */
    private function budgetDeptScope()
    {
        return Common::budgetAccessLevel() === 'full' ? null : Common::getScopedDepartmentIds();
    }

    public function admin_dashboard()
    {
        // WFP audit M2 (rule 5): the organization-wide dashboard is for HR, Finance and the GM; a head gets their
        // own department's dashboard instead of every department's numbers.
        if (is_array($this->budgetDeptScope())) {
            return $this->hod_dashboard();
        }

        try {
            $page_title ='Workforce Planning Dashboard';
            $page_header = '<span class="arca-font">My</span> Dashboard';
            $currentYear = date('Y');
            $nextYear = $currentYear + 1;
            $resort_id = $this->globalUser->resort_id;
            $resort_divisions = ResortDivision::where('status','active')->where('resort_id',$resort_id)->get();
            $resort_departments = ResortDepartment::where('status','active')->where('resort_id',$resort_id)->get();

            // The view only needs the COUNT of positions (not the full
            // collection), so issue a COUNT() instead of SELECT * + count.
            $resort_positions_count = ResortPosition::where('status','active')->where('resort_id',$resort_id)->count();
            $resort_positions = collect(); // keeps compact() happy without re-fetching.

            $resort_divisions_count = $resort_divisions->count();
            $resort_departments_count = $resort_departments->count();

            // Build the ±5 day window in chronological order so the
            // slider scrolls intuitively (oldest → newest). The previous
            // implementation merged a forward loop with a backward loop
            // and produced [today, +1..+5, -5..-1, today] — future first,
            // past second, with today duplicated. The slider rendered the
            // wrong day under each pie because the order didn't match
            // what the eye expected.
            $dateWindow = [];
            for ($i = -5; $i <= 5; $i++) {
                $dateWindow[] = Carbon::now()->addDays($i)->toDateString();
            }

            $occupancies = Occuplany::where('resort_id', $resort_id)
                ->whereIn('occupancydate', $dateWindow)
                ->orderBy('occupancydate', 'asc')
                ->get(['occupancyinPer', 'occupancydate', 'occupancytotalRooms', 'occupancyOccupiedRooms']);
            $male_emp = ResortAdmin::with('EmployeeDetails')->where('resort_id', $resort_id)->where('gender','male')->count();
            $female_emp = ResortAdmin::with('EmployeeDetails')->where('resort_id', $resort_id)->where('gender','female')->count();

            $total_emp = ResortAdmin::where('resort_id', $resort_id)->count();

            // Calculate percentage
            $male_percentage = $total_emp > 0 ? ($male_emp / $total_emp) * 100 : 0;
            $female_percentage = $total_emp > 0 ? ($female_emp / $total_emp) * 100 : 0;

            // Round the percentages to 2 decimal places (optional)
            $male_percentage = round($male_percentage, 2);
            $female_percentage = round($female_percentage, 2);

            // Compliance Tracking shows CURRENT local/expat headcount —
            // not "anyone who ever worked here". Before the status filter
            // was added, the count silently included Terminated, Resigned,
            // Inactive and Offboarding employees, which inflated the
            // numbers (live report: "12/15" on a resort with far fewer
            // active staff). 'Active' and 'Probationary' cover everyone
            // currently on payroll.
            $currentStatuses = ['Active', 'Probationary'];
            $localEmployees = Employee::where('residency_type', 'local')
                ->where('resort_id', $resort_id)
                ->whereIn('status', $currentStatuses)
                ->count();
            $expatEmployees = Employee::where('residency_type', 'expat')
                ->where('resort_id', $resort_id)
                ->whereIn('status', $currentStatuses)
                ->count();

            $ManningPendingRequestCount = ResortsParentNotifications::where('resort_id',$resort_id)->orderBy('created_at', 'desc')->first();
            $PendingDepartmentResoponse=array();
            if($ManningPendingRequestCount != null)
            {

                $HODpendingResponse = ResortsChildNotifications::where("Parent_msg_id", $ManningPendingRequestCount->message_id)->where("response","No")->groupBy('Department_id')->orderBy('created_at', 'desc')->get();

                $totalsendtoDepartment = ResortsChildNotifications::where("Parent_msg_id", $ManningPendingRequestCount->message_id)->orderBy('created_at', 'desc')->groupBy('Department_id')->get();
                $ManningPendingRequestCount = count($totalsendtoDepartment);
                foreach($HODpendingResponse as $Dep)
                {
                $PendingDepartmentResoponse[$Dep->id][]= $Dep->department->name;
                }
                $HODpendingResponse=count($HODpendingResponse);
            }
            else
            {
                $HODpendingResponse=0;
                $ManningPendingRequestCount=0;
            }




        // === Budgeted / Filled / Vacant SEAT counts ===
        // Source of truth is the manning request — sum of
        // headcount/filledcount/vacantcount across position_monthly_data.
        // Prefer the current year's manning; if the resort hasn't filed
        // current-year manning yet, fall back to the most recent year that
        // does have data (resorts often plan next-year manning ahead of
        // time, so we surface those numbers rather than zeros / fake
        // position-name math). The view receives `manning_year` so the UI
        // can label which year is being shown.
        $currentYear = (int) date('Y');
        $totalBudgetedSeats = 0;
        $totalFilledSeats   = 0;
        $totalVacantSeats   = 0;

        $manningYear = (int) (DB::table('manning_responses')
            ->where('resort_id', $resort_id)
            ->where('year', $currentYear)
            ->exists()
            ? $currentYear
            : DB::table('manning_responses')->where('resort_id', $resort_id)->max('year'));

        if ($manningYear) {
            $seatTotals = DB::table('position_monthly_data as pmd')
                ->join('manning_responses as mr', 'mr.id', '=', 'pmd.manning_response_id')
                ->where('mr.resort_id', $resort_id)
                ->where('mr.year', $manningYear)
                ->select(
                    'pmd.position_id', 'pmd.manning_response_id',
                    DB::raw('MAX(pmd.headcount)   as budget'),
                    DB::raw('MAX(pmd.filledcount) as filled'),
                    DB::raw('MAX(pmd.vacantcount) as vacant')
                )
                ->groupBy('pmd.position_id', 'pmd.manning_response_id')
                ->get();

            $totalBudgetedSeats = (int) $seatTotals->sum('budget');
            $totalFilledSeats   = (int) $seatTotals->sum('filled');
            $totalVacantSeats   = (int) $seatTotals->sum('vacant');
        }

        $usingManningData = $manningYear !== 0 && $totalBudgetedSeats > 0;
        if (!$usingManningData) {
            // No manning request anywhere for this resort — surface live
            // employee numbers rather than fabricated vacant counts. We
            // can't know the planned headcount without manning, so vacant
            // is reported as 0 (the view labels the empty state via
            // `using_manning_data`).
            $activeEmployees = Employee::where('resort_id', $resort_id)
                ->where('status', 'Active')
                ->count();

            $totalBudgetedSeats = $activeEmployees;
            $totalFilledSeats   = $activeEmployees;
            $totalVacantSeats   = 0;
            $manningYear        = $currentYear;
        }

        $manning_response = (object) [
            'total_budgeted_employees'     => $totalBudgetedSeats,
            'total_filled_positions_count' => $totalFilledSeats,
            'total_vacant_count'           => $totalVacantSeats,
            'TotalBudgtedemp'              => $totalBudgetedSeats,
            'manning_year'                 => $manningYear,
            'using_manning_data'           => $usingManningData,
        ];
        // Min-wage breach count. Three fixes vs the previous version:
        //  1. status filter now matches the schema standard ('Active' /
        //     'Probationary' — capital A). The old 'active' lowercase
        //     value only worked thanks to case-insensitive collation and
        //     dropped to 0 on case-sensitive deployments. Probationary
        //     employees are clearly on payroll and need the check too.
        //  2. NULL / missing salary or currency now counts as a breach
        //     because "no salary configured" is the worst possible
        //     min-wage violation — used to be silently ignored.
        //  3. Per-currency counts subtract the overlap (NULL-everything
        //     rows) so total doesn't double-count when both branches
        //     match the same row.
        $current = ['Active', 'Probationary'];

        $employee_under_min_wage_usd = Employee::where('resort_id', $resort_id)
            ->whereIn('status', $current)
            ->where('basic_salary_currency', 'USD')
            ->where(function ($q) {
                $q->where('basic_salary', '<', PolicyResolver::get('compliance.min_wage_usd', null, null, $this->globalUser->resort_id))
                  ->orWhereNull('basic_salary');
            })
            ->count();

        $employee_under_min_wage_mvr = Employee::where('resort_id', $resort_id)
            ->whereIn('status', $current)
            ->where('basic_salary_currency', 'MVR')
            ->where(function ($q) {
                $q->where('basic_salary', '<', PolicyResolver::get('compliance.min_wage_mvr', null, null, $this->globalUser->resort_id))
                  ->orWhereNull('basic_salary');
            })
            ->count();

        // Configuration breach: active employee with no currency set at
        // all. Previously slipped through both branches.
        $employee_under_min_wage_unconfigured = Employee::where('resort_id', $resort_id)
            ->whereIn('status', $current)
            ->whereNull('basic_salary_currency')
            ->count();

        $employee_under_min_wage = $employee_under_min_wage_usd
            + $employee_under_min_wage_mvr
            + $employee_under_min_wage_unconfigured;

        // List of min-wage breach employees for the dashboard popover.
        // Mirrors the count logic above so the names exactly match the
        // 'Employees Under Minimum Wage' figure shown next to it.
        $employeeMinWageList = Employee::with('resortAdmin')
            ->where('resort_id', $resort_id)
            ->whereIn('status', $current)
            ->where(function ($q) {
                $q->where(function ($sub) {
                    $sub->where('basic_salary_currency', 'USD')
                        ->where(function ($inner) {
                            $inner->where('basic_salary', '<', PolicyResolver::get('compliance.min_wage_usd', null, null, $this->globalUser->resort_id))
                                  ->orWhereNull('basic_salary');
                        });
                })->orWhere(function ($sub) {
                    $sub->where('basic_salary_currency', 'MVR')
                        ->where(function ($inner) {
                            $inner->where('basic_salary', '<', PolicyResolver::get('compliance.min_wage_mvr', null, null, $this->globalUser->resort_id))
                                  ->orWhereNull('basic_salary');
                        });
                })->orWhereNull('basic_salary_currency');
            })
            ->orderBy('id', 'desc')
            ->limit(50) // cap so the popover doesn't get unwieldy
            ->get(['id', 'resort_id', 'Emp_id', 'Admin_Parent_id', 'basic_salary', 'basic_salary_currency'])
            ->map(function ($e) {
                $name     = optional($e->resortAdmin)->full_name ?: 'Unknown';
                $salary   = $e->basic_salary !== null ? number_format((float) $e->basic_salary, 2) : '—';
                $currency = $e->basic_salary_currency ?: 'n/a';
                // Profile image for the dashboard scroller — falls back
                // to the default avatar when the employee has no upload.
                $picture  = Common::getResortUserPicture($e->Admin_Parent_id);
                return [
                    'code'     => $e->Emp_id ?? '—',
                    'name'     => $name,
                    'picture'  => $picture,
                    'gender'   => optional($e->resortAdmin)->gender,
                    'salary'   => $salary,
                    'currency' => $currency,
                ];
            });

        // Budget chart data: replaces the previously hardcoded
        // [1800, 2300, 2400, 1800] mockup. Uses the manning_responses
        // table (the source of truth for HOD-submitted headcount/budget
        // per year) for the last 4 years. Multiplies by an org-wide avg
        // basic-salary so the bars are in $USD rather than headcount.
        $thisYearForBudget = (int) date('Y');
        // Discover which years actually have manning data for this
        // resort. Previously we hardcoded a 4-year window which left
        // most resorts with 3 empty bars (manning rows only exist for
        // the current year on resorts that recently came online).
        // Take the years that DO have data and union with the current
        // year — for the current year, derive headcount from LIVE
        // employees when manning hasn't been submitted yet so the bar
        // is never empty.
        $avgBasicSalary = (float) Employee::where('resort_id', $resort_id)
            ->whereIn('status', $current)
            ->whereNotNull('basic_salary')
            ->avg('basic_salary');
        if ($avgBasicSalary <= 0) {
            $avgBasicSalary = 1500; // sane fallback so the chart still draws
        }

        $manningByYear = ManningResponse::where('resort_id', $resort_id)
            ->whereBetween('year', [$thisYearForBudget - 4, $thisYearForBudget])
            ->get(['year', 'total_headcount', 'total_filled_positions'])
            ->groupBy('year');

        $yearsWithData = $manningByYear->keys()->map(fn ($y) => (int) $y)->all();
        // Always include the current year — if it's missing from
        // manning, we'll fall back to live employee count below.
        $yearsWithData[] = $thisYearForBudget;
        $yearsWithData   = collect($yearsWithData)->unique()->sort()->values()->all();

        // Take the last 4 years that have data so the chart stays
        // readable (max 4 bars; otherwise resorts with 6+ years would
        // produce a cramped chart).
        $yearsWithData = array_slice($yearsWithData, -4);

        // Live snapshot for the current-year fallback.
        $liveActiveHeadcount = Employee::where('resort_id', $resort_id)
            ->whereIn('status', $current)
            ->count();

        $budgetChart = ['labels' => [], 'budgeted' => [], 'actual' => []];
        foreach ($yearsWithData as $y) {
            $rows = $manningByYear->get((string) $y) ?? collect();
            $headcountBudgeted = (int) $rows->sum('total_headcount');
            $headcountFilled   = (int) $rows->sum('total_filled_positions');

            // Current year fallback: if HR hasn't submitted manning yet
            // for the current year, use the LIVE active headcount so the
            // bar shows the resort's current payroll commitment — better
            // than rendering an empty bar that HR reads as "broken".
            if ($y === $thisYearForBudget && $headcountBudgeted === 0 && $headcountFilled === 0) {
                $headcountBudgeted = $liveActiveHeadcount;
                $headcountFilled   = $liveActiveHeadcount;
            }

            $budgetChart['labels'][]   = (string) $y;
            // Annual figures (×12 for the year of monthly salary).
            $budgetChart['budgeted'][] = round($headcountBudgeted * $avgBasicSalary * 12);
            $budgetChart['actual'][]   = round($headcountFilled   * $avgBasicSalary * 12);
        }

            $currency = $this->currencylogo; // Assuming this is set correctly

                return view('resorts.workforce_planning.dashboard',
                compact(
                    'currency',
                    'ManningPendingRequestCount',
                    'PendingDepartmentResoponse',
                    'HODpendingResponse',
                    'occupancies',
                    'resort_id',
                    'resort_divisions_count',
                    'resort_departments_count',
                    'resort_positions_count',
                    'male_percentage',
                    'female_percentage',
                    'total_emp',
                    'localEmployees',
                    'expatEmployees',
                    'resort_divisions',
                    'resort_departments',
                    'resort_positions',
                    'manning_response',
                    'employee_under_min_wage',
                    'employeeMinWageList',
                    'budgetChart'
                )
            );
        } catch( \Exception $e ) {
            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
            $male_percentage=0;
            $female_percentage=0;
            $total_emp=0;
            $localEmployees=0;
            $expatEmployees=0;
            // Empty defaults so the view doesn't error on the new vars
            // when this catch-block path runs.
            $employeeMinWageList = collect();
            $budgetChart = ['labels' => [], 'budgeted' => [], 'actual' => []];
            return view('resorts.workforce_planning.dashboard',compact('occupancies','resort_id','resort_divisions_count','resort_departments_count','resort_positions_count','male_percentage','female_percentage','total_emp','localEmployees','expatEmployees','employee_under_min_wage','employeeMinWageList','budgetChart'));
        }
    }
    public function hr_dashboard()
    {
        // WFP audit M2 (rule 5): see admin_dashboard().
        if (is_array($this->budgetDeptScope())) {
            return $this->hod_dashboard();
        }
        try {
            $page_title ='Workforce Planning Dashboard';
            $page_header = '<span class="arca-font">My</span> Dashboard';
            $currentYear = date('Y');
            $nextYear = $currentYear + 1;
            $resort_id = $this->globalUser->resort_id;
            $resort_divisions = ResortDivision::where('status','active')->where('resort_id',$resort_id)->get();
            $resort_departments = ResortDepartment::where('status','active')->where('resort_id',$resort_id)->get();

            // The view only needs the COUNT of positions (not the full
            // collection), so issue a COUNT() instead of SELECT * + count.
            $resort_positions_count = ResortPosition::where('status','active')->where('resort_id',$resort_id)->count();
            $resort_positions = collect(); // keeps compact() happy without re-fetching.

            $resort_divisions_count = $resort_divisions->count();
            $resort_departments_count = $resort_departments->count();
            $ResortData = Resort::find($resort_id);
            $sitesettings = ResortSiteSettings::where('resort_id', $resort_id)->first(['resort_id','header_img','footer_img','Footer']);

            // Build the ±5 day window in chronological order so the
            // slider scrolls intuitively (oldest → newest). The previous
            // implementation merged a forward loop with a backward loop
            // and produced [today, +1..+5, -5..-1, today] — future first,
            // past second, with today duplicated. The slider rendered the
            // wrong day under each pie because the order didn't match
            // what the eye expected.
            $dateWindow = [];
            for ($i = -5; $i <= 5; $i++) {
                $dateWindow[] = Carbon::now()->addDays($i)->toDateString();
            }

            $occupancies = Occuplany::where('resort_id', $resort_id)
                ->whereIn('occupancydate', $dateWindow)
                ->orderBy('occupancydate', 'asc')
                ->get(['occupancyinPer', 'occupancydate', 'occupancytotalRooms', 'occupancyOccupiedRooms']);
            $male_emp = ResortAdmin::with('EmployeeDetails')->where('resort_id', $resort_id)->where('gender','male')->count();
            $female_emp = ResortAdmin::with('EmployeeDetails')->where('resort_id', $resort_id)->where('gender','female')->count();

            $total_emp = ResortAdmin::where('resort_id', $resort_id)->count();

            // Calculate percentage
            $male_percentage = $total_emp > 0 ? ($male_emp / $total_emp) * 100 : 0;
            $female_percentage = $total_emp > 0 ? ($female_emp / $total_emp) * 100 : 0;

            // Round the percentages to 2 decimal places (optional)
            $male_percentage = round($male_percentage, 2);
            $female_percentage = round($female_percentage, 2);

            // Compliance Tracking shows CURRENT local/expat headcount —
            // not "anyone who ever worked here". Before the status filter
            // was added, the count silently included Terminated, Resigned,
            // Inactive and Offboarding employees, which inflated the
            // numbers (live report: "12/15" on a resort with far fewer
            // active staff). 'Active' and 'Probationary' cover everyone
            // currently on payroll.
            $currentStatuses = ['Active', 'Probationary'];
            $localEmployees = Employee::where('residency_type', 'local')
                ->where('resort_id', $resort_id)
                ->whereIn('status', $currentStatuses)
                ->count();
            $expatEmployees = Employee::where('residency_type', 'expat')
                ->where('resort_id', $resort_id)
                ->whereIn('status', $currentStatuses)
                ->count();

            $ManningPendingRequestCount = ResortsParentNotifications::where('resort_id',$resort_id)->orderBy('created_at', 'desc')->first();
            $PendingDepartmentResoponse=array();
            if($ManningPendingRequestCount != null)
            {

                $HODpendingResponse = ResortsChildNotifications::where("Parent_msg_id", $ManningPendingRequestCount->message_id)->where("response","No")->groupBy('Department_id')->orderBy('created_at', 'desc')->get();

                $totalsendtoDepartment = ResortsChildNotifications::where("Parent_msg_id", $ManningPendingRequestCount->message_id)->orderBy('created_at', 'desc')->groupBy('Department_id')->get();
                $ManningPendingRequestCount = count($totalsendtoDepartment);
                foreach($HODpendingResponse as $Dep)
                {
                $PendingDepartmentResoponse[$Dep->id][]= $Dep->department->name;
                }
                $HODpendingResponse=count($HODpendingResponse);
            }
            else
            {
                $HODpendingResponse=0;
                $ManningPendingRequestCount=0;
            }




        // === Tile counts: budgeted / filled / vacant SEATS ===
        // Source-of-truth is the manning request (position_monthly_data:
        // headcount, filledcount, vacantcount) which is at the SEAT level —
        // i.e. "Chef × 3 seats" = 3 budgeted regardless of how many distinct
        // position-titles exist. Prefer current-year manning; if the resort
        // hasn't filed it yet, fall back to the most recent year that has
        // data (next-year planning is common, so we'd rather show those
        // real numbers than fabricated position-title counts).
        $currentYear = (int) date('Y');
        $totalBudgetedSeats = 0;
        $totalFilledSeats   = 0;
        $totalVacantSeats   = 0;

        $manningYear = (int) (DB::table('manning_responses')
            ->where('resort_id', $resort_id)
            ->where('year', $currentYear)
            ->exists()
            ? $currentYear
            : DB::table('manning_responses')->where('resort_id', $resort_id)->max('year'));

        if ($manningYear) {
            // Per (position, manning_response) take the MAX across months —
            // the budget is normally constant within a year but if it differs,
            // MAX gives the planned ceiling. SUM across all positions/depts.
            $seatTotals = DB::table('position_monthly_data as pmd')
                ->join('manning_responses as mr', 'mr.id', '=', 'pmd.manning_response_id')
                ->where('mr.resort_id', $resort_id)
                ->where('mr.year', $manningYear)
                ->select(
                    'pmd.position_id', 'pmd.manning_response_id',
                    DB::raw('MAX(pmd.headcount)   as budget'),
                    DB::raw('MAX(pmd.filledcount) as filled'),
                    DB::raw('MAX(pmd.vacantcount) as vacant')
                )
                ->groupBy('pmd.position_id', 'pmd.manning_response_id')
                ->get();

            $totalBudgetedSeats = (int) $seatTotals->sum('budget');
            $totalFilledSeats   = (int) $seatTotals->sum('filled');
            $totalVacantSeats   = (int) $seatTotals->sum('vacant');
        }

        // No manning at all for this resort (any year): surface live
        // employee numbers and label the empty state via
        // `using_manning_data` instead of inventing vacant counts from
        // position titles.
        $usingManningData = $manningYear !== 0 && $totalBudgetedSeats > 0;
        if (!$usingManningData) {
            $activeEmployees = Employee::where('resort_id', $resort_id)
                ->where('status', 'Active')
                ->count();

            $totalBudgetedSeats = $activeEmployees;
            $totalFilledSeats   = $activeEmployees;
            $totalVacantSeats   = 0;
            $manningYear        = $currentYear;
        }

        $manning_response = (object) [
            // Mirrors the SEAT-level totals so the existing view bindings keep
            // working. Now total_filled + total_vacant == total_budgeted.
            'total_budgeted_employees'     => $totalBudgetedSeats,
            'total_filled_positions_count' => $totalFilledSeats,
            'total_vacant_count'           => $totalVacantSeats,
            'TotalBudgtedemp'              => $totalBudgetedSeats, // legacy alias used in the view
            'manning_year'                 => $manningYear,
            'using_manning_data'           => $usingManningData,
        ];
        // Min-wage breach count. Three fixes vs the previous version:
        //  1. status filter now matches the schema standard ('Active' /
        //     'Probationary' — capital A). The old 'active' lowercase
        //     value only worked thanks to case-insensitive collation and
        //     dropped to 0 on case-sensitive deployments. Probationary
        //     employees are clearly on payroll and need the check too.
        //  2. NULL / missing salary or currency now counts as a breach
        //     because "no salary configured" is the worst possible
        //     min-wage violation — used to be silently ignored.
        //  3. Per-currency counts subtract the overlap (NULL-everything
        //     rows) so total doesn't double-count when both branches
        //     match the same row.
        $current = ['Active', 'Probationary'];

        $employee_under_min_wage_usd = Employee::where('resort_id', $resort_id)
            ->whereIn('status', $current)
            ->where('basic_salary_currency', 'USD')
            ->where(function ($q) {
                $q->where('basic_salary', '<', PolicyResolver::get('compliance.min_wage_usd', null, null, $this->globalUser->resort_id))
                  ->orWhereNull('basic_salary');
            })
            ->count();

        $employee_under_min_wage_mvr = Employee::where('resort_id', $resort_id)
            ->whereIn('status', $current)
            ->where('basic_salary_currency', 'MVR')
            ->where(function ($q) {
                $q->where('basic_salary', '<', PolicyResolver::get('compliance.min_wage_mvr', null, null, $this->globalUser->resort_id))
                  ->orWhereNull('basic_salary');
            })
            ->count();

        // Configuration breach: active employee with no currency set at
        // all. Previously slipped through both branches.
        $employee_under_min_wage_unconfigured = Employee::where('resort_id', $resort_id)
            ->whereIn('status', $current)
            ->whereNull('basic_salary_currency')
            ->count();

        $employee_under_min_wage = $employee_under_min_wage_usd
            + $employee_under_min_wage_mvr
            + $employee_under_min_wage_unconfigured;

        // Build the same min-wage employee scroller list + budget chart
        // data that admin_dashboard() builds — without these two, the
        // HR dashboard view falls back to empty collections and the
        // Compliance Tracking scroller + Budget chart render blank.
        $employeeMinWageList = Employee::with('resortAdmin')
            ->where('resort_id', $resort_id)
            ->whereIn('status', $current)
            ->where(function ($q) {
                $q->where(function ($sub) {
                    $sub->where('basic_salary_currency', 'USD')
                        ->where(function ($inner) {
                            $inner->where('basic_salary', '<', PolicyResolver::get('compliance.min_wage_usd', null, null, $this->globalUser->resort_id))
                                  ->orWhereNull('basic_salary');
                        });
                })->orWhere(function ($sub) {
                    $sub->where('basic_salary_currency', 'MVR')
                        ->where(function ($inner) {
                            $inner->where('basic_salary', '<', PolicyResolver::get('compliance.min_wage_mvr', null, null, $this->globalUser->resort_id))
                                  ->orWhereNull('basic_salary');
                        });
                })->orWhereNull('basic_salary_currency');
            })
            ->orderBy('id', 'desc')
            ->limit(50)
            ->get(['id', 'resort_id', 'Emp_id', 'Admin_Parent_id', 'basic_salary', 'basic_salary_currency'])
            ->map(function ($e) {
                $name     = optional($e->resortAdmin)->full_name ?: 'Unknown';
                $salary   = $e->basic_salary !== null ? number_format((float) $e->basic_salary, 2) : '—';
                $currency = $e->basic_salary_currency ?: 'n/a';
                $picture  = Common::getResortUserPicture($e->Admin_Parent_id);
                return [
                    'code'     => $e->Emp_id ?? '—',
                    'name'     => $name,
                    'picture'  => $picture,
                    'gender'   => optional($e->resortAdmin)->gender,
                    'salary'   => $salary,
                    'currency' => $currency,
                ];
            });

        // Budget chart payload — mirrors admin_dashboard(). Take only
        // years that have manning data, always include the current year,
        // fall back to live employee count if current-year manning hasn't
        // been submitted.
        $thisYearForBudget = (int) date('Y');
        $avgBasicSalary = (float) Employee::where('resort_id', $resort_id)
            ->whereIn('status', $current)
            ->whereNotNull('basic_salary')
            ->avg('basic_salary');
        if ($avgBasicSalary <= 0) {
            $avgBasicSalary = 1500;
        }

        $manningByYear = ManningResponse::where('resort_id', $resort_id)
            ->whereBetween('year', [$thisYearForBudget - 4, $thisYearForBudget])
            ->get(['year', 'total_headcount', 'total_filled_positions'])
            ->groupBy('year');

        $yearsWithData = $manningByYear->keys()->map(fn ($y) => (int) $y)->all();
        $yearsWithData[] = $thisYearForBudget;
        $yearsWithData   = collect($yearsWithData)->unique()->sort()->values()->all();
        $yearsWithData   = array_slice($yearsWithData, -4);

        $liveActiveHeadcount = Employee::where('resort_id', $resort_id)
            ->whereIn('status', $current)
            ->count();

        $budgetChart = ['labels' => [], 'budgeted' => [], 'actual' => []];
        foreach ($yearsWithData as $y) {
            $rows = $manningByYear->get((string) $y) ?? collect();
            $headcountBudgeted = (int) $rows->sum('total_headcount');
            $headcountFilled   = (int) $rows->sum('total_filled_positions');
            if ($y === $thisYearForBudget && $headcountBudgeted === 0 && $headcountFilled === 0) {
                $headcountBudgeted = $liveActiveHeadcount;
                $headcountFilled   = $liveActiveHeadcount;
            }
            $budgetChart['labels'][]   = (string) $y;
            $budgetChart['budgeted'][] = round($headcountBudgeted * $avgBasicSalary * 12);
            $budgetChart['actual'][]   = round($headcountFilled   * $avgBasicSalary * 12);
        }

            $currency = $this->currencylogo; // Assuming this is set correctly

                return view('resorts.workforce_planning.dashboard',
                compact(
                    'currency',
                    'ManningPendingRequestCount',
                    'PendingDepartmentResoponse',
                    'HODpendingResponse',
                    'occupancies',
                    'resort_id',
                    'resort_divisions_count',
                    'resort_departments_count',
                    'resort_positions_count',
                    'male_percentage',
                    'female_percentage',
                    'total_emp',
                    'localEmployees',
                    'expatEmployees',
                    'resort_divisions',
                    'resort_departments',
                    'resort_positions',
                    'manning_response',
                    'employee_under_min_wage',
                    'employeeMinWageList',
                    'budgetChart',
                    'ResortData','sitesettings'
                )
            );
        } catch( \Exception $e ) {
            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
            $male_percentage=0;
            $female_percentage=0;
            $total_emp=0;
            $localEmployees=0;
            $expatEmployees=0;
            $employee_under_min_wage=0;
            $occupancies=collect();
            // Defensive defaults for the new view variables so the
            // dashboard view doesn't error in the exception path.
            $employeeMinWageList = collect();
            $budgetChart = ['labels' => [], 'budgeted' => [], 'actual' => []];
            return view('resorts.workforce_planning.dashboard',compact('resort_id','resort_divisions_count','resort_departments_count','resort_positions_count','male_percentage','female_percentage','total_emp','localEmployees','expatEmployees','employee_under_min_wage','employeeMinWageList','budgetChart','occupancies'));
        }
    }

    public function filledpositions()
    {
        $page_title = 'Filled Position';
        $resort_id =$this->globalUser->resort_id;
        return view('resorts.workforce_planning.filledpositions')->with(
            compact(
            'page_title',
            'resort_id'
            )
        );
    }

    public function get_filledpositions(Request $request)
    {
        $resort_id = (int) $this->globalUser->resort_id;
        // Dept-scope per the access-control spec: GM / HR / HR-dept HOD-XCOM
        // see all departments; everyone else is restricted to their own
        // department only. Was previously returning every position in the
        // resort to non-HR HOD/EXCOM users.
        $scopedDeptIds = Common::getScopedDepartmentIds();
        // Same 3-way category as every other Manning/Budget page — this
        // page gets the same tab treatment for consistency rather than
        // staying Permanent-only while everything else in the module
        // already split. Defaults to 'Permanent' so an existing caller
        // that doesn't send this behaves exactly as before.
        $employmentType = $request->input('employment_type', 'Permanent');
        $employmentTypeValues = Common::manningCategoryEmploymentTypes($employmentType);

        if ($request->ajax())
        {
            // Was a raw correlated subquery with $resort_id string-
            // interpolated directly into the SQL — worked only because
            // that value is a cast int from the authenticated user, never
            // user input, but still not bound. Rebuilt as a LEFT JOIN +
            // COUNT + GROUP BY: real bindings throughout (no DB::raw with
            // an interpolated value), and it's what let the category
            // filter join in cleanly in the first place. Count itself is
            // unchanged otherwise — still every employee row for the
            // position regardless of status, matching the original.
            $resort_positions = DB::table('resort_positions as p')
                ->leftJoin('resort_departments as rd', 'p.dept_id', '=', 'rd.id')
                ->leftJoin('employees as e', function ($join) use ($resort_id, $employmentTypeValues) {
                    $join->on('e.Position_id', '=', 'p.id')
                        ->where('e.resort_id', '=', $resort_id)
                        ->whereIn('e.employment_type', $employmentTypeValues);
                })
                ->where('p.resort_id', '=', $resort_id)
                ->when(is_array($scopedDeptIds), fn ($q) => $q->whereIn('p.dept_id', $scopedDeptIds))
                // p.employee_category, not just the e.employment_type join
                // above — without this a Casual-only position still showed
                // as a row (with 0 employees) on the Permanent tab.
                ->when($employmentType === 'Permanent', fn ($q) => $q->whereNull('p.employee_category'), fn ($q) => $q->where('p.employee_category', $employmentType))
                ->select(
                    'p.id',
                    'p.position_title',
                    'rd.name as department',
                    'p.created_at',
                    DB::raw('COUNT(e.id) as no_of_employees')
                )
                ->groupBy('p.id', 'p.position_title', 'rd.name', 'p.created_at')
                ->orderBy('p.created_at', 'desc');

            return datatables()
                ->of($resort_positions)
                ->make(true);
        }

        // A data endpoint for the DataTable — opened directly it rendered the host page
        // without its variables (500, "Undefined variable $page_title"); send it to that page.
        return redirect()->route('resort.workforceplan.filledpositions');
    }

    public function getEmployeeNames(Request $request)
    {
        $positionId = $request->get('position_id');
        $resortId   = $this->globalUser->resort_id;
        // Same dept-scope rule. The position itself already implies a
        // department, but we still defend with whereIn(Dept_id) so a
        // non-HR/HOD user can't surface employees for a position that
        // belongs to another dept by passing a different position_id.
        $scopedDeptIds = Common::getScopedDepartmentIds();
        // Same category as get_filledpositions()'s count above — the
        // drill-down name list must match whichever tab's count the user
        // clicked through from.
        $employmentType = $request->input('employment_type', 'Permanent');

        $employees = Employee::where('Position_id', $positionId)
            ->with('resortAdmin:id,first_name,last_name')
            ->where('resort_id', $resortId)
            ->where('status', 'Active')
            ->whereIn('employment_type', Common::manningCategoryEmploymentTypes($employmentType))
            ->when(is_array($scopedDeptIds), fn ($q) => $q->whereIn('Dept_id', $scopedDeptIds))
            ->get('Admin_Parent_id');

        // Map employees to include the image URL
        $employees = $employees->map(function($employee) {
            $employee->profile_picture = Common::getResortUserPicture($employee->Admin_Parent_id);
            return $employee;
        });

        return response()->json($employees);
    }

    public function getPositions(){
      $page_title ='Workforce Planning Dashboard';
      $page_header = '<span class="arca-font">HOD</span> Dashboard';
      $resort= $this->globalUser;
      $year = date('Y');
      $resort_id =$resort->resort_id;
      $id = $this->globalUser->id;
      $emp_details = Employee::where('Admin_Parent_id',$id)->get();
      // WFP audit L5: a login with no employee record (master admin) or no department was an "Undefined array key 0" 500.
      $department_details = $emp_details->isNotEmpty() ? ResortDepartment::where('id',$emp_details[0]->Dept_id)->get() : collect();
      if ($department_details->isEmpty()) {
          return view('resorts.Positions.index', ['vacant_positions' => collect()]);
      }
      $Dept_id = $department_details[0]->id;
      // dd($Dept_id);
      $vacant_positions = DB::table('resort_positions as p')
                ->leftJoin('position_monthly_data as pmd', 'p.id', '=', 'pmd.position_id')
                ->leftJoin('manning_responses as mr', function($join) use ($resort_id, $Dept_id, $year) {
                    $join->on('pmd.manning_response_id', '=', 'mr.id')
                    ->where('mr.year', '=', $year);
                })
                ->where('p.resort_id', '=', $resort_id)
                        ->where('p.dept_id', '=', $Dept_id)
                ->select(
                    'p.id',
                    'p.position_title',
                    DB::raw('COALESCE(MAX(pmd.vacantcount), 0) as vacantcount'),
                    DB::raw('COALESCE(MAX(pmd.headcount), 0) as headcount')
                )
                ->groupBy('p.id', 'p.position_title')
                ->get();

                // Attach employees to each vacant position — batch into ONE query
            // (was firing one query per position in a hot dashboard path).
            $vacantPositionIds = collect($vacant_positions)->pluck('id')->all();
            $employeesByVacantPosition = DB::table('employees as e')
                ->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                ->whereIn('e.position_id', $vacantPositionIds)
                ->get([
                    'e.position_id',
                    'ra.first_name',
                    'ra.last_name',
                    'e.Admin_Parent_id',
                    'e.rank',
                    'e.nationality',
                ])
                ->groupBy('position_id');

            foreach ($vacant_positions as $position) {
                $position->employees = $employeesByVacantPosition->get($position->id, collect())->values();
            }


        return view('resorts.Positions.index',compact('vacant_positions'));
    }

    public function hod_dashboard()
    {

        try {
                $page_title ='Workforce Planning Dashboard';
                $dashboardLabel = request('dashboard_label', 'HOD');
                $page_header = '<span class="arca-font">'.$dashboardLabel.'</span> Dashboard';
                $resort= Auth::guard('resort-admin')->user();
                $resort_id =$resort->resort_id;
                $id = Auth::guard('resort-admin')->user()->id;
                $position_id = $resort->GetEmployee->Position_id;
                $Dept_id = $resort->GetEmployee->Dept_id;
                $emp_details = Employee::where('Admin_Parent_id',$id)->get();
                $department_details = ResortDepartment::where('id',$emp_details[0]->Dept_id)->get();
                // dd($department_details);
                // Initial page load renders the Permanent tab (the manning
                // grid's default-checked radio) — exclude Casual/Intern-only
                // positions here so they don't leak into the Permanent grid
                // on first load, before any tab switch calls
                // manning.responses.getPositionsByCategory.
                $positions = ResortPosition::where('status','active')->where('dept_id',$emp_details[0]->Dept_id)->whereNull('employee_category')->get();
                // dd($positions);
                $resort_divisions_count = ResortDivision::where('status','active')->where('resort_id',$resort_id)->count();
                $resort_departments_count = ResortDepartment::where('status','active')->where('resort_id',$resort_id)->count();
                $resort_positions_count = ResortPosition::where('status','active')->where('dept_id',$emp_details[0]->Dept_id)->whereNull('employee_category')->count();

                $total_emp = ResortAdmin::where('resort_id', $resort_id)->count();

                $ManningPendingRequestCount =  ResortsParentNotifications::where('resort_id', $resort_id)
                                            ->where('status','Active')
                                            ->orderBy('created_at', 'desc')
                                            ->first();

                if($ManningPendingRequestCount )
                {
                    $HODpendingResponse = ResortsChildNotifications::where("Parent_msg_id", $ManningPendingRequestCount->message_id)->where('Department_id',$Dept_id)->where("response","No")->orderBy('created_at', 'desc')->count();

                    $getNotifications =  ResortsParentNotifications::join('resort_admins as t1', 't1.id', '=', 'resorts_parent_notifications.user_id')
                        ->leftJoin('employees as t2', 't2.Admin_Parent_id', '=', 't1.id')
                        ->leftJoin('resort_departments as t3', 't3.id', '=', 't2.Dept_id')
                        ->join('resorts_child_notifications as t4', 't4.Parent_msg_id', '=', 'resorts_parent_notifications.message_id')
                        ->leftJoin('hr_reminder_request_mannings as t5', 't5.message_id', '=', 'resorts_parent_notifications.message_id')
                        ->where('t4.Parent_msg_id', $ManningPendingRequestCount->message_id)
                        ->where('t4.response', "No")
                        ->where('t4.Department_id', $Dept_id)
                        ->orderByRaw('COALESCE(t5.id, 0) DESC')
                        ->first([
                            't3.name as DepartmentName',
                            't1.first_name',
                            't1.middle_name',
                            't1.last_name',
                            't1.id as loginid',
                            't1.resort_id',
                            't5.reminder_message_subject',
                            'resorts_parent_notifications.message_subject',
                            'resorts_parent_notifications.message_id'
                        ]);

                // BudgetStatus

            }
            else
            {
                $getNotifications = collect();
                $getNotifications = collect();
                $HODpendingResponse = 0;
            }
            $BudgetStatus = BudgetStatus::whereIn('status', ['Genrated', 'Approved', 'Pending'])
            ->where('resort_id', $resort_id)
            ->where('Department_id', $Dept_id)
            // Excludes a Budget_id only when its CURRENT (latest) status is
            // Rejected — not merely "was ever rejected" — otherwise a
            // budget that was rejected and later regenerated/approved
            // would stay excluded forever. Same "latest row per Budget_id"
            // pattern as $BudgetRejactedStatus below.
            ->whereNotIn('Budget_id', function($query) use ($resort_id, $Dept_id) {
                $query->select('bs.Budget_id')
                    ->from('budget_statuses as bs')
                    ->where('bs.status', 'Rejected')
                    ->where('bs.resort_id', $resort_id)
                    ->where('bs.Department_id', $Dept_id)
                    ->whereRaw('bs.id = (SELECT MAX(bs2.id) FROM budget_statuses bs2 WHERE bs2.Budget_id = bs.Budget_id AND bs2.resort_id = ? AND bs2.Department_id = ?)', [$resort_id, $Dept_id]);
            })
            // WP5 — was groupBy('message_id'): Permanent/Casual/Intern share
            // one message_id for the same manning request, so this
            // collapsed all three categories' timelines into one row.
            // Budget_id (= manning_responses.id) is unique per category.
            ->groupBy('Budget_id')
            ->get()
            ->toArray();
            // Show a Revise prompt only when the LATEST budget_status for
            // the message is "Rejected". Was missing both the status filter
            // and the latest-row constraint, so once GM later approved the
            // budget (a newer Approved row), the older Rejected row still
            // came back and the Revise button stayed enabled.
            //
            // WP5 — the "latest row" check and the join back to
            // resorts_parent_notifications both used to key on message_id.
            // Two bugs from that: (1) Permanent/Casual/Intern share one
            // message_id for the same request, so a newer row for one
            // category (e.g. Casual approved) could suppress a genuinely
            // Rejected row for a different category (e.g. Permanent) —
            // fixed by keying the "latest" subquery on Budget_id instead,
            // which is unique per category. (2) ReviseBudget()/SendToFinance()
            // used to write a bogus literal (e.g. "5") into
            // budget_statuses.message_id instead of the real one, which
            // made the join to resorts_parent_notifications return 0 rows
            // — fixed at the write side (see ResortAllNotificationController),
            // this query is unchanged there since it was already correct
            // once fed real data. t6.employment_type is now selected so the
            // Revise popup can preselect the actual category that was
            // rejected, instead of always defaulting to Permanent.
            $BudgetRejactedStatus  =  ResortsParentNotifications::join('resort_admins as t1', 't1.id', '=', 'resorts_parent_notifications.user_id')
            ->join('employees as t2', 't2.Admin_Parent_id', '=', 't1.id')
            ->leftJoin('resort_departments as t3', 't3.id', '=', 't2.Dept_id')
            ->join('resorts_child_notifications as t4', 't4.Parent_msg_id', '=', 'resorts_parent_notifications.message_id')
            ->join('budget_statuses as t5', 't5.message_id', '=', 'resorts_parent_notifications.message_id')
            ->join('manning_responses as t6', 't6.id', '=', 't5.Budget_id')
            ->where('t5.resort_id', $resort_id)
            ->where('t5.Department_id', $Dept_id)
            ->where('t5.status', 'Rejected')
            ->whereRaw('t5.id = (SELECT MAX(bs2.id) FROM budget_statuses bs2 WHERE bs2.Budget_id = t5.Budget_id AND bs2.resort_id = ? AND bs2.Department_id = ?)', [$resort_id, $Dept_id])
            ->where('t4.response', "Yes")
            ->orderBy('t5.id',  'desc')
            // WP5 — was ->first(), so a dept with more than one category
            // rejected at once (e.g. Permanent AND Casual sent back
            // together) only ever showed the latest one on the Requests
            // card; the other sat invisible until the visible one was
            // resolved. The "latest per Budget_id" rule above already
            // scopes correctly per category, so ->get() returns exactly
            // one row per still-rejected category.
            ->get([
                't3.name as DepartmentName',
                't1.first_name',
                't1.middle_name',
                't1.last_name',
                't1.created_by as loginid',
                't5.resort_id',
                't5.OtherComments as reminder_message_subject',
                'resorts_parent_notifications.message_id',
                't5.Budget_id',
                't6.year',
                't6.employment_type',
            ]);


            // All counts/lists on this dashboard should reflect the CURRENT
            // actually-working population: Active status only, and not past
            // their last_working_day. Previously every Employee row in the
            // dept counted — so onboarding-not-joined, terminated, and
            // transferred-out folks inflated the total + the per-position
            // strips. e.g. F&B dashboard showed 9 but the real list returned 7.
            $today = \Carbon\Carbon::today()->toDateString();
            $activeScope = function ($q) use ($today) {
                $q->where('status', 'Active')
                  ->where(function ($qq) use ($today) {
                      $qq->whereNull('last_working_day')
                         ->orWhereDate('last_working_day', '>', $today);
                  });
            };

            $totalemployees = Employee::where('resort_id', $resort->resort_id)
                ->where('dept_id', $Dept_id)
                ->tap($activeScope)
                ->count();

            // The avatar strip next to Total Employees was filtering by
            // position_id = $position_id (the HOD's OWN position), so only
            // employees with the same job title as the HOD rendered —
            // which is usually just the HOD themselves. Scope by DEPT
            // instead so the strip mirrors the count above it.
            $employees = Employee::with('resortAdmin')
                ->where('resort_id', $resort->resort_id)
                ->where('dept_id', $Dept_id)
                ->tap($activeScope)
                ->limit(6)
                ->get();

            $leftemp=[];

            foreach($employees as $emp)
            {
                $leftemp[] = $emp->id;
            }

            // Overflow count: dept members beyond the 6 shown as avatars.
            $LeftemployeesCount = Employee::where('resort_id', $resort->resort_id)
                ->where('dept_id', $Dept_id)
                ->whereNotIn('id', $leftemp)
                ->tap($activeScope)
                ->count();

            // Batch fetch the first employee for every position in ONE query —
            // was firing N positions × 12 months = up to 120 identical queries
            // (the inner loop didn't even vary the WHERE by month).
            $positionIds = collect($positions)->pluck('id')->all();
            $employeesByPosition = Employee::with('resortAdmin')
                ->whereIn('position_id', $positionIds)
                ->where('dept_id', $Dept_id)
                ->where('resort_id', $resort->resort_id)
                ->where('rank', '=', 'others')
                ->whereNotIn('id', $leftemp)
                ->tap($activeScope)
                ->get()
                ->groupBy('position_id');

            $positionsWithEmployees = [];
            foreach ($positions as $pos) {
                $employee = optional($employeesByPosition->get($pos->id))->first();
                // Same employee object referenced for every month — preserves
                // the original view contract while saving 11 redundant lookups.
                $positionsWithEmployees[$pos->id] = array_fill(1, 12, $employee);
            }

            $currentYear = date('Y');
            $nextYear = $currentYear + 1;

            // CASE WHEN inside MAX — see GetYearBasePositions for context;
            // the previous LEFT JOIN-only filter didn't restrict which pmd
            // rows fed the aggregate, so vacant/head counts were the same
            // regardless of the selected year.
            $vacant_positions = DB::table('resort_positions as p')
                ->leftJoin('position_monthly_data as pmd', 'p.id', '=', 'pmd.position_id')
                ->leftJoin('manning_responses as mr', function ($join) use ($resort, $Dept_id) {
                    $join->on('pmd.manning_response_id', '=', 'mr.id')
                        ->where('mr.resort_id', '=', $resort->resort_id)
                        ->where('mr.dept_id', '=', $Dept_id);
                })
                ->where('p.resort_id', '=', $resort->resort_id)
                ->where('p.dept_id', '=', $Dept_id)
                // WP6(D6) — sibling of GetYearBasePositions() (initial page
                // load vs its AJAX refresh render the same table); same fix.
                ->whereNull('p.employee_category')
                ->select('p.id', 'p.position_title')
                ->selectRaw('COALESCE(MAX(CASE WHEN mr.year = ? THEN pmd.headcount END), 0) as headcount', [$currentYear])
                ->groupBy('p.id', 'p.position_title')
                ->get();


            // Attach employees to each vacant position — batch into ONE query
            // (was firing one query per position in a hot dashboard path).
            //
            // Filter to the CURRENT actually-working population: matching
            // resort + dept, status Active, and last_working_day either null
            // or still in the future. Without these guards a transferred /
            // resigned employee kept appearing under their old position and
            // the vacant count was always 0.
            $today = \Carbon\Carbon::today()->toDateString();
            $vacantPositionIds = collect($vacant_positions)->pluck('id')->all();
            $employeesByVacantPosition = DB::table('employees as e')
                ->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                ->whereIn('e.position_id', $vacantPositionIds)
                ->where('e.resort_id', $resort->resort_id)
                ->where('e.Dept_id', $Dept_id)
                ->where('e.status', 'Active')
                ->where(function ($q) use ($today) {
                    $q->whereNull('e.last_working_day')
                      ->orWhereDate('e.last_working_day', '>', $today);
                })
                ->get([
                    'e.position_id',
                    'ra.first_name',
                    'ra.last_name',
                    'e.Admin_Parent_id',
                    'e.rank',
                    'e.nationality',
                ])
                ->groupBy('position_id');

            // Real-time vacant count = headcount − currently-active filled.
            // Mirrors the manning math the scheduler eventually catches up to,
            // but doesn't depend on it — so a transfer applied today (or an
            // employee whose LWD just passed) reflects in the count instantly.
            foreach ($vacant_positions as $position) {
                $position->employees = $employeesByVacantPosition->get($position->id, collect())->values();
                $filled = $position->employees->count();
                $head   = (int) $position->headcount;
                $position->filledcount = $filled;
                $position->vacantcount = max(0, $head - $filled);
            }
            return view('resorts.workforce_planning.hoddashboard',compact('page_header','totalemployees','BudgetRejactedStatus','BudgetStatus','getNotifications','employees','LeftemployeesCount','HODpendingResponse','ManningPendingRequestCount','resort_id','resort_divisions_count','resort_departments_count','resort_positions_count','total_emp','positions','department_details','positionsWithEmployees','nextYear','Dept_id','vacant_positions'));
        }
        catch( \Exception $e ) {
            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
        }
    }

    public function excom_dashboard()
    {
        request()->merge(['dashboard_label' => 'XCOM']);
        return $this->hod_dashboard();
    }

    public function GetYearBasePositions(Request $request)
    {
        try
        {
            // Never trust the resort id from the request body — it's an
            // easy cross-tenant lever (POST any other resort's id, get its
            // positions/headcount/employee names back). Always use the
            // authenticated resort-admin's own resort_id.
            $ResortId = $this->globalUser->resort_id;
            $Position_id = $request->Position_id;
            $Dept_id = $request->Dept_id;
            $year = (int) $request->year;
            $scopedDeptIds = $this->budgetDeptScope(); // WFP audit M2: own department only for heads
            if (is_array($scopedDeptIds) && !in_array((int) $Dept_id, $scopedDeptIds, true)) {
                return response()->json(['success' => false, 'message' => 'You do not have access to this department.'], 403);
            }

            // Use CASE WHEN inside the MAX so the headcount / vacantcount only
            // aggregate position_monthly_data rows belonging to manning
            // responses of the selected year. Previously the MAX ran over
            // ALL pmd rows regardless of mr.year — so changing the dropdown
            // had no visible effect on the numbers.
            $vacant_positions = DB::table('resort_positions as p')
                ->leftJoin('position_monthly_data as pmd', 'p.id', '=', 'pmd.position_id')
                ->leftJoin('manning_responses as mr', function ($join) use ($ResortId, $Dept_id) {
                    $join->on('pmd.manning_response_id', '=', 'mr.id')
                        ->where('mr.resort_id', '=', $ResortId)
                        ->where('mr.dept_id', '=', $Dept_id);
                })
                ->where('p.resort_id', '=', $ResortId)
                ->where('p.dept_id', '=', $Dept_id)
                // WP6(D6) — this widget has no category selector at all;
                // without this a Casual/Intern position (e.g. Kitchen
                // Helper, Waiter Intern) showed up blended in here
                // regardless of year, since it never had a manning_response
                // row scoped to a category in the first place. Permanent
                // only, matching "Permanent views show only Permanent".
                ->whereNull('p.employee_category')
                ->select('p.id', 'p.position_title')
                ->selectRaw('COALESCE(MAX(CASE WHEN mr.year = ? THEN pmd.headcount END), 0) as headcount', [$year])
                ->groupBy('p.id', 'p.position_title')
                ->get();

            // Attach employees — current actually-working population only.
            // Without the resort/dept/status/last_working_day guards, stale
            // employees (transferred out, resigned past LWD) inflated the
            // filled count and the vacancy showed 0 even when the seat was
            // genuinely open.
            $today = \Carbon\Carbon::today()->toDateString();
            $vacantPositionIds = collect($vacant_positions)->pluck('id')->all();
            $employeesByVacantPosition = DB::table('employees as e')
                ->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                ->whereIn('e.position_id', $vacantPositionIds)
                ->where('e.resort_id', $ResortId)
                ->where('e.Dept_id', $Dept_id)
                ->where('e.status', 'Active')
                ->where(function ($q) use ($today) {
                    $q->whereNull('e.last_working_day')
                      ->orWhereDate('e.last_working_day', '>', $today);
                })
                ->get([
                    'e.position_id',
                    'ra.first_name',
                    'ra.last_name',
                    'e.Admin_Parent_id',
                    'e.rank',
                    'e.nationality',
                ])
                ->groupBy('position_id');

            // Real-time vacant count from headcount − actually-filled.
            foreach ($vacant_positions as $position) {
                $position->employees = $employeesByVacantPosition->get($position->id, collect())->values();
                $filled = $position->employees->count();
                $head   = (int) $position->headcount;
                $position->filledcount = $filled;
                $position->vacantcount = max(0, $head - $filled);
            }
            $html =  view('resorts.renderfiles.DepartmentWisePositions',compact('vacant_positions'))->render();
            $response['success'] = true;
            $response['html'] = $html;

            $response['msg'] ="Fetched Successfully";

        }
        catch(\Exception $e)
        {
            \Log::emergency( "File: ".$e->getFile() );
            \Log::emergency( "Line: ".$e->getLine() );
            \Log::emergency( "Message: ".$e->getMessage() );

            $response['success'] = false;
            $response['msg'] = $e->getMessage();
        }
        return response()->json($response);
    }

    public function PendingDeartment()
    {
        $resort_id= $this->globalUser->resort_id;
        try
        {
            $ManningPendingRequestCount = ResortsParentNotifications::where('resort_id',$resort_id)->orderBy('created_at', 'desc')->first();
            $PendingDepartmentResoponse='';
            if($ManningPendingRequestCount != null)
            {
                $scopedDeptIds = $this->budgetDeptScope(); // WFP audit M2: own department only for heads
                $HODpendingResponse = ResortsChildNotifications::where("Parent_msg_id", $ManningPendingRequestCount->message_id)->where("response","No")
                    ->when(is_array($scopedDeptIds), fn ($q) => $q->whereIn('Department_id', $scopedDeptIds))
                    ->groupBy('Department_id')->orderBy('created_at', 'desc')->get();
                $iteration =1;
                if($HODpendingResponse->isNotEmpty())
                {
                    foreach($HODpendingResponse as $Dep)
                    {
                        $PendingDepartmentResoponse.= '<tr><td><p colspan="2">'.$iteration.'</td><td>'.$Dep->department->name.'</td></p></tr>';
                        $iteration ++;
                    }
                }
                else
                {
                    $PendingDepartmentResoponse= '<tr><td colspan="2" style="text-align: center;"> No Record Found..!</td></tr>';
                }

            }
            else
            {
                $PendingDepartmentResoponse= '<tr><td colspan="2" style="text-align: center;">No Record Found..!</td></tr>';
            }
            $response['success'] = true;
            $response['PendingDepartmentResoponse'] = $PendingDepartmentResoponse;
            $response['msg'] ="Fetched Successfully";
        }
        catch(\Exception $e)
        {
            \Log::emergency( "File: ".$e->getFile() );
            \Log::emergency( "Line: ".$e->getLine() );
            \Log::emergency( "Message: ".$e->getMessage() );

            $response['success'] = false;
            $response['msg'] = $e->getMessage();

        }
        return response()->json($response);

    }

    // public function ManningBudgetMonthWise(Request $request)
    // {


    //         $ManningBudgetmonthYearWise = explode("-",$request->ManningBudgetmonthYearWise);
    //         $month = array_key_exists(0,$ManningBudgetmonthYearWise)?$ManningBudgetmonthYearWise[0]:null;
    //         $year = array_key_exists(1,$ManningBudgetmonthYearWise)?$ManningBudgetmonthYearWise[1]:null;
    //         $message_id ='';

    //         $resort_departments = ResortDepartment::where('status', 'active')
    //         ->where('resort_id', $this->globalUser->resort_id)
    //         ->get();

    //         $departmenet_total=array();


    //         foreach ($resort_departments as $d) {
    //             $ManningResponse = ManningResponse::where("year", $year)
    //                 ->where("dept_id", $d->id)
    //                 ->where("resort_id", $this->globalUser->resort_id)
    //                 ->first();

    //             if ($ManningResponse)
    //             {
    //                 $monthWiseBudget = PositionMonthlyData::where("manning_response_id", $ManningResponse->id)
    //                 ->where("month", $month)
    //                 ->get();
    //                 $monthWiseBudgetVancatCount = PositionMonthlyData::where("manning_response_id", $ManningResponse->id)
    //                     ->select(
    //                         'position_monthly_data.*',
    //                         DB::raw('COALESCE(MAX(vacantcount), 0) as vacantcount'),
    //                     DB::raw('COALESCE(MAX(headcount), 0) as headcount')
    //                     )
    //                 ->where("month", $month)
    //                 ->first();
    //                 $old_emp_b_sum=0;
    //                 $new_emp_vacant =0;
    //                 $total_VacantS_sum=0;

    //                 foreach ($monthWiseBudget as $position)
    //                 {
    //                     if($position->headcount !=  0 )
    //                     {
    //                         $employee   = DB::table('employees as e') // Assuming you have an employees table
    //                         ->leftJoin('resort_admins as ra','ra.id','=','e.Admin_Parent_id')
    //                         ->where('position_id', $position->position_id)
    //                         ->get(['ra.first_name','e.Dept_id','e.basic_salary','e.resort_id','e.id as Empid','ra.first_name', 'ra.last_name','e.Admin_Parent_id','e.rank','e.Dept_id','e.nationality','e.basic_salary']); // Adjust according to your employee table fields
    //                         $salary=0;
    //                         foreach($employee  as $e)
    //                         {

    //                             if($position->vacantcount)
    //                             {
    //                                 $maxVacantCount=0;

    //                                 for($i=0; $i < $monthWiseBudgetVancatCount->vacantcount; $i++)
    //                                 {

    //                                      if ($monthWiseBudgetVancatCount->vacantcount> $maxVacantCount)
    //                                      {
    //                                         $vacantDifference = $monthWiseBudgetVancatCount->vacantcount - $maxVacantCount;
    //                                         $vacant = Common::CheckVacantBudgetCost($vacantDifference);
    //                                         $new_emp_vacant = $vacant['total_cost'];
    //                                         $maxVacantCount =  $monthWiseBudgetVancatCount->vacantcount;
    //                                     }
    //                                 }
    //                                 $total_VacantS_sum += $new_emp_vacant;

    //                                 $position->vacant = $new_emp_vacant ;
    //                             }

    //                             $checkBudetSalary = DB::table('store_manning_response_parents as t1') // Assuming you have an employees table
    //                             ->leftJoin('store_manning_response_children as t2','t1.id','=','t2.Parent_SMRP_id')
    //                             ->where('t1.Resort_id',  $this->globalUser->resort_id)
    //                             ->where('t1.Budget_id', $ManningResponse->id)
    //                             ->where('t1.Department_id', $e->Dept_id)
    //                             ->where('t2.Emp_id', $e->Empid )
    //                             ->first(['t2.Current_Basic_salary','t2.Proposed_Basic_salary']);
    //                                 // Adjust according to your employee table fields

    //                             $position->emp_id = $e->Empid;
    //                             $position->first_name = $e->first_name;

    //                             $salary = ( isset($checkBudetSalary) &&  $checkBudetSalary->Proposed_Basic_salary > 0) ? $checkBudetSalary->Proposed_Basic_salary:  $e->basic_salary;

    //                             $position->budgetSum =  Common::CheckemployeeBudgetCost($e->nationality, $this->globalUser->resort_id, $salary );
    //                             $old_emp_b_sum +=  Common::CheckemployeeBudgetCost($e->nationality, $this->globalUser->resort_id, $salary );
    //                         }


    //                         $position->salary = $salary;
    //                         $monthWiseBudgetArray = $monthWiseBudget->map(function ($budget) use ($d,$ManningResponse) {
    //                             $budget['dept_id'] = $d->id;
    //                             return $budget;
    //                         })->toArray();
    //                         $d->monthWiseBudget = $monthWiseBudgetArray;
    //                         $BudgetStatus = BudgetStatus::where("Department_id",$d->id)->where("Budget_id",$ManningResponse->id)->latest()->first();

    //                         $d->BudgetStatus = isset($BudgetStatus) ? $BudgetStatus->comments : 'Pending from the HOD';
    //                         $d->BudgetPageLink =1;
    //                         $d->Message_id = isset($BudgetStatus) ? $BudgetStatus->message_id : '';


    //                     }
    //                     else
    //                     {

    //                     }
    //                     $departmenet_total[$d->division_id]= ceil($total_VacantS_sum);
    //                     $d->OldEmployeesBudgetValue =   ceil($total_VacantS_sum );
    //                 }


    //             }
    //             else
    //             {
    //                 $d->BudgetStatus = 'No Record found..!';
    //                 $d->BudgetPageLink =0;
    //                 $d->Message_id ='';
    //             }


    //         }

    //         $resort_divisions = ResortDivision::where('status','active')->where('resort_id',$this->globalUser->resort_id)->get();


    //         $currency =  $this->currencylogo;
    //         $html =  view('resorts.renderfiles.MonthWiseManningBudget',compact('year','currency',
    //                     'resort_divisions','resort_departments','departmenet_total'))->render();
    //         $response['success'] = true;
    //         $response['TotalBudget'] =  "<img class='currency-budget-icon h-18' src=".$currency."  >". number_format(15000,2);
    //         $response['html'] = $html;
    //         $response['msg'] ="Fetched Successfully";
    //      try{}
    //     catch(\Exception $e)
    //     {
    //         \Log::emergency( "File: ".$e->getFile() );
    //         \Log::emergency( "Line: ".$e->getLine() );
    //         \Log::emergency( "Message: ".$e->getMessage() );

    //         $response['success'] = false;
    //         $response['msg'] = $e->getMessage();
    //     }
    //     return response()->json($response);
    // }
    public function  ManningBudgetMonthWise (Request $request)
    {

             $rank = config('settings.Position_Rank');
        $current_rank = $this->resort->getEmployee->rank ?? null;
        $available_rank = $rank[$current_rank] ?? '';
            $ManningBudgetmonthYearWise = explode("-",$request->ManningBudgetmonthYearWise);
            $month = array_key_exists(0,$ManningBudgetmonthYearWise)? (string) (int) $ManningBudgetmonthYearWise[0]:null;
            $year = array_key_exists(1,$ManningBudgetmonthYearWise)?$ManningBudgetmonthYearWise[1]:null;
            $message_id ='';
            // WFP audit M2 (rule 5): HODs/ExComs see their own department's budget only.
            $scopedDeptIds = $this->budgetDeptScope();
            $resort_departments = ResortDepartment::where('status', 'active')->where('resort_id', $this->globalUser->resort_id)
                ->when(is_array($scopedDeptIds), fn ($q) => $q->whereIn('id', $scopedDeptIds))->get();
            $departmenet_total=array();


            $departmenet_OldEmptotal=array();
            foreach ($resort_departments as $d)
            {
                $ManningResponse = ManningResponse::where("year", $year) ->where("dept_id", $d->id)->where("resort_id", $this->globalUser->resort_id)->first();

                $dept_id = $d->id;
                if ($ManningResponse)
                {
                    $monthWiseBudget = PositionMonthlyData::where("manning_response_id", $ManningResponse->id)->where("month", $month)->get();

                     $getPositions = DB::table('resort_positions as p')
                                        ->leftJoin('employees as e', 'p.id', '=', 'e.Position_id')
                                        ->leftJoin('position_monthly_data as pmd', 'p.id', '=', 'pmd.position_id')
                                        ->leftJoin('manning_responses as mr', function($join) use ( $dept_id, $year, $month) {
                                            $join->on('pmd.manning_response_id', '=', 'mr.id')
                                                ->where('mr.year', '=', $year);
                                        })
                                        ->leftJoin('budget_statuses as bs', function($join) {
                                            $join->on('mr.id', '=', 'bs.Budget_id')
                                                ->whereRaw('bs.id = (SELECT MAX(id) FROM budget_statuses WHERE Budget_id = mr.id)');
                                        })
                                        ->where('p.resort_id', '=',  $this->globalUser->resort_id)
                                        ->where('p.dept_id', '=', $dept_id)
                                        ->select(
                                            'p.dept_id',
                                            'p.id as Position_id',
                                            'mr.id as Budget_id',
                                            'p.position_title',
                                            'p.dept_id',
                                            'pmd.month',
                                            DB::raw('COALESCE(MAX(pmd.vacantcount), 0) as vacantcount'),
                                            DB::raw('COALESCE(MAX(pmd.headcount), 0) as headcount'),
                                            'bs.id as budget_status_id',
                                            'bs.status as budget_status',

                                        )
                                        ->where('bs.status',"!=", "Rejected")
                                        ->orderBy('bs.id', 'desc')
                                        ->groupBy('p.id', 'p.position_title', 'mr.id', 'p.dept_id', 'bs.id', 'bs.status')
                                        ->havingRaw('COUNT(e.id) > 0')
                                        ->get();

                    if($getPositions->isNotEmpty())
                    {

                            $totalMothwiseOldEmployeecost = 0;
                            $totalVacantCostMontwise = [];
                            // GROUND TRUTH for this department: sum of
                            // basic_salary across every active employee
                            // whose Dept_id matches. The position-driven
                            // loop below misses employees whose position
                            // isn't in the manning_response (e.g.
                            // Payroll Supervisor was sitting on resort 26
                            // HR's payroll for $800/mo but the manning
                            // form never listed that position, so the
                            // dashboard showed $7,750 while Compare Budget
                            // correctly showed $8,550). We overwrite the
                            // position-loop accumulator with this true
                            // sum after the loop completes — Compare
                            // Budget uses the same logic so the two pages
                            // will agree.
                            $trueDeptSalarySum = (float) Employee::where('resort_id', $this->globalUser->resort_id)
                                ->where('Dept_id', $d->id)
                                ->whereIn('status', ['Active', 'Probationary'])
                                ->whereNotNull('basic_salary')
                                ->sum('basic_salary');
                            foreach ($getPositions as $position)
                            {
                                $employees = DB::table('employees as e')
                                        ->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                                        ->where('position_id', $position->Position_id)
                                        ->where('Dept_id', $position->dept_id)
                                        ->get([
                                            'e.resort_id',
                                            'e.id as Empid',
                                            'ra.first_name',
                                            'ra.last_name',
                                            'e.Position_id',
                                            'e.Admin_Parent_id',
                                            'e.rank',
                                            'e.Dept_id',
                                            'e.nationality',
                                            'e.basic_salary',
                                            'e.incremented_date',
                                            DB::raw('0 as Proposed_Basic_salary')

                                        ]);


                                if ($employees->isNotEmpty() && $position->Budget_id != "")
                                {
                                    $sumofVacantCost = [];
                                    $VacantSum = 0;

                                    foreach ($employees as $emp)
                                    {

                                        $vacant_positions = DB::table('store_manning_response_parents as t1')
                                                                ->join("store_manning_response_children as t2", "t2.Parent_SMRP_id", "=", "t1.id")
                                                                ->join('employees as t3', 't3.id', "=", "t2.Emp_id")
                                                                ->join('resort_positions as t4', 't4.id', "=", "t3.Position_id")
                                                                ->leftJoin('position_monthly_data as pmd', 't4.id', '=', 'pmd.position_id')
                                                                ->leftJoin('manning_responses as mr', function($join) use ( $year) {
                                                                    $join->on('pmd.manning_response_id', '=', 'mr.id');
                                                                        // ->where('mr.year', '=', $year);
                                                                })
                                                                ->where('t1.resort_id', '=',  $this->globalUser->resort_id)
                                                                ->where('t1.Department_id', '=',  $position->dept_id)
                                                                ->where('t3.Position_id', '=',  $emp->Position_id)
                                                                ->where('t2.Emp_id', '=',  $emp->Empid)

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
                                                                    't2.Months',
                                                                    'pmd.month',
                                                                    't2.Proposed_Basic_salary',
                                                                    DB::raw('COALESCE(MAX(pmd.vacantcount), 0) as vacantcount'),
                                                                    DB::raw('COALESCE(MAX(pmd.headcount), 0) as headcount')
                                                                )
                                                                ->groupBy('t4.id', 't4.position_title')
                                                                ->first();
                                                                $emp->Proposed_Basic_salary  =   $vacant_positions->Proposed_Basic_salary ?? $emp->basic_salary;
                                                                $emp->vacantData = $vacant_positions;
                                                                    // dd($vacant_positions);
                                        if($vacant_positions)
                                        {
                                            $lastIncrementMonth = date("m",strtotime($emp->incremented_date));
                                            $basicSalary = $vacant_positions->basic_salary;
                                            $proposedSalary = $vacant_positions->Proposed_Basic_salary > 0 ? $vacant_positions->Proposed_Basic_salary : $basicSalary;
                                            $monthlySalary = ( $month  < $lastIncrementMonth) ? $basicSalary : $proposedSalary;



                                            $totalMothwiseOldEmployeecost+= (float)    Common::CheckemployeeBudgetCost($emp->nationality, $emp->resort_id, $monthlySalary);
                                        }
                                    }
                                }

                                if($position->vacantcount > 0)
                                {

                                    $maxVacantCount = 0;
                                    for($i=1; $i < 12; $i++)
                                    {

                                         $monthlyData = DB::table('position_monthly_data')
                                                    ->where('position_id', $position->Position_id)
                                                    ->where('month', $i)
                                                    ->where('manning_response_id', $position->Budget_id)
                                                    ->first();
                                                $vacantcount = $monthlyData->vacantcount ?? 0;
                                                if ($vacantcount > $maxVacantCount)
                                                {
                                                    $vacantDifference = $vacantcount - $maxVacantCount;

                                                    $vacant = Common::CheckVacantBudgetCost($vacantDifference);

                                                    $totalVacantCostMontwise[$i][] =  [number_format($vacant['total_cost'],2)];


                                                    $maxVacantCount =  $vacantcount;
                                                }
                                                else
                                                {

                                                    $totalVacantCostMontwise[$i][] =  [$i=>number_format(0.00,2)];
                                                }
                                    }

                                    $totalVacantCostMontwise[] =  $VacantSum;
                                    $position->vacant =  $VacantSum ;
                                }
                                else
                                {
                                    $position->vacant = 0;
                                }
                            }
                            $sum = 0;


                            if(array_key_exists($month, $totalVacantCostMontwise))
                            {
                               if($totalVacantCostMontwise[$month]!=0)
                                {
                                    foreach ($totalVacantCostMontwise[$month] as $subArray)
                                    {
                                        foreach ($subArray as $value)
                                        {
                                            $sum += (float) str_replace(',', '', $value);
                                        }
                                    }
                                }
                                else
                                {
                                    $sum = 0;
                                }

                            }
                            else
                            {
                                $sum = 0;
                            }
                            $BudgetStatus = BudgetStatus::where("Department_id",$d->id)->where("Budget_id",$ManningResponse->id)->latest()->first();
                            $d->BudgetStatus = isset($BudgetStatus) ? $BudgetStatus->comments : 'Pending from the HOD';

                            $d->BudgetPageLink =1;
                            $d->Message_id = isset($BudgetStatus) ? $BudgetStatus->message_id : '';

                            // Use the ground-truth department salary
                            // sum (computed above from employees table)
                            // instead of the position-loop value, which
                            // silently drops employees whose position
                            // isn't in the manning_response. The +$sum
                            // term still adds the vacant-position cost
                            // so the dashboard reflects the FULL budget
                            // commitment (live payroll + planned hires).
                            $totalMothwiseOldEmployeecost = $trueDeptSalarySum;
                            // WFP audit M1: a division is the SUM of its departments (was: the last department won).
                            $departmenet_total[$d->division_id] = ($departmenet_total[$d->division_id] ?? 0) + ceil($totalMothwiseOldEmployeecost+$sum );
                            $d->OldEmployeesBudgetValue =   ceil( $totalMothwiseOldEmployeecost+$sum);


                                $monthWiseBudgetArray = $monthWiseBudget->map(function ($budget) use ($d,$ManningResponse)
                                        {
                                            $budget['dept_id'] = $d->id;
                                            return $budget;
                                        })->toArray();
                                    $d->monthWiseBudget = $monthWiseBudgetArray;

                            $d->monthWiseBudget = $monthWiseBudgetArray;
                        $d->getPositions = $getPositions;
                    }
                    else{
                        $budget = (object)collect();
                        $d->getPositions = (object)collect();

                    }
                }


            }


            $resort_divisions = ResortDivision::where('status','active')->where('resort_id',$this->globalUser->resort_id)->get();


            $currency =  $this->currencylogo;
            $html =  view('resorts.renderfiles.MonthWiseManningBudget',compact('year','currency',
                        'resort_divisions','resort_departments','departmenet_total','available_rank'))->render();
            $response['success'] = true;
            // WFP audit M1: the real total of the divisions shown (was a hard-coded 15,000 for everyone).
            $response['TotalBudget'] = str_replace(' ', '', Common::formatCurrency(array_sum($departmenet_total), 'USD'));
            $response['html'] = $html;
            $response['msg'] ="Fetched Successfully";


        return response()->json($response);

    }


    public function getUpdatedData()
    {
        $resort_id = $this->globalUser->resort_id;
        for ($i = 0; $i <= 5; $i++) {
            $nextDate[] = Carbon::now()->addDays($i)->toDateString();
        }

        for ($i = 5; $i >= 0; $i--) {
            $previousDate[] = Carbon::now()->subDay($i)->toDateString();
        }

        $newArray = array_merge($nextDate, $previousDate);

        // Query for occupancy data on previous, current, and next day
        $occupancies = Occuplany::where('resort_id', $resort_id)
            ->whereIn('occupancydate', $newArray)
            ->get(['id','occupancyinPer', 'occupancydate', 'occupancytotalRooms', 'occupancyOccupiedRooms']);
        return response()->json(['occupancies' => $occupancies]);
    }


    public function getAiInsights(Request $request)
    {
        try {
            $resort_id = $this->globalUser->resort_id;
            $months = $request->input('months', []);
            // /predict_staff_batch — single HTTP roundtrip for the whole
            // 12-month window. Was /predict_staff called 12 times in
            // parallel via curl_multi; the batched endpoint cuts HTTP
            // overhead by ~12× and gives the AI service a single point
            // to short-circuit / cache / fail.
            // From config, not env(): env() returns null once config is cached, and every call fell back to localhost.
            $aiBase   = rtrim((string) config('services.ai_service.url'), '/');
            $batchUrl = $aiBase . '/predict_staff_batch';
            $url      = $aiBase . '/predict_staff'; // legacy fallback if batch is 404 (older AI deploy)

            // Cache key per (resort, monthYear) so repeat dashboard loads
            // don't slam the external AI server. 30-min TTL — short enough
            // that newly-recorded occupancy changes still surface within
            // the work-day, long enough to avoid the synchronous-curl pile-up.
            $cacheTtl = 1800;
            $aiInsights = [];
            $missing = []; // months that need a fresh AI call.

            foreach ($months as $monthYear) {
                $monthYearParts = explode(' ', $monthYear);
                $month = date('m', strtotime($monthYearParts[0]));
                $year = $monthYearParts[1] ?? date('Y');

                // First try this year. For future months HR hasn't filled
                // occupancy data for yet, that returns NULL → cast to 0 →
                // AI gets occupancy=0 and predicts 0 staff. That used to
                // make the line chart drop to zero for everything past
                // "today" and HR thought the AI was broken.
                //
                // Fallback chain: same month, this year → same month,
                // last year → same month, two years ago. Seasonality at
                // a resort is the dominant signal for staffing demand;
                // last-year-same-month is a far better baseline than 0.
                $occupancy = null;
                foreach ([0, 1, 2] as $yearsBack) {
                    $lookupYear = (int) $year - $yearsBack;
                    $avg = Occuplany::where('resort_id', $resort_id)
                        ->whereYear('occupancydate', $lookupYear)
                        ->whereMonth('occupancydate', $month)
                        ->avg('occupancyinPer');
                    if ($avg !== null) {
                        $occupancy = (float) round($avg, 2);
                        break;
                    }
                }
                if ($occupancy === null) {
                    $occupancy = 0.0; // No history at all — accept the zero.
                }

                // v2: earlier entries hold predictions made from a 0-100 occupancy the model doesn't understand.
                $cacheKey = sprintf('ai_insights:v2:%d:%s:%.2f', $resort_id, $monthYear, $occupancy);
                $cached = \Cache::get($cacheKey);
                if ($cached !== null) {
                    // Backwards-compat: pre-reason caches stored a bare
                    // int. Newer caches store ['required' => N, 'reason' => '...'].
                    if (is_array($cached)) {
                        $required = (int) ($cached['required'] ?? 0);
                        $reason   = (string) ($cached['reason'] ?? '');
                    } else {
                        $required = (int) $cached;
                        $reason   = '';
                    }
                    $aiInsights[$monthYear] = [
                        'month'         => $monthYear,
                        'occupancyRate' => $occupancy,
                        'hiringData'    => $required,
                        'reason'        => $reason,
                    ];
                } else {
                    $missing[] = [
                        'monthYear' => $monthYear,
                        'month_name' => strtolower(substr($monthYear, 0, 3)),
                        'occupancy' => $occupancy,
                        'cacheKey'  => $cacheKey,
                    ];
                }
            }

            // ONE batched HTTP call for the whole month set. Was N
            // parallel calls via curl_multi — same wall-clock when the
            // service is healthy but 12× HTTP overhead, 12× connection
            // setup, 12× chances for a transient TLS failure.
            //
            // If the batched endpoint isn't available (older AI deploy
            // that hasn't been pulled yet), fall back to curl_multi so a
            // partial deploy doesn't break the dashboard.
            if (!empty($missing)) {
                $batchItems = array_map(fn($m) => [
                    'month'             => $m['month_name'],
                    'occupancy_percent' => $m['occupancy'] / 100, // the staffing model is trained on a 0-1 fraction
                ], $missing);

                $aiStarted = microtime(true);
                $ch = curl_init();
                curl_setopt_array($ch, [
                    CURLOPT_URL            => $batchUrl,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => json_encode(['items' => $batchItems]),
                    CURLOPT_HTTPHEADER     => ['X-Internal-Key: ' . config('services.wisdom_ai.internal_key'), 'Accept: application/json', 'Content-Type: application/json'],
                    CURLOPT_CONNECTTIMEOUT => 3,
                    // Tighter cap than per-call × N: the AI service does
                    // a pure-Python loop for each item, so the whole
                    // batch should finish in low single-digit seconds.
                    CURLOPT_TIMEOUT        => 15,
                ]);
                $body     = curl_exec($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $err      = curl_error($ch);
                curl_close($ch);
                // Deterministic staffing formula (no LLM); already cached per resort + month + occupancy above.
                Common::recordAiServiceUsage((int) $resort_id, 'predict_staff_batch', $aiStarted, $body && $httpCode >= 200 && $httpCode < 300);

                $batchOk = false;
                if ($body && $httpCode >= 200 && $httpCode < 300) {
                    $decoded = json_decode($body, true);
                    $preds   = is_array($decoded) ? ($decoded['predictions'] ?? null) : null;
                    if (is_array($preds) && count($preds) === count($missing)) {
                        $batchOk = true;
                        foreach ($missing as $i => $m) {
                            $required = (int) ($preds[$i]['required_staff'] ?? 0);
                            $reason   = (string) ($preds[$i]['reason'] ?? '');
                            // Cache as an array now (was a bare int) so
                            // the reason text survives the 30-min cache
                            // hit on the next page load.
                            \Cache::put($m['cacheKey'], [
                                'required' => $required,
                                'reason'   => $reason,
                            ], $cacheTtl);
                            $aiInsights[$m['monthYear']] = [
                                'month'         => $m['monthYear'],
                                'occupancyRate' => $m['occupancy'],
                                'hiringData'    => $required,
                                'reason'        => $reason,
                            ];
                        }
                    }
                }

                if (!$batchOk) {
                    \Log::warning("AI predict_staff_batch failed (http={$httpCode}, err='{$err}') — falling back to per-month calls");

                    $multi = curl_multi_init();
                    $handles = [];
                    foreach ($missing as $i => $m) {
                        $ch = curl_init();
                        curl_setopt_array($ch, [
                            CURLOPT_URL            => $url,
                            CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_POST           => true,
                            CURLOPT_POSTFIELDS     => json_encode([
                                'month'             => $m['month_name'],
                                'occupancy_percent' => $m['occupancy'] / 100, // 0-1, as above
                            ]),
                            CURLOPT_HTTPHEADER     => ['X-Internal-Key: ' . config('services.wisdom_ai.internal_key'), 'Accept: application/json', 'Content-Type: application/json'],
                            CURLOPT_CONNECTTIMEOUT => 3,
                            CURLOPT_TIMEOUT        => 8,
                        ]);
                        curl_multi_add_handle($multi, $ch);
                        $handles[$i] = $ch;
                    }

                    $running = null;
                    do {
                        curl_multi_exec($multi, $running);
                        if ($running) curl_multi_select($multi, 0.5);
                    } while ($running > 0);

                    foreach ($missing as $i => $m) {
                        $ch = $handles[$i];
                        $perBody = curl_multi_getcontent($ch);
                        $perErr  = curl_error($ch);
                        curl_multi_remove_handle($multi, $ch);
                        curl_close($ch);

                        $required = 0;
                        if (!$perErr && $perBody) {
                            $perDecoded = json_decode($perBody, true);
                            $required = (int) ($perDecoded['required_staff'] ?? 0);
                            \Cache::put($m['cacheKey'], $required, $cacheTtl);
                        } else {
                            \Log::warning('AI insights call failed for ' . $m['monthYear'] . ': ' . $perErr);
                        }

                        $aiInsights[$m['monthYear']] = [
                            'month'         => $m['monthYear'],
                            'occupancyRate' => $m['occupancy'],
                            'hiringData'    => $required,
                        ];
                    }
                    curl_multi_close($multi);
                }
            }

            // Preserve the requested month ordering when emitting the chart arrays.
            $occupancyRates = [];
            $hiringData     = [];
            $reasons        = [];
            foreach ($months as $monthYear) {
                $row = $aiInsights[$monthYear] ?? ['occupancyRate' => 0, 'hiringData' => 0, 'reason' => ''];
                $occupancyRates[] = $row['occupancyRate'];
                $hiringData[]     = $row['hiringData'];
                $reasons[]        = $row['reason'] ?? '';
            }

            return response()->json([
                'status'         => true,
                'message'        => 'AI Insights fetched successfully',
                'occupancyRates' => $occupancyRates,
                'hiringData'     => $hiringData,
                // Parallel array — reasons[i] explains the staffing
                // recommendation for months[i]. Rendered in the chart
                // tooltip and the "Why" panel below the chart.
                'reasons'        => $reasons,
            ]);

        } catch (\Exception $e) {
            \Log::error('Error fetching AI Insights: ' . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            return response()->json(['status' => false, 'error' => $e->getMessage()], 500);
        }
    }

}

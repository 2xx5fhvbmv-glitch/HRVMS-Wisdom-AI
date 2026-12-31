<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use App\Models\Employee;
use App\Models\Payroll;
use App\Models\Resort;
use App\Models\PayrollReviewAllowances;
use App\Helpers\Common;
use App\Helpers\StorageHelper;
use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\Options;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Mail;
use App\Mail\SharePayslipMail; 
use Carbon\Carbon;
use Validator;
use Auth;
use DB;
use File;

class PayrollController extends Controller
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
     * WP9 — this employee's own payroll.payroll_category, so a mobile
     * payroll/payslip query never blends in a different-category run.
     * Casual employees are paid via CasualPayrollController's separate
     * run (its payroll rows are written with payroll_category='Casual' —
     * see CasualPayrollController::index()/getEmployees()); Intern
     * employees still run through the regular Permanent run
     * (PayrollController::fetchTimeAttendance() handles Permanent+Intern),
     * so Intern also resolves to 'Permanent' here — matches
     * Common::manningCategory()'s 3-bucket split collapsed to the 2 values
     * payroll_category actually has.
     */
    private function employeePayrollCategory($employee): string
    {
        // Nullsafe: $employee may be null (e.g. an Employee::find() miss) —
        // falls through to '', which manningCategory() defaults to 'Permanent'.
        return Common::manningCategory($employee?->employment_type ?? '') === 'Casual' ? 'Casual' : 'Permanent';
    }

    /**
     * The payslip screens only show locked runs (Payroll::PAYSLIP_STATUSES). When this employee is in a newer
     * run that isn't locked yet, "this month" says so instead of going blank (founder, 2026-11-06).
     */
    private function processingMessage(int $employeeId, string $payrollCategory, ?string $latestShownStart): ?string
    {
        $pending = Payroll::join('payroll_employees as pe', 'pe.payroll_id', '=', 'payroll.id')
            ->where('pe.employee_id', $employeeId)
            ->where('payroll.payroll_category', $payrollCategory)
            ->whereNotIn('payroll.status', Payroll::PAYSLIP_STATUSES)
            ->when($latestShownStart, fn ($q) => $q->where('payroll.start_date', '>', $latestShownStart))
            ->exists();

        return $pending ? "This month's payroll is still being processed." : null;
    }

    public function payrollDashboard(Request $request)
    {

        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        $employee_id                                    =   $this->user->GetEmployee->id;
        $payrollCategory                                =   $this->employeePayrollCategory($this->user->GetEmployee);
        try {

            $year                                       =   $request->input('year', date('Y'));

            // 12-month chart data (Basic Pay / Overtime / Service Charge per
            // month, this employee only). Was three separate queries: one
            // pulling SUM(total_payroll) with no employee_id filter at all
            // (the whole resort's payroll cost for the month, not this
            // employee's), and an OT recompute using the employee's full
            // monthly basic_salary as if it were an hourly rate (missing
            // /days-in-period/8 — the same formula PayrollController's
            // run-payroll estimate uses), inflating OT cost by roughly two
            // orders of magnitude. payroll_reviews already stores the real,
            // correctly-computed per-period earnings_basic/earnings_overtime/
            // service_charge for each employee (same source the rest of
            // this dashboard already trusts for the current-period fields
            // below) — pull the whole year from there instead of
            // recomputing anything.
            $monthlyReviews                             =   DB::table('payroll_reviews as pr')
                                                            ->join('payroll as p', 'p.id', '=', 'pr.payroll_id')->whereIn('p.status', Payroll::PAYSLIP_STATUSES)
                                                            ->where('pr.employee_id', $employee_id)
                                                            ->whereYear('p.start_date', $year)
                                                            ->selectRaw('MONTH(p.start_date) as month_num, SUM(pr.earnings_basic) as basic, SUM(pr.earnings_overtime) as overtime, SUM(pr.service_charge) as service_charge')
                                                            ->groupBy('month_num')
                                                            ->get();

            $monthLabels                                =   ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

            // Initialize arrays
            $payrollCost                                =   array_fill(0, 12, 0);
            $otCost                                     =   array_fill(0, 12, 0);
            $serviceCharge                              =   array_fill(0, 12, 0);

            foreach ($monthlyReviews as $row) {
                $index                                  = ((int) $row->month_num) - 1;
                if ($index >= 0 && $index < 12) {
                    $payrollCost[$index]                = round((float) $row->basic, 2);
                    $otCost[$index]                     = round((float) $row->overtime, 2);
                    $serviceCharge[$index]               = round((float) $row->service_charge, 2);
                }
            }

            $chartLabels                                =   array_map(fn($m) => $m . ' ' . $year, $monthLabels);

            // Trend badge ("Last 12 Months +12%") — this year's total net
            // salary vs the prior year's, same employee.
            $currentYearNet                             =   (float) DB::table('payroll_reviews as pr')
                                                            ->join('payroll as p', 'p.id', '=', 'pr.payroll_id')->whereIn('p.status', Payroll::PAYSLIP_STATUSES)
                                                            ->where('pr.employee_id', $employee_id)
                                                            ->whereYear('p.start_date', $year)
                                                            ->sum('pr.net_salary');
            $priorYearNet                                =   (float) DB::table('payroll_reviews as pr')
                                                            ->join('payroll as p', 'p.id', '=', 'pr.payroll_id')->whereIn('p.status', Payroll::PAYSLIP_STATUSES)
                                                            ->where('pr.employee_id', $employee_id)
                                                            ->whereYear('p.start_date', $year - 1)
                                                            ->sum('pr.net_salary');
            $yearOverYearChangePercent                  =   $priorYearNet > 0
                                                            ? round((($currentYearNet - $priorYearNet) / $priorYearNet) * 100, 1)
                                                            : null;
       
            // payroll_deductions/payroll_reviews/payroll_service_charges don't
            // necessarily have a row for every employee in every payroll run
            // (e.g. no service charge for non-tipped departments) — these
            // used to be INNER JOINs, so any employee missing even one of
            // those three rows for the period got $payroll = null and every
            // field silently defaulted to 0 below, even though their payroll
            // genuinely ran. Left-joined instead; every field already has a
            // '?? 0' fallback for a genuinely missing value.
            $payroll                                    = Payroll::join('payroll_employees as pe','pe.payroll_id','=','payroll.id')
                                                            ->join('employees as e','e.id','=','pe.employee_id')
                                                            ->join('resort_admins as ra','ra.id','=','e.Admin_Parent_id')
                                                            ->join('resort_positions as rp','rp.id','=','e.Position_id')
                                                            ->join('resort_departments as rd','rd.id','=','e.Dept_id')
                                                            ->leftJoin('payroll_deductions as pd', function($j) use ($employee_id) {
                                                                $j->on('pd.payroll_id','=','payroll.id')->where('pd.employee_id',$employee_id);
                                                            })
                                                            // Was a left join — several of an employee's payroll_employees
                                                            // rows are just roster entries with earnings never actually
                                                            // calculated (no payroll_reviews row at all yet), so picking
                                                            // "the latest period" alone could still land on an
                                                            // unprocessed one and show 0. Requiring the review row to
                                                            // exist means this always lands on the latest period that
                                                            // was genuinely processed. Deductions/service-charge stay
                                                            // left-joined — those can legitimately be absent even for a
                                                            // fully processed period (e.g. no service charge for a
                                                            // non-tipped role).
                                                            ->join('payroll_reviews as pr', function($j) use ($employee_id) {
                                                                $j->on('pr.payroll_id','=','payroll.id')->where('pr.employee_id',$employee_id);
                                                            })
                                                            ->leftJoin('payroll_service_charges as psc', function($j) use ($employee_id) {
                                                                $j->on('psc.payroll_id','=','payroll.id')->where('psc.employee_id',$employee_id);
                                                            })
                                                            ->where('pe.employee_id',$employee_id)
                                                            // WP9 — this employee's own payroll_category (Casual vs
                                                            // Permanent/Intern), see employeePayrollCategory().
                                                            ->where('payroll.payroll_category',$payrollCategory)->whereIn('payroll.status', Payroll::PAYSLIP_STATUSES)
                                                            // Was hardcoded to exactly last calendar month — if payroll
                                                            // for that specific month hasn't been run yet (a common lag;
                                                            // e.g. today is in August but the latest processed payroll
                                                            // run only covers 26 Mar-25 Apr), this matched nothing and
                                                            // every field on the dashboard silently showed 0 even though
                                                            // the employee's payslip history (a separate endpoint) has
                                                            // real data. Show whatever the most recently processed
                                                            // payroll period actually is instead of demanding an exact
                                                            // month match.
                                                            ->orderBy('payroll.start_date', 'desc')
                                                            ->select(
                                                                'payroll.*',
                                                                'ra.first_name',
                                                                'ra.last_name',
                                                                'ra.profile_picture',
                                                                'ra.id as admin_id',
                                                                'rp.position_title as position',
                                                                'rd.name as department',
                                                                'e.joining_date',
                                                                'e.Emp_id',
                                                                'e.basic_salary',
                                                                'psc.total_working_days',
                                                                'psc.service_charge_amount',
                                                                'pr.earnings_allowance',
                                                                'pr.earnings_basic',
                                                                'pr.net_salary',
                                                                'pr.total_earnings',
                                                                'pd.ewt',
                                                                'pd.staff_shop',
                                                                'pd.pension',
                                                                'pd.attendance_deduction',
                                                                'pd.city_ledger',
                                                                'pd.other',
                                                                'pd.total_deductions'
                                                            )
                                                            ->first();
                // if (!$payroll) {
                //     return response()->json(['error' => 'Payroll data not found'], 404);
                // }

                // Payroll QA H13: the run's own stored figures, as the web payslip shows them. Was rebuilt here as
                // allowance + full monthly basic − deductions: no overtime, service charge or bonus, and basic in
                // place of the salary actually earned.
                $earningsTotal                          =   (float) ($payroll->total_earnings ?? 0);

                $totalAmount                            =   (float) ($payroll->net_salary ?? 0);

                $payrollNetSalary                           =   (float) ($payroll->net_salary ?? 0);
                // Employer share = employee share × employer ÷ employee rate policy (7 and 7 by default, so equal as before).
                $pensionRate                            =   (float) \App\Services\Policy\PolicyResolver::get('payroll.pension_employee_rate', $this->user->GetEmployee);
                $employerRate                           =   (float) \App\Services\Policy\PolicyResolver::get('payroll.pension_employer_rate', $this->user->GetEmployee);
                $employerPension                        =   $pensionRate > 0 ? round(($payroll->pension ?? 0) * $employerRate / $pensionRate, 2) : 0.0;
                $data = [
                    'payrollCost'                       => $payrollCost,
                    'otCost'                            => $otCost,
                    'serviceCharge'                     => $serviceCharge,
                    // Everything the 12-month stacked bar chart needs in one
                    // object — labels already carry the year (e.g. "Jan
                    // 2026") so the app doesn't have to reconstruct them.
                    'chart'                             => [
                        'labels'                        => $chartLabels,
                        'basic_pay'                      => $payrollCost,
                        'overtime'                       => $otCost,
                        'service_charge'                 => $serviceCharge,
                    ],
                    'net_salary_trend'                  => [
                        'current_year_total'            => round($currentYearNet, 2),
                        'prior_year_total'               => round($priorYearNet, 2),
                        // null when there's no prior-year data to compare
                        // against at all — a literal 0% would falsely read
                        // as "no change" instead of "not enough history".
                        'change_percent'                 => $yearOverYearChangePercent,
                    ],
                    'salary'                            => round($payroll->earnings_basic ?? 0,2),
                    'earnings'                          => round($earningsTotal, 2),  // Ensuring two decimal places
                    'deductions'                        => round($payroll->total_deductions ?? 0, 2),
                    'pension_total'                     => round(($payroll->pension ?? 0) + $employerPension, 2),
                    'pension'                           => [
                    'employee_pension'                  => round($payroll->pension ?? 0,2),
                    'employer_pension'                  => round($employerPension,2),
                    // No per-employee/per-resort pension rate is stored
                    // anywhere in the schema (checked — same dead
                    // '$employee->contribution' reference, always falling
                    // back to this same hardcoded value, exists in the web
                    // Pension module too) — a real configurable rate needs a
                    // new settings field, not a query fix.
                    'pension_percentage'                => rtrim(rtrim(number_format($pensionRate, 2), '0'), '.') . '%',
                    ],
                    'city_ledger'                       => round($payroll->city_ledger ?? 0, 2),
                    // Tuck Shop expenses. pd.staff_shop was already selected
                    // above but never made it into the response — city_ledger
                    // and staff_shop are two separate deduction columns (see
                    // PayrollDeduction's fillable list / the web export's
                    // separate 'city_ledger'/'staff_shop' columns), not the
                    // same figure under two names. This was the actual "Tuck
                    // Shop / City Ledger data missing" gap — city_ledger
                    // being legitimately 0 for this employee/period is
                    // correct; staff_shop was the field nobody was reading.
                    'staff_shop'                        => round($payroll->staff_shop ?? 0, 2),
                    'payslip_details'                   => [
                    'payslip_total'                     => round($totalAmount, 2),
                    'payslip_start_date'                => $payroll->start_date ?? 0 ,
                    'payslip_end_date'                  => $payroll->end_date ?? 0,
                    ],
                    'net_salary'                        =>  number_format($payrollNetSalary,2),
                    'current_period_message'            =>  $this->processingMessage($employee_id, $payrollCategory, $payroll->start_date ?? null),
                ];
            
        return response()->json(['success' => true, 'message' => 'Payroll Employee Dashboard', 'payroll_data' => $data], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * Distinct years this employee has a PROCESSED (locked) payroll for —
     * backs the payslip screen's year filter so it never offers a year with
     * only a draft/pending/approved-but-not-yet-locked run (nothing to show
     * a payslip for yet).
     */
    public function payslipYears()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $employee_id = $this->user->GetEmployee->id;
        $payrollCategory = $this->employeePayrollCategory($this->user->GetEmployee);

        try {
            $years = Payroll::join('payroll_employees as pe', 'pe.payroll_id', '=', 'payroll.id')
                ->where('pe.employee_id', $employee_id)
                // WP9 — this employee's own payroll_category, see employeePayrollCategory().
                ->where('payroll.payroll_category', $payrollCategory)
                ->whereIn('payroll.status', Payroll::PAYSLIP_STATUSES)
                ->selectRaw('DISTINCT YEAR(payroll.start_date) as year')
                ->orderByDesc('year')
                ->pluck('year');

            return response()->json([
                'success' => true,
                'message' => 'Payslip years fetched successfully',
                'years'   => $years,
            ], 200);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function paySlipList(Request $request)
    {

        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        
        $employee_id                                    =   $this->user->GetEmployee->id;
        $year                                           =   $request->year ?? Carbon::now()->format('Y');
        $payrollCategory                                =   $this->employeePayrollCategory($this->user->GetEmployee);

        try {
             // Fetch Employee Details
            $employee                                   =   Employee::join('resort_admins as ra','ra.id','=','employees.Admin_Parent_id')
                                                                ->join('resort_positions as rp','rp.id','=','employees.Position_id')
                                                                ->join('resort_departments as rd','rd.id','=','employees.Dept_id')
                                                                ->where('employees.id',$employee_id)
                                                                ->select( 
                                                                    'employees.id', 'employees.Emp_id', 'ra.id as parentId',
                                                                    'ra.first_name', 'ra.last_name', 'ra.profile_picture',
                                                                    'ra.id as admin_id', 'rp.position_title as position','rd.name as department'
                                                                )->first();
            if (!$employee) {
                return response()->json(['error' => 'Employee not found'], 200);
            }
                                                               
            $employee->profile_picture                  =   Common::getResortUserPicture($employee->parentId);
             
            // Fetch Last Month's Payroll Data. payroll_time_and_attandance /
            // payroll_reviews / payroll_deductions don't necessarily have a
            // row for every employee in every run — was INNER JOIN, so a
            // missing row on any one of the three silently dropped this to
            // "no payroll data" even though the employee's payroll ran fine.
            $payrollNetSalAndOT                         =   Payroll::join('payroll_employees as pe','pe.payroll_id','=','payroll.id')
                                                            ->leftJoin('payroll_time_and_attandance as ptaa', function($j) use ($employee_id) {
                                                                $j->on('ptaa.payroll_id','=','payroll.id')->where('ptaa.employee_id',$employee_id);
                                                            })
                                                            // Inner join, not left — several payroll_employees rows are
                                                            // roster-only with earnings never calculated (no
                                                            // payroll_reviews row yet); requiring it here means "latest
                                                            // period" (below) always lands on one that was genuinely
                                                            // processed, same reasoning as payrollDashboard().
                                                            ->join('payroll_reviews as pr', function($j) use ($employee_id) {
                                                                $j->on('pr.payroll_id','=','payroll.id')->where('pr.employee_id',$employee_id);
                                                            })
                                                            ->leftJoin('payroll_deductions as pd', function($j) use ($employee_id) {
                                                                $j->on('pd.payroll_id','=','payroll.id')->where('pd.employee_id',$employee_id);
                                                            })
                                                            ->where('pe.employee_id',$employee_id)
                                                            // WP9 — this employee's own payroll_category, see employeePayrollCategory().
                                                            ->where('payroll.payroll_category',$payrollCategory)->whereIn('payroll.status', Payroll::PAYSLIP_STATUSES)
                                                            // Same "exactly last calendar month" bug as payrollDashboard()
                                                            // — shows the most recently processed period instead of
                                                            // demanding an exact match, so this header snapshot doesn't
                                                            // go blank while the list right below it (queried by year
                                                            // only) has real rows for the same employee.
                                                            ->orderBy('payroll.start_date', 'desc')
                                                            ->select(
                                                                'payroll.id', 'payroll.start_date', 'ptaa.total_ot', 'pr.earnings_allowance',
                                                                'pr.earnings_basic', 'pd.total_deductions', 'pr.net_salary'
                                                            )->first();
            $currentPeriodMessage                       =   $this->processingMessage($employee_id, $payrollCategory, $payrollNetSalAndOT->start_date ?? null);
             // Ensure payroll data is always present
            $payrollNetSalAndOT                         =   (object) [
                'id'                                    =>   $payrollNetSalAndOT->id ?? null,
                'total_ot'                              =>   $payrollNetSalAndOT->total_ot ?? 0,
                'earnings_allowance'                    =>   $payrollNetSalAndOT->earnings_allowance ?? 0,
                'earnings_basic'                        =>   $payrollNetSalAndOT->earnings_basic ?? 0,
                'total_deductions'                      =>   $payrollNetSalAndOT->total_deductions ?? 0,
                'net_salary'                            =>   round((float) ($payrollNetSalAndOT->net_salary ?? 0), 2),   // QA H13: stored net
            ];
                                                            
            // This is the actual "View All Payslips" list — was INNER JOIN
            // on deductions/reviews/service_charges, so any payroll period
            // missing even one of those three rows for this employee (e.g.
            // no service charge for a non-tipped role) was silently dropped
            // from the whole list, not just shown with a zero — reported as
            // "no payslips are available" and "March payroll data is not
            // displayed despite being included in payroll".
            $payroll                                    =   Payroll::join('payroll_employees as pe','pe.payroll_id','=','payroll.id')
                                                            ->join('employees as e','e.id','=','pe.employee_id')
                                                            ->leftJoin('payroll_deductions as pd', function($j) use ($employee_id) {
                                                                $j->on('pd.payroll_id','=','payroll.id')->where('pd.employee_id',$employee_id);
                                                            })
                                                            ->leftJoin('payroll_reviews as pr', function($j) use ($employee_id) {
                                                                $j->on('pr.payroll_id','=','payroll.id')->where('pr.employee_id',$employee_id);
                                                            })
                                                            ->leftJoin('payroll_service_charges as psc', function($j) use ($employee_id) {
                                                                $j->on('psc.payroll_id','=','payroll.id')->where('psc.employee_id',$employee_id);
                                                            })
                                                            ->where('pe.employee_id',$employee_id)
                                                            // WP9 — this employee's own payroll_category, see employeePayrollCategory().
                                                            ->where('payroll.payroll_category',$payrollCategory)->whereIn('payroll.status', Payroll::PAYSLIP_STATUSES)
                                                            ->whereYear('payroll.start_date', $year)
                                                            ->select(
                                                                'payroll.id',  'payroll.resort_id', 'payroll.start_date',
                                                                'payroll.end_date', 'payroll.payment_date', 'psc.service_charge_amount',
                                                                'pr.earnings_allowance', 'pr.earnings_basic', 'pd.total_deductions', 'pr.net_salary'
                                                            )->get()->map(function($row){
                                                                $row->net_salary = round((float) ($row->net_salary ?? 0), 2);   // QA H13: stored net
                                                                return $row;
                                                            });
                                                            
                if (!$payroll) {
                    return response()->json(['success' => false, 'error' => 'Payroll data not found'], 200);
                }
                $data = [
                    'employee_data'                     =>  $employee,
                    'payroll_net_sal_ot'                =>  $payrollNetSalAndOT,
                    'payslip_list_data'                 =>  $payroll,
                    'current_period_message'            =>  $currentPeriodMessage,
                ];

        return response()->json(['success' => true, 'message' => 'Payroll Employee Dashboard', 'payslip_data' => $data], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function paySlipDetails(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        
        $validator = Validator::make($request->all(), [
            'month'                                 => 'required',
            'year'                                  => 'required',
           
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }
        
        $employee_id                                    =   $this->user->GetEmployee->id;
        $year                                           =   $request->year ?? Carbon::now()->format('Y');
        $month                                          =   $request->month;
        $payrollCategory                                =   $this->employeePayrollCategory($this->user->GetEmployee);

        try {

            // Fetch Last Month's Payroll Data. Deductions/service-charge stay
            // left-joined (a missing row there just means $0 deductions/no
            // service charge, still a real payslip) — but payroll_reviews
            // must be an inner join: no payroll_reviews row means this
            // payroll_employees row is roster-only, earnings never
            // calculated (same reasoning already applied in
            // payrollDashboard()/paySlipList()'s header-snapshot query).
            // Left-joining it here meant a real processed payslip could lose
            // to a roster-only placeholder for the same month via
            // ->first(), returning an all-null/all-zero "payslip" for a
            // period that actually has real data (this is exactly what the
            // Payslip List screen — queried without this bug — showed
            // correctly while this detail endpoint showed zeros).
            $payroll                                    =   Payroll::join('payroll_employees as pe','pe.payroll_id','=','payroll.id')
                                                                ->join('employees as e','e.id','=','pe.employee_id')
                                                                ->join('resort_admins as ra','ra.id','=','e.Admin_Parent_id')
                                                                ->join('resort_positions as rp','rp.id','=','e.Position_id')
                                                                ->join('resort_departments as rd','rd.id','=','e.Dept_id')
                                                                ->leftJoin('payroll_deductions as pd', function($j) use ($employee_id) {
                                                                    $j->on('pd.payroll_id','=','payroll.id')->where('pd.employee_id',$employee_id);
                                                                })
                                                                ->join('payroll_reviews as pr', function($j) use ($employee_id) {
                                                                    $j->on('pr.payroll_id','=','payroll.id')->where('pr.employee_id',$employee_id);
                                                                })
                                                                ->leftJoin('payroll_service_charges as psc', function($j) use ($employee_id) {
                                                                    $j->on('psc.payroll_id','=','payroll.id')->where('psc.employee_id',$employee_id);
                                                                })
                                                                ->where('pe.employee_id',$employee_id)
                                                                // WP9 — this employee's own payroll_category, see employeePayrollCategory().
                                                                ->where('payroll.payroll_category',$payrollCategory)->whereIn('payroll.status', Payroll::PAYSLIP_STATUSES);
                                                                if($month) {
                                                                    // A pay period is labelled by the month it ENDS in
                                                                    // (e.g. 26 Feb - 25 Mar is "March's" payslip — matches
                                                                    // how the Payslip List screen already displays it), not
                                                                    // the month it starts in. Filtering on start_date meant
                                                                    // asking for "March" never matched this period at all
                                                                    // (its start_date is in February), even though it's
                                                                    // exactly the real, fully-processed period the list
                                                                    // screen shows for that card.
                                                                    $payroll->whereMonth('payroll.end_date', $month);
                                                                }

            $payroll                                    =   $payroll->whereYear('payroll.start_date', $year)
                                                                // Two genuinely-processed periods can both end in the
                                                                // same month (e.g. a correction/re-run) — most recently
                                                                // created wins, matching real data where a later run
                                                                // (higher id) is the one with the actually-current figures.
                                                                ->orderBy('payroll.id', 'desc')
                                                                ->select(
                                                                    'payroll.*', 'ra.first_name', 'ra.last_name', 'ra.profile_picture',
                                                                    'ra.id as admin_id', 'rp.position_title as position', 'rd.name as department', 'e.joining_date',
                                                                    'e.Emp_id', 'psc.total_working_days', 'psc.service_charge_amount', 'pr.id as review_id', 'pr.earnings_basic',
                                                                    'pr.net_salary', 'pr.total_earnings',
                                                                    'pr.earnings_allowance', 'pd.ewt', 'pd.staff_shop', 'pd.pension', 'pd.advance_loan',
                                                                    'pd.attendance_deduction','pd.city_ledger', 'pd.other', 'pd.total_deductions'
                                                                )->first();
            if (!$payroll) {
                return response()->json(['success' => false, 'error' => 'Payroll data not found'], 200);
            }

            // Payroll QA H13: the run's stored net and total earnings (overtime, service charge and earned salary included).
            $totalAmount                                =   (float) ($payroll->net_salary ?? 0);
            $earningtotalAmount                         =   (float) ($payroll->total_earnings ?? 0);
            $payrollNetSalary                           =   (float) ($payroll->net_salary ?? 0);

            $payrollEmpData                             =   [
                'Emp_id'                                =>  $payroll->Emp_id,
                'first_name'                            =>  $payroll->first_name,
                'last_name'                             =>  $payroll->last_name,
                'position'                              =>  $payroll->position,
                'department'                            =>  $payroll->department,
                'daywork'                               =>  $payroll->total_working_days,
                'joining_date'                          =>  $payroll->joining_date,
                'start_date'                            =>  $payroll->start_date,
                'end_date'                              =>  $payroll->end_date,
                // Was passing the payroll RUN's own id, not an admin id —
                // getResortUserPicture() looks up resort_admins.id, so this
                // almost never matched and always fell back to the default
                // picture (same bug shape found elsewhere this session).
                'profile_picture'                       =>  Common::getResortUserPicture($payroll->admin_id),
            ];

            $bankDetails                                =   [
                'total_amount'                          =>  number_format($totalAmount, 2),
            ];

            // Named allowance line items — payroll_review_allowances is
            // the actual source pr.earnings_allowance is summed FROM, but
            // was never surfaced here, only the pre-summed total. Zero-
            // amount rows (an allowance type that doesn't apply this
            // period) are dropped rather than shown as empty lines.
            $allowanceLines                             =   $payroll->review_id
                                                                ? PayrollReviewAllowances::where('payroll_review_id', $payroll->review_id)
                                                                    ->where('amount', '>', 0)
                                                                    ->get(['allowance_type', 'amount', 'amount_unit'])
                                                                    ->map(fn ($a) => [
                                                                        'type'   => $a->allowance_type,
                                                                        'amount' => (float) $a->amount,
                                                                        'unit'   => $a->amount_unit,
                                                                    ])->values()
                                                                : collect();

            $earningDetails                             =   [
                'basic_pay'                             =>  $payroll->earnings_basic,
                'allowances'                            =>  $allowanceLines,
                'allowance_total'                       =>  $payroll->earnings_allowance,
                'bonus'                                 =>  '',
                'earning_total_amount'                  =>  number_format($earningtotalAmount,2),
            ];

            // Named deduction line items — payroll_deductions carries these
            // as separate columns, but only ewt/city_ledger were ever
            // surfaced (plus two permanently-blank placeholder fields,
            // "insurance"/"loans", that never had a real source). Any
            // deduction outside those two — pension, staff_shop,
            // advance_loan, attendance_deduction, other — was silently
            // missing from the breakdown while still counted in
            // total_deductions, which is exactly why the breakdown so
            // often didn't add up to the total.
            $deductionLabels                            =   [
                'ewt'                   => 'Tax (EWT)',
                'pension'               => 'Pension',
                'staff_shop'            => 'Staff Shop',
                'advance_loan'          => 'Advance / Loan',
                'attendance_deduction'  => 'Attendance Deduction',
                'city_ledger'           => 'City Ledger',
                'other'                 => 'Other',
            ];
            $deductionLines                             =   collect($deductionLabels)
                                                                ->map(fn ($label, $field) => ['type' => $label, 'amount' => (float) ($payroll->$field ?? 0)])
                                                                ->filter(fn ($row) => $row['amount'] > 0)
                                                                ->values();

            $deductionsDetails                          =   [
                'deductions'                            =>  $deductionLines,
                'total_deductions'                      =>  $payroll->total_deductions ?? 0,
            ];

            $payrollArray                               =   [
                'employee'                              =>  $payrollEmpData,
                'bank_details'                          =>  $bankDetails,
                'earning_details'                       =>  $earningDetails,
                'deductions_details'                    =>  $deductionsDetails,
                'net_salary'                            =>  number_format($payrollNetSalary,2),
            ];

        return response()->json(['success' => true, 'message' => 'Payslip Employee Details', 'payslip_data' => $payrollArray], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * Builds the payslip PDF for one employee/month/year. Shared by
     * downloadPayslip() and shareEmailPayslip() so both render the exact
     * same document instead of two copies that can drift apart.
     * Returns null if there's no payroll data for that period.
     */
    private function buildPayslipPdf($employee_id, $year, $month)
    {
        // WP9 — this employee's own payroll_category, see employeePayrollCategory().
        // Only $employee_id (not the full user context) is available here,
        // so resolve the employee record directly — same pattern already
        // used for this employee id elsewhere in this file (shareEmailPayslip()).
        $payrollCategory = $this->employeePayrollCategory(Employee::find($employee_id));

        // Fetch Last Month's Payroll Data. Deductions/service-charge stay
        // left-joined (a missing row there just means $0 deductions/no
            // service charge, still a real payslip) — but payroll_reviews
            // must be an inner join: no payroll_reviews row means this
            // payroll_employees row is roster-only, earnings never
            // calculated (same reasoning already applied in
            // payrollDashboard()/paySlipList()'s header-snapshot query).
            // Left-joining it here meant a real processed payslip could lose
            // to a roster-only placeholder for the same month via
            // ->first(), returning an all-null/all-zero "payslip" for a
            // period that actually has real data (this is exactly what the
            // Payslip List screen — queried without this bug — showed
            // correctly while this detail endpoint showed zeros).
            $payroll                                    =   Payroll::join('payroll_employees as pe','pe.payroll_id','=','payroll.id')
                                                                ->join('employees as e','e.id','=','pe.employee_id')
                                                                ->join('resort_admins as ra','ra.id','=','e.Admin_Parent_id')
                                                                ->join('resort_positions as rp','rp.id','=','e.Position_id')
                                                                ->join('resort_departments as rd','rd.id','=','e.Dept_id')
                                                                ->leftJoin('payroll_deductions as pd', function($j) use ($employee_id) {
                                                                    $j->on('pd.payroll_id','=','payroll.id')->where('pd.employee_id',$employee_id);
                                                                })
                                                                ->join('payroll_reviews as pr', function($j) use ($employee_id) {
                                                                    $j->on('pr.payroll_id','=','payroll.id')->where('pr.employee_id',$employee_id);
                                                                })
                                                                ->leftJoin('payroll_service_charges as psc', function($j) use ($employee_id) {
                                                                    $j->on('psc.payroll_id','=','payroll.id')->where('psc.employee_id',$employee_id);
                                                                })
                                                                ->where('pe.employee_id',$employee_id)
                                                                // WP9 — this employee's own payroll_category, see employeePayrollCategory().
                                                                ->where('payroll.payroll_category',$payrollCategory)->whereIn('payroll.status', Payroll::PAYSLIP_STATUSES);
                                                                if($month) {
                                                                    // A pay period is labelled by the month it ENDS in
                                                                    // (e.g. 26 Feb - 25 Mar is "March's" payslip — matches
                                                                    // how the Payslip List screen already displays it), not
                                                                    // the month it starts in. Filtering on start_date meant
                                                                    // asking for "March" never matched this period at all
                                                                    // (its start_date is in February), even though it's
                                                                    // exactly the real, fully-processed period the list
                                                                    // screen shows for that card.
                                                                    $payroll->whereMonth('payroll.end_date', $month);
                                                                }

            $payroll                                    =   $payroll->whereYear('payroll.start_date', $year)
                                                                // Two genuinely-processed periods can both end in the
                                                                // same month (e.g. a correction/re-run) — most recently
                                                                // created wins, matching real data where a later run
                                                                // (higher id) is the one with the actually-current figures.
                                                                ->orderBy('payroll.id', 'desc')
                                                                ->select(
                                                                    'payroll.*', 'ra.first_name', 'ra.last_name', 'ra.profile_picture',
                                                                    'ra.id as admin_id', 'rp.position_title as position', 'rd.name as department', 'e.joining_date',
                                                                    'e.Emp_id', 'psc.total_working_days', 'psc.service_charge_amount', 'pr.earnings_basic',
                                                                    'pr.net_salary', 'pr.total_earnings',
                                                                    'pr.earnings_allowance', 'pd.ewt', 'pd.staff_shop', 'pd.pension',
                                                                    'pd.attendance_deduction','pd.city_ledger', 'pd.other', 'pd.total_deductions'
                                                                )->first();
        if (!$payroll) {
            return null;
        }

            // Payroll QA H13: the run's stored net and total earnings (overtime, service charge and earned salary included).
            $totalAmount                                =   (float) ($payroll->net_salary ?? 0);
            $earningtotalAmount                         =   (float) ($payroll->total_earnings ?? 0);
            $payrollNetSalary                           =   (float) ($payroll->net_salary ?? 0);
           
            $payrollEmpData                             =   [
                'admin_id'                              =>  $payroll->admin_id,
                'Emp_id'                                =>  $payroll->Emp_id,
                'first_name'                            =>  $payroll->first_name,
                'last_name'                             =>  $payroll->last_name,
                'position'                              =>  $payroll->position,
                'department'                            =>  $payroll->department,
                'daywork'                               =>  $payroll->total_working_days,
                'joining_date'                          =>  $payroll->joining_date,
                'start_date'                            =>  $payroll->start_date,
                'end_date'                              =>  $payroll->end_date,
                // 'profile_picture'                       =>  Common::getResortUserPicture($payroll->admin_id),
                'profile_picture'                       =>  $payroll->profile_picture,
            ];

            $bankDetails                                =   [
                'total_amount'                          =>  number_format($totalAmount, 2),
            ];

            $earningDetails                             =   [
                'basic_pay'                             =>  $payroll->earnings_basic,
                'allowance'                             =>  $payroll->earnings_allowance,
                'bonus'                                 =>  '',
                'earning_total_amount'                  =>  number_format($earningtotalAmount,2),
            ];

            $deductionsDetails                          =   [
                'monthly_tax_deduction'                 =>  $payroll->ewt,
                'insurance'                             =>  '',
                'loans'                                 =>  '',
                'city_ledger'                           =>  $payroll->city_ledger,
                'total_deductions'                      =>  $payroll->total_deductions ?? 0,
            ];

            if( isset($payroll->profile_picture) && $payroll->profile_picture)
            {
                $profilePicturePath = public_path(config('settings.ResortProfile_folder') . '/' . $payroll->profile_picture);
    
                if (file_exists($profilePicturePath))
                {
                    $profilePicture = public_path(config('settings.ResortProfile_folder') . '/' . $payroll->profile_picture);
                }
                else
                {
                    $profilePicture = public_path(config('settings.default_picture'));
                }
            }
            else
            {
                $profilePicture = public_path(config('settings.default_picture'));
            }
    
            $type = pathinfo($profilePicture, PATHINFO_EXTENSION);
            $data = file_get_contents($profilePicture);
            $base64 = 'data:image/' . $type . ';base64,' . base64_encode($data);


            $payrollArray                               =   [
                'employee'                              =>  $payrollEmpData,
                'bank_details'                          =>  $bankDetails,
                'earning_details'                       =>  $earningDetails,
                'deductions_details'                    =>  $deductionsDetails,
                'net_salary'                            =>  number_format($payrollNetSalary,2),
                'profile_image'                                 =>  $base64,
            ];

            $options = new Options();
            $options->set('isRemoteEnabled', true);
            $options->set('defaultFont', 'Poppins');


            // Convert Options Object to Array
            $optionsArray                               =   [
                'isRemoteEnabled'                       =>  true,
                'defaultFont'                           =>  'Poppins'
            ];

            // Employer letterhead — resort logo/name fallback, or the
            // configured Letterhead & Signature header when set (same
            // pattern as the Probation/Transfer letter PDFs).
            $resort                                     =   Resort::find($this->resort_id);
            $resortLogo                                 =   Common::GetResortLogo($this->resort_id);
            $letterhead                                 =   Common::getLetterheadData($this->resort_id);

        $pdf                                        =   Pdf::loadView('pdf.payslippdf', compact('payrollArray', 'resort', 'resortLogo', 'letterhead'));
        $pdf->setOptions($optionsArray);

        return $pdf;
    }

    public function downloadPayslip(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'month'                                 => 'required',
            'year'                                  => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $employee_id                                    =   $this->user->GetEmployee->id;
        $year                                           =   $request->year ?? Carbon::now()->format('Y');
        $month                                          =   $request->month;

        try {
            $pdf = $this->buildPayslipPdf($employee_id, $year, $month);
            if (!$pdf) {
                return response()->json(['success' => false, 'error' => 'Payroll data not found'], 200);
            }

            // Writing to public_path()/File:: only ever works on local
            // disk — prod runs STORAGE_DRIVER=wasabi, so a raw filesystem
            // write here either silently disappears or errors depending on
            // the server's filesystem, while the returned asset() URL
            // never resolved to a real file there either way.
            //
            // P-03: the old time()-based name was only the current second,
            // with no resort/employee/random component — two employees
            // downloading in the same second collided on one file, and on
            // local-disk servers (StorageHelper::temporaryUrl() falls back
            // to a plain, unsigned URL there) the name was guessable in
            // sequence. Scoped per resort+employee with a UUID instead.
            $relativePath                               =   trim(config('settings.PayslipPdf'), '/') . '/' . $this->resort_id . '/' . $employee_id . '/' . \Illuminate\Support\Str::uuid() . '.pdf';
            StorageHelper::put($relativePath, $pdf->output());
            $pdfUrl                                     =   StorageHelper::temporaryUrl($relativePath);

            return response()->json([
                'success'                               => true,
                'pdf_url'                               => $pdfUrl,
            ]);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function shareEmailPayslip(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'month'                                 => 'required',
            'year'                                  => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $employee_id                                    =   $this->user->GetEmployee->id;
        $month                                          =   $request->month;
        $year                                           =   $request->year;

        try {
            $employee                                       =   Employee::with('resortAdmin')->find($employee_id);
            if (!$employee || !$employee->resortAdmin) {
                return response()->json(['success' => false, 'message' => 'Employee not found.']);
            }

            $email                                          =   $employee->resortAdmin->email;

            $pdf = $this->buildPayslipPdf($employee_id, $year, $month);
            if (!$pdf) {
                return response()->json(['success' => false, 'message' => 'Payslip not found for the selected month and year.']);
            }

            // route('payslip.show') pointed at a web-portal, resort-admin
            // -guarded page that reads session('payslip_employee_id')/etc —
            // never the query params this link was built with, and not
            // reachable by an employee's mobile session anyway. Attach the
            // PDF directly instead of linking anywhere. Mail::attach()
            // needs a real local path, so write to a transient temp file
            // (not StorageHelper — this isn't a stored tenant asset, it's
            // deleted right after sending) rather than the broken link.
            $fileName                                       =   'Payslip_' . $month . '_' . $year . '.pdf';
            $tempPath                                        =   storage_path('app/' . uniqid('payslip_') . '.pdf');
            file_put_contents($tempPath, $pdf->output());

            try {
                Mail::to($email)->send(new SharePayslipMail($employee, $month, $year, $tempPath, $fileName));
            } finally {
                @unlink($tempPath);
            }

            return response()->json(['success' => true, 'message' => 'Payslip shared successfully.']);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to send email.']);
        }
    }

}

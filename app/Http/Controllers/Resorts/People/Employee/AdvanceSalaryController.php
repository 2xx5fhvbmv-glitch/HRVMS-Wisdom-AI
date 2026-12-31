<?php

namespace App\Http\Controllers\Resorts\People\Employee;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use App\Models\Employee;
use App\Models\ResortAdmin;
use App\Models\PayrollAdvance;
use App\Models\PayrollAdvanceGuarantor;
use App\Models\PayrollRecoverySchedule;
use App\Models\ResortPosition;
use App\Models\Resort;
use App\Events\ResortNotificationEvent;
use Auth;
use Config;
use Common;
use DB;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;

class AdvanceSalaryController extends Controller
{
    public $resort;
    public function __construct()
    {
        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;

    }

    public function index()
    {
        // Was ungated — any portal user of any rank could open this page
        // (the list() ajax it feeds is now gated too, but the page itself
        // loaded with no check at all beforehand).
        $rank = config('settings.Position_Rank');
        $current_rank = $this->resort->getEmployee->rank ?? null;
        $Dept_id = $this->resort->getEmployee->Dept_id ?? null;
        if (!in_array($current_rank, [3, 7, 8], true)) {
            if (Common::isHRDepartment($Dept_id)) {
                $current_rank = 3;
            } elseif (Common::isFinanceDepartment($Dept_id)) {
                $current_rank = 7;
            }
        }
        $available_rank = $rank[$current_rank] ?? '';
        if (!in_array($available_rank, ['HR', 'Finance', 'GM'], true)) {
            abort(403, 'Unauthorized access');
        }

        $page_title ='Salary Advance/Loan Request';
        $resort_id = $this->resort->resort_id;
        $employees = Employee::with(['resortAdmin','position','department'])->where('resort_id',$resort_id)->get();

        return view('resorts.people.employee.advance-salary.list',compact('page_title','resort_id'));
    }

    public function list(Request $request)
    {
        if($request->ajax())
        {
            $resort_id = $this->resort->resort_id;
            $rank = config('settings.Position_Rank');
            $current_rank = $this->resort->getEmployee->rank ?? null;
            $Dept_id = $this->resort->getEmployee->Dept_id ?? null;

            // HR/Finance-department HOD/EXCOM (raw rank 1/2) mapped to
            // "HOD"/"EXCOM" here instead of "HR"/"Finance", so real HR/
            // Finance staff (rarely literal rank 3/7) never got the
            // stage-scoped query below. Promote the same way other
            // modules derive an effective rank from department.
            if (!in_array($current_rank, [3, 7, 8], true)) {
                if (Common::isHRDepartment($Dept_id)) {
                    $current_rank = 3;
                } elseif (Common::isFinanceDepartment($Dept_id)) {
                    $current_rank = 7;
                }
            }
            $available_rank = $rank[$current_rank] ?? '';

            $isHR = ($available_rank === "HR");
            $isFinance = ($available_rank === "Finance");
            $isGM = ($available_rank === "GM");

            // Was: no gate at all. The comment below ("HR / master / other
            // authorised roles see the full resort list") describes intent
            // that was never enforced — an ordinary employee computing
            // $isHR=$isFinance=$isGM=false fell through to the SAME
            // unrestricted resort-wide query as HR, just without the
            // Finance/GM stage filter. Every employee's advance/loan amount,
            // approval stage and guarantor chain was readable by anyone with
            // a portal login.
            if (!$isHR && !$isFinance && !$isGM) {
                return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
            }

            // dd($available_rank);
            // Base resort-scoped query — always defined so the variable can't be
            // undefined for roles outside HR/Finance/GM/master (e.g. a Finance
            // HOD/XCOM whose RANK maps to "HOD"/"EXCOM", not "Finance"), which
            // previously threw and surfaced as a DataTables "Ajax error".
            // Sort by id, not created_at — the query below is materialized
            // with ->get() before reaching datatables()->of(), so the
            // frontend's requested sort re-orders the resulting Collection
            // in PHP using each row's created_at ATTRIBUTE, which goes
            // through PayrollAdvance::getCreatedAtAttribute() and returns a
            // pre-formatted display string (d/m/Y H:i) — sorted lexically,
            // not chronologically, so a newer record could land below an
            // older one whenever their day-of-month digits don't happen to
            // agree with real date order. id is monotonic with real
            // creation order and has no accessor to trip over.
            $payroll_data_query = PayrollAdvance::where('resort_id', $resort_id)
                ->with(['employee.resortAdmin', 'employee.position', 'employee.department'])
                ->whereHas('employee.resortAdmin')
                ->orderBy('id', 'DESC');

            // Stage filters: Finance sees HR-approved; GM sees Finance-approved.
            // HR / master / other authorised roles see the full resort list.
            if ($isFinance) {
                $payroll_data_query->where('hr_status', 'Approved');
            } elseif ($isGM) {
                $payroll_data_query->where('finance_status', 'Approved');
            }

            if($request->has('status') && $request->status != 'n/a'){
                $payroll_data_query = $payroll_data_query->where('status', $request->status);
            }
            
            if($request->searchTerm != null){
                $searchTerm = $request->searchTerm;
                $payroll_data_query = $payroll_data_query->whereHas('employee.resortAdmin', function ($query) use ($searchTerm) {   
                    $query->where('first_name', 'like', '%' . $searchTerm . '%')
                        ->orWhere('last_name', 'like', '%' . $searchTerm . '%')
                        ->orWhere('Emp_id', 'like', '%' . $searchTerm . '%')
                        ->orWhere(DB::raw("CONCAT(first_name, ' ', last_name)"), 'like', '%' . $searchTerm . '%');
                });
            }

            if($request->has('date') && $request->date != ''){
                $date = Carbon::createFromFormat('d/m/Y', $request->date)->format('Y-m-d');
                
                $payroll_data_query = $payroll_data_query->whereDate('request_date', $date);
            }

            $payroll_data = $payroll_data_query->get();

            return datatables()->of($payroll_data)
                ->addColumn('Emp_id', function ($payroll_data) {
                    return $payroll_data->employee->Emp_id;
                })
                ->addColumn('employee_name', function ($payroll_data) {
                    return $payroll_data->employee->resortAdmin->full_name ?? 'N/A';
                })
                ->addColumn('position', function ($payroll_data) {
                    return $payroll_data->employee->position->position_title ?? 'N/A';
                })
                ->editColumn('request_amount', function ($payroll_data) {
                    // The employee picks MVR or USD as the currency they
                    // want the advance IN (payroll_advance.currency) — this
                    // is not a "stored in USD, display in resort currency"
                    // value, so it must show its own literal currency, not
                    // run through formatCurrency()'s resort-display
                    // conversion (which always hardcoded '$' here).
                    return Common::formatRequestCurrency($payroll_data->request_amount, $payroll_data->currency ?: 'USD');
                })
                ->addColumn('department', function ($payroll_data) {
                    return $payroll_data->employee->department->name ?? 'N/A';
                })
                ->editColumn('request_date', function ($payroll_data) {
                    return $payroll_data->request_date ? Carbon::parse($payroll_data->request_date)->format('d M Y') : '';
                })
                ->editColumn('status', function ($payroll_data) {
                    $status = $payroll_data->status;
                    $badgeClass = match ($status) {
                        'Approved' => 'themeSuccess',
                        'Pending' => 'themeWarning',
                        'Rejected' => 'themeDanger',
                        'In-Progress' => 'themePrimary',
                        default => 'themeInfo',
                    };
                    return '<span class="badge badge-' . $badgeClass . '">' . $status . '</span>';
                })
                ->editColumn('rank_status', function ($payroll_data) {
                    $hr_status = $payroll_data->hr_status;
                    $finance_status = $payroll_data->finance_status;
                    $gm_status = $payroll_data->gm_status;

                    $hr_badge = '<span class="badge badge-' . ($hr_status == 'Approved' ? 'themeSuccess' : ($hr_status == 'Pending' ? 'themeWarning' : ($hr_status == 'Rejected' ? 'themeDanger' : 'themeInfo'))) . '">' . $hr_status . '</span>';
                    $finance_badge = '<span class="badge badge-' . ($finance_status == 'Approved' ? 'themeSuccess' : ($finance_status == 'Pending' ? 'themeWarning' : ($finance_status == 'Rejected' ? 'themeDanger' : 'themeInfo'))) . '">' . $finance_status . '</span>';
                    $gm_badge = '<span class="badge badge-' . ($gm_status == 'Approved' ? 'themeSuccess' : ($gm_status == 'Pending' ? 'themeWarning' : ($gm_status == 'Rejected' ? 'themeDanger' : 'themeInfo'))) . '">' . $gm_status . '</span>';

                    return 'HR: ' . $hr_badge . '<br><br> Finance: ' . $finance_badge . '<br><br> GM: ' . $gm_badge;
                })

                ->addColumn('action', function ($payroll_data) {
                    $id = base64_encode($payroll_data->id);
                    return '
                        <div class="d-flex align-items-center">
                            <a href="'.route('people.advance-salary.show',$id).'" class="a-link edit-row-btn">
                               View Details
                            </a>
                        </div>';
                })
                ->rawColumns(['status','rank_status','action']) 
                ->make(true);
        }
    }

    public function show($id){

        if(Common::checkRouteWisePermission('people.advance-salary.index',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized access');
        }
        $id = base64_decode($id);
        $resort_id = $this->resort->resort_id;
        $page_title ='Salary Advance/Loan Request Approval';
        
        $rank = config('settings.Position_Rank');
        $current_rank = $this->resort->getEmployee->rank ?? null;
        $Dept_id = $this->resort->getEmployee->Dept_id ?? null;

        // Same effective-rank promotion as list() above — without it, no
        // real HR/Finance employee at this resort (raw rank rarely
        // literally 3/7) ever saw the Approve/Reject/Hold buttons below.
        if (!in_array($current_rank, [3, 7, 8], true)) {
            if (Common::isHRDepartment($Dept_id)) {
                $current_rank = 3;
            } elseif (Common::isFinanceDepartment($Dept_id)) {
                $current_rank = 7;
            }
        }
        $available_rank = $rank[$current_rank] ?? '';

        $isHR = ($available_rank === "HR");
        $isFinance = ($available_rank === "Finance");
        $isGM = ($available_rank === "GM");

        // Was: only the generic 'people.advance-salary.index' view-permission
        // tick above — not restricted to HR/Finance/GM specifically, so
        // anyone granted that tick (which can be assigned broadly) could
        // open any employee's advance/loan request by id, same gap as list().
        if (!$isHR && !$isFinance && !$isGM) {
            abort(403, 'Unauthorized access');
        }

        // Was unscoped — cross-tenant read of another resort's loan/advance
        // request (amount, guarantors, recovery schedule).
        $advance_salary = PayrollAdvance::with(['employee.resortAdmin','employee.position','employee.department'])->wherehas('employee.resortAdmin')->where('id',$id)->where('resort_id', $resort_id)->first();
        if (!$advance_salary) {
            abort(404, 'Advance salary request not found.');
        }
        $guarantors = PayrollAdvanceGuarantor::where('payroll_advance_id',$id)->get();
        $recovery_schedule = PayrollRecoverySchedule::where('payroll_advance_id',$id)->get();

        // attachments is JSON ([{Filename,Child_id}, ...], one row can hold
        // several files) written by the AWS/Wasabi upload flow
        // (RequestController::RequestStore) — the blade used to treat the
        // raw column value as if it were a plain filename (building a
        // local-path URL and printing the JSON itself as the link text),
        // never resolving the real Wasabi file at all. Same resolution the
        // mobile API's resolveAttachments() already does correctly.
        $resolvedAttachments = $advance_salary->PayrollAdvanceAttachment->flatMap(function ($row) {
            $decoded = json_decode((string) $row->attachments, true);
            return is_array($decoded) ? $decoded : [];
        })->map(function ($file) use ($resort_id) {
            $childId = $file['Child_id'] ?? null;
            $url = null;
            if ($childId) {
                try {
                    $aws = Common::GetAWSFile($childId, $resort_id);
                    if (!empty($aws['success'])) {
                        $url = $aws['NewURLshow'] ?? null;
                    }
                } catch (\Throwable $e) {
                    // leave url null for attachments that fail to resolve
                }
            }
            return ['filename' => $file['Filename'] ?? 'Attachment', 'url' => $url];
        })->values();

        $total_interest = 0;
        $actual_amount = 0;
        $total_recovery = 0;
        if($recovery_schedule){
            $total_interest = $recovery_schedule->sum('interest_amount');
            $actual_amount = $advance_salary->request_amount;
            $total_recovery = $actual_amount + $total_interest;

        }

        // Same month picker as the Repayment Tracker's edit row — lets HR/
        // Finance move a still-Pending installment to a different upcoming
        // month (e.g. April instead of March) via the same shared
        // AdvanceSalaryRepaymentTrackerController::update() endpoint.
        $availableMonths = Common::advanceSalaryAvailableMonths($id);

        return view('resorts.people.employee.advance-salary.show',compact('page_title','advance_salary','guarantors','recovery_schedule','total_interest','actual_amount','total_recovery','resolvedAttachments','isHR','isFinance','isGM','availableMonths'));
    }
    
    public function paymentReschedule(Request $request){
       
        $current_month = date('m');
        $current_year = date('Y');
        $total_months = $request->months;

        // Was unscoped — same PayrollAdvance IDOR pattern as show().
        $payroll_advance_data = PayrollAdvance::where('id', $request->advance_salary_id)
            ->where('resort_id', $this->resort->resort_id)
            ->first();
        if (!$payroll_advance_data) {
            return response()->json(['success' => false, 'message' => 'Advance salary request not found.'], 404);
        }
        $employee = Employee::where('id', $payroll_advance_data->employee_id)->first();
        $amount = $this->outstandingPrincipal($payroll_advance_data);   // QA H12: only what is still owed
        $total_months = max(1, (int) $total_months);

        $monthly_installment = round($amount / $total_months, 2);
        $remaining_balance = $amount;
        $month_year_array = [];

        // The requested amount is in whatever currency the employee picked
        // (payroll_advance.currency), but basic_salary is in the
        // employee's own basic_salary_currency — these were compared as
        // raw numbers with no conversion, so a 2000 MVR loan (667/month
        // over 3 months) failed against a $600 USD salary just because
        // 667 > 600 numerically, even though $600 USD is actually ~9,252
        // MVR at the resort's own rate — nowhere close to too high.
        // Normalize both to MVR via the same DollertoMVR rate used
        // everywhere else in this app before comparing.
        $rate = Common::getUsdToMvrRate();
        $toMvr = fn ($value, $currency) => strtoupper($currency ?: 'USD') === 'USD' ? $value * $rate : $value;
        $monthlyInstallmentMvr = $toMvr($monthly_installment, $payroll_advance_data->currency);
        $basicSalaryMvr = $toMvr($employee->basic_salary, $employee->basic_salary_currency);

        if ($monthlyInstallmentMvr > $basicSalaryMvr) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Monthly EMI cannot be greater than the employee\'s current salary.',
            ]);
        }

        $availableMonths = [];
        $currentMonth = Carbon::now();
        for ($i = 0; $i < 24; $i++) {
            $availableMonths[] = $currentMonth->copy()->addMonths($i)->format('F Y');
        }
       
        for ($i = 0; $i < $total_months; $i++) {
            $next_month = $current_month + $i + 1;
            $year = $current_year + floor(($next_month - 1) / 12);
            $month = ($next_month - 1) % 12 + 1;
            $month_name = Carbon::createFromDate($year, $month, 1)->format('F');

            $installment_amount = $monthly_installment;
            $remaining_balance -= $installment_amount;

            
            $month_year_array[] = [
                'month' => $month_name . ' ' . $year,
                'interest' => '',
                'installment_amount' => round($installment_amount,2),
                'remaining_balance' => round($remaining_balance)
            ];
        }

        $response = [
            'success' => true,
            'status' => 'success',
            'message' => 'Schedule generated successfully.',
            'data' => $month_year_array,
            'html' => view('resorts.people.employee.advance-salary.payment_schedule', compact('total_months', 'month_year_array','payroll_advance_data','availableMonths'))->render()
        ];
        return response()->json($response);

    }

    public function paymentRescheduleCalculate(Request $request){

        // Was unscoped — same PayrollAdvance IDOR pattern as show().
        $payroll_advance_data = PayrollAdvance::where('id', $request->data[0]['payrollAdvanceId'])
            ->where('resort_id', $this->resort->resort_id)
            ->first();
        if (!$payroll_advance_data) {
            return response()->json(['status' => 'error', 'message' => 'Advance salary request not found.'], 404);
        }

        $amount = $this->outstandingPrincipal($payroll_advance_data);   // QA H12: only what is still owed
        $total_months = count($request->data);
        $remaining_balance = $amount;
        $total_amount = 0;
        $total_interest = 0;
        $month_year_array = [];

         $availableMonths = [];
            $currentMonth = Carbon::now();
            for ($i = 0; $i < 24; $i++) {
                $availableMonths[] = $currentMonth->copy()->addMonths($i)->format('F Y');
            }

        foreach($request->data as $key => $value){
            $interest_rate = $value['interest'];
            $principal = $amount / $total_months;
            $interest_amount = ($remaining_balance * $interest_rate) / 100;
            $installment_amount = $principal + $interest_amount;
            $remaining_balance -= $principal;
            if ($key == $total_months - 1)
            {
                $remaining_balance = 0;
            } 

            $total_amount += $installment_amount;
            $total_interest += $interest_amount;

            $month_year_array[] = [
                'month' => $value['month'],
                'interest' => round($interest_rate, 2),
                'installment_amount' => round($installment_amount, 2),
                'remaining_balance' => round($remaining_balance, 2)
            ];
        }

        $response = [
            'status' => 'success',
            'message' => 'Schedule generated successfully.',
            'total_amount' => round($total_amount),
            'total_interest' => round($total_interest),
            'html' => view('resorts.people.employee.advance-salary.payment_schedule', compact('month_year_array','payroll_advance_data','availableMonths'))->render()
        ];
        return response()->json($response);
    }


    public function paymentRescheduleStore(Request $request){
        // Audit run-3 §5: rewriting a repayment schedule changes what payroll recovers — payroll access only (HR / Finance).
        if (!Common::canAccessPayroll()) {
            return response()->json(['success' => false, 'status' => 'error', 'message' => 'Unauthorized action.'], 403);
        }

        if(!isset($request->data) && empty($request->data)){
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Please generate schedule first.',
            ]);
        }
        $payrollAdvanceId = $request->data[0]['payrollAdvanceId'];
        // Was unscoped — same PayrollAdvance IDOR pattern as show().
        $payrollAdvance = PayrollAdvance::where('id', $payrollAdvanceId)
            ->where('resort_id', $this->resort->resort_id)
            ->first();
        if (!$payrollAdvance) {
            return response()->json(['success' => false, 'status' => 'error', 'message' => 'Advance salary request not found.'], 404);
        }
        if ($payrollAdvance->hr_status !== 'Approved') {
            return response()->json(['success' => false, 'status' => 'error', 'message' => 'The request must be approved before a repayment schedule is set.'], 422);
        }
        if ($payrollAdvance->status === 'Rejected') {
            return response()->json(['success' => false, 'status' => 'error', 'message' => 'This request was rejected.'], 422);
        }
        // QA H12: only the months and interest rates are taken from the page; every amount is worked out here, from
        // what is still owed (the request less the principal already recovered), with the same formula as
        // paymentRescheduleCalculate(). Was: posted amounts saved as-is, starting from the full request amount, so a
        // reschedule after some months were paid charged that money again.
        $request->validate([
            'data' => 'required|array|min:1|max:60',
            'data.*.month' => 'required|date_format:F Y',
            'data.*.interest' => 'nullable|numeric|min:0|max:100',
        ]);
        $months = array_map(fn ($v) => Carbon::createFromFormat('!F Y', $v['month'])->format('Y-m'), $request->data);
        if (count($months) !== count(array_unique($months))) {
            return response()->json(['success' => false, 'status' => 'error', 'message' => 'Each month can appear only once in the schedule.'], 422);
        }
        $outstanding = $this->outstandingPrincipal($payrollAdvance);
        if ($outstanding <= 0) {
            return response()->json(['success' => false, 'status' => 'error', 'message' => 'Nothing is left to recover on this request.'], 422);
        }

        DB::transaction(function () use ($request, $payrollAdvance, $payrollAdvanceId, $outstanding) {
            // A new schedule replaces the instalments not yet recovered; recovered (Paid) ones stay. Adding on top
            // doubled what payroll recovered each month.
            PayrollRecoverySchedule::where('payroll_advance_id', $payrollAdvanceId)->where('status', 'Pending')->delete();

            $n = count($request->data);
            $principalEach = round($outstanding / $n, 2);
            $remaining = $outstanding;
            foreach (array_values($request->data) as $i => $value) {
                $rate = (float) ($value['interest'] ?? 0);
                // The last month takes the rounding remainder, so the principals add up to exactly what is owed.
                $principal = $i === $n - 1 ? round($remaining, 2) : $principalEach;
                $interestAmount = round($remaining * $rate / 100, 2);
                $remaining = round($remaining - $principal, 2);
                PayrollRecoverySchedule::create([
                    'payroll_advance_id' => $payrollAdvanceId,
                    'employee_id' => $payrollAdvance->employee_id,
                    'repayment_date' => Carbon::createFromFormat('!F Y', $value['month'])->day(5)->format('Y-m-d'),
                    'amount' => round($principal + $interestAmount, 2),
                    'interest' => $rate,
                    'interest_amount' => $interestAmount,
                    'remaining_balance' => max(0, $remaining),
                    'status' => 'Pending',
                ]);
            }
        });

        // 🔔 Notify Employee 
        event(new ResortNotificationEvent(Common::nofitication(
            $this->resort->resort_id,
            10,
            $payrollAdvance->request_type . ' Repayment Schedule',
            "Your " . $payrollAdvance->request_type . " request for amount " . $payrollAdvance->request_amount . " has been accepted and the repayment schedule has been generated.",
            0,
            $payrollAdvance->employee_id,
            'People'
        )));

        $response = [
            'success' => true,
            'status' => 'success',
            'message' => 'Schedule generated successfully.',
            'redirect_url' => route('people.advance-salary.index'),
        ];
        return response()->json($response);
    }


    /** QA H12: principal still owed — the request less the principal already recovered by Paid instalments. */
    private function outstandingPrincipal(PayrollAdvance $advance): float
    {
        $recovered = PayrollRecoverySchedule::where('payroll_advance_id', $advance->id)->where('status', 'Paid')
            ->get(['amount', 'interest_amount'])->sum(fn ($r) => (float) $r->amount - (float) $r->interest_amount);
        return round(max(0, (float) $advance->request_amount - $recovered), 2);
    }

    // HR is the resort's single point of contact for a loan request, so it
    // stays looped in on every stage's outcome (its own, Finance's, GM's) —
    // not only notified when it's the one acting. Finance and GM get the
    // same treatment below — all 3 approval-chain departments see every
    // action taken on an application, not only their own step.
    private function notifyHR($payrollAdvance, $title, $message)
    {
        $hrEmployeeIds = Common::getResortHrEmployeeIds($this->resort->resort_id);
        foreach ($hrEmployeeIds as $hrId) {
            event(new ResortNotificationEvent(Common::nofitication(
                $this->resort->resort_id,
                10,
                $title,
                $message,
                0,
                $hrId,
                'People'
            )));
        }
    }

    private function notifyFinance($payrollAdvance, $title, $message)
    {
        $financeEmployeeIds = Common::getResortFinanceEmployeeIds($this->resort->resort_id);
        foreach ($financeEmployeeIds as $financeId) {
            event(new ResortNotificationEvent(Common::nofitication(
                $this->resort->resort_id,
                10,
                $title,
                $message,
                0,
                $financeId,
                'People'
            )));
        }
    }

    private function notifyGM($payrollAdvance, $title, $message)
    {
        $gmEmployeeIds = Common::getResortGmEmployeeIds($this->resort->resort_id);
        foreach ($gmEmployeeIds as $gmId) {
            event(new ResortNotificationEvent(Common::nofitication(
                $this->resort->resort_id,
                10,
                $title,
                $message,
                0,
                $gmId,
                'People'
            )));
        }
    }

    // In-app bell (ResortNotificationEvent above) doesn't reach the mobile
    // app — only Common::sendMobileNotification does the actual push.
    // skipDbInsert=true: the bell row is already written via the
    // nofitication() call alongside this one, so this only fires the push.
    private function notifyEmployeePush($payrollAdvance, $title, $message, $pageId)
    {
        Common::sendMobileNotification(
            $this->resort->resort_id,
            2,
            null,
            null,
            $title,
            $message,
            'People',
            [$payrollAdvance->employee_id],
            $payrollAdvance->id,
            true,
            $pageId
        );
    }

    // Update Status Handler
    public function updateStatus(Request $request){

        // Was unscoped — the approver-identity checks below only verify
        // the caller's OWN resort's HR/Finance/GM role, never that this
        // PayrollAdvance actually belongs to the caller's resort. A
        // genuine approver at Resort A could approve/reject a Resort B
        // advance by guessing its id.
        $payrollAdvance = PayrollAdvance::where('id', $request->advance_salary_id)
            ->where('resort_id', $this->resort->resort_id)
            ->first();

        $rank = config('settings.Position_Rank');
        $current_rank = $this->resort->GetEmployee->rank ?? null;
        $available_rank = $rank[$current_rank] ?? '';
  
        $isHR = ($available_rank === "HR"); 

        // Nobody approves their own advance/loan at any stage (HR, Finance or GM).
        if ($payrollAdvance && (int) $payrollAdvance->employee_id === (int) ($this->resort->GetEmployee->id ?? 0)) {
            return response()->json(['success' => false, 'status' => 'error', 'message' => 'You cannot approve or reject your own request.'], 403);
        }

        if($payrollAdvance){
            $employeeName = $payrollAdvance->employee->resortAdmin->full_name ?? 'the employee';
            // Every guarantor counts — `->guarantor` is only the most recently updated one.
            $guarantorStatuses = $payrollAdvance->guarantors()->pluck('status');

            if($request->action_by == 'hr' && $payrollAdvance->hr_status == 'Pending'){

                if($guarantorStatuses->contains('Pending')){
                    return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'Guarantor approval is pending.',
                    ]);
                }
                // HR check — check direct or via delegation. Raw rank=3
                // excluded any resort whose real HR employee isn't literally
                // rank 3 (e.g. HR-department HOD/EXCOM), incorrectly denying
                // the actual HR approver access to their own approval step.
                $hrEmployeeIds = Common::getResortHrEmployeeIds($this->resort->resort_id);
                $hr = in_array($this->resort->GetEmployee->id, $hrEmployeeIds, true) ? $this->resort->GetEmployee : null;
                if (!$hr) {
                    // Check if current user is a delegate for any HR employee on leave
                    $hrEmployees = $hrEmployeeIds;
                    foreach ($hrEmployees as $hrEmpId) {
                        if (\App\Helpers\Common::hasDelegationAuthority($this->resort->GetEmployee->id, $hrEmpId, $this->resort->resort_id)) {
                            $hr = Employee::find($hrEmpId);
                            break;
                        }
                    }
                }

                if (!$hr) {
                    return response()->json([
                        'success' => false,
                        'status' => 'error',
                        'message' => 'You are not authorized to approve this request as HR.',
                    ], 403);
                }

                if($request->status == 'Approved' ){
                    if($guarantorStatuses->contains(fn ($st) => $st !== 'Approved')){
                            return response()->json([
                                'success' => false,
                                'status' => 'error',
                                'message' => 'Guarantor is not Approved.',
                            ]);
                    }
                    // Signature snapshot — frozen HERE, at the moment this
                    // HR approver acts ($this->resort — the real logged-in
                    // actor, may differ from $hr via the delegation path
                    // above) — never re-derived later from the live
                    // ResortAdmin.signature_img.
                    $hrSignature = Common::snapshotSignature($this->resort->id, 'salary-advance', $payrollAdvance->id . '-hr');

                    $payrollAdvance->update([
                    'hr_status' => 'Approved',
                    'hr_approved_by' => $hr->id,
                    'hr_action_date' => Carbon::now(),
                    'status' => 'In-Progress',
                    'hr_signature_img' => $hrSignature['signature_img'] ?? null,
                    'hr_signature_name' => $hrSignature['name'] ?? null,
                    'hr_signed_at' => $hrSignature['timestamp'] ?? null,
                    ]);

                    
                    event(new ResortNotificationEvent(Common::nofitication(
                    $this->resort->resort_id,
                    10,
                    $payrollAdvance->request_type .' Approved',
                    " Your ".$payrollAdvance->request_type." request  for amount " . $payrollAdvance->request_amount . " has been Approved.",
                    0,
                    $payrollAdvance->employee_id,
                    'People'
                    )));

                    $this->notifyEmployeePush($payrollAdvance, $payrollAdvance->request_type . ' Approved', "Your {$payrollAdvance->request_type} request for amount {$payrollAdvance->request_amount} has been approved by HR.", 'advance-salary-hr-approved');

                    $this->notifyHR($payrollAdvance, $payrollAdvance->request_type . ' Approved (HR)', "HR approved {$employeeName}'s {$payrollAdvance->request_type} request for amount {$payrollAdvance->request_amount}.");
                    $this->notifyFinance($payrollAdvance, $payrollAdvance->request_type . ' Approved (HR)', "HR approved {$employeeName}'s {$payrollAdvance->request_type} request for amount {$payrollAdvance->request_amount}.");
                    $this->notifyGM($payrollAdvance, $payrollAdvance->request_type . ' Approved (HR)', "HR approved {$employeeName}'s {$payrollAdvance->request_type} request for amount {$payrollAdvance->request_amount}.");

                } elseif($request->status == 'Rejected'){
                    $payrollAdvance->update([
                    'hr_status' => 'Rejected',
                    'reject_reason' => $request->reject_reason,
                    'hr_approved_by' => $hr->id,
                    'status'=> 'Rejected',
                    'finance_action_date' => Carbon::now(),
                    ]);
                    //  // 🔔 Notify Employee
                    event(new ResortNotificationEvent(Common::nofitication(
                        $this->resort->resort_id,
                        10,
                        $payrollAdvance->request_type .' Rejected',
                        "❌ Your ".$payrollAdvance->request_type." request  for amount " . $payrollAdvance->request_amount . " has been rejected. for the reason: " . $request->reject_reason,
                        0,
                        $payrollAdvance->employee_id,
                        'People'
                    )));

                    $this->notifyHR($payrollAdvance, $payrollAdvance->request_type . ' Rejected (HR)', "HR rejected {$employeeName}'s {$payrollAdvance->request_type} request for amount {$payrollAdvance->request_amount}. Reason: {$request->reject_reason}");
                    $this->notifyFinance($payrollAdvance, $payrollAdvance->request_type . ' Rejected (HR)', "HR rejected {$employeeName}'s {$payrollAdvance->request_type} request for amount {$payrollAdvance->request_amount}. Reason: {$request->reject_reason}");
                    $this->notifyGM($payrollAdvance, $payrollAdvance->request_type . ' Rejected (HR)', "HR rejected {$employeeName}'s {$payrollAdvance->request_type} request for amount {$payrollAdvance->request_amount}. Reason: {$request->reject_reason}");

                }
            }elseif($request->action_by == 'finance' && $payrollAdvance->finance_status == 'Pending'){
                // QA H11: the order HR → Finance → GM is enforced here, not only by which buttons the page shows.
                if ($payrollAdvance->hr_status !== 'Approved' || $payrollAdvance->status === 'Rejected') {
                    return response()->json(['success' => false, 'status' => 'error', 'message' => 'HR must approve this request first.'], 422);
                }

                $financeManagerTitles = ['Director of Finance', 'Finance Manager'];
                $positionIds = ResortPosition::where('resort_id', $this->resort->resort_id)
                    ->whereIn('position_title', $financeManagerTitles)
                    ->pluck('id');

                // A Finance approver by title, or someone covering for one today. Was: the
                // lookup was filtered to the signed-in user, so a delegate never matched.
                $me = $this->resort->GetEmployee->id ?? null;
                $financeApprover = Employee::whereIn('position_id', $positionIds)
                    ->where('resort_id', $this->resort->resort_id)
                    ->get(['id'])
                    ->first(fn ($f) => $f->id == $me || \App\Helpers\Common::hasDelegationAuthority($me, $f->id, $this->resort->resort_id));
                if (!$financeApprover) {
                    return response()->json(['success' => false, 'status' => 'error', 'message' => 'You are not authorized to approve as Finance.'], 403);
                }

                if($request->status == 'Approved'){
                    $financeSignature = Common::snapshotSignature($this->resort->id, 'salary-advance', $payrollAdvance->id . '-finance');

                    $payrollAdvance->update([
                    'finance_status' => 'Approved',
                    'finance_approved_by' => $financeApprover->id,
                    'finance_action_date' => Carbon::now(),
                    'status' => 'In-Progress',
                    'finance_signature_img' => $financeSignature['signature_img'] ?? null,
                    'finance_signature_name' => $financeSignature['name'] ?? null,
                    'finance_signed_at' => $financeSignature['timestamp'] ?? null,
                    ]);

                    event(new ResortNotificationEvent(Common::nofitication(
                    $this->resort->resort_id,
                    10,
                    $payrollAdvance->request_type .' Approved',
                    " Your ".$payrollAdvance->request_type." request  for amount " . $payrollAdvance->request_amount . " has been Approved.",
                    0,
                    $payrollAdvance->employee_id,
                    'People'
                    )));

                    $this->notifyEmployeePush($payrollAdvance, $payrollAdvance->request_type . ' Approved', "Your {$payrollAdvance->request_type} request for amount {$payrollAdvance->request_amount} has been approved by Finance.", 'advance-salary-finance-approved');

                    $this->notifyHR($payrollAdvance, $payrollAdvance->request_type . ' Approved (Finance)', "Finance approved {$employeeName}'s {$payrollAdvance->request_type} request for amount {$payrollAdvance->request_amount}.");
                    $this->notifyFinance($payrollAdvance, $payrollAdvance->request_type . ' Approved (Finance)', "Finance approved {$employeeName}'s {$payrollAdvance->request_type} request for amount {$payrollAdvance->request_amount}.");
                    $this->notifyGM($payrollAdvance, $payrollAdvance->request_type . ' Approved (Finance)', "Finance approved {$employeeName}'s {$payrollAdvance->request_type} request for amount {$payrollAdvance->request_amount}.");

                } elseif($request->status == 'Rejected'){
                    // QA H11: a rejected request is not recovered — its not-yet-deducted instalments go.
                    PayrollRecoverySchedule::where('payroll_advance_id', $payrollAdvance->id)->where('status', 'Pending')->delete();
                    $payrollAdvance->update([
                        'finance_status' => 'Rejected',
                        'reject_reason' => $request->reject_reason,
                        'finance_approved_by' => $financeApprover->id,
                        'status'=> 'Rejected',
                        'finance_action_date' => Carbon::now(),
                    ]);
                    event(new ResortNotificationEvent(Common::nofitication(
                        $this->resort->resort_id,
                        10,
                        $payrollAdvance->request_type .' Rejected',
                        "❌ Your ".$payrollAdvance->request_type." request  for amount " . $payrollAdvance->request_amount . " has been rejected. for the reason: " . $request->reject_reason,
                        0,
                        $payrollAdvance->employee_id,
                        'People'
                    )));

                    $this->notifyHR($payrollAdvance, $payrollAdvance->request_type . ' Rejected (Finance)', "Finance rejected {$employeeName}'s {$payrollAdvance->request_type} request for amount {$payrollAdvance->request_amount}. Reason: {$request->reject_reason}");
                    $this->notifyFinance($payrollAdvance, $payrollAdvance->request_type . ' Rejected (Finance)', "Finance rejected {$employeeName}'s {$payrollAdvance->request_type} request for amount {$payrollAdvance->request_amount}. Reason: {$request->reject_reason}");
                    $this->notifyGM($payrollAdvance, $payrollAdvance->request_type . ' Rejected (Finance)', "Finance rejected {$employeeName}'s {$payrollAdvance->request_type} request for amount {$payrollAdvance->request_amount}. Reason: {$request->reject_reason}");

                }
            }elseif($request->action_by == 'gm' && $payrollAdvance->gm_status == 'Pending'){
                // QA H11: GM acts last, after HR and Finance.
                if ($payrollAdvance->hr_status !== 'Approved' || $payrollAdvance->finance_status !== 'Approved' || $payrollAdvance->status === 'Rejected') {
                    return response()->json(['success' => false, 'status' => 'error', 'message' => 'HR and Finance must approve this request first.'], 422);
                }

                // The GM, or someone covering for the GM today (same delegate bug as Finance above).
                $me = $this->resort->GetEmployee->id ?? null;
                $gmApprover = Employee::where('rank', 8)
                    ->where('resort_id', $this->resort->resort_id)
                    ->get(['id'])
                    ->first(fn ($g) => $g->id == $me || \App\Helpers\Common::hasDelegationAuthority($me, $g->id, $this->resort->resort_id));
                if (!$gmApprover) {
                    return response()->json(['success' => false, 'status' => 'error', 'message' => 'You are not authorized to approve as GM.'], 403);
                }

                // QA H11: was ->update(['status' => 'Pending']) on every instalment, approve or reject — instalments
                // already recovered (Paid) were reset and deducted again. Paid rows are never touched; payroll only
                // recovers once HR, Finance and GM have all approved (Common::recoverableInstalments).

                if($request->status == 'Approved'){
                    $gmSignature = Common::snapshotSignature($this->resort->id, 'salary-advance', $payrollAdvance->id . '-gm');

                    $payrollAdvance->update([
                        'gm_status' => 'Approved',
                        'gm_approved_by' => $gmApprover->id,
                        'status' => 'Approved',
                        'gm_action_date' => Carbon::now(),
                        'gm_signature_img' => $gmSignature['signature_img'] ?? null,
                        'gm_signature_name' => $gmSignature['name'] ?? null,
                        'gm_signed_at' => $gmSignature['timestamp'] ?? null,
                    ]);

                    event(new ResortNotificationEvent(Common::nofitication(
                    $this->resort->resort_id,
                    10,
                    $payrollAdvance->request_type .' Approved',
                    " Your ".$payrollAdvance->request_type." request  for amount " . $payrollAdvance->request_amount . " has been Approved.",
                    0,
                    $payrollAdvance->employee_id,
                    'People'
                    )));

                    $this->notifyEmployeePush($payrollAdvance, $payrollAdvance->request_type . ' Fully Approved', "Your {$payrollAdvance->request_type} request for amount {$payrollAdvance->request_amount} has been fully approved.", 'advance-salary-fully-approved');

                    $this->notifyHR($payrollAdvance, $payrollAdvance->request_type . ' Approved (GM)', "GM approved {$employeeName}'s {$payrollAdvance->request_type} request for amount {$payrollAdvance->request_amount}.");
                    $this->notifyFinance($payrollAdvance, $payrollAdvance->request_type . ' Approved (GM)', "GM approved {$employeeName}'s {$payrollAdvance->request_type} request for amount {$payrollAdvance->request_amount}.");
                    $this->notifyGM($payrollAdvance, $payrollAdvance->request_type . ' Approved (GM)', "GM approved {$employeeName}'s {$payrollAdvance->request_type} request for amount {$payrollAdvance->request_amount}.");

                } elseif($request->status == 'Rejected'){
                    PayrollRecoverySchedule::where('payroll_advance_id', $payrollAdvance->id)->where('status', 'Pending')->delete();   // QA H11
                    $payrollAdvance->update([
                    'gm_status' => 'Rejected',
                    'reject_reason' => $request->reject_reason,
                    'gm_approved_by' => $gmApprover->id,
                    'gm_action_date' => Carbon::now(),
                    'status'=> 'Rejected',
                    'action_date' => Carbon::now(),
                    ]);


                    event(new ResortNotificationEvent(Common::nofitication(
                    $this->resort->resort_id,
                    10,
                    $payrollAdvance->request_type .' Rejected',
                    "❌ Your ".$payrollAdvance->request_type." request  for amount " . $payrollAdvance->request_amount . " has been rejected. for the reason: " . $request->reject_reason,
                    0,
                    $payrollAdvance->employee_id,
                    'People'
                    )));

                    $this->notifyHR($payrollAdvance, $payrollAdvance->request_type . ' Rejected (GM)', "GM rejected {$employeeName}'s {$payrollAdvance->request_type} request for amount {$payrollAdvance->request_amount}. Reason: {$request->reject_reason}");
                    $this->notifyFinance($payrollAdvance, $payrollAdvance->request_type . ' Rejected (GM)', "GM rejected {$employeeName}'s {$payrollAdvance->request_type} request for amount {$payrollAdvance->request_amount}. Reason: {$request->reject_reason}");
                    $this->notifyGM($payrollAdvance, $payrollAdvance->request_type . ' Rejected (GM)', "GM rejected {$employeeName}'s {$payrollAdvance->request_type} request for amount {$payrollAdvance->request_amount}. Reason: {$request->reject_reason}");
                }
            }

        }

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Status updated successfully.',
            'redirect_url' => route('people.advance-salary.index'),
        ]);

    }

    /**
     * Approval record PDF — §6.9 of the e-signature spec. Available at
     * any point in the chain (shows whichever stages have signed so far),
     * not gated to fully-approved only, since HR/Finance/GM may each want
     * a record of their own stage.
     */
    public function downloadApprovalPdf($id)
    {
        // R11-M5: same HR / Finance / GM gate as index() and show().
        $emp = $this->resort->getEmployee ?? null;
        $current_rank = $emp->rank ?? null;
        if (!in_array((int) $current_rank, [3, 7, 8], true)) {
            $current_rank = Common::isHRDepartment($emp->Dept_id ?? null) ? 3 : (Common::isFinanceDepartment($emp->Dept_id ?? null) ? 7 : $current_rank);
        }
        if (!in_array(config('settings.Position_Rank')[$current_rank] ?? '', ['HR', 'Finance', 'GM'], true)) {
            abort(403, 'Unauthorized access');
        }
        $payrollAdvance = PayrollAdvance::with(['employee.resortAdmin', 'employee.department', 'employee.position'])
            ->where('id', $id)
            ->where('resort_id', $this->resort->resort_id)
            ->firstOrFail();

        $signatures = [];
        foreach (['hr' => 'HR', 'finance' => 'Finance', 'gm' => 'GM'] as $prefix => $label) {
            $name = $payrollAdvance->{$prefix . '_signature_name'} ?? null;
            if ($name) {
                $signatures[] = [
                    'name'          => $name,
                    'signature_img' => $payrollAdvance->{$prefix . '_signature_img'} ?? null,
                    'timestamp'     => $payrollAdvance->{$prefix . '_signed_at'} ?? null,
                ];
            }
        }

        $letterhead = Common::getLetterheadData($this->resort->resort_id);
        if (empty($signatures)) {
            $signatures[] = [
                'name'          => $letterhead['signatoryName'] ?: 'Human Resources Department',
                'signature_img' => null,
                'timestamp'     => null,
            ];
        }

        $resort = Resort::find($this->resort->resort_id);

        $pdf = Pdf::loadView('resorts.people.employee.advance-salary.approval_pdf', [
            'payrollAdvance' => $payrollAdvance,
            'resort'         => $resort,
            'resortLogo'     => Common::GetResortLogo($this->resort->resort_id),
            'letterhead'     => $letterhead,
            'signatures'     => $signatures,
        ])->setPaper('a4', 'portrait');
        $pdf->getDomPDF()->getOptions()->set('isRemoteEnabled', true);

        return $pdf->download('Salary_Advance_Approval_' . $payrollAdvance->id . '.pdf');
    }

}
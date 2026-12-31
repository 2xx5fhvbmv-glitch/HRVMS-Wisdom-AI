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
use App\Models\ResortDepartment;
use App\Models\ResortPosition;
use Barryvdh\DomPDF\Facade\Pdf;
use Auth;
use Config;
use Common;
use DB;
use Carbon\Carbon;

class AdvanceSalaryRepaymentTrackerController extends Controller
{
    public $resort;
    public function __construct()
    {
        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;

    }

    /**
     * Repayment tracker is an HR/Finance ops tool — no GM approval stage
     * lives here (unlike AdvanceSalaryController's HR->Finance->GM chain),
     * so Common::canAccessPayroll() (HR/Finance/master admin) is the right
     * fit. Every method here had zero role check before — resort-scoped
     * writes were still open to any portal user of any rank.
     */
    private function requireHrFinanceAccess()
    {
        if (!Common::canAccessPayroll($this->resort->GetEmployee ?? null)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        return null;
    }

    public function index()
    {
        if (!Common::canAccessPayroll($this->resort->GetEmployee ?? null)) {
            abort(403, 'Unauthorized access');
        }

        $page_title ='Loan & Salary Advance Repayment Tracker';
        $resort_id = $this->resort->resort_id;
        $resort = $this->resort;
          
        $positions = ResortPosition::where('resort_id',$resort->resort_id)->where('status','active')->get();
        $departments = ResortDepartment::where('resort_id',$resort->resort_id)->where('status','active')->get();

        return view('resorts.people.employee.advance-salary-repayment-tracker.list',compact('page_title','resort_id','positions','departments'));
    }

    public function list(Request $request)
    {
        if ($deny = $this->requireHrFinanceAccess()) return $deny;

        if($request->ajax())
        {
            $resort_id = $this->resort->resort_id;
            

            $query = PayrollAdvance::where('resort_id',$resort_id)->where('status','Approved')->with(['employee.resortAdmin','employee.position','employee.department','payrollRecoverySchedule'])
                            ->whereHas('employee.resortAdmin');
                            
                      
            if ($request->search != null) {
               $searchTerm = $request->search;
               $query->whereHas('employee', function ($q) use ($request,$searchTerm) {
                    $q->whereHas('resortAdmin',function($Qname) use ($searchTerm){
                         $Qname->where('id', 'LIKE', "%{$searchTerm}%")
                         ->orWhere('first_name', 'LIKE', "%{$searchTerm}%")
                                   ->orWhere('last_name', 'LIKE', "%{$searchTerm}%")
                                   ->orWhere(DB::raw("CONCAT(first_name, ' ', last_name)"), 'LIKE', "%{$searchTerm}%");
                    });
               });
            }
            if ($request->department) {
                $query->whereHas('employee', function ($q) use ($request) {
                        $q->where('Dept_id', $request->department);
                });
            }

            if ($request->position) {
                $query->whereHas('employee', function ($q) use ($request) {
                        $q->where('Position_id', $request->position);
                });
            }
            
            if($request->status != null){
                $query->where('recovery_status',$request->status);
            }
                            
            $payroll_data = $query->get();
        

            return datatables()->of($payroll_data)
                ->addColumn('Emp_id', function ($payroll_data) {
                    return $payroll_data->employee->Emp_id;
                })
                ->addColumn('employee_name', function ($payroll_data) {
                    return $payroll_data->employee->resortAdmin->full_name;
                })
                ->addColumn('position', function ($payroll_data) {
                    return $payroll_data->employee->position->position_title;
                })
                ->addColumn('department', function ($payroll_data) {
                    return $payroll_data->employee->department->name;
                })
                ->editColumn('request_amount', function ($payroll_data) {
                    return Common::formatRequestCurrency($payroll_data->request_amount, $payroll_data->currency ?: 'USD');
                })
                ->addColumn('last_payment', function ($payroll_data) {
                    $last_payment = $payroll_data->payrollRecoverySchedule->where('status','Paid')->last();
                    if ($last_payment) {
                        return Carbon::parse($last_payment->repayment_date)->format('F');
                    }else {
                        return '-';
                    }   
                })

                ->editColumn('recovery_status', function ($payroll_data) {
                    $status = $payroll_data->recovery_status;
                    return '<span class="badge badge-' . ($status == 'Completed' ? 'themeSuccess' : ($status == 'Pending' || $status == 'In Progress' ? 'themeWarning' : ($status == 'Rejected' ? 'themeDanger' : ($status == 'Scheduled' ? 'themeSkyblue' : 'themeInfo')))) . '">' . $status . '</span>';
                })
            
                ->addColumn('action', function ($payroll_data) {
                    $id = base64_encode($payroll_data->id);
                    return '
                        <div class="d-flex align-items-center">
                            <a href="'.route('people.advance-salary-repayment-tracker.show',$id).'" class="a-link edit-row-btn">
                               View Details
                            </a>
                        </div>';
                })
                ->rawColumns(['last_payment','recovery_status','action']) 
                ->make(true);
        }
    }

    public function show($id){
        if(Common::checkRouteWisePermission('people.advance-salary-repayment-tracker.index',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized access');
        }
        // Was: only the generic view-permission tick above, not restricted
        // to HR/Finance specifically — same gap as AdvanceSalaryController::show().
        if (!Common::canAccessPayroll($this->resort->GetEmployee ?? null)) {
            abort(403, 'Unauthorized access');
        }
        $id = base64_decode($id);
        $resort_id = $this->resort->resort_id;
        $page_title ='Salary Advance/Loan Request Approval';

        $availableMonths = Common::advanceSalaryAvailableMonths($id);
        $payrollAdvance =  PayrollAdvance::where('resort_id',$resort_id)->where('id',$id)->with(['employee.resortAdmin','employee.position','employee.department','payrollRecoverySchedule','hrApprover','financeApprover','gmApprover'])
                            ->whereHas('employee.resortAdmin')->first();
                            
        return view('resorts.people.employee.advance-salary-repayment-tracker.show',compact('page_title','payrollAdvance','availableMonths'));
    }
    

    // Update recovery payment Data — shared by this page's own Edit row
    // and the advance-salary show page's Repayment Schedule table (same
    // PayrollRecoverySchedule rows, same edit rules).
    public function update(Request $request){
        if ($deny = $this->requireHrFinanceAccess()) return $deny;

        // Tenant-scope the lookup — schedule_id is a raw row id with no
        // other check, so without this any resort-admin could edit another
        // resort's live repayment schedule by guessing/enumerating ids.
        $recovery_schedule = PayrollRecoverySchedule::where('id', $request->schedule_id)
            ->whereHas('employee', function ($q) {
                $q->where('resort_id', $this->resort->resort_id);
            })
            ->first();

        if ($recovery_schedule) {
            // Already-deducted installments are done — the payroll run that
            // paid them is in the past, so moving their month now would
            // rewrite history without touching the actual payroll record.
            if ($recovery_schedule->status !== 'Pending') {
                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'This installment has already been paid and can no longer be changed.',
                ]);
            }

            // QA M8: an instalment is a positive amount no larger than what is still owed on the advance (all its
            // Pending instalments, this one included). Was: any value saved — a negative one would increase pay.
            $stillOwed = (float) PayrollRecoverySchedule::where('payroll_advance_id', $recovery_schedule->payroll_advance_id)
                ->where('status', 'Pending')->sum('amount');
            $validator = Validator::make($request->all(), [
                'repayment_date' => 'required|date_format:F Y',
                'amount' => 'required|numeric|gt:0|max:' . round($stillOwed, 2),
            ], ['amount.max' => 'The instalment cannot be more than the ' . number_format($stillOwed, 2) . ' still owed on this advance.']);
            if ($validator->fails()) {
                return response()->json(['success' => false, 'status' => 'error', 'message' => $validator->errors()->first()]);   // 200 like this method's other refusals: both pages read it in success()
            }
            // '!' — without it a month name parsed on the 29th-31st took today's day and overflowed into the next month.
            $chosenMonth = Carbon::createFromFormat('!F Y', $request->repayment_date);

            $check_recovery_schedule = PayrollRecoverySchedule::where('payroll_advance_id', $recovery_schedule->payroll_advance_id)
                ->whereYear('repayment_date', $chosenMonth->year)
                ->whereMonth('repayment_date', $chosenMonth->month)
                ->where('id', '!=', $request->schedule_id)
                ->first();

            $month_date = $chosenMonth->copy()->startOfMonth()->format('Y-m-d');

            if (!$check_recovery_schedule) {
                $recovery_schedule->repayment_date = $month_date;
                $recovery_schedule->amount = round((float) $request->amount, 2);
                $recovery_schedule->save();

                try {
                    Common::notifyEmployees(
                        $this->resort->resort_id,
                        [$recovery_schedule->employee_id],
                        'Loan Repayment Installment Updated',
                        "Your loan/salary advance repayment installment for {$request->repayment_date} has been updated.",
                        'People Management',
                        $recovery_schedule->payroll_advance_id
                    );
                } catch (\Exception $e) {
                    \Log::warning('Repayment installment notification failed: ' . $e->getMessage());
                }
            }else{

                return response()->json([
                    'success' => false,
                    'status' => 'error',
                    'message' => 'A recovery schedule for this month already exists. Please select a different month.',
                ]);
            }
        }else{
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Recovery schedule not found.',
            ]);
        }

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Recovery payment updated successfully.',
        ]);

    }

    public function addNote(Request $request){
        if ($deny = $this->requireHrFinanceAccess()) return $deny;

        // Was unscoped — contrasts with update() right above, which
        // explicitly tenant-scopes via whereHas('employee', resort_id).
        $recovery_schedule = PayrollRecoverySchedule::where('id', $request->schedule_id)
            ->whereHas('employee', function ($q) {
                $q->where('resort_id', $this->resort->resort_id);
            })
            ->first();
        if ($recovery_schedule) {
            $recovery_schedule->remark = $request->remark;
            $recovery_schedule->save();

            try {
                Common::notifyEmployees(
                    $this->resort->resort_id,
                    [$recovery_schedule->employee_id],
                    'Loan Repayment Note Added',
                    "A note was added to your loan/salary advance repayment schedule.",
                    'People Management',
                    $recovery_schedule->payroll_advance_id
                );
            } catch (\Exception $e) {
                \Log::warning('Repayment note notification failed: ' . $e->getMessage());
            }
        }else{
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Recovery schedule not found.',
            ]);
        }
        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Remark added successfully.',
        ]);
    }

    public function markAsComplete(Request $request,$id){
        if ($deny = $this->requireHrFinanceAccess()) return $deny;

        $id = base64_decode($id);
        // Was unscoped.
        $payrollAdvance = PayrollAdvance::where('id', $id)->where('resort_id', $this->resort->resort_id)->first();
        if ($payrollAdvance) {

            $payrollAdvance->recovery_status = 'Completed';
            $payrollAdvance->action_date = Carbon::now();
            $payrollAdvance->save();

            try {
                Common::notifyEmployees(
                    $this->resort->resort_id,
                    [$payrollAdvance->employee_id],
                    'Loan Fully Repaid',
                    "Your {$payrollAdvance->request_type} of {$payrollAdvance->request_amount} has been marked as fully repaid.",
                    'People Management',
                    $payrollAdvance->id
                );
            } catch (\Exception $e) {
                \Log::warning('Loan repaid notification failed: ' . $e->getMessage());
            }

            return redirect()->route('people.advance-salary-repayment-tracker.show', base64_encode($payrollAdvance->id))
                ->with('success', 'Salary advance marked as completed successfully.');
        
            
        }
        return redirect()->back()
            ->with('error', 'Salary advance not found.');
    }

     public function downloadPdf($id)
    {
        if (!Common::canAccessPayroll($this->resort->GetEmployee ?? null)) {
            abort(403, 'Unauthorized access');
        }

        $id = base64_decode($id);
        // Was unscoped — downloaded another resort's employee loan details
        // as a PDF.
        $payrollAdvance = PayrollAdvance::with([
            'employee.resortAdmin',
            'employee.position',
            'employee.department',
            'payrollRecoverySchedule'
        ])->where('resort_id', $this->resort->resort_id)->findOrFail($id);


        $pdf = Pdf::loadView('resorts.people.employee.advance-salary-repayment-tracker.pdf-report', [
            'payrollAdvance' => $payrollAdvance,
        ]);

        return $pdf->download('repayment-details-'.$payrollAdvance->id.'.pdf');
    }
}
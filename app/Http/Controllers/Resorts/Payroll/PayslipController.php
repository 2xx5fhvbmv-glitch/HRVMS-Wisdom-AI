<?php

namespace App\Http\Controllers\Resorts\Payroll;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;

use Maatwebsite\Excel\Facades\Excel;
use App\Models\Earnings;
use App\Models\Deduction;
use App\Models\PayrollConfig;
use App\Models\PublicHoliday;
use App\Models\Employee;
use App\Models\EmployeeLeave;
use App\Models\LeaveCategory;
use App\Models\ResortDepartment;
use App\Models\ParentAttendace;
use App\Models\ResortPosition;
use App\Models\ResortSection;
use App\Models\Payment;
use App\Models\ResortSiteSettings;
use App\Models\Payroll;
use App\Models\PayrollDeduction;
use App\Models\PayrollEmployees;
use App\Models\PayrollReview;
use App\Models\PayrollServiceCharge;
use App\Models\PayrollTimeAndAttendance;
use App\Models\FinalSettlement;
use App\Models\FinalSettlementApproval;
use App\Models\FinalSettlementDeductions;
use App\Models\EmployeeResignation;
use App\Models\FinalSettlementEarnings;
use App\Models\EmployeePromotion;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use App\Services\FinalSettlementService;
use App\Services\Payroll\RamadanAllowance;

use App\Mail\SharePayslipMail; // Import your Mailable class
use App\Mail\FinalSettlementMail;
use Auth;
use Config;
use DB;
use Common;
use Carbon\Carbon;

class PayslipController extends Controller
{
    public $resort;
    public function __construct()
    {
        // P-01: payslips and final settlements are HR/Finance only.
        // approveFinalSettlement/getFinalSettlementApprovalStatus carry their
        // own per-step approver checks the GM must pass through, so they're
        // excluded from this blanket gate. The GM is the last approver, so the
        // list and the review page let the GM in too (abortUnlessSettlementReader),
        // for settlements that were sent for approval only.
        $this->middleware('payroll.access')->except(['approveFinalSettlement', 'getFinalSettlementApprovalStatus',
            'settlementList', 'getSettlements', 'review']);
        $this->middleware(fn ($request, $next) => \App\Models\ResortSiteSettings::withRun(null, fn () => $next($request)));

        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;
    }

    public function index(Request $request)
    {
        $page_title ='Payslip';
        $resort_id = $this->resort->resort_id;
        $employees = Employee::with('resortAdmin')->where('resort_id',$resort_id)->get();
        $positions = ResortPosition::where('status','active')->where('resort_id',$resort_id)->get();
        $departments = ResortDepartment::where('status','active')->where('resort_id',$resort_id)->get();
        return view('resorts.payroll.payslip.index',compact('page_title','positions','departments','employees'));
    }

    public function getEmployees(Request $request)
    {
        // Use the controller's resolved resort context, not auth()->user()
        // which uses the default guard and can return a master/cross-resort
        // user whose resort_id leaks the wrong resort's employees.
        $resort_id = $this->resort->resort_id;
        $query = Employee::with(['resortAdmin', 'position', 'department'])
            ->where('resort_id', $resort_id)
            ->whereIn('status', ['Active', 'Probationary','Resigned']);

        if ($request->searchTerm) {
            $query->where(function ($q) use ($request) {
                $q->whereHas('resortAdmin', function ($q2) use ($request) {
                    $q2->where('first_name', 'LIKE', "%{$request->searchTerm}%")
                    ->orWhere('last_name', 'LIKE', "%{$request->searchTerm}%");
                })->orWhereHas('department', function ($q2) use ($request) {
                    $q2->where('name', 'LIKE', "%{$request->searchTerm}%");
                })->orWhereHas('position', function ($q2) use ($request) {
                    $q2->where('position_title', 'LIKE', "%{$request->searchTerm}%");
                })->orWhereHas('resortAdmin', function ($q2) use ($request) {
                    $q2->where('email', 'LIKE', "%{$request->searchTerm}%");
                });
            });
        }

        if ($request->department) {
            $query->where('Dept_id', $request->department);
        }

        if ($request->position) {
            $query->orwhere('Position_id', $request->position);
        }

        $query = $query->get();
    

        $datatable = datatables()->of($query)
        ->addColumn('employee', function ($employee) {
            return [
                'first_name' => $employee->resortAdmin->first_name ?? 'N/A',
                'last_name' => $employee->resortAdmin->last_name ?? 'N/A',
                'profile_picture' => Common::getResortUserPicture($employee->Admin_Parent_id),
                'gender' => $employee->resortAdmin->gender ?? null,
                'emp_id' => $employee->Emp_id,
            ];
        })
        ->addColumn('position', function ($employee) {
            return [
                'postion_title' => $employee->position->position_title ?? 'N/A',
                'position_code' => $employee->position->code ?? 'N/A',
            ];
        })
        ->addColumn('department', function ($employee) {
            return [
                'department_name' => $employee->department->name ?? 'N/A',
                'department_code' => $employee->department->code ?? 'N/A',
            ];
        })
        ->addColumn('email', function ($employee) {
            return [
                'email' => $employee->resortAdmin->email ?? 'N/A',
            ];
        })
        
        ->rawColumns(['id', 'employee', 'position', 'department'])
        ->make(true);

        // ✅ Inject totalChecked into the JSON response
        $jsonData = $datatable->getData();

        return response()->json($jsonData);
    }

    public function viewPayslip(Request $request)
    {
        $employeeId = $request->employee_id;
        $month = $request->month;
        $year = $request->year;
        $resort_id = $this->resort->resort_id;

        // Employee must belong to this resort before we even look at payroll.
        $employeeExists = Employee::where('id', $employeeId)->where('resort_id', $resort_id)->exists();
        if (!$employeeExists) {
            return response()->json(['success' => false, 'message' => 'Payslip not found']);
        }

        // Locked runs only (Payroll::PAYSLIP_STATUSES) — a draft/pending run is not a payslip yet.
        $payroll = Payroll::join('payroll_employees as pe', 'pe.payroll_id', '=', 'payroll.id')
            ->where('pe.employee_id', $employeeId)
            ->where('payroll.resort_id', $resort_id)
            ->where('payroll.payroll_category', 'Permanent')
            ->where(function($q) use ($month, $year) {
                $q->where(function($q2) use ($month, $year) {
                    $q2->whereMonth('payroll.end_date', $month)->whereYear('payroll.end_date', $year);
                })->orWhere(function($q2) use ($month, $year) {
                    $q2->whereMonth('payroll.start_date', $month)->whereYear('payroll.start_date', $year);
                });
            })
            ->whereIn('payroll.status', Payroll::PAYSLIP_STATUSES)
            ->orderByDesc('payroll.id')
            ->first();

        if (!$payroll) {
            return response()->json(['success' => false, 'message' => 'Payslip not found']);
        }

        // Store data in session
        session([
            'payslip_employee_id' => $employeeId,
            'payslip_month' => $month,
            'payslip_year' => $year
        ]);

        return response()->json(['success' => true]);
    }

    public function showPayslip(Request $request)
    {
        $employeeId = session('payslip_employee_id');
        $month = session('payslip_month');
        $year = session('payslip_year');
        $resort_id = $this->resort->resort_id;

        // dd($employeeId,$month, $year );

        $employee = Employee::with('resortAdmin')->where('id', $employeeId)->where('resort_id', $resort_id)->first();
        if (!$employee) {
            return redirect()->back()->with('error', 'Employee not found.');
        }

        // dd($employeeId,$year,$month);
        // Fetch payroll details for the selected month & year
        // $payroll = Payroll::join('payroll_employees as pe','pe.payroll_id','=','payroll.id')
        // ->join('employees as e','e.id','=','pe.employee_id')
        // ->join('resort_admins as ra','ra.id','=','e.Admin_Parent_id')
        // ->join('resort_positions as rp','rp.id','=','e.Position_id')
        // ->join('resort_departments as rd','rd.id','=','e.Dept_id')
        // ->join('employee_bank_details as ebd','ebd.employee_id','=','e.id')
        // ->join('payroll_deductions as pd','pd.payroll_id','=','payroll.id')
        // ->join('payroll_reviews as pr','pr.payroll_id','=','payroll.id')
        // ->join('payroll_review_allowances as pra','pra.payroll_review_id','=','pr.id')
        // ->join('payroll_service_charges as psc','psc.payroll_id','=','payroll.id')
        // ->where('pe.employee_id',$employeeId)
        // ->where('psc.employee_id',$employeeId)
        // ->where('pr.employee_id',$employeeId)
        // ->where('pd.employee_id',$employeeId)
        // ->whereMonth('payroll.start_date', $month)
        // ->whereYear('payroll.end_date', $year)
        // ->select(
        //     'payroll.*','pr.*',
        //     'pra.*',
        //     'ra.first_name',
        //     'ra.last_name',
        //     'ra.profile_picture',
        //     'ra.id as admin_id',
        //     'rp.position_title as position',
        //     'rd.name as department',
        //     'e.joining_date',
        //     'e.Emp_id',
        //     'e.payment_mode',
        //     'ebd.bank_name',
        //     'ebd.bank_branch',
        //     'ebd.account_type','ebd.IFSC_BIC','ebd.account_holder_name','ebd.account_no','ebd.IBAN',
        //     'psc.total_working_days',
        //     'psc.service_charge_amount',
        //     'pd.ewt',
        //     'pd.staff_shop',
        //     'pd.pension',
        //     'pd.attendance_deduction',
        //     'pd.city_ledger',
        //     'pd.other',
        // )
        // ->first();

        $page_title = "View Payslip";
        $payroll = Payroll::with([
            'employees' => function($query) use ($employeeId) {
                $query->where('employee_id', $employeeId);
            },
            'employees.employee.resortAdmin',
            'employees.employee.department',
            'employees.employee.position',
            'employees.employee.bankDetails',
            'reviews' => function($query) use ($employeeId) {
                $query->where('employee_id', $employeeId);
            },
            'reviews.allowances',
            'deductions' => function($query) use ($employeeId) {
                $query->where('employee_id', $employeeId);
            },
            'serviceCharges' => function($query) use ($employeeId) {
                $query->where('employee_id', $employeeId);
            },
            'timeAndAttendances' => function($query) use ($employeeId) {
                $query->where('employee_id', $employeeId);
            }
        ])
        ->where('resort_id', $resort_id)
        ->where('payroll_category', 'Permanent')
        ->where(function($q) use ($month, $year) {
            // Match by end_date month/year (payroll is identified by its end period)
            $q->where(function($q2) use ($month, $year) {
                $q2->whereMonth('end_date', $month)->whereYear('end_date', $year);
            })
            // Also try start_date in case user selected the start month
            ->orWhere(function($q2) use ($month, $year) {
                $q2->whereMonth('start_date', $month)->whereYear('start_date', $year);
            });
        })
        ->whereHas('employees', function($query) use ($employeeId) {
            $query->where('employee_id', $employeeId);
        })
        ->whereIn('status', Payroll::PAYSLIP_STATUSES)
        ->orderByDesc('id')
        ->first();
        // dd($payroll);
        if (!$payroll) {
            return redirect()->back()->with('error', 'Payslip not found for the selected month and year.');
        }
        \App\Models\ResortSiteSettings::useRun($payroll);   // shown at the run's own rate; reset by the constructor's middleware

        // Generate the payslip view URL dynamically
        return view('resorts.payroll.payslip.payslip', compact('payroll','page_title'));
    }

    // public function sharePayslip(Request $request)
    // {
    //     $employeeId = $request->employee_id;
    //     $month = $request->month;
    //     $year = $request->year;

    //     // Fetch Employee Email
    //     $employee = Employee::with('resortAdmin')->find($employeeId);
    //     if (!$employee || !$employee->resortAdmin) {
    //         return response()->json(['success' => false, 'message' => 'Employee not found.']);
    //     }

    //     $email = $employee->resortAdmin->email;
        
    //     // Generate Payslip URL
    //     $payslipUrl = route('payslip.show', ['employee_id' => $employeeId, 'month' => $month, 'year' => $year]);

    //     // Send Email (Using Laravel Mail)
    //     try {
    //         Mail::to($email)->send(new SharePayslipMail($employee, $payslipUrl));
    //         return response()->json(['success' => true, 'message' => 'Payslip shared successfully.']);
    //     } catch (\Exception $e) {
    //         return response()->json(['success' => false, 'message' => 'Failed to send email.']);
    //     }
    // }

    public function sharePayslip(Request $request)
    {
        set_time_limit(180);

        $employeeId = $request->employee_id;
        $month = $request->month;
        $year = $request->year;
        $resort_id = $this->resort->resort_id;

        $employee = Employee::with(['resortAdmin', 'position', 'department', 'bankDetails'])
            ->where('id', $employeeId)
            ->where('resort_id', $resort_id)
            ->first();

        if (!$employee || !$employee->resortAdmin) {
            return response()->json(['success' => false, 'message' => 'Employee not found or not assigned to any organization.']);
        }

        $payroll = Payroll::with([
            'employees' => fn($q) => $q->where('employee_id', $employeeId),
            'employees.employee.resortAdmin',
            'employees.employee.department',
            'employees.employee.position',
            'employees.employee.bankDetails',
            'reviews' => fn($q) => $q->where('employee_id', $employeeId),
            'reviews.allowances',
            'deductions' => fn($q) => $q->where('employee_id', $employeeId),
            'serviceCharges' => fn($q) => $q->where('employee_id', $employeeId),
            'timeAndAttendances' => fn($q) => $q->where('employee_id', $employeeId)
        ])
            ->where('resort_id', $resort_id)
            ->where('payroll_category', 'Permanent')
            // QA M6: the same period lookup as showPayslip() — by end month/year, or start month/year. Was start
            // month with END year, so a period spanning a year end (16 Dec - 15 Jan) was "not found".
            ->where(fn ($q) => $q->where(fn ($q2) => $q2->whereMonth('end_date', $month)->whereYear('end_date', $year))
                ->orWhere(fn ($q2) => $q2->whereMonth('start_date', $month)->whereYear('start_date', $year)))
            ->whereHas('employees', fn($q) => $q->where('employee_id', $employeeId))
            ->whereIn('status', Payroll::PAYSLIP_STATUSES)
            ->orderByDesc('id')
            ->first();

        if (!$payroll) {
            return response()->json(['success' => false, 'message' => 'Payroll record not found.']);
        }
        \App\Models\ResortSiteSettings::useRun($payroll);

        try {
            $review = $payroll->reviews->first();
            $serviceCharge = $payroll->serviceCharges->first();
            $deductions = $payroll->deductions->first();

            $earnedSalary = optional($review)->earned_salary ?? 0;
            $deductionAmount = optional($deductions)->total_deductions ?? 0;
            $serviceAmount = optional($serviceCharge)->amount ?? 0;

            $net_salary = optional($review)->net_salary ?? ($earnedSalary - $deductionAmount + $serviceAmount);
            // QA M5: the run's figures are in the organization's display currency, not always USD.
            $siteSettings = \App\Models\ResortSiteSettings::where('resort_id', $resort_id)->first();
            $currencyCode = ($siteSettings->currency ?? 'Dollar') === 'MVR' ? 'MVR' : 'USD';
            $usdToMvr = (float) ($siteSettings->DollertoMVR ?? 0) ?: 15.42;

            // Generate PDF
            $pdf = Pdf::loadView('resorts.payroll.payslip.payslip-view', compact(
                'employee', 'payroll', 'net_salary', 'earnedSalary', 'deductions', 'review', 'serviceCharge', 'currencyCode', 'usdToMvr'
            ));

            // Save the PDF temporarily
            $fileName = 'Payslip-' . $employee->resortAdmin->first_name . '-' . $month . '-' . $year . '.pdf';
            $pdfPath = storage_path('app/' . $fileName);
            $pdf->save($pdfPath);

            // Send the email
            if (file_exists($pdfPath)) {
                // Temp copy only — never leave payslips in storage/app (R11-H1).
                try {
                    Mail::to($employee->resortAdmin->email)->send(new SharePayslipMail($employee, $month, $year, $pdfPath, $fileName));
                } finally {
                    @unlink($pdfPath);
                }
                return response()->json(['success' => true, 'message' => 'Payslip shared successfully.']);

            } else {
                // Log or return error
                \Log::error("Payslip PDF not found at $pdfPath");
                return response()->json(['success' => false, 'message' => 'Payslip PDF not found at'. $pdfPath]);

            }

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to send email.',
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function finalsettlement(Request $request)
    {
        // P-01: dead check removed — the route name it checked
        // ('payslip.finalsettlement') was never registered, so this always
        // passed. Access is now enforced by the payroll.access middleware
        // in __construct().
        $page_title ='Full and Final Settlement';
        $resort_id = $this->resort->resort_id;
        // employee.position/employee.department eager-loaded alongside the
        // existing resortAdmin so the employee-picker dropdown can show
        // position/department per row without an N+1 (Blade previously only
        // had resortAdmin loaded).
        $employees = EmployeeResignation::with(['employee.resortAdmin', 'employee.position', 'employee.department'])->where('resort_id',$resort_id)->where('status','Approved')->where('full_and_final_settlement','no')->get();
        $positions = ResortPosition::where('status','active')->where('resort_id',$resort_id)->get();
        $departments = ResortDepartment::where('status','active')->where('resort_id',$resort_id)->get();
        $deductions = Deduction::where('resort_id',$resort_id)->get();
        $earnings = Earnings::where('resort_id',$resort_id)->get();
        // Batch-fetched profile pictures for the employee-picker dropdown —
        // one query for the whole list instead of Common::getResortUserPicture()
        // called per row (same N+1 fix pattern the batch helper's own
        // docblock documents for the identical shape elsewhere).
        $employeePictures = Common::getResortUserPicturesBatch(
            $employees->pluck('employee.resortAdmin.id')->filter()->values()->all()
        );

        // Optional pre-select when deep-linked from Exit Clearance "Full
        // And Final Settlement" button — that view passes `?empId=` as a
        // base64 of the employees.id. Validate the id is actually in the
        // approved-resignation list for this resort so we don't preselect
        // an unrelated employee. The blade reads $preselectedEmployeeId
        // to mark the matching <option selected> and to fire the existing
        // getEmpDetails() AJAX onload so all the salary/leave/pension
        // fields auto-populate.
        $preselectedEmployeeId = null;
        if ($request->filled('empId')) {
            $decoded = base64_decode((string) $request->empId, true);
            if ($decoded !== false && ctype_digit((string) $decoded)) {
                $candidate = (int) $decoded;
                if ($employees->contains(fn($r) => optional($r->employee)->id === $candidate)) {
                    $preselectedEmployeeId = $candidate;
                }
            }
        }
        // Display currency — driven by the resort's site setting,
        // which is the same value the top-right currency switcher
        // toggles. The view renders all (XXX) labels and the JS
        // converts the canonical MVR values to USD when the resort
        // is configured for USD display.
        $displayCurrency   = Common::GetResortCurrencySymbol();          // '$' or 'MVR'
        $displayCurrencyCode = $displayCurrency === '$' ? 'USD' : 'MVR';
        $dollarToMvr       = (float) (\App\Models\ResortSiteSettings::where('resort_id', $resort_id)->value('DollertoMVR') ?: 15.42);

        return view('resorts.payroll.payslip.fullandfinalsettlement',compact(
            'page_title','positions','departments','employees','deductions','earnings','preselectedEmployeeId',
            'displayCurrency','displayCurrencyCode','dollarToMvr','employeePictures'
        ));
    }

    public function getEmployeeDetails(Request $request, FinalSettlementService $settlementService)
    {
        $resort_id = $this->resort->resort_id;
        $employee = Employee::where('id', $request->employee_id)
            ->where('resort_id', $resort_id)
            ->with(['resortAdmin', 'position', 'department','section','resignation','allowance','advancedPaymentRecovey'])
            ->first();
    
        if (!$employee) {
            return response()->json(["success" => false, "message" => "Employee not found."]);
        }
        // dd($employee);

        $payrollData = $settlementService->calculateFinalMonthData($employee, $resort_id);
        // dd($payrollData);
       
        // dd( $totalAllocatedDays,$totalAvailableDays);
        $formattedHireddate = $employee->joining_date ? Carbon::createFromFormat('Y-m-d', $employee->joining_date)->format('d M Y') : null;
        // Last Promotion Date — only counts APPROVED promotions, ordered by
        // effective_date desc. Pending or Rejected rows shouldn't show up as
        // "last promotion" on the Initiate Promotion screen.
        $last_promotion = EmployeePromotion::where('employee_id', $request->employee_id)
            ->where('status', 'Approved')
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->first();
        $formattedLastPromotionDate = ($last_promotion && $last_promotion->effective_date)
            ? Carbon::parse($last_promotion->effective_date)->format('d M Y')
            : null;
        // Spread the entire service payload so EVERY field the service
        // exposes flows through to the JS — notice-period rule data,
        // EWT/TIN compliance flags, leave breakdown, attendance window,
        // loan/advance buckets, etc. The previous hand-picked list
        // silently dropped half the fields the F&F view depends on,
        // making them all read as 0 / "not configured" / empty on the
        // page even when the service computed them correctly.
        //
        // Fields that aren't from the service (employee profile,
        // promotion date, route URLs) layered on top via array_merge.
        $employeeMeta = [
            "emp_id"             => $employee->Emp_id,
            "full_name"          => $employee->resortAdmin->full_name,
            "profile_picture"    => Common::getResortUserPicture($employee->resortAdmin->id),
            "gender"             => $employee->resortAdmin->gender,
            "position"           => $employee->position->position_title ?? "N/A",
            "department"         => $employee->department->name ?? "N/A",
            "resignation_date"   => $employee->resignation->resignation_date ?? "N/A",
            "last_working_day"   => $employee->resignation->last_working_day ?? "N/A",
            "dept_id"            => $employee->department->id ?? 'N/A',
            "pos_id"             => $employee->position->id ?? 'N/A',
            "section"            => $employee->section->name ?? null,
            "section_id"         => $employee->section->id ?? null,
            "hired_date"         => $formattedHireddate ?? "N/A",
            "basic_salary"       => $employee->basic_salary ?? "N/A",
            "benefit_grid_level" => $employee->benefit_grid_level ?? "N/A",
            "benefit_grid_url"   => $employee->benefit_grid_level ? route("benefit.grid.view", ['level' => $employee->benefit_grid_level]) : null,
            "job_desc_url"       => $employee->position->id ? route("job.description.by.position", ['posId' => $employee->position->id]) : null,
            "last_promotion_date"=> $formattedLastPromotionDate,
            "payment_mode"       => $employee->payment_mode ?? 'Cash',
            // Back-compat alias: the JS reads `allowances_mvr` in the
            // allowance-breakdown table (the service emits the same
            // value as `total_allowances_mvr`). Keep both keys so the
            // alias isn't a regression while new code uses the
            // canonical name.
            'allowances_mvr'     => $payrollData['total_allowances_mvr'] ?? 0,
            'final_month_days'   => $payrollData['total_days'] ?? 0,
        ];

        // N3: HR may pay this Ramadan's allowance with the settlement; never ticked by the system.
        $settlementId = (int) FinalSettlement::where('employee_id', $employee->id)->value('id');
        $employeeMeta['ramadan'] = $this->ramadanOffer($employee, $settlementId) + [
            'selected' => $settlementId && DB::table('ramadan_allowances')->where('final_settlement_id', $settlementId)->exists(),
        ];

        return response()->json([
            "success" => true,
            "data"    => array_merge($payrollData, $employeeMeta),
        ]);
    }

    /** N3: the leaver's Ramadan allowance per the benefit grid, for the Ramadan nearest to the last working day. */
    private function ramadanOffer(Employee $employee, int $settlementId = 0): array
    {
        $lastDay = $employee->resignation->last_working_day ?? null;
        $ramadan = RamadanAllowance::nearest($lastDay ? Carbon::parse($lastDay)->startOfDay() : Carbon::today());
        $row = RamadanAllowance::rows((int) $employee->resort_id, [$employee->id], $ramadan['year'], null, $settlementId ?: null)->first();
        return [
            'year' => $ramadan['year'], 'starts' => $ramadan['starts']->format('d M Y'), 'eligible' => $row['status'] === 'eligible',
            'reason' => $row['status'] === 'not_covered' ? 'The benefit grid does not include this employee' : $row['reason'],
            'amount' => $row['amount'], 'currency' => $row['currency'], 'amount_mvr' => $row['amount_mvr'],
        ];
    }

    public function store(Request $request)
    {
        // Lock guard: a finalized F&F can't be re-edited. The form on
        // /resort/final-settlement is normally hidden behind a list-page
        // click, but a stale tab or a direct POST would otherwise sail
        // through updateOrCreate() and silently rewrite the row.
        $existing = FinalSettlement::where('employee_id', $request->input('select_emp'))
            ->whereHas('employee', function ($q) {
                $q->where('resort_id', $this->resort->resort_id);
            })
            ->first();
        if ($existing && $existing->status === 'finalized') {
            return response()->json([
                'success' => false,
                'message' => 'This settlement is already finalized and cannot be re-submitted. '
                    . 'Open it from /resort/final-settlement/list to view the locked record.',
            ], 422);
        }

        $validated = $request->validate([
            'select_emp' => [
                'required',
                Rule::exists('employees', 'id')->where('resort_id', $this->resort->resort_id),
            ],
            // Basic, earned salary, overtime, allowances, pension, EWT and loan recovery are worked out on the
            // server below (FinalSettlementService) — the browser's copies of them are ignored (audit H17).
            // HR's own inputs: service charge, the leave days to pay, extra deduction rows.
            'service_charge' => 'required|numeric|min:0',
            'payment_mode' => 'nullable|string',
            'reference_no' => 'nullable|string',
            'doc_date' => 'nullable|date',
            'allowances' => 'nullable|string', // JSON string
            'deductions' => 'nullable|string', // JSON string
            'last_working_date' => 'nullable|date',
            // Per-row leave breakdown HR locked in on the F&F page. JSON
            // array of {leave_type, available_days, encashable_days,
            // amount_mvr, is_encashable}. Stored as a frozen snapshot so
            // the review page renders HR's signed-off values instead of
            // re-running the live accrual calc each visit.
            'leave_breakdown_json' => 'nullable|string',
            'ramadan_allowance' => 'nullable|boolean',   // N3: only whether to pay it; the amount is the grid's
        ]);

        $deductions = json_decode($request->input('deductions'), true) ?? [];

        $employee = Employee::where('id', $validated['select_emp'])
            ->where('resort_id', $this->resort->resort_id)
            ->firstOrFail();
        $settings = ResortSiteSettings::where('resort_id', $this->resort->resort_id)->first();
        $usdToMvr = $settings->DollertoMVR ?? 15.42; // fallback rate

        // Standardise every stored monetary value to the EMPLOYEE'S currency
        // (basic_salary_currency). The previous store mixed units — custom
        // deductions converted to MVR, pension/tax/loan left in display
        // currency, notice_period_charge omitted entirely — producing nonsense
        // values like the "-531.76 MVR" reported on the list against a
        // review that read "-60.40 USD". One canonical currency per row,
        // unit suffix derived from the employee on display.
        $payCurrency = strtoupper((string) ($employee->basic_salary_currency ?? 'MVR'));
        // Convert any amount in `mvr|usd` to $payCurrency.
        $toPayCurrency = function ($amount, $unit) use ($payCurrency, $usdToMvr) {
            $unit = strtoupper($unit ?? $payCurrency);
            if ($unit === $payCurrency || $usdToMvr <= 0) return (float) $amount;
            if ($unit === 'USD' && $payCurrency === 'MVR') return (float) $amount * $usdToMvr;
            if ($unit === 'MVR' && $payCurrency === 'USD') return (float) $amount / $usdToMvr;
            return (float) $amount;
        };

        $convertedDeductions = [];
        foreach ($deductions as $deduction) {
            $amount = max(0, floatval($deduction['amount'] ?? 0));
            $unit   = strtolower($deduction['unit'] ?? strtolower($payCurrency));
            // Store amount IN payCurrency (matches the rest of the row).
            $converted = $toPayCurrency($amount, $unit);
            $convertedDeductions[] = [
                'deduction_id'    => $deduction['id'],
                'amount'          => round($converted, 2),
                'original_amount' => $amount,
                'amount_unit'     => $unit,
            ];
        }

        DB::beginTransaction();
        try {
            // Every computed figure comes from the F&F service (MVR) and is converted to the pay currency here.
            $calc = (new FinalSettlementService())->calculateFinalMonthData($employee, $this->resort->resort_id);
            $fromMvr = fn ($mvr) => round($toPayCurrency((float) $mvr, 'MVR'), 2);

            // HR's inputs. Service charge is typed in the organization's display currency.
            $displayUnit = Common::GetResortCurrencySymbol() === '$' ? 'USD' : 'MVR';
            $serviceCharge = round($toPayCurrency((float) $validated['service_charge'], $displayUnit), 2);
            // Leave rows: HR chooses the days; the amount is days × the server's daily rate.
            $leaveRows = json_decode((string) ($validated['leave_breakdown_json'] ?? ''), true);
            if (is_array($leaveRows) && $leaveRows) {
                $leaveRows = array_values(array_map(function ($row) use ($calc) {
                    $days = max(0, (float) ($row['available_days'] ?? 0));
                    $encashable = ($row['is_encashable'] ?? true) !== false ? max(0, (float) ($row['encashable_days'] ?? $days)) : 0.0;
                    return [
                        'leave_type' => (string) ($row['leave_type'] ?? 'Leave'),
                        'available_days' => $days,
                        'encashable_days' => $encashable,
                        'amount_mvr' => round($encashable * (float) ($calc['daily_salary'] ?? 0), 2),
                        'is_encashable' => $encashable > 0,
                    ];
                }, array_filter($leaveRows, 'is_array')));
                $leaveBalance = array_sum(array_column($leaveRows, 'available_days'));
                $leaveEncashmentMvr = array_sum(array_column($leaveRows, 'amount_mvr'));
            } else {
                $leaveRows = null;
                $leaveBalance = (float) ($calc['leave_balance'] ?? 0);
                $leaveEncashmentMvr = (float) ($calc['leave_encashment'] ?? 0);
            }

            $earnedSalary    = $fromMvr($calc['proratedBasic'] ?? 0);
            $otAmount        = $fromMvr($calc['total_ot_amount'] ?? 0);
            $leaveEncashment = $fromMvr($leaveEncashmentMvr);
            $allowanceRows   = collect($calc['allowances'] ?? [])->map(fn ($a) => ['id' => $a['id'], 'amount' => $fromMvr($a['converted_amount'] ?? 0)]);
            $ramadan = !empty($validated['ramadan_allowance']) ? $this->ramadanOffer($employee, (int) ($existing->id ?? 0)) : null;
            if ($ramadan && !$ramadan['eligible']) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Ramadan allowance cannot be paid: ' . $ramadan['reason'] . '.'], 422);
            }
            $ramadanMvr = (float) ($ramadan['amount_mvr'] ?? 0);
            $ramadanAllowance = RamadanAllowance::cents((float) $toPayCurrency($ramadanMvr, 'MVR'));
            $totalEarnings   = round($earnedSalary + $otAmount + $allowanceRows->sum('amount') + $serviceCharge + $leaveEncashment + $ramadanAllowance, 2);

            // EWT on the settlement's taxable pay plus the service charge HR entered and the Ramadan allowance (taxable, as in the run).
            $serviceMvr = $payCurrency === 'USD' ? $serviceCharge * $usdToMvr : $serviceCharge;
            $taxMvr = (float) Common::calculateEWT((float) ($calc['taxable_income'] ?? 0) + $serviceMvr + $ramadanMvr, (int) $this->resort->resort_id);
            $tax = $fromMvr($taxMvr);
            $pension = $fromMvr($calc['pension'] ?? 0);           // Maldivians only (service)
            $loanPayment = $fromMvr($calc['loan_recovery'] ?? 0);
            $noticeChargeStored = $fromMvr($calc['notice_period_charge_mvr'] ?? 0);
            $customDedTotal = collect($convertedDeductions)->sum('amount');
            $totalDeductions = round($tax + $pension + $loanPayment + $noticeChargeStored + $customDedTotal, 2);
            $netPay = round($totalEarnings - $totalDeductions, 2);

            $reference = 'FS-' . now()->format('Ym') . '-' . str_pad($employee->Emp_id, 4, '0', STR_PAD_LEFT);

            // Saving is always a draft (C1): submit() sends it for approval. A re-save while it is awaiting
            // approval changes the figures, so the approvals already given no longer apply (H17).
            $finalSettlement = FinalSettlement::updateOrCreate(
                ['employee_id' => $validated['select_emp']],
                [
                    'pension' => $pension,
                    'employer_pension' => $fromMvr($calc['employer_pension'] ?? 0),
                    'tax' => $tax,
                    'leave_balance' => round($leaveBalance, 2),
                    'leave_encashment' => $leaveEncashment,
                    'loan_payment' => $loanPayment,
                    'recovery_schedule_ids' => json_encode($calc['recovery_schedule_ids'] ?? []),
                    'basic_salary' => $fromMvr($calc['basic_salary_mvr'] ?? 0),
                    'earned_salary' => $earnedSalary,
                    'ot_amount' => $otAmount,
                    'notice_period_charge' => $noticeChargeStored,
                    'worked_days' => $calc['worked_days'] ?? null,
                    'total_earnings' => $totalEarnings,
                    'service_charge' => $serviceCharge,
                    'ramadan_allowance' => $ramadanAllowance,
                    'payment_mode' => $validated['payment_mode'] ?? null,
                    // Both date columns are MySQL `date` typed; normalise whatever the form ships to Y-m-d.
                    'doc_date'          => $this->normaliseDateForDb($validated['doc_date'] ?? null)
                                            ?? now()->format('Y-m-d'),
                    'reference_no' => $reference,
                    'total_deductions' => $totalDeductions,
                    'net_pay' => $netPay,
                    'last_working_date' => $this->normaliseDateForDb($validated['last_working_date'] ?? null),
                    // Frozen per-row leave breakdown (days HR chose, server amounts) for the review page.
                    'leave_breakdown_json' => $leaveRows ? json_encode($leaveRows) : null,
                    'status' => 'draft',
                ]
            );
            FinalSettlementApproval::where('final_settlement_id', $finalSettlement->id)->delete();

            // Once per Ramadan, whichever pays it first: the unique key refuses a second one.
            DB::table('ramadan_allowances')->where('final_settlement_id', $finalSettlement->id)->delete();
            if ($ramadan) {
                DB::table('ramadan_allowances')->insert(['resort_id' => $employee->resort_id, 'employee_id' => $employee->id,
                    'hijri_year' => $ramadan['year'], 'final_settlement_id' => $finalSettlement->id, 'amount' => $ramadan['amount'],
                    'currency' => $ramadan['currency'], 'created_by' => Auth::guard('resort-admin')->id(), 'created_at' => now(), 'updated_at' => now()]);
            }

            // Refresh deductions
            FinalSettlementDeductions::where('final_settlement_id', $finalSettlement->id)->delete();

            foreach ($convertedDeductions as $ded) {
                FinalSettlementDeductions::create([
                    'final_settlement_id' => $finalSettlement->id,
                    'deduction_id' => $ded['deduction_id'],
                    'amount' => $ded['amount'], // in the pay currency
                    'amount_unit' => $payCurrency,
                ]);
            }

            // Refresh earnings
            FinalSettlementEarnings::where('final_settlement_id', $finalSettlement->id)->delete();

            // The employee's allowances, pro-rated by the service, in the pay currency.
            foreach ($allowanceRows as $earn) {
                FinalSettlementEarnings::create([
                    'final_settlement_id' => $finalSettlement->id,
                    'earning_id' => $earn['id'],
                    'amount' => $earn['amount'],
                    'amount_unit' => $payCurrency,
                ]);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Final settlement saved successfully.',
                'final_settlement_id' => $finalSettlement->id
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Failed to save final settlement.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }


    /** HR/Finance read every settlement; the GM only those sent for approval. True when the reader is that GM. */
    private function abortUnlessSettlementReader(): bool
    {
        if (Common::canAccessPayroll()) {
            return false;
        }
        abort_unless((Common::getEmployeeRankPosition($this->resort->GetEmployee)['rank'] ?? null) === 'GM', 403);
        return true;
    }

    public function review($id)
    {
        $asGm = $this->abortUnlessSettlementReader();
        $page_title = 'Review Final Settlement';
        $finalSettlement = FinalSettlement::with([
            'employee.resortAdmin',
            'employee.division',
            'employee.department',
            'employee.position',
            // Bank record drives the Bank Name + Account Number block on the
            // review page (was hardcoded to a single placeholder before).
            'employee.bankDetails',
            // Resignation reason header on the review page —
            // previously a lazy fetch + null deref crashed when reason was
            // missing; eager-load + optional() in the view handles it.
            'employee.resignation.reason_title',
            'earnings',
            'deductions',
        ])
        ->whereHas('employee', function ($q) {
            $q->where('resort_id', $this->resort->resort_id);
        })
        ->when($asGm, fn ($q) => $q->has('approvals'))
        ->findOrFail($id);
        $today = Carbon::now();
        // dd($finalSettlement->employee->resignation->reason_title->reason);
        $service = new FinalSettlementService();
        $calculated = $service->calculateFinalMonthData($finalSettlement->employee, $this->resort->resort_id);
        $leaveBalances = $service->getLeaveBalance($finalSettlement->employee, $this->resort->resort_id);
        // dd($calculated,$leaveBalances);
        return view('resorts.payroll.payslip.final_settlement_review', compact(
            'finalSettlement',
            'calculated',
            'leaveBalances',
            'today', // ✅ Pass the $today variable
            'page_title',
        ));
    }

    /**
     * Coerce a date string from the F&F form (which posts whatever
     * formatBackendDate produced — ISO, "d M Y", or d/m/Y) into the
     * Y-m-d shape MySQL's `date` columns accept. Returns null when the
     * value is empty or unparseable (so a busted input lands as NULL
     * instead of the "30 Nov -0001" Carbon default that previously
     * leaked onto the review page).
     */
    private function normaliseDateForDb($raw): ?string
    {
        if (empty($raw)) {
            return null;
        }
        try {
            return Carbon::parse($raw)->format('Y-m-d');
        } catch (\Throwable $e) {
            // Fallback: try d/m/Y explicitly before giving up — Carbon
            // can't auto-parse the slash-form in non-US locales.
            try {
                return Carbon::createFromFormat('d/m/Y', $raw)->format('Y-m-d');
            } catch (\Throwable $e2) {
                return null;
            }
        }
    }

    /**
     * Defensive sanitiser for the leave_breakdown_json payload posted
     * from the F&F page. Drops anything that doesn't parse as a JSON
     * array so a malformed body lands as NULL (review then falls back
     * to live getLeaveBalance) instead of breaking the JSON column.
     */
    private function normaliseLeaveBreakdownJson($raw): ?string
    {
        if (empty($raw)) {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        return json_encode(array_values($decoded));
    }

    public function getDaysOffForEmployee($employeeId, $month, $year)
    {
        // Get all attendance records for the employee in the given month and year
        $attendanceRecords = DB::table('parent_attendaces')
            ->where('Emp_id', $employeeId)
            ->whereYear('date', $year)
            ->whereMonth('date', $month)
            ->where('status', 'DayOff')  // Only count dayoffs
            ->count();

        return $attendanceRecords;
    }
    /**
     * Final submission of settlement data.
     */
    /**
     * §6.2 of the e-signature spec — was a single one-shot finalize.
     * Now sends the settlement through a per-stage HR → Finance → GM
     * approval chain (final_settlement_approvals, shaped like the
     * existing PayrollApproval 3-step chain — see
     * PayrollController::sendForApproval()/approvePayroll()) before it
     * actually finalizes. Re-sendable after a rejection (updateOrCreate
     * resets all 3 rows to pending), same as sendForApproval()'s pattern.
     */
    public function submit(Request $request)
    {
        $finalSettlement = FinalSettlement::whereHas('employee', function ($q) {
                $q->where('resort_id', $this->resort->resort_id);
            })
            ->find($request->final_settlement_id);

        if (!$finalSettlement) {
            return response()->json(['success' => false, 'message' => 'No settlement record found.'], 404);
        }

        // Idempotency: once a settlement is finalized it can't be
        // re-submitted, and a settlement already mid-chain shouldn't have
        // its approval rows reset by a stray double-click.
        if ($finalSettlement->status === 'finalized') {
            return response()->json([
                'success' => false,
                'message' => 'This settlement is already finalized and cannot be re-submitted.',
            ], 422);
        }
        if ($finalSettlement->status === 'review') {
            return response()->json([
                'success' => false,
                'message' => 'This settlement is already awaiting approval.',
            ], 422);
        }
        // Drafts from before the server worked out the figures (or whose figures could not be pre-filled) have no earned salary.
        if ($finalSettlement->earned_salary === null) {
            return response()->json([
                'success' => false,
                'message' => 'Open this settlement and save it again first, so its figures are worked out.',
            ], 422);
        }

        \DB::beginTransaction();
        try {
            // The figures were worked out and frozen on the server when the settlement was saved (store());
            // totals posted by the review page are not taken (audit H17).
            $finalSettlement->update(['status' => 'review']);

            $resortId = $this->resort->resort_id;
            $approvalChain = [
                ['step_order' => 1, 'role_title' => 'HR EXCOM'],
                ['step_order' => 2, 'role_title' => 'Finance EXCOM'],
                ['step_order' => 3, 'role_title' => 'GM'],
            ];
            foreach ($approvalChain as $step) {
                FinalSettlementApproval::updateOrCreate(
                    ['final_settlement_id' => $finalSettlement->id, 'step_order' => $step['step_order']],
                    [
                        'resort_id' => $resortId,
                        'role_title' => $step['role_title'],
                        'status' => 'pending',
                        'approver_id' => null,
                        'approver_name' => null,
                        'remarks' => null,
                        'approved_at' => null,
                        'signature_img' => null,
                        'signature_name' => null,
                        'signed_at' => null,
                    ]
                );
            }

            \DB::commit();
        } catch (\Throwable $e) {
            \DB::rollBack();
            \Log::error('F&F submit failed', [
                'final_settlement_id' => $finalSettlement->id,
                'error' => $e->getMessage(),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to send settlement for approval: ' . $e->getMessage(),
            ], 500);
        }

        // Notify the first approver (HR EXCOM) — mirrors
        // PayrollController::sendForApproval()'s notifyApprover() call.
        try {
            $hrIds = Common::getResortHrEmployeeIds($this->resort->resort_id);
            if (!empty($hrIds)) {
                Common::notifyEmployees(
                    $this->resort->resort_id,
                    $hrIds,
                    'Final Settlement Awaiting Approval',
                    'A full and final settlement (Ref: ' . ($finalSettlement->reference_no ?? '-') . ') is awaiting your approval.',
                    'Payroll',
                    $finalSettlement->id
                );
            }
        } catch (\Exception $e) {
            \Log::warning('F&F send-for-approval notification failed: ' . $e->getMessage());
        }

        return response()->json(['success' => true, 'message' => 'Final settlement sent for approval (HR → Finance → GM).']);
    }

    /**
     * Determine which approval step a user can approve based on their
     * role — same rank/department mapping as
     * PayrollController::getApprovalStepForUser(), just HR-first instead
     * of Finance-first (step order here is HR → Finance → GM, matching
     * the sequence Budget/Vacancy approvals already use elsewhere in
     * this app, vs Payroll's own Finance → HR → GM).
     */
    private function getFinalSettlementApprovalStep($rankPosition)
    {
        if (!$rankPosition) return null;
        $rank = $rankPosition['rank'];
        $position = $rankPosition['position'];

        if ($rank === 'EXCOM' && $position === 'HR') return 1;
        if ($rank === 'EXCOM' && $position === 'Finance') return 2;
        if ($rank === 'GM') return 3;

        return null;
    }

    /**
     * Approve or reject the final settlement at the current step —
     * mirrors PayrollController::approvePayroll() exactly (sequential
     * gate, single shared action resolving the step from the caller's own
     * rank/department), plus a per-stage frozen signature snapshot
     * (Common::snapshotSignature()) that Payroll's own chain doesn't
     * capture. Once all 3 steps are approved, this is what actually
     * finalizes the settlement (loan-recovery marking + PDF/email
     * dispatch) — submit() above only starts the chain.
     */
    public function approveFinalSettlement(Request $request)
    {
        $finalSettlementId = $request->final_settlement_id;
        $resortId = $this->resort->resort_id;

        $finalSettlement = FinalSettlement::whereHas('employee', function ($q) use ($resortId) {
                $q->where('resort_id', $resortId);
            })
            ->find($finalSettlementId);

        if (!$finalSettlement) {
            return response()->json(['success' => false, 'message' => 'No settlement record found.'], 404);
        }

        $currentAdmin = Auth::guard('resort-admin')->user();
        $employee = $currentAdmin->GetEmployee ?? null;
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Employee not found.'], 403);
        }

        $rankPosition = Common::getEmployeeRankPosition($employee);
        $approvalStep = $this->getFinalSettlementApprovalStep($rankPosition);
        if (!$approvalStep) {
            return response()->json(['success' => false, 'message' => 'You are not authorized to approve this settlement.'], 403);
        }

        // resort_id scoped so a HR/Finance/GM whose rank matches the step
        // can't act on another resort's pending row by guessing the id.
        $approval = FinalSettlementApproval::where('final_settlement_id', $finalSettlementId)
            ->where('resort_id', $resortId)
            ->where('step_order', $approvalStep)
            ->where('status', 'pending')
            ->first();

        if (!$approval) {
            return response()->json(['success' => false, 'message' => 'This step is not pending your approval.'], 400);
        }

        $previousPending = FinalSettlementApproval::where('final_settlement_id', $finalSettlementId)
            ->where('step_order', '<', $approvalStep)
            ->where('status', '!=', 'approved')
            ->exists();
        if ($previousPending) {
            return response()->json(['success' => false, 'message' => 'Previous approval steps must be completed first.'], 400);
        }

        $isReject = $request->action === 'reject';

        // Signature snapshot — only an Approve represents this person
        // actually signing off. Frozen HERE, at the moment they act —
        // never re-derived later from the live ResortAdmin.signature_img.
        $signatureFields = [];
        if (!$isReject) {
            $signatureFields = Common::snapshotSignature($currentAdmin->id, 'final-settlement', $approval->id);
        }

        $approval->update([
            'status' => $isReject ? 'rejected' : 'approved',
            'approver_id' => $employee->id,
            'approver_name' => trim($currentAdmin->first_name . ' ' . $currentAdmin->last_name),
            'remarks' => $request->remarks,
            'approved_at' => now(),
            'signature_img' => $signatureFields['signature_img'] ?? null,
            'signature_name' => $signatureFields['name'] ?? null,
            'signed_at' => $signatureFields['timestamp'] ?? null,
        ]);

        $approverName = trim($currentAdmin->first_name . ' ' . $currentAdmin->last_name);

        if ($isReject) {
            $finalSettlement->update(['status' => 'draft']);
            try {
                $preparer = Employee::where('resort_id', $resortId)->where('rank', 5)->first();
                if ($preparer) {
                    Common::notifyEmployees(
                        $resortId,
                        [$preparer->id],
                        'Final Settlement Rejected',
                        "Settlement (Ref: {$finalSettlement->reference_no}) was rejected by {$approverName}. Reason: " . ($request->remarks ?? 'No reason provided'),
                        'Payroll',
                        $finalSettlement->id
                    );
                }
            } catch (\Exception $e) {
                \Log::warning('F&F rejection notification failed: ' . $e->getMessage());
            }
            return response()->json(['success' => true, 'message' => 'Final settlement has been rejected.']);
        }

        $allApproved = FinalSettlementApproval::where('final_settlement_id', $finalSettlementId)
            ->where('status', '!=', 'approved')
            ->doesntExist();

        if ($allApproved) {
            $this->completeFinalSettlement($finalSettlement, $employee->id);
        } else {
            $stepTitles = [1 => 'HR EXCOM', 2 => 'Finance EXCOM', 3 => 'GM'];
            try {
                $nextRecipients = match ($approvalStep + 1) {
                    2 => Common::getResortFinanceEmployeeIds($resortId),
                    3 => Common::getResortGmEmployeeIds($resortId),
                    default => [],
                };
                if (!empty($nextRecipients)) {
                    Common::notifyEmployees(
                        $resortId,
                        $nextRecipients,
                        'Final Settlement Approval Progress',
                        "Settlement (Ref: {$finalSettlement->reference_no}) approved by {$approverName} (" . ($stepTitles[$approvalStep] ?? '') . "). Awaiting your approval.",
                        'Payroll',
                        $finalSettlement->id
                    );
                }
            } catch (\Exception $e) {
                \Log::warning('F&F approval-progress notification failed: ' . $e->getMessage());
            }
        }

        return response()->json(['success' => true, 'message' => 'Final settlement approved successfully.']);
    }

    /**
     * The actual finalize step — everything submit() used to do
     * immediately, now gated behind all 3 approval stages. Kept as its
     * own method so approveFinalSettlement() reads as "gate, then
     * finalize" rather than duplicating this inline.
     */
    private function completeFinalSettlement(FinalSettlement $finalSettlement, ?int $finalizedByEmployeeId): void
    {
        \DB::beginTransaction();
        try {
            $finalSettlement->update([
                'status' => 'finalized',
                'finalized_at' => now(),
                'finalized_by' => Auth::guard('resort-admin')->user()->id ?? null,
            ]);

            // Mark the loan / salary-advance instalments this settlement recovered as Paid, so the next
            // payroll run doesn't deduct them again. Only the instalments store() summed into loan_payment
            // (recovery_schedule_ids); older settlements without that list fall back to every pending one.
            // The column is enum('Pending','Paid') — the 'Recovered' written before landed as '' (audit M9).
            $loanInPayout = (float) ($finalSettlement->loan_payment ?? 0);
            if ($loanInPayout > 0 && $finalSettlement->employee_id) {
                $now = now();
                $recoveredIds = json_decode((string) ($finalSettlement->recovery_schedule_ids ?? ''), true);
                \DB::table('payroll_recovery_schedule as rs')
                    ->join('payroll_advance as pa', 'pa.id', '=', 'rs.payroll_advance_id')
                    ->where('pa.employee_id', $finalSettlement->employee_id)
                    ->where('rs.status', 'Pending')
                    ->when(is_array($recoveredIds), fn ($q) => $q->whereIn('rs.id', $recoveredIds))
                    ->update([
                        'rs.status'             => 'Paid',
                        'rs.recovery_date'      => $now,
                        'rs.recovered_via'      => 'final_settlement',
                        'rs.final_settlement_id'=> $finalSettlement->id,
                        'rs.updated_at'         => $now,
                    ]);
            }

            \DB::commit();
        } catch (\Throwable $e) {
            \DB::rollBack();
            \Log::error('F&F finalize (post-approval) failed', [
                'final_settlement_id' => $finalSettlement->id,
                'error' => $e->getMessage(),
            ]);
            return;
        }

        // Dispatch the F&F PDF email to the employee and Finance. Outside
        // the transaction above (same as the original submit() did) so an
        // SMTP outage never rolls back the finalize.
        try {
            $this->dispatchFinalSettlementEmail($finalSettlement);
        } catch (\Throwable $emailErr) {
            \Log::warning('F&F email dispatch failed: ' . $emailErr->getMessage(), [
                'final_settlement_id' => $finalSettlement->id,
            ]);
        }

        if ($finalSettlement->employee_id) {
            try {
                Common::notifyEmployees(
                    $this->resort->resort_id,
                    [$finalSettlement->employee_id],
                    'Final Settlement Finalized',
                    'Your full and final settlement has been finalized. Reference: ' . ($finalSettlement->reference_no ?? '-'),
                    'Payroll',
                    $finalSettlement->id
                );
            } catch (\Exception $e) {
                \Log::warning('F&F finalize notification failed: ' . $e->getMessage());
            }
        }
    }

    /**
     * Approval-chain status for the review page's timeline UI — mirrors
     * PayrollController::getApprovalStatus().
     */
    public function getFinalSettlementApprovalStatus(Request $request)
    {
        $finalSettlementId = $request->final_settlement_id;
        $resortId = $this->resort->resort_id;

        $finalSettlement = FinalSettlement::whereHas('employee', function ($q) use ($resortId) {
                $q->where('resort_id', $resortId);
            })
            ->find($finalSettlementId);

        if (!$finalSettlement) {
            return response()->json(['success' => false, 'message' => 'No settlement record found.'], 404);
        }

        $approvals = FinalSettlementApproval::where('final_settlement_id', $finalSettlementId)
            ->orderBy('step_order')
            ->get();

        $currentAdmin = Auth::guard('resort-admin')->user();
        $employee = $currentAdmin->GetEmployee ?? null;
        $rankPosition = $employee ? Common::getEmployeeRankPosition($employee) : null;
        $userApprovalStep = $this->getFinalSettlementApprovalStep($rankPosition);

        return response()->json([
            'success' => true,
            'approvals' => $approvals,
            'settlement_status' => $finalSettlement->status,
            'user_approval_step' => $userApprovalStep,
        ]);
    }

    /**
     * Render the F&F PDF, email it to the employee + Finance, save the
     * path on the FinalSettlement row for re-download from the list
     * page. Called from submit() inside the finalize transaction.
     *
     * Failure modes are deliberately soft: an SMTP outage or missing
     * Finance email shouldn't roll back the finalize — Finance can
     * resend from the list page once the issue is fixed. Caller
     * already wraps this in try/catch + Log::warning.
     */
    protected function dispatchFinalSettlementEmail(FinalSettlement $finalSettlement): void
    {
        // Render the same review view to a PDF and persist on disk so
        // Finance can re-download later. Re-use the existing review
        // template — single source of truth for the layout.
        $finalSettlement->loadMissing([
            'employee.resortAdmin',
            'employee.division',
            'employee.department',
            'employee.position',
            'employee.bankDetails',
            'employee.resignation.reason_title',
            'earnings',
            'deductions',
        ]);

        $today      = \Carbon\Carbon::now();
        $service    = new \App\Services\FinalSettlementService();
        $calculated = $service->calculateFinalMonthData(
            $finalSettlement->employee,
            $finalSettlement->employee->resort_id
        );
        $leaveBalances = $service->getLeaveBalance(
            $finalSettlement->employee,
            $finalSettlement->employee->resort_id
        );

        $pdf = \PDF::loadView('resorts.payroll.payslip.final_settlement_review', [
            'finalSettlement' => $finalSettlement,
            'calculated'      => $calculated,
            'leaveBalances'   => $leaveBalances,
            'today'           => $today,
            'page_title'      => 'Final Pay Settlement',
        ])->setPaper('a4', 'portrait');
        $pdf->getDomPDF()->getOptions()->set('isRemoteEnabled', true);

        // Storage path: storage/app/final-settlements/<resort>/<emp_id>/<reference>.pdf
        $dir = storage_path('app/final-settlements/' . $finalSettlement->employee->resort_id
            . '/' . $finalSettlement->employee->Emp_id);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $filename = preg_replace('/[^A-Za-z0-9_-]/', '_', $finalSettlement->reference_no ?? ('FS-' . $finalSettlement->id)) . '.pdf';
        $pdfPath  = $dir . '/' . $filename;
        file_put_contents($pdfPath, $pdf->output());
        if (empty(optional(optional($finalSettlement->employee)->resortAdmin)->email)) {
            @unlink($pdfPath); // nobody to send to; don't leave it on disk (R11-H1)
        }

        // Persist the path on the settlement row so the list page can
        // surface a "Download PDF" button without re-rendering.
        if (\Schema::hasColumn('final_settlements', 'pdf_path')) {
            $finalSettlement->update(['pdf_path' => $pdfPath]);
        }

        // Recipients: the employee's primary email + any Finance addresses
        // configured for this resort. Falls back to empty CC list when
        // Finance isn't set — the employee still gets their copy.
        $to = optional(optional($finalSettlement->employee)->resortAdmin)->email;
        if (empty($to)) {
            // Without an employee email there's no one to send to. Log
            // and bail; Finance can manually download from the list.
            \Log::info('F&F email skipped — employee has no email on file', [
                'final_settlement_id' => $finalSettlement->id,
            ]);
            return;
        }

        $financeCc = [];
        // Pull resort-configured Finance recipients. Two known fields
        // depending on resort schema age; coalesce gracefully.
        $resort = optional($finalSettlement->employee)->resort;
        if ($resort) {
            $candidate = $resort->finance_email ?? ($resort->finance_contact_email ?? null);
            if (!empty($candidate)) {
                foreach (preg_split('/[;,]+/', $candidate) as $addr) {
                    $addr = trim($addr);
                    if (filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                        $financeCc[] = $addr;
                    }
                }
            }
        }

        $mailable = new FinalSettlementMail($finalSettlement, $pdfPath);
        $pending  = \Mail::to($to);
        if (!empty($financeCc)) {
            $pending->cc($financeCc);
        }
        try {
            $pending->send($mailable);
        } finally {
            @unlink($pdfPath); // temp copy only (R11-H1)
        }
    }

    public function settlementList()
    {
        $this->abortUnlessSettlementReader();
        $page_title = 'Final Settlements';
        $resort_id = $this->resort->resort_id;
         $positions = ResortPosition::where('status','active')->where('resort_id',$resort_id)->get();
        $departments = ResortDepartment::where('status','active')->where('resort_id',$resort_id)->get();
        return view('resorts.payroll.payslip.settlement_list', compact('page_title','positions','departments'));
    }

    public function getSettlements(Request $request)
    {
        $asGm = $this->abortUnlessSettlementReader();
        $resort_id = $this->resort->resort_id;

        $query = FinalSettlement::with(['employee.resortAdmin', 'employee.department', 'employee.position'])
            ->when($asGm, fn ($q) => $q->has('approvals'))
            ->whereHas('employee', function ($q) use ($resort_id) {
                $q->where('resort_id', $resort_id);
            });

        // Search logic
        if ($request->searchTerm) {
            $query->where(function ($q) use ($request) {
                $q->whereHas('employee.resortAdmin', function ($q2) use ($request) {
                    $q2->where('first_name', 'LIKE', "%{$request->searchTerm}%")
                        ->orWhere('last_name', 'LIKE', "%{$request->searchTerm}%")
                        ->orWhere('email', 'LIKE', "%{$request->searchTerm}%");
                })->orWhereHas('employee.department', function ($q2) use ($request) {
                    $q2->where('name', 'LIKE', "%{$request->searchTerm}%");
                })->orWhereHas('employee.position', function ($q2) use ($request) {
                    $q2->where('position_title', 'LIKE', "%{$request->searchTerm}%");
                });
            });
        }

        // Department filter
        if ($request->department) {
            $query->whereHas('employee', function ($q) use ($request) {
                $q->where('Dept_id', $request->department);
            });
        }

        // Position filter
        if ($request->position) {
            $query->whereHas('employee', function ($q) use ($request) {
                $q->where('Position_id', $request->position);
            });
        }

        // Fetch data
        $settlements = $query->get();

        return datatables()->of($settlements)
            ->addColumn('employee', function ($settlement) {
                return [
                    'name' => $settlement->employee->resortAdmin->full_name ?? 'N/A',
                    'emp_id' => $settlement->employee->Emp_id ?? 'N/A',
                    'profile_picture' => Common::getResortUserPicture($settlement->employee->Admin_Parent_id),
                    'gender' => $settlement->employee->resortAdmin->gender ?? null,
                ];
            })
            ->addColumn('position', function ($settlement) {
                return $settlement->employee->position->position_title ?? 'N/A';
            })
            ->addColumn('department', function ($settlement) {
                return $settlement->employee->department->name ?? 'N/A';
            })
            ->addColumn('last_working_date', function ($settlement) {
                return Carbon::parse($settlement->last_working_date)->format('d M Y');
            })
            ->addColumn('net_pay', function ($settlement) {
                // Currency suffix derived from the employee, not hardcoded
                // MVR. The store endpoint now persists net_pay in the
                // employee's basic_salary_currency so the unit on display
                // matches the stored value (was reporting "MVR" against
                // values actually computed in USD on USD-payroll resorts).
                $ccy = optional($settlement->employee)->basic_salary_currency ?: 'MVR';
                return number_format($settlement->net_pay, 2) . ' ' . $ccy;
            })
            ->addColumn('status', function ($settlement) {
                $statusClass = [
                    'draft' => 'badge-secondary',
                    'review' => 'badge-warning',
                    'finalized' => 'badge-success',
                ][$settlement->status] ?? 'badge-secondary';

                return '<span class="badge ' . $statusClass . '">' . ucfirst($settlement->status) . '</span>';
            })
            ->addColumn('action', function ($settlement) {
                return '<a href="' . route('final.settlement.review', $settlement->id) . '" class="btn btn-sm payroll-btn-primary">Review</a>';
            })
            ->rawColumns(['status', 'action'])
            ->make(true);
    }

}
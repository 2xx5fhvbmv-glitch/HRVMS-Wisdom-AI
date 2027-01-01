<?php

namespace App\Http\Controllers\Resorts\Payroll;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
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
use App\Models\PayrollAttendanceActivityLog;
use App\Models\PayrollDeduction;
use App\Models\PayrollEmployees;
use App\Models\PayrollApproval;
use App\Models\PayrollReview;
use App\Models\PayrollReviewAllowances;
use App\Models\PayrollServiceCharge;
use App\Models\PayrollTimeAndAttendance;
use App\Models\PayrollManualEntry;
use App\Http\Controllers\Resorts\Payroll\CasualPayrollController;
use App\Models\PayrollRecoverySchedule;
use App\Models\ResortBudgetCost;
use App\Models\ResortBenifitGrid;
use App\Models\ResortBenifitGridChild;
use App\Models\EmployeeAllowance;
use App\Models\ServiceCharges;
use App\Models\Compliance;
use App\Events\ResortNotificationEvent;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use Carbon\Carbon;
use Auth;
use Config;
use DB;
use App\Helpers\Common;
use App\Services\Policy\PolicyResolver;
use App\Services\Payroll\RamadanAllowance;

class PayrollController extends Controller
{
    public $resort;
    public function __construct()
    {
        // P-01: HR/Finance only. index() has its own bespoke
        // supervisor/approver/Finance-lead access control below and
        // approvePayroll/getApprovalStatus carry their own per-step
        // approver checks the GM must pass through, and
        // fetchTotalPayrollAmount lets the GM read the totals of a run sent
        // for approval — none of those can be gated by the blanket HR/Finance rule.
        $this->middleware('payroll.access')->except(['index', 'approvePayroll', 'getApprovalStatus', 'fetchTotalPayrollAmount', 'ramadanSummary']);
        $this->middleware(\App\Http\Middleware\PayrollRunRate::class);

        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;
    }

    public function index(Request $request)
    {
        $page_title ='Payroll Run';
        $resort_id = $this->resort->resort_id;

        // Access control: only supervisor (HOD) and approvers can view this page
        $currentUser = \Auth::guard('resort-admin')->user();
        $employee = $currentUser->GetEmployee ?? null;

        if ($employee) {
            $rankPosition = Common::getEmployeeRankPosition($employee);
            $rank = $rankPosition['rank'] ?? null;
            $position = $rankPosition['position'] ?? null;

            $isSupervisor = ($rank === 'SUP');
            $isFinanceExcom = ($rank === 'EXCOM' && $position === 'Finance');
            $isHRExcom = ($rank === 'EXCOM' && $position === 'HR');
            $isGM = ($rank === 'GM');

            // Approvers can access when:
            // 1. Their step is pending and previous steps approved (can approve)
            // 2. They already approved and viewonly=1 (readonly view)
            $isApproverWithAccess = false;
            if ($isFinanceExcom || $isHRExcom || $isGM) {
                $stepOrder = $isFinanceExcom ? 1 : ($isHRExcom ? 2 : 3);
                $isViewOnly = $request->has('viewonly') || $request->has('resume');

                // Check if they have any approval record for any payroll
                $hasApprovalRecord = PayrollApproval::where('resort_id', $resort_id)
                    ->where('step_order', $stepOrder)
                    ->exists();

                if ($hasApprovalRecord || $isViewOnly) {
                    if ($isViewOnly) {
                        // Viewonly — any of the 3 approvers can view
                        $isApproverWithAccess = true;
                    } else {
                        // Check if it's their turn to approve
                        $pendingApprovals = PayrollApproval::where('resort_id', $resort_id)
                            ->where('step_order', $stepOrder)
                            ->where('status', 'pending')
                            ->get();

                        foreach ($pendingApprovals as $pa) {
                            $previousPending = PayrollApproval::where('payroll_id', $pa->payroll_id)
                                ->where('step_order', '<', $stepOrder)
                                ->where('status', '!=', 'approved')
                                ->exists();

                            if (!$previousPending) {
                                $isApproverWithAccess = true;
                                break;
                            }
                        }
                    }
                }
            }

            // Finance department leadership (HOD / EXCOM) get direct
            // access to the Run Payroll page alongside the Supervisor.
            // Finance EXCOM also has the approval-workflow path above,
            // but that requires a PayrollApproval row to already exist —
            // for the FIRST payroll run of a cycle there isn't one yet,
            // so we'd 403 the very user who needs to kick the run off.
            // Allow Finance HOD/EXCOM by department, regardless of
            // approval state, mirroring the dashboard's Run Payroll
            // button visibility (see resorts/payroll/dashboard/dashboard.blade.php).
            $isFinanceLead = in_array($rank, ['HOD', 'EXCOM'], true)
                && Common::isFinanceDepartment($employee->Dept_id ?? null);

            if (!$isSupervisor && !$isApproverWithAccess && !$isFinanceLead) {
                return abort(403, 'You do not have permission to access this page.');
            }
        }

        $settings = ResortSiteSettings::where('resort_id', $resort_id)->first();
        $currency = $settings['currency'];
        // dd($settings);
        // Payroll is run by Finance, for every department — the shared
        // getScopedDepartmentIds() gate (HR/GM/L&D-manager only) isn't
        // aware of that, so a Finance user only ever saw their own
        // department's employees here. Scoped to this module only —
        // Common::hasFullDataAccess()/getScopedDepartmentIds() is shared
        // across Grievance/Incident/Leave/etc., and Finance has no claim
        // to full visibility there, only in Payroll.
        $isFinanceDept = \App\Helpers\Common::isFinanceDepartment($employee->Dept_id ?? null);
        $scopedDeptIds = $isFinanceDept ? null : \App\Helpers\Common::getScopedDepartmentIds();
        $employees = Employee::with('resortAdmin')->where('resort_id',$resort_id)
            ->whereIn('status', ['Active', 'Probationary','Resigned'])
            ->whereNotIn('employment_type', \App\Helpers\Common::manningCategoryEmploymentTypes('Casual'))
            ->when(is_array($scopedDeptIds), fn($q) => $q->whereIn('Dept_id', $scopedDeptIds))
            ->get();
        $deductions = Deduction::where('resort_id',$resort_id)->get();
        // $earnings = Earnings::where('resort_id',$resort_id)->get();
        // $allowances = ResortBudgetCost::where('resort_id',$resort_id)->get();
        $positions = ResortPosition::where('status','active')->where('resort_id',$resort_id)->get();
        $departments = ResortDepartment::where('status','active')->where('resort_id',$resort_id)->get();
        $sections = ResortSection::where('status','active')->where('resort_id',$resort_id)->get();
        $cut_off_date = PayrollConfig::where('resort_id',$resort_id)->first();// Default to 15 if not set
        $cutoffDay = $cut_off_date ? $cut_off_date->cutoff_day : 15;

        // Generate available payroll periods (check up to 6 previous months for unpaid)
        // Cutoff day = last day of period. Period starts on cutoff+1 and ends on next month's cutoff day.
        $availablePeriods = [];
        $today = \Carbon\Carbon::now();
        for ($i = 1; $i <= 6; $i++) {
            // Period start = cutoff_day + 1 of (current month - i months)
            $baseStart = \Carbon\Carbon::create($today->year, $today->month, 1)->subMonths($i);
            $startDay = min($cutoffDay, $baseStart->daysInMonth);
            $periodStart = $baseStart->copy()->day($startDay)->addDay(); // cutoff + 1

            // Period end = cutoff_day of (current month - i + 1 months)
            $baseEnd = \Carbon\Carbon::create($today->year, $today->month, 1)->subMonths($i - 1);
            $endDay = min($cutoffDay, $baseEnd->daysInMonth);
            $periodEnd = $baseEnd->copy()->day($endDay);

            // Check payroll status for this period — scoped to the
            // Permanent run only (§35's Casual run tracks its own periods
            // separately, even for the same date range).
            $existingPayroll = Payroll::where('resort_id', $resort_id)
                ->where('payroll_category', 'Permanent')
                ->where('start_date', $periodStart->format('Y-m-d'))
                ->where('end_date', $periodEnd->format('Y-m-d'))
                ->first(['id', 'status']);

            $isPaid = $existingPayroll && in_array($existingPayroll->status, ['locked', 'completed']);
            $isPendingApproval = $existingPayroll && in_array($existingPayroll->status, ['pending_approval', 'approved']);

            $statusLabel = '';
            if ($isPaid) $statusLabel = '(Paid)';
            elseif ($isPendingApproval) $statusLabel = '(Pending Approval)';
            else $statusLabel = '(Unpaid)';

            $availablePeriods[] = [
                'start_date' => $periodStart->format('Y-m-d'),
                'end_date' => $periodEnd->format('Y-m-d'),
                'label' => $periodStart->format('d M Y') . ' - ' . $periodEnd->format('d M Y'),
                'is_paid' => $isPaid,
                'is_pending_approval' => $isPendingApproval,
                'status_label' => $statusLabel,
                'payroll_id' => $existingPayroll->id ?? null,
            ];
        }

        // Reverse so oldest period appears first (process oldest unpaid first)
        $availablePeriods = array_reverse($availablePeriods);

        // Get payrolls pending approval or approved (for the dropdown)
        $pendingApprovalPayrolls = Payroll::where('resort_id', $resort_id)
            ->where('payroll_category', 'Permanent')
            ->whereIn('status', ['pending_approval', 'approved'])
            ->orderByDesc('created_at')
            ->get(['id', 'start_date', 'end_date', 'status']);

        return view('resorts.payroll.run.index',compact('page_title','positions','departments','sections','deductions','employees','currency','cutoffDay','availablePeriods','pendingApprovalPayrolls'));
    }

    public function getEmployees(Request $request)
    {
        // Use the resolved resort context (set by the controller constructor)
        // rather than auth()->user()->resort_id. The default guard isn't
        // always the resort-admin one; if a master/cross-resort guard is
        // active, auth()->user()->resort_id can resolve to a different
        // resort and leak its employees into the payroll list.
        $resort_id = $this->resort->resort_id;
        $isChecked = $request->isChecked;
        $startDate = $request->startDate;
        $endDate = $request->endDate;

        // Same Finance-sees-everything exception as index() above — this is
        // the actual DataTables source that renders the Run Payroll
        // employee table, a separate query path for the same page.
        $currentEmployee = \Auth::guard('resort-admin')->user()->GetEmployee ?? null;
        $isFinanceDept = \App\Helpers\Common::isFinanceDepartment($currentEmployee->Dept_id ?? null);
        $scopedDeptIds = $isFinanceDept ? null : \App\Helpers\Common::getScopedDepartmentIds();
        // §35 — Casual staff are paid through their own separate run (or not
        // at all, under the lump-sum model) — never mixed into this one.
        // Interns stay in this list (§34).
        $query = Employee::with(['resortAdmin', 'position', 'department', 'section'])
            ->where('resort_id', $resort_id)
            ->whereIn('status', ['Active', 'Probationary','Resigned'])
            ->whereNotIn('employment_type', \App\Helpers\Common::manningCategoryEmploymentTypes('Casual'))
            ->when(is_array($scopedDeptIds), fn($q) => $q->whereIn('Dept_id', $scopedDeptIds));

        // Was requiring a whereHas('EmployeeAttandance', whereBetween date)
        // match — meant to only show employees with attendance data in the
        // period, but attendance rows are sparse/inconsistently logged
        // across the workforce (most employees have zero rows for any given
        // period), so this intersection filter silently excluded almost the
        // entire eligible headcount instead of just flagging the gap —
        // "always the same ~4 employees" regardless of real headcount.
        // Payroll eligibility is status-based (Active/Probationary/Resigned
        // above), not attendance-based — dropped the filter entirely.

        if ($request->searchTerm) {
            $query->where(function ($q) use ($request) {
                $q->whereHas('resortAdmin', function ($q2) use ($request) {
                    $q2->where('first_name', 'LIKE', "%{$request->searchTerm}%")
                    ->orWhere('last_name', 'LIKE', "%{$request->searchTerm}%");
                })->orWhereHas('department', function ($q2) use ($request) {
                    $q2->where('name', 'LIKE', "%{$request->searchTerm}%");
                })->orWhereHas('position', function ($q2) use ($request) {
                    $q2->where('position_title', 'LIKE', "%{$request->searchTerm}%");
                });
            });
        }

        if ($request->department) {
            $query->where('Dept_id', $request->department);
        }

        if ($request->position) {
            $query->where('Position_id', $request->position);
        }

        if ($request->section) {
            $query->where('Section_id', $request->section);
        }

        $rawEmployees = $query->get();

        // F&F-settled employee handling. Two states a finalized F&F can
        // produce relative to this payroll period:
        //   • settled_in_period — LWD inside [start, end]. Keep the row
        //     (their final-month payroll), mark is_ff_settled=true so
        //     the UI paints it red, locks Service Charge at 0, and
        //     drops them from the cash/bank sheet.
        //   • settled_before   — LWD < start. Drop entirely; they were
        //     settled in a prior period and shouldn't reappear.
        //
        // Both signals come from Common::getFFSettlementStateMap to
        // avoid an N+1 (one batched query covers every employee in
        // the result set).
        $settlementStates = [];
        if ($startDate && $endDate) {
            $settlementStates = \App\Helpers\Common::getFFSettlementStateMap(
                $rawEmployees->pluck('id')->all(),
                $startDate,
                $endDate
            );
        }
        $query = $rawEmployees
            ->reject(function ($emp) use ($settlementStates) {
                return ($settlementStates[$emp->id] ?? null) === 'settled_before';
            })
            ->map(function ($i) use ($isChecked, $settlementStates) {
                $i->isChecked = $isChecked;
                $i->is_ff_settled = ($settlementStates[$i->id] ?? null) === 'settled_in_period';
                return $i;
            })
            ->values();
        // dd($query);
        $totalChecked = 0; // Initialize counter before processing rows

        $datatable = datatables()->of($query)
        ->addColumn('id', function ($employee) use (&$totalChecked) {
            $isChecked = ($employee->isChecked == "true") ? "checked" : "";

            // ✅ Increment total checked count
            if ($employee->isChecked == "true") {
                $totalChecked++;
            }

            return '<div class="form-check no-label">
                        <input class="form-check-input" type="checkbox" value="'.$employee->id.'" '.$isChecked.'>
                    </div>';
        })
        ->addColumn('employee', function ($employee) {
            return [
                'first_name' => $employee->resortAdmin->first_name ?? 'N/A',
                'last_name' => $employee->resortAdmin->last_name ?? 'N/A',
                'profile_picture' => Common::getResortUserPicture($employee->Admin_Parent_id),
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
        ->addColumn('section', function ($employee) {
            return $employee->section->name ?? 'N/A';
        })
        ->addColumn('payment_method', function ($employee) {
            return $employee->payment_mode; // Adjust based on actual logic
        })
        // F&F-settled marker for the row. Frontend reads this to:
        //   • paint the row red
        //   • show a "Resignation · F&F Done" badge
        //   • lock the Service Charge input at 0 (HR already paid SC
        //     via the F&F flow, so it can't be redistributed here)
        //   • drop this employee from the cash/bank export
        ->addColumn('is_ff_settled', function ($employee) {
            return (bool) ($employee->is_ff_settled ?? false);
        })
        ->addColumn('ff_settled_label', function ($employee) {
            return ($employee->is_ff_settled ?? false)
                ? '<span class="badge badge-themeDanger">Resignation · F&F Done</span>'
                : '';
        })
        ->rawColumns(['id', 'employee', 'position', 'department', 'section', 'payment_method', 'ff_settled_label'])
        ->make(true);

        // ✅ Inject totalChecked into the JSON response
        $jsonData = $datatable->getData();
        $jsonData->totalChecked = $totalChecked; // ✅ Add totalChecked count

        return response()->json($jsonData);
    }

    // public function saveDraftPayroll(Request $request)
    // {
    //     $request->validate([
    //         'start_date' => 'required|date',
    //         'end_date' => 'required|date',
    //         'status' => 'required|string'
    //     ]);

    //     try {
            
    //         // Save payroll as draft
    //         $payroll = Payroll::updateOrCreate([
    //             'resort_id'=>$this->resort->resort_id,
    //             'start_date' => $request->start_date,
    //             'end_date' => $request->end_date,
    //             'status' => 'draft', 
    //         ]);

    //         return response()->json([
    //             'success' => true,
    //             'message' => 'Payroll draft saved successfully.',
    //             'payroll_id' => $payroll->id
    //         ]);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Error saving payroll draft: ' . $e->getMessage()
    //         ], 500);
    //     }
    // }

    /**
     * P-02: resort-scoped payroll lookup that also enforces the draft-only
     * edit window. A payroll that is locked/pending_approval/approved must
     * not be silently overwritten by any of the save* steps below — only
     * a fresh or still-draft payroll is editable.
     *
     * @return array{0: ?Payroll, 1: ?\Illuminate\Http\JsonResponse}
     */
    private function editablePayrollOrError($payrollId, $resortId)
    {
        $payroll = Payroll::where('id', $payrollId)->where('resort_id', $resortId)->first();

        if (!$payroll) {
            return [null, response()->json(['success' => false, 'message' => 'Payroll not found.'], 404)];
        }

        if ($payroll->status !== 'draft') {
            return [null, response()->json([
                'success' => false,
                'message' => 'This payroll is locked/awaiting approval/approved and can no longer be changed.',
            ], 422)];
        }

        return [$payroll, null];
    }

    /**
     * Payroll G1 (founder, 2026-11-06): every figure of a Permanent run, worked out on the server from attendance,
     * the roster, salary/benefit data and the audited HR inputs (PayrollManualEntry) — never from what the browser
     * posted. The save steps store it, sendForApproval stores all of it, and every approval step recomputes and
     * refuses a run whose saved figures differ (payrollMismatches). Built on the same calculators the wizard
     * screens show (fetchTimeAttendance, fetchStaffShop, fetchAdvanceRecovery, pensionAndEwt).
     *
     * @return array{ok: bool, message?: string, rows?: array<int, array>}
     */
    private function computePayroll(Payroll $payroll): array
    {
        return ResortSiteSettings::withRun($payroll, fn () => $this->computeAtRunRate($payroll));
    }

    private function computeAtRunRate(Payroll $payroll): array
    {
        $settings = ResortSiteSettings::where('resort_id', $payroll->resort_id)->first();
        $currency = ($settings->currency ?? 'Dollar') === 'MVR' ? 'MVR' : 'Dollar';
        $rate = (float) ($settings->DollertoMVR ?? 0) ?: 15.42;
        $toDisplay = fn ($amount, $unit) => $currency === 'MVR'
            ? ($unit === 'MVR' ? $amount : $amount * $rate)
            : ($unit === 'MVR' ? $amount / $rate : $amount);

        $employeeIds = PayrollEmployees::where('payroll_id', $payroll->id)->pluck('employee_id')->map(fn ($id) => (int) $id)->all();
        if (!$employeeIds) {
            return ['ok' => true, 'rows' => [], 'unit' => $currency === 'MVR' ? 'MVR' : 'USD'];
        }
        if ($payroll->payroll_category === 'Casual') {
            return $this->computeCasualPayroll($payroll, $employeeIds, $currency, $rate, $toDisplay);
        }

        $ta = $this->fetchTimeAttendance(new Request(['employees' => $employeeIds, 'startDate' => $payroll->start_date,
            'endDate' => $payroll->end_date, 'payrollId' => $payroll->id, 'currency' => $currency]))->getData(true);
        if (empty($ta['success'])) {
            return ['ok' => false, 'message' => $ta['message'] ?? 'Attendance could not be worked out for this period.'];
        }
        $rows = collect($ta['data'])->keyBy('empid');
        $employees = Employee::with('allowance')->whereIn('id', $rows->keys())->get()->keyBy('id');
        $entries = PayrollManualEntry::live()->where('payroll_id', $payroll->id)->get();

        // Service charge: this month's pool (HR input), shared by workdays among the eligible — the formula the
        // screen used: floor to the cent, the last eligible employee takes the rounding remainder. Stored in USD.
        $start = Carbon::parse($payroll->start_date);
        $pool = (float) ServiceCharges::where('resort_id', $payroll->resort_id)->where('month', $start->month)->where('year', $start->year)->value('service_charge');
        $poolUsd = $currency === 'MVR' ? $pool / $rate : $pool;
        $shares = array_fill_keys($rows->keys()->all(), 0.0);
        $eligible = array_values(array_intersect(Common::serviceChargeEligibleIds($payroll->resort_id, $rows->keys()->all()), $rows->keys()->all()));
        sort($eligible);
        $totalDays = array_sum(array_map(fn ($id) => (float) $rows[$id]['workdays'], $eligible));
        if ($poolUsd > 0 && $totalDays > 0) {
            $given = 0.0;
            foreach ($eligible as $id) {
                $shares[$id] = floor($poolUsd / $totalDays * (float) $rows[$id]['workdays'] * 100) / 100;
                $given += $shares[$id];
            }
            $last = end($eligible);
            $shares[$last] = round($shares[$last] + round($poolUsd - $given, 2), 2);
        }

        $shop = collect($this->fetchStaffShop(new Request(['employees' => $rows->keys()->all(), 'currency' => $currency]))->getData(true)['data'] ?? [])->keyBy('Emp_id');
        $advance = (array) ($this->fetchAdvanceRecovery(new Request(['employee_ids' => $rows->keys()->all(),
            'start_date' => $payroll->start_date, 'end_date' => $payroll->end_date]))->getData(true)['data'] ?? []);

        $out = [];
        foreach ($rows as $id => $r) {
            $emp = $employees[$id];
            if (!empty($r['no_paid_day'])) {
                $emp->setRelation('allowance', collect());   // QA M4: unpaid month — no profile allowances to tax either
            }
            $mine = $entries->where('employee_id', $id);
            $entered = fn ($kind) => round($mine->where('kind', $kind)->sum(fn ($e) => $toDisplay($e->amount, $e->currency)), 2);

            $serviceCharge = round($toDisplay($shares[$id], 'USD'), 2);
            // Profile allowances plus this run's extra payments — fetchTimeAttendance already lists both.
            $allowances = collect($r['allowances'])->map(fn ($a) => ['type' => $a['name'], 'amount' => round((float) $a['amount'], 2)])->values()->all();
            $allowanceTotal = round(array_sum(array_column($allowances, 'amount')), 2);

            // The Ramadan allowance is taxable (rule 11), not pensionable: it goes in with the extra payments.
            [$pension, $ewt, $taxableMvr, $ewtMvr] = $this->pensionAndEwt($emp, (float) $r['earned_salary'], (float) $r['totalOTPay'],
                $shares[$id], $entered('extra_payment') + (float) $r['ramadan_allowance'], $currency, $rate);
            $deductions = [
                'attendance_deduction' => round((float) $r['absent_deduction'], 2),
                'city_ledger' => $entered('city_ledger'),
                'staff_shop' => round((float) ($shop[$emp->Emp_id]['total'] ?? 0), 2),
                'advance_loan' => round($toDisplay((float) ($advance[$id] ?? 0), 'USD'), 2),
                'pension' => $pension,
                'ewt' => $ewt,
                'other' => $entered('other_deduction'),
            ];
            $totalEarnings = round((float) $r['earned_salary'] + (float) $r['totalOTPay'] + $allowanceTotal + $serviceCharge, 2);
            $deductions = $this->capDeductions($deductions, $totalEarnings);

            $out[$id] = [
                'Emp_id' => $emp->Emp_id,
                'attendance' => [
                    'present_days' => $r['present'], 'absent_days' => $r['absent'], 'leave_types' => trim(strip_tags((string) $r['leave_types'])),
                    'regular_ot_hours' => round((float) $r['regular_ot'], 2), 'holiday_ot_hours' => round((float) $r['holiday_ot'], 2),
                    'total_ot' => round((float) $r['regular_ot'] + (float) $r['holiday_ot'], 2),
                ],
                'service_charge' => ['total_working_days' => (int) $r['workdays'], 'service_charge_amount' => $shares[$id]],
                'deductions' => $deductions,
                'review' => [
                    'service_charge' => $serviceCharge,
                    'regularOTPay' => round((float) $r['regularOTPay'], 2), 'fridayOTPay' => round((float) $r['fridayOTPay'], 2),
                    'holidayOTPay' => round((float) $r['holidayOTPay'], 2), 'earnings_overtime' => round((float) $r['totalOTPay'], 2),
                    'earnings_basic' => round((float) $r['basic_salary'], 2), 'earned_salary' => round((float) $r['earned_salary'], 2),
                    'earnings_allowance' => $allowanceTotal, 'total_earnings' => $totalEarnings,
                    'total_deductions' => $deductions['total_deductions'],
                    'net_salary' => round($totalEarnings - $deductions['total_deductions'], 2),
                ],
                'allowances' => $allowances,
                'tax' => ['taxable_mvr' => $taxableMvr, 'ewt_mvr' => $ewtMvr],
            ];
        }

        return ['ok' => true, 'rows' => $out, 'unit' => $currency === 'MVR' ? 'MVR' : 'USD'];
    }

    /**
     * The Casual run (G1): earnings from CasualPayrollController's own calculator (position rate, no service charge,
     * agency commission recorded but never paid to the employee); pension, EWT and advance recovery worked out with
     * the Permanent rules (were typed by HR); city ledger and "Other" are HR inputs; staff shop stays 0 as before.
     */
    private function computeCasualPayroll(Payroll $payroll, array $employeeIds, string $currency, float $rate, \Closure $toDisplay): array
    {
        $casual = app(CasualPayrollController::class)->casualRows(new Request(['employees' => $employeeIds, 'startDate' => $payroll->start_date,
            'endDate' => $payroll->end_date, 'currency' => $currency === 'MVR' ? 'MVR' : 'USD']))->getData(true);
        if (empty($casual['success'])) {
            return ['ok' => false, 'message' => $casual['message'] ?? 'Casual earnings could not be worked out for this period.'];
        }
        $rows = collect($casual['data'])->keyBy('employee_id');
        $employees = Employee::whereIn('id', $rows->keys())->get()->keyBy('id');
        $entries = PayrollManualEntry::live()->where('payroll_id', $payroll->id)->get();
        $advance = (array) ($this->fetchAdvanceRecovery(new Request(['employee_ids' => $rows->keys()->all(),
            'start_date' => $payroll->start_date, 'end_date' => $payroll->end_date]))->getData(true)['data'] ?? []);

        $out = [];
        foreach ($rows as $id => $r) {
            $emp = $employees[$id]->setRelation('allowance', collect());   // no allowances on a Casual run
            $mine = $entries->where('employee_id', $id);
            $entered = fn ($kind) => round($mine->where('kind', $kind)->sum(fn ($e) => $toDisplay($e->amount, $e->currency)), 2);
            [$pension, $ewt, $taxableMvr, $ewtMvr] = $this->pensionAndEwt($emp, (float) $r['earned_salary'], (float) $r['total_ot_pay'], 0.0, 0.0, $currency, $rate);
            $deductions = [
                'attendance_deduction' => round((float) $r['absent_deduction'], 2),
                'city_ledger' => $entered('city_ledger'),
                'staff_shop' => 0.0,
                'advance_loan' => round($toDisplay((float) ($advance[$id] ?? 0), 'USD'), 2),
                'pension' => $pension,
                'ewt' => $ewt,
                'other' => $entered('other_deduction'),
            ];
            $totalEarnings = round((float) $r['normal_pay'], 2);
            $deductions = $this->capDeductions($deductions, $totalEarnings);

            $out[$id] = [
                'Emp_id' => $emp->Emp_id,
                'attendance' => [
                    'present_days' => $r['present'], 'absent_days' => $r['unpaid_days'], 'leave_types' => '',
                    'regular_ot_hours' => round((float) $r['regular_ot'], 2),
                    'holiday_ot_hours' => round((float) $r['friday_ot'] + (float) $r['holiday_ot'], 2),
                    'total_ot' => round((float) $r['regular_ot'] + (float) $r['friday_ot'] + (float) $r['holiday_ot'], 2),
                ],
                'service_charge' => ['total_working_days' => (int) $r['present'] + (int) $r['day_offs'], 'service_charge_amount' => 0.0],
                'deductions' => $deductions,
                'review' => [
                    'service_charge' => 0.0, 'service_provider_commission' => round((float) $r['service_provider_commission'], 2),
                    'regularOTPay' => round((float) $r['regular_ot_pay'], 2), 'fridayOTPay' => round((float) $r['friday_ot_pay'], 2),
                    'holidayOTPay' => round((float) $r['holiday_ot_pay'], 2), 'earnings_overtime' => round((float) $r['total_ot_pay'], 2),
                    'earnings_basic' => round((float) $r['basic_salary'], 2), 'earned_salary' => round((float) $r['earned_salary'], 2),
                    'earnings_allowance' => 0.0, 'total_earnings' => $totalEarnings,
                    'total_deductions' => $deductions['total_deductions'],
                    'net_salary' => round($totalEarnings - $deductions['total_deductions'], 2),
                ],
                'allowances' => [],
                'tax' => ['taxable_mvr' => $taxableMvr, 'ewt_mvr' => $ewtMvr],
            ];
        }

        return ['ok' => true, 'rows' => $out, 'unit' => $currency === 'MVR' ? 'MVR' : 'USD'];
    }

    /**
     * Rule 4 (QA H10): net pay never goes below zero. Pension and EWT are statutory and always taken; the rest is
     * cut, last-recovered first — advance/loan, staff shop, "Other", city ledger, attendance — until the total fits
     * the earnings. What is not taken carries forward: the unrecovered instalment stays Pending and the shop balance
     * stays outstanding (finalizeAndLockPayroll settles exactly what was deducted), so the next run picks them up.
     * Adds total_deductions.
     */
    private function capDeductions(array $deductions, float $totalEarnings): array
    {
        $over = round(array_sum($deductions) - $totalEarnings, 2);
        foreach (['advance_loan', 'staff_shop', 'other', 'city_ledger', 'attendance_deduction'] as $field) {
            if ($over <= 0) {
                break;
            }
            $cut = min($over, (float) $deductions[$field]);
            $deductions[$field] = round($deductions[$field] - $cut, 2);
            $over = round($over - $cut, 2);
        }
        $deductions['total_deductions'] = round(array_sum($deductions), 2);
        return $deductions;
    }

    /** Recalculate a run and save every part — for callers outside the wizard (the demo seeder). */
    public function recalculateRun(Payroll $payroll): array
    {
        $computed = $this->computePayroll($payroll);
        if ($computed['ok']) {
            DB::transaction(fn () => $this->persistComputed($payroll, $computed['rows'], ['attendance', 'service_charge', 'deductions', 'review'], $computed['unit']));
        }
        return $computed;
    }

    /**
     * Pension (7% of earned salary, Maldivians only) and EWT (brackets on MVR taxable income: earned + profile
     * allowances + service charge + OT + extra payments − pension), in display currency. Service charge is stored
     * in USD and always converted (was treated as display currency, so an MVR resort taxed it unconverted), and
     * MVR→USD divides by DollertoMVR instead of multiplying the stored inverse rate.
     */
    private function pensionAndEwt(Employee $employee, float $earned, float $otPay, float $serviceChargeUsd, float $extra, string $currency, float $rate): array
    {
        $toMvr = fn ($display) => $currency === 'Dollar' ? $display * $rate : $display;
        $allowanceMvr = 0.0;
        foreach ($employee->allowance as $allowance) {
            $allowanceMvr += $allowance->amount_unit === 'USD' ? (float) $allowance->amount * $rate : (float) $allowance->amount;
        }
        $pension = Common::isLocal($employee) ? round(Common::pensionFormula($employee, $earned, (float) $employee->basic_salary)
            ?? $earned * (PolicyResolver::get('payroll.pension_employee_rate', $employee) / 100), 2) : 0.0;
        $taxableMvr = max($toMvr($earned) + $allowanceMvr + $serviceChargeUsd * $rate + $toMvr($otPay) + $toMvr($extra) - $toMvr($pension), 0);
        $ewtMvr = (float) Common::calculateEWT($taxableMvr, (int) $employee->resort_id);

        return [$pension, round($currency === 'Dollar' ? $ewtMvr / $rate : $ewtMvr, 2), $taxableMvr, $ewtMvr];
    }

    /** Store the computed figures of the given parts: attendance, service_charge, deductions, review (review includes its allowance lines). */
    private function persistComputed(Payroll $payroll, array $rows, array $parts, string $unit): void
    {
        $tables = ['attendance' => PayrollTimeAndAttendance::class, 'service_charge' => PayrollServiceCharge::class,
            'deductions' => PayrollDeduction::class, 'review' => PayrollReview::class];
        // QA M2: rows of employees no longer in the computed set (attendance gone, removed from the run) are stale —
        // left behind they made payrollMismatches() block every approval. Notes-only attendance rows go with them.
        foreach ($parts as $part) {
            $stale = $tables[$part]::where('payroll_id', $payroll->id)->whereNotIn('employee_id', array_keys($rows) ?: [0]);
            if ($part === 'review') {
                PayrollReviewAllowances::whereIn('payroll_review_id', (clone $stale)->pluck('id'))->delete();
            }
            $stale->delete();
        }
        foreach ($rows as $employeeId => $row) {
            $key = ['payroll_id' => $payroll->id, 'employee_id' => $employeeId];
            foreach ($parts as $part) {
                $saved = $tables[$part]::updateOrCreate($key, ['Emp_id' => $row['Emp_id']] + $row[$part]);
                if ($part === 'review') {
                    PayrollReviewAllowances::where('payroll_review_id', $saved->id)->delete();
                    foreach ($row['allowances'] as $allowance) {
                        PayrollReviewAllowances::create(['payroll_review_id' => $saved->id, 'allowance_type' => $allowance['type'],
                            'amount' => $allowance['amount'], 'amount_unit' => $unit]);
                    }
                }
            }
        }
    }

    /**
     * Recompute and compare with what is saved: null when every saved figure matches to the cent, otherwise the
     * message to show. Re-run before every approval step, so a run already in the chain when this shipped is
     * checked too (founder, 2026-11-06: no grandfathering).
     */
    private function payrollMismatches(Payroll $payroll): ?string
    {
        $computed = $this->computePayroll($payroll);
        if (!$computed['ok']) {
            return $computed['message'];
        }
        $reviews = PayrollReview::where('payroll_id', $payroll->id)->get()->keyBy('employee_id');
        $deductions = PayrollDeduction::where('payroll_id', $payroll->id)->get()->keyBy('employee_id');
        $charges = PayrollServiceCharge::where('payroll_id', $payroll->id)->get()->keyBy('employee_id');
        $off = [];
        foreach ($computed['rows'] as $id => $row) {
            $saved = ['review' => $reviews[$id] ?? null, 'deductions' => $deductions[$id] ?? null, 'service_charge' => $charges[$id] ?? null];
            foreach ($saved as $part => $model) {
                $fields = $part === 'review' ? ['service_charge', 'earnings_overtime', 'earned_salary', 'earnings_allowance', 'total_earnings', 'total_deductions', 'net_salary']
                    : array_keys($row[$part]);
                foreach ($fields as $field) {
                    if (!is_numeric($row[$part][$field])) {
                        continue;
                    }
                    if (!$model || abs((float) $model->$field - (float) $row[$part][$field]) > 0.01) {
                        $off[$row['Emp_id']] = true;
                        continue 3;
                    }
                }
            }
        }
        $extra = $reviews->keys()->diff(array_keys($computed['rows']));
        foreach ($extra as $id) {
            $off[$reviews[$id]->Emp_id] = true;
        }

        return $off ? 'The saved payroll figures no longer match a fresh calculation for: ' . implode(', ', array_keys($off))
            . '. Attendance, leave or salary data may have changed, or the figures were altered. Reject the run back to draft and save it again.' : null;
    }

    /**
     * Keep an HR-entered amount (G1) in line with what HR entered: unchanged → nothing; changed → the old entries are
     * kept but marked removed (who/when) and the new amount recorded with its reason; 0 just removes. Amounts are
     * compared in the run's display currency. $dryRun only answers "would this change anything?".
     */
    private function recordEntry(Payroll $payroll, ?int $employeeId, string $kind, float $amount, string $reason, ?string $currency = null, bool $dryRun = false): bool
    {
        $settings = ResortSiteSettings::where('resort_id', $payroll->resort_id)->first();
        $display = ($settings->currency ?? 'Dollar') === 'MVR' ? 'MVR' : 'USD';
        $rate = (float) ($settings->DollertoMVR ?? 0) ?: 15.42;
        $currency = $currency ?: $display;
        $toDisplay = fn ($value, $unit) => $unit === $display ? $value : ($unit === 'USD' ? $value * $rate : $value / $rate);
        $amount = round(max(0, $amount), 2);
        $live = PayrollManualEntry::live()->where('payroll_id', $payroll->id)->where('employee_id', $employeeId)->where('kind', $kind)->get();
        if (abs($live->sum(fn ($e) => $toDisplay($e->amount, $e->currency)) - $toDisplay($amount, $currency)) < 0.005) {
            return false;
        }
        if ($dryRun) {
            return true;
        }
        $adminId = Auth::guard('resort-admin')->id();
        PayrollManualEntry::whereIn('id', $live->pluck('id'))->update(['deleted_by' => $adminId, 'deleted_at' => now()]);
        if ($amount > 0) {
            PayrollManualEntry::create(['payroll_id' => $payroll->id, 'employee_id' => $employeeId, 'kind' => $kind,
                'amount' => $amount, 'currency' => $currency, 'reason' => $reason, 'created_by' => $adminId]);
        }
        return true;
    }

    /** Recompute the run, store the given parts, and answer with every employee's figures for the screen (keyed by Emp_id). */
    private function recomputeAndRespond(Payroll $payroll, array $parts, string $message, array $extra = [])
    {
        $computed = $this->computePayroll($payroll);
        if (!$computed['ok']) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => $computed['message']], 422);
        }
        if (in_array('deductions', $parts, true) && !in_array('review', $parts, true) && PayrollReview::where('payroll_id', $payroll->id)->exists()) {
            $parts[] = 'review';   // a later step was already saved — keep it in line
        }
        $this->persistComputed($payroll, $computed['rows'], $parts, $computed['unit']);
        DB::commit();
        $rows = collect($computed['rows'])->mapWithKeys(fn ($r) => [$r['Emp_id'] => [
            'deductions' => $r['deductions'], 'review' => $r['review'], 'allowances' => $r['allowances'],
            'service_charge' => $r['review']['service_charge'], 'workdays' => $r['service_charge']['total_working_days'],
        ]]);
        return response()->json(['success' => true, 'message' => $message, 'rows' => $rows] + $extra);
    }

    /** Add one HR entry to a draft run: an "Other" deduction or a one-off extra payment, with a required reason. */
    public function addPayrollEntry(Request $request)
    {
        $request->validate([
            'payroll_id' => 'required|integer',
            'kind' => 'required|in:other_deduction,extra_payment',
            'employee' => 'required|string',
            'amount' => 'required|numeric|min:0.01|max:9999999',
            'currency' => 'required|in:USD,MVR',
            'label' => 'nullable|string|max:100',
            'reason' => 'required|string|min:3|max:500',
        ]);
        DB::beginTransaction();
        [$payroll, $error] = $this->editablePayrollOrError($request->payroll_id, $this->resort->resort_id);
        if ($error) {
            DB::rollBack();
            return $error;
        }
        $employeeId = PayrollEmployees::where('payroll_id', $payroll->id)->where('Emp_id', $request->employee)->value('employee_id');
        if (!$employeeId) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'This employee is not in the payroll.'], 404);
        }
        PayrollManualEntry::create(['payroll_id' => $payroll->id, 'employee_id' => $employeeId, 'kind' => $request->kind,
            // Audit run-3 M10: the label becomes a review-table column header — plain text only.
            'label' => trim(strip_tags((string) $request->label)) ?: null, 'amount' => round((float) $request->amount, 2), 'currency' => $request->currency,
            'reason' => trim($request->reason), 'created_by' => Auth::guard('resort-admin')->id()]);
        return $this->recomputeAndRespond($payroll, $request->kind === 'extra_payment' ? ['deductions', 'review'] : ['deductions'], 'Saved.');
    }

    /** Remove an HR entry from a draft run — the row is kept, marked removed with who/when. */
    public function removePayrollEntry(Request $request)
    {
        $request->validate(['payroll_id' => 'required|integer', 'entry_id' => 'required|integer']);
        DB::beginTransaction();
        [$payroll, $error] = $this->editablePayrollOrError($request->payroll_id, $this->resort->resort_id);
        if ($error) {
            DB::rollBack();
            return $error;
        }
        $entry = PayrollManualEntry::live()->where('payroll_id', $payroll->id)->whereIn('kind', ['other_deduction', 'extra_payment'])->find($request->entry_id);
        if (!$entry) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'Entry not found.'], 404);
        }
        $entry->update(['deleted_by' => Auth::guard('resort-admin')->id(), 'deleted_at' => now()]);
        return $this->recomputeAndRespond($payroll, $entry->kind === 'extra_payment' ? ['deductions', 'review'] : ['deductions'], 'Removed.');
    }

    /** The run's live HR entries (who / when / why), optionally of one kind. */
    public function listPayrollEntries(Request $request)
    {
        $payroll = Payroll::where('id', $request->payroll_id)->where('resort_id', $this->resort->resort_id)->first();
        if (!$payroll) {
            return response()->json(['success' => false, 'message' => 'Payroll not found.'], 404);
        }
        $entries = PayrollManualEntry::live()->where('payroll_id', $payroll->id)
            ->when($request->kind, fn ($q) => $q->where('kind', $request->kind))->orderBy('id')->get();
        $codes = PayrollEmployees::where('payroll_id', $payroll->id)->pluck('Emp_id', 'employee_id');
        $names = \App\Models\ResortAdmin::whereIn('id', $entries->pluck('created_by')->filter())->get()->mapWithKeys(fn ($a) => [$a->id => trim($a->first_name . ' ' . $a->last_name)]);
        return response()->json(['success' => true, 'entries' => $entries->map(fn ($e) => [
            'id' => $e->id, 'kind' => $e->kind, 'employee' => $codes[$e->employee_id] ?? null, 'label' => $e->label,
            'amount' => $e->amount, 'currency' => $e->currency, 'reason' => $e->reason,
            'by' => $names[$e->created_by] ?? '', 'at' => Carbon::parse($e->getRawOriginal('created_at'))->format('d M Y H:i'),
        ])->values()]);
    }

    /**
     * City ledger upload (G1): the Excel file is read here, not in the browser — first sheet, a header row, then
     * column A = Employee ID and column C = amount in USD (the layout the page always read). Each listed employee's
     * city ledger is replaced, with the reason; employees not in the run are reported back.
     */
    public function uploadCityLedger(Request $request)
    {
        $request->validate([
            'payroll_id' => 'required|integer',
            'file' => 'required|file|mimes:xlsx,xls,csv|max:5120',
            'reason' => 'required|string|min:3|max:500',
        ]);
        DB::beginTransaction();
        [$payroll, $error] = $this->editablePayrollOrError($request->payroll_id, $this->resort->resort_id);
        if ($error) {
            DB::rollBack();
            return $error;
        }
        try {
            $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($request->file('file')->getRealPath())->getSheet(0)->toArray(null, true, false, false);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'The file could not be read. Please upload the city ledger Excel file.'], 422);
        }
        $inPayroll = PayrollEmployees::where('payroll_id', $payroll->id)->pluck('employee_id', 'Emp_id');
        $notFound = [];
        $updated = 0;
        foreach (array_slice($sheet, 1) as $row) {
            $code = trim((string) ($row[0] ?? ''));
            if ($code === '') {
                continue;
            }
            $amount = (float) preg_replace('/[^0-9.\-]/', '', (string) ($row[2] ?? '0'));
            if (!isset($inPayroll[$code])) {
                $notFound[] = $code;
                continue;
            }
            $this->recordEntry($payroll, (int) $inPayroll[$code], 'city_ledger', $amount, trim($request->reason), 'USD');
            $updated++;
        }
        return $this->recomputeAndRespond($payroll, ['deductions'], "{$updated} employee(s) city ledger updated.", ['not_found' => $notFound]);
    }

    /**
     * QA L2: one open (Breached) compliance record per employee, breach and pay period. Was: created again on every
     * save (firstOrCreate keyed on reported_on = now() never matched), each time with a fresh notification.
     * Returns the new record, or null when it is already open for this period.
     */
    private function newCompliance(Payroll $payroll, int $employeeId, string $module, string $name, string $description): ?Compliance
    {
        $open = Compliance::where('resort_id', $this->resort->resort_id)->where('employee_id', $employeeId)
            ->where('compliance_breached_name', $name)->where('status', 'Breached')
            ->where('reported_on', '>=', Carbon::parse($payroll->start_date)->startOfDay())->exists();
        return $open ? null : Compliance::create(['resort_id' => $this->resort->resort_id, 'employee_id' => $employeeId, 'module_name' => $module,
            'compliance_breached_name' => $name, 'description' => $description, 'reported_on' => Carbon::now(), 'status' => 'Breached']);
    }

    /** Minimum-wage compliance on the review step — the run's employees only (QA L2: was every employee, inactive included). */
    private function flagMinimumWage(Payroll $payroll): void
    {
        $below = Employee::with('resortAdmin')->where('resort_id', $this->resort->resort_id)
            ->whereIn('id', PayrollEmployees::where('payroll_id', $payroll->id)->pluck('employee_id'))
            ->whereIn('status', ['Active', 'Probationary'])
            ->where(fn ($q) => $q->where(fn ($m) => $m->where('basic_salary_currency', 'MVR')->where('basic_salary', '<', PolicyResolver::get('compliance.min_wage_mvr', null, null, $this->resort->resort_id)))
                ->orWhere(fn ($u) => $u->where('basic_salary_currency', 'USD')->where('basic_salary', '<', PolicyResolver::get('compliance.min_wage_usd', null, null, $this->resort->resort_id))))
            ->get();
        foreach ($below as $employee) {
            $this->newCompliance($payroll, $employee->id, 'Workforce Planning', 'Minimum Wage',
                "Employee {$employee->resortAdmin->full_name} has a basic salary below the minimum wage.");
        }
    }

    /** Maldivians must pay 7% pension — flag any whose computed pension is 0 (was checked against the posted figure). */
    private function flagMissingPension(Payroll $payroll): void
    {
        $pension = PayrollDeduction::where('payroll_id', $payroll->id)->pluck('pension', 'employee_id');
        $notify = Employee::whereIn('id', Common::getResortHrEmployeeIds($this->resort->resort_id))->first();
        $maldivians = Employee::with(['resortAdmin', 'position'])->whereIn('id', $pension->keys())->where('residency_type', 'local')->get();
        foreach ($maldivians as $employee) {
            if ((float) $pension[$employee->id] > 0) {
                continue;
            }
            $text = "Employee {$employee->resortAdmin->full_name} ({$employee->position->position_title}) is Maldivian but has no pension deduction applied. Maldivian regulations require a mandatory 7% pension contribution for all Maldivian employees.";
            $c = $this->newCompliance($payroll, $employee->id, 'Payroll', 'Payroll Pension Compliance', $text);
            if (!$c) {
                continue;   // QA L2: already flagged (and HR told) for this period
            }
            try {
                event(new ResortNotificationEvent(Common::nofitication($this->resort->resort_id, 10, 'Payroll Pension Compliance', $text, 0, $notify->id ?? 0, 'Payroll')));
            } catch (\Exception $notifyErr) {
                Log::warning('Pension compliance notification broadcast failed: ' . $notifyErr->getMessage());
            }
            Compliance::logReminder($c->id, $c->resort_id, [$notify->id ?? 0], $this->resort->id ?? null);
        }
    }

    public function saveDraftPayroll(Request $request)
    {
        $request->validate([
            'start_date' => 'required|date',
            'end_date' => 'required|date',
            'status' => 'required|string',
            'payroll_category' => 'nullable|in:Permanent,Casual',
        ]);

        try {
            $resortId = $this->resort->resort_id;
            // §35 — Casual runs entirely separately from Permanent+Intern,
            // even for the same date range, so it needs its own row rather
            // than colliding with (and silently overwriting) the Permanent
            // one for that same period.
            $payrollCategory = $request->payroll_category ?: 'Permanent';

            // QA L4: a run is one monthly cutoff cycle — exactly the periods the run screens offer (index()):
            // previous month's cutoff + 1 to this month's cutoff (short months end on their last day). Every pay
            // rule divides a MONTHLY salary by the period's days, so any other span pays the wrong amount; this
            // also refuses an end date before the start (QA H9).
            $cutoffDay = (int) (PayrollConfig::where('resort_id', $resortId)->value('cutoff_day') ?? 15);
            $end = Carbon::parse($request->end_date)->startOfDay();
            $cycleEnd = $end->copy()->day(min($cutoffDay, $end->daysInMonth));
            $prevMonth = $end->copy()->startOfMonth()->subMonthNoOverflow();
            $cycleStart = $prevMonth->copy()->day(min($cutoffDay, $prevMonth->daysInMonth))->addDay();
            if (!$end->equalTo($cycleEnd) || !Carbon::parse($request->start_date)->startOfDay()->equalTo($cycleStart)) {
                return response()->json([
                    'success' => false,
                    'message' => 'A payroll run covers one monthly cycle: ' . $cycleStart->format('d M Y') . ' to ' . $cycleEnd->format('d M Y')
                        . ' for this end date (cutoff day ' . $cutoffDay . ').',
                ], 422);
            }

            // QA H9: no two runs of the same category may share a day (a changed cutoff day would otherwise let
            // the same days be paid twice). Checked and saved under one lock so two saves at once can't both pass.
            $result = DB::transaction(function () use ($resortId, $payrollCategory, $request) {
                $overlap = Payroll::where('resort_id', $resortId)->where('payroll_category', $payrollCategory)
                    ->whereDate('start_date', '<=', $request->end_date)->whereDate('end_date', '>=', $request->start_date)
                    ->lockForUpdate()->get()
                    ->first(fn ($p) => Carbon::parse($p->start_date)->toDateString() !== Carbon::parse($request->start_date)->toDateString()
                        || Carbon::parse($p->end_date)->toDateString() !== Carbon::parse($request->end_date)->toDateString());
                if ($overlap) {
                    return 'These dates overlap the ' . Carbon::parse($overlap->start_date)->format('d M Y') . ' to '
                        . Carbon::parse($overlap->end_date)->format('d M Y') . ' run (' . $overlap->status . '). The same days cannot be paid twice.';
                }

                // P-02: a payroll for this same period that's already past
                // draft (locked/pending_approval/approved) must be refused, not
                // silently reset back to draft by the updateOrCreate below.
                $existingPayroll = Payroll::where('resort_id', $resortId)
                    ->where('payroll_category', $payrollCategory)
                    ->where('start_date', $request->start_date)
                    ->where('end_date', $request->end_date)
                    ->first();
                if ($existingPayroll && $existingPayroll->status !== 'draft') {
                    return 'This payroll is locked/awaiting approval/approved and can no longer be changed.';
                }

                // The run keeps the rate and currency of the day its draft was (last) started.
                $settings = ResortSiteSettings::where('resort_id', $resortId)->first();
                // ✅ Proceed to save or update draft
                return Payroll::updateOrCreate(
                    [
                        'resort_id' => $resortId,
                        'payroll_category' => $payrollCategory,
                        'start_date' => $request->start_date,
                        'end_date' => $request->end_date
                    ],
                    [
                        'status' => 'draft',
                        'fx_rate' => (float) ($settings->DollertoMVR ?? 0) ?: 15.42,
                        'fx_currency' => ($settings->currency ?? 'Dollar') === 'MVR' ? 'MVR' : 'Dollar',
                    ]
                );
            });
            if (is_string($result)) {
                return response()->json(['success' => false, 'message' => $result], 422);
            }
            $payroll = $result;

            return response()->json([
                'success' => true,
                'message' => 'Payroll draft saved successfully.',
                'payroll_id' => $payroll->id
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error saving payroll draft: ' . $e->getMessage()
            ], 500);
        }
    }

    public function saveEmployeesToPayroll(Request $request)
    {
        try {
            $resortId = $this->resort->resort_id;

            // payroll_id is the write key for every PayrollEmployees row
            // below — verify it belongs to this resort and is still
            // editable (P-02) before attaching anyone to it.
            [$payroll, $error] = $this->editablePayrollOrError($request->payroll_id, $resortId);
            if ($error) return $error;

            $employeeIds = $request->employee_ids ?? [];

            // Support legacy format (array of objects with 'id' key)
            if (empty($employeeIds) && $request->employees) {
                foreach ($request->employees as $employee) {
                    $employeeIds[] = $employee['id'];
                }
            }

            // QA H8: the posted list IS the run's list — ticked employees are added, unticked ones removed (their
            // saved figures go at the next save step, persistComputed). Only employees the picker offers may be
            // added: Active / Probationary / Resigned (a leaver's last month), Casual on a Casual run, everyone
            // else on a Permanent run.
            DB::beginTransaction();
            $kept = [];
            foreach ($employeeIds as $empId) {
                // Fetch Employee details along with position, department and section
                $emp_detail = Employee::with(['position', 'department', 'section'])
                    ->where('id', $empId)
                    ->where('resort_id', $resortId)
                    ->first();

                // Fallback: try by Emp_id if not found by primary key
                if (!$emp_detail) {
                    $emp_detail = Employee::with(['position', 'department', 'section'])
                        ->where('Emp_id', $empId)
                        ->where('resort_id', $this->resort->resort_id)
                        ->first();
                }

                if (!$emp_detail) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'message' => 'Employee not found for ID: ' . $empId
                    ], 404);
                }
                $isCasual = Common::manningCategory($emp_detail->employment_type ?? '') === 'Casual';
                if (!in_array($emp_detail->status, ['Active', 'Probationary', 'Resigned'], true)
                    || $isCasual !== (($payroll->payroll_category ?? 'Permanent') === 'Casual')) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'message' => "Employee {$emp_detail->Emp_id} cannot be paid in this run (status {$emp_detail->status}, "
                            . ($isCasual ? 'Casual' : 'not Casual') . ').',
                    ], 422);
                }
                $kept[] = $emp_detail->id;

                // Check if section exists, otherwise set it to NULL
                $sectionId = $emp_detail->section_id ?? null;

                // Insert or Update payroll employee record
                PayrollEmployees::updateOrCreate(
                    [
                        'payroll_id' => $request->payroll_id,
                        'employee_id' => $emp_detail->id,
                    ],
                    [
                        'Emp_id' => $emp_detail->Emp_id,
                        'position' => $emp_detail->position->id ?? null,
                        'department' => $emp_detail->department->id ?? null,
                        'section' => $sectionId,
                        'paymentMethod' => $emp_detail->payment_mode ?? 'Cash',
                    ]
                );
            }
            PayrollEmployees::where('payroll_id', $payroll->id)->whereNotIn('employee_id', $kept ?: [0])->delete();
            // N3: someone taken out of the run no longer gets the Ramadan allowance here (and can get it elsewhere).
            DB::table('ramadan_allowances')->where('payroll_id', $payroll->id)->whereNotIn('employee_id', $kept ?: [0])->delete();
            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Employees successfully added to payroll.'
            ]);
        } catch (\Exception $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            return response()->json([
                'success' => false,
                'message' => 'Error saving employees: ' . $e->getMessage()
            ], 500);
        }
    }

    public function saveAttendanceToPayroll(Request $request)
    {
        DB::beginTransaction(); // ✅ Start transaction for data consistency

        try {
            // payroll_id is the write key below — verify it belongs to this
            // resort and is still editable (P-02) before writing.
            [$payroll, $error] = $this->editablePayrollOrError($request->payroll_id, $this->resort->resort_id);
            if ($error) {
                DB::rollBack();
                return $error;
            }

            // G1: days and OT always come from Time & Attendance — the posted figures are ignored, and are no
            // longer replayed as overrides. Wrong attendance is fixed in T&A, then the run is recalculated.
            $computed = $this->computePayroll($payroll);
            if (!$computed['ok']) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => $computed['message']], 422);
            }
            $this->persistComputed($payroll, $computed['rows'], ['attendance'], $computed['unit']);
            DB::commit();
            return response()->json(['success' => true, 'message' => 'Employees Attendance successfully added to payroll.']);

        } catch (\Exception $e) {
            DB::rollBack(); // ✅ Rollback in case of error
            Log::error('Error saving Attendance: ' . $e->getMessage()); // ✅ Log error for debugging

            return response()->json([
                'success' => false,
                'message' => 'Error saving Attendance. Please try again.'
            ], 500);
        }
    }

    public function saveAttendanceNote(Request $request)
    {
        try {
            // payroll_id is the write key below — verify it belongs to
            // this resort and is still editable (P-02) before writing.
            [, $error] = $this->editablePayrollOrError($request->payroll_id, $this->resort->resort_id);
            if ($error) return $error;

            // ✅ Fetch attendance record (DO NOT reset existing data)
            $attendance = PayrollTimeAndAttendance::where([
                'payroll_id' => $request->payroll_id,
                'employee_id' => $request->empid
            ])->first();

            // dd($attendance);

            if ($attendance) {
                // ✅ Update ONLY the notes field, keeping other data unchanged
                $attendance->notes = $request->note;
                $attendance->save();
            } else {
                // Only the note — the figures are filled in from Time & Attendance when the step is saved (G1).
                if (!PayrollEmployees::where('payroll_id', $request->payroll_id)->where('employee_id', $request->empid)->exists()) {
                    return response()->json(['success' => false, 'message' => 'This employee is not in the payroll.'], 404);
                }
                $attendance = PayrollTimeAndAttendance::create([
                    'payroll_id' => $request->payroll_id,
                    'employee_id' => $request->empid,
                    'present_days' => 0, 'absent_days' => 0, 'leave_types' => '',
                    'regular_ot_hours' => 0, 'holiday_ot_hours' => 0, 'total_ot' => 0,
                    'notes' => $request->note,
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Note saved successfully!'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to save note. Please try again.'
            ], 500);
        }
    }

    /**
     * Employee IDs (codes) due a service-charge share, for the "Distribute Amount" preview — the same rule the saved
     * figures use (Common::serviceChargeEligibleIds). The page posts employees.id; Emp_id codes are accepted too.
     * Was matched on Emp_id only, so the page's ids never matched and the preview shared the pool among everyone.
     */
    public function getEligibleEmployees(Request $request)
    {
        $resortId = $this->resort->resort_id;
        $ids = collect($request->input('employee_ids', []))->map(function ($item) {
            if (is_array($item)) {
                return $item['id'] ?? null;
            }
            if (is_string($item)) {
                $decoded = json_decode($item, true);
                return is_array($decoded) ? ($decoded['id'] ?? null) : $item;
            }
            return $item;
        })->filter()->map(fn ($id) => (string) $id)->values()->all();

        $employees = Employee::where('resort_id', $resortId)
            ->where(fn ($q) => $q->whereIn('id', array_filter($ids, 'ctype_digit'))->orWhereIn('Emp_id', $ids))
            ->pluck('Emp_id', 'id');
        $eligible = Common::serviceChargeEligibleIds($resortId, $employees->keys()->all());

        return response()->json(array_values(array_map(fn ($id) => (string) $employees[$id], $eligible)));
    }

    public function saveServiceChargesToPayroll(Request $request)
    {
        DB::beginTransaction(); // ✅ Start transaction for data consistency
        // resort_id scope: payroll_id is the write key for every
        // ServiceCharges/PayrollServiceCharge row below.
        $payroll = Payroll::where('id', $request->payroll_id)
            ->where('resort_id', $this->resort->resort_id)
            ->firstOrFail();

        // P-02: refuse writes to a payroll that's already past draft.
        if ($payroll->status !== 'draft') {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'This payroll is locked/awaiting approval/approved and can no longer be changed.',
            ], 422);
        }

        // Extract month and year from payroll dates for service charge calculations
        $payrollDate = Carbon::parse($payroll->start_date);
        $month = $payrollDate->month;
        $year = $payrollDate->year;

        // G1: the month's pool is the one HR input here (kept with who/when); every share is worked out on the
        // server. Deductions are recomputed too — EWT includes service charge, which wasn't known at that step.
        try {
            $pool = round(max(0, (float) ($request->input('total_service_charge', $request->ServiceChargesData[0]['totalServiceCharge'] ?? 0))), 2);
            $reason = trim((string) $request->input('reason', ''));
            if ($this->recordEntry($payroll, null, 'service_charge_pool', $pool, '', null, true) && mb_strlen($reason) < 3) {
                DB::rollBack();
                return response()->json(['success' => false, 'reason_required' => true,
                    'message' => 'Please give a reason for the service charge amount.'], 422);
            }
            ServiceCharges::updateOrCreate(['resort_id' => $this->resort->resort_id, 'month' => $month, 'year' => $year], ['service_charge' => $pool]);
            $this->recordEntry($payroll, null, 'service_charge_pool', $pool, $reason);
            return $this->recomputeAndRespond($payroll, ['service_charge', 'deductions'], 'Employees Service charges successfully added to payroll.');
        } catch (\Exception $e) {
            DB::rollBack(); // ✅ Rollback in case of error
            Log::error('Error saving Service charges: ' . $e->getMessage()); // ✅ Log error for debugging

            return response()->json([
                'success' => false,
                'message' => 'Error saving Service charges. Please try again.'
            ], 500);
        }
    }

    public function saveDeductionsToPayroll(Request $request)
    {
        DB::beginTransaction(); // ✅ Start transaction for data consistency
        // dd($request->all());
        try {
            // payroll_id is the write key below — verify it belongs to
            // this resort and is still editable (P-02) before writing.
            [$payroll, $error] = $this->editablePayrollOrError($request->payroll_id, $this->resort->resort_id);
            if ($error) {
                DB::rollBack();
                return $error;
            }

            // G1: city ledger and "Other" are HR inputs (kept with who/when); every other deduction, and the total,
            // is worked out on the server — the posted figures are ignored.
            // A changed amount needs a reason; amounts already entered through the city-ledger upload or the
            // "Add deduction" window come back unchanged and need none.
            $inPayroll = PayrollEmployees::where('payroll_id', $payroll->id)->pluck('employee_id', 'Emp_id');
            $posted = [];
            // One JSON field: as form fields, PHP silently drops everything past 1,000 of them (about 90 employees).
            $rows = is_string($request->DeductionData) ? json_decode($request->DeductionData, true) : $request->DeductionData;
            if (!is_array($rows)) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'The deductions did not arrive completely. Please try again.'], 422);
            }
            foreach ($rows as $deduction) {
                if ($employeeId = $inPayroll[$deduction['id'] ?? ''] ?? null) {
                    $posted[] = [(int) $employeeId, 'city_ledger', (float) ($deduction['cityLedger'] ?? 0)];
                    $posted[] = [(int) $employeeId, 'other_deduction', (float) ($deduction['other'] ?? 0)];
                }
            }
            $reason = trim((string) $request->input('reason', ''));
            $changes = array_filter($posted, fn ($p) => $this->recordEntry($payroll, $p[0], $p[1], $p[2], '', null, true));
            if ($changes && mb_strlen($reason) < 3) {
                DB::rollBack();
                return response()->json(['success' => false, 'reason_required' => true,
                    'message' => 'City ledger or "Other" amounts changed — please give a reason for the change.'], 422);
            }
            foreach ($changes as [$employeeId, $kind, $amount]) {
                $this->recordEntry($payroll, $employeeId, $kind, $amount, $reason);
            }
            $response = $this->recomputeAndRespond($payroll, ['deductions'], 'Employees Deductions successfully added to payroll.');
            if ($response->getData(true)['success'] ?? false) {
                $this->flagMissingPension($payroll);
            }
            return $response;

        } catch (\Exception $e) {
            DB::rollBack(); // ✅ Rollback in case of error
            Log::error('Error saving Deductions: ' . $e->getMessage()); // ✅ Log error for debugging

            return response()->json([
                'success' => false,
                'message' => 'Error saving Deductions. Please try again.'
            ], 500);
        }
    }

    public function saveReviewsToPayroll(Request $request)
    {
        DB::beginTransaction(); // ✅ Start transaction for data consistency
        // dd($request->reviewData);
        try {
            // payroll_id is the write key below — verify it belongs to
            // this resort and is still editable (P-02) before writing.
            [$payroll, $error] = $this->editablePayrollOrError($request->payroll_id, $this->resort->resort_id);
            if ($error) {
                DB::rollBack();
                return $error;
            }

            // G1: earnings, allowances and net are worked out on the server; the posted figures are ignored.
            // Saves every part, so what is sent for approval is one consistent calculation.
            $computed = $this->computePayroll($payroll);
            if (!$computed['ok']) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => $computed['message']], 422);
            }
            $this->persistComputed($payroll, $computed['rows'], ['attendance', 'service_charge', 'deductions', 'review'], $computed['unit']);
            DB::commit();
            $this->flagMinimumWage($payroll);
            return response()->json(['success' => true, 'message' => 'Employees Earning Review successfully added to payroll.']);

        } catch (\Exception $e) {
            DB::rollBack(); // ✅ Rollback in case of error
            Log::error('Error saving Review: ' . $e->getMessage()); // ✅ Log error for debugging

            return response()->json([
                'success' => false,
                'message' => 'Error saving Review. Please try again.'
            ], 500);
        }
    }

    /** The GM approves on the run's totals; everyone else outside HR/Finance stays out. */
    private function abortUnlessTotalsReader($payrollId): void
    {
        abort_unless(Common::canAccessPayroll()
            || ((Common::getEmployeeRankPosition($this->resort->GetEmployee)['rank'] ?? null) === 'GM'
                && PayrollApproval::where('payroll_id', $payrollId)->where('resort_id', $this->resort->resort_id)->exists()), 403);
    }

    /** N3: this run's employees for the Ramadan allowance pop-up — who the grid includes, who needs attention, what is confirmed. */
    public function ramadanList(Request $request)
    {
        $payroll = Payroll::where('id', $request->payroll_id)->where('resort_id', $this->resort->resort_id)->first();
        if (!$payroll) {
            return response()->json(['success' => false, 'message' => 'Payroll not found.'], 404);
        }
        if ($payroll->payroll_category === 'Casual' || !RamadanAllowance::gridDefinesOne((int) $payroll->resort_id)) {
            return response()->json(['success' => true, 'available' => false]);
        }
        $ramadan = RamadanAllowance::forRun($payroll);
        $rows = RamadanAllowance::rows((int) $payroll->resort_id, PayrollEmployees::where('payroll_id', $payroll->id)->pluck('employee_id')->all(),
            $ramadan['year'], (int) $payroll->id);
        $confirmed = RamadanAllowance::confirmation((int) $payroll->id);
        $chosen = DB::table('ramadan_allowances')->where('payroll_id', $payroll->id)->pluck('employee_id')->map(fn ($id) => (int) $id);
        $known = $chosen->merge(array_column($confirmed->left_out ?? [], 'id'));
        return response()->json([
            'success' => true, 'available' => true, 'editable' => $payroll->status === 'draft',
            'year' => $ramadan['year'], 'starts' => $ramadan['starts']->format('d M Y'), 'due' => $ramadan['due'],
            'can_set_religion' => Common::canManageEmployeeRecords(),
            'rows' => $rows->whereIn('status', ['eligible', 'attention'])->values(),
            'not_covered' => $rows->where('status', 'not_covered')->count(),
            'confirmed' => $confirmed && $chosen->isNotEmpty() ? [
                'employees' => $chosen, 'filters' => $confirmed->filters,
                'reasons' => (object) collect($confirmed->left_out)->where('reason', '!=', 'Not in the filter')->pluck('reason', 'id')->all(),
                // Joined the grid's list after HR confirmed (added to the run, religion filled in): HR should look again.
                'new' => $rows->where('status', 'eligible')->whereNotIn('id', $known->all())->count(),
            ] : null,
        ]);
    }

    /** N3: HR confirms who gets it. The browser sends the choice and the reasons; amounts come from the grid. */
    public function ramadanSave(Request $request)
    {
        $data = $request->validate([
            'payroll_id' => 'required|integer',
            'who' => 'required|in:' . implode(',', array_keys(RamadanAllowance::FILTERS)),
            'departments' => 'nullable|array', 'departments.*' => 'integer',
            'employees' => 'required|array', 'employees.*' => 'integer',
            'reasons' => 'nullable|array', 'reasons.*' => 'nullable|string|max:300',
        ]);
        DB::beginTransaction();
        [$payroll, $error] = $this->editablePayrollOrError($data['payroll_id'], $this->resort->resort_id);
        if (!$error && $payroll->payroll_category === 'Casual') {
            $error = response()->json(['success' => false, 'message' => 'Casual employees have no benefit grid, so there is no Ramadan allowance in this run.'], 422);
        }
        if ($error) {
            DB::rollBack();
            return $error;
        }
        try {
            $message = RamadanAllowance::confirm($payroll, PayrollEmployees::where('payroll_id', $payroll->id)->pluck('employee_id')->all(),
                ['who' => $data['who'], 'departments' => $data['departments'] ?? []], $data['reasons'] ?? [], $data['employees'], Auth::guard('resort-admin')->id());
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            $message = 'Someone on the list was just given this Ramadan\'s allowance in another payroll or final settlement. Open the list again.';
        }
        if ($message) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => $message], 422);
        }
        return $this->recomputeAndRespond($payroll, ['deductions', 'review'], 'Ramadan allowance added to this payroll.');
    }

    public function ramadanRemove(Request $request)
    {
        $request->validate(['payroll_id' => 'required|integer']);
        DB::beginTransaction();
        [$payroll, $error] = $this->editablePayrollOrError($request->payroll_id, $this->resort->resort_id);
        if ($error) {
            DB::rollBack();
            return $error;
        }
        RamadanAllowance::remove($payroll, Auth::guard('resort-admin')->id());
        return $this->recomputeAndRespond($payroll, ['deductions', 'review'], 'Ramadan allowance removed from this payroll.');
    }

    /** N3: HR fills in a missing religion from the payroll screen; it is saved on the employee's profile. */
    public function ramadanSetReligion(Request $request)
    {
        abort_unless(Common::canManageEmployeeRecords(), 403);
        $data = $request->validate(['payroll_id' => 'required|integer', 'employee_id' => 'required|integer', 'religion' => 'required|in:0,1']);
        [$payroll, $error] = $this->editablePayrollOrError($data['payroll_id'], $this->resort->resort_id);
        if ($error) {
            return $error;
        }
        $employee = Employee::where('id', $data['employee_id'])->where('resort_id', $this->resort->resort_id)
            ->whereIn('id', PayrollEmployees::where('payroll_id', $payroll->id)->select('employee_id'))->first();
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'This employee is not in the payroll.'], 404);
        }
        if (in_array((string) $employee->religion, ['0', '1'], true)) {
            return response()->json(['success' => false, 'message' => 'The religion is already recorded. Change it on the employee\'s profile.'], 422);
        }
        $employee->religion = (string) $data['religion'];
        $employee->save();
        // HR has answered: tell whoever asked, once nobody is missing any more.
        $askedBy = DB::table('resort_notifications')->where('resort_id', $payroll->resort_id)->where('page_id', 'ramadan-religion')
            ->where('request_id', $payroll->id)->orderByDesc('id')->value('created_by');
        $asker = $askedBy ? Employee::where('resort_id', $payroll->resort_id)->where('Admin_Parent_id', $askedBy)->value('id') : null;
        if ($asker && $this->ramadanMissing($payroll)->isEmpty()) {
            try {
                Common::notifyEmployees($payroll->resort_id, [$asker], 'Employee Religion Updated',
                    'HR has added every missing religion. You can now confirm the Ramadan allowance in the payroll run.', 'Payroll', $payroll->id);
            } catch (\Exception $e) {
                Log::warning('Ramadan religion notice failed: ' . $e->getMessage());
            }
        }
        return response()->json(['success' => true, 'message' => 'Religion saved on the employee\'s profile.']);
    }

    /** This run's employees with no religion recorded, except those the grid leaves out anyway. */
    private function ramadanMissing(Payroll $payroll)
    {
        return RamadanAllowance::rows((int) $payroll->resort_id, PayrollEmployees::where('payroll_id', $payroll->id)->pluck('employee_id')->all(),
            RamadanAllowance::forRun($payroll)['year'], (int) $payroll->id)->where('status', '!=', 'not_covered')->whereNull('religion')->values();
    }

    /** N3: Finance runs payroll but only HR records a religion, so Finance asks HR from the payroll screen. */
    public function ramadanAskHr(Request $request)
    {
        [$payroll, $error] = $this->editablePayrollOrError($request->payroll_id, $this->resort->resort_id);
        if ($error) {
            return $error;
        }
        $missing = $this->ramadanMissing($payroll);
        $hr = Common::getResortHrEmployeeIds($payroll->resort_id);
        if ($missing->isEmpty() || !$hr) {
            return response()->json(['success' => false, 'message' => $hr ? 'No religion is missing any more.' : 'No active HR employee was found to ask.'], 422);
        }
        Common::notifyEmployees($payroll->resort_id, $hr, 'Employee Religion Request',
            $missing->count() . ' employee(s) have no religion recorded, so their Ramadan allowance cannot be decided. Please add it before the payroll is sent for approval.',
            'Payroll', $payroll->id, 'ramadan-religion');
        return response()->json(['success' => true, 'message' => 'HR has been asked to add the missing religions.']);
    }

    /** N3: the short page HR opens from that notice (HR heads cannot open a draft run itself). */
    public function ramadanMissingReligion($id)
    {
        abort_unless(Common::canManageEmployeeRecords(), 403);
        $payroll = Payroll::where('id', $id)->where('resort_id', $this->resort->resort_id)->firstOrFail();
        return view('resorts.payroll.run.missing_religion', ['page_title' => 'Missing Religion', 'payroll' => $payroll,
            'rows' => $payroll->status === 'draft' ? $this->ramadanMissing($payroll) : collect()]);
    }

    /** N3: what the approvers see about the allowance (total, filter, who was left out, who confirmed it). */
    public function ramadanSummary(Request $request)
    {
        $payroll = Payroll::where('id', $request->payroll_id)->where('resort_id', $this->resort->resort_id)->first();
        abort_unless($payroll, 404);
        $this->abortUnlessTotalsReader($payroll->id);
        return response()->json(['success' => true, 'summary' => RamadanAllowance::summary($payroll)]);
    }

    public function fetchTotalPayrollAmount(Request $request)
    {
        $request->validate([
            'payrollId' => [
                'required',
                Rule::exists('payroll', 'id')->where('resort_id', $this->resort->resort_id),
            ],
        ]);

        $payrollId = $request->payrollId;

        $this->abortUnlessTotalsReader($payrollId);

        // Sum net salary from payroll_review table
        $totalPayroll = PayrollReview::where('payroll_id', $payrollId)->sum('net_salary');
        $totalEarnedSalary = PayrollReview::where('payroll_id', $payrollId)->sum('earned_salary');
        $totalServiceCharge = PayrollReview::where('payroll_id', $payrollId)->sum('service_charge');
        $totalDeductions = PayrollReview::where('payroll_id', $payrollId)->sum('total_deductions');
        $totalEmployees = PayrollReview::where('payroll_id', $payrollId)->count();

        $totalEarnings = PayrollReview::where('payroll_id', $payrollId)->sum('total_earnings');
        $totalAllowances = PayrollReview::where('payroll_id', $payrollId)->sum('earnings_allowance');
        $totalOT = PayrollReview::where('payroll_id', $payrollId)->sum('earnings_overtime');

        return response()->json([
            'success' => true,
            'total_payroll' => round($totalPayroll, 2),
            'total_earned_salary' => round($totalEarnedSalary, 2),
            'total_service_charge' => round($totalServiceCharge, 2),
            'total_allowances' => round($totalAllowances, 2),
            'total_ot' => round($totalOT, 2),
            'total_earnings' => round($totalEarnings, 2),
            'total_deductions' => round($totalDeductions, 2),
            'total_employees' => $totalEmployees,
        ]);
    }

    /**
     * Lock = finalize the run: totals from PayrollReview, status 'locked', and
     * close out the advance/loan recovery schedules and staff-shop payments
     * deducted in this period. Caller owns the DB transaction. Shared by the
     * final approval (approvePayroll) and the legacy stuck-run endpoint below
     * so the two can't drift.
     */
    private function finalizeAndLockPayroll(Payroll $payroll, string $draftDate): void
    {
        ResortSiteSettings::withRun($payroll, fn () => $this->lockAtRunRate($payroll, $draftDate));
    }

    private function lockAtRunRate(Payroll $payroll, string $draftDate): void
    {
        $payrollId = $payroll->id;

        // Totals from DB (don't trust frontend values which may have comma formatting issues)
        $payroll->update([
            'total_payroll' => round(PayrollReview::where('payroll_id', $payrollId)->sum('net_salary'), 2),
            'total_employees' => PayrollReview::where('payroll_id', $payrollId)->count(),
            'draft_date' => $draftDate,
            'status' => 'locked',
        ]);

        foreach (PayrollDeduction::where('payroll_id', $payrollId)->get() as $deduction) {
            $employeeId = $deduction->employee_id;

            if ($deduction->advance_loan > 0) {
                // Close out exactly what this run deducted (run currency), against the instalments
                // fetchAdvanceRecovery() summed it from (Common::recoverableInstalments), oldest first, each in its
                // advance's own currency (QA C2). Was: every Pending row in the period marked Paid whatever was
                // deducted. When net pay could not cover it all (rule 4, QA H10) the uncovered part of an
                // instalment stays Pending as its own row, so the next run collects it (rule 3).
                $settings ??= ResortSiteSettings::where('resort_id', $payroll->resort_id)->first();
                $runMvr = ($settings->currency ?? 'Dollar') === 'MVR';
                $fx = (float) ($settings->DollertoMVR ?? 0) ?: 15.42;
                $toRun = fn ($amount, $cur) => $runMvr ? ($cur === 'MVR' ? $amount : $amount * $fx) : ($cur === 'MVR' ? $amount / $fx : $amount);
                $fromRun = fn ($amount, $cur) => $runMvr ? ($cur === 'MVR' ? $amount : $amount / $fx) : ($cur === 'MVR' ? $amount * $fx : $amount);
                $left = (float) $deduction->advance_loan;
                foreach (Common::recoverableInstalments([$employeeId], Carbon::parse($payroll->end_date)->toDateString()) as $due) {
                    if ($left < 0.005) {
                        break;
                    }
                    $row = PayrollRecoverySchedule::find($due->id);
                    $dueRun = $toRun((float) $due->amount, $due->currency);
                    if ($dueRun - $left > 0.01) {
                        $paidPart = round($fromRun($left, $due->currency), 2);
                        $row->replicate()->fill(['amount' => round((float) $row->amount - $paidPart, 2), 'status' => 'Pending',
                            'interest_amount' => 0, 'remark' => trim(($row->remark ? $row->remark . ' ' : '') . '(balance carried from run ' . $payroll->id . ')')])->save();
                        $row->amount = $paidPart;
                        $left = 0;
                    } else {
                        $left -= $dueRun;
                    }
                    $row->status = 'Paid';
                    $row->recovery_date = now();
                    $row->recovered_via = 'payroll_run';
                    $row->save();
                }
            }

            if ($deduction->staff_shop > 0) {
                // Settle exactly what this run deducted, against the purchases it was summed
                // from (fetch: Consented / Partial Paid outstanding balances), oldest first.
                // Was: one row with status 'pending' (no such value — the real one is
                // 'Pending Consent') inside the period marked Paid, whatever was deducted, and
                // payroll_deducted never recorded. Purchases without consent are never touched.
                // The run shows the resort's display currency (index()); $remaining is kept in USD.
                // Shop QA C1: each purchase's amounts are in its own payments.currency, so the USD
                // share taken is converted back to that currency before it is recorded.
                $settings = ResortSiteSettings::where('resort_id', $payroll->resort_id)->first();
                $shopRate = (float) ($settings->DollertoMVR ?? 0) ?: 15.42;
                $remaining = (float) $deduction->staff_shop;
                if (($settings->currency ?? 'Dollar') === 'MVR') {
                    $remaining /= $shopRate;
                }
                $shopDeductedUsd = $remaining;
                $purchases = Payment::where('emp_id', $employeeId)->whereIn('status', ['Consented', 'Partial Paid'])
                    ->orderBy('purchased_date')->orderBy('id')->get();
                foreach ($purchases as $purchase) {
                    if ($remaining < 0.005) {
                        break;
                    }
                    $outstanding = max(0, (float) $purchase->price - (float) $purchase->cash_paid - (float) $purchase->payroll_deducted - (float) $purchase->settled_amount);
                    $outstandingUsd = Payment::toUsd($outstanding, $purchase->currency, $shopRate);
                    if ($outstandingUsd < 0.005) {
                        continue;
                    }
                    $takeUsd = min($outstandingUsd, $remaining);
                    $closes = ($outstandingUsd - $takeUsd) < 0.005;
                    $take = $closes ? $outstanding : ($purchase->currency === 'MVR' ? $takeUsd * $shopRate : $takeUsd);
                    $purchase->payroll_deducted = round((float) $purchase->payroll_deducted + $take, 2);
                    $purchase->status = $closes ? 'Paid' : 'Partial Paid';
                    $purchase->save();
                    $remaining -= $takeUsd;
                }
                // Shop rule 9 / QA M3: tell the employee what payroll deducted for the shop.
                try {
                    Common::notifyEmployees($payroll->resort_id, [$employeeId], 'Staff shop deduction',
                        'Payroll deducted ' . Common::formatCurrency($shopDeductedUsd - max(0, $remaining), 'USD') . ' for your staff shop purchases.',
                        'Payroll', $payroll->id);
                } catch (\Throwable $e) {
                    \Log::warning('Shop deduction notification failed: ' . $e->getMessage());
                }
            }
        }
    }

    private function notifyPayrollLocked(Payroll $payroll): void
    {
        // payroll table has no created_by/creator column, so notify HR
        // (the role that audits payroll) that this run is finalized.
        try {
            Common::notifyEmployees(
                $payroll->resort_id,
                Common::getResortHrEmployeeIds($payroll->resort_id),
                'Payroll Locked',
                "Payroll for period {$payroll->start_date} to {$payroll->end_date} has been locked/finalized.",
                'Payroll',
                $payroll->id
            );
        } catch (\Exception $e) {
            \Log::warning('Payroll lock notification failed: ' . $e->getMessage());
        }
    }

    /**
     * Legacy: payroll now locks automatically on the final approval
     * (approvePayroll). This endpoint only finalizes runs left stuck at
     * 'approved' before that change; it refuses everything else so approvals
     * can't be bypassed.
     */
    public function saveSummaryToPayroll(Request $request)
    {
        try {
            $payroll = Payroll::where('id', $request->payroll_id)->where('resort_id', $this->resort->resort_id)->first();
            if (!$payroll) {
                return response()->json(['success' => false, 'message' => 'Payroll not found.'], 404);
            }
            if ($payroll->status !== 'approved') {
                return response()->json([
                    'success' => false,
                    'message' => 'Payroll locks automatically once all approvers have approved. It cannot be locked manually.',
                ], 422);
            }

            if ($mismatch = $this->payrollMismatches($payroll)) {
                return response()->json(['success' => false, 'message' => $mismatch], 422);
            }
            DB::transaction(fn () => $this->finalizeAndLockPayroll($payroll, now()->format('Y-m-d')));
            $this->notifyPayrollLocked($payroll);

            return response()->json([
                'success' => true,
                'message' => 'Payroll Locked Successfully.',
                'redirect_url' => route('payroll.view', ['payroll_id' => base64_encode($payroll->id)])
            ]);
        } catch (\Exception $e) {
            Log::error('Error for payroll locking: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error locking Payroll. Please try again.'
            ], 500);
        }
    }

    /**
     * Send payroll for approval — creates approval chain entries
     */
    public function sendForApproval(Request $request)
    {
        $payrollId = $request->payroll_id;
        $resortId = $this->resort->resort_id;

        $payroll = Payroll::where('id', $payrollId)->where('resort_id', $resortId)->firstOrFail();

        // Order is draft -> send for approval -> Finance EXCOM -> HR EXCOM -> GM;
        // the final approval locks the payroll automatically. Anything already
        // pending_approval/approved/locked can't be re-sent.
        if ($payroll->status !== 'draft') {
            return response()->json([
                'success' => false,
                'message' => 'Only a draft payroll can be sent for approval.',
            ], 422);
        }

        // G1: what goes into the approval chain is a fresh server calculation.
        $computed = $this->computePayroll($payroll);
        if (!$computed['ok']) {
            return response()->json(['success' => false, 'message' => $computed['message']], 422);
        }
        // QA M5-H11 (rule 8): days punched outside the zone must be reviewed (confirmed or rejected) before the run goes on.
        $geoPending = ParentAttendace::from('parent_attendaces as pa')
            ->join('employees as e', 'e.id', '=', 'pa.Emp_id')->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->where('pa.resort_id', $resortId)->where('pa.geofence_review_status', 'pending')
            ->whereBetween('pa.date', [Carbon::parse($payroll->start_date)->toDateString(), Carbon::parse($payroll->end_date)->toDateString()])
            ->orderBy('pa.date')->get(['pa.date', 'ra.first_name', 'ra.last_name']);
        if ($geoPending->isNotEmpty()) {
            $list = $geoPending->map(fn ($r) => e(trim($r->first_name . ' ' . $r->last_name)) . ' (' . Carbon::parse($r->date)->format('d M Y') . ')');
            return response()->json(['success' => false, 'message' => 'Days punched outside the work zone still need a review (confirm or reject, from the mobile app) before this payroll can be sent: '
                . $list->take(15)->implode(', ') . ($list->count() > 15 ? ' … and ' . ($list->count() - 15) . ' more.' : '.')], 422);
        }
        // Wave A hard checks (policy payroll.pre_run_hard_checks): nothing goes to the approvers while any is open.
        $blockers = \App\Services\Payroll\PayrollChecks::hardChecks($payroll, $computed['rows']);
        if ($blockers) {
            return response()->json(['success' => false, 'blockers' => $blockers,
                'message' => 'Fix these before sending for approval:<br>' . implode('<br>', array_map('e', array_slice($blockers, 0, 15)))
                    . (count($blockers) > 15 ? '<br>… and ' . (count($blockers) - 15) . ' more.' : '')], 422);
        }
        DB::transaction(fn () => $this->persistComputed($payroll, $computed['rows'], ['attendance', 'service_charge', 'deductions', 'review'], $computed['unit']));

        // Define the 3-step approval chain
        $approvalChain = [
            ['step_order' => 1, 'role_title' => 'Finance EXCOM'],
            ['step_order' => 2, 'role_title' => 'HR EXCOM'],
            ['step_order' => 3, 'role_title' => 'GM'],
        ];

        // Create or reset approval entries (reset all to pending when re-sending after rejection)
        foreach ($approvalChain as $step) {
            PayrollApproval::updateOrCreate(
                ['payroll_id' => $payrollId, 'step_order' => $step['step_order']],
                [
                    'resort_id' => $resortId,
                    'role_title' => $step['role_title'],
                    'status' => 'pending',
                    'approver_id' => null,
                    'approver_name' => null,
                    'remarks' => null,
                    'approved_at' => null,
                ]
            );
        }

        // Update payroll status
        $payroll->update(['status' => 'pending_approval']);

        // Send notification to the first approver (Finance EXCOM)
        $this->notifyApprover($payrollId, $resortId, 1);

        return response()->json(['success' => true, 'message' => 'Payroll sent for approval.']);
    }

    /** Wave A: employees whose net pay is far from their own recent baseline (deterministic; shown on the Review step). */
    public function anomalies($payroll_id)
    {
        $payroll = Payroll::where('id', $payroll_id)->where('resort_id', $this->resort->resort_id)->firstOrFail();
        return response()->json(['success' => true, 'rows' => \App\Services\Payroll\PayrollChecks::anomalies($payroll),
            'threshold' => PolicyResolver::get('payroll.anomaly_threshold_pct', null, null, (int) $payroll->resort_id),
            // Wave C: computed commentary now, AI-phrased once the queued job has stored it (no AI call in this GET)
            // Nothing to say before the review is saved the first time (it read "0.00 across 0 employees, -100%").
            'commentary' => DB::table('payroll_reviews')->where('payroll_id', $payroll->id)->exists() ? \App\Services\Payroll\PayrollCommentary::forRun($payroll) : null]);
    }

    /** Wave A: BML bank upload / MIRA EWT / MRPS file of an approved or locked run (?type=xlsx for Excel). */
    public function statutoryExport(Request $request, $payroll_id, $format)
    {
        $payroll = Payroll::where('id', $payroll_id)->where('resort_id', $this->resort->resort_id)->firstOrFail();
        try {
            return \App\Services\Payroll\StatutoryExports::download($payroll, (string) $format, (string) $request->query('type', 'csv'));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Approve or reject payroll at current step
     */
    public function approvePayroll(Request $request)
    {
        // QA L1: anything other than an explicit approve/reject was treated as an approval.
        $request->validate(['action' => 'required|in:approve,reject', 'payroll_id' => 'required|integer']);
        $payrollId = $request->payroll_id;
        $resortId = $this->resort->resort_id;
        $currentUser = \Auth::guard('resort-admin')->user();
        $employee = $currentUser->GetEmployee ?? null;

        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Employee not found.'], 403);
        }

        // The step this user (or whoever they are covering for today) can approve on this payroll.
        $approvalStep = self::actionableStepFor($employee, $resortId, $payrollId);
        if (!$approvalStep) {
            return response()->json(['success' => false, 'message' => 'You are not authorized to approve this payroll.'], 403);
        }

        // resort_id scoped so a Finance/HR EXCOM/GM whose rank matches the
        // step can't approve/reject another resort's pending approval row
        // by guessing its payroll_id — this check must happen before the
        // ->update() below, not after.
        $approval = PayrollApproval::where('payroll_id', $payrollId)
            ->where('resort_id', $resortId)
            ->where('step_order', $approvalStep)
            ->where('status', 'pending')
            ->first();

        if (!$approval) {
            return response()->json(['success' => false, 'message' => 'This step is not pending your approval.'], 400);
        }

        // Check that previous steps are approved
        $previousPending = PayrollApproval::where('payroll_id', $payrollId)
            ->where('step_order', '<', $approvalStep)
            ->where('status', '!=', 'approved')
            ->exists();

        if ($previousPending) {
            return response()->json(['success' => false, 'message' => 'Previous approval steps must be completed first.'], 400);
        }

        // resort_id scope: Payroll::find by primary key alone would let
        // a user of one resort read another's payroll metadata if the
        // id is known.
        $payroll = Payroll::where('id', $payrollId)
            ->where('resort_id', $this->resort->resort_id)
            ->firstOrFail();

        $isReject = $request->action === 'reject';

        if ($payroll->status !== 'pending_approval') {
            return response()->json(['success' => false, 'message' => 'This payroll is not awaiting approval.'], 422);
        }
        // G1: every approval step re-checks the saved figures against a fresh calculation (runs already in the
        // chain included). A reject is always allowed — it sends the run back to draft to be corrected.
        if (!$isReject && ($mismatch = $this->payrollMismatches($payroll))) {
            return response()->json(['success' => false, 'message' => $mismatch], 422);
        }

        // Frozen signature, only for an approve (same pattern as Final Settlement).
        $signatureFields = $isReject ? [] : Common::snapshotSignature($currentUser->id, 'payroll-approval', $approval->id);

        // The final approval and the auto-lock commit together, so a failure
        // can't leave a fully-approved but half-locked run.
        $allApproved = false;
        $alreadyActed = false;
        DB::transaction(function () use ($approval, $isReject, $request, $employee, $currentUser, $signatureFields, $payroll, $payrollId, &$allApproved, &$alreadyActed) {
            // QA M3: two clicks at once both passed the checks above, so the final approval (and the staff-shop /
            // loan settlement in finalizeAndLockPayroll) could run twice. Lock the run, re-check inside.
            $lockedRun = Payroll::whereKey($payroll->id)->lockForUpdate()->first();
            $fresh = PayrollApproval::whereKey($approval->id)->lockForUpdate()->first();
            if (!$lockedRun || $lockedRun->status !== 'pending_approval' || !$fresh || $fresh->status !== 'pending') {
                $alreadyActed = true;
                return;
            }
            $approval->update([
                'status' => $isReject ? 'rejected' : 'approved',
                'approver_id' => $employee->id,
                'approver_name' => $currentUser->first_name . ' ' . $currentUser->last_name,
                'remarks' => $request->remarks,
                'approved_at' => now(),
                'signature_img' => $signatureFields['signature_img'] ?? null,
                'signature_name' => $signatureFields['name'] ?? null,
                'signed_at' => $signatureFields['timestamp'] ?? null,
            ]);

            if (!$isReject) {
                $allApproved = PayrollApproval::where('payroll_id', $payrollId)
                    ->where('status', '!=', 'approved')
                    ->doesntExist();
                if ($allApproved) {
                    $this->finalizeAndLockPayroll($payroll, now()->format('Y-m-d'));
                }
            }
        });
        if ($alreadyActed) {
            return response()->json(['success' => false, 'message' => 'This step was already actioned. Refresh the page.'], 409);
        }

        $period = Common::formatDate($payroll->start_date) . ' - ' . Common::formatDate($payroll->end_date);
        $approverName = $currentUser->first_name . ' ' . $currentUser->last_name;

        if ($request->action === 'reject') {
            $payroll->update(['status' => 'draft']);

            // Notify supervisor (rank 5) about rejection
            $supervisor = Employee::where('resort_id', $resortId)->where('rank', 5)->first();
            if ($supervisor) {
                try {
                    Common::notifyEmployees(
                        $resortId,
                        [$supervisor->id],
                        'Payroll Rejected',
                        "Payroll for period {$period} was rejected by {$approverName}. Reason: " . ($request->remarks ?? 'No reason provided'),
                        'Payroll Approval',
                        $payrollId
                    );
                } catch (\Exception $e) {
                    \Log::warning('Payroll rejection notification failed: ' . $e->getMessage());
                }
            }

            return response()->json(['success' => true, 'message' => 'Payroll has been rejected.']);
        }

        // All 3 steps approved: already locked in the transaction above.
        if ($allApproved) {
            $this->notifyPayrollLocked($payroll);

            // Notify supervisor that all approvals are done
            $supervisor = Employee::where('resort_id', $resortId)->where('rank', 5)->first();
            if ($supervisor) {
                try {
                    Common::notifyEmployees(
                        $resortId,
                        [$supervisor->id],
                        'Payroll Fully Approved',
                        "Payroll for period {$period} has been fully approved by all approvers and locked.",
                        'Payroll Approval',
                        $payrollId
                    );
                } catch (\Exception $e) {
                    \Log::warning('Payroll fully-approved notification failed: ' . $e->getMessage());
                }
            }
        } else {
            // Notify next approver
            $this->notifyApprover($payrollId, $resortId, $approvalStep + 1);

            // Notify supervisor about partial approval progress
            $supervisor = Employee::where('resort_id', $resortId)->where('rank', 5)->first();
            if ($supervisor) {
                $stepTitles = [1 => 'Finance EXCOM', 2 => 'HR EXCOM', 3 => 'GM'];
                try {
                    Common::notifyEmployees(
                        $resortId,
                        [$supervisor->id],
                        'Payroll Approval Progress',
                        "Payroll for period {$period} has been approved by {$approverName} (" . ($stepTitles[$approvalStep] ?? '') . ").",
                        'Payroll Approval',
                        $payrollId
                    );
                } catch (\Exception $e) {
                    \Log::warning('Payroll approval-progress notification failed: ' . $e->getMessage());
                }
            }
        }

        return response()->json(['success' => true, 'message' => 'Payroll approved successfully.']);
    }

    /**
     * Get approval status for a payroll
     */
    public function getApprovalStatus(Request $request)
    {
        $payrollId = $request->payroll_id;
        $approvals = PayrollApproval::where('payroll_id', $payrollId)
            ->orderBy('step_order')
            ->get();

        // resort_id scope so an authorised user can't read another
        // resort's payroll by guessing the id.
        $payroll = Payroll::where('id', $payrollId)
            ->where('resort_id', $this->resort->resort_id)
            ->firstOrFail();

        // Determine current user's role
        $currentUser = \Auth::guard('resort-admin')->user();
        $employee = $currentUser->GetEmployee ?? null;
        $userApprovalStep = self::actionableStepFor($employee, $this->resort->resort_id, $payrollId);

        // Whoever runs the payroll may send it: a supervisor, or Finance HOD / EXCOM (the same people index() lets in).
        // Supervisors have been app-only since May 2026, so with "supervisor" alone nobody could send a run.
        $isSupervisor = $employee && ((int) $employee->rank === 5
            || (in_array((int) $employee->rank, [1, 2], true) && Common::isFinanceDepartment($employee->Dept_id ?? null)));

        return response()->json([
            'success' => true,
            'approvals' => $approvals,
            'payroll_status' => $payroll->status ?? 'draft',
            'user_approval_step' => $userApprovalStep,
            'is_supervisor' => $isSupervisor,
            // Legacy: only runs stuck at 'approved' before auto-lock existed.
            'can_lock' => $payroll->status === 'approved' && $isSupervisor,
        ]);
    }

    /**
     * Steps this employee may approve: their own, plus those of anyone they are
     * covering for today (task delegation) — Common::actingEmployees().
     */
    public static function approvalStepsFor($employee, $resortId): array
    {
        return Common::actingEmployees($employee, $resortId)
            ->map(fn ($e) => self::getApprovalStepForUser(Common::getEmployeeRankPosition($e), $e))
            ->filter()->unique()->values()->all();
    }

    /**
     * Of those steps, the one this payroll is waiting on (pending, every earlier step
     * approved); otherwise their first step, so approvePayroll() reports why it can't act.
     */
    public static function actionableStepFor($employee, $resortId, $payrollId): ?int
    {
        $steps = self::approvalStepsFor($employee, $resortId);
        foreach ($steps as $step) {
            $waiting = PayrollApproval::where('payroll_id', $payrollId)->where('resort_id', $resortId)
                ->where('step_order', $step)->where('status', 'pending')->exists()
                && !PayrollApproval::where('payroll_id', $payrollId)->where('step_order', '<', $step)->where('status', '!=', 'approved')->exists();
            if ($waiting) {
                return $step;
            }
        }
        return $steps[0] ?? null;
    }

    /**
     * Determine which approval step a user can approve based on their role.
     * Public + static so the centralized Approvals inbox lists exactly the
     * payrolls this endpoint will let the user act on.
     */
    public static function getApprovalStepForUser($rankPosition, $employee)
    {
        if (!$rankPosition || !$employee) return null;

        $rank = $rankPosition['rank'];
        $position = $rankPosition['position'];

        // Step 1: Finance EXCOM (rank=EXCOM + Finance department)
        if ($rank === 'EXCOM' && $position === 'Finance') return 1;

        // Step 2: HR EXCOM (rank=EXCOM + HR department)
        if ($rank === 'EXCOM' && $position === 'HR') return 2;

        // Step 3: GM
        if ($rank === 'GM') return 3;

        return null;
    }

    /**
     * Send notification to the approver at a specific step
     */
    private function notifyApprover($payrollId, $resortId, $stepOrder)
    {
        // resort_id is already passed in by the caller; use it to
        // scope the lookup so a cross-resort id can't surface here
        // either.
        $payroll = Payroll::where('id', $payrollId)
            ->where('resort_id', $resortId)
            ->first();
        if (!$payroll) return;
        $period = Common::formatDate($payroll->start_date) . ' - ' . Common::formatDate($payroll->end_date);

        $stepTitles = [1 => 'Finance EXCOM', 2 => 'HR EXCOM', 3 => 'GM'];
        $roleTitle = $stepTitles[$stepOrder] ?? '';

        // Find the approver employee
        $approver = null;
        if ($stepOrder == 1) {
            // Verify-3 M5: the Finance department by the shared alias rule, not an exact name.
            $approver = Employee::where('resort_id', $resortId)->where('rank', 1)->where(fn ($q) => $q->whereNull('status')->orWhereIn('status', ['Active', 'Probationary']))->orderBy('id')->get()
                ->first(fn ($e) => Common::isFinanceDepartment($e->Dept_id, $resortId));
        } elseif ($stepOrder == 2) {
            $approver = Employee::where('resort_id', $resortId)->where('rank', 1)
                ->where(fn ($q) => $q->whereNull('status')->orWhereIn('status', ['Active', 'Probationary']))
                ->whereIn('Dept_id', Common::hrDepartmentIds($resortId))->orderBy('id')->first(); // Verify-3 M5: isHRDepartment alias rule
        } elseif ($stepOrder == 3) {
            // W2-C round 4: active approvers only (a departed EXCOM/GM was picked before).
            $approver = Employee::where('resort_id', $resortId)->where('rank', 8)
                ->where(fn ($q) => $q->whereNull('status')->orWhereIn('status', ['Active', 'Probationary']))->orderBy('id')->first();
        }

        if ($approver) {
            try {
                Common::notifyEmployees(
                    $resortId,
                    [$approver->id], // employee.id, not Admin_Parent_id
                    'Payroll Approval Required',
                    "Payroll for period {$period} requires your approval as {$roleTitle}.",
                    'Payroll Approval',
                    $payrollId
                );
            } catch (\Exception $e) {
                \Log::warning('Payroll approver notification failed: ' . $e->getMessage());
            }
        }
    }

    public function getDraftStepData(Request $request)
    {
        $step = $request->step; // Get the step identifier
        $sessionData = Session::get('payroll_form', []);

        if (isset($sessionData[$step])) {
            return response()->json(['success' => true, 'data' => $sessionData[$step]]);
        }

        return response()->json(['success' => false, 'message' => 'No data found for this step.']);
    }

    // public function fetchTimeAttendance(Request $request)
    // {
    //     $request->validate([
    //         'employees' => 'required|array',
    //         'startDate' => 'required|date',
    //         'endDate' => 'required|date|after_or_equal:startDate',
    //     ]);

    //     $resortId = $this->resort->resort_id;
    //     $currency = $request->input('currency', 'Dollar');
    //     $conversionRate = floatval($request->input('conversionRate', 1));
    //     $settings = ResortSiteSettings::where('resort_id', $resortId)->first();

    //     // ✅ Fetch latest attendance updates from the log table
    //     $latestAttendanceUpdates = DB::table('payroll_attendance_activity_log')
    //         ->whereIn('employee_id', $request->employees)
    //         ->where('resort_id', $resortId)
    //         ->where('payroll_id', $request->payrollId)
    //         ->orderBy('updated_at', 'desc')
    //         ->get()
    //         ->groupBy('employee_id');

    //     // Fetch original attendance records
    //     $attendanceRecords = ParentAttendace::whereIn('Emp_id', $request->employees)
    //         ->whereBetween('date', [$request->startDate, $request->endDate])
    //         ->get();

    //     if ($attendanceRecords->isEmpty()) {
    //         return response()->json(['success' => false, 'message' => 'No attendance records found.'], 404);
    //     }

    //     $employeeQuery = Employee::with(['resortAdmin', 'department', 'position'])
    //         ->whereIn('id', $request->employees);

    //     // Apply Search Across Multiple Fields
    //     if ($request->has('searchTerm') && !empty($request->searchTerm)) {
    //         $searchTerm = strtolower($request->searchTerm);
        
    //         $employeeQuery->where(function ($query) use ($searchTerm, $attendanceRecords) {
    //             $query->whereHas('resortAdmin', function ($q) use ($searchTerm) {
    //                 $q->whereRaw("LOWER(first_name) LIKE ?", ["%{$searchTerm}%"])
    //                   ->orWhereRaw("LOWER(last_name) LIKE ?", ["%{$searchTerm}%"]);
    //             })
    //             ->orWhereHas('department', function ($q) use ($searchTerm) {
    //                 $q->whereRaw("LOWER(name) LIKE ?", ["%{$searchTerm}%"])
    //                   ->orWhereRaw("LOWER(code) LIKE ?", ["%{$searchTerm}%"]);
    //             })
    //             ->orWhereHas('position', function ($q) use ($searchTerm) {
    //                 $q->whereRaw("LOWER(position_title) LIKE ?", ["%{$searchTerm}%"])
    //                   ->orWhereRaw("LOWER(code) LIKE ?", ["%{$searchTerm}%"]);
    //             })
    //             ->orWhereRaw("LOWER(Emp_id) LIKE ?", ["%{$searchTerm}%"])
    //             ->orWhereRaw("LOWER(basic_salary) LIKE ?", ["%{$searchTerm}%"]);
        
    //             // Search in Attendance Records for Present, Absent, OT
    //             $query->orWhereExists(function ($subQuery) use ($searchTerm, $attendanceRecords) {
    //                 $subQuery->select(DB::raw(1))
    //                     ->from('parent_attendaces')
    //                     ->whereRaw("parent_attendaces.Emp_id = employees.id")
    //                     ->where(function ($q) use ($searchTerm) {
    //                         $q->whereRaw("LOWER(Status) LIKE ?", ["%{$searchTerm}%"])  // Search "Present" or "Absent"
    //                           ->orWhereRaw("CAST(OverTime AS CHAR) LIKE ?", ["%{$searchTerm}%"]); // Search OT
    //                     });
    //             });

    //             // Search in Attendance Records for Present, Absent, OT calculations
    //         $query->orWhereIn('id', function ($subQuery) use ($searchTerm) {
    //             $subQuery->select('Emp_id')
    //                 ->from('parent_attendaces')
    //                 ->groupBy('Emp_id')
    //                 ->havingRaw("SUM(CASE WHEN Status = 'Present' THEN 1 ELSE 0 END) LIKE ?", ["%{$searchTerm}%"]) // Present Days
    //                 ->orHavingRaw("SUM(CASE WHEN Status = 'Absent' THEN 1 ELSE 0 END) LIKE ?", ["%{$searchTerm}%"]) // Absent Days
    //                 ->orHavingRaw("SUM(STR_TO_DATE(OverTime, '%H:%i')) LIKE ?", ["%{$searchTerm}%"]) // Total OT
    //                 ->orHavingRaw("SUM(CASE WHEN EXISTS (SELECT 1 FROM public_holidays WHERE public_holidays.holiday_date = parent_attendaces.date) THEN STR_TO_DATE(OverTime, '%H:%i') ELSE 0 END) LIKE ?", ["%{$searchTerm}%"]) // Holiday OT
    //                 ->orHavingRaw("SUM(CASE WHEN NOT EXISTS (SELECT 1 FROM public_holidays WHERE public_holidays.holiday_date = parent_attendaces.date) THEN STR_TO_DATE(OverTime, '%H:%i') ELSE 0 END) LIKE ?", ["%{$searchTerm}%"]); // Regular OT
    //         });
        
    //             // Search in Leave Types
    //             $query->orWhereExists(function ($subQuery) use ($searchTerm) {
    //                 $subQuery->select(DB::raw(1))
    //                     ->from('employees_leaves')
    //                     ->whereRaw("employees_leaves.emp_id = employees.id")
    //                     ->whereExists(function ($q) use ($searchTerm) {
    //                         $q->select(DB::raw(1))
    //                             ->from('leave_categories')
    //                             ->whereRaw("leave_categories.id = employees_leaves.leave_category_id")
    //                             ->whereRaw("LOWER(leave_categories.leave_type) LIKE ?", ["%{$searchTerm}%"]);
    //                     });
    //             });
    //         });
    //     }
        
    //     // Fetch Filtered Employees
    //     $employees = $employeeQuery->get()->keyBy('id');

    //     // Fetch Employee Details
    //     // $employees = Employee::with(['resortAdmin', 'department', 'position'])
    //     //     ->whereIn('id', $request->employees)
    //     //     ->get()
    //     //     ->keyBy('id');

    //     // Calculate total working days and days off for each employee
    //     $groupedAttendance = $attendanceRecords->groupBy('Emp_id')->map(function ($records, $empId) use (
    //         $employees, $currency, $settings, $resortId, $latestAttendanceUpdates, $request) {
    //             // dd($records);
    //         if (!isset($employees[$empId])) {
    //             return null; // Skip employees not in search results
    //         }

    //         // Get the days off for the employee in the current month
    //         $currentMonth = Carbon::now()->month;
    //         $currentYear = Carbon::now()->year;
    //         $TotalDayoff = $this->getDaysOffForEmployee($empId, $currentMonth, $currentYear);
    //         $totalDaysInMonth = Carbon::now()->daysInMonth;
    //         $totalWorkdaysInMonth = $totalDaysInMonth - $TotalDayoff ; // Calculate workdays

    //         $totalHours = 0;
    //         $regularOT = 0;
    //         $holidayOT = 0;
    //         $attendance_id = null;
    //         $totalWorkdays = 0;
    //         $absentDays = 0;

    //         foreach ($records as $record) {
    //             $attendance_id = $record->id;
    //             if (!empty($record->OverTime)) {
    //                 list($hours, $minutes) = explode(':', $record->OverTime ?? '00:00');
    //                 $totalHours += (int)$hours + ((int)$minutes / 60);
    //             }

    //             // Check if it's a public holiday
    //             $PublicHoliday = PublicHoliday::where('holiday_date', date('d M Y', strtotime($record->date)))->first();
    //             if (isset($PublicHoliday)) {
    //                 list($hours, $minutes) = explode(':', $record->OverTime ?? '00:00');
    //                 $holidayOT += (int)$hours + ((int)$minutes / 60);
    //             } else {
    //                 list($hours, $minutes) = explode(':', $record->OverTime ?? '00:00');
    //                 $regularOT += (int)$hours + ((int)$minutes / 60);
    //             }
    //         }

    //         // ✅ Apply Log Updates if available
    //         if (isset($latestAttendanceUpdates[$empId])) {
    //             foreach ($latestAttendanceUpdates[$empId] as $log) {
    //                 if ($log->field == 'present_days') {
    //                     $totalWorkdays = $log->new_value; // Use updated present days
    //                 } elseif ($log->field == 'absent_days') {
    //                     $absentDays = $log->new_value; // Use updated absent days
    //                 } elseif ($log->field == 'total_ot') {
    //                     $totalHours = $log->new_value; // Use updated OT
    //                 } elseif ($log->field == 'regular_ot_hours') {
    //                     $regularOT = $log->new_value; // Use updated Regular OT
    //                 } elseif ($log->field == 'holiday_ot_hours') {
    //                     $holidayOT = $log->new_value; // Use updated Holiday OT
    //                 }
    //             }
    //         } else {
    //             // If no log updates, use default values
    //             $totalWorkdays = $records->where('Status', 'Present')->count();
    //             $absentDays = $records->where('Status', 'Absent')->count();
    //         }

    //         //  Fetch leave records
    //         $leaveRecords = EmployeeLeave::where('emp_id', $empId)
    //             ->where(function ($query) use ($request) {
    //                 $query->whereBetween('from_date', [$request->startDate, $request->endDate])
    //                     ->orWhereBetween('to_date', [$request->startDate, $request->endDate])
    //                     ->orWhere(function ($q) use ($request) {
    //                         $q->where('from_date', '<=', $request->startDate)
    //                             ->where('to_date', '>=', $request->endDate);
    //                     });
    //             })
    //             ->selectRaw('leave_category_id, SUM(total_days) as days')
    //             ->groupBy('leave_category_id')
    //             ->get();

    //         $leaveDetails = $leaveRecords->map(function ($leave) {
    //             $leaveCategory = LeaveCategory::find($leave->leave_category_id);
    //             return [
    //                 'type'  => $leaveCategory->leave_type ?? 'Unknown',
    //                 'days'  => $leave->days,
    //                 'color' => $leaveCategory->color ?? '#000000'
    //             ];
    //         });

    //         // Calculate deductions based on the absent days
    //         // $perDaySalary = $employees[$empId]->basic_salary / $totalWorkdaysInMonth;
    //         // $deductionAmount = $perDaySalary * $absentDays;
    //         $totalDaysInMonth = Carbon::parse($request->startDate)->daysInMonth;
    //         $basic_salary = floatval( $employees[$empId]->basic_salary);

    //         // 1. Get Day-offs for employee
    //         $dayOffCount = $this->getDaysOffForEmployee($empId, $currentMonth, $currentYear);
    //         $workingDaysInMonth = $totalDaysInMonth - $dayOffCount;

    //         // 2. Per-day salary (Only for payable working days)
    //         $perDaySalary = $basic_salary / $workingDaysInMonth;

    //         // 3. Salary breakdown
    //         $earnedSalary = $perDaySalary * $totalWorkdays;
    //         $absentDeduction = $perDaySalary * $absentDays;

    //         // 4. Currency adjustment
    //         if ($currency === 'MVR') {
    //             $absentDeduction = $absentDeduction * $settings->DollertoMVR;
    //         }
    //         // ✅ Define total working hours per month (Assumed 208 hours = 8 hours/day * 26 days)
    //         $totalWorkingHoursPerMonth = ($totalWorkdaysInMonth * 8); 
            
    //         // ✅ Compute Overtime Pay
    //         $normalOtRate = ( $employees[$empId]->basic_salary / $totalWorkingHoursPerMonth) * 1.25;
    //         $holidayOtRate = ( $employees[$empId]->basic_salary / $totalWorkingHoursPerMonth) * 1.50;
            
    //         $normalOtPay = $normalOtRate * $regularOT;
    //         $holidayOtPay = $holidayOtRate * $holidayOT;
    //         $totalOtPay = $normalOtPay + $holidayOtPay; // ✅ Total OT Pay

    //         if ($currency === 'MVR') {
    //             $totaldeductionAmount = $absentDeduction * $settings->DollertoMVR;
    //         } else {
    //             $totaldeductionAmount = $absentDeduction;
    //         }

    //         // Employee info for the response
    //         $employee = $employees[$empId];
    //         $EmpID = $employee->Emp_id;
    //         $empName = $employee->resortAdmin->first_name . " " . $employee->resortAdmin->last_name ?? 'Unknown';
    //         $department = $employee->department->name ?? 'Unknown';
    //         $department_code = $employee->department->code ?? 'Unknown';
    //         $position = $employee->position->position_title ?? 'Unknown';
    //         $position_code = $employee->position->code ?? 'Unknown';
    //         $profile_picture = Common::getResortUserPicture($employee->Admin_Parent_id);

    //         $basic_salary = floatval($employee->basic_salary);

    //         $monthlyAllowances = Common::getMonthlyAllowances($employee->nationality, $resortId,$basic_salary, $frequency="monthly");
    //         $serviceCharge = Common::getServiceCharge($employee->id, $resortId,$request->payrollId);

    //         $normal_pay = $totalOtPay + $serviceCharge + $monthlyAllowances + $earnedSalary;
    //         return [
    //             'empid' => $employee->id,
    //             'attendance_id' => $attendance_id,
    //             'employee_id' => $EmpID,
    //             'name' => $empName,
    //             'department' => $department,
    //             'code' => $department_code,
    //             'position' => $position,
    //             'position_code' => $position_code,
    //             'section' => 'N/A',
    //             'present' => $totalWorkdays,
    //             'absent' => $absentDays,
    //             'leave_types' => $this->formatLeaveTypes($leaveDetails),
    //             'total_ot' => $totalHours,
    //             'regular_ot' => $regularOT,
    //             'holiday_ot' => $holidayOT,
    //             'workdays' => $totalWorkdays,
    //             'per_day_salary' => round($perDaySalary, 2),
    //             'absent_deduction' => round($absentDeduction, 2),
    //             'day_offs' => $dayOffCount,
    //             'earned_salary' => round($earnedSalary, 2),
    //             'image' => $profile_picture,
    //             'basic_salary' => $basic_salary,
    //             'allowance' => $monthlyAllowances,
    //             'normal_pay' => $normal_pay
    //         ];
    //     })->filter()->values();

    //     return response()->json(['success' => true, 'data' => $groupedAttendance]);
    // }

    // public function fetchTimeAttendance(Request $request)
    // {
    //     $request->validate([
    //         'employees' => 'required|array',
    //         'startDate' => 'required|date',
    //         'endDate' => 'required|date|after_or_equal:startDate',
    //     ]);

    //     $resortId = $this->resort->resort_id;
    //     $currency = $request->input('currency', 'Dollar');
    //     $conversionRate = floatval($request->input('conversionRate', 1));
    //     $settings = ResortSiteSettings::where('resort_id', $resortId)->first();

    //     $latestAttendanceUpdates = DB::table('payroll_attendance_activity_log')
    //         ->whereIn('employee_id', $request->employees)
    //         ->where('resort_id', $resortId)
    //         ->where('payroll_id', $request->payrollId)
    //         ->orderBy('updated_at', 'desc')
    //         ->get()
    //         ->groupBy('employee_id');

    //     $attendanceRecords = ParentAttendace::whereIn('Emp_id', $request->employees)
    //         ->whereBetween('date', [$request->startDate, $request->endDate])
    //         ->get();

    //     if ($attendanceRecords->isEmpty()) {
    //         return response()->json(['success' => false, 'message' => 'No attendance records found.'], 404);
    //     }

    //     // $pendingLeaves = EmployeeLeave::whereIn('emp_id', $request->employees)
    //     //     ->where('status', 'Pending')
    //     //     ->where(function ($query) use ($request) {
    //     //         $query->whereBetween('from_date', [$request->startDate, $request->endDate])
    //     //             ->orWhereBetween('to_date', [$request->startDate, $request->endDate])
    //     //             ->orWhere(function ($q) use ($request) {
    //     //                 $q->where('from_date', '<=', $request->startDate)
    //     //                 ->where('to_date', '>=', $request->endDate);
    //     //             });
    //     //     })->get();

    //     // if ($pendingLeaves->isNotEmpty()) {
    //     //     $employeeIds = $pendingLeaves->pluck('emp_id')->unique();
    //     //     $employeeNames = Employee::with('resortAdmin')->whereIn('id', $employeeIds)->get()
    //     //         ->map(fn($e) => $e->resortAdmin->first_name . ' ' . $e->resortAdmin->last_name)->implode(', ');

    //     //     return response()->json([
    //     //         'success' => false,
    //     //         'message' => 'Cannot proceed. The following employees have pending leave applications: ' . $employeeNames
    //     //     ], 422);
    //     // }

    //     // $invalidOTs = ParentAttendace::whereIn('Emp_id', $request->employees)
    //     //     ->whereBetween('date', [$request->startDate, $request->endDate])
    //     //     ->whereNotNull('OverTime')
    //     //     ->where(function ($q) {
    //     //         $q->whereNull('OTStatus')->orWhere('OTStatus', '');
    //     //     })->get();

    //     // if ($invalidOTs->isNotEmpty()) {
    //     //     $employeeIds = $invalidOTs->pluck('Emp_id')->unique();
    //     //     $employeeNames = Employee::with('resortAdmin')->whereIn('Emp_id', $employeeIds)->get()
    //     //         ->map(fn($e) => $e->resortAdmin->first_name . ' ' . $e->resortAdmin->last_name)->implode(', ');

    //     //     return response()->json([
    //     //         'success' => false,
    //     //         'message' => 'Cannot proceed. The following employees have OT entries with missing OT status: ' . $employeeNames
    //     //     ], 422);
    //     // }

    //     // $invalidAttendance = ParentAttendace::whereIn('Emp_id', $request->employees)
    //     //     ->whereBetween('date', [$request->startDate, $request->endDate])
    //     //     ->where(function ($query) {
    //     //         $query->whereNull('Status')
    //     //             ->orWhere('Status', '')
    //     //             ->orWhereNull('CheckingTime')
    //     //             ->orWhereNull('CheckingOutTime');
    //     //     })->get();

    //     // if ($invalidAttendance->isNotEmpty()) {
    //     //     $employeeIds = $invalidAttendance->pluck('Emp_id')->unique();
    //     //     $employeeNames = Employee::with('resortAdmin')->whereIn('Emp_id', $employeeIds)->get()
    //     //         ->map(fn($e) => $e->resortAdmin->first_name . ' ' . $e->resortAdmin->last_name)->implode(', ');

    //     //     return response()->json([
    //     //         'success' => false,
    //     //         'message' => 'Cannot proceed. The following employees have attendance entries with missing status or check-in/out times: ' . $employeeNames
    //     //     ], 422);
    //     // }

    //     $employeeQuery = Employee::with(['resortAdmin', 'department', 'position'])
    //         ->whereIn('id', $request->employees);

    //     $employees = $employeeQuery->get()->keyBy('id');

    //     $groupedAttendance = $attendanceRecords->groupBy('Emp_id')->map(function ($records, $empId) use (
    //         $employees, $currency, $settings, $resortId, $latestAttendanceUpdates, $request) {

    //         if (!isset($employees[$empId])) return null;

    //         $currentMonth = Carbon::now()->month;
    //         $currentYear = Carbon::now()->year;

    //         $dayOffCount = $this->getDaysOffForEmployee($empId, $currentMonth, $currentYear);
    //         $totalDaysInMonth = Carbon::parse($request->startDate)->daysInMonth;
    //         $workingDaysInMonth = max(1, $totalDaysInMonth - $dayOffCount); // prevent /0

    //         $totalHours = 0;
    //         $regularOT = 0;
    //         $holidayOT = 0;
    //         $attendance_id = null;
    //         $totalWorkdays = $records->where('Status', 'Present')->count();
    //         $absentDays = $records->where('Status', 'Absent')->count();

    //         foreach ($records as $record) {
    //             $attendance_id = $record->id;
    //             if (!empty($record->OverTime)) {
    //                 list($hours, $minutes) = explode(':', $record->OverTime ?? '00:00');
    //                 $otInHours = (int)$hours + ((int)$minutes / 60);
    //                 $totalHours += $otInHours;

    //                 $isHoliday = PublicHoliday::where('holiday_date', date('d M Y', strtotime($record->date)))->exists();
    //                 if ($isHoliday) {
    //                     $holidayOT += $otInHours;
    //                 } else {
    //                     $regularOT += $otInHours;
    //                 }
    //             }
    //         }

    //         // ✅ Apply log override safely
    //         if (isset($latestAttendanceUpdates[$empId])) {
    //             foreach ($latestAttendanceUpdates[$empId] as $log) {
    //                 switch ($log->field) {
    //                     case 'present_days':
    //                         if ((int)$log->new_value > 0) $totalWorkdays = $log->new_value;
    //                         break;
    //                     case 'absent_days':
    //                         if ((int)$log->new_value >= 0) $absentDays = $log->new_value;
    //                         break;
    //                     case 'total_ot':
    //                         if ((float)$log->new_value >= 0) $totalHours = $log->new_value;
    //                         break;
    //                     case 'regular_ot_hours':
    //                         if ((float)$log->new_value >= 0) $regularOT = $log->new_value;
    //                         break;
    //                     case 'holiday_ot_hours':
    //                         if ((float)$log->new_value >= 0) $holidayOT = $log->new_value;
    //                         break;
    //                 }
    //             }
    //         }

    //         $employee = $employees[$empId];
    //         $basic_salary = floatval($employee->basic_salary);
    //         $perDaySalary = $basic_salary / $workingDaysInMonth;
    //         $earnedSalary = round($perDaySalary * $totalWorkdays, 2);
    //         $absentDeduction = round($perDaySalary * $absentDays, 2);

    //         // Currency conversion
    //         if ($currency === 'MVR') {
    //             $absentDeduction *= $settings->DollertoMVR;
    //             $earnedSalary *= $settings->DollertoMVR;
    //         }

    //         $totalWorkingHoursPerMonth = $workingDaysInMonth * 8;
    //         $normalOtRate = $basic_salary / $totalWorkingHoursPerMonth * 1.25;
    //         $holidayOtRate = $basic_salary / $totalWorkingHoursPerMonth * 1.50;

    //         $normalOtPay = round($normalOtRate * $regularOT, 2);
    //         $holidayOtPay = round($holidayOtRate * $holidayOT, 2);
    //         $totalOtPay = $normalOtPay + $holidayOtPay;

    //         $monthlyAllowances = Common::getMonthlyAllowances($employee->nationality, $resortId, $basic_salary, "monthly");
    //         $serviceCharge = Common::getServiceCharge($employee->id, $resortId, $request->payrollId);

    //         $normal_pay = round($totalOtPay + $monthlyAllowances + $serviceCharge + $earnedSalary, 2);

    //         $leaveRecords = EmployeeLeave::where('emp_id', $empId)
    //             ->where(function ($query) use ($request) {
    //                 $query->whereBetween('from_date', [$request->startDate, $request->endDate])
    //                     ->orWhereBetween('to_date', [$request->startDate, $request->endDate])
    //                     ->orWhere(function ($q) use ($request) {
    //                         $q->where('from_date', '<=', $request->startDate)
    //                         ->where('to_date', '>=', $request->endDate);
    //                     });
    //             })
    //             ->selectRaw('leave_category_id, SUM(total_days) as days')
    //             ->groupBy('leave_category_id')
    //             ->get();

    //         $leaveDetails = $leaveRecords->map(function ($leave) {
    //             $leaveCategory = LeaveCategory::find($leave->leave_category_id);
    //             return [
    //                 'type'  => $leaveCategory->leave_type ?? 'Unknown',
    //                 'days'  => $leave->days,
    //                 'color' => $leaveCategory->color ?? '#000000'
    //             ];
    //         });

    //         $profile_picture = Common::getResortUserPicture($employee->Admin_Parent_id);
    //         $EmpID = $employee->Emp_id;
    //         $empName = $employee->resortAdmin->first_name . ' ' . $employee->resortAdmin->last_name ?? 'Unknown';

    //         return [
    //             'empid' => $employee->id,
    //             'attendance_id' => $attendance_id,
    //             'employee_id' => $EmpID,
    //             'name' => $empName,
    //             'department' => $employee->department->name ?? 'Unknown',
    //             'code' => $employee->department->code ?? 'Unknown',
    //             'position' => $employee->position->position_title ?? 'Unknown',
    //             'position_code' => $employee->position->code ?? 'Unknown',
    //             'section' => 'N/A',
    //             'present' => $totalWorkdays,
    //             'absent' => $absentDays,
    //             'leave_types' => $this->formatLeaveTypes($leaveDetails),
    //             'total_ot' => $totalHours,
    //             'regular_ot' => $regularOT,
    //             'holiday_ot' => $holidayOT,
    //             'workdays' => $totalWorkdays,
    //             'per_day_salary' => round($perDaySalary, 2),
    //             'absent_deduction' => round($absentDeduction, 2),
    //             'day_offs' => $dayOffCount,
    //             'earned_salary' => $earnedSalary,
    //             'image' => $profile_picture,
    //             'basic_salary' => $basic_salary,
    //             'allowance' => $monthlyAllowances,
    //             'normal_pay' => $normal_pay
    //         ];
    //     })->filter()->values();

    //     return response()->json(['success' => true, 'data' => $groupedAttendance]);
    // }

    public function fetchTimeAttendance(Request $request)
    {
        $resortId = $this->resort->resort_id;

        // Quick lookup: return employee IDs + dates from saved payroll (for page refresh recovery)
        if ($request->has('getEmployeesOnly') && $request->payrollId) {
            // Resort-scope the payroll before touching its child rows — a
            // bare payroll_id lookup would otherwise dump another resort's
            // payroll_employees list to any caller who guesses the id.
            $payrollOwned = Payroll::where('id', $request->payrollId)->where('resort_id', $resortId)->exists();
            if (!$payrollOwned) {
                return response()->json(['success' => false, 'employee_ids' => [], 'date_range' => '']);
            }
            $empIds = DB::table('payroll_employees')
                ->where('payroll_id', $request->payrollId)
                ->pluck('employee_id')
                ->toArray();
            $payroll = DB::table('payroll')->where('id', $request->payrollId)->where('resort_id', $resortId)->first(['start_date', 'end_date']);
            $dateRange = '';
            if ($payroll) {
                // Read back by the page's scripts as DD-MM-YYYY, so not the organization's display format.
                $dateRange = Carbon::parse($payroll->start_date)->format('d-m-Y') . ' - ' . Carbon::parse($payroll->end_date)->format('d-m-Y');
            }
            return response()->json([
                'success' => !empty($empIds),
                'employee_ids' => $empIds,
                'date_range' => $dateRange,
            ]);
        }

        // Return saved service charge data for step restore
        if ($request->has('getServiceChargeOnly') && $request->payrollId) {
            // Same resort-scope requirement as the branch above.
            $payrollOwned = Payroll::where('id', $request->payrollId)->where('resort_id', $resortId)->exists();
            if (!$payrollOwned) {
                return response()->json(['success' => false, 'data' => [], 'total_amount' => 0]);
            }
            $scData = DB::table('payroll_service_charges')
                ->where('payroll_id', $request->payrollId)
                ->get(['Emp_id', 'total_working_days', 'service_charge_amount']);
            $totalAmount = DB::table('payroll_service_charges')
                ->where('payroll_id', $request->payrollId)
                ->sum('service_charge_amount');
            // Get the total entered amount from the payroll record or sum
            $payrollTotalSC = $scData->sum('service_charge_amount');
            return response()->json([
                'success' => $scData->isNotEmpty(),
                'data' => $scData,
                'total_amount' => round($payrollTotalSC, 2),
            ]);
        }

        $request->validate([
            'employees' => 'required|array',
            'startDate' => 'required|date',
            'endDate'   => 'required|date|after_or_equal:startDate',
        ]);

        $currency = $request->input('currency', 'Dollar');
        $settings = ResortSiteSettings::where('resort_id', $resortId)->first();

        // Every query below (ParentAttendace, EmployeeLeave, Employee, the
        // activity log) trusts this employee id list at face value with no
        // resort filter of its own. Sanitize it once, up front, down to
        // only ids that actually belong to this resort, and use that
        // sanitized list everywhere instead of the raw request input —
        // otherwise a client can post another resort's employee ids and
        // pull their full attendance/salary data through this endpoint.
        $scopedEmployeeIds = Employee::where('resort_id', $resortId)
            ->whereIn('id', $request->employees)
            ->pluck('id')
            ->all();

        $attendanceRecords = ParentAttendace::whereIn('Emp_id', $scopedEmployeeIds)
            ->whereBetween('date', [$request->startDate, $request->endDate])
            ->get();

        if ($attendanceRecords->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'No attendance records found.'], 404);
        }

        $pendingLeaves = EmployeeLeave::whereIn('emp_id', $scopedEmployeeIds)
            ->where('status', 'Pending')
            ->where(function ($query) use ($request) {
                $query->whereBetween('from_date', [$request->startDate, $request->endDate])
                    ->orWhereBetween('to_date', [$request->startDate, $request->endDate])
                    ->orWhere(function ($q) use ($request) {
                        $q->where('from_date', '<=', $request->startDate)
                        ->where('to_date', '>=', $request->endDate);
                    });
            })->get();

        if ($pendingLeaves->isNotEmpty()) {
            $employeeIds = $pendingLeaves->pluck('emp_id')->unique();
            $employeeNames = Employee::with('resortAdmin')->whereIn('id', $employeeIds)->get()
                ->map(fn($e) => $e->resortAdmin->first_name . ' ' . $e->resortAdmin->last_name)->implode(', ');

            return response()->json([
                'success' => false,
                'message' => 'Cannot proceed. The following employees have pending leave applications: ' . $employeeNames
            ], 422);
        }

        $invalidOTs = ParentAttendace::whereIn('Emp_id', $scopedEmployeeIds)
            ->whereBetween('date', [$request->startDate, $request->endDate])
            ->whereNotNull('OverTime')
            ->where('OverTime', '!=', '')
            ->where('OverTime', '!=', '-')
            ->where('OverTime', '!=', '0:00')
            ->where('OverTime', '!=', '00:00')
            ->where('OverTime', '!=', '0:0')
            ->where('OverTime', '!=', '0')
            ->where('OverTime', '!=', '00:00:00')
            ->where(function ($q) {
                $q->whereNull('OTStatus')->orWhere('OTStatus', '');
            })->get();

        if ($invalidOTs->isNotEmpty()) {
            $employeeIds = $invalidOTs->pluck('Emp_id')->unique();
            $employeeNames = Employee::with('resortAdmin')->whereIn('id', $employeeIds)->where('resort_id', $this->resort->resort_id)->get()
                ->map(fn($e) => $e->resortAdmin->first_name . ' ' . $e->resortAdmin->last_name)->implode(', ');

            // The OT approval screen (Time & Attendance > Overtime) defaults
            // its month/year filter to today's calendar month, computed
            // independently of whichever payroll period is actually being
            // run — so an entry from an earlier period (exactly what this
            // check just found) is invisible there until HR manually picks
            // the right month/year. Nothing told them which one, so name
            // it explicitly. The dropdown's "month" is a payroll-cutoff
            // period label, not the entry's own calendar month — a date
            // after cutoff_day belongs to next calendar month's label
            // (same inversion OverTime()/OverTimeFilter() use to build the
            // period from a selected month/year).
            $cutoffDay = PayrollConfig::where('resort_id', $this->resort->resort_id)->value('cutoff_day') ?? 1;
            $periodLabels = $invalidOTs->map(function ($ot) use ($cutoffDay) {
                $d = \Carbon\Carbon::parse($ot->date);
                $label = $d->day > $cutoffDay ? $d->copy()->addMonthNoOverflow() : $d->copy();
                return $label->format('F Y');
            })->unique()->values();
            $periodHint = $periodLabels->implode(', ');

            return response()->json([
                'success' => false,
                'message' => 'Cannot proceed. The following employees have OT entries with missing OT status: ' . $employeeNames
                    . '. Go to Time & Attendance > Overtime and select ' . $periodHint . ' to review and approve/reject them.'
            ], 422);
        }

        // Block if any record has no Status at all
        $missingStatus = ParentAttendace::whereIn('Emp_id', $scopedEmployeeIds)
            ->whereBetween('date', [$request->startDate, $request->endDate])
            ->where(function ($query) {
                $query->whereNull('Status')->orWhere('Status', '');
            })->get();

        if ($missingStatus->isNotEmpty()) {
            $employeeIds = $missingStatus->pluck('Emp_id')->unique();
            $employeeNames = Employee::with('resortAdmin')->whereIn('id', $employeeIds)->where('resort_id', $this->resort->resort_id)->get()
                ->map(fn($e) => $e->resortAdmin->first_name . ' ' . $e->resortAdmin->last_name)->implode(', ');

            return response()->json([
                'success' => false,
                'message' => 'Cannot proceed. The following employees have attendance entries with missing status: ' . $employeeNames
            ], 422);
        }

        // Only Present employees require both CheckingTime and CheckingOutTime
        $invalidAttendance = ParentAttendace::whereIn('Emp_id', $scopedEmployeeIds)
            ->whereBetween('date', [$request->startDate, $request->endDate])
            ->where('Status', 'Present')
            ->where(function ($query) {
                $query->whereNull('CheckingTime')
                    ->orWhere('CheckingTime', '')
                    ->orWhere('CheckingTime', '00:00:00')
                    ->orWhereNull('CheckingOutTime')
                    ->orWhere('CheckingOutTime', '')
                    ->orWhere('CheckingOutTime', '00:00:00');
            })->get();

        if ($invalidAttendance->isNotEmpty()) {
            $employeeIds = $invalidAttendance->pluck('Emp_id')->unique();
            $employeeNames = Employee::with('resortAdmin')->whereIn('id', $employeeIds)->where('resort_id', $this->resort->resort_id)->get()
                ->map(fn($e) => $e->resortAdmin->first_name . ' ' . $e->resortAdmin->last_name)->implode(', ');

            return response()->json([
                'success' => false,
                'message' => 'Cannot proceed. The following employees have Present records with missing check-in/out times: ' . $employeeNames
            ], 422);
        }

        // Day-offs and no-shows live in the roster, not in attendance rows.
        $rosterContext = Common::payrollRosterContext($resortId, $scopedEmployeeIds, $request->startDate, $request->endDate, $attendanceRecords->pluck('id'));

        // One-off extra payments HR added to this run (G1) are paid as allowance lines.
        $extraPayments = $request->payrollId
            ? PayrollManualEntry::live()->where('payroll_id', $request->payrollId)->where('kind', 'extra_payment')->get()->toBase()
                // N3: the Ramadan allowance HR confirmed for this run — its own allowance line.
                ->concat(DB::table('ramadan_allowances')->where('resort_id', $resortId)->where('payroll_id', $request->payrollId)
                    ->get(['employee_id', 'amount', 'currency'])->each(function ($r) { $r->label = RamadanAllowance::LABEL; $r->ramadan = true; }))
                ->groupBy('employee_id')
            : collect();

        // Load employee data
        $employees = Employee::with(['resortAdmin', 'department', 'position', 'allowance'])
            ->whereIn('id', $scopedEmployeeIds)
            ->get()
            ->keyBy('id');

        // Group attendance by employee — every selected employee, not only those with attendance rows (QA M4:
        // someone with no roster and no punch is unpaid under rule 9 but must stay visible, not drop out silently).
        $byEmployee = $attendanceRecords->groupBy('Emp_id');
        $grouped = collect($scopedEmployeeIds)->mapWithKeys(fn ($id) => [$id => $byEmployee[$id] ?? collect()])->map(function ($records, $empId) use (
            $employees,
            $currency,
            $settings,
            $request,
            $extraPayments,
            $rosterContext
        ) {
            if (!isset($employees[$empId])) return null;

            $employee = $employees[$empId];

            // Clone records array to prevent Laravel Collection where() mutation
            $recordsArray = $records->values()->all();
            $dayMarks = Common::payrollDayMarks($recordsArray, $rosterContext, $empId);
            $dayOffCount = $dayMarks['day_off_dates']->count();
            $periodStart = Carbon::parse($request->startDate);
            $periodEnd = Carbon::parse($request->endDate);
            $totalDaysInPeriod = (int) $periodStart->diffInDays($periodEnd, true) + 1;
            $workingDays = max(1, $totalDaysInPeriod - $dayOffCount);

            $totalHours = $regularOT = $fridayOT = $holidayOT = 0;
            $attendance_id = null;
            // QA M5-C1: one day can hold several attendance rows (old double punches) — a date is paid once.
            $presentCount = collect($recordsArray)->whereIn('Status', ['Present', 'On-Time', 'Late', 'ShortLeave', 'HalfDay'])
                ->unique(fn ($r) => Carbon::parse($r->date)->toDateString())->count();

            // $presentCount above is a pure day-count — a 1-hour emergency
            // punch-out and a full 8-hour shift both counted as exactly one
            // present day, paying the same full day's salary either way.
            // This is the actual salary basis (kept separate from
            // $presentCount, which stays a whole-day count everywhere else
            // it's used — attendance-register display, HR review, etc. —
            // so those numbers don't start showing confusing fractions).
            // Prorated by DayWiseTotalHours against a standard 8-hour day,
            // same 8-hour-day assumption the OT rate below already uses.
            $presentDayByDate = [];   // QA M5-C1: several rows on one date add up to at most one day
            foreach (collect($recordsArray)->whereIn('Status', ['Present', 'On-Time', 'Late', 'ShortLeave', 'HalfDay']) as $presentRec) {
                $presentDate = Carbon::parse($presentRec->date)->toDateString();
                $hasRecordedHours = !empty($presentRec->DayWiseTotalHours) && !in_array($presentRec->DayWiseTotalHours, ['0', '0:0', '0:00', '00:00'], true);
                // No DayWiseTotalHours recorded (~12% of real Present rows,
                // confirmed against live data) — not the same thing as
                // "worked zero hours". Treat as a full day rather than
                // silently zeroing out pay for a data gap.
                $presentDayByDate[$presentDate] = min(1.0, ($presentDayByDate[$presentDate] ?? 0.0)
                    + ($hasRecordedHours ? Common::payrollDayFraction($presentRec, $rosterContext) : 1.0));
            }
            $presentDayEquivalent = (float) array_sum($presentDayByDate);

            // A half day pays 50% of a full day (founder, 2026-10-15). It is stored as
            // 'HalfDayLeave' — the 'HalfDay' in the lists above isn't a real status — so it
            // matched nothing and paid 0.
            $presentDayEquivalent += 0.5 * collect($recordsArray)->where('Status', 'HalfDayLeave')->count();

            $absentRecords = collect($recordsArray)->where('Status', 'Absent')->concat($dayMarks['no_shows']);
            // Split absent into regular absent and unpaid leave (based on note field)
            $unpaidLeaveRecords = $absentRecords->filter(function($r) {
                return stripos($r->note ?? '', 'Unpaid Leave') !== false;
            });
            $regularAbsentRecords = $absentRecords->filter(function($r) {
                return stripos($r->note ?? '', 'Unpaid Leave') === false;
            });
            $absentCount = $regularAbsentRecords->count();
            $unpaidAbsentCount = $unpaidLeaveRecords->count();
            $absentDeduct = 0;
            $absentDates = $absentRecords->pluck('date');
            $paidLeaveDays = collect();
            $leaveDetails = collect();

            // Process FullDayLeave records — these are approved leave days already in attendance
            $fullDayLeaveRecords = collect($recordsArray)->where('Status', 'FullDayLeave');
            foreach ($fullDayLeaveRecords as $leaveRec) {
                $paidLeave = EmployeeLeave::where('emp_id', $empId)
                    ->where('status', 'Approved')
                    ->where('from_date', '<=', $leaveRec->date)
                    ->where('to_date', '>=', $leaveRec->date)
                    ->first();

                if ($paidLeave) {
                    $leaveCategory = LeaveCategory::find($paidLeave->leave_category_id);
                    // Casual/Intern have no fixed paid/unpaid setting on the
                    // category itself — is_paid_override is set per
                    // application instead (same category can be paid for one
                    // Intern and unpaid for another). Permanent still follows
                    // the category's own is_paid, unchanged.
                    $isPaidLeave = Common::manningCategory($employee->employment_type ?? '') !== 'Permanent'
                        ? $paidLeave->is_paid_override === 'paid'
                        : ($leaveCategory->is_paid ?? 'paid') === 'paid';

                    $leaveDetails->push([
                        'type'  => $leaveCategory->leave_type ?? 'Unknown',
                        'color' => $leaveCategory->color ?? '#000000',
                        'date'  => $leaveRec->date,
                        'from'  => $paidLeave->from_date,
                        'to'    => $paidLeave->to_date,
                        'is_paid' => $isPaidLeave,
                    ]);

                    if ($isPaidLeave) {
                        $paidLeaveDays->push($leaveRec->date);
                        $presentCount++; // Only paid leave counts as present for salary
                        $presentDayEquivalent += 1.0; // Leave is always a full paid day, no hours to prorate
                    } else {
                        $unpaidAbsentCount++; // Unpaid leave = salary deduction
                    }
                }
            }

            // Process only regular absent records — check if covered by approved leave
            // (Unpaid leave dates already counted via note field above)
            $regularAbsentDates = $regularAbsentRecords->pluck('date');
            foreach ($regularAbsentDates as $date) {
                $paidLeave = EmployeeLeave::where('emp_id', $empId)
                    ->where('status', 'Approved')
                    ->where(function ($q) use ($date) {
                        $q->where('from_date', '<=', $date)
                            ->where('to_date', '>=', $date);
                    })
                    ->first();

                $empGradeForLeave = Common::resolveEmpGrade($this->resort->resort_id, $employee->rank, $employee->benefit_grid_level);
                $resort_benefitGrid = ResortBenifitGrid::where('resort_id', $this->resort->resort_id)->where('emp_grade', $empGradeForLeave)->where('status','Active')->first();
                if ($paidLeave && $resort_benefitGrid) {
                    $benefitGrid = ResortBenifitGridChild::where('benefit_grid_id', optional($resort_benefitGrid)->id)
                        ->where('leave_cat_id', $paidLeave->leave_category_id)
                        ->first();

                    if ($benefitGrid && $benefitGrid->allocated_days > 0) {
                        $used = EmployeeLeave::where('emp_id', $empId)
                            ->where('leave_category_id', $paidLeave->leave_category_id)
                            ->where('status', 'Approved')
                            ->whereYear('from_date', Carbon::parse($request->startDate)->year)
                            ->sum('total_days');

                        // QA H7: $used already includes this leave, so the last day of a full allocation is still paid (was <).
                        if ($used <= $benefitGrid->allocated_days) {
                            $leaveCategory = LeaveCategory::find($paidLeave->leave_category_id);
                            $isPaidLeave = ($leaveCategory->is_paid ?? 'paid') === 'paid';

                            $leaveDetails->push([
                                'type'  => $leaveCategory->leave_type ?? 'Unknown',
                                'color' => $leaveCategory->color ?? '#000000',
                                'date'  => $date,
                                'from'  => $paidLeave->from_date,
                                'to'    => $paidLeave->to_date,
                                'is_paid' => $isPaidLeave,
                            ]);

                            if ($isPaidLeave) {
                                $paidLeaveDays->push($date);
                                $presentCount++;
                                $presentDayEquivalent += 1.0; // QA H7: earned salary is driven by this, not $presentCount
                                $absentCount--; // Move from absent to present (paid leave covers it)
                                continue;
                            } else {
                                // Approved unpaid leave — move from absent to unpaid leave
                                $unpaidAbsentCount++;
                                $absentCount--;
                                continue;
                            }
                        }
                    }
                }

                // No approved leave covers this day — stays as regular absent
                // Salary is still deducted for absent days (no show = no pay)
            }

            // QA H7: an approved leave day with no attendance row and no roster entry (the mobile approval writes
            // no FullDayLeave row) was not counted at all, so paid leave went unpaid. Count it from the leave itself,
            // with the same paid/unpaid rule as a FullDayLeave row.
            $countedDates = collect($recordsArray)->pluck('date')->merge($dayMarks['no_shows']->pluck('date'))
                ->merge($dayMarks['day_off_dates'])->mapWithKeys(fn ($d) => [Carbon::parse($d)->toDateString() => true])->all();
            $leavesInPeriod = EmployeeLeave::where('emp_id', $empId)->where('status', 'Approved')
                ->where('from_date', '<=', $request->endDate)->where('to_date', '>=', $request->startDate)->get();
            foreach ($leavesInPeriod as $leave) {
                $leaveCategory = LeaveCategory::find($leave->leave_category_id);
                $isPaidLeave = Common::manningCategory($employee->employment_type ?? '') !== 'Permanent'
                    ? $leave->is_paid_override === 'paid'
                    : ($leaveCategory->is_paid ?? 'paid') === 'paid';
                $lastLeaveDay = Carbon::parse($leave->to_date)->min(Carbon::parse($request->endDate));
                for ($d = Carbon::parse($leave->from_date)->max(Carbon::parse($request->startDate)); $d->lte($lastLeaveDay); $d->addDay()) {
                    $ymd = $d->toDateString();
                    if (isset($countedDates[$ymd])) {
                        continue;
                    }
                    $countedDates[$ymd] = true;
                    $leaveDetails->push(['type' => $leaveCategory->leave_type ?? 'Unknown', 'color' => $leaveCategory->color ?? '#000000',
                        'date' => $ymd, 'from' => $leave->from_date, 'to' => $leave->to_date, 'is_paid' => $isPaidLeave]);
                    if ($isPaidLeave) {
                        $paidLeaveDays->push($ymd);
                        $presentCount++;
                        $presentDayEquivalent += 1.0;
                    } else {
                        $unpaidAbsentCount++;
                    }
                }
            }
            // dd($leaveDetails) ;
            // QA C5/H1/H2 (rules 5-7, 13, 16): who gets overtime and the Friday / holiday premium comes from the
            // Benefit Grid and the organization's exempt ranks (Common::payrollOtEntitlement).
            $entitlement = Common::payrollOtEntitlement($employee);
            $fridayPremiumHours = $holidayPremiumHours = 0.0;
            foreach ($recordsArray as $rec) {
                $attendance_id = $rec->id;
                // Was ->where('holiday_date', 'd M Y') against dd-mm-YYYY strings: never matched.
                $premiumDay = Common::payrollPremiumDay((int) $this->resort->resort_id, $rec->date);
                $recordedOt = 0.0;
                if (!empty($rec->OverTime) && !in_array($rec->OverTime, ['0', '0:0', '0:00', '00:00', '00:00:00', '-', ''], true)) {
                    $otParts = explode(':', $rec->OverTime);
                    $recordedOt = (int)($otParts[0] ?? 0) + ((int)($otParts[1] ?? 0) / 60);
                }
                if ($recordedOt > 0 && $entitlement['overtime']
                    && strtolower(trim($rec->OTStatus ?? '')) === 'approved'
                    && !in_array($rec->Status, Common::ATTENDANCE_NOT_WORKED, true)) {   // QA M5-C2: no OT on a day not worked
                    $hours = $recordedOt;
                    $totalHours += $hours;

                    // Classify OT: Friday OT, Holiday OT (public/organization holiday or DayOff), Regular OT.
                    // Casuals and interns: Friday / holiday overtime is paid at the normal rate (rule 6).
                    if ($premiumDay === 'friday' && $entitlement['premium_rates']) {
                        $fridayOT += $hours;
                    } elseif (($premiumDay === 'holiday' && $entitlement['premium_rates']) || $rec->Status === 'DayOff') {
                        $holidayOT += $hours;
                    } else {
                        $regularOT += $hours;
                    }
                }

                // A worked Friday / declared holiday (rule 5): the salary day already pays 1x, so the shift hours earn
                // the extra (rate − 1) = 0.5x. Overtime hours are inside DayWiseTotalHours and are paid above once, so
                // they are taken out (was: the whole day again at 1.5x on top of the salary day = 2.5x, and the
                // overtime hours paid twice).
                if ($premiumDay && $entitlement['premium_day']
                    && in_array($rec->Status, ['Present', 'On-Time', 'Late'])
                    && !empty($rec->DayWiseTotalHours)
                    && !in_array($rec->DayWiseTotalHours, ['0', '0:0', '0:00', '00:00'], true)) {
                    $dayParts = explode(':', $rec->DayWiseTotalHours);
                    $dayHours = (int)($dayParts[0] ?? 0) + ((int)($dayParts[1] ?? 0) / 60);
                    $shiftHours = min(max(0, $dayHours - $recordedOt), ($rosterContext['shift_minutes'][$rec->Shift_id ?? null] ?? 480) / 60);
                    if ($premiumDay === 'friday') {
                        $fridayOT += $shiftHours;
                        $fridayPremiumHours += $shiftHours;
                    } else {
                        $holidayOT += $shiftHours;
                        $holidayPremiumHours += $shiftHours;
                    }
                    $totalHours += $shiftHours;
                }
            }

            // Saved attendance edits are no longer replayed here as overrides (G1, founder 2026-11-06): days and
            // OT always come from Time & Attendance; wrong attendance is fixed there.

            // WP3/WP34 (D3) — Interns fold into this same Permanent payroll
            // run, but must NEVER be paid from employees.basic_salary —
            // their one salary source is the Casual Payment Model screen
            // (position rate, or a per-person custom override).
            if (Common::manningCategory($employee->employment_type ?? '') === 'Intern') {
                $internSalary = Common::casualInternBasicSalary($employee);
                $basic = $internSalary['amount'];
                $basicCurrencyForFx = $internSalary['currency'];
            } else {
                $basic = floatval($employee->basic_salary);
                $basicCurrencyForFx = $employee->basic_salary_currency;
            }
            if ($currency === 'MVR' && $basicCurrencyForFx === 'USD') {
                $basic *= $settings->DollertoMVR;
            } elseif ($currency === 'Dollar' && $basicCurrencyForFx === 'MVR') {
                $basic /= $settings->DollertoMVR;
            }
            // Per day salary = basic / total days in cutoff period (e.g. 28 for Feb-Mar, 31 for Jan, etc.)
            $perDay = $basic / $totalDaysInPeriod;
            // Was ($presentCount + $dayOffCount) — presentCount is a flat
            // day-count, so a 1-hour emergency punch-out was paid identically
            // to a full 8-hour shift. presentDayEquivalent prorates each
            // present-type day by actual hours worked (min'd at 1.0 per day,
            // falling back to a full day only when hours genuinely weren't
            // recorded — see above). Day-offs are unaffected, no work is
            // expected on them.
            $earnedSalary = round($perDay * ($presentDayEquivalent + $dayOffCount), 2); // present (hour-prorated) + paid leave + day-off
            // Absent and unpaid days are already unpaid: earned salary counts only
            // present, paid-leave and day-off days. Deducting them again here took
            // two days' pay per absence.
            $absentDeduct = 0;

            // OT formula: (monthly salary / total days in period / 8 hours) = per hour salary
            // Normal OT = per hour × 1.25, Friday OT = per hour × 1.50, Holiday OT = per hour × 1.50 (defaults; per-resort policy)
            $perHourSalary = $basic / $totalDaysInPeriod / PolicyResolver::get('payroll.ot_hours_per_day', $employee);
            // A resort's payroll.ot_pay_formula (F2) replaces hourly × multiplier × hours; none set = the same figures as before.
            $otVars = ['basic' => $basic, 'days_in_period' => $totalDaysInPeriod, 'hours_per_day' => PolicyResolver::get('payroll.ot_hours_per_day', $employee)];
            $mNormal = PolicyResolver::get('payroll.ot_multiplier_normal', $employee);
            $mFriday = PolicyResolver::get('payroll.ot_multiplier_friday', $employee);
            $mHoliday = PolicyResolver::get('payroll.ot_multiplier_holiday', $employee);
            $regularOTPay = round(Common::otPayFormula($employee, $perHourSalary, $regularOT, $mNormal, $otVars) ?? $perHourSalary * $mNormal * $regularOT, 2);
            // friday_ot / holiday_ot show every premium hour; overtime hours earn the full rate, shift hours the
            // extra over the salary day (QA C5/H2).
            $fridayOvertime = $fridayOT - $fridayPremiumHours;
            $holidayOvertime = $holidayOT - $holidayPremiumHours;
            $fridayOTPay = round((Common::otPayFormula($employee, $perHourSalary, $fridayOvertime, $mFriday, $otVars) ?? $perHourSalary * $mFriday * $fridayOvertime)
                + $perHourSalary * max(0, $mFriday - 1) * $fridayPremiumHours, 2);
            $holidayOTPay = round((Common::otPayFormula($employee, $perHourSalary, $holidayOvertime, $mHoliday, $otVars) ?? $perHourSalary * $mHoliday * $holidayOvertime)
                + $perHourSalary * max(0, $mHoliday - 1) * $holidayPremiumHours, 2);
            $totalOTPay = round($regularOTPay + $fridayOTPay + $holidayOTPay, 2);

            $allowanceDetails = EmployeeAllowance::with('allowanceName')
                ->where('employee_id', $employee->id)
                ->get();

            $allowanceBreakdown = [];
            $totalAllowance = 0;
            foreach ($allowanceDetails as $allowance) {
                $amount = $allowance->amount;
                if ($currency === 'MVR' && $allowance->amount_unit === 'USD') {
                    $amount *= $settings->DollertoMVR;
                } elseif ($currency === 'Dollar' && $allowance->amount_unit === 'MVR') {
                    $amount /= $settings->DollertoMVR;
                }
                $label = $allowance->allowanceName->particulars ?? 'Unnamed';
                $allowanceBreakdown[$label] = round($amount, 2);
                $totalAllowance += $amount;
            }
            $extras = ($extraPayments[$employee->id] ?? collect())->map(function ($entry) use ($currency, $settings) {
                $amount = (float) $entry->amount;
                if ($currency === 'MVR' && $entry->currency === 'USD') {
                    $amount *= $settings->DollertoMVR;
                } elseif ($currency === 'Dollar' && $entry->currency === 'MVR') {
                    $amount /= $settings->DollertoMVR;
                }
                return ['name' => $entry->label ?: 'Extra payment', 'amount' => !empty($entry->ramadan) ? RamadanAllowance::cents($amount) : round($amount, 2), 'unit' => $entry->currency, 'ramadan' => !empty($entry->ramadan)];
            })->values();
            $totalAllowance += $extras->sum('amount');

            $serviceCharge = Common::getServiceCharge($employee->id, $this->resort->resort_id, $request->payrollId, $employee);
             if ($currency === 'MVR')
             {
                $serviceCharge *= $settings->DollertoMVR;
             }
             else{
                $serviceCharge = $serviceCharge;
             }
            // dd($serviceCharge);
            $deduction = DB::table('payroll_deductions')
            ->where('employee_id', $employee->id)
            ->where('payroll_id', $request->payrollId)
            ->value('total_deductions');

            // dd($presentCount,$totalOTPay ,$totalAllowance ,$serviceCharge ,$earnedSalary); 

            // QA M4 (rules 9, 10): no paid day at all (no roster, no punch, no paid leave) = unpaid, profile
            // allowances included; HR's one-off extra payments for the run still stand.
            $noPaidDay = ($presentDayEquivalent + $dayOffCount) <= 0;
            if ($noPaidDay) {
                $totalAllowance = (float) $extras->sum('amount');
                $allowanceBreakdown = [];
            }

            $normalPay = round($totalOTPay + $totalAllowance + $serviceCharge + $earnedSalary, 2);

            return [
                'empid' => $employee->id,
                'no_paid_day' => $noPaidDay,
                'attendance_id' => $attendance_id,
                'employee_id' => $employee->Emp_id,
                'name' => $employee->resortAdmin->first_name . ' ' . $employee->resortAdmin->last_name,
                'department' => $employee->department->name ?? 'Unknown',
                'code' => $employee->department->code ?? 'Unknown',
                'position' => $employee->position->position_title ?? 'Unknown',
                'position_code' => $employee->position->code ?? 'Unknown',
                'present' => $presentCount,
                'absent' => $absentCount,
                'day_off' => $dayOffCount,
                'unpaid_absent' => $unpaidAbsentCount,
                'unaccounted_days' => Common::unaccountedDays(
                    array_merge($recordsArray, $dayMarks['no_shows']->all(), $dayMarks['day_off_dates']->map(fn ($d) => (object) ['date' => $d, 'Status' => 'DayOff'])->all()),
                    $periodStart, $periodEnd),
                'absent_deduction' => round($absentDeduct, 2),
                'section' => 'N/A',
                'total_ot' => $totalHours,
                'regular_ot' => $regularOT,
                'friday_ot' => $fridayOT,
                'holiday_ot' => $holidayOT,
                'workdays' => $presentCount + $dayOffCount, // Present + Paid Leave + Day Off
                'per_day_salary' => round($perDay, 2),
                'absent_deduction' => round($absentDeduct, 2),
                'earned_salary' => $earnedSalary,
                'basic_salary' => $basic,
                'total_deduction' => round($deduction ?? 0, 2),
                'allowance_breakdown' => $allowanceBreakdown,
                'allowances' => ($noPaidDay ? collect() : $employee->allowance)->map(function ($a) use ($currency, $settings) {
                    $amount = $a->amount;
                    if ($currency === 'MVR' && $a->amount_unit === 'USD') {
                        $amount *= $settings->DollertoMVR;
                    } elseif ($currency === 'Dollar' && $a->amount_unit === 'MVR') {
                        $amount /= $settings->DollertoMVR;
                    }
                    return [
                        'name' => $a->allowanceName->particulars ?? 'Unknown',
                        'amount' => round($amount, 2),
                        'unit' => $a->amount_unit ?? 'USD'
                    ];
                })->concat($extras)->values(),
                'service_charge' => $serviceCharge,
                'ramadan_allowance' => round($extras->where('ramadan', true)->sum('amount'), 2),   // already one of 'allowances'
                'normal_pay' => $normalPay,
                'image' => Common::getResortUserPicture($employee->Admin_Parent_id),
                'leave_types' => $this->formatLeaveTypes($leaveDetails),
                'totalOTPay' => round($totalOTPay, 2),
                'regularOTPay' => round($regularOTPay, 2),
                'fridayOTPay' => round($fridayOTPay, 2),
                'holidayOTPay' => round($holidayOTPay, 2),
                // Deduction breakdown from saved payroll deductions
                'city_ledger' => 0,
                'staff_shop' => 0,
                'pension' => 0,
                'ewt' => 0,
                'other_deduction' => 0,
            ];
        })
        ->filter()
        ->values();

        // Merge deduction breakdown from payroll_deductions table
        // P-04: same resort-ownership check as the getEmployeesOnly/
        // getServiceChargeOnly branches above — this one skipped it.
        if ($request->payrollId && Payroll::where('id', $request->payrollId)->where('resort_id', $resortId)->exists()) {
            $savedDeductions = PayrollDeduction::where('payroll_id', $request->payrollId)
                ->get()
                ->keyBy('Emp_id');

            $grouped = $grouped->map(function ($item) use ($savedDeductions) {
                if ($item && isset($savedDeductions[$item['employee_id']])) {
                    $ded = $savedDeductions[$item['employee_id']];
                    $item['city_ledger'] = round(floatval($ded->city_ledger ?? 0), 2);
                    $item['staff_shop'] = round(floatval($ded->staff_shop ?? 0), 2);
                    $item['pension'] = round(floatval($ded->pension ?? 0), 2);
                    $item['ewt'] = round(floatval($ded->ewt ?? 0), 2);
                    $item['other_deduction'] = round(floatval($ded->other ?? 0), 2);
                }
                return $item;
            });
        }

        $unpaid = $grouped->where('no_paid_day', true)->pluck('name')->map(fn ($n) => e($n));   // shown as toast HTML
        return response()->json(['success' => true, 'data' => $grouped,
            'warnings' => $unpaid->isEmpty() ? [] : ['No attendance, roster or paid leave in this period, so nothing is paid for: ' . $unpaid->implode(', ') . '.']]);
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

    public function fetchServiceCharge(Request $request)
    {

        $selectedEmployeeIds = $request->employees;


        // resort_id scoped — otherwise any posted id, cross-resort or not,
        // returned that employee's full record (salary, allowances, etc).
        $employees = Employee::with(['resortAdmin','department','position'])
            ->where('resort_id', $this->resort->resort_id)
            ->whereIn('id', $request->employees)
            ->get()
            ->keyBy('id');

        
        $totalWorkdays = $employees->sum('workdays');

        return response()->json([
            'success' => true,
            'data' => $employees
        ]);
    }

    private function formatLeaveTypes($leaveTypes)
    {
        if ($leaveTypes->isEmpty()) {
            return '-';
        }

        return $leaveTypes
            ->groupBy('type')
            ->map(function ($group, $type) {
                $color = $group->first()['color'] ?? '#000000';
                $count = $group->count();

                $dates = $group->pluck('date')->filter()->sort()->values();
                $from = $group->first()['from'] ?? ($dates->first() ?? '');
                $to = $group->first()['to'] ?? ($dates->last() ?? '');

                $tooltipData = htmlspecialchars(json_encode([
                    'type' => $type,
                    'color' => $color,
                    'count' => $count,
                    'from' => $from,
                    'to' => $to,
                    'dates' => $dates->toArray(),
                ]), ENT_QUOTES, 'UTF-8');

                return "<span class='badge border-0 leave-type-badge' style='color:{$color}; background:{$color}1F; cursor:pointer;' data-leave-tooltip='{$tooltipData}'>{$type} ({$count})</span>";
            })
            ->implode(' ');
    }

    public function fetchStaffShop(Request $request) {
        $resortId = $this->resort->resort_id;

        $settings = ResortSiteSettings::where('resort_id', $resortId)->first();

        $employeeIds = $request->input('employees');
        $startDate = $request->input('startDate');
        $endDate = $request->input('endDate');
        $currency = $request->input('currency', 'Dollar'); // Default currency is USD
        $conversionRate = floatval($request->input('conversionRate', 1)); // Default 1 (no conversion)
        $salary_currency = "Dollar"; // Assume salary is stored in Dollar
    
        // Staff Shop deduction is an OUTSTANDING BALANCE, not "purchased
        // during this payroll period" — the same purchased_date filter here
        // silently dropped any unpaid balance from a prior period (e.g. a
        // March purchase never surfaced on a July-August run), and the total
        // never subtracted payroll_deducted, so a balance already partly
        // recovered in an earlier payroll run would be double-counted here.
        // Both fixed to match the (already-correct) live estimate on the
        // Payroll dashboard, which uses the same outstanding-balance logic —
        // the two must agree.
        // Shop QA C1: each purchase carries its own currency (payments.currency, snapshot at sale);
        // price / cash_paid / payroll_deducted are in that currency. Convert each row to USD with the
        // resort's rate, then to the run's currency — never read the (editable, deletable) product.
        $rate = (float) ($settings->DollertoMVR ?? 0) ?: 15.42;
        $transactions = Payment::whereIn('payments.emp_id', $employeeIds)
            ->join('employees as e', 'e.id', '=', 'payments.emp_id')
            ->leftJoin('products as p', 'p.id', '=', 'payments.product_id')
            ->where('e.resort_id', $resortId)
            ->whereIn('payments.status', ['Consented', 'Partial Paid'])
            ->select(
                'e.Emp_id',
                DB::raw('COALESCE(payments.product_name, p.name) as product_name'),
                'payments.quantity',
                'payments.price',
                'payments.currency',
                'payments.cash_paid',
                'payments.payroll_deducted',
                'payments.settled_amount',
                'payments.consent_channel',
                'payments.status',
                'payments.purchased_date'
            )
            ->orderBy('payments.purchased_date')
            ->get()
            ->groupBy('Emp_id');

        $show = fn ($own, $txn) => ($currency === 'MVR') ? Payment::toUsd($own, $txn->currency, $rate) * $rate : Payment::toUsd($own, $txn->currency, $rate);

        $staffShopData = $transactions->map(function ($rows, $empCode) use ($show) {
            $details = [];
            $total = 0.0;
            foreach ($rows as $txn) {
                $deductOwn = max(0, $txn->price - $txn->cash_paid - $txn->payroll_deducted - (float) $txn->settled_amount);
                $deductDisplay = $show($deductOwn, $txn);
                $total += $deductDisplay;

                $details[] = [
                    'product' => $txn->product_name,
                    'qty' => $txn->quantity,
                    'currency' => $txn->currency ?: 'USD',
                    'price' => round($show($txn->price, $txn), 2),
                    'cash_paid' => round($show($txn->cash_paid, $txn), 2),
                    'deduction' => round($deductDisplay, 2),
                    'date' => Carbon::parse($txn->purchased_date)->format('d M Y'),
                    'status' => $txn->status,
                    // Rule 2: show when HR recorded the consent in person rather than the employee's phone.
                    'consent' => $txn->consent_channel === 'in_person_hr' ? 'Consented in person (HR)' : 'Employee app',
                ];
            }

            return [
                'Emp_id' => $empCode,
                'total' => round($total, 2),
                'transactions' => $details,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $staffShopData->values()
        ]);
    }

    // public function calculatePensionAndEWT(Request $request)
    // {
    //     $resortId = $this->resort->resort_id;
    //     $settings = ResortSiteSettings::where('resort_id', $resortId)->first();
    //     // dd($settings['DollertoMVR']);

    //     $employeeIds = $request->input('employees');
    //     $currency = $request->input('currency', 'Dollar');
    //     $conversionRate = floatval($request->input('conversionRate', 1));
    //     $payrollId = $request->input('payrollId');

    //     $employees = Employee::whereIn('id', $employeeIds)
    //         ->select('id', 'emp_id', 'basic_salary', 'nationality')
    //         ->get();

    //     $responseData = [];

    //     foreach ($employees as $employee) {
    //         // ✅ Get total earnings (basic salary + monthly allowances + service charges)

    //         $salary = floatval($employee->basic_salary);
    //         $monthlyAllowances = Common::getMonthlyAllowances($employee->nationality, $resortId, $salary, $frequency="monthly");
    //         $serviceCharge = Common::getServiceCharge($employee->id, $resortId,$payrollId);

    //         // dd($monthlyAllowances,$serviceCharge,$salary);

    //         // dd( $salary , $settings['DollertoMVR'] ,$currency);

    //         // ✅ Convert salary to MVR if stored in USD
    //         $salaryInMVR = ($currency === 'Dollar') ? $salary * $settings['DollertoMVR'] : $salary;
    //         // dd($salaryInMVR);
    //         $allowancesInMVR = ($currency === 'Dollar') ? $monthlyAllowances * $settings['DollertoMVR'] :  $monthlyAllowances;
    //         $serviceChargeInMVR = ($currency === 'Dollar') ? $serviceCharge * $settings['DollertoMVR'] : $serviceCharge ;

    //         // ✅ Calculate taxable income (basic salary + allowances + service charge)
    //         $taxableIncomeMVR = $salaryInMVR + $allowancesInMVR + $serviceChargeInMVR;

    //         // dd($allowancesInMVR,$salaryInMVR,$serviceChargeInMVR);

    //         // ✅ Deduct pension (7% of basic salary)
    //         $pensionMVR = ($salaryInMVR * 0.07);
    //         $taxableIncomeMVR -= $pensionMVR;

    //         // ✅ Calculate EWT in MVR (progressive tax)
    //         $ewtMVR = Common::calculateEWT($taxableIncomeMVR);

    //         // dd($currency,$ewtMVR ,$pensionMVR,$settings['MVRtoDoller'] );

    //         // ✅ Convert to selected currency
    //         $ewtFinal = ($currency === 'Dollar') ? $ewtMVR * $settings['MVRtoDoller'] : $ewtMVR;
    //         $pensionFinal = ($currency === 'Dollar') ? $pensionMVR * $settings['MVRtoDoller']  : $pensionMVR;

    //         // dd($ewtFinal, $pensionFinal);

    //         $responseData[] = [
    //             'Emp_id' => $employee->emp_id,
    //             'pension' => $pensionFinal,
    //             'ewt' => $ewtFinal,
    //             'currency' => $currency
    //         ];
    //     }

    //     return response()->json([
    //         'success' => true,
    //         'data' => $responseData,
    //     ]);
    // }

    // public function calculatePensionAndEWT(Request $request)
    // {
    //     $resortId = $this->resort->resort_id;
    //     $settings = ResortSiteSettings::where('resort_id', $resortId)->first();

    //     if (!$settings || !isset($settings['DollertoMVR'], $settings['MVRtoDoller'])) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Currency settings not found.'
    //         ], 400);
    //     }

    //     // $employeeIds = $request->input('employees');
    //     $currency = $request->input('currency', 'Dollar');
    //     $payrollId = $request->input('payrollId');

    //     $employeeData = $request->input('employees'); // array of ['id' => ..., 'earned_salary' => ...]

    //     $employees = collect($employeeData)->map(function ($emp) {
    //         $employee = Employee::select('id', 'emp_id', 'basic_salary', 'nationality')->find($emp['id']);
    //         if (!$employee) return null;

    //         $employee->earned_salary = floatval($emp['earned_salary']); // attach earned salary
    //         return $employee;
    //     })->filter();

    //     $responseData = [];

    //     foreach ($employees as $employee) {
    //         $earnedSalary = floatval($employee->earned_salary);
    //         $basicSalary = floatval($employee->basic_salary);

    //         // Allowances and Service Charge in local currency
    //         $monthlyAllowances = Common::getMonthlyAllowances($employee->nationality, $resortId, $basicSalary, $frequency = "monthly");
    //         $serviceCharge = Common::getServiceCharge($employee->id, $resortId, $payrollId);

    //         $salaryInMVR = ($currency === 'Dollar') ? $basicSalary * $settings['DollertoMVR'] : $basicSalary;
           
    //         $allowancesInMVR = ($currency === 'Dollar') ? $monthlyAllowances * $settings['DollertoMVR'] : $monthlyAllowances;
    //         $serviceChargeInMVR = ($currency === 'Dollar') ? $serviceCharge * $settings['DollertoMVR'] : $serviceCharge;
    //         $grossIncomeMVR = $salaryInMVR + $allowancesInMVR + $serviceChargeInMVR;

    //         // Calculate Pension (7% of salary only)
    //         $pensionMVR = Common::calculatePension($salaryInMVR);

    //         // Taxable income = gross income - pension
    //         $taxableIncomeMVR = max($grossIncomeMVR - $pensionMVR, 0); // ensure not negative

    //         // Calculate EWT in MVR
    //         $ewtMVR = Common::calculateEWT($taxableIncomeMVR);
    //         // dd($ewtMVR);

    //         // Convert to selected currency
    //         $pensionFinal = ($currency === 'Dollar') ? $pensionMVR * $settings['MVRtoDoller'] : $pensionMVR;
    //         $ewtFinal = ($currency === 'Dollar') ? $ewtMVR * $settings['MVRtoDoller'] : $ewtMVR;

    //         // Round results
    //         $responseData[] = [
    //             'Emp_id' => $employee->emp_id,
    //             'pension' => round($pensionFinal, 2),
    //             'ewt' => round($ewtFinal, 2),
    //             'currency' => $currency
    //         ];
    //     }

    //     return response()->json([
    //         'success' => true,
    //         'data' => $responseData,
    //     ]);
    // }

    public function calculatePensionAndEWT(Request $request)
    {
        // dd($request->all());
        $resortId = $this->resort->resort_id;
        $settings = ResortSiteSettings::where('resort_id', $resortId)->first();

        if (!$settings || !isset($settings['DollertoMVR'], $settings['MVRtoDoller'])) {
            return response()->json([
                'success' => false,
                'message' => 'Currency settings not found.'
            ], 400);
        }

        // G1: pension and EWT come from the server's own calculation of the run (computePayroll) — the earned
        // salary / OT the browser posts are ignored; only the employee ids are used, to pick the rows to show.
        $payroll = Payroll::where('id', $request->input('payrollId'))->where('resort_id', $resortId)->first();
        if (!$payroll) {
            return response()->json(['success' => false, 'message' => 'Payroll not found.'], 404);
        }
        $computed = $this->computePayroll($payroll);
        if (!$computed['ok']) {
            return response()->json(['success' => false, 'message' => $computed['message']], 422);
        }
        $currency = $computed['unit'] === 'MVR' ? 'MVR' : 'Dollar';
        $rate = (float) $settings['DollertoMVR'];
        $wanted = collect($request->input('employees', []))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $employees = Employee::with('resortAdmin', 'position')->select('id', 'emp_id', 'Admin_Parent_id', 'Position_id', 'nationality', 'ewt_status')
            ->where('resort_id', $resortId)->whereIn('id', array_intersect($wanted, array_keys($computed['rows'])))->get();
        $responseData = [];

        foreach ($employees as $employee)
        {
            $row = $computed['rows'][$employee->id];
            $taxableIncomeMVR = $row['tax']['taxable_mvr'];
            $ewtMVR = $row['tax']['ewt_mvr'];

            // ewt_status is stored lowercase 'yes'/'no' (EmployeeController) — "Yes" never matched, so the alert never fired.
            if(strtolower((string) $employee->ewt_status) === 'yes' && $taxableIncomeMVR > 60000)
            {
                // Raw rank=3 (with a resort-wide, department-blind rank=2
                // fallback) excluded this resort's real HR employee.
                $notify_person = Employee::whereIn('id', Common::getResortHrEmployeeIds($this->resort->resort_id))->first();
                // QA L2: one open record (and one notification) per employee and period, now tied to the employee
                // (was employee_id null, created and notified again on every call).
                $name = "{$employee->resortAdmin->first_name} {$employee->resortAdmin->last_name} ({$employee->position->position_title})";
                $text = null;
                if ((float) $ewtMVR === 0.0) {
                    $text = "Employee {$name} has taxable income exceeding MVR 60,000 but no EWT deductions applied. Tax compliance requires applying standard EWT brackets.";
                } else {
                    $expectedEWT = (float) Common::calculateEWT($taxableIncomeMVR, (int) $this->resort->resort_id);
                    if (round($expectedEWT, 2) !== round($ewtMVR, 2)) {
                        $text = "EWT mismatch detected for Employee {$name}. Expected EWT: MVR " . round($expectedEWT, 2) . ", Calculated EWT: MVR " . round($ewtMVR, 2) . ". Please review the applied tax brackets or salary components.";
                    }
                }
                if ($text && ($compliance = $this->newCompliance($payroll, $employee->id, 'Payroll', 'Payroll EWT Compliance', $text))) {
                    try {
                        event(new ResortNotificationEvent(Common::nofitication($this->resort->resort_id, 10, 'Payroll EWT Compliance', $text, 0, $notify_person->id ?? 0, 'Payroll')));
                    } catch (\Exception $notifyErr) {
                        Log::warning('EWT compliance notification broadcast failed: ' . $notifyErr->getMessage());
                    }
                    Compliance::logReminder($compliance->id, $compliance->resort_id, [$notify_person->id ?? 0], $this->resort->id ?? null);
                }
            }

            $pensionFinal = $row['deductions']['pension'];
            $ewtFinal = $row['deductions']['ewt'];

            // Build EWT breakdown for tooltip
            $ewtBreakdown = [];
            if ($ewtMVR > 0) {
                $brackets = Common::ewtBrackets((int) $this->resort->resort_id);
                foreach ($brackets as $bracket) {
                    $min = $bracket->min_salary;
                    $max = is_null($bracket->max_salary) ? PHP_INT_MAX : $bracket->max_salary;
                    $taxRate = $bracket->tax_rate;
                    if ($taxableIncomeMVR > $min && $taxRate > 0) {
                        $taxableAmount = min($taxableIncomeMVR, $max) - $min;
                        if ($taxableAmount > 0) {
                            $slabTax = $taxableAmount * ($taxRate / 100);
                            $maxDisplay = is_null($bracket->max_salary) ? 'Above' : number_format($max);
                            $ewtBreakdown[] = [
                                'slab' => 'MVR ' . number_format($min) . ' - ' . ($bracket->max_salary ? 'MVR ' . number_format($max) : 'Above'),
                                'rate' => $taxRate . '%',
                                'taxable' => round(($currency === 'Dollar') ? $taxableAmount / $rate : $taxableAmount, 2),
                                'tax' => round(($currency === 'Dollar') ? $slabTax / $rate : $slabTax, 2),
                            ];
                        }
                    }
                }
            }

            $totalEarningsFinal = $row['review']['total_earnings'];

            $responseData[] = [
                'Emp_id' => $employee->emp_id,
                'pension' => round($pensionFinal, 2),
                'ewt' => round($ewtFinal, 2),
                'currency' => $currency,
                'total_earnings' => round($totalEarningsFinal, 2),
                'taxable_income' => round(($currency === 'Dollar') ? $taxableIncomeMVR / $rate : $taxableIncomeMVR, 2),
                'ewt_breakdown' => $ewtBreakdown,
            ];
        }

        return response()->json([
            'success' => true,
            'data' => $responseData,
        ]);
    }

    public function viewPayroll($encoded_payroll_id)
    {
        $page_title ='Payroll Run';
        $resort_id = $this->resort->resort_id;
        $payroll_id = base64_decode($encoded_payroll_id);
     
        $positions = ResortPosition::where('status','active')->where('resort_id',$resort_id)->get();
        $departments = ResortDepartment::where('status','active')->where('resort_id',$resort_id)->get();
       
        $payroll = Payroll::with([
            'employees',
            'timeAndAttendances',
            'serviceCharges',
            'deductions',
            'reviews'
        ])->where('resort_id', $resort_id)->findOrFail($payroll_id);

        $start_date = $payroll->start_date;
        $end_date = $payroll->end_date;
        
        return view('resorts.payroll.run.payroll',compact('page_title','positions','departments','payroll','resort_id','payroll_id','start_date','end_date'));
    }

    public function getPayrollData(Request $request, $payroll_id)
    {
        $resortId = $this->resort->resort_id;
        $payroll = Payroll::with([
            'employees.employee.resortAdmin',
            'employees.employee.department',
            'employees.employee.position',
            'timeAndAttendances',
            'serviceCharges',
            'deductions',
            'reviews',
            'reviews.allowances' // <-- correct relationship name

        ])->where('resort_id', $resortId)->findOrFail($payroll_id);

        // dd($payroll);
        $resortId = is_array($resortId) ? $resortId : [$resortId];

        $allowanceColumns = collect($payroll->reviews)
        ->flatMap(function ($review) {
            return $review->allowances->pluck('allowance_type');
        })
        ->unique()
        ->values()
        ->toArray();

        if (!$payroll || $payroll->employees->isEmpty()) {
            return response()->json([
                "draw" => request()->input('draw'),
                "recordsTotal" => 0,
                "recordsFiltered" => 0,
                "data" => []
            ]);
        }

        // KPI Bonus — build a map of rank → bonus_percentage for this payroll's month+year
        $periodStart = \Carbon\Carbon::parse($payroll->start_date);
        $periodMonth = $periodStart->format('F');
        $periodYear  = (int) $periodStart->year;
        $kpiBonusMap = \App\Models\PerformanceBonusConfig::where('resort_id', $payroll->resort_id ?? $this->resort->resort_id)
            ->where('month', $periodMonth)
            ->where('year', $periodYear)
            ->get()
            ->keyBy('rank')
            ->map(fn($r) => (float) $r->bonus_percentage);

        // Start DataTables query with filtering
        $query = datatables()->of($payroll->employees)
            ->filter(function ($query) use ($request, $payroll) {
                $collection = $query->collection;
                
                // Search filter
                if ($request->has('searchTerm') && !empty($request->searchTerm)) {
                    $searchTerm = strtolower($request->searchTerm);
                
                    $collection = $collection->filter(function ($item) use ($searchTerm) {
                        $emp_detail = Employee::with(['resortAdmin', 'department', 'position'])->find($item['employee_id']);
                
                        if (!$emp_detail || !$emp_detail->resortAdmin) {
                            return false;
                        }
                
                        $fullName = strtolower($emp_detail->resortAdmin->first_name . ' ' . $emp_detail->resortAdmin->last_name);
                        $departmentName = strtolower(optional($emp_detail->department)->name);
                        $positionTitle = strtolower(optional($emp_detail->position)->position_title);
                        
                        // Ensure salary is treated as a string or set it to an empty string if it's null
                        $salary = (string) optional($emp_detail)->basic_salary;
                
                        // Check if the search term matches any of the attributes
                        return str_contains($fullName, $searchTerm) ||
                            str_contains($departmentName, $searchTerm) ||
                            str_contains($positionTitle, $searchTerm) ||
                            str_contains($salary, $searchTerm);
                    });
                }

                // Department filter
                if ($request->has('department') && !empty($request->department)) {
                    $collection = $collection->filter(function ($item) use ($request) {
                        $emp_detail = Employee::find($item['employee_id']);
                                                
                        return $emp_detail && $emp_detail->department && $emp_detail->department->id == $request->department;
                    });
                }

                // Position filter
                if ($request->has('position') && !empty($request->position)) {
                    $collection = $collection->filter(function ($item) use ($request) {
                        // Get the employee details
                        $emp_detail = Employee::find($item['employee_id']);
                        
                        // Filter employees by position
                        return $emp_detail && $emp_detail->position && $emp_detail->position->id == $request->position;
                    });
                }

                // Date range filter
                if ($request->has('start_date') && $request->has('end_date')) {
                    $startDate = Carbon::parse($request->start_date)->startOfDay();
                    $endDate = Carbon::parse($request->end_date)->endOfDay();
                    
                    // Filter based on payroll period
                    if ($payroll->start_date && $payroll->end_date) {
                        $payrollStartDate = Carbon::parse($payroll->start_date);
                        $payrollEndDate = Carbon::parse($payroll->end_date);
                        
                        // Check if requested date range overlaps with payroll period
                        if ($startDate->lte($payrollEndDate) && $endDate->gte($payrollStartDate)) {
                            // Date range overlaps with payroll period, keep the collection
                        } else {
                            // Date range doesn't overlap, empty the collection
                            $collection = $collection->where('id', 0); // This will effectively empty the collection
                        }
                    }
                }

                $query->collection = $collection;
            })
            ->addColumn('employee_name', function ($employee) {
                $emp_detail = Employee::with('resortAdmin')->where('id', $employee->employee_id)->first();
                return optional($emp_detail->resortAdmin)->first_name . " " . optional($emp_detail->resortAdmin)->last_name ?? 'N/A';
            })
            ->addColumn('department', function ($employee) {
                $emp_detail = Employee::with('department')->where('id',$employee->employee_id)->first();

                return optional($emp_detail->department)->name ?? 'N/A';
            })
            ->addColumn('position', function ($employee) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();

                return optional($emp_detail->position)->position_title ?? 'N/A';
            })
            ->addColumn('hire_date', function ($employee) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();

                return $emp_detail->joining_date ? \Carbon\Carbon::parse($emp_detail->joining_date)->format('d M Y') : 'N/A';
            })
            ->addColumn('present_days', function ($employee) use ($payroll) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();

                return optional($payroll->timeAndAttendances->where('employee_id', $emp_detail->id)->first())->present_days ?? 0;
            })
            ->addColumn('absent_days', function ($employee) use ($payroll) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();
                return optional($payroll->timeAndAttendances->where('employee_id', $emp_detail->id)->first())->absent_days ?? 0;
            })
            ->addColumn('day_off', function ($employee) use ($payroll) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();
                $ta = $payroll->timeAndAttendances->where('employee_id', $emp_detail->id)->first();
                $present = optional($ta)->present_days ?? 0;
                $absent = optional($ta)->absent_days ?? 0;
                $periodStart = \Carbon\Carbon::parse($payroll->start_date);
                $periodEnd = \Carbon\Carbon::parse($payroll->end_date);
                $totalDays = (int) $periodStart->diffInDays($periodEnd, true) + 1;
                return max(0, $totalDays - $present - $absent);
            })
            ->addColumn('leave_types', function ($employee) use ($payroll) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();
                return optional($payroll->timeAndAttendances->where('employee_id', $emp_detail->id)->first())->leave_types ?? '-';
            })
            ->addColumn('regular_ot_pay', function ($employee) use ($payroll) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();
                return number_format(optional($payroll->reviews->where('employee_id', $emp_detail->id)->first())->regularOTPay ?? 0, 2);
            })
            ->addColumn('friday_ot_pay', function ($employee) use ($payroll) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();
                $review = $payroll->reviews->where('employee_id', $emp_detail->id)->first();
                $totalOT = optional($review)->earnings_overtime ?? 0;
                $regOT = optional($review)->regularOTPay ?? 0;
                $holOT = optional($review)->holidayOTPay ?? 0;
                return number_format($totalOT - $regOT - $holOT, 2);
            })
            ->addColumn('holiday_ot_pay', function ($employee) use ($payroll) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();
                return number_format(optional($payroll->reviews->where('employee_id', $emp_detail->id)->first())->holidayOTPay ?? 0, 2);
            })
            ->addColumn('total_OTPay', function ($employee) use ($payroll) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();
                $earnings_overtime = ($payroll->reviews->where('employee_id', $emp_detail->id)->first())->earnings_overtime ?? 0;
               return number_format($earnings_overtime , 2);
            })
            ->addColumn('attendance_deduction', function ($employee) use ($payroll) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();
                return number_format(optional($payroll->deductions->where('employee_id', $emp_detail->id)->first())->attendance_deduction ?? 0, 2);
            })
            ->addColumn('city_ledger', function ($employee) use ($payroll) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();
                return number_format(optional($payroll->deductions->where('employee_id', $emp_detail->id)->first())->city_ledger ?? 0, 2);
            })
            ->addColumn('staff_shop', function ($employee) use ($payroll) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();
                return number_format(optional($payroll->deductions->where('employee_id', $emp_detail->id)->first())->staff_shop ?? 0, 2);
            })
            ->addColumn('pension', function ($employee) use ($payroll) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();
                return number_format(optional($payroll->deductions->where('employee_id', $emp_detail->id)->first())->pension ?? 0, 2);
            })
            ->addColumn('ewt', function ($employee) use ($payroll) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();
                return number_format(optional($payroll->deductions->where('employee_id', $emp_detail->id)->first())->ewt ?? 0, 2);
            })
            ->addColumn('other_deduction', function ($employee) use ($payroll) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();
                return number_format(optional($payroll->deductions->where('employee_id', $emp_detail->id)->first())->other ?? 0, 2);
            })
            ->addColumn('service_charge', function ($employee) use ($payroll) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();

                $service_charge = ($payroll->reviews->where('employee_id', $emp_detail->id)->first())->service_charge ?? 0;
               return number_format($service_charge , 2);            
            })
            ->addColumn('basic_pay', function ($employee) use ($payroll) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();

               $earnings_basic = ($payroll->reviews->where('employee_id', $emp_detail->id)->first())->earnings_basic ?? 0;
               return number_format($earnings_basic , 2);
            })
            ->addColumn('earned_salary', function ($employee) use ($payroll) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();

               $earnings_salary = ($payroll->reviews->where('employee_id', $emp_detail->id)->first())->earned_salary ?? 0;
               return number_format($earnings_salary , 2);
            })           
            ->addColumn('total_allowance', function ($employee) use ($payroll) {
               $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();

               $earnings_allowance = ($payroll->reviews->where('employee_id', $emp_detail->id)->first())->earnings_allowance ?? 0;
               return number_format($earnings_allowance , 2);
            })
            ->addColumn('kpi_bonus', function ($employee) use ($payroll, $kpiBonusMap) {
                $emp_detail = Employee::where('id', $employee->employee_id)->first();
                if (!$emp_detail) return number_format(0, 2);

                $pct = $kpiBonusMap->get((int) $emp_detail->rank);
                if ($pct === null) return number_format(0, 2);

                $annualBasic = (float) ($emp_detail->basic_salary ?? 0);
                $bonus = $annualBasic * $pct / 100;
                return number_format($bonus, 2);
            })
            ->addColumn('total_pay', function ($employee) use ($payroll) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();

                $total_earnings = optional($payroll->reviews->where('employee_id', $emp_detail->id)->first())->total_earnings ?? 0;
                return number_format($total_earnings , 2);
            })
            ->addColumn('deductions', function ($employee) use ($payroll) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();

                $total_deductions = optional($payroll->reviews->where('employee_id', $emp_detail->id)->first())->total_deductions ?? 0;
                return number_format($total_deductions , 2);
            })
            ->addColumn('net_pay', function ($employee) use ($payroll) {
                $emp_detail = Employee::with('position')->where('id',$employee->employee_id)->first();

                $net_salary = optional($payroll->reviews->where('employee_id', $emp_detail->id)->first())->net_salary ?? 0;
                return number_format($net_salary , 2);
            });
            
            foreach ($allowanceColumns as $allowance) {
                $query->addColumn($allowance, function ($employee) use ($allowance, $payroll) {
                    $review = $payroll->reviews->where('employee_id', $employee->employee_id)->first();
                    $allowanceAmount = 0;
                    if ($review && $review->allowances) {
                        $allowanceAmount = optional($review->allowances->firstWhere('allowance_type', $allowance))->amount ?? 0;
                    }
                    return number_format($allowanceAmount, 2);
                });
            }

            // Pre-compute grand totals across ALL employees for footer
            $allEmployeeIds = $payroll->employees->pluck('employee_id');
            $periodStart = \Carbon\Carbon::parse($payroll->start_date);
            $periodEnd = \Carbon\Carbon::parse($payroll->end_date);
            $totalDaysInPeriod = (int) $periodStart->diffInDays($periodEnd, true) + 1;

            $totals = [
                'present_days' => $payroll->timeAndAttendances->whereIn('employee_id', $allEmployeeIds)->sum('present_days'),
                'absent_days' => $payroll->timeAndAttendances->whereIn('employee_id', $allEmployeeIds)->sum('absent_days'),
                'regular_ot_pay' => $payroll->reviews->whereIn('employee_id', $allEmployeeIds)->sum('regularOTPay'),
                'holiday_ot_pay' => $payroll->reviews->whereIn('employee_id', $allEmployeeIds)->sum('holidayOTPay'),
                'total_OTPay' => $payroll->reviews->whereIn('employee_id', $allEmployeeIds)->sum('earnings_overtime'),
                'service_charge' => $payroll->reviews->whereIn('employee_id', $allEmployeeIds)->sum('service_charge'),
                'earned_salary' => $payroll->reviews->whereIn('employee_id', $allEmployeeIds)->sum('earned_salary'),
                'total_allowance' => $payroll->reviews->whereIn('employee_id', $allEmployeeIds)->sum('earnings_allowance'),
                'kpi_bonus' => $payroll->employees->sum(function ($e) use ($kpiBonusMap) {
                    $emp = \App\Models\Employee::where('id', $e->employee_id)->first();
                    if (!$emp) return 0;
                    $pct = $kpiBonusMap->get((int) $emp->rank);
                    if ($pct === null) return 0;
                    return ((float) ($emp->basic_salary ?? 0)) * $pct / 100;
                }),
                'total_pay' => $payroll->reviews->whereIn('employee_id', $allEmployeeIds)->sum('total_earnings'),
                'deductions' => $payroll->reviews->whereIn('employee_id', $allEmployeeIds)->sum('total_deductions'),
                'net_pay' => $payroll->reviews->whereIn('employee_id', $allEmployeeIds)->sum('net_salary'),
                'attendance_deduction' => $payroll->deductions->whereIn('employee_id', $allEmployeeIds)->sum('attendance_deduction'),
                'city_ledger' => $payroll->deductions->whereIn('employee_id', $allEmployeeIds)->sum('city_ledger'),
                'staff_shop' => $payroll->deductions->whereIn('employee_id', $allEmployeeIds)->sum('staff_shop'),
                'pension' => $payroll->deductions->whereIn('employee_id', $allEmployeeIds)->sum('pension'),
                'ewt' => $payroll->deductions->whereIn('employee_id', $allEmployeeIds)->sum('ewt'),
                'other_deduction' => $payroll->deductions->whereIn('employee_id', $allEmployeeIds)->sum('other'),
            ];

            // Friday OT = total OT - regular - holiday
            $totals['friday_ot_pay'] = $totals['total_OTPay'] - $totals['regular_ot_pay'] - $totals['holiday_ot_pay'];

            // Day off
            $totals['day_off'] = ($totalDaysInPeriod * $allEmployeeIds->count()) - $totals['present_days'] - $totals['absent_days'];

            // Allowance totals
            foreach ($allowanceColumns as $allowance) {
                $totals[$allowance] = $payroll->reviews->whereIn('employee_id', $allEmployeeIds)->sum(function ($review) use ($allowance) {
                    return optional($review->allowances->firstWhere('allowance_type', $allowance))->amount ?? 0;
                });
            }

            return $query->with('totals', $totals)->make(true);
    }

    // public function getPayrollColumns($payroll_id)
    // {
    //     $resortId = $this->resort->resort_id;

    //     $payroll = Payroll::with(['employees', 'reviews', 'deductions'])->findOrFail($payroll_id);

    //     if (!$payroll) {
    //         return response()->json([
    //             "draw" => request()->input('draw'),
    //             "recordsTotal" => 0,
    //             "recordsFiltered" => 0,
    //             "data" => []
    //         ]);
    //     }

    //     $resortId = is_array($resortId) ? $resortId : [$resortId]; // Ensure it's an array

    //     $allowanceColumns = DB::table('resort_budget_costs')
    //         ->whereIn('resort_id', $resortId)
    //         ->where('status', 'active')
    //         ->where("particulars", "!=", "Basic Salary")
    //         ->where("particulars", "!=", "Pension ( employer Contibution)")
    //         ->where("particulars", "!=", "Pension International")
    //         ->where('cost_title', 'Operational Cost')
    //         ->where('frequency', 'Monthly')
    //         ->distinct()
    //         ->pluck('particulars')
    //         ->toArray();

    //     // Merge all dynamic columns
    //     $dynamicColumns = array_merge($allowanceColumns);
    //     // dd($dynamicColumns);
       
    //     return response()->json([
    //         'success' => true,
    //         'columns' => $dynamicColumns
    //     ]);
       
        
       
    // }

    public function getPayrollColumns($payroll_id)
    {
        $payroll = Payroll::with('reviews.allowances')
            ->where('resort_id', $this->resort->resort_id)
            ->findOrFail($payroll_id);

        if (!$payroll) {
            return response()->json([
                "draw" => request()->input('draw'),
                "recordsTotal" => 0,
                "recordsFiltered" => 0,
                "data" => []
            ]);
        }

        // Extract all unique allowance types from payroll reviews
        $allowanceColumns = collect($payroll->reviews)
            ->flatMap(function ($review) {
                return $review->allowances->pluck('allowance_type');
            })
            ->unique()
            ->values()
            ->toArray();

        return response()->json([
            'success' => true,
            'columns' => $allowanceColumns
        ]);
    }

    public function getActivityLog(Request $request,$payroll_id)
    {
        $logs = DB::table('payroll_attendance_activity_log as paal')
            ->join('payroll as p', 'p.id', '=', 'paal.payroll_id')
            ->join('employees as user', 'user.id', '=', 'paal.user_id') // User who made the change
            ->join('employees as employee', 'employee.id', '=', 'paal.employee_id') // Employee whose data changed
            // Join resort_admins for the employee
            ->join('resort_admins as employee_admin', 'employee_admin.id', '=', 'employee.Admin_Parent_id') 
            // Join resort_admins for the user who made the change
            ->join('resort_admins as user_admin', 'user_admin.id', '=', 'user.Admin_Parent_id')
            ->where('paal.payroll_id', $payroll_id)
            ->where('p.resort_id', $this->resort->resort_id)
            ->orderBy('paal.updated_at', 'desc')
            ->select(
                'paal.*',
                'employee_admin.first_name as employee_first_name',
                'employee_admin.last_name as employee_last_name',
                'user_admin.first_name as updated_by_first_name', // User who made the change
                'user_admin.last_name as updated_by_last_name'  // User who made the change
            );

            // Apply the search filter if a search term is provided
            if ($request->searchTerm) {
                $searchTerm = $request->searchTerm;
                $logs->where(function ($q) use ($searchTerm) {
                    $q->where('employee_admin.first_name', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('employee_admin.last_name', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('user_admin.first_name', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('user_admin.last_name', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('paal.field', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('paal.old_value', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('paal.new_value', 'LIKE', "%{$searchTerm}%");
                });
            }


            $logs = $logs->get();
    
        $datatable = datatables()->of($logs)
            ->addColumn('employee', function ($log) {
                return e($log->employee_first_name . ' ' . $log->employee_last_name);
            })
            ->addColumn('updated_by', function ($log) {
                return e($log->updated_by_first_name . ' ' . $log->updated_by_last_name);
            })
            ->addColumn('updated_at', function ($log) {
                return \Carbon\Carbon::parse($log->updated_at)->format('d M Y, H:i'); // Format updated_at
            })
            ->rawColumns(['employee', 'updated_by'])
            ->make(true);
    
        return $datatable;
    }
    
    // Add this method in your PayrollController
    public function showActivityLog($encoded_payroll_id)
    {
        $page_title = 'Payroll Activity Log';
        $payroll_id = base64_decode($encoded_payroll_id);

        // resort_id scope so viewing the activity log can't reach
        // another resort's payroll via a guessable id.
        $payroll = Payroll::where('id', $payroll_id)
            ->where('resort_id', $this->resort->resort_id)
            ->firstOrFail();
        $approvals = PayrollApproval::where('payroll_id', $payroll_id)
            ->orderBy('step_order')
            ->get();

        // Build workflow timeline
        $timeline = collect();

        // 1. Payroll created
        if ($payroll) {
            $creator = \DB::table('payroll_employees')
                ->where('payroll_id', $payroll_id)
                ->first();
            $timeline->push([
                'action' => 'Payroll Created',
                'description' => 'Payroll period: ' . Common::formatDate($payroll->start_date) . ' - ' . Common::formatDate($payroll->end_date),
                'user' => 'System',
                'date' => $payroll->created_at,
                'status' => 'completed',
                'icon' => 'fa-file-invoice-dollar',
            ]);
        }

        // 2. Sent for approval
        $firstApproval = $approvals->first();
        if ($firstApproval) {
            $timeline->push([
                'action' => 'Sent for Approval',
                'description' => 'Payroll sent to approval chain',
                'user' => 'Payroll Supervisor',
                'date' => $firstApproval->created_at,
                'status' => 'completed',
                'icon' => 'fa-paper-plane',
            ]);
        }

        // 3. Each approval step
        foreach ($approvals as $approval) {
            $statusClass = $approval->status === 'approved' ? 'completed' : ($approval->status === 'rejected' ? 'rejected' : 'pending');
            $timeline->push([
                'action' => $approval->role_title . ' Review',
                'description' => $approval->status === 'approved'
                    ? 'Approved by ' . $approval->approver_name
                    : ($approval->status === 'rejected'
                        ? 'Rejected by ' . $approval->approver_name . ($approval->remarks ? '. Reason: ' . $approval->remarks : '')
                        : 'Awaiting approval'),
                'user' => $approval->approver_name ?? 'Pending',
                'date' => $approval->approved_at,
                'status' => $statusClass,
                'icon' => $approval->status === 'approved' ? 'fa-check-circle' : ($approval->status === 'rejected' ? 'fa-times-circle' : 'fa-clock'),
            ]);
        }

        // 4. Locked
        if ($payroll && $payroll->status === 'locked') {
            $timeline->push([
                'action' => 'Payroll Locked',
                'description' => 'Payroll confirmed and locked by Supervisor',
                'user' => 'Payroll Supervisor',
                'date' => $payroll->updated_at,
                'status' => 'completed',
                'icon' => 'fa-lock',
            ]);
        }

        return view('resorts.payroll.run.activity-log', compact('page_title', 'payroll_id', 'payroll', 'timeline'));
    }

    public function getNotes($payroll_id)
    {
        $resortId = $this->resort->resort_id;

        // resort_id scoped so a payroll_id from another resort can't be
        // used to pull that resort's attendance notes here.
        if (!Payroll::where('id', $payroll_id)->where('resort_id', $resortId)->exists()) {
            return response()->json(['success' => false, 'data' => []]);
        }

        $notes = DB::table('payroll_time_and_attandance')
            ->where('payroll_id', $payroll_id)
            ->whereNotNull('notes')
            ->get(['employee_id', 'notes']);

        // Attach Employee Names
        $notes->transform(function ($note) use ($resortId) {
            $employee = Employee::with('resortAdmin')->where('id', $note->employee_id)->where('resort_id', $resortId)->first();
            $note->employee_name = $employee ? $employee->resortAdmin->first_name . " " . $employee->resortAdmin->last_name : "Unknown";
            return $note;
        });
    
        return response()->json([
            'success' => true,
            'data' => $notes
        ]);
    }

    public function downloadPayroll(Request $request, $payroll_id)
    {
        try {
            $payroll = Payroll::with([
                'employees.employee.resortAdmin',
                'employees.employee.department',
                'employees.employee.position',
                'timeAndAttendances',
                'serviceCharges',
                'deductions',
                'reviews',
                'reviews.allowances' // Ensure this relationship is defined in your Payroll model
            ])->where('resort_id', $this->resort->resort_id)->findOrFail($payroll_id);

            // Initialize query for employees
            $employees = $payroll->employees;

            // Apply filters if they exist
            if ($request->filled('searchTerm') || $request->filled('department') || 
                $request->filled('position') || ($request->filled('start_date') && $request->filled('end_date'))) {
                
                // Get filtered data using existing getPayrollData method
                $filteredData = $this->getPayrollData($request, $payroll_id)->getData();
                
                // Extract employee IDs from filtered data
                $filteredEmployeeIds = collect($filteredData->data)->pluck('employee_id')->toArray();
                
                // Filter the employees collection
                $employees = $employees->filter(function($employee) use ($filteredEmployeeIds) {
                    return in_array($employee->employee_id, $filteredEmployeeIds);
                });
            }

            // Create new Spreadsheet
            $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            
            // Set headers
            $headers = [
                'Employee ID',
                'Emp ID',
                'Name',
                'Department',
                'Position',
                'Hire Date',
                'No. of Days',
                'Total OT Amount',
                'Service Charge',
                'Basic Pay',
                'Earned Salary',
            ];

            // Add allowance headers
            $allowanceColumns = collect($payroll->reviews)
            ->flatMap(function ($review) {
                return $review->allowances->pluck('allowance_type');
            })
            ->unique()
            ->values()
            ->toArray();

            $headers = array_merge($headers, $allowanceColumns, ['Total Allowances','Total Earnings','Deduction','Net Pay']);

            // Write headers and style them
            foreach ($headers as $index => $header) {
                $column = chr(65 + $index);
                $sheet->setCellValue($column . '1', $header);
                $sheet->getStyle($column . '1')->getFont()->setBold(true);
                $sheet->getStyle($column . '1')->getFill()
                    ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                    ->getStartColor()->setRGB('E0E0E0');
            }

            // Write data
            $row = 2;
            foreach ($employees as $employee) {
                $emp_detail = Employee::with(['resortAdmin', 'department', 'position'])
                    ->where('id', $employee->employee_id)
                    ->first();

                if (!$emp_detail || !$emp_detail->resortAdmin) {
                    continue;
                }

                $col = 'A';
                // Employee ID
                $sheet->setCellValue($col++ . $row, $employee->employee_id);
                // Emp_ID
                $sheet->setCellValue($col++ . $row, $emp_detail->Emp_id);
                // Name
                $sheet->setCellValue($col++ . $row, $emp_detail->resortAdmin->first_name . ' ' . $emp_detail->resortAdmin->last_name);
                // Department
                $sheet->setCellValue($col++ . $row, optional($emp_detail->department)->name ?? 'N/A');
                // Position
                $sheet->setCellValue($col++ . $row, optional($emp_detail->position)->position_title ?? 'N/A');
                // Hire Date
                $sheet->setCellValue($col++ . $row, $emp_detail->joining_date ? \Carbon\Carbon::parse($emp_detail->joining_date)->format('d M Y') : 'N/A');
                // Present Days
                $sheet->setCellValue($col++ . $row, optional($payroll->timeAndAttendances->where('employee_id', $emp_detail->id)->first())->present_days ?? 0);
                // Total OT Pay
                $earnings_overtime = optional($payroll->reviews->where('employee_id', $emp_detail->id)->first())->earnings_overtime ?? 0;
                $sheet->setCellValue($col++ . $row, $earnings_overtime);
                
                // Service Days
                $service_charge = optional($payroll->reviews->where('employee_id', $emp_detail->id)->first())->service_charge ?? 0;
                $sheet->setCellValue($col++ . $row, $service_charge);                
                // Basic Pay
                $earnings_basic = optional($payroll->reviews->where('employee_id', $emp_detail->id)->first())->earnings_basic ?? 0;
                $sheet->setCellValue($col++ . $row, $earnings_basic);

                 // Earned Salary
                $earnings_salary = optional($payroll->reviews->where('employee_id', $emp_detail->id)->first())->earned_salary ?? 0;
                $sheet->setCellValue($col++ . $row, $earnings_salary);
                                
               foreach ($allowanceColumns as $allowance) {
                    $review = $payroll->reviews->where('employee_id', $emp_detail->id)->first();
                    $allowanceAmount = 0;
                    if ($review && $review->allowances) {
                        $allowanceAmount = optional($review->allowances->firstWhere('allowance_type', $allowance))->amount ?? 0;
                    }
                    $sheet->setCellValue($col++ . $row, $allowanceAmount);
                }
                // Total Allowance
                $earnings_allowance = optional($payroll->reviews->where('employee_id', $emp_detail->id)->first())->earnings_allowance ?? 0;
                $sheet->setCellValue($col++ . $row, $earnings_allowance);

                // Total Earnings
                $total_earnings = optional($payroll->reviews->where('employee_id', $emp_detail->id)->first())->total_earnings ?? 0;
                $sheet->setCellValue($col++ . $row, $total_earnings);

                 // Total Deductions
                $total_deductions = optional($payroll->reviews->where('employee_id', $emp_detail->id)->first())->total_deductions ?? 0;
                $sheet->setCellValue($col++ . $row, $total_deductions);
                
                // net_salary
                $net_salary = optional($payroll->reviews->where('employee_id', $emp_detail->id)->first())->net_salary ?? 0;
                $sheet->setCellValue($col++ . $row, $net_salary);          
                
                $row++;
            }

            // Format numbers in currency columns
            $lastRow = $row - 1;
            foreach (range('H', $col) as $column) { // Starting from Basic Pay column
                $sheet->getStyle($column . '2:' . $column . $lastRow)
                    ->getNumberFormat()
                    ->setFormatCode('#,##0.00');
            }

            // Auto-size columns
            foreach (range('A', $col) as $columnID) {
                $sheet->getColumnDimension($columnID)->setAutoSize(true);
            }

            // Create Excel file
            $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
            $fileName = 'Payroll_Report_' . date('Y-m-d') . '.xlsx';
            
            // Save to temp file and return as download
            $temp_file = tempnam(sys_get_temp_dir(), $fileName);
            $writer->save($temp_file);
            
            return response()->download($temp_file, $fileName, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend(true);

        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function fetchAdvanceRecovery(Request $request)
    {
        $startDate = $request->start_date;
        $endDate = $request->end_date;
        $currency = $request->input('currency', 'Dollar'); // Default currency is USD
        $conversionRate = floatval($request->input('conversionRate', 1)); // Default 1 (no conversion)
        $salary_currency = "Dollar";

        // payroll_recovery_schedule has no resort_id column of its own —
        // sanitize the posted employee_ids down to ones that actually
        // belong to this resort before summing loan-recovery amounts for
        // them, otherwise another resort's outstanding advance/loan
        // balances would be exposed here.
        $employeeIds = Employee::where('resort_id', $this->resort->resort_id)
            ->whereIn('id', $request->employee_ids)
            ->pluck('id')
            ->all();

        // Answer in USD (computePayroll and the screen convert from USD). Each instalment is in its advance's own
        // currency (QA C2: a 1,000 MVR instalment was deducted as USD 1,000). Only fully approved advances
        // (QA H11, rule 2) and every Pending instalment due by the period end, so a missed month is collected by
        // the next run (QA M1, rule 3) — finalizeAndLockPayroll closes out the same rows.
        $fx = (float) (ResortSiteSettings::where('resort_id', $this->resort->resort_id)->value('DollertoMVR') ?? 0) ?: 15.42;
        $recoveryData = Common::recoverableInstalments($employeeIds, Carbon::parse($endDate)->toDateString())
            ->groupBy('employee_id')
            ->map(function ($group) use ($fx) {
                // amount IS the installment, interest already inside it (paymentRescheduleStore:
                // interest_amount = installment − principal). Adding interest_amount again
                // recovered the interest twice.
                // Not rounded here: an MVR run converts back (× rate) and must land on the instalment exactly.
                return $group->sum(fn ($item) => $item->currency === 'MVR' ? (float) $item->amount / $fx : (float) $item->amount);
            });

        return response()->json(['success' => true,'data' => $recoveryData]);
    }

    public function downloadBankAndCashSheets(Request $request, $payroll_id)
    {
        try {
            $payroll = Payroll::with([
                'employees.employee.resortAdmin',
                'employees.employee.department',
                'employees.employee.position',
                'employees.employee.bankDetails', // required
                'reviews.allowances'
            ])->where('resort_id', $this->resort->resort_id)->findOrFail($payroll_id);

            // QA M10: money only goes out for a run every approver has signed (same rule as the BML/statutory files).
            if (!in_array($payroll->status, ['approved', 'locked'], true)) {
                return response()->json(['error' => 'Bank and cash sheets are only available once the payroll is approved and locked.'], 422);
            }

            $spreadsheet = new Spreadsheet();

            // Split employees by payment mode, but FIRST drop anyone
            // whose F&F settlement is finalized AND covers this payroll
            // period. Their final pay went through the F&F flow, not
            // payroll, so they must not appear on either the cash or
            // bank sheet (would otherwise be double-paid).
            $employees = $payroll->employees;
            $periodStart = optional($payroll->start_date)->format('Y-m-d') ?? $payroll->start_date;
            $periodEnd   = optional($payroll->end_date)->format('Y-m-d')   ?? $payroll->end_date;
            $settlementStates = \App\Helpers\Common::getFFSettlementStateMap(
                $employees->pluck('employee.id')->filter()->all(),
                (string) $periodStart,
                (string) $periodEnd
            );
            $employees = $employees->reject(function ($emp) use ($settlementStates) {
                $state = $settlementStates[optional($emp->employee)->id ?? 0] ?? null;
                // Drop both "settled in this period" and "settled before" —
                // either way they don't belong on the sheet.
                return $state !== null;
            });

            $cashEmployees = $employees->filter(fn($emp) => $emp->employee->payment_mode === 'Cash');
            $bankEmployees = $employees->filter(fn($emp) => $emp->employee->payment_mode === 'Bank');

            // Add cash sheet
            $this->addCashSheet($spreadsheet, $cashEmployees, $payroll);

            // QA C3: each bank-paid employee goes on ONE sheet — the currency of their bank account (their salary
            // currency when they hold both). Was: everyone on both sheets at full net pay, so paid twice. With no
            // account at all they go on their salary-currency sheet, flagged, instead of "N/A".
            // ponytail: whole net pay to one account; a USD/MVR payout split (QA N1) needs its own settings first.
            $sheetCurrency = function ($emp) {
                $accounts = collect($emp->bankDetails ?? [])->pluck('currency')->map(fn ($c) => strtoupper((string) $c))->filter();
                $salary = strtoupper((string) ($emp->basic_salary_currency ?: 'USD')) === 'MVR' ? 'MVR' : 'USD';
                return $accounts->contains($salary) ? $salary : ($accounts->first(fn ($c) => in_array($c, ['USD', 'MVR'], true)) ?? $salary);
            };
            $this->addBankSheet($spreadsheet, $bankEmployees->filter(fn ($e) => $sheetCurrency($e->employee) === 'MVR'), $payroll, 'Bank Sheet - MVR', 'MVR');
            $this->addBankSheet($spreadsheet, $bankEmployees->filter(fn ($e) => $sheetCurrency($e->employee) === 'USD'), $payroll, 'Bank Sheet - USD', 'USD');

            $writer = new Xlsx($spreadsheet);
            $fileName = 'Payroll_Sheets_' . now()->format('Y_m_d') . '.xlsx';
            $temp_file = tempnam(sys_get_temp_dir(), $fileName);
            $writer->save($temp_file);

            return response()->download($temp_file, $fileName)->deleteFileAfterSend(true);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    private function addCashSheet($spreadsheet, $employees, $payroll)
    {
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Cash Sheet');

        // Title Row
        $sheet->mergeCells('A1:F1')->setCellValue('A1', 'Cash Sheet - ' . Carbon::parse($payroll->start_date)->format('F Y'));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16);
        $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Header Row
        $headers = ['No', 'Emp ID', 'Name', 'Position', 'Net Pay', 'Signature'];
        foreach ($headers as $i => $header) {
            $col = chr(65 + $i); // A, B, C...
            $sheet->setCellValue($col . '2', $header);
            $sheet->getStyle($col . '2')->getFont()->setBold(true);
            $sheet->getStyle($col . '2')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E0E0E0');
        }

        $row = 3;
        foreach ($employees as $index => $employee) {
            $emp = $employee->employee;
            $review = $payroll->reviews->where('employee_id', $emp->id)->first();

            // dd($review);
            $sheet->setCellValue("A$row", $index + 1);
            $sheet->setCellValue("B$row", $emp->Emp_id);
            $sheet->setCellValue("C$row", $emp->resortAdmin->first_name . ' ' . $emp->resortAdmin->last_name);
            $sheet->setCellValue("D$row", optional($emp->position)->position_title ?? '');
            $sheet->setCellValue("E$row", $review->net_salary ?? 0);
            $sheet->setCellValue("F$row", '');
            $row++;
        }

        // Currency format
        $sheet->getStyle("E3:E" . ($row - 1))
            ->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_00);

        // Autosize
        foreach (range('A', 'F') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
    }

    private function addBankSheet($spreadsheet, $employees, $payroll, $sheetName, $currency = 'USD')
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle($sheetName);

        // Header row
        $headers = ['SL.NO', 'ACCOUNT NUMBER', 'ACCOUNT NAME', 'AMOUNT (' . $currency . ')'];
        foreach ($headers as $i => $header) {
            $col = chr(65 + $i);
            $sheet->setCellValue($col . '1', $header);
            $sheet->getStyle($col . '1')->getFont()->setBold(true);
            $sheet->getStyle($col . '1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E0E0E0');
        }

        $row = 2;
        $total = 0;
        $employeeCount = 0;
        $commissionPerEmployee = ($currency === 'USD') ? 5.00 : 77.10; // $5 USD or MVR equivalent

        foreach ($employees as $index => $employee) {
            $emp = $employee->employee;
            $review = $payroll->reviews->where('employee_id', $emp->id)->first();
            if (!$review) continue;

            // Find account matching the specific currency only
            $bankAccount = collect($emp->bankDetails ?? [])->first(fn ($b) => strtoupper((string) $b->currency) === $currency);
            $accountNumber = $bankAccount?->account_no ?: 'MISSING - add a ' . $currency . ' bank account';

            // QA C3: net_salary is stored in the run's display currency (computePayroll), not always USD — convert
            // from that. Was: the USD sheet printed an MVR figure and the MVR sheet multiplied it by 15.42 again.
            $settings ??= ResortSiteSettings::where('resort_id', $this->resort->resort_id)->first();
            $runUnit = ($settings->currency ?? 'Dollar') === 'MVR' ? 'MVR' : 'USD';
            $rate = (float) ($settings->DollertoMVR ?? 0) ?: 15.42;
            $netSalary = (float) ($review->net_salary ?? 0);
            $amount = round($runUnit === $currency ? $netSalary : ($currency === 'MVR' ? $netSalary * $rate : $netSalary / $rate), 2);

            // Skip if amount is zero or less
            if ($amount <= 0) continue;

            $sheet->setCellValue("A$row", $row - 1);
            $sheet->setCellValue("B$row", $accountNumber);
            $sheet->setCellValue("C$row", $emp->resortAdmin->first_name . ' ' . $emp->resortAdmin->last_name);
            $sheet->setCellValue("D$row", $amount);

            $total += $amount;
            $employeeCount++;
            $row++;
        }

        // Totals
        $sheet->setCellValue("C$row", 'Total');
        $sheet->setCellValue("D$row", $total);
        $row++;

        $totalCommission = $commissionPerEmployee * $employeeCount;
        $sheet->setCellValue("C$row", 'Commission (' . $currency . ' ' . number_format($commissionPerEmployee, 2) . ' x ' . $employeeCount . ')');
        $sheet->setCellValue("D$row", $totalCommission);
        $row++;

        $grandTotal = $total + $totalCommission;
        $sheet->setCellValue("C$row", 'Grand Total');
        $sheet->setCellValue("D$row", $grandTotal);

        // Format amount cells
        $sheet->getStyle("D2:D$row")
            ->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_00);

        // Autosize columns
        foreach (range('A', 'D') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
    }

    public function exportReview($payrollId, $type)
    {
        $resortId = $this->resort->resort_id;
        $payroll = Payroll::where('id', $payrollId)->where('resort_id', $resortId)->firstOrFail();
        $symbol = Common::GetResortCurrencySymbol();

        $reviews = PayrollReview::where('payroll_id', $payrollId)->with('allowances')->get();
        $deductions = \App\Models\PayrollDeduction::where('payroll_id', $payrollId)->get()->keyBy('Emp_id');
        $timeAttendance = PayrollTimeAndAttendance::where('payroll_id', $payrollId)->get()->keyBy('Emp_id');
        $employees = Employee::whereIn('Emp_id', $reviews->pluck('Emp_id'))
            ->where('resort_id', $resortId)
            ->with(['resortAdmin', 'department', 'position'])
            ->get()->keyBy('Emp_id');

        // Get unique allowance types
        $allowanceTypes = $reviews->flatMap(function ($r) {
            return $r->allowances->pluck('allowance_type');
        })->unique()->values()->toArray();

        $periodStart = \Carbon\Carbon::parse($payroll->start_date);
        $periodEnd = \Carbon\Carbon::parse($payroll->end_date);
        $totalDays = (int) $periodStart->diffInDays($periodEnd, true) + 1;

        // Build complete data rows
        $rows = [];
        foreach ($reviews as $review) {
            $emp = $employees[$review->Emp_id] ?? null;
            $ded = $deductions[$review->Emp_id] ?? null;
            $ta = $timeAttendance[$review->Emp_id] ?? null;

            $present = $ta->present_days ?? 0;
            $absent = $ta->absent_days ?? 0;
            $dayOff = max(0, $totalDays - $present - $absent);
            $regOT = round($review->regularOTPay ?? 0, 2);
            $holOT = round($review->holidayOTPay ?? 0, 2);
            $totalOT = round($review->earnings_overtime ?? 0, 2);
            $fridayOT = round($totalOT - $regOT - $holOT, 2);

            $row = [
                'emp_id' => $review->Emp_id,
                'name' => $emp ? ($emp->resortAdmin->first_name . ' ' . $emp->resortAdmin->last_name) : '',
                'position' => $emp ? ($emp->position->position_title ?? '') : '',
                'present' => $present,
                'absent' => $absent,
                'day_off' => $dayOff,
                'leave_types' => $ta->leave_types ?? '-',
                'regular_ot' => $regOT,
                'friday_ot' => $fridayOT,
                'holiday_ot' => $holOT,
                'total_ot_pay' => $totalOT,
                'service_charge' => round($review->service_charge ?? 0, 2),
                'basic_earned' => round($review->earned_salary ?? 0, 2),
            ];

            // Add dynamic allowances
            foreach ($allowanceTypes as $aType) {
                $row['allowance_' . $aType] = round(optional($review->allowances->firstWhere('allowance_type', $aType))->amount ?? 0, 2);
            }

            $row['total_earnings'] = round($review->total_earnings ?? 0, 2);
            $row['attendance_ded'] = round($ded->attendance_deduction ?? 0, 2);
            $row['city_ledger'] = round($ded->city_ledger ?? 0, 2);
            $row['staff_shop'] = round($ded->staff_shop ?? 0, 2);
            $row['pension'] = round($ded->pension ?? 0, 2);
            $row['ewt'] = round($ded->ewt ?? 0, 2);
            $row['other_ded'] = round($ded->other ?? 0, 2);
            $row['total_deductions'] = round($review->total_deductions ?? 0, 2);
            $row['net_salary'] = round($review->net_salary ?? 0, 2);

            $rows[] = $row;
        }

        $filename = 'Payroll_Review_' . $payroll->start_date . '_to_' . $payroll->end_date . '.xlsx';
        return $this->exportReviewExcel($rows, $payroll, $symbol, $allowanceTypes, $filename);
    }

    private function exportReviewExcel($rows, $payroll, $symbol, $allowanceTypes, $filename)
    {
        return Excel::download(new class($rows, $symbol, $allowanceTypes, $payroll) implements \Maatwebsite\Excel\Concerns\WithMultipleSheets, \Maatwebsite\Excel\Concerns\Export, \Maatwebsite\Excel\Concerns\WithCustomValueBinder {
            use \App\Exports\Concerns\EscapesFormulas; // R11-D2: covers every sheet below
            private $rows;
            private $symbol;
            private $allowanceTypes;
            private $payroll;

            public function __construct($rows, $symbol, $allowanceTypes, $payroll) {
                $this->rows = $rows;
                $this->symbol = $symbol;
                $this->allowanceTypes = $allowanceTypes;
                $this->payroll = $payroll;
            }

            public function sheets(): array
            {
                $rows = $this->rows;
                $s = $this->symbol;
                $aTypes = $this->allowanceTypes;

                return [
                    'Time & Attendance' => new class($rows) implements \Maatwebsite\Excel\Concerns\FromArray, \Maatwebsite\Excel\Concerns\WithHeadings, \Maatwebsite\Excel\Concerns\WithTitle, \Maatwebsite\Excel\Concerns\WithStyles, \Maatwebsite\Excel\Concerns\ShouldAutoSize {
                        private $rows;
                        public function __construct($rows) { $this->rows = $rows; }
                        public function title(): string { return 'Time & Attendance'; }
                        public function headings(): array { return ['ID', 'Employee Name', 'Position', 'Present', 'Absent', 'Day Off', 'Other Leaves']; }
                        public function array(): array {
                            return array_map(fn($r) => [$r['emp_id'], $r['name'], $r['position'], $r['present'], $r['absent'], $r['day_off'], $r['leave_types']], $this->rows);
                        }
                        public function styles(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet): ?array { return [1 => ['font' => ['bold' => true]]]; }
                    },

                    'Overtime' => new class($rows, $s) implements \Maatwebsite\Excel\Concerns\FromArray, \Maatwebsite\Excel\Concerns\WithHeadings, \Maatwebsite\Excel\Concerns\WithTitle, \Maatwebsite\Excel\Concerns\WithStyles, \Maatwebsite\Excel\Concerns\ShouldAutoSize {
                        private $rows; private $s;
                        public function __construct($rows, $s) { $this->rows = $rows; $this->s = $s; }
                        public function title(): string { return 'Overtime'; }
                        public function headings(): array { return ['ID', 'Employee Name', 'Position', 'Regular OT', 'Friday OT', 'Holiday OT', 'Total OT Pay']; }
                        public function array(): array {
                            return array_map(fn($r) => [$r['emp_id'], $r['name'], $r['position'], $r['regular_ot'], $r['friday_ot'], $r['holiday_ot'], $r['total_ot_pay']], $this->rows);
                        }
                        public function styles(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet): ?array { return [1 => ['font' => ['bold' => true]]]; }
                    },

                    'Earnings' => new class($rows, $s, $aTypes) implements \Maatwebsite\Excel\Concerns\FromArray, \Maatwebsite\Excel\Concerns\WithHeadings, \Maatwebsite\Excel\Concerns\WithTitle, \Maatwebsite\Excel\Concerns\WithStyles, \Maatwebsite\Excel\Concerns\ShouldAutoSize {
                        private $rows; private $s; private $aTypes;
                        public function __construct($rows, $s, $aTypes) { $this->rows = $rows; $this->s = $s; $this->aTypes = $aTypes; }
                        public function title(): string { return 'Earnings'; }
                        public function headings(): array {
                            $h = ['ID', 'Employee Name', 'Position', 'Service Charge', 'Basic Earned'];
                            foreach ($this->aTypes as $a) { $h[] = $a; }
                            $h[] = 'Total Earnings';
                            return $h;
                        }
                        public function array(): array {
                            return array_map(function($r) {
                                $row = [$r['emp_id'], $r['name'], $r['position'], $r['service_charge'], $r['basic_earned']];
                                foreach ($this->aTypes as $a) { $row[] = $r['allowance_' . $a] ?? 0; }
                                $row[] = $r['total_earnings'];
                                return $row;
                            }, $this->rows);
                        }
                        public function styles(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet): ?array { return [1 => ['font' => ['bold' => true]]]; }
                    },

                    'Deductions' => new class($rows, $s) implements \Maatwebsite\Excel\Concerns\FromArray, \Maatwebsite\Excel\Concerns\WithHeadings, \Maatwebsite\Excel\Concerns\WithTitle, \Maatwebsite\Excel\Concerns\WithStyles, \Maatwebsite\Excel\Concerns\ShouldAutoSize {
                        private $rows; private $s;
                        public function __construct($rows, $s) { $this->rows = $rows; $this->s = $s; }
                        public function title(): string { return 'Deductions'; }
                        public function headings(): array { return ['ID', 'Employee Name', 'Position', 'Attendance', 'City Ledger', 'Staff Shop', 'Pension', 'EWT', 'Other', 'Total Deductions']; }
                        public function array(): array {
                            return array_map(fn($r) => [$r['emp_id'], $r['name'], $r['position'], $r['attendance_ded'], $r['city_ledger'], $r['staff_shop'], $r['pension'], $r['ewt'], $r['other_ded'], $r['total_deductions']], $this->rows);
                        }
                        public function styles(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet): ?array { return [1 => ['font' => ['bold' => true]]]; }
                    },

                    'Summary' => new class($rows, $s) implements \Maatwebsite\Excel\Concerns\FromArray, \Maatwebsite\Excel\Concerns\WithHeadings, \Maatwebsite\Excel\Concerns\WithTitle, \Maatwebsite\Excel\Concerns\WithStyles, \Maatwebsite\Excel\Concerns\ShouldAutoSize {
                        private $rows; private $s;
                        public function __construct($rows, $s) { $this->rows = $rows; $this->s = $s; }
                        public function title(): string { return 'Summary'; }
                        public function headings(): array { return ['ID', 'Employee Name', 'Position', 'Total Earnings', 'Total Deductions', 'Net Salary']; }
                        public function array(): array {
                            return array_map(fn($r) => [$r['emp_id'], $r['name'], $r['position'], $r['total_earnings'], $r['total_deductions'], $r['net_salary']], $this->rows);
                        }
                        public function styles(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet): ?array { return [1 => ['font' => ['bold' => true]]]; }
                    },
                ];
            }
        }, $filename);
    }
}
<?php
namespace App\Http\Controllers\Resorts\Payroll;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Support\Facades\Validator;
use App\Models\Employee;
use App\Models\Payroll;
use App\Models\PayrollEmployees;
use App\Models\ResortPosition;
use App\Models\ResortDepartment;
use App\Models\ServiceCharges;
use App\Models\EwtTaxBracket;
use App\Models\ResortSiteSettings;
use App\Helpers\Common;
use App\Services\Policy\PolicyResolver;
use Auth;
use Config;
use DB;
use Carbon\Carbon;

class DashboardController extends Controller
{
    public $resort;
    public function __construct()
    {
        // P-01: payroll dashboards/charts/drafts are HR/Finance only.
        $this->middleware('payroll.access');

        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;
    }
    public function HR_Dashobard()
    {
        $page_title ='Payroll Dashboard';
        $resort_id = $this->resort->resort_id;
        $currentMonth = now()->month;
        $payrollData = $this->buildPayrollComparison($currentMonth);
        $total_employees = Employee::where('resort_id',$resort_id)->where('status','active')->count();

        // Count employees actually paid (net_salary > 0) in the last completed/locked payroll
        $lastCompletedPayroll = Payroll::where('resort_id', $resort_id)
            // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
            ->where('payroll_category', 'Permanent')
            ->whereIn('status', ['locked', 'completed'])
            ->where('total_payroll', '>', 0)
            ->orderBy('end_date', 'desc')
            ->first();
        $total_paid_employees = 0;
        if ($lastCompletedPayroll) {
            $total_paid_employees = DB::table('payroll_reviews')
                ->where('payroll_id', $lastCompletedPayroll->id)
                ->where('net_salary', '>', 0)
                ->count();
        }

        $today = now();

        // Last Payroll = most recent payroll whose review rows have
        // been signed off. Aligned to the Liability Estimation
        // controller's status set (['approved','locked']) so both
        // pages reference the SAME population of committed payrolls
        // — previously the dashboard used ['completed','locked',
        // 'processed','paid'] (legacy terminology) and the two pages
        // disagreed on what counted as "real spend".
        $committedStatuses = ['approved', 'locked'];
        $lastPayroll = Payroll::where('resort_id', $resort_id)
            // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
            ->where('payroll_category', 'Permanent')
            ->where('end_date', '<', $today)
            ->whereIn('status', $committedStatuses)
            ->orderBy('end_date', 'desc')
            ->first();
        if (!$lastPayroll) {
            // Fallback: show most recent payroll regardless of status
            $lastPayroll = Payroll::where('resort_id', $resort_id)
                // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
                ->where('payroll_category', 'Permanent')
                ->where('end_date', '<', $today)
                ->orderBy('end_date', 'desc')
                ->first();
        }

        // total_payroll is `SUM(net_salary)` — what the resort actually
        // paid out in cheques for that cycle (after pension / EWT /
        // loan recovery, and INCLUDING the service-charge distribution
        // back to employees). That's the right "Last Payroll" figure
        // for a treasury-focused dashboard: cash that left the bank.
        // Do NOT override with a component sum — that would make the
        // dashboard show gross-without-SC, which is a different metric
        // (it lives on the Liability Reduction page instead). The two
        // numbers naturally differ; "alignment" was the wrong goal.
        //
        // Edge case: `total_payroll` is only written by
        // saveSummaryToPayroll() when status flips to 'locked'. For an
        // 'approved' payroll the column is still 0 → compute a fallback
        // from net_salary so the card isn't blank.
        if ($lastPayroll && (float) $lastPayroll->total_payroll <= 0) {
            $lastPayroll->total_payroll = (float) DB::table('payroll_reviews')
                ->where('payroll_id', $lastPayroll->id)
                ->sum('net_salary');
        }

        // Calculate upcoming cutoff period
        $cutoffPeriod = $this->resolveUpcomingCutoffPeriod($resort_id);
        $upcomingCutoffDate = $cutoffPeriod['end'];
        $upcomingPayroll = $cutoffPeriod['payroll'];

        // Estimate upcoming payroll only from employees who have attendance in the current cutoff period
        $upcomingEstimated = 0;
        $isEstimated = false;
        if (!$upcomingPayroll || $upcomingPayroll->total_payroll <= 0) {
            $isEstimated = true;
            $upcomingEstimated = $this->estimateUpcomingPayrollLive($resort_id, $cutoffPeriod['start'], $cutoffPeriod['end']);
        }

        // Only show drafts that have review data and no overlapping locked/completed payroll
        $draftPayrolls = Payroll::where('resort_id', $resort_id)
            // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
            ->where('payroll_category', 'Permanent')
            ->where('status', 'draft')
            ->whereHas('reviews')
            ->whereNotExists(function ($query) use ($resort_id) {
                $query->select(DB::raw(1))
                    ->from('payroll as locked_p')
                    ->where('locked_p.resort_id', $resort_id)
                    // WP9 — a locked Casual run must not block a Permanent draft.
                    ->where('locked_p.payroll_category', 'Permanent')
                    ->whereIn('locked_p.status', ['locked', 'completed', 'processed', 'paid'])
                    ->whereRaw('locked_p.start_date <= payroll.end_date')
                    ->whereRaw('locked_p.end_date >= payroll.start_date');
            })
            ->orderByDesc('created_at')
            ->limit(5)
            ->get()
            ->map(function($p) {
                $p->employee_count = \DB::table('payroll_employees')->where('payroll_id', $p->id)->count();
                return $p;
            });

        // Payrolls in approval process (pending_approval, approved, or draft with rejection history)
        $approvalPayrolls = Payroll::where('resort_id', $resort_id)
            // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
            ->where('payroll_category', 'Permanent')
            ->where(function($q) {
                $q->whereIn('status', ['pending_approval', 'approved'])
                  ->orWhere(function($q2) {
                      // Draft payrolls that have approval records (sent for approval before, possibly rejected)
                      $q2->where('status', 'draft')
                         ->whereHas('approvals');
                  });
            })
            ->orderByDesc('created_at')
            ->limit(5)
            ->get()
            ->map(function($p) {
                $p->employee_count = \DB::table('payroll_employees')->where('payroll_id', $p->id)->count();
                $p->approvals = \App\Models\PayrollApproval::where('payroll_id', $p->id)
                    ->orderBy('step_order')
                    ->get();
                $p->has_rejection = $p->approvals->where('status', 'rejected')->isNotEmpty();
                // If total_payroll is 0, calculate from reviews
                if ($p->total_payroll <= 0) {
                    $p->total_payroll = \DB::table('payroll_reviews')
                        ->where('payroll_id', $p->id)
                        ->sum('net_salary');
                }
                return $p;
            });

        // Locked (completed) payrolls
        $lockedPayrolls = Payroll::where('resort_id', $resort_id)
            // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
            ->where('payroll_category', 'Permanent')
            ->where('status', 'locked')
            ->orderByDesc('end_date')
            ->limit(5)
            ->get();

        // AI Insights (cached, 2-day refresh) — resort-wide.
        $payrollInsights = $this->getCachedPayrollInsights($resort_id);

        // Wave C: commentary on the current run (computed now; AI wording from the queued job once stored).
        $payrollCommentary = null;
        try {
            $commentaryRun = \App\Services\Payroll\PayrollCommentary::dashboardRun((int) $resort_id);
            $payrollCommentary = $commentaryRun ? \App\Services\Payroll\PayrollCommentary::forRun($commentaryRun) : null;
        } catch (\Throwable $e) {
            \Log::warning('Payroll commentary failed: ' . $e->getMessage());
        }

        return view('resorts.payroll.dashboard.dashboard', compact(
            'page_title', 'total_employees', 'total_paid_employees',
            'lastPayroll', 'upcomingPayroll', 'upcomingEstimated', 'isEstimated',
            'payrollData', 'upcomingCutoffDate', 'draftPayrolls', 'approvalPayrolls', 'lockedPayrolls',
            'payrollInsights', 'payrollCommentary'
        ));
    }

    /**
     * Resolves which cutoff period the "Upcoming Payroll" card is
     * currently describing — same logic HR_Dashobard() always used
     * inline, extracted so the breakdown/activity JSON endpoints below
     * describe the exact same period as the headline card, never a
     * different one.
     */
    /**
     * Same "Last Payroll" / "Upcoming Payroll (Estimated)" figures the
     * dashboard cards show (HR_Dashobard() lines ~39-106), exposed for
     * Wisdom AI (WisdomTools::getPayrollSummary) so the chatbot reports the
     * same numbers instead of reading an arbitrary stored Payroll row by id
     * — the previous approach could land on a draft/zero row.
     */
    public function getPayrollDashboardSummary(int $resortId): array
    {
        $today = now();
        $committedStatuses = ['approved', 'locked'];

        $lastPayroll = Payroll::where('resort_id', $resortId)
            // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
            ->where('payroll_category', 'Permanent')
            ->where('end_date', '<', $today)
            ->whereIn('status', $committedStatuses)
            ->orderBy('end_date', 'desc')
            ->first();
        if (!$lastPayroll) {
            $lastPayroll = Payroll::where('resort_id', $resortId)
                // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
                ->where('payroll_category', 'Permanent')
                ->where('end_date', '<', $today)
                ->orderBy('end_date', 'desc')
                ->first();
        }
        if ($lastPayroll && (float) $lastPayroll->total_payroll <= 0) {
            $lastPayroll->total_payroll = (float) DB::table('payroll_reviews')
                ->where('payroll_id', $lastPayroll->id)
                ->sum('net_salary');
        }

        $cutoffPeriod = $this->resolveUpcomingCutoffPeriod($resortId);
        $upcomingPayroll = $cutoffPeriod['payroll'];
        $isEstimated = !$upcomingPayroll || $upcomingPayroll->total_payroll <= 0;
        $upcomingAmount = $isEstimated
            ? $this->estimateUpcomingPayrollLive($resortId, $cutoffPeriod['start'], $cutoffPeriod['end'])
            : (float) $upcomingPayroll->total_payroll;

        return [
            'last_payroll' => $lastPayroll ? [
                'period_start'  => $lastPayroll->getRawOriginal('start_date'),
                'period_end'    => $lastPayroll->getRawOriginal('end_date'),
                'status'        => $lastPayroll->status,
                'total_payroll' => (float) $lastPayroll->total_payroll,
            ] : null,
            'upcoming_payroll' => [
                'period_start' => $cutoffPeriod['start']->format('Y-m-d'),
                'period_end'   => $cutoffPeriod['end']->format('Y-m-d'),
                'is_estimated' => $isEstimated,
                'total_payroll' => $upcomingAmount,
            ],
        ];
    }

    private function resolveUpcomingCutoffPeriod(int $resortId): array
    {
        $payrollConfig = \App\Models\PayrollConfig::where('resort_id', $resortId)->first();
        $cutoffDay = $payrollConfig->cutoff_day ?? 1;
        $cutoffPeriod = Common::getCurrentCutoffPeriod($cutoffDay);

        $payroll = Payroll::where('resort_id', $resortId)
            // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
            ->where('payroll_category', 'Permanent')
            ->where('start_date', $cutoffPeriod['start']->format('Y-m-d'))
            ->where('end_date', $cutoffPeriod['end']->format('Y-m-d'))
            ->first();

        if ($payroll && $payroll->status === 'locked') {
            $nextStart = $cutoffPeriod['end']->copy()->addDay();
            $nextEnd = $nextStart->copy()->addMonth()->subDay();
            $payroll = Payroll::where('resort_id', $resortId)
                // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
                ->where('payroll_category', 'Permanent')
                ->where('start_date', $nextStart->format('Y-m-d'))
                ->first();
            return ['start' => $nextStart, 'end' => $nextEnd, 'payroll' => $payroll];
        }

        return ['start' => $cutoffPeriod['start'], 'end' => $cutoffPeriod['end'], 'payroll' => $payroll];
    }

    /**
     * GET payroll/dashboard/estimate-breakdown — read-only JSON for the
     * "how is this calculated" modal. No writes, no changes to payroll
     * calc/run logic; purely reads and re-groups what
     * estimateUpcomingPayrollLive() already computes for the dashboard card.
     */
    public function estimateBreakdownJson(Request $request)
    {
        $resortId = $this->resort->resort_id;
        $period = $this->resolveUpcomingCutoffPeriod($resortId);

        if ($period['payroll'] && $period['payroll']->total_payroll > 0) {
            return response()->json(['is_estimated' => false, 'message' => 'This period is already finalized — figures are final, not estimated.']);
        }

        return response()->json(['is_estimated' => true] + $this->estimateBreakdown($resortId, $period['start'], $period['end']));
    }

    /**
     * GET payroll/dashboard/estimate-activity — read-only, paginated.
     * Same guardrails as estimateBreakdownJson(): no writes, no changes
     * to existing payroll logic.
     */
    public function estimateActivityJson(Request $request)
    {
        $resortId = $this->resort->resort_id;
        $period = $this->resolveUpcomingCutoffPeriod($resortId);

        $offset = max(0, (int) $request->query('offset', 0));
        $limit = min(50, max(1, (int) $request->query('limit', 25)));

        return response()->json($this->estimateTodayActivity($resortId, $period['start'], $period['end'], $offset, $limit));
    }

    /**
     * Live "upcoming payroll" projection for the current cutoff period —
     * a real forecast (day-accrued basic + prorated allowances + approved
     * OT, minus absence/third-party/pension/EWT deductions), not a flat
     * sum of monthly basic_salary + allowances regardless of days worked.
     * Mirrors the math in PayrollController::fetchTimeAttendance() /
     * calculatePensionAndEWT() but without that flow's hard validation
     * gates (pending-leave block, missing-OT-status block, etc.) — a
     * dashboard estimate must degrade gracefully, not 422 on incomplete
     * mid-cycle attendance. Returned in USD (view renders it via
     * Common::formatCurrency($upcomingEstimated, 'USD')).
     *
     * Thin wrapper around estimatePayrollLines() so the headline dashboard
     * figure and the "how is this calculated" breakdown modal can never
     * disagree — same per-employee computation, summed the same way
     * (each employee's net pre-rounded before summing, matching the
     * original inline accumulation exactly).
     */
    private function estimateUpcomingPayrollLive(int $resortId, $periodStart, $periodEnd): float
    {
        return round($this->estimatePayrollLines($resortId, $periodStart, $periodEnd)->sum('net'), 2);
    }

    /**
     * Core per-employee estimate computation, shared by the headline figure
     * (estimateUpcomingPayrollLive) and the breakdown modal endpoints. Same
     * formula as before the refactor — only the output shape changed, from
     * an accumulated float to one line-item array per employee.
     */
    private function estimatePayrollLines(int $resortId, $periodStart, $periodEnd): \Illuminate\Support\Collection
    {
        $settings = ResortSiteSettings::where('resort_id', $resortId)->first();
        // Derive MVR<->USD only from DollertoMVR — never multiply by a
        // stored inverse rate (see FX-rate developer reference).
        $rate = $settings && $settings->DollertoMVR ? (float) $settings->DollertoMVR : 15.42;

        $activeEmployeeIds = Employee::where('resort_id', $resortId)
            ->whereIn('status', ['Active', 'Probationary'])
            ->pluck('id');

        $employeesWithAttendance = DB::table('parent_attendaces')
            ->whereIn('Emp_id', $activeEmployeeIds)
            ->whereBetween('date', [$periodStart->format('Y-m-d'), $periodEnd->format('Y-m-d')])
            ->distinct('Emp_id')
            ->pluck('Emp_id');

        if ($employeesWithAttendance->isEmpty()) return collect();

        $totalDaysInPeriod = max(1, (int) $periodStart->diffInDays($periodEnd, true) + 1);

        $employees = Employee::with(['allowance', 'resortAdmin'])->whereIn('id', $employeesWithAttendance)->get()->keyBy('id');

        $attendanceByEmp = DB::table('parent_attendaces')
            ->whereIn('Emp_id', $employeesWithAttendance)
            ->whereBetween('date', [$periodStart->format('Y-m-d'), $periodEnd->format('Y-m-d')])
            ->get()
            ->groupBy('Emp_id');
        // Day-offs and no-shows live in the roster, not in attendance rows.
        $rosterContext = Common::payrollRosterContext($resortId, $employeesWithAttendance, $periodStart, $periodEnd, $attendanceByEmp->flatten()->pluck('id'));

        // Third-party / staff-shop outstanding (approved, not yet fully paid).
        // Shop QA C1: the purchase's own currency (snapshot at sale), not today's product row.
        $outstandingByEmp = DB::table('payments as pay')
            ->whereIn('pay.emp_id', $employeesWithAttendance)
            ->whereIn('pay.status', ['Consented', 'Partial Paid'])
            ->select('pay.emp_id', 'pay.price', 'pay.cash_paid', 'pay.payroll_deducted', 'pay.currency as currency_type')
            ->get()
            ->groupBy('emp_id');

        // Loan recovery the run will take: same rows as PayrollController::fetchAdvanceRecovery (fully approved
        // advances, every Pending instalment due by the period end), each converted from its advance's currency (USD).
        $loanDueByEmp = Common::recoverableInstalments($employeesWithAttendance->all(), $periodEnd->format('Y-m-d'))
            ->groupBy('employee_id')
            ->map(fn ($rows) => $rows->sum(fn ($r) => $r->currency === 'MVR' ? (float) $r->amount / $rate : (float) $r->amount));

        $lines = collect();

        foreach ($employeesWithAttendance as $empId) {
            $employee = $employees->get($empId);
            if (!$employee) continue;

            $records = $attendanceByEmp->get($empId, collect());

            $dayMarks = Common::payrollDayMarks($records->all(), $rosterContext, $empId);
            $dayOffCount = $dayMarks['day_off_dates']->count();
            // A half day pays 50% (founder, 2026-10-15) — same as the Permanent run.
            $presentCount = $records->whereIn('Status', ['Present', 'On-Time', 'Late', 'ShortLeave', 'FullDayLeave'])
                    ->unique(fn ($r) => Carbon::parse($r->date)->toDateString())->count()   // QA M5-C1: a date counts once
                + 0.5 * $records->where('Status', 'HalfDayLeave')->count();
            $absentRecords = $records->where('Status', 'Absent')->concat($dayMarks['no_shows']);
            $unpaidCount = $absentRecords->filter(fn($r) => stripos($r->note ?? '', 'Unpaid Leave') !== false)->count();
            $absentCount = $absentRecords->count() - $unpaidCount;

            $basicUSD = (float) $employee->basic_salary;
            if (($employee->basic_salary_currency ?? 'USD') === 'MVR') {
                $basicUSD = $basicUSD / $rate;
            }

            $perDay = $basicUSD / $totalDaysInPeriod;
            $earnedSalary = round($perDay * ($presentCount + $dayOffCount), 2);
            $absentDeduction = 0; // absent days are already left out of earned salary — deducting them again doubled the loss

            // Approved OT only — same 1.25x/1.5x rates as the real payroll run.
            $perHour = $basicUSD / $totalDaysInPeriod / PolicyResolver::get('payroll.ot_hours_per_day', $employee);
            $regularOT = $fridayOT = $holidayOT = 0.0;
            $otHoursTotal = 0.0;
            $fridayPremium = $holidayPremium = 0.0;
            // Same rules as the run (QA C5/H1/H2): grid / exempt-rank overtime, +0.5x on a worked Friday or holiday shift.
            $entitlement = Common::payrollOtEntitlement($employee);
            foreach ($records as $rec) {
                $premiumDay = Common::payrollPremiumDay($resortId, $rec->date);
                $recordedOt = 0.0;
                if (!empty($rec->OverTime) && !in_array($rec->OverTime, ['0', '0:0', '0:00', '00:00', '00:00:00', '-', ''], true)) {
                    $otParts = explode(':', $rec->OverTime);
                    $recordedOt = (int) ($otParts[0] ?? 0) + ((int) ($otParts[1] ?? 0) / 60);
                }
                if ($premiumDay && $entitlement['premium_day'] && in_array($rec->Status, ['Present', 'On-Time', 'Late'], true)
                    && !empty($rec->DayWiseTotalHours) && !in_array($rec->DayWiseTotalHours, ['0', '0:0', '0:00', '00:00'], true)) {
                    [$dh, $dm] = array_pad(explode(':', (string) $rec->DayWiseTotalHours), 2, 0);
                    $shiftHours = min(max(0, (int) $dh + (int) $dm / 60 - $recordedOt), ($rosterContext['shift_minutes'][$rec->Shift_id ?? null] ?? 480) / 60);
                    if ($premiumDay === 'friday') {
                        $fridayPremium += $shiftHours;
                    } else {
                        $holidayPremium += $shiftHours;
                    }
                }
                if ($recordedOt <= 0 || !$entitlement['overtime'] || strtolower(trim($rec->OTStatus ?? '')) !== 'approved'
                    || in_array($rec->Status, Common::ATTENDANCE_NOT_WORKED, true)) continue;   // QA M5-C2
                $hours = $recordedOt;
                $otHoursTotal += $hours;
                if ($premiumDay === 'friday' && $entitlement['premium_rates']) {
                    $fridayOT += $hours;
                } elseif (($premiumDay === 'holiday' && $entitlement['premium_rates']) || $rec->Status === 'DayOff') {
                    $holidayOT += $hours;
                } else {
                    $regularOT += $hours;
                }
            }
            // Same OT rule as the run: payroll.ot_pay_formula (F2) when set, else hourly × multiplier × hours.
            $otVars = ['basic' => $basicUSD, 'days_in_period' => $totalDaysInPeriod, 'hours_per_day' => PolicyResolver::get('payroll.ot_hours_per_day', $employee)];
            $mNormal = PolicyResolver::get('payroll.ot_multiplier_normal', $employee);
            $mFriday = PolicyResolver::get('payroll.ot_multiplier_friday', $employee);
            $mHoliday = PolicyResolver::get('payroll.ot_multiplier_holiday', $employee);
            $otPay = round((Common::otPayFormula($employee, $perHour, $regularOT, $mNormal, $otVars) ?? $perHour * $mNormal * $regularOT)
                + (Common::otPayFormula($employee, $perHour, $fridayOT, $mFriday, $otVars) ?? $perHour * $mFriday * $fridayOT)
                + (Common::otPayFormula($employee, $perHour, $holidayOT, $mHoliday, $otVars) ?? $perHour * $mHoliday * $holidayOT)
                + $perHour * (max(0, $mFriday - 1) * $fridayPremium + max(0, $mHoliday - 1) * $holidayPremium), 2);

            // Allowances prorated by elapsed payable days (Daily Allowance = Monthly / Total Days).
            $totalAllowance = 0.0;
            foreach ($employee->allowance as $allowance) {
                $amt = (float) $allowance->amount;
                if (($allowance->amount_unit ?? 'USD') === 'MVR') {
                    $amt /= $rate;
                }
                $totalAllowance += ($amt / $totalDaysInPeriod) * ($presentCount + $dayOffCount);
            }
            $totalAllowance = round($totalAllowance, 2);

            $totalEarnings = round($earnedSalary + $totalAllowance + $otPay, 2);

            // Pension — Maldivian employees only, 7% of earned (prorated) salary.
            $isMaldivian = Common::isLocal($employee);
            $pension = $isMaldivian ? round(Common::pensionFormula($employee, $earnedSalary, (float) $basicUSD)
                ?? $earnedSalary * (PolicyResolver::get('payroll.pension_employee_rate', $employee) / 100), 2) : 0.0;

            // EWT — bracket table (ewt_tax_brackets) is MVR-denominated.
            $totalEarningsMVR = $totalEarnings * $rate;
            $pensionMVR = $pension * $rate;
            $taxableIncomeMVR = max($totalEarningsMVR - $pensionMVR, 0);
            $ewt = round(Common::calculateEWT($taxableIncomeMVR, (int) $employee->resort_id) / $rate, 2);

            $thirdParty = 0.0;
            foreach ($outstandingByEmp->get($empId, collect()) as $p) {
                $outstanding = (float) $p->price - (float) $p->cash_paid - (float) $p->payroll_deducted;
                if ($outstanding <= 0) continue;
                if (($p->currency_type ?? 'USD') === 'MVR') {
                    $outstanding /= $rate;
                }
                $thirdParty += $outstanding;
            }

            $loanDue = (float) ($loanDueByEmp[$empId] ?? 0);

            // Rule 4 (QA H10), as the run: loan first, then shop, are cut so net pay never goes below zero.
            $room = max(0, $totalEarnings - $absentDeduction - $pension - $ewt);
            $loanDue = min($loanDue, max(0, $room - $thirdParty));
            $thirdParty = min($thirdParty, $room);

            $totalDeductions = round($absentDeduction + $thirdParty + $pension + $ewt + $loanDue, 2);

            $name = trim(($employee->resortAdmin->first_name ?? '') . ' ' . ($employee->resortAdmin->last_name ?? '')) ?: ('Employee #' . $empId);

            $lines->push([
                'employee_id'       => $empId,
                'name'              => $name,
                'gender'            => $employee->resortAdmin->gender ?? null,
                'admin_id'          => $employee->Admin_Parent_id,
                'department'        => optional($employee->department)->name,
                'earned_salary'     => $earnedSalary,
                'absent_deduction'  => $absentDeduction,
                'ot_pay'            => $otPay,
                'ot_hours'          => round($otHoursTotal, 2),
                'allowance'         => $totalAllowance,
                'pension'           => $pension,
                'ewt'               => $ewt,
                'third_party'       => round($thirdParty, 2),
                'loan_due'          => round($loanDue, 2),
                'gross'             => $totalEarnings,
                'deductions_total'  => $totalDeductions,
                'net'               => round($totalEarnings - $totalDeductions, 2),
            ]);
        }

        return $lines;
    }

    /**
     * Grouped, employee-level breakdown of the live estimate for the
     * "how is this calculated" modal. Read-only — built entirely from
     * estimatePayrollLines(), the same computation behind the dashboard
     * headline figure, so the two can never disagree.
     *
     * "As of yesterday" is computed live (period end = yesterday instead
     * of today), not read from a stored snapshot — no new write path.
     */
    public function estimateBreakdown(int $resortId, $periodStart, $periodEnd): array
    {
        $today = Carbon::today();
        $lines = $this->estimatePayrollLines($resortId, $periodStart, $periodEnd);

        $yesterday = $today->copy()->subDay();
        $asOfYesterday = null;
        $asOfYesterdayDate = null;
        if ($yesterday->gte($periodStart)) {
            $yesterdayEnd = $yesterday->lt($periodEnd) ? $yesterday : $periodEnd;
            $asOfYesterday = round($this->estimatePayrollLines($resortId, $periodStart, $yesterdayEnd)->sum('net'), 2);
            $asOfYesterdayDate = $yesterday->format('Y-m-d');
        }

        // context: what to show under an employee's name in the expanded
        // detail. Pension shows the % basis (matches how the real payroll
        // run explains it); OT shows hours; everything else shows department.
        $photos = Common::getResortUserPicturesBatch($lines->pluck('admin_id')->all());
        $group = function (string $label, string $field) use ($lines, $photos) {
            $matching = $lines->filter(fn($l) => $l[$field] > 0);
            return [
                'label'          => $label,
                'amount'         => round($matching->sum($field), 2),
                'employee_count' => $matching->count(),
                'employees'      => $matching->sortByDesc($field)->take(10)->map(function ($l) use ($field, $photos) {
                    $context = $l['department'];
                    if ($field === 'ot_pay') {
                        $context = $l['ot_hours'] . ' hrs';
                    } elseif ($field === 'pension') {
                        // Plain USD format, not Common::formatCurrency() — that
                        // reads the resort's configured display currency, but
                        // this whole modal is USD-only per spec.
                        $context = '7% of $' . number_format($l['earned_salary'], 0);
                    }
                    return [
                        'name'     => $l['name'],
                        'employee_id' => $l['employee_id'],
                        'gender'   => $l['gender'],
                        'photo'    => $photos[$l['admin_id']] ?? null,
                        'context'  => $context,
                        'amount'   => $l[$field],
                    ];
                })->values()->all(),
            ];
        };

        $totalDaysInPeriod = max(1, (int) $periodStart->diffInDays($periodEnd, true) + 1);
        $dayOfPeriod = min($totalDaysInPeriod, max(1, (int) $periodStart->diffInDays($today, true) + 1));

        return [
            'period_start'        => $periodStart->format('Y-m-d'),
            'period_end'          => $periodEnd->format('Y-m-d'),
            'period_label'        => $periodStart->format('j M') . ' – ' . $periodEnd->format('j M Y'),
            'day_of_period'       => $dayOfPeriod,
            'total_days'          => $totalDaysInPeriod,
            'gross'               => round($lines->sum('gross'), 2),
            'deductions_total'    => round($lines->sum('deductions_total'), 2),
            'net'                 => round($lines->sum('net'), 2),
            'as_of_today'         => round($lines->sum('net'), 2),
            'as_of_yesterday'     => $asOfYesterday,
            'as_of_yesterday_date'=> $asOfYesterdayDate,
            'earnings' => [
                $group('Basic Salary', 'earned_salary'),
                $group('Overtime', 'ot_pay'),
                $group('Allowances', 'allowance'),
            ],
            'deductions' => [
                $group('Pension (MPS)', 'pension'),
                $group('Withholding Tax (EWT)', 'ewt'),
                // Split from what used to be one merged "Staff Shop & Loan
                // Repayments" line — that line silently only summed
                // third_party and never included loan_due at all, so loan
                // installments were deducted from the net total but never
                // shown in any breakdown line. Splitting them out fixes
                // that gap and matches the reference design's separate
                // "Salary Advances / Loans" category.
                $group('Salary Advances / Loans', 'loan_due'),
                $group('Staff Shop Purchases', 'third_party'),
                $group('Fines / Unpaid Leave', 'absent_deduction'),
            ],
        ];
    }

    /**
     * Paginated, most-recent-first feed of today's attendance-driven pay
     * events for the breakdown modal's "Today's Activity" tab. Kept
     * separate from estimatePayrollLines() (which sums a whole period)
     * because this needs per-day, per-record entries, not per-employee
     * totals — but reuses the identical per-day/per-hour rate math so the
     * dollar amounts here are consistent with the period breakdown.
     */
    public function estimateTodayActivity(int $resortId, $periodStart, $periodEnd, int $offset = 0, int $limit = 25): array
    {
        $today = Carbon::today();
        $settings = ResortSiteSettings::where('resort_id', $resortId)->first();
        $rate = $settings && $settings->DollertoMVR ? (float) $settings->DollertoMVR : 15.42;
        $totalDaysInPeriod = max(1, (int) $periodStart->diffInDays($periodEnd, true) + 1);

        $todayRecords = DB::table('parent_attendaces')
            ->whereIn('Emp_id', Employee::where('resort_id', $resortId)->whereIn('status', ['Active', 'Probationary'])->pluck('id'))
            ->where('date', $today->format('Y-m-d'))
            ->orderByDesc('updated_at')
            ->get();

        if ($todayRecords->isEmpty()) {
            return ['date' => $today->format('Y-m-d'), 'total' => 0, 'offset' => $offset, 'limit' => $limit, 'rows' => []];
        }

        $empIds = $todayRecords->pluck('Emp_id')->unique();
        $employees = Employee::with(['department', 'resortAdmin'])->whereIn('id', $empIds)->get()->keyBy('id');
        $photos = Common::getResortUserPicturesBatch($employees->pluck('Admin_Parent_id')->all());

        $rows = collect();
        foreach ($todayRecords as $rec) {
            $employee = $employees->get($rec->Emp_id);
            if (!$employee) continue;

            $name = trim(($employee->resortAdmin->first_name ?? '') . ' ' . ($employee->resortAdmin->last_name ?? '')) ?: ('Employee #' . $rec->Emp_id);

            $basicUSD = (float) $employee->basic_salary;
            if (($employee->basic_salary_currency ?? 'USD') === 'MVR') $basicUSD /= $rate;
            $perDay = $basicUSD / $totalDaysInPeriod;

            $time = $rec->updated_at ? Carbon::parse($rec->updated_at)->format('h:i A') : null;
            $base = ['employee_id' => $rec->Emp_id, 'name' => $name, 'gender' => $employee->resortAdmin->gender ?? null, 'photo' => $photos[$employee->Admin_Parent_id] ?? null, 'department' => optional($employee->department)->name, 'time' => $time];

            if ($rec->Status === 'HalfDayLeave') {
                $rows->push($base + ['status' => 'Half Day', 'note' => "half a day's salary", 'amount' => round($perDay / 2, 2), 'type' => 'earn']);
            } elseif (in_array($rec->Status, ['Present', 'On-Time', 'Late', 'ShortLeave', 'FullDayLeave'], true)) {
                $rows->push($base + ['status' => 'Present', 'note' => "1 day's salary", 'amount' => round($perDay, 2), 'type' => 'earn']);
            } elseif ($rec->Status === 'DayOff') {
                $rows->push($base + ['status' => 'Day Off', 'note' => 'paid, counted as worked', 'amount' => round($perDay, 2), 'type' => 'earn']);
            } elseif ($rec->Status === 'Absent') {
                $isUnpaid = stripos($rec->note ?? '', 'Unpaid Leave') !== false;
                $rows->push($base + ['status' => 'Absent', 'note' => $isUnpaid ? 'unpaid leave' : 'unscheduled absence', 'amount' => round(-$perDay, 2), 'type' => 'ded']);
            }

            if (!empty($rec->OverTime) && !in_array($rec->OverTime, ['0', '0:0', '0:00', '00:00', '00:00:00', '-', ''], true)
                && strtolower(trim($rec->OTStatus ?? '')) === 'approved'
                && !in_array($rec->Status, Common::ATTENDANCE_NOT_WORKED, true)   // QA M5-C2
                && ($entitlement = Common::payrollOtEntitlement($employee))['overtime']) {   // QA H1: grid / exempt ranks
                $otParts = explode(':', $rec->OverTime);
                $hours = (int) ($otParts[0] ?? 0) + ((int) ($otParts[1] ?? 0) / 60);
                $perHour = $perDay / PolicyResolver::get('payroll.ot_hours_per_day', $employee);
                $premiumDay = $entitlement['premium_rates'] ? Common::payrollPremiumDay((int) $employee->resort_id, $rec->date) : null;
                $multiplier = PolicyResolver::get(match (true) {
                    $premiumDay === 'friday' => 'payroll.ot_multiplier_friday',
                    $premiumDay === 'holiday' || $rec->Status === 'DayOff' => 'payroll.ot_multiplier_holiday',
                    default => 'payroll.ot_multiplier_normal',
                }, $employee);
                $rows->push($base + ['status' => 'OT', 'note' => round($hours, 2) . ' hrs approved overtime', 'amount' => round(Common::otPayFormula($employee, $perHour, $hours, $multiplier, ['basic' => $basicUSD, 'days_in_period' => $totalDaysInPeriod, 'hours_per_day' => PolicyResolver::get('payroll.ot_hours_per_day', $employee)]) ?? $perHour * $multiplier * $hours, 2), 'type' => 'earn']);
            }
        }

        return [
            'date'   => $today->format('Y-m-d'),
            'total'  => $rows->count(),
            'offset' => $offset,
            'limit'  => $limit,
            'rows'   => $rows->slice($offset, $limit)->values()->all(),
        ];
    }

    /**
     * Cached wrapper around buildPayrollInsights() with a manual 2-day refresh,
     * mirroring the leave dashboard. Cached per resort; the "Regenerate" button
     * loads ?regenerate_insights=1 and recomputes only once the 48h cooldown has
     * elapsed. Returned array carries a '_meta' key for the card header.
     */
    private function getCachedPayrollInsights($resortId): array
    {
        $cooldownHours = 48;
        $cacheKey = 'payroll_insights:' . $resortId;
        $now = \Carbon\Carbon::now();

        $cached = \Cache::get($cacheKey);
        $regenerate = request()->boolean('regenerate_insights');

        $stale = !is_array($cached) || empty($cached['generated_at']);
        if (!$stale) {
            $generatedAt = \Carbon\Carbon::parse($cached['generated_at']);
            if ($regenerate && (int) $generatedAt->diffInHours($now, true) >= $cooldownHours) {
                $stale = true;
            }
        }

        if ($stale) {
            $cached = [
                'insights'     => $this->buildPayrollInsights($resortId),
                'generated_at' => $now->toIso8601String(),
            ];
            \Cache::put($cacheKey, $cached, $now->copy()->addDays(30));
        }

        $generatedAt = \Carbon\Carbon::parse($cached['generated_at']);
        $insights = $cached['insights'];
        $insights = \App\Helpers\Common::applyDashboardAi($insights); // AI text stored by the queued job, if done
        $insights['_meta'] = [
            'generated_at'   => $generatedAt,
            'can_regenerate' => (int) $generatedAt->diffInHours($now, true) >= $cooldownHours,
            'next_available' => $generatedAt->copy()->addHours($cooldownHours),
        ];

        return $insights;
    }

    /**
     * Compute the four payroll AI-insight cards from the latest finalized
     * (locked/completed) payroll: cost trend (MoM), overtime hotspots, expat vs
     * local split, and top allowances. Each card is wrapped so one failing query
     * degrades just that card, not the whole set.
     */
    private function buildPayrollInsights($resortId): array
    {
        $sym = '$';
        try { $sym = Common::GetResortCurrencySymbol() ?: '$'; } catch (\Throwable $e) {}
        $money = function ($n) use ($sym) { return $sym . ' ' . number_format((float) $n, 0); };
        $monthNames = [1=>'Jan',2=>'Feb',3=>'Mar',4=>'Apr',5=>'May',6=>'Jun',7=>'Jul',8=>'Aug',9=>'Sep',10=>'Oct',11=>'Nov',12=>'Dec'];

        $insights = [
            'trend'     => ['title' => 'Payroll Cost Trend',        'body' => 'Not enough payroll history to compare months.'],
            'overtime'  => ['title' => 'Overtime Spend & Hotspots', 'body' => 'No finalized payroll yet to analyse.'],
            'expat'     => ['title' => 'Expat vs Local Cost',       'body' => 'No finalized payroll yet to analyse.'],
            'allowance' => ['title' => 'Allowance Spend',           'body' => 'No finalized payroll yet to analyse.'],
        ];

        $finalStatuses = ['locked', 'completed'];
        $now = \Carbon\Carbon::now();

        $latest = DB::table('payroll')->where('resort_id', $resortId)
            // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
            ->where('payroll_category', 'Permanent')
            ->whereIn('status', $finalStatuses)->orderByDesc('end_date')->first();

        if (!$latest) {
            return $insights;
        }

        $totalNet = (float) DB::table('payroll_reviews')->where('payroll_id', $latest->id)->sum('net_salary');
        $denom = $totalNet > 0 ? $totalNet : 1;
        $topOtDept = null;

        // Card: Overtime spend & hotspots
        try {
            $totalOT = (float) DB::table('payroll_reviews')->where('payroll_id', $latest->id)->sum('earnings_overtime');
            $otByDept = DB::table('payroll_reviews as pr')
                ->join('employees as e', 'e.id', '=', 'pr.employee_id')
                ->leftJoin('resort_departments as d', 'd.id', '=', 'e.Dept_id')
                ->where('pr.payroll_id', $latest->id)
                ->groupBy('d.id', 'd.name')
                ->select(DB::raw("COALESCE(d.name,'Unassigned') as dept"), DB::raw('SUM(pr.earnings_overtime) as ot'))
                ->havingRaw('SUM(pr.earnings_overtime) > 0')
                ->orderByDesc('ot')->get();
            $otPct = round($totalOT / $denom * 100, 1);
            if ($totalOT > 0 && $otByDept->isNotEmpty()) {
                $topOtDept = $otByDept->first();
                $share = (int) round($topOtDept->ot / max(1, $totalOT) * 100);
                $insights['overtime']['body'] = 'Overtime is ' . $money($totalOT) . " ({$otPct}% of payroll); {$topOtDept->dept} accounts for {$share}% of it.";
            } elseif ($totalOT > 0) {
                $insights['overtime']['body'] = 'Overtime is ' . $money($totalOT) . " ({$otPct}% of payroll).";
            } else {
                $insights['overtime']['body'] = 'No overtime in the latest payroll.';
            }
            $topEmps = DB::table('payroll_reviews as pr')
                ->join('employees as e', 'e.id', '=', 'pr.employee_id')
                ->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                ->leftJoin('resort_departments as d', 'd.id', '=', 'e.Dept_id')
                ->where('pr.payroll_id', $latest->id)
                ->where('pr.earnings_overtime', '>', 0)
                ->select(DB::raw("TRIM(CONCAT(COALESCE(ra.first_name,''),' ',COALESCE(ra.last_name,''))) as name"),
                         DB::raw("COALESCE(d.name,'—') as dept"), 'pr.earnings_overtime as ot')
                ->orderByDesc('pr.earnings_overtime')->limit(10)->get();
            $insights['overtime']['details'] = [
                'total'    => $totalOT,
                'by_dept'  => $otByDept->map(fn ($r) => ['dept' => $r->dept, 'ot' => (float) $r->ot])->all(),
                'top_emps' => $topEmps->map(fn ($r) => ['name' => trim((string) $r->name) ?: 'Employee', 'dept' => $r->dept, 'ot' => (float) $r->ot])->all(),
            ];
        } catch (\Throwable $e) { \Log::warning('Payroll insight overtime failed: ' . $e->getMessage()); }

        // Card: Expat vs local cost
        try {
            $natRows = DB::table('payroll_reviews as pr')
                ->join('employees as e', 'e.id', '=', 'pr.employee_id')
                ->where('pr.payroll_id', $latest->id)
                ->select(DB::raw("CASE WHEN e.residency_type='local' THEN 'local' ELSE 'expat' END as grp"),
                         DB::raw('SUM(pr.net_salary) as salary'), DB::raw('COUNT(*) as cnt'))
                ->groupBy('grp')->get()->keyBy('grp');
            $expatSalary = (float) (optional($natRows->get('expat'))->salary ?? 0);
            $localSalary = (float) (optional($natRows->get('local'))->salary ?? 0);
            $expatCnt = (int) (optional($natRows->get('expat'))->cnt ?? 0);
            $localCnt = (int) (optional($natRows->get('local'))->cnt ?? 0);
            $expatPct = round($expatSalary / $denom * 100, 1);
            $perHeadOp = 0.0;
            try { $perHeadOp = (float) Common::CheckemployeeBudgetCost('expat', $resortId, 0); } catch (\Throwable $e) {}
            $expatOp = $perHeadOp * $expatCnt;
            $body = 'Expat staff are ' . $expatPct . '% of payroll (' . $money($expatSalary) . ' of ' . $money($totalNet) . '), '
                . $expatCnt . ' of ' . ($expatCnt + $localCnt) . ' staff.';
            if ($expatOp > 0) {
                $body .= ' Work-permit/visa/insurance add ~' . $money($expatOp) . '/mo on top.';
            }
            $insights['expat']['body'] = $body;
            $insights['expat']['details'] = [
                'expat_salary' => $expatSalary, 'local_salary' => $localSalary,
                'expat_count' => $expatCnt, 'local_count' => $localCnt,
                'operational' => $expatOp, 'total' => $totalNet,
            ];
        } catch (\Throwable $e) { \Log::warning('Payroll insight expat failed: ' . $e->getMessage()); }

        // Card: Allowance spend (top types)
        try {
            $allowRows = DB::table('payroll_review_allowances as pra')
                ->join('payroll_reviews as pr', 'pr.id', '=', 'pra.payroll_review_id')
                ->where('pr.payroll_id', $latest->id)
                ->groupBy('pra.allowance_type')
                ->select('pra.allowance_type', DB::raw('SUM(pra.amount) as amt'))
                ->orderByDesc('amt')->get();
            $allowTotal = (float) $allowRows->sum('amt');
            if ($allowRows->isNotEmpty() && $allowTotal > 0) {
                $top3 = $allowRows->take(3)
                    ->map(fn ($r) => (($r->allowance_type ?: 'Other')) . ' (' . $money($r->amt) . ')')
                    ->implode(', ');
                $insights['allowance']['body'] = 'Top allowances: ' . $top3 . '. Total ' . $money($allowTotal) . '/mo.';
            } else {
                $insights['allowance']['body'] = 'No allowances paid in the latest payroll.';
            }
            $insights['allowance']['details'] = [
                'total' => $allowTotal,
                'types' => $allowRows->map(fn ($r) => [
                    'type'   => $r->allowance_type ?: 'Other',
                    'amount' => (float) $r->amt,
                    'pct'    => $allowTotal > 0 ? (int) round($r->amt / $allowTotal * 100) : 0,
                ])->all(),
            ];
        } catch (\Throwable $e) { \Log::warning('Payroll insight allowance failed: ' . $e->getMessage()); }

        // Card: Payroll cost trend (month-over-month)
        try {
            $monthly = DB::table('payroll as p')
                ->join('payroll_reviews as pr', 'pr.payroll_id', '=', 'p.id')
                ->where('p.resort_id', $resortId)
                // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
                ->where('p.payroll_category', 'Permanent')
                ->whereIn('p.status', $finalStatuses)
                ->whereYear('p.end_date', $now->year)
                ->groupBy(DB::raw('MONTH(p.end_date)'))
                ->select(DB::raw('MONTH(p.end_date) as m'), DB::raw('SUM(pr.net_salary) as total'))
                ->orderBy('m')->pluck('total', 'm');
            if ($monthly->isNotEmpty()) {
                $keys = array_map('intval', $monthly->keys()->all());
                $lastM = max($keys);
                $lastTotal = (float) $monthly[$lastM];
                $prevTotal = null;
                foreach (array_reverse($keys) as $mm) {
                    if ($mm < $lastM) { $prevTotal = (float) $monthly[$mm]; break; }
                }
                $lastName = $monthNames[$lastM] ?? $lastM;
                if ($prevTotal !== null && $prevTotal > 0) {
                    $chg = round(($lastTotal - $prevTotal) / $prevTotal * 100, 1);
                    $dir = $chg >= 0 ? '+' : '';
                    $driver = $topOtDept ? " — driven mainly by {$topOtDept->dept} overtime" : '';
                    $insights['trend']['body'] = 'Payroll is ' . $money($lastTotal) . " in {$lastName}, {$dir}{$chg}% vs the previous month{$driver}.";
                } else {
                    $insights['trend']['body'] = 'Payroll is ' . $money($lastTotal) . " in {$lastName}.";
                }
                $deptTotals = DB::table('payroll_reviews as pr')
                    ->join('employees as e', 'e.id', '=', 'pr.employee_id')
                    ->leftJoin('resort_departments as d', 'd.id', '=', 'e.Dept_id')
                    ->where('pr.payroll_id', $latest->id)
                    ->groupBy('d.id', 'd.name')
                    ->select(DB::raw("COALESCE(d.name,'Unassigned') as dept"), DB::raw('SUM(pr.net_salary) as total'))
                    ->orderByDesc('total')->get();
                $insights['trend']['details'] = [
                    'months'      => $monthly->mapWithKeys(fn ($v, $k) => [(int) $k => (float) $v])->all(),
                    'month_names' => $monthNames,
                    'by_dept'     => $deptTotals->map(fn ($r) => ['dept' => $r->dept, 'total' => (float) $r->total])->all(),
                ];
            }
        } catch (\Throwable $e) { \Log::warning('Payroll insight trend failed: ' . $e->getMessage()); }

        // Layer the FastAPI LLM on top of the deterministic numbers: richer
        // body + a recommendation per card. Numbers stay authoritative; if the
        // AI service is unreachable the computed one-liners are kept as-is.
        $insights = Common::enrichDashboardInsights(
            $insights, 'payroll', ['trend', 'overtime', 'expat', 'allowance']
        );

        return $insights;
    }

    public function draftsList()
    {
        $page_title = 'Draft Payrolls';
        $resort_id = $this->resort->resort_id;
        $drafts = Payroll::where('resort_id', $resort_id)
            // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
            ->where('payroll_category', 'Permanent')
            ->where('status', 'draft')
            ->whereHas('reviews')
            ->whereNotExists(function ($query) use ($resort_id) {
                $query->select(DB::raw(1))
                    ->from('payroll as locked_p')
                    ->where('locked_p.resort_id', $resort_id)
                    // WP9 — a locked Casual run must not block a Permanent draft.
                    ->where('locked_p.payroll_category', 'Permanent')
                    ->whereIn('locked_p.status', ['locked', 'completed', 'processed', 'paid'])
                    ->whereRaw('locked_p.start_date <= payroll.end_date')
                    ->whereRaw('locked_p.end_date >= payroll.start_date');
            })
            ->orderByDesc('created_at')
            ->paginate(20)
            ->through(function($p) {
                $p->employee_count = \DB::table('payroll_employees')->where('payroll_id', $p->id)->count();
                return $p;
            });

        return view('resorts.payroll.dashboard.drafts', compact('page_title', 'drafts'));
    }

    public function getServiceCharges(Request $request)
    {
        $currentYear = $request->YearWiseServichCharges;
        $resort_id = $this->resort->resort_id;
        $serviceCharges = ServiceCharges::select(
            DB::raw('MONTHNAME(CONCAT(year, "-", month, "-01")) as label'),
            'service_charge'
        )
        ->where('resort_id', $resort_id)
        ->where('year',$currentYear)
        ->orderBy('year', 'asc')
        ->orderBy('month', 'asc')
        ->get();
        $total = $serviceCharges->sum('service_charge');
        $serviceCharges = $serviceCharges->map(function ($item) use ($total) {
            $item->percentage = $total > 0 ? round(($item->service_charge / $total) * 100, 2) : 0;
            return $item;
        });
        return response()->json([
            'data' => $serviceCharges,
            'total' => number_format($total, 2), // Send total
        ]);
    }
    public function viewPayrollData(Request $request)
    {
        // dd($request->all());
        $page_title = 'View payroll';
        $resort_id = $this->resort->resort_id;
        $positions = ResortPosition::where('status', 'active')->where('resort_id', $resort_id)->get();
        $departments = ResortDepartment::where('status', 'active')->where('resort_id', $resort_id)->get();
        
        // Get selected month and year from request or use current month/year
        $month = $request->query('month', now()->month);
        $year = $request->query('year', now()->year);
        $payroll_id = 0;

        // Find payroll matching this month/year (by start_date or end_date)
        // Prioritize locked payrolls
        $payroll = Payroll::where('resort_id', $resort_id)
            // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
            ->where('payroll_category', 'Permanent')
            ->where(function($q) use ($month, $year) {
                $q->where(function($q2) use ($month, $year) {
                    $q2->whereMonth('end_date', $month)->whereYear('end_date', $year);
                })->orWhere(function($q2) use ($month, $year) {
                    $q2->whereMonth('start_date', $month)->whereYear('start_date', $year);
                });
            })
            ->with(['employees', 'timeAndAttendances', 'serviceCharges', 'deductions', 'reviews'])
            ->orderByRaw("FIELD(status, 'locked', 'completed', 'approved', 'pending_approval', 'draft')")
            ->first();

        $start_date = $payroll ? $payroll->start_date : \Carbon\Carbon::create($year, $month, 1)->format('Y-m-d');
        $end_date = $payroll ? $payroll->end_date : \Carbon\Carbon::create($year, $month, 1)->endOfMonth()->format('Y-m-d');

        // If no payroll found, return a view with an empty dataset
        if (!$payroll) {
            return view('resorts.payroll.run.payroll', compact(
                'page_title', 'positions', 'departments', 'payroll', 'resort_id', 'month', 'year', 'start_date', 'end_date','payroll_id'
            ))->with('error', 'No payroll data found for the selected period.');
        }

        $payroll_id = $payroll->id;
        // dd($payroll);
        // Fetch related data
       
        // dd($departments);

        return view('resorts.payroll.run.payroll', compact(
            'page_title', 'positions', 'departments', 'payroll', 'resort_id', 'month', 'year', 'payroll_id', 'start_date', 'end_date'
        ));
    }

    public function getPayrollExpenses(Request $request)
    {
        $year = $request->input('year', date('Y'));
        $resort_id = $this->resort->resort_id;

        // Only use locked payrolls for accurate data, group by end_date month
        $payrollData = DB::table('payroll')
            ->select(
                DB::raw("MONTH(end_date) as month_num"),
                DB::raw("SUM(total_payroll) as payroll_cost")
            )
            ->where('resort_id', $resort_id)
            // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
            ->where('payroll_category', 'Permanent')
            ->whereIn('status', ['locked', 'approved'])
            ->whereYear('end_date', $year)
            ->groupBy('month_num')
            ->get();

        // Use actual OT pay from payroll_reviews instead of recalculating from hours × salary
        $otData = DB::table('payroll as p')
            ->join('payroll_reviews as pr', 'p.id', '=', 'pr.payroll_id')
            ->where('p.resort_id', $resort_id)
            // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
            ->where('p.payroll_category', 'Permanent')
            ->whereIn('p.status', ['locked', 'approved'])
            ->whereYear('p.end_date', $year)
            ->select(
                DB::raw("MONTH(p.end_date) as month_num"),
                DB::raw("SUM(pr.earnings_overtime) as ot_cost")
            )
            ->groupBy('month_num')
            ->get();

        // Get service charge data from locked payrolls only
        $serviceChargeData = DB::table('payroll_service_charges')
            ->join('payroll', 'payroll.id', '=', 'payroll_service_charges.payroll_id')
            ->select(
                DB::raw("MONTH(payroll.end_date) as month_num"),
                DB::raw("SUM(payroll_service_charges.service_charge_amount) as service_charge")
            )
            ->where('payroll.resort_id', $resort_id)
            // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
            ->where('payroll.payroll_category', 'Permanent')
            ->whereIn('payroll.status', ['locked', 'approved'])
            ->whereYear('payroll.end_date', $year)
            ->groupBy('month_num')
            ->get();

        // Generate labels (Months)
        $months = [
            'January', 'February', 'March', 'April', 'May', 'June',
            'July', 'August', 'September', 'October', 'November', 'December'
        ];

        // Initialize arrays
        $payrollCost = array_fill(0, 12, 0);
        $otCost = array_fill(0, 12, 0);
        $serviceCharge = array_fill(0, 12, 0);

        // Map database results to correct month index (month_num is 1-based)
        foreach ($payrollData as $row) {
            $payrollCost[$row->month_num - 1] = $row->payroll_cost;
        }

        foreach ($otData as $row) {
            $otCost[$row->month_num - 1] = $row->ot_cost;
        }

        foreach ($serviceChargeData as $row) {
            $serviceCharge[$row->month_num - 1] = $row->service_charge;
        }

        return response()->json([
            'success' => true,
            'labels' => array_map(fn($m) => substr($m, 0, 3) . " " . substr($year, -2), $months),
            'data' => [
                'payrollCost' => $payrollCost,
                'otCost' => $otCost,
                'serviceCharge' => $serviceCharge
            ]
        ]);
    }

    public function getPayrollComparison(Request $request)
    {
        $selectedMonth = $request->input('month', now()->month);
        $payrollData = $this->buildPayrollComparison($selectedMonth);
        $html = view('resorts.renderfiles.payroll_comparison_card', compact('payrollData', 'selectedMonth'))->render();

        return response()->json(['html' => $html]);
    }

    private function buildPayrollComparison($selectedMonth = null)
    {
        $selectedMonth = $selectedMonth ?? now()->month;
        $currentYear = now()->year;
        $previousYear = $currentYear - 1;
        $twoYearsAgo = $currentYear - 2;
        $resort_id = $this->resort->resort_id;

        $months = [
            ['year' => $currentYear, 'month' => $selectedMonth],
            ['year' => $previousYear, 'month' => $selectedMonth],
            ['year' => $twoYearsAgo, 'month' => $selectedMonth]
        ];

        $data = [];

        foreach ($months as $m) {
            $monthName = date("F Y", strtotime("{$m['year']}-{$m['month']}-01"));

            $result = DB::table('payroll as p')
                ->join('payroll_reviews as pr', 'p.id', '=', 'pr.payroll_id')
                ->where('p.resort_id', $resort_id)
                // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
                ->where('p.payroll_category', 'Permanent')
                ->where('p.status', 'locked')
                ->where(function($q) use ($m) {
                    $q->where(function($q2) use ($m) {
                        $q2->whereYear('p.start_date', $m['year'])->whereMonth('p.start_date', $m['month']);
                    })->orWhere(function($q2) use ($m) {
                        $q2->whereYear('p.end_date', $m['year'])->whereMonth('p.end_date', $m['month']);
                    });
                })
                ->selectRaw("
                    SUM(pr.earned_salary) as total_basic_salary,
                    SUM(pr.service_charge) as service_charge,
                    SUM(pr.regularOTPay) as total_regular_ot_cost,
                    SUM(pr.holidayOTPay) as total_holiday_ot_cost
                ")
                ->first();

            $basicSalary = $result->total_basic_salary ?? 0;
            $serviceCharge = $result->service_charge ?? 0;
            $regularOT = $result->total_regular_ot_cost ?? 0;
            $holidayOT = $result->total_holiday_ot_cost ?? 0;
            $total = $basicSalary + $serviceCharge + $regularOT + $holidayOT;

            $data[$monthName] = [
                'basicSalary' => [
                    'amount' => $basicSalary,
                    'percentage' => $total > 0 ? round(($basicSalary / $total) * 100) : 0
                ],
                'serviceCharge' => [
                    'amount' => $serviceCharge,
                    'percentage' => $total > 0 ? round(($serviceCharge / $total) * 100) : 0
                ],
                'normalOT' => [
                    'amount' => $regularOT,
                    'percentage' => $total > 0 ? round(($regularOT / $total) * 100) : 0
                ],
                'holidayOT' => [
                    'amount' => $holidayOT,
                    'percentage' => $total > 0 ? round(($holidayOT / $total) * 100) : 0
                ],
                'total' => $total
            ];
        }
        return $data;
    }


    public function getPayrollDistribution()
    {
        $resort_id = $this->resort->resort_id;

        // Get the latest locked payroll only
        $latestLocked = Payroll::where('resort_id', $resort_id)
            // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
            ->where('payroll_category', 'Permanent')
            ->where('status', 'locked')
            ->orderByDesc('end_date')
            ->first();

        $payments = (object) ['total_cash_pay' => 0, 'total_bank_pay' => 0];

        if ($latestLocked) {
            // Fetch total net pay for employees grouped by payment method (Cash vs Bank)
            $payments = DB::table('payroll_employees as pe')
                ->join('payroll_reviews as pr', function ($join) {
                    $join->on('pe.employee_id', '=', 'pr.employee_id')
                         ->on('pe.payroll_id', '=', 'pr.payroll_id');
                })
                ->where('pe.payroll_id', $latestLocked->id)
                ->selectRaw("
                    SUM(CASE WHEN pe.paymentMethod = 'Cash' THEN pr.net_salary ELSE 0 END) as total_cash_pay,
                    SUM(CASE WHEN pe.paymentMethod = 'Bank' THEN pr.net_salary ELSE 0 END) as total_bank_pay
                ")
                ->first();
        }

        return response()->json([
            'cashPayments' => $payments->total_cash_pay ?? 0,
            'bankTransfers' => $payments->total_bank_pay ?? 0
        ]);
    }

    public function getDepartmentDistribution()
    {
        $resort_id = $this->resort->resort_id;

        // Fetch department-wise payroll distribution from the latest locked payroll only
        $latestLocked = Payroll::where('resort_id', $resort_id)
            // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
            ->where('payroll_category', 'Permanent')
            ->where('status', 'locked')
            ->orderByDesc('end_date')
            ->first();

        $departments = collect();
        if ($latestLocked) {
            $departments = Payroll::join('payroll_employees as pe', 'payroll.id', '=', 'pe.payroll_id')
                ->join('payroll_reviews as pr', function ($join) {
                    $join->on('pr.employee_id', '=', 'pe.employee_id')
                         ->on('pr.payroll_id', '=', 'pe.payroll_id');
                })
                ->join('employees as e', 'e.id', '=', 'pe.employee_id')
                ->join('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
                ->where('payroll.id', $latestLocked->id)
                // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
                ->where('payroll.payroll_category', 'Permanent')
                ->selectRaw('rd.name as department, SUM(pr.net_salary) as total')
                ->groupBy('e.Dept_id', 'rd.name')
                ->get();
        }

        // Generate unique colors dynamically for each department
        $departmentColors = [];
        foreach ($departments as $index => $dept) {
            $hue = ($index * 137.5) % 360;
            $departmentColors[$dept->department] = "hsl($hue, 70%, 60%)";
        }

        // Format data for the chart
        $data = $departments->map(function ($item) use ($departmentColors) {
            return [
                'what' => $item->department,
                'value' => $item->total,
                'color' => $departmentColors[$item->department] ?? '#999999',
            ];
        });

        return response()->json(['data' => $data]);
    }

    public function getMonthlyPensionData(Request $request)
    {
        $currentYear = $request->YearWisePensionData;
        // dd($currentYear);
        // Fetch pension deductions grouped by month
        $resort_id = $this->resort->resort_id;
        $pensionData = Payroll::join('payroll_employees as pe', 'payroll.id', '=', 'pe.payroll_id')
            ->join('payroll_deductions as pd', function ($join) {
                $join->on('pd.employee_id', '=', 'pe.employee_id')
                     ->on('pd.payroll_id', '=', 'pe.payroll_id');
            })
            ->where('payroll.resort_id', $resort_id)
            // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
            ->where('payroll.payroll_category', 'Permanent')
            ->selectRaw("DATE_FORMAT(payroll.start_date, '%b %Y') as month,
                        SUM(pd.pension) as employee,
                        SUM(pd.pension) as employer")
            ->whereYear('payroll.start_date', $currentYear) // Filter by year
            ->groupBy('month')
            ->orderByRaw("STR_TO_DATE(month, '%b %Y')")
            ->get();

        return response()->json($pensionData);
    }

    public function getOtTrendData(Request $request)
    {
        $year = $request->input('year', now()->year); // Default to current year

        $resort_id = $this->resort->resort_id;
        $otData = DB::table('payroll_time_and_attandance')
            ->join('payroll', 'payroll_time_and_attandance.payroll_id', '=', 'payroll.id')
            ->where('payroll.resort_id', $resort_id)
            // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
            ->where('payroll.payroll_category', 'Permanent')
            ->where('payroll.status', 'locked')
            ->whereYear('payroll.start_date', $year)
            ->selectRaw("MONTH(payroll.start_date) as month_num, SUM(total_ot) as total_ot")
            ->groupBy('month_num')
            ->get()
            ->keyBy('month_num');

        // Build full 12-month data starting from 0
        $labels = [];
        $data = [];
        for ($m = 1; $m <= 12; $m++) {
            $labels[] = \Carbon\Carbon::create($year, $m, 1)->format('M');
            $data[] = isset($otData[$m]) ? round(floatval($otData[$m]->total_ot), 1) : 0;
        }

        return response()->json([
            'labels' => $labels,
            'data' => $data
        ]);
    }

   public function getTaxBracketDistribution(Request $request)
    {
        $year = $request->input('year', now()->year);

        // Get resort settings for conversion
        $resortId = $this->resort->resort_id ?? null; // Optional if this is called from superadmin
        $settings = ResortSiteSettings::where('resort_id', $resortId)->first();
        
        if (!$settings || !isset($settings['DollertoMVR'])) {
            return response()->json([
                'labels' => [],
                'data' => [],
                'message' => 'Currency conversion settings not found.'
            ], 400);
        }

        $usdToMvr = floatval($settings['DollertoMVR']);

        // Load tax brackets (stored in MVR)
        $brackets = EwtTaxBracket::orderBy('min_salary')->get();

        // Prepare labels — brackets are always in MVR (Maldives tax law)
        $result = [];
        foreach ($brackets as $bracket) {
            $label = is_null($bracket->max_salary)
                ? "MVR " . number_format($bracket->min_salary, 0) . "+"
                : "MVR " . number_format($bracket->min_salary, 0) . " - " . number_format($bracket->max_salary, 0);

            $result[$label] = 0;
        }

        // Get all taxable incomes (in USD or whatever stored) and convert to MVR
        $records = DB::table('payroll as p')
            ->join('payroll_deductions as pd', 'pd.payroll_id', '=', 'p.id')
            ->join('payroll_reviews as pr', function ($join) {
                $join->on('pr.payroll_id', '=', 'p.id')
                     ->on('pr.employee_id', '=', 'pd.employee_id');
            })
            ->where('p.resort_id', $resortId)
            // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
            ->where('p.payroll_category', 'Permanent')
            ->where('p.status', 'locked')
            ->whereYear('p.start_date', $year)
            ->select('pd.ewt', 'p.fx_rate', 'p.fx_currency', DB::raw('(pr.total_earnings - pd.pension) as taxable_income'))
            ->get();

        foreach ($records as $rec) {
            $taxableMvr = floatval($rec->taxable_income) * ($rec->fx_currency === 'MVR' ? 1 : ($rec->fx_rate ?: $usdToMvr)); // at the run's own rate

            foreach ($brackets as $bracket) {
                $min = $bracket->min_salary;
                $max = is_null($bracket->max_salary) ? PHP_INT_MAX : $bracket->max_salary;

                if ($taxableMvr >= $min && $taxableMvr <= $max) {
                    $label = is_null($bracket->max_salary)
                        ? "MVR " . number_format($bracket->min_salary, 0) . "+"
                        : "MVR " . number_format($bracket->min_salary, 0) . " - " . number_format($bracket->max_salary, 0);

                    $result[$label] += floatval($rec->ewt);
                    break;
                }
            }
        }

        // Filter out zero brackets so chart only shows brackets with actual tax
        $filtered = array_filter($result, fn($v) => $v > 0);

        return response()->json([
            'labels' => array_keys($filtered),
            'data' => array_map(fn($v) => round($v, 2), array_values($filtered)),
        ]);
    }

    public function getBudgetComparison(Request $request)
    {
        $year = $request->input('year', now()->year);
        $resort_id = $this->resort->resort_id;

        $months = [
            1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
            5 => 'May', 6 => 'Jun', 7 => 'Jul', 8 => 'Aug',
            9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dec'
        ];

        $labels = [];
        $budgetedAmounts = [];
        $actualAmounts = [];

        foreach ($months as $monthNum => $monthName) {
            $labels[] = $monthName . ' ' . substr($year, -2);

            // Budgeted: employee budget configs + vacant budget configs for this month
            $employeeBudget = DB::table('resort_employee_budget_cost_configurations')
                ->where('resort_id', $resort_id)
                ->where('year', $year)
                ->where('month', $monthNum)
                ->sum('value');

            $vacantBudget = DB::table('resort_vacant_budget_cost_configurations')
                ->where('resort_id', $resort_id)
                ->where('year', $year)
                ->where('month', $monthNum)
                ->sum('value');

            $budgetedAmounts[] = round($employeeBudget + $vacantBudget, 2);

            // Actual: payroll total_payroll for this month
            $actualPayroll = DB::table('payroll')
                ->where('resort_id', $resort_id)
                // WP9 — dashboard is Permanent-only; a Casual run's rows must never blend in.
                ->where('payroll_category', 'Permanent')
                ->whereYear('start_date', $year)
                ->whereMonth('start_date', $monthNum)
                ->sum('total_payroll');

            $actualAmounts[] = round($actualPayroll, 2);
        }

        return response()->json([
            'labels' => $labels,
            'budgeted' => $budgetedAmounts,
            'actual' => $actualAmounts
        ]);
    }

}


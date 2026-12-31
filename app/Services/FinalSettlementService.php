<?php

namespace App\Services;

use App\Models\PayrollConfig;
use App\Models\ParentAttendace;
use App\Models\PublicHoliday;
use App\Models\EmployeeAllowance;
use App\Models\ResortSiteSettings;
use App\Models\PayrollRecoverySchedule;
use App\Models\Employee;
use App\Models\EmployeeLeave;
use App\Models\LeaveCategory;
use App\Helpers\Common;
use App\Services\Policy\PolicyResolver;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;

class FinalSettlementService
{
    public function calculateFinalMonthData(Employee $employee, $resortId)
    {
        // dd($resortId);
        if($employee->resignation){
             $lastDay = Carbon::parse($employee->resignation->last_working_day);
        }
        else {
            $lastDay = Carbon::now()->endOfMonth();
        }
        $cutoffDay = PayrollConfig::where('resort_id', $resortId)->value('cutoff_day') ?? 15;


        // The payroll period holding the last working day — same window the payroll run uses (cutoff+1 → cutoff).
        [$payrollStart, $payrollEnd] = Common::payrollPeriodContaining($lastDay, (int) $cutoffDay);
        $payment_mode = $employee->payment_mode;

        // ─────────────────────────────────────────────────────────────
        // Effective attendance window for a final settlement.
        //
        // Old logic queried attendance from $payrollStart..$lastDay and
        // used $totalDays = payrollEnd - payrollStart + 1 (always ~30).
        // Two problems for a leaving employee:
        //   1. attendance is looked up over a window that may include
        //      days BEFORE joining_date (junk for new hires) and AFTER
        //      last_working_day (employee wasn't working)
        //   2. $totalDays was the full payroll cycle, even though the
        //      employee was only supposed to work a slice of it — so
        //      `dailySalary = basicMVR / 30` for a 6-day stay produced
        //      a daily rate that's too small.
        //
        // Clamp the window to the employee's actual employment span
        // inside the payroll period. expectedWorkingDays is what HR
        // should compare $daysWorked to — gaps surface as warnings on
        // the UI so HR notices missing attendance before signing off.
        // ─────────────────────────────────────────────────────────────
        $joiningDate = $employee->joining_date ? Carbon::parse($employee->joining_date)->startOfDay() : null;
        $effectiveStart = ($joiningDate && $joiningDate->greaterThan($payrollStart))
            ? $joiningDate->copy()
            : $payrollStart->copy();
        $effectiveEnd = $lastDay->copy(); // already capped to last_working_day or end_of_month
        // Guard against inverted ranges (employee joined after payroll
        // window). 0 expected days → proratedBasic 0; warning will fire.
        $expectedWorkingDays = $effectiveStart->lessThanOrEqualTo($effectiveEnd)
            ? ((int) $effectiveEnd->diffInDays($effectiveStart, true) + 1)
            : 0;

        // parent_attendaces.Emp_id holds employees.id (not the Emp_id code).
        $attendance = ParentAttendace::where('Emp_id', $employee->id)
            ->whereBetween('date', [$effectiveStart, $effectiveEnd])
            ->get();

        // Paid days by the payroll run's own rules (PayrollController::fetchTimeAttendance): each present-type
        // row (Present / On-Time / Late / ShortLeave) earns its share of a shift (Common::payrollDayFraction),
        // a HalfDayLeave row half a day, day offs come from the roster too (Common::payrollDayMarks), and an
        // approved paid leave day is a full day whether or not an attendance row was written for it.
        // Was: only Status='Present' with a check-in, so Late / On-Time / half days and paid leave went unpaid.
        $ymd = fn ($d) => Carbon::parse($d)->format('Y-m-d');
        $rosterContext = Common::payrollRosterContext($resortId, [$employee->id], $effectiveStart->format('Y-m-d'),
            $effectiveEnd->format('Y-m-d'), $attendance->pluck('id'));
        $presentRows = $attendance->whereIn('Status', ['Present', 'On-Time', 'Late', 'ShortLeave', 'HalfDay']);
        $daysPresent = $presentRows->sum(fn ($r) => Common::payrollDayFraction($r, $rosterContext));
        $halfDayRows = $attendance->where('Status', 'HalfDayLeave');
        $dayOffDates = Common::payrollDayMarks($attendance->all(), $rosterContext, $employee->id)['day_off_dates'];
        $daysOff = $dayOffDates->count();

        $accounted = $presentRows->toBase()->merge($halfDayRows)->map(fn ($r) => $ymd($r->date))->merge($dayOffDates)->flip();
        $paidLeaveDates = [];
        $isPermanent = Common::manningCategory($employee->employment_type ?? '') === 'Permanent';
        $leaves = EmployeeLeave::where('emp_id', $employee->id)->where('status', 'Approved')
            ->where('from_date', '<=', $effectiveEnd->format('Y-m-d'))->where('to_date', '>=', $effectiveStart->format('Y-m-d'))->get();
        foreach ($leaves as $leave) {
            $paid = $isPermanent
                ? ((LeaveCategory::find($leave->leave_category_id)->is_paid ?? 'paid') === 'paid')
                : $leave->is_paid_override === 'paid';
            if (!$paid) continue;
            $from = Carbon::parse($leave->from_date)->max($effectiveStart);
            $to = Carbon::parse($leave->to_date)->min($effectiveEnd);
            for ($d = $from->copy()->startOfDay(); $d->lte($to); $d->addDay()) {
                if (!isset($accounted[$d->format('Y-m-d')])) $paidLeaveDates[$d->format('Y-m-d')] = true;
            }
        }
        $daysWorked = round($daysPresent + 0.5 * $halfDayRows->count() + count($paidLeaveDates) + $daysOff, 2);
        // totalDays remains the full payroll-cycle span — it's the
        // denominator MIRA/payroll uses to derive the daily rate from
        // the monthly basic. proratedBasic then = dailySalary * daysWorked
        // so an employee who actually worked 6 of the 30 cycle days gets
        // 6/30 of the monthly. expectedWorkingDays is reported alongside
        // so HR can spot "worked 0 of 6 expected" gaps.
        $totalDays = (int) $payrollEnd->diffInDays($payrollStart, true) + 1;

        $settings = ResortSiteSettings::where('resort_id', $resortId)->first();
        $conversionRate = $settings ? ($settings->DollertoMVR ?? 15.42) : 15.42;
        $currency = $employee->basic_salary_currency;

        $basic = floatval($employee->basic_salary);
        $basicMVR = ($currency === 'USD') ? $basic * $conversionRate : $basic;

        $dailySalary = round($basicMVR / $totalDays, 2);
        $leaveBalance = $this->getLeaveBalance($employee, $resortId);
       
        $leaveEncashment = round($leaveBalance['total_days'] * $dailySalary, 2);

        // Overtime the payroll run would pay: approved only (rejected minutes stay in OverTime with
        // OTStatus='Rejected'), split as the run splits it — Friday, holiday (public / organization holiday or a
        // day off) and normal. Friday hours are reported inside the holiday bucket at the Friday multiplier.
        $regularOT = $fridayOT = $holidayOT = 0;
        $orgHolidays = DB::table('resortholidays')->where('resort_id', $resortId)
            ->whereBetween('PublicHolidaydate', [$effectiveStart->format('Y-m-d'), $effectiveEnd->format('Y-m-d')])
            ->pluck('PublicHolidaydate')->map($ymd)->flip();
        foreach ($attendance as $record) {
            if (empty($record->OverTime) || !str_contains($record->OverTime, ':')
                || strtolower(trim((string) ($record->OTStatus ?? ''))) !== 'approved') {
                continue;
            }
            [$h, $m] = explode(':', $record->OverTime);
            $hours = (int)$h + ((int)$m / 60);
            $date = $ymd($record->date);
            if (Carbon::parse($date)->isFriday()) {
                $fridayOT += $hours;
            } elseif (isset(Common::publicHolidayDates()[$date]) || isset($orgHolidays[$date]) || $record->Status === 'DayOff') {
                $holidayOT += $hours;
            } else {
                $regularOT += $hours;
            }
        }

        $hourlyRate = $basicMVR / ($totalDays * PolicyResolver::get('payroll.ot_hours_per_day', $employee));
        $mNormal = PolicyResolver::get('payroll.ot_multiplier_normal', $employee);
        $mFriday = PolicyResolver::get('payroll.ot_multiplier_friday', $employee);
        $mHoliday = PolicyResolver::get('payroll.ot_multiplier_holiday', $employee);
        $otVars = ['basic' => $basicMVR, 'days_in_period' => $totalDays, 'hours_per_day' => PolicyResolver::get('payroll.ot_hours_per_day', $employee)];
        $regularOtAmount = round(Common::otPayFormula($employee, $hourlyRate, $regularOT, $mNormal, $otVars) ?? $regularOT * $hourlyRate * $mNormal, 2);
        $holidayOtAmount = round((Common::otPayFormula($employee, $hourlyRate, $holidayOT, $mHoliday, $otVars) ?? $holidayOT * $hourlyRate * $mHoliday)
            + (Common::otPayFormula($employee, $hourlyRate, $fridayOT, $mFriday, $otVars) ?? $fridayOT * $hourlyRate * $mFriday), 2);
        $holidayOT += $fridayOT;
        $totalOtAmount = $regularOtAmount + $holidayOtAmount;

        $allowances = EmployeeAllowance::with('allowanceName')
            ->where('employee_id', $employee->id)
            ->get();
        // dd($allowances);
        $allowanceDetails = [];
        $totalAllowance = 0;
        foreach ($allowances as $a) {
            $amount = floatval($a->amount);
            // BUG FIX: convert using the ALLOWANCE's own currency
            // (`amount_unit`), not the employee's basic-salary currency.
            // An employee whose basic is in MVR can still receive an
            // allowance recorded in USD (e.g. Service Charge top-up) and
            // vice-versa — the old code keyed off $employee->basic_salary_currency
            // and silently skipped conversion in that case.
            $allowanceCurrency = strtoupper((string) ($a->amount_unit ?? 'MVR'));
            $convertedAmount = ($allowanceCurrency === 'USD') ? $amount * $conversionRate : $amount;
            $totalAllowance += $convertedAmount;

            $allowanceDetails[] = [
                'id'   => $a->id,
                'name' => $a->allowanceName->particulars ?? 'N/A',
                'original_amount' => $amount,
                'converted_amount' => round($convertedAmount, 2),
                'unit' => $allowanceCurrency,
            ];
        }

        $ramadanBonus = 0;
        $nextMonth = Carbon::parse($payrollStart)->addMonthNoOverflow()->startOfMonth();
        $isNextMonthRamadan = Cache::remember(
            'is_ramadan_' . $nextMonth->format('Y_m'),
            now()->addDays(10),
            function () use ($nextMonth) {
                // Same guard as PayrollController's lookup: a slow / unreachable / odd answer means
                // "not Ramadan" instead of breaking the settlement page.
                try {
                    $response = Http::timeout(5)->get("https://api.aladhan.com/v1/gToH", ['date' => $nextMonth->format('d M Y')]);
                    return $response->successful() && (int) data_get($response->json(), 'data.hijri.month.number') === 9;
                } catch (\Throwable $e) {
                    \Log::warning('Ramadan lookup failed: ' . $e->getMessage());
                    return false;
                }
            }
        );

        if ($isNextMonthRamadan && $employee->resort?->benefitGrid) {
            $grid = $employee->resort->benefitGrid;
            $eligibility = $grid->ramadan_bonus_eligibility;
            $isLocal = Common::isLocal($employee);
            $eligible = match ($eligibility) {
                'all' => true,
                'all_muslim' => $employee->religion === 'Muslim',
                'local_muslim' => $employee->religion === 'Muslim' && $isLocal,
                'all_local' => $isLocal,
                default => false
            };
            if ($eligible && $grid->ramadan_bonus) {
                // Settlement works in MVR; the grid says which currency the bonus is in (MVR by default).
                $ramadanBonus = floatval($grid->ramadan_bonus) * (($grid->ramadan_bonus_currency ?? 'MVR') === 'USD' ? $conversionRate : 1);
            }
        }


        // Allowances prorate by worked days the same way basic salary does.
        // Per HR policy: allowances are monthly entitlements — if the
        // employee worked 12 of 27 days in the period, they receive
        // 12/27 of the monthly allowance, not the full amount. Both the
        // settlement total AND the per-row Allowance Breakdown reflect
        // the prorated amount so the two tables can't disagree.
        $allowanceProrateRatio    = $totalDays > 0 ? ($daysWorked / $totalDays) : 0;
        $totalAllowanceProrated   = round($totalAllowance * $allowanceProrateRatio, 2);
        // Stamp the prorated value back onto each per-row detail so the
        // Allowance Breakdown table renders the actual paid figure
        // (Language Allowance 50 USD × 0/27 = 0.00 USD instead of 50.00).
        foreach ($allowanceDetails as &$_row) {
            $_row['converted_amount'] = round($_row['converted_amount'] * $allowanceProrateRatio, 2);
            $_row['original_amount']  = round($_row['original_amount']  * $allowanceProrateRatio, 2);
        }
        unset($_row);

        $proratedBasic = round($dailySalary * $daysWorked, 2);

        // Pension (rule 12): Maldivians only, on the basic actually paid — the monthly run's rule
        // (PayrollController::pensionAndEwt). Was 7% of the full monthly basic for everyone, foreigners included.
        $isLocalEmployee = Common::isLocal($employee);
        $pension = $isLocalEmployee ? round(Common::pensionFormula($employee, $proratedBasic, $basicMVR)
            ?? $proratedBasic * (PolicyResolver::get('payroll.pension_employee_rate', $employee) / 100), 2) : 0.0;
        $employerPension = $isLocalEmployee
            ? round($proratedBasic * ((float) PolicyResolver::get('payroll.pension_employer_rate', $employee) / 100), 2) : 0.0;

        // EWT on what is actually paid (the pro-rated basic), not the full monthly basic.
        $taxableIncome = max(0, $proratedBasic + $totalOtAmount + $totalAllowanceProrated + $ramadanBonus - $pension);
        $earnedSalary = $proratedBasic + $totalOtAmount + $totalAllowanceProrated + $ramadanBonus + $leaveEncashment;

        // ─── Notice Period Charge ──────────────────────────────────
        // Pulled from the Notice Period module config
        // (`employee_notice_period.period` = required notice days, e.g.
        // 30). Charge applies when the employee gave less notice than
        // required — typically when they took immediate release.
        //
        //   served_days    = (last_working_day − resignation_date) + 1
        //   shortfall_days = max(0, required_days − served_days)
        //   charge_mvr     = shortfall_days × dailySalary
        //
        // Some resorts have multiple notice configs (one per
        // employment-type / rank). Pick the one whose immediate_release
        // flag matches what the employee actually requested; fall back
        // to the first row when no specific match exists. Zeroes out
        // gracefully when the module isn't configured for this resort.
        $noticeRequiredDays    = 0;
        $noticeServedDays      = 0;
        $noticeShortfallDays   = 0;
        $noticePeriodChargeMvr = 0.0;
        $noticeRuleTitle       = null;
        if ($employee->resignation) {
            $resignationDate = $employee->resignation->resignation_date
                ? Carbon::parse($employee->resignation->resignation_date)
                : null;
            $lastWorkingDay = $employee->resignation->last_working_day
                ? Carbon::parse($employee->resignation->last_working_day)
                : null;

            // Match the notice rule by employee GRADE (HOD / MGR / GM /
            // EXCOM / LINE WORKERS), not by the immediate_release flag.
            // The `immediate_release` column on the config marks which
            // grades are allowed to skip notice (e.g. LINE WORKERS); it
            // is NOT the rule selector. Earlier logic that picked by
            // immediate_release silently grabbed LINE WORKERS for every
            // immediate-release resignation, and LINE WORKERS often has
            // period=NULL → notice charge collapsed to 0 even for HODs
            // with a configured 45-day rule.
            $gradeTitle = config('settings.Position_Rank.' . (int) ($employee->rank ?? 0));
            $noticeRule = null;
            if ($gradeTitle) {
                $noticeRule = \App\Models\EmployeeNoticePeriod::where('resort_id', $resortId)
                    ->whereRaw('LOWER(TRIM(title)) = ?', [strtolower(trim((string) $gradeTitle))])
                    ->first();
            }
            // Fallback to the first rule that actually has a period
            // configured — avoids picking a NULL-period row that would
            // collapse the charge to 0 with no actionable error.
            if (!$noticeRule) {
                $noticeRule = \App\Models\EmployeeNoticePeriod::where('resort_id', $resortId)
                    ->whereNotNull('period')
                    ->where('period', '!=', '')
                    ->first();
            }

            if ($noticeRule && $resignationDate && $lastWorkingDay) {
                // `period` column is a string like "30" or "60". Cast
                // defensively so a stray non-numeric value still
                // produces 0 instead of crashing.
                $noticeRequiredDays  = (int) preg_replace('/\D+/', '', (string) $noticeRule->period);
                $noticeServedDays    = $lastWorkingDay->greaterThanOrEqualTo($resignationDate)
                    ? ((int) $lastWorkingDay->diffInDays($resignationDate, true) + 1)
                    : 0;
                $noticeShortfallDays = max(0, $noticeRequiredDays - $noticeServedDays);
                $noticePeriodChargeMvr = round($noticeShortfallDays * $dailySalary, 2);
                $noticeRuleTitle     = $noticeRule->title;
            }
        }

        // ─── Loan / Salary-advance outstanding recovery ────────────
        // The "LOAN OR ADVANCE PAYMENT?" field on the F&F page must
        // recover any unpaid installments from BOTH the Salary Advance
        // module AND the Loan module before the employee is settled.
        // Both modules share the same `payroll_advance` parent table
        // (discriminated by `request_type`) and `payroll_recovery_schedule`
        // installment rows (status='Pending' = still owed). Group the
        // outstanding installments by request_type so the UI can show
        // a breakdown (Loan: X, Salary Advance: Y → Total).
        //
        // Currency note: installment amounts are stored in the same
        // currency as the parent advance. Until we add a per-advance
        // currency column, we follow the same convention the old code
        // used — multiply by the FX rate when the employee's basic
        // salary is in USD.
        $recoveryRows = DB::table('payroll_recovery_schedule as rs')
            ->join('payroll_advance as pa', 'pa.id', '=', 'rs.payroll_advance_id')
            ->where('pa.employee_id', $employee->id)
            ->where('rs.status', 'Pending')
            // Payroll QA H11 / rule 2: only advances HR, Finance and GM all approved (same as Common::recoverableInstalments).
            ->where('pa.hr_status', 'Approved')->where('pa.finance_status', 'Approved')->where('pa.gm_status', 'Approved')
            ->select('rs.id', 'pa.request_type', 'rs.amount', 'rs.interest_amount', 'pa.currency as advance_currency')
            ->get();

        $loanOutstanding    = 0.0;
        $advanceOutstanding = 0.0;
        $loanCount          = 0;
        $advanceCount       = 0;
        foreach ($recoveryRows as $r) {
            $amt = (float) ($r->amount ?? 0); // installment already includes interest_amount — adding it again double-charged
            // Payroll QA C2: an instalment is in its advance's own currency (empty = USD), not the salary currency.
            $amtMvr = (strtoupper((string) ($r->advance_currency ?: 'USD')) === 'USD') ? $amt * $conversionRate : $amt;
            // request_type values seeded by the UI are 'loan' /
            // 'salary_advance' / 'advance' — anything containing 'loan'
            // lands in the loan bucket, the rest fall through to
            // salary advance. Be lenient on casing.
            if (stripos((string) $r->request_type, 'loan') !== false) {
                $loanOutstanding += $amtMvr;
                $loanCount++;
            } else {
                $advanceOutstanding += $amtMvr;
                $advanceCount++;
            }
        }
        $recoveryData = $loanOutstanding + $advanceOutstanding;
        // The instalments this figure covers — final settlement marks exactly these as recovered.
        $recoveryScheduleIds = $recoveryRows->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        // Attendance-gap signal. When the employee was supposed to work
        // N days inside the payroll period (joining_date or
        // payrollStart, whichever is later → last_working_day) but the
        // check-in records show M < N, the UI surfaces a warning under
        // Earning Salary so HR can fix attendance before issuing the
        // payout. proratedBasic was already computed above as
        // `dailySalary × daysWorked` and feeds earned_salary, so the
        // warning is purely UX — it doesn't change the math.
        $attendanceGap = $expectedWorkingDays > 0 && $daysWorked < $expectedWorkingDays;

        // EWT / TIN audit flags. The F&F page surfaces a warning when
        // the employee earns ≥ MVR 30,000 but isn't enrolled for EWT or
        // has no TIN on file — same condition the Employee Details page
        // surfaces. Lets HR catch "EWT = 0 but should have been deducted"
        // before issuing the settlement.
        $ewtThresholdMvr = 30000;
        $ewtEnrolled = strtolower((string) ($employee->ewt_status ?? '')) === 'yes';
        $tinPresent  = !empty(trim((string) ($employee->tin ?? '')));
        $ewtRegistrationNeeded = ($taxableIncome >= $ewtThresholdMvr) && (!$ewtEnrolled || !$tinPresent);

        return [
            'pension' => round($pension,2),
            'employer_pension' => $employerPension,
            'ewt' => round(Common::calculateEWT($taxableIncome, (int) $resortId),2),
            'ewt_enrolled' => $ewtEnrolled,
            'tin_present' => $tinPresent,
            'ewt_registration_needed' => $ewtRegistrationNeeded,
            'taxable_income' => round($taxableIncome, 2),
            // Attendance-driven breakdown so HR can see the earning math
            // and catch missing check-ins before signing off. The labels
            // mirror the new fields on the F&F view.
            'expected_working_days' => $expectedWorkingDays,
            'attendance_gap'        => $attendanceGap,
            'attendance_period_start' => $effectiveStart->format('d M Y'),
            'attendance_period_end'   => $effectiveEnd->format('d M Y'),
            'leave_balance' => $leaveBalance['total_days'],
            // Per-category breakdown so HR sees exactly which buckets
            // make up the leave balance (Annual / Days Off / Public
            // Holiday / Sick, etc.) — was hidden behind a single sum
            // before, which made "the encashment number looks too big"
            // questions impossible to answer without DB access.
            'leave_breakdown' => $leaveBalance['details'] ?? [],
            // Dropdown source for the F&F page's "+ Add row" button. The
            // breakdown above is filtered to encashable rows only (Annual
            // + the two attendance synths); this list surfaces ALL leave
            // types the employee is actually eligible for so HR can record
            // ad-hoc settlements (Emergency carry, Sick comp, etc.) without
            // typing the name. Same eligibility + gender filters the
            // breakdown applies so the dropdown doesn't suggest types the
            // employee can't claim.
            'eligible_leave_types' => $this->getEligibleLeaveTypes($employee, $resortId),
            'leave_encashment' => round($leaveEncashment,2),
            'daily_salary' => round($dailySalary,2),
            'worked_days' => $daysWorked,
            'total_days' => $totalDays,
            'basic_salary_mvr' => round($basicMVR, 2),
            'proratedBasic' => round($proratedBasic, 2),
            'regular_ot_hours' => $regularOT,
            'holiday_ot_hours' => $holidayOT,
            'regular_ot_amount' => round($regularOtAmount,2),
            'holiday_ot_amount' => round($holidayOtAmount,2),
            'total_ot_amount' => round($totalOtAmount,2),
            'ramadan_bonus' => round($ramadanBonus,2),
            'loan_recovery' => round($recoveryData,2),
            'recovery_schedule_ids' => $recoveryScheduleIds,
            // Per-bucket recovery breakdown so HR can see how the field
            // was built — useful when the parent advances + loans come
            // from two different modules. Empty totals when nothing's
            // outstanding (the UI hides the breakdown line in that case).
            'loan_outstanding_mvr'    => round($loanOutstanding, 2),
            'advance_outstanding_mvr' => round($advanceOutstanding, 2),
            'loan_installment_count'  => $loanCount,
            'advance_installment_count' => $advanceCount,
            // Notice Period Charge surfaced from the Notice Period module
            // config. The breakdown lets HR see why the charge is what
            // it is (required vs served vs shortfall days × daily rate).
            'notice_period_charge_mvr' => $noticePeriodChargeMvr,
            'notice_required_days'     => $noticeRequiredDays,
            'notice_served_days'       => $noticeServedDays,
            'notice_shortfall_days'    => $noticeShortfallDays,
            'notice_rule_title'        => $noticeRuleTitle,
            // Settlement-facing total is the prorated value (allowances
            // prorate by worked days, same as basic salary). The gross
            // configured total and the prorate ratio go out alongside
            // so the F&F page can render a "50.00 × 0/27 = 0.00"
            // formula line under the Total Allowances row.
            'total_allowances_mvr'         => $totalAllowanceProrated,
            'total_allowances_full_mvr'    => round($totalAllowance, 2),
            'allowance_prorate_ratio'      => $allowanceProrateRatio,
            'allowances' => $allowanceDetails,
            // ── Earnings ──
            // `earned_salary` mirrors the payroll_reviews column of the
            // same name → just basic-salary-for-paid-days, matching
            // PayrollController::generateReview() at line 2173. Other
            // components (OT, allowance, leave encashment, service
            // charge, ramadan bonus) stay as their own line items in
            // the F&F so the UI table can add them up to a Gross
            // Earning total. `gross_earning` is the bundled sum for
            // convenience.
            'earned_salary' => round($proratedBasic, 2),
            'gross_earning' => round($earnedSalary, 2),
            'payment_mode' => $payment_mode,
            'payroll_start' => $payrollStart->format('d M Y'),


        ];
    }

    public function getLeaveBalance(Employee $employee, $resortId): array
    {
        $emp_grade = Common::resolveEmpGrade($resortId, $employee->rank, $employee->benefit_grid_level);

        $benefit_grids = DB::table('resort_benifit_grid as rbg')
            ->join('resort_benefit_grid_child as rbgc', 'rbg.id', '=', 'rbgc.benefit_grid_id')
            ->join('leave_categories as lc', 'lc.id', '=', 'rbgc.leave_cat_id')
            ->where('rbg.emp_grade', $emp_grade)
            ->where('rbgc.rank', $employee->rank)
            ->where('lc.resort_id', $resortId)
            // Honour leave_categories.eligibility (CSV of ranks allowed for
            // that leave type). The T&A leave-balance card already uses this
            // filter; without it, a LINE WORKERS employee sees R&R Leave in
            // the F&F breakdown even though only HOD/EXCOM/GM are eligible
            // (reported on resort 26 / DR-24: rank 6 picked up R&R because
            // its eligibility CSV is "8,1,2"). Matches the lookup in
            // Leave\ConfigController::getLeaveCategoriesByGrade.
            ->whereRaw('FIND_IN_SET(?, lc.eligibility)', [$employee->rank])
            ->select(
                'lc.id as leave_category_id',
                'lc.leave_type',
                'lc.color',
                'lc.resort_id',
                'lc.carry_forward',
                'lc.carry_max',
                'lc.earned_leave',
                'lc.earned_max',
                'lc.frequency',
                'rbgc.allocated_days'
            )
            ->get();

        // Gender filter — gender-specific leave categories should drop
        // out of the breakdown entirely for the wrong gender so HR
        // doesn't see "Maternity Leave: 8.40 days" against a male
        // employee. Maternity → female only; Paternity → male only;
        // Circumcision → male only (cultural context). Gender lives
        // on resortAdmin via Admin_Parent_id.
        $empGender = strtolower((string) optional($employee->resortAdmin)->gender);
        $benefit_grids = $benefit_grids->reject(function ($g) use ($empGender) {
            $type = strtolower((string) $g->leave_type);
            if (str_contains($type, 'maternity'))   return $empGender !== 'female';
            if (str_contains($type, 'paternity'))   return $empGender !== 'male';
            if (str_contains($type, 'circumcision')) return $empGender !== 'male';
            return false;
        })->values();

        // Accrual cycle = EMPLOYMENT YEAR, not calendar year.
        //   cycleStart = joining_date + N years where N = completed years
        //   cycleEnd   = min(today, last_working_day)
        //
        // Capping at last_working_day matters: without it, an employee who
        // left on 21 May still picks up additional Annual / Day Off accrual
        // every week the F&F page is opened in June or later (8 weeks
        // instead of 6 reported on resort 26 / DR-24). Once they're gone,
        // they're gone — no more entitlement ticks.
        //
        // Mirrors the Day Off accrual model below so Annual Leave and Day
        // Off both reset on the joining anniversary. Removes the previous
        // calendar-year carry-forward block: per HR policy, the anniversary
        // is a hard reset — unused annual leave from the prior cycle does
        // NOT carry into the new one.
        $today = Carbon::now();
        $resignationLastDay = $employee->resignation && $employee->resignation->last_working_day
            ? Carbon::parse($employee->resignation->last_working_day)
            : null;
        $now = $resignationLastDay && $resignationLastDay->lessThan($today)
            ? $resignationLastDay
            : $today;
        $joiningDate = $employee->joining_date ? Carbon::parse($employee->joining_date) : null;
        $accrualStart = $joiningDate
            ? $joiningDate->copy()->addYears((int) floor($joiningDate->floatDiffInYears($now, true)))
            : $now->copy()->startOfYear();
        // Clock-skew safety: a freshly anniversary'd employee whose hour
        // hasn't ticked over yet shouldn't see a future cycleStart.
        if ($accrualStart->greaterThan($now)) {
            $accrualStart = $now->copy();
        }
        $cycleStartStr = $accrualStart->format('Y-m-d');
        $cycleEndStr   = $now->format('Y-m-d');

        $leaveUsage = DB::table('employees_leaves')
            ->select('leave_category_id', DB::raw('SUM(total_days) as used_days'))
            ->where('emp_id', $employee->id) // employees_leaves.emp_id = employees.id
            ->where('status', 'Approved')
            ->where(function ($query) use ($cycleStartStr, $cycleEndStr) {
                $query->whereBetween('from_date', [$cycleStartStr, $cycleEndStr])
                    ->orWhereBetween('to_date',   [$cycleStartStr, $cycleEndStr]);
            })
            ->groupBy('leave_category_id')
            ->get()
            ->keyBy('leave_category_id');

        $leaveBalances = [];
        $totalLeaveDays = 0;

        // floatDiffInMonths gives a fractional value so 37 days ≈ 1.23
        // months gets credited proportionally instead of rounding to a
        // full month. Clamp to [0, 12] so we never grant more than one
        // year of accrual within a single cycle, regardless of clock drift.
        $tenureMonths = max(0.0, min(12.0, (float) $accrualStart->floatDiffInMonths($now, true)));
        $tenureRatio  = $tenureMonths / 12.0;

        foreach ($benefit_grids as $grid) {
            $usedDays = $leaveUsage->get($grid->leave_category_id)->used_days ?? 0;
            // Prorate the annual entitlement by tenure-in-cycle. An
            // employee 3 months into a fresh cycle has 30 × 3/12 = 7.5
            // available days; a full-cycle employee has the full 30.
            $available = round($grid->allocated_days * $tenureRatio, 2);

            $earnedLeaveEnabled = !empty($grid->earned_leave) && $grid->earned_leave != '0';
            if ($earnedLeaveEnabled) {
                // Earned leave drips monthly. Use tenure-months (since
                // joining/year-start) instead of Carbon::now()->month so
                // a new hire doesn't instantly inherit a full year of
                // drip. Capped at earned_max for long-tenured employees.
                $earnedLeave = min(
                    round($tenureMonths * ($grid->earned_max / 12), 2),
                    (float) $grid->earned_max
                );
                $available += $earnedLeave;
            }

            // Round at the per-category boundary so the running total
            // doesn't accumulate floating-point noise (was producing
            // 20.740000000000002 instead of 20.74 once tenure-prorated
            // and earned-leave drips were summed). Parsley flagged this
            // as "This value seems to be invalid" on the F&F page.
            $finalAvailable = round(max(0, $available - $usedDays), 2);

            // ─── Encashment-eligibility policy ───────────────────────
            // Resort policy (per HR): only ANNUAL LEAVE is shown in the
            // F&F breakdown. Event-based leaves (Maternity / Paternity /
            // Birthday / Emergency / Circumcision / R&R / Sick) are not
            // settled at exit, so they used to clutter the table as
            // "Not encashable" rows. Filter them out entirely.
            //
            // 2.5 days/month accrual: 30 days/year ÷ 12 = 2.5 days/month.
            // The tenure-prorated $finalAvailable above is exactly that —
            // an employee with 1.8 months served gets 30 × 1.8/12 ≈ 4.50
            // days encashable, NOT zero. The previous 1-year vesting gate
            // has been removed per HR policy: leave vests pro-rata from
            // day 1, no minimum tenure required.
            $isAnnualLeave = (stripos((string) $grid->leave_type, 'annual') !== false);
            if (!$isAnnualLeave) {
                continue;
            }

            $encashableDays = $finalAvailable;

            $leaveBalances[] = [
                'leave_category_id'    => $grid->leave_category_id,
                'leave_type'           => $grid->leave_type,
                'available_days'       => $finalAvailable,
                'encashable_days'      => $encashableDays,
                'is_encashable'        => true,
                'not_encashable_reason'=> null,
            ];

            $totalLeaveDays += $encashableDays;
        }

        // Public Holiday + Day Off rows. These live in attendance, not
        // leave_categories — and there's no automatic tracker for
        // "worked-on-PH" or "unused day-off credits" on this resort. Per
        // HR direction these are entered manually at settlement time, so
        // the rows render with editable Days inputs on the F&F page and
        // recompute totals client-side. `editable: true` is the marker
        // the blade's render loop reads to swap the static cell for an
        // <input>; the initial 0 is a placeholder HR overwrites.
        // Public Holiday net owed = (worked on PH date) − (used as comp).
        //   • "worked"  : count of attendance rows where Status='Present'
        //     on a date in resortholidays for this resort, within the
        //     accrual window (joining → today / last working day).
        //   • "used as comp" : employees_leaves Approved rows where the
        //     leave_category_id points at the resort's "Public Holiday"
        //     leave_categories row. That row is seeded by the
        //     2026_06_03_000001 migration; if HR removed it the
        //     subtraction silently skips.
        $phWindowStart = $accrualStart->copy()->format('Y-m-d');
        $phWindowEnd   = $now->copy()->format('Y-m-d');
        $phWorkedDays = 0;
        if (Schema::hasTable('resortholidays') && Schema::hasTable('parent_attendaces')) {
            $phDates = DB::table('resortholidays')
                ->where('resort_id', $resortId)
                ->whereBetween('PublicHolidaydate', [$phWindowStart, $phWindowEnd])
                ->pluck('PublicHolidaydate')
                ->all();
            if (!empty($phDates)) {
                $phWorkedDays = (int) DB::table('parent_attendaces')
                    ->where('resort_id', $resortId)
                    ->where('Emp_id', $employee->id)
                    ->where('Status', 'Present')
                    ->whereIn('date', $phDates)
                    ->count();
            }
        }

        $phUsedDays = 0.0;
        $phCategoryId = DB::table('leave_categories')
            ->where('resort_id', $resortId)
            ->where('leave_type', 'Public Holiday')
            ->value('id');
        if ($phCategoryId) {
            $phUsedDays = (float) (DB::table('employees_leaves')
                ->where('emp_id', $employee->id)
                ->where('leave_category_id', $phCategoryId)
                ->where('status', 'Approved')
                ->where(function ($q) use ($phWindowStart, $phWindowEnd) {
                    $q->whereBetween('from_date', [$phWindowStart, $phWindowEnd])
                      ->orWhereBetween('to_date', [$phWindowStart, $phWindowEnd]);
                })
                ->sum('total_days') ?? 0);
        }

        $phNetDays = max(0.0, round($phWorkedDays - $phUsedDays, 2));

        $leaveBalances[] = [
            'leave_category_id'     => $phCategoryId,
            'leave_type'            => 'Public Holiday',
            'available_days'        => $phNetDays,
            'encashable_days'       => $phNetDays,
            'is_encashable'         => true,
            'not_encashable_reason' => null,
            'editable'              => true,
            // Expose the components so the UI can show HR the math
            // (worked vs used vs net) if/when the breakdown grows a
            // tooltip on the PH row.
            'ph_worked_days'        => $phWorkedDays,
            'ph_used_days'          => round($phUsedDays, 2),
        ];
        $totalLeaveDays += $phNetDays;

        // Day Off net owed: now reads the same live, duty-roster-driven
        // balance the Leave module and mobile app use
        // (Common::getDayOffBalance()) instead of recomputing its own
        // floor(weeks/7) estimate. approvedOnly=true — a still-pending Day
        // Off request the resigning employee never actually got approved
        // hasn't been consumed and shouldn't reduce their payout. Payout
        // math downstream (available_days × daily rate, encashable, etc.)
        // is unchanged — only the source of this number changed.
        $dayOffCategoryId = DB::table('leave_categories')
            ->where('resort_id', $resortId)
            ->where('leave_type', 'Day Off')
            ->value('id');
        $dayOffNetDays = (float) Common::getDayOffBalance($employee->id, $resortId, true);

        $leaveBalances[] = [
            'leave_category_id'     => $dayOffCategoryId,
            'leave_type'            => 'Day Off',
            'available_days'        => $dayOffNetDays,
            'encashable_days'       => $dayOffNetDays,
            'is_encashable'         => true,
            'not_encashable_reason' => null,
            'editable'              => true,
        ];
        $totalLeaveDays += $dayOffNetDays;

        // Final precision pass at the boundary so callers see clean
        // 2-decimal values regardless of FP accumulation upstream.
        return [
            'total_days' => round($totalLeaveDays, 2),
            'details' => $leaveBalances,
        ];
    }

    /**
     * All leave types the employee is eligible for, intended as the
     * dropdown source for the F&F "+ Add row" button.
     *
     * Same filter shape as getLeaveBalance():
     *   • Join leave_categories via the employee's benefit grid + rank
     *   • Honour leave_categories.eligibility (CSV of ranks)
     *   • Drop gender-specific types for the wrong gender (Maternity →
     *     female only; Paternity / Circumcision → male only)
     * but no Annual-only trim, so HR sees Emergency / Sick / Birthday /
     * Maternity etc. as options when recording ad-hoc settlement items.
     *
     * Returns a list of strings (the leave_type names) — the dropdown
     * doesn't need the id; the row's posted name is what the F&F record
     * stores.
     */
    private function getEligibleLeaveTypes(Employee $employee, $resortId): array
    {
        $empGrade = Common::resolveEmpGrade($resortId, $employee->rank, $employee->benefit_grid_level);
        $rows = DB::table('resort_benifit_grid as rbg')
            ->join('resort_benefit_grid_child as rbgc', 'rbg.id', '=', 'rbgc.benefit_grid_id')
            ->join('leave_categories as lc', 'lc.id', '=', 'rbgc.leave_cat_id')
            ->where('rbg.emp_grade', $empGrade)
            ->where('rbgc.rank', $employee->rank)
            ->where('lc.resort_id', $resortId)
            ->whereRaw('FIND_IN_SET(?, lc.eligibility)', [$employee->rank])
            ->select('lc.leave_type')
            ->distinct()
            ->get();

        $empGender = strtolower((string) optional($employee->resortAdmin)->gender);
        $names = $rows
            ->pluck('leave_type')
            ->filter()
            ->reject(function ($type) use ($empGender) {
                $t = strtolower((string) $type);
                if (str_contains($t, 'maternity'))    return $empGender !== 'female';
                if (str_contains($t, 'paternity'))    return $empGender !== 'male';
                if (str_contains($t, 'circumcision')) return $empGender !== 'male';
                return false;
            })
            ->values()
            ->all();

        // The two synthetic attendance entries also have to be pickable
        // even though they aren't leave_categories — HR may want to add
        // a second Public Holiday or Day Off row for a different period.
        return array_values(array_unique(array_merge($names, ['Public Holiday', 'Day Off'])));
    }

    /**
     * People AI wave A: when HR marks an exit clearance complete, open a draft final settlement for the employee (once —
     * skipped when any settlement row already exists) pre-filled from calculateFinalMonthData (MVR, converted to the
     * employee's pay currency like PayslipController::store), and tell HR. Never throws: the clearance must complete.
     */
    public function createDraftOnClearance(\App\Models\EmployeeResignation $resignation): ?\App\Models\FinalSettlement
    {
        try {
            $rid = (int) $resignation->resort_id;
            if (!PolicyResolver::get('payroll.final_settlement_auto_draft', null, null, $rid)) {
                return null;
            }
            $employee = Employee::where('id', $resignation->employee_id)->where('resort_id', $rid)->first();
            if (!$employee || \App\Models\FinalSettlement::where('employee_id', $employee->id)->exists()) {
                return null;
            }
            $calc = [];
            try {
                $employee->setRelation('resignation', $resignation); // the relation only finds 'Approved' rows
                $calc = $this->calculateFinalMonthData($employee, $rid);
            } catch (\Throwable $e) {
                \Log::warning('Final settlement draft: figures not pre-filled — ' . $e->getMessage(), ['resignation_id' => $resignation->id]);
            }
            $rate = (float) (ResortSiteSettings::where('resort_id', $rid)->value('DollertoMVR') ?: 15.42);
            $usd = strtoupper((string) ($employee->basic_salary_currency ?? 'MVR')) === 'USD';
            $pay = fn ($mvr) => round($usd ? (float) $mvr / $rate : (float) $mvr, 2);
            $earned = $pay($calc['proratedBasic'] ?? 0);
            $leaveEncashment = $pay($calc['leave_encashment'] ?? 0);
            $pension = Common::isLocal($employee) ? $pay($calc['pension'] ?? 0) : 0.0;
            $tax = $pay($calc['ewt'] ?? 0);
            $loan = $pay($calc['loan_recovery'] ?? 0);
            $ot = $pay($calc['total_ot_amount'] ?? 0);
            $notice = $pay($calc['notice_period_charge_mvr'] ?? 0);
            // Pro-rated allowances, as PayslipController::store saves them — a draft submitted as-is must not drop them.
            $allowanceRows = collect($calc['allowances'] ?? [])->map(fn ($a) => ['id' => $a['id'], 'amount' => $pay($a['converted_amount'] ?? 0)]);
            $earnings = round($earned + $ot + $allowanceRows->sum('amount') + $leaveEncashment, 2);
            $deductions = round($tax + $pension + $loan + $notice, 2);

            $settlement = \App\Models\FinalSettlement::create([
                'employee_id' => $employee->id, 'status' => 'draft',
                'pension' => $pension, 'tax' => $tax, 'loan_payment' => $loan,
                'leave_balance' => (float) ($calc['leave_balance'] ?? 0), 'leave_encashment' => $leaveEncashment,
                'basic_salary' => (float) $employee->basic_salary, 'worked_days' => $calc['worked_days'] ?? null, 'service_charge' => 0,
                'total_earnings' => $earnings, 'total_deductions' => $deductions, 'net_pay' => round($earnings - $deductions, 2),
                'earned_salary' => $earned, 'ot_amount' => $ot, 'notice_period_charge' => $notice,
                'employer_pension' => $pay($calc['employer_pension'] ?? 0),
                'recovery_schedule_ids' => json_encode($calc['recovery_schedule_ids'] ?? []),
                'payment_mode' => $employee->payment_mode,
                'last_working_date' => $resignation->last_working_day ? Carbon::parse($resignation->last_working_day)->toDateString() : null,
                'doc_date' => Carbon::today()->toDateString(),
                'reference_no' => 'FS-' . now()->format('Ym') . '-' . str_pad((string) $employee->Emp_id, 4, '0', STR_PAD_LEFT),
            ]);
            foreach ($allowanceRows as $earn) {
                \App\Models\FinalSettlementEarnings::create(['final_settlement_id' => $settlement->id, 'earning_id' => $earn['id'],
                    'amount' => $earn['amount'], 'amount_unit' => $usd ? 'USD' : 'MVR']);
            }

            try {
                $hrIds = array_filter(array_merge([$resignation->hr_id], (array) Common::getResortHrEmployeeIds($rid)));
                $name = optional($employee->resortAdmin)->full_name ?: $employee->Emp_id;
                Common::notifyEmployees($rid, $hrIds, 'Final settlement draft ready',
                    "Exit clearance for {$name} is complete. A draft final settlement was created — review and submit it for approval.",
                    'Payroll', $settlement->id, DB::table('module_pages')->where('internal_route', 'final.settlement.list')->value('id'));
            } catch (\Throwable $e) {
                \Log::warning('Final settlement draft notify failed: ' . $e->getMessage());
            }
            return $settlement;
        } catch (\Throwable $e) {
            \Log::warning('Final settlement draft not created: ' . $e->getMessage(), ['resignation_id' => $resignation->id ?? null]);
            return null;
        }
    }
}

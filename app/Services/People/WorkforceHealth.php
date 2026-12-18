<?php

namespace App\Services\People;

use App\Helpers\Common;
use App\Services\Ai\AiNarrative;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Wave C part 2a: workforce-health metrics for the People dashboard (all deterministic) plus a 3-5 bullet summary
 * that AI (people.workforce_health, queued + cached via AiNarrative) only rewords. $deptIds = null for full-access
 * viewers, else Common::getScopedDepartmentIds() — every metric is limited to those departments.
 */
class WorkforceHealth
{
    /** null when the People module is off. @return array{metrics:array, text:string, bullets:array, ai:bool}|null */
    public static function summary(int $resortId, ?array $deptIds): ?array
    {
        if (!Common::moduleEnabled($resortId, 'people')) {
            return null;
        }
        $m = self::metrics($resortId, $deptIds);
        $bullets = self::bullets($m);
        $text = "{$m['headcount']} active employees ({$m['headcount_change_90d']} net change in 90 days).";
        return ['metrics' => $m] + AiNarrative::narrate('people.workforce_health', $resortId,
            'Summarise the health of this workforce for the HR team in 3-5 short bullets, most urgent first (risks such as expiring expat documents, probations ending, high absence or overtime).',
            $m, $text, $bullets);
    }

    public static function metrics(int $resortId, ?array $deptIds): array
    {
        $today = Carbon::today();
        $d90 = $today->copy()->subDays(90)->toDateString();
        $d30 = $today->copy()->subDays(30)->toDateString();
        $yearAgo = $today->copy()->subYear()->toDateString();
        $in30 = $today->copy()->addDays(30)->toDateString();
        $todayS = $today->toDateString();
        $emp = fn () => DB::table('employees as e')->where('e.resort_id', $resortId)->whereNull('e.deleted_at')
            ->when(is_array($deptIds), fn ($q) => $q->whereIn('e.Dept_id', $deptIds ?: [0]));
        // Active = the People dashboard's own rule (status Active, last working day not passed).
        $active = fn () => $emp()->where('e.status', 'Active')
            ->where(fn ($q) => $q->whereNull('e.last_working_day')->orWhereDate('e.last_working_day', '>', $todayS));
        $leftSince = fn ($from) => $emp()->where('e.status', '!=', 'Active')
            ->whereRaw('COALESCE(e.last_working_day, e.termination_date) BETWEEN ? AND ?', [$from, $todayS])->count();

        $headcount = $active()->count();
        $joined90 = $active()->whereBetween('e.joining_date', [$d90, $todayS])->count();
        $left90 = $leftSince($d90);
        $left12m = $leftSince($yearAgo);

        // Absence: rostered workdays in the last 30 days (before today) with no attendance row, or one marked Absent —
        // the payroll no-show rule (Common::payrollDayMarks); approved leave writes its own row, so it is not absence.
        $abs = DB::table('duty_roster_entries as r')->join('employees as e', 'e.id', '=', 'r.Emp_id')
            ->where('r.resort_id', $resortId)->where('e.resort_id', $resortId)
            ->when(is_array($deptIds), fn ($q) => $q->whereIn('e.Dept_id', $deptIds ?: [0]))
            ->whereBetween('r.date', [$d30, $today->copy()->subDay()->toDateString()])
            ->where(fn ($q) => $q->whereNull('r.Status')->orWhere('r.Status', '!=', 'DayOff'))
            ->selectRaw("COUNT(*) as rostered, SUM(CASE WHEN NOT EXISTS (SELECT 1 FROM parent_attendaces pa WHERE pa.resort_id = r.resort_id AND pa.Emp_id = r.Emp_id AND pa.date = r.date AND pa.Status <> 'Absent') THEN 1 ELSE 0 END) as absent")
            ->first();

        $otMinutes = (int) DB::table('employee_overtimes as o')->join('employees as e', 'e.id', '=', 'o.Emp_id')
            ->where('o.resort_id', $resortId)->where('e.resort_id', $resortId)
            ->when(is_array($deptIds), fn ($q) => $q->whereIn('e.Dept_id', $deptIds ?: [0]))
            ->whereRaw('LOWER(o.status) = ?', ['approved'])->whereBetween('o.date', [$d30, $todayS])
            ->sum(DB::raw('TIME_TO_SEC(o.total_time) / 60'));

        $probationEnding = $active()->whereIn('e.probation_status', ['Active', 'Extended'])
            ->whereBetween('e.probation_end_date', [$todayS, $in30])->count();

        $openVacancies = (int) DB::table('vacancies')->where('Resort_id', $resortId)->whereIn('status', ['Active', 'Open'])
            ->when(is_array($deptIds), fn ($q) => $q->whereIn('department', $deptIds ?: [0]))
            ->sum(DB::raw('COALESCE(Total_position_required, 1)'));

        // Expat document risk: visa / work permit expired or expiring within 30 days (the structured expiry columns).
        $expats = fn () => $active()->where('e.residency_type', '!=', 'local');
        $docExpired = $expats()->where(fn ($q) => $q->whereDate('e.visa_expiry_date', '<', $todayS)->orWhereDate('e.work_permit_expiry_date', '<', $todayS))->count();
        $docExpiring = $expats()->where(fn ($q) => $q->whereBetween('e.visa_expiry_date', [$todayS, $in30])->orWhereBetween('e.work_permit_expiry_date', [$todayS, $in30]))
            ->whereNot(fn ($q) => $q->whereDate('e.visa_expiry_date', '<', $todayS)->orWhereDate('e.work_permit_expiry_date', '<', $todayS))->count();

        $rostered = (int) ($abs->rostered ?? 0);
        return [
            'headcount'                 => $headcount,
            'joined_90d'                => $joined90,
            'left_90d'                  => $left90,
            'headcount_change_90d'      => $joined90 - $left90,
            'leavers_12m'               => $left12m,
            'turnover_12m_pct'          => $headcount ? round($left12m / $headcount * 100, 1) : 0,
            'rostered_days_30d'         => $rostered,
            'absent_days_30d'           => (int) ($abs->absent ?? 0),
            'absence_rate_30d_pct'      => $rostered ? round(((int) $abs->absent) / $rostered * 100, 1) : 0,
            'approved_overtime_hours_30d' => round($otMinutes / 60, 1),
            'probation_ending_30d'      => $probationEnding,
            'open_vacancy_positions'    => $openVacancies,
            'expat_docs_expired'        => $docExpired,
            'expat_docs_expiring_30d'   => $docExpiring,
        ];
    }

    /** Computed bullets, most urgent first (shown until / unless the AI wording arrives). */
    public static function bullets(array $m): array
    {
        $b = [];
        if ($m['expat_docs_expired'] || $m['expat_docs_expiring_30d']) {
            $b[] = "Expat documents: {$m['expat_docs_expired']} visa/work permit expired, {$m['expat_docs_expiring_30d']} expiring within 30 days.";
        }
        if ($m['probation_ending_30d']) {
            $b[] = "{$m['probation_ending_30d']} probation period(s) end within 30 days.";
        }
        $b[] = "Absence {$m['absence_rate_30d_pct']}% of rostered days in the last 30 days; approved overtime {$m['approved_overtime_hours_30d']} hours.";
        $b[] = "Headcount {$m['headcount']}: {$m['joined_90d']} joined and {$m['left_90d']} left in 90 days; 12-month turnover {$m['turnover_12m_pct']}% ({$m['leavers_12m']} leavers).";
        if ($m['open_vacancy_positions']) {
            $b[] = "{$m['open_vacancy_positions']} open vacancy position(s).";
        }
        return array_slice($b, 0, 5);
    }
}

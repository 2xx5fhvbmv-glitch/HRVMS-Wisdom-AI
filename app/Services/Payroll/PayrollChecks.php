<?php

namespace App\Services\Payroll;

use App\Models\Payroll;
use App\Services\Policy\PolicyResolver;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * People AI wave A, deterministic payroll checks (no AI):
 * - hardChecks(): what must be fixed before a run may go for approval;
 * - anomalies(): employees whose net pay is far from their own recent baseline (shown on the review step).
 */
class PayrollChecks
{
    /**
     * Blocking problems for a run, one readable line each (empty = OK). $rows = PayrollController::computePayroll() rows
     * keyed by employees.id (Emp_id + review.net_salary). Policy payroll.pre_run_hard_checks false turns this off.
     */
    public static function hardChecks(Payroll $payroll, array $rows): array
    {
        if (!$rows || !PolicyResolver::get('payroll.pre_run_hard_checks', null, null, (int) $payroll->resort_id)) {
            return [];
        }
        $ids = array_map('intval', array_keys($rows));
        $names = self::names($payroll->resort_id, $ids);
        $who = fn ($id) => trim(($rows[$id]['Emp_id'] ?? $names[$id]->Emp_id ?? '') . ' ' . ($names[$id]->name ?? ''));
        $problems = [];

        foreach ($rows as $id => $row) {
            $net = (float) ($row['review']['net_salary'] ?? 0);
            if ($net <= 0) {
                $problems[] = $who($id) . ': net pay is ' . number_format($net, 2) . ' (zero or negative).';
            }
        }

        $noBank = DB::table('employees as e')
            ->leftJoin('employee_bank_details as b', 'b.employee_id', '=', 'e.id')
            ->where('e.resort_id', $payroll->resort_id)->whereIn('e.id', $ids)->where('e.payment_mode', 'Bank')
            ->groupBy('e.id')
            ->havingRaw("SUM(CASE WHEN b.account_no IS NOT NULL AND TRIM(b.account_no) <> '' THEN 1 ELSE 0 END) = 0")
            ->pluck('e.id');
        foreach ($noBank as $id) {
            $problems[] = $who($id) . ': paid by bank but has no bank account number on file.';
        }

        $start = Carbon::parse($payroll->start_date)->toDateString();
        $end = Carbon::parse($payroll->end_date)->toDateString();
        $pendingOt = DB::table('employee_overtimes')->where('resort_id', $payroll->resort_id)->whereIn('Emp_id', $ids)
            ->whereRaw('LOWER(status) = ?', ['pending'])->whereBetween('date', [$start, $end])
            ->groupBy('Emp_id')->selectRaw('Emp_id, COUNT(*) as n')->pluck('n', 'Emp_id');
        foreach ($pendingOt as $id => $n) {
            $problems[] = $who($id) . ": {$n} overtime entr" . ($n == 1 ? 'y is' : 'ies are') . ' still pending approval in this period.';
        }

        // A check-in with no check-out on a day that is already over (today's shift may still be running).
        $openUntil = min($end, Carbon::yesterday()->toDateString());
        $open = DB::table('parent_attendaces')->where('resort_id', $payroll->resort_id)->whereIn('Emp_id', $ids)
            ->whereBetween('date', [$start, $openUntil])
            ->whereNotNull('CheckingTime')->where('CheckingTime', '!=', '')
            ->where(fn ($q) => $q->whereNull('CheckingOutTime')->orWhere('CheckingOutTime', ''))
            ->groupBy('Emp_id')->selectRaw('Emp_id, COUNT(*) as n')->pluck('n', 'Emp_id');
        foreach ($open as $id => $n) {
            $problems[] = $who($id) . ": {$n} day" . ($n == 1 ? '' : 's') . ' with a check-in but no check-out in this period.';
        }

        return $problems;
    }

    /**
     * Employees in the run whose saved net pay deviates from the average of their previous approved/locked runs (same
     * resort and category, up to payroll.anomaly_baseline_runs, default 3) by more than payroll.anomaly_threshold_pct
     * (default 25). Rows: employee_id, emp_id, name, net, baseline, deviation_pct, runs. Employees with no history are skipped.
     */
    public static function anomalies(Payroll $payroll): array
    {
        $rid = (int) $payroll->resort_id;
        $threshold = (float) PolicyResolver::get('payroll.anomaly_threshold_pct', null, null, $rid);
        $runs = max(1, (int) PolicyResolver::get('payroll.anomaly_baseline_runs', null, null, $rid));

        $current = DB::table('payroll_reviews')->where('payroll_id', $payroll->id)->get(['employee_id', 'Emp_id', 'net_salary'])->keyBy('employee_id');
        if ($current->isEmpty()) {
            return [];
        }
        $history = DB::table('payroll_reviews as pr')->join('payroll as p', 'p.id', '=', 'pr.payroll_id')
            ->where('p.resort_id', $rid)->where('p.id', '!=', $payroll->id)
            ->where('p.payroll_category', $payroll->payroll_category)
            ->whereIn('p.status', ['approved', 'locked'])
            ->whereDate('p.end_date', '<', Carbon::parse($payroll->start_date)->toDateString())
            ->whereIn('pr.employee_id', $current->keys())
            ->orderByDesc('p.end_date')
            ->get(['pr.employee_id', 'pr.net_salary'])
            ->groupBy('employee_id');

        $names = self::names($rid, $current->keys()->all());
        $out = [];
        foreach ($current as $id => $row) {
            $past = $history->get($id);
            if (!$past) {
                continue;
            }
            $past = $past->take($runs);
            $baseline = round($past->avg(fn ($r) => (float) $r->net_salary), 2);
            if ($baseline <= 0) {
                continue;
            }
            $deviation = round(((float) $row->net_salary - $baseline) / $baseline * 100, 1);
            if (abs($deviation) > $threshold) {
                $out[] = ['employee_id' => (int) $id, 'emp_id' => $row->Emp_id, 'name' => $names[$id]->name ?? '',
                    'net' => round((float) $row->net_salary, 2), 'baseline' => $baseline, 'deviation_pct' => $deviation, 'runs' => $past->count()];
            }
        }
        usort($out, fn ($a, $b) => abs($b['deviation_pct']) <=> abs($a['deviation_pct']));
        return $out;
    }

    private static function names($resortId, array $ids)
    {
        return DB::table('employees as e')->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->where('e.resort_id', $resortId)->whereIn('e.id', $ids)
            ->get(['e.id', 'e.Emp_id', DB::raw("TRIM(CONCAT(COALESCE(ra.first_name, ''), ' ', COALESCE(ra.last_name, ''))) as name")])
            ->keyBy('id');
    }
}

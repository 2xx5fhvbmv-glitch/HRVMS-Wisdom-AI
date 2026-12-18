<?php

namespace App\Services\Payroll;

use App\Helpers\Common;
use App\Models\Payroll;
use App\Services\Ai\AiNarrative;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Wave C part 2a: plain-English commentary on one payroll run — totals vs the previous approved/locked run of the
 * same category, plus the PayrollChecks::anomalies() outliers. Numbers are computed here; AI (payroll.commentary,
 * queued + cached via AiNarrative) only rephrases them. Shown on the Payroll dashboard and the run's Review step.
 */
class PayrollCommentary
{
    /** null when the payroll module is off for the resort. @return array{text:string, bullets:array, ai:bool, facts:array}|null */
    public static function forRun(Payroll $payroll): ?array
    {
        $rid = (int) $payroll->resort_id;
        if (!Common::moduleEnabled($rid, 'payroll')) {
            return null;
        }
        $facts = self::facts($payroll);
        [$fallback, $bullets] = self::fallback($facts);
        return AiNarrative::narrate('payroll.commentary', $rid,
            'Write a short commentary on this payroll run for the HR and Finance team: how total net pay moved against the previous run, and which employees look unusual and should be checked before approval (refer to them by employee code).',
            $facts, $fallback, $bullets) + ['facts' => $facts];
    }

    /** The run the dashboard comments on: the newest Permanent draft / pending run, else the newest approved / locked one. */
    public static function dashboardRun(int $resortId): ?Payroll
    {
        $base = fn () => Payroll::where('resort_id', $resortId)->where('payroll_category', 'Permanent')->whereHas('reviews');
        return $base()->whereIn('status', ['draft', 'pending_approval'])->orderByDesc('end_date')->first()
            ?? $base()->whereIn('status', ['approved', 'locked'])->orderByDesc('end_date')->first();
    }

    public static function facts(Payroll $payroll): array
    {
        $cur = DB::table('payroll_reviews')->where('payroll_id', $payroll->id)->selectRaw('COUNT(*) as n, COALESCE(SUM(net_salary), 0) as total')->first();
        $prev = Payroll::where('resort_id', $payroll->resort_id)->where('id', '!=', $payroll->id)
            ->where('payroll_category', $payroll->payroll_category)->whereIn('status', ['approved', 'locked'])
            ->whereDate('end_date', '<', Carbon::parse($payroll->start_date)->toDateString())
            ->orderByDesc('end_date')->first();
        $prevAgg = $prev ? DB::table('payroll_reviews')->where('payroll_id', $prev->id)->selectRaw('COUNT(*) as n, COALESCE(SUM(net_salary), 0) as total')->first() : null;

        $total = round((float) $cur->total, 2);
        $prevTotal = $prevAgg ? round((float) $prevAgg->total, 2) : null;
        $anomalies = PayrollChecks::anomalies($payroll);

        return [
            'period'               => Carbon::parse($payroll->start_date)->format('d M Y') . ' to ' . Carbon::parse($payroll->end_date)->format('d M Y'),
            'category'             => (string) $payroll->payroll_category,
            'status'               => (string) $payroll->status,
            'employees'            => (int) $cur->n,
            'total_net'            => $total,
            'previous_period'      => $prev ? Carbon::parse($prev->start_date)->format('d M Y') . ' to ' . Carbon::parse($prev->end_date)->format('d M Y') : null,
            'previous_employees'   => $prevAgg ? (int) $prevAgg->n : null,
            'previous_total_net'   => $prevTotal,
            'change_pct'           => $prevTotal ? round(($total - $prevTotal) / $prevTotal * 100, 1) : null,
            'anomaly_threshold_pct' => (float) \App\Services\Policy\PolicyResolver::get('payroll.anomaly_threshold_pct', null, null, (int) $payroll->resort_id),
            'anomaly_count'        => count($anomalies),
            'anomalies_higher'     => count(array_filter($anomalies, fn ($a) => $a['deviation_pct'] > 0)),
            'anomalies_lower'      => count(array_filter($anomalies, fn ($a) => $a['deviation_pct'] < 0)),
            // codes only: names are not needed to phrase this and are not sent to the AI
            'top_anomalies'        => array_map(fn ($a) => ['emp_code' => $a['emp_id'], 'net' => $a['net'], 'usual_net' => $a['baseline'], 'deviation_pct' => $a['deviation_pct']], array_slice($anomalies, 0, 5)),
        ];
    }

    /** @return array{0:string, 1:array} computed sentence + bullets (shown until / unless the AI answer arrives) */
    public static function fallback(array $f): array
    {
        $n = fn ($v) => number_format((float) $v, 2);
        $text = "Net pay for {$f['period']}: {$n($f['total_net'])} across {$f['employees']} employee" . ($f['employees'] == 1 ? '' : 's');
        if ($f['change_pct'] !== null) {
            $text .= ', ' . ($f['change_pct'] >= 0 ? '+' : '') . $f['change_pct'] . "% vs the previous run ({$n($f['previous_total_net'])}, {$f['previous_employees']} employees)";
        }
        $text .= '.';
        $bullets = [];
        if ($f['anomaly_count'] > 0) {
            $text .= " {$f['anomaly_count']} employee" . ($f['anomaly_count'] == 1 ? ' is' : 's are') . " more than {$f['anomaly_threshold_pct']}% from their usual net pay ({$f['anomalies_higher']} higher, {$f['anomalies_lower']} lower).";
            foreach ($f['top_anomalies'] as $a) {
                $bullets[] = "{$a['emp_code']}: {$n($a['net'])} vs usual {$n($a['usual_net'])} (" . ($a['deviation_pct'] > 0 ? '+' : '') . "{$a['deviation_pct']}%)";
            }
        } else {
            $text .= ' No employee is far from their usual net pay.';
        }
        return [$text, $bullets];
    }
}

<?php

namespace App\Services\Compliance;

use App\Models\Compliance;
use App\Services\Ai\AiNarrative;
use App\Services\Policy\PolicyResolver;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Wave C 2b: deterministic compliance risk. Per open issue:
 *   score = severity weight × age factor × repeat factor × legal exposure
 *   - severity weight: compliance.risk_severity_weights[severity] (severity_ai, else the rule's default severity)
 *   - age factor: 1 + min(days open, cap) / cap, days counted from the first still-open report of this rule for this
 *     employee (the check files a new row each day), cap = compliance.risk_age_cap_days
 *   - repeat factor: 1 + 0.25 × min(times this rule was closed for this employee in the last 180 days, 4)
 *   - exposure: compliance.risk_rule_exposure[rule] (default 1.0)
 * AI only phrases a "top risks this week" summary over the top-N scored issues (AiNarrative: queued, cached by hash,
 * numbers checked against the facts); the computed bullets show until then.
 */
class RiskScore
{
    /** @return array<int, array{score: float, severity: string, days: int, repeats: int, exposure: float}> keyed by compliances.id */
    public static function score(int $resortId, Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }
        $weights = (array) PolicyResolver::get('compliance.risk_severity_weights', null, null, $resortId);
        $exposure = (array) PolicyResolver::get('compliance.risk_rule_exposure', null, null, $resortId);
        $cap = max(1, (int) PolicyResolver::get('compliance.risk_age_cap_days', null, null, $resortId));
        $empIds = $rows->pluck('employee_id')->filter()->unique()->values()->all();
        $key = fn ($emp, $rule) => $emp . '|' . trim((string) $rule);

        $firstSeen = DB::table('compliances')->where('resort_id', $resortId)->where('Dismissal_status', 'Pending')->whereNull('deleted_at')
            ->whereIn('employee_id', $empIds)->groupBy('employee_id', 'compliance_breached_name')
            ->selectRaw('employee_id, compliance_breached_name, MIN(reported_on) as first_seen')->get()
            ->mapWithKeys(fn ($r) => [$key($r->employee_id, $r->compliance_breached_name) => $r->first_seen]);
        // A closed breach = one resolution day (daily duplicate rows close together).
        $repeats = DB::table('compliances')->where('resort_id', $resortId)->whereIn('Dismissal_status', ['Resolved', 'Rejected'])->whereNull('deleted_at')
            ->whereIn('employee_id', $empIds)->where('updated_at', '>=', now()->subDays(180))
            ->groupBy('employee_id', 'compliance_breached_name')
            ->selectRaw('employee_id, compliance_breached_name, COUNT(DISTINCT DATE(updated_at)) as n')->get()
            ->mapWithKeys(fn ($r) => [$key($r->employee_id, $r->compliance_breached_name) => (int) $r->n]);

        $out = [];
        foreach ($rows as $row) {
            $rule = trim((string) $row->compliance_breached_name);
            $k = $key($row->employee_id, $rule);
            $severity = trim((string) $row->severity_ai) ?: Compliance::defaultSeverity($rule);
            $since = $firstSeen[$k] ?? $row->getRawOriginal('reported_on') ?? $row->getRawOriginal('created_at');
            $days = $since ? max(0, (int) Carbon::parse($since)->startOfDay()->diffInDays(now()->startOfDay(), false)) : 0;
            $rep = (int) ($repeats[$k] ?? 0);
            $exp = (float) ($exposure[$rule] ?? 1.0);
            $score = (float) ($weights[$severity] ?? 3) * (1 + min($days, $cap) / $cap) * (1 + 0.25 * min($rep, 4)) * $exp;
            $out[(int) $row->id] = ['score' => round($score, 1), 'severity' => $severity, 'days' => $days, 'repeats' => $rep, 'exposure' => $exp];
        }
        return $out;
    }

    /**
     * The dashboard card: top-N issues, risk per employee and per department, plus the summary bullets (AI when a
     * queued answer is stored, computed until then). $rows must have employee.department / employee.resortAdmin loaded.
     */
    public static function card(int $resortId, Collection $rows): array
    {
        // The check files a new row each day for a breach still open: count each employee + rule once (newest row).
        $rows = $rows->sortByDesc('id')->unique(fn ($r) => $r->employee_id . '|' . trim((string) $r->compliance_breached_name))->values();
        $scores = self::score($resortId, $rows);
        $top = $rows->filter(fn ($r) => isset($scores[$r->id]))->sortByDesc(fn ($r) => $scores[$r->id]['score'])
            ->take(max(1, (int) PolicyResolver::get('compliance.risk_top_n', null, null, $resortId)))->values();
        $byDept = [];
        $byEmployee = [];
        foreach ($rows as $r) {
            if (!isset($scores[$r->id])) {
                continue;
            }
            $dept = optional(optional($r->employee)->department)->name ?: 'No department';
            $byDept[$dept] = round(($byDept[$dept] ?? 0) + $scores[$r->id]['score'], 1);
            $name = trim(optional(optional($r->employee)->resortAdmin)->first_name . ' ' . optional(optional($r->employee)->resortAdmin)->last_name) ?: '—';
            $byEmployee[$name] = round(($byEmployee[$name] ?? 0) + $scores[$r->id]['score'], 1);
        }
        arsort($byDept);
        arsort($byEmployee);

        // Facts for AI: rule, severity, score, age, repeats, department — no names.
        $facts = $top->map(fn ($r) => [
            'rule' => trim((string) $r->compliance_breached_name), 'severity' => $scores[$r->id]['severity'], 'risk_score' => $scores[$r->id]['score'],
            'days_open' => $scores[$r->id]['days'], 'times_seen_before' => $scores[$r->id]['repeats'],
            'department' => optional(optional($r->employee)->department)->name ?: 'No department',
        ])->all();
        $fallback = $top->isEmpty() ? 'No open compliance issues.' : 'Highest risk: ' . $facts[0]['rule'] . ' (' . $facts[0]['department'] . ', score ' . $facts[0]['risk_score'] . ').';
        $fallbackBullets = array_map(fn ($f) => "{$f['rule']} — {$f['department']}: score {$f['risk_score']}, open {$f['days_open']} days"
            . ($f['times_seen_before'] ? ", seen {$f['times_seen_before']} time(s) before" : ''), array_slice($facts, 0, 3));
        $summary = $top->isEmpty() ? ['text' => $fallback, 'bullets' => [], 'ai' => false] : AiNarrative::narrate('compliance.top_risks', $resortId,
            'Write the top compliance risks this week for the HR head: 2-3 bullets, most urgent first, each saying what to fix.',
            ['week_of' => now()->startOfWeek()->toDateString(), 'top_issues' => $facts], $fallback, $fallbackBullets);

        return ['scores' => $scores, 'top' => $top, 'departments' => array_slice($byDept, 0, 5, true), 'employees' => array_slice($byEmployee, 0, 5, true), 'summary' => $summary];
    }
}

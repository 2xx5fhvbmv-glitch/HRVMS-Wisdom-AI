<?php

namespace App\Services\Leave;

use App\Helpers\Common;
use App\Models\Employee;
use App\Services\Ai\AiComplete;
use App\Services\Approval\ApprovalChainResolver;
use App\Services\Policy\PolicyResolver;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Wave C applied AI for Leave. Everything that decides or ranks is deterministic (seasonal aggregates and peaks,
 * the approval-card risk signals, the inbox priority score); the AI only writes a short summary of those numbers,
 * queued and cached (AiComplete::queued), and reads an uploaded e-ticket on HR's request.
 */
class LeaveInsights
{
    private const SICK_LIKE = ['sick', 'emerg', 'emmerg'];

    // ---- 6. Seasonal leave patterns ------------------------------------------------------------------------

    /**
     * Approved leave days per month for the last 24 full months, by department and by category, plus peak months
     * (total above mean + 1 standard deviation). $deptIds null = whole resort.
     */
    public static function seasonal(int $resortId, ?array $deptIds = null, ?Carbon $today = null): array
    {
        $end = ($today ?? Carbon::today())->copy()->startOfMonth()->subDay();
        $start = $end->copy()->subMonths(23)->startOfMonth();
        $rows = DB::table('employees_leaves as el')
            ->join('employees as e', 'e.id', '=', 'el.emp_id')
            ->leftJoin('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
            ->leftJoin('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
            ->where('el.resort_id', $resortId)->where('e.resort_id', $resortId)->where('el.status', 'Approved')
            ->whereBetween('el.from_date', [$start->toDateString(), $end->toDateString()])
            ->when($deptIds !== null, fn ($q) => $q->whereIn('e.Dept_id', $deptIds ?: [0]))
            ->selectRaw("DATE_FORMAT(el.from_date, '%Y-%m') ym, COALESCE(rd.name, 'Unknown') dept, COALESCE(lc.leave_type, 'Other') cat, SUM(el.total_days) days")
            ->groupBy('ym', 'dept', 'cat')->get();

        $months = [];
        for ($m = $start->copy(); $m->lte($end); $m->addMonth()) {
            $months[$m->format('Y-m')] = 0.0;
        }
        $byDept = $byCat = [];
        foreach ($rows as $r) {
            $months[$r->ym] = ($months[$r->ym] ?? 0) + (float) $r->days;
            $byDept[$r->dept][$r->ym] = ($byDept[$r->dept][$r->ym] ?? 0) + (float) $r->days;
            $byCat[$r->cat][$r->ym] = ($byCat[$r->cat][$r->ym] ?? 0) + (float) $r->days;
        }
        $values = array_values($months);
        $mean = count($values) ? array_sum($values) / count($values) : 0;
        $sd = count($values) ? sqrt(array_sum(array_map(fn ($v) => ($v - $mean) ** 2, $values)) / count($values)) : 0;
        $peaks = array_keys(array_filter($months, fn ($v) => $v > 0 && $v > $mean + $sd));

        // Calendar-month profile (Jan..Dec averaged over the two years) — what repeats each season.
        $calendar = [];
        foreach ($months as $ym => $v) {
            $calendar[(int) substr($ym, 5, 2)][] = $v;
        }
        $calendar = array_map(fn ($vs) => round(array_sum($vs) / count($vs), 1), $calendar);
        ksort($calendar);
        arsort($calendar);
        $busiest = array_slice(array_keys(array_filter($calendar)), 0, 3);

        $top = fn (array $series) => collect($series)->map(fn ($m) => array_sum($m))->sortDesc()->take(5)->map(fn ($v) => round($v, 1))->all();
        return [
            'from' => $start->format('Y-m'), 'to' => $end->format('Y-m'),
            'months' => array_map(fn ($v) => round($v, 1), $months),
            'total_days' => round(array_sum($values), 1),
            'mean' => round($mean, 1),
            'peaks' => $peaks,
            'busiest_calendar_months' => array_map(fn ($m) => Carbon::create(null, $m, 1)->format('F'), $busiest),
            'top_departments' => $top($byDept),
            'top_categories' => $top($byCat),
            'peak_breakdown' => collect($peaks)->mapWithKeys(fn ($ym) => [$ym => collect($byCat)->map(fn ($s) => round($s[$ym] ?? 0, 1))->filter()->sortDesc()->take(3)->all()])->all(),
        ];
    }

    /** ['bullets' => string[], 'ai' => bool]: AI bullets once the queued job stored them, else computed bullets. */
    public static function seasonalSummary(int $resortId, array $data): array
    {
        $fallback = self::seasonalFallback($data);
        if (!Common::moduleEnabled($resortId, 'leave') || $data['total_days'] <= 0) {
            return ['bullets' => $fallback, 'ai' => false];
        }
        $ai = AiComplete::queued('leave.seasonal_summary', $resortId,
            'You summarise an organization\'s approved leave over the last 24 months for HR. Use only the numbers given. 3-5 short bullets: when leave peaks, which departments and leave types drive it, and what to plan for. No names.',
            json_encode(array_diff_key($data, ['months' => 1]) + ['monthly_days' => $data['months']]), '{"bullets": ["...", "..."]}');
        $bullets = array_values(array_filter(array_map(fn ($b) => is_string($b) ? mb_substr(trim(strip_tags($b)), 0, 240) : '', (array) ($ai['bullets'] ?? []))));
        return $bullets ? ['bullets' => array_slice($bullets, 0, 5), 'ai' => true] : ['bullets' => $fallback, 'ai' => false];
    }

    public static function seasonalFallback(array $data): array
    {
        if ($data['total_days'] <= 0) {
            return ['No approved leave in the last 24 months yet.'];
        }
        $b = ["{$data['total_days']} approved leave days from {$data['from']} to {$data['to']} (about {$data['mean']} a month)."];
        if ($data['busiest_calendar_months']) {
            $b[] = 'Busiest months of the year: ' . implode(', ', $data['busiest_calendar_months']) . '.';
        }
        if ($data['peaks']) {
            $b[] = 'Peak months (well above average): ' . implode(', ', array_map(fn ($ym) => Carbon::createFromFormat('Y-m', $ym)->format('M Y'), $data['peaks'])) . '.';
        }
        if ($data['top_departments']) {
            $b[] = 'Most leave days: ' . collect($data['top_departments'])->take(3)->map(fn ($v, $k) => "{$k} ({$v})")->implode(', ') . '.';
        }
        if ($data['top_categories']) {
            $b[] = 'By type: ' . collect($data['top_categories'])->take(3)->map(fn ($v, $k) => "{$k} ({$v})")->implode(', ') . '.';
        }
        return $b;
    }

    // ---- 7. Risk brief on the leave approval card ------------------------------------------------------

    /**
     * Deterministic signals for one leave (row or model with id, resort_id, emp_id, from_date, to_date, total_days,
     * leave_category_id, status, travel_warnings). Always shown; nothing here calls AI.
     */
    public static function riskSignals($leave): array
    {
        $resortId = (int) $leave->resort_id;
        $from = Carbon::parse($leave->from_date)->toDateString();
        $to = Carbon::parse($leave->to_date)->toDateString();
        $emp = DB::table('employees')->where('resort_id', $resortId)->where('id', $leave->emp_id)->first(['id', 'Dept_id']);
        $signals = [];

        // Team coverage: same-department colleagues away (approved or pending) on overlapping days.
        if ($emp && $emp->Dept_id) {
            $deptSize = DB::table('employees')->where('resort_id', $resortId)->where('Dept_id', $emp->Dept_id)->where('status', 'Active')->count();
            $away = DB::table('employees_leaves as el')->join('employees as e', 'e.id', '=', 'el.emp_id')
                ->where('el.resort_id', $resortId)->where('e.Dept_id', $emp->Dept_id)->where('el.emp_id', '!=', $emp->id)
                ->whereIn('el.status', ['Approved', 'Pending'])->where('el.from_date', '<=', $to)->where('el.to_date', '>=', $from)
                ->distinct()->count('el.emp_id');
            $pct = $deptSize ? (int) round(($away + 1) * 100 / $deptSize) : 0;
            $signals['coverage'] = ['others_away' => $away, 'department_size' => $deptSize, 'percent_away' => $pct,
                'level' => $pct >= 30 ? 'high' : ($away > 0 ? 'medium' : 'low')];
        }

        // Travel gate (W2) result stored on the leave.
        $travel = LeaveTravelGate::stored($leave);
        $signals['travel'] = ['warnings' => $travel, 'text' => $travel ? LeaveTravelGate::describe($travel) : null, 'level' => $travel ? 'high' : 'low'];

        // Balance after this leave (pending leave is not in the balance yet).
        $balance = Common::getEmployeeLeaveBalance($leave->emp_id, $resortId, $leave->leave_category_id)[$leave->leave_category_id]['balance'] ?? null;
        if ($balance !== null) {
            $after = ($leave->status ?? 'Pending') === 'Approved' ? (float) $balance : round((float) $balance - (float) $leave->total_days, 1);
            $signals['balance'] = ['before' => (float) $balance, 'after' => $after, 'level' => $after < 0 ? 'high' : 'low'];
        }

        // Recent sick / emergency pattern: last 90 days, and how many of those touched a weekend.
        $catType = (string) DB::table('leave_categories')->where('id', $leave->leave_category_id)->value('leave_type');
        $sickIds = DB::table('leave_categories')->where('resort_id', $resortId)
            ->where(fn ($q) => collect(self::SICK_LIKE)->each(fn ($k) => $q->orWhere('leave_type', 'like', "%{$k}%")))->pluck('id')->all();
        $recent = DB::table('employees_leaves')->where('resort_id', $resortId)->where('emp_id', $leave->emp_id)->where('id', '!=', $leave->id)
            ->whereIn('leave_category_id', $sickIds ?: [0])->whereIn('status', ['Approved', 'Pending'])
            ->where('from_date', '>=', Carbon::parse($from)->subDays(90)->toDateString())->where('from_date', '<', $from)
            ->get(['from_date', 'to_date', 'total_days']);
        $nearWeekend = $recent->filter(fn ($l) => Carbon::parse($l->from_date)->isMonday() || Carbon::parse($l->to_date)->isFriday()
            || Carbon::parse($l->from_date)->isWeekend() || Carbon::parse($l->to_date)->isWeekend())->count();
        $signals['sick_pattern'] = ['count_90d' => $recent->count(), 'days_90d' => (float) $recent->sum('total_days'), 'near_weekend' => $nearWeekend,
            'this_is_sick' => self::isSickLike($catType), 'level' => $recent->count() >= 3 ? 'high' : ($recent->count() >= 2 ? 'medium' : 'low')];

        // Roster: shifts planned on leave days that are not marked as leave / day off.
        $rostered = DB::table('duty_roster_entries')->where('resort_id', $resortId)->where('Emp_id', $leave->emp_id)
            ->whereBetween('date', [$from, $to])->whereNotIn('Status', ['DayOff', 'FullDayLeave'])->count();
        $signals['roster'] = ['rostered_shifts' => $rostered, 'level' => $rostered > 0 ? 'medium' : 'low'];

        return $signals;
    }

    /** One-line text per signal, for the card and the AI prompt. */
    public static function signalLines(array $s): array
    {
        $lines = [];
        if (isset($s['coverage'])) {
            $lines[] = $s['coverage']['others_away'] . ' other(s) in the department away on these days (' . $s['coverage']['percent_away'] . '% of ' . $s['coverage']['department_size'] . ' incl. this leave).';
        }
        $lines[] = $s['travel']['text'] ? 'Travel documents: ' . $s['travel']['text'] . '.' : 'Travel documents: no issue found.';
        if (isset($s['balance'])) {
            $lines[] = 'Balance: ' . $s['balance']['before'] . ' day(s) now, ' . $s['balance']['after'] . ' after this leave.';
        }
        $lines[] = $s['sick_pattern']['count_90d'] . ' sick/emergency leave(s) in the last 90 days (' . $s['sick_pattern']['days_90d'] . ' days, ' . $s['sick_pattern']['near_weekend'] . ' next to a weekend).';
        $lines[] = $s['roster']['rostered_shifts'] ? $s['roster']['rostered_shifts'] . ' rostered shift(s) fall inside the leave.' : 'No rostered shifts inside the leave.';
        return $lines;
    }

    /** The optional 2-sentence AI brief: stored result or queue it (null meanwhile). No names go to the AI. */
    public static function riskBrief(int $resortId, array $signals): ?string
    {
        if (!Common::moduleEnabled($resortId, 'leave')) {
            return null;
        }
        $ai = AiComplete::queued('leave.risk_brief', $resortId,
            'You brief a manager about to approve or reject a leave request. Two sentences, plain English, based only on the facts given. Do not recommend a decision; point out what matters.',
            implode("\n", self::signalLines($signals)), '{"brief": "two sentences"}');
        $text = is_string($ai['brief'] ?? null) ? trim(strip_tags($ai['brief'])) : '';
        return $text !== '' ? mb_substr($text, 0, 400) : null;
    }

    /** Signals + brief for the web card / API detail. Never throws. */
    public static function riskCard($leave): ?array
    {
        try {
            $signals = self::riskSignals($leave);
            return ['signals' => $signals, 'lines' => self::signalLines($signals), 'brief' => self::riskBrief((int) $leave->resort_id, $signals)];
        } catch (\Throwable $e) {
            \Log::warning("leave risk card failed for leave {$leave->id}: " . $e->getMessage());
            return null;
        }
    }

    /** On leave creation: queue the brief so it is ready when the approver opens the card. Never throws. */
    public static function queueRiskBrief(array $leaveIds): void
    {
        foreach (array_filter($leaveIds) as $id) {
            try {
                $leave = DB::table('employees_leaves')->find($id);
                if ($leave) {
                    self::riskBrief((int) $leave->resort_id, self::riskSignals($leave));
                }
            } catch (\Throwable $e) {
                \Log::warning("leave risk brief queue failed for leave {$id}: " . $e->getMessage());
            }
        }
    }

    // ---- 8. Approval inbox prioritisation --------------------------------------------------------------

    /**
     * Deterministic priority for a Pending leave in an approver's inbox: SLA of the current step (approval chain
     * sla_hours, else the leave.approval_sla_hours policy), start date proximity, travel warnings, sick/emergency.
     * ['score' => 0-100, 'label' => high|medium|low, 'reason' => string].
     */
    public static function priority($leave, ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $score = 0;
        $why = [];
        $step = DB::table('employees_leaves_status')->where('leave_request_id', $leave->id)->where('status', 'Pending')->orderBy('id')->first();
        if ($step) {
            $previous = DB::table('employees_leaves_status')->where('leave_request_id', $leave->id)->where('id', '<', $step->id)->where('status', '!=', 'Pending')->max('updated_at');
            $waited = Carbon::parse($previous ?? $step->created_at)->diffInHours($now, true);
            $sla = self::slaHours($leave, (int) $step->approver_id);
            if ($sla && $waited >= $sla) {
                $score += 40;
                $why[] = 'SLA overdue';
            } elseif ($sla && $waited >= $sla * 0.75) {
                $score += 25;
                $why[] = 'SLA due soon';
            } elseif (!$sla && $waited >= 48) {
                $score += 15;
                $why[] = 'waiting ' . (int) floor($waited / 24) . ' days';
            }
        }
        $days = (int) Carbon::today()->diffInDays(Carbon::parse($leave->from_date)->startOfDay(), false);
        if ($days <= 1) {
            $score += 30;
            $why[] = $days < 0 ? 'already started' : ($days == 0 ? 'starts today' : 'starts tomorrow');
        } elseif ($days <= 3) {
            $score += 20;
            $why[] = "starts in {$days} days";
        } elseif ($days <= 7) {
            $score += 10;
            $why[] = "starts in {$days} days";
        }
        if (LeaveTravelGate::stored($leave)) {
            $score += 15;
            $why[] = 'travel document warning';
        }
        $type = $leave->leave_type ?? DB::table('leave_categories')->where('id', $leave->leave_category_id)->value('leave_type');
        if (self::isSickLike((string) $type)) {
            $score += 10;
            $why[] = 'sick/emergency';
        }
        $score = min(100, $score);
        return ['score' => $score, 'label' => $score >= 50 ? 'high' : ($score >= 20 ? 'medium' : 'low'), 'reason' => $why ? ucfirst(implode(', ', $why)) : 'Routine'];
    }

    private static function slaHours($leave, int $approverId): ?int
    {
        $applicant = Employee::where('resort_id', $leave->resort_id)->find($leave->emp_id);
        if (!$applicant) {
            return null;
        }
        foreach (ApprovalChainResolver::approversFor($applicant, 'leave') ?? [] as $chainStep) {
            if ($chainStep['id'] === $approverId) {
                return $chainStep['sla_hours'] ? (int) $chainStep['sla_hours'] : null;
            }
        }
        try {
            $hours = PolicyResolver::get('leave.approval_sla_hours', $applicant);
        } catch (\Throwable $e) {
            return null;
        }
        return $hours ? (int) $hours : null;
    }

    private static function isSickLike(string $type): bool
    {
        $type = mb_strtolower($type);
        foreach (self::SICK_LIKE as $k) {
            if (str_contains($type, $k)) {
                return true;
            }
        }
        return false;
    }

    // ---- 3. Reading e-tickets -------------------------------------------------------------------------

    /** Read an uploaded ticket (vision, hash-deduped) and compare the passenger with the employee. Suggestions only. */
    public static function readTicket(int $resortId, string $bytes, string $mime, string $name, string $employeeName): ?array
    {
        if (!Common::moduleEnabled($resortId, 'leave')) {
            return null;
        }
        $ai = AiComplete::complete('leave.ticket_read', $resortId,
            'You read airline e-tickets and itineraries. Output only what is printed; null for anything you cannot read. Dates as YYYY-MM-DD, airports as IATA codes when printed.',
            'Read the attached ticket. outbound = first flight leaving, return = the flight coming back (null for one-way).',
            '{"passenger_name": "", "pnr": "", "airline": "", "outbound": {"date": "YYYY-MM-DD", "from": "", "to": "", "flight": ""}, "return": {"date": "YYYY-MM-DD", "from": "", "to": "", "flight": ""}}',
            ['bytes' => $bytes, 'mime' => $mime, 'name' => $name]);
        if (!$ai) {
            return null;
        }
        $str = fn ($v, $n = 60) => is_scalar($v) && trim((string) $v) !== '' ? mb_substr(trim(strip_tags((string) $v)), 0, $n) : null;
        $date = function ($v) {
            try {
                return $v ? Carbon::parse($v)->toDateString() : null;
            } catch (\Throwable $e) {
                return null;
            }
        };
        $leg = fn ($l) => is_array($l) ? ['date' => $date($l['date'] ?? null), 'from' => $str($l['from'] ?? null, 40), 'to' => $str($l['to'] ?? null, 40), 'flight' => $str($l['flight'] ?? null, 20)] : null;
        $passenger = $str($ai['passenger_name'] ?? null, 120);
        // Deterministic name check: every word of the employee's name appears on the ticket (tickets print SURNAME/GIVEN).
        $ticketWords = preg_split('/[^\p{L}]+/u', mb_strtolower((string) $passenger), -1, PREG_SPLIT_NO_EMPTY);
        $empWords = preg_split('/[^\p{L}]+/u', mb_strtolower($employeeName), -1, PREG_SPLIT_NO_EMPTY);
        return [
            'passenger_name' => $passenger,
            'name_matches' => $passenger !== null && $empWords && !array_diff($empWords, $ticketWords),
            'pnr' => $str($ai['pnr'] ?? null, 20) !== null ? strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $ai['pnr'])) : null,
            'airline' => $str($ai['airline'] ?? null, 60),
            'outbound' => $leg($ai['outbound'] ?? null),
            'return' => $leg($ai['return'] ?? null),
        ];
    }
}

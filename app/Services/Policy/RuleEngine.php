<?php

namespace App\Services\Policy;

use App\Helpers\Common;
use App\Models\Employee;
use App\Services\TaskService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Advanced Rules (Phase 4): per-resort condition -> action rules stored in automation_rules.
 * The condition is a FormulaEngine expression over the event's whitelisted fields (no eval, no attribute access);
 * empty = always. Actions are limited to: create_task, notify, set_policy (an employee-scope override of a yes/no
 * policy) and block (leave_applied only: the request is refused with the rule's message).
 * Limits: at most MAX_RULES rules per event, nesting depth MAX_DEPTH (an action that raises another event), and the
 * same rule never fires twice for the same subject inside one chain (cycle guard). Every match is logged in
 * automation_rule_runs; edits are audited in policy_tool_audits.
 */
class RuleEngine
{
    public const MAX_RULES = 25;
    public const MAX_DEPTH = 3;
    public const MAX_ACTIONS = 5;

    /** Fields each event exposes to conditions (all numeric or yes/no). */
    private const COMMON = ['rank', 'dept_id', 'division_id', 'is_expat', 'tenure_months', 'on_probation'];
    public const EVENTS = [
        'leave_applied'      => [...self::COMMON, 'leave_days', 'leave_category_id', 'days_until_start'],
        'employee_created'   => self::COMMON,
        'document_expiring'  => [...self::COMMON, 'days_to_expiry', 'is_visa', 'is_work_permit'],
        'attendance_anomaly' => [...self::COMMON, 'no_shows_30d'],
    ];
    public const ACTIONS = ['create_task', 'notify', 'set_policy', 'block'];
    public const TARGETS = ['hr_head', 'manager', 'employee'];

    private static int $depth = 0;
    private static array $seen = [];

    /* ------------------------------------------------------------------ editing */

    /** Validate rule input; returns the cleaned row. */
    public static function validate(array $in): array
    {
        $event = (string) ($in['event'] ?? '');
        if (!isset(self::EVENTS[$event])) {
            throw ValidationException::withMessages(['event' => 'Choose an event.']);
        }
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 150) {
            throw ValidationException::withMessages(['name' => 'Give the rule a name (up to 150 characters).']);
        }
        $condition = trim((string) ($in['condition'] ?? ''));
        if ($condition !== '' && ($err = FormulaEngine::validate($condition, self::EVENTS[$event]))) {
            throw ValidationException::withMessages(['condition' => $err]);
        }
        $actions = is_string($in['actions'] ?? null) ? json_decode($in['actions'], true) : ($in['actions'] ?? null);
        if (!is_array($actions) || !$actions || count($actions) > self::MAX_ACTIONS) {
            throw ValidationException::withMessages(['actions' => 'Add 1 to ' . self::MAX_ACTIONS . ' actions.']);
        }
        $clean = [];
        foreach (array_values($actions) as $i => $a) {
            $type = $a['type'] ?? null;
            $msg = trim((string) ($a['message'] ?? $a['title'] ?? ''));
            $bad = fn (string $m) => throw ValidationException::withMessages(["actions.$i" => $m]);
            match ($type) {
                'create_task' => ($msg === '' || !in_array($a['assign_to'] ?? null, self::TARGETS, true)) ? $bad('A task needs a title and who gets it.') : null,
                'notify'      => ($msg === '' || !in_array($a['to'] ?? null, self::TARGETS, true)) ? $bad('A notification needs a message and who gets it.') : null,
                'block'       => ($event !== 'leave_applied' || $msg === '') ? $bad('Block is only for "leave applied" and needs a message.') : null,
                'set_policy'  => (DB::table('policy_definitions')->where('key', $a['policy_key'] ?? '')->value('value_type') !== 'bool')
                    ? $bad('Set policy works on yes/no policies only.') : null,
                default       => $bad('Unknown action.'),
            };
            $clean[] = array_filter([
                'type' => $type, 'message' => mb_substr($msg, 0, 300) ?: null,
                'assign_to' => $a['assign_to'] ?? null, 'to' => $a['to'] ?? null, 'priority' => in_array($a['priority'] ?? null, ['low', 'normal', 'high', 'urgent'], true) ? $a['priority'] : null,
                'policy_key' => $type === 'set_policy' ? $a['policy_key'] : null,
                'value' => $type === 'set_policy' ? (bool) filter_var($a['value'] ?? true, FILTER_VALIDATE_BOOLEAN) : null,
            ], fn ($v) => $v !== null);
        }
        return ['name' => $name, 'event' => $event, 'condition' => $condition ?: null, 'actions' => $clean,
            'is_active' => filter_var($in['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN), 'priority' => max(0, min(999, (int) ($in['priority'] ?? 100)))];
    }

    public static function save(int $resortId, array $in, ?int $id = null): int
    {
        $row = self::validate($in);
        $data = ['name' => $row['name'], 'event' => $row['event'], 'condition' => $row['condition'], 'actions' => json_encode($row['actions']),
            'is_active' => $row['is_active'], 'priority' => $row['priority'], 'updated_at' => now()];
        if ($id) {
            $before = DB::table('automation_rules')->where('resort_id', $resortId)->where('id', $id)->first();
            abort_unless($before, 404, 'Rule not found.');
            DB::table('automation_rules')->where('id', $id)->update($data);
            PolicyAdmin::audit($resortId, 'rule', $id, 'update', (array) $before, $data);
            return $id;
        }
        if (DB::table('automation_rules')->where('resort_id', $resortId)->where('event', $row['event'])->count() >= self::MAX_RULES) {
            throw ValidationException::withMessages(['event' => 'At most ' . self::MAX_RULES . ' rules per event.']);
        }
        $id = DB::table('automation_rules')->insertGetId($data + ['resort_id' => $resortId, 'created_by' => PolicyAdmin::actor()[1], 'created_at' => now()]);
        PolicyAdmin::audit($resortId, 'rule', $id, 'create', null, $data);
        return $id;
    }

    public static function delete(int $resortId, int $id): void
    {
        $row = DB::table('automation_rules')->where('resort_id', $resortId)->where('id', $id)->first();
        abort_unless($row, 404, 'Rule not found.');
        DB::table('automation_rules')->where('id', $id)->delete();
        PolicyAdmin::audit($resortId, 'rule', $id, 'delete', (array) $row, null);
    }

    /* ------------------------------------------------------------------ evaluating */

    /**
     * Model hooks fire rules only for a real user action: an HTTP request with a matched route. Queue workers,
     * imports (Resort Data Setup), seeders and artisan commands have no route and are skipped. (Checked by route
     * rather than runningInConsole(), which is also true for every HTTP test.) rules:daily-events calls fire() directly.
     */
    public static function userAction(): bool
    {
        return (bool) request()?->route();
    }

    /** The condition fields for $employee (+ event extras). */
    public static function fields(Employee $e, array $extra = []): array
    {
        $joined = $e->joining_date ? Carbon::parse($e->joining_date) : null;
        return [
            'rank' => (int) $e->rank, 'dept_id' => (int) $e->Dept_id, 'division_id' => (int) $e->division_id,
            'is_expat' => Common::isExpat($e), 'tenure_months' => $joined ? (int) $joined->diffInMonths(now(), true) : 0,
            'on_probation' => in_array($e->probation_status, ['Active', 'Extended'], true),
        ] + $extra;
    }

    /**
     * Fire $event for $employee. $mode 'check' only evaluates block rules and returns the first block message (or
     * null); 'run' runs every other action. $subjectKey identifies what fired it (e.g. "leave:12"); with $once the
     * rule is skipped when it already ran for this subject (daily events). Never throws in 'run' mode.
     */
    public static function fire(string $event, Employee $employee, array $extra, string $subjectKey, string $mode = 'run', bool $once = false): ?string
    {
        if (!isset(self::EVENTS[$event]) || self::$depth >= self::MAX_DEPTH) {
            return null;
        }
        $rules = DB::table('automation_rules')->where('resort_id', $employee->resort_id)->where('event', $event)->where('is_active', 1)
            ->orderBy('priority')->orderBy('id')->limit(self::MAX_RULES)->get();
        if ($rules->isEmpty()) {
            return null;
        }
        $vars = array_intersect_key(self::fields($employee, $extra), array_flip(self::EVENTS[$event]));
        $vars += array_fill_keys(self::EVENTS[$event], 0);

        self::$depth++;
        try {
            foreach ($rules as $rule) {
                $actions = json_decode($rule->actions, true) ?: [];
                $blocks = array_values(array_filter($actions, fn ($a) => $a['type'] === 'block'));
                if ($mode === 'check' ? !$blocks : count($blocks) === count($actions)) {
                    continue;
                }
                $seenKey = $rule->id . '|' . $subjectKey . '|' . $mode;
                if (isset(self::$seen[$seenKey])) {
                    continue;   // cycle guard
                }
                if ($once && DB::table('automation_rule_runs')->where('rule_id', $rule->id)->where('subject_key', $subjectKey)->exists()) {
                    continue;
                }
                try {
                    $match = !$rule->condition || (bool) FormulaEngine::evaluate($rule->condition, $vars);
                } catch (\InvalidArgumentException $ex) {
                    \Log::warning("Rule {$rule->id} condition skipped: " . $ex->getMessage());
                    continue;
                }
                if (!$match) {
                    continue;
                }
                self::$seen[$seenKey] = true;
                if ($mode === 'check') {
                    self::log($rule, $employee, $subjectKey, ['blocked' => $blocks[0]['message']]);
                    return $blocks[0]['message'];
                }
                $done = [];
                foreach ($actions as $a) {
                    if ($a['type'] !== 'block') {
                        $done[] = self::act($a, $rule, $employee, $event);
                    }
                }
                self::log($rule, $employee, $subjectKey, $done);
            }
        } catch (\Throwable $ex) {
            \Log::warning("RuleEngine {$event} failed: " . $ex->getMessage());
        } finally {
            self::$depth--;
            if (self::$depth === 0) {
                self::$seen = [];
            }
        }
        return null;
    }

    private static function act(array $a, object $rule, Employee $e, string $event): array
    {
        try {
            $name = $e->resortAdmin->full_name ?? ('Employee #' . $e->Emp_id);
            $text = str_replace(['{name}', '{event}', '{rule}'], [$name, str_replace('_', ' ', $event), $rule->name], (string) ($a['message'] ?? ''));
            $target = fn (string $t) => match ($t) {
                'employee' => $e->id,
                // never a manager id from another resort (bad data must not let a rule notify outside this resort)
                'manager'  => Employee::where('resort_id', $e->resort_id)->whereKey((int) $e->reporting_to)->value('id')
                    ?: Common::FindResortHR((int) $e->resort_id)?->id,
                default    => Common::FindResortHR((int) $e->resort_id)?->id,
            };
            switch ($a['type']) {
                case 'create_task':
                    $to = $target($a['assign_to']);
                    if ($to) {
                        TaskService::create(['resort_id' => $e->resort_id, 'assigned_to' => (int) $to, 'title' => mb_substr($text, 0, 191),
                            'description' => 'Raised by rule "' . $rule->name . '" (' . str_replace('_', ' ', $event) . ').',
                            'priority' => $a['priority'] ?? 'normal', 'source_type' => 'rule_' . $rule->id, 'source_id' => $e->id]);
                    }
                    return ['create_task' => $to];
                case 'notify':
                    $to = $a['to'] === 'hr' || $a['to'] === 'hr_head' ? Common::getResortHrEmployeeIds($e->resort_id) : array_filter([$target($a['to'])]);
                    if ($to) {
                        Common::notifyEmployees($e->resort_id, array_values(array_map('intval', $to)), $rule->name, $text, 'Rules', $e->id, 'automation-rule');
                    }
                    return ['notify' => count($to)];
                case 'set_policy':
                    DB::table('policy_values')->insert(['resort_id' => $e->resort_id, 'policy_key' => $a['policy_key'], 'scope_type' => 'employee',
                        'scope_id' => (string) $e->id, 'value' => json_encode((bool) $a['value']), 'version' => 1 + (int) DB::table('policy_values')
                            ->where('resort_id', $e->resort_id)->where('policy_key', $a['policy_key'])->where('scope_type', 'employee')
                            ->where('scope_id', (string) $e->id)->max('version'), 'created_at' => now(), 'updated_at' => now()]);
                    PolicyResolver::flush();
                    return ['set_policy' => $a['policy_key']];
            }
        } catch (\Throwable $ex) {
            \Log::warning("Rule {$rule->id} action {$a['type']} failed: " . $ex->getMessage());
            return [$a['type'] => 'failed'];
        }
        return [];
    }

    private static function log(object $rule, Employee $e, string $subjectKey, array $outcome): void
    {
        DB::table('automation_rule_runs')->insert(['resort_id' => $e->resort_id, 'rule_id' => $rule->id, 'event' => $rule->event,
            'employee_id' => $e->id, 'subject_key' => mb_substr($subjectKey, 0, 100), 'outcome' => json_encode($outcome), 'created_at' => now()]);
    }

    /* ------------------------------------------------------------------ daily events */

    /**
     * Daily (rules:daily-events), only for resorts with active rules for the event: document_expiring for visas and
     * work permits expiring within 90 days (once per document + expiry date), attendance_anomaly for yesterday's
     * no-shows (rostered, not on leave / day off, no punch; once per employee + day). Returns events fired.
     */
    public static function daily(?Carbon $today = null): int
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $fired = 0;
        $resorts = fn (string $ev) => DB::table('automation_rules')->where('event', $ev)->where('is_active', 1)->distinct()->pluck('resort_id');

        foreach ($resorts('document_expiring') as $resortId) {
            Employee::with('resortAdmin')->where('resort_id', $resortId)->where('status', 'Active')
                ->where(fn ($q) => $q->whereBetween('visa_expiry_date', [$today, $today->copy()->addDays(90)])
                    ->orWhereBetween('work_permit_expiry_date', [$today, $today->copy()->addDays(90)]))
                ->lazyById()->each(function (Employee $e) use ($today, &$fired) {
                    foreach (['visa_expiry_date' => 'visa', 'work_permit_expiry_date' => 'work_permit'] as $col => $doc) {
                        if (!$e->{$col} || ($d = Carbon::parse($e->{$col}))->lt($today) || $d->gt($today->copy()->addDays(90))) {
                            continue;
                        }
                        self::fire('document_expiring', $e, ['days_to_expiry' => (int) $today->diffInDays($d, true),
                            'is_visa' => $doc === 'visa', 'is_work_permit' => $doc === 'work_permit'], "{$doc}:{$e->id}:" . $d->toDateString(), 'run', true);
                        $fired++;
                    }
                });
        }

        $yesterday = $today->copy()->subDay()->toDateString();
        foreach ($resorts('attendance_anomaly') as $resortId) {
            $noShows = DB::table('duty_roster_entries as r')
                ->where('r.resort_id', $resortId)->whereDate('r.date', $yesterday)
                ->whereNotIn('r.Status', ['DayOff', 'FullDayLeave', 'HalfDayLeave', 'ShortLeave', 'Sick'])
                ->whereNotExists(fn ($q) => $q->from('parent_attendaces as a')->whereColumn('a.Emp_id', 'r.Emp_id')->whereDate('a.date', $yesterday))
                ->distinct()->pluck('r.Emp_id');
            foreach (Employee::with('resortAdmin')->where('resort_id', $resortId)->whereIn('id', $noShows)->get() as $e) {
                $count = DB::table('duty_roster_entries as r')->where('r.Emp_id', $e->id)
                    ->whereBetween('r.date', [$today->copy()->subDays(30)->toDateString(), $yesterday])
                    ->whereNotIn('r.Status', ['DayOff', 'FullDayLeave', 'HalfDayLeave', 'ShortLeave', 'Sick'])
                    ->whereNotExists(fn ($q) => $q->from('parent_attendaces as a')->whereColumn('a.Emp_id', 'r.Emp_id')->whereColumn('a.date', 'r.date'))
                    ->count();
                self::fire('attendance_anomaly', $e, ['no_shows_30d' => $count], "noshow:{$e->id}:{$yesterday}", 'run', true);
                $fired++;
            }
        }
        return $fired;
    }
}

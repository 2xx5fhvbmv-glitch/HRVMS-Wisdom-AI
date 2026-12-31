<?php

namespace App\Services\Payroll;

use App\Helpers\Common;
use App\Models\Employee;
use App\Models\Payroll;
use App\Models\ResortBenifitGrid;
use App\Models\ResortSiteSettings;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * N3: the Ramadan allowance. HR confirms it in a payroll run (or a final settlement); nothing is ever added by the
 * system. Who may get it and how much comes from the Benefit Grid only; HR's filters can only take people out.
 * Confirmed rows live in ramadan_allowances (one per employee per Ramadan — unique key) and the payroll
 * calculation reads them from there. Taxable, not pensionable.
 */
class RamadanAllowance
{
    public const LABEL = 'Ramadan Allowance';
    /** Below this a Maldivian's allowance needs a warning (Employment Act; to be legally confirmed). */
    public const LOCAL_MINIMUM_MVR = 3000;
    public const FILTERS = ['all' => 'Everyone the grid includes', 'muslim' => 'Muslims only', 'local' => 'Locals only', 'local_muslim' => 'Local Muslims only'];

    /** Up to the next cent: MVR 3,000 converted to USD 194.55 is worth MVR 2,999.96, just under the legal minimum. */
    public static function cents(float $amount): float
    {
        return ceil(round($amount * 100, 4)) / 100;
    }

    /**
     * The Ramadan whose first day is nearest to $date: ['year' => Hijri year, 'starts' => Carbon].
     * Worked out with the tabular Islamic calendar, so there is no web lookup that can fail; the real first day
     * can move by a day or two with the moon sighting.
     */
    public static function nearest(Carbon $date): array
    {
        $best = null;
        $guess = (int) round(($date->year - 622) * 33 / 32);
        foreach (range($guess - 2, $guess + 2) as $year) {
            $julianDay = intdiv(11 * $year + 3, 30) + 354 * $year + 30 * 9 - 4 + 1 + 1948440 - 385;
            $starts = Carbon::create(1970, 1, 1)->startOfDay()->addDays($julianDay - 2440588);
            $gap = abs($starts->diffInDays($date, false));
            if ($best === null || $gap < $best['gap']) {
                $best = ['year' => $year, 'starts' => $starts, 'gap' => $gap];
            }
        }
        return ['year' => $best['year'], 'starts' => $best['starts']];
    }

    /** This run's Ramadan, and whether it is the last run that pays before it starts. */
    public static function forRun(Payroll $payroll): array
    {
        $end = Carbon::parse($payroll->end_date)->startOfDay();
        $r = self::nearest($end);
        return $r + ['due' => $r['starts']->gt($end) && $r['starts']->lte($end->copy()->addMonthNoOverflow())];
    }

    public static function gridDefinesOne(int $resortId): bool
    {
        return ResortBenifitGrid::where('resort_id', $resortId)->where('status', 'Active')->where('ramadan_bonus', '>', 0)->exists();
    }

    /**
     * One row per employee: status 'eligible' (the grid gives it), 'attention' (something is missing) or
     * 'not_covered' (the grid leaves them out). $payrollId / $settlementId = the document being edited, whose own
     * rows do not count as "already paid".
     */
    public static function rows(int $resortId, array $employeeIds, int $year, ?int $payrollId = null, ?int $settlementId = null): Collection
    {
        $rate = (float) (ResortSiteSettings::where('resort_id', $resortId)->value('DollertoMVR') ?: 15.42);
        $grids = ResortBenifitGrid::where('resort_id', $resortId)->where('status', 'Active')->orderBy('id')->get()->unique('emp_grade')->keyBy('emp_grade');
        $grades = DB::table('resort_benefit_grade_levels')->where('resort_id', $resortId)->pluck('name', 'id');
        $taken = DB::table('ramadan_allowances as r')->leftJoin('payroll as p', 'p.id', '=', 'r.payroll_id')
            ->whereIn('r.employee_id', $employeeIds ?: [0])->where('r.hijri_year', $year)
            ->get(['r.employee_id', 'r.payroll_id', 'r.final_settlement_id', 'p.start_date', 'p.end_date'])->keyBy('employee_id');

        return Employee::with(['resortAdmin', 'department'])->where('resort_id', $resortId)->whereIn('id', $employeeIds ?: [0])->get()
            ->map(function ($e) use ($resortId, $rate, $grids, $grades, $taken, $payrollId, $settlementId) {
                $grade = Common::resolveEmpGrade($resortId, $e->rank, $e->benefit_grid_level);
                $grid = $grade ? ($grids[$grade] ?? null) : null;
                $religion = in_array((string) $e->religion, ['0', '1'], true) ? (string) $e->religion : null;
                $residency = Common::residencyType($e);
                $amount = round((float) ($grid->ramadan_bonus ?? 0), 2);
                $currency = ($grid->ramadan_bonus_currency ?? 'MVR') === 'USD' ? 'USD' : 'MVR';
                $rule = $grid->ramadan_bonus_eligibility ?? null;
                [$status, $reason] = match (true) {
                    !$grid => ['attention', 'No benefit grid for this grade'],
                    $amount <= 0 => ['attention', 'No Ramadan amount set in the benefit grid'],
                    !in_array($rule, ['all', 'all_muslim', 'local_muslim', 'all_local'], true) => ['attention', 'The benefit grid does not say who gets it'],
                    in_array($rule, ['local_muslim', 'all_local'], true) && $residency === null => ['attention', 'Nationality missing'],
                    in_array($rule, ['local_muslim', 'all_local'], true) && $residency !== 'local' => ['not_covered', ''],
                    in_array($rule, ['all_muslim', 'local_muslim'], true) && $religion === null => ['attention', 'Religion missing'],
                    in_array($rule, ['all_muslim', 'local_muslim'], true) && $religion !== '1' => ['not_covered', ''],
                    default => ['eligible', ''],
                };
                $claim = $taken[$e->id] ?? null;
                if ($status === 'eligible' && $claim && !($payrollId && (int) $claim->payroll_id === $payrollId)
                    && !($settlementId && (int) $claim->final_settlement_id === $settlementId)) {
                    $status = 'attention';
                    $reason = 'Already in ' . ($claim->payroll_id
                        ? 'the payroll ' . Carbon::parse($claim->start_date)->format('d M Y') . ' to ' . Carbon::parse($claim->end_date)->format('d M Y')
                        : 'a final settlement') . ' for this Ramadan';
                }
                return [
                    'id' => $e->id, 'emp_id' => $e->Emp_id,
                    'name' => trim(($e->resortAdmin->first_name ?? '') . ' ' . ($e->resortAdmin->last_name ?? '')),
                    'dept_id' => (int) $e->Dept_id, 'department' => $e->department->name ?? '',
                    'grade' => $grades[$grade] ?? (config('settings.Position_Rank.' . (int) $e->rank) ?: ''),
                    'nationality' => (string) $e->nationality, 'religion' => $religion, 'local' => $residency === 'local',
                    'amount' => $amount, 'currency' => $currency,
                    'amount_mvr' => round($currency === 'USD' ? $amount * $rate : $amount, 2),
                    'status' => $status, 'reason' => $reason,
                ];
            })->values();
    }

    /** HR's filter: it only takes people out of the grid's list, never adds anyone. */
    public static function passes(array $row, array $filters): bool
    {
        $who = $filters['who'] ?? 'all';
        return (!in_array($who, ['muslim', 'local_muslim'], true) || $row['religion'] === '1')
            && (!in_array($who, ['local', 'local_muslim'], true) || $row['local'])
            && (empty($filters['departments']) || in_array($row['dept_id'], array_map('intval', $filters['departments']), true));
    }

    /**
     * Store HR's selection for a draft run, replacing an earlier one. $chosen (what HR saw ticked) must be exactly
     * grid list − filter − unticked; amounts always come from the grid. Returns an error message or null.
     * The caller owns the transaction.
     */
    public static function confirm(Payroll $payroll, array $employeeIds, array $filters, array $reasons, array $chosen, ?int $adminId): ?string
    {
        $year = self::forRun($payroll)['year'];
        $eligible = self::rows((int) $payroll->resort_id, $employeeIds, $year, (int) $payroll->id)->where('status', 'eligible');
        $chosen = array_map('intval', $chosen);
        $give = collect();
        $leftOut = [];
        foreach ($eligible as $row) {
            $reason = trim((string) ($reasons[$row['id']] ?? ''));
            if (!self::passes($row, $filters)) {
                $reason = 'Not in the filter';
            } elseif (in_array($row['id'], $chosen, true)) {
                $give->push($row);
                continue;
            } elseif (mb_strlen($reason) < 3) {
                return "Give a reason for leaving out {$row['name']} ({$row['emp_id']}).";
            }
            $leftOut[] = ['id' => $row['id'], 'emp_id' => $row['emp_id'], 'name' => $row['name'], 'local' => $row['local'], 'reason' => mb_substr($reason, 0, 300)];
        }
        if (array_diff($chosen, $give->pluck('id')->all())) {
            return 'The list has changed since you opened it. Close it, open it again and check who is included.';
        }
        if ($give->isEmpty()) {
            return 'Nobody is selected. To take the allowance out of this run, use Remove.';
        }

        self::remove($payroll, $adminId);
        DB::table('ramadan_allowances')->insert($give->map(fn ($r) => [
            'resort_id' => $payroll->resort_id, 'employee_id' => $r['id'], 'hijri_year' => $year, 'payroll_id' => $payroll->id,
            'amount' => $r['amount'], 'currency' => $r['currency'], 'created_by' => $adminId, 'created_at' => now(), 'updated_at' => now(),
        ])->all());
        DB::table('ramadan_allowance_confirmations')->insert([
            'resort_id' => $payroll->resort_id, 'payroll_id' => $payroll->id, 'hijri_year' => $year, 'filters' => json_encode($filters),
            'left_out' => json_encode($leftOut), 'confirmed_by' => $adminId, 'confirmed_at' => now(),
        ]);
        return null;
    }

    /** Take the allowance out of a run. The confirmation row is kept, marked with who removed it and when. */
    public static function remove(Payroll $payroll, ?int $adminId): void
    {
        DB::table('ramadan_allowances')->where('payroll_id', $payroll->id)->delete();
        DB::table('ramadan_allowance_confirmations')->where('payroll_id', $payroll->id)->whereNull('removed_at')
            ->update(['removed_by' => $adminId, 'removed_at' => now()]);
    }

    public static function confirmation(int $payrollId): ?object
    {
        $c = DB::table('ramadan_allowance_confirmations')->where('payroll_id', $payrollId)->whereNull('removed_at')->orderByDesc('id')->first();
        if ($c) {
            $c->filters = json_decode((string) $c->filters, true) ?: [];
            $c->left_out = json_decode((string) $c->left_out, true) ?: [];
        }
        return $c;
    }

    /** What the approvers see: totals, the filter used, who was left out and why, who confirmed it and when. */
    public static function summary(Payroll $payroll): ?array
    {
        $c = self::confirmation((int) $payroll->id);
        $rows = DB::table('ramadan_allowances as r')->join('employees as e', 'e.id', '=', 'r.employee_id')->where('r.payroll_id', $payroll->id)
            ->get(['r.amount', 'r.currency', 'e.nationality', 'e.residency_type', 'e.resort_id']);
        if (!$c || $rows->isEmpty()) {
            return null;
        }
        $rate = (float) (ResortSiteSettings::where('resort_id', $payroll->resort_id)->value('DollertoMVR') ?: 15.42);
        $by = DB::table('resort_admins')->where('id', $c->confirmed_by)->first(['first_name', 'last_name']);
        $departments = empty($c->filters['departments']) ? [] : DB::table('resort_departments')->where('resort_id', $payroll->resort_id)
            ->whereIn('id', $c->filters['departments'])->orderBy('name')->pluck('name')->all();
        $localsOut = count(array_filter($c->left_out, fn ($p) => !empty($p['local'])));
        $localsLow = $rows->filter(fn ($r) => Common::isLocal($r) && ($r->currency === 'USD' ? $r->amount * $rate : $r->amount) < self::LOCAL_MINIMUM_MVR - 0.5)->count();
        return [
            'employees' => $rows->count(),
            'totals' => $rows->groupBy('currency')->map(fn ($g) => round($g->sum('amount'), 2)),
            'filter' => (self::FILTERS[$c->filters['who'] ?? 'all'] ?? self::FILTERS['all']) . ($departments ? ', ' . implode(', ', $departments) : ''),
            'left_out' => array_map(fn ($p) => ['name' => $p['name'], 'emp_id' => $p['emp_id'], 'reason' => $p['reason']], $c->left_out),
            'confirmed_by' => trim(($by->first_name ?? '') . ' ' . ($by->last_name ?? '')),
            'confirmed_at' => Carbon::parse($c->confirmed_at)->format('d M Y H:i'),
            'warnings' => array_values(array_filter([
                $localsOut ? "{$localsOut} Maldivian employee(s) left out." : null,
                $localsLow ? "{$localsLow} Maldivian employee(s) get less than MVR " . number_format(self::LOCAL_MINIMUM_MVR) . '.' : null,
            ])),
        ];
    }
}

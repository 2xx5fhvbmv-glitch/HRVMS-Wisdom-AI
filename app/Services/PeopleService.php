<?php

namespace App\Services;

use App\Helpers\Common;
use App\Models\AssingAccommodation;
use App\Models\Employee;
use App\Models\EmployeeResignation;
use App\Models\Task;
use App\Services\Policy\PolicyResolver;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * People Phase 2 (wave A): notice-period last working day, probation reminders, exit-clearance follow-ups,
 * announcement read receipts and several emergency contacts.
 */
class PeopleService
{
    /* ---------------------------------------------------------------- notice period */

    /**
     * Last working day from the people.notice_period_rules policy: the matching rule with the longest
     * min_tenure_months wins (ranks empty = any rank); null when no rule matches (caller keeps the employee's date).
     */
    public static function noticeLastWorkingDay(Employee $employee, $resignationDate = null): ?Carbon
    {
        $from = Carbon::parse($resignationDate ?? now())->startOfDay();
        $tenure = $employee->joining_date ? (int) Carbon::parse($employee->joining_date)->diffInMonths($from, false) : 0;
        $best = $bestScore = null;
        foreach ((array) PolicyResolver::get('people.notice_period_rules', $employee, $from) as $rule) {
            $ranks = array_map('intval', (array) ($rule['ranks'] ?? []));
            $min = (int) ($rule['min_tenure_months'] ?? 0);
            if (!isset($rule['days']) || ($ranks && !in_array((int) $employee->rank, $ranks, true)) || $tenure < $min) {
                continue;
            }
            $score = [$min, $ranks ? 1 : 0];   // longest tenure first, then a rank-specific rule over an any-rank one
            if (!$best || $score > $bestScore) {
                [$best, $bestScore] = [$rule, $score];
            }
        }
        return $best ? $from->copy()->addDays((int) $best['days']) : null;
    }

    /* ---------------------------------------------------------------- probation */

    /**
     * Daily (people:probation-reminders): people.probation_reminder_days before probation ends, a review task for the
     * manager (HR when there is none) and a heads-up to HR. Once per probation: skipped when a probation-review task
     * for the employee was already raised inside the window. probation_end_date is end-exclusive (first day after).
     */
    public static function sendProbationReminders(?Carbon $today = null): int
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $sent = 0;
        Employee::with('resortAdmin')->whereIn('probation_status', ['Active', 'Extended'])
            ->whereNotNull('probation_end_date')->whereDate('probation_end_date', '>', $today)
            ->whereNotIn('status', ['Inactive', 'Terminated'])
            ->lazyById()->each(function (Employee $e) use ($today, &$sent) {
                try {
                    $lastDay = Carbon::parse($e->probation_end_date)->subDay()->startOfDay();
                    $days = (int) PolicyResolver::get('people.probation_reminder_days', $e, $today);
                    if ($days <= 0 || $today->lt($lastDay->copy()->subDays($days))) {
                        return;
                    }
                    $already = Task::where('resort_id', $e->resort_id)->where('source_type', 'probation_review')->where('source_id', $e->id)
                        ->where('created_at', '>=', $lastDay->copy()->subDays($days))->exists();
                    if ($already) {
                        return;
                    }
                    $hr = Common::FindResortHR((int) $e->resort_id);
                    $assignee = $e->reporting_to ?: $hr?->id;
                    if (!$assignee) {
                        return;
                    }
                    $name = $e->resortAdmin->full_name ?? ('Employee #' . $e->Emp_id);
                    TaskService::create([
                        'resort_id' => $e->resort_id, 'assigned_to' => (int) $assignee, 'priority' => 'high',
                        'title' => 'Probation review: ' . $name,
                        'description' => $name . "'s probation ends on " . $lastDay->format('d M Y') . '. Confirm, extend or end it before then.',
                        'source_type' => 'probation_review', 'source_id' => $e->id, 'due_at' => $lastDay->copy()->endOfDay(),
                    ]);
                    $hrIds = array_values(array_diff(Common::getResortHrEmployeeIds($e->resort_id) ?: [], [(int) $assignee]));
                    if ($hrIds) {
                        Common::notifyEmployees($e->resort_id, $hrIds, 'Probation Ending Soon',
                            $name . "'s probation ends on " . $lastDay->format('d M Y') . '.', 'People Management', $e->id, 'probation');
                    }
                    $sent++;
                } catch (\Throwable $ex) {
                    \Log::warning("Probation reminder failed for employee {$e->id}: " . $ex->getMessage());
                }
            });
        return $sent;
    }

    /* ---------------------------------------------------------------- exit clearance */

    /**
     * Exit clearance completed: HR tasks for what follows. Accommodation is NOT released here — the bed stays until
     * HR answers Yes on Release Decisions (accommodation:release-follow-up asks once the employee is Inactive with a
     * finalized settlement); this task makes sure HR looks now. Visa deposit refund is a task until W3 wallets exist.
     * Never throws.
     */
    public static function onExitClearanceCompleted(EmployeeResignation $resignation): void
    {
        try {
            $e = Employee::with('resortAdmin')->find($resignation->employee_id);
            $hr = Common::FindResortHR((int) $resignation->resort_id);
            $assignee = $resignation->hr_id ?: $hr?->id;
            if (!$e || !$assignee) {
                return;
            }
            $name = $e->resortAdmin->full_name ?? ('Employee #' . $e->Emp_id);
            $lwd = $resignation->last_working_day ? Carbon::parse($resignation->last_working_day) : Carbon::today();

            if (AssingAccommodation::where('emp_id', $e->id)->exists()) {
                TaskService::create([
                    'resort_id' => $e->resort_id, 'assigned_to' => (int) $assignee, 'priority' => 'normal',
                    'title' => 'Accommodation after exit: ' . $name,
                    'description' => 'Exit clearance is complete and ' . $name . ' still holds a bed. Decide whether to vacate it '
                        . '(Accommodation › Release Decisions) after the last working day, ' . $lwd->format('d M Y') . '.',
                    'source_type' => 'exit_bed_release', 'source_id' => $resignation->id, 'due_at' => $lwd->copy()->endOfDay(),
                ]);
            }
            // Hook point for W3 (deposit wallets): until then the refund is a task for HR (Daily:CheckDepositRefundReminders
            // keeps nagging on its own schedule).
            if (Common::isExpat($e) && $resignation->Deposit_withdraw !== 'Yes') {
                TaskService::create([
                    'resort_id' => $e->resort_id, 'assigned_to' => (int) $assignee, 'priority' => 'normal',
                    'title' => 'Visa deposit refund: ' . $name,
                    'description' => 'Exit clearance is complete. Check and refund ' . $name . "'s visa deposit"
                        . ($resignation->Deposit_Amt ? ' (' . $resignation->Deposit_Amt . ')' : '') . '.',
                    'source_type' => 'exit_deposit_refund', 'source_id' => $resignation->id, 'due_at' => $lwd->copy()->endOfDay(),
                ]);
            }
        } catch (\Throwable $ex) {
            \Log::warning("Exit clearance follow-ups failed for resignation {$resignation->id}: " . $ex->getMessage());
        }
    }

    /* ---------------------------------------------------------------- announcements */

    /** First open counts; later opens change nothing. */
    public static function markAnnouncementRead(int $resortId, int $announcementId, int $employeeId): void
    {
        try {
            DB::table('announcement_reads')->insertOrIgnore([
                'resort_id' => $resortId, 'announcement_id' => $announcementId, 'employee_id' => $employeeId, 'read_at' => now(),
            ]);
        } catch (\Throwable $e) {
            \Log::warning("Announcement read receipt failed ({$announcementId}/{$employeeId}): " . $e->getMessage());
        }
    }

    /** Who read an announcement, newest first (resort-scoped). */
    public static function announcementReaders(int $resortId, int $announcementId)
    {
        return DB::table('announcement_reads as r')
            ->join('employees as e', 'e.id', '=', 'r.employee_id')
            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->where('r.resort_id', $resortId)->where('e.resort_id', $resortId)->where('r.announcement_id', $announcementId)
            ->orderByDesc('r.read_at')
            ->get(['e.id', 'e.Emp_id', 'e.Admin_Parent_id', 'ra.first_name', 'ra.last_name', 'ra.gender', 'r.read_at']);
    }

    /* ---------------------------------------------------------------- emergency contacts */

    public const CONTACT_FIELDS = ['first_name', 'last_name', 'relationship', 'phone', 'alt_phone', 'email', 'address'];

    /** Flat employees.emg_cont_* column for each contact field (the primary contact, sort_order 0). */
    private const FLAT = [
        'first_name' => 'emg_cont_first_name', 'last_name' => 'emg_cont_last_name', 'relationship' => 'emg_cont_relationship',
        'phone' => 'emg_cont_no', 'alt_phone' => 'emg_cont_alt_no', 'email' => 'emg_cont_email', 'address' => 'emg_cont_current_address',
    ];

    public const CONTACT_RULES = [
        'first_name' => 'required|string|max:255', 'last_name' => 'nullable|string|max:255', 'relationship' => 'nullable|string|max:100',
        'phone' => 'required|string|max:30', 'alt_phone' => 'nullable|string|max:30', 'email' => 'nullable|email|max:255',
        'address' => 'nullable|string|max:1000',
    ];

    public static function emergencyContacts(Employee $e)
    {
        return DB::table('employee_emergency_contacts')->where('resort_id', $e->resort_id)->where('employee_id', $e->id)
            ->orderBy('sort_order')->orderBy('id')->get(array_merge(['id', 'sort_order'], self::CONTACT_FIELDS));
    }

    /** Add ($id null) or update a contact. The primary one is written to the flat columns too. Returns the row id. */
    public static function saveEmergencyContact(Employee $e, array $data, ?int $id = null): int
    {
        $row = array_intersect_key($data, array_flip(self::CONTACT_FIELDS));
        foreach (['phone', 'alt_phone'] as $f) {
            if (!empty($row[$f])) {
                $row[$f] = Common::normalizePhone($row[$f]) ?? $row[$f];
            }
        }
        $q = DB::table('employee_emergency_contacts')->where('resort_id', $e->resort_id)->where('employee_id', $e->id);
        if ($id) {
            $existing = (clone $q)->where('id', $id)->first();
            abort_unless($existing, 404, 'Contact not found.');
            (clone $q)->where('id', $id)->update($row + ['updated_at' => now()]);
            $primary = (int) $existing->sort_order === 0;
        } else {
            $next = (clone $q)->exists() ? ((int) (clone $q)->max('sort_order')) + 1 : 0;
            $id = DB::table('employee_emergency_contacts')->insertGetId($row + [
                'resort_id' => $e->resort_id, 'employee_id' => $e->id, 'sort_order' => $next, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $primary = $next === 0;
        }
        if ($primary) {
            $flat = [];
            foreach (self::FLAT as $field => $col) {
                if (array_key_exists($field, $row)) {
                    $flat[$col] = $row[$field];
                }
            }
            DB::table('employees')->where('id', $e->id)->update($flat);   // no model events: syncPrimaryContact() would echo back
        }
        return $id;
    }

    /** Delete a contact; deleting the primary promotes the next one (and rewrites the flat columns). */
    public static function deleteEmergencyContact(Employee $e, int $id): void
    {
        $q = DB::table('employee_emergency_contacts')->where('resort_id', $e->resort_id)->where('employee_id', $e->id);
        $row = (clone $q)->where('id', $id)->first();
        abort_unless($row, 404, 'Contact not found.');
        (clone $q)->where('id', $id)->delete();
        if ((int) $row->sort_order === 0) {
            $next = (clone $q)->orderBy('sort_order')->orderBy('id')->first();
            $flat = array_fill_keys(array_values(self::FLAT), null);
            if ($next) {
                (clone $q)->where('id', $next->id)->update(['sort_order' => 0]);
                foreach (self::FLAT as $field => $col) {
                    $flat[$col] = $next->{$field};
                }
            }
            DB::table('employees')->where('id', $e->id)->update($flat);
        }
    }

    /**
     * Employee::saved hook: whoever writes the flat emg_cont_* columns (HR profile edit, Add Employee, import, info
     * update) keeps the primary contact row in step. Never throws.
     */
    public static function syncPrimaryContact(Employee $e): void
    {
        try {
            $changed = array_filter(self::FLAT, fn ($col) => $e->wasChanged($col) || ($e->wasRecentlyCreated && !empty($e->{$col})));
            if (!$changed) {
                return;
            }
            $row = [];
            foreach (self::FLAT as $field => $col) {
                $row[$field] = $e->{$col};
            }
            $q = DB::table('employee_emergency_contacts')->where('resort_id', $e->resort_id)->where('employee_id', $e->id)->where('sort_order', 0);
            if ((clone $q)->exists()) {
                $q->update($row + ['updated_at' => now()]);
            } elseif (!empty($row['first_name']) || !empty($row['phone'])) {
                DB::table('employee_emergency_contacts')->insert($row + [
                    'resort_id' => $e->resort_id, 'employee_id' => $e->id, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        } catch (\Throwable $ex) {
            \Log::warning("Emergency contact sync failed for employee {$e->id}: " . $ex->getMessage());
        }
    }
}

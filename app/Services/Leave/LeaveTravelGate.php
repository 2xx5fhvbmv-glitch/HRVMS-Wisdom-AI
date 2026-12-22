<?php

namespace App\Services\Leave;

use App\Helpers\Common;
use App\Models\Employee;
use App\Models\EmployeeLeave;
use App\Models\EmployeeLeaveStatus;
use App\Models\LeaveCategory;
use App\Services\Policy\PolicyResolver;
use App\Services\TaskService;
use Carbon\Carbon;

/**
 * W2 expat travel gate. Deterministic, no AI: before an expat travels on a travel-type leave, the work permit and visa
 * must stay valid until the return date plus the leave.travel_buffer_days policy, the passport until the return date plus
 * leave.passport_buffer_days (client CR 2), and a document with no expiry on record is flagged too. A warning never blocks
 * the leave; it is stored on employees_leaves.travel_warnings for the approvers, HR and the first
 * non-clinic approver are told once on submission, and on final approval the HR head gets one high-priority renewal task.
 * Document dates come from Common::visaDocumentDates (the same source as the mobile profile's visa screen).
 */
class LeaveTravelGate
{
    /** label => Common::visaDocumentDates category */
    private const DOCS = ['Work Permit' => 'Work_Permit_Card', 'Visa' => 'Visa', 'Passport' => 'Passport_Copy'];

    /**
     * @param LeaveCategory|int|null $category
     * @return array<int, array{doc: string, expiry_date: ?string, days_after_return: ?int, status: string, message: string}>
     */
    public static function check(Employee $e, Carbon $from, Carbon $to, $category): array
    {
        $category = $category instanceof LeaveCategory ? $category : LeaveCategory::find($category);
        if (!$category || !$category->requires_travel_check
            || !Common::moduleEnabled((int) $e->resort_id, 'visa') || !Common::isExpat($e)) {
            return [];
        }

        $return = $to->copy()->startOfDay();
        $docBuffer = (int) PolicyResolver::get('leave.travel_buffer_days', $e);
        $passportBuffer = (int) (PolicyResolver::get('leave.passport_buffer_days', $e) ?? 180);
        $today = Carbon::today();

        $warnings = [];
        foreach (self::DOCS as $label => $key) {
            $expiry = Common::visaDocumentDates($e, $key)['expiry_date'] ?? null;
            if (!$expiry) {
                $warnings[] = ['doc' => $label, 'expiry_date' => null, 'days_after_return' => null, 'status' => 'missing'];
                continue;
            }
            $buffer = $label === 'Passport' ? $passportBuffer : $docBuffer;
            $expiry = Carbon::parse($expiry)->startOfDay();
            if ($expiry->gt($return->copy()->addDays($buffer))) {
                continue;
            }
            $warnings[] = [
                'doc' => $label,
                'expiry_date' => $expiry->toDateString(),
                'days_after_return' => (int) $return->diffInDays($expiry, false),
                'status' => $expiry->lt($today) ? 'already_expired' : ($expiry->lte($return) ? 'expires_during_leave' : 'inside_buffer'),
            ];
        }
        // A ready-to-show line per warning, so the mobile app needn't format dates or know the 'missing' status.
        return array_map(fn ($w) => $w + ['message' => self::describe([$w])], $warnings);
    }

    /** Run the check for a just-created or just-edited leave and store the result on it (clears stale warnings). Returns the warnings. */
    public static function attach(EmployeeLeave $leave, Employee $e, $category): array
    {
        try {
            $warnings = self::check($e, Carbon::parse($leave->from_date), Carbon::parse($leave->to_date), $category);
        } catch (\Throwable $ex) {
            \Log::warning("LeaveTravelGate check failed for leave {$leave->id}: " . $ex->getMessage());
            return [];
        }
        if ($warnings || self::stored($leave)) {
            EmployeeLeave::where('id', $leave->id)->update(['travel_warnings' => $warnings ? json_encode($warnings) : null]);
        }
        return $warnings;
    }

    /** The warnings stored on a leave (row or model), [] when none. */
    public static function stored($leave): array
    {
        $raw = is_object($leave) ? ($leave->travel_warnings ?? null) : null;
        return is_array($raw) ? $raw : (json_decode((string) $raw, true) ?: []);
    }

    /** One line per warning, for notifications and task text. */
    public static function describe(array $warnings): string
    {
        $status = ['already_expired' => 'already expired', 'expires_during_leave' => 'expires during the leave', 'inside_buffer' => 'expires soon after return'];
        return implode('; ', array_map(fn ($w) => empty($w['expiry_date']) ? $w['doc'] . ' has no expiry date on record'
            : $w['doc'] . ' ' . ($status[$w['status']] ?? $w['status']) . ' (' . Carbon::parse($w['expiry_date'])->format('d M Y') . ')', $warnings));
    }

    /** HR heads (EXCOM / HOD of the HR department, active) — the same people Common::FindResortHR picks from. */
    private static function hrHeadIds(int $resortId): array
    {
        $deptIds = Common::hrDepartmentIds($resortId);
        return $deptIds ? Employee::where('resort_id', $resortId)->whereIn('Dept_id', $deptIds)->whereIn('rank', [1, 2])
            ->where('status', 'Active')->orderBy('id')->pluck('id')->all() : [];
    }

    private static function name(Employee $e): string
    {
        return trim(($e->resortAdmin->first_name ?? '') . ' ' . ($e->resortAdmin->last_name ?? '')) ?: ('employee ' . $e->Emp_id);
    }

    /**
     * After the leave(s) are committed: tell the HR heads and (A4) the first non-clinic approver — the reporting
     * manager on most chains — once per leave with warnings. [leave id => warnings]. Never throws.
     */
    public static function notifyHr(array $warningsByLeave): void
    {
        foreach (array_filter($warningsByLeave) as $leaveId => $warnings) {
            try {
                $leave = EmployeeLeave::find($leaveId);
                $e = Employee::with('resortAdmin')->find($leave->emp_id);
                $managerId = EmployeeLeaveStatus::where('leave_request_id', $leave->id)->where('status', 'Pending')
                    ->where('approver_rank', '!=', '12')->orderBy('id')->value('approver_id');
                Common::notifyEmployees($leave->resort_id, array_merge(self::hrHeadIds((int) $leave->resort_id), [(int) $managerId]), 'Travel Document Warning',
                    self::name($e) . ' applied for leave until ' . Carbon::parse($leave->to_date)->format('d M Y') . ': ' . self::describe($warnings) . '.',
                    'Leave', $leave->id, 'leave-travel-warning');
            } catch (\Throwable $ex) {
                \Log::warning("LeaveTravelGate HR notification failed for leave {$leaveId}: " . $ex->getMessage());
            }
        }
    }

    /**
     * Once a leave with warnings is fully approved: one high-priority renewal task for the HR head, due
     * before departure. Safe to call on every approval action (does nothing until status is Approved; TaskService
     * dedupes on the leave). Never throws.
     */
    public static function onApproved(?EmployeeLeave $leave): void
    {
        if (!$leave || $leave->status !== 'Approved' || !($warnings = self::stored($leave))) {
            return;
        }
        try {
            $hr = Common::FindResortHR($leave->resort_id);
            $e = Employee::with('resortAdmin')->find($leave->emp_id);
            if (!$hr || !$e) {
                return;
            }
            $departure = Carbon::parse($leave->from_date)->startOfDay();
            $due = $departure->isFuture() ? $departure->copy()->subDay() : Carbon::today();
            TaskService::create([
                'resort_id' => $leave->resort_id,
                'title' => 'Renew ' . implode(', ', array_column($warnings, 'doc')) . ' for ' . self::name($e) . ' before travel',
                'description' => self::describe($warnings) . '. Leave ' . $departure->format('d M Y') . ' – ' . Carbon::parse($leave->to_date)->format('d M Y') . '.',
                'source_type' => 'leave',
                'source_id' => $leave->id,
                'assigned_to' => $hr->id,
                'due_at' => $due,
                'priority' => 'high',
            ]);
        } catch (\Throwable $ex) {
            \Log::warning("LeaveTravelGate renewal task failed for leave {$leave->id}: " . $ex->getMessage());
        }
    }
}

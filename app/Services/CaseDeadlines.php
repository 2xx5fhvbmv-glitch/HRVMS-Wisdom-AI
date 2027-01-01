<?php

namespace App\Services;

use App\Helpers\Common;
use App\Models\disciplinarySubmit;
use App\Models\Employee;
use App\Models\GrivanceEscaltionModel;
use App\Models\GrivanceResoultionTimeLineModel;
use App\Models\GrivanceSubmissionModel;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * N3 (rule 6): the one place that knows when a grievance or disciplinary case is due — the daily reminder, the lists'
 * Overdue badge and the dashboards all read it. Due = the day it was filed (a disciplinary case: the day it was
 * approved, it is not live before) + the Settings days for its priority. Calendar days.
 */
class CaseDeadlines
{
    private const CLOSED = ['resolved', 'rejected'];

    /** Days per priority from Settings; High 7 / Medium 14 / Low 28 when not set. */
    public static function days(int $resortId): array
    {
        $row = GrivanceResoultionTimeLineModel::where('resort_id', $resortId)->first();
        return [
            'High'   => (int) ($row->HighPriority ?? 0) ?: 7,
            'Medium' => (int) ($row->MediumPriority ?? 0) ?: 14,
            'Low'    => (int) ($row->LowPriority ?? 0) ?: 28,
        ];
    }

    /** The day the clock started. */
    public static function start($case): ?Carbon
    {
        $raw = $case->getRawOriginal('approval_decided_at') ?: $case->getRawOriginal('created_at');
        return $raw ? Carbon::parse($raw)->startOfDay() : null;
    }

    public static function due($case, array $days): ?Carbon
    {
        return self::start($case)?->addDays($days[$case->Priority] ?? $days['Medium']);
    }

    /** Open and past its due date (the due day itself is still in time). */
    public static function isOverdue($case, array $days): bool
    {
        return !in_array(strtolower((string) $case->status), self::CLOSED, true)
            && (bool) self::due($case, $days)?->lt(Carbon::today());
    }

    /**
     * Daily: on the due date HR is reminded once; N days later (the grievance category's Escalation setting) the GM is
     * told once. The texts carry only the case number: never who filed a grievance, or that it is confidential.
     * The person the case belongs to is left out. Returns [reminders, escalations].
     */
    public static function remind(): array
    {
        $sent = [0, 0];
        $daysOf = [];
        $hrOf = [];
        $gmOf = [];
        $escalateAfter = GrivanceEscaltionModel::whereNotNull('resolved_duration')->get(['resort_id', 'Grievance_Cat_id', 'resolved_duration'])
            ->groupBy(fn ($r) => $r->resort_id . ':' . $r->Grievance_Cat_id)->map(fn ($rows) => (int) $rows->min('resolved_duration'));

        $handle = function ($case, bool $grievance) use (&$sent, &$daysOf, &$hrOf, &$gmOf, $escalateAfter) {
            $rid = (int) $case->resort_id;
            $due = self::due($case, $daysOf[$rid] ??= self::days($rid));
            if (!$due || $due->isFuture()) return;
            $number = $grievance ? "Grievance {$case->Grivance_id}" : "Disciplinary case {$case->Disciplinary_id}";
            $date = $due->format('d M Y');

            if (!$case->due_reminded_at) {
                $hrOf[$rid] ??= Common::getResortHrEmployeeIds($rid);
                $sent[0] += (int) self::once($case, 'due_reminded_at', $hrOf[$rid], 'Case Due Date Reminder',
                    "{$number} was due on {$date} and is still open. Please finish it.");
            }
            $after = $grievance ? ($escalateAfter["{$rid}:{$case->Grivance_Cat_id}"] ?? null) : null;
            if ($after && !$case->escalated_at && Carbon::today()->gte($due->copy()->addDays($after))) {
                $gmOf[$rid] ??= Employee::where('resort_id', $rid)->where('rank', 8)->whereIn('status', Employee::LOGIN_ALLOWED_STATUSES)->pluck('id')->all();
                $sent[1] += (int) self::once($case, 'escalated_at', $gmOf[$rid], 'Grievance Overdue',
                    "{$number} was due on {$date} and is still open. Please follow it up with HR.");
            }
        };

        GrivanceSubmissionModel::whereNotIn('status', self::CLOSED)
            ->where(fn ($q) => $q->whereNull('due_reminded_at')->orWhereNull('escalated_at'))
            ->select(['id', 'resort_id', 'Grivance_id', 'Grivance_Cat_id', 'Employee_id', 'Priority', 'status', 'created_at', 'due_reminded_at', 'escalated_at'])
            ->chunkById(200, fn ($rows) => $rows->each(fn ($c) => $handle($c, true)));
        disciplinarySubmit::whereNotIn('status', self::CLOSED)->whereNull('due_reminded_at')
            ->chunkById(200, fn ($rows) => $rows->each(fn ($c) => $handle($c, false)));
        return $sent;
    }

    /** Claim the flag first, so a second run (or a crash half-way) never sends twice. Nobody to tell = try again tomorrow. */
    private static function once($case, string $flag, array $employeeIds, string $title, string $message): bool
    {
        $to = array_values(array_diff($employeeIds, [(int) $case->Employee_id]));
        // Base query: updated_at stays as it was (an anonymous case keeps only its day, the averages read it).
        if (!$to || !DB::table($case->getTable())->where('id', $case->id)->whereNull($flag)->update([$flag => now()])) {
            return false;
        }
        try {
            Common::notifyEmployees($case->resort_id, $to, $title, $message,
                $case instanceof disciplinarySubmit ? 'Disciplinary' : 'Grievance And Disciplinery ', $case->id, 'case-overdue');
        } catch (\Exception $e) {
            \Log::warning('Case deadline notification failed: ' . $e->getMessage());
        }
        return true;
    }
}

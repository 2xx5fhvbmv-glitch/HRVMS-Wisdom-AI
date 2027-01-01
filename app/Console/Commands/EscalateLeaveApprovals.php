<?php

namespace App\Console\Commands;

use App\Helpers\Common;
use App\Models\Employee;
use App\Services\Approval\ApprovalChainResolver;
use App\Services\Policy\PolicyResolver;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * A1 leave approval SLA. For each Pending leave's current step (lowest-id Pending row): once it has waited longer
 * than its SLA, remind the approver once; after the same time again, tell the HR head once. Never approves anything.
 * SLA = the configured chain step's sla_hours, else the leave.approval_sla_hours policy (default off).
 * Waiting since = when the previous step was decided, or when the row was created for the first step.
 * A7: a clinic step (rank 12) whose approver cannot sign in goes to the HR head straight away; HR can act on it.
 */
class EscalateLeaveApprovals extends Command
{
    protected $signature = 'leave:sla-escalate';
    protected $description = 'Remind leave approvers past their SLA once, then tell the HR head once';

    public function handle(): int
    {
        $sent = ['reminders' => 0, 'escalations' => 0];
        $now = now();

        DB::table('employees_leaves_status as s')
            ->join('employees_leaves as l', 'l.id', '=', 's.leave_request_id')
            ->where('l.status', 'Pending')->where('s.status', 'Pending')->whereNull('s.sla_escalated_at')
            // Leaves already over are history, not an approval queue: no reminder burst for old Pending rows on deploy.
            ->where('l.to_date', '>=', $now->toDateString())
            ->whereRaw('s.id = (SELECT MIN(x.id) FROM employees_leaves_status x WHERE x.leave_request_id = s.leave_request_id AND x.status = ?)', ['Pending'])
            ->select('s.id', 's.leave_request_id', 's.approver_id', 's.approver_rank', 's.created_at', 's.sla_reminded_at',
                'l.resort_id', 'l.emp_id', 'l.from_date', 'l.to_date')
            ->lazyById(200, 's.id', 'id')
            ->each(function ($step) use ($now, &$sent) {
                try {
                    $this->handleStep($step, $now, $sent);
                } catch (\Throwable $e) {
                    \Log::warning("leave:sla-escalate failed for leave status {$step->id}: " . $e->getMessage());
                }
            });

        $this->info("Reminders: {$sent['reminders']}, escalations: {$sent['escalations']}");
        return self::SUCCESS;
    }

    private function handleStep(object $step, Carbon $now, array &$sent): void
    {
        $applicant = Employee::with('resortAdmin')->where('resort_id', $step->resort_id)->find($step->emp_id);
        if (!$applicant || !$step->approver_id) {
            return;
        }
        $approverId = (int) $step->approver_id;
        $clinicStuck = (string) $step->approver_rank === '12' && !Common::hasActiveLogin($approverId);

        if (!$clinicStuck) {
            $sla = $this->slaHours($applicant, $approverId);
            if (!$sla) {
                return;
            }
            $previous = DB::table('employees_leaves_status')->where('leave_request_id', $step->leave_request_id)
                ->where('id', '<', $step->id)->where('status', '!=', 'Pending')->max('updated_at');
            $since = Carbon::parse($previous ?? $step->created_at);
            if ($now->lt($since->copy()->addHours($sla))) {
                return;
            }
            if (!$step->sla_reminded_at) {
                if (!$this->claim($step->id, 'sla_reminded_at', $now)) {
                    return;   // another run got here first
                }
                Common::notifyEmployees($step->resort_id, [$approverId], 'Leave Approval Overdue',
                    $this->name($applicant) . "'s leave ({$this->dates($step)}) has waited over {$sla} hours for your decision. Please approve or reject it.",
                    'Leave', $step->leave_request_id, 'leave-sla-reminder');
                $sent['reminders']++;
                return;
            }
            if ($now->lt(Carbon::parse($step->sla_reminded_at)->addHours($sla))) {
                return;
            }
        }

        $hr = ApprovalChainResolver::hrHead((int) $step->resort_id, $approverId);
        if (!$hr) {
            return;   // retried next hour, once the resort has an HR head
        }
        $approverName = $this->name(Employee::with('resortAdmin')->where('resort_id', $step->resort_id)->find($approverId));
        $message = $clinicStuck
            ? $this->name($applicant) . "'s leave ({$this->dates($step)}) is waiting at the clinic stage, but {$approverName} cannot sign in. As HR you can act on the clinic step from the leave details."
            : $this->name($applicant) . "'s leave ({$this->dates($step)}) is still waiting for {$approverName}, who was reminded and has not decided.";
        if (!$this->claim($step->id, 'sla_escalated_at', $now)) {
            return;
        }
        if ((int) $hr->id !== (int) $applicant->id) {
            Common::notifyEmployees($step->resort_id, [(int) $hr->id], 'Leave Approval Escalated', $message, 'Leave', $step->leave_request_id, 'leave-sla-escalation');
        }
        $sent['escalations']++;
    }

    /** Stamp the column only if still empty — the stamp is the "sent once" guarantee, even with two runs at once. */
    private function claim(int $statusId, string $column, Carbon $now): bool
    {
        return DB::table('employees_leaves_status')->where('id', $statusId)->whereNull($column)->update([$column => $now]) === 1;
    }

    /** The configured chain step's SLA for this approver; the policy when the resort is on the legacy chain or the approver is not a chain step (clinic, chain edited since). */
    private function slaHours(Employee $applicant, int $approverId): ?int
    {
        foreach (ApprovalChainResolver::approversFor($applicant, 'leave') ?? [] as $chainStep) {
            if ($chainStep['id'] === $approverId) {
                return $chainStep['sla_hours'] ? (int) $chainStep['sla_hours'] : null;
            }
        }
        $hours = PolicyResolver::get('leave.approval_sla_hours', $applicant);
        return $hours ? (int) $hours : null;
    }

    private function name(?Employee $e): string
    {
        return $e ? (trim(($e->resortAdmin->first_name ?? '') . ' ' . ($e->resortAdmin->last_name ?? '')) ?: 'Employee ' . $e->Emp_id) : 'the approver';
    }

    private function dates(object $step): string
    {
        return Carbon::parse($step->from_date)->format('d M Y') . ' – ' . Carbon::parse($step->to_date)->format('d M Y');
    }
}

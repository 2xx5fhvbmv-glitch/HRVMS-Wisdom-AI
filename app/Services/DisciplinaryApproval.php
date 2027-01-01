<?php

namespace App\Services;

use App\Helpers\Common;
use App\Models\DisciplinaryApprovalRoles;
use App\Models\DisciplinaryEmailmodel;
use App\Models\DisciplineryCommitteeMembers;
use App\Models\disciplinarySubmit;
use App\Models\Employee;
use App\Models\ResortAdmin;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * N4 (rules 3, 4, 7): department head raises -> HR confirms (HR raising it counts as confirmed) -> the approver from
 * Settings approves or rejects -> only then the employee and the committee are told and the case counts.
 *
 * A waiting or refused case is hidden everywhere by disciplinarySubmit's 'approved' global scope; this service and the
 * case list/page are the only readers that lift it.
 *
 * Conflicts: the accused never acts. A case against the HR head goes straight to the GM; one against the GM to the
 * master admin. No approver set, or nobody active in that role -> the GM; no GM either -> the master admin.
 */
class DisciplinaryApproval
{
    public const AWAITING_HR = 'awaiting_hr';
    public const AWAITING_APPROVAL = 'awaiting_approval';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';

    public const LABELS = [
        self::AWAITING_HR => 'Waiting for HR confirmation',
        self::AWAITING_APPROVAL => 'Waiting for approval',
        self::REJECTED => 'Not approved',
    ];

    private const HR_HEAD = 101;   // config settings.DisciplinaryApprovalRole; the other keys are employees.rank

    /** The state a new case starts in. */
    public static function firstStatus(int $resortId, int $accusedId, bool $raisedByHr): string
    {
        // The HR head does not confirm their own case, nor do the people who report to them: it goes to the GM.
        // The GM's goes to the master admin. And with no HR person left to confirm, the approver decides alone.
        $skipHr = $raisedByHr
            || self::isHrHead($accused = Employee::find($accusedId))
            || (int) $accused?->rank === 8
            || !self::hrIds($resortId, $accusedId);
        return $skipHr ? self::AWAITING_APPROVAL : self::AWAITING_HR;
    }

    /** Employees who may approve this case; empty = the master admin. */
    public static function approverIds(disciplinarySubmit $case): array
    {
        $rid = (int) $case->resort_id;
        $accused = Employee::find($case->Employee_id);
        if ((int) $accused?->rank === 8) {
            return [];
        }
        $withRank = fn (int $rank) => Employee::where('resort_id', $rid)->where('rank', $rank)
            ->whereIn('status', Employee::LOGIN_ALLOWED_STATUSES)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $role = self::isHrHead($accused) ? 8
            : (int) DisciplinaryApprovalRoles::where('resort_id', $rid)->value('Approval_role_id');
        $ids = match ($role) {
            self::HR_HEAD => Common::sosHrHeadIds($rid),
            9 => $withRank(9),
            default => [],
        };
        return array_values(array_diff($ids ?: $withRank(8), [(int) $case->Employee_id]));
    }

    /** What this portal user may do now: 'confirm', 'approve' or null. */
    public static function stepFor(disciplinarySubmit $case, ?ResortAdmin $user): ?string
    {
        if (!$user || (int) $user->resort_id !== (int) $case->resort_id) {
            return null;
        }
        $me = $user->GetEmployee;
        if ($me && (int) $me->id === (int) $case->Employee_id) {
            return null;
        }
        $master = $user->type === 'super' || (int) $user->is_master_admin === 1;
        $hr = $master || ($me && Common::isDisciplinaryHR($me));
        if ($case->approval_status === self::AWAITING_HR) {
            return $hr ? 'confirm' : null;
        }
        if ($case->approval_status !== self::AWAITING_APPROVAL) {
            return null;
        }
        // The raiser approves their own case only when they are HR and really the approver.
        if (!$hr && (int) $case->created_by === (int) $user->id) {
            return null;
        }
        $approvers = self::approverIds($case);
        return ($approvers ? ($me && in_array((int) $me->id, $approvers, true)) : $master) ? 'approve' : null;
    }

    /** Cases this user has to confirm or approve. */
    public static function waitingFor(?ResortAdmin $user): Collection
    {
        // ponytail: approvers looked up per waiting case; fine for the handful an organization has open.
        return $user ? disciplinarySubmit::withoutGlobalScopes()->where('resort_id', $user->resort_id)
            ->whereIn('approval_status', [self::AWAITING_HR, self::AWAITING_APPROVAL])->get()
            ->filter(fn ($case) => self::stepFor($case, $user) !== null)->values() : collect();
    }

    /**
     * Confirm, approve or reject. Returns [ok, message, warning].
     */
    public static function decide(int $caseId, ResortAdmin $user, string $decision, ?string $reason = null): array
    {
        $case = DB::transaction(function () use ($caseId, $user, $decision, $reason) {
            $case = disciplinarySubmit::withoutGlobalScopes()->where('resort_id', $user->resort_id)->lockForUpdate()->find($caseId);
            $step = $case ? self::stepFor($case, $user) : null;
            if (!$step || ($decision !== 'reject' && $decision !== $step)) {
                return null;
            }
            if ($step === 'confirm') {
                $case->hr_confirmed_by = $user->id;
                $case->hr_confirmed_at = now();
            }
            if ($decision === 'confirm') {
                $case->approval_status = self::AWAITING_APPROVAL;
            } else {
                $case->approval_status = $decision === 'approve' ? self::APPROVED : self::REJECTED;
                $case->approval_decided_by = $user->id;
                $case->approval_decided_at = now();
                $case->approval_reason = $reason;
                if ($decision === 'reject') {
                    $case->status = 'rejected';
                }
            }
            $case->save();
            return $case;
        });
        if (!$case) {
            return [false, 'This case is not waiting for you.', null];
        }
        if ($decision === 'confirm') {
            self::notifyNext($case);
            return [true, 'Case confirmed. It now waits for approval.', null];
        }

        $warning = null;
        if ($decision === 'approve') {
            $warning = self::tellEmployee($case);
            self::tellCommittee($case);
            if ($warning) {   // rule 4: HR sees that the email did not go out
                self::notify($case, self::hrIds($case->resort_id, $case->Employee_id), 'Disciplinary Email Not Sent',
                    "Case {$case->Disciplinary_id}: {$warning}");
            }
        }
        $raiser = (int) $case->created_by === (int) $user->id ? [] : Employee::where('Admin_Parent_id', $case->created_by)->pluck('id')->all();
        self::notify($case, $raiser, $decision === 'approve' ? 'Disciplinary Case Approved' : 'Disciplinary Case Rejected',
            $decision === 'approve' ? "The disciplinary case {$case->Disciplinary_id} you raised was approved. The employee has been told."
                : "The disciplinary case {$case->Disciplinary_id} you raised was not approved. Open the case to read the reason.");
        return [true, $decision === 'approve' ? 'Case approved. The employee has been told.' : 'Case rejected. The person who raised it has been told.', $warning];
    }

    /** Tell the people who have to act now. Never the accused, and the text names nobody. */
    public static function notifyNext(disciplinarySubmit $case): void
    {
        $confirm = $case->approval_status === self::AWAITING_HR;
        self::notify($case, $confirm ? self::hrIds($case->resort_id, $case->Employee_id) : self::approverIds($case),
            $confirm ? 'Disciplinary Approval Required: HR' : 'Disciplinary Approval Required',
            "The disciplinary case {$case->Disciplinary_id} is waiting for you to " . ($confirm ? 'confirm it.' : 'approve or reject it.'));
    }

    private static function isHrHead(?Employee $employee): bool
    {
        return $employee && in_array((int) $employee->rank, [1, 2], true) && Common::isHRDepartment($employee->Dept_id, $employee->resort_id);
    }

    private static function hrIds($resortId, $accusedId): array
    {
        return array_values(array_diff(Common::getResortHrEmployeeIds($resortId), [(int) $accusedId]));
    }

    private static function notify(disciplinarySubmit $case, array $employeeIds, string $title, string $message): void
    {
        try {
            Common::notifyEmployees($case->resort_id, $employeeIds, $title, $message, 'Disciplinary', $case->id, 'disciplinary-approval');
        } catch (\Exception $e) {
            \Log::warning('Disciplinary approval notification failed: ' . $e->getMessage());
        }
    }

    private static function tellCommittee(disciplinarySubmit $case): void
    {
        if (!$case->Committee_id) return;
        $members = DisciplineryCommitteeMembers::where('Parent_committee_id', $case->Committee_id)->pluck('MemberId')->all();
        self::notify($case, array_diff($members, [(int) $case->Employee_id]), 'Disciplinary Case',
            'HR has assigned a disciplinary case (' . $case->Disciplinary_id . ') to your committee.');
    }

    /** App alert always; the email needs a template for the action and an address. Returns why no email went out, or null. */
    private static function tellEmployee(disciplinarySubmit $case): ?string
    {
        try {
            Common::notifyEmployees($case->resort_id, [$case->Employee_id], 'Disciplinary Case',
                'A disciplinary case (' . $case->Disciplinary_id . ') has been raised about you. You can view it and respond in the app.',
                'Disciplinary', $case->id);
        } catch (\Exception $e) {
            \Log::warning('Disciplinary case employee notification failed: ' . $e->getMessage());
        }

        $template = DisciplinaryEmailmodel::where('resort_id', $case->resort_id)->where('Action_id', $case->Action_id)->first();
        if (!$template) {
            return 'No email template is set for this action, so the employee was not told by email.';
        }
        $case->loadMissing(['GetEmployee.resortAdmin', 'GetEmployee.department', 'GetEmployee.position', 'category', 'offence']);
        $employee = $case->GetEmployee;
        $admin = $employee?->resortAdmin;
        if (empty($admin?->email)) {
            return 'The employee has no email address, so they were not told by email.';
        }
        try {
            $sent = Common::sendTemplateEmail('Disciplinary', $template->id, $admin->email, [
                'Case_ID' => $case->Disciplinary_id,
                'candidate_name' => trim($admin->first_name . ' ' . $admin->last_name),
                'position_title' => $employee->position?->position_title,
                'resort_name' => \App\Models\Resort::where('id', $case->resort_id)->value('resort_name'),
                'Department_title' => $employee->department?->name,
                'Category_name' => $case->category?->DisciplinaryCategoryName,
                'Offense' => $case->offence?->OffensesName,
                'Priority_Level' => $case->Priority,
                'Date_Submitted' => date('d M Y'),
                'Case_Description' => $case->Incident_description,
            ], $case->resort_id);
            if ($sent === true) return null;
            \Log::warning('Disciplinary email not sent', ['case_id' => $case->Disciplinary_id, 'result' => $sent]);
        } catch (\Throwable $e) {
            \Log::error('Disciplinary email failed', ['case_id' => $case->Disciplinary_id, 'error' => $e->getMessage()]);
        }
        return 'The email to the employee could not be sent.';
    }
}

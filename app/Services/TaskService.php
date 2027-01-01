<?php

namespace App\Services;

use App\Helpers\Common;
use App\Helpers\StorageHelper;
use App\Models\Employee;
use App\Models\Task;
use App\Models\TaskComment;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * F6 task module: the one writer of tasks / task_comments / task_events, used by the web "My Tasks" page, the mobile API and
 * other modules (e.g. Leave\LeaveTravelGate raises a renewal task on approval). All ids are employees.id.
 */
class TaskService
{
    /**
     * Create a task. Needs resort_id, title, assigned_to. A task with a source (source_type + source_id) is created
     * once per assignee while it is still open, so a trigger can fire repeatedly: the open task is returned instead.
     */
    public static function create(array $data): Task
    {
        $data['priority'] = in_array($data['priority'] ?? null, Task::PRIORITIES, true) ? $data['priority'] : 'normal';
        $data['status'] = 'open';

        if (!empty($data['source_type']) && !empty($data['source_id'])) {
            $open = Task::where('resort_id', $data['resort_id'])->where('source_type', $data['source_type'])
                ->where('source_id', $data['source_id'])->where('assigned_to', $data['assigned_to'])
                ->whereIn('status', Task::OPEN)->first();
            if ($open) {
                return $open;
            }
        }

        $task = Task::create($data);
        self::logEvent($task, $task->created_by, 'created', ['assigned_to' => (int) $task->assigned_to, 'priority' => $task->priority]);
        self::notify($task, [$task->assigned_to], 'New Task', 'You have a new task: ' . $task->title
            . ($task->due_at ? ' (due ' . $task->due_at->format('d M Y') . ')' : '') . '.', 'task-assigned');
        return $task;
    }

    /** Ranks that assign to their own department: EXCOM, HOD, MGR, EDHOD (config settings.Position_Rank). */
    public const LEADER_RANKS = [1, 2, 4, 11];

    /**
     * Active employees of $by's resort that $by may assign a task to: HR / full data access → anyone; EXCOM / HOD /
     * manager → their scoped departments; everyone → themselves.
     */
    public static function assignableQuery(Employee $by)
    {
        $q = Employee::where('resort_id', $by->resort_id)
            ->where(fn ($w) => $w->whereNull('status')->orWhereIn('status', ['Active', 'Probationary']));
        if (Common::hasFullDataAccess($by)) {
            return $q;
        }
        $deptIds = in_array((int) $by->rank, self::LEADER_RANKS, true) ? (Common::getScopedDepartmentIds($by) ?: []) : [];
        return $q->where(fn ($w) => $w->where('id', $by->id)->orWhereIn('Dept_id', $deptIds));
    }

    /** Validation rules shared by the web form and POST api/tasks. */
    public const CREATE_RULES = [
        'title'       => 'required|string|max:191',
        'description' => 'nullable|string|max:5000',
        'assigned_to' => 'required|integer',
        'due_at'      => 'nullable|date|after_or_equal:today',
        'priority'    => 'nullable|in:low,normal,high,urgent',
    ];

    /** A task created by a person (web form / mobile). Refuses an assignee outside assignableQuery(). */
    public static function createManual(Employee $by, array $data): Task
    {
        if (!self::assignableQuery($by)->whereKey((int) $data['assigned_to'])->exists()) {
            throw ValidationException::withMessages(['assigned_to' => 'You cannot assign a task to this employee.']);
        }
        return self::create([
            'resort_id' => $by->resort_id, 'title' => $data['title'], 'description' => $data['description'] ?? null,
            'assigned_to' => (int) $data['assigned_to'], 'created_by' => $by->id, 'priority' => $data['priority'] ?? 'normal',
            'due_at' => !empty($data['due_at']) ? Carbon::parse($data['due_at'])->endOfDay() : null,
        ]);
    }

    /** Assignee, creator or HR of the same resort. */
    public static function canSee(Task $task, ?Employee $employee): bool
    {
        if (!$employee || (int) $task->resort_id !== (int) $employee->resort_id) {
            return false;
        }
        return in_array((int) $employee->id, [(int) $task->assigned_to, (int) $task->created_by], true) || Common::isHR($employee);
    }

    /** Tasks the employee may see: assigned to or created by them (HR: the whole resort when $all). */
    public static function visibleQuery(Employee $employee, bool $all = false)
    {
        $q = Task::where('resort_id', $employee->resort_id);
        if (!($all && Common::isHR($employee))) {
            $q->where(fn ($w) => $w->where('assigned_to', $employee->id)->orWhere('created_by', $employee->id));
        }
        return $q;
    }

    public static function setStatus(Task $task, string $status, Employee $by): Task
    {
        if ($status === 'done') {
            return self::complete($task, $by, null);
        }
        // Only the creator or HR may cancel; the assignee is told when someone else does.
        if ($status === 'cancelled') {
            abort_unless((int) $by->id === (int) $task->created_by || Common::isHR($by), 403, 'Only the task creator or HR can cancel a task.');
        }
        $from = $task->status;
        $task->update(['status' => $status, 'completed_at' => null]);
        self::logEvent($task, $by->id, $status === 'cancelled' ? 'cancelled' : 'status', ['from' => $from, 'to' => $status]);
        if ($status === 'cancelled' && (int) $task->assigned_to !== (int) $by->id) {
            self::notify($task, [$task->assigned_to], 'Task Cancelled', 'Task cancelled: ' . $task->title . '.', 'task-cancelled');
        }
        return $task;
    }

    /** Add a comment and tell the other party (assignee <-> creator; both when HR comments; nobody for a system task's assignee). */
    public static function comment(Task $task, ?Employee $by, string $body): TaskComment
    {
        $comment = TaskComment::create(['task_id' => $task->id, 'employee_id' => $by?->id, 'body' => $body]);
        self::logEvent($task, $by?->id, 'comment', ['comment_id' => $comment->id]);
        $to = array_values(array_unique(array_filter([(int) $task->assigned_to, (int) $task->created_by], fn ($id) => $id && $id !== (int) $by?->id)));
        if ($to) {
            self::notify($task, $to, 'Task Comment', ($by?->resortAdmin->full_name ?? 'Someone') . ' commented on "' . $task->title . '": '
                . Str::limit($body, 100), 'task-comment');
        }
        return $comment;
    }

    /** Mark done (optionally with a proof file, stored through StorageHelper) and tell the creator. */
    public static function complete(Task $task, Employee $by, ?UploadedFile $proof): Task
    {
        $proofPath = $task->proof_path;
        if ($proof) {
            $upload = StorageHelper::uploadFile('task_proofs/' . $task->resort_id . '/' . $task->id . '/' . Str::uuid(), $proof);
            if (!$upload['status']) {
                throw new \RuntimeException($upload['msg'] ?? 'Proof upload failed');
            }
            $proofPath = $upload['path'];
        }
        $task->update(['status' => 'done', 'completed_at' => now(), 'proof_path' => $proofPath]);
        self::logEvent($task, $by->id, 'completed', ['proof' => (bool) $proof]);

        if ($task->created_by && (int) $task->created_by !== (int) $by->id) {
            self::notify($task, [$task->created_by], 'Task Completed', 'Task completed: ' . $task->title . '.', 'task-completed');
        }
        return $task;
    }

    /** Short-lived link to the proof file, or null. */
    public static function proofUrl(Task $task): ?string
    {
        try {
            return $task->proof_path ? StorageHelper::temporaryUrl($task->proof_path) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Daily (tasks:remind): remind the assignee the day before a task is due, and tell the creator once when a high /
     * urgent task is overdue. reminded_on / escalated_at keep each message to one send.
     */
    public static function remind(?Carbon $today = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $sent = ['reminders' => 0, 'escalations' => 0];

        Task::whereIn('status', Task::OPEN)->whereNull('reminded_on')
            ->whereBetween('due_at', [$today->copy()->addDay(), $today->copy()->addDay()->endOfDay()])
            ->lazyById()->each(function (Task $task) use ($today, &$sent) {
                self::notify($task, [$task->assigned_to], 'Task Due Tomorrow', 'Reminder: "' . $task->title . '" is due tomorrow.', 'task-due-reminder');
                $task->update(['reminded_on' => $today->toDateString()]);
                $sent['reminders']++;
            });

        Task::whereIn('status', Task::OPEN)->whereIn('priority', ['high', 'urgent'])->whereNull('escalated_at')
            ->whereNotNull('created_by')->where('due_at', '<', $today)
            ->lazyById()->each(function (Task $task) use (&$sent) {
                self::notify($task, [$task->created_by], 'Task Overdue', 'Overdue ' . $task->priority . ' task: "' . $task->title . '" (due '
                    . $task->due_at->format('d M Y') . ').', 'task-overdue');
                $task->update(['escalated_at' => now()]);
                $sent['escalations']++;
            });

        return $sent;
    }

    /** One task_events row (audit). Never breaks the action it records. */
    public static function logEvent(Task $task, $actorId, string $event, array $meta = []): void
    {
        try {
            DB::table('task_events')->insert(['task_id' => $task->id, 'resort_id' => $task->resort_id, 'employee_id' => $actorId ?: null,
                'event' => $event, 'meta' => $meta ? json_encode($meta) : null, 'created_at' => now()]);
        } catch (\Throwable $e) {
            \Log::warning("Task {$task->id} event '{$event}' not logged: " . $e->getMessage());
        }
    }

    private static function notify(Task $task, array $empIds, string $title, string $message, string $pageId): void
    {
        try {
            Common::notifyEmployees($task->resort_id, $empIds, $title, $message, 'Task', $task->id, $pageId);
        } catch (\Throwable $e) {
            \Log::warning("Task {$task->id} notification failed: " . $e->getMessage());
        }
    }
}

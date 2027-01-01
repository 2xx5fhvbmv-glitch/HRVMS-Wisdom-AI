<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Task;
use App\Services\TaskService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** F6 task module, mobile. Only the assignee, the creator or HR of the same resort sees or acts on a task. */
class TaskController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth:api');
    }

    private function employee()
    {
        return Auth::guard('api')->user()?->GetEmployee;
    }

    /** The task when the caller may see it, else null (a 404 either way, so ids in other resorts don't leak). */
    private function find($id): ?Task
    {
        $employee = $this->employee();
        $task = $employee ? Task::where('resort_id', $employee->resort_id)->find((int) $id) : null;
        return $task && TaskService::canSee($task, $employee) ? $task : null;
    }

    public static function present(Task $task, bool $withComments = false): array
    {
        $task->loadMissing(['assignee.resortAdmin', 'creator.resortAdmin']);
        $person = fn ($e) => $e ? ['id' => $e->id, 'emp_id' => $e->Emp_id, 'name' => $e->resortAdmin->full_name ?? null] : null;
        $out = [
            'id' => $task->id, 'title' => $task->title, 'description' => $task->description,
            'priority' => $task->priority, 'status' => $task->status,
            'due_at' => $task->due_at?->toDateTimeString(), 'completed_at' => $task->completed_at?->toDateTimeString(),
            'source_type' => $task->source_type, 'source_id' => $task->source_id,
            'assigned_to' => $person($task->assignee), 'created_by' => $person($task->creator),
            'proof_url' => TaskService::proofUrl($task),
        ];
        if ($withComments) {
            $out['comments'] = $task->comments()->with('employee.resortAdmin')->get()->map(fn ($c) => [
                'id' => $c->id, 'body' => $c->body, 'by' => $person($c->employee), 'created_at' => (string) $c->getRawOriginal('created_at'),
            ])->all();
        }
        return $out;
    }

    public function index(Request $request)
    {
        $employee = $this->employee();
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Employee not found.'], 403);
        }
        $request->validate([
            'status' => ['nullable', Rule::in(array_merge(Task::STATUSES, ['active']))],
            'scope'  => ['nullable', Rule::in(['assigned', 'created', 'all'])],
        ]);
        $q = TaskService::visibleQuery($employee, $request->scope === 'all')->with(['assignee.resortAdmin', 'creator.resortAdmin']);
        if ($request->scope === 'assigned') {
            $q->where('assigned_to', $employee->id);
        } elseif ($request->scope === 'created') {
            $q->where('created_by', $employee->id);
        }
        if ($request->status === 'active') {
            $q->whereIn('status', Task::OPEN);
        } elseif ($request->status) {
            $q->where('status', $request->status);
        }
        $tasks = $q->orderByRaw('due_at IS NULL')->orderBy('due_at')->orderByDesc('id')->paginate(20);

        return response()->json(['success' => true, 'data' => [
            'tasks' => collect($tasks->items())->map(fn ($t) => self::present($t))->all(),
            'current_page' => $tasks->currentPage(), 'last_page' => $tasks->lastPage(), 'total' => $tasks->total(),
        ]]);
    }

    /** POST api/tasks — create and assign (TaskService::assignableQuery decides who may be the assignee). */
    public function store(Request $request)
    {
        $employee = $this->employee();
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Employee not found.'], 403);
        }
        $task = TaskService::createManual($employee, $request->validate(TaskService::CREATE_RULES));
        return response()->json(['success' => true, 'message' => 'Task created.', 'data' => self::present($task)], 201);
    }

    /** GET api/tasks/assignees — the people the caller may assign a task to (?search= filters by name / Emp_id). */
    public function assignees(Request $request)
    {
        $employee = $this->employee();
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Employee not found.'], 403);
        }
        $request->validate(['search' => 'nullable|string|max:100']);
        $q = TaskService::assignableQuery($employee)->with('resortAdmin');
        if ($s = trim((string) $request->search)) {
            $q->where(fn ($w) => $w->where('Emp_id', 'like', "%{$s}%")
                ->orWhereHas('resortAdmin', fn ($a) => $a->whereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", ["%{$s}%"])));
        }
        return response()->json(['success' => true, 'data' => $q->orderBy('Emp_id')->limit(100)->get()
            ->map(fn ($e) => ['id' => $e->id, 'emp_id' => $e->Emp_id, 'name' => $e->resortAdmin->full_name ?? null])->values()]);
    }

    public function show($id)
    {
        $task = $this->find($id);
        if (!$task) {
            return response()->json(['success' => false, 'message' => 'Task not found.'], 404);
        }
        return response()->json(['success' => true, 'data' => self::present($task, true)]);
    }

    public function updateStatus(Request $request, $id)
    {
        $task = $this->find($id);
        if (!$task) {
            return response()->json(['success' => false, 'message' => 'Task not found.'], 404);
        }
        $request->validate(['status' => ['required', Rule::in(Task::STATUSES)]]);
        TaskService::setStatus($task, $request->status, $this->employee());
        return response()->json(['success' => true, 'message' => 'Task updated.', 'data' => self::present($task->fresh())]);
    }

    public function comment(Request $request, $id)
    {
        $task = $this->find($id);
        if (!$task) {
            return response()->json(['success' => false, 'message' => 'Task not found.'], 404);
        }
        $request->validate(['body' => 'required|string|max:2000']);
        TaskService::comment($task, $this->employee(), $request->body);
        return response()->json(['success' => true, 'message' => 'Comment added.', 'data' => self::present($task, true)]);
    }

    public function complete(Request $request, $id)
    {
        $task = $this->find($id);
        if (!$task) {
            return response()->json(['success' => false, 'message' => 'Task not found.'], 404);
        }
        $request->validate(['proof' => 'nullable|file|max:10240|mimes:jpg,jpeg,png,webp,heic,heif,pdf']);
        try {
            TaskService::complete($task, $this->employee(), $request->file('proof'));
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => 'Proof upload failed. Please try again.'], 500);
        }
        return response()->json(['success' => true, 'message' => 'Task completed.', 'data' => self::present($task->fresh())]);
    }
}

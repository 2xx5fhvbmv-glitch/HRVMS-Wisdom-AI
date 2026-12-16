<?php

namespace App\Http\Controllers\Resorts;

use App\Http\Controllers\Controller;
use App\Models\Task;
use App\Services\TaskService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** F6 "My Tasks": tasks assigned to or created by the signed-in employee (HR may tick "all of the resort"). */
class TaskController extends Controller
{
    private function employee()
    {
        return Auth::guard('resort-admin')->user()?->GetEmployee;
    }

    private function findOrFail($id): Task
    {
        $employee = $this->employee();
        $task = $employee ? Task::where('resort_id', $employee->resort_id)->find((int) $id) : null;
        abort_unless($task && TaskService::canSee($task, $employee), 404);
        return $task;
    }

    public function index(Request $request)
    {
        $page_title = 'My Tasks';
        $employee = $this->employee();
        $status = in_array($request->status, array_merge(Task::STATUSES, ['all']), true) ? $request->status : 'active';
        $tasks = collect();
        $assignees = collect();
        if ($employee) {
            $assignees = TaskService::assignableQuery($employee)->with('resortAdmin')->orderBy('Emp_id')->get();
            $q = TaskService::visibleQuery($employee, $request->boolean('all'))->with(['assignee.resortAdmin', 'creator.resortAdmin', 'comments.employee.resortAdmin']);
            if ($status === 'active') {
                $q->whereIn('status', Task::OPEN);
            } elseif ($status !== 'all') {
                $q->where('status', $status);
            }
            $tasks = $q->orderByRaw('due_at IS NULL')->orderBy('due_at')->orderByDesc('id')->limit(200)->get();
        }
        return view('resorts.tasks.index', compact('page_title', 'tasks', 'status', 'employee', 'assignees'));
    }

    public function store(Request $request)
    {
        $employee = $this->employee();
        abort_unless($employee, 403, 'Your account is not linked to an employee record.');
        TaskService::createManual($employee, $request->validate(TaskService::CREATE_RULES));
        return back()->with('success', 'Task created.');
    }

    public function complete(Request $request, $id)
    {
        $task = $this->findOrFail($id);
        $request->validate(['proof' => 'nullable|file|max:10240|mimes:jpg,jpeg,png,webp,heic,heif,pdf']);
        try {
            TaskService::complete($task, $this->employee(), $request->file('proof'));
        } catch (\RuntimeException $e) {
            return back()->with('error', 'Proof upload failed. Please try again.');
        }
        return back()->with('success', 'Task completed.');
    }

    public function comment(Request $request, $id)
    {
        $task = $this->findOrFail($id);
        $request->validate(['body' => 'required|string|max:2000']);
        TaskService::comment($task, $this->employee(), $request->body);
        return back()->with('success', 'Comment added.');
    }

    public function updateStatus(Request $request, $id)
    {
        $task = $this->findOrFail($id);
        $request->validate(['status' => ['required', Rule::in(['open', 'in_progress', 'cancelled'])]]);
        TaskService::setStatus($task, $request->status, $this->employee());
        return back()->with('success', 'Task updated.');
    }
}

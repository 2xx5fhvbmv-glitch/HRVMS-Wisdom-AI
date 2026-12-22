@extends('resorts.layouts.app')
@section('page_tab_title', $page_title)

@section('content')
@php
    $priorityClass = ['urgent' => 'bg-danger', 'high' => 'bg-warning text-dark', 'normal' => 'bg-secondary', 'low' => 'bg-light text-dark'];
    $statusLabel = ['open' => 'Open', 'in_progress' => 'In progress', 'done' => 'Done', 'cancelled' => 'Cancelled'];
    $isHr = $employee && \App\Helpers\Common::isHR($employee);
@endphp
<div class="body-wrapper pb-5">
    <div class="container-fluid">
        <div class="page-hedding">
            <div class="row justify-content-between g-3">
                <div class="col-auto">
                    <div class="page-title"><h1>{{ $page_title }}</h1></div>
                </div>
                <div class="col-auto">
                    <form method="GET" action="{{ route('resort.tasks.index') }}" class="d-flex gap-2 align-items-center">
                        <select name="status" class="form-select" onchange="this.form.submit()">
                            @foreach (['active' => 'Open & in progress', 'done' => 'Done', 'cancelled' => 'Cancelled', 'all' => 'All'] as $value => $label)
                                <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        @if ($isHr)
                            <label class="text-nowrap"><input type="checkbox" name="all" value="1" @checked(request()->boolean('all')) onchange="this.form.submit()"> Whole organization</label>
                        @endif
                    </form>
                </div>
            </div>
        </div>

        @if (session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
        @if (session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif
        @if ($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif

        @if ($employee)
            <details class="card mb-3" id="newTaskCard" @if ($errors->any()) open @endif>
                <summary class="p-3 fw-bold">New task</summary>
                <form method="POST" action="{{ route('resort.tasks.store') }}" class="row g-2 px-3 pb-3" id="newTaskForm">
                    @csrf
                    <div class="col-md-6">
                        <label class="form-label" for="taskTitle">Title</label>
                        <input type="text" name="title" id="taskTitle" class="form-control" maxlength="191" required value="{{ old('title') }}">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="taskAssignee">Assign to</label>
                        <select name="assigned_to" id="taskAssignee" class="form-select" required>
                            @foreach ($assignees as $a)
                                <option value="{{ $a->id }}" @selected((int) old('assigned_to', $employee->id) === (int) $a->id)>{{ $a->resortAdmin->full_name ?? '' }} ({{ $a->Emp_id }}){{ (int) $a->id === (int) $employee->id ? ' — me' : '' }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="taskDescription">Description</label>
                        <textarea name="description" id="taskDescription" class="form-control" rows="2" maxlength="5000">{{ old('description') }}</textarea>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="taskDue">Due date</label>
                        <input type="date" name="due_at" id="taskDue" class="form-control" min="{{ now()->toDateString() }}" value="{{ old('due_at') }}">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="taskPriority">Priority</label>
                        <select name="priority" id="taskPriority" class="form-select">
                            @foreach (\App\Models\Task::PRIORITIES as $p)
                                <option value="{{ $p }}" @selected(old('priority', 'normal') === $p)>{{ ucfirst($p) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4 d-flex align-items-end">
                        <button type="submit" class="btn btn-themeBlue">Create task</button>
                    </div>
                </form>
            </details>
        @endif

        <div class="card">
            @if (!$employee)
                <p class="p-3 mb-0">Your account is not linked to an employee record, so it has no tasks.</p>
            @elseif ($tasks->isEmpty())
                <p class="p-3 mb-0">No tasks here.</p>
            @else
                <div class="table-responsive">
                    <table class="table w-100 align-middle">
                        <thead>
                            <tr>
                                <th>Task</th>
                                <th>Priority</th>
                                <th>Status</th>
                                <th class="text-nowrap">Due</th>
                                <th class="text-nowrap">Assigned to</th>
                                <th class="text-nowrap">Created by</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($tasks as $task)
                                @php $overdue = $task->due_at && $task->due_at->isPast() && in_array($task->status, \App\Models\Task::OPEN, true); @endphp
                                <tr>
                                    <td>
                                        <strong>{{ $task->title }}</strong>
                                        @if ($task->description)<div class="small text-muted">{{ $task->description }}</div>@endif
                                        @if ($task->proof_path && ($url = \App\Services\TaskService::proofUrl($task)))
                                            <div class="small"><a href="{{ $url }}" target="_blank" rel="noopener">View proof</a></div>
                                        @endif
                                        <details class="small mt-1">
                                            <summary>Comments ({{ $task->comments->count() }})</summary>
                                            @foreach ($task->comments as $c)
                                                <div class="mt-1"><strong>{{ $c->employee->resortAdmin->full_name ?? 'System' }}:</strong> {{ $c->body }}</div>
                                            @endforeach
                                            <form method="POST" action="{{ route('resort.tasks.comment', $task->id) }}" class="d-flex gap-2 mt-2">
                                                @csrf
                                                <input type="text" name="body" class="form-control form-control-sm" maxlength="2000" required placeholder="Add a comment">
                                                <button type="submit" class="btn btn-sm btn-themeBlue">Send</button>
                                            </form>
                                        </details>
                                    </td>
                                    <td><span class="badge {{ $priorityClass[$task->priority] ?? 'bg-secondary' }}">{{ ucfirst($task->priority) }}</span></td>
                                    <td>{{ $statusLabel[$task->status] ?? $task->status }}</td>
                                    <td class="text-nowrap {{ $overdue ? 'text-danger fw-bold' : '' }}">{{ $task->due_at ? $task->due_at->format('d M Y') : '—' }}</td>
                                    <td class="text-nowrap">{{ $task->assignee->resortAdmin->full_name ?? '—' }}</td>
                                    <td class="text-nowrap">{{ $task->creator->resortAdmin->full_name ?? 'System' }}</td>
                                    <td>
                                        @if (in_array($task->status, \App\Models\Task::OPEN, true))
                                            <form method="POST" action="{{ route('resort.tasks.complete', $task->id) }}" enctype="multipart/form-data" class="d-flex gap-2 align-items-center mb-1">
                                                @csrf
                                                <input type="file" name="proof" class="form-control form-control-sm" accept=".jpg,.jpeg,.png,.webp,.heic,.heif,.pdf" title="Proof (optional)">
                                                <button type="submit" class="btn btn-sm btn-themeBlue text-nowrap">Mark done</button>
                                            </form>
                                            @if ($task->status === 'open')
                                                <form method="POST" action="{{ route('resort.tasks.status', $task->id) }}" class="d-inline">
                                                    @csrf
                                                    <input type="hidden" name="status" value="in_progress">
                                                    <button type="submit" class="btn btn-sm btn-outline-secondary text-nowrap">Start</button>
                                                </form>
                                            @endif
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</div>
@endsection

@extends('resorts.layouts.app')
@section('page_tab_title', $page_title)

@section('content')
<div class="body-wrapper pb-5">
    <div class="container-fluid">
        <div class="page-hedding" style="padding-bottom: 24px;">
            <div class="row justify-content-between g-3">
                <div class="col-auto">
                    <div class="page-title">
                        <span>Payroll</span>
                        <h1>{{ $page_title }}</h1>
                    </div>
                </div>
                <div class="col-auto">
                    <a href="{{ route('payroll.configration') }}" class="btn payroll-btn-neutral btn-sm">Back to Configuration</a>
                </div>
            </div>
        </div>

        @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
        @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif

        @if(!$group)
            <div class="card"><div class="card-body">
                <p class="mb-0">Your organization is not part of a group. Cost sharing is available once the platform administrator adds it to a group of companies.</p>
            </div></div>
        @else
            <div class="card mb-4">
                <div class="card-title">
                    <h3>Cost splits</h3>
                    <p class="text-muted mb-0">Group: <strong>{{ $group }}</strong>. Employees stay on this organization's payroll; the share below is charged to the other company.</p>
                </div>
                <div class="table-responsive">
                    <table class="table w-100">
                        <thead><tr><th>Employee</th><th>Company charged</th><th>Percent</th>@if($canEdit)<th>Action</th>@endif</tr></thead>
                        <tbody>
                            @forelse($splits as $s)
                                <tr>
                                    <td>{{ $s->employee_name }} <span class="text-muted">({{ $s->Emp_id }})</span></td>
                                    <td>{{ $s->target }}</td>
                                    <td>
                                        @if($canEdit)
                                            <form method="POST" action="{{ route('payroll.cost-split.save') }}" class="d-flex gap-2 align-items-center">
                                                @csrf
                                                <input type="hidden" name="employee_id" value="{{ $s->employee_id }}">
                                                <input type="hidden" name="target_resort_id" value="{{ $s->target_resort_id }}">
                                                <input type="number" name="percent" value="{{ $s->percent + 0 }}" min="0.01" max="100" step="0.01" class="form-control form-control-sm" style="max-width:110px" aria-label="Percent for {{ $s->employee_name }}" required>
                                                <button class="btn btn-sm payroll-btn-secondary">Save</button>
                                            </form>
                                        @else
                                            {{ $s->percent + 0 }}%
                                        @endif
                                    </td>
                                    @if($canEdit)
                                        <td>
                                            <form method="POST" action="{{ route('payroll.cost-split.destroy', $s->id) }}" onsubmit="return confirm('Remove this cost split?')">
                                                @csrf @method('DELETE')
                                                <button class="btn btn-sm btn-danger">Remove</button>
                                            </form>
                                        </td>
                                    @endif
                                </tr>
                            @empty
                                <tr><td colspan="4" class="text-muted">No cost splits yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @if($canEdit)
                    @if($targets->isEmpty())
                        <p class="text-muted m-3">Your group has no other organization yet.</p>
                    @else
                        <form method="POST" action="{{ route('payroll.cost-split.save') }}" class="row g-2 align-items-end m-2">
                            @csrf
                            <div class="col-md-4">
                                <label class="form-label" for="cs-emp">Employee</label>
                                <select name="employee_id" id="cs-emp" class="form-select" required>
                                    <option value="">Select employee</option>
                                    @foreach($employees as $e)<option value="{{ $e->id }}">{{ $e->employee_name }} ({{ $e->Emp_id }})</option>@endforeach
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="cs-target">Company charged</label>
                                <select name="target_resort_id" id="cs-target" class="form-select" required>
                                    @foreach($targets as $t)<option value="{{ $t->id }}">{{ $t->resort_name }}</option>@endforeach
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label" for="cs-pct">Percent</label>
                                <input type="number" name="percent" id="cs-pct" min="0.01" max="100" step="0.01" class="form-control" required>
                            </div>
                            <div class="col-md-2"><button class="btn payroll-btn-primary w-100">Add split</button></div>
                        </form>
                    @endif
                @endif
            </div>

            <div class="card">
                <div class="card-title">
                    <div class="row g-3 align-items-center justify-content-between">
                        <div class="col-auto"><h3>Cost charged to other companies</h3></div>
                        <div class="col-auto">
                            <form method="GET" action="{{ route('payroll.cost-split.index') }}" class="d-flex gap-2">
                                <input type="month" name="month" value="{{ $month }}" class="form-control form-control-sm" aria-label="Payroll month">
                                <button class="btn btn-sm payroll-btn-secondary">Show</button>
                            </form>
                        </div>
                    </div>
                    <p class="text-muted mb-0">Each employee's total earnings in this organization's payroll runs ending in the month × the split percent (splits as they are today).</p>
                </div>
                <div class="table-responsive">
                    <table class="table w-100">
                        <thead><tr><th>Company charged</th><th>Employees</th><th>Amount</th></tr></thead>
                        <tbody>
                            @forelse($report as $r)
                                <tr><td>{{ $r['target'] }}</td><td>{{ $r['employees'] }}</td><td>{{ $r['amount'] }}</td></tr>
                            @empty
                                <tr><td colspan="3" class="text-muted">No payroll for this month for employees with a cost split.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </div>
</div>
@endsection

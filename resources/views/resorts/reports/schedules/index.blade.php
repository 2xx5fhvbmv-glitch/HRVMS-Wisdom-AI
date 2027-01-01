@extends('resorts.layouts.app')
@section('page_tab_title', $page_title)

@section('content')
<div class="body-wrapper pb-5">
    <div class="container-fluid">
        <div class="page-hedding"><div class="page-title"><span>Reports</span><h1>{{ $page_title }}</h1></div></div>

        @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
        @if(session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif
        @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif

        <div class="card mb-4">
            <div class="card-title"><h3>New schedule</h3></div>
            <form method="POST" action="{{ route('resort.report.schedules.store') }}" class="row g-3">
                @csrf
                <div class="col-md-3"><label class="form-label" for="rs-group">Report group</label>
                    <input id="rs-group" name="report_group" class="form-control" required value="{{ old('report_group', $prefill['group'] ?? '') }}" placeholder="e.g. sos, payroll, visa"></div>
                <div class="col-md-3"><label class="form-label" for="rs-key">Report</label>
                    <input id="rs-key" name="report_key" class="form-control" required value="{{ old('report_key', $prefill['report'] ?? '') }}"></div>
                <div class="col-md-2"><label class="form-label" for="rs-freq">Frequency</label>
                    <select id="rs-freq" name="frequency" class="form-select">@foreach(\App\Services\Reports\ReportDistribution::FREQUENCIES as $f)<option value="{{ $f }}">{{ ucfirst($f) }}</option>@endforeach</select></div>
                <div class="col-md-2"><label class="form-label" for="rs-format">Format</label>
                    <select id="rs-format" name="format" class="form-select">@foreach(\App\Services\Reports\ReportDistribution::FORMATS as $f)<option value="{{ $f }}">{{ strtoupper($f) }}</option>@endforeach</select></div>
                <input type="hidden" name="filters" value="{{ old('filters', $prefill['filters'] ?? '') }}">
                <div class="col-md-6"><label class="form-label" for="rs-emp">Send to (employees)</label>
                    <select id="rs-emp" name="employee_ids[]" class="form-select" multiple size="6">
                        @foreach($employees as $e)<option value="{{ $e->id }}">{{ trim($e->first_name . ' ' . $e->last_name) }} ({{ $e->Emp_id }})</option>@endforeach
                    </select></div>
                <div class="col-md-6"><label class="form-label" for="rs-emails">Or emails of people with a login here</label>
                    <textarea id="rs-emails" name="emails" class="form-control" rows="6" placeholder="one per line">{{ old('emails') }}</textarea></div>
                <div class="col-12"><button type="submit" class="btn btn-themeBlue">Schedule</button></div>
            </form>
        </div>

        <div class="card mb-4">
            <div class="card-title"><h3>Schedules</h3></div>
            <div class="table-responsive"><table class="table">
                <thead><tr><th>Report</th><th>Frequency</th><th>Format</th><th>Recipients</th><th>Next run</th><th>Last run</th><th></th></tr></thead>
                <tbody>
                @forelse($schedules as $s)
                    @php($r = json_decode($s->recipients, true))
                    <tr>
                        <td>{{ $s->report_group }} › {{ $s->report_key }}</td><td>{{ ucfirst($s->frequency) }}</td><td>{{ strtoupper($s->format) }}</td>
                        <td>{{ count($r['employee_ids'] ?? []) + count($r['emails'] ?? []) }}</td>
                        <td>{{ $s->active ? ($s->next_run_at ? \Carbon\Carbon::parse($s->next_run_at)->format('d M Y H:i') : '—') : 'Paused' }}</td>
                        <td>{{ $s->last_run_at ? \Carbon\Carbon::parse($s->last_run_at)->format('d M Y H:i') : '—' }}</td>
                        <td class="text-nowrap">
                            <form method="POST" action="{{ route('resort.report.schedules.run', $s->id) }}" class="d-inline">@csrf<button class="btn btn-sm btn-outline-primary">Run now</button></form>
                            <form method="POST" action="{{ route('resort.report.schedules.toggle', $s->id) }}" class="d-inline">@csrf<button class="btn btn-sm btn-outline-secondary">{{ $s->active ? 'Pause' : 'Resume' }}</button></form>
                            <form method="POST" action="{{ route('resort.report.schedules.destroy', $s->id) }}" class="d-inline">@csrf @method('DELETE')<button class="btn btn-sm btn-outline-danger">Delete</button></form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-muted">No scheduled reports yet. Open a report and choose “Schedule”, or fill in the form above.</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </div>

        <div class="card">
            <div class="card-title"><h3>Archive</h3></div>
            <div class="table-responsive"><table class="table">
                <thead><tr><th>Run</th><th>Report</th><th>Status</th><th>Recipients</th><th></th></tr></thead>
                <tbody>
                @forelse($runs as $run)
                    <tr>
                        <td>{{ \Carbon\Carbon::parse($run->created_at)->format('d M Y H:i') }}</td>
                        <td>{{ $run->file_name ?: $run->report_group . ' › ' . $run->report_key }}</td>
                        <td>{{ $run->status === 'done' ? 'Sent' : 'Failed: ' . $run->error }}</td>
                        <td>{{ $run->recipient_count }}</td>
                        <td>@if($run->status === 'done')<a href="{{ route('resort.report.schedules.download', $run->id) }}">Download</a>@endif</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-muted">No runs yet.</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </div>
    </div>
</div>
@endsection

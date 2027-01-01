@extends('resorts.layouts.app')
@section('page_tab_title', $page_title)

@section('content')
<style>
    #pay-scales-hero { padding-bottom: 40px; }
    .npc-dv { direction: rtl; font-family: 'MV Faseyha', 'Faruma', sans-serif; }
    .npc-mismatch { color: #c0392b; font-weight: 600; }
    .npc-ok { color: #1e8449; }
    @media (max-width: 575.98px) { #pay-scales-hero { padding-bottom: 0; } }
</style>
<div class="body-wrapper pb-5">
    <div class="container-fluid">
        <div class="page-hedding" id="pay-scales-hero">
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

        @if (session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
        @if ($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif

        <p class="text-muted">Type the scales from the NPC documents with the Dhivehi and English labels side by side, so they can be checked on screen against the source. Amounts are MVR as written in the documents. This screen does not change any salary or payroll.</p>

        {{-- New scale --}}
        <div class="card mb-4">
            <div class="card-title"><h3>Add pay scale</h3></div>
            <form method="POST" action="{{ route('payroll.pay-scales.save-scale') }}" class="row g-2 p-3">
                @csrf
                <div class="col-md-3"><input name="name" class="form-control" placeholder="Name (English)" required></div>
                <div class="col-md-3"><input name="name_dv" class="form-control npc-dv" lang="dv" placeholder="Name (Dhivehi)"></div>
                <div class="col-md-3"><input name="source_document" class="form-control" placeholder="Source document / reference"></div>
                <div class="col-md-2"><input type="date" name="effective_from" class="form-control" title="Effective from"></div>
                <div class="col-md-1"><button class="btn payroll-btn-secondary btn-sm">Add</button></div>
            </form>
        </div>

        @forelse ($scales as $scale)
        <div class="card mb-4">
            <div class="card-title">
                <h3>{{ $scale->name }} @if($scale->name_dv)<span class="npc-dv ms-2">{{ $scale->name_dv }}</span>@endif
                    @unless($scale->is_active)<span class="badge bg-secondary ms-2">Inactive</span>@endunless</h3>
                <small class="text-muted">{{ $scale->source_document ?: 'No source document noted' }}@if($scale->effective_from) · effective {{ \Carbon\Carbon::parse($scale->effective_from)->format('d M Y') }}@endif</small>
            </div>

            <div class="table-responsive">
                <table class="table w-100">
                    <thead>
                        <tr><th>Grade</th><th>Step</th><th>Dhivehi</th><th>English</th><th class="text-end">Amount (MVR)</th><th>Compare (assigned employees)</th><th></th></tr>
                    </thead>
                    <tbody>
                    @forelse ($steps[$scale->id] ?? [] as $step)
                        <tr>
                            <td>{{ $step->grade }}</td>
                            <td>{{ $step->step }}</td>
                            <td class="npc-dv" lang="dv">{{ $step->grade_dv }}</td>
                            <td>{{ $step->grade }} / step {{ $step->step }}</td>
                            <td class="text-end">{{ number_format($step->amount_mvr, 2) }}</td>
                            <td>
                                @foreach ($assigned[$step->id] ?? [] as $e)
                                    @php $diff = round($e->basic_mvr - $step->amount_mvr, 2); @endphp
                                    <div class="{{ abs($diff) >= 0.01 ? 'npc-mismatch' : 'npc-ok' }}">
                                        {{ trim($e->first_name . ' ' . $e->last_name) }} ({{ $e->Emp_id }}): NPC {{ number_format($step->amount_mvr, 2) }} vs basic {{ number_format($e->basic_mvr, 2) }} MVR
                                        @if(abs($diff) >= 0.01) — Mismatch ({{ $diff > 0 ? '+' : '' }}{{ number_format($diff, 2) }}) @else — Matches @endif
                                    </div>
                                @endforeach
                            </td>
                            <td>
                                <form method="POST" action="{{ route('payroll.pay-scales.delete-step', $step->id) }}" onsubmit="return confirm('Delete this grade/step? Employees on it will be unassigned.')">
                                    @csrf @method('DELETE')<button class="btn btn-link btn-sm text-danger p-0">Delete</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-muted">No grades/steps yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            <form method="POST" action="{{ route('payroll.pay-scales.save-step') }}" class="row g-2 p-3">
                @csrf <input type="hidden" name="pay_scale_id" value="{{ $scale->id }}">
                <div class="col-md-2"><input name="grade" class="form-control" placeholder="Grade (English)" required></div>
                <div class="col-md-1"><input type="number" name="step" min="0" class="form-control" placeholder="Step" required></div>
                <div class="col-md-3"><input name="grade_dv" class="form-control npc-dv" lang="dv" placeholder="Grade (Dhivehi)"></div>
                <div class="col-md-2"><input type="number" step="0.01" min="0" name="amount_mvr" class="form-control" placeholder="Amount MVR" required></div>
                <div class="col-md-2"><button class="btn payroll-btn-secondary btn-sm">Add / correct step</button></div>
            </form>

            <h4 class="px-3 mt-2">Allowances</h4>
            <div class="table-responsive">
                <table class="table w-100">
                    <thead><tr><th>Dhivehi</th><th>English</th><th>Type</th><th class="text-end">Value</th><th></th></tr></thead>
                    <tbody>
                    @forelse ($allowances[$scale->id] ?? [] as $a)
                        <tr>
                            <td class="npc-dv" lang="dv">{{ $a->name_dv }}</td>
                            <td>{{ $a->name }}</td>
                            <td>{{ $a->kind === 'percent' ? '% of step amount' : 'Fixed (MVR)' }}</td>
                            <td class="text-end">{{ number_format($a->value, 2) }}{{ $a->kind === 'percent' ? '%' : '' }}</td>
                            <td>
                                <form method="POST" action="{{ route('payroll.pay-scales.delete-allowance', $a->id) }}" onsubmit="return confirm('Delete this allowance?')">
                                    @csrf @method('DELETE')<button class="btn btn-link btn-sm text-danger p-0">Delete</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-muted">No allowances yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            <form method="POST" action="{{ route('payroll.pay-scales.save-allowance') }}" class="row g-2 p-3">
                @csrf <input type="hidden" name="pay_scale_id" value="{{ $scale->id }}">
                <div class="col-md-3"><input name="name" class="form-control" placeholder="Allowance (English)" required></div>
                <div class="col-md-3"><input name="name_dv" class="form-control npc-dv" lang="dv" placeholder="Allowance (Dhivehi)"></div>
                <div class="col-md-2"><select name="kind" class="form-select"><option value="fixed">Fixed (MVR)</option><option value="percent">% of step amount</option></select></div>
                <div class="col-md-2"><input type="number" step="0.01" min="0" name="value" class="form-control" placeholder="Value" required></div>
                <div class="col-md-2"><button class="btn payroll-btn-secondary btn-sm">Add allowance</button></div>
            </form>
        </div>
        @empty
            <div class="card mb-4 p-3 text-muted">No pay scales yet. Add the first one above.</div>
        @endforelse

        @if ($scales->isNotEmpty())
        <div class="card">
            <div class="card-title"><h3>Assign an employee to a grade/step</h3></div>
            <form method="POST" action="{{ route('payroll.pay-scales.assign') }}" class="row g-2 p-3">
                @csrf
                <div class="col-md-4">
                    <select name="employee_id" class="form-select" required>
                        <option value="">Employee…</option>
                        @foreach ($employees as $e)<option value="{{ $e->id }}">{{ $e->Emp_id }} — {{ trim($e->first_name . ' ' . $e->last_name) }}</option>@endforeach
                    </select>
                </div>
                <div class="col-md-4">
                    <select name="pay_scale_step_id" class="form-select">
                        <option value="">No grade/step (unassign)</option>
                        @foreach ($scales as $scale)
                            @foreach ($steps[$scale->id] ?? [] as $step)<option value="{{ $step->id }}">{{ $scale->name }} · {{ $step->grade }} step {{ $step->step }} ({{ number_format($step->amount_mvr, 2) }} MVR)</option>@endforeach
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2"><button class="btn payroll-btn-secondary btn-sm">Save</button></div>
            </form>
        </div>
        @endif
    </div>
</div>
@endsection

@extends('resorts.layouts.app')
@section('page_tab_title', $page_title)

@section('content')
<div class="body-wrapper pb-5">
    <div class="container-fluid">
        <div class="page-hedding">
            <div class="page-title"><span>Settings</span><h1>{{ $page_title }}</h1></div>
        </div>
        @unless($canEdit)<div class="alert alert-info">Read only — only the HR head can change policies, rules and labels.</div>@endunless

        <ul class="nav nav-tabs mb-3" role="tablist">
            @foreach(['policies' => 'Policies', 'lineage' => 'Lineage', 'simulator' => 'Simulator', 'rules' => 'Advanced Rules', 'labels' => 'Labels', 'audit' => 'Audit'] as $id => $label)
                <li class="nav-item" role="presentation"><button class="nav-link @if($loop->first) active @endif" data-bs-toggle="tab" data-bs-target="#pt-{{ $id }}" type="button" role="tab">{{ $label }}</button></li>
            @endforeach
        </ul>

        <div class="tab-content">
            {{-- Policies --}}
            <div class="tab-pane fade show active" id="pt-policies" role="tabpanel">
                <div class="card mb-3">
                    <div class="card-title"><h3>Overrides</h3></div>
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead><tr><th>Policy</th><th>Applies to</th><th>Value</th><th>From</th><th>To</th><th>Version</th><th></th></tr></thead>
                            <tbody>
                            @forelse($values as $v)
                                <tr>
                                    <td><code>{{ $v->policy_key }}</code></td>
                                    <td>{{ str_replace('_', ' ', $v->scope_type) }}{{ $v->scope_id !== null ? ': ' . $v->scope_id : '' }}</td>
                                    <td><code>{{ \Illuminate\Support\Str::limit($v->value, 80) }}</code></td>
                                    <td>{{ $v->effective_from ?? '—' }}</td><td>{{ $v->effective_to ?? '—' }}</td><td>{{ $v->version }}</td>
                                    <td>@if($canEdit)<button class="btn btn-link btn-sm text-danger p-0 js-del" data-url="{{ route('resort.policy-tools.values.delete', $v->id) }}">Remove</button>@endif</td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="text-muted">No overrides — every policy uses its default.</td></tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
                @if($canEdit)
                <div class="card mb-3">
                    <div class="card-title"><h3>Add an override</h3></div>
                    <form id="ptValueForm" class="row g-2">
                        <div class="col-md-4"><label class="form-label">Policy</label>
                            <select name="policy_key" class="form-select" required>
                                @foreach($definitions as $d)<option value="{{ $d->key }}" data-type="{{ $d->value_type }}">{{ $d->key }} ({{ $d->value_type }})</option>@endforeach
                            </select></div>
                        <div class="col-md-2"><label class="form-label">Scope</label>
                            <select name="scope_type" class="form-select">@foreach($scopes as $s)<option value="{{ $s }}">{{ str_replace('_', ' ', $s) }}</option>@endforeach</select></div>
                        <div class="col-md-2"><label class="form-label">Scope id</label><input name="scope_id" class="form-control" placeholder="dept id, rank, local…"></div>
                        <div class="col-md-4"><label class="form-label">Value</label><input name="value" class="form-control" placeholder='e.g. 1.5, true, [5,6], hourly_rate * hours * 2'></div>
                        <div class="col-md-2"><label class="form-label">From</label><input type="date" name="effective_from" class="form-control"></div>
                        <div class="col-md-2"><label class="form-label">To</label><input type="date" name="effective_to" class="form-control"></div>
                        <div class="col-md-2 d-flex align-items-end"><button class="btn btn-themeBlue">Save</button></div>
                    </form>
                </div>
                @endif
                <div class="card">
                    <div class="card-title"><h3>Definitions (defaults)</h3></div>
                    <div class="table-responsive" style="max-height:400px;overflow:auto">
                        <table class="table table-sm"><thead><tr><th>Policy</th><th>Type</th><th>Default</th><th>Meaning</th></tr></thead><tbody>
                        @foreach($definitions as $d)<tr><td><code>{{ $d->key }}</code></td><td>{{ $d->value_type }}</td><td><code>{{ \Illuminate\Support\Str::limit($d->default_value, 60) }}</code></td><td><small>{{ $d->description }}</small></td></tr>@endforeach
                        </tbody></table>
                    </div>
                </div>
            </div>

            {{-- Lineage --}}
            <div class="tab-pane fade" id="pt-lineage" role="tabpanel">
                <div class="card">
                    <div class="row g-2 mb-2">
                        <div class="col-md-5"><select id="ptLineageEmp" class="form-select" aria-label="Employee"><option value="">Choose an employee</option>
                            @foreach($employees as $e)<option value="{{ $e->id }}">{{ $e->Emp_id }} — {{ $e->resortAdmin->full_name ?? '' }}</option>@endforeach</select></div>
                        <div class="col-md-3"><input type="date" id="ptLineageDate" class="form-control" aria-label="Date"></div>
                        <div class="col-md-2"><button class="btn btn-themeBlue" id="ptLineageBtn">Show</button></div>
                    </div>
                    <div class="table-responsive"><table class="table table-sm"><thead><tr><th>Policy</th><th>Value</th><th>Comes from</th><th>Layers</th></tr></thead><tbody id="ptLineageBody"></tbody></table></div>
                </div>
            </div>

            {{-- Simulator --}}
            <div class="tab-pane fade" id="pt-simulator" role="tabpanel">
                <div class="card">
                    <p class="text-muted">Try draft values on a sample of employees. Nothing is saved.</p>
                    <label class="form-label" for="ptDrafts">Draft values (JSON list)</label>
                    <textarea id="ptDrafts" class="form-control mb-2" rows="5">[{"policy_key": "payroll.ot_multiplier_normal", "scope_type": "tenant", "value": 1.5}]</textarea>
                    <label class="form-label" for="ptChain">Draft leave approval chain (optional JSON)</label>
                    <textarea id="ptChain" class="form-control mb-2" rows="2" placeholder='{"mode": "steps", "steps": [{"approver_type": "reporting_manager"}, {"approver_type": "hr_department"}]}'></textarea>
                    <label class="form-label" for="ptSimEmps">Employees (optional; default the first 10)</label>
                    <select id="ptSimEmps" class="form-select mb-2" multiple size="5">@foreach($employees as $e)<option value="{{ $e->id }}">{{ $e->Emp_id }} — {{ $e->resortAdmin->full_name ?? '' }}</option>@endforeach</select>
                    <button class="btn btn-themeBlue" id="ptSimBtn" @disabled(!$canEdit)>Run simulation</button>
                    <div id="ptSimOut" class="mt-3"></div>
                </div>
            </div>

            {{-- Advanced Rules --}}
            <div class="tab-pane fade" id="pt-rules" role="tabpanel">
                <div class="card mb-3">
                    <table class="table table-sm"><thead><tr><th>Rule</th><th>Event</th><th>Condition</th><th>Actions</th><th>Active</th><th></th></tr></thead><tbody>
                    @forelse($rules as $r)
                        <tr><td>{{ $r->name }}</td><td>{{ str_replace('_', ' ', $r->event) }}</td><td><code>{{ $r->condition ?: 'always' }}</code></td>
                            <td><small><code>{{ $r->actions }}</code></small></td><td>{{ $r->is_active ? 'Yes' : 'No' }}</td>
                            <td>@if($canEdit)<button class="btn btn-link btn-sm text-danger p-0 js-del" data-url="{{ route('resort.policy-tools.rules.delete', $r->id) }}">Remove</button>@endif</td></tr>
                    @empty
                        <tr><td colspan="6" class="text-muted">No rules yet.</td></tr>
                    @endforelse
                    </tbody></table>
                </div>
                @if($canEdit)
                <div class="card">
                    <div class="card-title"><h3>New rule</h3></div>
                    <form id="ptRuleForm" class="row g-2">
                        <div class="col-md-4"><label class="form-label">Name</label><input name="name" class="form-control" maxlength="150" required></div>
                        <div class="col-md-3"><label class="form-label">When</label><select name="event" id="ptRuleEvent" class="form-select">
                            @foreach($events as $ev => $fields)<option value="{{ $ev }}" data-fields="{{ implode(', ', $fields) }}">{{ str_replace('_', ' ', $ev) }}</option>@endforeach</select></div>
                        <div class="col-md-5"><label class="form-label">If (empty = always)</label><input name="condition" class="form-control" placeholder="leave_days > 14 and is_expat">
                            <small class="text-muted">Fields: <span id="ptRuleFields"></span></small></div>
                        <div class="col-12"><label class="form-label">Then (JSON list; create_task, notify, set_policy, block)</label>
                            <textarea name="actions" class="form-control" rows="3">[{"type": "create_task", "assign_to": "hr_head", "message": "Check long leave for {name}", "priority": "high"}]</textarea>
                            <small class="text-muted">assign_to / to: hr_head, manager, employee. block (leave applied only): {"type":"block","message":"..."}. set_policy: {"type":"set_policy","policy_key":"people.promotion_letter_auto_send","value":false}.</small></div>
                        <div class="col-md-2"><button class="btn btn-themeBlue">Save rule</button></div>
                    </form>
                </div>
                @endif
            </div>

            {{-- Labels --}}
            <div class="tab-pane fade" id="pt-labels" role="tabpanel">
                <div class="card">
                    <p class="text-muted">Rename what people see. Ranks stay the same everywhere; only their names change. Empty = default.</p>
                    <h6>Ranks</h6>
                    @foreach($ranks as $num => $r)
                        <div class="row g-1 mb-1 align-items-center"><div class="col-md-3"><small>{{ $num }} · {{ $r['default'] }}</small></div>
                            <div class="col-md-5"><input class="form-control form-control-sm js-label" data-kind="rank" data-ref="{{ $num }}" value="{{ $labelMap['rank'][$num] ?? '' }}" placeholder="{{ $r['default'] }}" @disabled(!$canEdit) aria-label="Rank {{ $num }} label"></div></div>
                    @endforeach
                    <h6 class="mt-3">Modules and menu pages</h6>
                    @foreach($menu as $m)
                        <div class="row g-1 mb-1 align-items-center"><div class="col-md-3"><strong><small>{{ $m->module_name }}</small></strong></div>
                            <div class="col-md-5"><input class="form-control form-control-sm js-label" data-kind="module" data-ref="{{ $m->id }}" value="{{ $labelMap['module'][$m->id] ?? '' }}" placeholder="{{ $m->module_name }}" @disabled(!$canEdit) aria-label="{{ $m->module_name }} label"></div></div>
                        @foreach($pages->where('Module_Id', $m->id) as $pg)
                            <div class="row g-1 mb-1 align-items-center"><div class="col-md-3 ps-4"><small>{{ $pg->page_name }}</small></div>
                                <div class="col-md-5"><input class="form-control form-control-sm js-label" data-kind="page" data-ref="{{ $pg->id }}" value="{{ $labelMap['page'][$pg->id] ?? '' }}" placeholder="{{ $pg->page_name }}" @disabled(!$canEdit) aria-label="{{ $pg->page_name }} label"></div></div>
                        @endforeach
                    @endforeach
                </div>
            </div>

            {{-- Audit --}}
            <div class="tab-pane fade" id="pt-audit" role="tabpanel">
                <div class="card table-responsive">
                    <table class="table table-sm"><thead><tr><th>When</th><th>Who</th><th>What</th><th>Action</th><th>After</th></tr></thead><tbody>
                    @foreach($audits as $a)
                        <tr><td>{{ $a->created_at }}</td><td>{{ $a->actor_type }} #{{ $a->actor_id }}</td><td>{{ $a->entity }} {{ $a->entity_id }}</td><td>{{ $a->action }}</td>
                            <td><small><code>{{ \Illuminate\Support\Str::limit((string) $a->after, 120) }}</code></small></td></tr>
                    @endforeach
                    </tbody></table>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@section('import-scripts')
<script>
(function () {
    var token = '{{ csrf_token() }}';
    function err(x) { var j = x.responseJSON || {}; toastr.error(j.errors ? Object.values(j.errors)[0][0] : (j.message || 'Something went wrong.')); }
    function done(r) { toastr.success(r.message || 'Saved.'); setTimeout(function () { location.reload(); }, 600); }

    $('#ptValueForm').on('submit', function (e) {
        e.preventDefault();
        $.post('{{ route('resort.policy-tools.values.save') }}', $(this).serialize() + '&_token=' + token).done(done).fail(err);
    });
    $(document).on('click', '.js-del', function () {
        if (!confirm('Remove this?')) return;
        $.ajax({ url: $(this).data('url'), method: 'DELETE', data: { _token: token } }).done(done).fail(err);
    });
    $('#ptLineageBtn').on('click', function () {
        $.get('{{ route('resort.policy-tools.lineage') }}', { employee_id: $('#ptLineageEmp').val(), date: $('#ptLineageDate').val() }).done(function (r) {
            var body = $('#ptLineageBody').empty();
            r.data.forEach(function (p) {
                var tr = $('<tr>');
                tr.append($('<td>').append($('<code>').text(p.key)));
                tr.append($('<td>').append($('<code>').text(JSON.stringify(p.value))));
                tr.append($('<td>').text(p.source.replace('_', ' ') + (p.source_id !== null && p.source_id !== undefined ? ' #' + p.source_id : '')));
                tr.append($('<td>').append($('<small>').text(p.layers.map(function (l) { return l.scope_type + '=' + JSON.stringify(l.value); }).join(' → '))));
                body.append(tr);
            });
        }).fail(err);
    });
    $('#ptSimBtn').on('click', function () {
        var drafts, chain = null;
        try { drafts = JSON.parse($('#ptDrafts').val() || '[]'); chain = $('#ptChain').val().trim() ? JSON.parse($('#ptChain').val()) : null; }
        catch (e) { toastr.error('The drafts must be valid JSON.'); return; }
        $.ajax({ url: '{{ route('resort.policy-tools.simulate') }}', method: 'POST', contentType: 'application/json',
            data: JSON.stringify({ _token: token, drafts: drafts, chain: chain, employee_ids: $('#ptSimEmps').val() || [] }),
            headers: { 'X-CSRF-TOKEN': token } }).done(function (r) {
            var out = $('#ptSimOut').empty().append($('<p>').text(r.data.changed + ' of ' + r.data.employees.length + ' employees change. Nothing was saved.'));
            var t = $('<table class="table table-sm">').append('<thead><tr><th>Employee</th><th>What changes</th></tr></thead>'), tb = $('<tbody>');
            r.data.employees.forEach(function (e) {
                var c = Object.keys(e.changes).map(function (k) { return k + ': ' + JSON.stringify(e.changes[k].before) + ' → ' + JSON.stringify(e.changes[k].after); }).join('; ');
                tb.append($('<tr>').append($('<td>').text(e.emp_id + ' ' + (e.name || ''))).append($('<td>').text(c || 'no change')));
            });
            out.append(t.append(tb));
        }).fail(err);
    });
    $('#ptRuleEvent').on('change', function () { $('#ptRuleFields').text($(this).find(':selected').data('fields')); }).trigger('change');
    $('#ptRuleForm').on('submit', function (e) {
        e.preventDefault();
        $.post('{{ route('resort.policy-tools.rules.save') }}', $(this).serialize() + '&_token=' + token).done(done).fail(err);
    });
    $('.js-label').on('change', function () {
        $.post('{{ route('resort.policy-tools.labels.save') }}', { _token: token, kind: $(this).data('kind'), ref: $(this).data('ref'), label: $(this).val() })
            .done(function (r) { toastr.success(r.message); }).fail(err);
    });
})();
</script>
@endsection

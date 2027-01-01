@extends('resorts.layouts.app')
@section('page_tab_title', $page_title)

@section('content')
<div class="body-wrapper pb-5">
    <div class="container-fluid">
        <div class="page-hedding"><div class="page-title"><span>People</span><h1>{{ $page_title }}</h1></div></div>
        @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
        @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif

        <div class="row g-4">
            <div class="col-lg-5">
                <div class="card mb-4">
                    <div class="card-title"><h3>Ask HR</h3></div>
                    <form method="POST" action="{{ route('resort.hr_tickets.store') }}">
                        @csrf
                        <label class="form-label" for="ht-cat">Category</label>
                        <select id="ht-cat" name="category" class="form-select mb-2">@foreach($categories as $c)<option>{{ $c }}</option>@endforeach</select>
                        <label class="form-label" for="ht-sub">Subject</label>
                        <input id="ht-sub" name="subject" class="form-control mb-2" maxlength="255" required value="{{ old('subject') }}">
                        <label class="form-label" for="ht-desc">What do you need?</label>
                        <textarea id="ht-desc" name="description" class="form-control mb-2" rows="4" required>{{ old('description') }}</textarea>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="share_ai_chat" value="1" id="ht-share">
                            <label class="form-check-label" for="ht-share">Attach my Wisdom AI chat from this session (HR will be able to read it)</label>
                        </div>
                        <button class="btn btn-themeBlue">Send to HR</button>
                    </form>
                </div>
                <div class="card">
                    <div class="card-title"><h3>{{ $isHr ? 'All tickets' : 'My tickets' }}</h3></div>
                    <ul class="list-unstyled mb-0">
                        @forelse($tickets as $t)
                            @php($late = $t->status !== 'resolved' && now()->gt($t->first_response_at ? $t->resolve_due_at : $t->response_due_at))
                            <li class="border-bottom py-2">
                                <a href="{{ route('resort.hr_tickets.index', ['ticket' => $t->id]) }}">#{{ $t->id }} {{ $t->subject }}</a>
                                <small class="d-block text-muted">{{ ucfirst($t->status) }}{{ $t->category ? ' · ' . $t->category : '' }}
                                    · {{ $t->first_response_at ? 'resolve by' : 'reply by' }} {{ \Carbon\Carbon::parse($t->first_response_at ? $t->resolve_due_at : $t->response_due_at)->format('d M H:i') }}
                                    @if($late)<strong class="text-danger">· overdue</strong>@endif</small>
                            </li>
                        @empty
                            <li class="text-muted">No tickets.</li>
                        @endforelse
                    </ul>
                </div>
            </div>
            <div class="col-lg-7">
                @if($current)
                    <div class="card">
                        <div class="card-title"><h3>#{{ $current->id }} {{ $current->subject }}</h3></div>
                        <p class="text-muted mb-2">{{ ucfirst($current->status) }} · opened {{ \Carbon\Carbon::parse($current->created_at)->format('d M Y H:i') }}</p>
                        <p style="white-space:pre-line">{{ $current->description }}</p>
                        @php($handoff = $current->ai_handoff_summary ? json_decode($current->ai_handoff_summary, true) : null)
                        @if($isHr && $handoff)
                            <div class="border rounded p-2 mb-2 bg-light">
                                <strong>From the AI chat</strong>@if(!empty($handoff['ai'])) <span class="badge bg-secondary">AI summary</span>@endif
                                <div><small class="text-muted">Asked:</small> {{ $handoff['question'] ?? '' }}</div>
                                <div><small class="text-muted">AI answered:</small> {{ $handoff['answered'] ?? '' }}</div>
                                <div><small class="text-muted">Still open:</small> {{ $handoff['unresolved'] ?? '' }}</div>
                                @if($current->ai_transcript)<details class="mt-1"><summary>Full chat</summary><div class="small" style="white-space:pre-wrap">{{ $current->ai_transcript }}</div></details>@endif
                            </div>
                        @endif
                        @php($triage = $current->triage ? json_decode($current->triage, true) : null)
                        @if($isHr)
                            <form method="POST" action="{{ route('resort.hr_tickets.triage', $current->id) }}" class="d-flex flex-wrap gap-2 align-items-end mb-3">
                                @csrf
                                <div><label class="form-label small mb-0" for="tg-cat">Category</label>
                                    <select id="tg-cat" name="category" class="form-select form-select-sm"><option value="">—</option>@foreach($categories as $c)<option @selected(($current->category ?: ($triage['category'] ?? null)) === $c)>{{ $c }}</option>@endforeach</select></div>
                                <div><label class="form-label small mb-0" for="tg-pri">Priority</label>
                                    <select id="tg-pri" name="priority" class="form-select form-select-sm">@foreach(\App\Services\Support\TicketAi::PRIORITIES as $p)<option value="{{ $p }}" @selected(($current->priority !== 'normal' ? $current->priority : ($triage['priority'] ?? 'normal')) === $p)>{{ ucfirst($p) }}</option>@endforeach</select></div>
                                <div><label class="form-label small mb-0" for="tg-grp">Group</label>
                                    <select id="tg-grp" name="assignee_group" class="form-select form-select-sm"><option value="">—</option>@foreach(\App\Services\Support\TicketAi::GROUPS['hr_tickets'] as $g)<option @selected(($current->assignee_group ?: ($triage['group'] ?? null)) === $g)>{{ $g }}</option>@endforeach</select></div>
                                <button class="btn btn-sm btn-outline-primary">Save</button>
                                @if($triage)<small class="text-muted w-100">Suggested by {{ $triage['source'] === 'ai' ? 'AI' : ($triage['source'] === 'rule' ? 'a keyword rule' : 'nobody') }}: {{ $triage['category'] ?? '—' }} · {{ $triage['priority'] ?? '' }} · {{ $triage['group'] ?? '—' }}{{ !empty($triage['reason']) ? ' — ' . $triage['reason'] : '' }}</small>@endif
                            </form>
                        @endif
                        @foreach($thread as $m)
                            <div class="border rounded p-2 mb-2"><strong>{{ $m['by'] }}</strong> <small class="text-muted">{{ \Carbon\Carbon::parse($m['at'])->format('d M H:i') }}</small>
                                <div style="white-space:pre-line">{{ $m['body'] }}</div></div>
                        @endforeach
                        @if($current->status !== 'resolved')
                            <form method="POST" action="{{ route('resort.hr_tickets.reply', $current->id) }}" class="mb-2">
                                @csrf
                                <textarea name="body" class="form-control mb-2" rows="3" required aria-label="Reply"></textarea>
                                <button class="btn btn-themeBlue">Reply</button>
                            </form>
                            <form method="POST" action="{{ route('resort.hr_tickets.resolve', $current->id) }}">@csrf<button class="btn btn-outline-success btn-sm">Mark resolved</button></form>
                        @endif
                    </div>
                @else
                    <div class="card"><p class="text-muted mb-0">Pick a ticket to see the conversation.</p></div>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection

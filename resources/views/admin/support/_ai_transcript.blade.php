{{-- Wave C 2b: triage suggestion (rules first, AI only when no rule matched) and the AI-chat handoff summary. --}}
@php($wcTriage = !empty($support->triage) ? json_decode($support->triage, true) : null)
@php($wcHandoff = !empty($support->ai_handoff_summary) ? json_decode($support->ai_handoff_summary, true) : null)
@if($wcTriage)
  <p class="small mb-2"><strong>Suggested:</strong> {{ $wcTriage['priority'] ?? '' }} priority · {{ $wcTriage['group'] ?? '—' }}{{ !empty($wcTriage['category']) ? ' · ' . $wcTriage['category'] : '' }}
    <span class="text-muted">({{ ($wcTriage['source'] ?? '') === 'ai' ? 'AI' : 'keyword rule' }}{{ !empty($wcTriage['reason']) ? ': ' . $wcTriage['reason'] : '' }})</span></p>
@endif
@if($wcHandoff)
  <div class="small mb-2"><strong>From the AI chat{{ !empty($wcHandoff['ai']) ? ' (AI summary)' : '' }}:</strong>
    Asked: {{ $wcHandoff['question'] ?? '' }} · AI answered: {{ $wcHandoff['answered'] ?? '' }} · Still open: {{ $wcHandoff['unresolved'] ?? '' }}</div>
@endif
{{-- People AI sprint 3: the user's Wisdom AI chat from before they raised this ticket (SupportController::wisdomTranscript). --}}
@if(!empty($support->ai_transcript))
  <details class="mb-3">
    <summary class="fw-600">Earlier Wisdom AI chat</summary>
    <div class="small mt-2" style="white-space: pre-wrap;">{{ $support->ai_transcript }}</div>
  </details>
@endif

{{-- People AI sprint 3: the user's Wisdom AI chat from before they raised this ticket (SupportController::wisdomTranscript). --}}
@if(!empty($support->ai_transcript))
  <details class="mb-3">
    <summary class="fw-600">Earlier Wisdom AI chat</summary>
    <div class="small mt-2" style="white-space: pre-wrap;">{{ $support->ai_transcript }}</div>
  </details>
@endif

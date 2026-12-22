{{-- W4 onboarding track panel: readiness before credentials, team, roommates, do's & don'ts, pickup chat. $pack = OnboardingService::pack(). --}}
@php $r = $pack['readiness']; $verified = $pack['credentials_verified'] ?? null; $canVerify = \App\Helpers\Common::isHrManager(); @endphp
<div class="bg-themeGrayLight mb-md-4 mb-3" id="onboardingTrackPanel">
    <div class="card-title d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h3 class="mb-0">Onboarding track:
            <span class="badge {{ $pack['track'] === 'local' ? 'badge-themeNew' : 'badge-themeSkyblue' }}">{{ ucfirst($pack['track']) }}</span>
            <small class="text-muted ms-2">Login: {{ $pack['credentials_channel'] === 'mobile' ? 'mobile app only' : 'web portal + mobile app' }}</small>
        </h3>
        {{-- Client CR 4: login details go out only after an HR manager verifies the hire and confirms. --}}
        @if($verified)
            <span class="badge badge-themeSuccess">Verified &amp; confirmed{{ $verified['by'] ? ' by ' . $verified['by'] : '' }} · {{ \Carbon\Carbon::parse($verified['at'])->format('d M Y H:i') }}</span>
        @else
            <button type="button" class="btn btn-themeBlue btn-sm" id="releaseCredentialsBtn" data-employee="{{ $employeeId }}" @disabled(!$r['ready'] || !$canVerify)
                title="{{ $canVerify ? 'Checks the hire is ready, records you as verifier and sends the login details' : 'Only an HR manager can verify and confirm' }}">
                Verify &amp; confirm — send login details
            </button>
        @endif
    </div>
    <div class="row g-md-3 g-2">
        <div class="col-lg-4">
            <div class="bg-white h-100">
                <h6>READINESS</h6>
                <ul class="list-unstyled mb-0">
                    @foreach($r['checks'] as $c)
                        <li class="mb-1">
                            <span class="badge {{ $c['ok'] ? 'badge-themeSuccess' : 'badge-themeDanger' }}">{{ $c['ok'] ? 'Ready' : 'Missing' }}</span>
                            {{ $c['label'] }} @if(!$c['ok'])<small class="text-muted d-block">{{ $c['detail'] }}</small>@endif
                        </li>
                    @endforeach
                </ul>
                @if(!$r['ready'])<small class="text-muted">Login details stay on hold until everything is ready and an HR manager verifies &amp; confirms; each missing item is an HR task.</small>@endif
                @if($pack['skipped_steps'])<small class="text-muted d-block mt-2">Skipped for a local hire: entry pass, flight ticket, do's &amp; don'ts.</small>@endif
            </div>
        </div>
        <div class="col-lg-4">
            <div class="bg-white h-100">
                <h6>PICKUP</h6>
                @if($pack['pickup'])
                    <div class="d-flex align-items-center">
                        <x-wai-avatar :photo="$pack['pickup']['photo']" :name="$pack['pickup']['name']" :id="$pack['pickup']['employee_id']" :size="34" />
                        <div class="ms-2">{{ $pack['pickup']['name'] }} <small class="text-muted d-block">{{ $pack['pickup']['phone'] }} · {{ $pack['pickup']['status'] }}</small></div>
                    </div>
                    <small class="d-block mt-1">Chat:
                        @if($pack['pickup']['chat_link'])<a href="{{ $pack['pickup']['chat_link'] }}" target="_blank" rel="noopener">open link</a>
                        @else in the mobile app (chat with the pickup person) @endif
                    </small>
                @else
                    <p class="text-muted mb-0">No pickup person yet.</p>
                @endif
                <h6 class="mt-3">ROOMMATES</h6>
                @forelse($pack['roommates'] as $m)
                    <div class="d-flex align-items-center mb-1">
                        <x-wai-avatar :photo="$m['photo']" :name="$m['name']" :gender="$m['gender']" :id="$m['emp_id']" :size="28" />
                        <span class="ms-2">{{ $m['name'] }} <small class="text-muted">{{ $m['department'] }}@if($m['bed_no']) · bed {{ $m['bed_no'] }}@endif</small></span>
                    </div>
                @empty
                    <p class="text-muted mb-0">No roommates (or no bed yet).</p>
                @endforelse
            </div>
        </div>
        <div class="col-lg-4">
            <div class="bg-white h-100">
                <h6>TEAM ({{ count($pack['team_directory']) }})</h6>
                <div style="max-height:220px;overflow:auto">
                    @foreach($pack['team_directory'] as $m)
                        <div class="d-flex align-items-center mb-1">
                            <x-wai-avatar :photo="$m['photo']" :name="$m['name']" :gender="$m['gender']" :id="$m['emp_id']" :size="28" />
                            <span class="ms-2">{{ $m['name'] }} <small class="text-muted">{{ $m['position'] }}</small></span>
                        </div>
                    @endforeach
                </div>
                @if($pack['dos_donts'])
                    <h6 class="mt-3">DO'S &amp; DON'TS</h6>
                    @forelse($pack['dos_donts']['dos'] as $d)<small class="d-block">✓ {{ $d->text }}</small>@empty @endforelse
                    @foreach($pack['dos_donts']['donts'] as $d)<small class="d-block">✗ {{ $d->text }}</small>@endforeach
                    @if($pack['dos_donts']['dos']->isEmpty() && $pack['dos_donts']['donts']->isEmpty())
                        <small class="text-muted">None yet — add them on Onboarding › Configuration.</small>
                    @endif
                @endif
            </div>
        </div>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var btn = document.getElementById('releaseCredentialsBtn');
    if (!btn) return;
    btn.addEventListener('click', function () {
        btn.disabled = true;
        $.post('{{ route('people.onboarding.verifyCredentials') }}', {employee_id: btn.dataset.employee, _token: '{{ csrf_token() }}'})
            .done(function (res) { (res.success ? toastr.success : toastr.error)(res.message); if (res.success) { btn.textContent = 'Verified & confirmed'; } else { btn.disabled = false; } })
            .fail(function (xhr) { toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'Could not send credentials.'); btn.disabled = false; });
    });
});
</script>

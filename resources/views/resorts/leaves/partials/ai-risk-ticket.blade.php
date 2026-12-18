{{-- Wave C on the leave approval card: deterministic risk signals (always) + the optional AI brief (stored by a queued
     job; absent until ready), and for HR an e-ticket reader that suggests travel fields to confirm. --}}
@if(!empty($riskCard))
<div class="card-footer bg-white border-top py-3" id="leaveRiskCard">
    <h6 class="text-uppercase letter-spacing text-muted mb-2">Before you decide</h6>
    @if(!empty($riskCard['brief']))
        <p class="mb-2">{{ $riskCard['brief'] }} <span class="badge badge-themeLight" title="Written by AI from the facts below">AI</span></p>
    @endif
    <ul class="small mb-0 ps-3">
        @php $levels = array_values(array_map(fn ($s) => $s['level'] ?? 'low', $riskCard['signals'])); @endphp
        @foreach($riskCard['lines'] as $i => $line)
            <li class="{{ ($levels[$i] ?? 'low') === 'high' ? 'text-danger' : (($levels[$i] ?? 'low') === 'medium' ? 'text-warning' : '') }}">{{ $line }}</li>
        @endforeach
    </ul>
</div>
@endif
@if(!empty($canReadTicket))
<div class="card-footer bg-white border-top py-3" id="leaveTicketReader">
    <h6 class="text-uppercase letter-spacing text-muted mb-2">Read an e-ticket</h6>
    <form class="row g-2 align-items-center" id="leaveTicketForm" enctype="multipart/form-data">
        <input type="hidden" name="leave_id" value="{{ $leaveDetail->id }}">
        <div class="col-md-6"><input type="file" class="form-control" name="file" accept=".pdf,.jpg,.jpeg,.png,.webp" required aria-label="Ticket file"></div>
        <div class="col-auto"><button type="submit" class="btn leave-btn-secondary btn-sm">Read ticket</button></div>
    </form>
    <div id="leaveTicketResult" class="mt-2 small" aria-live="polite"></div>
</div>
<script>
window.addEventListener('load', function () { // jQuery loads after the page content
    var esc = function (v) { return $('<div>').text(v == null ? '' : String(v)).html(); };
    $(document).on('submit', '#leaveTicketForm', function (e) {
        e.preventDefault();
        var fd = new FormData(this); fd.append('_token', "{{ csrf_token() }}");
        $('#leaveTicketResult').text('Reading…');
        $.ajax({ url: "{{ route('leave.ai.readTicket') }}", type: 'POST', data: fd, processData: false, contentType: false })
            .done(function (r) {
                var t = r.ticket, out = t.outbound || {}, ret = t['return'] || {};
                var h = '<p class="mb-2">Passenger: ' + esc(t.passenger_name || '-') + (t.name_matches ? ' <span class="badge badge-themeSuccess">matches ' + esc(r.employee_name) + '</span>'
                      : ' <span class="badge badge-themeDanger">does not match ' + esc(r.employee_name) + '</span>') + '</p>'
                      + '<div class="row g-2 align-items-end" id="leaveTicketFields">'
                      + '<div class="col-md-3"><label class="form-label">Departure</label><input type="date" class="form-control form-control-sm" name="departure_date" value="' + esc(out.date || '') + '"></div>'
                      + '<div class="col-md-3"><label class="form-label">Return</label><input type="date" class="form-control form-control-sm" name="arrival_date" value="' + esc(ret.date || '') + '"></div>'
                      + '<div class="col-md-2"><label class="form-label">PNR</label><input type="text" class="form-control form-control-sm" name="pnr" maxlength="20" value="' + esc(t.pnr || '') + '"></div>'
                      + '<div class="col-md-2"><label class="form-label">Destination</label><input type="text" class="form-control form-control-sm" name="destination" maxlength="120" value="' + esc(out.to || '') + '"></div>'
                      + '<div class="col-auto"><button type="button" class="btn leave-btn-positive btn-sm" id="leaveTicketApply">Save these details</button></div></div>';
                $('#leaveTicketResult').html(h);
            })
            .fail(function (x) { $('#leaveTicketResult').text((x.responseJSON && x.responseJSON.message) || 'The ticket could not be read.'); });
    });
    $(document).on('click', '#leaveTicketApply', function () {
        var data = { _token: "{{ csrf_token() }}", leave_id: "{{ $leaveDetail->id }}" };
        $('#leaveTicketFields input').each(function () { if (this.value) { data[this.name] = this.value; } });
        $.post("{{ route('leave.ai.applyTicket') }}", data)
            .done(function (r) { $('#leaveTicketResult').html('<span class="badge badge-themeSuccess">' + esc(r.message) + '</span>'); })
            .fail(function (x) { alert((x.responseJSON && x.responseJSON.message) || 'Could not save the ticket details.'); });
    });
});
</script>
@endif

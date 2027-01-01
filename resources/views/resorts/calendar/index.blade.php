@extends('resorts.layouts.app')
@section('page_tab_title', $page_title)

@section('content')
<div class="body-wrapper pb-5">
    <div class="container-fluid">
        <div class="page-hedding">
            <div class="row justify-content-between g-3">
                <div class="col-auto">
                    <div class="page-title"><span>People</span><h1>{{ $page_title }}</h1></div>
                </div>
                <div class="col-auto d-flex flex-wrap gap-2 align-items-center">
                    @foreach(['leave' => 'Leave', 'holiday' => 'Holidays', 'shift' => 'Shifts', 'maintenance' => 'Accommodation', 'event' => 'Events'] as $k => $label)
                        <label class="form-check-label me-2"><input type="checkbox" class="form-check-input cal-type" value="{{ $k }}" checked> {{ $label }}</label>
                    @endforeach
                    @if($departments->count() > 1)
                        <select id="cal-dept" class="form-select form-select-sm" style="width:auto" aria-label="Department">
                            <option value="">All departments</option>
                            @foreach($departments as $d)<option value="{{ $d->id }}">{{ $d->name }}</option>@endforeach
                        </select>
                    @endif
                    <label class="form-check-label"><input type="checkbox" class="form-check-input" id="cal-mine"> Only mine</label>
                </div>
            </div>
        </div>
        <div class="card calendar-card"><div id="calendar" class="calendar-event"></div></div>
    </div>
</div>
@endsection

@section('import-scripts')
<script>
$(function () {
    var URL = @json(route('resort.calendar.events')), RSVP = @json(route('resort.calendar.rsvp', '__id__'));
    function params() {
        return { types: $('.cal-type:checked').map(function () { return this.value; }).get(), dept: $('#cal-dept').val() || '', mine: $('#cal-mine').is(':checked') ? 1 : 0 };
    }
    $('#calendar').fullCalendar({
        header: { left: 'prev,next today', center: 'title', right: 'month,basicWeek,basicDay' },
        defaultView: 'month', navLinks: true, editable: false, eventLimit: true,
        events: function (start, end, tz, cb) {
            $.getJSON(URL, $.extend({ start: start.format('YYYY-MM-DD'), end: end.format('YYYY-MM-DD') }, params()), cb);
        },
        eventRender: function (ev, el) {
            el.attr('title', ev.title + (ev.rsvp ? ' (your RSVP: ' + ev.rsvp + ')' : ''));
        },
        eventClick: function (ev) {
            if (!ev.event_id) { return; }
            var s = window.prompt('RSVP to "' + ev.title + '": type accepted, declined or maybe', ev.rsvp && ev.rsvp !== 'pending' ? ev.rsvp : 'accepted');
            if (!s) { return; }
            $.post(RSVP.replace('__id__', ev.event_id), { _token: '{{ csrf_token() }}', status: s.trim().toLowerCase() })
                .done(function () { $('#calendar').fullCalendar('refetchEvents'); })
                .fail(function (x) { alert((x.responseJSON && x.responseJSON.message) || 'Could not save your response.'); });
        }
    });
    $('.cal-type, #cal-dept, #cal-mine').on('change', function () { $('#calendar').fullCalendar('refetchEvents'); });
});
</script>
@endsection

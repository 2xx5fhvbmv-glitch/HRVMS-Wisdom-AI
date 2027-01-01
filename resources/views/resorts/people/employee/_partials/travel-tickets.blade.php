{{-- Wave B: the employee's transfers and tickets (Leave › Travel requests). Include on the profile with $employee set.
     Shown only to those the JSON endpoint serves: HR, or the employee themself (LeaveTravelRequestController::forEmployee). --}}
@if(\App\Helpers\Common::isHR() || (int) (auth('resort-admin')->user()->GetEmployee->id ?? 0) === (int) $employee->id)
<div class="card mt-3" id="emp-travel-tickets" data-url="{{ route('leave.travel_requests.employee', $employee->id) }}">
    <div class="card-title"><h3>Transfers &amp; tickets</h3></div>
    <ul class="list-unstyled mb-0" id="emp-travel-tickets-list"><li class="text-muted">Loading…</li></ul>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var box = document.getElementById('emp-travel-tickets'), list = document.getElementById('emp-travel-tickets-list');
    if (!box) { return; }
    fetch(box.dataset.url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : null; })
        .catch(function () { return null; })
        .then(function (j) {
            if (!j) { list.innerHTML = '<li class="text-muted">Not available.</li>'; return; }
            var rows = (j && j.data) || [];
            list.innerHTML = rows.length ? '' : '<li class="text-muted">No transfers or tickets yet.</li>';
            rows.forEach(function (x) {
                var li = document.createElement('li');
                li.className = 'border-bottom py-2';
                li.textContent = x.label + ' · ' + x.travel_date + ' · ' + x.status + (x.booking_reference ? ' · ref ' + x.booking_reference : '');
                if (x.ticket_url) { var a = document.createElement('a'); a.href = x.ticket_url; a.textContent = ' Ticket'; li.appendChild(a); }
                list.appendChild(li);
            });
        });
});
</script>
@endif

{{-- A4: expat leaves whose work permit / visa / passport expires during or soon after the leave (DashboardController::travelRisks) --}}
@if(isset($travelRisks) && $travelRisks->isNotEmpty())
    <div class="col-12">
        <div class="card h-auto" id="card-travelRisks">
            <div class="card-title">
                <h3>Expat Travel Risks</h3>
            </div>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead>
                        <tr><th>Employee</th><th>Leave</th><th>Dates</th><th>Status</th><th>Documents</th><th></th></tr>
                    </thead>
                    <tbody>
                        @foreach($travelRisks as $risk)
                            <tr>
                                <td>{{ trim($risk->first_name . ' ' . $risk->last_name) }} <small class="text-muted">{{ $risk->Emp_id }}</small></td>
                                <td>{{ $risk->leave_type }}</td>
                                <td>{{ \Carbon\Carbon::parse($risk->from_date)->format('d M Y') }} – {{ \Carbon\Carbon::parse($risk->to_date)->format('d M Y') }}</td>
                                <td>{{ $risk->status }}</td>
                                <td class="text-danger">{{ $risk->warnings }}</td>
                                <td><a href="{{ route('leave.details', base64_encode($risk->id)) }}" class="a-link">View</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endif

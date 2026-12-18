@extends('resorts.layouts.app')
@section('page_tab_title', $page_title)

@section('content')
<div class="body-wrapper pb-5">
    <div class="container-fluid">
        <div class="page-hedding"><div class="page-title"><span>Leave</span><h1>{{ $page_title }}</h1></div></div>
        @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
        @if(session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif
        @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif

        <div class="card mb-4">
            <div class="card-title"><h3>Request a transfer or ticket</h3></div>
            <form method="POST" action="{{ route('leave.travel_requests.store') }}" class="row g-3">
                @csrf
                <div class="col-md-2"><label class="form-label" for="tr-kind">What</label>
                    <select id="tr-kind" name="kind" class="form-select"><option value="transfer">Transfer</option><option value="ticket">Ticket booking</option></select></div>
                <div class="col-md-2"><label class="form-label" for="tr-type">Transfer type</label>
                    <select id="tr-type" name="transfer_type" class="form-select">@foreach($transferTypes as $t)<option value="{{ $t }}">{{ ucfirst($t) }}</option>@endforeach</select></div>
                <div class="col-md-2"><label class="form-label" for="tr-dir">Direction</label>
                    <select id="tr-dir" name="direction" class="form-select"><option value="departure">Departure</option><option value="return">Return</option></select></div>
                <div class="col-md-2"><label class="form-label" for="tr-date">Date</label><input id="tr-date" type="date" name="travel_date" class="form-control" required></div>
                <div class="col-md-2"><label class="form-label" for="tr-leave">For leave</label>
                    <select id="tr-leave" name="leave_request_id" class="form-select"><option value="">—</option>
                        @foreach($leaves as $l)<option value="{{ $l->id }}">{{ \Carbon\Carbon::parse($l->from_date)->format('d M') }}–{{ \Carbon\Carbon::parse($l->to_date)->format('d M Y') }}</option>@endforeach</select></div>
                <div class="col-md-2"><label class="form-label" for="tr-dest">Destination</label><input id="tr-dest" name="destination" class="form-control" maxlength="255"></div>
                <div class="col-12"><button class="btn btn-themeBlue">Send to HR</button></div>
            </form>
        </div>

        <div class="card">
            <div class="table-responsive"><table class="table">
                <thead><tr>@if($isHr)<th>Employee</th>@endif<th>Request</th><th>Date</th><th>Destination</th><th>Status</th><th>Booking</th>@if($isHr)<th>HR</th>@endif</tr></thead>
                <tbody>
                @forelse($requests as $r)
                    <tr>
                        @if($isHr)<td>{{ trim($r->first_name . ' ' . $r->last_name) }} ({{ $r->Emp_id }})</td>@endif
                        <td>{{ \App\Services\Leave\LeaveTravelRequests::label((array) $r) }}</td>
                        <td>{{ \Carbon\Carbon::parse($r->travel_date)->format('d M Y') }}</td>
                        <td>{{ $r->destination ?: '—' }}</td>
                        <td>{{ ucfirst($r->status) }}</td>
                        <td>{{ $r->booking_reference ?: '' }} @if($r->ticket_unique_id)<a href="{{ route('FileManage.download', $r->ticket_unique_id) }}">Ticket</a>@endif</td>
                        @if($isHr)
                            <td>
                                @if($r->status === 'requested')
                                <form method="POST" action="{{ route('leave.travel_requests.decide', $r->id) }}" enctype="multipart/form-data" class="d-flex flex-wrap gap-1">
                                    @csrf
                                    <input name="booking_reference" class="form-control form-control-sm" placeholder="Ref" style="width:90px" aria-label="Booking reference">
                                    <input type="file" name="ticket" class="form-control form-control-sm" style="width:180px" aria-label="Ticket file">
                                    <button name="status" value="booked" class="btn btn-sm btn-outline-success">Booked</button>
                                    <button name="status" value="cancelled" class="btn btn-sm btn-outline-danger">Cancel</button>
                                </form>
                                @endif
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-muted">No travel requests.</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </div>
    </div>
</div>
@endsection

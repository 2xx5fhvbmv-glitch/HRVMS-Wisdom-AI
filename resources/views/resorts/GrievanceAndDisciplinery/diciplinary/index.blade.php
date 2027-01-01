@extends('resorts.layouts.app')
@section('page_tab_title' ,$page_title)

@if ($message = Session::get('success'))
<div class="alert alert-success">
	<p>{{ $message }}</p>
</div>
@endif

@section('content')
<style>
    #disciplinary-index-hero { padding-bottom: 40px; }
    @media (max-width: 575.98px) {
        #disciplinary-index-hero { padding-bottom: 0; }
    }
</style>

<div class="body-wrapper pb-5">
    <div class="container-fluid">
        <div class="page-hedding" id="disciplinary-index-hero">
            <div class="row justify-content-between g-3">
                <div class="col-auto">
                    <div class="page-title">
                        <span>Grievance &amp; Disciplinary</span>
                        <h1>{{ $page_title }}</h1>
                    </div>
                </div>
                <div class="col-auto">
                    <div class="d-flex justify-content-end">
                        <a href="{{ route('GrievanceAndDisciplinery.Disciplinary.CreateDisciplinary') }}" class="wai-btn wai-btn-primary @if(App\Helpers\Common::checkRouteWisePermission('GrievanceAndDisciplinery.Disciplinary.DisciplinaryIndex',config('settings.resort_permissions.create')) == false) d-none @endif">Create Disciplinary</a>
                    </div>
                </div>
            </div>
        </div>
        <div>
            <div class="row g-30">
                <div class="col-xxl-12 col-xl-12 col-lg-12">
                <!-- <div class="col-xxl-6 col-xl-6 col-lg-6"> -->
                    <div class="card">
                        <div class="card-title">
                            <div class="row g-3 align-items-center justify-content-between">
                                <div class="col-auto">
                                    <div class="d-flex justify-content-start align-items-center">
                                        <h3>{{ $page_title }}</h3>
                                    </div>
                                </div>
                                <div class="col-auto">
                                    <select id="discCaseFilter" class="form-select form-select-sm" aria-label="Show cases">
                                        <option value="0">Open cases</option>
                                        <option value="1">Closed cases</option>
                                        <option value="waiting">Waiting for me ({{ $waitingCount }})</option>
                                    </select>
                                </div>
                            </div>
                        </div>

                        @if($waitingCount)
                            <div class="alert alert-warning d-flex justify-content-between align-items-center" id="discWaiting">
                                <span>{{ $waitingCount }} {{ $waitingCount === 1 ? 'case is' : 'cases are' }} waiting for you to confirm or approve.</span>
                                <button type="button" class="btn eb-btn-primary btn-sm" id="discShowWaiting">Show</button>
                            </div>
                        @endif

                        <table id="IndexGrievanceDelegationRule" class="table  w-100">
                            <thead>
                                <tr>
                                    <th class="text-nowrap"> Disciplinary Id </th>
                                    <th class="text-nowrap"> Category Name </th>
                                    <th class="text-nowrap"> Offense </th>
                                    <th> Employee Name </th>
                                    <th> Status </th>
                                    <th class="text-nowrap"> Created Date </th>
                                    <th class="text-nowrap"> Action Valid Until </th>
                                    <th class="text-nowrap">Action</th>
                                </tr>
                            </thead>

                        </table>
                    </div>
                </div>

            </div>
        </div>
    </div>
</div>
@include('resorts._emotional_buttons_v2_styles')
@endsection

@section('import-css')
@endsection

@section('import-scripts')

<script>
        var DisciplineryCategory = $('#IndexGrievanceDelegationRule').DataTable({
            "searching": false,
            "bLengthChange": false,
            "bFilter": true,
            "bInfo": true,
            "bAutoWidth": false,
            "scrollX": true,
            "iDisplayLength": 6,
            processing: true,
            serverSide: true,
            order:[[5, 'desc']],
            ajax: {
                url: '{{ route("GrievanceAndDisciplinery.Disciplinary.DisciplinaryIndex") }}',
                data: function (d) { const show = $('#discCaseFilter').val(); d.closed = show === '1' ? 1 : 0; d.waiting = show === 'waiting' ? 1 : 0; }
            },
            columns: [
                { data: 'Disciplinary_Id', name: 'Disciplinary_Id', className: 'text-nowrap' },
                { data: 'Category_name', name: 'Category_name', className: 'text-nowrap' },
                { data:'Offence',name:'Offence',className:'text-nowrap'},
                { data:'EmployeeName',name:'EmployeeName',className:'text-nowrap'},
                { data:'Status',name:'Status',className:'text-nowrap', render: (d, t, r) => t !== 'display' ? d : $('<i>').text(d).html()
                    + (r.Overdue ? ' <span class="badge bg-danger">Overdue</span>' : '')
                    + (r.WaitingForMe ? ' <span class="badge bg-warning text-dark">Waiting for you</span>' : '') },
                { data:'CreatedAt', name:'created_at', className:'text-nowrap'},
                { data:'ValidUntil', name:'Expiry_date', className:'text-nowrap'},
                { data: 'Action', name: 'Action', orderable: false, searchable: false },
            ]
        });
        $('#discShowWaiting').on('click', function () { $('#discCaseFilter').val('waiting').trigger('change'); });
        $('#discCaseFilter').on('change', function () { DisciplineryCategory.ajax.reload(); });
</script>
@endsection

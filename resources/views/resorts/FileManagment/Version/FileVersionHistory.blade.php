@extends('resorts.layouts.app')
@section('page_tab_title' ,$page_title)

@if ($message = Session::get('success'))
<div class="alert alert-success">
	<p>{{ $message }}</p>
</div>
@endif

@section('content')
<style>
    #file-version-history-hero { padding-bottom: 40px; }
    @media (max-width: 575.98px) {
        #file-version-history-hero { padding-bottom: 0; }
    }
</style>
    <div class="body-wrapper pb-5">
        <div class="container-fluid">
            <div class="page-hedding" id="file-version-history-hero">
                <div class="row  g-3">
                    <div class="col-auto">
                        <div class="page-title">
                            <span>File Management</span>
                            <h1>{{$page_title}}</h1>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-header">
                    <p class="mb-0">When a file with the same name is uploaded to an admin folder, the older content is kept here. Open a version to check it, or restore it as the current file.</p>
                    <div class="row g-md-3 g-2 align-items-center">
                     
                      

                        <!-- <div class="col-xl-5 col-lg-3 col-md-2 col-sm-6 ms-auto text-end">
                            <button id="mark-attendance-btn" class="btn btn-themeBlue btn-sm">Mark Attendance</button>
                        </div> -->
                    </div>
                </div>
                <table class="table-lableNew  table-FileVersionDashboardList w-100">
                        <thead>
                        <tr>
                            <th>File Name</th>
                            <th>Older Version</th>
                            <th>Replaced By</th>
                            <th>Replaced On</th>
                            <th>Size</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    
@endsection

@section('import-css')
<style></style>
@endsection

@section('import-scripts')
<script>
    $(document).ready(function(){
        FileVersionDashboardList();
        $(document).on('click', '.RestoreVersion', function () {
            if (!confirm('Restore ' + $(this).data('name') + '? It becomes the current file for everyone who can open it. The present content stays in this history.')) return;
            $.post($(this).data('url'), { _token: '{{ csrf_token() }}' })
                .done(function (res) { toastr.success(res.message, 'Success', { positionClass: 'toast-bottom-right' }); $('.table-FileVersionDashboardList').DataTable().ajax.reload(); })
                .fail(function (xhr) { toastr.error((xhr.responseJSON || {}).message || 'Could not restore this version.', 'Error', { positionClass: 'toast-bottom-right' }); });
        });
    });
    function FileVersionDashboardList()
{
    if ($.fn.dataTable.isDataTable('.table-FileVersionDashboardList')) 
    {
        $('.table-FileVersionDashboardList').DataTable().destroy();
    }

    var TableAccomMainten = $('.table-FileVersionDashboardList').DataTable({
        "searching": false,
        "bLengthChange": false,
        "bFilter": true,
        "bInfo": true,
        "bAutoWidth": false,
        "scrollX": true,
        "iDisplayLength": 6,
        processing: true,
        serverSide: true,
        order: [[6, 'desc']],   
        ajax: {
            url: '{{ route("FileManage.FileVersionList") }}',
            type: 'GET',
            data: function (d) {
                d.file = @json(request('file'));
            }
        },
        columns: [
            { data: 'FileName', name: 'FileName', className: 'text-nowrap' },
            { data: 'version_number', name: 'version_number' },
            { data: 'ModifiedBy', name: 'ModifiedBy', className: 'text-nowrap' },
            { data: 'Timestamp', name: 'Timestamp', className: 'text-nowrap' },
            { data: 'Size', name: 'Size', className: 'text-nowrap' },
            { data: 'Action', name: 'Action', orderable: false, className: 'text-nowrap' },
             {data:'created_at',visible:false,searchable:false},
        ]
    });
}
   
</script>
@endsection
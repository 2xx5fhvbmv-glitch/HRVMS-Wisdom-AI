@extends('resorts.layouts.app')
@section('page_tab_title' ,$page_title)

@if ($message = Session::get('success'))
<div class="alert alert-success">
	<p>{{ $message }}</p>
</div>
@endif

@section('content')
<style>
    #grievance-escalation-hero { padding-bottom: 40px; }
    @media (max-width: 575.98px) {
        #grievance-escalation-hero { padding-bottom: 0; }
    }
</style>

<div class="body-wrapper pb-5">
    <div class="container-fluid">
        <div class="page-hedding" id="grievance-escalation-hero">
            <div class="row justify-content-between g-3">
                <div class="col-auto">
                    <div class="page-title">
                        <span>Organization Config Pages</span>
                        <h1>{{ $page_title }}</h1>
                    </div>
                </div>
                <div class="col-auto">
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
                            </div>
                        </div>

                        <table id="IndexGrievanceDelegationRule" class="table  w-100">
                            <thead>
                                <tr>
                                    <th class="text-nowrap"> Category Name </th>
                                    <th> Resolved Duration</th>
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
@include('resorts._dropdown_styles')
@include('resorts._dropdown_script')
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
            order:[[3, 'desc']],
            ajax: '{{ route("GrievanceAndDisciplinery.config.IndexGrievanceEscaltion") }}',
            columns: [
                { data: 'Grievance_Cat_id', name: 'Grievance_Cat_id', className: 'text-nowrap' },
                { data: 'resolved_duration', name: 'resolved_duration', className: 'text-nowrap' },
                { data: 'Action', name: 'Action', orderable: false, searchable: false },
                {data:'created_at',visible:false,searchable:false},
            ]
        });





        $(document).on('click', '.delete-row-btn', function (e) {
            e.preventDefault();
            var $button = $(this);
            var $row = $button.closest("tr");
            var main_id = $(this).data('cat-id');

            wisdomConfirm({
                role: 'destructive',
                title: 'Sure want to delete?',
                text: 'This cannot be undone',
                confirmText: 'Yes',
                cancelText: 'No'
            }).then((result) => {
                if (result.isConfirmed) {
                    $.ajax({
                        type: "DELETE",
                        url: "{{ route('GrievanceAndDisciplinery.config.GrievanceEscalationDestory', ':id') }}".replace(':id', main_id),
                        dataType: "json",
                    }).done(function(result) {
                        if (result.success) {
                            toastr.success(result.message, "Success", {
                                positionClass: 'toast-bottom-right'
                            });
                            $('#IndexGrievanceDelegationRule').DataTable().ajax.reload();

                        } else {
                            toastr.error(result.message, "Error", {
                                positionClass: 'toast-bottom-right'
                            });
                        }
                    }).fail(function(jqXHR) {
                        toastr.error(jqXHR.responseJSON?.message || "An unexpected error occurred.", "Error", {
                            positionClass: 'toast-bottom-right'
                        });
                    });
                }
            });
        });
        $(document).on("click", "#IndexGrievanceDelegationRule .edit-row-btn", function (event) {
                event.preventDefault(); // Prevent default action

                var $row = $(this).closest("tr");

                var Main_id = $(this).attr('data-cat-id');
                var Grievance_Cat_id = $(this).attr('data-Grievance_Cat_id');
                var resolved_duration =$(this).attr('data-resolved_duration');

                var tickSvg = '<svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg>';

                // Grievance Categories (Pass as JSON from Blade)
                let grievanceCategories = @json($GrievanceCategory);
                let optionsHtml = grievanceCategories.map(item => `<option value="${item.id}" ${Grievance_Cat_id == item.id ? 'selected' : ''}>${item.Category_Name}</option>`).join('');
                let catItemsHtml = grievanceCategories.map(item => `<div class="dd-item${item.id == Grievance_Cat_id ? ' active' : ''}" role="option" data-value="${item.id}"><span class="dd-nm">${item.Category_Name}</span>${tickSvg}</div>`).join('');
                let selectedCat = grievanceCategories.find(item => item.id == Grievance_Cat_id);

                let durations = Array.from({length: 10}, (_, i) => i + 1);
                let optionsHtml1 = durations.map(i => `<option value="${i}" ${resolved_duration == i ? 'selected' : ''}>${i} business days</option>`).join('');
                let durationItemsHtml = durations.map(i => `<div class="dd-item${resolved_duration == i ? ' active' : ''}" role="option" data-value="${i}"><span class="dd-nm">${i} business days</span>${tickSvg}</div>`).join('');
                let selectedDuration = durations.find(i => resolved_duration == i);

                var editRowHtml = `
                    <td class="py-1">
                        <div class="form-group">
                            <select class="form-select dd-native-select" name="Grievance_Cat_id" id="Grievance_Cat_id_esc">
                            ${optionsHtml}
                            </select>
                            <div class="dd" data-target="#Grievance_Cat_id_esc">
                                <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false">
                                    <span class="dd-lbl">${selectedCat ? selectedCat.Category_Name : 'Select category'}</span>
                                    <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                                </button>
                                <div class="dd-panel" role="listbox" aria-label="Grievance category">
                                    <div class="dd-search"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.3-4.3"/></svg><input type="text" placeholder="Find a category…"></div>
                                    <div class="dd-scroll">${catItemsHtml}</div>
                                </div>
                            </div>
                        </div>
                    </td>
                    <td class="py-1">
                        <div class="form-group">
                            <select class="form-select dd-native-select resolved_duration" name="resolved_duration" id="resolved_duration_esc" required data-parsley-errors-container="#resolved_duration_error" data-parsley-error-message="Please select a resolved duration">
                                ${optionsHtml1}
                            </select>
                            <div class="dd" data-target="#resolved_duration_esc">
                                <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false">
                                    <span class="dd-lbl">${selectedDuration ? selectedDuration + ' business days' : 'Select duration'}</span>
                                    <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                                </button>
                                <div class="dd-panel" role="listbox" aria-label="Resolved duration">
                                    <div class="dd-scroll">${durationItemsHtml}</div>
                                </div>
                            </div>
                        </div>
                    </td>
                    <td class="py-1">
                        <a href="javascript:void(0)" class="btn eb-btn-primary update-row-btn_cat" data-cat-id="${Main_id}">Submit</a>
                    </td>`;

                // Replace row content
                $row.html(editRowHtml);
            });


        $(document).on("click", "#IndexGrievanceDelegationRule .update-row-btn_cat", function (event) {
            event.preventDefault(); // Prevent default action
            var $row = $(this).closest("tr");
            var Main_id = $(this).attr('data-cat-id');
            var Grievance_Cat_id = $row.find("select").eq(0).val();
            var resolved_duration = $row.find("select").eq(1).val();
            $.ajax({
                url: "{{ route('GrievanceAndDisciplinery.config.GrievanceEscalationinlineUpdate', '__id__') }}".replace('__id__', Main_id),
                type: "PUT",
                data: {
                    Main_id:Main_id,
                    Grievance_Cat_id:Grievance_Cat_id,
                    resolved_duration:resolved_duration,
                },
                success: function(response) {
                    if(response.success == true) { // Ensure response contains a success key

                        $('#IndexGrievanceDelegationRule').DataTable().ajax.reload();
                        toastr.success(response.message, "Success", {
                            positionClass: 'toast-bottom-right'
                        });
                    } else {
                        toastr.error(response.message, "Error", {
                            positionClass: 'toast-bottom-right'
                        });
                    }
                },
                error: function(xhr) {

                        let errorMessage = '';

                        if (xhr.responseJSON && xhr.responseJSON.errors) {

                            $.each(xhr.responseJSON.errors, function(key, error) {

                            errorMessage += error + "<br>";
                            })
                        }
                        else
                        {
                            errorMessage = "An error occurred while Create or Update."; // Default error message
                        }

                        toastr.error(errorMessage, "Error", {
                            positionClass: 'toast-bottom-right'
                        });
                    }
            });
        });
</script>
@endsection

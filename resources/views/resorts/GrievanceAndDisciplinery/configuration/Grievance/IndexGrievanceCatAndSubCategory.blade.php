@extends('resorts.layouts.app')
@section('page_tab_title' ,$page_title)

@if ($message = Session::get('success'))
<div class="alert alert-success">
	<p>{{ $message }}</p>
</div>
@endif

@section('content')
<style>
    #grievance-cat-subcat-index-hero { padding-bottom: 40px; }
    @media (max-width: 575.98px) {
        #grievance-cat-subcat-index-hero { padding-bottom: 0; }
    }
</style>

<div class="body-wrapper pb-5">
    <div class="container-fluid">
        <div class="page-hedding" id="grievance-cat-subcat-index-hero">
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

                        <table id="IndexGrievanceCatAndSuBcat" class="table  w-100">
                            <thead>
                                <tr>
                                    <th class="text-nowrap">Category Name</th>
                                    <th>Sub Category Name</th>
                                    <th>Priority Level</th>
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
        var DisciplineryCategory = $('#IndexGrievanceCatAndSuBcat').DataTable({
            "searching": false,
            "bLengthChange": false,
            "bFilter": true,
            "bInfo": true,
            "bAutoWidth": false,
            "scrollX": true,
            "iDisplayLength": 6,
            processing: true,
            serverSide: true,
            order:[[4, 'desc']],
            ajax: '{{ route("GrievanceAndDisciplinery.config.IndexGrievanceCatAndSubCategory") }}',
            columns: [
                { data: 'Grievance_Cat_id', name: 'Grievance_Cat_id', className: 'text-nowrap' },
                { data: 'Gri_Sub_cat_id', name: 'Gri_Sub_cat_id', className: 'text-nowrap' },
                { data: 'Priority_Level', name: 'Priority_Level', className: 'text-nowrap' },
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
                        url: "{{ route('GrievanceAndDisciplinery.config.GrievanceCatAndSubCategoryDestory', ':id') }}".replace(':id', main_id),
                        dataType: "json",
                    }).done(function(result) {
                        if (result.success) {
                            toastr.success(result.message, "Success", {
                                positionClass: 'toast-bottom-right'
                            });
                            $('#IndexGrievanceCatAndSuBcat').DataTable().ajax.reload();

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

        $(document).on("click", "#IndexGrievanceCatAndSuBcat .edit-row-btn", function (event) {
            event.preventDefault(); // Prevent default action

            // Find the parent row
            var $row = $(this).closest("tr");

            var Main_id = $(this).attr('data-cat-id');
            var Grievance_Cat_id = $(this).attr('data-Grievance_Cat_id');
            var Gri_Sub_cat_id = $(this).attr('data-Gri_Sub_cat_id');
            var Priority_Level = $(this).attr('data-Priority_Level');
           
            var tickSvg = '<svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg>';
            var GrievanceCategory = @json($GrievanceCategory);
            var selectedCat = GrievanceCategory.find(item => item.id == Grievance_Cat_id);
            var priorities = ['High', 'Medium', 'Low'];

            var editRowHtml = `
                <td class="py-1">
                    <div class="form-group">
                        <select class="form-select dd-native-select Grievance_Cat_idMain"
                            data-parsley-required="true"
                            data-parsley-error-message="Please select a grievance category Grievance_Cat_idMain"
                            name="Grievance_Cat_id" id="Grievance_Cat_idMain_1" data-id="1" aria-label="Grievance category">
                            <option value="">Select Grievance Category</option>
                            ${GrievanceCategory.map(item => `
                            <option value="${item.id}" ${Grievance_Cat_id == item.id ? 'selected' : ''}>${item.Category_Name}</option>
                        `).join('')}
                        </select>
                        <div class="dd" data-target="#Grievance_Cat_idMain_1">
                            <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false">
                                <span class="dd-lbl">${selectedCat ? selectedCat.Category_Name : 'Select Grievance Category'}</span>
                                <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                            </button>
                            <div class="dd-panel" role="listbox" aria-label="Grievance category">
                                <div class="dd-search"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.3-4.3"/></svg><input type="text" placeholder="Find a category…"></div>
                                <div class="dd-scroll">
                                    ${GrievanceCategory.map(item => `<div class="dd-item${item.id == Grievance_Cat_id ? ' active' : ''}" role="option" data-value="${item.id}"><span class="dd-nm">${item.Category_Name}</span>${tickSvg}</div>`).join('')}
                                </div>
                            </div>
                        </div>
                    </div>
                </td>
                <td class="py-1">
                    <div class="form-group">
                        <select class="form-select dd-native-select GrievanceSubcategories" aria-label="Subcategory"
                            required
                            data-parsley-required="true"
                            data-parsley-error-message="Please select a subcategory"
                            name="Gri_Sub_cat_id" id="GrievanceSubcategories_1" data-id="1">
                            <option value=""></option>
                        </select>
                        <div class="dd" data-target="#GrievanceSubcategories_1">
                            <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false">
                                <span class="dd-lbl">Select Subcategory</span>
                                <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                            </button>
                            <div class="dd-panel" role="listbox" aria-label="Subcategory">
                                <div class="dd-search"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.3-4.3"/></svg><input type="text" placeholder="Find a subcategory…"></div>
                                <div class="dd-scroll"></div>
                            </div>
                        </div>
                    </div>
                </td>
                <td>
                    <div class="form-group">
                        <select class="form-select dd-native-select priority_level" name="priority_level[]" id="priority_level_1" data-id="1" aria-label="Priority level"
                            required
                            data-parsley-required="true"
                            data-parsley-error-message="Please select a priority level">
                            ${priorities.map(p => `<option value="${p}" ${Priority_Level == p ? 'selected' : ''}>${p}</option>`).join('')}
                        </select>
                        <div class="dd" data-target="#priority_level_1">
                            <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false">
                                <span class="dd-lbl">${priorities.includes(Priority_Level) ? Priority_Level : 'Select Priority Level'}</span>
                                <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                            </button>
                            <div class="dd-panel" role="listbox" aria-label="Priority level">
                                <div class="dd-scroll">
                                    ${priorities.map(p => `<div class="dd-item${Priority_Level == p ? ' active' : ''}" role="option" data-value="${p}"><span class="dd-nm">${p}</span>${tickSvg}</div>`).join('')}
                                </div>
                            </div>
                        </div>
                    </div>
                </td>
                <td class="py-1">
                    <a href="javascript:void(0)" class="btn eb-btn-primary update-row-btn_cat" data-cat-id="${Main_id}">Submit</a>
                </td>
            `;
            $row.html(editRowHtml);

                $.ajax({
                    url: "{{ route('GrievanceAndDisciplinery.config.GrievanceCategoryWiseSubCategoryData') }}",
                    type: "POST",
                    data: {
                        _token: "{{ csrf_token() }}",
                        Grievance_Cat_idMain: Grievance_Cat_id,
                    },
                    success: function (response) {
                        var option = '<option value="">Select Subcategory</option>';
                        $.each(response.data.GrievanceSubcategory, function (i, v) {
                            option += `<option value="${v.id}" ${Gri_Sub_cat_id == v.id ? 'selected' : ''}>${v.Sub_Category_Name}</option>`;
                        });
                        $row.find('select[name="Gri_Sub_cat_id"]').html(option);
                        wisdomDD.rebuild('#GrievanceSubcategories_1');
                    },
                    error: function(response) {
                        console.error("Error fetching subcategories", response);
                    }
                });
        });

        $(document).on("click", "#IndexGrievanceCatAndSuBcat .update-row-btn_cat", function (event) {
            event.preventDefault(); 
            var $row = $(this).closest("tr");
            var Main_id = $(this).attr('data-cat-id');
            var Grievance_Cat_id = $row.find("select").eq(0).val();
            var Gri_Sub_cat_id = $row.find("select").eq(1).val();
            var Priority_Level = $row.find("select").eq(2).val();
            $.ajax({
                url: "{{ route('GrievanceAndDisciplinery.config.GrievanceCatAndSubCategoryinlineUpdate', '__id__') }}".replace('__id__', Main_id),
                type: "PUT",
                data: {
                    Main_id:Main_id,
                    Grievance_Cat_id:Grievance_Cat_id,
                    Gri_Sub_cat_id:Gri_Sub_cat_id,
                    Priority_Level:Priority_Level,
                },
                success: function(response) {
                    if(response.success == true)
                    { 

                        $('#IndexGrievanceCatAndSuBcat').DataTable().ajax.reload();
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


        $(document).on("change", "#IndexGrievanceCatAndSuBcat .Grievance_Cat_idMain", function () {
            var id = $(this).val();
            var $row = $(this).closest("tr");

            $.ajax({
                    url: "{{ route('GrievanceAndDisciplinery.config.GrievanceCategoryWiseSubCategoryData') }}",
                    type: "POST",
                    data: {
                        _token: "{{ csrf_token() }}",
                        Grievance_Cat_idMain: id,
                    },
                    success: function (response) {
                        var option = '<option value="">Select Subcategory</option>';
                        $.each(response.data.GrievanceSubcategory, function (i, v) {
                            option += `<option value="${v.id}" >${v.Sub_Category_Name}</option>`;
                        });
                        $row.find('select[name="Gri_Sub_cat_id"]').html(option);
                        wisdomDD.rebuild('#GrievanceSubcategories_1');
                    },
                    error: function(response) {
                        console.error("Error fetching subcategories", response);
                    }
                });
        });

</script>
@endsection

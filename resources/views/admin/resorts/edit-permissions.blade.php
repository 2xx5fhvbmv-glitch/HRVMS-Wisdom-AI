@extends('admin.layouts.app')
@section('page_tab_title' , "Permissions")

@if ($message = Session::get('success'))
<div class="alert alert-success">
  <p>{{ $message }}</p>
</div>
@endif


@section('content')
<div class="content-wrapper">
  <div class="content-header">
    <div class="container-fluid">
      <div class="row mb-2">
        <div class="col-sm-6">
          <h1 class="m-0">Organization Permissions</h1>
        </div>
        <div class="col-sm-6">
          <ol class="breadcrumb float-sm-right">
            <li class="breadcrumb-item"><a href="{{route('admin.dashboard')}}">Home</a></li>
            <li class="breadcrumb-item"><a href="{{route('admin.resorts.index')}}">Organizations</a></li>
            <li class="breadcrumb-item active">Permissions</li>
          </ol>
        </div>
      </div>
    </div>
  </div>
<style>
    /* Container for checkbox and label */
.custom-checkbox-container {
    /* display: flex;
    align-items: center;
    margin-bottom: 15px; */
}

/* Hide the default checkbox */
input[type="checkbox"].form-check-input {
    display: none;
}

/* Custom checkbox style */
.custom-checkbox-label {
    position: relative;
    padding-left: 22px;
    cursor: pointer;
    font-size: 15px;
    color: #555;
    user-select: none;
    display: inline-block;
}

/* Custom checkbox background */
.custom-checkbox-label::before {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    height: 20px;
    width: 20px;
    background-color: #f2f2f2;
    border: 2px solid #ccc;
    border-radius: 3px;
    transition: background-color 0.2s, border-color 0.2s;
}

/* Style when the checkbox is checked */
input[type="checkbox"].form-check-input:checked + .custom-checkbox-label::before {
    background-color: #28a745;
    border-color: #28a745;
}

/* Custom checkmark (after the box is checked) */
.custom-checkbox-label::after {
    content: '';
    position: absolute;
    left: 6px;
    top: 3px;
    width: 6px;
    height: 12px;
    border: solid white;
    border-width: 0 2px 2px 0;
    transform: rotate(45deg);
    opacity: 0;
    transition: opacity 0.2s;
}

/* Show the checkmark when checked */
input[type="checkbox"].form-check-input:checked + .custom-checkbox-label::after {
    opacity: 1;
}

/* Button style */
.custom-button {
    background-color: #28a745;
    border: none;
    padding: 10px 20px;
    color: white;
    font-size: 16px;
    font-weight: bold;
    cursor: pointer;
    border-radius: 5px;
    transition: background-color 0.3s;
    margin-left: 10px;
}

.custom-button:hover {
    background-color: #218838;
}

/* Add some spacing */
/* .custom-checkbox-container + .custom-button {
    margin-top: 10px;
} */

</style>
  <section class="content">
    <div class="container-fluid">
      <div class="row">
        <div class="col-md-12">
          <div class="card card-warning">
            <div class="card-body">
              <form method="POST" id="frmEditPermissions" class="form-horizontal" action="{{ route('admin.resorts.update_permissions', $resort_id) }}">
                  @csrf
                  {{-- Client CR 10: two views over the same stored permissions; Non-hospitality hides hospitality-only modules (display only). --}}
                  <ul class="nav nav-tabs mb-3" role="tablist">
                    <li class="nav-item"><a href="#" class="nav-link perm-view {{ $isHospitality ? 'active' : '' }}" data-view="hospitality" role="tab">Hospitality</a></li>
                    <li class="nav-item"><a href="#" class="nav-link perm-view {{ $isHospitality ? '' : 'active' }}" data-view="company" role="tab">Non-hospitality</a></li>
                  </ul>
                  <p class="text-muted small">This client is set up as <strong>{{ $isHospitality ? 'hospitality' : 'non-hospitality' }}</strong> (Client Type on the edit page).
                    The Non-hospitality view hides: {{ implode(', ', $hospitalityOnly) ?: 'nothing' }}. Saving keeps every module's ticks either way.</p>
                  <div class="row">
                    <div class="col-md-12">
                        <div id="accordion">
                            @if($Resortmodules->isNotEmpty())
                                @foreach ($Resortmodules as $modules)
                                    <div class="card perm-module" data-hospitality-only="{{ in_array($modules->module_name, $hospitalityOnly, true) ? 1 : 0 }}">
                                        <div class="card-header" id="heading_{{$modules->id}}">
                                            <h5 class="mb-0">
                                                <button class="btn btn-link collapsed" type="button" data-toggle="collapse" data-target="#collapse_{{$modules->id}}" aria-expanded="false" aria-controls="collapse_{{$modules->id}}">
                                                    {{ $modules->module_name }}  
                                                </button>
                                            </h5>
                                        </div>

                                        @php
                                            $pages = Common::GetModuleWisePages($modules->id);
                                        @endphp

                                        <div id="collapse_{{$modules->id}}" class="collapse" aria-labelledby="heading_{{$modules->id}}" data-parent="#accordion">
                                            <div class="card-body">
                                                <table class='table table-responsive border'>
                                                    <tbody>
                                                        @if($pages->isNotEmpty())
                                                            <tr>
                                                                <td>
                                                                    <input class="form-check-input parent-checkbox" data-id="{{$modules->id}}" id="parent_{{ $modules->id }}" name="module_permissions_parent" type="checkbox" value="">
                                                                    <label for="parent_{{ $modules->id }}">Select All</label>
                                                                </td>
                                                            </tr>
                                                        @else
                                                            <tr>
                                                                <td>No Pages Found.</td>
                                                            </tr>
                                                        @endif
                                                        <tr>
                                                            @if($pages->isNotEmpty())
                                                                @foreach ($pages as $key=>$p)
                                                                    <td>
                                                                        <div class="custom-checkbox-container">
                                                                            <input class="form-check-input child-checkbox child_parent_{{$modules->id}}"
                                                                            @if(array_key_exists($modules->id,$ModuleWisePermission) && in_array($p->id ,$ModuleWisePermission[$modules->id]))
                                                                            checked
                                                                            @endif  id="child_{{ $p->id }}" name="module_permissions[{{ $modules->id }}][]" type="checkbox" value="{{ $p->id }}">
                                                                            <label for="child_{{ $p->id }}" class="custom-checkbox-label">
                                                                                {{ $p->page_name }}
                                                                            </label>
                                                                        </div>
                                                                    </td>
                                                                @endforeach
                                                            @endif
                                                        </tr>
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    </div>
                                @endforeach
                            @endif
                        </div>
                    </div>

                  </div>
                  <div class="container mt-4 table">


                  </div>
                  <hr>
                  <div class="row mt-4">
                      <div class="col-12">
                          <div class="row g-lg-4 g-3">
                              <div class="col-auto">
                                  <button type="submit" class="btn btn-info">Save</button>
                                  <a href="{{ route('admin.resorts.index') }}" class="btn btn-outline-info">Cancel</a>
                              </div>
                          </div>
                      </div>
                  </div>
              </form>
            </div>
          </div>
        </div>
      </div>

      {{-- Decision 1: per-resort Leave approval flow --}}
      @php
        $chainMode = ($leaveChain && $leaveChain->is_active) ? $leaveChain->mode : 'legacy';
        $chainSteps = $leaveChain ? $leaveChain->steps : collect();
        $typeLabels = ['reporting_manager' => 'Reporting manager', 'department_hod' => "Employee's department HOD", 'hr_department' => 'HR department head',
                       'gm' => 'General Manager', 'finance' => 'Finance department head', 'position' => 'Specific position', 'employee' => 'Specific employee'];
      @endphp
      <div class="row">
        <div class="col-md-12">
          <div class="card card-warning">
            <div class="card-header"><h3 class="card-title">Approval flow &mdash; Leave</h3></div>
            <div class="card-body">
              <form id="frmApprovalFlow" action="{{ route('admin.resorts.update_approval_flow', $resort_id) }}">
                <div class="mb-3">
                  <label class="me-4"><input type="radio" name="mode" value="legacy" @checked($chainMode === 'legacy')> Legacy (current rank-based organization chain)</label>
                  <label><input type="radio" name="mode" value="steps" @checked($chainMode === 'steps')> Custom steps</label>
                </div>
                <div id="chainStepsBox" @if($chainMode !== 'steps') style="display:none" @endif>
                  <p class="text-muted small mb-2">Approvers act in this order. A step that finds nobody goes to the HR department head; a step that would be the employee themselves, or someone already in the chain, is skipped. Up to {{ \App\Services\Approval\ApprovalChainResolver::MAX_STEPS }} steps.</p>
                  <table class="table table-sm">
                    <thead><tr><th>#</th><th>Approver</th><th>Position / employee</th><th>SLA (hours)</th><th></th></tr></thead>
                    <tbody id="chainSteps"></tbody>
                  </table>
                  <button type="button" class="btn btn-sm btn-outline-info" id="addChainStep">+ Add step</button>
                </div>
                <hr>
                <button type="submit" class="btn btn-info">Save approval flow</button>
              </form>
              <template id="chainStepTpl">
                <tr class="chain-step">
                  <td class="step-no"></td>
                  <td><select class="form-control form-control-sm step-type">
                    @foreach($approverTypes as $t)<option value="{{ $t }}">{{ $typeLabels[$t] ?? $t }}</option>@endforeach
                  </select></td>
                  <td>
                    <select class="form-control form-control-sm step-ref step-ref-position" style="display:none">
                      <option value="">Choose position</option>
                      @foreach($chainPositions as $p)<option value="{{ $p->id }}">{{ $p->position_title }}</option>@endforeach
                    </select>
                    <select class="form-control form-control-sm step-ref step-ref-employee" style="display:none">
                      <option value="">Choose employee</option>
                      @foreach($chainEmployees as $e)<option value="{{ $e->id }}">{{ $e->Emp_id }} &mdash; {{ trim(($e->resortAdmin->first_name ?? '') . ' ' . ($e->resortAdmin->last_name ?? '')) }}</option>@endforeach
                    </select>
                  </td>
                  <td><input type="number" min="1" max="8760" class="form-control form-control-sm step-sla" placeholder="optional"></td>
                  <td class="text-nowrap">
                    <button type="button" class="btn btn-sm btn-light step-up" title="Move up">&uarr;</button>
                    <button type="button" class="btn btn-sm btn-light step-down" title="Move down">&darr;</button>
                    <button type="button" class="btn btn-sm btn-outline-danger step-del" title="Remove">&times;</button>
                  </td>
                </tr>
              </template>
              <script>window.chainInitialSteps = @json($chainSteps->map(fn ($s) => ['approver_type' => $s->approver_type, 'approver_ref' => $s->approver_ref, 'sla_hours' => $s->sla_hours])->values());</script>
            </div>
          </div>
        </div>
      </div>

      {{-- Wave D: industry starter packs (dry run first; never overwrites customised values unless forced) --}}
      <div class="row">
        <div class="col-md-12">
          <div class="card card-secondary">
            <div class="card-header"><h3 class="card-title">Industry starter pack</h3></div>
            <div class="card-body">
              <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                <select id="spPack" class="form-control form-control-sm" style="max-width:320px" aria-label="Starter pack">
                  @foreach(\App\Services\Policy\StarterPacks::PACKS as $k => $p)<option value="{{ $k }}" @selected($suggestedPack === $k)>{{ $p['label'] }}</option>@endforeach
                </select>
                <label class="mb-0"><input type="checkbox" id="spForce"> Also overwrite what this organization already customised</label>
                <button type="button" class="btn btn-sm btn-outline-info" id="spPreview">Preview changes</button>
                <button type="button" class="btn btn-sm btn-warning" id="spApply" disabled>Apply</button>
              </div>
              <table class="table table-sm"><thead><tr><th>Area</th><th>Item</th><th>Action</th><th>Detail</th></tr></thead><tbody id="spPlan"></tbody></table>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>
</div>
@endsection

@section('import-css')
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
@endsection

@section('import-scripts')
<script src="{{ URL::asset('admin_assets/plugins/datatables/jquery.dataTables.min.js') }}"></script>
<script src="{{ URL::asset('admin_assets/plugins/datatables-bs4/js/dataTables.bootstrap4.min.js') }}"></script>
<script src="{{ URL::asset('admin_assets/plugins/datatables-responsive/js/dataTables.responsive.min.js') }}"></script>
<script src="{{ URL::asset('admin_assets/plugins/datatables-responsive/js/responsive.bootstrap4.min.js') }}"></script>
<script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.7/dist/umd/popper.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.min.js"></script>

<script type="text/javascript">
  var url = "{{route('admin.role.list')}}";

  $(document).ready(function() {
    var table = $('#datatable').DataTable({
      paging: false,
      lengthChange: false,
      ordering: false,
      searching: false,
      info: false
    });

    $(".all").click(function () {
      if ($(this).is(':checked')) {
        $(this).parents("tr").find(".form-check-input").prop("checked", true)
      } else {
        $(this).parents("tr").find(".form-check-input").prop("checked", false)
      }
    });

    $(document).on("click", ".form-check-input", function (e) {
      var numberOfChecked = $(this).parents("tr").find(".form-check-input").filter(':checked').length;
      var totalCheckboxes = $(this).parents("tr").find(".form-check-input").length-1;

      if (numberOfChecked == totalCheckboxes) {
        $(this).parents("tr").find(".all").prop("checked", true);
      }

      if (!$(this).is(':checked')) {
        $(this).parents("tr").find(".all").prop("checked", false);
      }
    });

    $(document).on( "submit", "#frmEditPermissions", function(e) {
      e.preventDefault();

      var url = $(this).attr('action');

      var formData = new FormData(this);

      $.ajax({
        type: "POST",
        url: url,
        data: formData,
        dataType: "JSON",
        contentType: false,
        processData: false,
        cache: false,
        beforeSend: function(msg) {
          HoldOn.open({
            theme:"sk-cube-grid"
          });
        },
        success: function (result) {
          HoldOn.close();

          if( result.success == true ) {
            toastr.success( result.msg, "Success", { positionClass: 'toast-bottom-right'} );
          } else {
            toastr.error( result.msg, "Error", { positionClass: 'toast-bottom-right'} );
          }
        },
        error: function (result) {
          HoldOn.close();
          toastr.error( "Something went wrong", "Error", { positionClass: 'toast-bottom-right'} );
        }
      });
    });
  });
</script>
<script>
$(function () {
    var MAX = {{ \App\Services\Approval\ApprovalChainResolver::MAX_STEPS }};
    var $body = $('#chainSteps');
    function renumber() {
        $body.find('tr').each(function (i) { $(this).find('.step-no').text(i + 1); });
        $('#addChainStep').prop('disabled', $body.find('tr').length >= MAX);
    }
    function showRef($tr) {
        var t = $tr.find('.step-type').val();
        $tr.find('.step-ref-position').toggle(t === 'position');
        $tr.find('.step-ref-employee').toggle(t === 'employee');
    }
    function addStep(s) {
        if ($body.find('tr').length >= MAX) return;
        var $tr = $($('#chainStepTpl').html());
        $tr.find('.step-type').val(s.approver_type || 'reporting_manager');
        if (s.approver_type === 'position') $tr.find('.step-ref-position').val(s.approver_ref);
        if (s.approver_type === 'employee') $tr.find('.step-ref-employee').val(s.approver_ref);
        $tr.find('.step-sla').val(s.sla_hours || '');
        $body.append($tr); showRef($tr); renumber();
    }
    (window.chainInitialSteps.length ? window.chainInitialSteps : [{approver_type: 'reporting_manager'}, {approver_type: 'hr_department'}]).forEach(addStep);

    $('input[name="mode"]').on('change', function () { $('#chainStepsBox').toggle(this.value === 'steps'); });
    $('#addChainStep').on('click', function () { addStep({}); });
    $body.on('change', '.step-type', function () { showRef($(this).closest('tr')); });
    $body.on('click', '.step-del', function () { $(this).closest('tr').remove(); renumber(); });
    $body.on('click', '.step-up', function () { var $tr = $(this).closest('tr'); $tr.prev().before($tr); renumber(); });
    $body.on('click', '.step-down', function () { var $tr = $(this).closest('tr'); $tr.next().after($tr); renumber(); });

    function spSend(url, cb) {
        $.ajax({ type: 'POST', url: url, contentType: 'application/json', dataType: 'json', headers: {'X-CSRF-TOKEN': '{{ csrf_token() }}'},
            data: JSON.stringify({pack: $('#spPack').val(), force: $('#spForce').is(':checked')}), success: cb,
            error: function (x) { var r = x.responseJSON || {}; if (r.reauth_required && r.redirect_url) { window.location = r.redirect_url; return; }
                toastr.error(r.msg || r.message || 'Something went wrong', 'Error', {positionClass: 'toast-bottom-right'}); } });
    }
    function spShow(plan) {
        var tb = $('#spPlan').empty();
        plan.forEach(function (c) { tb.append($('<tr>').append($('<td>').text(c.area), $('<td>').text(c.item), $('<td>').text(c.action), $('<td>').append($('<small>').text(JSON.stringify(c.detail))))); });
    }
    $('#spPack, #spForce').on('change', function () { $('#spApply').prop('disabled', true); });
    // CR 10: switch between the Hospitality and Non-hospitality views (hidden modules still submit their ticks).
    function permView(v) {
        $('.perm-view').removeClass('active').filter('[data-view="' + v + '"]').addClass('active');
        $('.perm-module[data-hospitality-only="1"]').toggle(v === 'hospitality');
    }
    $('.perm-view').on('click', function (e) { e.preventDefault(); permView($(this).data('view')); });
    permView({{ $isHospitality ? "'hospitality'" : "'company'" }});
    $('#spPreview').on('click', function () { spSend('{{ route('admin.resorts.starter_pack.preview', $resort_id) }}', function (r) { spShow(r.plan); $('#spApply').prop('disabled', false); }); });
    $('#spApply').on('click', function () {
        if (!confirm('Apply this starter pack to the organization?')) return;
        spSend('{{ route('admin.resorts.starter_pack.apply', $resort_id) }}', function (r) { spShow(r.plan); toastr.success(r.msg, 'Success', {positionClass: 'toast-bottom-right'}); $('#spApply').prop('disabled', true); });
    });

    $('#frmApprovalFlow').on('submit', function (e) {
        e.preventDefault();
        var mode = $('input[name="mode"]:checked').val();
        var steps = $body.find('tr').map(function () {
            var t = $(this).find('.step-type').val();
            var ref = t === 'position' ? $(this).find('.step-ref-position').val() : (t === 'employee' ? $(this).find('.step-ref-employee').val() : null);
            return {approver_type: t, approver_ref: ref || null, sla_hours: $(this).find('.step-sla').val() || null};
        }).get();
        $.ajax({
            type: 'POST', url: $(this).attr('action'), contentType: 'application/json', dataType: 'json',
            headers: {'X-CSRF-TOKEN': '{{ csrf_token() }}'},
            data: JSON.stringify({mode: mode, steps: mode === 'steps' ? steps : []}),
            success: function (r) { toastr[r.success ? 'success' : 'error'](r.msg, r.success ? 'Success' : 'Error', {positionClass: 'toast-bottom-right'}); },
            error: function (x) {
                var r = x.responseJSON || {};
                if (r.reauth_required && r.redirect_url) { window.location = r.redirect_url; return; }
                toastr.error(r.msg || 'Something went wrong', 'Error', {positionClass: 'toast-bottom-right'});
            }
        });
    });
});
</script>
<script>
    document.querySelectorAll('.select-all').forEach(selectAllCheckbox => {
    selectAllCheckbox.addEventListener('change', function() {
        const positionId = this.dataset.positionId;
        const moduleId = this.dataset.moduleId;
        const isChecked = this.checked;

        document.querySelectorAll(`input[name="permissions[${positionId}][${moduleId}][]"]`).forEach(checkbox => {
            checkbox.checked = isChecked;
        });
    });
});

$(document).ready(function() {
    // When the parent checkbox is clicked
    $('.parent-checkbox').on('change', function() {
        // Get the current state of the parent checkbox (checked or unchecked)
        var isChecked = $(this).is(':checked');

        let moduleid = $(this).data('id');
        $('.child_parent_'+moduleid).prop('checked', isChecked);
    });

    // If any child checkbox is unchecked, uncheck the parent checkbox
    // $('.child-checkbox').on('change', function() {
    //     var allChecked = $(this).closest('tr').find('.child-checkbox').length === $(this).closest('tr').find('.child-checkbox:checked').length;
    //     $(this).closest('tr').find('.parent-checkbox').prop('checked', allChecked);
    // });
});


</script>
@endsection

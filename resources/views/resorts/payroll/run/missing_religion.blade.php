@extends('resorts.layouts.app')
@section('page_tab_title', $page_title)
@section('content')
<div class="body-wrapper pb-5">
    <div class="container-fluid">
        <div class="page-hedding">
            <div class="page-title"><span>Payroll</span><h1>{{ $page_title }}</h1></div>
        </div>
        <div class="card">
            @if($rows->isEmpty())
                <p class="mb-0">{{ $payroll->status === 'draft' ? 'No religion is missing for this payroll.' : 'This payroll is already sent for approval. Add a missing religion on the employee\'s profile.' }}</p>
            @else
                <p>These employees have no religion recorded, so their Ramadan allowance cannot be decided in the payroll
                    {{ \Carbon\Carbon::parse($payroll->start_date)->format('d M Y') }} to {{ \Carbon\Carbon::parse($payroll->end_date)->format('d M Y') }}.
                    Your choice is saved on the employee's profile.</p>
                <div class="table-responsive">
                    <table class="table mb-0">
                        <thead><tr><th>ID</th><th>Employee</th><th>Department</th><th>Religion</th></tr></thead>
                        <tbody>
                        @foreach($rows as $row)
                            <tr>
                                <td>{{ $row['emp_id'] }}</td><td>{{ $row['name'] }}</td><td>{{ $row['department'] }}</td>
                                <td>
                                    <select class="form-select form-select-sm missing-religion" style="max-width:220px" data-id="{{ $row['id'] }}" aria-label="Religion of {{ $row['name'] }}">
                                        <option value="">Missing: choose</option><option value="1">Muslim</option><option value="0">Non-Muslim</option>
                                    </select>
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="text-end mt-3"><button type="button" class="btn payroll-btn-primary" id="save-religion">Save</button></div>
            @endif
        </div>
    </div>
</div>
@include('resorts.payroll._payroll_buttons_v2_styles')
@endsection
@section('import-scripts')
<script>
$(document).on('click', '#save-religion', function () {
    var $btn = $(this), chosen = $('.missing-religion').filter(function () { return this.value !== ''; }).get(), saved = 0;
    var note = { positionClass: 'toast-bottom-right' };
    if (!chosen.length) { toastr.error('Choose a religion first.', 'Error', note); return; }
    $btn.prop('disabled', true);
    (function next() {   // one after the other: the last save tells Finance the list is complete
        var select = chosen.shift();
        if (!select) { toastr.success(saved + ' employee(s) saved.', 'Success', note); $btn.prop('disabled', !$('.missing-religion').length); return; }
        $.post('{{ route('payroll.ramadan.religion') }}', { _token: '{{ csrf_token() }}', payroll_id: {{ $payroll->id }}, employee_id: $(select).data('id'), religion: select.value })
            .done(function () { saved++; $(select).closest('tr').remove(); next(); })
            .fail(function (xhr) { $btn.prop('disabled', false); toastr.error((xhr.responseJSON || {}).message || 'Could not save the religion.', 'Error', note); });
    })();
});
</script>
@endsection

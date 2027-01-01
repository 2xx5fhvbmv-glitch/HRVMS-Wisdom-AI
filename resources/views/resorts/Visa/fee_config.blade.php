@extends('resorts.layouts.app')
@section('page_tab_title', $page_title)

@section('content')
<div class="body-wrapper pb-5">
    <div class="container-fluid">
        <div class="page-hedding">
            <div class="row justify-content-between g-3">
                <div class="col-auto">
                    <div class="page-title">
                        <span>VISA MANAGEMENT</span>
                        <h1>{{ $page_title }}</h1>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <p>The fees the visa screens use (Xpat sync, renewals, liabilities, payment requests, cash-flow forecast). A fee left empty
                comes from the organization's budget cost rows, as before.</p>
            <form id="VisaFeeConfigForm">
                @csrf
                <fieldset @disabled(!($canEdit ?? true))>
                <div class="table-responsive">
                    <table class="table">
                        <thead><tr><th>Fee</th><th>In use now</th><th>Set here</th><th>Unit</th></tr></thead>
                        <tbody>
                            @foreach ($fees as $key => $label)
                                <tr>
                                    <td>{{ $label }}</td>
                                    <td class="fee-effective" data-key="{{ $key }}">
                                        {{ ($effective[$key]['unit'] ?? 'MVR') === '$' ? '$' : 'MVR' }} {{ number_format($effective[$key]['amount'] ?? 0, 2) }}
                                        <small class="text-muted">{{ isset($overrides[$key]) ? '(set here)' : '(budget cost row)' }}</small>
                                    </td>
                                    <td><input type="number" step="0.01" min="0" class="form-control form-control-sm" name="fees[{{ $key }}][amount]"
                                               value="{{ $overrides[$key]['amount'] ?? '' }}" placeholder="from budget"></td>
                                    <td>
                                        <select class="form-select form-select-sm" name="fees[{{ $key }}][unit]">
                                            <option value="MVR" @selected(($overrides[$key]['unit'] ?? 'MVR') === 'MVR')>MVR</option>
                                            <option value="$" @selected(($overrides[$key]['unit'] ?? 'MVR') === '$')>USD</option>
                                        </select>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                </fieldset>
                @if ($canEdit ?? true)
                <div class="card-footer">
                    <button type="submit" class="btn eb-btn-primary btn-sm float-end">Save</button>
                </div>
                @endif
            </form>
        </div>
    </div>
</div>
@endsection

@section('import-scripts')
<script>
    $('#VisaFeeConfigForm').on('submit', function (e) {
        e.preventDefault();
        $.post("{{ route('resort.visa.FeeConfig.store') }}", $(this).serialize())
            .done(function (res) {
                toastr.success(res.msg);
                setTimeout(function () { location.reload(); }, 800);
            })
            .fail(function (xhr) {
                var errs = (xhr.responseJSON && (xhr.responseJSON.errors || xhr.responseJSON.message)) || 'Could not save.';
                toastr.error(typeof errs === 'string' ? errs : Object.values(errs).flat().join('<br>'));
            });
    });
</script>
@endsection

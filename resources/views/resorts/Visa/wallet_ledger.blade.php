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

        @if (!$enabled)
            <div class="card">
                <p class="mb-0">The new deposit wallets and fee ledger are off for this organization. They are turned on (policy <code>visa.wallet_ledger_enabled</code>)
                    once the owner has signed off the <code>visa:wallet-migration-report</code>. Until then the existing wallets and liabilities screens are the record.</p>
            </div>
        @else
            <div class="alert alert-info">Deposits only: fees (visa, work permit, medical, insurance) are liabilities in the fee ledger below and never move a deposit wallet.</div>

            <div class="row g-3 mb-3">
                @foreach (\App\Services\Visa\DepositWallets::LABELS as $state => $label)
                    <div class="col-xl-3 col-sm-6">
                        <div class="card h-100">
                            <div class="card-title"><h3>{{ $label }}</h3></div>
                            <h4 class="mb-0">{{ \App\Helpers\Common::formatMvr($balances[$state] ?? 0) }}</h4>
                        </div>
                    </div>
                @endforeach
            </div>

            {{-- Client CR 3: confirm a deposit payment -> Reserved moves to Deposited. --}}
            <div class="card mb-3">
                <div class="card-title"><h3>Reserved — waiting for the deposit payment</h3></div>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead><tr><th>Employee</th><th class="text-end">Reserved</th><th></th></tr></thead>
                        <tbody>
                            @forelse ($awaiting as $a)
                                <tr>
                                    <td>{{ $a->employee_name ?: '—' }} <small class="text-muted">{{ $a->Emp_id }}</small></td>
                                    <td class="text-end">{{ \App\Helpers\Common::formatMvr($a->reserved) }}</td>
                                    <td class="text-end">
                                        @if ($canEdit)
                                            <button type="button" class="btn btn-sm btn-themeBlue confirm-deposit" data-employee="{{ $a->id }}">Confirm deposit paid</button>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="text-muted">Nobody is waiting for a deposit payment.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card mb-3">
                <div class="card-title"><h3>Fee liabilities</h3></div>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead><tr><th>Fee</th><th>Rows</th><th class="text-end">Total</th><th class="text-end">Paid</th><th class="text-end">Balance</th></tr></thead>
                        <tbody>
                            @foreach ($summary as $type => $row)
                                <tr>
                                    <td>{{ $row['label'] }} @if ($type === 'quota_slot')<small class="text-muted">(slot deposit — not counted as a liability)</small>@endif</td>
                                    <td>{{ $row['count'] }}</td>
                                    <td class="text-end">{{ \App\Helpers\Common::formatMvr($row['total']) }}</td>
                                    <td class="text-end">{{ \App\Helpers\Common::formatMvr($row['paid']) }}</td>
                                    <td class="text-end">{{ \App\Helpers\Common::formatMvr($row['balance']) }}</td>
                                </tr>
                            @endforeach
                            @php $liab = collect($summary)->except('quota_slot'); @endphp
                            <tr class="fw-bold">
                                <td>Liabilities</td><td>{{ $liab->sum('count') }}</td>
                                <td class="text-end">{{ \App\Helpers\Common::formatMvr($liab->sum('total')) }}</td>
                                <td class="text-end">{{ \App\Helpers\Common::formatMvr($liab->sum('paid')) }}</td>
                                <td class="text-end">{{ \App\Helpers\Common::formatMvr($liab->sum('balance')) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card mb-3">
                <div class="card-title"><h3>Deposit movements <small class="text-muted">(latest 200)</small></h3></div>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead><tr><th>Date</th><th>Employee</th><th>From</th><th>To</th><th class="text-end">Amount</th><th>Reason</th></tr></thead>
                        <tbody>
                            @forelse ($movements as $m)
                                <tr>
                                    <td>{{ \App\Helpers\Common::formatDate($m->created_at) }}</td>
                                    <td>{{ $m->employee_name ?: '—' }} @if ($m->Emp_id)<small class="text-muted">{{ $m->Emp_id }}</small>@endif</td>
                                    <td>{{ \App\Services\Visa\DepositWallets::LABELS[$m->from_state] ?? 'In' }}</td>
                                    <td>{{ \App\Services\Visa\DepositWallets::LABELS[$m->to_state] ?? 'Out' }}</td>
                                    <td class="text-end">{{ \App\Helpers\Common::formatMvr($m->amount) }}</td>
                                    <td>{{ str_replace('_', ' ', $m->reason) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="text-muted">No movements yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card">
                <div class="card-title"><h3>Fee ledger <small class="text-muted">(open items first, latest 500)</small></h3></div>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead><tr><th>Employee</th><th>Fee</th><th>Due</th><th class="text-end">Total</th><th class="text-end">Paid</th><th class="text-end">Balance</th></tr></thead>
                        <tbody>
                            @forelse ($entries as $e)
                                <tr>
                                    <td>{{ $e->employee_name ?: '—' }} @if ($e->Emp_id)<small class="text-muted">{{ $e->Emp_id }}</small>@endif</td>
                                    <td>{{ \App\Services\Visa\DepositWallets::FEE_TYPES[$e->fee_type] ?? $e->fee_type }}</td>
                                    <td>{{ $e->due_date ? \App\Helpers\Common::formatDate($e->due_date) : '—' }}</td>
                                    <td class="text-end">{{ \App\Helpers\Common::formatMvr($e->total) }}</td>
                                    <td class="text-end">{{ \App\Helpers\Common::formatMvr($e->paid) }}</td>
                                    <td class="text-end">{{ \App\Helpers\Common::formatMvr($e->total - $e->paid) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="text-muted">The ledger is empty — run visa:wallet-migration-report --apply.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </div>
</div>
@endsection

@section('import-scripts')
<script>
$(document).on('click', '.confirm-deposit', function () {
    var btn = $(this).prop('disabled', true);
    $.post('{{ route('resort.visa.WalletLedger.confirmDeposit') }}', {employee_id: btn.data('employee'), _token: '{{ csrf_token() }}'})
        .done(function (res) { (res.success ? toastr.success : toastr.error)(res.message); if (res.success) { btn.closest('tr').remove(); } else { btn.prop('disabled', false); } })
        .fail(function (xhr) { toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'Could not confirm the deposit.'); btn.prop('disabled', false); });
});
</script>
@endsection

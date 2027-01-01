@extends('admin.layouts.app')
@section('page_tab_title', 'Invoice ' . $invoice->number)

@section('content')
<div class="content-wrapper">
  <section class="content">
    <div class="container-fluid">
      @if(session('success'))<div class="alert alert-success mt-3">{{ session('success') }}</div>@endif
      <div class="card mt-3">
        <div class="card-header"><h1>Invoice {{ $invoice->number }}</h1>
          <p class="text-muted mb-0">{{ $invoice->resort_name }} · {{ \Carbon\Carbon::parse($invoice->period_start)->format('M Y') }} · due {{ \Carbon\Carbon::parse($invoice->due_date)->format('d M Y') }} · {{ ucfirst($invoice->status) }}@if($invoice->paid_at) ({{ \Carbon\Carbon::parse($invoice->paid_at)->format('d M Y') }})@endif</p></div>
        <div class="card-body">
          <table class="table table-bordered table-sm">
            <thead><tr><th>Description</th><th class="text-right">Qty</th><th class="text-right">Unit</th><th class="text-right">Amount</th></tr></thead>
            <tbody>
              @foreach($lines as $l)<tr><td>{{ $l->description }}</td><td class="text-right">{{ $l->quantity + 0 }}</td><td class="text-right">{{ number_format($l->unit_price, 2) }}</td><td class="text-right">{{ number_format($l->amount, 2) }}</td></tr>@endforeach
              <tr><th colspan="3" class="text-right">Total ({{ $invoice->currency }})</th><th class="text-right">{{ number_format($invoice->total, 2) }}</th></tr>
            </tbody>
          </table>
          <a href="{{ route('admin.billing.pdf', $invoice->id) }}" class="btn btn-secondary mb-3">Download PDF</a>
          <form method="POST" action="{{ route('admin.billing.update_paid', $invoice->id) }}" class="form-inline">
            @csrf
            <select name="status" class="form-control mr-2" aria-label="Status">@foreach(['paid','unpaid','void'] as $st)<option value="{{ $st }}" @selected($invoice->status === $st)>{{ ucfirst($st) }}</option>@endforeach</select>
            <input name="payment_note" class="form-control mr-2" placeholder="Payment reference / note" value="{{ $invoice->payment_note }}" maxlength="255" aria-label="Note">
            <button class="btn btn-primary">Save</button>
          </form>
        </div>
      </div>
    </div>
  </section>
</div>
@endsection

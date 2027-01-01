@extends('admin.layouts.app')
@section('page_tab_title', 'Billing')

@section('content')
<div class="content-wrapper">
  <section class="content">
    <div class="container-fluid">
      @if(session('success'))<div class="alert alert-success mt-3">{{ session('success') }}</div>@endif
      @if($errors->any())<div class="alert alert-danger mt-3">{{ $errors->first() }}</div>@endif

      <div class="card mt-3">
        <div class="card-header"><h1>Billing</h1>
          <p class="text-muted mb-0">Invoices priced per active employee and per enabled module. Payments are received outside the system and marked here.</p></div>
        <div class="card-body table-responsive">
          <h5>Subscriptions</h5>
          <table class="table table-bordered table-sm">
            <thead><tr><th>Organization</th><th>Currency</th><th>Per employee</th><th>Per module</th><th>Terms (days)</th><th>Billing email</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @foreach($resorts as $r)
              @php($s = $subscriptions->get($r->id))
              <tr>
                <form method="POST" action="{{ route('admin.billing.subscription.update', $r->id) }}">
                  @csrf
                  <td>{{ $r->resort_name }}</td>
                  <td><input name="currency" class="form-control form-control-sm" value="{{ $s->currency ?? 'USD' }}" maxlength="3" style="width:70px" aria-label="Currency"></td>
                  <td><input name="price_per_employee" type="number" step="0.01" min="0" class="form-control form-control-sm" value="{{ $s->price_per_employee ?? 0 }}" aria-label="Price per employee"></td>
                  <td><input name="price_per_module" type="number" step="0.01" min="0" class="form-control form-control-sm" value="{{ $s->price_per_module ?? 0 }}" aria-label="Price per module"></td>
                  <td><input name="payment_terms_days" type="number" min="0" max="120" class="form-control form-control-sm" value="{{ $s->payment_terms_days ?? 15 }}" aria-label="Payment terms"></td>
                  <td><input name="billing_email" type="email" class="form-control form-control-sm" value="{{ $s->billing_email ?? '' }}" placeholder="{{ $r->invoice_email ?: $r->resort_email }}" aria-label="Billing email"></td>
                  <td><select name="status" class="form-control form-control-sm" aria-label="Status"><option value="active" @selected(($s->status ?? 'active') === 'active')>Active</option><option value="paused" @selected(($s->status ?? '') === 'paused')>Paused</option></select></td>
                  <td class="text-nowrap"><button class="btn btn-sm btn-primary">Save</button></td>
                </form>
              </tr>
            @endforeach
            </tbody>
          </table>

          <h5 class="mt-4">Create an invoice now</h5>
          <form method="POST" action="{{ route('admin.billing.store') }}" class="form-inline mb-4">
            @csrf
            <select name="resort_id" class="form-control mr-2" aria-label="Organization">@foreach($resorts as $r)<option value="{{ $r->id }}">{{ $r->resort_name }}</option>@endforeach</select>
            <input type="month" name="month" class="form-control mr-2" value="{{ now()->format('Y-m') }}" aria-label="Month">
            <button class="btn btn-primary">Generate &amp; email</button>
          </form>

          <h5>Invoices</h5>
          <form method="get" class="form-inline mb-2">
            <select name="status" class="form-control mr-2" aria-label="Status"><option value="">All statuses</option>@foreach(['unpaid','paid','void'] as $st)<option value="{{ $st }}" @selected(request('status') === $st)>{{ ucfirst($st) }}</option>@endforeach</select>
            <button class="btn btn-secondary">Filter</button>
          </form>
          <table class="table table-bordered table-sm">
            <thead><tr><th>Number</th><th>Organization</th><th>Period</th><th>Due</th><th class="text-right">Total</th><th>Status</th><th>Reminders</th><th></th></tr></thead>
            <tbody>
            @forelse($invoices as $i)
              <tr>
                <td><a href="{{ route('admin.billing.show', $i->id) }}">{{ $i->number }}</a></td>
                <td>{{ $i->resort_name }}</td>
                <td>{{ \Carbon\Carbon::parse($i->period_start)->format('M Y') }}</td>
                <td>{{ \Carbon\Carbon::parse($i->due_date)->format('d M Y') }}@if($i->status === 'unpaid' && $i->due_date < now()->toDateString()) <span class="badge badge-danger">overdue</span>@endif</td>
                <td class="text-right">{{ $i->currency }} {{ number_format($i->total, 2) }}</td>
                <td>{{ ucfirst($i->status) }}</td>
                <td>{{ $i->reminder_count }}</td>
                <td><a href="{{ route('admin.billing.pdf', $i->id) }}">PDF</a></td>
              </tr>
            @empty
              <tr><td colspan="8" class="text-muted">No invoices yet.</td></tr>
            @endforelse
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </section>
</div>
@endsection

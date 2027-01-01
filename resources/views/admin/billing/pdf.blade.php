<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>{{ $invoice->number }}</title>
<style>body{font-family:DejaVu Sans,sans-serif;font-size:12px;color:#222}h1{font-size:20px;margin:0 0 4px}table{width:100%;border-collapse:collapse;margin-top:16px}th,td{border:1px solid #ccc;padding:6px;text-align:left}.r{text-align:right}.muted{color:#666}</style>
</head><body>
<h1>Invoice {{ $invoice->number }}</h1>
<p class="muted">Issued {{ \Carbon\Carbon::parse($invoice->issue_date)->format('d M Y') }} · Due {{ \Carbon\Carbon::parse($invoice->due_date)->format('d M Y') }} · Period {{ \Carbon\Carbon::parse($invoice->period_start)->format('d M Y') }} – {{ \Carbon\Carbon::parse($invoice->period_end)->format('d M Y') }}</p>
<p><strong>Billed to:</strong> {{ $resort->resort_name ?? '' }}<br>
{{ $resort->billing_address1 ?: $resort->address1 }} {{ $resort->billing_city ?: $resort->city }} {{ $resort->billing_country ?: $resort->country }}<br>
@if($resort->tin) TIN: {{ $resort->tin }} @endif</p>
<table>
<thead><tr><th>Description</th><th class="r">Qty</th><th class="r">Unit price</th><th class="r">Amount</th></tr></thead>
<tbody>
@foreach($lines as $l)
<tr><td>{{ $l->description }}</td><td class="r">{{ rtrim(rtrim(number_format($l->quantity, 2), '0'), '.') }}</td><td class="r">{{ number_format($l->unit_price, 2) }}</td><td class="r">{{ number_format($l->amount, 2) }}</td></tr>
@endforeach
<tr><th colspan="3" class="r">Total ({{ $invoice->currency }})</th><th class="r">{{ number_format($invoice->total, 2) }}</th></tr>
</tbody></table>
<p class="muted">Status: {{ ucfirst($invoice->status) }}@if($invoice->paid_at) on {{ \Carbon\Carbon::parse($invoice->paid_at)->format('d M Y') }}@endif. Payment is made outside the system; this invoice is marked paid once received.</p>
</body></html>

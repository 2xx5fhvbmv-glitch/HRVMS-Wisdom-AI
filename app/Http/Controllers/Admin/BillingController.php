<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Billing\Billing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Super-admin Billing (module 6): resort subscriptions, monthly invoices, PDF, manual "mark paid". No payment
 * collection (decision 6). Gated by CheckAdminModuleAccess ('billing' → Resorts permissions).
 */
class BillingController extends Controller
{
    public function index(Request $request)
    {
        $resorts = DB::table('resorts')->whereNull('deleted_at')->orderBy('resort_name')->get(['id', 'resort_name', 'invoice_email', 'resort_email']);
        $subscriptions = DB::table('subscriptions')->get()->keyBy('resort_id');
        $invoices = DB::table('invoices as i')->join('resorts as r', 'r.id', '=', 'i.resort_id')
            ->when($request->filled('status'), fn ($q) => $q->where('i.status', $request->query('status')))
            ->when($request->filled('resort'), fn ($q) => $q->where('i.resort_id', (int) $request->query('resort')))
            ->orderByDesc('i.period_start')->orderBy('r.resort_name')->limit(300)->get(['i.*', 'r.resort_name']);
        return view('admin.billing.index', compact('resorts', 'subscriptions', 'invoices'));
    }

    public function updateSubscription(Request $request, $resortId)
    {
        abort_unless(DB::table('resorts')->where('id', (int) $resortId)->whereNull('deleted_at')->exists(), 404);
        $data = $request->validate([
            'currency' => 'required|string|size:3', 'price_per_employee' => 'required|numeric|min:0|max:100000',
            'price_per_module' => 'required|numeric|min:0|max:100000', 'payment_terms_days' => 'required|integer|min:0|max:120',
            'billing_email' => 'nullable|email|max:255', 'status' => 'required|in:active,paused',
        ]);
        DB::table('subscriptions')->updateOrInsert(['resort_id' => (int) $resortId], $data + ['currency' => strtoupper($data['currency']), 'updated_at' => now(), 'created_at' => now()]);
        return back()->with('success', 'Subscription saved.');
    }

    /** Generate (and email) this month's invoice for one resort now — the monthly command does every resort. */
    public function store(Request $request)
    {
        $data = $request->validate(['resort_id' => 'required|integer', 'month' => 'nullable|date_format:Y-m']);
        $subscription = DB::table('subscriptions')->where('resort_id', $data['resort_id'])->first();
        if (!$subscription) {
            return back()->withErrors(['resort_id' => 'Set up the organization\'s subscription first.']);
        }
        $month = $data['month'] ? \Carbon\Carbon::createFromFormat('Y-m-d', $data['month'] . '-01') : now();
        $id = Billing::generate($subscription, $month);
        if (!$id) {
            return back()->withErrors(['resort_id' => 'An invoice for that month already exists, or the subscription is paused.']);
        }
        Billing::send($id);
        return back()->with('success', 'Invoice created and emailed.');
    }

    public function show($id)
    {
        $invoice = DB::table('invoices as i')->join('resorts as r', 'r.id', '=', 'i.resort_id')->where('i.id', (int) $id)->first(['i.*', 'r.resort_name']);
        abort_unless($invoice, 404);
        $lines = DB::table('invoice_lines')->where('invoice_id', $invoice->id)->orderBy('id')->get();
        return view('admin.billing.show', compact('invoice', 'lines'));
    }

    public function pdf($id)
    {
        $invoice = DB::table('invoices')->find((int) $id);
        abort_unless($invoice, 404);
        return Billing::pdf($invoice->id)->download($invoice->number . '.pdf');
    }

    /** Record a payment received outside the system (or void the invoice). */
    public function updatePaid(Request $request, $id)
    {
        $data = $request->validate(['status' => 'required|in:paid,unpaid,void', 'payment_note' => 'nullable|string|max:255']);
        $invoice = DB::table('invoices')->find((int) $id);
        abort_unless($invoice, 404);
        DB::table('invoices')->where('id', $invoice->id)->update([
            'status' => $data['status'], 'payment_note' => $data['payment_note'] ?? null, 'updated_at' => now(),
            'paid_at' => $data['status'] === 'paid' ? now() : null,
            'marked_paid_by' => $data['status'] === 'paid' ? Auth::guard('admin')->id() : null,
        ]);
        return back()->with('success', 'Invoice marked ' . $data['status'] . '.');
    }
}

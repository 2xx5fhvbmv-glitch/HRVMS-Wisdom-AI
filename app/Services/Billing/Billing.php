<?php

namespace App\Services\Billing;

use App\Helpers\StorageHelper;
use App\Mail\StoredFileMail;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Billing (module 6, decision 6: invoices + reminders only — nothing is collected). A resort's subscription prices
 * each active employee and each enabled module (modules with pages granted in resort_pagewise_permissions, the same
 * set Common::moduleEnabled reads). One invoice per resort per month; payment is marked by hand in the admin console.
 */
class Billing
{
    public static function activeHeadcount(int $resortId): int
    {
        return DB::table('employees')->where('resort_id', $resortId)
            ->where(fn ($q) => $q->whereNull('status')->orWhereIn('status', ['Active', 'Probationary']))->count();
    }

    public static function enabledModules(int $resortId): array
    {
        return DB::table('resort_pagewise_permissions as p')->join('modules as m', 'm.id', '=', 'p.Module_id')
            ->where('p.resort_id', $resortId)->distinct()->orderBy('m.module_name')->pluck('m.module_name')->all();
    }

    /** The invoice for the month containing $month, or null when it already exists or the subscription is paused. */
    public static function generate(object $subscription, Carbon $month): ?int
    {
        if ($subscription->status !== 'active') {
            return null;
        }
        $start = $month->copy()->startOfMonth();
        $resortId = (int) $subscription->resort_id;
        if (DB::table('invoices')->where('resort_id', $resortId)->where('period_start', $start->toDateString())->exists()) {
            return null;
        }
        $headcount = self::activeHeadcount($resortId);
        $lines = [['Active employees (' . $start->format('M Y') . ')', $headcount, (float) $subscription->price_per_employee]];
        foreach (self::enabledModules($resortId) as $module) {
            $lines[] = ['Module: ' . $module, 1, (float) $subscription->price_per_module];
        }
        $lines = array_values(array_filter($lines, fn ($l) => $l[2] > 0 || $l[1] > 0));
        $total = round(array_sum(array_map(fn ($l) => round($l[1] * $l[2], 2), $lines)), 2);

        return DB::transaction(function () use ($subscription, $resortId, $start, $lines, $total) {
            $id = DB::table('invoices')->insertGetId([
                'resort_id' => $resortId, 'subscription_id' => $subscription->id, 'number' => 'INV-' . $start->format('Ym') . '-' . $resortId,
                'period_start' => $start->toDateString(), 'period_end' => $start->copy()->endOfMonth()->toDateString(),
                'issue_date' => now()->toDateString(), 'due_date' => now()->addDays((int) $subscription->payment_terms_days)->toDateString(),
                'currency' => $subscription->currency, 'total' => $total, 'status' => 'unpaid', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('invoice_lines')->insert(array_map(fn ($l) => [
                'resort_id' => $resortId, 'invoice_id' => $id, 'description' => $l[0], 'quantity' => $l[1], 'unit_price' => $l[2],
                'amount' => round($l[1] * $l[2], 2), 'created_at' => now(), 'updated_at' => now(),
            ], $lines));
            return $id;
        });
    }

    /** Render the invoice PDF and store it (StorageHelper). Returns the storage path. */
    public static function storePdf(int $invoiceId): string
    {
        $invoice = DB::table('invoices')->find($invoiceId);
        $path = 'billing/invoices/' . $invoice->resort_id . '/' . $invoice->number . '.pdf';
        StorageHelper::put($path, self::pdf($invoiceId)->output());
        return $path;
    }

    public static function pdf(int $invoiceId)
    {
        $invoice = DB::table('invoices')->find($invoiceId);
        return Pdf::loadView('admin.billing.pdf', [
            'invoice' => $invoice,
            'lines' => DB::table('invoice_lines')->where('invoice_id', $invoiceId)->orderBy('id')->get(),
            'resort' => DB::table('resorts')->find($invoice->resort_id),
        ]);
    }

    /** Email the invoice (or a reminder) with the PDF. Returns false when the resort has no billing email. */
    public static function send(int $invoiceId, bool $reminder = false): bool
    {
        $invoice = DB::table('invoices')->find($invoiceId);
        $resort = DB::table('resorts')->find($invoice->resort_id);
        $to = DB::table('subscriptions')->where('id', $invoice->subscription_id)->value('billing_email') ?: ($resort->invoice_email ?: $resort->resort_email);
        if (!$to) {
            return false;
        }
        $path = self::storePdf($invoiceId);
        $amount = $invoice->currency . ' ' . number_format((float) $invoice->total, 2);
        $body = $reminder
            ? '<p>This is a reminder that invoice <strong>' . e($invoice->number) . '</strong> for ' . e($amount) . ' was due on ' . e(Carbon::parse($invoice->due_date)->format('d M Y')) . ' and is still unpaid.</p>'
            : '<p>Please find attached invoice <strong>' . e($invoice->number) . '</strong> for ' . e($amount) . ', due on ' . e(Carbon::parse($invoice->due_date)->format('d M Y')) . '.</p>';
        Mail::to($to)->queue(new StoredFileMail(($reminder ? 'Reminder: ' : '') . 'Invoice ' . $invoice->number, $body, $path, $invoice->number . '.pdf', $resort->resort_name));
        return true;
    }

    /** Unpaid invoices past due, reminded at most once a week. Returns how many reminders were queued. */
    public static function remindUnpaid(): int
    {
        $sent = 0;
        DB::table('invoices')->where('status', 'unpaid')->where('due_date', '<', now()->toDateString())
            ->where(fn ($q) => $q->whereNull('last_reminder_at')->orWhere('last_reminder_at', '<=', now()->subDays(7)))
            ->get()->each(function ($invoice) use (&$sent) {
                if (self::send($invoice->id, true)) {
                    DB::table('invoices')->where('id', $invoice->id)->update(['last_reminder_at' => now(), 'reminder_count' => $invoice->reminder_count + 1, 'updated_at' => now()]);
                    $sent++;
                }
            });
        return $sent;
    }
}

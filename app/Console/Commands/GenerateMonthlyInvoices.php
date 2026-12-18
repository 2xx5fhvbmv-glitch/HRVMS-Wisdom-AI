<?php

namespace App\Console\Commands;

use App\Services\Billing\Billing;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Billing: one invoice per active subscription for the month (default: this month), emailed with its PDF. */
class GenerateMonthlyInvoices extends Command
{
    protected $signature = 'billing:generate-invoices {--month= : YYYY-MM}';
    protected $description = 'Generate and email the monthly invoices';

    public function handle(): int
    {
        $month = $this->option('month') ? \Carbon\Carbon::createFromFormat('Y-m-d', $this->option('month') . '-01') : now();
        foreach (DB::table('subscriptions')->where('status', 'active')->get() as $subscription) {
            try {
                if ($id = Billing::generate($subscription, $month)) {
                    Billing::send($id);
                    $this->info("Resort {$subscription->resort_id}: invoice {$id}.");
                }
            } catch (\Throwable $e) {
                report($e);
                $this->error("Resort {$subscription->resort_id}: " . $e->getMessage());
            }
        }
        return self::SUCCESS;
    }
}

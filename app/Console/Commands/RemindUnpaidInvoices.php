<?php

namespace App\Console\Commands;

use App\Services\Billing\Billing;
use Illuminate\Console\Command;

/** Billing: remind each resort about overdue unpaid invoices, at most once a week per invoice. */
class RemindUnpaidInvoices extends Command
{
    protected $signature = 'billing:remind-unpaid';
    protected $description = 'Email reminders for overdue unpaid invoices';

    public function handle(): int
    {
        $this->info('Reminders queued: ' . Billing::remindUnpaid());
        return self::SUCCESS;
    }
}

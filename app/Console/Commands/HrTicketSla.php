<?php

namespace App\Console\Commands;

use App\Services\Support\HrTickets;
use Illuminate\Console\Command;

/** HR ticket SLA: remind HR once about a late first reply, tell the HR head once about a late resolve. */
class HrTicketSla extends Command
{
    protected $signature = 'hr-tickets:sla';
    protected $description = 'Remind and escalate HR tickets past their response / resolve time';

    public function handle(): int
    {
        [$reminded, $escalated] = HrTickets::runSla();
        $this->info("Reminded {$reminded}, escalated {$escalated}.");
        return self::SUCCESS;
    }
}

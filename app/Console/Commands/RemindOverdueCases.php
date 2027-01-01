<?php

namespace App\Console\Commands;

use App\Services\CaseDeadlines;
use Illuminate\Console\Command;

class RemindOverdueCases extends Command
{
    protected $signature = 'grievance:remind-overdue';

    protected $description = 'Grievance and disciplinary cases: remind HR once on the due date, tell the GM once after the category\'s escalation days.';

    public function handle(): int
    {
        [$reminded, $escalated] = CaseDeadlines::remind();
        $this->info("Due date reminders: {$reminded}, escalations to the GM: {$escalated}");
        return 0;
    }
}

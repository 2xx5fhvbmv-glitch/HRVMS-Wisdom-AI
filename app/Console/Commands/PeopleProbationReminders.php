<?php

namespace App\Console\Commands;

use App\Services\PeopleService;
use Illuminate\Console\Command;

class PeopleProbationReminders extends Command
{
    protected $signature = 'people:probation-reminders';

    protected $description = 'Probation review task + HR heads-up people.probation_reminder_days (default 15) before probation ends.';

    public function handle(): int
    {
        $this->info('Probation reminders raised: ' . PeopleService::sendProbationReminders());
        return 0;
    }
}

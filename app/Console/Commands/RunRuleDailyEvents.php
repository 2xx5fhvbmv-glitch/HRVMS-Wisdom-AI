<?php

namespace App\Console\Commands;

use App\Services\Policy\RuleEngine;
use Illuminate\Console\Command;

class RunRuleDailyEvents extends Command
{
    protected $signature = 'rules:daily-events';

    protected $description = 'Advanced Rules: fire "document expiring" and "attendance anomaly" events for resorts that have such rules.';

    public function handle(): int
    {
        $this->info('Rule events fired: ' . RuleEngine::daily());
        return 0;
    }
}

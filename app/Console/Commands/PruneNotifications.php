<?php

namespace App\Console\Commands;

use App\Models\ResortNotification;
use Illuminate\Console\Command;

/** Module 15 M5 (rule 9): read and hidden notifications older than 90 days are cleared; unread ones are kept. */
class PruneNotifications extends Command
{
    protected $signature = 'notifications:prune';

    protected $description = 'Delete read and hidden notifications older than 90 days (unread are kept).';

    public function handle(): int
    {
        $n = ResortNotification::whereIn('status', ['read', 'deleted'])
            ->where('updated_at', '<', now()->subDays(90))
            ->delete();
        $this->info("Notifications pruned: {$n}");
        return 0;
    }
}

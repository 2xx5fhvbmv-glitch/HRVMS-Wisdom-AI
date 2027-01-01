<?php

namespace App\Console\Commands;

use App\Services\Ai\DocumentSorter;
use Illuminate\Console\Command;

/** Wave C: bulk-sort uploads (ai-sort/…) are parked only until filed or discarded; anything older than 24h is deleted. */
class PurgeAiSortUploads extends Command
{
    protected $signature = 'files:purge-ai-sort {--hours=24}';
    protected $description = 'Delete parked document-sorting uploads older than 24 hours';

    public function handle(): int
    {
        $this->info('Deleted ' . DocumentSorter::purgeOlderThan(max(1, (int) $this->option('hours'))) . ' parked upload(s).');
        return self::SUCCESS;
    }
}

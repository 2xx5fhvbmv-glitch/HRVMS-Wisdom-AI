<?php

namespace App\Jobs;

use App\Services\Ai\AiComplete;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Wave C: runs one AiComplete::complete() off the page request (queued by AiComplete::queued) and stores the answer
 * under $cacheKey for 30 days; the page shows it on its next load. A failure stores nothing: the page keeps its
 * computed text and the ':queued' lock (15 min) bounds retries.
 */
class GenerateAiInsight implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;
    public $timeout = 120;

    public function __construct(public string $task, public int $resortId, public string $system, public string $user, public string $schemaHint, public string $cacheKey)
    {
    }

    public function handle(): void
    {
        $result = AiComplete::complete($this->task, $this->resortId, $this->system, $this->user, $this->schemaHint);
        if (is_array($result)) {
            Cache::put($this->cacheKey, $result, now()->addDays(30));
        }
    }
}

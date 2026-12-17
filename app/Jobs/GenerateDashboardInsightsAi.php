<?php

namespace App\Jobs;

use App\Helpers\Common;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Narrates one dashboard's insight cards via the Python AI service, off the page request (People AI §2).
 * Queued by Common::enrichDashboardInsights() on a cache miss; stores the AI cards under $cacheKey
 * (resort + sha256 of the payload) for 30 days, which the dashboard picks up on its next load.
 * A failure stores nothing: the dashboard keeps its computed text and a miss after the lock expires queues it again.
 */
class GenerateDashboardInsightsAi implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;
    public $timeout = 60;

    public function __construct(public int $resortId, public string $endpoint, public array $payload, public string $cacheKey)
    {
    }

    public function handle(): void
    {
        $started = microtime(true);
        $aiCards = null;
        try {
            $resp = Http::withHeaders(['X-Internal-Key' => (string) config('services.wisdom_ai.internal_key')])
                ->acceptJson()->connectTimeout(5)->timeout(45)
                ->post(rtrim((string) config('services.ai_service.url'), '/') . '/' . $this->endpoint, $this->payload);
            $aiCards = $resp->successful() ? $resp->json('cards') : null;
        } catch (\Throwable $e) {
            Log::warning("dashboard insights AI failed ({$this->endpoint}): " . $e->getMessage());
        }
        Common::recordAiServiceUsage($this->resortId, $this->endpoint, $started, is_array($aiCards));
        if (is_array($aiCards)) {
            Cache::put($this->cacheKey, $aiCards, now()->addDays(30));
        }
        // The ':queued' lock is left to expire (15 min), so a down AI service is retried at most that often.
    }
}

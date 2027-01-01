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
 * Wave C part 2a: the report "WAI Insights" (explain this report) call to the AI report service, off the request.
 * Queued by App\Services\Ai\ReportExplain::get() on a cache miss; stores the analysis under $cacheKey (resort +
 * report + sha256 of the exact payload: filters, dept-scoped rows, sensitive columns stripped) for a day.
 * A failure stores nothing: the report keeps its computed summary and the ':queued' lock (15 min) bounds retries.
 */
class GenerateReportInsightsAi implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;
    public $timeout = 120;

    public function __construct(public int $resortId, public string $json, public string $cacheKey)
    {
    }

    public function handle(): void
    {
        $started = microtime(true);
        $analysis = '';
        try {
            $resp = Http::withHeaders(['X-Internal-Key' => (string) config('services.wisdom_ai.internal_key')])
                ->acceptJson()->connectTimeout(5)->timeout(90)
                ->withBody($this->json, 'application/json')
                ->post((string) config('services.ai_report.url'));
            $analysis = $resp->successful() ? trim((string) ($resp->json('analysis') ?? '')) : '';
        } catch (\Throwable $e) {
            Log::warning('report insights AI failed: ' . $e->getMessage());
        }
        Common::recordAiServiceUsage($this->resortId ?: null, 'report_analysis', $started, $analysis !== '');
        if ($analysis !== '') {
            Cache::put($this->cacheKey, $analysis, now()->addDay());
        }
    }
}

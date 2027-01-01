<?php

namespace App\Jobs;

use App\Helpers\Common;
use App\Models\ManningResponse;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Per-position headcount + budget recommendations from the Python AI service (/budget_recommendations), stored on
 * the manning_responses row (ai_suggestions / _status / _at). Queued when the Compare Budget page opens with none
 * yet (People AI §2: no AI inside a page GET); the Regenerate button runs handle() directly and shows the result.
 */
class GenerateBudgetRecommendations implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;
    public $timeout = 120;

    public function __construct(public int $manningResponseId, public array $payload)
    {
    }

    /** @return array{recommendations: array, status: string, generated_at: mixed} */
    public function handle(): array
    {
        $mr = ManningResponse::find($this->manningResponseId);
        if (!$mr) { // budget deleted while the job waited in the queue
            return ['recommendations' => [], 'status' => 'failed', 'generated_at' => null];
        }
        // Stamp 'pending' so a concurrent view doesn't re-call the AI.
        $mr->ai_suggestions_status = 'pending';
        $mr->save();

        $started = microtime(true);
        $recs = null;
        $status = 'failed';
        try {
            // 90 s: a one-shot text-only LLM call (Hostinger-proxy guardrail as the visa AI calls).
            $resp = Http::withHeaders(['X-Internal-Key' => (string) config('services.wisdom_ai.internal_key')])
                ->acceptJson()->connectTimeout(10)->timeout(90)
                ->post(rtrim((string) config('services.ai_service.url'), '/') . '/budget_recommendations', $this->payload);
            $recs = $resp->json('recommendations');
            if (!is_array($recs)) {
                Log::warning('budget AI returned unparseable body: ' . substr((string) $resp->body(), 0, 500));
            }
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            $status = str_contains(strtolower($e->getMessage()), 'timed out') ? 'timeout' : 'failed';
            Log::warning('budget AI call failed: ' . $e->getMessage());
        }
        Common::recordAiServiceUsage((int) $mr->resort_id, 'budget_recommendations', $started, is_array($recs));

        if (is_array($recs)) {
            $mr->ai_suggestions = json_encode($recs);
            $status = 'ready';
        }
        $mr->ai_suggestions_status = $status;
        $mr->ai_suggestions_at     = now();
        $mr->save();

        return [
            'recommendations' => is_array($recs) ? $recs : (json_decode($mr->ai_suggestions, true) ?: []),
            'status'          => $status,
            'generated_at'    => $mr->ai_suggestions_at,
        ];
    }
}

<?php

namespace App\Services\Ai;

use App\Services\AiProcessingCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Wave C: one OpenRouter JSON call for the small applied-AI features (narratives, filter parsing, document reading).
 * complete(): cached per resort by sha256 of (task, prompts, file bytes) through AiProcessingCache, model from
 * AiModels::for($task), every call / cache hit recorded in ai_usage. Returns the decoded JSON object, or null when
 * AI is off, unreachable or answered with something that is not JSON. Never throws.
 *
 * queued(): for page GETs — returns a stored result or queues App\Jobs\GenerateAiInsight and returns null (show the
 * computed fallback). Results live in the cache under the resort + task + sha256 of the prompt, 30 days.
 */
class AiComplete
{
    /** @param array|null $file ['bytes' => string, 'mime' => 'application/pdf'|'image/jpeg'|…, 'name' => string] for vision reads */
    public static function complete(string $task, int $resortId, string $system, string $user, string $schemaHint = '', ?array $file = null): ?array
    {
        $key = (string) config('services.openrouter.key');
        if ($key === '') {
            return null;
        }
        $model = AiModels::for($task);
        $bytes = $task . "\n" . $system . "\n" . $user . "\n" . $schemaHint . "\n" . ($file ? hash('sha256', (string) $file['bytes']) : '');

        try {
            $result = AiProcessingCache::remember($resortId, 'ai.' . $task, $bytes, function () use ($task, $resortId, $system, $user, $schemaHint, $file, $model, $key) {
                return self::call($task, $resortId, $system, $user, $schemaHint, $file, $model, $key);
            }, $model, ['feature' => $task, 'provider' => 'openrouter']);
        } catch (\Throwable $e) {
            Log::warning("AiComplete {$task} failed: " . $e->getMessage());
            return null;
        }
        return is_array($result) && !isset($result['__error']) ? $result : null;
    }

    /** Stored result for this prompt, else queue the job (once per 15 min) and return null. */
    public static function queued(string $task, int $resortId, string $system, string $user, string $schemaHint = ''): ?array
    {
        $cacheKey = self::cacheKey($task, $resortId, $system, $user, $schemaHint);
        $hit = Cache::get($cacheKey);
        if (is_array($hit)) {
            return $hit;
        }
        if ((string) config('services.openrouter.key') !== '' && Cache::add($cacheKey . ':queued', 1, now()->addMinutes(15))) {
            try {
                \App\Jobs\GenerateAiInsight::dispatch($task, $resortId, $system, $user, $schemaHint, $cacheKey);
            } catch (\Throwable $e) {
                Log::warning("AiComplete::queued dispatch failed ({$task}): " . $e->getMessage());
            }
        }
        return null;
    }

    public static function cacheKey(string $task, int $resortId, string $system, string $user, string $schemaHint = ''): string
    {
        return "ai:{$task}:{$resortId}:" . hash('sha256', $system . "\n" . $user . "\n" . $schemaHint);
    }

    private static function call(string $task, int $resortId, string $system, string $user, string $schemaHint, ?array $file, string $model, string $key): array
    {
        $content = $user . ($schemaHint !== '' ? "\n\nReply with ONLY a JSON object of this shape, no prose, no code fences:\n" . $schemaHint : '');
        if ($file) {
            $mime = (string) ($file['mime'] ?? 'application/pdf');
            $dataUrl = 'data:' . $mime . ';base64,' . base64_encode((string) $file['bytes']);
            $content = [
                ['type' => 'text', 'text' => $content],
                str_starts_with($mime, 'image/')
                    ? ['type' => 'image_url', 'image_url' => ['url' => $dataUrl]]
                    : ['type' => 'file', 'file' => ['filename' => (string) ($file['name'] ?? 'document.pdf'), 'file_data' => $dataUrl]],
            ];
        }
        $started = microtime(true);
        $record = fn (array $extra) => AiUsage::record($extra + ['resort_id' => $resortId, 'feature' => $task, 'provider' => 'openrouter', 'model' => $model,
            'duration_ms' => (int) ((microtime(true) - $started) * 1000)]);
        try {
            $resp = Http::withToken($key)
                ->withHeaders(['HTTP-Referer' => (string) config('app.url'), 'X-Title' => 'HRVMS ' . $task])
                ->connectTimeout(5)->timeout($file ? 90 : 45)
                ->post(rtrim((string) config('services.openrouter.base_url', 'https://openrouter.ai/api/v1'), '/') . '/chat/completions', [
                    'model' => $model,
                    'temperature' => 0,
                    'max_tokens' => 800,
                    'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $content]],
                    'usage' => ['include' => true],
                ]);
        } catch (\Throwable $e) {
            $record(['status' => 'error']);
            return ['__error' => 'unreachable'];
        }
        $record(array_filter(AiUsage::fromOpenRouter((array) $resp->json()), fn ($v) => $v !== null) + ['status' => $resp->successful() ? 'ok' : 'error']);
        if (!$resp->successful()) {
            Log::warning("AiComplete {$task} HTTP " . $resp->status()); // no body: may echo the prompt / document
            return ['__error' => 'http'];
        }
        return self::parseJson((string) $resp->json('choices.0.message.content', '')) ?? ['__error' => 'unparseable'];
    }

    public static function parseJson(string $text): ?array
    {
        $text = trim(preg_replace(['/^```(?:json)?\s*/i', '/\s*```$/'], '', trim($text)));
        $decoded = json_decode($text, true);
        if (!is_array($decoded) && preg_match('/\{.*\}/s', $text, $m)) {
            $decoded = json_decode($m[0], true);
        }
        return is_array($decoded) ? $decoded : null;
    }
}

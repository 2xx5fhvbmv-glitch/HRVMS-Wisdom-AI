<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * F7: the same file is never sent to an AI extractor twice for the same resort and purpose.
 * Keyed by sha256 of the file bytes; purpose should name the extraction (e.g. 'visa.renewal.insurance') so two
 * different readings of one file don't collide. Only successful results are stored, encrypted (they hold passport /
 * visa data and the source files are stored encrypted too).
 *
 * $usage (optional) logs to ai_usage (App\Services\Ai\AiUsage): ['feature' => …, 'provider' => …, 'model' => …].
 * A cache hit is always logged (cache_hit, zero tokens). A real call is logged here only with 'record_call' => true —
 * for calls that can't report tokens themselves (the Python AI service); OpenRouter callers log their own call.
 */
class AiProcessingCache
{
    public static function remember(int $resortId, string $purpose, string $bytes, callable $fn, ?string $model = null, array $usage = []): mixed
    {
        $record = function (array $extra) use ($usage, $resortId, $model) {
            if ($usage) {
                \App\Services\Ai\AiUsage::record($extra + array_diff_key($usage, ['record_call' => 1]) + ['resort_id' => $resortId, 'model' => $model]);
            }
        };
        $call = function () use ($fn, $usage, $record) {
            $started = microtime(true);
            $result = $fn();
            if (!empty($usage['record_call'])) {
                $record(['duration_ms' => (int) ((microtime(true) - $started) * 1000), 'status' => self::isSuccess($result) ? 'ok' : 'error']);
            }
            return $result;
        };
        if ($bytes === '') {
            return $call(); // unreadable upload: every such file would share one key
        }
        $key = ['resort_id' => $resortId, 'sha256' => hash('sha256', $bytes), 'purpose' => $purpose];

        $cached = DB::table('ai_processing_cache')->where($key)->value('result');
        if ($cached !== null) {
            try {
                $hit = json_decode(Crypt::decryptString($cached), true);
                $record(['cache_hit' => true, 'status' => 'ok']);
                return $hit;
            } catch (\Throwable $e) {
                // unreadable (APP_KEY rotated): treat as a miss
            }
        }

        $result = $call();
        if (self::isSuccess($result)) {
            $now = now();
            DB::table('ai_processing_cache')->updateOrInsert($key, [
                'model' => $model, 'result' => Crypt::encryptString(json_encode($result)), 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        return $result;
    }

    /** Non-empty, and not one of the error shapes the extractors return. */
    private static function isSuccess(mixed $result): bool
    {
        if (empty($result)) {
            return false;
        }
        if (is_array($result)) {
            return !isset($result['__error'])
                && ($result['status'] ?? null) !== 'error'
                && ($result['success'] ?? true) !== false;
        }
        return true;
    }
}

<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * F7: the same file is never sent to an AI extractor twice for the same resort and purpose.
 * Keyed by sha256 of the file bytes; purpose should name the extraction (e.g. 'visa.renewal.insurance') so two
 * different readings of one file don't collide. Only successful results are stored, encrypted (they hold passport /
 * visa data and the source files are stored encrypted too).
 */
class AiProcessingCache
{
    public static function remember(int $resortId, string $purpose, string $bytes, callable $fn, ?string $model = null): mixed
    {
        if ($bytes === '') {
            return $fn(); // unreadable upload: every such file would share one key
        }
        $key = ['resort_id' => $resortId, 'sha256' => hash('sha256', $bytes), 'purpose' => $purpose];

        $cached = DB::table('ai_processing_cache')->where($key)->value('result');
        if ($cached !== null) {
            try {
                return json_decode(Crypt::decryptString($cached), true);
            } catch (\Throwable $e) {
                // unreadable (APP_KEY rotated): treat as a miss
            }
        }

        $result = $fn();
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

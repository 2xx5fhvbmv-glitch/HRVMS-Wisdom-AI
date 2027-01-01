<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * One ai_usage row per AI call (or AiProcessingCache hit), for the super-admin AI usage report.
 * Never throws: a failed usage write must not break the feature that made the call.
 */
class AiUsage
{
    public static function record(array $d): void
    {
        try {
            DB::table('ai_usage')->insert([
                'resort_id'         => isset($d['resort_id']) ? (int) $d['resort_id'] : null,
                'feature'           => mb_substr((string) $d['feature'], 0, 100),
                'provider'          => (string) ($d['provider'] ?? 'openrouter'),
                'model'             => $d['model'] ?? null,
                'prompt_tokens'     => (int) ($d['prompt_tokens'] ?? 0),
                'completion_tokens' => (int) ($d['completion_tokens'] ?? 0),
                'cached_tokens'     => (int) ($d['cached_tokens'] ?? 0),
                'cost_usd'          => isset($d['cost_usd']) ? (float) $d['cost_usd'] : null,
                'cache_hit'         => !empty($d['cache_hit']),
                'duration_ms'       => isset($d['duration_ms']) ? (int) $d['duration_ms'] : null,
                'status'            => ($d['status'] ?? 'ok') === 'ok' ? 'ok' : 'error',
                'user_id'           => array_key_exists('user_id', $d) ? $d['user_id'] : Auth::guard('resort-admin')->id(),
                'created_at'        => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('AiUsage::record failed', ['feature' => $d['feature'] ?? null, 'error' => $e->getMessage()]);
        }
    }

    /** model / token / cost fields of an OpenRouter chat-completions response (send "usage": {"include": true} to get cost). */
    public static function fromOpenRouter(array $json): array
    {
        return [
            'model'             => $json['model'] ?? null,
            'prompt_tokens'     => (int) ($json['usage']['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($json['usage']['completion_tokens'] ?? 0),
            'cached_tokens'     => (int) ($json['usage']['prompt_tokens_details']['cached_tokens'] ?? 0),
            'cost_usd'          => isset($json['usage']['cost']) ? (float) $json['usage']['cost'] : null,
        ];
    }
}

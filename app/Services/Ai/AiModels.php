<?php

namespace App\Services\Ai;

/**
 * Model per task tier (config services.openrouter.tiers / tasks). Unknown task → 'standard'.
 * 'standard' and 'vision' read the long-standing keys (model / vision_model) so a runtime config override of
 * those still applies; 'fast' falls back to the standard model until OPENROUTER_MODEL_FAST is set.
 */
class AiModels
{
    public static function for(string $task): string
    {
        $tier = config('services.openrouter.tasks', [])[$task] ?? 'standard'; // not tasks.$task: task names contain dots
        $model = match ($tier) {
            'standard' => null,
            'vision'   => config('services.openrouter.vision_model'),
            default    => config("services.openrouter.tiers.$tier"),
        };
        return (string) ($model ?: config('services.openrouter.model'));
    }
}

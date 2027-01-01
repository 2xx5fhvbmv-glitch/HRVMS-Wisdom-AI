<?php

namespace App\Services\Ai;

/**
 * Wave C part 2a: AI phrasing of numbers the app already computed (payroll commentary, workforce health).
 * The caller computes the facts and a plain fallback sentence; AI only rewrites them. Runs through
 * AiComplete::queued (no AI in the request: a miss queues the job and the fallback is shown), so it is cached per
 * resort by sha256 of the facts and recorded in ai_usage. An AI answer quoting any number that is not in the facts
 * is thrown away (fallback shown instead): AI never invents numbers.
 */
class AiNarrative
{
    /** @return array{text:string, bullets:array, ai:bool} */
    public static function narrate(string $task, int $resortId, string $instruction, array $facts, string $fallback, array $fallbackBullets = []): array
    {
        $out = ['text' => $fallback, 'bullets' => $fallbackBullets, 'ai' => false];
        if ($resortId <= 0) {
            return $out;
        }
        $factsJson = json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $system = 'You are an HR analyst for an organization in the Maldives. ' . $instruction
            . ' Use ONLY the numbers in the facts, copied exactly; never calculate, estimate or add a number that is not in the facts.'
            . ' Plain English, no jargon, no markdown.';
        $ai = AiComplete::queued($task, $resortId, $system, "Facts:\n" . $factsJson, '{"summary": "2-4 sentences", "bullets": ["3-5 short bullets"]}');
        if (!is_array($ai)) {
            return $out;
        }
        $summary = trim((string) ($ai['summary'] ?? ''));
        $bullets = array_values(array_filter(array_map(fn ($b) => trim((string) $b), (array) ($ai['bullets'] ?? [])), fn ($b) => $b !== ''));
        $bullets = array_slice($bullets, 0, 5);
        $sources = $factsJson . ' ' . $fallback . ' ' . implode(' ', $fallbackBullets);
        if ($summary === '' || !self::grounded($summary . ' ' . implode(' ', $bullets), $sources)) {
            return $out;
        }
        return ['text' => $summary, 'bullets' => $bullets ?: $fallbackBullets, 'ai' => true];
    }

    /** Every number in $text also appears in $sources (commas, trailing zeros and a leading +/- ignored). */
    public static function grounded(string $text, string $sources): bool
    {
        $allowed = array_flip(self::numbers($sources));
        foreach (self::numbers($text) as $n) {
            if (!isset($allowed[$n])) {
                return false;
            }
        }
        return true;
    }

    private static function numbers(string $s): array
    {
        preg_match_all('/\d[\d,]*(?:\.\d+)?/', $s, $m);
        return array_map(function ($n) {
            $n = str_replace(',', '', $n);
            return str_contains($n, '.') ? rtrim(rtrim($n, '0'), '.') : (ltrim($n, '0') ?: '0');
        }, $m[0]);
    }
}

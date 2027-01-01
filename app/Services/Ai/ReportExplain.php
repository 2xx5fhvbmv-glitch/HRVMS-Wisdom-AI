<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Wave C part 2a: "Explain this report" for every saved and predefined report (ReportController::aiAnalysisText,
 * PredefinedReportActions::computeAiInsightsText). The stored AI analysis when there is one; otherwise queue
 * App\Jobs\GenerateReportInsightsAi (once per 15 min per payload) and return a computed plain-English summary,
 * so neither the Insights button nor an export ever waits on the AI service.
 */
class ReportExplain
{
    /** Stored analysis for $cacheKey, else null after queueing the job (when the AI report service is configured). */
    public static function get(int $resortId, string $json, string $cacheKey): ?string
    {
        $hit = (string) Cache::get($cacheKey, '');
        if ($hit !== '') {
            return $hit;
        }
        if (config('services.ai_report.url') && Cache::add($cacheKey . ':queued', 1, now()->addMinutes(15))) {
            try {
                \App\Jobs\GenerateReportInsightsAi::dispatch($resortId, $json, $cacheKey);
            } catch (\Throwable $e) {
                Log::warning('report insights dispatch failed: ' . $e->getMessage());
            }
        }
        return null;
    }

    /** Markdown summary computed from the rows: row count and totals of the numeric columns. */
    public static function fallback(string $name, array $columns, array $rows, bool $pending): string
    {
        $first = $columns[0] ?? null;
        $rows = array_values(array_filter($rows, fn ($r) => !(is_array($r) && $first !== null && ($r[$first] ?? null) === 'Total')));
        if (!$rows) {
            return '';
        }
        $lines = ['**' . $name . '**: ' . count($rows) . ' row' . (count($rows) == 1 ? '' : 's') . '.'];
        foreach (array_slice($columns, 1) as $col) {
            $sum = 0.0; $seen = 0; $dec = false; $sym = '';
            foreach ($rows as $r) {
                $t = trim((string) (is_array($r) ? ($r[$col] ?? '') : ''));
                if ($t === '') continue;
                if (str_contains($t, '%')) { $seen = 0; break; }
                if (preg_match('/^(\$|MVR\s*|USD\s*)?(-?[\d,]+(?:\.\d+)?)$/i', $t, $m)) {
                    $sym = $sym ?: (string) $m[1];
                    $sum += (float) str_replace(',', '', $m[2]);
                    $dec = $dec || str_contains($m[2], '.');
                    $seen++;
                } else { $seen = 0; break; } // a text column
            }
            if ($seen > 0) {
                $lines[] = '- ' . $col . ': total ' . $sym . number_format($sum, $dec ? 2 : 0);
            }
            if (count($lines) >= 7) break;
        }
        if ($pending && config('services.ai_report.url')) {
            $lines[] = '';
            $lines[] = '_The WAI explanation is being prepared. Click WAI Insights again in a minute._';
        }
        return implode("\n", $lines);
    }
}

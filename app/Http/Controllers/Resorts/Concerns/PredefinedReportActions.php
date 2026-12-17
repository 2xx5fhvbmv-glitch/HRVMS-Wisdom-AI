<?php

namespace App\Http\Controllers\Resorts\Concerns;

use App\Exports\ReportExport;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Shared Export (CSV / Excel / PDF) + WAI Insights for the predefined report
 * controllers (Workforce Planning, Payroll). These reports are computed on the
 * fly (no saved ResortReports row), so this works purely off a name + the
 * { columns, rows } the report produced — mirroring ReportController's saved-report
 * export/insight behaviour without the DB-cached AiInsights.
 *
 * Requires the using class to expose $this->resort (the resort-admin user).
 */
trait PredefinedReportActions
{
    /**
     * Build a CSV / Excel / PDF download from computed report data.
     * $pdfView: extra PDF view data, e.g. ['layout' => 'expat_register'] for a report with its own document layout.
     */
    protected function exportComputedReport(string $name, ?string $description, array $columns, array $rows, string $format, array $pdfView = [])
    {
        $insights = $this->computeAiInsightsText($name, $description, $columns, $rows);

        switch ($format) {
            case 'pdf':
                $pdf = Pdf::loadView('resorts.reports.pdf', [
                    'report'       => (object) ['name' => $name],
                    'data'         => $rows,
                    'columns'      => $columns,
                    'insightsHtml' => $insights !== '' ? $this->markdownToHtmlSimple($insights) : '',
                ] + $pdfView);
                return $pdf->download($name . '.pdf');

            case 'excel':
                return Excel::download(new ReportExport($rows, $columns, $this->markdownToLinesSimple($insights)), $name . '.xlsx');

            case 'csv':
                $export = new ReportExport($rows, $columns, $this->markdownToLinesSimple($insights));
                $export->prefixFormulas = true; // R11-D2: Excel evaluates raw CSV text
                return Excel::download($export, $name . '.csv');

            default:
                abort(400, 'Unsupported export format');
        }
    }

    /**
     * Call the WAI report-analysis service for computed data and return the
     * markdown analysis. Degrades to '' if the service is unset/unreachable so
     * callers never break.
     */
    protected function computeAiInsightsText(string $name, ?string $description, array $columns, array $rows): string
    {
        // R-04: env() at call time returns null once config:cache runs in
        // prod (same class as S2-07); config('services.ai_report.url') is
        // cached at boot instead.
        $url = config('services.ai_report.url');
        if (!$url || empty($rows)) {
            return '';
        }

        // R-04 item 3: never forward bank/passport numbers or (for a
        // below-HR-level viewer) raw salary figures to the external AI
        // service, regardless of what the viewer is entitled to see on
        // screen.
        [$columns, $rows] = \App\Helpers\Common::stripSensitiveReportColumnsForAi($columns, $rows, $this->resort ?? null);

        $reportInfo = [
            'name'        => $name,
            'resort_id'   => optional($this->resort)->resort_id,
            'description' => $description,
            'created_at'  => now()->format('d/m/Y'),
        ];
        $formatted = [];
        foreach ($rows as $row) {
            $row['report'] = $reportInfo;
            $formatted[]   = $row;
        }
        $payload = ['resort_data' => ['additionalProp1' => ['columns' => $columns, 'data' => $formatted]]];
        $json    = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // Cache like ReportController::aiAnalysisText(). The payload already
        // carries resort, report name, the filtered + department-scoped rows
        // and the viewer's sensitive-column strip, so hashing it gives each
        // distinct (report, filters, scope) its own entry.
        $cacheKey = 'report_ai_insight:predefined:' . (int) optional($this->resort)->resort_id . ':' . hash('sha256', $json);
        $cached   = (string) \Cache::get($cacheKey, '');
        if ($cached !== '') {
            return $cached;
        }

        $aiStarted = microtime(true);
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $json,
            CURLOPT_TIMEOUT        => 90,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Accept: application/json',
                'Content-Length: ' . strlen($json),
                // The Wisdom AI service has no auth of its own beyond this
                // shared-secret header (config/services.php 'wisdom_ai').
                'X-Internal-Key: ' . config('services.wisdom_ai.internal_key'),
            ],
        ]);
        $response = curl_exec($curl);
        $err      = curl_error($curl);
        curl_close($curl);
        $decoded  = $err ? null : json_decode($response, true);
        \App\Helpers\Common::recordAiServiceUsage((int) optional($this->resort)->resort_id ?: null, 'report_analysis', $aiStarted, is_array($decoded) && !empty($decoded['analysis']));
        if ($err) {
            return '';
        }

        $analysis = $this->sanitizeInsights(is_array($decoded) ? (string) ($decoded['analysis'] ?? '') : '');
        if ($analysis !== '') {
            \Cache::put($cacheKey, $analysis, now()->addDay());
        }
        return $analysis;
    }

    /**
     * Clean the AI analysis before it reaches the user. The upstream service
     * narrates its input as "JSON data" / "the provided JSON" — an internal
     * representation that should never surface on the client. Replace those
     * with plain-English "report data" wording without altering the analysis.
     */
    protected function sanitizeInsights(string $md): string
    {
        if (trim($md) === '') {
            return '';
        }
        $md = preg_replace([
            '/\b(the\s+)?(provided|given|supplied|following|above)\s+JSON\s+data\b/i',
            '/\bJSON\s+(data|object|array|structure|format|file|payload|response|input)\b/i',
            '/\bJSON\b/i',
        ], [
            'the report data',
            'report data',
            'data',
        ], $md);

        return trim($md);
    }

    /**
     * Append a "Total" footer row summing the numeric columns. Skipped when there
     * are fewer than 2 data rows (single-row summaries are already totals) or when
     * no column is numeric. Percentage and text columns are left blank in the total.
     */
    protected function appendTotalsRow(array $columns, array $rows): array
    {
        if (count($rows) < 2) {
            return $rows;
        }

        // A report that already supplies its own trailing "Total" row (e.g. to show
        // a 100% share) keeps it — don't append a second totals row.
        $firstCol = $columns[0] ?? null;
        $last = end($rows);
        if ($firstCol !== null && is_array($last) && (($last[$firstCol] ?? null) === 'Total')) {
            return $rows;
        }

        // Parse a cell into [isNumeric, value, hasDecimal, currencySymbol]. Accepts a
        // leading currency indicator ($ / MVR / Rf) so currency-formatted columns
        // still total (and the total keeps the same currency prefix).
        $parse = function ($v) {
            $t = trim((string) $v);
            $sym = '';
            if (stripos($t, 'MVR') === 0)      { $sym = 'MVR '; $t = trim(substr($t, 3)); }
            elseif (stripos($t, 'Rf') === 0)   { $sym = 'MVR '; $t = trim(substr($t, 2)); }
            elseif ($t !== '' && $t[0] === '$') { $sym = '$'; $t = trim(substr($t, 1)); }
            if (preg_match('/^-?[\d,]+(\.\d+)?$/', $t)) {
                return [true, (float) str_replace(',', '', $t), strpos($t, '.') !== false, $sym];
            }
            return [false, 0.0, false, ''];
        };
        $total = [];
        $anyNumeric = false;

        foreach ($columns as $i => $col) {
            if ($i === 0) { $total[$col] = 'Total'; continue; }

            $values = array_map(fn($r) => (string) ($r[$col] ?? ''), $rows);
            // Percentage columns can't be summed meaningfully.
            if (count(array_filter($values, fn($v) => strpos($v, '%') !== false))) {
                $total[$col] = '';
                continue;
            }
            $parsed = array_values(array_filter(array_map($parse, $values), fn($p) => $p[0]));
            if (!count($parsed)) {
                $total[$col] = '';
                continue;
            }
            $anyNumeric = true;
            $hasDecimal = (bool) count(array_filter($parsed, fn($p) => $p[2]));
            $sym = '';
            foreach ($parsed as $p) { if ($p[3] !== '') { $sym = $p[3]; break; } }
            $sum = array_sum(array_map(fn($p) => $p[1], $parsed));
            $total[$col] = $sym . ($hasDecimal ? number_format($sum, 2) : number_format($sum));
        }

        if (!$anyNumeric) {
            return $rows; // nothing to total (all text columns)
        }

        $rows[] = $total;
        return $rows;
    }

    /** Minimal Markdown -> HTML for the PDF insights block (#headings, **bold**, - lists). */
    protected function markdownToHtmlSimple(string $md): string
    {
        $lines  = preg_split('/\r\n|\r|\n/', $md);
        $html   = '';
        $inList = false;
        $inline = fn($t) => preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', e($t));

        foreach ($lines as $line) {
            $t = rtrim($line);
            if (preg_match('/^\s*[-*]\s+(.*)/', $t, $m)) {
                if (!$inList) { $html .= '<ul>'; $inList = true; }
                $html .= '<li>' . $inline($m[1]) . '</li>';
                continue;
            }
            if ($inList) { $html .= '</ul>'; $inList = false; }
            if (preg_match('/^(#{1,4})\s+(.*)/', $t, $m)) {
                $lvl = strlen($m[1]);
                $html .= "<h{$lvl}>" . $inline($m[2]) . "</h{$lvl}>";
                continue;
            }
            if (trim($t) === '') continue;
            $html .= '<p>' . $inline($t) . '</p>';
        }
        if ($inList) { $html .= '</ul>'; }
        return $html;
    }

    /** Markdown -> plain lines for the spreadsheet insights sheet. */
    protected function markdownToLinesSimple(string $md): array
    {
        if ($md === '') return [];
        return array_values(array_filter(
            array_map(fn($l) => trim(preg_replace('/[#*]/', '', $l)), preg_split('/\r\n|\r|\n/', $md)),
            fn($l) => $l !== ''
        ));
    }
}

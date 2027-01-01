<?php

namespace App\Services\Ai;

/**
 * Wave C part 2a: resignation / relieving letter drafting. The caller merges the resort's experience template (or
 * DEFAULT_TEMPLATE) with the employee's facts first; AI (people.exit_letter, cached per resort by sha256 of the merged
 * letter through AiComplete) only polishes the wording. The AI version is used only when it still contains every
 * fact verbatim and adds no number of its own; otherwise HR gets the merged letter. HR edits either before sending.
 */
class ExitLetterDraft
{
    public const DEFAULT_TEMPLATE = '<p>{{issue_date}}</p>'
        . '<p><strong>To Whom It May Concern</strong></p>'
        . '<p>This is to certify that <strong>{{employee_name}}</strong> (Employee Code {{employee_code}}) was employed with {{resort_name}} as {{position_title}} in the {{department_name}} department from {{joining_date}} to {{last_working_day}} ({{duration_of_service}}).</p>'
        . '<p>Their resignation has been accepted and they are relieved of their duties with effect from the close of business on {{last_working_day}}.</p>'
        . '<p>We thank them for their service and wish them every success in the future.</p>';

    /** @param array $facts strings that must survive the rewrite (name, code, dates…) @return array{html:string, ai:bool} */
    public static function polish(int $resortId, string $mergedHtml, array $facts): array
    {
        $out = ['html' => $mergedHtml, 'ai' => false];
        $ai = AiComplete::complete('people.exit_letter', $resortId,
            'You polish HR letters for an organization in the Maldives. Improve the wording of the letter so it reads as a formal, warm relieving / experience letter. '
            . 'Keep every name, code, title, department and date exactly as written; do not add any fact, number or date that is not in the letter; keep it short. '
            . 'Return simple HTML using only <p>, <strong>, <em>, <br>, <ul>, <li>.',
            "Letter:\n" . $mergedHtml, '{"html": "<p>…</p>"}');
        $html = trim((string) ($ai['html'] ?? ''));
        if ($html === '') {
            return $out;
        }
        $text = html_entity_decode(strip_tags($html));
        foreach ($facts as $f) {
            $f = trim((string) $f);
            if ($f !== '' && $f !== '—' && mb_stripos($text, $f) === false) {
                return $out;
            }
        }
        if (!AiNarrative::grounded($text, html_entity_decode(strip_tags($mergedHtml)))) {
            return $out;
        }
        return ['html' => $html, 'ai' => true];
    }
}

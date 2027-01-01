<?php

namespace App\Services\Support;

use App\Services\Ai\AiComplete;
use Illuminate\Support\Facades\DB;

/**
 * Wave C 2b — support AI, used by HR tickets (hr_tickets) and platform support tickets (support).
 *
 * Triage: keyword rules decide first (category, priority, group); only when no rule matches does AI suggest them
 * (AiComplete, task support.triage, fast tier, cached by sha256 of the prompt, ai_usage recorded). The result is a
 * suggestion stored in `triage` — HR can override; nothing is closed or reassigned automatically. Always queued.
 *
 * Handoff summary: when a person opted in to sharing their Wisdom chat (or any AI chat — handoffSummary() takes a
 * plain transcript so the onboarding concierge can reuse it), a short summary (question, what AI answered, what is
 * still open) is attached to the ticket. A computed summary is stored at once; the queued AI one replaces it.
 */
class TicketAi
{
    public const PRIORITIES = ['low', 'normal', 'high', 'urgent'];

    /** Where each ticket kind may be routed. */
    public const GROUPS = [
        'hr_tickets' => ['HR Operations', 'Payroll', 'Accommodation', 'Visa & Immigration', 'Benefits'],
        'support'    => ['Technical', 'Account & Access', 'Data & Reports', 'Billing', 'Feature request'],
    ];

    /** keyword regex => [category hint, priority, group] per ticket kind; first match wins. */
    private const RULES = [
        'hr_tickets' => [
            '/\b(salary|payslip|pay ?slip|overtime|deduction|pension|ewt|service charge)\b/i' => ['Payroll', 'normal', 'Payroll'],
            '/\b(visa|work permit|passport|quota|immigration)\b/i' => ['Documents', 'high', 'Visa & Immigration'],
            '/\b(room|bed|accommodation|roommate|housing|ac|air ?con)\b/i' => ['Accommodation', 'normal', 'Accommodation'],
            '/\b(leave|annual leave|sick|holiday|day off)\b/i' => ['Leave', 'normal', 'HR Operations'],
            '/\b(insurance|medical|benefit|allowance)\b/i' => ['Benefits', 'normal', 'Benefits'],
            '/\b(harass|abuse|unsafe|threat|assault)\b/i' => ['Other', 'urgent', 'HR Operations'],
        ],
        'support' => [
            '/\b(login|log in|password|otp|locked|2fa|access denied|403)\b/i' => [null, 'high', 'Account & Access'],
            '/\b(error|500|crash|not loading|bug|broken|blank page)\b/i' => [null, 'high', 'Technical'],
            '/\b(report|export|excel|pdf|csv|data)\b/i' => [null, 'normal', 'Data & Reports'],
            '/\b(invoice|billing|payment|subscription)\b/i' => [null, 'normal', 'Billing'],
            '/\b(feature|suggest|would like|request)\b/i' => [null, 'low', 'Feature request'],
        ],
    ];

    /** Rules only. @return array|null */
    public static function ruleTriage(string $kind, string $text): ?array
    {
        foreach (self::RULES[$kind] ?? [] as $re => [$category, $priority, $group]) {
            if (preg_match($re, $text, $m)) {
                return ['category' => $category, 'priority' => $priority, 'group' => $group, 'source' => 'rule', 'reason' => 'Matched "' . mb_strtolower($m[0]) . '"'];
            }
        }
        return null;
    }

    /** Run triage for one ticket and store the suggestion (the queued job calls this). */
    public static function triage(string $kind, int $id): ?array
    {
        $ticket = DB::table($kind)->find($id);
        if (!$ticket) {
            return null;
        }
        $categories = self::categories($kind);
        $text = trim($ticket->subject . "\n" . $ticket->description);
        $suggestion = self::ruleTriage($kind, $text);
        if (!$suggestion) {
            $ai = AiComplete::complete('support.triage', (int) $ticket->resort_id,
                'You triage an employee support ticket. Pick the best category, priority and group ONLY from the allowed lists. Never invent values.',
                "Allowed categories: " . implode(', ', $categories) . "\nAllowed priorities: " . implode(', ', self::PRIORITIES)
                    . "\nAllowed groups: " . implode(', ', self::GROUPS[$kind]) . "\n\nTicket:\n" . mb_substr($text, 0, 4000),
                '{"category": "one allowed category", "priority": "one allowed priority", "group": "one allowed group", "reason": "one short sentence"}');
            if (is_array($ai)) {
                $suggestion = [
                    'category' => in_array($ai['category'] ?? null, $categories, true) ? $ai['category'] : null,
                    'priority' => in_array($ai['priority'] ?? null, self::PRIORITIES, true) ? $ai['priority'] : 'normal',
                    'group' => in_array($ai['group'] ?? null, self::GROUPS[$kind], true) ? $ai['group'] : null,
                    'source' => 'ai', 'reason' => mb_substr(trim((string) ($ai['reason'] ?? '')), 0, 200),
                ];
            }
        }
        $suggestion ??= ['category' => null, 'priority' => 'normal', 'group' => null, 'source' => 'none', 'reason' => 'No rule matched and AI was unavailable.'];
        $suggestion['at'] = now()->toDateTimeString();
        DB::table($kind)->where('id', $id)->update(['triage' => json_encode($suggestion)]);
        return $suggestion;
    }

    /** Computed summary from the transcript ("User:" / "Wisdom AI:" lines) — the fallback and what AI is checked against. */
    public static function computedSummary(string $transcript): array
    {
        $user = $ai = [];
        foreach (preg_split('/\R/', $transcript) as $line) {
            if (preg_match('/^User:\s*(.+)$/', $line, $m)) {
                $user[] = trim($m[1]);
            } elseif (preg_match('/^[^:]{2,30}AI:\s*(.+)$/', $line, $m)) {
                $ai[] = trim($m[1]);
            }
        }
        $cut = fn ($s) => mb_strlen($s) > 300 ? mb_substr($s, 0, 297) . '…' : $s;
        return [
            'question' => $cut($user[0] ?? ''),
            'answered' => $cut(end($ai) ?: ''),
            'unresolved' => $cut(count($user) > 1 ? end($user) : ($user[0] ?? '')),
            'ai' => false,
        ];
    }

    /**
     * Reusable: summary of an AI chat transcript for a human. AI (support.handoff_summary) when available — cached
     * per resort by sha256 of the transcript (AiComplete) — else the computed one. Never throws.
     */
    public static function handoffSummary(int $resortId, string $transcript): array
    {
        $computed = self::computedSummary($transcript);
        if (trim($transcript) === '') {
            return $computed;
        }
        $ai = AiComplete::complete('support.handoff_summary', $resortId,
            'You hand an AI chat over to a human HR / support agent. Summarise it in plain English: what the person asked, what the AI already answered, and what is still unresolved. Short, factual, no advice of your own.',
            "Transcript:\n" . mb_substr($transcript, -12000),
            '{"question": "1 sentence", "answered": "1-2 sentences", "unresolved": "1 sentence, or \"Nothing\""}');
        if (!is_array($ai) || trim((string) ($ai['question'] ?? '')) === '') {
            return $computed;
        }
        return [
            'question' => mb_substr(trim((string) $ai['question']), 0, 400),
            'answered' => mb_substr(trim((string) ($ai['answered'] ?? '')), 0, 600),
            'unresolved' => mb_substr(trim((string) ($ai['unresolved'] ?? '')), 0, 400),
            'ai' => true,
        ];
    }

    /** Store the computed summary now and queue the AI one. $kind = hr_tickets | support; the transcript column is ai_transcript. */
    public static function attachHandoff(string $kind, int $id): void
    {
        $ticket = DB::table($kind)->find($id);
        if (!$ticket || trim((string) $ticket->ai_transcript) === '') {
            return;
        }
        DB::table($kind)->where('id', $id)->update(['ai_handoff_summary' => json_encode(self::computedSummary($ticket->ai_transcript))]);
        try {
            \App\Jobs\TicketAiJob::dispatch($kind, $id, 'handoff');
        } catch (\Throwable $e) {   // the ticket is already saved; never fail its creation over the summary
            \Log::warning("Ticket handoff dispatch failed ({$kind} #{$id}): " . $e->getMessage());
        }
    }

    public static function queueTriage(string $kind, int $id): void
    {
        try {
            \App\Jobs\TicketAiJob::dispatch($kind, $id, 'triage');
        } catch (\Throwable $e) {
            \Log::warning("Ticket triage dispatch failed ({$kind} #{$id}): " . $e->getMessage());
        }
    }

    /** Wisdom chat of this session as a transcript (same shape as the platform support ticket's). */
    public static function wisdomTranscript($employee, string $resortName): ?string
    {
        $history = session(\App\Http\Controllers\Resorts\WisdomChatController::SESSION_KEY, []);
        if (empty($history)) {
            return null;
        }
        $lines = ['Role: ' . (optional($employee->position)->position_title ?: '-'), 'Resort: ' . $resortName, ''];
        foreach ($history as $turn) {
            $lines[] = (($turn['role'] ?? '') === 'assistant' ? 'Wisdom AI: ' : 'User: ') . trim((string) ($turn['content'] ?? ''));
        }
        return mb_substr(implode("\n", $lines), 0, 60000);
    }

    private static function categories(string $kind): array
    {
        return $kind === 'hr_tickets' ? HrTickets::CATEGORIES : DB::table('support_categories')->where('status', 'active')->pluck('name')->all();
    }
}

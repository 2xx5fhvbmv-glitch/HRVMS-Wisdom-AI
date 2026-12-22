<?php

namespace App\Services\Visa;

use App\Helpers\Common;
use App\Services\Ai\AiComplete;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Wave C applied AI for the Visa module. Deterministic data first; the AI only phrases a summary, maps free text onto
 * a whitelisted filter, or reads a receipt. Nothing here writes data on the AI's say-so: the receipt match is a
 * proposal HR confirms (AppliedAiController::receiptConfirm).
 */
class VisaAi
{
    /** Documents the Xpat employees list shows a due date for (filter key => column label). */
    public const FILTER_DOCS = ['work_permit' => 'Work Permit', 'insurance' => 'Insurance', 'medical' => 'Medical', 'quota_slot' => 'Slot payment'];

    // ---- 1. Forecast narrative -------------------------------------------------------------------------------

    /** ['text' => string, 'ai' => bool]: the AI summary when the queued job has stored one, else a computed sentence. */
    public static function forecastNarrative(int $resortId, array $cashFlow): array
    {
        $fallback = self::forecastFallback($cashFlow);
        if (!Common::moduleEnabled($resortId, 'visa')) {
            return ['text' => $fallback, 'ai' => false];
        }
        $facts = ['currency' => $cashFlow['currency'] ?? 'MVR', 'overdue' => $cashFlow['overdue'] ?? []];
        foreach ($cashFlow['windows'] ?? [] as $days => $w) {
            $facts['next_' . $days . '_days'] = ['total' => $w['total'], 'by_type' => array_map(fn ($t) => ['label' => $t['label'], 'amount' => $t['amount'], 'count' => $t['count']], $w['by_type'])];
        }
        $ai = AiComplete::queued('visa.forecast_narrative', $resortId,
            'You summarise an organization\'s visa cash-flow forecast for HR in plain English. Use only the numbers given. 2-3 short sentences, amounts in MVR, no advice beyond what the numbers show.',
            json_encode($facts), '{"summary": "2-3 sentences"}');
        $text = is_string($ai['summary'] ?? null) ? trim(strip_tags($ai['summary'])) : '';
        return $text !== '' ? ['text' => mb_substr($text, 0, 600), 'ai' => true] : ['text' => $fallback, 'ai' => false];
    }

    public static function forecastFallback(array $cashFlow): string
    {
        $w = $cashFlow['windows'] ?? [];
        if (!$w) {
            return '';
        }
        $first = reset($w);
        $firstDays = array_key_first($w);
        $top = collect($first['by_type'])->sortByDesc('amount')->first();
        $last = end($w);
        $text = "Next {$firstDays} days: " . Common::formatMvr($first['total'], 0)
            . ($top && $top['amount'] > 0 ? " (largest: {$top['label']}, " . Common::formatMvr($top['amount'], 0) . ')' : '')
            . '. Next ' . array_key_last($w) . ' days: ' . Common::formatMvr($last['total'], 0) . '.';
        if (!empty($cashFlow['overdue']['count'])) {
            $text .= " {$cashFlow['overdue']['count']} item(s) are already overdue.";
        }
        return $text;
    }

    // ---- 2. Plain-English filter on the Xpat employees list ----------------------------------------------

    /** Turn free text into a validated filter (see validateFilter). ['filter' => array, 'chips' => string[]] or null. */
    public static function parseXpatFilter(int $resortId, string $text): ?array
    {
        $text = trim(mb_substr($text, 0, 300));
        if ($text === '' || !Common::moduleEnabled($resortId, 'visa')) {
            return null;
        }
        $vocab = self::filterVocabulary($resortId);
        $ai = AiComplete::complete('visa.xpat_filter', $resortId,
            'You turn an HR user\'s request into a filter for a list of expatriate employees. Use ONLY the allowed values given. '
            . 'Leave out anything the request does not ask for. Never invent values. Nationalities and departments must be copied exactly from the lists.',
            "Allowed nationalities: " . json_encode($vocab['nationalities']) . "\nAllowed departments: " . json_encode(array_values($vocab['departments']))
            . "\nAllowed documents: " . json_encode(array_keys(self::FILTER_DOCS)) . "\nRequest: " . $text,
            '{"nationality": ["..."], "department": ["..."], "document": "work_permit|insurance|medical|quota_slot", "within_days": 60, "overdue": false}');
        if (!$ai) {
            return null;
        }
        // Department names -> ids before validation (the AI only ever sees names).
        $byName = array_change_key_case(array_flip($vocab['departments']), CASE_LOWER);
        $ai['department_ids'] = array_values(array_filter(array_map(fn ($n) => $byName[mb_strtolower(trim((string) $n))] ?? null, (array) ($ai['department'] ?? []))));
        $filter = self::validateFilter($resortId, $ai);
        return $filter ? ['filter' => $filter, 'chips' => self::chips($resortId, $filter)] : null;
    }

    /** Keep only whitelisted keys with values that exist for this resort. Used for the AI output AND for every list request. */
    public static function validateFilter(int $resortId, $raw): array
    {
        $raw = is_string($raw) ? (json_decode($raw, true) ?: []) : (array) $raw;
        $vocab = self::filterVocabulary($resortId);
        $out = [];
        $nat = array_change_key_case(array_combine($vocab['nationalities'], $vocab['nationalities']) ?: [], CASE_LOWER);
        $nationalities = array_values(array_unique(array_filter(array_map(fn ($n) => is_string($n) ? ($nat[mb_strtolower(trim($n))] ?? null) : null, (array) ($raw['nationality'] ?? [])))));
        if ($nationalities) {
            $out['nationality'] = $nationalities;
        }
        $deptIds = array_values(array_unique(array_filter(array_map('intval', (array) ($raw['department_ids'] ?? [])), fn ($id) => isset($vocab['departments'][$id]))));
        if ($deptIds) {
            $out['department_ids'] = $deptIds;
        }
        $doc = $raw['document'] ?? null;
        if (is_string($doc) && isset(self::FILTER_DOCS[$doc])) {
            $days = (int) ($raw['within_days'] ?? 0);
            $overdue = filter_var($raw['overdue'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($days >= 1 && $days <= 730) {
                $out['document'] = $doc;
                $out['within_days'] = $days;
            } elseif ($overdue) {
                $out['document'] = $doc;
            }
            if (isset($out['document']) && $overdue) {
                $out['overdue'] = true;
            }
        }
        return $out;
    }

    public static function chips(int $resortId, array $filter): array
    {
        $depts = self::filterVocabulary($resortId)['departments'];
        $chips = [];
        if (!empty($filter['nationality'])) {
            $chips[] = 'Nationality: ' . implode(', ', $filter['nationality']);
        }
        if (!empty($filter['department_ids'])) {
            $chips[] = 'Department: ' . implode(', ', array_map(fn ($id) => $depts[$id], $filter['department_ids']));
        }
        if (!empty($filter['document'])) {
            $label = self::FILTER_DOCS[$filter['document']];
            if (!empty($filter['within_days'])) {
                $chips[] = "{$label} due within {$filter['within_days']} days" . (!empty($filter['overdue']) ? ' (incl. overdue)' : '');
            } else {
                $chips[] = "{$label} overdue";
            }
        }
        return $chips;
    }

    /** Query-builder part of the filter (nationality, department) on the Employee query. */
    public static function applyQuery($query, array $filter)
    {
        return $query
            ->when(!empty($filter['nationality']), fn ($q) => $q->whereIn('nationality', $filter['nationality']))
            ->when(!empty($filter['department_ids']), fn ($q) => $q->whereIn('Dept_id', $filter['department_ids']));
    }

    /** Due-date part of the filter on one row's raw dates (['work_permit' => 'Y-m-d'|null, ...]). */
    public static function matchesDue(array $filter, array $dueDates, ?Carbon $today = null): bool
    {
        if (empty($filter['document'])) {
            return true;
        }
        $raw = $dueDates[$filter['document']] ?? null;
        if (!$raw) {
            return false;
        }
        try {
            $due = Carbon::parse($raw)->startOfDay();
        } catch (\Throwable $e) {
            return false;
        }
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        if ($due->lt($today)) {
            return !empty($filter['overdue']);
        }
        return !empty($filter['within_days']) && $due->lte($today->copy()->addDays($filter['within_days']));
    }

    /** ['nationalities' => string[], 'departments' => [id => name]] of this resort's expats. */
    private static function filterVocabulary(int $resortId): array
    {
        static $memo = [];
        return $memo[$resortId] ??= [
            'nationalities' => DB::table('employees')->where('resort_id', $resortId)->where('residency_type', 'expat')
                ->whereNotNull('nationality')->where('nationality', '!=', '')->distinct()->orderBy('nationality')->pluck('nationality')->all(),
            'departments' => DB::table('resort_departments')->where('resort_id', $resortId)->pluck('name', 'id')->all(),
        ];
    }

    // ---- 4. Receipts -> mark a fee installment paid ------------------------------------------------------

    /** Read a receipt (vision, hash-deduped). ['amount','currency','date','reference','fee_type','payer_name','document_number'] or null. */
    public static function readReceipt(int $resortId, string $bytes, string $mime, string $name): ?array
    {
        if (!Common::moduleEnabled($resortId, 'visa')) {
            return null;
        }
        $ai = AiComplete::complete('visa.receipt_read', $resortId,
            'You read Maldives government / bank payment receipts for expatriate employee fees. Output only what is printed; use null for anything you cannot read.',
            'Read the attached receipt. fee_type must be one of: work_permit, quota_slot, medical, insurance, visa, other. Date as YYYY-MM-DD.',
            '{"amount": 0, "currency": "MVR|USD", "date": "YYYY-MM-DD", "reference": "", "fee_type": "", "payer_name": "", "document_number": ""}',
            ['bytes' => $bytes, 'mime' => $mime, 'name' => $name]);
        if (!$ai) {
            return null;
        }
        $amount = is_numeric(str_replace(',', '', (string) ($ai['amount'] ?? ''))) ? round((float) str_replace(',', '', (string) $ai['amount']), 2) : null;
        $date = null;
        try {
            $date = !empty($ai['date']) ? Carbon::parse($ai['date'])->toDateString() : null;
        } catch (\Throwable $e) {
        }
        $fee = in_array($ai['fee_type'] ?? null, ['work_permit', 'quota_slot', 'medical', 'insurance', 'visa'], true) ? $ai['fee_type'] : null;
        $str = fn ($k, $n) => is_scalar($ai[$k] ?? null) ? mb_substr(trim(strip_tags((string) $ai[$k])), 0, $n) : null;
        return [
            'amount' => $amount, 'currency' => strtoupper((string) ($ai['currency'] ?? 'MVR')) === 'USD' ? 'USD' : 'MVR', 'date' => $date,
            'reference' => $str('reference', 60), 'fee_type' => $fee, 'payer_name' => $str('payer_name', 120), 'document_number' => $str('document_number', 60),
        ];
    }

    /**
     * Deterministic match of a read receipt against the resort's unpaid Work Permit fee / quota slot installments
     * (the rows Mark as Paid settles today). Score: amount equal (in MVR, ±1) 50, fee type 20, employee name or
     * Work Permit number 20, due within 45 days of the receipt date 10. Top 5 with score >= 50 — amount must agree.
     */
    public static function receiptCandidates(int $resortId, array $receipt, ?array $deptIds = null): array
    {
        if (empty($receipt['amount'])) {
            return [];
        }
        $rate = (float) (optional(Common::getCachedResortSettings($resortId))->DollertoMVR ?: 15.42);
        $toMvr = fn ($amt, $cur) => (float) str_replace(',', '', (string) $amt) * (in_array(strtoupper(trim((string) $cur)), ['USD', '$', 'DOLLAR'], true) ? $rate : 1);
        $receiptMvr = $toMvr($receipt['amount'], $receipt['currency'] ?? 'MVR');
        $receiptDate = $receipt['date'] ? Carbon::parse($receipt['date']) : Carbon::today();
        $payer = mb_strtolower((string) ($receipt['payer_name'] ?? ''));
        $docNo = mb_strtolower(trim((string) ($receipt['document_number'] ?? '')));

        $out = [];
        foreach (['work_permits' => 'work_permit', 'quota_slot_renewals' => 'quota_slot'] as $table => $type) {
            $rows = DB::table("{$table} as f")->join('employees as e', 'e.id', '=', 'f.employee_id')->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                ->where('f.resort_id', $resortId)->where('e.resort_id', $resortId)
                ->where(fn ($q) => $q->whereNull('f.Status')->orWhere('f.Status', '!=', 'Paid'))
                ->when($deptIds !== null, fn ($q) => $q->whereIn('e.Dept_id', $deptIds ?: [0]))
                ->select('f.*', 'e.Emp_id', 'ra.first_name', 'ra.last_name')->get();
            foreach ($rows as $r) {
                if (abs($toMvr($r->Amt, $r->Currency ?: 'MVR') - $receiptMvr) > 1) {
                    continue;
                }
                $score = 50;
                $why = ['amount matches'];
                if (($receipt['fee_type'] ?? null) === $type) {
                    $score += 20;
                    $why[] = 'fee type matches';
                }
                $name = mb_strtolower(trim($r->first_name . ' ' . $r->last_name));
                if (($payer !== '' && $name !== '' && (str_contains($payer, $name) || str_contains($name, $payer)))
                    || ($docNo !== '' && $type === 'work_permit' && $docNo === mb_strtolower(trim((string) $r->Work_Permit_Number)))) {
                    $score += 20;
                    $why[] = 'employee matches';
                }
                if ($r->Due_Date && abs(Carbon::parse($r->Due_Date)->diffInDays($receiptDate, false)) <= 45) {
                    $score += 10;
                    $why[] = 'due date near receipt date';
                }
                $liability = DB::table('visa_liability_entries')->where('resort_id', $resortId)->where('source_table', $table)->where('source_id', $r->id)->first(['id', 'total', 'paid']);
                $out[] = [
                    'type' => $type, 'id' => (int) $r->id, 'score' => $score, 'why' => implode(', ', $why),
                    'employee' => trim($r->first_name . ' ' . $r->last_name) . ' (' . $r->Emp_id . ')', 'month' => $r->Month,
                    'amount' => (float) $r->Amt, 'currency' => $r->Currency ?: 'MVR', 'due_date' => $r->Due_Date,
                    'liability_entry_id' => $liability->id ?? null,
                ];
            }
        }
        usort($out, fn ($a, $b) => [$b['score'], $a['due_date']] <=> [$a['score'], $b['due_date']]);
        return array_slice($out, 0, 5);
    }

    /** After HR confirmed a match and the installment is marked Paid: keep the W3 liability ledger in step. */
    public static function syncLiabilityPaid(int $resortId, string $table, int $sourceId): void
    {
        if (!in_array($table, ['work_permits', 'quota_slot_renewals'], true)) {
            return;
        }
        DB::table('visa_liability_entries')->where('resort_id', $resortId)->where('source_table', $table)->where('source_id', $sourceId)
            ->update(['paid' => DB::raw('total'), 'updated_at' => now()]);
    }
}

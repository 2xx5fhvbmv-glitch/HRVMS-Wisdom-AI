<?php

namespace App\Services\Visa;

use App\Helpers\Common;
use App\Models\Employee;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Visa 30/60/90-day cash-flow forecast (deterministic; the AI narrative comes later). What the resort will pay in
 * MVR, by window, for its active expats:
 *  - Visa / insurance / work permit medical whose expiry falls in the window -> one renewal at the configured fee
 *    (Common::VisaRenewalCost, so Visa > Fee configuration overrides apply);
 *  - unpaid Work Permit fee and quota slot installments due in the window -> their own amount.
 * Windows are cumulative (60 includes 30). Anything already overdue counts in every window: it is due now
 * (renewals up to 90 days overdue; unpaid installments however old).
 */
class CashFlowForecast
{
    public const WINDOWS = [30, 60, 90];
    public const TYPES = ['visa' => 'Visa renewals', 'insurance' => 'Insurance renewals', 'medical' => 'Work Permit medicals',
                          'work_permit' => 'Work Permit fees', 'quota_slot' => 'Quota slot installments'];
    private const RENEWALS = ['Visa' => ['visa', 'VISA FEE'], 'Insurance' => ['insurance', 'MEDICAL INSURANCE - INTERNATIONAL'],
                              'Medical_Report' => ['medical', 'WORK VISA MEDICAL TEST FEE']];

    /** @param array|null $deptIds null = whole resort (Common::getScopedDepartmentIds) */
    public static function forResort(int $resortId, ?array $deptIds = null, ?Carbon $today = null): array
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $horizon = $today->copy()->addDays(max(self::WINDOWS));
        $rate = (float) (optional(Common::getCachedResortSettings($resortId))->DollertoMVR ?: 15.42);
        $mvr = fn ($amount, $unit) => round((float) str_replace(',', '', (string) $amount) * (in_array(strtoupper(trim((string) $unit)), ['$', 'USD', 'DOLLAR'], true) ? $rate : 1), 2);
        $fees = Common::VisaRenewalCost($resortId);

        $employees = Employee::where('resort_id', $resortId)->where('residency_type', 'expat')
            ->where(fn ($q) => $q->whereNull('status')->orWhereIn('status', ['Active', 'Probationary']))
            ->when($deptIds !== null, fn ($q) => $q->whereIn('Dept_id', $deptIds ?: [0]))
            ->get();

        $items = []; // [type, employee_id, date, amount]
        $stale = 0;  // renewals more than 90 days overdue: shown as a count so HR fixes the record
        foreach ($employees as $employee) {
            foreach (self::RENEWALS as $category => [$type, $fee]) {
                $expiry = Common::visaDocumentDates($employee, $category)['expiry_date'] ?? null;
                // ponytail: a renewal more than 90 days overdue is taken as stale data, not cash due; tune if HR disagrees.
                if ($expiry && Carbon::parse($expiry)->between($today->copy()->subDays(90), $horizon)) {
                    $items[] = [$type, $employee->id, $expiry, $mvr($fees[$fee]['amount'] ?? 0, $fees[$fee]['unit'] ?? 'MVR')];
                } elseif ($expiry && Carbon::parse($expiry)->lt($today->copy()->subDays(90))) {
                    $stale++;
                }
            }
        }
        $ids = $employees->pluck('id')->all();
        foreach (['work_permits' => 'work_permit', 'quota_slot_renewals' => 'quota_slot'] as $table => $type) {
            DB::table($table)->where('resort_id', $resortId)->whereIn('employee_id', $ids ?: [0])->where('Status', '!=', 'Paid')
                ->whereNotNull('Due_Date')->whereDate('Due_Date', '<=', $horizon)->get(['employee_id', 'Due_Date', 'Amt', 'Currency'])
                ->each(function ($r) use (&$items, $type, $mvr) {
                    $items[] = [$type, $r->employee_id, $r->Due_Date, $mvr($r->Amt, $r->Currency ?: 'MVR')];
                });
        }

        $windows = [];
        foreach (self::WINDOWS as $days) {
            $end = $today->copy()->addDays($days);
            $in = array_filter($items, fn ($i) => Carbon::parse($i[2])->lte($end));
            $byType = collect(self::TYPES)->map(fn ($label, $type) => [
                'label' => $label,
                'amount' => round(array_sum(array_map(fn ($i) => $i[3], array_filter($in, fn ($i) => $i[0] === $type))), 2),
                'count' => count(array_filter($in, fn ($i) => $i[0] === $type)),
            ])->all();
            $windows[$days] = ['total' => round(array_sum(array_column($byType, 'amount')), 2), 'by_type' => $byType];
        }
        $overdue = array_filter($items, fn ($i) => Carbon::parse($i[2])->lt($today));

        return ['currency' => 'MVR', 'windows' => $windows, 'overdue' => ['count' => count($overdue), 'amount' => round(array_sum(array_column($overdue, 3)), 2)], 'stale' => $stale];
    }
}

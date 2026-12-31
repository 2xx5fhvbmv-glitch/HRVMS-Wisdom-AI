<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TotalExpensessSinceJoing extends Model
{
    use HasFactory;

    public $table = 'total_expensess_since_joings';
    protected $fillable = [
                            'Date',
                            'resort_id',
                            'Deposit_Amt',              
                            'employees_id',
                            'Total_work_permit',
                            'Total_slot_Payment',
                            'Total_insurance_Payment',
                            'Total_Work_Permit_Medical_Payment',
                            'Year',
                            'Total_Visa_Payment'
                        ];

    /**
     * Visa audit H10: work-permit and slot "paid since joining" = the Paid fee
     * rows, in MVR (USD rows converted via DollertoMVR), the same figure the Xpat
     * page shows. Was a running total that added scheduled amounts at sync /
     * renewal and the paid amount again on payment. Written on the employee's
     * first row; any later row holds 0 so a SUM over rows is not doubled.
     */
    public static function syncFeeTotals(int $resortId, int $employeeId): void
    {
        $rows = self::where('resort_id', $resortId)->where('employees_id', $employeeId)->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return;
        }
        $paid = function (string $model) use ($resortId, $employeeId) {
            return round((float) $model::where('resort_id', $resortId)->where('employee_id', $employeeId)
                ->where('Status', 'Paid')->get(['Amt', 'Currency'])
                ->sum(fn ($r) => strtoupper(trim((string) ($r->Currency ?: 'MVR'))) === 'MVR'
                    ? (float) $r->Amt
                    : (float) \App\Helpers\Common::RateConversion('DollerToMVR', (float) $r->Amt, $resortId)), 2);
        };
        $wp   = $paid(WorkPermit::class);
        $slot = $paid(QuotaSlotRenewal::class);
        foreach ($rows as $i => $row) {
            $row->Total_work_permit  = $i === 0 ? $wp : 0;
            $row->Total_slot_Payment = $i === 0 ? $slot : 0;
            $row->save();
        }
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class QuotaSlotRenewal extends Model
{
    use HasFactory;
      public $table = 'quota_slot_renewals';
    public $fillable = ['ReceiptNumber','PaymentType','Paid_Date','resort_id','employee_id','Month','Amt','Currency','Due_Date','Status','Payment_Date','Reciept_file'];

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    /**
     * Visa audit H6: the one split of a yearly slot deposit into $months
     * instalments, used by the renewal and by the Xpat Sync. Whole-MVR months,
     * the last month takes the remainder, so the months add up to the deposit
     * (e.g. 2000 / 12 -> 11 x 166 + 174). Caller refuses a deposit <= 0.
     */
    public static function splitDeposit(float $deposit, int $months = 12): array
    {
        $months = max(1, $months);
        $base   = floor($deposit / $months);
        $split  = array_fill(0, $months, (float) $base);
        $split[$months - 1] = round($deposit - $base * ($months - 1), 2);
        return $split;
    }
}

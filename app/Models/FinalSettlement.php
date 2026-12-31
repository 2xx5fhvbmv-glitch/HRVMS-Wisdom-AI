<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use App\Helpers\Common;
use Carbon\Carbon;


class FinalSettlement extends Model
{
    use HasFactory;

    protected $fillable = [
        'employee_id','pension','tax','leave_balance','leave_encashment',
        'loan_payment','basic_salary','worked_days','service_charge','total_earnings',
        'total_deductions','net_pay','payment_mode','last_working_date',
        'doc_date','reference_no','status',
        // Server-worked figures frozen at save (payroll audit H6/H17/M9); leave_breakdown_json was being
        // dropped by the mass-assignment guard.
        'earned_salary','ot_amount','notice_period_charge','employer_pension','recovery_schedule_ids','leave_breakdown_json','ramadan_allowance',
        // Were missing here — submit() has been passing these to update()
        // since finalize existed, but Eloquent's mass-assignment guard
        // silently dropped both every time (confirmed: no other code path
        // sets them either).
        'finalized_at','finalized_by',
    ];

    public static function boot(){
        parent::boot();
    }

    public function getCreatedAtAttribute($value): ?string {
      if($value == '') {
        return '';
      } else {
        $dateFormat = Common::getDateFormateFromSettings();
        $timezone = config('app.timezone');
        $timeFormat = Common::getTimeFromSettings() == '12' ? 'h:i A' : 'H:i';
        $format = $dateFormat . ' ' . $timeFormat;
        return Carbon::parse($value)->setTimezone($timezone)->format($format);
      }
    }

    public function getUpdatedAtAttribute($value): ?string {
      if($value == '') {
        return '';
      } else {
        $dateFormat = Common::getDateFormateFromSettings();
        $timezone = config('app.timezone');
        $timeFormat = Common::getTimeFromSettings() == '12' ? 'h:i A' : 'H:i';
        $format = $dateFormat . ' ' . $timeFormat;
        return Carbon::parse($value)->setTimezone($timezone)->format($format);
      }
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function deductions()
    {
        return $this->hasMany(FinalSettlementDeductions::class, 'final_settlement_id');
    }

    public function earnings()
    {
        return $this->hasMany(FinalSettlementEarnings::class, 'final_settlement_id');
    }

    public function approvals()
    {
        return $this->hasMany(FinalSettlementApproval::class, 'final_settlement_id')->orderBy('step_order');
    }
}
?>

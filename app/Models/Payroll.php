<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\Auth;
use Carbon\Carbon;
use App\Helpers\Common;
use App\Notifications\ConsentProductPurchaseNotification;

class Payroll extends Model
{
    use HasFactory;
    protected $table = 'payroll';

    /**
     * The only run statuses a payslip (or the employee payroll dashboard) may come from (founder, 2026-11-06):
     * a draft/pending/approved run can still change, so it is never shown as a payslip. Every payslip query —
     * API\PayrollController and Resorts\Payroll\PayslipController — filters on this one list.
     */
    const PAYSLIP_STATUSES = ['locked'];
    protected $fillable = ['resort_id','payroll_category','start_date', 'end_date', 'status' ,'total_payroll','total_employees','draft_date','payment_date','city_ledger_file','payroll_unit','fx_rate','fx_currency'];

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

    /** What one unit of this run's figures is worth in MVR, at the run's own rate. */
    public function mvrPerUnit(float $liveRate = 15.42): float
    {
        return $this->fx_currency === 'MVR' ? 1.0 : ((float) $this->fx_rate ?: $liveRate);
    }

    public function timeAndAttendances()
    {
        return $this->hasMany(PayrollTimeAndAttendance::class);
    }

    public function employees()
    {
        return $this->hasMany(PayrollEmployees::class);
    }

    public function serviceCharges()
    {
        return $this->hasMany(PayrollServiceCharge::class);
    }

    public function deductions()
    {
        return $this->hasMany(PayrollDeduction::class);
    }

    public function reviews()
    {
        return $this->hasMany(PayrollReview::class);
    }

    public function approvals()
    {
        return $this->hasMany(PayrollApproval::class);
    }

    public function payrollSummary()
    {
        return $this->hasOne(PayrollSummary::class);
    }
}
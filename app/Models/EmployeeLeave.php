<?php

namespace App\Models;
use App\Mail\SendTwoFactorVerificationCodeMail;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Mail;
use App\Helpers\Common;
use Carbon\Carbon;
use App\Notifications\AlternativeDateSuggestedNotification;

class EmployeeLeave extends Model
{
    use HasFactory,Notifiable;
    protected $table = 'employees_leaves';
    protected $fillable = [
        'resort_id',
        'emp_id',
        'leave_category_id',
        'from_date',
        'to_date','total_days','flag','extends_leave_id',
        'attachments','reason','task_delegation',
        'destination','transportation','status','departure_date','arrival_date',
        'is_paid_override'
    ];
    public static function boot(){
        parent::boot();

        // Advanced Rules: a matching "block" rule refuses the request (every apply path, web and mobile, creates
        // through this model); the other actions run once the leave exists.
        self::creating(function ($leave) {
            if (!\App\Services\Policy\RuleEngine::userAction()) {
                return;   // imports / queue / console: never blocked
            }
            $employee = Employee::find($leave->emp_id);
            if ($employee && ($msg = \App\Services\Policy\RuleEngine::fire('leave_applied', $employee, self::ruleFields($leave), 'leave:new:' . $leave->emp_id, 'check'))) {
                throw \Illuminate\Validation\ValidationException::withMessages(['leave' => $msg]);
            }
        });
        self::created(function ($leave) {
            if (\App\Services\Policy\RuleEngine::userAction() && ($employee = Employee::with('resortAdmin')->find($leave->emp_id))) {
                \App\Services\Policy\RuleEngine::fire('leave_applied', $employee, self::ruleFields($leave), 'leave:' . $leave->id);
            }
        });
    }

    private static function ruleFields($leave): array
    {
        return ['leave_days' => (float) $leave->total_days, 'leave_category_id' => (int) $leave->leave_category_id,
            'days_until_start' => $leave->from_date ? (int) Carbon::today()->diffInDays(Carbon::parse($leave->from_date), false) : 0];
    }

    /** The approved leave this request extends, if any. */
    public function originalLeave()
    {
        return $this->belongsTo(EmployeeLeave::class, 'extends_leave_id');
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

    public function statusHistory()
    {
        return $this->hasMany(EmployeeLeaveStatus::class, 'leave_request_id');
    }

    public function travelPasses()
    {
        return $this->hasOne(EmployeeTravelPass::class, 'leave_request_id');
    }

    public function sendAlternateDateSuggessionNotification($leaveRecommend,$recipient,$leave,$from)
    {
      $employee = Employee::with('resortAdmin')->where('id',$leave->emp_id)->first();

      $employee->resortAdmin->notify(new AlternativeDateSuggestedNotification($leaveRecommend,$recipient,$leave,$from));

      try {
          Common::notifyEmployees(
              $leave->resort_id,
              [$leave->emp_id],
              'Alternate Dates Suggested',
              'An approver has suggested alternate dates for your leave request.',
              'Leave',
              $leave->id
          );
      } catch (\Exception $e) {
          \Log::warning('Alternate date suggestion notification failed: ' . $e->getMessage());
      }
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'emp_id', 'id');
    }

    public function leaveStatusApproved()
    {
      return $this->hasOne(EmployeeLeaveStatus::class, 'leave_request_id', 'id')
            ->where('status', 'Approved')->latest();
    }

    public function leaveStatus(){
      return $this->belongsTo(EmployeeLeaveStatus::class, 'id','leave_request_id');
    }

    public function LeaveCategory()
    {
        return $this->belongsTo(LeaveCategory::class, 'leave_category_id', 'id');
    }
    
}
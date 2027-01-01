<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use App\Models\ResortAdmin;
use Carbon\Carbon;
use App\Helpers\Common;
class ParentAttendace extends Model
{
    use HasFactory;

    protected $table = 'parent_attendaces';
    protected $fillable = [
       'resort_id',
       'roster_id',
       'Shift_id',
       'Emp_id',
       'OverTime',
       'CheckingTime',
       'DayWiseTotalHours',
       'CheckingOutTime',
       'date',
       'note',
       'Status',
       'CheckInCheckOut_Type',
       'OTStatus',
       'OTApproved_By',
       'geofence_review_status',
       'geofence_reviewed_by',
       'created_by',
       'modified_by',
    ];

    public static function boot(){
        parent::boot();

        self::saving(function ($model) {
            // if (!$model->exists) {
            //     $model->created_by = Auth::guard('resort-admin')->user()->id;
            // }

            // if(Auth::guard('resort-admin')->check()) {
            //     $model->modified_by = Auth::guard('resort-admin')->user()->id;
            // }
            $user = Auth::guard('api')->user() ?? Auth::guard('resort-admin')->user();

            if ($user) {
                if (!$model->exists) {
                    $model->created_by = $user->id;
                }
                $model->modified_by = $user->id;
            }
        });

        // People AI sprint 3: once a payroll cycle is closed nobody signed in (web or app) may change its
        // attendance; system jobs (auto check-out, absences) still can.
        self::saving(fn ($model) => self::refuseClosedPeriod($model));
        self::deleting(fn ($model) => self::refuseClosedPeriod($model));
    }

    /** Shared with EmployeeOvertime: checks the row's old and new date against Common::attendanceLockReason(). */
    public static function refuseClosedPeriod(Model $model): void
    {
        if (!Auth::guard('resort-admin')->check() && !Auth::guard('api')->check()) {
            return;
        }
        // An employee's own punch (check-in/out, break, the OT its check-out creates) is a fact, not an edit:
        // never refuse it, or a payroll sent before the cycle ends would stop staff clocking in.
        $apiEmpId = Auth::guard('api')->user()?->GetEmployee?->id;
        if ($apiEmpId && (int) $apiEmpId === (int) ($model->Emp_id ?: $model->getOriginal('Emp_id'))) {
            return;
        }
        $resortId = $model->resort_id ?: $model->getOriginal('resort_id');
        collect([$model->exists ? $model->getOriginal('date') : null, $model->date])
            ->filter()->map(fn ($d) => Carbon::parse($d)->toDateString())->unique()
            ->each(fn ($d) => Common::assertAttendanceOpen($resortId, $d));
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


    public function resortAdmin() {
        return $this->belongsTo(ResortAdmin::class, 'created_by');
    }
    public function Getshift()
    {
        return $this->belongsTo(ShiftSettings::class, 'Shift_id');
    }
    public function Employee()
    {
        return $this->belongsTo(Employee::class, 'Emp_id');
    }
  }

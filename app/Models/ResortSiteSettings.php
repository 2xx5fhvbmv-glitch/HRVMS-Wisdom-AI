<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Helpers\Common;
use Auth;
use Carbon\Carbon;
class ResortSiteSettings extends Model
{
    use HasFactory;

    protected $table='resort_site_settings';
    protected $fillable = [
        'Footer','resort_id', 'currency','FinalApproval', 'header_img','footer_img','signature_img','MVRtoDoller','DollertoMVR','MVR_img','Doller_img',
        'emergency_police_number','emergency_fire_number','emergency_mndf_number','casual_payment_model', 'sos_escalation_minutes',
    ];

    /** The payroll run whose stored rate and currency are in force for this request (PayrollRunRate). */
    private static ?Payroll $run = null;

    public static function useRun(?Payroll $run): void
    {
        self::$run = $run && $run->fx_rate > 0 ? $run : null;
    }

    /** Runs $work with the run's own rate and currency in force. */
    public static function withRun(?Payroll $run, \Closure $work)
    {
        $before = self::$run;
        self::useRun($run);
        try {
            return $work();
        } finally {
            self::$run = $before;
        }
    }

    private function runValue(string $column, $live)
    {
        return self::$run && (int) self::$run->resort_id === (int) ($this->attributes['resort_id'] ?? self::$run->resort_id)
            ? (self::$run->{$column} ?? $live) : $live;
    }

    public function getDollertoMVRAttribute($value)
    {
        return $this->runValue('fx_rate', $value);
    }

    public function getCurrencyAttribute($value)
    {
        return $this->runValue('fx_currency', $value);
    }

    public static function boot(){
        parent::boot();

        self::saving(function ($model) {
            if (!$model->exists) {
                $model->created_by = Auth::guard('resort-admin')->user()->id;
            }

            if(Auth::guard('resort-admin')->check()) {
                $model->modified_by = Auth::guard('resort-admin')->user()->id;
            }
        });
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

    public function getCreatedByAttribute($value): ?string {
        return \App\Helpers\Common::personName(ResortAdmin::class, $this->attributes['created_by'] ?? null);
    }


}

<?php

namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;


use Illuminate\Support\Facades\Auth;
use App\Models\Admin;
use Carbon\Carbon;
use App\Helpers\Common;

class ResortNotification extends Model
{
    use HasFactory;
    protected $table = 'resort_notifications';
    protected $fillable = [
        'resort_id','user_id','module','page_id','type','message','status','request_id'
    ];

    public static function boot(){
        parent::boot();

        self::saving(function ($model) {
            $user = Auth::guard('api')->user() ?? Auth::guard('resort-admin')->user();

            // Grievance rows ('Employee Grievance', 'Grievance Identity Disclosure Response', ...) never record
            // who triggered them: that person can be the confidential/anonymous submitter or the grievant.
            if ($user && stripos((string) $model->module, 'grievance') === false) {
                if (!$model->exists) {
                    $model->created_by = $user->id;
                }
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

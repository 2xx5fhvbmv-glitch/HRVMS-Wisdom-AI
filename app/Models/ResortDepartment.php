<?php

namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;


use Illuminate\Support\Facades\Auth;
use App\Models\ResortAdmin;
use Carbon\Carbon;
use App\Helpers\Common;
use Spatie\Sluggable\HasSlug;
use Spatie\Sluggable\SlugOptions;
class ResortDepartment extends Model
{
    use HasFactory,HasSlug;
    protected $table = 'resort_departments';

    protected $fillable = [
        'resort_id','division_id','slug',
        'name','code','short_name','status'
    ];

    public static function boot(){
        parent::boot();

        self::saving(function ($model) {
            if (!$model->exists) {
                $model->created_by = Auth::guard('resort-admin')->user()->id;
            }

            if(Auth::guard('resort-admin')->check()) {
                $model->modified_by = Auth::guard('resort-admin')->user()->id;
            }

            // Audit W2-3: being the "HR department" (name / short name / code is an HR alias) is what grants HR
            // rights, so only the master admin or the HR head (HOD/EXCOM of an HR department) may add or remove it.
            $was = $model->exists && self::isHrAlias($model->getOriginal('name'), $model->getOriginal('short_name'), $model->getOriginal('code'));
            if ($was !== self::isHrAlias($model->name, $model->short_name, $model->code) && !Common::mayGrantHrRights()) {
                abort(403, 'Only the HR head or the master admin can make a department the HR department or change it.');
            }
            // Verify-2 M5: a name merely CONTAINING an HR word ("Human Resources & Admin", "HR Ops") could still pass
            // a name-based HR check somewhere, so naming one like that is also HR-head / master-admin only.
            $named = array_filter(['name', 'short_name', 'code'], fn ($c) => !$model->exists || $model->isDirty($c));
            if ($named && Common::containsHrWords(...array_map(fn ($c) => $model->{$c}, $named)) && !Common::mayGrantHrRights()) {
                abort(403, 'Only the HR head or the master admin can give a department an HR name.');
            }
            // Engineering leaders see the whole resort's maintenance calendar (M6): same protection for those names.
            if ($named && Common::isEngineeringName(...array_map(fn ($c) => $model->{$c}, $named)) && !Common::mayGrantHrRights()) {
                abort(403, 'Only the HR head or the master admin can give a department an Engineering name.');
            }
            // A Finance department's HOD/EXCOM gets payroll (canAccessPayroll / isFinanceDepartment go by name).
            if ($named && Common::isFinanceName(...array_map(fn ($c) => $model->{$c}, $named)) && !Common::mayGrantHrRights()) {
                abort(403, 'Only the HR head or the master admin can give a department a Finance name.');
            }
            // Verify-3 M5: Executive Office (EO_1) senior staff get resort-wide T&A / survey scope.
            if ($named && Common::isExecutiveOfficeName(...array_map(fn ($c) => $model->{$c}, $named)) && !Common::mayGrantHrRights()) {
                abort(403, 'Only the HR head or the master admin can give a department an Executive Office name.');
            }
            // Anyone in an L&D department is an L&D manager; anyone in a Security department reaches the SOS/manifest screens.
            if ($named && (Common::isLDName(...array_map(fn ($c) => $model->{$c}, $named)) || Common::isSecurityName(...array_map(fn ($c) => $model->{$c}, $named)))
                && !Common::mayGrantHrRights()) {
                abort(403, 'Only the HR head or the master admin can give a department an L&D or Security name.');
            }
        });
    }

    /** Same aliases as Common::isHRDepartment(). */
    public static function isHrAlias(...$values): bool
    {
        foreach ($values as $v) {
            if (Common::isHrAliasName($v)) {
                return true;
            }
        }
        return false;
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

    public function division()
    {
        return $this->belongsTo(ResortDivision::class, 'division_id', 'id');
    }



    public function positions()
    {
        return $this->hasMany(ResortPosition::class, 'dept_id');
    }

    public function sections()
    {
        return $this->hasMany(ResortSection::class, 'dept_id', 'id');
    }


    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom('name') // The attribute to base the slug on
            ->saveSlugsTo('slug');      // The column where the slug is saved
    }

    public function employee()
    {
        return $this->hasOne(Employee::class, 'Dept_id', 'id');
    }
}

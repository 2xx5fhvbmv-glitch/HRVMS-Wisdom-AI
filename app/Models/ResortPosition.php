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
class ResortPosition extends Model
{
    use HasFactory,HasSlug;
    protected $table = 'resort_positions';

    /**
     * Ranks that carry rights beyond the holder's own team (config settings.Position_Rank): EXCOM, HOD, HR,
     * Finance, GM, and (Verify-3 M4) SO 10 (island-pass arrival for every department), EDHOD 11 (Engineering
     * head: resort-wide maintenance) and CLINIC_STAFF 12 (every employee's clinic records). MGR 4, SUP 5, line 6
     * and MD 9 grant nothing beyond their own department/team, so they stay open.
     */
    public const PRIVILEGED_RANKS = [1, 2, 3, 7, 8, 10, 11, 12];
    protected $fillable = [
        'resort_id','dept_id','section_id','position_title','code','short_title','is_reserved','status','Rank','slug','benefit_grid_level','employee_category'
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

            // Verify-2 M4: a position's rank and department decide who gets EXCOM/HOD, HR, Finance or GM rights
            // (and the HR access position goes by title), so setting rank 1/2/3/7/8, moving a position into an HR
            // department or giving it the designated HR title is HR head / master admin only.
            // Verify-3 M4: the rank is judged as an int, so only an integer may be stored ("6.9" would pass as 6 and
            // MySQL would store 7).
            if ((!$model->exists || $model->isDirty('Rank')) && $model->Rank !== null && $model->Rank !== ''
                && filter_var($model->Rank, FILTER_VALIDATE_INT) === false) {
                abort(422, 'The position rank must be a whole number.');
            }
            if (!Common::mayGrantHrRights()) {
                $dirty = fn ($c) => !$model->exists || $model->isDirty($c);
                $was = fn ($c) => $model->exists ? $model->getOriginal($c) : null;
                $r = $model->resort_id;
                // Verify-3 M4: any Finance-department employee gets payroll, Engineering staff/leaders get the
                // maintenance screens, Executive Office leaders resort-wide scope, L&D/Security their modules.
                $privDept = fn ($d) => $d && (Common::isHRDepartment($d, $r) || Common::isFinanceDepartment($d, $r)
                    || Common::isEngineeringDepartment($d, $r) || Common::isExecutiveOfficeDepartment($d, $r)
                    || Common::isLDDepartment($d) || Common::isSecurityDepartment($d));
                // W2-C round 4: a Manager (rank 4) in HR reviews grievances and in Engineering runs maintenance.
                $privRank = fn ($rank, $d) => $rank !== null && $rank !== '' && (in_array((int) $rank, self::PRIVILEGED_RANKS, true)
                    || ((int) $rank === 4 && $d && (Common::isHRDepartment($d, $r) || Common::isEngineeringDepartment($d, $r))));
                // Titles that grant rights by themselves (Finance approver, Security Manager, GM, L&D/HR leadership).
                $privTitle = fn ($t) => $t !== null && $t !== '' && (Common::isPrivilegedPositionTitle($t) || Common::isDesignatedHrPositionTitle($r, $t));
                // W2-C round 4: taking rights away (demoting, moving out of, or renaming a privileged position)
                // changes who holds them just as much as granting them — judged on the old values too.
                if (($dirty('Rank') && ($privRank($model->Rank, $model->dept_id) || $privRank($was('Rank'), $was('dept_id'))))
                    || ($dirty('dept_id') && ($privDept($model->dept_id) || $privDept($was('dept_id'))
                        || $privRank($model->Rank, $model->dept_id)))
                    || ($dirty('position_title') && ($privTitle($model->position_title) || $privTitle($was('position_title'))))) {
                    abort(403, 'Only the HR head or the master admin can create or change a position with this rank or department.');
                }
            }
        });
    }

    // W1-C: a position created after 2026_12_11_100000 still gets View on My Reviews / Team Reviews.
    protected static function booted(): void
    {
        static::created(function ($model) {
            Common::grantSelfServicePageAccess((int) $model->resort_id, (int) $model->id);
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

    public function department()
    {
        return $this->belongsTo(ResortDepartment::class, 'dept_id', 'id');
    }

    public function section()
    {
        return $this->belongsTo(ResortSection::class, 'section_id', 'id');
    }

    public function getslugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom('position_title') // The attribute to base the slug on
            ->saveSlugsTo('slug');      // The column where the slug is saved
    }

    public function employees()
    {
        return $this->hasMany(Employee::class, 'Position_id', 'id');
    }

    public function payConfig()
    {
        return $this->hasOne(CasualPositionPayConfig::class, 'position_id', 'id');
    }

    /**
     * employee_category NULL means Permanent — every position that existed
     * before Casual/Intern positions could be created at all. Use this
     * anywhere a list/count is meant for Permanent purposes only, so
     * Casual/Intern positions (same table, tagged 'Casual'/'Intern') don't
     * leak in.
     */
    public function scopePermanent($query)
    {
        return $query->whereNull('employee_category');
    }

    /**
     * $category: 'Permanent' (-> whereNull) or 'Casual'/'Intern' (-> exact
     * match). Use where the category is already known/selected, e.g. a
     * vacancy form scoped to its own employee_type.
     */
    public function scopeForCategory($query, $category)
    {
        if ($category === 'Permanent' || empty($category)) {
            return $query->whereNull('employee_category');
        }
        return $query->where('employee_category', $category);
    }

}

<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use App\Helpers\Common;
use Carbon\Carbon;

class Support extends Model {
    use HasFactory;
    protected $table = 'support'; // Define the correct table name

    protected $fillable = [
        'resort_id',
        'ticketID',
        'support_preference',
        'category_id',
        'subject',
        'description',
        'ai_transcript',
        'status',
        'attachments',
        'created_by',
        'modified_by',
        'assigned_to'
    ];

    public static function boot(){
        parent::boot();

        self::saving(function ($model) {
            if (!$model->exists) {

                 $model->created_by = Auth::guard('resort-admin')->user()->id;
            }

            if(Auth::guard('resort-admin')->check()) {
              $model->created_by = Auth::guard('resort-admin')->user()->id;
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

    public function support_category()
    {
        return $this->belongsTo(SupportCategory::class, 'category_id', 'id');
    }

    public function createdBy()
    {
        return $this->belongsTo(ResortAdmin::class, 'created_by', 'id');
    }

    /**
     * Tickets a resort-portal user may open (audit run-4): their own resort, and
     * only the ones they raised unless they're HR — same rule as the ticket list
     * (SupportController::getSupportData).
     */
    public function scopeVisibleTo($query, $user)
    {
        $query->where('resort_id', $user->resort_id);
        // Audit run-5: HR heads (HR-department EXCOM/HOD, not only rank 3) are notified of every ticket, so they see them all.
        $isHr = ($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)
            || ($user->GetEmployee && \App\Helpers\Common::isHR($user->GetEmployee));
        if (!$isHr) {
            $query->where('created_by', $user->id);
        }
        return $query;
    }

    /** Console side: a non-super admin works only the tickets assigned to them (same rule as the console list). */
    public function scopeVisibleToAdmin($query, $admin)
    {
        if (($admin->type ?? null) !== 'super') {
            $query->where('assigned_to', $admin->id);
        }
        return $query;
    }

    public function assignedAdmin()
    {
        return $this->belongsTo(Admin::class, 'assigned_to');
    }

    public function messages()
    {
        return $this->hasMany(SupportChatMessage::class);
    }
}

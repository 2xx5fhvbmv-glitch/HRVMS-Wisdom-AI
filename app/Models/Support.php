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

        // L2: the owner is set once, at creation, and only when a portal user is logged in —
        // a later save by someone else (HR, a status change) never moves the ticket to them.
        self::saving(function ($model) {
            if (!$model->exists && empty($model->created_by) && Auth::guard('resort-admin')->check()) {
                $model->created_by = Auth::guard('resort-admin')->id();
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
        // Qualified: the list joins support_categories, which also has created_by / status.
        $query->where($query->qualifyColumn('resort_id'), $user->resort_id);
        // Audit run-5: HR heads (HR-department EXCOM/HOD, not only rank 3) are notified of every ticket, so they see them all.
        $isHr = ($user->type ?? null) === 'super' || ($user->is_master_admin ?? 0)
            || ($user->GetEmployee && \App\Helpers\Common::isHR($user->GetEmployee));
        if (!$isHr) {
            $query->where($query->qualifyColumn('created_by'), $user->id);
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

    /**
     * Support rule 3 (H4): tell the ticket owner (in-app + push) about a reply, a status change or an
     * assignment, opening the ticket. Never throws — a failed notification must not undo the action.
     */
    public function notifyOwner(string $title, string $message): void
    {
        try {
            $employeeId = optional(optional($this->createdBy)->GetEmployee)->id;
            if ($employeeId) {
                Common::notifyEmployees($this->resort_id, [(int) $employeeId], $title, $message, 'Support', $this->id, 'support-ticket');
            }
        } catch (\Throwable $e) {
            \Log::warning('Support owner notification failed for ticket ' . $this->id . ': ' . $e->getMessage());
        }
    }

    /** Support rule 5 (M2): an employee message on a Closed ticket reopens it. Returns true when it did. */
    public function reopenIfClosed(): bool
    {
        if ($this->status !== 'Close') {
            return false;
        }
        $this->status = 'In Progress';
        $this->save();
        return true;
    }

    /**
     * Support rule 7 (M1): keep safe formatting only (bold, italics, lists, paragraphs, line
     * breaks, links); everything else — tags, attributes, scripts — is removed.
     */
    public static function sanitizeReplyHtml(?string $html): string
    {
        $html = strip_tags((string) $html, '<b><strong><i><em><u><ul><ol><li><br><p><a>');
        // Drop every attribute except a safe http(s)/mailto href on links.
        $html = preg_replace_callback('/<(\/?)([a-z]+)([^>]*)>/i', function ($m) {
            if (strtolower($m[2]) === 'a' && $m[1] === '' && preg_match('/href\s*=\s*["\']\s*((?:https?:|mailto:)[^"\']*)["\']/i', $m[3], $h)) {
                return '<a href="' . htmlspecialchars($h[1], ENT_QUOTES, 'UTF-8', false) . '" target="_blank" rel="noopener noreferrer">';
            }
            return '<' . $m[1] . strtolower($m[2]) . '>';
        }, $html);
        return trim($html);
    }

    public function messages()
    {
        return $this->hasMany(SupportChatMessage::class);
    }
}

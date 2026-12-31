<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Auth;
use Carbon\Carbon;
use App\Helpers\Common;
class Incidents extends Model
{
    use HasFactory;

    protected $table="incidents";

    // QA 18 rule 1: once the GM has approved (or HR has resolved) a case it is
    // locked — no investigation, assignment, statement or meeting changes.
    public const LOCKED_STATUSES = ['Approved', 'Resolved', 'Cancelled'];

    protected $fillable = [
        'resort_id',
        'incident_id',
        'incident_name',
        'description',
        'reporter_id',
        'victims',
        'location',
        'category',
        'subcategory',
        'incident_date',
        'incident_time',
        'isWitness',
        'involved_employees',
        'attachements',
        'status',
        'priority',
        'assigned_to',
        'severity',
        'comments',
        'outcome_type',
        'action_taken',
        'approval',
        'approved_by',
        'approved_at',
        'approval_remarks',
        'preventive_measures',
        'created_by',
        'modified_by',
        'resolved_by',
        'resolved_at',
        'gm_signature_img',
        'gm_signature_name',
        'gm_signed_at',
    ];
    public static function boot(){
        parent::boot();

        self::saving(function ($model) {
            $user = Auth::guard('api')->user() ?? Auth::guard('resort-admin')->user();

            if ($user) {
                if (!$model->exists) {
                    $model->created_by = $user->id;
                }
                $model->modified_by = $user->id;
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

    public function witness()
    {
        return $this->hasMany(IncidentsWitness::class, 'incident_id', 'id');
    }

    public function meeting()
    {
        return $this->hasMany(IncidentsMeeting::class, 'incident_id', 'id');
    }

    public function categoryName()
    {
        return $this->belongsTo(IncidentCategory::class, 'category', 'id');
    }

    public function subcategoryName()
    {
        return $this->belongsTo(IncidentSubCategory::class, 'subcategory', 'id');
    }

    public function reporter()
    {
        return $this->belongsTo(Employee::class, 'reporter_id', 'id');
    }

    public function victim()
    {
        return $this->belongsTo(Employee::class, 'victims', 'id');
    }

    public function Investigation()
    {
        return $this->hasMany(IncidentsInvestigation::class, 'incident_id', 'id');
    }

    public function employeeStatements()
    {
        return $this->hasMany(IncidentsEmployeeStatements::class, 'incident_id', 'id');
    }

    public const MINISTRY_BREACH = 'Ministry is not Notified yet';

    /**
     * QA 18-H5/M8 (rule 9): compliance rows for High-priority, Severe incidents
     * reported more than compliance.ministry_notify_hours (48) ago whose latest
     * recorded Ministry notification is not Yes / Not required — with or
     * without an investigation row. One row per incident; every victim named
     * (victims is a comma list). A bad incident is logged and skipped, never
     * stops the run. Shared by CheckHourly:IncidentCompliance and the People ›
     * Compliance run.
     */
    public static function ministryBreachRows(?int $resortId = null): array
    {
        $rows = [];
        $incidents = self::query()
            ->where('priority', 'High')
            ->where('severity', 'Severe')
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'Cancelled'))
            ->when($resortId, fn ($q) => $q->where('resort_id', $resortId))
            ->get();

        foreach ($incidents as $incident) {
            try {
                $hours = (int) \App\Services\Policy\PolicyResolver::get('compliance.ministry_notify_hours', null, null, (int) $incident->resort_id) ?: 48;
                if (Carbon::parse($incident->getRawOriginal('created_at'))->gt(Carbon::now()->subHours($hours))) {
                    continue;
                }
                $latest = IncidentsInvestigation::where('incident_id', $incident->id)
                    ->whereNotNull('Ministry_notified')->where('Ministry_notified', '!=', '')
                    ->orderByDesc('id')->value('Ministry_notified');
                if (in_array(strtolower((string) $latest), ['yes', 'not_required'], true)) {
                    continue;
                }
                $victimIds = array_values(array_filter(array_map('intval', explode(',', (string) $incident->victims))));
                $names = Employee::with('resortAdmin')->where('resort_id', $incident->resort_id)->whereIn('id', $victimIds ?: [0])->get()
                    ->map(fn ($e) => trim(($e->resortAdmin->first_name ?? '') . ' ' . ($e->resortAdmin->last_name ?? '')))
                    ->filter()->implode(', ');
                $rows[] = [
                    'resort_id' => $incident->resort_id,
                    'employee_id' => $victimIds[0] ?? $incident->reporter_id,
                    'module_name' => 'Incident Compliance',
                    'compliance_breached_name' => self::MINISTRY_BREACH,
                    'description' => "High severity incident #{$incident->incident_id} for " . ($names ?: 'an employee')
                        . " was reported more than {$hours} hours ago and the Ministry has not been notified yet.",
                    'reported_on' => Carbon::now(),
                    'status' => 'Breached',
                ];
            } catch (\Throwable $e) {
                \Log::warning('Incident ministry compliance check skipped incident ' . $incident->id . ': ' . $e->getMessage());
            }
        }
        return $rows;
    }
}

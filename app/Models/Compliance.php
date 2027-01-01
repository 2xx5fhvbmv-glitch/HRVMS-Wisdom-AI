<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Employee;
use App\Helpers\Common;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;


class Compliance extends Model 
{
    use HasFactory , SoftDeletes;
    
  protected $guarded = ['id'];
    
    public $fillable = [
        'resort_id',
        // Was 'employee_id ' (with trailing space). The space made every
        // Compliance::create([..., 'employee_id' => $x, ...]) silently
        // drop the FK — explains the historical "row created but
        // employee_id is NULL" rows on live.
        'employee_id',
        'module_name',
        'compliance_breached_name',
        'description',
        'reported_on',
        'status',
        'Dismissal_status',
        'dismissal_reason',
        'assigned_to',
        // AI-generated context fields populated by ComplianceController
        // after each rule fires. Nullable everywhere — view falls back
        // to the hardcoded `description` when these are empty.
        'description_ai',
        'remediation_ai',
        'severity_ai',
        'ai_status',
        'ai_generated_at',
        'snoozed_until',
    ];

    /**
     * Fixed severity per rule (compliance_breached_name), so rule-based rows
     * show a severity without an AI call. AI enrichment may overwrite it later.
     * Unknown rules fall back to Medium.
     */
    public const DEFAULT_SEVERITY = [
        // Stops someone working legally / legal or payroll breach
        'Expired Visa Documents'       => 'Critical',
        'Minimum Wage'                 => 'Critical',
        'Minimum Wage Compliance'      => 'Critical',
        'Payroll Pension Compliance'   => 'Critical',
        'Pension Deduction Below 7%'   => 'Critical',
        'Service Charge Compliance'    => 'Critical',
        'Payroll EWT Compliance'       => 'Critical',
        'Ministry is not Notified yet' => 'Critical',
        // Working-time limits, legal quotas, mandatory contract documents
        '48 hours per week'            => 'High',
        'Weekly Working Hours Limit'   => 'High',
        'Without Mandatory Break'      => 'High',
        'Over Time Not Eligible'       => 'High',
        'Overtime Agreement Lacked'    => 'High',
        'Extended Probation Period'    => 'High',
        'Expat-Local Ratio'            => 'High',
        'Reserved Position'            => 'High',
        'Senior HR Non-Maldivian'      => 'High',
        'Management Non-Maldivian'     => 'High',
        'Job Description Not Received' => 'High',
        'Job Description Not Signed'   => 'High',
        'Job Description Declined'     => 'High',
        // Non-blocking documents, process issues
        'TIN Requirement'              => 'Medium',
        'Salary Compliance'            => 'Medium',
        'Leave taken on notice period' => 'Medium',
        // Informational
        'Leave taken on holiday'       => 'Low',
    ];

    public static function defaultSeverity(?string $breach): string
    {
        return self::DEFAULT_SEVERITY[trim((string) $breach)] ?? 'Medium';
    }

    /** For bulk Compliance::insert() calls, which skip model events. */
    public static function withDefaultSeverity(array $rows): array
    {
        return array_map(fn ($r) => $r + ['severity_ai' => self::defaultSeverity($r['compliance_breached_name'] ?? null)], $rows);
    }

    /**
     * Record that HR was notified about this issue (People › Compliance issue panel "Reminders sent").
     * $sentToEmployeeIds are employees.id; $sentBy is resort_admins.id, null = automatic check.
     * Never throws: a missing table or DB hiccup must not break the caller's compliance run.
     */
    public static function logReminder(?int $complianceId, ?int $resortId, array $sentToEmployeeIds, ?int $sentBy = null): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $sentToEmployeeIds))));
        if (!$complianceId || !$resortId || !$ids) {
            return;
        }
        try {
            \Illuminate\Support\Facades\DB::table('compliance_reminders')->insert(array_map(fn ($to) => [
                'compliance_id' => $complianceId, 'resort_id' => $resortId, 'sent_to' => $to, 'sent_by' => $sentBy, 'sent_at' => now(),
            ], $ids));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('compliance reminder log failed: ' . $e->getMessage());
        }
    }

    /**
     * Close a breach once its record is fixed: every still-Pending row of $breachName whose
     * "resort_id|employee_id" is not in $stillBreachedKeys (the keys a full re-check just found) becomes
     * Resolved — same marking as ComplianceController::resolveStaleBreaches(). Manually dismissed rows are left alone.
     * $resortId limits the sweep to one resort (null = all resorts, for checks that scan every resort).
     */
    public static function resolveMissing(string $breachName, array $stillBreachedKeys, ?int $resortId = null): int
    {
        $still = array_flip($stillBreachedKeys);
        $closed = 0;
        self::where('compliance_breached_name', $breachName)
            ->where('Dismissal_status', 'Pending')
            ->whereNotNull('employee_id')
            ->when($resortId, fn ($q) => $q->where('resort_id', $resortId))
            ->get()
            ->each(function (self $row) use ($still, &$closed) {
                if (!isset($still[$row->resort_id . '|' . $row->employee_id])) {
                    $row->status = 'Resolved';
                    $row->Dismissal_status = 'Resolved';
                    $row->save();
                    $closed++;
                }
            });
        return $closed;
    }

    /** Hide rows snoozed until a later time (snoozed_until in the future). */
    public function scopeNotSnoozed($query)
    {
        return $query->where(fn ($q) => $q->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now()));
    }

    /** Audit one manual action on a breach (compliance_events): who, when, why. $actedBy = resort_admins.id. */
    public static function audit(self $row, string $action, ?string $reason, ?int $actedBy, $until = null): void
    {
        \Illuminate\Support\Facades\DB::table('compliance_events')->insert([
            'resort_id' => $row->resort_id, 'compliance_id' => $row->id, 'action' => $action, 'reason' => $reason,
            'until' => $until, 'acted_by' => $actedBy, 'created_at' => now(),
        ]);
    }

    protected static function booted(): void
    {
        static::creating(function (self $c) {
            if (trim((string) $c->severity_ai) === '') {
                $c->severity_ai = self::defaultSeverity($c->compliance_breached_name);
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
    /**
     * Get the employee associated with the compliance.
     */
    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}

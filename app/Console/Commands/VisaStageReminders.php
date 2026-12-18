<?php

namespace App\Console\Commands;

use App\Helpers\Common;
use App\Models\Employee;
use App\Services\Policy\PolicyResolver;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Multi-stage visa document reminders (policy visa.reminder_stages, e.g. [90,60,30,15]). For every active expat and
 * document, the nearest stage already reached is sent once (visa_reminder_logs keeps one row per document + expiry +
 * stage), to the employee and HR. A missed day doesn't lose a reminder; a skipped-over earlier stage is not sent late.
 * Resorts with no stages keep only the single-stage Daily:CheckVisaExpiryReminders.
 */
class VisaStageReminders extends Command
{
    protected $signature = 'visa:stage-reminders {resort? : one resort id}';
    protected $description = 'Send 90/60/30/15-day visa document expiry reminders (from the visa.reminder_stages policy), once per stage';

    /** Common::visaDocumentDates() category => label. */
    public const DOCUMENTS = ['Visa' => 'Visa', 'Work_Permit_Card' => 'Work Permit', 'Insurance' => 'Medical Insurance', 'Medical_Report' => 'Work Permit Medical', 'Passport_Copy' => 'Passport'];

    public function handle(): int
    {
        $today = Carbon::today();
        $sent = 0;
        $resortIds = $this->argument('resort') ? [(int) $this->argument('resort')]
            : DB::table('policy_values')->where('policy_key', 'visa.reminder_stages')->distinct()->pluck('resort_id')->map(fn ($id) => (int) $id)->all();

        foreach ($resortIds as $resortId) {
            $stages = self::stages($resortId);
            if (!$stages || !Common::moduleEnabled($resortId, 'visa')) {
                continue;
            }
            $hrIds = Common::getResortHrEmployeeIds($resortId);
            $employees = Employee::with('resortAdmin')->where('resort_id', $resortId)->where('residency_type', 'expat')
                ->where(fn ($q) => $q->whereNull('status')->orWhereIn('status', ['Active', 'Probationary']))->get();

            foreach ($employees as $employee) {
                foreach (self::DOCUMENTS as $category => $label) {
                    $expiry = Common::visaDocumentDates($employee, $category)['expiry_date'] ?? null;
                    if (!$expiry) {
                        continue;
                    }
                    $daysLeft = (int) $today->diffInDays(Carbon::parse($expiry), false);
                    $stage = collect($stages)->filter(fn ($s) => $daysLeft >= 0 && $daysLeft <= $s)->min();
                    if ($stage === null) {
                        continue;
                    }
                    $logged = DB::table('visa_reminder_logs')->insertOrIgnore([
                        'resort_id' => $resortId, 'employee_id' => $employee->id, 'document' => $category, 'expiry_date' => $expiry,
                        'stage' => $stage, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    if (!$logged) {
                        continue;
                    }
                    $sent += $this->notify($resortId, $employee, $label, $expiry, $daysLeft, $hrIds);
                }
            }
        }
        $this->info("Visa stage reminders sent: {$sent}");
        return 0;
    }

    /** The resort's stages, biggest first; [] = multi-stage reminders off. */
    public static function stages(int $resortId): array
    {
        try {
            $stages = (array) PolicyResolver::get('visa.reminder_stages', null, null, $resortId);
        } catch (\Throwable $e) {
            return [];
        }
        $stages = array_values(array_unique(array_filter(array_map('intval', $stages), fn ($d) => $d > 0)));
        rsort($stages);
        return $stages;
    }

    private function notify(int $resortId, Employee $employee, string $label, string $expiry, int $daysLeft, array $hrIds): int
    {
        $name = trim(optional($employee->resortAdmin)->first_name . ' ' . optional($employee->resortAdmin)->last_name) ?: "Employee #{$employee->id}";
        $date = Common::formatDate($expiry);
        $title = "{$label} Expiry Reminder";
        $count = 0;
        foreach ([[[(int) $employee->id], "Your {$label} expires on {$date} ({$daysLeft} days remaining). Please action it."],
                  [array_values(array_diff(array_map('intval', $hrIds), [(int) $employee->id])), "{$name}'s {$label} expires on {$date} ({$daysLeft} days remaining)."]] as [$ids, $message]) {
            if (!$ids) {
                continue;
            }
            try {
                Common::notifyEmployees($resortId, $ids, $title, $message, 'Visa', $employee->id);
                $count += count($ids);
            } catch (\Throwable $e) {
                \Log::warning("visa stage reminder failed (resort {$resortId}, employee {$employee->id}): " . $e->getMessage());
            }
        }
        return $count;
    }
}

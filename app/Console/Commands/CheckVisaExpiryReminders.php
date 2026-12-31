<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use App\Helpers\Common;
use App\Models\Employee;
use App\Models\VisaConfigReminder;
use App\Models\WorkPermit;
use App\Models\QuotaSlotRenewal;

/**
 * Visa expiry reminders (rule 6, audit H7 / H8 / M5). From the configured number of days before
 * expiry a document is reminded, then again every 7 days until it is renewed or paid; once expired,
 * HR keeps being reminded weekly as Expired. The window is "expiry <= today + N", so a missed day or
 * a later change of N loses nothing. visa_reminder_logs records each send (document "daily:<module>",
 * the expiry, and the day as stage) so a double run on one day, or a run within 7 days, sends nothing.
 * Only expats on a permanent type who have not left (Employee::visaCovered, rules 7 and 9).
 */
class CheckVisaExpiryReminders extends Command
{
    protected $signature = 'Daily:CheckVisaExpiryReminders';
    protected $description = 'Send visa document expiry reminders per resort VisaConfigReminder settings (to employee + HR).';

    /** Reminder module => Common::visaDocumentDates() category (documents; fees are read from their rows). */
    private const DOCUMENTS = ['Visa' => 'Visa', 'Insurance' => 'Insurance', 'Medical' => 'Medical_Report', 'Passport' => 'Passport_Copy'];

    public function handle()
    {
        $today = Carbon::today();

        $reminders = VisaConfigReminder::all();
        if ($reminders->isEmpty()) {
            $this->info('No VisaConfigReminder rows found.');
            return 0;
        }

        $sentCount = 0;

        foreach ($reminders as $config) {
            $resortId = (int) $config->resort_id;
            $hrRecipientIds = Common::getResortHrEmployeeIds($resortId);
            // Multi-stage reminders on (visa.reminder_stages): visa:stage-reminders covers the document expiries; fee due dates stay here.
            $staged = (bool) VisaStageReminders::stages($resortId);

            $checks = [
                ['module' => 'Visa',                'flag' => 'Visa_reminder',            'days' => $config->Visa,            'label' => 'Visa'],
                ['module' => 'Work Permit Fee',     'flag' => 'Work_Permit_Fee_reminder', 'days' => $config->Work_Permit_Fee, 'label' => 'Work Permit Fee'],
                ['module' => 'Slot Fee',            'flag' => 'Slot_Fee_reminder',        'days' => $config->Slot_Fee,        'label' => 'Quota Slot Fee'],
                ['module' => 'Insurance',           'flag' => 'Insurance_reminder',       'days' => $config->Insurance,       'label' => 'Medical International Insurance'],
                ['module' => 'Medical',             'flag' => 'Medical_reminder',         'days' => $config->Medical,         'label' => 'Work Permit Medical Test'],
                ['module' => 'Passport',            'flag' => 'Passport_reminder',        'days' => $config->Passport,        'label' => 'Passport'],
            ];

            $employees = null; // loaded once per organization, only when a check is on

            foreach ($checks as $c) {
                if ($staged && isset(self::DOCUMENTS[$c['module']])) {
                    continue;
                }
                if (($config->{$c['flag']} ?? null) !== 'Active') {
                    continue;
                }
                $days = (int) $c['days'];
                if ($days <= 0) {
                    continue;
                }
                $cutoff = $today->copy()->addDays($days);
                $employees ??= Employee::with('resortAdmin')->where('resort_id', $resortId)->visaCovered()->get();

                foreach ($employees as $employee) {
                    $expiry = $this->dueDate($employee, $c['module'], $cutoff);
                    if (!$expiry || Carbon::parse($expiry)->gt($cutoff)) {
                        continue;
                    }
                    if (!$this->claimWeeklySlot($resortId, (int) $employee->id, $c['module'], $expiry, $today)) {
                        continue;
                    }
                    $sentCount += $this->dispatchReminder($resortId, $employee, $c['label'], $expiry, $today, $hrRecipientIds);
                }
            }
        }

        $this->info("Visa expiry reminders processed. Notifications dispatched: {$sentCount}");
        return 0;
    }

    /**
     * The date to remind about: a document's current expiry (the screens' own rule,
     * Common::visaDocumentDates — passport dates in any stored format), or a fee's
     * earliest Unpaid due date. A renewed document has a later expiry, a paid fee
     * has no Unpaid row, so both fall out on their own.
     */
    private function dueDate(Employee $employee, string $module, Carbon $cutoff): ?string
    {
        if (isset(self::DOCUMENTS[$module])) {
            return Common::visaDocumentDates($employee, self::DOCUMENTS[$module])['expiry_date'] ?? null;
        }
        $model = $module === 'Work Permit Fee' ? WorkPermit::class : QuotaSlotRenewal::class;
        $due = $model::where('resort_id', $employee->resort_id)->where('employee_id', $employee->id)
            ->where('Status', 'Unpaid')->where('Amt', '>', 0)->whereNotNull('Due_Date')
            ->whereDate('Due_Date', '<=', $cutoff->toDateString())
            ->orderBy('Due_Date')->value('Due_Date');
        return $due ? Carbon::parse($due)->toDateString() : null;
    }

    /** True (and logged) when this document was not reminded in the last 7 days. */
    private function claimWeeklySlot(int $resortId, int $employeeId, string $module, string $expiry, Carbon $today): bool
    {
        $document = 'daily:' . $module;
        $recent = DB::table('visa_reminder_logs')
            ->where('resort_id', $resortId)->where('employee_id', $employeeId)
            ->where('document', $document)->where('expiry_date', $expiry)
            ->where('created_at', '>', $today->copy()->subDays(6)->startOfDay())
            ->exists();
        if ($recent) {
            return false;
        }
        // stage = the day number, so the unique key also stops a second run on the same day.
        return (bool) DB::table('visa_reminder_logs')->insertOrIgnore([
            'resort_id' => $resortId, 'employee_id' => $employeeId, 'document' => $document, 'expiry_date' => $expiry,
            'stage' => (int) Carbon::create(2000, 1, 1)->diffInDays($today, true) % 65535,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function dispatchReminder($resortId, Employee $employee, string $label, string $expiryDate, Carbon $today, array $hrRecipientIds): int
    {
        $empName = trim(optional($employee->resortAdmin)->first_name . ' ' . optional($employee->resortAdmin)->last_name);
        $who = $empName !== '' ? $empName : "Employee #{$employee->id}";
        $expiryFormatted = Common::formatDate($expiryDate);
        $daysLeft = (int) $today->diffInDays(Carbon::parse($expiryDate), false);

        $recipients = [];
        if ($daysLeft < 0) {
            // Expired: HR keeps being reminded every week until it is renewed or paid.
            $title = "{$label} Expired";
            $hrMsg = "{$who}'s {$label} expired on {$expiryFormatted} (" . abs($daysLeft) . " days ago) and is not yet renewed.";
        } else {
            $title = "{$label} Expiry Reminder";
            $hrMsg = "{$who}'s {$label} expires on {$expiryFormatted} ({$daysLeft} days remaining).";
            $recipients[(int) $employee->id] = "Your {$label} expires on {$expiryFormatted} ({$daysLeft} days remaining). Please action it.";
        }
        foreach ($hrRecipientIds as $hrId) {
            $hrId = (int) $hrId;
            if (!isset($recipients[$hrId])) {
                $recipients[$hrId] = $hrMsg;
            }
        }

        $count = 0;
        foreach ($recipients as $recipientId => $message) {
            try {
                Common::notifyEmployees($resortId, [$recipientId], $title, $message, 'Visa', $employee->id);
                $count++;
            } catch (\Throwable $e) {
                \Log::warning("Visa reminder dispatch failed for resort {$resortId}, recipient {$recipientId}: " . $e->getMessage());
            }
        }

        return $count;
    }
}

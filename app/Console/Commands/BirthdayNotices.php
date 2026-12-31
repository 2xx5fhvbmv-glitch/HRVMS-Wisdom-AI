<?php

namespace App\Console\Commands;

use App\Helpers\Common;
use App\Models\Employee;
use App\Models\ResortNotification;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Module 15 M6 (rule 8): each morning, one birthday notice to the working colleagues of every working employee whose
 * birthday it is (the person themselves excluded). The web button uses the same send, so it is refused on any other
 * day and cannot repeat a notice already sent today.
 */
class BirthdayNotices extends Command
{
    protected $signature = 'people:birthday-notices';

    protected $description = 'Tell working colleagues whose birthday it is today (once a day).';

    public function handle(): int
    {
        $today = Carbon::today();
        $sent = 0;
        Employee::whereIn('status', Employee::LOGIN_ALLOWED_STATUSES)
            ->whereNotNull('dob')
            ->whereMonth('dob', $today->month)->whereDay('dob', $today->day)
            ->with('resortAdmin')
            ->each(function ($e) use (&$sent) {
                if (self::send($e) === 'sent') {
                    $sent++;
                }
            });
        $this->info("Birthday notices sent: {$sent}");
        return 0;
    }

    /** 'sent' | 'not_birthday' | 'already_sent' | 'not_working' */
    public static function send(Employee $employee): string
    {
        if (!in_array($employee->status, Employee::LOGIN_ALLOWED_STATUSES, true)) {
            return 'not_working';
        }
        $dob = $employee->dob ? rescue(fn () => Carbon::parse($employee->dob), null, false) : null;
        if (!$dob || $dob->format('m-d') !== now()->format('m-d')) {
            return 'not_birthday';
        }
        $already = ResortNotification::where('resort_id', $employee->resort_id)->where('module', 'Birthday')
            ->where('request_id', $employee->id)->whereDate('created_at', Carbon::today())->exists();
        if ($already) {
            return 'already_sent';
        }
        $name = optional($employee->resortAdmin)->full_name ?: 'a colleague';
        $colleagues = Employee::where('resort_id', $employee->resort_id)->where('id', '!=', $employee->id)
            ->whereIn('status', Employee::LOGIN_ALLOWED_STATUSES)->pluck('id')->all();
        Common::notifyEmployees($employee->resort_id, $colleagues, 'Birthday Notification',
            "🎉 Today is the birthday of: {$name}! 🎂 Wish them a great day!", 'Birthday', $employee->id);
        return 'sent';
    }
}

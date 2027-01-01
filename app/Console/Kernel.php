<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use App\Console\Commands\DisableAdvertismentExpiredLinks;
use App\Console\Commands\SurveychangeStatus;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // $schedule->command('weekly:plan_rollover')->weeklyOn(1, '00:00');
        // $schedule->command('links:JobAdvertisment-disable-expired')->everyMinute();
        // Was 'learning:update-status' — no such command, so training statuses never updated.
        $schedule->command('training:update-status')->dailyAt("00:00");
        $schedule->command('links:JobAdvertisment-disable-expired')->dailyAt("00:00");
        $schedule->command('links:survey-change-status')->dailyAt("00:00");
        $schedule->command('links:survey-reminder-notification')->dailyAt('09:00');
        $schedule->command('incident:send-meeting-reminders')->dailyAt('09:00');
        $schedule->command('wisdom:sync-policies')->hourly()->withoutOverlapping();
        $schedule->command('sos:escalate')->everyMinute()->withoutOverlapping(); // SOS rule 2: unanswered alert -> Security staff + HR head
        $schedule->command('files:purge-ai-sort')->dailyAt('03:20')->withoutOverlapping(); // Wave C: unfiled bulk-sort uploads (may be passports) live 24h at most
        $schedule->command('applicants:purge-data')->dailyAt('03:30')->withoutOverlapping(); // TA audit C1: applicant data past retention/consent, or consent refused
        $schedule->command('announcements:publish-scheduled')->hourly(); // was daily (midnight): one scheduled for today waited a day
        $schedule->command('links:calendar-push-notification')->everyFiveMinutes()->withoutOverlapping(); // Module 15 H4: event reminders
        $schedule->command('people:birthday-notices')->dailyAt('08:30')->withoutOverlapping(); // Module 15 M6: one birthday notice a day
        $schedule->command('notifications:prune')->dailyAt('03:40')->withoutOverlapping(); // Module 15 M5: read/hidden older than 90 days
        $schedule->command('monthly-check-in:update-status')->hourly();
        $schedule->command('performance:cycle-daily')->dailyAt('09:10')->withoutOverlapping(); // Performance M3/M7: cycle status from dates + review-window reminders
        $schedule->command('links:onboarding-new-emp-hire-notification')->dailyAt('09:00');
        // QA M5-L2: weekly:CheckExtraHours / Daily:CheckExtraHours no longer scheduled — they read the week/day that had
        // just begun and never recorded a breach; ComplianceController runs the working-hours and break checks.
        // Daily (was monthly) so a renewed visa's breach closes itself the next morning; the command skips duplicates.
        $schedule->command('Monthly:CheckEveryVisaModule')->dailyAt('07:00');
        $schedule->command('Daily:CheckVisaExpiryReminders')->dailyAt('09:00');
        $schedule->command('visa:stage-reminders')->dailyAt('09:05')->withoutOverlapping(); // no-op for resorts without visa.reminder_stages
        // Guardrail #2 from docs/notification-guardrails.md — surfaces push
        // failures (bad FCM creds, JWT/OAuth errors, silently-dropped
        // wrong-id-domain recipients) that otherwise just sit in the log.
        $schedule->command('notifications:failure-digest')->dailyAt('08:00');
        $schedule->command('Daily:CheckDepositRefundReminders')->dailyAt('09:15');
        $schedule->command('accommodation:escalation-reminder')->dailyAt('09:30');
        $schedule->command('accommodation:notify-maintenance-hold-expiry')->dailyAt('09:35');
        $schedule->command('learning:probation-reminders')->dailyAt('09:40');
        $schedule->command('people:probation-reminders')->dailyAt('09:42')->withoutOverlapping(); // probation review task N days (policy) before the end
        $schedule->command('rules:daily-events')->dailyAt('06:30')->withoutOverlapping(); // Advanced Rules: document expiring / attendance anomaly (no-op without rules)
        // Command is named CheckHourly — was wired to everyMinute(), spawning
        // 60 extra cron PHP processes (each a new DB connection) per hour to
        // redundantly re-run the same 48h compliance check. Matches the
        // command's own declared cadence now.
        $schedule->command('CheckHourly:IncidentCompliance')->hourly();
        // Day-of transfer notifications + apply the employee profile move
        // when an Approved transfer's effective_date arrives.
        $schedule->command('transfers:notify-effective')->dailyAt('06:00');
        // Resignation housekeeping — when last_working_day arrives, flip
        // the employee to Inactive AND free their manning seat (-1 filled
        // / +1 vacant) so the Workforce Manning numbers stay honest.
        $schedule->command('employees:apply-last-working-day')->dailyAt('06:15');
        // Ask HR (Yes / Keep) to vacate units held by Inactive employees
        // with FFS finalized; Keep is re-asked every 3 days.
        $schedule->command('accommodation:release-follow-up')->dailyAt('09:00');
        // Day-of promotion notifications + apply the employee position/rank/
        // salary update when an Approved promotion's effective_date arrives.
        $schedule->command('promotions:notify-effective')->dailyAt('06:20');
        // Day-of salary-increment apply — flips employee.basic_salary +
        // related fields when an Approved increment's effective_date
        // arrives. Idempotent via people_salary_increment.effective_day_applied_at.
        $schedule->command('salary-increment:apply-effective')->dailyAt('06:25');
        // P-03 — mobile payslip downloads write a PDF to storage that
        // nothing ever cleaned up; sweep anything older than an hour.
        $schedule->command('payroll:cleanup-payslip-pdfs')->hourly();
        $schedule->command('filemanagement:cleanup-temp-files')->hourly();
        // F6 task module: day-before reminders + one overdue alert for high/urgent tasks.
        $schedule->command('tasks:remind')->dailyAt('08:30');
        $schedule->command('grievance:remind-overdue')->dailyAt('08:45')->withoutOverlapping(); // Grievance N3: due date -> HR once, category's escalation days later -> GM once
        $schedule->command('shop:expire-consents')->dailyAt('01:30')->withoutOverlapping(); // Shop N3: unanswered for 7 days
        // A1 leave approval SLA: remind the approver once, then tell the HR head once (never auto-approves).
        $schedule->command('leave:sla-escalate')->hourly()->withoutOverlapping();
        // Wave B: nightly compliance run, stored calendar events, report distribution, HR ticket SLA, billing.
        $schedule->command('compliance:run-nightly')->dailyAt('02:00')->withoutOverlapping();
        $schedule->command('calendar:sync')->hourly()->withoutOverlapping();
        $schedule->command('reports:distribute')->everyFifteenMinutes()->withoutOverlapping();
        $schedule->command('hr-tickets:sla')->hourly()->withoutOverlapping();
        $schedule->command('billing:generate-invoices')->monthlyOn(1, '05:00')->withoutOverlapping();
        $schedule->command('billing:remind-unpaid')->dailyAt('10:00')->withoutOverlapping();



    }
    


    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');


    }
}

<?php

namespace App\Console\Commands;

use App\Services\Reports\ReportDistribution;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Runs every due report schedule (report_schedules.next_run_at reached), archives the file and emails the recipients. */
class DistributeScheduledReports extends Command
{
    protected $signature = 'reports:distribute';
    protected $description = 'Run due scheduled reports and email them to their recipients';

    public function handle(): int
    {
        $due = DB::table('report_schedules')->where('active', true)->whereNotNull('next_run_at')->where('next_run_at', '<=', now())->get();
        foreach ($due as $schedule) {
            // Move the schedule on first, so a slow or failing report is never picked up twice.
            DB::table('report_schedules')->where('id', $schedule->id)->update([
                'next_run_at' => ReportDistribution::nextRun($schedule->frequency, now()), 'last_run_at' => now(), 'updated_at' => now(),
            ]);
            $runId = ReportDistribution::run($schedule);
            $this->info("Schedule {$schedule->id}: run {$runId} " . DB::table('report_runs')->where('id', $runId)->value('status') . '.');
        }
        return self::SUCCESS;
    }
}

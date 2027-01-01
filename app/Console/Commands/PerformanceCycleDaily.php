<?php

namespace App\Console\Commands;

use App\Helpers\Common;
use App\Models\PerformaChildCycle;
use App\Models\PerformanceCycle;
use Illuminate\Console\Command;

/**
 * Performance rules 2 and 10 (audit Module 17, M3 + M7):
 *  - moves each cycle's status with its dates (Pending -> OnGoing -> Close;
 *    Cancelled is never touched);
 *  - when a cycle has Reminders ON, reminds employees / managers who have not
 *    finished, 3 days before and on the last day of their review window.
 * Runs once a day, so each person gets at most one reminder per cycle per day.
 */
class PerformanceCycleDaily extends Command
{
    protected $signature = 'performance:cycle-daily';
    protected $description = 'Move performance cycle status with its dates and send review-window reminders';

    public function handle()
    {
        $today = now()->toDateString();
        $inThree = now()->addDays(3)->toDateString();

        $base = PerformanceCycle::where('status', '!=', 'Cancelled');
        $moved = (clone $base)->whereDate('Start_Date', '>', $today)->where('status', '!=', 'Pending')->update(['status' => 'Pending'])
            + (clone $base)->whereDate('Start_Date', '<=', $today)->whereDate('End_Date', '>=', $today)->where('status', '!=', 'OnGoing')->update(['status' => 'OnGoing'])
            + (clone $base)->whereDate('End_Date', '<', $today)->where('status', '!=', 'Close')->update(['status' => 'Close']);

        $sent = 0;
        $cycles = PerformanceCycle::where('status', '!=', 'Cancelled')
            ->where('CycleReminders', 'ON')
            ->where(function ($q) use ($today, $inThree) {
                $q->whereIn('Self_Activity_End_Date', [$today, $inThree])
                  ->orWhereIn('Manager_Activity_End_Date', [$today, $inThree]);
            })
            ->get();

        foreach ($cycles as $cycle) {
            try {
                $children = PerformaChildCycle::where('Parent_cycle_id', $cycle->id)->get();

                $selfEnd = $cycle->Self_Activity_End_Date ? \Carbon\Carbon::parse($cycle->Self_Activity_End_Date)->toDateString() : null;
                if (in_array($selfEnd, [$today, $inThree], true)) {
                    $ids = $children->where('self_review_status', 'pending')
                        ->map(fn ($c) => Common::resolveEmpMainIdToNumeric($c->Emp_main_id, $cycle->resort_id))
                        ->filter()->map(fn ($v) => (int) $v)->unique()->values()->all();
                    if ($ids) {
                        Common::notifyEmployees($cycle->resort_id, $ids, 'Self Review Reminder',
                            'Your self review for "' . $cycle->Cycle_Name . '" is due ' . ($selfEnd === $today ? 'today' : 'in 3 days') . '.',
                            'Performance', $cycle->id, 'appraisal-self-review-reminder');
                        $sent += count($ids);
                    }
                }

                $mgrEnd = $cycle->Manager_Activity_End_Date ? \Carbon\Carbon::parse($cycle->Manager_Activity_End_Date)->toDateString() : null;
                if (in_array($mgrEnd, [$today, $inThree], true)) {
                    $ids = $children->where('manager_review_status', 'pending')
                        ->pluck('Manager_id')->filter()->map(fn ($v) => (int) $v)->unique()->values()->all();
                    if ($ids) {
                        Common::notifyEmployees($cycle->resort_id, $ids, 'Manager Review Reminder',
                            'Team reviews for "' . $cycle->Cycle_Name . '" are due ' . ($mgrEnd === $today ? 'today' : 'in 3 days') . '.',
                            'Performance', $cycle->id, 'appraisal-manager-review-reminder');
                        $sent += count($ids);
                    }
                }
            } catch (\Throwable $e) {
                \Log::warning('performance:cycle-daily reminder failed for cycle ' . $cycle->id . ': ' . $e->getMessage());
            }
        }

        $this->info("Cycles moved: {$moved}; reminders sent: {$sent}.");
        return 0;
    }
}

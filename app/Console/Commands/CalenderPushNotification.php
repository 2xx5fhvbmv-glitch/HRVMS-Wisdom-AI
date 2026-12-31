<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Events;
use App\Models\ChildEvents;
use App\Helpers\Common;
use Carbon\Carbon;

/**
 * Module 15 H4 (rule 3): event reminders — 1 hour, 1 day or 1 week before (events.reminder), to every invited
 * person and the creator, once (events.reminder_sent_at, cleared when the event moves), never for a cancelled event.
 * Was unfinished debug code (print_r + exit), unscheduled, and matched a value format the column could not hold.
 */
class CalenderPushNotification extends Command
{
    protected $signature = 'links:calendar-push-notification';

    protected $description = 'Send the 1-hour / 1-day / 1-week reminders of calendar events';

    const OFFSETS = ['1h' => 60, '1d' => 1440, '1w' => 10080]; // minutes before the event

    public function handle()
    {
        $now = Carbon::now();
        $sent = 0;

        Events::where('status', 'accept')
            ->whereIn('reminder', array_keys(self::OFFSETS))
            ->whereNull('reminder_sent_at')
            ->whereBetween('date', [$now->toDateString(), $now->copy()->addDays(8)->toDateString()])
            ->get()
            ->each(function ($event) use ($now, &$sent) {
                $at = Carbon::parse($event->getRawOriginal('date') . ' ' . $event->time);
                if ($at->lte($now) || $now->lt($at->copy()->subMinutes(self::OFFSETS[$event->reminder]))) {
                    return; // already started, or not yet inside its reminder window
                }
                $people = ChildEvents::where('event_id', $event->id)->pluck('employee_id')->push($event->created_by)->filter()->unique()->values()->all();
                Events::where('id', $event->id)->update(['reminder_sent_at' => $now]); // once, even if a push fails
                try {
                    Common::notifyEmployees($event->resort_id, $people, 'Upcoming event: ' . $event->title,
                        $event->title . ' starts on ' . $at->format('d M Y') . ' at ' . $at->format('H:i') . '.',
                        'Calendar', $event->id, 'calendar-event-created');
                    $sent++;
                } catch (\Throwable $e) {
                    \Log::warning("Event reminder {$event->id} failed: " . $e->getMessage());
                }
            });

        $this->info("Event reminders sent: {$sent}");
        return 0;
    }
}

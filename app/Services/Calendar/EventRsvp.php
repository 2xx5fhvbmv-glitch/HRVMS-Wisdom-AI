<?php

namespace App\Services\Calendar;

use App\Helpers\Common;
use Illuminate\Support\Facades\DB;

/** RSVP of one invitee (child_events row) to an org event; the event's creator is told. Shared by web and mobile. */
class EventRsvp
{
    public const STATUSES = ['accepted', 'declined', 'maybe'];

    /** Returns false when the employee was not invited to this event of their resort. */
    public static function respond(int $resortId, int $eventId, int $employeeId, string $status): bool
    {
        $event = DB::table('events')->where('resort_id', $resortId)->where('id', $eventId)->first(['id', 'title', 'created_by']);
        $updated = $event ? DB::table('child_events')->where('resort_id', $resortId)->where('event_id', $eventId)
            ->where('employee_id', $employeeId)->update(['rsvp_status' => $status, 'rsvp_at' => now(), 'updated_at' => now()]) : 0;
        if (!$updated) {
            return false;
        }
        if ($event->created_by && (int) $event->created_by !== $employeeId) {
            try {
                $name = DB::table('employees as e')->join('resort_admins as a', 'a.id', '=', 'e.Admin_Parent_id')
                    ->where('e.id', $employeeId)->selectRaw("TRIM(CONCAT(a.first_name, ' ', a.last_name)) as n")->value('n');
                Common::notifyEmployees($resortId, [(int) $event->created_by], 'Event RSVP', "{$name} {$status} \"{$event->title}\".", 'Calendar', $eventId, 'calendar-event');
            } catch (\Throwable $e) {
                \Log::warning('Event RSVP notification failed: ' . $e->getMessage());
            }
        }
        return true;
    }
}

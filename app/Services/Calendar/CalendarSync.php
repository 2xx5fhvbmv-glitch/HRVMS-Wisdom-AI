<?php

namespace App\Services\Calendar;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Wave B: stores a resort's system calendar events in calendar_events (read by the web calendar) instead of computing
 * them on every read. Same sources the mobile calendar (API\CalendarController::eventsCalender) reads — approved leave,
 * public holidays, org events — plus duty-roster shifts and accommodation maintenance. A run replaces every stored event
 * overlapping the window, so it is idempotent; `calendar:sync` runs it hourly.
 */
class CalendarSync
{
    public static function syncResort(int $resortId, Carbon $from, Carbon $to): int
    {
        [$f, $t] = [$from->toDateString(), $to->toDateString()];
        $depts = DB::table('employees')->where('resort_id', $resortId)->pluck('Dept_id', 'id');
        $now = now();
        $rows = [];
        $add = function (?int $empId, string $type, int $id, string $title, string $start, string $end, ?string $st = null, ?string $et = null, ?string $status = null)
            use (&$rows, $resortId, $depts, $now) {
            $rows[] = [
                'resort_id' => $resortId, 'employee_id' => $empId, 'dept_id' => $empId ? ($depts[$empId] ?? null) : null,
                'source_type' => $type, 'source_id' => $id, 'title' => mb_substr($title, 0, 255), 'start_date' => $start, 'end_date' => $end,
                'start_time' => $st, 'end_time' => $et, 'status' => $status, 'created_at' => $now, 'updated_at' => $now,
            ];
        };

        DB::table('employees_leaves as l')->leftJoin('leave_categories as c', 'c.id', '=', 'l.leave_category_id')
            ->where('l.resort_id', $resortId)->where('l.status', 'Approved')->where('l.from_date', '<=', $t)->where('l.to_date', '>=', $f)
            ->get(['l.id', 'l.emp_id', 'l.from_date', 'l.to_date', 'c.leave_type'])
            ->each(fn ($l) => $add((int) $l->emp_id, 'leave', $l->id, ($l->leave_type ?: 'Leave'), $l->from_date, $l->to_date, null, null, 'Approved'));

        DB::table('resortholidays')->where('resort_id', $resortId)->whereBetween('PublicHolidaydate', [$f, $t])
            ->get(['id', 'PublicHolidaydate', 'PublicHolidayName'])
            ->each(fn ($h) => $add(null, 'holiday', $h->id, trim((string) $h->PublicHolidayName) ?: 'Public holiday', $h->PublicHolidaydate, $h->PublicHolidaydate));

        DB::table('duty_roster_entries as d')->leftJoin('shift_settings as s', 's.id', '=', 'd.Shift_id')
            ->where('d.resort_id', $resortId)->whereBetween('d.date', [$f, $t])->whereNotIn('d.Status', ['DayOff'])
            ->get(['d.id', 'd.Emp_id', 'd.date', 'd.CheckingTime', 'd.CheckingOutTime', 'd.Status', 's.ShiftName'])
            ->each(fn ($d) => $add((int) $d->Emp_id, 'shift', $d->id, 'Shift' . ($d->ShiftName ? ': ' . $d->ShiftName : ''), $d->date, $d->date, $d->CheckingTime, $d->CheckingOutTime, $d->Status));

        DB::table('maintanace_requests')->where('resort_id', $resortId)->whereNotIn('Status', ['Closed'])->whereBetween('date', [$f, $t])
            ->get(['id', 'Raised_By', 'date', 'start_time', 'end_time', 'descriptionIssues', 'Status'])
            ->each(fn ($m) => $add($m->Raised_By ? (int) $m->Raised_By : null, 'maintenance', $m->id, 'Maintenance: ' . $m->descriptionIssues, $m->date, $m->date, $m->start_time, $m->end_time, $m->Status));

        $events = DB::table('events')->where('resort_id', $resortId)->where('status', 'accept')->whereBetween('date', [$f, $t])
            ->get(['id', 'title', 'date', 'time', 'events_for', 'created_by']);
        $invitees = DB::table('child_events')->where('resort_id', $resortId)->whereIn('event_id', $events->pluck('id'))
            ->get(['event_id', 'employee_id'])->groupBy('event_id');
        foreach ($events as $e) {
            $people = collect($invitees->get($e->id, []))->pluck('employee_id')->push($e->created_by)->filter()->unique();
            foreach ($people as $empId) {
                $add((int) $empId, 'event', $e->id, $e->title, $e->date, $e->date, $e->time);
            }
        }

        return DB::transaction(function () use ($resortId, $f, $t, $rows) {
            DB::table('calendar_events')->where('resort_id', $resortId)->where('start_date', '<=', $t)->where('end_date', '>=', $f)->delete();
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('calendar_events')->insert($chunk);
            }
            return count($rows);
        });
    }
}

<?php

namespace App\Http\Controllers\Resorts\Calendar;

use App\Helpers\Common;
use App\Http\Controllers\Controller;
use App\Services\Calendar\EventRsvp;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Wave B unified web calendar: reads the stored events (calendar_events, kept by `calendar:sync`). HR / full access
 * see the resort (optionally one department), managers (rank 1–4) their departments, everyone else their own events;
 * public holidays show to all. Org events carry the viewer's RSVP.
 */
class CalendarController extends Controller
{
    private const COLORS = ['leave' => '#f0ad4e', 'holiday' => '#d9534f', 'shift' => '#5bc0de', 'maintenance' => '#8e44ad', 'event' => '#2c7be5'];

    public function index()
    {
        $page_title = 'Calendar';
        $resortId = Auth::guard('resort-admin')->user()->resort_id;
        $scope = $this->deptScope();
        $departments = DB::table('resort_departments')->where('resort_id', $resortId)->where('status', 'active')
            ->when(is_array($scope), fn ($q) => $q->whereIn('id', $scope ?: [0]))->orderBy('name')->get(['id', 'name']);
        return view('resorts.calendar.index', compact('page_title', 'departments'));
    }

    public function events(Request $request)
    {
        $user = Auth::guard('resort-admin')->user();
        $employee = $user->GetEmployee;
        $from = Carbon::parse($request->query('start', now()->startOfMonth()))->toDateString();
        $to = Carbon::parse($request->query('end', now()->endOfMonth()))->toDateString();
        $scope = $this->deptScope();
        $types = array_intersect((array) $request->query('types', array_keys(self::COLORS)), array_keys(self::COLORS));

        $rows = DB::table('calendar_events as c')
            ->leftJoin('employees as e', 'e.id', '=', 'c.employee_id')
            ->leftJoin('resort_admins as a', 'a.id', '=', 'e.Admin_Parent_id')
            ->leftJoin('child_events as ce', function ($j) use ($employee) {
                $j->on('ce.event_id', '=', 'c.source_id')->where('c.source_type', 'event')->where('ce.employee_id', $employee->id ?? 0);
            })
            ->where('c.resort_id', $user->resort_id)
            ->where('c.start_date', '<=', $to)->where('c.end_date', '>=', $from)
            ->whereIn('c.source_type', $types)
            ->where(function ($q) use ($scope, $employee, $request) {
                $q->whereNull('c.employee_id');
                if ($scope === null) {
                    $q->orWhere(fn ($w) => $w->whereNotNull('c.employee_id')->when($request->filled('dept'), fn ($d) => $d->where('c.dept_id', (int) $request->query('dept'))));
                } else {
                    $q->orWhere('c.employee_id', $employee->id ?? 0)->orWhereIn('c.dept_id', $scope ?: [0]);
                }
            })
            ->when($request->boolean('mine'), fn ($q) => $q->where(fn ($w) => $w->whereNull('c.employee_id')->orWhere('c.employee_id', $employee->id ?? 0)))
            ->limit(5000)
            ->get(['c.*', 'a.first_name', 'a.last_name', 'ce.rsvp_status']);

        // An org event shows once per viewer, not once per invitee.
        $seen = [];
        $out = [];
        foreach ($rows as $r) {
            if ($r->source_type === 'event') {
                if (isset($seen[$r->source_id])) {
                    continue;
                }
                $seen[$r->source_id] = true;
            }
            $who = $r->employee_id && $r->source_type !== 'event' ? trim($r->first_name . ' ' . $r->last_name) : '';
            $timed = $r->start_time && preg_match('/^\d{1,2}:\d{2}/', $r->start_time) && $r->source_type !== 'leave';
            $out[] = [
                'id' => $r->source_type . '-' . $r->source_id . '-' . $r->employee_id,
                'title' => $r->title . ($who ? ' — ' . $who : ''),
                'start' => $r->start_date . ($timed ? 'T' . substr($r->start_time, 0, 5) : ''),
                'end' => $r->source_type === 'leave' || $r->end_date !== $r->start_date ? Carbon::parse($r->end_date)->addDay()->toDateString() : null,
                'allDay' => !$timed,
                'color' => self::COLORS[$r->source_type] ?? '#6c757d',
                'type' => $r->source_type,
                'event_id' => $r->source_type === 'event' ? $r->source_id : null,
                'rsvp' => $r->rsvp_status,
            ];
        }
        return response()->json($out);
    }

    public function rsvp(Request $request, $eventId)
    {
        $data = $request->validate(['status' => 'required|in:' . implode(',', EventRsvp::STATUSES)]);
        $user = Auth::guard('resort-admin')->user();
        $employee = $user->GetEmployee;
        if (!$employee || !EventRsvp::respond((int) $user->resort_id, (int) $eventId, (int) $employee->id, $data['status'])) {
            return response()->json(['success' => false, 'message' => 'You are not invited to this event.'], 404);
        }
        return response()->json(['success' => true, 'message' => 'Response saved.']);
    }

    /** null = whole resort; array = departments in view (managers); [] = own events only. */
    private function deptScope(): ?array
    {
        if (Common::hasFullDataAccess()) {
            return null;
        }
        $employee = Auth::guard('resort-admin')->user()->GetEmployee;
        return $employee && (int) $employee->rank >= 1 && (int) $employee->rank <= 4 ? (Common::getScopedDepartmentIds() ?: []) : [];
    }
}

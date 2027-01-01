<?php

namespace App\Http\Controllers\Resorts\Leave;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Auth;
use DB;
use Common;
use Config;
use Carbon\Carbon;
use App\Models\Resort;
use App\Models\Employee;
use App\Models\ResortAdmin;
use App\Models\EmployeeLeave;
use App\Models\LeaveCategory;
use App\Models\EmployeeLeaveStatus;
use App\Models\ResortDepartment;


class LeaveCalenadarController extends Controller
{
    public $resort;
    public $reporting_to;
    protected $underEmp_id=[];
    public function __construct()
    {
        $this->resort = Auth::guard('resort-admin')->user();
        if (!$this->resort) return;
        $reporting_to = $this->resort->getEmployee?->id ?? $this->resort->id;
        $this->reporting_to = $reporting_to;
        $this->underEmp_id = Common::getSubordinates($reporting_to);
    }
    public function index()
    {
        $page_title = 'Leave Calendar';
        $loggedInEmployee = $this->resort->getEmployee;

        if (!$loggedInEmployee) {
            abort(403, "Access Denied");
        }

        $rank = config('settings.Position_Rank');
        $current_rank = $loggedInEmployee->rank ?? null;
        $available_rank = $rank[$current_rank] ?? '';
        $isHOD = ($available_rank === "HOD");
        $isHR = ($available_rank === "HR");

        // Treat Human Resources HOD like HR (whole-resort visibility)
        $loggedInEmployeeId = $loggedInEmployee->id ?? null;
        // Verify-2 M5: exact HR aliases (Common::isHRDepartment), not name LIKE '%Human Resources%'.
        $isHRDeptHOD = $isHOD && $loggedInEmployee && Common::isHRDepartment($loggedInEmployee->Dept_id ?? null, $this->resort->resort_id);
        if ($isHRDeptHOD) {
            $isHR = true;
            $isHOD = false;
        }

        $leave_requests_query = DB::table('employees_leaves as el')
            ->join('employees as e', 'e.id', '=', 'el.emp_id')
            ->join('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
            ->join('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
            ->where('el.resort_id', $this->resort->resort_id);
            // Combined submissions (2 leave categories via the combine
            // feature) store one row per category, linked only via
            // employees_leaves.flag (see Common::groupCombinedLeaves()).
            // The calendar shows each category as its own colored event,
            // so both rows of a combined pair belong here — no flag
            // filtering (that used to hide one of the two categories).

        if (!$isHR) {
            if ($isHOD) {
                $leave_requests_query->where('e.Dept_id', $loggedInEmployee->Dept_id);
            } else {
                $leave_requests_query->where(function ($q) use ($loggedInEmployeeId) {
                    $q->whereIn('e.id', $this->underEmp_id)
                        ->orWhere('el.emp_id', $loggedInEmployeeId);
                });
            }
        }

        // Default: current month only for initial sidebar
        $monthStart = Carbon::now()->startOfMonth()->format('Y-m-d');
        $monthEnd = Carbon::now()->endOfMonth()->format('Y-m-d');
        $leave_requests_query->where('el.from_date', '<=', $monthEnd)
            ->where('el.to_date', '>=', $monthStart);

        $leaveRequests = $leave_requests_query->select(
            'el.*',
            'el.from_date as start',
            'el.to_date as end',
            'lc.leave_type as title',
            'lc.color as backgroundColor',
            'e.Emp_id as employee_id',
            'e.rank',
            'e.Admin_Parent_id',
            'el.status as leave_status',
            'ra.first_name as first_name',
            'ra.last_name as last_name',
            'ra.profile_picture',
            'rp.position_title as position',
            'rd.name as department',
            'lc.color as backgroundColor',
        )->orderBy('el.from_date', 'asc')->get();

        $calendarData = $leaveRequests->map(function ($leave) {
            return [
                'id' => $leave->id,
                'title' => "{$leave->title}",
                'employee_name' => "{$leave->first_name} {$leave->last_name}",
                'start' => $leave->start,
                'end' => $leave->end,
                'backgroundColor' => $leave->backgroundColor . '14',
                'textColor' => $leave->backgroundColor,
                'position' => $leave->position,
                'status' => $leave->status,
                'total_days' => $leave->total_days,
                'profile_picture' => Common::getResortUserPicture($leave->Admin_Parent_id)
            ];
        });
        return view('resorts.leaves.calendar.index', compact('page_title', 'calendarData'));
    }

    public function getLeaves(Request $request)
    {
        $loggedInEmployee = $this->resort->getEmployee;
        if (!$loggedInEmployee) 
        {
            abort(403, "Access Denied");
        }

        $rank = config('settings.Position_Rank');
        $current_rank = $loggedInEmployee->rank ?? null;
        $available_rank = $rank[$current_rank] ?? '';
        $isHOD = ($available_rank === "HOD");
        $isHR = ($available_rank === "HR");

        // Treat Human Resources HOD like HR (whole-resort visibility)
        $loggedInEmployeeId = $loggedInEmployee->id ?? null;
        // Verify-2 M5: exact HR aliases (Common::isHRDepartment), not name LIKE '%Human Resources%'.
        $isHRDeptHOD = $isHOD && $loggedInEmployee && Common::isHRDepartment($loggedInEmployee->Dept_id ?? null, $this->resort->resort_id);
        if ($isHRDeptHOD) {
            $isHR = true;
            $isHOD = false;
        }

        $leave_requests_query = DB::table('employees_leaves as el')
            ->join('employees as e', 'e.id', '=', 'el.emp_id')
            ->join('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
            ->join('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
            ->where('el.resort_id', $this->resort->resort_id);
            // No flag filtering — see index() above; each category of a
            // combined submission shows as its own event here.

        // if ($isHR) {
        //     $leave_requests_query->where('e.id', '!=', $loggedInEmployee->id); // Exclude HR's own requests
        //         // ->whereNotIn('e.rank', ['GM']); // Exclude higher hierarchy roles
        // }

        if (!$isHR) {
            if ($isHOD) {
                $leave_requests_query->where('e.Dept_id', $loggedInEmployee->Dept_id);
            } else {
                $leave_requests_query->where(function ($q) use ($loggedInEmployeeId) {
                    $q->whereIn('e.id', $this->underEmp_id)
                        ->orWhere('el.emp_id', $loggedInEmployeeId);
                });
            }
        }

        // Filter by visible date range (FullCalendar sends start, end); default current month
        // Month view: use 1st of month to last day of month (inclusive)
        $start = $request->query('start') ?: $request->input('start');
        $end = $request->query('end') ?: $request->input('end');
        try {
            if ($start && $end) {
                $startCarbon = Carbon::parse($start);
                $endCarbon = Carbon::parse($end);
                // If end is the 1st of a month (FullCalendar month view sends exclusive end), use last day of previous month
                if ((int) $endCarbon->format('d') === 1) {
                    $endCarbon = $endCarbon->copy()->subDay();
                }
                $startDate = $startCarbon->format('Y-m-d');
                $endDate = $endCarbon->format('Y-m-d');
                // When range spans a full month (start is 1st and end is last day of same month), normalize to exact month
                if ($startCarbon->day === 1 && $startCarbon->format('Y-m') === $endCarbon->format('Y-m')) {
                    $startDate = $startCarbon->startOfMonth()->format('Y-m-d');
                    $endDate = $startCarbon->endOfMonth()->format('Y-m-d');
                }
            } else {
                $startDate = Carbon::now()->startOfMonth()->format('Y-m-d');
                $endDate = Carbon::now()->endOfMonth()->format('Y-m-d');
            }
        } catch (\Exception $e) {
            $startDate = Carbon::now()->startOfMonth()->format('Y-m-d');
            $endDate = Carbon::now()->endOfMonth()->format('Y-m-d');
        }
        $leave_requests_query->where('el.from_date', '<=', $endDate)
            ->where('el.to_date', '>=', $startDate);

        $leaveRequests = $leave_requests_query->select(
            'el.*',
            'el.from_date as start',
            'el.to_date as end',
            'lc.leave_type as title',
            'lc.color as backgroundColor',
            'e.Emp_id as employee_id',
            'e.rank',
            'e.Admin_Parent_id',
            'el.status as leave_status',
            'ra.first_name as first_name',
            'ra.last_name as last_name',
            'ra.profile_picture',
            'rp.position_title as position',
            'rd.name as department',
            'lc.color as backgroundColor',
            'e.Dept_id as dept_id',
        )->orderBy('el.from_date', 'asc')->get();

        $conflicts = $this->leaveConflicts($leaveRequests);
        $calendarData = $leaveRequests->map(function ($leave) use ($conflicts) {
            return [
                'id' => $leave->id,
                'title' => "{$leave->title}",
                'employee_name' => "{$leave->first_name} {$leave->last_name}",
                'start' => $leave->start,
                'end' => Carbon::parse($leave->end)->addDay()->format('Y-m-d'),
                'backgroundColor' => $leave->backgroundColor . '14',
                'textColor' => $leave->backgroundColor,
                'position' => $leave->position ?? '',
                'status' => $leave->leave_status ?? $leave->status ?? '',
                'total_days' => $leave->total_days ?? 0,
                'profile_picture' => Common::getResortUserPicture($leave->Admin_Parent_id ?? 0),
                'conflict' => $conflicts[$leave->id] ?? null,
            ];
        });
        return response()->json($calendarData);
    }

    /**
     * Conflict markers, {leave id: reason}, among the leaves the user can see: the same employee booked twice for
     * overlapping days (the two halves of a combined leave share a flag and are not a clash), or at least
     * calendar.leave_overlap_threshold colleagues of the same department off at an overlapping time.
     * Rejected / cancelled leaves neither clash nor get marked.
     * ponytail: counts colleagues overlapping anywhere in the leave, not per day; O(n^2) over one visible range.
     */
    private function leaveConflicts($leaves): array
    {
        $threshold = max(1, (int) \App\Services\Policy\PolicyResolver::get('calendar.leave_overlap_threshold', null, null, (int) $this->resort->resort_id));
        $live = $leaves->reject(fn ($l) => in_array($l->leave_status, ['Rejected', 'Cancelled', 'Canceled'], true))->values();
        $conflicts = [];
        foreach ($live as $l) {
            $overlap = $live->filter(fn ($o) => $o->id !== $l->id && $o->from_date <= $l->to_date && $o->to_date >= $l->from_date);
            $notes = [];
            if ($overlap->contains(fn ($o) => $o->emp_id == $l->emp_id && !($l->flag && $o->flag == $l->flag))) {
                $notes[] = 'Overlaps another leave of the same employee';
            }
            $colleagues = $overlap->filter(fn ($o) => $o->emp_id != $l->emp_id && $o->dept_id == $l->dept_id)->unique('emp_id');
            if ($colleagues->count() >= $threshold) {
                $names = $colleagues->take(5)->map(fn ($o) => trim("{$o->first_name} {$o->last_name}"))->implode(', ');
                $notes[] = $colleagues->count() . " colleague(s) in {$l->department} also off: {$names}" . ($colleagues->count() > 5 ? ', ...' : '');
            }
            if ($notes) {
                $conflicts[$l->id] = implode('. ', $notes);
            }
        }
        return $conflicts;
    }
}
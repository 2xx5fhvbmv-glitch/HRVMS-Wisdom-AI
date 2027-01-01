<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use App\Models\Employee;
use App\Models\Resort;
use App\Models\ResortAdmin;
use App\Models\ShiftSettings;
use App\Models\ResortPosition;
use App\Models\ResortDepartment;
use App\Models\ParentAttendace;
use App\Models\ChildAttendace;
use App\Models\BreakAttendaces;
use App\Models\EmployeeLeave;
use App\Models\BreakNotification;
use App\Models\DutyRoster;
use App\Models\DutyRosterEntry;
use App\Models\EmployeeOvertime;
use App\Models\PayrollConfig;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use App\Helpers\Common;
use Carbon\Carbon;
use Validator;
use File;
use Auth;
use DB;

class TimeAndAttendanceController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth:api');
    }

    /**
     * Resolve a punch's GPS location against the duty roster's configured
     * geofence zone (resort_geofences via duty_rosters.geofence_zone_id).
     * Purely local math (Haversine / point-in-polygon), no external Maps
     * API call. Returns null values (not a hard rejection) when there's no
     * geofence configured for this roster, or the location payload isn't
     * structured lat/lng — this doesn't block the punch, it just records
     * whether it could be verified, for HR to review.
     */
    private function resolveGeofenceCheck($locationRaw, $rosterData): array
    {
        $result = ['lat' => null, 'lng' => null, 'accuracy' => null, 'within' => null, 'name' => null];

        if (is_array($locationRaw)) {
            $lat = $locationRaw['latitude'] ?? $locationRaw['lat'] ?? null;
            $lng = $locationRaw['longitude'] ?? $locationRaw['lng'] ?? null;
            $accuracy = $locationRaw['accuracy'] ?? null;
        } elseif (is_string($locationRaw) && preg_match('/[?&]center=(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)/', $locationRaw, $matches)) {
            // The mobile app actually sends a full Google Maps Embed "view"
            // URL (e.g. ".../embed/v1/view?...&center=4.1759,73.5156&zoom=12")
            // rather than a plain {lat,lng} object — the exact coordinates
            // were always in there, just unparsed, so InTime/OutTime
            // Latitude/Longitude stayed null and geofence checking silently
            // never ran for any real punch.
            $lat = $matches[1];
            $lng = $matches[2];
            $accuracy = null;
        } else {
            return $result;
        }

        if ($lat === null || $lng === null) return $result;

        $result['lat'] = (float) $lat;
        $result['lng'] = (float) $lng;
        $result['accuracy'] = $accuracy !== null ? (float) $accuracy : null;

        $zones = Common::resolveDutyRosterGeofences($rosterData->geofence_zone_id ?? null);
        if ($zones->isEmpty()) return $result;

        // Multiple zones can be assigned to one roster — the punch only
        // needs to fall inside any one of them.
        foreach ($zones as $zone) {
            $within = Common::isWithinGeofence($result['lat'], $result['lng'], $zone);
            if ($within === true) {
                $result['within'] = true;
                $result['name'] = $zone->name;
                return $result;
            }
        }
        $result['within'] = false;
        $result['name'] = $zones->first()->name;
        return $result;
    }

    public function timeAttendanceDashboard()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $user                                           =   Auth::guard('api')->user();
            $employee                                       =   $user->GetEmployee;
            $emp_id                                         =   $employee->id;
            $resort_id                                      =   $user->resort_id;

            $startOfMonth                                   =   Carbon::now()->startOfMonth();
            $endOfMonth                                     =   Carbon::now()->endOfMonth();
            $today                                          =   Carbon::now()->format('Y-m-d');
            $dates                                          =   [];
            $totalOvertime                                  =   0;

            // One query per measure for the whole month (was 4 queries per day), same filters, grouped by date.
            $monthStart = $startOfMonth->format('Y-m-d');
            $monthEnd   = $endOfMonth->format('Y-m-d');
            $presentByDate = Employee::join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")
                ->join('duty_rosters as t2', "t2.Emp_id", "=", "employees.id")
                ->join('parent_attendaces as t3', "t3.roster_id", "=", "t2.id")
                ->where('t3.Status', 'Present')
                ->whereNotNull('t3.CheckingTime')
                ->whereRaw("TRIM(COALESCE(t3.CheckingTime,'')) NOT IN ('','0','00:00','00:00:00')")
                ->whereBetween('t3.date', [$monthStart, $monthEnd])
                ->where("t1.resort_id", $resort_id)
                ->where('employees.id', $emp_id)
                ->groupBy('t3.date')
                ->toBase()->selectRaw('t3.date as d, count(*) as c')->pluck('c', 'd');
            $absentByDate = Employee::join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")
                ->join('duty_rosters as t2', "t2.Emp_id", "=", "employees.id")
                ->join('parent_attendaces as t3', "t3.roster_id", "=", "t2.id")
                ->whereBetween('t3.date', [$monthStart, $monthEnd])
                ->where("t3.Status", "Absent")
                ->whereNull('t3.CheckingTime')
                ->whereNull('t3.CheckingOutTime')
                ->where("t1.resort_id", $resort_id)
                ->where('employees.id', $emp_id)
                ->groupBy('t3.date')
                ->toBase()->selectRaw('t3.date as d, count(*) as c')->pluck('c', 'd');
            $monthLeaves = Employee::join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")
                ->join('employees_leaves as t2', "t2.emp_id", "=", "employees.id")
                ->where('t2.from_date', "<=", $monthEnd)
                ->where('t2.to_date', ">=", $monthStart)
                ->where("t1.resort_id", $resort_id)
                ->where('employees.id', $emp_id)
                ->toBase()->get(['t2.from_date', 't2.to_date']);
            $overtimeByDate = Employee::join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")
                ->join('duty_rosters as t2', "t2.Emp_id", "=", "employees.id")
                ->join('parent_attendaces as pa', "pa.roster_id", "=", "t2.id")
                ->join('shift_settings as ss', 'pa.Shift_id', '=', 'ss.id')
                ->where('ss.resort_id', '=', $resort_id)
                ->whereNotNull('pa.CheckingTime')
                ->whereNotIn('pa.Status', ['Absent', 'DayOff'])
                ->whereNotNull('pa.CheckingOutTime')
                ->where('employees.id', $emp_id)
                ->whereBetween(DB::raw('DATE(pa.date)'), [$monthStart, $monthEnd])
                ->groupBy(DB::raw('DATE(pa.date)'))
                ->toBase()->selectRaw('DATE(pa.date) as d, sum(TIME_TO_SEC(pa.OverTime) / 3600) as s')->pluck('s', 'd');

            for ($date = $startOfMonth; $date->lte($endOfMonth); $date->addDay()) {

                $formattedDate                              =   $date->format('Y-m-d'); // Keep formatted date separate
                $totalPresentEmployee                       =   (int) ($presentByDate[$formattedDate] ?? 0);
                $totalAbsentEmployee                        =   (int) ($absentByDate[$formattedDate] ?? 0);
                $totalLeaveEmployee                         =   $monthLeaves->filter(fn ($l) => $l->from_date <= $formattedDate && $l->to_date >= $formattedDate)->count();
                $overtimeData1                              =   ($overtimeByDate[$formattedDate] ?? null) ?: 0;

                $totalOvertime                              +=  $overtimeData1;

                $dates[$formattedDate]                      =   [
                    'present'                               =>  $totalPresentEmployee,
                    'absent'                                =>  $totalAbsentEmployee,
                    'leave'                                 =>  $totalLeaveEmployee,
                    'overtime'                              =>  $overtimeData1,
                ];
            }

            $totalPresentDays                               =   array_sum(array_column($dates, 'present'));
            $totalAbsentDays                                =   array_sum(array_column($dates, 'absent'));
            $totalLeaveDays                                 =   array_sum(array_column($dates, 'leave'));
            $totalOvertime                                  =   $totalOvertime;

            $timeAttendanceData['total_present_days']       =   $totalPresentDays;
            $timeAttendanceData['total_absent_days']        =   $totalAbsentDays;
            $timeAttendanceData['total_leave_days']         =   $totalLeaveDays;
            $timeAttendanceData['total_overtime']           =   $totalOvertime;

            // Only a total_leave_days count existed — nothing told the
            // employee (or their HOD viewing the same dashboard data) they
            // were currently on an approved leave right now, e.g. maternity
            // leave spanning weeks with no other indicator on this screen.
            $currentLeave                                    =   DB::table('employees_leaves as el')
                                                                    ->join('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
                                                                    ->where('el.emp_id', $emp_id)
                                                                    ->where('el.resort_id', $resort_id)
                                                                    ->where('el.status', 'Approved')
                                                                    ->where('el.from_date', '<=', $today)
                                                                    ->where('el.to_date', '>=', $today)
                                                                    ->select('lc.leave_type', 'el.to_date')
                                                                    ->first();
            $timeAttendanceData['current_leave_status']     =   $currentLeave
                                                                    ? ($currentLeave->leave_type . ' until ' . Carbon::parse($currentLeave->to_date)->format('d M Y'))
                                                                    : null;
            $timeAttendanceData['is_on_leave']               =   (bool) $currentLeave;

            $todayAttendance                                =   Employee::join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")
                                                                    ->join('duty_rosters as t2', "t2.Emp_id", "=", "employees.id")
                                                                    ->join('parent_attendaces as t3', "t3.roster_id", "=", "t2.id")
                                                                    ->join('shift_settings as ss', 'ss.id', '=', 't3.Shift_id')
                                                                    ->where('t3.date', $today) // Use the formatted date
                                                                    ->where("t1.resort_id", $resort_id)
                                                                    ->where('employees.id', $emp_id)
                                                                    ->first();

            if (!empty($todayAttendance) && isset($todayAttendance['CheckingTime'])) {

                $startTime                                  =   Carbon::parse($todayAttendance['StartTime']);
                $checkInTime                                =   Carbon::parse($todayAttendance['CheckingTime']);
                $difference                                 =   (int) $startTime->diffInMinutes($checkInTime, false);

                if ($difference <= 10 && $difference >= 0) {
                    $color                                  =   Common::GetThemeColor('On Time');
                    $attendanceStatus                       =   'On Time';
                } elseif ($difference > 10) {
                    $color                                  =   Common::GetThemeColor('Late');
                    $attendanceStatus                       =   'Late';
                } else {
                    $attendanceStatus                       =   'Early';
                }
            } else {
                $attendanceStatus                           =   "No Check-in";
            }

            $formattedCheckInTime                           =   !empty($todayAttendance['CheckingTime']) ? date("h:i A", strtotime($todayAttendance['CheckingTime'])) : '';
            $formattedCheckOutTime                          =   !empty($todayAttendance['CheckingOutTime']) ? date("h:i A", strtotime($todayAttendance['CheckingOutTime'])) : '';
            $WeekstartDate                                  =   Carbon::now()->startOfWeek();
            $WeekendDate                                    =   Carbon::now()->endOfWeek();

            $Rosterdata                                     =   Employee::join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")
                                                                    ->join('resort_positions as t2', "t2.id", "=", "employees.Position_id")
                                                                    ->join('duty_rosters as t3', "t3.Emp_id", "=", "employees.id")
                                                                    ->join('parent_attendaces as t4', "t4.roster_id", "=", "t3.id")
                                                                    ->select('t3.id as duty_roster_id', 't3.DayOfDate', 't1.id as Parentid', 't1.first_name', 't1.last_name', 't1.profile_picture', 'employees.id as emp_id', 't2.position_title')
                                                                    ->where('employees.id', $emp_id)
                                                                    ->get();


            // Data structure to hold the processed weekly data
            $weeklyData                                     =    [];

            // Loop through each day of the week
            for ($date = $WeekstartDate; $date->lte($WeekendDate); $date->addDay()) {
                $formattedDate                              =   $date->format('Y-m-d');  // The actual date (2025-01-27, etc.)
                $dayOfWeek                                  =    $date->format('D');         // Get day name (Mon, Tue, etc.)

                // Find the matching roster for the current day
                $matchingRoster                             =    $Rosterdata->where('DayOfDate', '!=', $dayOfWeek)->first(); // Get matching roster for the day

                if ($matchingRoster) {
                    // If data is found for the day, add it to the weekly data
                    $RosterInternalData                     =   Common::GetRosterdata($user->resort_id, $matchingRoster->duty_roster_id, $matchingRoster->emp_id, $WeekstartDate, $WeekendDate, '', '', 'weekly');

                    // Instead of adding every shift, ensure only one shift for that day
                    if ($RosterInternalData->isNotEmpty()) {
                        $RosterInternal                     =   $RosterInternalData->first(); // Get the first shift for the day

                        // Only add if shift data exists for this date
                        $weeklyData[]                       = [
                            'Attd_id'                       =>  $RosterInternal->Attd_id,
                            'date'                          =>  $formattedDate,
                            'Shift_id'                      =>  $RosterInternal->Shift_id,
                            'DayOfDate'                     =>  $dayOfWeek,
                            'ShiftName'                     =>  $RosterInternal->ShiftName,
                            'OverTime'                      =>  $RosterInternal->OverTime ?? null,
                            'StartTime'                     =>  $RosterInternal->StartTime,
                            'EndTime'                       =>  $RosterInternal->EndTime,
                            'DayWiseTotalHours'             =>  $RosterInternal->DayWiseTotalHours
                        ];
                    } else {
                        // If no shift data exists, show "No Shift Assigned"
                        $weeklyData[]                       = [
                            'date'                          => $formattedDate,
                            'DayOfDate'                     => $dayOfWeek,
                            'ShiftName'                     => "No Shift Assigned", // No shift data
                            'Shift_id'                      => null,
                            'OverTime'                      => null,
                            'StartTime'                     => null,
                            'EndTime'                       => null,
                            'DayWiseTotalHours'             => null
                        ];
                    }
                } else {
                    // If no matching roster entry for the day, assign "Day Off"
                    $weeklyData[] = [
                        'date'                              =>  $formattedDate,
                        'DayOfDate'                         =>  $dayOfWeek,
                        'ShiftName'                         =>  "Day Off",  // Day off when no shift is found
                        'Shift_id'                          =>  null,
                        'OverTime'                          =>  null,
                        'StartTime'                         =>  null,
                        'EndTime'                           =>  null,
                        'DayWiseTotalHours'                 =>  null
                    ];
                }
            }


            $timeAttendanceData['today_attendance']         =   array(
                'check_in_time'                             =>  $formattedCheckInTime,
                'check_out_time'                            =>  $formattedCheckOutTime,
                'attendance_status'                         =>  $attendanceStatus,
                'color'                                     =>  $color ?? '',
            );

            $timeAttendanceData['weekly_duty_roster'] = $weeklyData;

            $response['status']                             =   true;
            $response['message']                            =   'Time TimeAttendance Dashboard';
            $response['time_attendance']                    =   $timeAttendanceData;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function resortBaseShift()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee;

        try {

            $shiftData                                      =   ShiftSettings::where('resort_id', $user->resort_id)->whereNull('retired_at')->get();
            $response['status']                             =   true;
            $response['message']                            =   'Shift Data';
            $response['shift_data']                         =   $shiftData;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * POST employee duty roster: returns the logged-in employee's scheduled roster (from duty_roster_entries).
     * Body: filter = weekly | monthly (optional, default weekly); year, month (optional, for monthly).
     */
    public function employeeDutyRoster(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee;
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Employee record not found.'], 403);
        }

        $filter                                             =   $request->input('filter', 'weekly');
        $resort_id                                          =   $user->resort_id;
        $emp_id                                             =   $employee->id;

        try {
            $WeekstartDate                                  =   Carbon::now(config('app.timezone'))->startOfWeek();
            $WeekendDate                                    =   Carbon::now(config('app.timezone'))->endOfWeek();
            $startOfMonth                                   =   Carbon::now(config('app.timezone'))->startOfMonth();
            $endOfMonth                                     =   Carbon::now(config('app.timezone'))->endOfMonth();
            $year                                           =   $request->input('year', $startOfMonth->format('Y'));
            $month                                          =   $request->input('month', $startOfMonth->format('m'));

            // Get roster_id from duty_roster_entries for this employee (schedule lives here, not in parent_attendaces)
            $rosterEntry                                    =   DutyRosterEntry::where('Emp_id', $emp_id)
                ->where('resort_id', $resort_id)
                ->when($filter === 'weekly', function ($q) use ($WeekstartDate, $WeekendDate) {
                    $q->whereBetween('date', [$WeekstartDate->toDateString(), $WeekendDate->toDateString()]);
                }, function ($q) use ($startOfMonth, $endOfMonth) {
                    $q->whereBetween('date', [$startOfMonth->toDateString(), $endOfMonth->toDateString()]);
                })
                ->orderBy('date')
                ->first();

            if (!$rosterEntry) {
                $rosterEntry                                =   DutyRosterEntry::where('Emp_id', $emp_id)
                    ->where('resort_id', $resort_id)
                    ->orderBy('date', 'desc')
                    ->first();
            }

            $timeAttendanceData                             =   [];
            if ($rosterEntry) {
                $duty_roster_id                             =   $rosterEntry->roster_id;
                if ($filter === 'weekly') {
                    // "weekly" had no way to page to a different week (no
                    // offset/date param read anywhere above), so it always
                    // meant "current calendar week only" — a roster block
                    // spanning multiple weeks (e.g. 13 Jul-31 Jul) had every
                    // day outside the current week silently hidden with no
                    // way to ever see them. Use the specific roster's own
                    // full assigned span instead of the calendar week so the
                    // whole block always renders regardless of today's date.
                    $rosterSpan                            =   DutyRosterEntry::where('roster_id', $duty_roster_id)
                        ->where('resort_id', $resort_id)
                        ->selectRaw('MIN(date) as min_date, MAX(date) as max_date')
                        ->first();
                    $rangeStart                             =   $rosterSpan && $rosterSpan->min_date ? Carbon::parse($rosterSpan->min_date) : $WeekstartDate;
                    $rangeEnd                               =   $rosterSpan && $rosterSpan->max_date ? Carbon::parse($rosterSpan->max_date) : $WeekendDate;
                    $timeAttendanceData                    =   Common::GetRosterdata($resort_id, $duty_roster_id, $emp_id, $rangeStart, $rangeEnd, $startOfMonth, $endOfMonth, 'weekly');
                } else {
                    $timeAttendanceData                    =   Common::GetRosterdata($resort_id, $duty_roster_id, $emp_id, $WeekstartDate, $WeekendDate, $startOfMonth, $endOfMonth, 'Monthwise');
                }
                $timeAttendanceData                         =   $timeAttendanceData ? (is_array($timeAttendanceData) ? $timeAttendanceData : $timeAttendanceData->toArray()) : [];
                // GetRosterdata() backfills days with no duty_roster_entries
                // row by pushing a raw stdClass placeholder into the same
                // collection as the real DutyRoster/DutyRosterEntry rows.
                // Collection::toArray() only recurses into Arrayable items
                // (the Eloquent rows), so any leftover stdClass placeholder
                // survives untouched — every downstream $row['...'] access
                // below then fatals with "Cannot use object of type stdClass
                // as array" for any employee with even one unscheduled day
                // in the viewed week/month (i.e. almost everyone).
                $timeAttendanceData                         =   array_map(function ($item) {
                                                                    return is_array($item) ? $item : (array) $item;
                                                                }, $timeAttendanceData);
                $todayStr                                  =   Carbon::today(config('app.timezone'))->format('Y-m-d');
                $datesInRoster                             =   array_values(array_unique(array_filter(array_map(function ($r) {
                    $d = $r['date'] ?? null;
                    return $d ? (is_object($d) ? $d->format('Y-m-d') : (string) $d) : null;
                }, $timeAttendanceData))));
                $checkIns                                  =   collect([]);
                if (!empty($datesInRoster)) {
                    $placeholders                         =   implode(',', array_fill(0, count($datesInRoster), '?'));
                    $checkIns                              =   ParentAttendace::where('resort_id', $resort_id)
                        ->where('Emp_id', $emp_id)
                        ->whereRaw("DATE(date) IN ($placeholders)", $datesInRoster)
                        ->whereIn('Status', ['Present', 'On-Time', 'Late'])
                        ->whereNotNull('CheckingTime')
                        ->whereRaw("TRIM(COALESCE(CheckingTime,'')) NOT IN ('','0','00:00','00:00:00')")
                        ->get()
                        ->keyBy(function ($pa) { return $pa->date ? \Carbon\Carbon::parse($pa->date)->format('Y-m-d') : ''; });
                }
                $minDate                                  =   !empty($datesInRoster) ? min($datesInRoster) : null;
                $maxDate                                  =   !empty($datesInRoster) ? max($datesInRoster) : null;
                $leavesByDate                              =   [];
                if ($minDate && $maxDate) {
                    $leaveRecords                          =   EmployeeLeave::where('employees_leaves.resort_id', $resort_id)
                        ->where('employees_leaves.emp_id', $emp_id)
                        ->where('employees_leaves.status', 'Approved')
                        ->where('employees_leaves.from_date', '<=', $maxDate)
                        ->where('employees_leaves.to_date', '>=', $minDate)
                        ->join('leave_categories as lc', 'lc.id', '=', 'employees_leaves.leave_category_id')
                        ->get(['employees_leaves.from_date', 'employees_leaves.to_date', 'lc.leave_type']);
                    foreach ($leaveRecords as $lev) {
                        if (empty($lev->from_date) || empty($lev->to_date)) {
                            continue;
                        }
                        try {
                            $from                          =   \Carbon\Carbon::parse($lev->from_date)->format('Y-m-d');
                            $to                            =   \Carbon\Carbon::parse($lev->to_date)->format('Y-m-d');
                            if ($from > $to) {
                                continue;
                            }
                            $d                             =   $from;
                            $maxIterations                  =   366;
                            $iterations                     =   0;
                            while ($d <= $to && $iterations < $maxIterations) {
                                if ($d >= $minDate && $d <= $maxDate) {
                                    $leavesByDate[$d]      =   $lev->leave_type ?? 'On Leave';
                                }
                                $d                          =   \Carbon\Carbon::parse($d)->addDay()->format('Y-m-d');
                                $iterations++;
                            }
                        } catch (\Exception $e) {
                            continue;
                        }
                    }
                }
                foreach ($timeAttendanceData as &$row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $rowDate                               =   $row['date'] ?? null;
                    if ($rowDate === null || $rowDate === '') {
                        continue;
                    }
                    $dateKey                               =   is_object($rowDate) && method_exists($rowDate, 'format') ? $rowDate->format('Y-m-d') : (string) $rowDate;
                    $dateKey                               =   trim($dateKey);
                    if ($dateKey === '') {
                        continue;
                    }
                    $originalStatus                        =   $row['Status'] ?? null;
                    $hasCheckIn                            =   $checkIns->get($dateKey);
                    if ($hasCheckIn && $dateKey <= $todayStr) {
                        $row['Status']                    =   $hasCheckIn->Status ?? 'Present';
                        $row['CheckingTime']             =   $hasCheckIn->CheckingTime ?? null;
                        $row['CheckingOutTime']          =   $hasCheckIn->CheckingOutTime ?? null;
                        $row['LeaveType']                =   'Present';
                    } else {
                        $row['Status']                    =   'Scheduled';
                        $row['CheckingTime']              =   null;
                        $row['CheckingOutTime']           =   null;
                        if (isset($leavesByDate[$dateKey])) {
                            $row['LeaveType']            =   $leavesByDate[$dateKey];
                        } elseif (in_array(strtoupper(trim((string) $originalStatus)), ['DAYOFF', 'DAY OFF'], true)) {
                            $row['LeaveType']            =   'Day Off';
                        } else {
                            $row['LeaveType']            =   'Scheduled';
                        }
                    }
                    $lt                               =   $row['LeaveType'] ?? '';
                    $row['LeaveFirstName']           =   $lt !== '' ? mb_substr(trim($lt), 0, 1) : '-';
                    $dayHours                              =   $row['DayWiseTotalHours'] ?? null;
                    $startTime                             =   $row['StartTime'] ?? null;
                    $endTime                               =   $row['EndTime'] ?? null;
                    $invalidDayHours                       =   false;
                    if ($dayHours !== null && $dayHours !== '') {
                        $parts                             =   array_map('intval', explode(':', trim($dayHours)));
                        $h                                 =   $parts[0] ?? 0;
                        $m                                 =   $parts[1] ?? 0;
                        if ($h >= 24 || $h < 0 || $m < 0 || $m > 59) {
                            $invalidDayHours               =   true;
                        }
                    } else {
                        $invalidDayHours                   =   true;
                    }
                    if ($invalidDayHours && $startTime !== null && $endTime !== null && $startTime !== '' && $endTime !== '') {
                        $row['DayWiseTotalHours']         =   static::calculateShiftDuration($startTime, $endTime);
                    }
                }
                unset($row);
                $timeAttendanceData                         =   array_values($timeAttendanceData);
            }

            // Roster-level, not per-day — a geofence zone is assigned to
            // the whole duty_rosters row (see myGeofenceZone()), not per
            // schedule entry. Was resolved from a single $rosterEntry (the
            // first matching row for the viewed week/month), so an employee
            // with more than one roster block in the viewed range (e.g.
            // "Dev test shift" 4th-5th on one geofence, "Asters Shift"
            // 6th-8th on a different one) only ever got the FIRST block's
            // geofence back — the app kept showing that same one for every
            // date, never switching. Now resolves every distinct roster_id
            // actually present in $timeAttendanceData, each tagged with the
            // dates/shift it applies to, so the app can look up the right
            // geofence for whichever date is selected instead of assuming
            // there's only one.
            $geofence = [];
            $rosterIdToDates = [];
            $rosterIdToShiftName = [];
            foreach ($timeAttendanceData as $row) {
                $rid = $row['roster_id'] ?? null;
                if (empty($rid)) {
                    continue;
                }
                $rDate = $row['date'] ?? null;
                $rDate = is_object($rDate) && method_exists($rDate, 'format') ? $rDate->format('Y-m-d') : (string) $rDate;
                if ($rDate !== '') {
                    $rosterIdToDates[$rid][] = $rDate;
                }
                if (!isset($rosterIdToShiftName[$rid]) && !empty($row['ShiftName'])) {
                    $rosterIdToShiftName[$rid] = $row['ShiftName'];
                }
            }
            foreach ($rosterIdToDates as $rid => $dates) {
                $rosterRow = DutyRoster::find($rid);
                if (!$rosterRow) {
                    continue;
                }
                foreach (Common::resolveDutyRosterGeofences($rosterRow->geofence_zone_id) as $zone) {
                    $geofence[] = [
                        'id'           => $zone->id,
                        'name'         => $zone->name,
                        'color'        => $zone->color,
                        'shape_type'   => $zone->shape_type,
                        'coordinates'  => json_decode($zone->coordinates, true),
                        'grace_period' => $zone->grace_period,
                        'roster_id'    => $rid,
                        'shift_name'   => $rosterIdToShiftName[$rid] ?? null,
                        'dates'        => array_values(array_unique($dates)),
                    ];
                }
            }

            $response['status']                             =   true;
            $response['message']                            =   'Employee duty roster';
            $response['filter']                             =   $filter;
            $response['geofence']                           =   $geofence;
            $response['time_attendance']                    =   $timeAttendanceData;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * GET employee attendance summary for dashboard cards.
     * HR dept HOD/EXCOM or HR/GM rank = whole resort; other departments = only their dept data.
     * Optional type=total|present|absent|on_leave, date=Y-m-d.
     */
    public function employeeAttendanceSummary(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee;
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Employee record not found.'], 403);
        }

        $resort_id                                          =   $user->resort_id;
        $typeParam                                          =   $request->query('type');

        $rankConfig                                         =   config('settings.Position_Rank', []);
        $currentRankLabel                                   =   $rankConfig[$employee->rank ?? ''] ?? '';
        $hrDeptId                                           =   Common::isHRDepartment($employee->Dept_id ?? null, $resort_id) ? (int) $employee->Dept_id : null; // Verify-2 M5: exact HR aliases, not name LIKE
        $isHRDepartmentHODOrExcom                           =   $hrDeptId && (int) $employee->Dept_id === (int) $hrDeptId && in_array(strtoupper($currentRankLabel), ['HOD', 'EXCOM'], true);
        $isHROrGMRank                                       =   in_array(strtoupper($currentRankLabel), ['HR', 'GM'], true);
        $scopeResortWide                                    =   $isHRDepartmentHODOrExcom || $isHROrGMRank;

        try {
            $dateParam                                       =   $request->query('date');
            $targetDate                                      =   $dateParam
                ? (($parsed = Carbon::createFromFormat('Y-m-d', $dateParam)) ? $parsed->format('Y-m-d') : Carbon::today(config('app.timezone'))->format('Y-m-d'))
                : Carbon::now(config('app.timezone'))->format('Y-m-d');
            $todayStr                                        =   Carbon::today(config('app.timezone'))->format('Y-m-d');
            $isFutureDate                                    =   $targetDate > $todayStr;

            $totalQuery                                      =   Employee::join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                ->where('t1.resort_id', $resort_id)
                ->where('employees.status', 'Active');
            if (!$scopeResortWide) {
                $totalQuery->where('employees.Dept_id', $employee->Dept_id);
            }
            $total_employees                                 =   (int) $totalQuery->distinct()->count('employees.id');

            $presentQuery                                   =   ParentAttendace::where('parent_attendaces.resort_id', $resort_id)
                ->where('parent_attendaces.date', '<=', $todayStr)
                ->whereDate('parent_attendaces.date', $targetDate)
                ->whereIn('parent_attendaces.Status', ['Present', 'On-Time', 'Late'])
                ->whereNotNull('parent_attendaces.CheckingTime')
                ->whereRaw("TRIM(COALESCE(parent_attendaces.CheckingTime,'')) NOT IN ('','0','00:00','00:00:00')")
                ->join('employees', 'employees.id', '=', 'parent_attendaces.Emp_id')
                ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                ->where('t1.resort_id', $resort_id);
            if (!$scopeResortWide) {
                $presentQuery->where('employees.Dept_id', $employee->Dept_id);
            }
            $present                                        =   $isFutureDate ? 0 : (int) $presentQuery->distinct()->count('employees.id');

            $absentQuery                                    =   ParentAttendace::where('parent_attendaces.resort_id', $resort_id)
                ->where('parent_attendaces.date', '<=', $todayStr)
                ->whereDate('parent_attendaces.date', $targetDate)
                ->whereIn('parent_attendaces.Status', ['Absent', 'Absant'])
                ->join('employees', 'employees.id', '=', 'parent_attendaces.Emp_id')
                ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                ->where('t1.resort_id', $resort_id);
            if (!$scopeResortWide) {
                $absentQuery->where('employees.Dept_id', $employee->Dept_id);
            }
            $absent                                         =   $isFutureDate ? 0 : (int) $absentQuery->distinct()->count('employees.id');

            $onLeaveQuery                                    =   EmployeeLeave::where('employees_leaves.resort_id', $resort_id)
                ->where('employees_leaves.status', 'Approved')
                ->where('employees_leaves.from_date', '<=', $targetDate)
                ->where('employees_leaves.to_date', '>=', $targetDate)
                ->join('employees', 'employees.id', '=', 'employees_leaves.emp_id')
                ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                ->where('t1.resort_id', $resort_id);
            if (!$scopeResortWide) {
                $onLeaveQuery->where('employees.Dept_id', $employee->Dept_id);
            }
            $on_leave                                       =   (int) $onLeaveQuery->distinct()->count('employees.id');

            $allowed                                        =   ['total', 'present', 'absent', 'on_leave'];
            if ($typeParam !== null && $typeParam !== '' && in_array($typeParam, $allowed, true)) {
                $count  =   $typeParam === 'total' ? $total_employees : ($typeParam === 'present' ? $present : ($typeParam === 'absent' ? $absent : $on_leave));
                return response()->json([
                    'status'  => true,
                    'message' => 'Attendance data for ' . $typeParam,
                    'date'    => $targetDate,
                    'type'    => $typeParam,
                    'scope'   => $scopeResortWide ? 'resort' : 'department',
                    'count'   => $count,
                ]);
            }

            return response()->json([
                'status'  => true,
                'message' => 'Employee attendance summary',
                'date'    => $targetDate,
                'scope'   => $scopeResortWide ? 'resort' : 'department',
                'summary' => [
                    'total_employees' => $total_employees,
                    'present'         => $present,
                    'absent'          => $absent,
                    'on_leave'        => $on_leave,
                ],
            ]);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * GET list of employees for the clicked dashboard card.
     * HR dept HOD/EXCOM or HR/GM rank = whole resort; other departments = only their dept data.
     * Query: type = total | present | absent | on_leave; optional date=Y-m-d (default today).
     */
    public function employeeAttendanceSummaryList(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee;
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Employee record not found.'], 403);
        }

        $type                                               =   $request->query('type', 'total');
        $allowed                                            =   ['total', 'present', 'absent', 'on_leave'];
        if (!in_array($type, $allowed, true)) {
            return response()->json(['success' => false, 'message' => 'Invalid type. Use: total, present, absent, on_leave.'], 400);
        }

        $resort_id                                          =   $user->resort_id;

        $rankConfig                                         =   config('settings.Position_Rank', []);
        $currentRankLabel                                   =   $rankConfig[$employee->rank ?? ''] ?? '';
        $hrDeptId                                           =   Common::isHRDepartment($employee->Dept_id ?? null, $resort_id) ? (int) $employee->Dept_id : null; // Verify-2 M5: exact HR aliases, not name LIKE
        $isHRDepartmentHODOrExcom                           =   $hrDeptId && (int) $employee->Dept_id === (int) $hrDeptId && in_array(strtoupper($currentRankLabel), ['HOD', 'EXCOM'], true);
        $isHROrGMRank                                       =   in_array(strtoupper($currentRankLabel), ['HR', 'GM'], true);
        $scopeResortWide                                    =   $isHRDepartmentHODOrExcom || $isHROrGMRank;

        try {
            $dateParam                                       =   $request->query('date');
            $targetDate                                      =   $dateParam
                ? (($parsed = Carbon::createFromFormat('Y-m-d', $dateParam)) ? $parsed->format('Y-m-d') : Carbon::today(config('app.timezone'))->format('Y-m-d'))
                : Carbon::now(config('app.timezone'))->format('Y-m-d');
            $todayStr                                        =   Carbon::today(config('app.timezone'))->format('Y-m-d');
            $isFutureDate                                    =   $targetDate > $todayStr;
            $baseSelect                                     =   ['employees.id as emp_id', 't1.id as admin_id', 't1.first_name', 't1.last_name', 't1.profile_picture', 'rp.position_title'];

            if ($type === 'total') {
                $query                                      =   Employee::join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                    ->leftJoin('resort_positions as rp', 'rp.id', '=', 'employees.Position_id')
                    ->where('t1.resort_id', $resort_id)
                    ->where('employees.status', 'Active');
                if (!$scopeResortWide) {
                    $query->where('employees.Dept_id', $employee->Dept_id);
                }
                $list                                        =   $query->select($baseSelect)->distinct()->get();
            } elseif ($type === 'present') {
                if ($isFutureDate) {
                    $list                                    =   collect([]);
                } else {
                    $presentSelect                           =   array_merge($baseSelect, ['parent_attendaces.CheckingTime', 'parent_attendaces.CheckingOutTime']);
                    $query                                  =   ParentAttendace::where('parent_attendaces.resort_id', $resort_id)
                        ->where('parent_attendaces.date', '<=', $todayStr)
                        ->whereDate('parent_attendaces.date', $targetDate)
                        ->whereIn('parent_attendaces.Status', ['Present', 'On-Time', 'Late'])
                        ->whereNotNull('parent_attendaces.CheckingTime')
                        ->whereRaw("TRIM(COALESCE(parent_attendaces.CheckingTime,'')) NOT IN ('','0','00:00','00:00:00')")
                        ->join('employees', 'employees.id', '=', 'parent_attendaces.Emp_id')
                        ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                        ->leftJoin('resort_positions as rp', 'rp.id', '=', 'employees.Position_id')
                        ->where('t1.resort_id', $resort_id);
                    if (!$scopeResortWide) {
                        $query->where('employees.Dept_id', $employee->Dept_id);
                    }
                    $list                                    =   $query->select($presentSelect)->distinct()->get();
                }
            } elseif ($type === 'absent') {
                if ($isFutureDate) {
                    $list                                    =   collect([]);
                } else {
                    $query                                  =   ParentAttendace::where('parent_attendaces.resort_id', $resort_id)
                        ->where('parent_attendaces.date', '<=', $todayStr)
                        ->whereDate('parent_attendaces.date', $targetDate)
                        ->whereIn('parent_attendaces.Status', ['Absent', 'Absant'])
                        ->join('employees', 'employees.id', '=', 'parent_attendaces.Emp_id')
                        ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                        ->leftJoin('resort_positions as rp', 'rp.id', '=', 'employees.Position_id')
                        ->where('t1.resort_id', $resort_id);
                    if (!$scopeResortWide) {
                        $query->where('employees.Dept_id', $employee->Dept_id);
                    }
                    $list                                    =   $query->select($baseSelect)->distinct()->get();
                }
            } else {
                $query                                      =   EmployeeLeave::where('employees_leaves.resort_id', $resort_id)
                    ->where('employees_leaves.status', 'Approved')
                    ->where('employees_leaves.from_date', '<=', $targetDate)
                    ->where('employees_leaves.to_date', '>=', $targetDate)
                    ->join('employees', 'employees.id', '=', 'employees_leaves.emp_id')
                    ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                    ->leftJoin('resort_positions as rp', 'rp.id', '=', 'employees.Position_id')
                    ->leftJoin('leave_categories as lc', 'lc.id', '=', 'employees_leaves.leave_category_id')
                    ->where('t1.resort_id', $resort_id);
                if (!$scopeResortWide) {
                    $query->where('employees.Dept_id', $employee->Dept_id);
                }
                $list                                        =   $query->select(array_merge($baseSelect, ['employees_leaves.from_date', 'employees_leaves.to_date', 'lc.leave_type']))->distinct()->get();
            }

            $employees                                       =   $list->map(function ($row) use ($type) {
                $name   =   trim(($row->first_name ?? '') . ' ' . ($row->last_name ?? ''));
                $item   =   [
                    'emp_id'          => $row->emp_id,
                    'admin_id'        => $row->admin_id ?? null,
                    'name'            => $name,
                    'profile_picture' => !empty($row->profile_picture) && $row->profile_picture !== '0' ? $row->profile_picture : Common::getResortUserPicture($row->admin_id ?? null),
                    'position_title'  => $row->position_title ?? null,
                ];
                if ($type === 'present') {
                    $item['check_in_time']  =   isset($row->CheckingTime) ? $row->CheckingTime : null;
                    $item['check_out_time'] =   isset($row->CheckingOutTime) ? $row->CheckingOutTime : null;
                }
                if ($type === 'on_leave' && isset($row->from_date)) {
                    $item['from_date']   =   $row->from_date;
                    $item['to_date']    =   $row->to_date ?? null;
                    $item['leave_type'] =   $row->leave_type ?? 'Leave';
                }
                return $item;
            })->values()->toArray();

            return response()->json([
                'status'    => true,
                'message'   => 'Employee list for ' . $type,
                'date'      => $targetDate,
                'type'      => $type,
                'scope'     => $scopeResortWide ? 'resort' : 'department',
                'employees' => $employees,
            ]);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function timeAttendanceHODDashboard(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee;
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Employee record not found.'], 403);
        }

        $emp_id                                             =   $employee->id;
        $resort_id                                          =   $user->resort_id;
        $Rank                                               =   $employee->rank;
        $filter                                             =   $request->input('filter', 'weekly');

        $rankConfig                                         =   config('settings.Position_Rank', []);
        $currentRankLabel                                   =   $rankConfig[$employee->rank ?? ''] ?? '';
        $hrDeptId                                           =   Common::isHRDepartment($employee->Dept_id ?? null, $resort_id) ? (int) $employee->Dept_id : null; // Verify-2 M5: exact HR aliases, not name LIKE
        $isHRDepartmentHODOrExcom                           =   $hrDeptId && (int) $employee->Dept_id === (int) $hrDeptId && in_array(strtoupper($currentRankLabel), ['HOD', 'EXCOM'], true);
        $isHROrGMRank                                       =   in_array(strtoupper($currentRankLabel), ['HR', 'GM'], true);

        $underEmp_id                                        =   Common::getSubordinates($emp_id);
        if ($isHRDepartmentHODOrExcom || $isHROrGMRank) {
            $underEmp_id                                    =   null;
        }
        if (empty($underEmp_id) && $underEmp_id !== null) {
            $underEmp_id                                    =   [$emp_id];
        }

        try {
            $today                                           =   Carbon::now(config('app.timezone'))->format('Y-m-d');
            if ($filter === 'weekly') {
                $startDate                                  =   Carbon::now()->startOfWeek();
                $endDate                                    =   Carbon::now()->endOfWeek();
            } else {
                $startDate                                  =   Carbon::now()->startOfMonth();
                $endDate                                    =   Carbon::now()->endOfMonth();
            }

            $empQuery                                        =   Employee::join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                ->where('t1.resort_id', $resort_id)
                ->where('employees.status', 'Active');
            if ($underEmp_id !== null) {
                $empQuery->whereIn('employees.id', $underEmp_id);
            }
            $total_employees                                 =   (int) $empQuery->distinct()->count('employees.id');

            // Today: present = parent_attendaces today with Status Present/On-Time/Late and real check-in in DB (distinct emp; no future)
            $presentQuery                                    =   ParentAttendace::where('parent_attendaces.resort_id', $resort_id)
                ->whereDate('parent_attendaces.date', $today)
                ->where('parent_attendaces.date', '<=', $today)
                ->whereIn('parent_attendaces.Status', ['Present', 'On-Time', 'Late'])
                ->whereNotNull('parent_attendaces.CheckingTime')
                ->whereRaw("TRIM(COALESCE(parent_attendaces.CheckingTime,'')) NOT IN ('','0','00:00','00:00:00')")
                ->join('employees', 'employees.id', '=', 'parent_attendaces.Emp_id')
                ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                ->where('t1.resort_id', $resort_id);
            if ($underEmp_id !== null) {
                $presentQuery->whereIn('employees.id', $underEmp_id);
            }
            $present                                         =   (int) $presentQuery->distinct()->count('employees.id');

            // Today: absent = parent_attendaces today with Status Absent
            $absentQuery                                     =   ParentAttendace::where('parent_attendaces.resort_id', $resort_id)
                ->whereDate('parent_attendaces.date', $today)
                ->whereIn('parent_attendaces.Status', ['Absent', 'Absant'])
                ->join('employees', 'employees.id', '=', 'parent_attendaces.Emp_id')
                ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                ->where('t1.resort_id', $resort_id);
            if ($underEmp_id !== null) {
                $absentQuery->whereIn('employees.id', $underEmp_id);
            }
            $absent                                          =   (int) $absentQuery->distinct()->count('employees.id');

            // Today: on_leave = employees with approved leave covering today
            $onLeaveQuery                                    =   EmployeeLeave::where('employees_leaves.resort_id', $resort_id)
                ->where('employees_leaves.status', 'Approved')
                ->where('employees_leaves.from_date', '<=', $today)
                ->where('employees_leaves.to_date', '>=', $today)
                ->join('employees', 'employees.id', '=', 'employees_leaves.emp_id')
                ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                ->where('t1.resort_id', $resort_id);
            if ($underEmp_id !== null) {
                $onLeaveQuery->whereIn('employees.id', $underEmp_id);
            }
            $on_leave                                        =   (int) $onLeaveQuery->distinct()->count('employees.id');

            // Approved OT hours (period) – total minutes then display as number
            $otApprovedQuery                                 =   ParentAttendace::where('parent_attendaces.resort_id', $resort_id)
                ->whereNotNull('parent_attendaces.OverTime')
                ->where('parent_attendaces.OTStatus', 'Approved')
                ->whereBetween('parent_attendaces.date', [$startDate->toDateString(), $endDate->toDateString()])
                ->join('employees', 'employees.id', '=', 'parent_attendaces.Emp_id')
                ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                ->where('t1.resort_id', $resort_id);
            if ($underEmp_id !== null) {
                $otApprovedQuery->whereIn('employees.id', $underEmp_id);
            }
            $otApprovedRows                                  =   $otApprovedQuery->select('parent_attendaces.OverTime')->get();
            $approvedOtMinutes                               =   $otApprovedRows->sum(function ($item) {
                if (empty($item->OverTime) || strpos($item->OverTime, ':') === false) {
                    return 0;
                }
                $parts = explode(':', $item->OverTime);
                return ((int)($parts[0] ?? 0) * 60) + (int)($parts[1] ?? 0);
            });
            $approved_ot_hours                               =   (int) round($approvedOtMinutes / 60);

            // Pending OT requests (period) – list for Figma "Pending Requests"
            // QA M5-H1: a punch's overtime waits as pending employee_overtimes entries (OverTime stays empty until decided).
            $otReqQuery                                      =   ParentAttendace::where('parent_attendaces.resort_id', $resort_id)
                ->where(function ($q) {
                    $q->whereNotNull('parent_attendaces.OverTime')
                        ->orWhereExists(fn ($e) => $e->from('employee_overtimes')->whereColumn('employee_overtimes.parent_attendance_id', 'parent_attendaces.id')->where('employee_overtimes.status', 'pending'));
                })
                ->where(function ($q) {
                    $q->whereNull('parent_attendaces.OTStatus')->orWhereNotIn('parent_attendaces.OTStatus', ['Approved', 'Rejected']);
                })
                ->whereBetween('parent_attendaces.date', [$startDate->toDateString(), $endDate->toDateString()])
                ->join('employees', 'employees.id', '=', 'parent_attendaces.Emp_id')
                ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                ->where('t1.resort_id', $resort_id);
            if ($underEmp_id !== null) {
                $otReqQuery->whereIn('employees.id', $underEmp_id);
            }
            $otReqList                                       =   $otReqQuery->select(
                'parent_attendaces.id as attendance_id',
                'parent_attendaces.Emp_id as emp_id',
                'parent_attendaces.date',
                DB::raw("COALESCE(parent_attendaces.OverTime, (SELECT LEFT(SEC_TO_TIME(SUM(TIME_TO_SEC(eo.total_time))), 5) FROM employee_overtimes eo WHERE eo.parent_attendance_id = parent_attendaces.id AND eo.status = 'pending')) as OverTime"),
                'parent_attendaces.created_at',
                't1.first_name',
                't1.last_name',
                't1.id as admin_id'
            )->get();
            $ot_requests_count                               =   $otReqList->count();
            $otExtras                                        =   $this->otApprovalExtras((int) $resort_id, $otReqList, 'attendance_id');
            $ot_requests                                     =   $otReqList->map(function ($row) use ($employee, $otExtras) {
                // Same rule approve-reject-ot enforces (never own OT; HR, or HOD/EXCOM of the same department).
                $canAct =   Common::canManageAttendanceFor($row->emp_id, $employee);
                $name   =   trim(($row->first_name ?? '') . ' ' . ($row->last_name ?? ''));
                $date   =   $row->date ? \Carbon\Carbon::parse($row->date)->format('d M Y') : '';
                $hrs    =   $row->OverTime ? (explode(':', $row->OverTime)[0] ?? '0') : '0';
                $desc   =   $name ? ($name . ' Requested ot for ' . $date . ' - ' . $hrs . ' hrs') : ('OT for ' . $date . ' - ' . $hrs . ' hrs');
                return [
                    'attendance_id' => $row->attendance_id,
                    'emp_id'        => $row->emp_id,
                    'name'          => $name,
                    'profile_picture' => Common::getResortUserPicture($row->admin_id),
                    'description'   => $desc,
                    'date'          => $row->date,
                    'hours'         => $hrs,
                    'can_accept'    => $canAct,
                    'can_reject'    => $canAct,
                ] + $otExtras($row);
            })->values()->toArray();

            // Pending leave requests
            $leaveReqQuery                                   =   EmployeeLeave::where('employees_leaves.resort_id', $resort_id)
                ->where('employees_leaves.status', 'Pending')
                ->join('employees', 'employees.id', '=', 'employees_leaves.emp_id')
                ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                ->leftJoin('leave_categories as lc', 'lc.id', '=', 'employees_leaves.leave_category_id')
                ->where('t1.resort_id', $resort_id);
            // Only leaves whose current approval step is this user's — the ones Approve/Reject will actually accept
            // (it used to list every pending leave with can_accept/can_reject always true; mobile QA #6).
            $awaiting                                        =   Common::leavesAwaitingApprover((int) $resort_id, (int) $emp_id);
            $leaveReqQuery->whereIn('employees_leaves.id', array_keys($awaiting) ?: [0]);
            $leaveReqList                                    =   $leaveReqQuery->select(
                'employees_leaves.id',
                'employees_leaves.emp_id',
                'employees_leaves.from_date',
                'employees_leaves.to_date',
                'employees_leaves.leave_category_id',
                'employees_leaves.created_at',
                't1.first_name',
                't1.last_name',
                't1.id as admin_id',
                'lc.leave_type'
            )->get();
            $leave_requests                                  =   $leaveReqList->map(function ($row) use ($awaiting, $resort_id) {
                $name   =   trim(($row->first_name ?? '') . ' ' . ($row->last_name ?? ''));
                $from   =   $row->from_date ? \Carbon\Carbon::parse($row->from_date)->format('d M Y') : '';
                $to     =   $row->to_date ? \Carbon\Carbon::parse($row->to_date)->format('d M Y') : '';
                $type   =   $row->leave_type ?? 'leave';
                $desc   =   $name ? ($name . ' requested ' . $type . ' for ' . $from . ' to ' . $to) : ('Leave for ' . $from . ' to ' . $to);
                return [
                    'id'              => $row->id,
                    'emp_id'          => $row->emp_id,
                    'name'            => $name,
                    'profile_picture' => Common::getResortUserPicture($row->admin_id),
                    'description'     => $desc,
                    'from_date'       => $row->from_date,
                    'to_date'         => $row->to_date,
                    'leave_type'      => $row->leave_type ?? 'Leave',
                    'can_accept'      => true,
                    'can_reject'      => (string) ($awaiting[$row->id] ?? '') !== '12',   // clinic stage approves, never rejects
                ] + self::leaveApprovalExtras((int) $resort_id, $row);
            })->values()->toArray();

            // Employee reminders: haven't taken a break after 5 hours (today, checked in, no break or last break > 5h ago)
            $todayStart                                      =   $today . ' 00:00:00';
            $fiveHoursAgo                                    =   Carbon::now(config('app.timezone'))->subHours(5)->format('H:i');
            $presentToday                                    =   ParentAttendace::where('parent_attendaces.resort_id', $resort_id)
                ->whereDate('parent_attendaces.date', $today)
                ->where('parent_attendaces.date', '<=', $today)
                ->whereIn('parent_attendaces.Status', ['Present', 'On-Time', 'Late'])
                ->whereNotNull('parent_attendaces.CheckingTime')
                ->whereRaw("TRIM(COALESCE(parent_attendaces.CheckingTime,'')) NOT IN ('','0','00:00','00:00:00')")
                ->join('employees', 'employees.id', '=', 'parent_attendaces.Emp_id')
                ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                ->where('t1.resort_id', $resort_id);
            if ($underEmp_id !== null) {
                $presentToday->whereIn('employees.id', $underEmp_id);
            }
            $presentToday                                    =   $presentToday->select('parent_attendaces.id as parent_attd_id', 'parent_attendaces.Emp_id', 'parent_attendaces.CheckingTime', 'parent_attendaces.CheckingOutTime', 't1.first_name', 't1.last_name', 't1.id as admin_id')->get();
            $employee_reminders                               =   [];
            foreach ($presentToday as $pa) {
                $checkIn = $pa->CheckingTime;
                if (!$checkIn) {
                    continue;
                }
                $hasBreak                                     =   BreakAttendaces::where('Parent_attd_id', $pa->parent_attd_id)->exists();
                if ($hasBreak) {
                    continue;
                }
                $name                                         =   trim(($pa->first_name ?? '') . ' ' . ($pa->last_name ?? ''));
                $employee_reminders[]                         =   [
                    'emp_id'          => $pa->Emp_id,
                    'parent_attd_id'  => $pa->parent_attd_id,
                    'name'            => $name,
                    'profile_picture' => Common::getResortUserPicture($pa->admin_id),
                    'message'         => $name ? ($name . " haven't taken a break after 5 hours") : "Haven't taken a break after 5 hours",
                    'action'          => 'Send Reminder for break',
                ];
            }

            $dashboard                                       =   [
                'filter'              => $filter,
                'summary'             => [
                    'total_employees' => $total_employees,
                    'present'         => $present,
                    'absent'          => $absent,
                    'on_leave'        => $on_leave,
                ],
                'approved_ot_hours'   => $approved_ot_hours,
                'ot_requests_count'   => $ot_requests_count,
                'employee_reminders'  => $employee_reminders,
                'pending_requests'    => [
                    'ot_requests'     => $ot_requests,
                    'leave_requests'  => $leave_requests,
                ],
            ];

            return response()->json([
                'status'    => true,
                'message'   => 'Time Attendance HOD Dashboard',
                'dashboard' => $dashboard,
            ]);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            \Log::error("Stack trace: " . $e->getTraceAsString());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function timeAttendanceHRDashboard(Request $request)
    {

        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee ?? $user->getEmployee ?? null;
        if (!$employee) {
            return response()->json(['error' => 'Forbidden: No employee record linked'], 403);
        }

        $resort_id                                          =   $user->resort_id;
        $rankConfig                                         =   config('settings.Position_Rank', []);
        $rankLabel                                          =   strtoupper((string) ($rankConfig[$employee->rank ?? ''] ?? $rankConfig[$employee->main_rank ?? ''] ?? ''));
        $allowedRanks                                       =   ['HR', 'GM', 'HOD', 'EXCOM'];
        // run-5: was any-rank HR-department membership (HR line workers passed); now real HR / GM only.
        if (!in_array($rankLabel, $allowedRanks, true) && !Common::hasFullDataAccess($employee)) {
            return response()->json(['error' => 'Forbidden: Insufficient rank'], 403);
        }

        $filter                                             =   $request->input('filter', 'weekly');

        try {
            $resort_id                                      =   $user->resort_id;
            $EmpRank                                        =   config('settings.Position_Rank', []);
            $current_rank                                   =   $employee->rank ?? null;
            $available_rank                                 =   $EmpRank[$current_rank] ?? '';

            if ($filter === 'weekly') {
                $startDate                                  =   Carbon::now(config('app.timezone'))->startOfWeek();
                $endDate                                    =   Carbon::now(config('app.timezone'))->endOfWeek();
            } else {
                $startDate                                  =   Carbon::now(config('app.timezone'))->startOfMonth();
                $endDate                                    =   Carbon::now(config('app.timezone'))->endOfMonth();
            }

            $dateFrom                                       =   $startDate->toDateString();
            $dateTo                                         =   $endDate->toDateString();
            $today                                          =   Carbon::now(config('app.timezone'))->format('Y-m-d');

            $ResortPosition                                 =   ResortPosition::where("resort_id", $resort_id)->get();
            $ResortDepartment                               =   ResortDepartment::where("resort_id", $resort_id)->get();

            // Total active employees in resort
            $employeesCount                                 =   (int) Employee::join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                ->where('t1.resort_id', $resort_id)
                ->where('employees.status', 'Active')
                ->distinct()
                ->count('employees.id');

            // Today only: present count (employees with real check-in time in DB today; no future dates)
            $totalPresentDays                               =   (int) ParentAttendace::where('parent_attendaces.resort_id', $resort_id)
                ->whereDate('parent_attendaces.date', $today)
                ->where('parent_attendaces.date', '<=', $today)
                ->whereIn('parent_attendaces.Status', ['Present', 'HalfDay', 'On-Time', 'Late', 'ShortLeave', 'HalfDayLeave'])
                ->whereNotNull('parent_attendaces.CheckingTime')
                ->whereRaw("TRIM(COALESCE(parent_attendaces.CheckingTime,'')) NOT IN ('','0','00:00','00:00:00')")
                ->count();

            // Today only: absent count (employees marked absent today)
            $totalAbsentDays                                =   (int) ParentAttendace::where('parent_attendaces.resort_id', $resort_id)
                ->whereDate('parent_attendaces.date', $today)
                ->whereIn('parent_attendaces.Status', ['Absent', 'Absant'])
                ->count();

            $employeeOTApprvoed                             =   Employee::join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")
                ->join('parent_attendaces as t3', "t3.Emp_id", "=", "employees.id")
                ->where('t3.resort_id', $resort_id)
                ->whereNotNull('t3.OverTime')
                ->where('t3.OTStatus', 'Approved')
                ->whereBetween('t3.date', [$dateFrom, $dateTo])
                ->where("t1.resort_id", $resort_id)
                ->select('t3.id', 't1.first_name', 't1.last_name', 't3.OverTime', 't3.Emp_id')
                ->get();

            // Convert OverTime to Minutes and Sum (safe when OverTime is empty or missing colon)
            $OTApprvoedMin                                  =   $employeeOTApprvoed->sum(function ($item) {
                $parts = explode(':', (string) ($item->OverTime ?? '0:0'));
                $hours = (int) ($parts[0] ?? 0);
                $minutes = (int) ($parts[1] ?? 0);
                return ($hours * 60) + $minutes;
            });
            // Convert Total Minutes Back to HH:mm Format
            $totalOTHrsApproved                             =   floor($OTApprvoedMin / 60) . ':' . str_pad($OTApprvoedMin % 60, 2, '0', STR_PAD_LEFT);

            $employeeOTReq                                  =   Employee::join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")
                ->join('parent_attendaces as t3', "t3.Emp_id", "=", "employees.id")
                ->where('t3.resort_id', $resort_id)
                ->where(function ($q) {   // QA M5-H1: pending employee_overtimes entries count too
                    $q->whereNotNull('t3.OverTime')
                        ->orWhereExists(fn ($e) => $e->from('employee_overtimes')->whereColumn('employee_overtimes.parent_attendance_id', 't3.id')->where('employee_overtimes.status', 'pending'));
                })
                ->whereNotNull('t3.CheckingTime')
                ->whereNotNull('t3.CheckingOutTime')
                ->where(function ($query) {
                    $query->whereNull('t3.OTStatus')
                        ->orWhereNotIn('t3.OTStatus', ['Approved', 'Rejected']);
                })
                ->whereBetween('t3.date', [$dateFrom, $dateTo])
                ->where("t1.resort_id", $resort_id)
                ->select('t3.id', 't1.first_name', 't1.last_name', DB::raw("COALESCE(t3.OverTime, (SELECT LEFT(SEC_TO_TIME(SUM(TIME_TO_SEC(eo.total_time))), 5) FROM employee_overtimes eo WHERE eo.parent_attendance_id = t3.id AND eo.status = 'pending')) as OverTime"), 't3.Emp_id', 't3.OTStatus', 't3.CheckingTime', 't3.CheckingOutTime', 't3.DayWiseTotalHours', 't3.created_at as attendance_created_at', 't1.id as admin_id')
                ->get();
            $otExtras                                       =   $this->otApprovalExtras((int) $resort_id, $employeeOTReq, 'id', 'attendance_created_at');

            // Convert OverTime to Minutes and Sum (safe when OverTime is empty or missing colon)
            $OTReqMin                                       =   $employeeOTReq->sum(function ($item) {
                $parts = explode(':', (string) ($item->OverTime ?? '0:0'));
                $hours = (int) ($parts[0] ?? 0);
                $minutes = (int) ($parts[1] ?? 0);
                return ($hours * 60) + $minutes;
            });

            // Convert Total Minutes Back to HH:mm Format
            $totalOTHrsReq                                  =   floor($OTReqMin / 60) . ':' . str_pad($OTReqMin % 60, 2, '0', STR_PAD_LEFT);

            // Admin_Parent_id was never selected, so every row got the default picture.
            $otPictures                                     =   Common::getResortUserPicturesBatch($employeeOTReq->pluck('admin_id')->all());
            $employeeOTReq                                  =   $employeeOTReq->map(function ($item) use ($otExtras, $otPictures) {
                $item->profile_picture = $otPictures[$item->admin_id] ?? Common::getResortUserPicture(null);
                foreach ($otExtras($item) as $k => $v) {
                    $item->{$k} = $v;
                }
                unset($item->attendance_created_at, $item->admin_id);
                return $item;
            })->toArray();

            list($approvedHours, $approvedMinutes)          =   explode(':', $totalOTHrsApproved);
            $approvedMinutesTotal                           =   ((int)$approvedHours * 60) + (int)$approvedMinutes;
            list($requestedHours, $requestedMinutes)        =   explode(':', $totalOTHrsReq);
            $requestedMinutesTotal                          =   ((int)$requestedHours * 60) + (int)$requestedMinutes;
            $totalMinutesSum                                =   $approvedMinutesTotal + $requestedMinutesTotal;
            $totalOTSum                                     =   floor($totalMinutesSum / 60) . ':' . str_pad($totalMinutesSum % 60, 2, '0', STR_PAD_LEFT);

            // Today only: employees on approved leave today
            $totalLeaveDays                                 =   (int) EmployeeLeave::where('employees_leaves.resort_id', $resort_id)
                ->where('employees_leaves.status', 'Approved')
                ->where('employees_leaves.from_date', '<=', $today)
                ->where('employees_leaves.to_date', '>=', $today)
                ->join('employees', 'employees.id', '=', 'employees_leaves.emp_id')
                ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                ->where('t1.resort_id', $resort_id)
                ->distinct()
                ->count('employees.id');

            //brerak notification
            $requireBreak = Employee::join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")
                ->join('parent_attendaces as pa', "pa.Emp_id", "=", "employees.id")
                ->where('employees.resort_id', $resort_id)   // audit run-3 M9: listed every resort's staff
                ->join('child_attendaces as ca', "ca.Parent_attd_id", "=", "pa.id")
                ->leftJoin('break_attendaces as ba', "ba.Parent_attd_id", "=", "pa.id")
                ->where('pa.status', "=", 'Present')
                ->whereNotNull('pa.CheckInCheckOut_Type')
                ->whereRaw('pa.date = CURRENT_DATE()')
                ->whereRaw('TIMESTAMPDIFF(HOUR, STR_TO_DATE(CONCAT(pa.date, " ", pa.CheckingTime), "%Y-%m-%d %H:%i"), NOW())>2')
                ->whereRaw('TIMESTAMPDIFF(HOUR, STR_TO_DATE(CONCAT(pa.date, " ", pa.CheckingTime), "%Y-%m-%d %H:%i"), NOW()) > 0')
                ->whereNull('pa.CheckingOutTime')
                ->where(function ($query) {
                    $query->whereNull('ba.Break_InTime') // No break taken
                        ->orWhereRaw('TIMESTAMPDIFF(HOUR, STR_TO_DATE(CONCAT(pa.date, " ", ba.Break_OutTime), "%Y-%m-%d %H:%i"), NOW()) > 5'); // Last break was more than 5 hrs ago
                })

                ->select('pa.id', 'pa.Emp_id', 'pa.CheckingTime as intime', 't1.first_name', 't1.last_name', 't1.id as admin_id', \DB::raw("
                        CASE
                            WHEN t1.profile_picture = '0' THEN NULL
                            ELSE t1.profile_picture
                        END as profile_picture
                        "))
                ->get();

            $requireBreak                             =   $requireBreak->map(function ($item) {
                if ($item->profile_picture === null) {
                    $item->profile_picture = Common::getResortUserPicture($item->admin_id ?? null);
                }
                return $item;
            })->toArray();

            // Pending leave requests for dashboard (same format as HOD dashboard)
            $leaveReqList                                  =   EmployeeLeave::where('employees_leaves.resort_id', $resort_id)
                ->where('employees_leaves.status', 'Pending')
                ->join('employees', 'employees.id', '=', 'employees_leaves.emp_id')
                ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                ->leftJoin('leave_categories as lc', 'lc.id', '=', 'employees_leaves.leave_category_id')
                ->where('t1.resort_id', $resort_id)
                // Only leaves whose current approval step is this user's (mobile QA #6) — see the HOD dashboard.
                ->whereIn('employees_leaves.id', array_keys($awaiting = Common::leavesAwaitingApprover((int) $resort_id, (int) $employee->id)) ?: [0])
                ->select(
                    'employees_leaves.id',
                    'employees_leaves.emp_id',
                    'employees_leaves.from_date',
                    'employees_leaves.to_date',
                    'employees_leaves.leave_category_id',
                    'employees_leaves.created_at',
                    't1.first_name',
                    't1.last_name',
                    't1.id as admin_id',
                    'lc.leave_type'
                )->get();
            $leave_requests                                 =   $leaveReqList->map(function ($row) use ($awaiting, $resort_id) {
                $name   =   trim(($row->first_name ?? '') . ' ' . ($row->last_name ?? ''));
                $from   =   $row->from_date ? Carbon::parse($row->from_date)->format('d M Y') : '';
                $to     =   $row->to_date ? Carbon::parse($row->to_date)->format('d M Y') : '';
                $type   =   $row->leave_type ?? 'leave';
                $desc   =   $name ? ($name . ' requested ' . $type . ' for ' . $from . ' to ' . $to) : ('Leave for ' . $from . ' to ' . $to);
                return [
                    'id'              => $row->id,
                    'emp_id'          => $row->emp_id,
                    'name'            => $name,
                    'profile_picture' => Common::getResortUserPicture($row->admin_id),
                    'description'     => $desc,
                    'from_date'       => $row->from_date,
                    'to_date'         => $row->to_date,
                    'leave_type'      => $row->leave_type ?? 'Leave',
                    'can_accept'      => true,
                    'can_reject'      => (string) ($awaiting[$row->id] ?? '') !== '12',   // clinic stage approves, never rejects
                ] + self::leaveApprovalExtras((int) $resort_id, $row);
            })->values()->toArray();

            // All data above is resort-wide (no department filter). HR dept EXCOM/HOD and HR/GM rank see whole resort.
            $timeAttendanceData['scope']                     =   'resort';
            $timeAttendanceData['total_present_emp_today']  =   $totalPresentDays;
            $timeAttendanceData['total_absent_emp_today']   =   $totalAbsentDays;
            $timeAttendanceData['total_on_leave_emp_today']=   $totalLeaveDays;
            $timeAttendanceData['employee']                =   $employeesCount;
            $timeAttendanceData['date']                     =   $today;
            $timeAttendanceData['period_from']             =   $dateFrom;
            $timeAttendanceData['period_to']               =   $dateTo;
            $timeAttendanceData['filter']                  =   $filter;
            $timeAttendanceData['ot_approved_hrs']          =   $totalOTHrsApproved;
            $timeAttendanceData['ot_request_hrs']           =   $totalOTHrsReq;
            $timeAttendanceData['ot_total_hr']              =   $totalOTSum;
            $timeAttendanceData['over_time_request']        =   $employeeOTReq;
            $timeAttendanceData['requires_break']           =   $requireBreak;
            $timeAttendanceData['leave_requests']           =   $leave_requests;


            $response['status']                             =   true;
            $response['message']                            =   'Time TimeAttendance ' . $available_rank . ' Dashboard';
            $response['time_attendance']                    =   $timeAttendanceData;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::error('timeAttendanceHRDashboard: ' . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * Additive fields for an OT row in an approval list (mobile Dec-1): requested_at, user_id and
     * ot_month_hours = that employee's APPROVED overtime (parent_attendaces.OTStatus, what payroll
     * pays) in the current calendar month, "HH:MM". requested_at = when the OT was logged at
     * checkout (employee_overtimes.created_at), else the attendance row's created_at.
     * Returns a closure taking the row (needs emp_id/Emp_id + admin_id). Two queries per list.
     */
    private function otApprovalExtras(int $resortId, $rows, string $idField, string $createdField = 'created_at')
    {
        $tz         = config('app.timezone');
        $empIds     = $rows->map(fn ($r) => $r->emp_id ?? $r->Emp_id)->unique()->values()->all();
        $monthMins  = ParentAttendace::where('resort_id', $resortId)->whereIn('Emp_id', $empIds ?: [0])
            ->where('OTStatus', 'Approved')->whereNotNull('OverTime')
            ->whereBetween('date', [Carbon::now($tz)->startOfMonth()->toDateString(), Carbon::now($tz)->endOfMonth()->toDateString()])
            ->get(['Emp_id', 'OverTime'])->groupBy('Emp_id')
            ->map(fn ($g) => $g->sum(function ($r) {
                [$h, $m] = array_pad(explode(':', (string) $r->OverTime), 2, 0);
                return (int) $h * 60 + (int) $m;
            }));
        $loggedAt   = DB::table('employee_overtimes')->where('resort_id', $resortId)
            ->whereIn('parent_attendance_id', $rows->pluck($idField)->all() ?: [0])
            ->groupBy('parent_attendance_id')->selectRaw('parent_attendance_id, MIN(created_at) as at')
            ->pluck('at', 'parent_attendance_id');

        return function ($row) use ($tz, $monthMins, $loggedAt, $idField, $createdField) {
            // created_at accessors on these models return d/m/Y H:i — read the stored value.
            $at   = $loggedAt[$row->{$idField}] ?? ($row instanceof \Illuminate\Database\Eloquent\Model ? $row->getRawOriginal($createdField) : ($row->{$createdField} ?? null));
            $mins = (int) ($monthMins[$row->emp_id ?? $row->Emp_id] ?? 0);
            return [
                'requested_at'   => $at ? Carbon::parse($at, $tz)->toIso8601String() : null,
                'user_id'        => isset($row->admin_id) ? (int) $row->admin_id : null,
                'ot_month_hours' => sprintf('%02d:%02d', intdiv($mins, 60), $mins % 60),
            ];
        };
    }

    /**
     * Additive fields for a pending leave in an approval list (mobile Dec-1): requested_at, user_id,
     * leave_balance_days = balance of that leave type before this request (getEmployeeLeaveBalance
     * subtracts Approved leave only, so a Pending request isn't in it yet); null = no entitlement row.
     */
    public static function leaveApprovalExtras(int $resortId, $row): array
    {
        $catId   = (int) ($row->leave_category_id ?? 0);
        $balance = $catId ? (Common::getEmployeeLeaveBalance($row->emp_id, $resortId, $catId)[$catId]['balance'] ?? null) : null;
        $adminId = $row->admin_id ?? $row->admin_parent_id ?? null;
        // EmployeeLeave formats created_at as d/m/Y H:i through an accessor — read the stored value.
        $created = $row instanceof \Illuminate\Database\Eloquent\Model ? $row->getRawOriginal('created_at') : ($row->created_at ?? null);
        return [
            'requested_at'       => $created ? Carbon::parse($created, config('app.timezone'))->toIso8601String() : null,
            'user_id'            => $adminId ? (int) $adminId : null,
            'leave_balance_days' => $balance,
        ];
    }

    /**
     * Resolve which employee a manual check-in/out acts on. Defaults to the
     * caller's own employee (self check-in/out, the original behaviour).
     * The Time & Attendance To-Do List sends other employees' pending
     * items to HOD/HR/EXCOM to resolve — without this, manualCheckIn/
     * manualCheckOut always looked up the attendance row under the
     * caller's own Emp_id, so resolving a subordinate's item 404'd with
     * "Attendance record not found" even though the row exists.
     *
     * Returns [$targetEmployee, null] on success, or [null, $errorResponse]
     * if the caller isn't allowed to act on the requested employee.
     */
    private function resolveTargetEmployeeForManualAction(Request $request, $user, $employee)
    {
        $requestedEmployeeId = $request->input('employee_id');
        if (empty($requestedEmployeeId) || (int) $requestedEmployeeId === (int) $employee->id) {
            return [$employee, null];
        }

        $targetEmployee = Employee::where('id', $requestedEmployeeId)->where('resort_id', $user->resort_id)->first();
        if (!$targetEmployee) {
            return [null, response()->json(['success' => false, 'message' => 'Employee not found'], 404)];
        }

        $rank       = $employee->rank ?? null;
        $deptId     = $employee->Dept_id ?? null;
        // Verify-3 M5: shared alias rules (accent/invisible-character safe, names protected by the department hook).
        $department = $deptId ? ResortDepartment::where('id', $deptId)->where('resort_id', $user->resort_id)->first(['id']) : null;
        $isHRDept   = Common::isHRDepartment($deptId, $user->resort_id);
        $isEODept   = Common::isExecutiveOfficeDepartment($deptId, $user->resort_id);

        $rankPosition = Common::getEmployeeRankPosition($employee);
        $isGM    = ($rankPosition['position'] ?? '') === 'GM' || ($rankPosition['rank'] ?? '') === 'GM';
        $isEXCOM = ($rankPosition['position'] ?? '') === 'EXCOM' || ($rankPosition['rank'] ?? '') === 'EXCOM' || $rank == 1 || $rank === '1';
        $isHOD   = ($rank == 2 || $rank === '2');

        $canViewAll = ($isHRDept || $isEODept) && ($isGM || $isEXCOM || $isHOD);
        // HOD and EXCOM get identical dept-wide permission for a non-HR
        // department — was HOD-only.
        $isDeptHOD  = (($isHOD || $isEXCOM) && $deptId && $department && !$isHRDept);

        $isAllowed = $canViewAll
            || ($isDeptHOD && (int) $targetEmployee->Dept_id === (int) $deptId)
            || in_array((int) $targetEmployee->id, Common::getSubordinates($employee->id), true);

        if (!$isAllowed) {
            return [null, response()->json(['success' => false, 'message' => 'You do not have permission to act on this employee\'s attendance.'], 403)];
        }

        return [$targetEmployee, null];
    }

    public function manualCheckIn(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        // Validate request data
        $validator = Validator::make($request->all(), [
            'current_time'                                  =>  'required',
            'current_date'                                  =>  'required',
            'in_time_location'                              =>  'required',
            'flag'                                          =>  'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee;

        [$targetEmployee, $permissionError]                 =   $this->resolveTargetEmployeeForManualAction($request, $user, $employee);
        if ($permissionError) {
            return $permissionError;
        }
        $emp_id                                             =   $targetEmployee->id;
        // The client's `current_time` was stored verbatim — if the device
        // formats it with a 12-hour pattern and no AM/PM marker, 10:23 PM
        // and 10:23 AM arrive as the identical string "10:23:00", so
        // whichever showed up first silently became "AM" downstream.
        // Server time is unambiguous 24-hour and isn't subject to the
        // client's clock/format, so use it as the source of truth.
        $checkInTime                                        =   Carbon::now()->format('H:i:s');
        // A-04: current_date was taken from the phone verbatim — an
        // employee could set their device's clock back (or forward) and
        // check in against a past/future date, creating a falsified
        // attendance record. Same reasoning as the time fix above: server
        // date is the source of truth for when a check-in actually happens.
        $date                                               =   Carbon::now(config('app.timezone'))->format('Y-m-d');
        // Ensure in_time_location is a string (handle array case like GPS coordinates)
        $inTimeLocationRaw                                  =   $request->in_time_location;
        $inTimeLocation                                     =   is_array($inTimeLocationRaw) ? json_encode($inTimeLocationRaw) : (string)$inTimeLocationRaw;
        $flag                                               =   $request->flag;
        // Resolved below (once $rosterData is looked up) and merged into
        // every ChildAttendace::create() branch in this method.
        $inTimeGeofence                                     =   ['lat' => null, 'lng' => null, 'accuracy' => null, 'within' => null];

        try {
            DB::beginTransaction(); // Start transaction

            // QA M5-H3 (rule 4): the day is the date the shift starts. Arriving after midnight, before the end of
            // last night's overnight shift that has no attendance yet, is a (late) check-in on that night's shift.
            $prevDate                                       =   Carbon::parse($date)->subDay()->format('Y-m-d');
            $prevEntry                                      =   DutyRosterEntry::where('Emp_id', $emp_id)->where('resort_id', $user->resort_id)->whereDate('date', $prevDate)->first();
            $prevShift                                      =   $prevEntry ? ShiftSettings::where('resort_id', $user->resort_id)->where('id', $prevEntry->Shift_id)->first() : null;
            if ($prevShift && substr((string) $prevShift->EndTime, 0, 5) < substr((string) $prevShift->StartTime, 0, 5)
                    && substr($checkInTime, 0, 5) < substr((string) $prevShift->EndTime, 0, 5)
                    && !ParentAttendace::where('resort_id', $user->resort_id)->where('Emp_id', $emp_id)->whereDate('date', $prevDate)->exists()) {
                $date                                       =   $prevDate;
            }

            // QA M5-C1/H10/M2 (rules 3, 6, 7): one attendance row per day. An open punch (also last night's, still
            // open after midnight) answers "already checked in"; a day already worked, marked by a manager or on
            // approved leave is refused instead of getting a second row that payroll would pay again.
            $openPunch                                      =   ParentAttendace::where('resort_id', $user->resort_id)->where('Emp_id', $emp_id)
                ->whereBetween('date', [Carbon::parse($date)->subDay()->format('Y-m-d'), $date])
                ->whereNotNull('CheckingTime')->where('CheckingTime', '!=', '')
                ->where(fn ($q) => $q->whereNull('CheckingOutTime')->orWhere('CheckingOutTime', '')->orWhere('CheckingOutTime', '00:00'))
                ->whereIn('Status', ['Present', 'On-Time', 'Late'])
                ->orderByDesc('date')->first();
            // Reviewer: yesterday's open punch only counts when it is an overnight shift still running — a day
            // shift someone forgot to close must not block today's check-in (and get closed with today's time).
            if ($openPunch && Carbon::parse($openPunch->date)->format('Y-m-d') !== $date) {
                $openShift                                  =   $openPunch->Shift_id ? ShiftSettings::where('resort_id', $user->resort_id)->where('id', $openPunch->Shift_id)->first() : null;
                if (!$openShift || substr((string) $openShift->EndTime, 0, 5) >= substr((string) $openShift->StartTime, 0, 5)
                        || substr($checkInTime, 0, 5) >= substr((string) $openShift->StartTime, 0, 5)) {
                    $openPunch                              =   null;
                }
            }
            if ($openPunch) {
                DB::rollBack();
                return response()->json(['status' => true, 'message' => 'Already Checked In Today', 'attendance_data' => [
                    'parent_attendance_data' => $openPunch,
                    'child_attendance_data'  => ChildAttendace::where('Parent_attd_id', $openPunch->id)->first(),
                ]]);
            }
            $ParentAttendance                               =   ParentAttendace::where('resort_id', $user->resort_id)->where('date', $date)->where('Emp_id', $emp_id)->first();
            if ($ParentAttendance && !in_array($ParentAttendance->Status, ['HalfDayLeave', 'ShortLeave'], true)) {
                DB::rollBack();
                if (in_array($ParentAttendance->Status, ['FullDayLeave', 'Sick'], true)) {
                    $refusal                                =   'You are on approved leave today. Ask HR to cancel the leave first.';
                } elseif (empty($ParentAttendance->CheckingTime) || in_array($ParentAttendance->Status, ['Absent', 'DayOff'], true)) {
                    $refusal                                =   'Your attendance for today has already been marked by your manager. Ask them if anything needs to change.';
                } else {
                    $refusal                                =   'You have already checked in and out today. If you came back to work, ask your manager to add the time.';
                }
                return response()->json(['status' => false, 'success' => false, 'message' => $refusal], 422);
            }

            // Get employee rank to determine if roster check is required
            // (the employee whose attendance this is — not necessarily the
            // caller, when a HOD/HR/EXCOM is resolving it on their behalf).
            $employeeRank                                    =   $targetEmployee->rank ?? null;
            $positionRankConfig                             =   config('settings.Position_Rank', []);
            $isSupervisorOrLineWorker                       =   in_array($employeeRank, ['5', '6']); // '5' => 'SUP', '6' => 'LINE WORKERS'

            // The roster covering today, as check-out uses — this took the
            // employee's oldest roster, so a zone set on a later week never
            // applied at check-in. Falls back to any roster as before.
            $rosterData                                      =  DutyRoster::where('resort_id', $user->resort_id)->where('Emp_id', $emp_id)
                ->whereIn('id', DutyRosterEntry::where('Emp_id', $emp_id)->whereDate('date', $date)->select('roster_id'))->first()
                ?? DutyRoster::where('resort_id', $user->resort_id)->where('Emp_id', $emp_id)->first();
            $inTimeGeofence                                 =   $this->resolveGeofenceCheck($inTimeLocationRaw, $rosterData);
            $timeAttendance                                 =   [];
            $childAttendace = null;

            // Check if duty roster entry exists for this specific date
            $dutyRosterEntry = null;
            // if ($rosterData) {
                // $dutyRosterEntry = DutyRosterEntry::where('roster_id', $rosterData->id)
                if($dutyRosterEntry == null){
                    $dutyRosterEntry = DutyRosterEntry::where('Emp_id', $emp_id)
                            ->where('resort_id', $user->resort_id)
                            ->whereDate('date', $date)
                            ->first();
                }
            // }

            // Validate: Employee must have a duty roster entry for the specific date.
            // QA M5-M7 (rule 11): GM, EXCOM and HOD (and MD / engineering head) without one punch for the record
            // only — no shift, no overtime, no late mark (the no-roster branch below). Everyone else needs a roster.
            $isManagementRank                               =   in_array((string) $employeeRank, ['1', '2', '8', '9', '11'], true);
            if (!$dutyRosterEntry && !$isManagementRank) {
                DB::rollBack();
                $response['status']                             =   false;
                $response['message']                            =   'Employee does not have a duty roster entry for this date. Please contact your HOD first.';
                return response()->json($response);
            }
            if (!$dutyRosterEntry) {
                $rosterData                                     =   null; // record-only punch, handled by the no-roster branch below
            }

            // Only check roster requirement for supervisors and line workers (legacy check)
            if($isSupervisorOrLineWorker && !$rosterData){
                $response['status']                             =   false;
                $response['message']                            =   'Employee does not have a duty roster for today';
                return response()->json($response);
            }

            if($rosterData && $dutyRosterEntry){
                // Use roster_id from the entry for this date so dashboard and todo list match (same table/join)
                $roster_id                                      =   $dutyRosterEntry->roster_id;
                // Use shift_id from duty roster entry if available, otherwise from roster template
                $shift_id                                       =   $dutyRosterEntry->Shift_id ?? $rosterData->Shift_id;
                $shiftData                                      =   ShiftSettings::where('resort_id', $user->resort_id)->where('id', $shift_id)->first();

                if($shiftData){
                    // Set DayWiseTotalHours to 00:00 on check-in - will be calculated on check-out
                    $dayWiseTotalHours = '00:00';

                    if ($ParentAttendance) {
                        // Check if employee has already checked out
                        // If they have checked out (CheckingOutTime is not NULL and not empty), allow a new check-in
                        $hasCheckedOut = !empty($ParentAttendance->CheckingOutTime) && $ParentAttendance->CheckingOutTime != '00:00';

                        if (!$hasCheckedOut) {
                            // Employee hasn't checked out yet, so they're already checked in
                            $timeAttendance['parent_attendance_data']       =   $ParentAttendance;
                            $timeAttendance['child_attendance_data'] = ChildAttendace::where('Parent_attd_id',$ParentAttendance->id)->first();
                            $response['status']                             =   true;
                            $response['message']                            =   'Already Checked In Today';
                            $response['attendance_data']                    =   $timeAttendance;
                            return response()->json($response);
                        }
                        // If they have checked out, continue to create a new attendance record below
                    }

                    // Create new attendance record (either no previous record, or previous record had checkout)
                    if (!$ParentAttendance || (!empty($ParentAttendance->CheckingOutTime) && $ParentAttendance->CheckingOutTime != '00:00')) {
                        $ParentAttendance = ParentAttendace::create([
                            'Emp_id'                                =>  $emp_id,
                            'date'                                  =>  $date,
                            'CheckingTime'                          =>  $checkInTime,
                            'Status'                                =>  'Present',
                            'CheckInCheckOut_Type'                  =>  $flag,
                            'resort_id'                             =>  $user->resort_id,
                            'DayWiseTotalHours'                     =>  $dayWiseTotalHours,
                            'Shift_id'                              =>  $shift_id,
                            'roster_id'                             =>  $roster_id,
                        ]);

                        $childAttendace = ChildAttendace::create([
                            'Parent_attd_id'                        =>  $ParentAttendance->id,
                            'InTime_out'                            =>  $checkInTime,
                            'OutTime_out'                           =>  '00:00', // Default for check-in
                            'InTime_Location'                       =>  $inTimeLocation,
                            'InTime_Latitude'                       =>  $inTimeGeofence['lat'],
                            'InTime_Longitude'                      =>  $inTimeGeofence['lng'],
                            'InTime_Accuracy'                       =>  $inTimeGeofence['accuracy'],
                            'InTime_WithinGeofence'                 =>  $inTimeGeofence['within'],
                            'InTime_GeofenceName'                   =>  $inTimeGeofence['name'],
                        ]);
                    } else {
                        // This else block should not be needed, but keeping for safety
                        $childAttendace = ChildAttendace::where('Parent_attd_id', $ParentAttendance->id)->first();
                    }
                }else{
                    // Only require shift settings for supervisors and line workers
                    if($isSupervisorOrLineWorker){
                        $response['status']                             =   false;
                        $response['message']                            =   'Employee does not have a shift settings for today';
                        return response()->json($response);
                    }
                    // For non-SUP/LINE WORKER with roster but no shift, use default values
                    if(!$isSupervisorOrLineWorker){
                        // Set DayWiseTotalHours to 00:00 on check-in - will be calculated on check-out
                        $defaultDayWiseTotalHours                       =   '00:00';
                        if ($ParentAttendance) {
                            // Check if employee has already checked out
                            $hasCheckedOut = !empty($ParentAttendance->CheckingOutTime) && $ParentAttendance->CheckingOutTime != '00:00';

                            if (!$hasCheckedOut) {
                                // Employee hasn't checked out yet, so they're already checked in
                                $timeAttendance['parent_attendance_data']       =   $ParentAttendance;
                                $timeAttendance['child_attendance_data'] = ChildAttendace::where('Parent_attd_id',$ParentAttendance->id)->first();
                                $response['status']                             =   true;
                                $response['message']                            =   'Already Checked In Today';
                                $response['attendance_data']                    =   $timeAttendance;
                                return response()->json($response);
                            }
                            // If they have checked out, continue to create a new attendance record below
                        }

                        // Create new attendance record (either no previous record, or previous record had checkout)
                        if (!$ParentAttendance || (!empty($ParentAttendance->CheckingOutTime) && $ParentAttendance->CheckingOutTime != '00:00')) {
                            $ParentAttendance = ParentAttendace::create([
                                'Emp_id'                                =>  $emp_id,
                                'date'                                  =>  $date,
                                'CheckingTime'                          =>  $checkInTime,
                                'Status'                                =>  'Present',
                                'CheckInCheckOut_Type'                  =>  $flag,
                                'resort_id'                             =>  $user->resort_id,
                                'DayWiseTotalHours'                     =>  $defaultDayWiseTotalHours,
                                'Shift_id'                              =>  $shift_id ?? 0,
                                'roster_id'                             =>  $roster_id,
                            ]);

                            $childAttendace = ChildAttendace::create([
                                'Parent_attd_id'                        =>  $ParentAttendance->id,
                                'InTime_out'                            =>  $checkInTime,
                                'OutTime_out'                           =>  '00:00', // Default for check-in
                                'InTime_Location'                       =>  $inTimeLocation,
                                // This branch never captured geofence data
                                // at all (not just the name) — same
                                // $inTimeGeofence computed once earlier in
                                // this method, just never written here.
                                'InTime_Latitude'                       =>  $inTimeGeofence['lat'],
                                'InTime_Longitude'                      =>  $inTimeGeofence['lng'],
                                'InTime_Accuracy'                       =>  $inTimeGeofence['accuracy'],
                                'InTime_WithinGeofence'                 =>  $inTimeGeofence['within'],
                                'InTime_GeofenceName'                   =>  $inTimeGeofence['name'],
                            ]);
                        }
                    }
                }
            }

            // Handle check-in for employees without roster (GM, EXCOM, HOD, MGR)
            if(!$rosterData && !$isSupervisorOrLineWorker){
                // Check if already checked in
                if ($ParentAttendance) {
                    // Check if employee has already checked out
                    $hasCheckedOut = !empty($ParentAttendance->CheckingOutTime) && $ParentAttendance->CheckingOutTime != '00:00';

                    if (!$hasCheckedOut) {
                        // Employee hasn't checked out yet, so they're already checked in
                        $timeAttendance['parent_attendance_data']       =   $ParentAttendance;
                        $timeAttendance['child_attendance_data'] = ChildAttendace::where('Parent_attd_id',$ParentAttendance->id)->first();
                        $response['status']                             =   true;
                        $response['message']                            =   'Already Checked In Today';
                        $response['attendance_data']                    =   $timeAttendance;
                        return response()->json($response);
                    }
                    // If they have checked out, continue to create a new attendance record below
                }

                // Create new attendance record (either no previous record, or previous record had checkout)
                if (!$ParentAttendance || (!empty($ParentAttendance->CheckingOutTime) && $ParentAttendance->CheckingOutTime != '00:00')) {
                    // Create attendance without roster data (use default values)
                    $defaultShiftId                                 =   0; // Default shift ID for non-roster employees
                    $defaultRosterId                                =   0; // Default roster ID for non-roster employees
                    // Set DayWiseTotalHours to 00:00 on check-in - will be calculated on check-out
                    $defaultDayWiseTotalHours                       =   '00:00';

                    $ParentAttendance = ParentAttendace::create([
                        'Emp_id'                                =>  $emp_id,
                        'date'                                  =>  $date,
                        'CheckingTime'                          =>  $checkInTime,
                        'Status'                                =>  'Present',
                        'CheckInCheckOut_Type'                  =>  $flag,
                        'resort_id'                             =>  $user->resort_id,
                        'DayWiseTotalHours'                     =>  $defaultDayWiseTotalHours,
                        'Shift_id'                              =>  $defaultShiftId,
                        'roster_id'                             =>  $defaultRosterId,
                    ]);

                    $childAttendace = ChildAttendace::create([
                        'Parent_attd_id'                        =>  $ParentAttendance->id,
                        'InTime_out'                            =>  $checkInTime,
                        'OutTime_out'                           =>  '00:00', // Default for check-in
                        'InTime_Location'                       =>  $inTimeLocation,
                        'InTime_Latitude'                       =>  $inTimeGeofence['lat'],
                        'InTime_Longitude'                      =>  $inTimeGeofence['lng'],
                        'InTime_Accuracy'                       =>  $inTimeGeofence['accuracy'],
                        'InTime_WithinGeofence'                 =>  $inTimeGeofence['within'],
                        'InTime_GeofenceName'                   =>  $inTimeGeofence['name'],
                    ]);
                }
            }
            $timeAttendance['parent_attendance_data']   =   $ParentAttendance;
            $timeAttendance['child_attendance_data']    =   $childAttendace;

            // A-04: geofence never blocks the punch — just flags it for the
            // employee's HOD/EXCOM to review.
            Common::flagGeofenceReviewIfNeeded($ParentAttendance, $user->resort_id, $targetEmployee, $inTimeGeofence['within']);

            DB::commit(); // Commit transaction

            // Only the target employee's own self-check-in skips this —
            // notify them when someone else (HR/HOD/EXCOM) recorded it.
            if ((int) $targetEmployee->id !== (int) $employee->id) {
                Common::notifyEmployees(
                    $user->resort_id,
                    [$targetEmployee->id],
                    'Attendance Check-In Recorded',
                    'Your check-in for ' . $date . ' was recorded on your behalf by ' . (trim(($employee->first_name ?? '') . ' ' . ($employee->last_name ?? '')) ?: 'HR/your manager') . '.',
                    'Attendance',
                    $ParentAttendance->id,
                    'manual-check-in'
                );
            }

            $response['status']                             =   true;
            $response['message']                            =   'Added the Check-In Attendance Entry';
            $response['attendance_data']                    =   $timeAttendance;
            return response()->json($response);

        } catch (\Exception $e) {
            DB::rollBack(); // Rollback transaction on error
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function breakCheckInCheckOut(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'attendace_id'                                  =>  'required',
            'flag'                                          =>  'required|in:break_out,break_in',
            'break_out_time'                                =>  'required_if:flag,break_out',
            'break_in_time'                                 =>  'required_if:flag,break_in',
            'out_time_location'                             =>  'required_if:flag,break_out',
            'in_time_location'                              =>  'required_if:flag,break_in',
            'break_id'                                      =>  'required_if:flag,break_in',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee;
        $attendaceId                                        =   $request->attendace_id;
        // QA M5-M5: break times come from the server clock, like check-in/out (the phone's string could be
        // 12-hour, carry seconds — "08:30:15" was a 500 — or be set back).
        $breakOutTime                                       =   Carbon::now()->format('H:i');
        $breakInTime                                        =   Carbon::now()->format('H:i');
        $flag                                               =   $request->flag;
        $break_id                                           =   $request->break_id;

        // A-03: attendace_id was never checked against the caller at all —
        // any authenticated employee could add/close a break on ANY other
        // employee's attendance record (any resort) by guessing the id.
        // Same self-or-permitted-target resolution manualCheckIn/
        // manualCheckOut already use.
        [$targetEmployee, $permissionError]                 =   $this->resolveTargetEmployeeForManualAction($request, $user, $employee);
        if ($permissionError) {
            return $permissionError;
        }
        $parentAttendanceForBreak = ParentAttendace::where('id', $attendaceId)
            ->where('resort_id', $user->resort_id)
            ->where('Emp_id', $targetEmployee->id)
            ->first();
        if (!$parentAttendanceForBreak) {
            return response()->json(['success' => false, 'message' => 'Attendance record not found'], 404);
        }

        try {
            DB::beginTransaction();
            if ($flag == 'break_out') {
                $hasOpenBreak                               =   BreakAttendaces::where('Parent_attd_id', $attendaceId)
                    ->where(fn ($q) => $q->whereNull('Break_InTime')->orWhere('Break_InTime', ''))->exists();
                if ($hasOpenBreak) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => 'A break is already open. End it before starting another.'], 422);
                }
                $breakData                                  =   BreakAttendaces::create([
                    'Parent_attd_id'                        =>  $attendaceId,
                    'Break_OutTime'                         =>  $breakOutTime,
                    'OutTime_Location'                      =>  $request->out_time_location,
                ]);
            } elseif ($flag == 'break_in') {
                $breakData                                  =   BreakAttendaces::where('Parent_attd_id', $attendaceId)->where('id', $break_id)->whereNotNull('Break_OutTime')
                    ->where(fn ($q) => $q->whereNull('Break_InTime')->orWhere('Break_InTime', ''))->first();

                if (!$breakData) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => 'No open break was found to end.'], 404);
                }

                // Get parent attendance to get the date for proper day handling
                $parentAttendance = ParentAttendace::find($attendaceId);
                $attendanceDate = $parentAttendance ? $parentAttendance->date : Carbon::today()->format('Y-m-d');

                // Parse break times with date for proper day handling
                $attendanceDate = Carbon::parse($attendanceDate)->format('Y-m-d');
                $breakOutDateTime = Carbon::createFromFormat('Y-m-d H:i', $attendanceDate . ' ' . substr((string) $breakData->Break_OutTime, 0, 5));
                $breakInDateTime = Carbon::createFromFormat('Y-m-d H:i', $attendanceDate . ' ' . substr((string) $breakInTime, 0, 5));

                // Handle overnight breaks (break in is next day)
                if ($breakInDateTime->lt($breakOutDateTime)) {
                    $breakInDateTime->addDay();
                }

                // Calculate break duration in minutes
                $totalBreakMinutes = (int) $breakOutDateTime->diffInMinutes($breakInDateTime, true);

                // Ensure break time is not negative
                if ($totalBreakMinutes < 0) {
                    $totalBreakMinutes = 0;
                }

                // Convert to HH:MM format
                $totalBreakHours = floor($totalBreakMinutes / 60);
                $totalBreakMins = $totalBreakMinutes % 60;
                $totalBreakTime = sprintf('%02d:%02d', $totalBreakHours, $totalBreakMins);

                // Update break record
                $breakData->Break_InTime = $breakInTime;
                $breakData->Total_Break_Time = $totalBreakTime;
                $breakData->InTime_Location = $request->in_time_location;
                $breakData->save();
            }

            DB::commit();
            $response['status']                             =   true;
            $response['message']                            =   'Added The Break Entry';
            $response['break_data']                         =   $breakData;
            return response()->json($response);
        } catch (\Exception $e) {
            DB::rollBack(); // Rollback on error
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function manualCheckOut(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        // Validate request data
        $validator = Validator::make($request->all(), [
            'attendace_id'                                  =>  'required',
            'current_time'                                  =>  'required',
            'current_date'                                  =>  'required',
            'out_time_location'                             =>  'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee;

        [$targetEmployee, $permissionError]                 =   $this->resolveTargetEmployeeForManualAction($request, $user, $employee);
        if ($permissionError) {
            return $permissionError;
        }
        $emp_id                                             =   $targetEmployee->id;
        // Same AM/PM ambiguity as manualCheckIn — use server time, not the
        // client's raw current_time string.
        $checkOutTime                                       =   Carbon::now()->format('H:i:s');
        $date                                               =   $request->current_date;
        $outTimeLocation                                    =   $request->out_time_location;
        $attendaceId                                        =   $request->attendace_id;

        try {
            DB::beginTransaction(); // Start transaction

            // QA M5-H3 (rule 4): found by the punch itself, not the phone's date — a check-out after midnight
            // closes the shift that started the evening before (the row keeps the date the shift started).
            $ParentAttendance                               =   ParentAttendace::where('resort_id', $user->resort_id)->where('Emp_id', $emp_id)->where('id', $attendaceId)->first();

            if (!$ParentAttendance) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Attendance record not found'], 404);
            }
            $date                                           =   Carbon::parse($ParentAttendance->date)->format('Y-m-d');
            // QA M5-M5: a second check-out used to answer success while changing nothing.
            if (!empty($ParentAttendance->CheckingOutTime) && $ParentAttendance->CheckingOutTime !== '00:00') {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'You have already checked out for this shift.'], 422);
            }
            if (empty($ParentAttendance->CheckingTime)) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'There is no check-in to close on this attendance day.'], 422);
            }

            $outRosterData = $ParentAttendance->roster_id ? DutyRoster::find($ParentAttendance->roster_id) : null;
            $outTimeGeofence = $this->resolveGeofenceCheck($request->out_time_location, $outRosterData);

            $childAttendace                                 =   ChildAttendace::where('Parent_attd_id', $attendaceId)->whereNotNull('InTime_out')->first();
            $breakData                                      =   BreakAttendaces::where('Parent_attd_id', $attendaceId)->get();
            $timeAttendance                                 =   [];

            // Parse check-in and check-out times. CheckingTime on older
            // records may still be "H:i" (no seconds) from before check-in
            // time became server-authoritative, so accept both.
            $checkOutTimeCarbon                             =   Carbon::createFromFormat(strlen($checkOutTime) > 5 ? 'H:i:s' : 'H:i', $checkOutTime);
            $checkInTimeCarbon                              =   Carbon::createFromFormat(strlen($ParentAttendance->CheckingTime) > 5 ? 'H:i:s' : 'H:i', $ParentAttendance->CheckingTime);

            // Calculate actual worked time (check-out - check-in)
            // Handle case where checkout is next day (overnight shift)
            if ($checkOutTimeCarbon->lt($checkInTimeCarbon)) {
                $checkOutTimeCarbon->addDay();
            }

            $totalWorkMinutes                               =   (int) $checkOutTimeCarbon->diffInMinutes($checkInTimeCarbon, true);

            // Get Total Break Time from Break Table
            $totalBreakMinutes                              =   0;
            if ($breakData->isNotEmpty()) {
                foreach ($breakData as $break) {
                    if (!empty($break->Total_Break_Time)) {
                        $breakParts                         =   explode(':', $break->Total_Break_Time);
                        $totalBreakMinutes                  +=  ($breakParts[0] * 60) + $breakParts[1];
                    }
                }
            }

            // Final Work Time = (CheckOut - CheckIn) - Break Time
            $finalWorkMinutes                               =   $totalWorkMinutes - $totalBreakMinutes;

            // Ensure final work time is not negative
            if ($finalWorkMinutes < 0) {
                $finalWorkMinutes                           =   0;
            }

            // Convert final work time into HH:MM format
            $finalWorkHours                                 =   floor($finalWorkMinutes / 60);
            $finalWorkMins                                  =   $finalWorkMinutes % 60;
            $finalWorkTime                                  =   sprintf('%02d:%02d', $finalWorkHours, $finalWorkMins);

            if ($ParentAttendance->CheckingOutTime == NULL || $ParentAttendance->CheckingOutTime == '' || $ParentAttendance->CheckingOutTime === '00:00') {
                // If record exists, update it
                $ParentAttendance->CheckingOutTime          =   $checkOutTime;
                $ParentAttendance->DayWiseTotalHours        =   $finalWorkTime;
                $ParentAttendance->save();

                if ($childAttendace) {
                    $childAttendace->OutTime_out            =   $checkOutTime;
                    $childAttendace->OutTime_Location       =   $outTimeLocation;
                    $childAttendace->OutTime_Latitude       =   $outTimeGeofence['lat'];
                    $childAttendace->OutTime_Longitude      =   $outTimeGeofence['lng'];
                    $childAttendace->OutTime_Accuracy       =   $outTimeGeofence['accuracy'];
                    $childAttendace->OutTime_WithinGeofence =   $outTimeGeofence['within'];
                    $childAttendace->OutTime_GeofenceName   =   $outTimeGeofence['name'];
                    $childAttendace->save();
                }

                // Calculate and create overtime entries
                // Get shift information and expected overtime from roster
                $shiftId = $ParentAttendance->Shift_id ?? 0;
                $rosterId = $ParentAttendance->roster_id ?? null;
                $expectedOvertime = '00:00';


                // Get expected overtime from duty_roster_entries if roster exists
                if ($rosterId) {
                    $dutyRosterEntry = DutyRosterEntry::where('roster_id', $rosterId)
                        ->whereDate('date', $date)
                        ->first();

                    if ($dutyRosterEntry && !empty($dutyRosterEntry->OverTime) && $dutyRosterEntry->OverTime != '00:00') {
                        $expectedOvertime = $dutyRosterEntry->OverTime;
                    }

                }

                // Get shift settings for shift start and end times
                $shiftData = null;
                if ($shiftId > 0) {
                    $shiftData = ShiftSettings::where('id', $shiftId)
                        ->where('resort_id', $user->resort_id)
                        ->first();
                }

                // Only calculate overtime if shift data exists
                if ($shiftData) {
                    $shiftStartTime = $shiftData->StartTime; // Format: H:i
                    $shiftEndTime = $shiftData->EndTime; // Format: H:i


                    // Calculate overtime entries using helper function
                    $overtimeEntries = Common::calculateOvertimeEntries(
                        $ParentAttendance->CheckingTime, // Check-in time
                        $checkOutTime, // Check-out time
                        $shiftStartTime, // Shift start time
                        $shiftEndTime, // Shift end time
                        $date, // Date
                        $breakData->toArray(), // Break data
                        $expectedOvertime, // Expected overtime from roster
                        $user->resort_id // break rule + minimum overtime (QA M5-N1)
                    );


                    // Create overtime entries in database if any
                    if (!empty($overtimeEntries)) {
                        // Add location data to overtime entries
                        foreach ($overtimeEntries as &$entry) {
                            if ($entry['overtime_type'] === 'before_shift') {
                                $entry['start_location'] = $childAttendace->InTime_Location ?? null;
                                $entry['end_location'] = null; // Shift start location not tracked
                            } elseif ($entry['overtime_type'] === 'after_shift') {
                                $entry['start_location'] = null; // Shift end location not tracked
                                $entry['end_location'] = $outTimeLocation;
                            } else {
                                // Split overtime
                                $entry['start_location'] = $childAttendace->InTime_Location ?? null;
                                $entry['end_location'] = $outTimeLocation;
                            }
                        }

                        $createdOvertimeEntries = Common::createOvertimeEntries(
                            $user->resort_id,
                            $emp_id,
                            $shiftId,
                            $rosterId,
                            $ParentAttendance->id,
                            $date,
                            $overtimeEntries
                        );


                        $timeAttendance['overtime_entries'] = $createdOvertimeEntries;
                    }
                } else {
                }
            }

            $timeAttendance['parent_attendance_data']       =   $ParentAttendance;
            $timeAttendance['child_attendance_data']        =   $childAttendace;

            // A-04: geofence never blocks the punch — just flags it for the
            // employee's HOD/EXCOM to review.
            Common::flagGeofenceReviewIfNeeded($ParentAttendance, $user->resort_id, $targetEmployee, $outTimeGeofence['within']);

            DB::commit(); // Commit transaction

            // Only the target employee's own self-check-out skips this —
            // notify them when someone else (HR/HOD/EXCOM) recorded it.
            if ((int) $targetEmployee->id !== (int) $employee->id) {
                Common::notifyEmployees(
                    $user->resort_id,
                    [$targetEmployee->id],
                    'Attendance Check-Out Recorded',
                    'Your check-out for ' . $date . ' was recorded on your behalf by ' . (trim(($employee->first_name ?? '') . ' ' . ($employee->last_name ?? '')) ?: 'HR/your manager') . '.',
                    'Attendance',
                    $ParentAttendance->id,
                    'manual-check-out'
                );
            }

            $response['status']                             =   true;
            $response['message']                            =   'Added the Check-Out Attendance Entry';
            $response['attendance_data']                    =   $timeAttendance;
            return response()->json($response);
        } catch (\Exception $e) {
            DB::rollBack(); // Rollback transaction on error
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * A-04 (decided 2026-09-27): confirm or reject a geofence-flagged
     * attendance day. Gated with the same Common::canManageAttendanceFor()
     * used by A-01/A-02 (HR/GM, or the employee's own HOD/EXCOM — never the
     * employee themselves). Confirmed = stays paid (Status untouched,
     * already 'Present'); rejected flips Status to 'Absent' so payroll's
     * existing Status-based pay calculation picks it up with no separate
     * payroll change needed.
     */
    public function reviewGeofenceFlag(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'attendance_id' => 'required|integer',
            'decision'      => 'required|in:confirmed,rejected',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $user     = Auth::guard('api')->user();
        $employee = $user->GetEmployee;

        $attendance = ParentAttendace::where('id', $request->attendance_id)
            ->where('resort_id', $user->resort_id)
            ->first();
        if (!$attendance) {
            return response()->json(['success' => false, 'message' => 'Attendance record not found'], 404);
        }
        if ($attendance->geofence_review_status !== 'pending') {
            return response()->json(['success' => false, 'message' => 'This attendance day is not awaiting geofence review.'], 422);
        }
        if (!Common::canManageAttendanceFor($attendance->Emp_id, $employee)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }

        $attendance->geofence_review_status = $request->decision;
        $attendance->geofence_reviewed_by = $employee->id;
        if ($request->decision === 'rejected') {
            $attendance->Status = 'Absent';
        }
        $attendance->save();
        if ($request->decision === 'rejected') {
            Common::syncAttendanceOvertime($attendance->id, $user->id); // QA M5-C2: an Absent day keeps no approved overtime
        }

        Common::notifyEmployees(
            $user->resort_id,
            [$attendance->Emp_id],
            'Geofence Attendance Review',
            'Your attendance for ' . $attendance->date . ' was ' . $request->decision . ' after geofence review.',
            'Attendance',
            $attendance->id,
            'geofence-review'
        );

        return response()->json(['success' => true, 'message' => 'Attendance ' . $request->decision . '.']);
    }

    /**
     * Fully-automatic punch in/out, driven by the app's own background
     * geofence monitoring (native OS geofencing — CLLocationManager /
     * Android Geofencing API) firing an enter/exit event, not a manual
     * button tap. Deliberately reuses manualCheckIn()/manualCheckOut() by
     * constructing a compatible synthetic Request and calling them
     * directly, rather than duplicating their duty-roster resolution,
     * shift lookup, and overtime logic — "automatic" and "manual" punches
     * go through the exact same validated path, they just differ in what
     * triggered them (flag = 'Geofence-Auto' marks that on check-in).
     * Auth::guard('api')->user() inside those methods resolves from the
     * real authenticated request (auth:api middleware already ran for
     * *this* request) — it doesn't depend on which Request object gets
     * passed as a plain method argument, so this is safe.
     */
    public function geofenceEvent(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'event'     => 'required|in:enter,exit',
            'latitude'  => 'required|numeric',
            'longitude' => 'required|numeric',
            'accuracy'  => 'nullable|numeric',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $user = Auth::guard('api')->user();
        $employee = $user->GetEmployee;
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Employee record not found.'], 404);
        }

        $now = Carbon::now();
        $locationPayload = [
            'latitude'  => (float) $request->latitude,
            'longitude' => (float) $request->longitude,
            'accuracy'  => $request->filled('accuracy') ? (float) $request->accuracy : null,
        ];

        if ($request->event === 'enter') {
            // Confirm the reported point is genuinely inside the zone
            // assigned to today's roster before triggering a punch —
            // the app's own geofence trigger should already guarantee
            // this, but GPS drift near a zone boundary can fire a false
            // "enter" just outside it, and the server is the one source
            // of truth manual check-in also relies on (resolveGeofenceCheck).
            // Same "take the latest roster row" rule as myGeofenceZone() —
            // an employee can accumulate several duty_rosters rows over
            // time, and a bare ->first() here picked the oldest one, which
            // routinely has no zone (or a stale one), while myGeofenceZone
            // (used for the app's own within-zone indicator) always looked
            // at the latest — the two endpoints silently disagreed. Also
            // prefers the latest row that actually has a zone set (see
            // myGeofenceZone) so a later zone-less roster block doesn't
            // shadow a real zone still configured on an earlier one.
            $rosterData = DutyRoster::where('resort_id', $user->resort_id)
                ->where('Emp_id', $employee->id)
                ->whereNotNull('geofence_zone_id')
                ->where('geofence_zone_id', '!=', '')
                ->where('geofence_zone_id', '!=', '0')
                ->orderByDesc('id')
                ->first();
            if (!$rosterData) {
                $rosterData = DutyRoster::where('resort_id', $user->resort_id)
                    ->where('Emp_id', $employee->id)
                    ->orderByDesc('id')
                    ->first();
            }
            $geofenceCheck = $this->resolveGeofenceCheck($locationPayload, $rosterData);
            if ($geofenceCheck['within'] !== true) {
                return response()->json([
                    'success' => false,
                    'message' => 'Reported location is not within the assigned geofence zone; no auto check-in.',
                ], 422);
            }

            $syntheticRequest = Request::create('', 'POST', [
                'current_time'     => $now->format('H:i:s'),
                'current_date'     => $now->format('Y-m-d'),
                'in_time_location' => $locationPayload,
                'flag'             => 'Geofencing', // QA M5-L1: the column is enum Manual/Geofencing/Biometric ('Geofence-Auto' was stored blank)
            ]);
            return $this->manualCheckIn($syntheticRequest);
        }

        // event === 'exit'
        // QA M5-H3: the open punch, not today's row — after midnight a night shift's row is dated yesterday.
        $parentAttendance = ParentAttendace::where('resort_id', $user->resort_id)
            ->where('Emp_id', $employee->id)
            ->whereBetween('date', [$now->copy()->subDay()->format('Y-m-d'), $now->format('Y-m-d')])
            ->whereNotNull('CheckingTime')->where('CheckingTime', '!=', '')
            ->where(fn ($q) => $q->whereNull('CheckingOutTime')->orWhere('CheckingOutTime', '')->orWhere('CheckingOutTime', '00:00'))
            ->orderByDesc('date')
            ->first();
        // Reviewer: a row from yesterday only when it is an overnight shift — never auto-close a day shift someone
        // forgot to close yesterday with today's exit time.
        if ($parentAttendance && Carbon::parse($parentAttendance->date)->format('Y-m-d') !== $now->format('Y-m-d')) {
            $openShift = $parentAttendance->Shift_id ? ShiftSettings::where('resort_id', $user->resort_id)->where('id', $parentAttendance->Shift_id)->first() : null;
            if (!$openShift || substr((string) $openShift->EndTime, 0, 5) >= substr((string) $openShift->StartTime, 0, 5)) {
                $parentAttendance = null;
            }
        }
        $hasCheckedOut = $parentAttendance
            && !empty($parentAttendance->CheckingOutTime)
            && $parentAttendance->CheckingOutTime != '00:00';

        if (!$parentAttendance || $hasCheckedOut) {
            // No open check-in to close — an exit fired with nothing
            // punched in yet (or already punched out) isn't an error,
            // just nothing for this event to do.
            return response()->json(['success' => true, 'message' => 'No active check-in to close out.']);
        }

        // Reaching here means the employee physically left their assigned
        // geofence zone while still checked in — notify their reporting
        // manager (or, absent one, their department HOD) that attendance is
        // being auto-closed as a result.
        $managerId = !empty($employee->reporting_to) ? $employee->reporting_to : null;
        if (!$managerId) {
            $hod = Common::FindResortHODDepartment($user->resort_id, $employee->Dept_id);
            $managerId = $hod->id ?? null;
        }
        if ($managerId && (int) $managerId !== (int) $employee->id) {
            $empName = trim(($employee->first_name ?? '') . ' ' . ($employee->last_name ?? '')) ?: 'An employee';
            Common::notifyEmployees(
                $user->resort_id,
                [$managerId],
                'Employee Left Geofence Zone',
                $empName . ' left their assigned geofence zone mid-shift; their attendance has been auto checked-out.',
                'Attendance',
                $parentAttendance->id,
                'geofence-exit'
            );
        }

        $syntheticRequest = Request::create('', 'POST', [
            'attendace_id'      => $parentAttendance->id,
            'current_time'      => $now->format('H:i:s'),
            'current_date'      => $now->format('Y-m-d'),
            'out_time_location' => $locationPayload,
        ]);
        return $this->manualCheckOut($syntheticRequest);
    }

    /**
     * Home screen geofence lookup: the app sends the employee's current
     * location, this returns the zone assigned to their duty roster
     * (shape/coordinates/color so it can be drawn on a map) plus whether
     * the given point currently falls inside it, so the UI can show a
     * within/outside indicator or gate the break-in/break-out button
     * without waiting for an actual check-in attempt.
     */
    public function myGeofenceZone(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'latitude'  => 'nullable|numeric',
            'longitude' => 'nullable|numeric',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {
            $user     = Auth::guard('api')->user();
            $employee = $user->GetEmployee;
            if (!$employee) {
                return response()->json(['success' => false, 'message' => 'Employee record not found.'], 404);
            }

            // An employee can accumulate many duty_rosters template rows
            // over time (one per schedule range) — take the latest one so
            // an old/superseded roster's zone (or lack of one) doesn't win
            // over their current assignment. But if the latest block simply
            // didn't have a zone re-selected when it was created (e.g. next
            // week's roster was added without repeating the geofence
            // choice), that blank row shadowed a real zone still configured
            // on an earlier block — prefer the latest row that actually has
            // a zone set, and only fall back to the plain latest row if none
            // of them do.
            $rosterData = DutyRoster::where('resort_id', $user->resort_id)
                ->where('Emp_id', $employee->id)
                ->whereNotNull('geofence_zone_id')
                ->where('geofence_zone_id', '!=', '')
                ->where('geofence_zone_id', '!=', '0')
                ->orderByDesc('id')
                ->first();

            if (!$rosterData) {
                $rosterData = DutyRoster::where('resort_id', $user->resort_id)
                    ->where('Emp_id', $employee->id)
                    ->orderByDesc('id')
                    ->first();
            }

            $zones = $rosterData ? Common::resolveDutyRosterGeofences($rosterData->geofence_zone_id) : collect();

            if ($zones->isEmpty()) {
                return response()->json([
                    'success'  => true,
                    'message'  => 'No geofence zone configured for your duty roster.',
                    'geofence' => [],
                ]);
            }

            $hasCoords = $request->filled('latitude') && $request->filled('longitude');
            $geofence = $zones->map(function ($zone) use ($request, $hasCoords) {
                return [
                    'id'           => $zone->id,
                    'name'         => $zone->name,
                    'color'        => $zone->color,
                    'shape_type'   => $zone->shape_type,
                    'coordinates'  => json_decode($zone->coordinates, true),
                    'grace_period' => $zone->grace_period,
                    'within'       => $hasCoords
                        ? Common::isWithinGeofence((float) $request->latitude, (float) $request->longitude, $zone)
                        : null,
                ];
            })->values();

            return response()->json([
                'success'  => true,
                'message'  => 'Geofence zone fetched successfully.',
                'geofence' => $geofence,
            ]);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function hrTimeAttendance(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        // Validate request data
        $validator = Validator::make($request->all(), [
            'filter'                                        =>  'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee;
        $emp_id                                             =   $employee->id;

        try {

            $Dept_id                                        =   $employee->Dept_id;
            $Rank                                           =   $employee->rank;
            $resort_id                                      =   $user->resort_id;

            $EmpRank                                        =   config('settings.Position_Rank');
            $current_rank                                   =   $Rank ?? null;
            $available_rank                                 =   $EmpRank[$current_rank] ?? '';

            $startDate                                      =   Carbon::now();
            $endDate                                        =   Carbon::now();

            if ($request->filter === 'weekly') {
                $startDate                                  =   Carbon::now()->startOfWeek();
                $endDate                                    =   Carbon::now()->endOfWeek();
            } elseif ($request->filter === 'monthly') {
                $startDate                                  =   Carbon::now()->startOfMonth();
                $endDate                                    =   Carbon::now()->endOfMonth();
            }

            $startDate                                      =   $startDate->format('Y-m-d'); // Keep formatted date separate
            $endDate                                        =   $endDate->format('Y-m-d'); // Keep formatted date separate

            $attendanceData                                 =   DB::table('resort_departments as rd')
                                                                    ->leftJoin('resort_divisions as rdiv', 'rdiv.id', '=', 'rd.division_id')  // Left join to include all divisions
                                                                    ->leftJoinSub(function ($query) use ($startDate, $endDate) {
                                                                        $query->from('employees as e')
                                                                            ->leftJoin('resort_admins as t1', 't1.id', '=', 'e.Admin_Parent_id')
                                                                            ->leftJoin('parent_attendaces as t4', 't4.Emp_id', '=', 'e.id')
                                                                            ->whereBetween('t4.date', [$startDate, $endDate])
                                                                            ->select(
                                                                                'e.Dept_id',
                                                                                't1.first_name',
                                                                                't1.last_name',
                                                                                't1.profile_picture',
                                                                                'e.id as emp_id',
                                                                                DB::raw("COUNT(DISTINCT CASE WHEN t4.Status = 'Present' AND t4.CheckingTime IS NOT NULL AND TRIM(IFNULL(t4.CheckingTime,'')) NOT IN ('', '00:00', '00:00:00') THEN t4.date END) as present_days"),
                                                                                DB::raw("COUNT(DISTINCT CASE WHEN t4.Status = 'Absent' THEN t4.date END) as absent_days")
                                                                            )
                                                                            ->groupBy('e.Dept_id', 'e.id');
                                                                    }, 'employee_data', 'employee_data.Dept_id', '=', 'rd.id')  // Left join the employee data subquery
                                                                    ->where('rd.resort_id', $resort_id) // Filter by resort_id
                                                                    ->when(($deptIds = Common::getScopedDepartmentIds($employee)) !== null, fn ($q) => $q->whereIn('rd.id', $deptIds)) // run-5 P1
                                                                    ->select(
                                                                        'employee_data.emp_id',
                                                                        'rd.resort_id',
                                                                        'rd.name as department_name',
                                                                        'rdiv.name as division_name',
                                                                        'employee_data.first_name',
                                                                        'employee_data.last_name',
                                                                        DB::raw("COALESCE(employee_data.present_days, 0) as present_days"),
                                                                        DB::raw("COALESCE(employee_data.absent_days, 0) as absent_days")
                                                                    )->get();


            $response['status']                             =   true;
            $response['message']                            =   'Time TimeAttendance ' . $available_rank . ' Dashboard';
            $response['department_attendance_data']         =   $attendanceData;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * GET timeandattendance/day-people?date=YYYY-MM-DD (default today): every active employee the
     * caller may see (HR/GM whole resort, HOD/EXCOM own department) with their status for that day.
     * Status, first match wins:
     *   on_leave   approved leave covering the date (or roster/attendance FullDayLeave)
     *   present    a punch with a real check-in time
     *   day_off    roster (or attendance) DayOff
     *   absent     attendance row marked Absent; or a past date with no punch;
     *              or today after the rostered shift has ended with no punch
     *   not_in_yet today (or later) and the shift hasn't ended yet / no shift known
     * `rostered` = a duty_roster_entries row exists for the date. Week = Monday..date.
     */
    public function dayPeople(Request $request)
    {
        $validator = Validator::make($request->all(), ['date' => 'nullable|date_format:Y-m-d']);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'status' => false, 'errors' => $validator->errors()], 400);
        }

        $user       = Auth::guard('api')->user();
        $employee   = $user->GetEmployee;
        if (!$employee) {
            return response()->json(['success' => false, 'status' => false, 'message' => 'Employee record not found.'], 403);
        }
        $resort_id  = $user->resort_id;

        try {
            $tz         = config('app.timezone');
            $now        = Carbon::now($tz);
            $date       = $request->input('date') ?: $now->toDateString();
            $today      = $now->toDateString();
            $weekStart  = Carbon::parse($date, $tz)->startOfWeek(Carbon::MONDAY)->toDateString();
            $deptIds    = Common::getScopedDepartmentIds($employee);   // null = whole resort

            $people = Employee::join('resort_admins as ra', 'ra.id', '=', 'employees.Admin_Parent_id')
                ->leftJoin('resort_departments as rd', 'rd.id', '=', 'employees.Dept_id')
                ->where('employees.resort_id', $resort_id)
                ->where('ra.resort_id', $resort_id)
                ->where('employees.status', 'Active')
                ->when($deptIds !== null, fn ($q) => $q->whereIn('employees.Dept_id', $deptIds ?: [0]))
                ->orderBy('ra.first_name')->orderBy('ra.last_name')
                ->get(['employees.id', 'employees.Emp_id', 'employees.Admin_Parent_id', 'ra.first_name', 'ra.last_name', 'ra.gender', 'rd.name as department']);
            $ids = $people->pluck('id')->all();

            $hasTime    = fn ($t) => !in_array(trim((string) $t), ['', '0', '00:00', '00:00:00'], true);
            $hm         = fn ($t) => $hasTime($t) ? substr(trim((string) $t), 0, 5) : null;

            $roster = DB::table('duty_roster_entries as dre')
                ->leftJoin('shift_settings as ss', 'ss.id', '=', 'dre.Shift_id')
                ->where('dre.resort_id', $resort_id)->whereIn('dre.Emp_id', $ids ?: [0])
                ->whereBetween('dre.date', [$weekStart, $date])
                ->orderBy('dre.id')
                ->get(['dre.Emp_id', 'dre.date', 'dre.Status', 'ss.StartTime', 'ss.EndTime']);
            $rosterToday    = $roster->where('date', $date)->unique('Emp_id')->keyBy('Emp_id');
            $weekRostered   = $roster->whereNotIn('Status', ['DayOff', 'FullDayLeave'])->groupBy('Emp_id')
                ->map(fn ($rows) => $rows->pluck('date')->unique()->count());

            $punches = DB::table('parent_attendaces')
                ->where('resort_id', $resort_id)->whereIn('Emp_id', $ids ?: [0])
                ->whereBetween('date', [$weekStart, $date])
                ->orderBy('id')
                ->get(['Emp_id', 'date', 'Status', 'CheckingTime']);
            $checkedIn      = $punches->filter(fn ($p) => $hasTime($p->CheckingTime));
            $weekPresent    = $checkedIn->groupBy('Emp_id')->map(fn ($rows) => $rows->pluck('date')->unique()->count());
            $punchToday     = $checkedIn->where('date', $date)->groupBy('Emp_id')->map(fn ($rows) => $rows->first());
            $attStatusToday = $punches->where('date', $date)->groupBy('Emp_id')->map(fn ($rows) => $rows->pluck('Status')->all());

            $leaves = DB::table('employees_leaves as el')
                ->leftJoin('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
                ->where('el.resort_id', $resort_id)->whereIn('el.emp_id', $ids ?: [0])
                ->where('el.status', 'Approved')
                ->whereDate('el.from_date', '<=', $date)->whereDate('el.to_date', '>=', $date)
                ->orderByDesc('el.to_date')
                ->get(['el.emp_id', 'el.to_date', 'lc.leave_type'])
                ->unique('emp_id')->keyBy('emp_id');

            $pictures = Common::getResortUserPicturesBatch($people->pluck('Admin_Parent_id')->all());

            $rows = $people->map(function ($p) use ($date, $today, $now, $tz, $rosterToday, $weekRostered, $weekPresent, $punchToday, $attStatusToday, $leaves, $pictures, $hm) {
                $r          = $rosterToday[$p->id] ?? null;
                $punch      = $punchToday[$p->id] ?? null;
                $leave      = $leaves[$p->id] ?? null;
                $attStatus  = $attStatusToday[$p->id] ?? [];
                $shiftStart = $r ? $hm($r->StartTime) : null;
                $shiftEnd   = $r ? $hm($r->EndTime) : null;

                if ($leave || ($r && $r->Status === 'FullDayLeave') || in_array('FullDayLeave', $attStatus, true)) {
                    $status = 'on_leave';
                } elseif ($punch) {
                    $status = 'present';
                } elseif (($r && $r->Status === 'DayOff') || in_array('DayOff', $attStatus, true)) {
                    $status = 'day_off';
                } elseif (array_intersect(['Absent', 'Absant'], $attStatus) || $date < $today) {
                    $status = 'absent';
                } elseif ($date === $today && $shiftStart && $shiftEnd) {
                    $end = Carbon::parse($date . ' ' . $shiftEnd, $tz);
                    if ($end->lessThanOrEqualTo(Carbon::parse($date . ' ' . $shiftStart, $tz))) {
                        $end->addDay();   // overnight shift
                    }
                    $status = $now->lessThan($end) ? 'not_in_yet' : 'absent';
                } else {
                    $status = 'not_in_yet';
                }

                return [
                    'user_id'            => (int) $p->Admin_Parent_id,
                    'employee_id'        => (int) $p->id,
                    'emp_code'           => $p->Emp_id,
                    'name'               => trim(($p->first_name ?? '') . ' ' . ($p->last_name ?? '')),
                    'gender'             => $p->gender,
                    'department'         => $p->department,
                    'profile_picture'    => $pictures[$p->Admin_Parent_id] ?? Common::getResortUserPicture(null),
                    'status'             => $status,
                    'rostered'           => (bool) $r,
                    'check_in'           => $punch ? $hm($punch->CheckingTime) : null,
                    'shift_start'        => $shiftStart,
                    'shift_end'          => $shiftEnd,
                    'leave_until'        => $leave ? Carbon::parse($leave->to_date)->toDateString() : null,
                    'leave_type'         => $leave->leave_type ?? null,
                    'week_present_days'  => (int) ($weekPresent[$p->id] ?? 0),
                    'week_rostered_days' => (int) ($weekRostered[$p->id] ?? 0),
                ];
            })->values();

            return response()->json([
                'success' => true,
                'status'  => true,
                'message' => 'Day attendance by person',
                'date'    => $date,
                'total'   => $rows->count(),
                'people'  => $rows,
            ]);
        } catch (\Exception $e) {
            \Log::error('dayPeople: ' . $e->getMessage(), ['file' => $e->getFile(), 'line' => $e->getLine()]);
            return response()->json(['success' => false, 'status' => false, 'message' => 'Server error'], 500);
        }
    }

    public function employeeCheckinCheckoutTime($date)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee;
        $emp_id                                             =   $employee->id;

        try {
            $empCheckInOutTime                              =   Employee::join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")
                                                                ->join('duty_rosters as t2', "t2.Emp_id", "=", "employees.id")
                                                                ->join('shift_settings as ss', 't2.Shift_id', '=', 'ss.id')
                                                                ->join('parent_attendaces as t4', "t4.roster_id", "=", "t2.id")
                                                                ->where('employees.id', $emp_id)
                                                                ->whereDate('t4.date', $date)
                                                                ->select('t4.id', 'employees.id as employee_id', 't1.first_name', 't1.last_name', 'employees.Emp_id', 'ss.ShiftName', 'ss.StartTime', 'ss.EndTime', 'ss.TotalHours', 't4.date')
                                                                ->first();
            if (empty($empCheckInOutTime)) {
                return response()->json(['success' => false, 'message' => 'Duty roster is not create for this employee.'], 200);
            }

            $response['status']                             =   true;
            $response['message']                            =   'Employee Check-in Check-out Time.';
            $response['employee_checkin_checkout']          =   $empCheckInOutTime;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function timeAttendanceEmployeeLeave()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee;
        $emp_id                                             =   $employee->id;

        try {

            $startDate                                      =   Carbon::now()->startOfMonth()->toDateString();
            $endDate                                        =   Carbon::now()->endOfMonth()->toDateString();

            $employeeLeaves                                 =   EmployeeLeave::join('leave_categories as t4', 't4.id', '=', 'employees_leaves.leave_category_id')
                                                                    ->where('employees_leaves.Emp_id', $emp_id)
                                                                    ->where('employees_leaves.status', 'Approved')
                                                                    ->where(function ($query) use ($startDate, $endDate) {
                                                                        $query->whereDate('employees_leaves.from_date', '<=', $endDate) // Starts before or in this month
                                                                            ->whereDate('employees_leaves.to_date', '>=', $startDate); // Ends after or in this month
                                                                    })
                                                                    ->get([
                                                                        't4.color',
                                                                        't4.leave_type',
                                                                        'employees_leaves.total_days',
                                                                        'employees_leaves.from_date',
                                                                        'employees_leaves.to_date',
                                                                        'employees_leaves.leave_category_id'
                                                                    ]);


            $response['status']                             =   true;
            $response['message']                            =   "Employee Leaves.";
            $response['employee_leave']                     =   $employeeLeaves;
            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function hodTimeAttendance(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        // Validate request data
        $validator = Validator::make($request->all(), [
            'filter'                                        =>  'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee;
        $resort_id                                          =   $user->resort_id;
        $emp_id                                             =   $employee->id;
        $reporting_to                                       =   $emp_id;

        // Default: subordinates under this HOD
        $underEmp_id                                        =   Common::getSubordinates($reporting_to);

        // If HOD belongs to HR department, show only HR + EXCOM rank employees across the resort
        $rankConfig                                         =   config('settings.Position_Rank', []);
        $currentRankLabel                                   =   $rankConfig[$employee->rank ?? ''] ?? '';
        $hrDeptId                                           =   Common::isHRDepartment($employee->Dept_id ?? null, $resort_id) ? (int) $employee->Dept_id : null; // Verify-2 M5: exact HR aliases, not name LIKE

        $isHRDepartmentHOD                                  =   ($hrDeptId && (int) $employee->Dept_id === (int) $hrDeptId && strtoupper($currentRankLabel) === 'HOD');

        if ($isHRDepartmentHOD) {
            $hrRankKey                                      =   array_search('HR', $rankConfig, true);
            $excomRankKey                                   =   array_search('EXCOM', $rankConfig, true);

            $rankKeys                                       =   array_filter([$hrRankKey, $excomRankKey], function ($v) {
                                                                    return $v !== false && $v !== null;
                                                                });

            if (!empty($rankKeys)) {
                $underEmp_id                                =   Employee::where('resort_id', $resort_id)
                                                                        ->whereIn('rank', $rankKeys)
                                                                        ->pluck('id')
                                                                        ->toArray();
            } else {
                $underEmp_id                                =   [];
            }
        }

        try {
            $currentDate                                    =   Carbon::now()->format('Y-m-d');
            $employeeAttendance                             =   Employee::join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                                                                    ->leftJoin('duty_rosters as t2', 't2.Emp_id', '=', 'employees.id')
                                                                    ->leftJoin('parent_attendaces as t3', function ($join) use ($currentDate) {
                                                                        $join->on('t3.roster_id', '=', 't2.id')
                                                                            ->whereDate('t3.date', $currentDate)
                                                                            ->whereNotNull('t3.CheckingTime')
                                                                            ->whereNotNull('t3.CheckingOutTime');
                                                                    })
                                                                    ->leftJoin('resort_departments as rd', 'rd.id', '=', 'employees.Dept_id')
                                                                    ->where('t1.resort_id', $resort_id)
                                                                    ->whereIn('employees.id', $underEmp_id)
                                                                    ->select(
                                                                        'employees.id',
                                                                        \DB::raw('MAX(rd.name) as department'),   // additive (mobile Dec-1)
                                                                        \DB::raw('MAX(employees.Admin_Parent_id) as Admin_Parent_id'),
                                                                        't1.first_name',
                                                                        't1.last_name',
                                                                        \DB::raw("
                                                                                                                            CASE
                                                                                                                                WHEN t1.profile_picture = '0' THEN NULL
                                                                                                                                ELSE t1.profile_picture
                                                                                                                            END as profile_picture
                                                                                                                        "),
                                                                        \DB::raw('MAX(t3.CheckingTime) as CheckingTime'),  // Ensuring only one attendance record per employee
                                                                        \DB::raw('MAX(t3.DayWiseTotalHours) as DayWiseTotalHours'),
                                                                        \DB::raw('MAX(t3.CheckingOutTime) as CheckingOutTime'),
                                                                        \DB::raw('MAX(t3.date) as date'),
                                                                        \DB::raw('MAX(t3.Status) as Status'),
                                                                        \DB::raw('MAX(t3.OverTime) as OverTime'),
                                                                        \DB::raw('MAX(t3.CheckInCheckOut_Type) as CheckInCheckOut_Type')
                                                                    )
                                                                    ->groupBy('employees.id', 't1.first_name', 't1.last_name', 't1.profile_picture') // Grouping by unique employee fields
                                                                    ->get();

            // profile_picture was the raw storage path whenever one was set — resolve every row to a URL.
            $pictures                                       =   Common::getResortUserPicturesBatch($employeeAttendance->pluck('Admin_Parent_id')->all());
            $employeeAttendance                             =   $employeeAttendance->map(function ($item) use ($pictures) {
                $item->profile_picture                      =   $pictures[$item->Admin_Parent_id] ?? Common::getResortUserPicture(null);
                return $item;
            })->toArray();

            if (empty($employeeAttendance)) {
                return response()->json(['success' => false,  'message' => 'No attendance records found for employees under the HOD.'], 200);
            }

            $response['status']                             =   true;
            $response['message']                            =   'Employee attendance records retrieved successfully for HOD.';
            $response['employee_attendance']                =   $employeeAttendance;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function hodViewDutyRoster(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        // Validate request data
        $validator = Validator::make($request->all(), [
            'employee_id'                                   => 'required',
            'filter'                                        => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $user                                               =  Auth::guard('api')->user();
        $employee_id                                        =  $request->employee_id;

        try {

            $WeekstartDate                                  =   '';
            $WeekendDate                                    =   '';
            $startOfMonth                                   =   '';
            $endOfMonth                                     =   '';
            // HOD-only route, but employee_id was unchecked — an HOD on
            // Resort A could view name/photo/position for an employee id
            // belonging to Resort B.
            $Rosterdata                                     =   Employee::join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")
                                                                    ->join('resort_positions as t2', "t2.id", "=", "employees.Position_id")
                                                                    ->join('duty_rosters as t3', "t3.Emp_id", "=", "employees.id")
                                                                    ->select('t3.id as duty_roster_id', 't3.DayOfDate', 't1.first_name', 't1.last_name', 't1.profile_picture', 'employees.id as emp_id', 't2.position_title')
                                                                    ->where('employees.id', $employee_id)
                                                                    ->where('employees.resort_id', $user->resort_id)
                                                                    // QA M5-M6 (invariant 5): HR/GM see everyone, other leaders their own department only.
                                                                    ->when(Common::getScopedDepartmentIds($user->GetEmployee) !== null,
                                                                        fn ($q) => $q->whereIn('employees.Dept_id', Common::getScopedDepartmentIds($user->GetEmployee)))
                                                                    ->get();

            $WeekstartDate                                  =   Carbon::now()->startOfWeek();
            $WeekendDate                                    =   Carbon::now()->endOfWeek();
            $startOfMonth                                   =   Carbon::now()->startOfMonth(); // Get the first day of the month
            $endOfMonth                                     =   Carbon::now()->endOfMonth(); // Get the last day of the month
            $year                                           =   $request->year;
            $month                                          =   $request->month;
            $employeeAttArray                               =   [];
            foreach ($Rosterdata as $roster) {

                if ($request->filter === 'weekly') {
                    $RosterInternalData                     =   Common::dutyRosterMonthAndWeekWise($user->resort_id, $roster->duty_roster_id, $roster->emp_id, $WeekstartDate, $WeekendDate, '', '', '', '', 'weekly');
                } elseif ($request->filter === 'monthly') {
                    $RosterInternalData                     =   Common::dutyRosterMonthAndWeekWise($user->resort_id, $roster->duty_roster_id, $roster->emp_id, '', '',  $startOfMonth, $endOfMonth, $year, $month, 'Monthwise');
                }

                if ($roster->profile_picture === null || $roster->profile_picture == '0') { // If profile picture is 0 or NULL, get custom image
                    $roster->profile_picture                =   Common::getResortUserPicture($roster->emp_id);
                }

                $employeeAttArray['employee_data']          =   $roster;
                $employeeAttArray['time_attendace_data']    =   $RosterInternalData;
            }

            $response['status']                             = true;
            $response['message']                            = 'Employee time attendance records for HOD retrieved successfully.';
            $response['emp_time_attendance']                = $employeeAttArray;


            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function underEmpHOD()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee;
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Employee record not found.'], 403);
        }

        $resort_id                                          =   $user->resort_id;
        $emp_id                                             =   $employee->id;
        $reporting_to                                       =   $emp_id;
        $underEmp_id                                        =   Common::getSubordinates($reporting_to);

        $rankConfig                                         =   config('settings.Position_Rank', []);
        $currentRankLabel                                   =   $rankConfig[$employee->rank ?? ''] ?? '';
        $hrDeptId                                           =   Common::isHRDepartment($employee->Dept_id ?? null, $resort_id) ? (int) $employee->Dept_id : null; // Verify-2 M5: exact HR aliases, not name LIKE
        $isHRDepartmentHODOrExcom                           =   ($hrDeptId && (int) $employee->Dept_id === (int) $hrDeptId && in_array(strtoupper($currentRankLabel), ['HOD', 'EXCOM'], true));
        $isHROrGMRank                                       =   in_array(strtoupper($currentRankLabel), ['HR', 'GM'], true);

        if ($isHRDepartmentHODOrExcom || $isHROrGMRank) {
            $underEmp_id                                    =   null;
        }

        try {

            $currentDate                                    =   Carbon::now()->format('Y-m-d');

            // Use duty_roster_entries for "has roster today"; left join parent_attendaces by Emp_id+date so status shows Present once marked (any roster)
            $query                                           =   DutyRosterEntry::from('duty_roster_entries as dre')
                                                                    ->whereRaw('DATE(dre.date) = ?', [$currentDate])
                                                                    ->where('dre.resort_id', $resort_id)
                                                                    ->join('employees', 'employees.id', '=', 'dre.Emp_id')
                                                                    ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                                                                    ->join('resort_positions as rp', 'rp.id', '=', 'employees.Position_id')
                                                                    ->leftJoin('parent_attendaces as t3', function ($join) use ($currentDate, $resort_id) {
                                                                        $join->on('t3.Emp_id', '=', 'dre.Emp_id')
                                                                             ->where('t3.resort_id', $resort_id)
                                                                             ->whereRaw('DATE(t3.date) = ?', [$currentDate]);
                                                                    })
                                                                    ->where('t1.resort_id', $resort_id)
                                                                    ->select(
                                                                        't1.id as admin_id',
                                                                        't1.first_name',
                                                                        't1.last_name',
                                                                        't1.profile_picture',
                                                                        'employees.id as emp_id',
                                                                        'rp.position_title',
                                                                        't3.id as attendance_id',
                                                                        't3.Status as attendance_status',
                                                                        't3.CheckingTime',
                                                                        't3.CheckingOutTime',
                                                                        't3.CheckInCheckOut_Type'
                                                                    );

            if ($underEmp_id !== null) {
                $query->whereIn('employees.id', $underEmp_id);
            }

            $underEmp_HOD                                   =   $query->get();

            $underEmp_HOD                                   =   $underEmp_HOD->map(function ($item) {
                if (empty($item->profile_picture) || $item->profile_picture == '0') {
                    $item->profile_picture = Common::getResortUserPicture($item->admin_id);
                }

                $status                                     =   $item->attendance_status;
                $item->attendance_display_status           =   ($status === 'Present' || $status === 'On-Time' || $status === 'Late') ? 'Present' : 'Absent';
                $item->can_mark_present                     =   ($status === '' || $status === null) && !empty($item->attendance_id);

                return $item;
            })->toArray();

            $response['status']                             =   true;
            $response['message']                            =   'Employees under HOD with duty roster for today fetched successfully.';
            $response['emp_time_attendance']                =   $underEmp_HOD;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * Plain employee listing for the "View Duty Roster" screen — photo, name,
     * position, Employee ID only (no attendance/roster filtering). Tapping a
     * row still opens hodViewDutyRoster for that employee, unchanged.
     * Scope: HR (or HR-dept HOD/EXCOM) sees the whole resort; other HODs see
     * their own department; everyone else sees their subordinates + self.
     */
    public function dutyRosterEmployeeList(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $user       = Auth::guard('api')->user();
        $employee   = $user->GetEmployee;
        $resort_id  = $user->resort_id;

        $positionRankConfig = config('settings.Position_Rank', []);
        $finalRankConfig    = config('settings.final_rank', []);
        $available_rank     = $positionRankConfig[$employee->rank] ?? $finalRankConfig[$employee->rank]
            ?? $positionRankConfig[$employee->main_rank] ?? $finalRankConfig[$employee->main_rank] ?? '';

        $hrDeptId = Common::isHRDepartment($employee->Dept_id ?? null, $resort_id) ? (int) $employee->Dept_id : null; // Verify-2 M5: exact HR aliases, not name LIKE
        $isInHRDept = $hrDeptId && (int) $employee->Dept_id === (int) $hrDeptId;
        $isHR       = ($available_rank === 'HR') || ($available_rank === 'GM') || $isInHRDept;
        $isHOD      = !$isHR && in_array($available_rank, ['HOD', 'EXCOM'], true);

        try {
            $query = Employee::join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                ->join('resort_positions as t2', 't2.id', '=', 'employees.Position_id')
                ->where('employees.resort_id', $resort_id)
                ->where('employees.status', 'Active');

            if ($isHOD) {
                $query->where('employees.Dept_id', $employee->Dept_id);
            } elseif (!$isHR) {
                $subordinateIds = Common::getSubordinates($employee->id);
                if (empty($subordinateIds)) {
                    $subordinateIds = [$employee->id];
                }
                $query->whereIn('employees.id', $subordinateIds);
            }

            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('t1.first_name', 'LIKE', "%$search%")
                        ->orWhere('t1.last_name', 'LIKE', "%$search%")
                        ->orWhere('employees.Emp_id', 'LIKE', "%$search%");
                });
            }

            $employees = $query->select(
                'employees.id as emp_id',
                'employees.Emp_id as EmployeeId',
                't1.id as Parentid',
                't1.first_name',
                't1.last_name',
                't1.profile_picture',
                't2.position_title'
            )->orderBy('t1.first_name')->get()->map(function ($item) {
                return [
                    'emp_id'         => $item->emp_id,
                    'employee_id'    => $item->EmployeeId,
                    'employee_name'  => ucfirst($item->first_name . ' ' . $item->last_name),
                    'position'       => ucfirst($item->position_title),
                    'profile_image'  => Common::getResortUserPicture($item->Parentid),
                ];
            });

            return response()->json([
                'status'   => true,
                'message'  => 'Duty roster employee list fetched successfully.',
                'employees' => $employees,
            ]);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * HOD mark attendance: employee list for marking.
     * - HR department (HR rank, or EXCOM/HOD from Human Resources dept): whole resort employees.
     * - Other departments (EXCOM/HOD): only their department employees.
     * Optional query: perms=all (whole resort) | perms=department (only my department). If not sent, scope is auto from role/dept.
     */
    public function hodMarkAttendance(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee;
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Employee record not found.'], 403);
        }

        $resort_id                                          =   $user->resort_id;
        $perms                                              =   $request->query('perms', '');

        // Casual/Intern staff often get marked late — was hard-coded to
        // today even though the mark endpoint already accepts a date.
        $dateParam                                          =   $request->query('date');
        if (!empty($dateParam)) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateParam)) {
                return response()->json(['success' => false, 'message' => 'Invalid date format, expected YYYY-MM-DD.'], 422);
            }
            try {
                $requestedDate                              =   Carbon::createFromFormat('Y-m-d', $dateParam)->startOfDay();
            } catch (\Exception $e) {
                return response()->json(['success' => false, 'message' => 'Invalid date format, expected YYYY-MM-DD.'], 422);
            }
        } else {
            $requestedDate                                  =   Carbon::today();
        }
        if ($requestedDate->gt(Carbon::today())) {
            return response()->json(['success' => false, 'message' => 'Cannot view attendance for a future date.'], 422);
        }
        if ($lockReason = Common::attendanceLockReason($resort_id, $requestedDate)) {   // sprint 3: one cut-off lock rule for every edit path
            return response()->json(['success' => false, 'message' => $lockReason], 422);
        }

        // Mixed Permanent/Casual/Intern teams — let the manager tell them
        // apart and filter by manning category.
        $category                                           =   $request->query('category', 'All');
        if (!in_array($category, ['Permanent', 'Casual', 'Intern', 'All'], true)) {
            $category                                       =   'All';
        }

        $rankConfig                                         =   config('settings.Position_Rank', []);
        $currentRankLabel                                   =   $rankConfig[$employee->rank ?? ''] ?? '';

        $hrDeptId                                           =   Common::isHRDepartment($employee->Dept_id ?? null, $resort_id) ? (int) $employee->Dept_id : null; // Verify-2 M5: exact HR aliases, not name LIKE

        $isHRDepartment                                     =   ($hrDeptId && (int) $employee->Dept_id === (int) $hrDeptId);
        $isHROrGM                                           =   in_array($currentRankLabel, ['HR', 'GM'], true);

        if (strtolower($perms) === 'all') {
            $employeeIds                                    =   null;
        } elseif (strtolower($perms) === 'department') {
            $employeeIds                                    =   Employee::where('resort_id', $resort_id)
                                                                        ->where('Dept_id', $employee->Dept_id)
                                                                        ->pluck('id')
                                                                        ->toArray();
            $employeeIds                                    =   empty($employeeIds) ? [-1] : $employeeIds;
        } else {
            if ($isHROrGM || $isHRDepartment) {
                $employeeIds                                =   null;
            } else {
                $employeeIds                                =   Employee::where('resort_id', $resort_id)
                                                                            ->where('Dept_id', $employee->Dept_id)
                                                                            ->pluck('id')
                                                                            ->toArray();
                $employeeIds                                =   empty($employeeIds) ? [-1] : $employeeIds;
            }
        }

        try {

            $currentDate                                    =   $requestedDate->format('Y-m-d');
            // This must return the HOD/HR's whole scoped roster so they can
            // mark anyone who hasn't self-checked-in — not just employees
            // who already have a Present attendance row. The old query
            // started FROM parent_attendaces filtered to Status
            // Present/On-Time/Late, so on any day nobody had checked in
            // yet (or for employees who always need manual marking) the
            // list came back completely empty. Start FROM employees
            // instead and LEFT JOIN today's attendance so it's optional.
            $query                                           =   Employee::from('employees')
                                                                    ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                                                                    ->join('resort_positions as rp', 'rp.id', '=', 'employees.Position_id')
                                                                    ->leftJoin('parent_attendaces as t3', function ($join) use ($currentDate) {
                                                                        $join->on('t3.Emp_id', '=', 'employees.id')
                                                                             ->whereRaw('DATE(t3.date) = ?', [$currentDate]);
                                                                    })
                                                                    ->where('t1.resort_id', $resort_id)
                                                                    ->where('employees.resort_id', $resort_id)
                                                                    ->where('employees.status', 'Active')
                                                                    // No duty-roster-entry filter here: hodMarkAttendancePresent
                                                                    // already auto-creates a roster row for Casual/Intern
                                                                    // employees who don't have one, and a filter here hid
                                                                    // those employees before that fallback could ever run.
                                                                    // Matches web's AttandanceRegisterController::nonPermanentList(),
                                                                    // which has no such filter for any category.
                                                                    ->select(
                                                                        't3.id as id',
                                                                        't1.id as admin_id',
                                                                        't1.first_name',
                                                                        't1.last_name',
                                                                        't1.profile_picture',
                                                                        'employees.id as emp_id',
                                                                        'employees.employment_type',
                                                                        'rp.position_title',
                                                                        't3.Status',
                                                                        't3.CheckingTime',
                                                                        't3.CheckingOutTime',
                                                                        't3.CheckInCheckOut_Type'
                                                                    );

            if ($employeeIds !== null) {
                $query->whereIn('employees.id', $employeeIds);
            }
            if ($category !== 'All') {
                $query->whereIn('employees.employment_type', Common::manningCategoryEmploymentTypes($category));
            }

            $employeeAttendance                             =   $query->get();

            $employeeAttendance                             =   $employeeAttendance->map(function ($item) use ($currentDate) {
                if (empty($item->profile_picture) || $item->profile_picture == '0') {
                    $item->profile_picture = Common::getResortUserPicture($item->admin_id);
                }
                $item->date                                  =   $currentDate;
                $item->manning_category                      =   Common::manningCategory($item->employment_type);

                $manualStatuses                              =   ['Present', 'Absent', 'Sick', 'DayOff', 'ShortLeave', 'HalfDayLeave', 'FullDayLeave'];
                if ($item->CheckInCheckOut_Type === 'Manual' && in_array($item->Status, $manualStatuses, true)) {
                    // Manual marking (the only path Casual/Intern go
                    // through) stores a synthetic shift start time, not a
                    // real punch — the check-in-time sanity test below
                    // would wrongly show these as "Not Marked". Trust the
                    // stored Status outright instead.
                    $item->attendance_display_status         =   $item->Status;
                } else {
                    $hasRealCheckIn                          =   !empty($item->CheckingTime) && !in_array(trim($item->CheckingTime), ['0', '00:00', '00:00:00']);
                    if ($hasRealCheckIn && in_array($item->Status, ['Present', 'On-Time', 'Late'], true)) {
                        $item->attendance_display_status     =   'Present';
                    } elseif ($item->Status === 'Absent') {
                        $item->attendance_display_status     =   'Absent';
                    } else {
                        $item->attendance_display_status     =   'Not Marked';
                    }
                }
                $item->can_mark_present                      =   $item->attendance_display_status !== 'Present';
                // Managers may correct an already-marked day, not just mark
                // an unmarked one — separate flag so older app builds that
                // only understand can_mark_present keep working.
                $item->can_change_status                     =   true;
                return $item;
            })->toArray();

            $response['status']                             =   true;
            $response['message']                            =   'Employee list for HOD attendance marking retrieved successfully.';
            $response['mark_attendance']                    =   $employeeAttendance;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function hodMarkAttendancePresent(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $user                                               =   Auth::guard('api')->user();
        $resort_id                                          =   $user->resort_id;

        // Accept either emp_id (array) or attendance_id (array); at least one required
        $empIds                                             =   $request->input('emp_id');
        $attendaceIds                                       =   $request->input('attendance_id');
        if (!is_array($empIds)) {
            $empIds                                         =   $empIds !== null && $empIds !== '' ? [(int) $empIds] : [];
        }
        if (!is_array($attendaceIds)) {
            $attendaceIds                                   =   $attendaceIds !== null && $attendaceIds !== '' ? [(int) $attendaceIds] : [];
        }

        $validator                                          =   Validator::make($request->all(), [
            'hod_location'                                  =>  'required|string',
            // Was Present-only. Casual/Intern staff have no mobile app of
            // their own — their manager marks the full daily status on
            // their behalf, same set the bulk Excel importer already
            // accepts (ImportAttandance.php/AttendanceTemplateExport.php).
            // Defaults to 'Present' so existing app builds that don't send
            // this yet keep working exactly as before.
            'status'                                        =>  'nullable|in:Present,Absent,Sick,DayOff,ShortLeave,HalfDayLeave,FullDayLeave',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }
        $status                                              =   $request->input('status', 'Present');

        if (empty($empIds) && empty($attendaceIds)) {
            return response()->json(['success' => false, 'message' => 'Send either emp_id (array) or attendance_id (array).'], 400);
        }

        if (!empty($empIds)) {
            $validatorEmp                                   =   Validator::make(['emp_id' => $empIds], [
                'emp_id'                                    =>  'array|min:1',
                'emp_id.*'                                  =>  'integer',
            ]);
            if ($validatorEmp->fails()) {
                return response()->json(['success' => false, 'errors' => $validatorEmp->errors()], 400);
            }
            $empIds                                         =   array_values(array_unique(array_map('intval', $empIds)));
        }
        if (!empty($attendaceIds)) {
            $validatorAtt                                   =   Validator::make(['attendance_id' => $attendaceIds], [
                'attendance_id'                             =>  'array|min:1',
                'attendance_id.*'                           =>  'integer|exists:parent_attendaces,id',
            ]);
            if ($validatorAtt->fails()) {
                return response()->json(['success' => false, 'errors' => $validatorAtt->errors()], 400);
            }
        }

        // Overtime capture for Casual/Intern, who have no punches to derive
        // it from automatically. One employee per request (plain ot_hours),
        // or ot_hours[<emp_id>] for a bulk emp_id request. Shared validation
        // with the web equivalent (nonPermanentMark) via Common::validateOvertimeHours().
        $otHoursRaw                                         =   $request->input('ot_hours');
        $otHoursByEmp                                       =   [];
        if ($otHoursRaw !== null && $otHoursRaw !== '') {
            if (is_array($otHoursRaw)) {
                foreach ($otHoursRaw as $otEmpId => $otValue) {
                    if ($otValue === null || $otValue === '') {
                        continue;
                    }
                    $otError                                 =   Common::validateOvertimeHours($otValue);
                    if ($otError) {
                        return response()->json(['success' => false, 'message' => $otError], 422);
                    }
                    $otHoursByEmp[(int) $otEmpId]            =   (float) $otValue;
                }
            } else {
                if (count($empIds) !== 1) {
                    return response()->json(['success' => false, 'message' => 'Send ot_hours[emp_id] when marking more than one employee.'], 422);
                }
                $otError                                     =   Common::validateOvertimeHours($otHoursRaw);
                if ($otError) {
                    return response()->json(['success' => false, 'message' => $otError], 422);
                }
                $otHoursByEmp[(int) $empIds[0]]              =   (float) $otHoursRaw;
            }
            if (!empty($otHoursByEmp) && $status !== 'Present') {
                return response()->json(['success' => false, 'message' => 'ot_hours is only valid when status is Present.'], 422);
            }
        }

        try {
            $timeAttendance                                 =   [];
            $appTimezone                                   =   config('app.timezone', 'UTC');
            $currentDate                                    =   $request->input('date');
            if (empty($currentDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $currentDate)) {
                $currentDate                                =   Carbon::now($appTimezone)->format('Y-m-d');
            }

            // Same guards the list (hodMarkAttendance) applies: no future date,
            // no date inside a closed payroll period.
            $markDate                                       =   Carbon::createFromFormat('Y-m-d', $currentDate)->startOfDay();
            if ($markDate->gt(Carbon::today())) {
                return response()->json(['success' => false, 'message' => 'Cannot mark attendance for a future date.'], 422);
            }
            if ($lockReason = Common::attendanceLockReason($resort_id, $markDate)) {   // sprint 3: one cut-off lock rule for every edit path
                return response()->json(['success' => false, 'message' => $lockReason], 422);
            }

            // Same department scoping as the list: HR/GM/HR-dept mark anyone
            // in the resort, everyone else only their own department.
            $actor                                          =   $user->GetEmployee;
            $actorRank                                      =   config('settings.Position_Rank', [])[$actor->rank ?? ''] ?? '';
            $hrDeptId                                       =   Common::isHRDepartment($actor->Dept_id ?? null, $resort_id) ? (int) $actor->Dept_id : null; // Verify-2 M5: exact HR aliases, not name LIKE
            $markScopeAll                                   =   in_array($actorRank, ['HR', 'GM'], true)
                                                                    || ($hrDeptId && (int) $actor->Dept_id === (int) $hrDeptId);
            $scopedEmpQuery                                 =   function ($q) use ($resort_id, $actor, $markScopeAll) {
                $q->where('resort_id', $resort_id);
                if (!$markScopeAll) {
                    $q->where('Dept_id', $actor->Dept_id);
                }
                return $q;
            };

            DB::beginTransaction();

            // Manager marking OT on behalf of a Casual/Intern with no app —
            // they're the only approver that exists for these employees.
            $actorEmpId                                     =   optional($user->GetEmployee)->id;

            // Mark by attendance_id (existing behaviour) — no OT support on
            // this path; ot_hours only applies to the emp_id loop below.
            foreach ($attendaceIds as $value) {
                $parentAttendance                           =   ParentAttendace::where('resort_id', $resort_id)->where('id', $value)->whereIn('Status', ['', null])
                    ->whereIn('Emp_id', $scopedEmpQuery(Employee::query())->select('id'))
                    ->first();
                // run-5 N2: same rule as every other manual-attendance write (HR any, HOD/EXCOM own dept, never self).
                if ($parentAttendance && Common::canManageAttendanceFor($parentAttendance->Emp_id, $actor)) {
                    $shiftData                              =   ShiftSettings::where('resort_id', $resort_id)->where('id', $parentAttendance->Shift_id)->first();
                    if ($shiftData) {
                        $parentAttendance->CheckingTime     =   $shiftData->StartTime;
                        $parentAttendance->CheckingOutTime  =   $shiftData->EndTime;
                        $parentAttendance->Status           =   $status;
                        $parentAttendance->CheckInCheckOut_Type = 'Manual';
                        $parentAttendance->save();

                        ChildAttendace::updateOrCreate(
                            ['Parent_attd_id'               =>  $parentAttendance->id],
                            [
                                'InTime_out'                =>  $shiftData->StartTime,
                                'OutTime_out'               =>  $shiftData->EndTime,
                                'InTime_Location'           =>  $request->hod_location,
                                'OutTime_Location'          =>  $request->hod_location,
                            ]
                        );
                        $timeAttendance[]                   =   [
                            'emp_id'                        =>  $parentAttendance->Emp_id,
                            'id'                            =>  $parentAttendance->id,
                            'CheckingTime'                  =>  $parentAttendance->CheckingTime,
                            'CheckingOutTime'               =>  $parentAttendance->CheckingOutTime,
                            'Status'                        =>  $parentAttendance->Status,
                            'CheckInCheckOut_Type'          =>  $parentAttendance->CheckInCheckOut_Type,
                            'ot_hours'                      =>  null,
                        ];
                    }
                }
            }

            // Mark by emp_id: find any existing attendance for today or create from duty_roster_entry, then set Present.
            // Build one response entry per requested emp_id (marked = true with data, or marked = false with reason).
            $markResultByEmpId                              =   [];
            foreach ($empIds as $empId) {
                $empId                                      =   (int) $empId;

                // Was falling back to re-query under the TARGET employee's
                // own resort_id whenever it differed from the caller's —
                // any HOD/EXCOM/GM could mark an employee from a completely
                // different resort "Present" just by passing their emp_id.
                // No cross-resort management concept exists anywhere else
                // in this codebase; reject instead of crossing the tenant
                // boundary.
                if (!$scopedEmpQuery(Employee::where('id', $empId))->exists()) {
                    $markResultByEmpId[$empId]              =   [
                        'emp_id'                            =>  $empId,
                        'marked'                            =>  false,
                        'message'                           =>  'Employee not found in this organization.',
                    ];
                    continue;
                }
                // run-5 N2: never self (OT is auto-approved below), HR any, HOD/EXCOM own department only.
                if (!Common::canManageAttendanceFor($empId, $actor)) {
                    $markResultByEmpId[$empId]              =   [
                        'emp_id'                            =>  $empId,
                        'marked'                            =>  false,
                        'message'                           =>  'You are not allowed to mark attendance for this employee.',
                    ];
                    continue;
                }

                $parentAttendance                           =   ParentAttendace::where('resort_id', $resort_id)
                    ->where('Emp_id', $empId)
                    ->whereDate('date', $currentDate)
                    ->first();

                if (!$parentAttendance) {
                    $rosterEntry                            =   DutyRosterEntry::where('resort_id', $resort_id)
                        ->where('Emp_id', $empId)
                        ->whereDate('date', $currentDate)
                        ->first();
                    if (!$rosterEntry) {
                        // Casual/Intern never go through the normal
                        // onboarding->roster-setup flow a permanent employee
                        // does, so they'd otherwise never clear this
                        // prerequisite at all. Auto-create a minimal roster
                        // (no geofence zone needed) using the resort's first
                        // configured shift, instead of forking the whole
                        // attendance pipeline by category.
                        $targetEmployee                     =   Employee::find($empId);
                        $isNonPermanent                      =   $targetEmployee
                            && Common::manningCategory($targetEmployee->employment_type) !== 'Permanent';

                        if ($isNonPermanent) {
                            $defaultShift                    =   ShiftSettings::where('resort_id', $resort_id)->first();
                            if (!$defaultShift) {
                                $markResultByEmpId[$empId]  =   [
                                    'emp_id'                =>  $empId,
                                    'marked'                =>  false,
                                    'message'               =>  'No shift configured for this organization — cannot auto-create a roster for this Casual/Intern employee.',
                                ];
                                continue;
                            }

                            // Raw inserts, not DutyRoster::create()/DutyRosterEntry::create()
                            // — DutyRoster's model boot() hook unconditionally
                            // reads Auth::guard('resort-admin')->user()->id for
                            // created_by, which is null in this mobile (api
                            // guard) context and would fatal on ->id.
                            $rosterParentId                  =   DB::table('duty_rosters')->insertGetId([
                                'resort_id'                 =>  $resort_id,
                                'Shift_id'                  =>  $defaultShift->id,
                                'Emp_id'                    =>  $empId,
                                'ShiftDate'                 =>  $currentDate . ' - ' . $currentDate,
                                'Year'                      =>  Carbon::parse($currentDate)->format('Y'),
                                'created_by'                =>  $user->id,
                                'modified_by'               =>  $user->id,
                                'created_at'                =>  now(),
                                'updated_at'                =>  now(),
                            ]);
                            $rosterEntry                     =   DutyRosterEntry::create([
                                'roster_id'                 =>  $rosterParentId,
                                'resort_id'                 =>  $resort_id,
                                'Shift_id'                  =>  $defaultShift->id,
                                'Emp_id'                    =>  $empId,
                                'date'                      =>  $currentDate,
                                'Status'                    =>  'Present',
                                'CheckingTime'              =>  $defaultShift->StartTime,
                                'CheckingOutTime'           =>  $defaultShift->EndTime,
                            ]);
                        } else {
                            $markResultByEmpId[$empId]      =   [
                                'emp_id'                    =>  $empId,
                                'marked'                    =>  false,
                                'message'                   =>  'No duty roster for this date. Ensure roster exists for ' . $currentDate . '.',
                            ];
                            continue;
                        }
                    }
                    $rosterResortId                         =   (int) $rosterEntry->resort_id;
                    $shiftData                              =   ShiftSettings::where('resort_id', $rosterResortId)->where('id', $rosterEntry->Shift_id)->first();
                    $startTime                              =   $shiftData ? $shiftData->StartTime : ($rosterEntry->CheckingTime ?? '00:00');
                    $endTime                                =   $shiftData ? $shiftData->EndTime : ($rosterEntry->CheckingOutTime ?? '00:00');
                    $parentAttendance                       =   ParentAttendace::create([
                        'Emp_id'                            =>  $empId,
                        'date'                              =>  $currentDate,
                        'roster_id'                         =>  $rosterEntry->roster_id,
                        'resort_id'                         =>  $rosterResortId,
                        'Shift_id'                          =>  $rosterEntry->Shift_id,
                        'CheckingTime'                      =>  $startTime,
                        'CheckingOutTime'                   =>  $endTime,
                        'DayWiseTotalHours'                 =>  $rosterEntry->DayWiseTotalHours ?? '00:00',
                        'Status'                            =>  $status,
                        'CheckInCheckOut_Type'              =>  'Manual',
                    ]);
                    if (isset($otHoursByEmp[$empId])) {
                        // Wave B: manager-marked OT waits for approval (overtime screens / approval inbox).
                        Common::submitManagerOvertime($parentAttendance, $otHoursByEmp[$empId], $user->id);
                    }
                    ChildAttendace::create([
                        'Parent_attd_id'                    =>  $parentAttendance->id,
                        'InTime_out'                        =>  $startTime,
                        'OutTime_out'                       =>  $endTime,
                        'InTime_Location'                   =>  $request->hod_location,
                        'OutTime_Location'                  =>  $request->hod_location,
                    ]);
                    $timeAttendance[]                       =   [
                        'emp_id'                            =>  $empId,
                        'id'                                =>  $parentAttendance->id,
                        'CheckingTime'                      =>  $parentAttendance->CheckingTime,
                        'CheckingOutTime'                   =>  $parentAttendance->CheckingOutTime,
                        'Status'                            =>  $parentAttendance->Status,
                        'CheckInCheckOut_Type'              =>  $parentAttendance->CheckInCheckOut_Type,
                        'ot_hours'                          =>  $otHoursByEmp[$empId] ?? null,
                    ];
                    $markResultByEmpId[$empId]              =   [
                        'emp_id'                            =>  $empId,
                        'marked'                            =>  true,
                        'id'                                =>  $parentAttendance->id,
                        'CheckingTime'                      =>  $parentAttendance->CheckingTime,
                        'CheckingOutTime'                   =>  $parentAttendance->CheckingOutTime,
                        'Status'                            =>  $parentAttendance->Status,
                        'CheckInCheckOut_Type'              =>  $parentAttendance->CheckInCheckOut_Type,
                        'ot_hours'                          =>  $otHoursByEmp[$empId] ?? null,
                    ];
                    continue;
                }

                // Update existing row to Present (even if it was Absent or other)
                // QA M5-M2 (rule 6): a day the employee punched keeps its real times — it can't be marked Present over
                // them (use edit times), and a status change (Absent, leave, day off) leaves the punch times alone.
                $ownPunch                                   =   Common::attendanceIsOwnPunch($parentAttendance);
                if ($ownPunch && $status === 'Present') {
                    $markResultByEmpId[$empId]              =   [
                        'emp_id'                            =>  $empId,
                        'marked'                            =>  false,
                        'message'                           =>  'The employee already punched in on this day. Correct the times with Edit times instead.',
                    ];
                    continue;
                }
                $attendanceResortId                         =   (int) $parentAttendance->resort_id;
                $shiftData                                  =   ShiftSettings::where('resort_id', $attendanceResortId)->where('id', $parentAttendance->Shift_id)->first();
                $startTime                                  =   $ownPunch ? $parentAttendance->CheckingTime : ($shiftData ? $shiftData->StartTime : ($parentAttendance->CheckingTime ?? '00:00'));
                $endTime                                    =   $ownPunch ? $parentAttendance->CheckingOutTime : ($shiftData ? $shiftData->EndTime : ($parentAttendance->CheckingOutTime ?? '00:00'));
                $parentAttendance->CheckingTime             =   $startTime;
                $parentAttendance->CheckingOutTime          =   $endTime;
                $parentAttendance->Status                   =   $status;
                $parentAttendance->CheckInCheckOut_Type     =   'Manual';
                if ($status !== 'Present') {
                    // Correcting a day away from Present (e.g. Present -> Sick)
                    // must not leave a stale approved OT balance sitting on a
                    // non-Present row — payroll's OT aggregation doesn't all
                    // check Status, only whether OverTime is set.
                    $parentAttendance->OverTime              =   null;
                    $parentAttendance->OTStatus              =   null;
                    $parentAttendance->OTApproved_By         =   null;
                    EmployeeOvertime::where('parent_attendance_id', $parentAttendance->id)->where('notes', Common::MANAGER_OT_NOTE)->where('status', 'pending')->delete();
                    // QA M5-C2/M2: the punch's own pending overtime goes too, or it could still be approved and paid.
                    EmployeeOvertime::where('parent_attendance_id', $parentAttendance->id)->where('status', 'pending')
                        ->update(['status' => 'rejected', 'rejection_reason' => 'The day was changed to ' . $status . '.']);
                }
                $parentAttendance->save();
                if ($status === 'Present' && isset($otHoursByEmp[$empId])) {
                    // Wave B: manager-marked OT waits for approval (overtime screens / approval inbox).
                    Common::submitManagerOvertime($parentAttendance, $otHoursByEmp[$empId], $user->id);
                }

                ChildAttendace::updateOrCreate(
                    ['Parent_attd_id'                       =>  $parentAttendance->id],
                    [
                        'InTime_out'                        =>  $startTime,
                        'OutTime_out'                       =>  $endTime,
                        'InTime_Location'                   =>  $request->hod_location,
                        'OutTime_Location'                  =>  $request->hod_location,
                    ]
                );
                $timeAttendance[]                          =   [
                    'emp_id'                                =>  $parentAttendance->Emp_id,
                    'id'                                    =>  $parentAttendance->id,
                    'CheckingTime'                         =>  $parentAttendance->CheckingTime,
                    'CheckingOutTime'                      =>  $parentAttendance->CheckingOutTime,
                    'Status'                                =>  $parentAttendance->Status,
                    'CheckInCheckOut_Type'                 =>  $parentAttendance->CheckInCheckOut_Type,
                    'ot_hours'                              =>  $otHoursByEmp[$empId] ?? null,
                ];
                $markResultByEmpId[$empId]                  =   [
                    'emp_id'                                =>  $parentAttendance->Emp_id,
                    'marked'                                =>  true,
                    'id'                                    =>  $parentAttendance->id,
                    'CheckingTime'                         =>  $parentAttendance->CheckingTime,
                    'CheckingOutTime'                      =>  $parentAttendance->CheckingOutTime,
                    'Status'                                =>  $parentAttendance->Status,
                    'CheckInCheckOut_Type'                 =>  $parentAttendance->CheckInCheckOut_Type,
                    'ot_hours'                              =>  $otHoursByEmp[$empId] ?? null,
                ];
            }

            // Response: when emp_id was sent, one entry per requested emp_id (same order); else use timeAttendance (attendance_id path)
            if (!empty($empIds)) {
                $mark_attendance_response                    =   [];
                foreach ($empIds as $eid) {
                    $eid                                    =   (int) $eid;
                    $mark_attendance_response[]             =   $markResultByEmpId[$eid] ?? [
                        'emp_id'                            =>  $eid,
                        'marked'                            =>  false,
                        'message'                           =>  'No duty roster for today or could not update.',
                    ];
                }
                $response['mark_attendance']                =   $mark_attendance_response;
            } else {
                $response['mark_attendance']                =   $timeAttendance;
            }

            if (empty($timeAttendance)) {
                DB::rollBack();
                if (empty($empIds)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'No attendance records updated.',
                    ], 422);
                }
                $response['status']                         =   true;
                $response['message']                        =   'No employees could be marked present. Check mark_attendance for each emp_id reason.';
                return response()->json($response);
            }

            DB::commit();

            // Notify each employee whose attendance the HOD/HR just marked
            // present — but not the actor themselves, if they happened to
            // be in their own marked batch. $actorEmpId already resolved above.
            $markedEmpIds                                   =   array_values(array_unique(array_filter(array_column($timeAttendance, 'emp_id'))));
            $notifyEmpIds                                   =   $actorEmpId ? array_diff($markedEmpIds, [$actorEmpId]) : $markedEmpIds;
            if (!empty($notifyEmpIds)) {
                Common::notifyEmployees(
                    $resort_id,
                    $notifyEmpIds,
                    'Attendance Marked ' . $status,
                    'Your attendance for ' . $currentDate . ' was marked ' . $status . ' by your HOD/HR.',
                    'Attendance',
                    null,
                    'hod-mark-present'
                );
            }

            $response['status']                             =   true;
            $response['message']                            =   'Attendance marked successfully.';
            return response()->json($response);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * Month grid/summary for a manager's Casual/Intern reports — Phase 2
     * §33 (docs/casual-intern-*): "month" view companion to
     * hodMarkAttendance()'s single-day list. Same auth/scoping as that
     * method; built straight from parent_attendaces so a status marked
     * here, on hodMarkAttendance, or on the web equivalent
     * (AttandanceRegisterController::nonPermanentMark) always agrees —
     * one underlying table, not a second source of truth.
     */
    public function hodCasualInternMonth(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['status' => false, 'success' => false, 'message' => 'Unauthorized'], 401);
        }

        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee;
        if (!$employee) {
            return response()->json(['status' => false, 'success' => false, 'message' => 'Employee record not found.'], 403);
        }

        $resort_id                                          =   $user->resort_id;
        $perms                                              =   $request->query('perms', '');

        $category                                           =   $request->query('category', 'All');
        if (!in_array($category, ['Casual', 'Intern', 'All'], true)) {
            $category                                       =   'All';
        }

        $monthParam                                         =   $request->query('month');
        if (!empty($monthParam)) {
            if (!preg_match('/^\d{4}-\d{2}$/', $monthParam)) {
                return response()->json(['status' => false, 'success' => false, 'message' => 'Invalid month format, expected YYYY-MM.'], 422);
            }
            try {
                $monthStart                                 =   Carbon::createFromFormat('Y-m-d', $monthParam . '-01')->startOfMonth();
            } catch (\Exception $e) {
                return response()->json(['status' => false, 'success' => false, 'message' => 'Invalid month format, expected YYYY-MM.'], 422);
            }
        } else {
            $monthStart                                     =   Carbon::now()->startOfMonth();
        }
        $monthEnd                                           =   $monthStart->copy()->endOfMonth();

        // Same authorisation/department scoping as hodMarkAttendance().
        $rankConfig                                         =   config('settings.Position_Rank', []);
        $currentRankLabel                                   =   $rankConfig[$employee->rank ?? ''] ?? '';
        $hrDeptId                                           =   Common::isHRDepartment($employee->Dept_id ?? null, $resort_id) ? (int) $employee->Dept_id : null; // Verify-2 M5: exact HR aliases, not name LIKE
        $isHRDepartment                                     =   ($hrDeptId && (int) $employee->Dept_id === (int) $hrDeptId);
        $isHROrGM                                           =   in_array($currentRankLabel, ['HR', 'GM'], true);

        if (strtolower($perms) === 'all') {
            $employeeIds                                    =   null;
        } elseif (strtolower($perms) === 'department') {
            $employeeIds                                    =   Employee::where('resort_id', $resort_id)
                                                                        ->where('Dept_id', $employee->Dept_id)
                                                                        ->pluck('id')
                                                                        ->toArray();
            $employeeIds                                    =   empty($employeeIds) ? [-1] : $employeeIds;
        } else {
            if ($isHROrGM || $isHRDepartment) {
                $employeeIds                                =   null;
            } else {
                $employeeIds                                =   Employee::where('resort_id', $resort_id)
                                                                            ->where('Dept_id', $employee->Dept_id)
                                                                            ->pluck('id')
                                                                            ->toArray();
                $employeeIds                                =   empty($employeeIds) ? [-1] : $employeeIds;
            }
        }

        try {
            // This endpoint is Casual/Intern only — 'All' here means both
            // of those, never Permanent (unlike hodMarkAttendance()'s
            // category param, which includes Permanent).
            $nonPermanentTypes                              =   array_merge(
                Common::manningCategoryEmploymentTypes('Casual'),
                Common::manningCategoryEmploymentTypes('Intern')
            );
            $employmentTypes                                =   $category === 'All' ? $nonPermanentTypes : Common::manningCategoryEmploymentTypes($category);

            $empQuery                                       =   Employee::from('employees')
                                                                    ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                                                                    ->join('resort_positions as rp', 'rp.id', '=', 'employees.Position_id')
                                                                    ->where('t1.resort_id', $resort_id)
                                                                    ->where('employees.resort_id', $resort_id)
                                                                    ->where('employees.status', 'Active')
                                                                    ->whereIn('employees.employment_type', $employmentTypes)
                                                                    ->select(
                                                                        'employees.id as emp_id',
                                                                        't1.first_name',
                                                                        't1.last_name',
                                                                        'rp.position_title',
                                                                        'employees.employment_type'
                                                                    );
            if ($employeeIds !== null) {
                $empQuery->whereIn('employees.id', $employeeIds);
            }

            $employees                                      =   $empQuery->get();

            if ($employees->isEmpty()) {
                return response()->json(['status' => true, 'success' => true, 'month' => $monthStart->format('Y-m'), 'employees' => []]);
            }

            $attendanceByEmp                                =   ParentAttendace::where('resort_id', $resort_id)
                                                                    ->whereIn('Emp_id', $employees->pluck('emp_id'))
                                                                    ->whereBetween('date', [$monthStart->format('Y-m-d'), $monthEnd->format('Y-m-d')])
                                                                    ->get(['Emp_id', 'date', 'Status', 'OverTime'])
                                                                    ->groupBy('Emp_id');

            $leaveStatuses                                  =   ['ShortLeave', 'HalfDayLeave', 'FullDayLeave'];

            // WP7 issue #2 — surface leave type + paid/unpaid on each
            // FullDayLeave cell instead of only inside payroll's own
            // calculation. Casual/Intern's paid/unpaid comes from the
            // per-application is_paid_override (no fixed category setting
            // applies to them), set at Leave apply time.
            $leaveCategoryTypes                             =   \App\Models\LeaveCategory::pluck('leave_type', 'id');
            $leaveByEmpDate                                 =   [];
            foreach (EmployeeLeave::whereIn('emp_id', $employees->pluck('emp_id'))
                ->where('status', 'Approved')
                ->where('from_date', '<=', $monthEnd->format('Y-m-d'))
                ->where('to_date', '>=', $monthStart->format('Y-m-d'))
                ->get(['emp_id', 'from_date', 'to_date', 'leave_category_id', 'is_paid_override']) as $leave) {
                $cursor                                      =   Carbon::parse($leave->from_date)->max($monthStart);
                $end                                         =   Carbon::parse($leave->to_date)->min($monthEnd);
                while ($cursor->lte($end)) {
                    $leaveByEmpDate[$leave->emp_id][$cursor->format('Y-m-d')] = [
                        'leave_type' => $leaveCategoryTypes[$leave->leave_category_id] ?? null,
                        'is_paid'    => $leave->is_paid_override === 'paid',
                    ];
                    $cursor->addDay();
                }
            }

            $employeesOut                                    =   $employees->map(function ($emp) use ($attendanceByEmp, $monthStart, $monthEnd, $leaveStatuses, $leaveByEmpDate) {
                $rowsByDate                                  =   ($attendanceByEmp->get($emp->emp_id) ?? collect())->keyBy(function ($row) {
                    return Carbon::parse($row->date)->format('Y-m-d');
                });

                $days                                        =   [];
                $otHours                                     =   [];
                $leaveDetails                                =   [];
                $summary                                     =   ['Present' => 0, 'Absent' => 0, 'Sick' => 0, 'DayOff' => 0, 'leave' => 0, 'not_marked' => 0];

                for ($date = $monthStart->copy(); $date->lte($monthEnd); $date->addDay()) {
                    $dateStr                                =   $date->format('Y-m-d');
                    $row                                     =   $rowsByDate->get($dateStr);
                    $status                                  =   $row->Status ?? null;
                    $days[$dateStr]                         =   $status ?: null;

                    if (!empty($row->OverTime) && !in_array($row->OverTime, ['0', '0:0', '0:00', '00:00', '00:00:00', '-', ''], true)) {
                        $otParts                            =   explode(':', $row->OverTime);
                        $otHours[$dateStr]                  =   round(((int) ($otParts[0] ?? 0)) + ((int) ($otParts[1] ?? 0)) / 60, 2);
                    }

                    if ($status === 'FullDayLeave' && isset($leaveByEmpDate[$emp->emp_id][$dateStr])) {
                        $leaveDetails[$dateStr]              =   $leaveByEmpDate[$emp->emp_id][$dateStr];
                    }

                    if (!$status) {
                        $summary['not_marked']++;
                    } elseif (in_array($status, $leaveStatuses, true)) {
                        $summary['leave']++;
                    } elseif (isset($summary[$status])) {
                        $summary[$status]++;
                    } else {
                        $summary['not_marked']++;
                    }
                }

                return [
                    'emp_id'          => $emp->emp_id,
                    'name'            => trim($emp->first_name . ' ' . $emp->last_name),
                    'position_title'  => $emp->position_title,
                    'employment_type' => $emp->employment_type,
                    'days'            => $days,
                    'ot_hours'        => $otHours,
                    'leave_details'   => $leaveDetails,
                    'summary'         => $summary,
                ];
            })->values();

            return response()->json([
                'status'    => true,
                'success'   => true,
                'month'     => $monthStart->format('Y-m'),
                'employees' => $employeesOut,
            ]);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['status' => false, 'success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function approveRejectOT(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        // Validate request data
        $validator = Validator::make($request->all(), [
            'attendance_id'                                 =>  'required',  // Must be an array with at least 1 entry
            'ot_status'                                     =>  'required|in:Approved,Rejected',
            'note'                                          =>  'required_if:ot_status,Rejected'
        ]);


        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee;
        $emp_id                                             =   $employee->id;
        $resort_id                                          =   $user->resort_id;

        try {
            $attendaceId                                    =   $request->attendance_id;

            DB::beginTransaction(); // Start transaction

            // QA M5-H1: a punch now records its overtime as employee_overtimes entries and leaves
            // parent_attendaces.OverTime empty until decided, so the row can't be required to carry OverTime.
            $parentAttendance                               =   ParentAttendace::where('resort_id', $resort_id)->where('id', $attendaceId)
                ->whereIn('Status', ['Present', 'On-Time', 'Late'])->first();
            $hasPendingEntries                              =   $parentAttendance
                && EmployeeOvertime::where('parent_attendance_id', $parentAttendance->id)->where('status', 'pending')->exists();

            // A decision is final: an Approved OT could be flipped to Rejected (or back), re-notifying each time.
            if ($parentAttendance && !$hasPendingEntries && in_array($parentAttendance->OTStatus, ['Approved', 'Rejected'], true)) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'This overtime has already been ' . strtolower($parentAttendance->OTStatus) . '.'], 422);
            }

            // A-01: zero role check previously — any authenticated employee
            // could approve/reject any other employee's overtime, including
            // their own. HR/GM or the employee's own HOD/EXCOM only.
            if ($parentAttendance && !Common::canManageAttendanceFor($parentAttendance->Emp_id, $employee)) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'You are not authorized to approve this overtime.'], 403);
            }

            if (!$parentAttendance || (!$hasPendingEntries && (empty($parentAttendance->OverTime) || empty($parentAttendance->CheckingOutTime)))) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Overtime record not found.'], 404);
            }
            if ($lockReason = Common::attendanceLockReason($resort_id, $parentAttendance->date)) {   // sprint 3 cut-off lock
                DB::rollBack();
                return response()->json(['success' => false, 'message' => $lockReason], 422);
            }

            if ($hasPendingEntries) {
                // Same path the web overtime screen takes: decide the entries, then sync the day payroll reads.
                Common::mirrorAttendanceOvertimeDecision($parentAttendance->id, $request->ot_status, $user->id, $request->note);
                if ($request->ot_status === 'Rejected' && $request->note) {
                    $parentAttendance->refresh();
                    $parentAttendance->note = $request->note;
                    $parentAttendance->save();
                }
                $parentAttendance->refresh();
                DB::commit();
                $title                                       =   'Overtime ' . $request->ot_status;
                $message                                     =   'Your overtime request has been ' . strtolower($request->ot_status) . '.'
                                                                    . ($request->ot_status === 'Rejected' && $request->note ? ' Note: ' . $request->note : '');
                try {
                    Common::notifyEmployees($resort_id, [$parentAttendance->Emp_id], $title, $message, 'Attendance', $parentAttendance->id, 'overtime-' . strtolower($request->ot_status));
                } catch (\Throwable $e) {
                    \Log::warning('approveRejectOT notify failed: ' . $e->getMessage());
                }
                return response()->json(['status' => true, 'message' => 'Over time is ' . $request->ot_status, 'attendance_data' => $parentAttendance]);
            }

            $shiftData                                  =   ShiftSettings::where('resort_id', $resort_id)->where('id', $parentAttendance->Shift_id)->first();
            if (!$shiftData) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'No shift is set for this attendance, so the overtime cannot be decided.'], 422);
            }

            // Convert "HH:mm" to total minutes (a closure: a named function declared
            // here fataled "cannot redeclare" on the second call in the same process).
            $timeToMinutes                              =   function ($time) {
                [$hours, $minutes]                      =   array_pad(explode(':', (string) $time), 2, 0);
                return ((int)$hours * 60) + (int)$minutes;
            };

            // Convert both times to minutes
            $dayWiseTotalMinutes                        =   $timeToMinutes($parentAttendance->DayWiseTotalHours);
            $shiftTotalMinutes                          =   $timeToMinutes($shiftData->TotalHours);

            if ($request->ot_status == 'Approved') {
                if ($dayWiseTotalMinutes === $shiftTotalMinutes || $shiftTotalMinutes <= $dayWiseTotalMinutes) {
                    $parentAttendance->OTApproved_By     =   $emp_id;
                    $parentAttendance->OTStatus          =   $request->ot_status;
                    $parentAttendance->save();
                } else {
                    // Used to save nothing and still answer "Over time is Approved".
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => 'Overtime cannot be approved: the hours worked are less than the shift length.'], 422);
                }
            } else {
                $parentAttendance->DayWiseTotalHours    =   $shiftData->TotalHours;
                $parentAttendance->OTApproved_By        =   $emp_id;
                $parentAttendance->note                 =   $request->note;
                $parentAttendance->OTStatus             =   $request->ot_status;
                $parentAttendance->save();
            }

            // The T&A overtime screens read employee_overtimes — carry the decision there too.
            Common::mirrorAttendanceOvertimeDecision($parentAttendance->id, $request->ot_status, $user->id, $request->note);
            $parentAttendance->refresh();

            DB::commit(); // Commit transaction

            // Overtime approve/reject never told the employee anywhere in
            // this file — a money-affecting decision with no notice. Only
            // fire when the status actually changed to what was requested
            // (the Approved branch above can no-op if the hours don't
            // qualify, without saving anything).
            if ($parentAttendance && $parentAttendance->OTStatus === $request->ot_status) {
                $title                                       =   'Overtime ' . $request->ot_status;
                $message                                     =   'Your overtime request has been ' . strtolower($request->ot_status) . '.'
                                                                    . ($request->ot_status === 'Rejected' && $request->note ? ' Note: ' . $request->note : '');
                Common::notifyEmployees($resort_id, [$parentAttendance->Emp_id], $title, $message, 'Attendance', $parentAttendance->id, 'overtime-' . strtolower($request->ot_status));
            }

            $response['status']                             =   true;
            $response['message']                            =   'Over time is ' . $request->ot_status;
            $response['attendance_data']                    =   $parentAttendance;

            return response()->json($response);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function checkEmployeeAllTimes()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        $user                                               =   Auth::guard('api')->user();
        $employee                                           =   $user->GetEmployee;
        $emp_id                                             =   $employee->id;
        $resort_id                                          =   $user->resort_id;
        $today                                              =   Carbon::now()->format('Y-m-d');
        try {
            $attendance                                     =   Employee::join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")
                                                                ->join('duty_rosters as t2', "t2.Emp_id", "=", "employees.id")
                                                                ->join('parent_attendaces as t3', "t3.roster_id", "=", "t2.id")
                                                                ->leftjoin('child_attendaces as t4', "t4.Parent_attd_id", "=", "t3.id")
                                                                ->join('shift_settings as ss', 'ss.id', '=', 't3.Shift_id')
                                                                ->where('t3.date', $today) // Use the formatted date
                                                                ->where("t1.resort_id", $resort_id)
                                                                ->where('employees.id', $emp_id)
                                                                ->select('t1.first_name','t1.last_name','t3.id','t3.CheckingTime','t3.CheckingOutTime','t3.DayWiseTotalHours')
                                                                ->first();
            if (!$attendance) {
                return response()->json([
                    'status' => false,
                    'message' => 'No attendance record found for today.',
                    'attendance_data' => null,
                ]);
            }

            $attendance->break_data                         =   BreakAttendaces::where('Parent_attd_id', $attendance->id)->get();

            return response()->json([
                'status'                                    =>  true,
                'message'                                   =>  'Employee attendance and break times fetched successfully.',
                'emp_attendance_data'                           =>  $attendance,
            ]);


        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function getEmployeesDayAndMonthDataList(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $user = Auth::guard('api')->user();
        $employee = $user->GetEmployee;
        $emp_id = $employee->id;
        $reporting_to = $emp_id;
        $underEmp_id = Common::getSubordinates($reporting_to);
        $resort_id = $user->resort_id;
        $positionRankConfig = config('settings.Position_Rank', []);
        $finalRankConfig = config('settings.final_rank', []);
        $Rank = $employee->rank;
        // Employees carry two rank fields: `rank` (dept-level, e.g. HOD) and
        // `main_rank` (overall role, e.g. HR). Fall back to main_rank so an
        // "HR Manager" whose dept-level rank is HOD is still recognised as HR.
        $available_rank = $positionRankConfig[$Rank] ?? $finalRankConfig[$Rank] ?? $positionRankConfig[$employee->main_rank] ?? $finalRankConfig[$employee->main_rank] ?? '';
        $hrDeptId = Common::isHRDepartment($employee->Dept_id ?? null, $resort_id) ? (int) $employee->Dept_id : null; // Verify-2 M5: exact HR aliases, not name LIKE
        $isInHRDept = $hrDeptId && (int) $employee->Dept_id === (int) $hrDeptId;
        $isHR = ($available_rank === "HR") || ($available_rank === "GM") || $isInHRDept;
        $isHOD = !$isHR && ($available_rank === "HOD" || $available_rank === "EXCOM");

        try {
            // Get current day and month dates
            $currentDate = Carbon::now()->format('Y-m-d');
            $startOfMonth = Carbon::now()->startOfMonth();
            $endOfMonth = Carbon::now()->endOfMonth();
            $WeekstartDate = Carbon::now()->startOfWeek();
            $WeekendDate = Carbon::now()->endOfWeek();

            // Build employee query
            $employeeQuery = Employee::join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")
                ->join('resort_positions as t2', "t2.id", "=", "employees.Position_id")
                ->join('duty_rosters as t3', "t3.Emp_id", "=", "employees.id")
                ->leftjoin('parent_attendaces as t4', "t4.resort_id", "=", "t3.id")
                ->select(
                    't1.id as Parentid',
                    't1.first_name',
                    't1.last_name',
                    't1.profile_picture',
                    'employees.id as emp_id',
                    'employees.Emp_id as EmployeeId',
                    't2.position_title',
                    't3.id as duty_roster_id'
                )
                ->groupBy('employees.id')
                ->where("t1.resort_id", $resort_id)
                ->where('employees.status', 'Active');

            // Apply filters based on user role
            if ($isHR) {
                // HR can filter by department if provided
                if ($request->has('department_id') && !empty($request->department_id)) {
                    $employeeQuery->where('employees.Dept_id', $request->department_id);
                }
            } elseif ($isHOD) {
                // HOD sees their whole department, not just their direct-report subtree
                $employeeQuery->where('employees.Dept_id', $employee->Dept_id);
            } else {
                // Other ranks see only their subordinates
                if (empty($underEmp_id)) {
                    $underEmp_id = [$emp_id];
                }
                $employeeQuery->whereIn('employees.id', $underEmp_id);
            }

            // Apply search filter if provided
            if ($request->has('search') && !empty($request->search)) {
                $search = $request->search;
                $employeeQuery->where(function ($query) use ($search) {
                    $query->where('t1.first_name', 'LIKE', "%$search%")
                        ->orWhere('t1.last_name', 'LIKE', "%$search%")
                        ->orWhere('employees.Emp_id', 'LIKE', "%$search%");
                });
            }

            // Apply position filter if provided
            if ($request->has('position_id') && !empty($request->position_id)) {
                $employeeQuery->where('employees.Position_id', $request->position_id);
            }

            // Get paginated results
            $perPage = $request->get('per_page', 10);
            $page = $request->get('page', 1);
            $paginatedResults = $employeeQuery->paginate($perPage, ['*'], 'page', $page);

            // Transform the paginated collection for DAY data (current day)
            $dayEmployees = $paginatedResults->getCollection()->map(function ($item) use ($resort_id, $currentDate) {
                $item->EmployeeName = ucfirst($item->first_name . ' ' . $item->last_name);
                $item->Position = ucfirst($item->position_title);
                $item->profileImg = Common::getResortUserPicture($item->Parentid);

                // Get attendance data for current day
                $todayAttendance = ParentAttendace::join('duty_rosters as t2', 't2.id', '=', 'parent_attendaces.roster_id')
                    ->join('shift_settings as t1', 't1.id', '=', 'parent_attendaces.Shift_id')
                    ->where('parent_attendaces.Emp_id', $item->emp_id)
                    ->whereDate('parent_attendaces.date', $currentDate)
                    ->where('t1.resort_id', $resort_id)
                    ->select(
                        'parent_attendaces.Status',
                        'parent_attendaces.CheckingTime',
                        'parent_attendaces.CheckingOutTime',
                        'parent_attendaces.OverTime',
                        'parent_attendaces.date'
                    )
                    ->first();

                // Calculate day statistics
                $presentCount = 0;
                $absentCount = 0;
                $leaveCount = 0;
                $totalOtHours = 0;

                if ($todayAttendance) {
                    if ($todayAttendance->Status == "Present" && !empty($todayAttendance->CheckingTime) && trim($todayAttendance->CheckingTime ?? '') !== '' && !in_array(trim($todayAttendance->CheckingTime ?? ''), ['00:00', '00:00:00'])) {
                        $presentCount = 1;
                        if (!empty($todayAttendance->OverTime) && $todayAttendance->OverTime != "-" && $todayAttendance->OverTime != "00:00") {
                            $otParts = explode(':', (string) ($todayAttendance->OverTime ?? '0:0'));
                            $totalOtHours = (int)($otParts[0] ?? 0) + ((int)($otParts[1] ?? 0) / 60);
                        }
                    } elseif ($todayAttendance->Status == "Absent") {
                        $hasCheckIn = !empty($todayAttendance->CheckingTime) && trim($todayAttendance->CheckingTime ?? '') !== '' && !in_array(trim($todayAttendance->CheckingTime ?? ''), ['00:00', '00:00:00']);
                        if (!$hasCheckIn) {
                            $absentCount = 1;
                        }
                    }
                }

                // Check for leave on current day
                $leaveData = EmployeeLeave::join('leave_categories as lc', 'lc.id', '=', 'employees_leaves.leave_category_id')
                    ->where('employees_leaves.emp_id', $item->emp_id)
                    ->where('employees_leaves.status', 'Approved')
                    ->whereDate('employees_leaves.from_date', '<=', $currentDate)
                    ->whereDate('employees_leaves.to_date', '>=', $currentDate)
                    ->first();

                if ($leaveData) {
                    $leaveCount = 1;
                }

                // Real punch times + worked hours, computed from actual check-in/out (not hardcoded)
                $checkInTime = $todayAttendance->CheckingTime ?? null;
                $checkOutTime = $todayAttendance->CheckingOutTime ?? null;
                $hasRealCheckIn = !empty($checkInTime) && !in_array(trim($checkInTime), ['00:00', '00:00:00']);
                $hasRealCheckOut = !empty($checkOutTime) && !in_array(trim($checkOutTime), ['00:00', '00:00:00']);
                $attendanceStatus = $leaveCount ? 'On Leave' : (($todayAttendance->Status ?? null) ?: 'Absent');

                $totalWorkedHours = 0;
                if ($hasRealCheckIn && $hasRealCheckOut) {
                    try {
                        $checkIn = Carbon::parse($currentDate . ' ' . $checkInTime);
                        $checkOut = Carbon::parse($currentDate . ' ' . $checkOutTime);
                        if ($checkOut->lt($checkIn)) {
                            $checkOut->addDay(); // overnight shift
                        }
                        $totalWorkedHours = round((int) $checkIn->diffInMinutes($checkOut, true) / 60, 2);
                    } catch (\Exception $e) {
                        $totalWorkedHours = 0;
                    }
                }

                return [
                    'Parentid' => $item->Parentid,
                    'first_name' => $item->first_name,
                    'last_name' => $item->last_name,
                    // profile_picture here used to be the raw DB column
                    // ("0" for no-photo, or an unsigned Wasabi path) — not
                    // a usable image URL. profileImg was the correctly-
                    // resolved one, but sent under a different key name
                    // than every other endpoint in this file uses
                    // (profile_picture), which is why the listing screen
                    // showed no photos while the individual profile view
                    // (which only sends the resolved value, correctly
                    // named) worked. Both keys now carry the resolved URL.
                    'profile_picture' => $item->profileImg,
                    'emp_id' => $item->emp_id,
                    'EmployeeId' => $item->EmployeeId,
                    'position_title' => $item->position_title,
                    'duty_roster_id' => $item->duty_roster_id,
                    'EmployeeName' => $item->EmployeeName,
                    'Position' => $item->Position,
                    'profileImg' => $item->profileImg,
                    'attendance_status' => $attendanceStatus,
                    'check_in_time' => $hasRealCheckIn ? $checkInTime : null,
                    'check_out_time' => $hasRealCheckOut ? $checkOutTime : null,
                    'total_hours' => $totalWorkedHours,
                    'present_count' => $presentCount,
                    'absent_count' => $absentCount,
                    'leave_count' => $leaveCount,
                    'total_ot_hours' => round($totalOtHours),
                ];
            });

            // Transform the paginated collection for MONTH data
            $monthEmployees = $paginatedResults->getCollection()->map(function ($item) use ($resort_id, $WeekstartDate, $WeekendDate, $startOfMonth, $endOfMonth) {
                $item->EmployeeName = ucfirst($item->first_name . ' ' . $item->last_name);
                $item->Position = ucfirst($item->position_title);
                $item->profileImg = Common::getResortUserPicture($item->Parentid);

                // Get attendance register data for the month
                $RosterInternalDataMonth = Common::GetAttandanceRegister(
                    $resort_id,
                    $item->duty_roster_id,
                    $item->emp_id,
                    $WeekstartDate,
                    $WeekendDate,
                    $startOfMonth,
                    $endOfMonth,
                    "Monthwise"
                );

                // Calculate summary statistics for month (per-day: unique dates; present only when has check-in)
                $presentDates = [];
                $absentDates = [];
                $leaveDates = [];
                $totalOtHours = 0;

                foreach ($RosterInternalDataMonth as $shiftData) {
                    $d = isset($shiftData->date) ? (is_object($shiftData->date) ? $shiftData->date->format('Y-m-d') : $shiftData->date) : null;
                    if (!$d) continue;
                    $hasCheckIn = !empty($shiftData->CheckingTime) && trim($shiftData->CheckingTime ?? '') !== '' && !in_array(trim($shiftData->CheckingTime ?? ''), ['00:00', '00:00:00']);
                    if ($shiftData->Status == "Present" && $hasCheckIn) {
                        $presentDates[$d] = true;
                        if (!empty($shiftData->OverTime) && $shiftData->OverTime != "-" && $shiftData->OverTime != "00:00") {
                            $otParts = explode(':', (string) ($shiftData->OverTime ?? '0:0'));
                            $totalOtHours += (int)($otParts[0] ?? 0) + ((int)($otParts[1] ?? 0) / 60);
                        }
                    } elseif ($shiftData->Status == "Absent" && !$hasCheckIn) {
                        $absentDates[$d] = true;
                    } elseif (isset($shiftData->LeaveData) && is_array($shiftData->LeaveData) && !empty($shiftData->LeaveData)) {
                        $leaveDates[$d] = true;
                    }
                }
                $presentCount = count($presentDates);
                $absentCount = count($absentDates);
                $leaveCount = count($leaveDates);

                return [
                    'Parentid' => $item->Parentid,
                    'first_name' => $item->first_name,
                    'last_name' => $item->last_name,
                    // profile_picture here used to be the raw DB column
                    // ("0" for no-photo, or an unsigned Wasabi path) — not
                    // a usable image URL. profileImg was the correctly-
                    // resolved one, but sent under a different key name
                    // than every other endpoint in this file uses
                    // (profile_picture), which is why the listing screen
                    // showed no photos while the individual profile view
                    // (which only sends the resolved value, correctly
                    // named) worked. Both keys now carry the resolved URL.
                    'profile_picture' => $item->profileImg,
                    'emp_id' => $item->emp_id,
                    'EmployeeId' => $item->EmployeeId,
                    'position_title' => $item->position_title,
                    'duty_roster_id' => $item->duty_roster_id,
                    'EmployeeName' => $item->EmployeeName,
                    'Position' => $item->Position,
                    'profileImg' => $item->profileImg,
                    'present_count' => $presentCount,
                    'absent_count' => $absentCount,
                    'leave_count' => $leaveCount,
                    'total_ot_hours' => round($totalOtHours),
                ];
            });

            $response['status'] = true;
            $response['message'] = 'Employee list with attendance summary retrieved successfully.';
            $response['day_data'] = $dayEmployees;
            $response['month_data'] = $monthEmployees;
            $response['pagination'] = [
                'current_page' => $paginatedResults->currentPage(),
                'last_page' => $paginatedResults->lastPage(),
                'per_page' => $paginatedResults->perPage(),
                'total' => $paginatedResults->total(),
            ];

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            \Log::error("Stack trace: " . $e->getTraceAsString());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function getEmployeeMonthDataPreviewList(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        // Validate request data
        $validator = Validator::make($request->all(), [
            'employee_id' => 'required|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $user = Auth::guard('api')->user();
        $resort_id = $user->resort_id;
        $employee_id = $request->employee_id;

        try {
            // Get employee details
            // duty_rosters was an INNER join — any employee with zero roster
            // rows (new hire, no roster assigned yet) silently vanished from
            // this query entirely, surfacing as a false "Employee not found"
            // even though the employee genuinely exists. duty_roster_id is
            // only consumed by GetAttandanceRegister's "weekly" branch below,
            // never by "Monthwise" (the flag actually passed here), so a
            // left join is safe.
            $employee = Employee::join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")
                ->join('resort_positions as t2', "t2.id", "=", "employees.Position_id")
                ->leftJoin('duty_rosters as t3', "t3.Emp_id", "=", "employees.id")
                ->select(
                    't1.id as Parentid',
                    't1.first_name',
                    't1.last_name',
                    't1.profile_picture',
                    'employees.id as emp_id',
                    'employees.Emp_id as EmployeeId',
                    't2.position_title',
                    't3.id as duty_roster_id'
                )
                ->where('employees.id', $employee_id)
                ->where("t1.resort_id", $resort_id)
                ->first();

            if (!$employee) {
                return response()->json(['success' => false, 'message' => 'Employee not found'], 404);
            }

            // Was readable by any logged-in employee for any colleague's id
            // (X-02e) — attendance/overtime/leave includes sensitive leave
            // types (e.g. sick leave). Allow only the employee themselves,
            // HR/GM-level access, or their department's HOD/EXCOM.
            $actorEmployee = $user->getEmployee;
            $isSelf        = $actorEmployee && (int) $actorEmployee->id === (int) $employee_id;
            $isHod         = $actorEmployee && (int) $employee->emp_id !== (int) $actorEmployee->id
                                && Employee::where('id', $employee_id)->where('Dept_id', $actorEmployee->Dept_id)->exists()
                                && in_array((int) $actorEmployee->rank, [1, 2], true);
            if (!$isSelf && !$isHod && !Common::hasFullDataAccess($actorEmployee)) {
                return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
            }

            // Was always the 1st-to-last-day calendar month, ignoring the
            // resort's configured Payroll Cut-Off period entirely — the web
            // portal's Attendance Register (AttandanceRegisterController.php)
            // already computes the real period this way; mobile never read
            // PayrollConfig at all. Cutoff day = last day of period, period
            // starts the day after last month's cutoff (e.g. cutoff 25,
            // viewing March 2026 -> 26 Feb 2026 to 25 Mar 2026).
            $cutoffDay = PayrollConfig::where('resort_id', $resort_id)->value('cutoff_day') ?? 1;
            // month/year were accepted by nothing here — every call
            // returned the current cutoff period regardless of what was
            // requested, so a previous/next-month navigation UI had
            // nothing to actually page through. Optional, defaults to the
            // current month exactly as before when omitted.
            $baseDate = ($request->filled('month') && $request->filled('year'))
                ? Carbon::create((int) $request->year, (int) $request->month, 1)->startOfMonth()
                : Carbon::now()->startOfMonth();
            $prevMonth = $baseDate->copy()->subMonthNoOverflow();
            $startOfMonth = $prevMonth->copy()->day(min($cutoffDay, $prevMonth->daysInMonth))->addDay();
            $endOfMonth = $baseDate->copy()->day(min($cutoffDay, $baseDate->daysInMonth));
            $WeekstartDate = Carbon::now()->startOfWeek();
            $WeekendDate = Carbon::now()->endOfWeek();

            // Get attendance register data for the cutoff period
            $RosterInternalDataMonth = Common::GetAttandanceRegister(
                $resort_id,
                $employee->duty_roster_id,
                $employee->emp_id,
                $WeekstartDate,
                $WeekendDate,
                $startOfMonth,
                $endOfMonth,
                "Monthwise"
            );

            // Get all days of the cutoff period
            $totalDays = (int) $startOfMonth->diffInDays($endOfMonth, true) + 1;

            $monthDays = [];
            for ($day = 0; $day < $totalDays; $day++) {
                $date = $startOfMonth->copy()->addDays($day);
                $dateString = $date->format('Y-m-d');
                $dayName = $date->format('D');
                $isWeekend = in_array($dayName, ['Sat', 'Sun']);

                // Find attendance data for this date
                $shiftData = $RosterInternalDataMonth->firstWhere('date', $dateString);

                $dayData = [
                    'date' => $dateString,
                    // A cutoff period spans two different calendar months
                    // (e.g. 26 Feb - 25 Mar), so the loop index alone isn't a
                    // real day-of-month once the period crosses that
                    // boundary — read it off the actual date instead.
                    'day' => $date->format('d'),
                    'day_name' => $dayName,
                    // For UI layouts that show the day number and month name
                    // stacked (date on top, month below) instead of a single
                    // combined date string.
                    'month_short' => $date->format('M'),
                    'is_weekend' => $isWeekend,
                ];

                if ($shiftData) {
                    // Format checking times
                    $checkInTimeParsed = null;
                    $checkOutTimeParsed = null;

                    if (!empty($shiftData->CheckingTime)) {
                        try {
                            $checkInTimeParsed = Carbon::parse($shiftData->CheckingTime);
                            // No seconds — the register only ever needs
                            // hours and minutes.
                            $dayData['checking_time'] = $checkInTimeParsed->format('H:i');
                            $dayData['checking_time_formatted'] = $checkInTimeParsed->format('h:i A');
                        } catch (\Exception $e) {
                            $dayData['checking_time'] = null;
                            $dayData['checking_time_formatted'] = '--:--';
                        }
                    } else {
                        $dayData['checking_time'] = null;
                        $dayData['checking_time_formatted'] = '--:--';
                    }

                    if (!empty($shiftData->CheckingOutTime)) {
                        try {
                            $checkOutTimeParsed = Carbon::parse($shiftData->CheckingOutTime);
                            $dayData['checking_out_time'] = $checkOutTimeParsed->format('H:i');
                            $dayData['checking_out_time_formatted'] = $checkOutTimeParsed->format('h:i A');
                        } catch (\Exception $e) {
                            $dayData['checking_out_time'] = null;
                            $dayData['checking_out_time_formatted'] = '--:--';
                        }
                    } else {
                        $dayData['checking_out_time'] = null;
                        $dayData['checking_out_time_formatted'] = '--:--';
                    }

                    $dayData['status'] = $shiftData->Status ?? null;
                    $dayData['overtime'] = $shiftData->OverTime ?? null;
                    $dayData['shift_name'] = $shiftData->ShiftName ?? null;
                    // CSS class from the same createDuty-* indicator system
                    // the web duty roster page uses (blue=Morning,
                    // yellow=Afternoon, skyBlue=Evening, purple=Night) —
                    // lets the calendar show which shift an employee is on.
                    $dayData['shift_color'] = $shiftData->ShiftNameColor ?? '';
                    $dayData['start_time'] = $shiftData->StartTime ?? null;
                    $dayData['end_time'] = $shiftData->EndTime ?? null;
                    $dayData['day_wise_total_hours'] = $shiftData->DayWiseTotalHours ?? null;
                    $dayData['check_in_location'] = $shiftData->InTime_Location ?? null;
                    $dayData['check_out_location'] = $shiftData->OutTime_Location ?? null;
                    // Numeric coordinates — the location string above is a
                    // Google-Maps-embed URL or raw JSON depending on app
                    // version and can't be plotted directly; these are what
                    // the location icon on the register actually needs.
                    $dayData['check_in_latitude'] = $shiftData->InTime_Latitude ?? null;
                    $dayData['check_in_longitude'] = $shiftData->InTime_Longitude ?? null;
                    $dayData['check_out_latitude'] = $shiftData->OutTime_Latitude ?? null;
                    $dayData['check_out_longitude'] = $shiftData->OutTime_Longitude ?? null;
                    // Real geofence name matched at punch time (e.g. "Main
                    // Office Geofence") instead of a hardcoded "Office"
                    // label — null if no geofence was assigned/matched for
                    // that punch.
                    $dayData['check_in_geofence_name'] = $shiftData->InTime_GeofenceName ?? null;
                    $dayData['check_out_geofence_name'] = $shiftData->OutTime_GeofenceName ?? null;

                    // Process leave data
                    $leaveInfo = null;
                    if (isset($shiftData->LeaveData) && is_array($shiftData->LeaveData) && !empty($shiftData->LeaveData)) {
                        // Find leave that covers this date
                        foreach ($shiftData->LeaveData as $leaveData) {
                            $fromDate = Carbon::parse($leaveData['from_date']);
                            $toDate = Carbon::parse($leaveData['to_date']);
                            $currentDate = Carbon::parse($dateString);

                            if ($currentDate->between($fromDate, $toDate)) {
                                // Get leave category details
                                $leaveCategory = \App\Models\LeaveCategory::where('id', $leaveData['leave_cat_id'])
                                    ->where('resort_id', $resort_id)
                                    ->first(['leave_type', 'color']);

                                $leaveInfo = [
                                    'leave_category_id' => $leaveData['leave_cat_id'],
                                    'leave_category_name' => $leaveCategory->leave_type ?? $leaveData['leave_type'] ?? null,
                                    'leave_color' => $leaveCategory->color ?? null,
                                    'from_date' => $leaveData['from_date'],
                                    'to_date' => $leaveData['to_date'],
                                    'total_days' => $leaveData['total_days'] ?? null,
                                    // Already flowed this far through
                                    // Common::GetAttandanceRegister()'s own
                                    // ->only([...,'status']) select, just
                                    // never read into the response here.
                                    'status' => $leaveData['status'] ?? null,
                                ];
                                break;
                            }
                        }
                    }

                    $dayData['leave_info'] = $leaveInfo;
                    $dayData['is_day_off'] = ($shiftData->Status == "DayOff");
                } else {
                    // No attendance data for this date
                    $dayData['checking_time'] = null;
                    $dayData['checking_time_formatted'] = '--:--';
                    $dayData['checking_out_time'] = null;
                    $dayData['checking_out_time_formatted'] = '--:--';
                    $dayData['status'] = null;
                    $dayData['overtime'] = null;
                    $dayData['shift_name'] = null;
                    $dayData['shift_color'] = '';
                    $dayData['start_time'] = null;
                    $dayData['end_time'] = null;
                    $dayData['day_wise_total_hours'] = null;
                    $dayData['check_in_location'] = null;
                    $dayData['check_out_location'] = null;
                    $dayData['check_in_latitude'] = null;
                    $dayData['check_in_longitude'] = null;
                    $dayData['check_out_latitude'] = null;
                    $dayData['check_out_longitude'] = null;
                    $dayData['check_in_geofence_name'] = null;
                    $dayData['check_out_geofence_name'] = null;
                    // A leave day with no punch already gets a synthesized
                    // row from Common::getLeaveRegisterEntries() (merged
                    // into $RosterInternalDataMonth unconditionally), which
                    // takes the $shiftData branch above — this null is only
                    // reached for a date with genuinely no roster,
                    // attendance, absence, or leave activity at all.
                    $dayData['leave_info'] = null;
                    $dayData['is_day_off'] = false;
                }

                $monthDays[] = $dayData;
            }

            // Prepare employee info
            $employeeInfo = [
                'employee_id' => $employee->emp_id,
                'employee_code' => $employee->EmployeeId,
                'employee_name' => ucfirst($employee->first_name . ' ' . $employee->last_name),
                'position' => ucfirst($employee->position_title),
                'profile_picture' => Common::getResortUserPicture($employee->Parentid),
            ];

            $response['status'] = true;
            $response['message'] = 'Employee month data retrieved successfully.';
            $response['employee_info'] = $employeeInfo;
            $response['month_data'] = $monthDays;
            // Labeled by the cutoff period's end date, matching the web
            // portal's convention (a period ending 25 Mar is "March"'s
            // register even though it starts in February).
            $response['month'] = $endOfMonth->month;
            $response['year'] = $endOfMonth->year;
            $response['period_start'] = $startOfMonth->format('Y-m-d');
            $response['period_end'] = $endOfMonth->format('Y-m-d');

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            \Log::error("Stack trace: " . $e->getTraceAsString());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * Calculate shift duration from StartTime and EndTime (handles overnight e.g. 20:00 to 04:00 = 8 hours).
     * Returns format "HH:MM" (max 23:59 for single day).
     */
    protected static function calculateShiftDuration($startTime, $endTime)
    {
        $start = Carbon::createFromFormat('H:i', trim($startTime));
        if (!$start) {
            $start = Carbon::createFromFormat('H:i:s', trim($startTime));
        }
        $end = Carbon::createFromFormat('H:i', trim($endTime));
        if (!$end) {
            $end = Carbon::createFromFormat('H:i:s', trim($endTime));
        }
        if (!$start || !$end) {
            return '00:00';
        }
        $endCopy = $end->copy();
        if ($endCopy->lte($start)) {
            $endCopy->addDay();
        }
        $totalMinutes = (int) $start->diffInMinutes($endCopy, true);
        $hours        = (int) floor($totalMinutes / 60);
        $minutes      = (int) ($totalMinutes % 60);
        if ($hours >= 24) {
            $hours   = 23;
            $minutes = 59;
        }
        return sprintf('%02d:%02d', $hours, $minutes);
    }

    /**
     * Mobile To-Do list for HOD/EXCOM/HR — same exception logic as the
     * web dashboard's TimeandAttendanceDashboardController::Tododata()
     * (missing check-in past grace period, missing check-out past grace
     * period, OT recorded but not yet Approved/Rejected), exposed as
     * JSON for the mobile Time & Attendance dashboard. Scoping mirrors
     * that method's canViewAllDepartments()/isDepartmentHOD() rules:
     * HR/Executive-Office senior roles see the whole resort, a
     * department HOD (not HR) sees their whole department, everyone
     * else sees only their own subordinates.
     */
    public function mobileTodoList()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $user       = Auth::guard('api')->user();
            $employee   = $user->GetEmployee;
            $resort_id  = $user->resort_id;
            $rank       = $employee->rank ?? null;
            $deptId     = $employee->Dept_id ?? null;

            // Verify-3 M5: shared alias rules (accent/invisible-character safe, names protected by the department hook).
            $department = $deptId ? ResortDepartment::where('id', $deptId)->where('resort_id', $resort_id)->first(['id']) : null;
            $isHRDept = Common::isHRDepartment($deptId, $resort_id);
            $isEODept = Common::isExecutiveOfficeDepartment($deptId, $resort_id);

            $rankPosition = Common::getEmployeeRankPosition($employee);
            $positionName = $rankPosition['position'] ?? '';
            $rankName     = $rankPosition['rank'] ?? '';
            $isGM     = ($positionName === 'GM') || ($rankName === 'GM');
            $isEXCOM  = ($positionName === 'EXCOM') || ($rankName === 'EXCOM') || $rank == 1 || $rank === '1';
            $isHOD    = ($rank == 2 || $rank === '2');

            $canViewAll = ($isHRDept || $isEODept) && ($isGM || $isEXCOM || $isHOD);
            // HOD and EXCOM get identical dept-wide permission — was HOD-only.
            $isDeptHOD  = false;
            if (($isHOD || $isEXCOM) && $deptId && $department && !$isHRDept) {
                $isDeptHOD = true;
            }

            $underEmpId = Common::getSubordinates($employee->id);

            $today              = Carbon::today();
            $currentTime        = Carbon::now();
            $gracePeriodMinutes = 10;
            $todoList           = collect();

            $sevenDaysAgo   = $today->copy()->subDays(7);
            $dutyRosterQuery = DB::table('duty_roster_entries as t2')
                ->join('employees', 'employees.id', '=', 't2.Emp_id')
                ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                ->join('shift_settings as t4', 't4.id', '=', 't2.Shift_id')
                ->where('t1.resort_id', $resort_id)
                ->where('employees.status', 'Active')
                ->whereBetween('t2.date', [$sevenDaysAgo->format('Y-m-d'), $today->format('Y-m-d')])
                ->whereNotIn('t2.Status', ['DayOff', 'FullDayLeave']);

            if (!$canViewAll && !$isDeptHOD) {
                $dutyRosterQuery->whereIn('employees.id', $underEmpId);
            }
            if (!$canViewAll && $deptId) {
                $dutyRosterQuery->where('employees.Dept_id', $deptId);
            }

            $dutyRosters = $dutyRosterQuery->select([
                't2.roster_id', 't2.Emp_id', 't2.Shift_id',
                't1.first_name', 't1.last_name', 't1.id as Parentid',
                't4.StartTime', 't4.EndTime', 't4.ShiftName',
                'employees.id as employee_id', 'employees.Emp_id as Emp_code',
                't2.date', 't2.OverTime', 't2.Status as roster_status',
            ])->get();

            foreach ($dutyRosters as $roster) {
                $rosterDate = Carbon::parse($roster->date);

                $shiftStartTime = Carbon::parse($rosterDate->format('Y-m-d') . ' ' . date('H:i:s', strtotime($roster->StartTime)));
                $shiftEndTime   = Carbon::parse($rosterDate->format('Y-m-d') . ' ' . date('H:i:s', strtotime($roster->EndTime)));
                if ($shiftEndTime->lessThan($shiftStartTime)) {
                    $shiftEndTime->addDay();
                }

                $expectedEndTime = $shiftEndTime->copy();
                if (!empty($roster->OverTime) && $roster->OverTime != '00:00') {
                    [$otHours, $otMinutes] = explode(':', $roster->OverTime);
                    $expectedEndTime->addHours((int) $otHours)->addMinutes((int) $otMinutes);
                }

                $checkInDeadline  = $shiftStartTime->copy()->addMinutes($gracePeriodMinutes);
                $checkOutDeadline = $expectedEndTime->copy()->addMinutes($gracePeriodMinutes);

                $attendance = ParentAttendace::where('roster_id', $roster->roster_id)
                    ->where('date', $rosterDate->format('Y-m-d'))
                    ->first();
                if (!$attendance) {
                    $attendance = ParentAttendace::where('Emp_id', $roster->employee_id)
                        ->where('date', $rosterDate->format('Y-m-d'))
                        ->orderByDesc('updated_at')
                        ->first();
                }

                $hasCheckIn  = $this->mobileTodoHasCheckIn($attendance);
                $hasCheckOut = $this->mobileTodoHasCheckOut($attendance);

                $actionType = null;
                $message    = '';

                if (!$hasCheckIn) {
                    if ($currentTime->greaterThan($checkInDeadline)) {
                        $actionType = 'check_in';
                        $message    = 'Pending Check-In';
                    }
                } elseif ($hasCheckIn && !$hasCheckOut) {
                    if ($currentTime->greaterThan($checkOutDeadline)) {
                        $actionType = 'check_out';
                        $message    = 'Pending Check-Out';
                    }
                } elseif ($hasCheckIn && $hasCheckOut) {
                    $otStatus   = $attendance->OTStatus ?? null;
                    $overTime   = trim((string) ($attendance->OverTime ?? ''));
                    $hasOT      = $overTime !== '' && !in_array($overTime, ['0', '00:00', '00:00:00', '0:00'], true);
                    $isApproved = in_array($otStatus, ['Approved', 'approved'], true);
                    $isRejected = in_array($otStatus, ['Rejected', 'rejected'], true);
                    if ($hasOT && !$isApproved && !$isRejected) {
                        $actionType = 'overtime_pending';
                        $message    = 'Pending OT Approval';
                    }
                }

                if ($actionType === null) {
                    continue;
                }

                $differenceInHoursFormatted = '0 hours and 0 minutes';
                if ($actionType === 'check_out') {
                    $differenceInMinutes        = (int) $currentTime->diffInMinutes($expectedEndTime, true);
                    $differenceInHoursFormatted = intval($differenceInMinutes / 60) . ' hours and ' . ($differenceInMinutes % 60) . ' minutes';
                }

                $todoList->push([
                    'roster_id'         => $roster->roster_id,
                    'attendance_id'     => $attendance->id ?? null,
                    'employee_id'       => $roster->employee_id,
                    'Emp_id'            => $roster->Emp_code,
                    'first_name'        => $roster->first_name,
                    'last_name'         => $roster->last_name,
                    'Parentid'          => $roster->Parentid,
                    'EmployeeName'      => ucfirst($roster->first_name . ' ' . $roster->last_name),
                    'profile_picture'   => Common::getResortUserPicture($roster->Parentid),
                    'ShiftName'         => $roster->ShiftName,
                    'StartTime'         => $shiftStartTime->format('h:i A'),
                    'EndTime'           => $shiftEndTime->format('h:i A'),
                    'ExpectedEndTime'   => $expectedEndTime->format('h:i A'),
                    'OverTime'          => $roster->OverTime ?? '00:00',
                    'differenceInHours' => $differenceInHoursFormatted,
                    'flag'              => $rosterDate->isToday() ? 'today' : 'past',
                    'action_type'       => $actionType,
                    'message'           => $message,
                    'Shift_id'          => $roster->Shift_id,
                    'date'              => $rosterDate->format('Y-m-d'),
                    'CheckingTime'      => $attendance->CheckingTime ?? null,
                    'CheckingOutTime'   => $attendance->CheckingOutTime ?? null,
                    'OTStatus'          => $attendance->OTStatus ?? null,
                ]);
            }

            return response()->json([
                'success'   => true,
                'message'   => 'Time & Attendance to-do list fetched successfully.',
                'todo_list' => $todoList->values(),
            ]);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    private function mobileTodoHasCheckIn($attendance)
    {
        if (!$attendance) {
            return false;
        }
        $t = trim((string) ($attendance->CheckingTime ?? ''));
        return $t !== '' && $t !== '00:00' && $t !== '00:00:00' && $t !== '0000-00-00 00:00:00';
    }

    private function mobileTodoHasCheckOut($attendance)
    {
        if (!$attendance) {
            return false;
        }
        $t = trim((string) ($attendance->CheckingOutTime ?? ''));
        return $t !== '' && $t !== '00:00' && $t !== '00:00:00' && $t !== '0000-00-00 00:00:00';
    }

    /**
     * Pre-Planned OT / Actual OT for a given date, for the mobile HOD/
     * EXCOM/HR Time & Attendance dashboard. No direct web equivalent
     * existed for this exact per-date/per-employee shape (the closest
     * web methods — DutyRosterController's cutoff-period OT search,
     * MonthOverTimeChart's 4-month chart — are month-wide, not
     * single-date), so this is built fresh from the ticket's own stated
     * logic:
     *   - Pre-Planned OT: OverTime allocated on the duty_roster_entries
     *     row for that date (the plan set when the roster was built).
     *   - Actual OT: OverTime recorded on the parent_attendaces row for
     *     that date (set at checkout, once the shift is actually worked).
     * Same visibility scoping as mobileTodoList().
     */
    public function mobilePrePlannedOT(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'date' => 'required|date_format:Y-m-d',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {
            $user      = Auth::guard('api')->user();
            $employee  = $user->GetEmployee;
            $resort_id = $user->resort_id;
            $rank      = $employee->rank ?? null;
            $deptId    = $employee->Dept_id ?? null;
            $date      = $request->input('date');

            // Verify-3 M5: shared alias rules (accent/invisible-character safe, names protected by the department hook).
            $isHRDept = Common::isHRDepartment($deptId, $resort_id);
            $isEODept = Common::isExecutiveOfficeDepartment($deptId, $resort_id);

            $rankPosition = Common::getEmployeeRankPosition($employee);
            $positionName = $rankPosition['position'] ?? '';
            $rankName     = $rankPosition['rank'] ?? '';
            $isGM    = ($rank == 8 || $rank === '8') || ($positionName === 'GM') || ($rankName === 'GM');
            $isHR    = ($rank == 3 || $rank === '3');
            $isEXCOM = ($positionName === 'EXCOM') || ($rankName === 'EXCOM') || $rank == 1 || $rank === '1';
            $isHOD   = ($rank == 2 || $rank === '2');
            // GM/HR always see every department's OT (rank-based, not dependent on
            // matching a department name string); an EXCOM/HOD sitting in the HR or
            // Executive Office department also gets unrestricted visibility. This
            // mirrors the tiers documented at Common.php:3838 for the Performance
            // module's visibility rule. Everyone else who is EXCOM/HOD sees their
            // entire own department (not just their direct reporting chain) —
            // previously this fell through to the subordinate-chain branch below,
            // which excluded same-department staff outside the reporting chain.
            $canViewAll   = $isGM || $isHR || (($isHRDept || $isEODept) && ($isEXCOM || $isHOD));
            $deptWideOnly = !$canViewAll && ($isEXCOM || $isHOD);

            // Previously excluded the caller's own id, so an HOD/EXCOM viewing their
            // own OT for a date always showed zero.
            $underEmpId = array_unique(array_merge(Common::getSubordinates($employee->id), [$employee->id]));

            // Pre-Planned OT: what the duty roster allocated for this date.
            $plannedQuery = DB::table('duty_roster_entries as t2')
                ->join('employees', 'employees.id', '=', 't2.Emp_id')
                ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                ->where('t1.resort_id', $resort_id)
                ->where('employees.status', 'Active')
                ->where('t2.date', $date)
                ->whereNotNull('t2.OverTime')
                ->where('t2.OverTime', '!=', '00:00')
                ->where('t2.OverTime', '!=', '');

            if (!$canViewAll) {
                if ($deptWideOnly && $deptId) {
                    $plannedQuery->where('employees.Dept_id', $deptId);
                } else {
                    $plannedQuery->whereIn('employees.id', $underEmpId);
                    if ($deptId) {
                        $plannedQuery->where('employees.Dept_id', $deptId);
                    }
                }
            }

            $plannedRows = $plannedQuery->select([
                'employees.id as employee_id', 'employees.Emp_id as Emp_code',
                't1.first_name', 't1.last_name', 't1.id as Parentid',
                't2.OverTime',
            ])->get();

            // Actual OT: what was actually approved for this date. The web
            // portal's Attendance Register reads approved OT from
            // employee_overtimes (status = 'approved'), written by the OT
            // approval workflow — parent_attendaces.OverTime is a legacy
            // checkout field that approvals never propagate to, so reading
            // from it here under-reported approved OT.
            $actualQuery = DB::table('employee_overtimes as t3')
                ->join('employees', 'employees.id', '=', 't3.Emp_id')
                ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                ->where('t1.resort_id', $resort_id)
                ->where('employees.status', 'Active')
                ->where('t3.date', $date)
                ->where('t3.status', 'approved')
                ->whereNotNull('t3.total_time')
                ->where('t3.total_time', '!=', '00:00')
                ->where('t3.total_time', '!=', '0:0')
                ->where('t3.total_time', '!=', '');

            if (!$canViewAll) {
                if ($deptWideOnly && $deptId) {
                    $actualQuery->where('employees.Dept_id', $deptId);
                } else {
                    $actualQuery->whereIn('employees.id', $underEmpId);
                    if ($deptId) {
                        $actualQuery->where('employees.Dept_id', $deptId);
                    }
                }
            }

            $actualRows = $actualQuery->select([
                'employees.id as employee_id', 'employees.Emp_id as Emp_code',
                't1.first_name', 't1.last_name', 't1.id as Parentid',
                't3.total_time as OverTime', 't3.status as OTStatus',
            ])->get();

            $toDecimalHours = function ($hm) {
                $parts = explode(':', (string) $hm);
                $h = (int) ($parts[0] ?? 0);
                $m = (int) ($parts[1] ?? 0);
                return round($h + ($m / 60), 2);
            };

            $plannedBreakdown = $plannedRows->map(function ($row) use ($toDecimalHours) {
                return [
                    'employee_id'     => $row->employee_id,
                    'Emp_id'          => $row->Emp_code,
                    'EmployeeName'    => ucfirst($row->first_name . ' ' . $row->last_name),
                    'profile_picture' => Common::getResortUserPicture($row->Parentid),
                    'overtime_hm'     => $row->OverTime,
                    'overtime_hours'  => $toDecimalHours($row->OverTime),
                ];
            })->values();

            $actualBreakdown = $actualRows->map(function ($row) use ($toDecimalHours) {
                return [
                    'employee_id'     => $row->employee_id,
                    'Emp_id'          => $row->Emp_code,
                    'EmployeeName'    => ucfirst($row->first_name . ' ' . $row->last_name),
                    'profile_picture' => Common::getResortUserPicture($row->Parentid),
                    'overtime_hm'     => $row->OverTime,
                    'overtime_hours'  => $toDecimalHours($row->OverTime),
                    'ot_status'       => $row->OTStatus,
                ];
            })->values();

            return response()->json([
                'success' => true,
                'message' => 'Overtime summary fetched successfully.',
                'date'    => $date,
                'data'    => [
                    'pre_planned_ot_total_hours' => round($plannedBreakdown->sum('overtime_hours'), 2),
                    'actual_ot_total_hours'      => round($actualBreakdown->sum('overtime_hours'), 2),
                    'pre_planned_ot'             => $plannedBreakdown,
                    'actual_ot'                  => $actualBreakdown,
                ],
            ]);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }
}

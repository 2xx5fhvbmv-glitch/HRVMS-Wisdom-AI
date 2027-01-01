<?php

namespace App\Imports;

use DB;
use Auth;
use Hash;
use App\Helpers\Common;
use App\Models\Employee;
use App\Models\ResortAdmin;
use App\Models\DutyRoster;

use Illuminate\Support\Str;
use App\Models\ResortDepartment;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToModel;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;


use App\Models\ShiftSettings;
use App\Models\ParentAttendace;
use App\Models\ChildAttendace;
use App\Models\LeaveCategory;
use App\Models\EmployeeLeave;
class ImportAttandance implements  ToModel, WithHeadingRow
{

    protected $departmentId;
    protected $positionId;
    protected $resortId;
    // QA M5-H6: what the import did, reported to the uploader by ImportAttandanceJob.
    public int $saved = 0;
    public array $skipped = [];
    private const STATUSES = ['On-Time', 'Late', 'Absent', 'Present', 'DayOff', 'ShortLeave', 'HalfDayLeave', 'FullDayLeave', 'Sick'];

    // Was: Auth::guard('resort-admin')->user() — this importer runs inside
    // ImportAttandanceJob on the queue worker (QUEUE_CONNECTION=database),
    // a separate process with no HTTP session, so the guard always
    // resolved null and every row's resort_id lookup fatal-errored. The
    // resort_id is now passed in explicitly from the dispatching request,
    // same pattern as ImportLeavesJob/ImportLeaves.
    public function __construct($resortId)
    {
        $this->resortId = $resortId;
    }

    public function model(array $row): Model|array|null
    {

        // Check if the date is a numeric Excel date or a string date
        $dateValue = isset($row['date']) ? ltrim($row['date'], "'") : null;

        // Skip if date is empty or null
        if (empty($dateValue)) {
            return null;
        }

        // Handle both Excel serial dates and string dates
        if (is_numeric($dateValue)) {
            try {
                $date = Carbon::instance(\PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($dateValue))->format('Y-m-d');
            } catch (\Exception $e) {
                // If parsing fails, skip this row
                return null;
            }
        } else {
            // Try to parse as various date formats
            try {
                // Try DD-MM-YYYY format first (as shown in the image)
                if (preg_match('/^\d{2}-\d{2}-\d{4}$/', $dateValue)) {
                    $date = Carbon::createFromFormat('d-m-Y', $dateValue)->format('Y-m-d');
                }
                // Try YYYY-MM-DD format
                elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateValue)) {
                    $date = Carbon::createFromFormat('Y-m-d', $dateValue)->format('Y-m-d');
                }
                // Try DD/MM/YYYY format
                elseif (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $dateValue)) {
                    $date = Carbon::createFromFormat('d/m/Y', $dateValue)->format('Y-m-d');
                }
                // Default: try Carbon's auto-parsing
                else {
                    $date = Carbon::parse($dateValue)->format('Y-m-d');
                }
            } catch (\Exception $e) {
                // If parsing fails, skip this row
                return null;
            }
        }


        $employee = Employee::join('resort_admins as t1',"t1.id","=","employees.Admin_Parent_id")
                        ->where('t1.resort_id',$this->resortId)
                        ->where('employees.Emp_id',$row['employee_id'])
                        ->first(['employees.id']);



                        $shiftdata = ShiftSettings::where('resort_id',$this->resortId)
                        ->where("ShiftName",$row['shift'])
                        ->first(['id','TotalHours']);


            $overtime = is_numeric($row['overtime'])? Carbon::instance(\PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($row['overtime']))->format('H:i') : null;
            $status =  $row['status'];
            $leaveType = $status == "ShortLeave" || $status == "HalfDayLeave" || $status == "FullDayLeave" ? $row['leavetype'] : null;
            $row['check_in_time'] = is_numeric($row['check_in_time'])? Carbon::instance(\PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($row['check_in_time']))->format('H:i') : $row['check_in_time']; // Fallback if it's not a numeric time
            $row['check_out_time'] = is_numeric($row['check_out_time'])? Carbon::instance(\PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($row['check_out_time']))->format('H:i') : $row['check_out_time']; // Fallback if it's not a numeric time
            $check_in_time = $row['check_in_time'];
            $check_out_time = $row['check_out_time'];

        $rowLabel = ($row['employee_id'] ?? '?') . ' on ' . Carbon::parse($date)->format('d M Y');
        if (!$employee || !$shiftdata) {
            $this->skipped[] = $rowLabel . ': unknown employee ID or shift name';
            return null;
        }
        // QA M5-H6 (rules 3, 5): a real status, no future day, no closed payroll cycle, never over a real punch.
        if (!in_array($status, self::STATUSES, true)) {
            $this->skipped[] = $rowLabel . ': unknown status "' . $status . '"';
            return null;
        }
        if (Carbon::parse($date)->startOfDay()->gt(Carbon::today())) {
            $this->skipped[] = $rowLabel . ': date is in the future';
            return null;
        }
        if ($lock = Common::attendanceLockReason($this->resortId, $date)) {
            $this->skipped[] = $rowLabel . ': payroll for this day is closed';
            return null;
        }
        // One attendance row per employee per day (QA M5-C1) — matched on the day, not the shift.
        $existingDay = ParentAttendace::where('resort_id', $this->resortId)->where('Emp_id', $employee->id)->whereDate('date', $date)->first();
        if ($existingDay && !empty($existingDay->CheckingTime) && !in_array($existingDay->CheckingTime, ['00:00', '00:00:00'], true)) {
            $this->skipped[] = $rowLabel . ': the day already has a check-in';
            return null;
        }

        if(isset($employee) && $shiftdata && $employee->id && $shiftdata->id)
        {


            if (isset($overtime) && $overtime != "00:00") {
                $shiftTotalMinutes = $this->convertTimeToMinutes($shiftdata->TotalHours);
                $overtimeMinutes = $this->convertTimeToMinutes($overtime);

                $totalMinutes = $shiftTotalMinutes + $overtimeMinutes;
                $TotalHours = $this->convertMinutesToTime($totalMinutes);
            } else {
                $shiftTotalMinutes = $this->convertTimeToMinutes($shiftdata->TotalHours);
                $TotalHours = $this->convertMinutesToTime($shiftTotalMinutes);
            }
            if($status =="DayOff")
            {
                $DayOfDate="DayOff";
            }
            else
            {
                $DayOfDate='';
            }
            // Use the already parsed $date to create Carbon object
            $date_obj = Carbon::parse($date);
            $start_date = $date_obj->copy()->startOfMonth()->format('Y-m-d');
            $end_date = $date_obj->copy()->endOfMonth()->format('Y-m-d');
            // QA M5-H6: the same "m/d/Y - m/d/Y" ShiftDate the roster screens write (the lookup used m-d-Y-m-d-Y and
            // stored Y-m-d-Y-m-d, so every re-import made a new roster). A day already on a roster keeps that roster;
            // otherwise a one-day roster and its entry are made, so the day isn't counted as a no-show.
            $newdate = $date_obj->format('m/d/Y') . ' - ' . $date_obj->format('m/d/Y');
            $existingEntry = \App\Models\DutyRosterEntry::where('resort_id', $this->resortId)->where('Emp_id', $employee->id)->whereDate('date', $date)->first();
            $DutyRoster = $existingEntry ? DutyRoster::where('resort_id', $this->resortId)->find($existingEntry->roster_id) : null;
            if (!$DutyRoster) {
                $DutyRoster = DutyRoster::updateOrCreate([
                        "ShiftDate"=>      $newdate,
                        "resort_id"=>$this->resortId,
                        "Shift_id"=>$shiftdata->id,
                        "Emp_id"=>$employee->id
                    ],[
                    "Year"=>date('Y',strtotime($date)),
                    "DayOfDate"=> $DayOfDate,
                    ]);
            }
            if (!$existingEntry) {
                \App\Models\DutyRosterEntry::create([
                    'roster_id' => $DutyRoster->id,
                    'resort_id' => $this->resortId,
                    'Shift_id' => $shiftdata->id,
                    'Emp_id' => $employee->id,
                    'date' => $date,
                    'Status' => $status === 'DayOff' ? 'DayOff' : 'Present',
                    'DayWiseTotalHours' => $shiftdata->TotalHours,
                ]);
            }
            if(isset($DutyRoster))
            {
              $parentAttandance = ParentAttendace::updateOrCreate(
                [
                    'resort_id' => $this->resortId,
                    'Emp_id' => $employee->id,
                    'date' => $date],
                    [
                    'roster_id'=>$DutyRoster->id,
                    'resort_id'=>$this->resortId,
                    'Emp_id'=>$employee->id,
                    'CheckingTime'=>isset($check_in_time)?$check_in_time:"00:00",
                    'CheckingOutTime'=>isset($check_out_time) ?  $check_out_time :  "00:00",
                    'OverTime'=> $overtime,
                    'DayWiseTotalHours'=>$TotalHours,
                    'Status'=> $status,
                    'Shift_id'=>$shiftdata->id,
                    'date'=> $date,
                    'CheckInCheckOut_Type'=> 'Manual',
                ]);


                if (isset($parentAttandance) && isset($check_out_time) && isset($check_in_time))
                {

                    ChildAttendace::updateOrCreate(
                        ['Parent_attd_id' => $parentAttandance->id],
                        [
                            'Parent_attd_id' => $parentAttandance->id,
                            'InTime_out' => $check_in_time,
                            'OutTime_out' => $check_out_time
                        ]
                    );
                }
                $this->saved++;
            }
        }

        return null; // rows are saved above; the declared return type needs a value on every path (was a TypeError)
    }


    // Helper functions to convert time to minutes and minutes back to time
    private function convertTimeToMinutes($time) {
        list($hours, $minutes) = explode(":", $time);
        return ($hours * 60) + $minutes;
    }

    private function convertMinutesToTime($minutes) {
        $hours = floor($minutes / 60);
        $remainingMinutes = $minutes % 60;
        return str_pad($hours, 2, '0', STR_PAD_LEFT) . ':' . str_pad($remainingMinutes, 2, '0', STR_PAD_LEFT);
    }
}


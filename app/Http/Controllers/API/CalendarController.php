<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\ResortHoliday;
use App\Models\Events;
use App\Models\ChildEvents;
use App\Models\Employee;
use App\Models\ResortDepartment;
use App\Models\ResortAdmin;
use App\Models\EmployeeLeave;
use App\Models\MonthlyCheckingModel;
use App\Models\ParentAttendace;
use App\Models\EmployeeTravelPass;
use App\Models\disciplinarySubmit;
use App\Models\ParentSurvey;
use App\Models\HousekeepingSchedules;
use App\Models\LearningProgram;
use App\Models\Incidents;
use App\Models\EmployeeItineraries;
use App\Models\ClinicAppointment;
use App\Models\EmployeeResignation;
use App\Models\PayrollAdvance;
use App\Models\EmployeePromotion;
use App\Models\PeopleSalaryIncrement;
use App\Models\PayrollRecoverySchedule;
use App\Models\PerformanceCycle;
use App\Models\PeformanceMeeting;
use App\Models\GrivanceSubmissionModel;
use App\Models\Payroll;
use App\Models\VisaEmployeeExpiryData;
use App\Models\EmployeeTransfer;
use App\Models\Vacancies;
use Illuminate\Support\Facades\Auth;
use Validator;
use DB;
use App\Helpers\Common;

class CalendarController extends Controller
{
    protected $user;
    protected $resort_id;
    protected $underEmp_id = [];

    public function __construct()
    {

        if (Auth::guard('api')->check()) {
            $this->user             =   Auth::guard('api')->user();
            $this->resort_id        =   $this->user->resort_id;
            $this->reporting_to     =   $this->user->GetEmployee->id;
            $this->underEmp_id      =   Common::getSubordinates($this->reporting_to);
        }
    }

    public function holidays(Request $request)
    {

        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try{
                                                
            $holidays    =    ResortHoliday::select([
                                                'resortholidays.id',
                                                'resortholidays.PublicHolidaydate  as date',
                                                'resortholidays.PublicHolidayName as title',
                                            ])       
                                            ->where('resort_id',$this->resort_id)                 
                                            ->get();

            // `full_date` (Y-m-d) carries the year; `date`/`day` stay for older app builds. Sorted oldest first (mobile QA #9).
            $formattedHolidays  = $holidays->map(function ($holiday) {
                $d = $holiday->date ? \Carbon\Carbon::parse($holiday->date) : null;
                return [
                    'id'        => $holiday->id,
                    'title'     => $holiday->title,
                    'full_date' => $d?->format('Y-m-d'),
                    'date'      => $d?->format('j M'),
                    'day'       => $d?->format('D'),
                ];
        })->sortBy('full_date')->values();
        
          return response()->json([
              'message'   => 'Holidays fetched successfully',
              'data'      => $formattedHolidays,
            ], 200);  


        }catch(\Exception $e){
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * Module 15 H5 / M8 / H4 (rule 2 and 3): one rule set for create and update — no past date, a real HH:MM time,
     * a fixed reminder (none/1h/1d/1w; older app builds still send reminder_days as a day count), and an invite list
     * of working staff only, no duplicates, the head's own department unless the creator is HR.
     * Returns [$data, $inviteeIds] or a JSON error response.
     */
    private function validatedEvent(Request $request, bool $partial)
    {
        $req = $partial ? 'sometimes|required' : 'required';
        $validator = Validator::make($request->all(), [
            'title'         =>  $req . '|string|max:255',
            'date'          =>  $req . '|date_format:Y-m-d|after_or_equal:today',
            'time'          =>  [$partial ? 'sometimes' : 'required', 'required', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'description'   =>  'nullable',
            'location'      =>  'nullable',
            'reminder'      =>  'nullable|in:none,1h,1d,1w',
            'reminder_days' =>  'nullable|integer|min:0|max:365',
            // Audience scope, not a display category — was previously
            // 'required' with no allowed-value check, so an arbitrary string
            // (e.g. a UI category label) silently stored as an empty string
            // instead of failing validation.
            'events_for'    =>  $req . '|in:organization,department,employee',
            'category'      =>  'nullable|string|max:100',
            'employees'     =>  $req . '|array|min:1',
            'employees.*'   =>  ['integer', \Illuminate\Validation\Rule::exists('employees', 'id')->where('resort_id', $this->resort_id)],
        ], ['time.regex' => 'The time must be a valid time (HH:MM).']);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 400);
        }
        $data = $validator->validated();

        if (array_key_exists('reminder', $data) || array_key_exists('reminder_days', $data)) {
            $days = $data['reminder_days'] ?? null;
            $data['reminder'] = $data['reminder'] ?? ($days === null || (int) $days <= 0 ? 'none' : ((int) $days >= 7 ? '1w' : '1d'));
            $data['reminder_days'] = ['none' => 0, '1h' => 0, '1d' => 1, '1w' => 7][$data['reminder']];
        }

        $invitees = null;
        if (isset($data['employees'])) {
            $me = $this->user->GetEmployee;
            $ids = array_values(array_unique(array_map('intval', $data['employees'])));
            $working = Employee::where('resort_id', $this->resort_id)->whereIn('id', $ids)
                ->whereIn('status', Employee::LOGIN_ALLOWED_STATUSES);
            if (!Common::isHRDepartment($me->Dept_id ?? null, $this->resort_id)) {
                $working->where('Dept_id', $me->Dept_id ?? 0);
            }
            $invitees = $working->pluck('id')->map(fn ($i) => (int) $i)->all();
            $refused = array_diff($ids, $invitees);
            if ($refused) {
                return response()->json(['success' => false, 'message' => 'You can only invite working staff of your own department (HR can invite anyone in the organization).', 'refused_employees' => array_values($refused)], 422);
            }
        }
        unset($data['employees']);

        return [$data, $invitees];
    }

    private function notifyEventPeople(Events $event, array $employeeIds, string $message): void
    {
        try {
            Common::notifyEmployees($this->resort_id, $employeeIds, $event->title . ' Event', $message, 'Calendar', $event->id, 'calendar-event-created');
        } catch (\Throwable $e) {
            \Log::warning('Calendar event notification failed: ' . $e->getMessage());
        }
    }

    public function createEvent(Request $request)
    {

        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $checked = $this->validatedEvent($request, false);
        if (!is_array($checked)) {
            return $checked;
        }
        [$data, $invitees] = $checked;

        DB::beginTransaction();

        try {
            $event = Events::create([
                'resort_id'                                     =>  $this->resort_id,
                'title'                                         =>  $data['title'],
                'date'                                          =>  $data['date'],
                'time'                                          =>  $data['time'],
                'description'                                   =>  $data['description'] ?? null,
                'location'                                      =>  $data['location'] ?? null,
                'reminder_days'                                 =>  $data['reminder_days'] ?? 0,
                'reminder'                                      =>  $data['reminder'] ?? 'none',
                'events_for'                                    =>  $data['events_for'],
                'category'                                      =>  $data['category'] ?? null,
                'status'                                        =>  'accept'
            ]);

            foreach ($invitees as $value) {
                ChildEvents::create([
                    'event_id'                                  =>  $event->id,
                    'resort_id'                                 =>  $this->resort_id,
                    'employee_id'                               =>  $value,
                ]);
            }

            DB::commit();
        } catch(\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }

        // After the commit: a failed push no longer rolls the event back.
        $this->notifyEventPeople($event, $invitees, 'A new event has been created by ' . $this->user->first_name . ' ' . $this->user->last_name . ' on ' . $data['date'] .  ' at ' . $data['time'] . '.');

        return response()->json([
            'message'                                       => 'Event created successfully',
            'data'                                          => $event,
        ], 201);
    }

    /** Module 15 M8: the creator or HR may change or cancel an event; returns the event or a JSON error. */
    private function editableEvent($id)
    {
        $event = Events::where('resort_id', $this->resort_id)->where('id', $id)->first();
        if (!$event) {
            return response()->json(['success' => false, 'message' => 'Event not found.'], 404);
        }
        $me = $this->user->GetEmployee;
        $isHR = $me && Common::isHRDepartment($me->Dept_id, $this->resort_id);
        if (!$me || ((int) $event->created_by !== (int) $me->id && !$isHR)) {
            return response()->json(['success' => false, 'message' => 'Only the creator or HR can change this event.'], 403);
        }
        if ($event->status === 'cancelled') {
            return response()->json(['success' => false, 'message' => 'This event has been cancelled.'], 422);
        }
        return $event;
    }

    /** POST calendar/event/{id}/update — any subset of the create fields; every invited person is told. */
    public function updateEvent(Request $request, $id)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        $event = $this->editableEvent($id);
        if (!$event instanceof Events) {
            return $event;
        }
        $checked = $this->validatedEvent($request, true);
        if (!is_array($checked)) {
            return $checked;
        }
        [$data, $invitees] = $checked;

        $before = ChildEvents::where('event_id', $event->id)->pluck('employee_id')->map(fn ($i) => (int) $i)->all();
        DB::beginTransaction();
        try {
            $event->fill($data);
            // Moved, or a different reminder: the reminder follows the new time and may fire again.
            if ($event->isDirty(['date', 'time', 'reminder'])) {
                $event->reminder_sent_at = null;
            }
            $event->save();
            if ($invitees !== null) {
                ChildEvents::where('event_id', $event->id)->whereNotIn('employee_id', $invitees)->delete();
                foreach (array_diff($invitees, $before) as $empId) {
                    ChildEvents::create(['event_id' => $event->id, 'resort_id' => $this->resort_id, 'employee_id' => $empId]);
                }
            }
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('updateEvent: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }

        $now = $invitees ?? $before;
        $this->notifyEventPeople($event, $now, 'The event has been updated: ' . $event->date . ' at ' . $event->time . '.');
        if ($removed = array_diff($before, $now)) {
            $this->notifyEventPeople($event, $removed, 'You are no longer invited to this event.');
        }

        return response()->json(['success' => true, 'message' => 'Event updated successfully', 'data' => $event->fresh()]);
    }

    /** POST calendar/event/{id}/cancel — status cancelled (hidden from every calendar); every invited person is told. */
    public function cancelEvent(Request $request, $id)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        $event = $this->editableEvent($id);
        if (!$event instanceof Events) {
            return $event;
        }
        $event->status = 'cancelled';
        $event->save();
        $this->notifyEventPeople($event, ChildEvents::where('event_id', $event->id)->pluck('employee_id')->all(), 'The event on ' . $event->date . ' has been cancelled.');

        return response()->json(['success' => true, 'message' => 'Event cancelled.']);
    }

    public function eventsCalender(Request $request)
    {

        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'year'                    => 'date_format:Y', 
            'month'                   => 'date_format:m',   
            'filter'                  => 'in:weekly,monthly,yearly',
            'type'                    => 'in:Organization Event,My Event,Public Holiday'
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }
      
        $user                                                   =   Auth::guard('api')->user();
        $employee                                               =   $user->GetEmployee;
        $emp_id                                                 =   $employee->id;

        // HR should see every event created, not just ones they're invited
        // to — the events query below joins child_events (the invitee
        // list) and filters to the current user, which is right for a
        // regular employee but wrong for HR, who needs resort-wide
        // visibility regardless of attendance.
        // Verify-3 M5: the shared HR alias rule, this resort's departments only.
        $isHR                                                  =   Common::isHRDepartment($employee->Dept_id, $user->resort_id);

        try{
            $data                                               =   $validator->validated();

             $queries = [
                'leaves'                                        =>  EmployeeLeave::query()->where('resort_id', $this->resort_id)
                                                                        ->where('status', 'Approved')
                                                                        ->where('emp_id',    $emp_id),
                'holidays'                                      =>  ResortHoliday::select('id', 'PublicHolidaydate as date', 'PublicHolidayName as title')
                                                                        ->where('resort_id', $this->resort_id),
                'attendance'                                    =>  ParentAttendace::query()->where('resort_id', $this->resort_id)
                                                                        ->where('Emp_id',$emp_id)
                                                                        ->where('status', 'DayOff'),
                'travel'                                        =>  EmployeeTravelPass::query()->where('resort_id', $this->resort_id)
                                                                        ->where('employee_id', $emp_id)
                                                                        ->where('status', 'Approved'),
                'monthly'                                       =>  MonthlyCheckingModel::query()->where('resort_id', $this->resort_id)
                                                                        ->where('emp_id', $emp_id)
                                                                        ->where('status', 'Confirm'),
                'disciplinary'                                  =>  disciplinarySubmit::query()->where('resort_id', $this->resort_id)
                                                                        ->where('Employee_id', $emp_id),
                'survey'                                        =>  ParentSurvey::join('survey_employees as se', 'se.Parent_survey_id', '=', 'parent_surveys.id')
                                                                        ->where('parent_surveys.resort_id', $this->resort_id)
                                                                        ->where('se.Emp_id', $emp_id)
                                                                        ->where('parent_surveys.Status', 'OnGoing'),
                                                                        
                'learning'                                      =>  LearningProgram::join("training_schedules as ts", "ts.training_id", "=", 'learning_programs.id')
                                                                        ->join('training_participants as tp', 'tp.training_schedule_id', '=', 'ts.id')
                                                                        ->where('ts.resort_id', $this->resort_id)
                                                                        ->where('tp.employee_id', $emp_id)
                                                                        ->where('ts.status', 'Ongoing'),

                'events'                                        =>  $isHR
                                                                    ? Events::where('events.status', '=', 'accept')
                                                                        ->where('events.resort_id', $this->resort_id)
                                                                        ->select('events.*')
                                                                        ->distinct()
                                                                    // leftJoin (not join) + created_by OR — a creator who
                                                                    // didn't add themselves to the invite list had no
                                                                    // child_events row at all, so the inner join dropped
                                                                    // their own event entirely from their own calendar.
                                                                    : Events::leftJoin('child_events as ce', 'ce.event_id', '=', 'events.id')
                                                                        ->where('events.status', '=', 'accept')
                                                                        ->where('events.resort_id', $this->resort_id)
                                                                        ->where(function ($q) use ($emp_id) {
                                                                            $q->where('ce.employee_id', $emp_id)
                                                                              ->orWhere('events.created_by', $emp_id);
                                                                        })
                                                                        ->select('events.*')
                                                                        ->distinct(),

                'employee_probation'                            =>  Employee::query()->where('resort_id', $this->resort_id)
                                                                    ->where('employment_type','Probationary')
                                                                    ->where('probation_status','Active')
                                                                    ->where('status', 'Active')
                                                                    ->where('id', $emp_id),

                'incidents_invest_meetings'                     =>  Incidents::join('incidents_investigation_meetings as inm', 'inm.incident_id', '=', 'incidents.id')
                                                                        ->where('incidents.resort_id', $this->resort_id)
                                                                        ->where('incidents.reporter_id', $emp_id), 
                
                'housekeeping_schedule'                         =>  HousekeepingSchedules::join('child_housekeeping_schedules as chs', 'chs.housekeeping_id', '=', 'housekeeping_schedules.id')
                                                                            ->where('chs.resort_id', $this->resort_id)
                                                                            ->where('chs.ApprovedBy', $emp_id),

                'staff_airport_pick_up'                         =>  EmployeeItineraries::where('resort_id', $this->resort_id)
                                                                        ->where('pickup_employee_id', $emp_id),

                'staff_medical_check_up'                        =>  EmployeeItineraries::where('resort_id', $this->resort_id)
                                                                        ->where('accompany_medical_employee_id', $emp_id),

                'clinic_appointment'                            =>  ClinicAppointment::where('resort_id', $this->resort_id)
                                                                        ->where('employee_id', $emp_id),

                'employee_resignation'                          =>  EmployeeResignation::where('resort_id', $this->resort_id)
                                                                        ->where('employee_id', $emp_id)->where('status', 'Approved'),

                'loan_salary_track'                             =>  PayrollAdvance::join('payroll_recovery_schedule as prs', 'prs.payroll_advance_id', '=', 'payroll_advance.id')
                                                                        ->where('payroll_advance.resort_id', $this->resort_id)
                                                                        ->where('prs.employee_id', $emp_id),

                'itinerary_meeting'                             =>   EmployeeItineraries::join('employee_itineraries_meeting as eim', 'eim.employee_itinerary_id', '=', 'employee_itineraries.id')
                                                                        ->where('employee_itineraries.resort_id', $this->resort_id)
                                                                        ->where('employee_itineraries.employee_id', $emp_id),

                'employment_contract_date'                      =>  Employee::query()->where('resort_id', $this->resort_id)
                                                                        ->where('id', $emp_id)
                                                                        ->where('status', 'Active'),

                // VisaRenewal/EmployeeInsurance/WorkPermitMedicalRenewal are hasOne
                // relations with no ordering — Eloquent just returned whatever row
                // MySQL handed back first (often the oldest/most-recently-created,
                // not the soonest future one), and could return an already-expired
                // row when a newer future cycle existed. Constraining the eager
                // load to "future-or-today, soonest first" makes the hasOne grab
                // exactly the next upcoming occurrence.
                'employee_visa_expiry'                          =>  Employee::with(['VisaRenewal' => function ($q) {
                                                                        $q->where('end_date', '>=', now()->toDateString())
                                                                          ->orderBy('end_date', 'asc');
                                                                    }, 'VisaRenewal.VisaChild'])
                                                                    ->where('residency_type', 'expat')
                                                                    ->where('id', $emp_id)
                                                                    ->where('resort_id', $this->resort_id),

                'employee_xpat_insurance_expiry'                =>  Employee::with(['EmployeeInsurance' => function ($q) {
                                                                        $q->where('insurance_end_date', '>=', now()->toDateString())
                                                                          ->orderBy('insurance_end_date', 'asc');
                                                                    }, 'EmployeeInsurance.InsuranceChild'])
                                                                    ->where('residency_type', 'expat')
                                                                    ->where('id', $emp_id)
                                                                    ->where('resort_id', $this->resort_id),

                'work_permit_medical_expiry'                    =>  Employee::with(['WorkPermitMedicalRenewal' => function ($q) {
                                                                        $q->where('end_date', '>=', now()->toDateString())
                                                                          ->orderBy('end_date', 'asc');
                                                                    }, 'WorkPermitMedicalRenewal.WorkPermitMedicalRenewalChild'])
                                                                    ->where('residency_type', 'expat')
                                                                    ->where('id', $emp_id)
                                                                    ->where('resort_id', $this->resort_id),


                // WorkPermit is hasMany (multiple monthly-fee rows can exist at
                // once, e.g. Jul-Dec, all Status='Unpaid' until paid). Order by
                // Due_Date ascending and take the earliest Unpaid one — NOT
                // constrained to today-or-later, since an overdue-but-still-
                // unpaid due date is the most urgent one to surface, not
                // something to skip past in favor of next month's. The event
                // builder below takes only the first of these per employee
                // instead of flatMap-ing every row.
                'work_permit_expiry'                            =>  Employee::with(['WorkPermit' => function ($q) {
                                                                        $q->where('Status', 'Unpaid')
                                                                          ->orderBy('Due_Date', 'asc');
                                                                    }])
                                                                    ->where('residency_type', 'expat')
                                                                    ->where('id', $emp_id)
                                                                    ->where('resort_id', $this->resort_id)
                                                                    ->whereHas('WorkPermit', function ($q) {
                                                                        $q->where('Status', 'Unpaid');
                                                                    }),
                                                                    
                'quota_slot_expiry'                             =>   Employee::with(['QuotaSlotRenewal'])
                                                                    ->where('residency_type', 'expat')
                                                                    ->where('id', $emp_id)
                                                                    ->where('resort_id', $this->resort_id)
                                                                    ->whereHas('WorkPermit', function ($q) {
                                                                        $q->where('Status', 'Unpaid');
                                                                    }),

                'resignation_meeting'                           =>   EmployeeResignation::join('resignation_meeting_schedule as rms', 'rms.resignationId', '=', 'employee_resignation.id')
                                                                        ->where('employee_resignation.resort_id', $this->resort_id)
                                                                        ->where('employee_resignation.employee_id', $emp_id),

                'duty_roster'                                   =>  ParentAttendace::where('resort_id', $this->resort_id)
                                                                        ->where('Emp_id', $emp_id),

                'passport_expiry'                               =>  VisaEmployeeExpiryData::where('resort_id', $this->resort_id)
                                                                        ->where('DocumentName','Passport_Copy')
                                                                        ->where('employee_id', $emp_id),

                'exit_clearance_form'                           =>   EmployeeResignation::join('exit_clearance_form_assignments as ecfa', 'ecfa.emp_resignation_id', '=', 'employee_resignation.id')
                                                                        ->join('exit_clearance_form as ecf', 'ecf.id', '=', 'ecfa.form_id')
                                                                        ->where('employee_resignation.resort_id', $this->resort_id)
                                                                        ->where('employee_resignation.employee_id', $emp_id),
            ];
  
            if($request->filled('month') && $request->filled('year') && $request->filled('type') && $request->filled('filter')) {
                $month                                      =   $request->month;
                $year                                       =   $request->year;

                $queries['leaves']->where(fn ($q) => $this->overlaps($q, 'from_date', 'to_date', \Carbon\Carbon::create((int) $year, (int) $month, 1)->startOfMonth(), \Carbon\Carbon::create((int) $year, (int) $month, 1)->endOfMonth()));
              
               $queries['attendance']                       ->where(function($q) use ($month, $year) {
                    $q                                      ->whereMonth('date', $month)
                                                            ->whereYear('date',  $year);
                });

                $queries['travel']->where(fn ($q) => $this->overlaps($q, 'departure_date', 'arrival_date', \Carbon\Carbon::create((int) $year, (int) $month, 1)->startOfMonth(), \Carbon\Carbon::create((int) $year, (int) $month, 1)->endOfMonth()));

                $queries['holidays']                        ->whereMonth('PublicHolidaydate', (int)$data['month'])
                                                            ->whereYear('PublicHolidaydate', $data['year']);

                $queries['disciplinary']                    ->whereMonth('Expiry_date', (int)$data['month'])
                                                            ->whereYear('Expiry_date', $data['year']);

                $queries['learning']->where(fn ($q) => $this->overlaps($q, 'start_date', 'end_date', \Carbon\Carbon::create((int) $year, (int) $month, 1)->startOfMonth(), \Carbon\Carbon::create((int) $year, (int) $month, 1)->endOfMonth()));
                
                $queries['survey']->where(fn ($q) => $this->overlaps($q, 'Start_date', 'End_date', \Carbon\Carbon::create((int) $year, (int) $month, 1)->startOfMonth(), \Carbon\Carbon::create((int) $year, (int) $month, 1)->endOfMonth()));

                $queries['events']                          ->whereMonth('date', $month)
                                                            ->whereYear('date', $year);

                $queries['employee_probation']              ->whereMonth('probation_end_date', $month)
                                                            ->whereYear('probation_end_date', $year);

                $queries['monthly']                         ->whereMonth('date_discussion', $month)
                                                            ->whereYear('date_discussion', $year);
                                                            
                $queries['incidents_invest_meetings']       ->whereMonth('meeting_date', $month)
                                                            ->whereYear('meeting_date', $year);
                                                            
                $queries['staff_airport_pick_up']           ->whereMonth('arrival_date', $month)
                                                            ->whereYear('arrival_date', $year);

                $queries['staff_medical_check_up']          ->whereMonth('medical_date', $month)
                                                            ->whereYear('medical_date', $year);

                $queries['clinic_appointment']              ->whereMonth('date', $month)
                                                            ->whereYear('date', $year);

                $queries['employee_resignation']            ->whereMonth('last_working_day', $month)
                                                            ->whereYear('last_working_day', $year);

                $queries['loan_salary_track']               ->whereMonth('prs.repayment_date', $month)
                                                            ->whereYear('prs.repayment_date', $year);

                $queries['itinerary_meeting']               ->whereMonth('eim.meeting_date', $month)
                                                            ->whereYear('eim.meeting_date', $year);

                $queries['employment_contract_date']        ->whereMonth('contract_end_date', $month)
                                                            ->whereYear('contract_end_date', $year);

                $queries['employee_visa_expiry']                ->whereHas('VisaRenewal', function ($q) use ($month, $year) {
                $q                                              ->whereMonth('end_date', $month)
                                                                ->whereYear('end_date', $year);
                });

                $queries['employee_xpat_insurance_expiry']      ->whereHas('EmployeeInsurance', function ($q) use ($month, $year) {
                $q                                              ->whereMonth('insurance_end_date', $month)
                                                                ->whereYear('insurance_end_date', $year);
                });

                $queries['work_permit_medical_expiry']          ->whereHas('WorkPermitMedicalRenewal', function ($q) use ($month, $year) {
                $q                                              ->whereMonth('end_date', $month)
                                                                ->whereYear('end_date', $year);
                });

                $queries['work_permit_expiry']                  ->whereHas('WorkPermit', function ($q) use ($month, $year) {
                $q                                              ->whereMonth('Due_Date', $month)
                                                                ->whereYear('Due_Date', $year);
                });

                $queries['quota_slot_expiry']                   ->whereHas('QuotaSlotRenewal', function ($q) use ($month, $year) {
                $q                                              ->whereMonth('Due_Date', $month)
                                                                ->whereYear('Due_Date', $year);
                });

                $queries['housekeeping_schedule']               ->whereMonth('chs.date', $month)
                                                                ->whereYear('chs.date', $year);

                $queries['resignation_meeting']                 ->whereMonth('rms.meeting_date', $month)
                                                                ->whereYear('rms.meeting_date', $year);

                $queries['duty_roster']                         ->whereMonth('date', $month)
                                                                ->whereYear('date', $year);

                $queries['passport_expiry']                     ->whereRaw("
                                                                    MONTH(STR_TO_DATE(
                                                                        JSON_UNQUOTE(JSON_EXTRACT(Ai_extracted_data, '$.extracted_fields.\"Date of Expiry\"')),
                                                                        '%d%b%Y'
                                                                    )) = ?
                                                                    AND
                                                                    YEAR(STR_TO_DATE(
                                                                        JSON_UNQUOTE(JSON_EXTRACT(Ai_extracted_data, '$.extracted_fields.\"Date of Expiry\"')),
                                                                        '%d%b%Y'
                                                                    )) = ?
                                                            ", [$month, $year]);
                                                            
                $queries['exit_clearance_form']                 ->whereMonth('ecfa.deadline_date', $month)
                                                                ->whereYear('ecfa.deadline_date', $year);

            } elseif ($request->filled('month') && $request->filled('year')) {
                $month                                      =   $request->month;
                $year                                       =   $request->year;

                $queries['leaves']->where(fn ($q) => $this->overlaps($q, 'from_date', 'to_date', \Carbon\Carbon::create((int) $year, (int) $month, 1)->startOfMonth(), \Carbon\Carbon::create((int) $year, (int) $month, 1)->endOfMonth()));
              
                $queries['attendance']                       ->where(function($q) use ($month, $year) {
                    $q                                      ->whereMonth('date', $month)
                                                            ->whereYear('date',  $year);
                });

                $queries['travel']->where(fn ($q) => $this->overlaps($q, 'departure_date', 'arrival_date', \Carbon\Carbon::create((int) $year, (int) $month, 1)->startOfMonth(), \Carbon\Carbon::create((int) $year, (int) $month, 1)->endOfMonth()));

                $queries['holidays']                        ->whereMonth('PublicHolidaydate', $month)
                                                            ->whereYear('PublicHolidaydate', $year);

                $queries['disciplinary']                    ->whereMonth('Expiry_date', $month)
                                                            ->whereYear('Expiry_date', $year);

                $queries['learning']->where(fn ($q) => $this->overlaps($q, 'start_date', 'end_date', \Carbon\Carbon::create((int) $year, (int) $month, 1)->startOfMonth(), \Carbon\Carbon::create((int) $year, (int) $month, 1)->endOfMonth()));
                
                $queries['survey']->where(fn ($q) => $this->overlaps($q, 'Start_date', 'End_date', \Carbon\Carbon::create((int) $year, (int) $month, 1)->startOfMonth(), \Carbon\Carbon::create((int) $year, (int) $month, 1)->endOfMonth()));

                $queries['events']                          ->whereMonth('date', $month)
                                                            ->whereYear('date', $year);

                $queries['employee_probation']              ->whereMonth('probation_end_date', $month)
                                                            ->whereYear('probation_end_date', $year);

                $queries['monthly']                         ->whereMonth('date_discussion', $month)
                                                            ->whereYear('date_discussion', $year);

                $queries['incidents_invest_meetings']       ->whereMonth('meeting_date', $month)
                                                            ->whereYear('meeting_date', $year);

                $queries['staff_airport_pick_up']           ->whereMonth('arrival_date', $month)
                                                            ->whereYear('arrival_date', $year);

                $queries['staff_medical_check_up']          ->whereMonth('medical_date', $month)
                                                            ->whereYear('medical_date', $year);

                $queries['clinic_appointment']              ->whereMonth('date', $month)
                                                            ->whereYear('date', $year);

                $queries['employee_resignation']            ->whereMonth('last_working_day', $month)
                                                            ->whereYear('last_working_day', $year);

                $queries['loan_salary_track']               ->whereMonth('prs.repayment_date', $month)
                                                            ->whereYear('prs.repayment_date', $year);

                $queries['itinerary_meeting']               ->whereMonth('eim.meeting_date', $month)
                                                            ->whereYear('eim.meeting_date', $year);

                $queries['employment_contract_date']        ->whereMonth('contract_end_date', $month)
                                                            ->whereYear('contract_end_date', $year);
                                                        
                $queries['employee_visa_expiry']            ->whereHas('VisaRenewal', function ($q) use ($month, $year) {
                $q                                          ->whereMonth('end_date', $month)
                                                            ->whereYear('end_date', $year);
                });

                $queries['employee_xpat_insurance_expiry']  ->whereHas('EmployeeInsurance', function ($q) use ($month, $year) {
                $q                                          ->whereMonth('insurance_end_date', $month)
                                                            ->whereYear('insurance_end_date', $year);
                });

                $queries['work_permit_medical_expiry']      ->whereHas('WorkPermitMedicalRenewal', function ($q) use ($month, $year) {
                $q                                          ->whereMonth('end_date', $month)
                                                            ->whereYear('end_date', $year);
                });

                $queries['work_permit_expiry']              ->whereHas('WorkPermit', function ($q) use ($month, $year) {
                $q                                          ->whereMonth('Due_Date', $month)
                                                            ->whereYear('Due_Date', $year);
                });

                $queries['quota_slot_expiry']               ->whereHas('QuotaSlotRenewal', function ($q) use ($month, $year) {
                $q                                          ->whereMonth('Due_Date', $month)
                                                            ->whereYear('Due_Date', $year);
                });

                $queries['housekeeping_schedule']           ->whereMonth('chs.date', $month)
                                                            ->whereYear('chs.date', $year);

                $queries['resignation_meeting']             ->whereMonth('rms.meeting_date', $month)
                                                            ->whereYear('rms.meeting_date', $year);

                $queries['duty_roster']                     ->whereMonth('date', $month)
                                                            ->whereYear('date', $year);

                $queries['passport_expiry']                  ->whereRaw("
                                                                MONTH(STR_TO_DATE(
                                                                    JSON_UNQUOTE(JSON_EXTRACT(Ai_extracted_data, '$.extracted_fields.\"Date of Expiry\"')),
                                                                    '%d%b%Y'
                                                                )) = ?
                                                                    AND
                                                                    YEAR(STR_TO_DATE(
                                                                        JSON_UNQUOTE(JSON_EXTRACT(Ai_extracted_data, '$.extracted_fields.\"Date of Expiry\"')),
                                                                        '%d%b%Y'
                                                                    )) = ?
                                                            ", [$month,$year]);

                $queries['exit_clearance_form']                 ->whereMonth('ecfa.deadline_date', $month)
                                                                ->whereYear('ecfa.deadline_date', $year);

            } else if($request->filled('filter')) {

                [$start, $end]                              = $this->getDateRange($data['filter']);

                $queries['leaves']->where(fn ($q) => $this->overlaps($q, 'from_date', 'to_date', $start, $end));
                $queries['attendance']                      ->whereBetween('date', [$start, $end]);

                $queries['travel']->where(fn ($q) => $this->overlaps($q, 'departure_date', 'arrival_date', $start, $end));

                $queries['holidays']                        ->whereBetween('PublicHolidaydate', [$start, $end]);
                $queries['disciplinary']                    ->whereBetween('Expiry_date',    [$start, $end]);

                $queries['learning']->where(fn ($q) => $this->overlaps($q, 'start_date', 'end_date', $start, $end));

                $queries['survey']->where(fn ($q) => $this->overlaps($q, 'start_date', 'end_date', $start, $end));

                $queries['events']                              ->whereBetween('date',          [$start, $end]);
                $queries['employee_probation']                  ->whereBetween('probation_end_date', [$start, $end]);
                $queries['monthly']                             ->whereBetween('date_discussion',   [$start, $end]);
                $queries['incidents_invest_meetings']           ->whereBetween('meeting_date',  [$start, $end]);
                $queries['staff_airport_pick_up']               ->whereBetween('arrival_date',  [$start, $end]);
                $queries['staff_medical_check_up']              ->whereBetween('medical_date',  [$start, $end]);
                $queries['clinic_appointment']                  ->whereBetween('date',          [$start, $end]);
                $queries['employee_resignation']                ->whereBetween('last_working_day', [$start, $end]);
                $queries['loan_salary_track']                   ->whereBetween('prs.repayment_date', [$start, $end]);
                $queries['itinerary_meeting']                   ->whereBetween('eim.meeting_date', [$start, $end]);
                $queries['employment_contract_date']            ->whereBetween('contract_end_date', [$start, $end]);
                $queries['employee_visa_expiry']                ->whereHas('VisaRenewal', function ($q) use ($start, $end) {
                    $q                                          ->whereBetween('end_date', [$start, $end]);
                });
                $queries['employee_xpat_insurance_expiry']      ->whereHas('EmployeeInsurance', function ($q) use ($start, $end) {
                $q                                              ->whereBetween('insurance_end_date', [$start, $end]);
                });

                $queries['work_permit_medical_expiry']          ->whereHas('WorkPermitMedicalRenewal', function ($q) use ($start, $end) {
                $q                                              ->whereBetween('end_date', [$start, $end]);
                });

                $queries['work_permit_expiry']                  ->whereHas('WorkPermit', function ($q) use ($start, $end) {
                $q                                              ->whereBetween('Due_Date', [$start, $end]);
                });

                $queries['quota_slot_expiry']                   ->whereHas('QuotaSlotRenewal', function ($q) use ($start, $end) {
                $q                                              ->whereBetween('Due_Date', [$start, $end]);
                });

                $queries['housekeeping_schedule']               ->where(function($q) use ($start, $end) {
                    $q                                          ->whereBetween('chs.date',    [$start, $end])
                                                                ->orWhereBetween('chs.date',    [$start, $end]);
                });

                $queries['resignation_meeting']                 ->where(function($q) use ($start, $end) {
                    $q                                          ->whereBetween('rms.meeting_date',    [$start, $end])
                                                                ->orWhereBetween('rms.meeting_date',    [$start, $end]);
                });

                $queries['duty_roster']                         ->where(function($q) use ($start, $end) {
                    $q                                          ->whereBetween('date',    [$start, $end])
                                                                ->orWhereBetween('date',    [$start, $end]);
                });
               
                // For special cases like JSON fields:
                $queries['passport_expiry']                     ->whereRaw("
                                                                    STR_TO_DATE(
                                                                        JSON_UNQUOTE(JSON_EXTRACT(Ai_extracted_data, '$.extracted_fields.\"Date of Expiry\"')),
                                                                        '%d%b%Y'
                                                                    ) BETWEEN ? AND ?", 
                                                                    [$start->format('Y-m-d'), $end->format('Y-m-d')]
                                                                );

                $queries['exit_clearance_form']                 ->where(function($q) use ($start, $end) {
                    $q                                          ->whereBetween('ecfa.deadline_date',    [$start, $end])
                                                                ->orWhereBetween('ecfa.deadline_date',    [$start, $end]);
                });
            }
    
                $leaves                                     =   $queries['leaves']->get();
                $holidays                                   =   $queries['holidays']->get();
                $attendance                                 =   $queries['attendance']->get();
                $travel                                     =   $queries['travel']->get();
                $disciplinary                               =   $queries['disciplinary']->get();
                $monthly                                    =   $queries['monthly']->get();
                $learning                                   =   $queries['learning']->get();
                $survey                                     =   $queries['survey']->get();
                $events                                     =   $queries['events']->get();
                $employee_probation                         =   $queries['employee_probation']->get();
                $incidents_invest_meetings                  =   $queries['incidents_invest_meetings']->get();
                $staff_airport_pick_up                      =   $queries['staff_airport_pick_up']->get();
                $staff_medical_check_up                     =   $queries['staff_medical_check_up']->get();
                $clinic_appointment                         =   $queries['clinic_appointment']->get();
                $employee_resignation                       =   $queries['employee_resignation']->get();
                $loan_salary_track                          =   $queries['loan_salary_track']->get();
                $itinerary_meeting                          =   $queries['itinerary_meeting']->get();
                $employment_contract_date                   =   $queries['employment_contract_date']->get();
                $employee_visa_expiry                       =   $queries['employee_visa_expiry']->get();
                $employee_xpat_insurance_expiry             =   $queries['employee_xpat_insurance_expiry']->get();
                $work_permit_medical_expiry                 =   $queries['work_permit_medical_expiry']->get();
                $work_permit_expiry                         =   $queries['work_permit_expiry']->get();
                $quota_slot_expiry                          =   $queries['quota_slot_expiry']->get();
                $housekeeping_schedule                      =   $queries['housekeeping_schedule']->get();
                $resignation_meeting                        =   $queries['resignation_meeting']->get();
                $duty_roster                                =   $queries['duty_roster']->get();
                $passport_expiry                            =   $queries['passport_expiry']->get();
                $exit_clearance_form                        =   $queries['exit_clearance_form']->get();

            $merged = collect([

            ...$leaves->map(fn($item)                           => $this->employeeMapdata('My Event','Leave Departure','', $item->from_date, '', '')),
            ...$leaves->map(fn($item)                           => $this->employeeMapdata('My Event','Leave Arrival','', $item->to_date, '', '')),
            ...$holidays->map(fn($item)                         => $this->employeeMapdata('Public Holiday',$item->title,'', $item->date, '', '')),
            ...$attendance->map(fn($item)                       => $this->employeeMapdata('My Event','Day Off','', $item->date, '', '', '')),
            ...$travel->map(function($item) {
                 if($item->departure_date && $item->departure_time) {
                    return $this->employeeMapdata('My Event','Island Pass Departure','', $item->departure_date, $item->departure_time, '');
                 }
                })->filter(),
            ...$travel->map(function($item) {
                if($item->arrival_date && $item->arrival_time) {
                    return $this->employeeMapdata('My Event','Island Pass Arrival','', $item->arrival_date, '', $item->arrival_time);
                }
            })->filter(),
            ...$events->map(fn($item)                           => $this->employeeMapdata('Organization Event',$item->title, $item->location, $item->date, $item->time, '', $item->id, $item->description, $item->category)),
            ...$disciplinary->map(fn($item)                     => $this->employeeMapdata('My Event','Disciplinary Expiry', '', $item->Expiry_date, '', '')),
            ...$learning->map(fn($item)                         => $this->employeeMapdata('My Event',$item->name, '', $item->end_date, '', '')),
            ...$survey->map(fn($item)                           => $this->employeeMapdata('My Event',$item->Surevey_title, '', $item->End_date, '', '')),
            ...$employee_probation->map(fn($item)               => $this->employeeMapdata('My Event','Probation expiry', '', $item->probation_end_date, '', '')),
            ...$monthly->map(function($item) {
                $rankConfig                                     =   config('settings.Position_Rank');
                $date                                           =   \Carbon\Carbon::parse($item->date_discussion);
                $admin                                          =   ResortAdmin::find($item->created_by);
                $rank                                           =   $admin  ? ($rankConfig[$admin->rank] ?? '')."{$admin->first_name}" : 'Staff';
                return $this->employeeMapdata('My Event',"Meeting with {$rank}",'', $item->date_discussion,$item->start_time,$item->end_time);
            }),
            ...$incidents_invest_meetings->map(fn($item)        => $this->employeeMapdata('My Event','Incident Investigation Meeting', '', $item->meeting_date, '', '')),
            ...$staff_airport_pick_up->map(fn($item)            => $this->employeeMapdata('My Event','Airport Pick Up', '', $item->arrival_date, '', '')),
            ...$staff_medical_check_up->map(fn($item)           => $this->employeeMapdata('My Event','Medical Check Up', $item->medical_center_name, $item->medical_date, '', '')),
            ...$clinic_appointment->map(fn($item)               => $this->employeeMapdata('My Event','Clinic Appointment','', $item->date, '', '')),
            ...$employee_resignation->map(fn($item)             => $this->employeeMapdata('My Event','Resignation','', $item->last_working_day, '', '')),
            ...$loan_salary_track->map(fn($item)                => $this->employeeMapdata('My Event','Loan & Salary Deduction','', $item->repayment_date, '', '')),
            ...$itinerary_meeting->flatMap(function($item) {
                $participantIds                                 =   array_filter(explode(',', $item->meeting_participant_ids));
                    return collect($participantIds)->map(function($id) use ($item) {

                        $empNames                               =   $this->employeeDetails($id);
                         if ($empNames) {
                        return $this->employeeMapdata('My Event',"Itinerary Meeting With {$empNames->first_name} {$empNames->last_name}",'',$item->meeting_date,'','');
                         }
                    });
            }),
            ...$employment_contract_date->map(fn($item)                => $this->employeeMapdata('My Event','Employment contract Expiry','', $item->contract_end_date, '', '')),
            ...$employee_visa_expiry->filter(fn($emp) => $emp->VisaRenewal)->map(fn($emp)              => $this->employeeMapdata('My Event','Visa Expiry','', $emp->VisaRenewal->end_date,'','')),
            ...$employee_xpat_insurance_expiry->filter(fn($emp) => $emp->EmployeeInsurance)->map(fn($emp)    => $this->employeeMapdata('My Event','Xpat Insurance expiry date','',$emp->EmployeeInsurance->insurance_end_date,'','')),
            ...$work_permit_medical_expiry->filter(fn($emp) => $emp->WorkPermitMedicalRenewal)->map(fn($emp)        => $this->employeeMapdata('My Event','Work Permit Medical expiry date ','',$emp->WorkPermitMedicalRenewal->end_date,'','')),
            ...$work_permit_expiry->map(function ($emp) {
                    // WorkPermit query above is already constrained to
                    // future-or-today rows ordered soonest-first — take
                    // only that one, not every remaining monthly-fee row.
                    $permit = $emp->WorkPermit->first();
                    if (!$permit) return null;
                    return $this->employeeMapdata('My Event','Work Permit expiry date','',$permit->Due_Date,'','');
                })->filter(),

            ...$quota_slot_expiry->flatMap(function ($emp) {
                    return collect($emp->QuotaSlotRenewal)->map(function ($slot) use ($emp) {
                        return $this->employeeMapdata('My Event','Quota Slot expiry date','',$slot->Due_Date,'','');
                    });
                }),

            ...$housekeeping_schedule->map(fn($item)                => $this->employeeMapdata('My Event','Housekeeping Schedule','', $item->date, '', '')),
            ...$resignation_meeting->map(fn($item)                  => $this->employeeMapdata('My Event','Resignation '.$item->title,'', $item->meeting_date, '', '')),
            ...$duty_roster->map(fn($item)                          => $this->employeeMapdata('My Event','Duty Roster','',$item->date, '', '')),
            
            ...$passport_expiry->map(function($item) {
                    // Extract the date from JSON
                    $expiryRaw                                      =   json_decode($item->Ai_extracted_data, true)['extracted_fields']['Date of Expiry'] ?? null;
                    $expiryDate                                     =   $expiryRaw ? \Carbon\Carbon::createFromFormat('dMY', str_replace(' ', '', $expiryRaw))->format('Y-m-d') : null;
                    return $this->employeeMapdata('My Event', 'Passport Expiry', '', $expiryDate, '', '');
                }),

            ...$exit_clearance_form->map(fn($item)                  =>  $this->employeeMapdata('My Event',$item->form_name.' Form','',$item->deadline_date, '', '')),
         ])->sortBy('date')->values();

            if (!empty($data['type'])) {
                $typeFilter     =   strtolower($data['type']);
                 $merged        =   $merged->filter(function ($item) use ($typeFilter) {
                                        return is_array($item)
                                            && isset($item['type'])
                                            && strtolower($item['type']) === $typeFilter;
                                        })
                                        ->values();
            }

            if ($merged->isEmpty()) {
                // L2: an empty calendar is not a failure.
                return response()->json(['success' => true,'message' =>  'No events found','employee_calendar_data' => []], 200);
            }
            
            return response()->json([
                'success'                                   =>  true,
                'message'                                   =>  'Events fetched successfully',
                'employee_calendar_data'                    =>  $merged,
            ], 200);
            
        } catch(\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }

    }

    public function managerDashboard(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'year'                                          =>  'date_format:Y', 
            'month'                                         =>  'date_format:m',   
            'filter'                                        =>  'in:weekly,monthly,yearly',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        // Module 15 C1/H1 (rule 1): the HR department (any rank) and the GM see the whole organization;
        // other EXCOM/HOD/MGR (and Engineering head) see only their own department's people; everyone else is refused.
        $me                                                 =   $this->user->GetEmployee;
        $isHR                                               =   $me && (Common::isHRDepartment($me->Dept_id, $this->resort_id) || Common::isHR($me));
        $isGM                                               =   $me && (int) $me->rank === 8;
        $isHOD                                              =   !$isHR && !$isGM && $me && in_array((int) $me->rank, [1, 2, 4, 11], true);
        if (!$isHR && !$isGM && !$isHOD) {
            return response()->json(['success' => false, 'message' => 'You do not have access to the manager calendar.'], 403);
        }
        if ($isHOD) {
            // Own department's people, not only direct reports.
            $this->underEmp_id = Employee::where('resort_id', $this->resort_id)->where('Dept_id', $me->Dept_id)->pluck('id')->all();
        }

        try{
            $data                                           =   $validator->validated();
            
             $queries = [
                'leaves'                                        =>  EmployeeLeave::query()->where('resort_id', $this->resort_id)->where('status', 'Approved'),

                'holidays'                                      =>  ResortHoliday::select('id', 'PublicHolidaydate as date', 'PublicHolidayName as title')->where('resort_id', $this->resort_id),

                'attendance'                                    =>  ParentAttendace::join('employees as e', 'e.id', '=', 'parent_attendaces.Emp_id')
                                                                    ->where('parent_attendaces.resort_id', $this->resort_id)
                                                                    ->where('parent_attendaces.status', 'DayOff')
                                                                    ->where('e.status', 'Active'),

                'travel'                                        =>  EmployeeTravelPass::query()->where('resort_id', $this->resort_id)->where('status', 'Approved'),

                'monthly'                                       =>  MonthlyCheckingModel::query()->where('resort_id', $this->resort_id)->where('status', 'Confirm'),

                'disciplinary'                                  =>  disciplinarySubmit::query()->where('resort_id', $this->resort_id),
                
                'survey'                                        =>  ParentSurvey::join('survey_employees as se', 'se.Parent_survey_id', '=', 'parent_surveys.id')
                                                                        ->where('parent_surveys.resort_id', $this->resort_id)
                                                                        ->where('parent_surveys.Status', 'OnGoing'),

                'housekeeping'                                  =>  HousekeepingSchedules::where('resort_id', $this->resort_id)
                                                                    ->where('status', 'In-Progress'),

                'learning'                                      =>  LearningProgram::join("training_schedules as ts", "ts.training_id", "=", 'learning_programs.id')
                                                                        ->join('training_participants as tp', 'tp.training_schedule_id', '=', 'ts.id')
                                                                        ->where('ts.resort_id', $this->resort_id)
                                                                        ->where('ts.status', 'Ongoing'),

                'events'                                        =>  Events::join('child_events as ce', 'ce.event_id', '=', 'events.id')
                                                                        ->join('employees as e', 'e.id', '=', 'ce.employee_id')
                                                                        ->where('e.status', 'Active')
                                                                        ->where('events.status', '=', 'accept')
                                                                        ->where('events.resort_id', $this->resort_id),
                
                'employee_probation'                            =>  Employee::query()->where('resort_id', $this->resort_id)
                                                                        ->where('employment_type','Probationary')
                                                                        ->where('probation_status','Active')
                                                                        ->where('status', 'Active'),
                                                                        
                'employee_dob'                                  =>  Employee::query()->where('resort_id', $this->resort_id)
                                                                        ->where('status', 'Active'),

                'incidents_resolution_date'                     =>  Incidents::join('incidents_investigation as inc', 'inc.incident_id', '=', 'incidents.id')
                                                                        ->where('incidents.resort_id', $this->resort_id),  
                                                                    
                'incidents_invest_meetings'                     =>  Incidents::join('incidents_investigation_meetings as inm', 'inm.incident_id', '=', 'incidents.id')
                                                                        ->where('incidents.resort_id', $this->resort_id),

                'employee_resignation'                          =>   EmployeeResignation::where('resort_id', $this->resort_id)
                                                                       ->where('status', 'Approved'),

                'resignation_meeting'                           =>   EmployeeResignation::join('resignation_meeting_schedule as rms', 'rms.resignationId', '=', 'employee_resignation.id')
                                                                        ->where('employee_resignation.resort_id', $this->resort_id),

                'employee_itineraries'                          =>   EmployeeItineraries::join('resort_transportations as rt', 'rt.id', '=', 'employee_itineraries.resort_transportation_id')
                                                                        ->where('employee_itineraries.resort_id', $this->resort_id),

                'itinerary_meeting'                             =>   EmployeeItineraries::join('employee_itineraries_meeting as eim', 'eim.employee_itinerary_id', '=', 'employee_itineraries.id')
                                                                        ->where('employee_itineraries.resort_id', $this->resort_id),

                'promotion_date'                                =>   EmployeePromotion::where('resort_id', $this->resort_id)
                                                                       ->where('status', 'Approved'),

                'salary_increment'                              =>   PeopleSalaryIncrement::where('resort_id', $this->resort_id)
                                                                       ->where('status', 'Approved'),
                
                'employment_contract_date'                      =>  Employee::where('resort_id', $this->resort_id)
                                                                        ->where('status', 'Active'),

                'performance_cycle_expiry'                      =>  PerformanceCycle::where('resort_id', $this->resort_id),

                'performance_cycle_review_manager_expiry'       =>  PerformanceCycle::where('resort_id', $this->resort_id),

                'performance_cycle_review_self_expiry'          =>  PerformanceCycle::where('resort_id', $this->resort_id),

                'performance_meeting_expiry'                    =>  PeformanceMeeting::where('resort_id', $this->resort_id),

                'request_kept_on_hold'                          =>  PayrollAdvance::where('resort_id', $this->resort_id)->where('status','Approved'),

                // W2-F: only cases this employee may see (HR / GM escalated / their committee), and never the
                // complainant of a confidential or anonymous grievance (the event carries the employee's details).
                'grievance_resolution_date'                     =>  Common::scopeGrievancesForViewer(GrivanceSubmissionModel::join('grivance_investigation_models as gim', 'gim.Grievance_s_id', '=', 'grivance_submission_models.id')
                                                                    ->where('gim.resort_id', $this->resort_id)
                                                                    ->where(fn ($w) => $w->whereNull('grivance_submission_models.Grivance_Submission_Type')
                                                                        ->orWhereNotIn('grivance_submission_models.Grivance_Submission_Type', ['Yes', 'No'])), $this->user->GetEmployee),

                'payroll_processing'                            =>  Payroll::where('resort_id', $this->resort_id)->where('status','draft'),

                'upcoming_interviews'                           =>  Vacancies::join('applicant_form_data as afd', 'afd.Parent_v_id', '=', 'vacancies.id')
                                                                        ->join('applicant_inter_view_details as aivd', 'aivd.Applicant_id', '=', 'afd.id')
                                                                        ->where('vacancies.resort_id', $this->resort_id)
                                                                        ->where('aivd.InterViewDate', '>', now()->format('Y-m-d'))
                                                                        ->where('aivd.status', 'Slot Booked'),

                'employee_visa_expiry'                          =>  Employee::with(['VisaRenewal' => function ($q) {
                                                                        $q->where('end_date', '>=', now()->toDateString())
                                                                          ->orderBy('end_date', 'asc');
                                                                    }, 'VisaRenewal.VisaChild'])
                                                                        ->where('residency_type', 'expat')
                                                                        ->where('resort_id', $this->resort_id),

                'employee_xpat_insurance_expiry'                =>  Employee::with(['EmployeeInsurance' => function ($q) {
                                                                        $q->where('insurance_end_date', '>=', now()->toDateString())
                                                                          ->orderBy('insurance_end_date', 'asc');
                                                                    }, 'EmployeeInsurance.InsuranceChild'])
                                                                        ->where('residency_type', 'expat')
                                                                        ->where('resort_id', $this->resort_id),

                'work_permit_medical_expiry'                    =>  Employee::with(['WorkPermitMedicalRenewal' => function ($q) {
                                                                        $q->where('end_date', '>=', now()->toDateString())
                                                                          ->orderBy('end_date', 'asc');
                                                                    }, 'WorkPermitMedicalRenewal.WorkPermitMedicalRenewalChild'])
                                                                        ->where('residency_type', 'expat')
                                                                        ->where('resort_id', $this->resort_id),


                'work_permit_expiry'                            =>  Employee::with(['WorkPermit' => function ($q) {
                                                                        $q->where('Status', 'Unpaid')
                                                                          ->orderBy('Due_Date', 'asc');
                                                                    }])
                                                                        ->where('residency_type', 'expat')
                                                                        ->where('resort_id', $this->resort_id)
                                                                        ->whereHas('WorkPermit', function ($q) {
                                                                            $q->where('Status', 'Unpaid');
                                                                        }),
                                                                    
                'quota_slot_expiry'                             =>  Employee::with(['QuotaSlotRenewal'])
                                                                        ->where('residency_type', 'expat')
                                                                        ->where('resort_id', $this->resort_id)
                                                                        ->whereHas('WorkPermit', function ($q) {
                                                                            $q->where('Status', 'Unpaid');
                                                                        }),

                'passport_expiry'                               =>  VisaEmployeeExpiryData::where('resort_id', $this->resort_id)
                                                                        ->where('DocumentName','Passport_Copy'),

                'exit_clearance_form'                           =>  EmployeeResignation::join('exit_clearance_form_assignments as ecfa', 'ecfa.emp_resignation_id', '=', 'employee_resignation.id')
                                                                        ->join('exit_clearance_form as ecf', 'ecf.id', '=', 'ecfa.form_id')
                                                                        ->where('employee_resignation.resort_id', $this->resort_id),

                'employee_transfer'                             =>  EmployeeTransfer::where('resort_id', $this->resort_id),

                 'interview_link_expiry'                        =>  Vacancies::join('t_anotification_parents as tap', 'tap.V_id', '=', 'vacancies.id')
                                                                        ->join('t_anotification_children as tac', 'tac.Parent_ta_id', '=', 'tap.id')
                                                                        ->join('application_links as al', fn ($j) => $j->on('al.ta_child_id', '=', 'tac.id')->on('al.Resort_id', '=', 'vacancies.Resort_id')) /* R11-L5 */
                                                                        ->where('vacancies.resort_id', $this->resort_id)
                                                                        ->where('al.link_Expiry_date', '>', now()->format('Y-m-d'))
            ];

            if($isHR) {
                $queries['resignation_meeting']                 ->where('rms.meeting_with', 'HR');
            }

            if ($isHOD) {
                $queries['leaves']                              ->whereIn('emp_id', $this->underEmp_id);
                $queries['attendance']                          ->whereIn('parent_attendaces.Emp_id', $this->underEmp_id);
                $queries['travel']                              ->whereIn('employee_id', $this->underEmp_id);
                $queries['monthly']                             ->whereIn('emp_id', $this->underEmp_id);
                $queries['disciplinary']                        ->whereIn('Employee_id', $this->underEmp_id);
                $queries['survey']                              ->whereIn('se.Emp_id', $this->underEmp_id);
                $queries['learning']                            ->whereIn('tp.employee_id', $this->underEmp_id);
                $queries['events']                              ->whereIn('ce.employee_id', $this->underEmp_id);
                $queries['employee_probation']                  ->whereIn('id', $this->underEmp_id);
                $queries['employee_dob']                        ->whereIn('id', $this->underEmp_id);
                $queries['incidents_resolution_date']           ->whereIn('incidents.reporter_id', $this->underEmp_id);
                $queries['incidents_invest_meetings']           ->whereIn('incidents.reporter_id', $this->underEmp_id);
                $queries['employee_resignation']                ->whereIn('employee_id', $this->underEmp_id);
                $queries['resignation_meeting']                 ->where('rms.meeting_with', 'HOD');
                $queries['request_kept_on_hold']                ->whereIn('employee_id', $this->underEmp_id);
                $queries['employee_visa_expiry']                ->whereIn('id', $this->underEmp_id);
                $queries['employee_xpat_insurance_expiry']      ->whereIn('id', $this->underEmp_id);
                $queries['work_permit_medical_expiry']          ->whereIn('id', $this->underEmp_id);
                $queries['work_permit_expiry']                  ->whereIn('id', $this->underEmp_id);
                $queries['quota_slot_expiry']                   ->whereIn('id', $this->underEmp_id);
                $queries['passport_expiry']                     ->whereIn('employee_id', $this->underEmp_id);
                $queries['employee_transfer']                   ->whereIn('employee_id', $this->underEmp_id);
                $queries['upcoming_interviews']                 ->where('vacancies.department', $this->user->GetEmployee->Dept_id);
                // C1: these were left organization-wide for heads.
                $queries['employment_contract_date']            ->whereIn('id', $this->underEmp_id);
                $queries['employee_itineraries']                ->whereIn('employee_itineraries.employee_id', $this->underEmp_id);
                $queries['itinerary_meeting']                   ->whereIn('employee_itineraries.employee_id', $this->underEmp_id);
                $queries['exit_clearance_form']                 ->whereIn('employee_resignation.employee_id', $this->underEmp_id);
                $queries['resignation_meeting']                 ->whereIn('employee_resignation.employee_id', $this->underEmp_id);
                $queries['payroll_processing']                  ->whereRaw('1 = 0');
                $queries['promotion_date']                      ->whereIn('employee_id', $this->underEmp_id);
                $queries['salary_increment']                    ->whereIn('employee_id', $this->underEmp_id);
            }

            if ($request->filled('filter')) {
                [$start, $end]                                  =   $this->getDateRange($data['filter']);

                $queries['leaves']->where(fn ($q) => $this->overlaps($q, 'from_date', 'to_date', $start, $end));

                $queries['attendance']                          ->whereBetween('parent_attendaces.date', [$start, $end]);
                $queries['holidays']                            ->whereBetween('PublicHolidaydate',[$start, $end]);
              
                $queries['travel']->where(fn ($q) => $this->overlaps($q, 'departure_date', 'arrival_date', $start, $end));
                
                $queries['monthly']                             ->whereBetween('date_discussion', [$start, $end]);
                $queries['disciplinary']                        ->whereBetween('Expiry_date', [$start, $end]);
                
                $queries['survey']->where(fn ($q) => $this->overlaps($q, 'parent_surveys.Start_date', 'parent_surveys.End_date', $start, $end));

                $queries['learning']->where(fn ($q) => $this->overlaps($q, 'ts.start_date', 'ts.end_date', $start, $end));

                $queries['housekeeping']                       ->whereBetween('date',[$start, $end]);

                $queries['events']                             ->whereBetween('events.date', [$start, $end]);
                $queries['employee_probation']                 ->whereBetween('probation_end_date', [$start, $end]);
                $queries['incidents_resolution_date']          ->whereBetween('expected_resolution_date', [$start, $end]);
                $queries['incidents_invest_meetings']          ->whereBetween('meeting_date', [$start, $end]);

                $queries['employee_resignation']               ->whereBetween('last_working_day', [$start, $end]);

                $start_md                                       =   $start->format('m-d');
                $end_md                                         =   $end->format('m-d');

                if ($start_md <= $end_md) {
                    $queries['employee_dob']                   ->whereRaw("DATE_FORMAT(dob, '%m-%d') BETWEEN ? AND ?", [$start_md, $end_md]);
                } else {
                    $queries['employee_dob']->where(function ($q) use ($start_md, $end_md) {
                        $q                                      ->whereRaw("DATE_FORMAT(dob, '%m-%d') >= ?", [$start_md])
                                                                ->orWhereRaw("DATE_FORMAT(dob, '%m-%d') <= ?", [$end_md]);
                    });
                }

                $queries['resignation_meeting']                ->whereBetween('rms.meeting_date', [$start, $end]);
                $queries['employee_itineraries']               ->whereBetween('employee_itineraries.arrival_date', [$start, $end]);
                $queries['itinerary_meeting']                  ->whereBetween('eim.meeting_date', [$start, $end]);
                $queries['promotion_date']                     ->whereBetween('effective_date', [$start, $end]);
                $queries['salary_increment']                   ->whereBetween('effective_date', [$start, $end]);
                $queries['employment_contract_date']           ->whereBetween('contract_end_date', [$start, $end]);
                $queries['performance_cycle_expiry']           ->whereBetween('End_Date', [$start, $end]);
                $queries['performance_cycle_review_manager_expiry'] ->whereBetween('Manager_Activity_End_Date', [$start, $end]);
                $queries['performance_cycle_review_self_expiry'] ->whereBetween('Self_Activity_End_Date', [$start, $end]);
                $queries['performance_meeting_expiry']          ->whereBetween('date', [$start, $end]);
                $queries['request_kept_on_hold']                ->whereBetween('request_date', [$start, $end]);
                $queries['grievance_resolution_date']           ->where(function ($q) use ($start, $end) {
                $q                                              ->whereRaw(
                                                                    "STR_TO_DATE(gim.resolution_date, '%d/%m/%Y') BETWEEN ? AND ?", 
                                                                    [$start->format('Y-m-d'), $end->format('Y-m-d')]
                                                                    );
                });


                $queries['payroll_processing']                  ->whereBetween('start_date', [$start, $end]);

                $queries['employee_visa_expiry']                ->whereHas('VisaRenewal', function ($q) use ($start, $end) {
                    $q                                          ->whereBetween('end_date', [$start, $end]);
                });
                $queries['employee_xpat_insurance_expiry']      ->whereHas('EmployeeInsurance', function ($q) use ($start, $end) {
                $q                                              ->whereBetween('insurance_end_date', [$start, $end]);
                });

                $queries['work_permit_medical_expiry']          ->whereHas('WorkPermitMedicalRenewal', function ($q) use ($start, $end) {
                $q                                              ->whereBetween('end_date', [$start, $end]);
                });

                $queries['work_permit_expiry']                  ->whereHas('WorkPermit', function ($q) use ($start, $end) {
                $q                                              ->whereBetween('Due_Date', [$start, $end]);
                });

                $queries['quota_slot_expiry']                  ->whereHas('QuotaSlotRenewal', function ($q) use ($start, $end) {
                $q                                              ->whereBetween('Due_Date', [$start, $end]);
                });

                $queries['passport_expiry']                     ->whereRaw("
                                                                    STR_TO_DATE(
                                                                        JSON_UNQUOTE(JSON_EXTRACT(Ai_extracted_data, '$.extracted_fields.\"Date of Expiry\"')),
                                                                        '%d%b%Y'
                                                                    ) BETWEEN ? AND ?", 
                                                                    [$start->format('Y-m-d'), $end->format('Y-m-d')]
                                                                );

                $queries['exit_clearance_form']                 ->whereBetween('ecfa.deadline_date', [$start, $end]);
                $queries['employee_transfer']                   ->whereBetween('effective_date', [$start, $end]);
                $queries['upcoming_interviews']                 ->whereBetween('aivd.InterViewDate', [$start, $end]);
                $queries['interview_link_expiry']               ->whereBetween('al.link_Expiry_date', [$start, $end]);
               

            } elseif ($request->filled('month') && $request->filled('year')) {
                $month                                          =   $request->month;
                $year                                           =   $request->year;

                $queries['leaves']->where(fn ($q) => $this->overlaps($q, 'from_date', 'to_date', \Carbon\Carbon::create((int) $year, (int) $month, 1)->startOfMonth(), \Carbon\Carbon::create((int) $year, (int) $month, 1)->endOfMonth()));

                $queries['attendance']                          ->whereMonth('parent_attendaces.date', (int)$data['month'])
                                                                ->whereYear('parent_attendaces.date', $data['year']);

                $queries['holidays']                            ->whereMonth('PublicHolidaydate', (int)$data['month'])
                                                                ->whereYear('PublicHolidaydate', $data['year']);

                $queries['travel']->where(fn ($q) => $this->overlaps($q, 'departure_date', 'arrival_date', \Carbon\Carbon::create((int) $year, (int) $month, 1)->startOfMonth(), \Carbon\Carbon::create((int) $year, (int) $month, 1)->endOfMonth()));

                $queries['monthly']                             ->whereMonth('date_discussion', (int)$data['month'])
                                                                ->whereYear('date_discussion', $data['year']);

                $queries['disciplinary']                        ->whereMonth('Expiry_date', (int)$data['month'])
                                                                ->whereYear('Expiry_date', $data['year']);

                $queries['survey']->where(fn ($q) => $this->overlaps($q, 'parent_surveys.Start_date', 'parent_surveys.End_date', \Carbon\Carbon::create((int) $year, (int) $month, 1)->startOfMonth(), \Carbon\Carbon::create((int) $year, (int) $month, 1)->endOfMonth()));

                $queries['housekeeping']                        ->whereMonth('date', $month)->whereYear('date',  $year);

                $queries['learning']->where(fn ($q) => $this->overlaps($q, 'ts.start_date', 'ts.end_date', \Carbon\Carbon::create((int) $year, (int) $month, 1)->startOfMonth(), \Carbon\Carbon::create((int) $year, (int) $month, 1)->endOfMonth()));

                $queries['events']                              ->whereMonth('events.date', (int)$data['month'])
                                                                ->whereYear('events.date', $data['year']);

                $queries['employee_probation']                  ->whereMonth('probation_end_date', (int)$data['month'])
                                                                ->whereYear('probation_end_date', $data['year']);
                
                $queries['employee_dob']                        ->whereMonth('dob', (int)$data['month']);

                $queries['incidents_resolution_date']           ->whereMonth('expected_resolution_date', (int)$data['month'])
                                                                ->whereYear('expected_resolution_date', $data['year']);

                $queries['incidents_invest_meetings']           ->whereMonth('meeting_date', (int)$data['month'])
                                                                ->whereYear('meeting_date', $data['year']);

                $queries['employee_resignation']                ->whereMonth('last_working_day', (int)$data['month'])
                                                                ->whereYear('last_working_day', $data['year']);

                $queries['resignation_meeting']                ->whereMonth('rms.meeting_date', (int)$data['month'])
                                                                ->whereYear('rms.meeting_date', $data['year']);
                                                                
                $queries['employee_itineraries']                ->whereMonth('employee_itineraries.arrival_date', (int)$data['month'])
                                                                ->whereYear('employee_itineraries.arrival_date', $data['year']);

                $queries['itinerary_meeting']                   ->whereMonth('eim.meeting_date', (int)$data['month'])
                                                                ->whereYear('eim.meeting_date', $data['year']);

                $queries['promotion_date']                      ->whereMonth('effective_date', (int)$data['month'])
                                                                ->whereYear('effective_date', $data['year']);

                $queries['salary_increment']                    ->whereMonth('effective_date', (int)$data['month'])
                                                                ->whereYear('effective_date', $data['year']);

                $queries['employment_contract_date']            ->whereMonth('contract_end_date', (int)$data['month'])
                                                                ->whereYear('contract_end_date', $data['year']);

                $queries['performance_cycle_expiry']            ->whereMonth('End_Date', (int)$data['month'])
                                                                ->whereYear('End_Date', $data['year']);

                $queries['performance_cycle_review_self_expiry']    ->whereMonth('Self_Activity_End_Date', (int)$data['month'])
                                                                    ->whereYear('Self_Activity_End_Date', $data['year']);

                $queries['performance_meeting_expiry']          ->whereMonth('date', (int)$data['month'])
                                                                ->whereYear('date', $data['year']);

                $queries['request_kept_on_hold']                ->whereMonth('request_date', (int)$data['month'])
                                                                ->whereYear('request_date', $data['year']);

                $queries['grievance_resolution_date']        ->where(function ($q) use ($month, $year) {
                $q                                              ->whereRaw("MONTH(STR_TO_DATE(gim.resolution_date, '%d/%m/%Y')) = ? AND YEAR(STR_TO_DATE(gim.resolution_date, '%d/%m/%Y')) = ?", [$month, $year]);
                });

                $queries['payroll_processing']                  ->whereMonth('start_date', (int)$data['month'])
                                                                ->whereYear('start_date', $data['year']);

                $queries['employee_visa_expiry']                ->whereHas('VisaRenewal', function ($q) use ($month, $year) {
                $q                                              ->whereMonth('end_date', $month)
                                                                ->whereYear('end_date', $year);
                });

                $queries['employee_xpat_insurance_expiry']      ->whereHas('EmployeeInsurance', function ($q) use ($month, $year) {
                $q                                              ->whereMonth('insurance_end_date', $month)
                                                                ->whereYear('insurance_end_date', $year);
                });

                $queries['work_permit_medical_expiry']          ->whereHas('WorkPermitMedicalRenewal', function ($q) use ($month, $year) {
                $q                                              ->whereMonth('end_date', $month)
                                                                ->whereYear('end_date', $year);
                });

                $queries['work_permit_expiry']                  ->whereHas('WorkPermit', function ($q) use ($month, $year) {
                $q                                              ->whereMonth('Due_Date', $month)
                                                                ->whereYear('Due_Date', $year);
                });

                $queries['quota_slot_expiry']                   ->whereHas('QuotaSlotRenewal', function ($q) use ($month, $year) {
                $q                                              ->whereMonth('Due_Date', $month)
                                                                ->whereYear('Due_Date', $year);
                });

                $queries['passport_expiry']                     ->whereRaw("
                                                                    MONTH(STR_TO_DATE(
                                                                        JSON_UNQUOTE(JSON_EXTRACT(Ai_extracted_data, '$.extracted_fields.\"Date of Expiry\"')),
                                                                        '%d%b%Y'
                                                                    )) = ?
                                                                        AND
                                                                        YEAR(STR_TO_DATE(
                                                                            JSON_UNQUOTE(JSON_EXTRACT(Ai_extracted_data, '$.extracted_fields.\"Date of Expiry\"')),
                                                                            '%d%b%Y'
                                                                        )) = ?
                                                                ", [$month,$year]);

                $queries['exit_clearance_form']                 ->whereMonth('ecfa.deadline_date', $month)
                                                                ->whereYear('ecfa.deadline_date', $year);

                $queries['employee_transfer']                   ->whereMonth('effective_date', $month)
                                                                ->whereYear('effective_date', $year);

                $queries['upcoming_interviews']                 ->whereMonth('aivd.InterViewDate', $month)
                                                                ->whereYear('aivd.InterViewDate', $year);

                $queries['interview_link_expiry']               ->whereMonth('al.link_Expiry_date', $month)
                                                                ->whereYear('al.link_Expiry_date', $year);

            }
           
            
                $leaves                                         =   $queries['leaves']->get();
                $holidays                                       =   $queries['holidays']->get();
                $attendance                                     =   $queries['attendance']->get(['parent_attendaces.Emp_id', 'parent_attendaces.date']);
                $travel                                         =   $queries['travel']->get();
                $disciplinary                                   =   $queries['disciplinary']->get();
                $monthly                                        =   $queries['monthly']->get();
                $survey                                         =   $queries['survey']->get();
                $housekeeping                                   =   $queries['housekeeping']->get();
                $learning                                       =   $queries['learning']->get();
                $events                                         =   $queries['events']->get(['ce.employee_id','events.title','events.date','events.time']);
                $employee_probation                             =   $queries['employee_probation']->get();
                $employee_dob                                   =   $queries['employee_dob']->get();
                $incidents_resolution_date                      =   $queries['incidents_resolution_date']->get();
                $incidents_invest_meetings                      =   $queries['incidents_invest_meetings']->get();
                $employee_resignation                           =   $queries['employee_resignation']->get();
                $resignation_meeting                            =   $queries['resignation_meeting']->get();
                $employee_itineraries                           =   $queries['employee_itineraries']->get();
                $itinerary_meeting                              =   $queries['itinerary_meeting']->get();
                $promotion_date                                 =   $queries['promotion_date']->get();
                $salary_increment                               =   $queries['salary_increment']->get();
                $employment_contract_date                       =   $queries['employment_contract_date']->get();
                $performance_cycle_expiry                       =   $queries['performance_cycle_expiry']->get();
                $performance_cycle_review_manager_expiry        =   $queries['performance_cycle_review_manager_expiry']->get();
                $performance_cycle_review_self_expiry           =   $queries['performance_cycle_review_self_expiry']->get();
                $performance_meeting_expiry                     =   $queries['performance_meeting_expiry']->get();
                $request_kept_on_hold                           =   $queries['request_kept_on_hold']->get();
                $payroll_processing                             =   $queries['payroll_processing']->get();
                $employee_visa_expiry                           =   $queries['employee_visa_expiry']->get();
                $employee_xpat_insurance_expiry                 =   $queries['employee_xpat_insurance_expiry']->get();
                $work_permit_medical_expiry                     =   $queries['work_permit_medical_expiry']->get();
                $work_permit_expiry                             =   $queries['work_permit_expiry']->get();
                $quota_slot_expiry                              =   $queries['quota_slot_expiry']->get();
                $grievance_resolution_date                      =   $queries['grievance_resolution_date']->get();
                $passport_expiry                                =   $queries['passport_expiry']->get();
                $exit_clearance_form                            =   $queries['exit_clearance_form']->get();
                $employee_transfer                              =   $queries['employee_transfer']->get();
                $upcoming_interviews                            =   $queries['upcoming_interviews']->get();
                $interview_link_expiry                          =   $queries['interview_link_expiry']->get();

            $merged = collect([
            ...$leaves->map(fn($item)                           =>  $this->mapdata($this->employeeDetails($item->emp_id), 'Leave Departure', '', $item->from_date, '', '')),
            ...$leaves->map(fn($item)                           =>  $this->mapdata($this->employeeDetails($item->emp_id), 'Leave Arrival', '', $item->to_date, '', '')),
            ...$holidays->map(fn($item)                         =>  $this->mapdata('', $item->title, '', $item->date, '', '')),
            ...$attendance->map(fn($item)                       =>  $this->mapdata($this->employeeDetails($item->Emp_id), 'Day Off', '', $item->date, '', '')),
            // ...$travel->map(fn($item)                           =>  $this->mapdata($this->employeeDetails($item->employee_id), 'Island pass Departure', '', $item->departure_date, '', '')),
            // ...$travel->map(fn($item)                           =>  $this->mapdata($this->employeeDetails($item->employee_id), 'Island pass Arrival', '', $item->arrival_date, '', '')),


            ...$travel->map(function($item) {
                 if($item->departure_date && $item->departure_time) {
                    return $this->mapdata($this->employeeDetails($item->employee_id), 'Island pass Departure', '', $item->departure_date, '', $item->departure_time);
                 }
                })->filter(),
            ...$travel->map(function($item) {
                if($item->arrival_date && $item->arrival_time) {
                    return $this->mapdata($this->employeeDetails($item->employee_id), 'Island pass Arrival', '', $item->arrival_date, '', $item->arrival_time);
                }
            })->filter(),

            ...$disciplinary->map(fn($item)                     =>  $this->mapdata($this->employeeDetails($item->Employee_id), 'Disciplinary', '', $item->Expiry_date, '', '')),
            ...$monthly->map(fn($item)                          =>  $this->mapdata($this->employeeDetails($item->emp_id), $item->Area_of_Discussion, '', $item->date_discussion, $item->start_time,$item->end_time)),
            ...$survey->map(fn($item)                           =>  $this->mapdata($this->employeeDetails($item->Emp_id), 'Survey ' . $item->Survey_title, '', $item->End_date, '', '')),
            ...$housekeeping->map(fn($item)                     =>  $this->mapdata('', 'Housekeeping', '', $item->date, '', '')),
            ...$learning->map(fn($item)                         =>  $this->mapdata($this->employeeDetails($item->employee_id), $item->name, '', $item->start_date, $item->end_date, $item->end_time)),
            ...$events->map(function($item)  {
                $employee                                       =   $this->employeeDetails($item->employee_id);
                return $this->mapdata($employee,$item->title,'',$item->date,$item->time,'');
            }),
            ...$employee_probation->map(fn($item)               =>  $this->mapdata($this->employeeDetails($item->id), 'Probation expiry', '', $item->probation_end_date, '', '')),
            ...$employee_dob->map(function($item) {
                $dob_md                                         =   \Carbon\Carbon::parse($item->dob)->format('m-d');
                $dob_this_year                                  =   now()->year . '-' . $dob_md;
                return $this->mapdata($this->employeeDetails($item->id),'Birthday','',$dob_this_year,'','');
            }),
            ...$employee_probation->map(fn($item)               =>  $this->mapdata($this->employeeDetails($item->id), 'Probation expiry', '', $item->probation_end_date, '', '')),
            ...$incidents_resolution_date->map(fn($item)        =>  $this->mapdata($this->employeeDetails($item->reporter_id), 'Incident Resolution', '', $item->expected_resolution_date, '', '')),
            ...$incidents_invest_meetings->map(fn($item)        =>  $this->mapdata($this->employeeDetails($item->reporter_id), 'Incident Investigation Meeting', '', $item->meeting_date, '', '')),
            ...$employee_resignation->map(fn($item)             =>  $this->mapdata($this->employeeDetails($item->employee_id), 'Employee Resignation', '', $item->last_working_day, '', '')),
            ...$resignation_meeting->map(fn($item)              =>  $this->mapdata($this->employeeDetails($item->created_by), 'Resignation Meeting', '', $item->meeting_date, '', '')),
            ...$employee_itineraries->map(fn($item)             =>  $this->mapdata($this->employeeDetails($item->employee_id), 'Employee Arrival in '.$item->transportation_option, '', $item->arrival_date, '', '')),
            ...$itinerary_meeting->map(function($item) {
                return $this->mapdata($this->employeeDetails($item->meeting_participant_ids),'Itinerary Meeting','',$item->meeting_date,'','');
            }),
            ...$promotion_date->map(fn($item)                   =>  $this->mapdata($this->employeeDetails($item->employee_id), 'Promotion Date', '', $item->effective_date, '', '')),
            ...$salary_increment->map(fn($item)                 =>  $this->mapdata($this->employeeDetails($item->employee_id), 'Salary Increment', '', \Carbon\Carbon::parse($item->effective_date)->format('Y-m-d'), '', '')),
            ...$employment_contract_date->map(fn($item)         =>  $this->mapdata($this->employeeDetails($item->id), 'Employment Contract Date', '', $item->contract_end_date, '', '')),
            ...$performance_cycle_expiry->map(fn($item)                 =>  $this->mapdata('', 'Performance Cycle Expiry', '', $item->End_Date, '', '')),
            ...$performance_cycle_review_manager_expiry->map(fn($item)  =>  $this->mapdata('', 'Performance Cycle Review Manager Expiry', '', $item->Manager_Activity_End_Date, '', '')),
            ...$performance_cycle_review_self_expiry->map(fn($item)     =>  $this->mapdata('', 'Performance Cycle Review Self Expiry', '', $item->Self_Activity_End_Date, '', '')),
            ...$performance_meeting_expiry->map(fn($item)       =>  $this->mapdata('', 'Performance Meeting Expiry', '', $item->date, $item->start_time, $item->end_time)),
            ...$request_kept_on_hold->map(fn($item)             =>  $this->mapdata($this->employeeDetails($item->employee_id), $item->request_type.' Request Kept on Hold', '', $item->request_date, '', '')),
            ...$payroll_processing->map(fn($item)               =>  $this->mapdata('', $item->request_type.' Payroll Processing', '', $item->start_date, '', '')),
            ...$employee_visa_expiry->filter(fn($emp) => $emp->VisaRenewal)->map(fn($emp)              => $this->mapdata($this->employeeDetails($emp->id),'Visa Expiry','', $emp->VisaRenewal->end_date,'','')),
            ...$employee_xpat_insurance_expiry->filter(fn($emp) => $emp->EmployeeInsurance)->map(fn($emp)    => $this->mapdata($this->employeeDetails($emp->id),'Xpat Insurance expiry date','',$emp->EmployeeInsurance->insurance_end_date,'','')),
            ...$work_permit_medical_expiry->filter(fn($emp) => $emp->WorkPermitMedicalRenewal)->map(fn($emp)        => $this->mapdata($this->employeeDetails($emp->id),'Work Permit Medical expiry date ','',$emp->WorkPermitMedicalRenewal->end_date,'','')),
            ...$work_permit_expiry->map(function ($emp) {
                $permit = $emp->WorkPermit->first();
                if (!$permit) return null;
                return $this->mapdata($this->employeeDetails($emp->id),'Work Permit expiry date','',$permit->Due_Date,'','');
            })->filter(),
            
            ...$quota_slot_expiry->flatMap(function ($emp) {
                return collect($emp->QuotaSlotRenewal)->map(function ($slot) use ($emp) {
                    return $this->mapdata($this->employeeDetails($emp->id),'Quota Slot expiry date','',$slot->Due_Date,'','');
                });
            }),
            ...$grievance_resolution_date->map(function($item) {
                $date = $item->resolution_date? \Carbon\Carbon::createFromFormat('d/m/Y', $item->resolution_date)->format('Y-m-d'): null;
                    return $this->mapdata($this->employeeDetails($item->Employee_id),'Grievance Resolution date','',$date,'','');
            }),

            ...$passport_expiry->map(function($item) {
                $expiryRaw                                  =   json_decode($item->Ai_extracted_data, true)['extracted_fields']['Date of Expiry'] ?? null;
                $expiryDate                                 =   $expiryRaw ? \Carbon\Carbon::createFromFormat('dMY', str_replace(' ', '', $expiryRaw))->format('Y-m-d') : null;
                return $this->mapdata($this->employeeDetails($item->employee_id),'Passport Expiry', '', $expiryDate, '', '');
            }),

            ...$exit_clearance_form->map(fn($item)          => $this->mapdata($this->employeeDetails($item->employee_id),$item->form_name.' Form','',$item->deadline_date,'','')),
            ...$employee_transfer->map(fn($item)            => $this->mapdata($this->employeeDetails($item->employee_id),'Employee Transfer Effective Date','',$item->effective_date,'','')),
            ...$upcoming_interviews->map(fn($item)          => $this->mapdata('','Upcoming Interview Date','',$item->InterViewDate,'','')),
            ...$interview_link_expiry->map(fn($item)        => $this->mapdata('','Interview Link Expiry Date','',$item->link_Expiry_date,'','')),

        ])->sortBy('date')->values();

            if($merged->isEmpty()) {
                return response()->json(['success' => true,'message' =>  'No events found','manager_calendar_data' => []], 200);
            }

            return response()->json([
                'success' => true,
                'message' => 'calendar Dashboard',
                'manager_calendar_data' => $merged
            ], 200);

        } catch(\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }
    
    /** M7: a span (leave, pass, training, survey) shows on every day/month it covers, not only its two end months. */
    private function overlaps($q, string $from, string $to, $start, $end)
    {
        return $q->whereDate($from, '<=', \Carbon\Carbon::parse($end)->toDateString())
                 ->whereDate($to, '>=', \Carbon\Carbon::parse($start)->toDateString());
    }

    private function getDateRange($filter)
    {
        return match ($filter) {
            'yearly'                                        =>  [now()->startOfYear(), now()->endOfYear()],
            'weekly'                                        =>  [now()->startOfWeek(), now()->endOfWeek()],
            'monthly'                                       =>  [now()->startOfMonth(), now()->endOfMonth()],
            default                                         =>  [null, null],
        };
    }

    public function employeeDetails($emp_id)
    {

        $employee                                           =   Employee::join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")
                                                                ->where('employees.id', $emp_id)
                                                                ->where('employees.status', 'Active')
                                                                ->select('employees.id','t1.first_name', 't1.last_name')
                                                                ->first();
        
        return $employee;
    }

    private function mapdata($employee, $title, $location,$date,$start_time,$end_time)
    {
       
      return [
            'emp_name'                              => $employee ? ($employee->first_name . ' ' . $employee->last_name) : 'N/A',
            'title'                                 =>  $title ?? '',
            'location'                              =>  $location ?? '',
            'date'                                  =>  $date ?? '',
            'start_time'                            =>  $start_time ?? '',
            'end_time'                              =>  $end_time ?? '',
        ];

    }

    /** Wave B: the signed-in employee's RSVP (accepted | declined | maybe) to an org event they were invited to. */
    public function rsvp(Request $request, $id)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        $validator = Validator::make($request->all(), ['status' => 'required|in:' . implode(',', \App\Services\Calendar\EventRsvp::STATUSES)]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }
        $employeeId = (int) ($this->user->GetEmployee->id ?? 0);
        if (!\App\Services\Calendar\EventRsvp::respond((int) $this->resort_id, (int) $id, $employeeId, $request->input('status'))) {
            return response()->json(['success' => false, 'message' => 'You are not invited to this event.'], 404);
        }
        return response()->json(['success' => true, 'message' => 'Response saved.']);
    }

    /**
     * GET calendar/event/{id}
     * Full event details (description, category, participants) — the
     * calendar list only carries enough to render a card; this is what the
     * app calls when the user opens an event.
     */
    public function eventDetails(Request $request, $id)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $event = Events::where('resort_id', $this->resort_id)->where('id', $id)->first();
        if (!$event) {
            return response()->json(['success' => false, 'message' => 'Event not found.'], 404);
        }

        // Same access rule as eventsCalender()'s list query (this is the
        // sibling detail endpoint for the same feature, and had drifted
        // from it): the creator can always see their own event, and HR has
        // resort-wide visibility, regardless of whether either is an
        // invited attendee. Was attendee-only here, so an HR user (or the
        // creator, if they didn't self-invite) who could already see the
        // event in their list got a 403 the moment they tapped it.
        // Verify-3 M5: the shared HR alias rule, this resort's departments only.
        $isHR      = $this->reporting_to
            && Common::isHRDepartment(Employee::where('id', $this->reporting_to)->value('Dept_id'), $this->resort_id);
        $isCreator = (int) $event->created_by === (int) $this->reporting_to;
        $isInvited = ChildEvents::where('event_id', $event->id)->where('employee_id', $this->reporting_to)->exists();

        if (!$isInvited && !$isCreator && !$isHR) {
            return response()->json(['success' => false, 'message' => 'You do not have access to this event.'], 403);
        }

        $participants = ChildEvents::where('event_id', $event->id)
            ->join('employees as e', 'e.id', '=', 'child_events.employee_id')
            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->select('e.id as employee_id', 'e.Admin_Parent_id', 'ra.first_name', 'ra.last_name')
            ->get()
            ->map(function ($p) {
                // getResortUserPicture() looks up resort_admins.id, not
                // employees.id — was passed employee_id, which almost never
                // matches an admin row, so this always fell back to the
                // default placeholder image.
                $p->profile_picture = Common::getResortUserPicture($p->Admin_Parent_id);
                return $p;
            });

        return response()->json([
            'success' => true,
            'data' => [
                'id'           => $event->id,
                'title'        => $event->title,
                'category'     => $event->category,
                'description'  => $event->description,
                'location'     => $event->location,
                'date'         => $event->date,
                'time'         => $event->time,
                'participants' => $participants,
            ],
        ], 200);
    }

    private function employeeMapdata($type,$title, $location,$date,$start_time,$end_time,$id=null,$description=null,$category=null)
    {
      return [
            'id'                                    =>  $id,
            'type'                                  =>  $type,
            'category'                              =>  $category ?? '',
            'title'                                 =>  $title?? '',
            'description'                           =>  $description ?? '',
            'location'                              =>  $location ?? '',
            'date'                                  =>  $date ?? '',
            'start_time'                            =>  $start_time ?? '',
            'end_time'                              =>  $end_time ?? '',
        ];
    }
}

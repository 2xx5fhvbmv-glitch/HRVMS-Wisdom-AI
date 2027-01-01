<?php

namespace App\Http\Controllers\API;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use App\Models\Resort;
use App\Models\Employee;
use App\Models\MonthlyCheckingModel;
use App\Models\MonthlyCheckinReview;
use App\Models\LearningProgram;
use App\Models\LearningRequest;
use App\Models\LearningRequestEmployee;
use App\Models\ResortPosition;
use Validator;
use Auth;
use DB;
use Common;
use App\Services\Performance\CheckinRules;
use Carbon\Carbon;
use App\Events\ResortNotificationEvent;

class MonthlyCheckInController extends Controller
{
    protected $user;
    protected $resort_id;
  
    public function __construct()
    {
        if (Auth::guard('api')->check()) {
            $this->user = Auth::guard('api')->user();
            $this->resort_id = $this->user->resort_id;
        }
    }
    
    /**
     * Employee ids whose check-ins the caller may see, or null for the whole resort:
     * HR/GM all; HOD/EXCOM their department; everyone also themselves and their reporting chain.
     */
    private function visibleEmpIds(): ?array
    {
        $me = $this->user->GetEmployee;
        if (Common::hasFullDataAccess($me)) {
            return null;
        }
        $ids = array_merge([optional($me)->id ?? 0], $me ? (array) Common::getSubordinates($me->id) : []);
        $rank = strtoupper((string) (config('settings.Position_Rank')[optional($me)->rank ?? ''] ?? ''));
        if (in_array($rank, ['HOD', 'EXCOM'], true) && optional($me)->Dept_id) {
            $ids = array_merge($ids, Employee::where('resort_id', $this->resort_id)->where('Dept_id', $me->Dept_id)->pluck('id')->all());
        }
        return array_values(array_unique(array_map('intval', $ids)));
    }

    public function managerDashboard()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            // run-5: scoped like monthlyCheckInHistory (was every check-in in the resort for any caller).
            $visibleIds                                     =   $this->visibleEmpIds();
            $scope                                          =   fn ($q, $col = 'emp_id') => $q->when($visibleIds !== null, fn ($q) => $q->whereIn($col, $visibleIds ?: [0]));
            $baseQuery                                      =   $scope(MonthlyCheckingModel::where('resort_id', $this->resort_id));

            // Completed Count
            $completedCount                                 =   (clone $baseQuery)
                                                                    ->where('status', 'Conducted')
                                                                    ->count();

            // Scheduled Count
            $scheduledCount                                 =   (clone $baseQuery)
                                                                    ->where('status', 'Confirm')
                                                                    ->count();

            // Pending Acceptances MCI
            $pendingAcceptancesMCI                          =   (clone $baseQuery)
                                                                   ->where('status', 'Pending')
                                                                    ->count();

            // Employees Acknowledge Meeting
            $employeesAcknowledgeMeeting                    =   (clone $baseQuery)
                                                                    ->where('status', 'Pending')
                                                                    ->count();

           // Query to get counts for each status in a single query
            $static                                         =   $scope(MonthlyCheckingModel::where('resort_id', $this->resort_id))
                                                                    ->selectRaw('
                                                                        COUNT(CASE WHEN status = "Conducted" THEN 1 END) as completed_count,
                                                                        COUNT(CASE WHEN status = "Confirm" THEN 1 END) as schedule_count,
                                                                        COUNT(CASE WHEN status = "Pending" THEN 1 END) as pending_count,
                                                                        COUNT(*) as total_count
                                                                    ')
                                                                    ->first();
                                                        

            // Get the counts from the result
            $totalCount                                     =   $static->total_count;
            $completedCount                                 =   $static->completed_count;
            $scheduleCount                                  =   $static->schedule_count;
            $pendingCount                                   =   $static->pending_count;

            // Calculate percentages
            $completedPercentage                            =   ($totalCount > 0) ? ($completedCount / $totalCount) * 100 : 0;
            $schedulePercentage                             =   ($totalCount > 0) ? ($scheduleCount / $totalCount) * 100 : 0;
            $pendingPercentage                              =   ($totalCount > 0) ? ($pendingCount / $totalCount) * 100 : 0;

            $upComingMeeting                                =   $scope(MonthlyCheckingModel::join('employees as t1', 't1.id', '=', 'monthly_checking_models.emp_id'), 'monthly_checking_models.emp_id')
                                                                    ->join('resort_admins as t2', 't2.id', '=', 't1.Admin_Parent_id')
                                                                    ->where('monthly_checking_models.resort_id', $this->resort_id)
                                                                    ->where('date_discussion', '>', Carbon::now()->toDateString())
                                                                    ->select([
                                                                        'monthly_checking_models.id',
                                                                        'monthly_checking_models.start_time',
                                                                        'monthly_checking_models.end_time',
                                                                        'monthly_checking_models.date_discussion',
                                                                        'monthly_checking_models.Area_of_Discussion',
                                                                        't1.Admin_Parent_id',
                                                                        't2.first_name',
                                                                        't2.last_name',
                                                                        't2.profile_picture',
                                                                    ])
                                                                    // Two schedule flows share this table: the legacy one moves
                                                                    // status to 'Confirm', the newer approval-request flow
                                                                    // (Performance\MonthlyCheckingController@scheduleRequest)
                                                                    // leaves status NULL forever and only sets approval_status
                                                                    // to 'approved' — this bucket only matched the first flow,
                                                                    // so an employee-approved meeting never showed up here.
                                                                    ->where(function ($q) {
                                                                        $q->where('monthly_checking_models.status', 'Confirm')
                                                                          ->orWhere('monthly_checking_models.approval_status', 'approved');
                                                                    })
                                                                    ->get()->map(function($item){
                                                                        $item->profile_picture =  Common::getResortUserPicture($item->Admin_Parent_id);
                                                                        return $item;
                                                                    });
            $monthlyCheckInArr = [
                'completed_count'                           =>  $completedCount,
                'scheduled_count'                           =>  $scheduledCount,
                'pending_acceptances_monthly_checkin'       =>  $pendingAcceptancesMCI,
                'employees_acknowledge_meeting'             =>  $employeesAcknowledgeMeeting,
                'static_percentage'                         =>  [
                    'completed_percentage'                  =>  $completedPercentage,
                    'schedule_percentage'                   =>  $schedulePercentage,
                    'pending_percentage'                    =>  $pendingPercentage,
                ],
                'upcoming_meeting'                          =>  $upComingMeeting,
            ];

            $response['status']                             =   true;
            $response['message']                            =   'Monthly Check-In Dashboard data fetched successfully';
            $response['monthly_checkIn_array']              =   $monthlyCheckInArr;

            return response()->json($response);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function learningProgram()
    {    
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        try
        {

            $learningProgram                                =   LearningProgram::where('resort_id', $this->resort_id)->orderBy("id","desc")->get();

            if ($learningProgram->isEmpty()) {
                return response()->json([
                    'status' => true,
                    'message' => 'No learning programs found',
                    'learning_program_list' => []
                ]);
            }

            
            $response['status']                             =   true;
            $response['message']                            =   'Learning Program data fetched successfully';
            $response['learning_program_list']              =   $learningProgram;
            return response()->json($response);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function learingManager()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $trainingManagerTitles                      =   Common::ldLeadershipTitles();

            // Get position IDs that match the titles in the current resort
            $positionIds                                =   ResortPosition::where('resort_id',  $this->resort_id)
                                                                ->whereIn('position_title', $trainingManagerTitles)
                                                                ->pluck('id'); // Get the position IDs

            $learningManagers                           =   Employee::select('id','Admin_Parent_id', 'Position_id', 'resort_id', 'Emp_id')
                                                                ->with(['resortAdmin:id,first_name,last_name','position:id,position_title'])
                                                                ->whereIn('Position_id', $positionIds)
                                                                ->where('resort_id',$this->resort_id)
                                                                ->get();

            if ($learningManagers->isEmpty()) {
                return response()->json([
                    'status' => true,
                    'message' => 'No learning manager found',
                    'learning_plearning_manager_listrogram_list' => []
                ]);
            }

            $response['status']                         =   true;
            $response['message']                        =   'Learning Manager data fetched successfullyy';
            $response['learning_manager_list']          =   $learningManagers;
            return response()->json($response);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }         
    }

    public function monthlyCheckInStore(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'date_discussion'                               =>  'required',
            'start_time'                                    =>  'required',
            'end_time'                                      =>  'required',
            'Meeting_Place'                                 =>  'required',
            'Area_of_Discussion'                            =>  'required',
            'Area_of_Improvement'                           =>  'required',
            'Time_Line'                                     =>  'required',
            // Was 'required' only — any logged-in employee could target any
            // other employee's id, in any resort (X-02a). Scoped to this
            // resort so the create() below can't silently attach a check-in
            // to an employee who isn't even here.
            'emp_id'                                        =>  ['required', \Illuminate\Validation\Rule::exists('employees', 'id')->where('resort_id', $this->resort_id)],
            'comment'                                       =>  'required',
           'learning_manager_id'                            =>  'required_with:tranining_id',
            ], [
            'Meeting_Place.unique'                          =>  'The Category Name ":input" already exists for this organization.',
            'Area_of_Improvement'                           =>  'Please Enter Area of Imporvement.',
            'Time_Line.required'                            =>  'Please Enter Time Line',
            'learning_manager_id.required_with'               =>  'Learning Manager is required when a training is selected.',
        ]);
        if($validator->fails())
        {
            return response()->json(['success' => false,'errors' => $validator->errors()], 400);
        }

        // A monthly check-in is done by the employee's own manager, not by
        // any logged-in employee (X-02a). Allow HR/GM-level access, the
        // employee's reporting manager, or their department's HOD/EXCOM.
        $actor        = $this->user->getEmployee;
        $targetEmployee = Employee::where('resort_id', $this->resort_id)->find($request->emp_id);
        $isManager    = $actor && $targetEmployee && (int) $targetEmployee->reporting_to === (int) $actor->id;
        $isHod        = $actor && $targetEmployee && (int) $targetEmployee->Dept_id === (int) $actor->Dept_id
                            && in_array((int) $actor->rank, [1, 2], true);
        if (!$targetEmployee || (!Common::hasFullDataAccess($actor) && !$isManager && !$isHod)) {
            return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
        }
        // Rule 8 — same checks as the web (date not past, end after start, not
        // with yourself, own-organization training); M6: a blank training is "none".
        $trainingId = !empty($request->tranining_id) ? $request->tranining_id : null;
        if ($trainingId && empty($request->learning_manager_id)) {
            return response()->json(['success' => false, 'errors' => ['learning_manager_id' => ['Learning Manager is required when a training is selected.']]], 400);
        }
        if ($err = CheckinRules::scheduleError($request->date_discussion, $request->start_time, $request->end_time,
                $this->resort_id, optional($actor)->id, $targetEmployee->id, $trainingId)) {
            return response()->json(['success' => false, 'message' => $err, 'errors' => ['date_discussion' => [$err]]], 400);
        }

        DB::beginTransaction();
        try
        {
            MonthlyCheckingModel::create([
                "Checkin_id"                                =>  Common::getMonthlyCheckIn(),
                "resort_id"                                 =>  $this->resort_id,
                "date_discussion"                           =>  CheckinRules::parseDate($request->date_discussion),
                "start_time"                                =>  $request->start_time, 
                "end_time"                                  =>  $request->end_time, 
                "Meeting_Place"                             =>  $request->Meeting_Place, 
                "Area_of_Discussion"                        =>  $request->Area_of_Discussion, 
                "Area_of_Improvement"                       =>  $request->Area_of_Improvement,
                "Time_Line"                                 =>  $request->Time_Line, 
                "comment"                                   =>  $request->comment,
                'status'                                    =>  'Pending',
                "tranining_id"                              =>  $trainingId,
                "emp_id"                                    =>  $request->emp_id, 
            ]);

            if($trainingId)
            {
                $l = LearningRequest::create([
                    "resort_id"                             =>  $this->resort_id,
                    "learning_id"                           =>  $request->tranining_id,
                    'status'                                =>  'Pending',
                    "reason"                                =>  $request->Area_of_Improvement,
                    "learning_manager_id"                   =>  $request->learning_manager_id, 
                ]);

                LearningRequestEmployee::create([
                    "employee_id"                           =>  $request->emp_id,
                    "learning_request_id"                   =>  $l->id,
                ]);

                // The L&D Manager (learning_manager_id) was never notified
                // that a training request now exists — the only
                // notification sent from this method went to the employee
                // being reviewed, about the meeting itself, not the
                // training suggestion. This is what the L&D Manager's
                // learning/manager-request-list queue needs a push for.
                $trainingProgram                    =   LearningProgram::find($request->tranining_id);
                $suggestedEmployee                  =   $targetEmployee->loadMissing('resortAdmin');
                $suggestedEmployeeName              =   $suggestedEmployee && $suggestedEmployee->resortAdmin
                                                            ? $suggestedEmployee->resortAdmin->full_name
                                                            : 'an employee';
                $ldTitle                            =   'New Training Request';
                $ldMsg                              =   $this->user->first_name . ' ' . $this->user->last_name
                                                            . ' has requested "' . ($trainingProgram->name ?? 'a training program')
                                                            . '" for ' . $suggestedEmployeeName . ' via Monthly Check-In.';
                Common::sendMobileNotification(
                    $this->resort_id,
                    2,
                    null,
                    null,
                    $ldTitle,
                    $ldMsg,
                    'Learning',
                    [$request->learning_manager_id],
                    $l->id,
                    false,
                    'learning-request-created',
                );
            }

            $msg                                =   'Meeting scheduled by HR for Monthly Check-In. Subject: ' . ($request->Area_of_Improvement ?? $request->Area_of_Discussion);
            $title                              =   'Monthly check-in Meeting Scheduled';
            $ModuleName                         =   'Performance';
            $sendMobileNotification             =   Common::sendMobileNotification($this->resort_id,2,null,null,$title,$msg,$ModuleName,[$request->emp_id],null,false,'monthly-checkin-created');
            // event(new ResortNotificationEvent(Common::nofitication($this->resort_id, 10,$title,$msg,0,$request->emp_id,$ModuleName)));
            DB::commit();
            $response['status']                             =   true;
            $response['message']                            =   'Monthly Check in Stored successfully';
            return response()->json($response);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }                 
    }

    public function monthlyCheckInRescheduleMeeting(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'meeting_id'                                    =>  'required',
            'date_discussion'                               =>  'required',
            'venue'                                         =>  'required',
            'start_time'                                    =>  'required', 
            'end_time'                                      =>  'required', 
        ]);
        if($validator->fails())
        {
            return response()->json(['success' => false,'errors' => $validator->errors()], 400);
        }

        DB::beginTransaction();
        try
        {
            $meeting                                        =   MonthlyCheckingModel::where('resort_id', $this->resort_id)->where('id', $request->meeting_id)->where('status', 'Confirm')->first();

            if (!$meeting) {
                DB::rollBack();
                return response()->json([
                    'success'                               =>  false,
                    'message'                               =>  'Meeting not found or status is not Confirm.'
                ], 200);
            }

            // Same people who may schedule it (see monthlyCheckInStore):
            // whoever created it, HR/GM, the employee's reporting manager or
            // their department's HOD/EXCOM (audit run-4 N12).
            $actor          = $this->user->getEmployee;
            $target         = Employee::where('resort_id', $this->resort_id)->find($meeting->emp_id);
            $mayReschedule  = (int) $meeting->created_by === (int) $this->user->id
                || ($actor && Common::hasFullDataAccess($actor))
                || ($actor && $target && (int) $target->reporting_to === (int) $actor->id)
                || ($actor && $target && (int) $target->Dept_id === (int) $actor->Dept_id && in_array((int) $actor->rank, [1, 2], true));
            if (!$mayReschedule) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
            }
            if ($err = CheckinRules::scheduleError($request->date_discussion, $request->start_time, $request->end_time,
                    $this->resort_id, optional($actor)->id, $meeting->emp_id)) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => $err, 'errors' => ['date_discussion' => [$err]]], 400);
            }
           
            // A moved meeting needs the employee's approval again (rule 8: one approval).
            $update                                         =   MonthlyCheckingModel::where('resort_id', $this->resort_id)->where('id',$request->meeting_id)->where('status','Confirm')->update([
                "date_discussion"                           =>  CheckinRules::parseDate($request->date_discussion),
                "start_time"                                =>  $request->start_time,
                "end_time"                                  =>  $request->end_time,
                "Meeting_Place"                             =>  $request->venue,
                "status"                                    =>  'Rescheduled',
                "approval_status"                           =>  'pending',
                "approved_at"                               =>  null,
            ]);

            $msg                                =   'Meeting Rescheduled by HR for Monthly Check-In Date '.Common::formatDate($request->date_discussion);
            $title                              =   'Monthly check-in Meeting Rescheduled';
            $ModuleName                         =   'Performance';
            // Was missing the $type argument entirely (compare the sibling
            // call above at line ~273) — every argument from $title onward
            // shifted one position left: $title landed in $trainingId,
            // $msg became the "title", $ModuleName became the "message",
            // and the [$meeting->emp_id] recipient array landed in
            // $module, which would throw when used in a where('module', ...)
            // clause. $sendto ended up null, so no recipient/notification
            // was actually sent even before that crash.
            $sendMobileNotification             =   Common::sendMobileNotification($this->resort_id,2,null,null,$title,$msg,$ModuleName,[$meeting->emp_id],null,false,'monthly-checkin-reschedule');

            DB::commit();
            $response['status']                             =   true;
            $response['message']                            =   'Monthly Check in reschedule meeting successfully';
            return response()->json($response);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }   
    }

    public function employeeMonthlyCheckinDashboard()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        $employee_id                                        =  $this->user->GetEmployee->id;
  
        try {
            // Base query with common joins
            $baseQuery                                      =   MonthlyCheckingModel::join('employees as t1', 't1.id', '=', 'monthly_checking_models.emp_id')
                                                                    ->join('resort_admins as t2', 't2.id', '=', 't1.Admin_Parent_id')
                                                                    ->join("resort_positions as rp", "rp.id", "=", "t1.Position_id")
                                                                    ->where('monthly_checking_models.emp_id',$employee_id)
                                                                    ->select([
                                                                        'monthly_checking_models.id',
                                                                        'monthly_checking_models.start_time',
                                                                        'monthly_checking_models.end_time',
                                                                        'monthly_checking_models.date_discussion',
                                                                        'monthly_checking_models.Meeting_Place',
                                                                        'monthly_checking_models.created_by',
                                                                        'monthly_checking_models.status',
                                                                        // Recorded meeting outcome fields — were entirely absent
                                                                        // from every bucket below, so a Conducted meeting's
                                                                        // actual content never reached mobile.
                                                                        'monthly_checking_models.Area_of_Discussion',
                                                                        'monthly_checking_models.Area_of_Improvement',
                                                                        'monthly_checking_models.Time_Line',
                                                                        'monthly_checking_models.comment',
                                                                        'monthly_checking_models.employee_comment',
                                                                        'monthly_checking_models.approval_status',
                                                                        'monthly_checking_models.approved_at',
                                                                        'monthly_checking_models.rejected_at',
                                                                        'monthly_checking_models.employee_rejection_reason',
                                                                        't2.first_name',
                                                                        't2.last_name',
                                                                        'rp.position_title'
                                                                    ]);
            $pendingAcknowledgements                        =   (clone $baseQuery)
                                                                    ->whereIn('monthly_checking_models.status',['Pending','Rescheduled'])
                                                                    // approval_status defaults to 'pending' for every row
                                                                    // regardless of flow — once the employee has actually
                                                                    // approved/rejected it, it must stop showing as still
                                                                    // needing acknowledgement.
                                                                    ->whereNotIn('monthly_checking_models.approval_status', ['approved', 'rejected'])
                                                                    ->get()->map(function($item){
                                                                        // The manager IS whoever conducted/created this check-in
                                                                        // (monthly_checking_models.created_by) — same person
                                                                        // "meeting_with" resolves below. This used to look up
                                                                        // manager_id via an unrelated training_schedules join,
                                                                        // which was null whenever the check-in had no linked
                                                                        // training, leaving manager_name/position empty.
                                                                        $managerRecord          =   Employee::join('resort_admins as ra', 'ra.id', '=', 'employees.Admin_Parent_id')
                                                                                                    ->join("resort_positions as rp", "rp.id", "=", "employees.Position_id")
                                                                                                    ->where('ra.id',$item->created_by)
                                                                                                    ->select('ra.first_name', 'ra.last_name', 'rp.position_title')
                                                                                                    ->first();
                                                                        $item->meeting_with     =   $managerRecord ? $managerRecord->first_name . ' ' . $managerRecord->last_name : '';
                                                                        $item->manager_id       =   $item->created_by;
                                                                        $item->manager_name     =   $managerRecord ? $managerRecord->first_name . ' ' . $managerRecord->last_name : '';
                                                                        $item->position         =   $managerRecord ? $managerRecord->position_title : '';
                                                                        $item->manager_profile  =   Common::getResortUserPicture($item->created_by);
                                                                        return $item;
                                                                    });

            // employeeConfirmMeeting() sets status='Confirm' when the
            // employee acknowledges — that value matched neither this
            // bucket's 'Conducted' filter nor pending_acknowledgements'
            // 'Pending'/'Rescheduled' filter above, so an acknowledged
            // meeting fell into neither list and vanished from the
            // dashboard entirely until it was later marked Conducted.
            $confirmedMeetings                              =   (clone $baseQuery)
                                                                    ->where('monthly_checking_models.status', 'Confirm')
                                                                    ->get()->map(function($item){
                                                                        $managerRecord          =   Employee::join('resort_admins as ra', 'ra.id', '=', 'employees.Admin_Parent_id')
                                                                                                    ->join("resort_positions as rp", "rp.id", "=", "employees.Position_id")
                                                                                                    ->where('ra.id',$item->created_by)
                                                                                                    ->select('ra.first_name', 'ra.last_name', 'rp.position_title')
                                                                                                    ->first();
                                                                        $item->manager_id       =   $item->created_by;
                                                                        $item->manager_name     =   $managerRecord ? $managerRecord->first_name . ' ' . $managerRecord->last_name : '';
                                                                        $item->position         =   $managerRecord ? $managerRecord->position_title : '';
                                                                        $item->manager_profile  =   Common::getResortUserPicture($item->created_by);
                                                                        return $item;
                                                                    });

            $checkInHistory                                 =   (clone $baseQuery)
                                                                    ->where('monthly_checking_models.status', 'Conducted')
                                                                    ->get();

            // Separate, newer request flow (Performance\MonthlyCheckingController
            // @scheduleRequest, web) — uses approval_status ('pending'/
            // 'approved'/'rejected'), not the status column above at all
            // (status stays NULL for the whole lifetime of this flow). The
            // "Monthly Check-In Approval Required" push comes from this
            // path — there was no mobile bucket for it and no mobile way to
            // act on it (employeeApprove/employeeReject were web-portal-only
            // endpoints), so the notification led nowhere on the app.
            $pendingApprovalRequests                        =   (clone $baseQuery)
                                                                    ->where('monthly_checking_models.approval_status', 'pending')
                                                                    ->get()->map(function($item){
                                                                        $managerRecord          =   Employee::join('resort_admins as ra', 'ra.id', '=', 'employees.Admin_Parent_id')
                                                                                                    ->join("resort_positions as rp", "rp.id", "=", "employees.Position_id")
                                                                                                    ->where('ra.id',$item->created_by)
                                                                                                    ->select('ra.first_name', 'ra.last_name', 'rp.position_title')
                                                                                                    ->first();
                                                                        $item->manager_id       =   $item->created_by;
                                                                        $item->manager_name     =   $managerRecord ? $managerRecord->first_name . ' ' . $managerRecord->last_name : '';
                                                                        $item->position         =   $managerRecord ? $managerRecord->position_title : '';
                                                                        $item->manager_profile  =   Common::getResortUserPicture($item->created_by);
                                                                        return $item;
                                                                    });

            // Once approved/rejected, a request fell out of every bucket
            // above (approval_status left 'pending', status never touched
            // by employeeApproveRequest/employeeRejectRequest) — it simply
            // vanished with no record of the outcome anywhere on mobile.
            $approvalHistory                                =   (clone $baseQuery)
                                                                    ->whereIn('monthly_checking_models.approval_status', ['approved', 'rejected'])
                                                                    ->get()->map(function($item){
                                                                        $managerRecord          =   Employee::join('resort_admins as ra', 'ra.id', '=', 'employees.Admin_Parent_id')
                                                                                                    ->join("resort_positions as rp", "rp.id", "=", "employees.Position_id")
                                                                                                    ->where('ra.id',$item->created_by)
                                                                                                    ->select('ra.first_name', 'ra.last_name', 'rp.position_title')
                                                                                                    ->first();
                                                                        $item->manager_id       =   $item->created_by;
                                                                        $item->manager_name     =   $managerRecord ? $managerRecord->first_name . ' ' . $managerRecord->last_name : '';
                                                                        $item->position         =   $managerRecord ? $managerRecord->position_title : '';
                                                                        $item->manager_profile  =   Common::getResortUserPicture($item->created_by);
                                                                        return $item;
                                                                    });

            $monthlyCheckInArr = [
                'pending_approval_requests'                 =>  $pendingApprovalRequests,
                'pending_acknowledgements'                  =>  $pendingAcknowledgements,
                'confirmed_meetings'                        =>  $confirmedMeetings,
                'check_in_history'                          =>  $checkInHistory,
                'approval_history'                          =>  $approvalHistory,
            ];

            $response['status']                             =   true;
            $response['message']                            =   'Monthly Check-In Dashboard data fetched successfully';
            $response['monthly_check_in_employee']          =   $monthlyCheckInArr;

            return response()->json($response);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function MonthlyCheckinMeetingDetails($meetingId)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        
  
        try {
            $id = base64_decode($meetingId);
            $monthly                                        =   MonthlyCheckingModel::join("employees as t1", "t1.id", "=", "monthly_checking_models.emp_id")
                                                                    ->join("resort_admins as t2", "t2.id", "=", "t1.Admin_Parent_id")
                                                                    ->join("resort_positions as t3", "t3.id", "=", "t1.Position_id")
                                                                    ->leftjoin("learning_programs as t4", "t4.id", "=", "monthly_checking_models.tranining_id")
                                                                    ->leftjoin("training_schedules as t5", "t5.training_id", "=", "monthly_checking_models.tranining_id")
                                                                    ->where("t1.resort_id", $this->resort_id)
                                                                    ->where("monthly_checking_models.id", $id)
                                                                    ->orderBy("id","desc")
                                                                    ->first(['monthly_checking_models.id as Parent_m_id','t4.name as traniningname','t2.first_name','t2.last_name','t2.id as ParentId','t1.Emp_id as OrignalEmp_id','t3.position_title as PositionName','monthly_checking_models.*','t5.created_by as manager_id']);
            // run-5: the employee themselves, their reporting chain, their department's HOD/EXCOM, or HR/GM.
            $visibleIds                                     =   $this->visibleEmpIds();
            if (!$monthly || ($visibleIds !== null && !in_array((int) $monthly->emp_id, $visibleIds, true))) {
                return response()->json(['success' => false, 'message' => 'Monthly check-in not found.'], 404);
            }
            $monthly->profileImg                            =   Common::getResortUserPicture($monthly->ParentId);

            
            $createdByName                                  =   Employee::join('resort_admins as ra', 'ra.id', '=', 'employees.Admin_Parent_id')
                                                                    ->join("resort_positions as rp", "rp.id", "=", "employees.Position_id")
                                                                    ->where('ra.id',$monthly->manager_id)
                                                                    ->first();
            $monthly->manager_name                          =   $createdByName ? $createdByName->first_name . ' ' . $createdByName->last_name : '';
            $monthly->position                              =   $createdByName ? $createdByName->position_title : '';

            $reviewRounds                                    =   MonthlyCheckinReview::where('monthly_checkin_id', $monthly->Parent_m_id)
                                                                    ->orderBy('round')
                                                                    ->get();
            $monthly->review_rounds                          =   $reviewRounds;
            $monthly->latest_review                          =   $reviewRounds->last();

            $response['status']                             =   true;
            $response['message']                            =   'Monthly Check-In Details fetched successfully';
            $response['monthly_check_detail']               =   $monthly;

            return response()->json($response);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function employeeConfirmMeeting(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        $validator = Validator::make($request->all(), [
            'meeting_id'                                    =>  'required',
            'status'                                        =>  'required',
        ]);

        if($validator->fails())
        {
            return response()->json(['success' => false,'errors' => $validator->errors()], 400);
        }

        $employee_id                                        =  $this->user->GetEmployee->id;
  
        try {
            $monthly                                        =   MonthlyCheckingModel::join("employees as t1", "t1.id", "=", "monthly_checking_models.emp_id")
                                                                    ->join("resort_admins as t2", "t2.id", "=", "t1.Admin_Parent_id")
                                                                    ->where('monthly_checking_models.id', $request->meeting_id)
                                                                    // ->where('monthly_checking_models.status','Pending')
                                                                    ->where('monthly_checking_models.emp_id',$employee_id)
                                                                    ->select('monthly_checking_models.*','t1.Admin_Parent_id','t2.first_name','t2.last_name')
                                                                    ->first();

            if (!$monthly) {
                return response()->json(['success' => false, 'message' => 'Meeting not found or already confirmed'], 200);
            }
            
            $createdByEmployeeId                            =   Employee::where('Admin_Parent_id',$monthly->created_by)->first();

            if ($monthly->approval_status === 'rejected' || $monthly->finalized_at) {
                return response()->json(['success' => false, 'message' => 'This check-in has already been ' . ($monthly->finalized_at ? 'finalized' : 'rejected') . '.'], 200);
            }
            // One flow (rule 8): confirming on the phone is the employee's approval.
            $updated                                        =   MonthlyCheckingModel::where('resort_id', $this->resort_id)->where('id', $monthly->id)->first();
            $updated->status                                =   'Confirm';
            if ($updated->approval_status !== 'approved') {
                $updated->approval_status                   =   'approved';
                $updated->approved_at                       =   now();
            }
            $updated->save();
    
            $msg                                            =   'Meeting Confirm by '.$monthly->first_name.' for Monthly Check-In';
            $title                                          =   'Monthly check-in Meeting Confirm';
            $ModuleName                                     =   'Performance';
            // Was pairing sendMobileNotification with a separate
            // nofitication(type 10)+event call — double DB row, double
            // push. notifyEmployees() does both exactly once.
            Common::notifyEmployees(
                $this->resort_id,
                array_filter([optional($createdByEmployeeId)->id]),
                $title,
                $msg,
                $ModuleName,
                $monthly->id
            );

            $response['status']                             =   true;
            $response['message']                            =   'Monthly Check-In meeting confirmed successfully';

            return response()->json($response);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function postMeetingEmployeeComment(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        $validator = Validator::make($request->all(), [
            'meeting_id'                                    =>  'required',
            'employee_comment'                              =>  'required',
        ]);

        if($validator->fails())
        {
            return response()->json(['success' => false,'errors' => $validator->errors()], 400);
        }

        $employee_id                                        =  $this->user->GetEmployee->id;
  
        try {
            $monthly                                        =   MonthlyCheckingModel::where('id',$request->meeting_id)
                                                                    ->where('status','Conducted')
                                                                    ->where('emp_id',$employee_id)
                                                                    ->first();
            if (!$monthly) {
                return response()->json(['success' => false, 'message' => 'Meeting not found or not in Conducted status'], 200);
            }
            
            $monthly->employee_comment                      =   $request->employee_comment;
            $monthly->save();

            // Manager who created/scheduled this meeting was never told
            // the employee replied — same "notify the meeting creator"
            // pattern as employeeConfirmMeeting() above, using
            // notifyEmployees() (single DB row + single push per recipient).
            $createdByEmployeeId                            =   Employee::where('Admin_Parent_id',$monthly->created_by)->first();
            if ($createdByEmployeeId) {
                Common::notifyEmployees(
                    $this->resort_id,
                    [$createdByEmployeeId->id],
                    'Monthly Check-In Employee Comment',
                    'Employee comment added by '.$this->user->first_name.' '.$this->user->last_name.' for Monthly Check-In',
                    'Performance',
                    $monthly->id
                );
            }

            $response['status']                             =   true;
            $response['message']                            =   'Employee comment submitted successfully';

            return response()->json($response);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * Employee's Acknowledge/Decline response to the current Area of
     * Improvement round. Only the latest round can be responded to —
     * earlier rounds are locked/read-only once a later round exists.
     */
    public function employeeReviewResponse(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        $validator = Validator::make($request->all(), [
            'monthly_checkin_id'                            =>  'required',
            'action'                                        =>  'required|in:Acknowledged,Declined',
            'comment'                                        =>  'required',
            'reason'                                         =>  'required_if:action,Declined',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $employee_id                                        =   $this->user->GetEmployee->id;

        try {
            $monthly                                        =   MonthlyCheckingModel::where('id', $request->monthly_checkin_id)
                                                                    ->where('resort_id', $this->resort_id)
                                                                    ->where('emp_id', $employee_id)
                                                                    ->first();
            if (!$monthly) {
                return response()->json(['success' => false, 'message' => 'Check-in not found'], 200);
            }

            $latestRound                                    =   MonthlyCheckinReview::where('monthly_checkin_id', $monthly->id)
                                                                    ->orderBy('round', 'desc')
                                                                    ->first();
            if (!$latestRound || $latestRound->employee_response !== 'Pending') {
                return response()->json(['success' => false, 'message' => 'No review is currently awaiting your response'], 200);
            }

            DB::beginTransaction();
            $latestRound->update([
                'employee_comment'                          =>  $request->comment,
                'employee_response'                         =>  $request->action,
                'decline_reason'                             =>  $request->action === 'Declined' ? $request->reason : null,
                'responded_at'                               =>  now(),
            ]);
            DB::commit();

            // Same "notify the check-in's initiating HOD" pattern as
            // postMeetingEmployeeComment() above — created_by is
            // resort_admins.id, resolve to the employees.id notifyEmployees()
            // requires before sending.
            try {
                $hodEmployee                                =   Employee::where('Admin_Parent_id', $monthly->created_by)->first();
                if ($hodEmployee) {
                    Common::notifyEmployees(
                        $this->resort_id,
                        [$hodEmployee->id],
                        'Monthly Check-In Review '.$request->action,
                        $this->user->first_name.' '.$this->user->last_name.' has '.strtolower($request->action).' the Area of Improvement review'.($request->action === 'Declined' ? ': '.$request->reason : '.'),
                        'Performance',
                        $monthly->id,
                        'monthly-checkin-review'
                    );
                }
            } catch (\Throwable $e) {
                \Log::warning('employeeReviewResponse notify failed: '.$e->getMessage());
            }

            $response['status']                             =   true;
            $response['message']                            =   'Response submitted successfully';

            return response()->json($response);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function monthlyCheckInHistory()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            // Was every resort's check-ins (no resort filter). Now: this resort; HR/GM all of it, HOD/EXCOM their
            // department, everyone else themselves and their reports.
            $visibleIds = $this->visibleEmpIds();
            $employeeMonthlyCheckings                       =   MonthlyCheckingModel::select('id','emp_id','Checkin_id','date_discussion','start_time','end_time','Meeting_Place','Area_of_Discussion','Area_of_Improvement','Time_Line','comment','employee_comment','status')
                                                                ->where('resort_id', $this->resort_id)
                                                                ->when($visibleIds !== null, fn ($q) => $q->whereIn('emp_id', $visibleIds ?: [0]))
                                                                ->with(['employee:id,Admin_Parent_id,Position_id','employee.resortAdmin:id,first_name,last_name,profile_picture','employee.position:id,position_title'])
                                                                ->orderBy('emp_id')
                                                                ->whereIn('status',['Conducted','Rescheduled'])
                                                                ->orderBy('date_discussion', 'desc')
                                                                ->get()
                                                                ->groupBy('emp_id') ->map(function ($items) {
                                                                    $employee = $items->first()->employee;
                                                            
                                                                    return [
                                                                        'emp_id'                        => $employee->id,
                                                                        'first_name'                    => $employee->resortAdmin->first_name,
                                                                        'last_name'                     =>  $employee->resortAdmin->last_name,
                                                                        'postion'                       =>  $employee->position->position_title,
                                                                        'profile_picture'               =>  Common::getResortUserPicture( $employee->resortAdmin->id),
                                                                        'checkins' => $items->map(function ($checkin) {
                                                                            return [
                                                                                'id'                    => $checkin->id,
                                                                                'date_discussion'       => $checkin->date_discussion,
                                                                                'start_time'            => $checkin->start_time,
                                                                                'end_time'              => $checkin->end_time,
                                                                                'Area_of_Discussion'    => $checkin->Area_of_Discussion,
                                                                                'status'                => $checkin->status,
                                                                            ];
                                                                        })->values()
                                                                    ];
                                                                })->values(); // To get a clean array instead of a collection with keys

            $response['status']                             =   true;
            $response['message']                            =   'History Fetched Successfully';
            $response['history_data']                       =   $employeeMonthlyCheckings;

            return response()->json($response);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }

    }

    /**
     * POST monthlycheckin/employee-approve-request — mobile equivalent of
     * Performance\MonthlyCheckingController::employeeApprove() (web-only
     * before this, which is why "Approval Required" pushes had nowhere to
     * lead on the app). Same authorization/status-transition logic.
     */
    public function employeeApproveRequest(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'meeting_id' => 'required',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $employee_id = $this->user->GetEmployee->id;

        try {
            $checkin = MonthlyCheckingModel::where('resort_id', $this->resort_id)->find($request->meeting_id);
            if (!$checkin) {
                return response()->json(['success' => false, 'message' => 'Check-in not found'], 200);
            }
            if ($checkin->emp_id != $employee_id) {
                return response()->json(['success' => false, 'message' => 'You are not authorized to approve this request'], 200);
            }
            if ($checkin->approval_status !== 'pending') {
                return response()->json(['success' => false, 'message' => 'This request has already been ' . $checkin->approval_status], 200);
            }

            $checkin->approval_status = 'approved';
            $checkin->approved_at = now();
            $checkin->status = 'Confirm';
            $checkin->save();

            $title      = 'Monthly Check-In Approved';
            $msg        = $this->user->first_name . ' ' . $this->user->last_name . ' has approved the monthly check-in scheduled on ' . Common::formatDate($checkin->date_discussion) . '.';
            $ModuleName = 'Performance';

            // created_by is a resort_admins.id (set in MonthlyCheckingModel::boot()),
            // not an employees.id — passing it straight through silently
            // notified whichever unrelated employee happened to share that
            // numeric id instead of the actual creator.
            $creatorEmployee = Employee::where('Admin_Parent_id', $checkin->created_by)->first();
            if ($creatorEmployee) {
                event(new ResortNotificationEvent(
                    Common::nofitication($this->resort_id, 10, $title, $msg, $checkin->id, $creatorEmployee->id, $ModuleName)
                ));
                Common::sendMobileNotification(
                    $this->resort_id, 2, null, null, $title, $msg, $ModuleName, [$creatorEmployee->id], $checkin->id, true, 'monthly-checkin-approved'
                );
            }

            return response()->json(['status' => true, 'message' => 'Check-in approved']);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * POST monthlycheckin/employee-reject-request — mobile equivalent of
     * Performance\MonthlyCheckingController::employeeReject().
     */
    public function employeeRejectRequest(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'meeting_id' => 'required',
            'reason'     => 'required|string|max:1000',
        ], [
            'reason.required' => 'Please provide a reason for rejection.',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $employee_id = $this->user->GetEmployee->id;

        try {
            $checkin = MonthlyCheckingModel::where('resort_id', $this->resort_id)->find($request->meeting_id);
            if (!$checkin) {
                return response()->json(['success' => false, 'message' => 'Check-in not found'], 200);
            }
            if ($checkin->emp_id != $employee_id) {
                return response()->json(['success' => false, 'message' => 'You are not authorized to reject this request'], 200);
            }
            if ($checkin->approval_status !== 'pending') {
                return response()->json(['success' => false, 'message' => 'This request has already been ' . $checkin->approval_status], 200);
            }

            $checkin->approval_status = 'rejected';
            $checkin->rejected_at = now();
            $checkin->employee_rejection_reason = $request->reason;
            $checkin->save();

            $title      = 'Monthly Check-In Rejected';
            $msg        = $this->user->first_name . ' ' . $this->user->last_name . ' has rejected the monthly check-in. Reason: ' . $request->reason;
            $ModuleName = 'Performance';

            // created_by is a resort_admins.id, not an employees.id — see
            // the same fix in employeeApproveRequest() above.
            $creatorEmployee = Employee::where('Admin_Parent_id', $checkin->created_by)->first();
            if ($creatorEmployee) {
                event(new ResortNotificationEvent(
                    Common::nofitication($this->resort_id, 10, $title, $msg, $checkin->id, $creatorEmployee->id, $ModuleName)
                ));
                Common::sendMobileNotification(
                    $this->resort_id, 2, null, null, $title, $msg, $ModuleName, [$creatorEmployee->id], $checkin->id, true, 'monthly-checkin-rejected'
                );
            }

            return response()->json(['status' => true, 'message' => 'Check-in rejected']);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

}

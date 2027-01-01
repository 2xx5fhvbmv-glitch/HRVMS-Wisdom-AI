<?php

namespace App\Http\Controllers\Resorts\Survey;
use DB;
use Excel;
use Carbon\Carbon;
use App\Helpers\Common;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Employee;
use App\Models\ResortDepartment;
use App\Models\ParentSurvey;
use App\Models\SurveyQuestion;
use App\Models\SurveyEmployee;
use App\Events\ResortNotificationEvent;
use App\Exports\SurveyResultExport;
use App\Models\SurveyResult;
use Illuminate\Support\Facades\Http;
use App\Exports\SurveyDownloadQuestionAndAns;
use Barryvdh\DomPDF\Facade\Pdf;
class SurveyController extends Controller
{
    protected $resort;
    protected $underEmp_id=[];
    protected $newdates =[];

    public function __construct()
    {
        $this->resort = $resortId = auth()->guard('resort-admin')->user();
        if(!$this->resort) return;
        if($this->resort->GetEmployee)
        {
           $reporting_to = $this->resort->GetEmployee->id;
        }

        $this->newdates[]= Carbon::today()->format('Y-m-d');
        for($i=1; $i<=2; $i++)
        {
            $this->newdates[] =  Carbon::today()->addDays($i)->format('Y-m-d');
        }
    }

    /**
     * Whether the current viewer is allowed to see respondent identities for
     * Confidential surveys. Restricted to super-admins, HR (rank 3), and GM
     * (rank 8). L&D leadership USED to be in this set but was removed at the
     * client's request — the UI copy on create/results no longer advertises
     * it, and the backend now matches.
     * Anonymous surveys are NEVER de-masked, even for privileged viewers.
     */
    // Moved to Common::canAccessSurveyResults() (R-01) — SurveyReportController
    // needs the identical rule now; delegates so both can't drift apart.
    private function isPrivilegedSurveyViewer(): bool
    {
        if (!$this->resort) return false;
        return Common::canAccessSurveyResults($this->resort->GetEmployee ?? null)
            || ($this->resort->type ?? null) === 'super'
            || ($this->resort->is_master_admin ?? 0);
    }

    /**
     * Resolve effective visibility flag for a survey's respondent identities.
     *  - 'Neutral'      → always visible
     *  - 'Confidential' → visible only to privileged viewers
     *  - 'Anonymous'    → never visible (even to privileged viewers)
     */
    private function canSeeRespondentIdentity(?string $privacy): bool
    {
        if ($privacy === 'Anonymous') return false;
        if ($privacy === 'Confidential') return $this->isPrivilegedSurveyViewer();
        return true; // Neutral or anything unrecognised defaults to visible.
    }

    /**
     * SV-04: create/edit/publish/close/delete/notify actions are HR-only.
     * Deliberately narrower than isPrivilegedSurveyViewer() (HR + GM), which
     * gates *viewing* results — the decided role rules have GM able to see
     * results (including Confidential names) but never able to
     * create/edit/delete/publish a survey.
     */
    /** Survey rule 3: Anonymous answers stay hidden until this many people have answered. */
    private const ANONYMOUS_MIN_RESPONSES = 5;

    private function isSurveyManager(): bool
    {
        if (!$this->resort) return false;
        if (($this->resort->type ?? null) === 'super' || ($this->resort->is_master_admin ?? 0)) {
            return true;
        }
        $emp = $this->resort->GetEmployee ?? null;
        if (!$emp) return false;

        // Survey rule 1 (H1): the HR Director (EXCOM, rank 1) and HR Head (HOD, rank 2) of the HR
        // department manage surveys. Other HR staff and the GM only read results.
        return in_array((int) ($emp->rank ?? 0), [1, 2], true) && Common::isHRDepartment($emp->Dept_id ?? null);
    }

    /**
     * Rule 6 checklist for publishing (M2/N3): the first missing item, or null. A draft only needs a title.
     * $empIds are the participants already cut to the organization.
     */
    private function publishChecklistError(Request $request, array $empIds): ?string
    {
        if (trim((string) $request->survey_title) === '') {
            return 'Please enter a survey title.';
        }
        if ($request->Status !== 'Publish') {
            return null;
        }
        try {
            $start = Carbon::createFromFormat('!d/m/Y', (string) $request->startDate);
            $end = Carbon::createFromFormat('!d/m/Y', (string) $request->endDate);
        } catch (\Throwable $e) {
            return 'Please choose a start date and an end date.';
        }
        if ($start->lt(Carbon::today())) {
            return 'The start date cannot be in the past.';
        }
        if ($end->lt($start)) {
            return 'The end date cannot be before the start date.';
        }
        $count = 0;
        foreach ((array) $request->AddQuestion as $type => $questions) {
            foreach ((array) $questions as $qIndex => $texts) {
                foreach ((array) $texts as $text) {
                    if (trim((string) $text) === '') {
                        return 'Every question needs its text.';
                    }
                    $count++;
                    $options = $type === 'multiple' ? ($request->CheckBoxOption[$qIndex] ?? []) : ($type === 'radio' ? ($request->RadioOption[$qIndex] ?? []) : null);
                    if ($options !== null && count(array_filter(array_map('trim', (array) $options), 'strlen')) < 2) {
                        return 'Every choice question needs at least 2 options.';
                    }
                }
            }
        }
        if ($count === 0) {
            return 'Please add at least one question.';
        }
        if (empty($empIds)) {
            return 'Please select at least one participant.';
        }
        return null;
    }

    /**
     * SV-01: deterministic, invite-order-independent ordinal assignment for
     * masked respondent labels. Sorts by a hash of (survey id, respondent
     * key, app key) so a given respondent's "#N" has no relation to invite/
     * insertion order, but — unlike a plain shuffle() — stays the same
     * across repeated views/exports of the same survey.
     */
    private function stableMaskOrdinals($surveyId, $keys): array
    {
        $secret = config('app.key');
        $sorted = collect($keys)->values()->unique()->sort(function ($a, $b) use ($surveyId, $secret) {
            return strcmp(
                hash('sha256', $surveyId . '|' . $a . '|' . $secret),
                hash('sha256', $surveyId . '|' . $b . '|' . $secret)
            );
        })->values();

        $map = [];
        foreach ($sorted as $ordinal => $key) {
            $map[$key] = $ordinal + 1;
        }
        return $map;
    }
    public function index()
    {
        // Survey rule 1: only the HR Director / HR Head (and the master admin) get the create form.
        if (!$this->isSurveyManager()) {
            return abort(403, 'Only the HR Director and HR Head can create surveys.');
        }
        $emp = Employee::join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")
                            ->join('resort_positions as t2', "t2.id", "=", "employees.Position_id")
                            ->select(
                                't1.id as Parentid',
                                't1.first_name',
                                't1.last_name',
                                't1.profile_picture',
                                'employees.id as emp_id',
                                'employees.Emp_id as EmployeeId',
                                't2.position_title',
                            )
                            ->groupBy('employees.id')
                            ->where("t1.resort_id", $this->resort->resort_id)
                            
                            ->get()
                            ->map(function ($item) {
                                // dd(base64_encode($item->emp_id));
                                $item->Emp_id = base64_encode($item->emp_id);
                                $item->EmployeeName = ucfirst($item->first_name . ' ' . $item->last_name);
                                $item->Position = ucfirst($item->position_title);
                                $item->profileImg = Common::getResortUserPicture($item->Parentid);
                                return $item;
                            });
        $ResortDepartment = ResortDepartment::where('resort_id', $this->resort->resort_id)->get();

        $page_title = "Create Survey";
        $editMode = false;
        $editData = null;
        return view('resorts.Survey.SurveyPages.create',compact('emp','page_title','ResortDepartment','editMode','editData'));
    }

    /**
     * Resume editing an existing draft survey. Reuses the create view but
     * passes $editMode + $editData so the form prefills + posts to the update
     * endpoint instead of store. Only SaveAsDraft surveys are editable.
     */
    public function SurveyEdit($id)
    {
        if (Common::checkRouteWisePermission('Survey.Surveylist', config('settings.resort_permissions.create')) == false) {
            return abort(403, 'Unauthorized access');
        }
        if (!$this->isSurveyManager()) {
            return abort(403, 'Only the HR Director and HR Head can edit surveys.');
        }

        $rawId = base64_decode($id);
        $survey = ParentSurvey::where('id', $rawId)
            ->where('resort_id', $this->resort->resort_id)
            ->where('Status', 'SaveAsDraft')
            ->first();

        if (!$survey) {
            return redirect()->route('Survey.DarftSurvey')->with('error', 'Draft survey not found.');
        }

        $emp = Employee::join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")
            ->join('resort_positions as t2', "t2.id", "=", "employees.Position_id")
            ->select(
                't1.id as Parentid',
                't1.first_name',
                't1.last_name',
                't1.profile_picture',
                'employees.id as emp_id',
                'employees.Emp_id as EmployeeId',
                't2.position_title',
            )
            ->groupBy('employees.id')
            ->where("t1.resort_id", $this->resort->resort_id)
            ->get()
            ->map(function ($item) {
                $item->Emp_id = base64_encode($item->emp_id);
                $item->EmployeeName = ucfirst($item->first_name . ' ' . $item->last_name);
                $item->positionName = ucfirst($item->position_title ?? '');
                $item->Position = ucfirst($item->position_title ?? '');
                $item->profileImg = Common::getResortUserPicture($item->Parentid);
                return $item;
            });
        $ResortDepartment = ResortDepartment::where('resort_id', $this->resort->resort_id)->get();

        $questions = SurveyQuestion::where('Parent_survey_id', $rawId)->get()->map(function ($q) {
            return [
                'text'        => $q->Question_Text,
                'type'        => $q->Question_Type,            // 'Text' | 'Multi-Choice' | 'Single-Choice' | 'Rating'
                'compulsory'  => $q->Question_Complusory === 'yes',
                'options'     => $q->Total_Option_Json ? json_decode($q->Total_Option_Json, true) : [],
            ];
        })->values();

        $participantIds = SurveyEmployee::where('Parent_survey_id', $rawId)
            ->pluck('Emp_id')
            ->map(fn($eid) => base64_encode($eid))
            ->values();

        $reminderArr = [];
        if (!empty($survey->Reminder_notification)) {
            $reminderArr = array_filter(array_map('trim', explode(',', $survey->Reminder_notification)));
        }

        $editData = [
            'id'                  => $id,
            'title'               => $survey->Surevey_title,
            'start_date'          => $survey->Start_date ? date('d/m/Y', strtotime($survey->Start_date)) : '',
            'end_date'            => $survey->End_date ? date('d/m/Y', strtotime($survey->End_date)) : '',
            'recurring_survey'    => $survey->Recurring_survey,
            'reminder'            => $reminderArr,
            'min_response'        => $survey->Min_response,
            'allow_edit'          => $survey->Allow_edit === 'yes',
            'survey_privacy_type' => $survey->survey_privacy_type,
            'participant_ids'     => $participantIds,
            'questions'           => $questions,
        ];

        $page_title = "Edit Survey";
        $editMode = true;
        return view('resorts.Survey.SurveyPages.create', compact('emp', 'page_title', 'ResortDepartment', 'editMode', 'editData'));
    }

    /**
     * Update an existing draft survey. Mirrors SaveSurvey() but updates the
     * parent row in place and rebuilds questions + participants from scratch.
     */
    public function UpdateSurvey(Request $request, $id)
    {
        // SV-04: create/edit/publish is HR-only.
        if (!$this->isSurveyManager()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
        }

        $request->validate([
            'survey_privacy_type' => 'required|in:Neutral,Confidential,Anonymous',
            // H5 / rule 7: only the real statuses — a survey is saved as a draft or published.
            'Status' => 'required|in:SaveAsDraft,Publish',
            'survey_title' => 'required|string|max:191',
        ]);

        $rawId = base64_decode($id);

        DB::beginTransaction();
        try {
            $survey = ParentSurvey::where('id', $rawId)
                ->where('resort_id', $this->resort->resort_id)
                ->first();

            if (!$survey) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Survey not found.'], 404);
            }
            // Only drafts can be edited; once published they are locked.
            if ($survey->Status !== 'SaveAsDraft') {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Only draft surveys can be edited.'], 403);
            }

            $survey_privacy_type = $request->survey_privacy_type;
            $startDate  = Carbon::createFromFormat('d/m/Y', $request->startDate)->format('Y-m-d');
            $endDate    = Carbon::createFromFormat('d/m/Y', $request->endDate)->format('Y-m-d');

            $recurring_survey = $request->recurring_survey;
            $reminderNotification = $request->reminderNotification;
            if (is_array($reminderNotification)) {
                $reminderNotification = implode(',', array_filter($reminderNotification));
            }
            $reminderNotification = $reminderNotification ?? '';
            $minimum_responses = $request->minimum_responses ?? 0;
            $surevey_editable = isset($request->surevey_editable) ? 'yes' : 'No';

            $Emp_id = $request->Emp_id;
            if (!is_array($Emp_id)) {
                $Emp_id = $Emp_id ? [$Emp_id] : [];
            }
            if (empty($Emp_id) && $request->selectParticipants === 'Everyone') {
                $Emp_id = Employee::join('resort_admins as ra', 'ra.id', '=', 'employees.Admin_Parent_id')
                    ->where('ra.resort_id', $this->resort->resort_id)
                    ->where('employees.status', 'Active') // rule 6: "Everyone" = active employees
                    ->pluck('employees.id')
                    ->map(fn($eid) => base64_encode($eid))
                    ->values()
                    ->toArray();
            }
            // Guard against an explicitly-supplied Emp_id belonging to another
            // resort's employee (the "Everyone" branch above is already
            // resort-scoped, so this is a no-op for that path).
            $resortEmpIds = Employee::join('resort_admins as ra', 'ra.id', '=', 'employees.Admin_Parent_id')
                ->where('ra.resort_id', $this->resort->resort_id)
                ->pluck('employees.id')
                ->all();
            $Emp_id = array_values(array_filter($Emp_id, function ($e) use ($resortEmpIds) {
                return in_array((int) base64_decode($e), $resortEmpIds, true);
            }));
            if (empty($Emp_id)) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Please select at least one participant.'], 422);
            }
            if ($checklist = $this->publishChecklistError($request, $Emp_id)) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => $checklist], 422);
            }

            $survey->update([
                'Surevey_title'        => $request->survey_title,
                'Start_date'           => $startDate,
                'End_date'             => $endDate,
                'Recurring_survey'     => $recurring_survey,
                'Reminder_notification'=> $reminderNotification,
                'Min_response'         => $minimum_responses,
                'Allow_edit'           => $surevey_editable,
                'Status'               => $request->Status,
                'survey_privacy_type'  => $survey_privacy_type,
            ]);

            // Wipe & rebuild children — simpler than diffing.
            SurveyQuestion::where('Parent_survey_id', $survey->id)->delete();
            SurveyEmployee::where('Parent_survey_id', $survey->id)->delete();

            if (!empty($request->AddQuestion)) {
                foreach ($request->AddQuestion as $type => $questions) {
                    foreach ($questions as $qIndex => $questionArray) {
                        foreach ($questionArray as $questionText) {
                            $question_is_required = 'no';
                            if (!empty($request->AddquestionReq) && array_key_exists($qIndex, $request->AddquestionReq)) {
                                $question_is_required = $request->AddquestionReq[$qIndex][0] == 'on' ? 'yes' : 'no';
                            }
                            $ots = null;
                            if ($type == "multiple" && !empty($request->CheckBoxOption) && array_key_exists($qIndex, $request->CheckBoxOption)) {
                                $ots = json_encode($request->CheckBoxOption[$qIndex]);
                                $questionType = "Multi-Choice";
                            } elseif ($type == "radio" && !empty($request->RadioOption) && array_key_exists($qIndex, $request->RadioOption)) {
                                $ots = json_encode($request->RadioOption[$qIndex]);
                                $questionType = "Single-Choice";
                            } elseif ($type == "Rating") {
                                $questionType = "Rating";
                            } else {
                                $questionType = "Text";
                            }

                            SurveyQuestion::create([
                                "Parent_survey_id"     => $survey->id,
                                "Question_Text"        => $questionText,
                                "Question_Type"        => $questionType,
                                "type"                 => $questionType,
                                "Total_Option_Json"    => $ots,
                                "Question_Complusory"  => $question_is_required,
                            ]);
                        }
                    }
                }
            }

            // This is also how a drafted survey gets published (Status flips
            // Draft -> Publish here) — previously this loop never notified
            // anyone at all, so participants had no way to learn about a
            // survey that had just gone live via an edit rather than the
            // initial create flow.
            $notifyParticipants = $request->Status === 'Publish';
            $notificationTitle = ' Survey Request';
            // Mobile notification bodies render as plain text, not markdown
            // — **bold** syntax was showing up as literal asterisks on the
            // notification list instead of being rendered.
            $notificationMessage = "Survey request for '{$survey->Surevey_title}' has been submitted for feedback. "
                . "Dates: " . Common::formatDate($startDate) . " to " . Common::formatDate($endDate) . ". "
                . "Please participate in the survey. If you have already participated, kindly ignore this message.";
            foreach ($Emp_id as $e) {
                $employeeId = (int) base64_decode($e);
                if ($employeeId <= 0) continue;
                SurveyEmployee::create(["Emp_id" => $employeeId, "Parent_survey_id" => (int) $survey->id]);

                if ($notifyParticipants) {
                    try {
                        event(new ResortNotificationEvent(Common::nofitication(
                            $this->resort->resort_id,
                            10,
                            $notificationTitle,
                            $notificationMessage,
                            0,
                            $employeeId,
                            'Survey'
                        )));
                    } catch (\Exception $notificationException) {
                        \Log::warning('Survey notification failed for employee ' . $employeeId . ': ' . $notificationException->getMessage());
                    }
                    try {
                        Common::sendMobileNotification(
                            $this->resort->resort_id,
                            2,
                            null,
                            null,
                            trim($notificationTitle),
                            $notificationMessage,
                            'Survey',
                            [$employeeId],
                            $survey->id,
                            true,
                            'survey-assigned',
                        );
                    } catch (\Exception $pushException) {
                        \Log::warning('Survey mobile push failed for employee ' . $employeeId . ': ' . $pushException->getMessage());
                    }
                }
            }

            DB::commit();
            $route = route('Survey.view', base64_encode($survey->id));
            return response()->json(['success' => true, 'message' => 'Survey updated successfully.', 'msg' => 'Survey updated successfully.', 'route' => $route], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("Survey UpdateSurvey: " . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            $message = config('app.debug') ? $e->getMessage() : 'Failed to update survey. Please try again.';
            return response()->json(['success' => false, 'message' => $message], 500);
        }
    }

    /**
     * Get all resort employees for survey "Everyone" participant selection (same format as create list).
     */
    public function getSurveyAllEmployees(Request $request)
    {
        $emp = Employee::join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
            ->join('resort_positions as t2', 't2.id', '=', 'employees.Position_id')
            ->where('t1.resort_id', $this->resort->resort_id)
            ->select(
                't1.id as Parentid',
                't1.first_name',
                't1.last_name',
                't1.profile_picture',
                'employees.id as emp_id',
                'employees.Emp_id as EmployeeId',
                't2.position_title',
            )
            ->groupBy('employees.id')
            ->get()
            ->map(function ($item) {
                $item->Emp_id = base64_encode($item->emp_id);
                $item->EmployeeName = ucfirst($item->first_name . ' ' . $item->last_name);
                $item->positionName = ucfirst($item->position_title ?? '');
                $item->profileImg = Common::getResortUserPicture($item->Parentid);
                return $item;
            });
        return response()->json(['success' => true, 'data' => $emp], 200);
    }

    public function SaveSurvey(Request $request)
    {
        // SV-04: create/edit/publish is HR-only.
        if (!$this->isSurveyManager()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
        }

        $request->validate([
            'survey_privacy_type' => 'required|in:Neutral,Confidential,Anonymous',
            // H5 / rule 7: only the real statuses — a survey is saved as a draft or published.
            'Status' => 'required|in:SaveAsDraft,Publish',
            'survey_title' => 'required|string|max:191',
        ]);

        DB::beginTransaction();
        try
        {
                $selectParticipants = $request->selectParticipants;
                $survey_privacy_type = $request->survey_privacy_type;
                $startDate  = Carbon::createFromFormat('d/m/Y', $request->startDate)->format('Y-m-d');
                $endDate  = Carbon::createFromFormat('d/m/Y', $request->endDate)->format('Y-m-d');

                $recurring_survey  = $request->recurring_survey;
                $reminderNotification = $request->reminderNotification;
                if (is_array($reminderNotification)) {
                    $reminderNotification = implode(',', array_filter($reminderNotification));
                }
                $reminderNotification = $reminderNotification ?? '';
                $minimum_responses = $request->minimum_responses ?? 0;
                $surevey_editable = isset($request->surevey_editable)  ?  'yes' : 'No';
                $CheckBoxOption = $request->CheckBoxOption;
                $RadioOption = $request->RadioOption;

                $Emp_id = $request->Emp_id;
                if (!is_array($Emp_id)) {
                    $Emp_id = $Emp_id ? [$Emp_id] : [];
                }
                if (empty($Emp_id) && $request->selectParticipants === 'Everyone') {
                    $Emp_id = Employee::join('resort_admins as ra', 'ra.id', '=', 'employees.Admin_Parent_id')
                        ->where('ra.resort_id', $this->resort->resort_id)
                        ->where('employees.status', 'Active') // rule 6: "Everyone" = active employees
                        ->pluck('employees.id')
                        ->map(fn($id) => base64_encode($id))
                        ->values()
                        ->toArray();
                }
                // Guard against an explicitly-supplied Emp_id belonging to
                // another resort's employee (the "Everyone" branch above is
                // already resort-scoped, so this is a no-op for that path).
                $resortEmpIds = Employee::join('resort_admins as ra', 'ra.id', '=', 'employees.Admin_Parent_id')
                    ->where('ra.resort_id', $this->resort->resort_id)
                    ->pluck('employees.id')
                    ->all();
                $Emp_id = array_values(array_filter($Emp_id, function ($e) use ($resortEmpIds) {
                    return in_array((int) base64_decode($e), $resortEmpIds, true);
                }));
                if (empty($Emp_id)) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => 'Please select at least one participant.'], 422);
                }
                if ($checklist = $this->publishChecklistError($request, $Emp_id)) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => $checklist], 422);
                }

                $survey =ParentSurvey::create(["resort_id"=>$this->resort->resort_id,
                                            "Surevey_title"=>$request->survey_title,
                                            "Start_date" =>$startDate,
                                            "End_date" =>$endDate, 
                                            "Recurring_survey"=> $recurring_survey,        
                                            "Reminder_notification"=>$reminderNotification,
                                            "Min_response"=>  $minimum_responses,
                                            "Allow_edit"=>  $surevey_editable,
                                            "Status"=>  $request->Status,
                                            'survey_privacy_type'=>$survey_privacy_type
                                    ]);

                if (!empty($request->AddQuestion)) 
                {
                    foreach ($request->AddQuestion as $type => $questions) 
                    { 
                        foreach ($questions as $qIndex => $questionArray) 
                        {
                            foreach ($questionArray as $questionText) 
                            {
                
                                // Determine if the question is required
                                $question_is_required = 'no';
                                if (!empty($request->AddquestionReq) && array_key_exists($qIndex, $request->AddquestionReq)) 
                                {
                                    $question_is_required = $request->AddquestionReq[$qIndex][0] == 'on' ? 'yes' : 'no';
                                }
                                $ots = null;
                                if ($type == "multiple" && !empty($request->CheckBoxOption) && array_key_exists($qIndex, $request->CheckBoxOption)) 
                                {
                                    $ots = json_encode($request->CheckBoxOption[$qIndex]);
                                    $questionType = "Multi-Choice";
                                }
                                elseif ($type == "radio" && !empty($request->RadioOption) && array_key_exists($qIndex, $request->RadioOption)) 
                                {
                                    $ots = json_encode($request->RadioOption[$qIndex]);
                                    $questionType = "Single-Choice";
                                } 
                                elseif ($type == "Rating") 
                                {
                                    $questionType = "Rating";
                                }
                                else
                                {
                                    $questionType = "Text";
                                }
                
                                // Store the question in the database
                                SurveyQuestion::create([
                                    "Parent_survey_id" => $survey->id,
                                    "Question_Text" => $questionText,
                                    "Question_Type" => $questionType,
                                    "type" => $questionType,
                                    "Total_Option_Json" => $ots,
                                    "Question_Complusory" => $question_is_required,
                                ]);
                            }
                        }
                    }
                }
                

                $notificationTitle = ' Survey Request';
                $notificationMessage = "Survey request for '{$survey->Surevey_title}' has been submitted for feedback. "
                    . "Dates: " . Common::formatDate($startDate) . " to " . Common::formatDate($endDate) . ". "
                    . "Please participate in the survey. If you have already participated, kindly ignore this message.";
        
                $moduleName = "Survey";
                foreach($Emp_id as $e)
                {
                    $employeeId = (int) base64_decode($e);
                    if ($employeeId <= 0) {
                        continue;
                    }
                    SurveyEmployee::create(["Emp_id" => $employeeId, "Parent_survey_id" => (int) $survey->id]);

                    // H4 / rule 5: a draft is silent; participants are told when HR publishes.
                    if ($request->Status !== 'Publish') {
                        continue;
                    }

                    try {
                        event(new ResortNotificationEvent(Common::nofitication(
                            $this->resort->resort_id,
                            10,
                            $notificationTitle,
                            $notificationMessage,
                            0,
                            $employeeId,
                            'Survey'
                        )));
                    } catch (\Exception $notificationException) {
                        \Log::warning('Survey notification failed for employee ' . $employeeId . ': ' . $notificationException->getMessage());
                    }

                    // nofitication(type=10) above only pushes over the
                    // websocket/real-time service (NOTIFICATION_URL) — it
                    // never reaches the mobile app via FCM, so employees got
                    // no push when assigned a new survey. skipDbInsert=true
                    // reuses the ResortNotification row nofitication() just
                    // created instead of inserting a duplicate.
                    try {
                        Common::sendMobileNotification(
                            $this->resort->resort_id,
                            2,
                            null,
                            null,
                            trim($notificationTitle),
                            $notificationMessage,
                            'Survey',
                            [$employeeId],
                            $survey->id,
                            true,
                            'survey-assigned',
                        );
                    } catch (\Exception $pushException) {
                        \Log::warning('Survey mobile push failed for employee ' . $employeeId . ': ' . $pushException->getMessage());
                    }
                }
            DB::commit();
            $route = route('Survey.view', base64_encode($survey->id));
            return response()->json(['success' => true, 'message' => 'Survey saved successfully.', 'msg' => 'Survey saved successfully.', 'route' => $route], 200);
        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("Survey SaveSurvey: " . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            $message = config('app.debug') ? $e->getMessage() : 'Failed to save survey. Please try again.';
            return response()->json(['success' => false, 'message' => $message], 500);
        }

     
    }

    public function SurveyView($id)
    {
         if(Common::checkRouteWisePermission('Survey.Surveylist',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized access');
        }

        $id = base64_decode($id);

        // M4: LEFT joins — a survey created by the master admin (no employee row) must open.
        $parent = ParentSurvey::leftJoin("resort_admins as t2","t2.id","=","parent_surveys.created_by")
                                ->where("parent_surveys.id",$id)
                                ->where("parent_surveys.resort_id",$this->resort->resort_id)
                                ->first(['parent_surveys.*','t2.first_name','t2.last_name','t2.id as ParentId'] );
                                 if (!$parent) {
                                     return abort(404, 'Survey not found.');
                                 }
                                 $parent->EmployeeName = trim($parent->first_name . ' ' . $parent->last_name) !== '' ? ucfirst($parent->first_name . ' ' .  $parent->last_name) : 'Master admin';
                                 $parent->profileImg = Common::getResortUserPicture($parent->ParentId);
                                 // H5 / rule 7: once answered, the survey cannot go back to Draft.
                                 $parent->has_answers = SurveyResult::where('Parent_survey_id', $parent->id)->exists();


        $Question  =     SurveyQuestion::where("Parent_survey_id",$id)->get();                             

        $participantEmp =  SurveyEmployee::join('employees as t1',"t1.id","=","survey_employees.Emp_id")
                                ->join("resort_admins as t2","t2.id","=","t1.Admin_Parent_id")
                                ->where("survey_employees.Parent_survey_id",$id)    
                                ->get(['t2.first_name','t2.last_name','t2.id as ParentId'] )
                                ->map(function($i){
                                    $i->EmployeeName = ucfirst($i->first_name . ' ' .  $i->last_name);
                                    // Same Parentid/ParentId casing typo as the mobile survey
                                    // endpoint — always null, so every participant avatar
                                    // silently fell back to the default placeholder (or
                                    // rendered blank if that placeholder itself didn't load).
                                    $i->profileImg = Common::getResortUserPicture($i->ParentId);
                                    return $i;
                                });

        $page_title = "View  Survey";
        return view('resorts.Survey.SurveyPages.view',compact('page_title','parent','Question','participantEmp'));

    }

    public function Surveylist(Request $request)
    {
    
        if($request->ajax())
        {

            $search = $request->search;
            
            $searchDate = null;
            if (preg_match('/\d{2}-\d{2}-\d{4}/', $search)) {
                try {
                    $searchDate = Carbon::createFromFormat('d-m-Y', $search)->format('Y-m-d');
                } catch (\Exception $e) {
                    $searchDate = null;
                }
            }
            
            $ParentSurvey = ParentSurvey::whereIn('Status', ['Publish','OnGoing'])
                ->where('resort_id', $this->resort->resort_id)
                ->where(function ($query) use ($search, $searchDate) {
                    if (!empty($search)) 
                    {
                        $query->where('Surevey_title', 'LIKE', "%$search%")
                        ->orwhere('survey_privacy_type', 'LIKE', "%$search%");
                        
                        if ($searchDate) {
                            // L2: the columns hold Y-m-d dates.
                            $query->orWhereDate('Start_date', $searchDate)
                                  ->orWhereDate('End_date', $searchDate);
                        } else {
                            $query->orWhere('Start_date', 'LIKE', "%$search%")
                                  ->orWhere('End_date', 'LIKE', "%$search%");
                        }
                    }
                })
                ->get();
            
            $delete_class = '';
            if(Common::checkRouteWisePermission('Survey.Surveylist',config('settings.resort_permissions.delete')) == false){
                $delete_class = 'd-none';
            }

            return datatables()->of($ParentSurvey)
            ->addColumn('SurveyName', function ($row) {
                return e($row->Surevey_title);
            })
            ->addColumn('NoOfApplicant', function ($row) {
                $count = SurveyEmployee::where("Parent_survey_id",$row->id)->count();
                $id = base64_encode($row->id); 
                return  '<a href="javascript:void(0)" class="a-link showTotalapplicant" data-id="'.$id.'">'.$count.'</a>';
            })
            ->addColumn('Privacy', function ($row) {
                return e($row->survey_privacy_type);
            })
           
            ->addColumn('StartDate', function ($row) {
                return  date('d M Y', strtotime($row->Start_date));
            })
            
            ->addColumn('EndDate', function ($row) {
                return  date('d M Y', strtotime($row->End_date));
            })
            ->addColumn('Status', function ($row) {
                // Derive the user-facing status from start/end dates so
                // "Expired" surfaces automatically without a daily cron.
                // Dates are persisted by SaveSurvey/UpdateSurvey as Y-m-d
                // (lines 222-223 / 358-359), so use Carbon::parse — it
                // accepts both Y-m-d and legacy d/m/Y rows. The previous
                // createFromFormat('d/m/Y', ...) silently threw on the
                // Y-m-d strings and fell through to "Published", which is
                // why expired surveys still showed Published.
                $today = \Carbon\Carbon::today();
                try {
                    $start = $row->Start_date ? \Carbon\Carbon::parse($row->Start_date)->startOfDay() : null;
                    $end   = $row->End_date   ? \Carbon\Carbon::parse($row->End_date)->endOfDay()     : null;
                } catch (\Exception $e) {
                    $start = $end = null;
                }

                if ($end && $today->greaterThan($end)) {
                    return '<span class="badge badge-danger">Expired</span>';
                }
                if ($start && $end && $today->between($start, $end)) {
                    return '<span class="badge badge-info">In Progress</span>';
                }
                if ($row->Status === 'OnGoing') {
                    return '<span class="badge badge-info">Ongoing</span>';
                }
                return '<span class="badge badge-success">Published</span>';
            })
            ->addColumn('Action', function ($row) use ($delete_class) {
                $id = base64_encode($row->id);

                $view = route('Survey.view',$id);
                            return '
                            <div  class="d-flex align-items-center">
                                <a target="_blank" href="'.$view.'" class="btn-lg-icon icon-bg-skyblue"><i class="fa-regular fa-eye"></i></a>
                                <a href="javascript:void(0)" class="btn-lg-icon eb-icon-critical delete-row-btn '.$delete_class.'" data-id="' . e($id) . '">
                                    <i class="fa-regular fa-trash-can"></i>
                                </a>
                            </div>';
                                                            // <a href="#" class="btn-lg-icon icon-bg-blue"><img src="' . asset("resorts_assets/images/copy.svg") . '" alt="icon"></a>


            })

            ->rawColumns(['SurveyName','NoOfApplicant','Privacy','StartDate','EndDate','Status','Action'])
            ->make(true);
        }

        $page_title = "Survey List";
        return   view('resorts.Survey.SurveyPages.index',compact('page_title'));
    }

    public function SurveyDestory($id)
    {
        // SV-04: delete is HR-only.
        if (!$this->isSurveyManager()) {
            return response()->json(['error' => 'Unauthorized access'], 403);
        }

        $id = base64_decode($id);
         DB::beginTransaction();
        try
        {
            $survey = ParentSurvey::where('id', $id)->where('resort_id', $this->resort->resort_id)->first();
            if (!$survey) {
                DB::rollBack();
                return response()->json(['error' => 'Survey not found.'], 404);
            }
            // H5 / rule 7: a survey with answers is never deleted — HR can close it instead.
            if (SurveyResult::where('Parent_survey_id', $survey->id)->exists()) {
                DB::rollBack();
                return response()->json(['error' => 'This survey already has answers and cannot be deleted. Close it instead.', 'message' => 'This survey already has answers and cannot be deleted. Close it instead.'], 422);
            }
            $participantIds = SurveyEmployee::where("Parent_survey_id",$id)->pluck('Emp_id')->all();
            $survey->delete();
            SurveyQuestion::where("Parent_survey_id",$id)->delete();
            SurveyEmployee::where("Parent_survey_id",$id)->delete();

            try {
                Common::notifyEmployees(
                    $this->resort->resort_id,
                    $participantIds,
                    'Survey Removed',
                    "The survey '{$survey->Surevey_title}' has been removed. No further participation is needed.",
                    'Survey',
                    $survey->id
                );
            } catch (\Exception $ne) {
                \Log::warning('Survey delete notification failed: ' . $ne->getMessage());
            }

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => 'Survey Delete Successfully',
            ], 200);
        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Delete Survey'], 500);
        }
    }

    public function changeStatus(Request $request)
    {
        // SV-04: publish/close is HR-only.
        if (!$this->isSurveyManager()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
        }

        // H5 / rule 7: only the real statuses.
        $request->validate(['status' => 'required|in:SaveAsDraft,Publish,Complete']);

        $id = base64_decode($request->id);
        $status = $request->status;
        DB::beginTransaction();
        try
        {
               $survey = ParentSurvey::where('id', $id)
                   ->where('resort_id', $this->resort->resort_id)
                   ->first();
               if (!$survey) {
                   DB::rollBack();
                   return response()->json(['success' => false, 'message' => 'Survey not found.'], 404);
               }
               $hasAnswers = SurveyResult::where('Parent_survey_id', $survey->id)->exists();
               if ($status === 'SaveAsDraft' && $hasAnswers) {
                   DB::rollBack();
                   return response()->json(['success' => false, 'message' => 'This survey already has answers and cannot go back to Draft.'], 422);
               }
               if ($status === 'Publish' && $survey->Status === 'SaveAsDraft') {
                   // Rule 6 checklist on publish, from what the draft holds.
                   $missing = null;
                   if (trim((string) $survey->Surevey_title) === '') $missing = 'Please enter a survey title.';
                   elseif (!$survey->Start_date || !$survey->End_date || $survey->End_date < $survey->Start_date) $missing = 'The end date cannot be before the start date.';
                   elseif ($survey->Start_date < Carbon::today()->toDateString()) $missing = 'The start date is in the past. Edit the draft first.';
                   elseif (!SurveyQuestion::where('Parent_survey_id', $survey->id)->exists()) $missing = 'Please add at least one question.';
                   elseif (SurveyQuestion::where('Parent_survey_id', $survey->id)->whereIn('Question_Type', ['Single-Choice', 'Multi-Choice'])->get()
                       ->contains(fn ($q) => count(json_decode((string) $q->Total_Option_Json, true) ?: []) < 2)) $missing = 'Every choice question needs at least 2 options.';
                   elseif (!SurveyEmployee::where('Parent_survey_id', $survey->id)->exists()) $missing = 'Please select at least one participant.';
                   if ($missing) {
                       DB::rollBack();
                       return response()->json(['success' => false, 'message' => $missing], 422);
                   }
               }
               $survey->Status = $status;
               $survey->save();

               $participantIds = SurveyEmployee::where("Parent_survey_id",$id)->pluck('Emp_id')->all();
               try {
                   Common::notifyEmployees(
                       $this->resort->resort_id,
                       $participantIds,
                       'Survey Status Updated',
                       "The status of survey '{$survey->Surevey_title}' has been changed to '{$status}'.",
                       'Survey',
                       $survey->id
                   );
               } catch (\Exception $ne) {
                   \Log::warning('Survey status-change notification failed: ' . $ne->getMessage());
               }

               DB::commit();
               return response()->json([
                   'success' => true,
                   'message' => 'Survey Status Updated Successfully',
               ], 200);
           }
           catch (\Exception $e)
           {
               DB::rollBack();
               \Log::emergency("File: " . $e->getFile());
               \Log::emergency("Line: " . $e->getLine());
               \Log::emergency("Message: " . $e->getMessage());
               return response()->json(['error' => 'Failed to  Status Updated  Survey'], 500);
           }

    }

    public function TotalApplicant($id)
    {
        // SV-04: results/participant-list access is HR + GM only.
        if (!$this->isPrivilegedSurveyViewer()) {
            return abort(403, 'Unauthorized access');
        }

        $surveyId = base64_decode($id);
        $privacy = ParentSurvey::where('id', $surveyId)->where('resort_id', $this->resort->resort_id)->value('survey_privacy_type');
        $showRespondentIdentity = $this->canSeeRespondentIdentity($privacy);

        // SV-01: Anonymous surveys must never reveal who did/didn't respond
        // — not even to a privileged HR/GM viewer once identity is masked
        // (Confidential is only masked here for a non-privileged caller,
        // who is already blocked above, so this only fires for Anonymous).
        // Counts only: no names, no per-person status, no completion dates.
        if (!$showRespondentIdentity) {
            $total = SurveyEmployee::where('Parent_survey_id', $surveyId)->count();
            $responded = SurveyEmployee::where('Parent_survey_id', $surveyId)->where('emp_status', 'yes')->count();
            $pending = $total - $responded;

            return '<div class="col-sm-12"><div class="employee-name-box">Total Participants: ' . $total . '</div></div>'
                 . '<div class="col-sm-12"><div class="employee-name-box">Responded: ' . $responded . '</div></div>'
                 . '<div class="col-sm-12"><div class="employee-name-box">Pending: ' . $pending . '</div></div>';
        }

        $parent = ParentSurvey::join('survey_employees as t1',"t1.Parent_survey_id","=","parent_surveys.id")
                    ->join('employees as t2',"t2.id","=","t1.Emp_id")
                    ->join('resort_admins as t3',"t3.id","=","t2.Admin_Parent_id")
                    ->where("parent_surveys.id",$surveyId)
                    ->where('parent_surveys.resort_id',$this->resort->resort_id)
                    ->get(['t3.id as Parentid','t3.first_name','t3.last_name','t1.Emp_id','t1.emp_status'])
                    ->map(function($ak){
                        $ak->EmployeeName = ucfirst($ak->first_name . ' ' . $ak->last_name);
                        $ak->profileImg = Common::getResortUserPicture($ak->Parentid);
                        return $ak;
                    });

        $row='';
        if($parent->isNotEmpty())
        {
            foreach($parent as $p)
            {


                    $row .='<div class="col-sm-6">
                                <div class="d-flex align-items-center employee-name-box">
                                    <div class="img-box">
                                        <img src="'.$p-> profileImg.'" alt="" class="img-fluid">
                                    </div>
                                    <a href="javascript:void(0)">'.e($p->EmployeeName).'</a>
                                </div>
                            </div>';
            }
        }
        else
        {
            $row .='<div class="col-sm-6">
                        <div class="d-flex align-items-center employee-name-box">
                            No Record Found..
                        </div>
                    </div>';
        }

        return $row;
    }


    public function CompleteSurvey(Request $request)
    {
        if(Common::checkRouteWisePermission('Survey.Surveylist',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized access');
        }

        if($request->ajax())
        {

            $search = $request->search;
            
            // Attempt to convert search input to Y-m-d format if it's a valid date
            $searchDate = null;
            if (preg_match('/\d{2}-\d{2}-\d{4}/', $search)) {
                try {
                    $searchDate = Carbon::createFromFormat('d-m-Y', $search)->format('Y-m-d');
                } catch (\Exception $e) {
                    $searchDate = null;
                }
            }
            
            $ParentSurvey = ParentSurvey::whereIn('Status', ['Complete'])
                ->where('resort_id', $this->resort->resort_id)
                ->where(function ($query) use ($search, $searchDate) {
                    if (!empty($search)) {  
                        
                        $query->where('Surevey_title', 'LIKE', "%$search%")
                                ->orwhere('survey_privacy_type', 'LIKE', "%$search%"); 
                        if ($searchDate) {
                            // L2: the columns hold Y-m-d dates.
                            $query->orWhereDate('Start_date', $searchDate)
                                  ->orWhereDate('End_date', $searchDate);
                        } else {
                            $query->orWhere('Start_date', 'LIKE', "%$search%")
                                  ->orWhere('End_date', 'LIKE', "%$search%");
                        }
                    }
                })
                ->get();
            
            
            


            return datatables()->of($ParentSurvey)
            ->addColumn('SurveyName', function ($row) {
                return e($row->Surevey_title);
            })
            ->addColumn('NoOfApplicant', function ($row) {
                $count = SurveyEmployee::where("Parent_survey_id",$row->id)->count();
                $id = base64_encode($row->id); 
                return  '<a href="javascript:void(0)" class="a-link showTotalapplicant" data-id="'.$id.'">'.$count.'</a>';
            })
            ->addColumn('Privacy', function ($row) {
                return e($row->survey_privacy_type);
            })
           
            ->addColumn('StartDate', function ($row) {
                return  date('d M Y', strtotime($row->Start_date));
            })
            
            ->addColumn('EndDate', function ($row) {
                return  date('d M Y', strtotime($row->End_date));
            })
            ->addColumn('Status', function ($row) {
                // Only 'Complete' rows reach this listing.
                return '<span class="badge badge-secondary">Completed</span>';
            })
            ->addColumn('Action', function ($row) {
                $id = base64_encode($row->id);

                // Every row on this list is Status='Complete' (see the
                // whereIn above), so the results page is always the right
                // destination — Survey.view only renders the question
                // template, never the respondents/response-rate/answers,
                // which is what "view responses" on a completed survey
                // actually means. Matches what the dashboards' own "View
                // Details" link already does (Survey.GetSurveyResults).
                $view = route('Survey.GetSurveyResults',$id);
                            return '
                            <div  class="d-flex align-items-center">
                                <a target="_blank" href="'.$view.'" class="btn-lg-icon icon-bg-skyblue"><i class="fa-regular fa-eye"></i></a>
                            </div>';


            })

            ->rawColumns(['SurveyName','NoOfApplicant','Privacy','StartDate','EndDate','Status','Action'])
            ->make(true);
        }

        $page_title = "Complete Survey List";
        return   view('resorts.Survey.SurveyPages.CompleteSurvey',compact('page_title'));
    }


    public function DarftSurvey(Request $request)
    {
        if(Common::checkRouteWisePermission('Survey.Surveylist',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized access');
        }

    
        if($request->ajax())
        {

            $search = $request->search;
            
            // Attempt to convert search input to Y-m-d format if it's a valid date
            $searchDate = null;
            if (preg_match('/\d{2}-\d{2}-\d{4}/', $search)) {
                try {
                    $searchDate = Carbon::createFromFormat('d-m-Y', $search)->format('Y-m-d');
                } catch (\Exception $e) {
                    $searchDate = null;
                }
            }
            
            $ParentSurvey = ParentSurvey::whereIn('Status', ['SaveAsDraft'])
                ->where('resort_id', $this->resort->resort_id)
                ->where(function ($query) use ($search, $searchDate) {
                    if (!empty($search)) {
                        $query->where('Surevey_title', 'LIKE', "%$search%")
                                ->orwhere('survey_privacy_type', 'LIKE', "%$search%");
                        if ($searchDate) {
                            // L2: the columns hold Y-m-d dates.
                            $query->orWhereDate('Start_date', $searchDate)
                                  ->orWhereDate('End_date', $searchDate);
                        } else {
                            $query->orWhere('Start_date', 'LIKE', "%$search%")
                                  ->orWhere('End_date', 'LIKE', "%$search%");
                        }
                    }
                })
                ->get();
            
            $delete_class = '';
           if(Common::checkRouteWisePermission('Survey.Surveylist',config('settings.resort_permissions.delete')) == false){
                $delete_class = 'd-none';
            }
            return datatables()->of($ParentSurvey)
            ->addColumn('SurveyName', function ($row) {
                return e($row->Surevey_title);
            })
            ->addColumn('NoOfApplicant', function ($row) {
                $count = SurveyEmployee::where("Parent_survey_id",$row->id)->count();
                $id = base64_encode($row->id); 
                return  '<a href="javascript:void(0)" class="a-link showTotalapplicant" data-id="'.$id.'">'.$count.'</a>';
            })
            ->addColumn('Privacy', function ($row) {
                return e($row->survey_privacy_type);
            })
           
            ->addColumn('StartDate', function ($row) {
                return  date('d M Y', strtotime($row->Start_date));
            })
            
            ->addColumn('EndDate', function ($row) {
                return  date('d M Y', strtotime($row->End_date));
            })
            ->addColumn('Status', function ($row) {
                // Only 'SaveAsDraft' rows reach this listing.
                return '<span class="badge badge-warning">Draft</span>';
            })
            ->addColumn('Action', function ($row) use ($delete_class) {
                $id = base64_encode($row->id);

                $view = route('Survey.view',$id);
                $edit = route('Survey.edit',$id);
                            return '
                            <div  class="d-flex align-items-center">
                                <a target="_blank" href="'.$view.'" class="btn-lg-icon icon-bg-skyblue"><i class="fa-regular fa-eye"></i></a>
                                <a href="'.$edit.'" class="btn-lg-icon icon-bg-blue" title="Edit Draft"><i class="fa-solid fa-pen-to-square"></i></a>
                                <a href="javascript:void(0)" class="btn-lg-icon eb-icon-critical delete-row-btn '.$delete_class.'" data-id="' . e($id) . '">
                                    <i class="fa-regular fa-trash-can"></i>
                                </a>
                            </div>';


            })

            ->rawColumns(['SurveyName','NoOfApplicant','Privacy','StartDate','EndDate','Status','Action'])
            ->make(true);
        }

        $page_title = "Darft Survey";
        return   view('resorts.Survey.SurveyPages.DarftSurvey',compact('page_title'));
    }

    public function NotifyToParticipants(Request $request)
    {
        // SV-04: sending reminders is HR-only.
        if (!$this->isSurveyManager()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
        }

        $id = base64_decode($request->id);

            $ParentSurvey = ParentSurvey::where('id', $id)->where('resort_id', $this->resort->resort_id)->first();
            if (!$ParentSurvey) {
                return response()->json(['success' => false, 'message' => 'Survey not found.'], 404);
            }
            // M5 / rule 9: only for a live survey (published, inside its dates) …
            $today = Carbon::today()->toDateString();
            if (!in_array($ParentSurvey->Status, ['Publish', 'OnGoing'], true)
                || ($ParentSurvey->Start_date && $ParentSurvey->Start_date > $today)
                || ($ParentSurvey->End_date && $ParentSurvey->End_date < $today)) {
                return response()->json(['success' => false, 'message' => 'Reminders can only be sent for a published survey that is open today.'], 422);
            }
            // … and only to the people who have not completed it, in-app plus push (same as the daily reminder job).
            $pendingIds = SurveyEmployee::where('Parent_survey_id', $ParentSurvey->id)->where('emp_status', 'no')
                ->pluck('Emp_id')->map(fn ($v) => (int) $v)->all();
            if (empty($pendingIds)) {
                return response()->json(['success' => false, 'message' => 'Everyone has already completed this survey.'], 422);
            }
            try {
                Common::notifyEmployees(
                    $this->resort->resort_id,
                    $pendingIds,
                    'Survey Reminder',
                    "Reminder: please complete the survey '{$ParentSurvey->Surevey_title}' by " . Common::formatDate($ParentSurvey->End_date) . ".",
                    'Survey',
                    (int) $ParentSurvey->id,
                    'survey-assigned'
                );
            } catch (\Exception $e) {
                \Log::warning('Survey reminder failed: ' . $e->getMessage());
                return response()->json(['success' => false, 'message' => 'The reminder could not be sent. Please try again.'], 500);
            }
            return response()->json([
                'success' => true,
                'message' => 'Reminder sent to ' . count($pendingIds) . ' participant(s) who have not completed the survey.',
            ], 200);
    }
    public function GetPendingParticipants(Request $request)
    {
        // SV-04: results/participant-list access is HR + GM only.
        if (!$this->isPrivilegedSurveyViewer()) {
            return abort(403, 'Unauthorized access');
        }

        $id= base64_decode($request->id);

        $privacy = ParentSurvey::where('id', $id)->where('resort_id', $this->resort->resort_id)->value('survey_privacy_type');
        $showRespondentIdentity = $this->canSeeRespondentIdentity($privacy);

        // SV-01: naming everyone who HASN'T answered — with no cap on the
        // total — reveals by elimination who HAS, breaking the R-05 rule
        // for an Anonymous survey. Counts only when identity is masked.
        if (!$showRespondentIdentity) {
            $pending = SurveyEmployee::where('Parent_survey_id', $id)->where('emp_status', 'no')->count();
            return '<div class="col-sm-12"><div class="employee-name-box">Pending Participants: ' . $pending . '</div></div>';
        }

        $parent = ParentSurvey::join('survey_employees as t1',"t1.Parent_survey_id","=","parent_surveys.id")
        ->join('employees as t2',"t2.id","=","t1.Emp_id")
        ->join('resort_admins as t3',"t3.id","=","t2.Admin_Parent_id")
        ->where("parent_surveys.id",$id)
        ->where('parent_surveys.resort_id',$this->resort->resort_id)
        ->where('t1.emp_status','no')
        ->get(['t3.id as Parentid','t3.first_name','t3.last_name','t1.Emp_id'])
        ->map(function($ak){

            $ak->EmployeeName = ucfirst($ak->first_name . ' ' . $ak->last_name);
            $ak->profileImg = Common::getResortUserPicture($ak->Parentid);
            return $ak;
        });
         $row='';
        if($parent->isNotEmpty())
        {
            foreach($parent as $p)
            {

                
                    $row .='<div class="col-sm-6">
                                <div class="d-flex align-items-center employee-name-box">
                                    <div class="img-box">
                                        <img src="'.$p-> profileImg.'" alt="" class="img-fluid">
                                    </div>
                                    <a href="javascript:void(0)">'.e($p->EmployeeName).'</a>
                                </div>
                            </div>';
            }
        }
        else
        {
            $row .='<div class="col-sm-6">
                        <div class="d-flex align-items-center employee-name-box">
                            No Record Found..
                        </div>
                    </div>';
        }

        return $row;
   
    }
    public function Getneartodeadlinesurvey(Request $request)
    {
        if(Common::checkRouteWisePermission('Survey.Surveylist',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized access');
        }

        $search = $request->search;
        $searchDate = null;

        // Check if the search input is a valid date (format: dd-mm-yyyy)
        if (preg_match('/\d{2}-\d{2}-\d{4}/', $search)) {
            try {
                $searchDate = Carbon::createFromFormat('d-m-Y', $search)->format('Y-m-d');
            } catch (\Exception $e) {
                $searchDate = null;
            }
        }

        // Was whereBetween(today, today+3) — a survey already past its
        // deadline (e.g. the status-flip cron hasn't run yet, or it's still
        // "OnGoing") fell out of the window entirely and never appeared
        // here, even with participants who never responded. An overdue
        // survey with pending participants is more urgent than one merely
        // approaching its deadline, not less — only the upper bound (the
        // "nearing" cutoff) makes sense as a limit here.
        //
        // Status also has to include 'Complete': SurveychangeStatus (the
        // daily cron) flips Status to Complete the moment End_date passes,
        // regardless of participation — so an actually-overdue survey is
        // already 'Complete', not still 'OnGoing', by the time anyone
        // looks at this page. Excluding it here is why expired surveys
        // never showed up.
        $deadlineEnd = Carbon::today()->addDays(3)->format('Y-m-d');
        // L3: only surveys that still have someone pending, ending from 30 days ago (overdue) to 3 days ahead.
        $deadlineStart = Carbon::today()->subDays(30)->format('Y-m-d');

        $ParentSurvey = ParentSurvey::join('survey_employees as t1', 't1.Parent_survey_id', '=', 'parent_surveys.id')
            ->join('employees as t2', 't2.id', '=', 't1.Emp_id')
            ->join('resort_admins as t3', 't3.id', '=', 't2.Admin_Parent_id')
            ->where('parent_surveys.resort_id', $this->resort->resort_id)
            ->whereIn('parent_surveys.Status', ['Publish', 'OnGoing', 'Complete'])
            ->where('parent_surveys.End_date', '<=', $deadlineEnd)
            ->where('parent_surveys.End_date', '>=', $deadlineStart)
            ->havingRaw("SUM(CASE WHEN t1.emp_status = 'no' THEN 1 ELSE 0 END) > 0")
            ->select(
                'parent_surveys.id',
                'parent_surveys.Status',
                'parent_surveys.survey_privacy_type',
                'parent_surveys.Surevey_title as title',
                'parent_surveys.Start_date',
                'parent_surveys.End_date',
                'parent_surveys.created_at',
                DB::raw("SUM(CASE WHEN t1.emp_status = 'yes' THEN 1 ELSE 0 END) as completed_count"),
                DB::raw("SUM(CASE WHEN t1.emp_status = 'no' THEN 1 ELSE 0 END) as pending_count"),
                DB::raw("COUNT(t1.id) as total_count")
            )
            ->groupBy('parent_surveys.id', 'parent_surveys.Status', 'parent_surveys.survey_privacy_type', 'parent_surveys.Surevey_title', 'parent_surveys.Start_date', 'parent_surveys.End_date', 'parent_surveys.created_at')
            ->where(function ($query) use ($search, $searchDate) {
                if (!empty($search)) {
                    $query->where('parent_surveys.Surevey_title', 'LIKE', "%$search%")
                        ->orWhere('parent_surveys.survey_privacy_type', 'LIKE', "%$search%");
                        
                    // Handle date search if a valid date is found
                    if ($searchDate) {
                        $query->orWhereDate('parent_surveys.Start_date', '=', $searchDate)
                            ->orWhereDate('parent_surveys.End_date', '=', $searchDate);
                    } else {
                        // If the user searches using an incorrect date format, fallback to LIKE search
                        $query->orWhere('parent_surveys.Start_date', 'LIKE', "%$search%")
                            ->orWhere('parent_surveys.End_date', 'LIKE', "%$search%");
                    }
                }
            })
            ->get();

        // dd( $ParentSurvey);
        if($request->ajax())
        {

            
            // Attempt to convert search input to Y-m-d format if it's a valid date
            $searchDate = null;
            if (preg_match('/\d{2}-\d{2}-\d{4}/', $search)) {
                try {
                    $searchDate = Carbon::createFromFormat('d-m-Y', $search)->format('Y-m-d');
                } catch (\Exception $e) {
                    $searchDate = null;
                }
            }
        
            return datatables()->of($ParentSurvey)
            ->addColumn('SurveyName', function ($row) {
                return e($row->title);
            })
            ->addColumn('NoOfApplicant', function ($row) {
                $id = base64_encode($row->id); 
                return  '<a href="javascript:void(0)" id="PendingParticipants" class="a-link " data-id="'. $id.'">View Pending Participants</a>';
            })
            ->addColumn('Privacy', function ($row) {
                return e($row->survey_privacy_type);
            })
           
            ->addColumn('StartDate', function ($row) {
                return  date('d M Y', strtotime($row->Start_date));
            })
            ->addColumn('EndDate', function ($row) {
                return  date('d M Y', strtotime($row->End_date));
            })
        
            ->rawColumns(['SurveyName','NoOfApplicant','Privacy','StartDate','EndDate'])
            ->make(true);
        }
        $page_title = "Surveys Nearing Deadline";
        return  view('resorts.Survey.SurveyPages.Getneartodeadlinesurvey',compact('page_title'));
    }
    
    public function GetSurveyResults($id)
    {
        if(Common::checkRouteWisePermission('Survey.Surveylist',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized access');
        }
        // SV-04: results access is HR + GM only.
        if (!$this->isPrivilegedSurveyViewer()) {
            return abort(403, 'Unauthorized access');
        }
        $id = base64_decode($id);
        // M4: LEFT join — a survey created by the master admin must open.
        $ParentSurvey = ParentSurvey::leftJoin("resort_admins as t2","t2.id","=","parent_surveys.created_by")
                                ->where("parent_surveys.id",$id)
                                ->where("parent_surveys.resort_id",$this->resort->resort_id)
                                ->first(['parent_surveys.*','t2.first_name','t2.last_name','t2.id as ParentId'] );
                                 if (!$ParentSurvey) {
                                     return abort(404, 'Survey not found.');
                                 }
                                 $ParentSurvey->profileImg = Common::getResortUserPicture($ParentSurvey->ParentId);
                                 $ParentSurvey->EmployeeName = trim($ParentSurvey->first_name . ' ' . $ParentSurvey->last_name) !== '' ? ucfirst($ParentSurvey->first_name . ' ' .  $ParentSurvey->last_name) : 'Master admin';
                                 $ParentSurvey->startDate = \Carbon\Carbon::parse($ParentSurvey->Start_date)->format('d M Y');
                                 $ParentSurvey->endDate = \Carbon\Carbon::parse($ParentSurvey->End_date)->format('d M Y');
    
    
   
        $Responed = SurveyEmployee::where("Parent_survey_id",$id)->get();
        $TotalResponed = $Responed->where('emp_status','yes')->count();
        $Min_responsed= $Responed->count();

        $totalHours = 0; // Initialize as numeric
        foreach ($Responed as $t) {
            if (empty($t->Complete_time)) continue; // Skip empty values

            try {
                // Detect format dynamically (try 24-hour format first)
                $time = Carbon::createFromFormat('H:i:s', $t->Complete_time);
            } catch (\Exception $e) {
                // If it fails, try 12-hour format (AM/PM)
                try {
                    $time = Carbon::createFromFormat('h:i:s A', $t->Complete_time);
                } catch (\Exception $e) {
                    // Skip invalid formats
                    continue;
                }
            }
        
            $totalHours += $time->hour + ($time->minute / 60) + ($time->second / 3600);
            $timedCount = ($timedCount ?? 0) + 1;
        }
        // M3: "Avg. Completion Time" is the average per respondent with a time, not the sum.
        $totalHours = !empty($timedCount) ? $totalHours / $timedCount : 0;
        $hours = floor($totalHours);
        $minutes = round(($totalHours - $hours) * 60);
        $formattedTime = sprintf('%02d hours %02d mins', $hours, $minutes);

        $responseRate = ($TotalResponed  > 0) ? round(($TotalResponed  / $Min_responsed) * 100, 2) : 0;
   
        $privacy = $ParentSurvey->survey_privacy_type;
        $showRespondentIdentity = $this->canSeeRespondentIdentity($privacy);

        $ResponedEmpRows = SurveyEmployee::join('employees as t1',"t1.id","=","survey_employees.Emp_id")
                                        ->join("resort_admins as t2","t2.id","=","t1.Admin_Parent_id")
                                        ->where("survey_employees.Parent_survey_id",$id)
                                        ->where('survey_employees.emp_status','yes')
                                        ->get(['t1.id as emp_id','t2.first_name','t2.last_name','t2.id as ParentId'] )
                                        ->values();
        // SV-01: ordinal used to be $idx+1 — this row's position in
        // invite/insertion order, which is stable and reconstructable, so
        // which invite-position landed at which ordinal here still
        // deanonymized. Use a deterministic hash of the real employee id
        // instead of the positional index/a random shuffle — stable across
        // repeated views/exports, but unrelated to invite order.
        $ordinalByKey = $showRespondentIdentity ? [] : $this->stableMaskOrdinals($id, $ResponedEmpRows->pluck('emp_id'));
        $ResponedEmp = $ResponedEmpRows->map(function($i, $idx) use ($showRespondentIdentity, $privacy, $ordinalByKey) {
                                            if ($showRespondentIdentity) {
                                                $i->emp_id  = base64_encode($i->emp_id);
                                                $i->EmployeeName = ucfirst($i->first_name . ' ' .  $i->last_name);
                                                $i->profileImg = Common::getResortUserPicture($i->ParentId);
                                            } else {
                                                // Mask: stable per-row label, no real ID surfaced to the client.
                                                $label = $privacy === 'Anonymous' ? 'Anonymous' : 'Confidential';
                                                $ordinal = $ordinalByKey[$i->emp_id];
                                                $i->emp_id  = base64_encode('All'); // disable per-respondent export
                                                $i->EmployeeName = $ordinal . ' ' . $label;
                                                $i->profileImg = asset('resorts_assets/images/user.svg');
                                                $i->first_name = $label;
                                                $i->last_name = '';
                                            }
                                            return $i;
                                        });

        // Per-respondent expandable breakdown (every question + their
        // answer) — the page previously only offered a respondent picker
        // feeding the Export form, with no way to see anyone's actual
        // responses without downloading the file. Same masking rule as
        // SurveyReultExport()'s export: identity shown only when the
        // privacy type allows it for this viewer.
        $fetchAllQA = ParentSurvey::join('survey_questions as t1', 't1.Parent_survey_id', '=', 'parent_surveys.id')
            ->join('survey_employees as t2', 't2.Parent_survey_id', '=', 'parent_surveys.id')
            ->join('employees as t3', 't3.id', '=', 't2.Emp_id')
            ->join('resort_admins as t4', 't4.id', '=', 't3.Admin_Parent_id')
            ->where('parent_surveys.id', $id)
            ->where('t2.emp_status', 'yes')
            ->select('t1.id as question_id', 't1.Question_Text', 't2.id as Emp_id', 't4.first_name', 't4.last_name')
            ->orderBy('t2.id')
            ->get();

        // SV-01: $maskedSeq used to increment in `orderBy('t2.id')` (invite)
        // order — stable and reconstructable. Deterministic hash-based
        // ordinal instead, stable across repeated views.
        $ordinalByEmpTaId = $showRespondentIdentity ? [] : $this->stableMaskOrdinals($id, $fetchAllQA->pluck('Emp_id')->unique());

        $respondentAnswers = [];
        $maskedLabelByEmpTaId = [];
        foreach ($fetchAllQA as $q) {
            if (!isset($respondentAnswers[$q->Emp_id])) {
                if ($showRespondentIdentity) {
                    $name = trim($q->first_name . ' ' . $q->last_name);
                } else {
                    if (!isset($maskedLabelByEmpTaId[$q->Emp_id])) {
                        $label = $privacy === 'Anonymous' ? 'Anonymous Respondent' : 'Confidential Respondent';
                        $maskedLabelByEmpTaId[$q->Emp_id] = $label . ' #' . $ordinalByEmpTaId[$q->Emp_id];
                    }
                    $name = $maskedLabelByEmpTaId[$q->Emp_id];
                }
                $respondentAnswers[$q->Emp_id] = ['name' => $name, 'answers' => []];
            }

            $surveyResult = SurveyResult::where('Parent_survey_id', $id)
                ->where('Survey_emp_ta_id', $q->Emp_id)
                ->where('Question_id', $q->question_id)
                ->first();

            $respondentAnswers[$q->Emp_id]['answers'][] = [
                'question' => $q->Question_Text,
                'answer' => $surveyResult->Emp_Ans ?? '',
            ];
        }
        $respondentAnswers = array_values($respondentAnswers);

        // Average score per Rating-type question, for the bar chart —
        // real questions use a numeric scale (e.g. 0-10), not the 5-point
        // Likert buckets the old disabled mockup assumed.
        $ratingQuestions = SurveyQuestion::where('Parent_survey_id', $id)->where('type', 'Rating')->get();
        $ratingChartLabels = [];
        $ratingChartData = [];
        foreach ($ratingQuestions as $q) {
            $avg = SurveyResult::where('Parent_survey_id', $id)->where('Question_id', $q->id)->avg('Emp_Ans');
            $ratingChartLabels[] = $q->Question_Text;
            $ratingChartData[] = $avg !== null ? round((float) $avg, 2) : 0;
        }

        // Option-distribution for the doughnut — first question with a real
        // option list (Multi-Choice/Checkbox/Dropdown), % of respondents
        // picking each option.
        $optionQuestion = SurveyQuestion::where('Parent_survey_id', $id)
            ->whereNotNull('Total_Option_Json')
            ->where('Total_Option_Json', '!=', '')
            ->first();
        $optionChartQuestion = null;
        $optionChartLabels = [];
        $optionChartData = [];
        if ($optionQuestion) {
            $options = json_decode($optionQuestion->Total_Option_Json, true) ?: [];
            $answers = SurveyResult::where('Parent_survey_id', $id)->where('Question_id', $optionQuestion->id)->pluck('Emp_Ans');
            $totalAnswers = $answers->count();
            $optionChartQuestion = $optionQuestion->Question_Text;
            foreach ($options as $opt) {
                $count = $answers->filter(fn($a) => trim((string) $a) === trim((string) $opt))->count();
                $optionChartLabels[] = $opt;
                $optionChartData[] = $totalAnswers > 0 ? round(($count / $totalAnswers) * 100, 1) : 0;
            }
        }

        // M1 / rule 3: an Anonymous survey shows only counts until at least 5 people have answered.
        $smallGroupHidden = $privacy === 'Anonymous' && $TotalResponed < self::ANONYMOUS_MIN_RESPONSES;
        if ($smallGroupHidden) {
            $ResponedEmp = collect();
            $respondentAnswers = [];
            $ratingChartLabels = $ratingChartData = $optionChartLabels = $optionChartData = [];
            $optionChartQuestion = null;
        }

        $page_title = "Survey Results";
        $id = base64_encode($id);
        return  view('resorts.Survey.SurveyPages.Result',compact('id','page_title','ResponedEmp','responseRate','formattedTime','TotalResponed','ParentSurvey','showRespondentIdentity','privacy','ratingChartLabels','ratingChartData','optionChartQuestion','optionChartLabels','optionChartData','respondentAnswers','smallGroupHidden'));

    }

    public function SurveyReultExport(Request $request)
    {
        // SV-04: results export is HR + GM only.
        if (!$this->isPrivilegedSurveyViewer()) {
            return abort(403, 'Unauthorized access');
        }

        $survey_id  = base64_decode($request->id);
        $respondent_id  = base64_decode($request->respondent);

        // M4: LEFT join — a survey created by the master admin must export.
        $ParentSurvey = ParentSurvey::leftJoin("resort_admins as t2","t2.id","=","parent_surveys.created_by")
                                    ->where("parent_surveys.id",$survey_id)
                                    ->where("parent_surveys.resort_id",$this->resort->resort_id)
                                    ->first(['parent_surveys.*','t2.first_name','t2.last_name','t2.id as ParentId'] );

            if (!$ParentSurvey) {
                return abort(404, 'Survey not found.');
            }

            $Responed = SurveyEmployee::where("Parent_survey_id",$survey_id)->get();
            
            $TotalResponed = $Responed->where('emp_status','yes')->count();
            $Emp_id  = $Responed->where('emp_status','yes')->pluck('Emp_id')->toArray();

            $Min_responsed= $Responed->count();
    
            $totalHours = 0; // Initialize as numeric
            foreach ($Responed as $t) {
                if (empty($t->Complete_time)) continue; // Skip empty values
    
                try {
                    // Detect format dynamically (try 24-hour format first)
                    $time = Carbon::createFromFormat('H:i:s', $t->Complete_time);
                } catch (\Exception $e) {
                    // If it fails, try 12-hour format (AM/PM)
                    try {
                        $time = Carbon::createFromFormat('h:i:s A', $t->Complete_time);
                    } catch (\Exception $e) {
                        // Skip invalid formats
                        continue;
                    }
                }
            
                $totalHours += $time->hour + ($time->minute / 60) + ($time->second / 3600);
                $timedCount = ($timedCount ?? 0) + 1;
            }
            // M3: average per respondent with a time, not the sum.
            $totalHours = !empty($timedCount) ? $totalHours / $timedCount : 0;
            $hours = floor($totalHours);
            $minutes = round(($totalHours - $hours) * 60);
  
            $responseRate = ($TotalResponed  > 0) ? round(($TotalResponed  / $Min_responsed) * 100, 2) : 0;
            $surveyName =   ucfirst($ParentSurvey->Surevey_title)             ;
            $totalRespondents =  $TotalResponed ;
            $responseRate = $responseRate;
            $avgCompletionTime = sprintf('%02d hours %02d mins', $hours, $minutes);
        

            // $fecthQuesiton = ParentSurvey::join('survey_questions as t1',"t1.Parent_survey_id",'=',"parent_surveys.id")
            //                             ->join('survey_employees as t2',"t2.Parent_survey_id","=","parent_surveys.id")    
            //                             ->join('employees as t3',"t3.id","=","t2.Emp_id")
            //                             ->join("resort_admins as t4","t4.id","=","t3.Admin_Parent_id")
            //                             ->where('parent_surveys.id',$survey_id)
            //                             ->where('t2.emp_status','yes')
            //                             ->groupBy("t2.id")    
            //                             ->get(['t1.*','t2.id as Emp_id','t4.first_name','t4.last_name']);
                                            

            //                                 $i=1;
            //                             $array=[];
            // foreach($fecthQuesiton as $q)
            // {
            //     $surveyresult = SurveyResult::where("Parent_survey_id",$q->Parent_survey_id)->where("Survey_emp_ta_id",$q->Emp_id)->where("Question_id",$q->id)->first();
            //     $ans =  isset($surveyresult->Emp_Ans) ? $surveyresult->Emp_Ans:''; 
            //     $array[]=["id"=>$i,"ParticipantName"=>$q->first_name.' '.$q->last_name,"Question"=>$q->Question_Text,"Ans"=>$ans ];
            //     $i++;
            // }

            // Privacy enforcement: when the survey hides identity for this viewer,
            // ignore any per-respondent filter (force All) and replace participant
            // names with stable Anonymous/Confidential labels in the export.
            $privacy = $ParentSurvey->survey_privacy_type ?? null;
            $showRespondentIdentity = $this->canSeeRespondentIdentity($privacy);
            if (!$showRespondentIdentity) {
                $respondent_id = 'All';
            }

            $fetchQuestions = ParentSurvey::join('survey_questions as t1', 't1.Parent_survey_id', '=', 'parent_surveys.id')
                            ->join('survey_employees as t2', 't2.Parent_survey_id', '=', 'parent_surveys.id')
                            ->join('employees as t3', 't3.id', '=', 't2.Emp_id')
                            ->join('resort_admins as t4', 't4.id', '=', 't3.Admin_Parent_id')
                            ->where('parent_surveys.id', $survey_id);
                            if($respondent_id !="All")
                            {
                                $fetchQuestions ->where("t3.id",$respondent_id);
                            }
                            $fetchQuestions =  $fetchQuestions->where('t2.emp_status', 'yes')
                            ->select('t1.id as question_id', 't1.Question_Text', 't2.id as Emp_id', 't4.first_name', 't4.last_name')
                            ->orderBy('t2.id') // Order by participant for clarity
                            ->get();

        $array = [];
        $i = 1;
        // Map Survey_emp_ta_id → masked label so each unique respondent keeps
        // a stable pseudonym across all their answers.
        $maskedLabelByEmpTaId = [];
        // SV-01: $maskedSeq incremented in orderBy('t2.id') (invite) order —
        // stable and reconstructable. Deterministic hash-based ordinal
        // instead, stable across repeated exports of the same survey.
        $ordinalByEmpTaId = $showRespondentIdentity ? [] : $this->stableMaskOrdinals($survey_id, $fetchQuestions->pluck('Emp_id')->unique());

        foreach ($fetchQuestions as $q) {
            // Check if the employee has answered the question
            $surveyResult = SurveyResult::where("Parent_survey_id", $survey_id)
                ->where("Survey_emp_ta_id", $q->Emp_id)
                ->where("Question_id", $q->question_id)
                ->first();

            $ans = isset($surveyResult->Emp_Ans) ? $surveyResult->Emp_Ans : '';

            if ($showRespondentIdentity) {
                $participantName = $q->first_name . ' ' . $q->last_name;
            } else {
                if (!isset($maskedLabelByEmpTaId[$q->Emp_id])) {
                    $label = $privacy === 'Anonymous' ? 'Anonymous Respondent' : 'Confidential Respondent';
                    $maskedLabelByEmpTaId[$q->Emp_id] = $label . ' #' . $ordinalByEmpTaId[$q->Emp_id];
                }
                $participantName = $maskedLabelByEmpTaId[$q->Emp_id];
            }

            $array[] = [
                "id" => $i,
                "ParticipantName" => $participantName,
                "Question" => $q->Question_Text,
                "Ans" => $ans
            ];

            $i++;
        }

        // M1 / rule 3: an Anonymous survey exports only counts until at least 5 people have answered.
        $data = ($privacy === 'Anonymous' && $TotalResponed < self::ANONYMOUS_MIN_RESPONSES) ? [] : $array;
    
        return Excel::download(new SurveyResultExport($surveyName, $totalRespondents, $responseRate, $avgCompletionTime, $data), 'SurveyResultExport.xlsx');


    }
    public function DownloadQuestionAndAns($id)
    {
        if (Common::checkRouteWisePermission('Survey.Surveylist', config('settings.resort_permissions.view')) == false) {
            return abort(403, 'Unauthorized access');
        }
        // SV-04: results download is HR + GM only.
        if (!$this->isPrivilegedSurveyViewer()) {
            return abort(403, 'Unauthorized access');
        }

        $decodedId = base64_decode($id);
        // M4: LEFT join — a survey created by the master admin must download.
        $parent = ParentSurvey::leftJoin('resort_admins as t2', 't2.id', '=', 'parent_surveys.created_by')
            ->where('parent_surveys.id', $decodedId)
            ->where('parent_surveys.resort_id', $this->resort->resort_id)
            ->first(['parent_surveys.*', 't2.first_name', 't2.last_name', 't2.id as ParentId']);
        if (!$parent) {
            return abort(404, 'Survey not found.');
        }
        $parent->EmployeeName = trim($parent->first_name . ' ' . $parent->last_name) !== '' ? ucfirst($parent->first_name . ' ' . $parent->last_name) : 'Master admin';
        $parent->profileImg = Common::getResortUserPicture($parent->ParentId);

        $Question = SurveyQuestion::where('Parent_survey_id', $decodedId)->get();

        $privacy = $parent->survey_privacy_type ?? null;
        $showRespondentIdentity = $this->canSeeRespondentIdentity($privacy);

        $participantEmpRows = SurveyEmployee::join('employees as t1', 't1.id', '=', 'survey_employees.Emp_id')
            ->join('resort_admins as t2', 't2.id', '=', 't1.Admin_Parent_id')
            ->where('survey_employees.Parent_survey_id', $decodedId)
            ->get(['t1.id as EmpKey', 't2.first_name', 't2.last_name', 't2.id as ParentId'])
            ->values();
        // SV-01: ($idx+1) was invite-order position, stable/reconstructable.
        // Deterministic hash of the real employee id instead — stable
        // across repeated downloads of the same survey.
        $ordinalByKey = $showRespondentIdentity ? [] : $this->stableMaskOrdinals($decodedId, $participantEmpRows->pluck('EmpKey'));
        $participantEmp = $participantEmpRows->map(function ($i, $idx) use ($showRespondentIdentity, $privacy, $ordinalByKey) {
                if ($showRespondentIdentity) {
                    $i->EmployeeName = ucfirst($i->first_name . ' ' . $i->last_name);
                    $i->profileImg = Common::getResortUserPicture($i->ParentId);
                } else {
                    $label = $privacy === 'Anonymous' ? 'Anonymous Respondent' : 'Confidential Respondent';
                    $i->EmployeeName = $label . ' #' . $ordinalByKey[$i->EmpKey];
                    $i->profileImg = asset('resorts_assets/images/user.svg');
                }
                return $i;
            });

        $filename = 'Survey_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $parent->Surevey_title) . '_' . date('Y-m-d') . '.pdf';
        return Pdf::loadView('resorts.Survey.SurveyPages.survey-download-pdf', compact('parent', 'Question', 'participantEmp', 'showRespondentIdentity', 'privacy'))
            ->setPaper('a4', 'portrait')
            ->download($filename);
    }
}

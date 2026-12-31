<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use App\Models\Employee;
use App\Models\ParentSurvey;
use App\Models\SurveyEmployee;
use App\Models\SurveyQuestion;
use App\Models\SurveyResult;
use App\Helpers\Common;
use Carbon\Carbon;
use Validator;
use File;
use Auth;
use URL;
use DB;

class SurveyController extends Controller
{
    protected $user;
    protected $resort_id;
    protected $underEmp_id = [];

    public function __construct()
    {

        if (Auth::guard('api')->check()) {
            $this->user = Auth::guard('api')->user();
            $this->resort_id = $this->user->resort_id;
        }
    }

    public function employeeSurveyDashboard()
    {
    
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            // Get employee linked to this ResortAdmin (same as login: login finds Employee by Emp_id, then ResortAdmin by employee.Admin_Parent_id; we have the token's ResortAdmin, so get Employee by Admin_Parent_id)
            $employee = $this->user->getEmployee ?? $this->user->GetEmployee ?? null;
            if (!$employee || !isset($employee->id)) {
                $employee = Employee::where('Admin_Parent_id', $this->user->id)->first();
            }
            if (!$employee || !isset($employee->id)) {
                return response()->json([
                    'success' => true,
                    'message' => 'Surveys Employee Dashboard',
                    'survey_data' => [
                        'total_count' => 0,
                        'total_pending_count' => 0,
                        'total_complete_count' => 0,
                        'servey_list_data' => [],
                    ],
                ], 200);
            }

            $employee_id = (int) $employee->id;

            // Only surveys for this resort (parent_surveys.resort_id must match logged-in user's resort_id, e.g. 26)
            $surveyCounts = ParentSurvey::join('survey_employees as se', 'se.Parent_survey_id', '=', 'parent_surveys.id')
                ->where('se.Emp_id', $employee_id)
                ->where('parent_surveys.resort_id', $this->resort_id)
                ->whereIn('parent_surveys.Status', ['Publish', 'OnGoing', 'Complete'])
                ->selectRaw("
                    COUNT(*) AS total_count,
                    COUNT(CASE WHEN se.emp_status = 'no' AND parent_surveys.Status IN ('Publish', 'OnGoing') THEN 1 END) AS total_pending_count,
                    COUNT(CASE WHEN se.emp_status = 'yes' AND parent_surveys.Status IN ('Publish', 'OnGoing') THEN 1 END) AS total_complete_count
                ")->first();

            // Get all the surveys with their question count (one row per survey for this employee); match parent_surveys.resort_id to user's resort
            // Creator name/position weren't included at all on this listing
            // endpoint — only the per-survey detail endpoint
            // (employeeSurveyQuestions) had them. Same join pattern as that
            // endpoint (t2=resort_admins, t1=employees, rp=resort_positions
            // via parent_surveys.created_by), left-joined so a survey never
            // disappears from the list if its creator's admin/employee/
            // position record is ever missing.
            $surveyQuestionData = ParentSurvey::join('survey_employees as se', 'se.Parent_survey_id', '=', 'parent_surveys.id')
                ->leftJoin('resort_admins as t2', 't2.id', '=', 'parent_surveys.created_by')
                ->leftJoin('employees as t1', 't1.Admin_Parent_id', '=', 't2.id')
                ->leftJoin('resort_positions as rp', 'rp.id', '=', 't1.Position_id')
                ->where('se.Emp_id', $employee_id)
                ->where('parent_surveys.resort_id', $this->resort_id)
                ->whereIn('parent_surveys.Status', ['Publish', 'OnGoing', 'Complete'])
                ->orderBy('parent_surveys.created_at', 'desc')
                ->select(
                    'parent_surveys.id',
                    'parent_surveys.Surevey_title',
                    'parent_surveys.Start_date',
                    'parent_surveys.End_date',
                    'parent_surveys.Status',
                    'parent_surveys.created_at',
                    'se.id as sur_emp_id',
                    'se.Complete_time',
                    'se.emp_status',
                    't2.id as creator_admin_id',
                    't2.first_name as creator_first_name',
                    't2.last_name as creator_last_name',
                    'rp.position_title as creator_position',
                    \DB::raw('(SELECT COUNT(*) FROM survey_questions WHERE Parent_survey_id = parent_surveys.id) as surveyQuetioncount')
                )
                ->get()
                ->map(function ($row) {
                    // Mobile-friendly: ensure counts are int, add base64 survey_id for questions API
                    $row->surveyQuetioncount = (int) $row->surveyQuetioncount;
                    $row->survey_id = (int) $row->id;
                    $row->survey_id_encoded = base64_encode($row->id);
                    $row->sur_emp_id = (int) ($row->sur_emp_id ?? 0);
                    $row->created_by_name = trim(($row->creator_first_name ?? '') . ' ' . ($row->creator_last_name ?? '')) ?: null;
                    $row->created_by_role = $row->creator_position;
                    $row->created_by_photo = $row->creator_admin_id ? Common::getResortUserPicture($row->creator_admin_id) : null;
                    return $row;
                });

            // When no surveys, first() returns null
            $surveyData = [
                'total_count' => $surveyCounts ? (int) $surveyCounts->total_count : 0,
                'total_pending_count' => $surveyCounts ? (int) $surveyCounts->total_pending_count : 0,
                'total_complete_count' => $surveyCounts ? (int) $surveyCounts->total_complete_count : 0,
                'servey_list_data' => $surveyQuestionData,
                'survey_list_data' => $surveyQuestionData, // alias for mobile (correct spelling)
            ];

            $response = ['success' => true, 'message' => 'Surveys Employee Dashboard', 'survey_data' => $surveyData];
            // Optional debug: add ?debug=1 to request to see which employee/resort the API is using (for troubleshooting "survey not showing")
            if (request()->has('debug') && request()->input('debug') == '1') {
                $response['_debug'] = [
                    'employee_id' => $employee_id,
                    'resort_id' => $this->resort_id,
                    'employee_emp_id' => $employee->Emp_id ?? null,
                ];
            }
            return response()->json($response, 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function employeeSurveyQuestions($surveyId)
    {
    
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $employee = $this->user->getEmployee ?? $this->user->GetEmployee ?? null;
            if (!$employee || !isset($employee->id)) {
                $employee = Employee::where('Admin_Parent_id', $this->user->id)->first();
            }
            if (!$employee || !isset($employee->id)) {
                return response()->json(['success' => false, 'message' => 'Employee not found'], 200);
            }
            $employee_id = (int) $employee->id;
            $id = (int) base64_decode($surveyId);
            if ($id <= 0) {
                return response()->json(['success' => false, 'message' => 'Invalid survey'], 200);
            }

            // Ensure this employee is a participant in this survey (mobile: only show questions if assigned)
            $participantCheck = SurveyEmployee::where('Parent_survey_id', $id)
                ->where('Emp_id', $employee_id)
                ->exists();
            if (!$participantCheck) {
                return response()->json(['success' => false, 'message' => 'Survey not found or you are not a participant'], 200);
            }

            // M4: the creator is looked up with LEFT joins — a survey made by the master admin
            // (no employee row) must still open. ->select() keeps parent_surveys.id from being shadowed.
            $parent = ParentSurvey::leftJoin("resort_admins as t2", "t2.id", "=", "parent_surveys.created_by")
                ->leftJoin('employees as t1', "t1.Admin_Parent_id", "=", "t2.id")
                ->leftJoin('resort_positions as rp', "rp.id", "=", "t1.Position_id")
                ->where("parent_surveys.id", $id)
                ->where("parent_surveys.resort_id", $this->resort_id)
                ->first(['parent_surveys.*', 't2.first_name', 't2.last_name', 't2.id as ParentId', 'rp.position_title']);
            if (!$parent) {
                return response()->json(['success' => false, 'message' => 'Survey not found'], 200);
            }
            // H4 / rule 5: drafts are invisible; a survey that is not yet open (or closed) shows no questions,
            // except a completed person may read back their own answers through employeeSurveyResponses().
            if (!in_array($parent->Status, ['Publish', 'OnGoing', 'Complete'], true)) {
                return response()->json(['success' => false, 'message' => 'Survey not found'], 200);
            }
            if ($parent->Start_date && Carbon::parse($parent->Start_date)->startOfDay()->isFuture()) {
                return response()->json(['success' => false, 'message' => 'This survey opens on ' . Common::formatDate($parent->Start_date) . '.'], 200);
            }

            $parent->EmployeeName                       =   trim(($parent->first_name ?? '') . ' ' . ($parent->last_name ?? '')) !== ''
                                                                ? ucfirst($parent->first_name . ' ' .  $parent->last_name) : 'Master admin';
            $parent->profileImg                         =   Common::getResortUserPicture($parent->ParentId);
            // Privacy hints for the mobile client so it can render the right
            // banner before the participant starts answering.
            $parent->privacy_type                       =   $parent->survey_privacy_type ?? 'Neutral';
            $privacyNotes = [
                'Anonymous'    => 'This is an Anonymous survey. Your responses will not be linked to your identity — even admins cannot see who answered.',
                'Confidential' => 'This is a Confidential survey. Your identity is recorded but only authorised admins (HR / L&D / GM) can see who responded.',
                'Neutral'      => 'This survey is Neutral. Your identity will be visible alongside your answers.',
            ];
            $parent->privacy_note                       =   $privacyNotes[$parent->privacy_type] ?? $privacyNotes['Neutral'];
            $surveyQuestionAnsData = ParentSurvey::join('survey_employees as se', 'se.Parent_survey_id', '=', 'parent_surveys.id')
                ->leftJoin('survey_questions as sq', 'sq.Parent_survey_id', '=', 'parent_surveys.id')
                ->where('se.Emp_id', $employee_id)
                ->where('parent_surveys.resort_id', $this->resort_id)
                ->where('parent_surveys.id', $id)
                ->select(
                    'sq.id as survey_que_id',
                    'sq.Question_Text',
                    'sq.Question_Type',
                    'sq.Total_Option_Json',
                    'sq.Question_Complusory',
                    'se.id as sur_emp_id'
                )
                // Previously nothing here reflected whether THIS employee had
                // actually answered a question — sur_emp_id is just the
                // assignment row id, identical before and after answering,
                // which made "Questions Answered" read as fully answered
                // (e.g. "1 of 1") the moment the survey was opened. A
                // correlated subquery (not a join) avoids row fan-out if a
                // question was ever answered more than once, and also lets
                // the client resume/prefill a previously saved answer.
                ->selectRaw('(SELECT sr.Emp_Ans FROM survey_results sr WHERE sr.Question_id = sq.id AND sr.Survey_emp_ta_id = se.id ORDER BY sr.id DESC LIMIT 1) as previous_answer')
                ->get()
                ->filter(function ($q) {
                    return $q->survey_que_id !== null; // exclude nulls from leftJoin when no questions
                })
                ->map(function ($question) {
                    $question->survey_que_id = (int) $question->survey_que_id;
                    $question->sur_emp_id = (int) $question->sur_emp_id;
                    $question->Total_Option_Json = $question->Total_Option_Json ? json_decode($question->Total_Option_Json) : null;
                    $question->is_answered = $question->previous_answer !== null;
                    return $question;
                })
                ->values();
            $totalQuestionCount = $surveyQuestionAnsData->count();
            $answeredQuestionCount = $surveyQuestionAnsData->where('is_answered', true)->count();
            $surveyData = [
                'parent_data' => $parent,
                'total_question_count' => (int) $totalQuestionCount,
                'answered_question_count' => (int) $answeredQuestionCount,
                'survey_question_data' => $surveyQuestionAnsData,
            ];
            return response()->json(['success' => true, 'message' => 'Surveys Employee Dashboard', 'survey_data' => $surveyData], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function employeeQuestionsAnsStore(Request $request)
    {
    
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'parent_survey_id'                      => 'required|array',
            'parent_survey_id.*'                    => 'required|integer',
            'survey_emp_ta_id'                      => 'required|array',
            'survey_emp_ta_id.*'                    => 'required|integer',
            'question_id'                           => 'required|array',
            'question_id.*'                         => 'required|integer',
            'emp_ans'                               => 'required|array',
            'emp_ans.*'                             => 'required|string|max:255',
            'complete_time'                         => 'required'
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }
        $employee = $this->user->getEmployee ?? $this->user->GetEmployee ?? null;
        if (!$employee || !isset($employee->id)) {
            $employee = Employee::where('Admin_Parent_id', $this->user->id)->first();
        }
        if (!$employee || !isset($employee->id)) {
            return response()->json(['success' => false, 'message' => 'Employee not found'], 200);
        }
        $employee_id = (int) $employee->id;

        // Nothing previously stopped answers being submitted for a survey
        // whose End_date has already passed — trust boundary gap, not just
        // a UI nicety (the closing-date status flip is a separate cron
        // check, this validates the actual write regardless of whether
        // that cron has run yet).
        $targetSurvey = ParentSurvey::where('id', $request->parent_survey_id[0])
            ->where('resort_id', $this->resort_id)
            ->first(['id', 'Status', 'Start_date', 'End_date', 'Allow_edit', 'survey_privacy_type', 'Surevey_title']);
        if (!$targetSurvey) {
            return response()->json(['success' => false, 'message' => 'Survey not found'], 200);
        }
        // H4 / rule 5: answers only while the survey is published and today is between the start
        // date and the end date (end date included until 23:59). Drafts never accept answers.
        if (!in_array($targetSurvey->Status, ['Publish', 'OnGoing'], true)) {
            return response()->json(['success' => false, 'message' => $targetSurvey->Status === 'Complete'
                ? 'This survey has closed and no longer accepts responses.' : 'Survey not found'], 200);
        }
        if ($targetSurvey->Start_date && Carbon::parse($targetSurvey->Start_date)->startOfDay()->isFuture()) {
            return response()->json(['success' => false, 'message' => 'This survey is not open yet.'], 200);
        }
        if (Carbon::parse($targetSurvey->End_date)->endOfDay()->isPast()) {
            return response()->json(['success' => false, 'message' => 'This survey has closed and no longer accepts responses.'], 200);
        }

        if (
            count($request->parent_survey_id) !== count($request->survey_emp_ta_id) ||
            count($request->parent_survey_id) !== count($request->question_id) ||
            count($request->parent_survey_id) !== count($request->emp_ans)
        ) {
            return response()->json(['success' => false, 'message' => 'Array lengths do not match'], 200);
        }

        // SV-02: every entry must reference the same survey the expiry check
        // above validated (parent_survey_id[0]) — otherwise a request could
        // smuggle writes against a different, closed/expired survey past
        // that check via any index other than 0.
        $firstSurveyId = (int) $request->parent_survey_id[0];
        foreach ($request->parent_survey_id as $parentSurveyId) {
            if ((int) $parentSurveyId !== $firstSurveyId) {
                return response()->json(['success' => false, 'message' => 'All answers must belong to the same survey.'], 422);
            }
        }

        // SV-02: survey_emp_ta_id was trusted straight from the client and
        // used as the write key below — an employee who supplied a
        // colleague's survey_employees id (e.g. a nearby sequential id)
        // overwrote that colleague's SurveyResult rows. Verify every
        // (parent_survey_id, survey_emp_ta_id) pair actually belongs to the
        // calling employee, and every question_id actually belongs to that
        // survey, before writing any of them.
        foreach ($request->parent_survey_id as $index => $parentSurveyId) {
            $ownsRow = SurveyEmployee::where('id', (int) $request->survey_emp_ta_id[$index])
                ->where('Parent_survey_id', (int) $parentSurveyId)
                ->where('Emp_id', $employee_id)
                ->exists();
            if (!$ownsRow) {
                return response()->json(['success' => false, 'message' => 'Unauthorized survey participant reference.'], 403);
            }

            $questionBelongsToSurvey = SurveyQuestion::where('id', (int) $request->question_id[$index])
                ->where('Parent_survey_id', (int) $parentSurveyId)
                ->exists();
            if (!$questionBelongsToSurvey) {
                return response()->json(['success' => false, 'message' => 'Invalid question reference.'], 422);
            }
        }

        // H3 / rule 4: every answer must fit its question — a rating is a number on the 1-10 scale,
        // a choice is one of the listed options.
        $questions = SurveyQuestion::where('Parent_survey_id', $firstSurveyId)->get()->keyBy('id');
        foreach ($request->question_id as $index => $qid) {
            if ($error = $this->surveyAnswerError($questions[(int) $qid], (string) $request->emp_ans[$index])) {
                return response()->json(['success' => false, 'message' => $error], 422);
            }
        }

        // Rule 4: after completing, changes are allowed only when the survey allows edits.
        $participantRow = SurveyEmployee::where('id', (int) $request->survey_emp_ta_id[0])->first(['id', 'emp_status']);
        $wasCompleted = $participantRow && $participantRow->emp_status === 'yes';
        if ($wasCompleted && $targetSurvey->Allow_edit !== 'yes') {
            return response()->json(['success' => false, 'message' => 'You have already completed this survey and it does not allow edits.'], 200);
        }

        DB::beginTransaction();
        try {

            // Was a plain bulk insert — resubmitting the same question (e.g.
            // resuming a survey after leaving mid-way) created a second
            // duplicate row instead of updating the first, and there was no
            // way to prefill a previously saved answer on reopen. Upserting
            // per question fixes both: same question answered twice just
            // updates in place, and employeeSurveyQuestions() can now read
            // it back to resume where the employee left off.
            foreach ($request->parent_survey_id as $index => $parentSurveyId) {
                SurveyResult::updateOrCreate(
                    [
                        'Parent_survey_id' => (int) $parentSurveyId,
                        'Survey_emp_ta_id' => (int) $request->survey_emp_ta_id[$index],
                        'Question_id' => (int) $request->question_id[$index],
                    ],
                    [
                        'Emp_Ans' => $request->emp_ans[$index],
                    ]
                );
            }

            // H3 / rule 4: completed only when every compulsory question has an answer.
            $answeredIds = SurveyResult::where('Parent_survey_id', $firstSurveyId)
                ->where('Survey_emp_ta_id', (int) $request->survey_emp_ta_id[0])
                ->where('Emp_Ans', '!=', '')
                ->pluck('Question_id')->map(fn ($q) => (int) $q)->all();
            $compulsoryIds = $questions->where('Question_Complusory', 'yes')->keys()->map(fn ($q) => (int) $q)->all();
            $isComplete = empty(array_diff($compulsoryIds, $answeredIds)) && !empty($answeredIds);

            $existingTime = SurveyEmployee::where('Parent_survey_id', $request->parent_survey_id[0])
                ->where('Emp_id', $employee_id)
                ->value('Complete_time');

            // Parse complete_time (mobile may send H:i:s or HH:MM:SS or similar)
            $timeStr = preg_replace('/\s+/', '', (string) $request->complete_time);
            try {
                $newTimeInSeconds = Carbon::createFromFormat('H:i:s', $timeStr)->secondsSinceMidnight();
            } catch (\Exception $e) {
                try {
                    $newTimeInSeconds = (int) Carbon::parse($timeStr)->secondsSinceMidnight();
                } catch (\Exception $e2) {
                    $newTimeInSeconds = 0;
                }
            }
            $existingTimeInSeconds = 0;
            if ($existingTime) {
                try {
                    $existingTimeInSeconds = Carbon::createFromFormat('H:i:s', $existingTime)->secondsSinceMidnight();
                } catch (\Exception $e) {
                    $existingTimeInSeconds = (int) Carbon::parse($existingTime)->secondsSinceMidnight();
                }
            }

            // Add times together. M3: written as H:i:s without gmdate(), which wrapped after 24 hours
            // (the TIME column holds up to 838 hours).
            $totalTimeInSeconds                         =   min($newTimeInSeconds + $existingTimeInSeconds, 838 * 3600);
            $finalTime                                  =   sprintf('%02d:%02d:%02d', intdiv($totalTimeInSeconds, 3600), intdiv($totalTimeInSeconds % 3600, 60), $totalTimeInSeconds % 60);

            // Update the survey result with the new complete_time
            $updateCompleteTime                         =   SurveyEmployee::where('Parent_survey_id', $request->parent_survey_id[0])
                                                                ->where('Emp_id', $employee_id)
                                                                ->update(['Complete_time' => $finalTime]);

            $justCompleted = false;
            if ($isComplete && !$wasCompleted) {
                $justCompleted = SurveyEmployee::where('id', $request->survey_emp_ta_id[0])
                                                                ->where('Parent_survey_id', $request->parent_survey_id[0])
                                                                ->where('Emp_id', $employee_id)
                                                                ->where('emp_status', 'no')
                                                                ->update(['emp_status' => "yes"]) > 0;
            }

            DB::commit();

            // H2 / rule 2: HR hears once, when the person completes — never on a partial save or an
            // edit, and never for an Anonymous survey (its counts show on the results page).
            if ($justCompleted && $targetSurvey->survey_privacy_type !== 'Anonymous') {
                try {
                    $hrEmployeeIds = Common::getResortHrEmployeeIds($this->resort_id);
                    if (!empty($hrEmployeeIds)) {
                        Common::notifyEmployees(
                            $this->resort_id,
                            $hrEmployeeIds,
                            'Survey Completed',
                            'The survey "' . $targetSurvey->Surevey_title . '" has been completed by ' . trim($this->user->first_name . ' ' . $this->user->last_name) . '.',
                            'Survey',
                            (int) $targetSurvey->id,
                            'survey-completed'
                        );
                    }
                } catch (\Exception $ne) {
                    \Log::warning('Survey completed notification failed: ' . $ne->getMessage());
                }
            }

            return response()->json(['success' => true, 'message' => 'Survey answers saved successfully']);
          
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * Rule 4: the refusal for an answer that does not fit its question, or null. Rating = a number
     * from 1 to 10 (the scale the survey builder shows); Single-Choice = one listed option;
     * Multi-Choice = listed options (one option, a JSON list, or a comma-separated list).
     */
    private function surveyAnswerError($question, string $answer): ?string
    {
        $answer = trim($answer);
        $label = '"' . \Illuminate\Support\Str::limit((string) $question->Question_Text, 60) . '"';
        if ($answer === '') {
            return $question->Question_Complusory === 'yes' ? 'Please answer ' . $label . '.' : null;
        }
        if ($question->Question_Type === 'Rating') {
            return (is_numeric($answer) && (float) $answer >= 1 && (float) $answer <= 10) ? null : 'The answer to ' . $label . ' must be a rating from 1 to 10.';
        }
        if (in_array($question->Question_Type, ['Single-Choice', 'Multi-Choice'], true)) {
            $options = array_map(fn ($o) => trim((string) $o), json_decode((string) $question->Total_Option_Json, true) ?: []);
            if (in_array($answer, $options, true)) return null;
            if ($question->Question_Type === 'Multi-Choice') {
                $picked = json_decode($answer, true);
                $picked = is_array($picked) ? $picked : explode(',', $answer);
                $picked = array_filter(array_map(fn ($p) => trim((string) $p), $picked), 'strlen');
                if ($picked && !array_diff($picked, $options)) return null;
            }
            return 'The answer to ' . $label . ' must be one of its options.';
        }
        return null;
    }

    /**
     * Completed surveys previously couldn't be reopened at all — only a
     * duration value was shown, with no way to see the questions, the
     * employee's own submitted answers, or when it was completed. Modeled
     * on the admin-side GetSurveyResults() per-question join pattern
     * (Resorts/Survey/SurveyController.php), scoped to this employee only.
     */
    public function employeeSurveyResponses($surveyId)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $employee = $this->user->getEmployee ?? $this->user->GetEmployee ?? null;
            if (!$employee || !isset($employee->id)) {
                $employee = Employee::where('Admin_Parent_id', $this->user->id)->first();
            }
            if (!$employee || !isset($employee->id)) {
                return response()->json(['success' => false, 'message' => 'Employee not found'], 200);
            }
            $employee_id = (int) $employee->id;
            $id = (int) base64_decode($surveyId);
            if ($id <= 0) {
                return response()->json(['success' => false, 'message' => 'Invalid survey'], 200);
            }

            $surveyEmployee = SurveyEmployee::where('Parent_survey_id', $id)
                ->where('Emp_id', $employee_id)
                ->first();
            if (!$surveyEmployee) {
                return response()->json(['success' => false, 'message' => 'Survey not found or you are not a participant'], 200);
            }
            if ($surveyEmployee->emp_status !== 'yes') {
                return response()->json(['success' => false, 'message' => 'This survey has not been completed yet'], 200);
            }

            $parent = ParentSurvey::where('id', $id)
                ->where('resort_id', $this->resort_id)
                ->first(['Surevey_title', 'Start_date', 'End_date']);
            if (!$parent) {
                return response()->json(['success' => false, 'message' => 'Survey not found'], 200);
            }

            $questions = SurveyQuestion::where('Parent_survey_id', $id)->orderBy('id')->get(['id', 'Question_Text', 'Question_Type']);

            $responses = $questions->map(function ($q) use ($id, $surveyEmployee) {
                $result = SurveyResult::where('Parent_survey_id', $id)
                    ->where('Survey_emp_ta_id', $surveyEmployee->id)
                    ->where('Question_id', $q->id)
                    ->first();
                return [
                    'question_id'   => (int) $q->id,
                    'question_text' => $q->Question_Text,
                    'question_type' => $q->Question_Type,
                    'answer'        => $result->Emp_Ans ?? null,
                ];
            })->values();

            return response()->json([
                'success' => true,
                'message' => 'Survey responses fetched successfully',
                'data'    => [
                    'survey_title'         => $parent->Surevey_title,
                    'start_date'           => $parent->Start_date,
                    'end_date'             => $parent->End_date,
                    'completion_date'      => $surveyEmployee->updated_at ? $surveyEmployee->updated_at->format('Y-m-d') : null,
                    'completion_time'      => $surveyEmployee->updated_at ? $surveyEmployee->updated_at->format('h:i A') : null,
                    'completion_duration'  => $surveyEmployee->Complete_time,
                    'responses'            => $responses,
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

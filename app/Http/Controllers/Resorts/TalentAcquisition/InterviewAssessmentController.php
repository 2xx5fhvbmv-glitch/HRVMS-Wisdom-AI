<?php
namespace App\Http\Controllers\resorts\talentacquisition;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\InterviewAssessmentForm;
use App\Models\InterviewAssessmentResponseForm;
use App\Models\Resort;
use App\Models\ResortPosition;
use App\Models\ResortAdmin;
use Validator;
use DB;
use App\Helpers\Common;
use Carbon\Carbon;
use URL;
use Barryvdh\DomPDF\Facade\Pdf;

class InterviewAssessmentController extends Controller
{
    public function __construct()
    {
        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;
        $this->rank=  $this->resort->GetEmployee->rank ?? '';
    }
    public function index(){
        if(Common::checkRouteWisePermission('interview-assessment.index',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized access');
        }
        $page_title="Interview Assessment";
        $positionsQuery = ResortPosition::where('status','active')->where('resort_id',$this->resort->resort_id);
        if(in_array((int) $this->rank, [1, 2], true) && !Common::hasFullDataAccess()) {
            $positionsQuery->where('dept_id', $this->resort->GetEmployee->Dept_id);
        }
        $positions = $positionsQuery->get();

        return view('resorts.talentacquisition.interview-assessment.index',compact('page_title','positions'));
    }
    public function list(Request $request)
    {
        $position = $request->get('position');
        $searchTerm = $request->get('searchTerm');

        $forms = InterviewAssessmentForm::select([
            'interview_assessment_forms.id',
            'interview_assessment_forms.form_name',
            't4.position_title as Position',
            'interview_assessment_forms.resort_id',
        ])
        ->join('resort_positions as t4', 't4.id', '=', 'interview_assessment_forms.position')
        ->where('interview_assessment_forms.resort_id', $this->resort->resort_id);

        if(in_array((int) $this->rank, [1, 2], true) && !Common::hasFullDataAccess()) {
            $forms->where('t4.dept_id', $this->resort->GetEmployee->Dept_id);
        }

        $forms->orderBy('interview_assessment_forms.id', 'DESC');

        if ($searchTerm) {
            $forms->where(function ($query) use ($searchTerm) {
                $query->where('interview_assessment_forms.form_name', 'like', "%$searchTerm%")
                    ->orWhere('t4.position_title', 'like', "%$searchTerm%");
            });
        }
        if($position){
            $forms->where('interview_assessment_forms.position',$position);
        }

        $forms ->get();

        $edit_class = '';
        $delete_class = '';
                if(Common::checkRouteWisePermission('interview-assessment.index',config('settings.resort_permissions.edit')) == false){
                    $edit_class = 'd-none';
                }
                if(Common::checkRouteWisePermission('interview-assessment.index',config('settings.resort_permissions.delete')) == false){
                    $delete_class = 'd-none';
                }
        // Do NOT call get() here; pass the query builder to DataTables.
        return datatables()->of($forms)
            ->addColumn('action', function ($row) use ($edit_class, $delete_class) {

                $edit_url = route('interview-assessment.edit', $row->id);
                // $delete_url = route('interview-assessment.delete', $row->id);
                $responses_url = route('interview-assessment.responses', $row->id);
                return "<a href='#' class='btn-tableIcon ta-btn-secondary responses-row-btn' data-url='$responses_url' data-name='" . e($row->form_name) . "' title='Responses'><i class='fa-solid fa-list'></i></a>
                        <a href='$edit_url' class='btn-tableIcon ta-btn-secondary edit-row-btn $edit_class' title='Edit'><i class='fa-solid fa-pen'></i></a>
                        <a href='#' class='btn-tableIcon ta-btn-critical delete-row-btn $delete_class' data-id='$row->id' title='Delete'><i class='fa-solid fa-trash'></i></a>";
            })
            ->addColumn('Position', function ($row) {
                return $row->Position;
            })
            ->addColumn('form_name', function ($row) {
                return $row->form_name;
            })
            ->rawColumns(['Position', 'form_name', 'action'])
            ->make(true);
    }

    public function listResponses(Request $request, $formId)
    {
        // Same visibility rule as list(): rank 1/2 outside HR only see their own department's forms.
        $form = InterviewAssessmentForm::join('resort_positions as t4', 't4.id', '=', 'interview_assessment_forms.position')
            ->where('interview_assessment_forms.resort_id', $this->resort->resort_id)
            ->where('interview_assessment_forms.id', $formId)
            ->when(in_array((int) $this->rank, [1, 2], true) && !Common::hasFullDataAccess(), function ($q) {
                $q->where('t4.dept_id', $this->resort->GetEmployee->Dept_id);
            })
            ->select('interview_assessment_forms.id')
            ->firstOrFail();

        $responses = InterviewAssessmentResponseForm::with(['interviewer', 'interviewee'])
            ->where('form_id', $form->id)
            ->orderBy('id', 'DESC');

        return datatables()->of($responses)
            ->addColumn('interviewee', fn($r) => e(trim(($r->interviewee->first_name ?? '') . ' ' . ($r->interviewee->last_name ?? ''))) ?: '-')
            ->addColumn('interviewer', fn($r) => e(trim(($r->interviewer->first_name ?? '') . ' ' . ($r->interviewer->last_name ?? ''))) ?: '-')
            ->addColumn('submitted', fn($r) => optional($r->created_at)->format('d M Y, h:i A'))
            ->addColumn('action', function ($r) {
                $view = route('interview-assessment.viewResponse', [base64_encode($r->form_id), base64_encode($r->id)]);
                $download = route('interview-assessment.downloadResponsePdf', [base64_encode($r->form_id), base64_encode($r->id)]);
                return "<a href='$view' class='btn-tableIcon ta-btn-secondary' title='View'><i class='fa-solid fa-eye'></i></a>
                        <a href='$download' class='btn-tableIcon ta-btn-secondary' title='Download'><i class='fa-solid fa-download'></i></a>";
            })
            ->rawColumns(['interviewee', 'interviewer', 'action'])
            ->make(true);
    }

    public function create(Request $request)
    {
        if(Common::checkRouteWisePermission('interview-assessment.index',config('settings.resort_permissions.create')) == false){
            return abort(403, 'Unauthorized access');
        }
        $page_title = "Create Interview Assessment";
        $resort_id = $this->resort->resort_id;
        $positions = ResortPosition::where('status','active')->where('resort_id',$this->resort->resort_id)->get();
        return view('resorts.talentacquisition.interview-assessment.create',compact('resort_id','positions','page_title'));
    }
    public function store(Request $request)
    {
        $resortId = $this->resort->resort_id;


        $validator =  Validator::make($request->all(), [
            'form_name' => 'required',
            'position' => 'required',
        ], [
            'form_name.required' => 'Please Enter Form Name.',
            'position.required' => 'Please select Position',
        ]);
        if($validator->fails())
        {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        $form = InterviewAssessmentForm::create([
            'resort_id' => $resortId,
            'form_name' => $request->input('form_name'),
            'position' => $request->input('position'),
            'form_structure' => json_encode($request->input('form_structure')) // Save form as JSON
        ]);
        // dd($form);

        return response()->json(['success' => true, 'form' => $form]);
    }

    public function edit($id)
    {

        if(Common::checkRouteWisePermission('interview-assessment.index',config('settings.resort_permissions.edit')) == false){
            return abort(403, 'Unauthorized access');
        }
        $page_title = "Edit Interview Assessment";
        $resortId = $this->resort->resort_id;
        $form = InterviewAssessmentForm::where('resort_id', $resortId)->findOrFail($id);
        $form->form_structure = json_decode($form->form_structure, true);


        $positions = ResortPosition::where('status','active')->where('resort_id',$this->resort->resort_id)->get();
        return view('resorts.talentacquisition.interview-assessment.edit',compact('resortId','positions','form','page_title'));
    }

    public function update(Request $request, $id)
    {
        $form = InterviewAssessmentForm::where('resort_id', $this->resort->resort_id)->findOrFail($id);

      
        $validator =  Validator::make($request->all(), [
            'form_name' => 'required',
            'position' => 'required',
        ], [
            'form_name.required' => 'Please Enter Form Name.',
            'position.required' => 'Please select Position',
        ]);
        if($validator->fails())
        {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        $form->update([
            'form_name' => $validatedData['form_name'],
            'position' => $validatedData['position'],
            'form_structure' => $validatedData['form_structure'], // Save updated structure
        ]);

        return redirect()->route('interview-assessment.index')->with('success', 'Form updated successfully.');
    }

    public function delete($id)
    {
        $form = InterviewAssessmentForm::where('resort_id', $this->resort->resort_id)->findOrFail($id);
        $form->delete();

        return response()->json(['success' => 'Form deleted successfully.']);
    }

    public function show($position_id,$applicant_id)
    {
        $page_title = "View Interview Assessment";
        $position_id = base64_decode($position_id);
        $applicant_id = base64_decode($applicant_id);

        $form = InterviewAssessmentForm::where('position',$position_id)->where('resort_id', $this->resort->resort_id)->get();

        if ($form->isEmpty()) {
            return redirect()->back()->with('error', 'Interview Assessment Form has not been created for this job position yet. Please create one first from the Interview Assessment section.');
        }

        $interviewer_id = $this->resort->id;
        $interviewee_id = $applicant_id;

        // Get current user's rank name
        $rankConfig = config('settings.Position_Rank');
        $userRank = $this->rank;
        $userRankName = $rankConfig[$userRank] ?? '';

        // HR dept members → treat as "HR" regardless of numeric rank.
        $employee = $this->resort->GetEmployee ?? null;
        if ($employee) {
            $userDeptName = \App\Models\ResortDepartment::where('id', $employee->Dept_id)->value('name') ?? '';
            if (Common::isHRDepartment($employee->Dept_id)) {
                $userRankName = 'HR';
            }
        }

        $filteredStructure = [];
        $otherSectionsData = [];

        if ($form->isNotEmpty()) {
            $fullStructure = json_decode(json_decode($form[0]->form_structure), true) ?: [];

            // Detect mode: does ANY field carry per-field responder_roles?
            // Yes  → per-field role gating (new flow).
            // No   → fall back to the legacy H1-section filter so existing
            //        forms keep working until HR re-saves them.
            $hasPerFieldRoles = false;
            foreach ($fullStructure as $f) {
                if (!empty($f['responder_roles'])) { $hasPerFieldRoles = true; break; }
            }

            if ($hasPerFieldRoles) {
                // ── Per-field role gating ───────────────────────────────
                // Every field is sent to the renderer. Fields the viewer is
                // NOT a responder for get marked _readonly + _assigned_to
                // (string of role names) so the view can render them as a
                // disabled input with a "To be filled by: X, Y" label.
                foreach ($fullStructure as $field) {
                    $roles = (array) ($field['responder_roles'] ?? []);
                    if (empty($roles) || $this->roleMatchesViewer($userRankName, $roles)) {
                        // Editable for this viewer.
                        $field['_readonly'] = false;
                        $field['_assigned_to'] = '';
                    } else {
                        $field['_readonly'] = true;
                        $field['_assigned_to'] = implode(', ', $roles);
                    }
                    $filteredStructure[] = $field;
                }
            } else {
                // ── Legacy H1-section filter ────────────────────────────
                $sections = [];
                $currentSection = null;
                foreach ($fullStructure as $field) {
                    if (($field['type'] ?? '') === 'header' && ($field['subtype'] ?? '') === 'h1') {
                        $currentSection = trim(strip_tags($field['label'] ?? ''));
                        $sections[$currentSection] = [];
                    }
                    if ($currentSection !== null) {
                        $sections[$currentSection][] = $field;
                    }
                }
                foreach ($sections as $sectionName => $sectionFields) {
                    if (strcasecmp($sectionName, $userRankName) === 0) {
                        $filteredStructure = array_merge($filteredStructure, $sectionFields);
                    }
                }

                // Pull existing responses from OTHER ranks for read-only
                // display — only relevant under the section-based flow.
                $otherResponses = DB::table('interview_assessment_responses as iar')
                    ->join('resort_admins as ra', 'ra.id', '=', 'iar.interviewer_id')
                    ->leftJoin('employees as emp', 'emp.Admin_Parent_id', '=', 'ra.id')
                    ->leftJoin('resort_departments as rd', 'rd.id', '=', 'emp.Dept_id')
                    ->where('iar.form_id', $form[0]->id)
                    ->where('iar.interviewee_id', $applicant_id)
                    ->where('iar.interviewer_id', '!=', $interviewer_id)
                    ->select('iar.*', 'emp.rank as interviewer_rank', 'ra.first_name', 'ra.last_name', 'rd.name as dept_name', 'emp.Dept_id as interviewer_dept_id')
                    ->get();

                foreach ($otherResponses as $resp) {
                    $respRankName = isset($resp->interviewer_rank) ? ($rankConfig[$resp->interviewer_rank] ?? 'Unknown') : 'Unknown';
                    if (Common::isHRDepartment($resp->interviewer_dept_id ?? null)) {
                        $respRankName = 'HR';
                    }
                    $respSectionFields = $sections[$respRankName] ?? [];
                    if (!empty($respSectionFields)) {
                        $otherSectionsData[] = [
                            'rankName' => $respRankName,
                            'interviewer_name' => trim(($resp->first_name ?? '') . ' ' . ($resp->last_name ?? '')),
                            'fields' => $respSectionFields,
                            'responses' => json_decode($resp->responses, true),
                            'submitted_at' => $resp->created_at,
                        ];
                    }
                }
            }

            // Current user's own previous submission (for pre-fill).
            $existingResponse = InterviewAssessmentResponseForm::where('form_id', $form[0]->id)
                ->where('interviewee_id', $applicant_id)
                ->where('interviewer_id', $interviewer_id)
                ->first();
        } else {
            $existingResponse = null;
        }

        $existingResponseData = $existingResponse ? json_decode($existingResponse->responses, true) : null;

        return view('resorts.talentacquisition.interview-assessment.show',compact('form','interviewer_id','interviewee_id','page_title','filteredStructure','existingResponseData','otherSectionsData','userRankName'));
    }

    /**
     * True when the viewer's role name (rank name OR "HR" for HR-dept members)
     * appears in the field's responder_roles list. Case-insensitive.
     */
    private function roleMatchesViewer(string $viewerRoleName, array $fieldRoles): bool
    {
        if ($viewerRoleName === '') return false;
        foreach ($fieldRoles as $r) {
            if (strcasecmp((string) $r, $viewerRoleName) === 0) return true;
        }
        return false;
    }

    public function saveResponse(Request $request, $formId)
    {
        // Validate the incoming request data. exists: alone isn't tenant-scoped —
        // without the resort_id constraint a client could submit an interviewee_id
        // belonging to another resort's applicant.
        $validated = $request->validate([
            'interviewee_id' => [
                'required',
                \Illuminate\Validation\Rule::exists('applicant_form_data', 'id')->where('resort_id', $this->resort->resort_id),
            ],
        ]);

        try {
            // Fetch the authenticated user (interviewer)
            $interviewer = $this->resort->id;

            // Ensure the interviewer has a signature
            if (!$this->resort->signature_img) {
                if ($request->ajax()) {
                    return response()->json(['success' => false, 'message' => 'Authorized signature is missing. Please upload it first from your profile page.'], 422);
                }
                return redirect()->back()->with('error', 'Authorized signature is missing. Please upload it first from your profile page.');
            }
            // Frozen HERE, at the moment this interviewer submits — never
            // re-derived later from the live ResortAdmin.signature_img, so
            // the response PDF keeps showing the exact signature used even
            // if this admin later re-uploads a new one or leaves. Was
            // previously just re-reading the live signature_img path on
            // every render instead of freezing a copy.
            $signatureFields = Common::snapshotSignature($this->resort->id, 'interview-assessment', $formId . '-' . $interviewer . '-' . $validated['interviewee_id']);
            $signature = $signatureFields['signature_img'] ?? null;

            // Initialize an empty responses array
            $responses = [];
            foreach ($request->all() as $key => $value) {
                if (in_array($key, ['_token', 'interviewer_id', 'interviewee_id'])) {
                    continue;
                }
                if ($value !== null) {
                    $responses[$key] = $value;
                }
            }

            // ── Phase 3: per-field role enforcement ─────────────────────
            // Only persist values for fields whose responder_roles include
            // the viewer (or fields with no role restriction at all).
            // Without this guard a savvy user could POST a hidden field
            // name from another role's section.
            // Scope by resort_id so a client can't inject a fake response
            // against another resort's interview assessment form.
            $formRow = InterviewAssessmentForm::where('resort_id', $this->resort->resort_id)->find($formId);
            if (!$formRow) {
                $msg = 'Interview assessment form not found.';
                if ($request->ajax()) {
                    return response()->json(['success' => false, 'message' => $msg], 404);
                }
                return redirect()->back()->with('error', $msg);
            }
            if ($formRow) {
                $structure = json_decode(json_decode($formRow->form_structure), true) ?: [];
                $rankConfig = config('settings.Position_Rank');
                $viewerRoleName = $rankConfig[$this->rank] ?? '';
                if (($emp = $this->resort->GetEmployee ?? null)) {
                    $deptName = \App\Models\ResortDepartment::where('id', $emp->Dept_id)->value('name') ?? '';
                    if (Common::isHRDepartment($emp->Dept_id)) {
                        $viewerRoleName = 'HR';
                    }
                }

                $rejected = [];
                $kept = [];
                foreach ($responses as $name => $value) {
                    $allowed = true;
                    $fieldRef = null;
                    foreach ($structure as $field) {
                        if (($field['name'] ?? null) !== $name) continue;
                        $fieldRef = $field;
                        $roles = (array) ($field['responder_roles'] ?? []);
                        if (!empty($roles) && !$this->roleMatchesViewer($viewerRoleName, $roles)) {
                            $allowed = false;
                        }
                        break;
                    }
                    if ($allowed) {
                        $kept[$name] = $value;
                        continue;
                    }
                    // Disallowed — only flag as a violation if the viewer
                    // actually entered a value. Disabled inputs still post
                    // empty strings (or empty arrays for checkbox-group),
                    // and rejecting those would block every submit.
                    $hasRealValue = is_array($value)
                        ? count(array_filter($value, fn($v) => $v !== null && $v !== ''))
                        : ($value !== null && $value !== '');
                    if ($hasRealValue) {
                        $rejected[] = ($fieldRef && isset($fieldRef['label'])) ? $fieldRef['label'] : $name;
                    }
                }
                $responses = $kept;

                if (!empty($rejected)) {
                    $msg = 'You are not authorised to fill these fields: ' . implode(', ', $rejected);
                    if ($request->ajax()) {
                        return response()->json(['success' => false, 'message' => $msg], 422);
                    }
                    return redirect()->back()->with('error', $msg);
                }
            }

            // Check if responses are empty
            if (empty($responses)) {
                if ($request->ajax()) {
                    return response()->json(['success' => false, 'message' => 'No responses were submitted.'], 422);
                }
                return redirect()->back()->with('error', 'No responses were submitted.');
            }

            // Check if this interviewer already submitted — update instead of creating duplicate
            $existing = InterviewAssessmentResponseForm::where('form_id', $formId)
                ->where('interviewer_id', $interviewer)
                ->where('interviewee_id', $validated['interviewee_id'])
                ->first();

            if ($existing) {
                $existing->update([
                    'interviewer_signature' => $signature,
                    'signature_name' => $signatureFields['name'] ?? null,
                    'signed_at' => $signatureFields['timestamp'] ?? null,
                    'responses' => json_encode($responses),
                ]);
                $message = 'Response updated successfully!';
            } else {
                InterviewAssessmentResponseForm::create([
                    'form_id' => $formId,
                    'interviewer_id' => $interviewer,
                    'interviewee_id' => $validated['interviewee_id'],
                    'interviewer_signature' => $signature,
                    'signature_name' => $signatureFields['name'] ?? null,
                    'signed_at' => $signatureFields['timestamp'] ?? null,
                    'responses' => json_encode($responses),
                ]);
                $message = 'Response saved successfully!';
            }

            if ($request->ajax()) {
                return response()->json(['success' => true, 'message' => $message]);
            }
            return redirect()->back()->with('success', $message);
        } catch (\Exception $e) {
            \Log::error('Error saving interview response: ' . $e->getMessage());

            if ($request->ajax()) {
                return response()->json(['success' => false, 'message' => 'Failed to save the response. Please try again.'], 500);
            }
            return redirect()->back()->with('error', 'Failed to save the response. Please try again.');
        }
    }

    public function viewResponse($formId, $responseId)
    {
        try {
            $page_title = "View Interview Assessment Response";
            $formId = base64_decode($formId);
            $responseId = base64_decode($responseId);
            // Fetch the response along with the form structure for rendering.
            // whereHas('form', ...resort_id) — without it, any responseId/formId
            // pair leaks another resort's full interview assessment answers.
            $response = InterviewAssessmentResponseForm::with(['interviewer', 'interviewee', 'form'])
                ->where('id', $responseId)
                ->where('form_id', $formId)
                ->whereHas('form', function ($q) {
                    $q->where('resort_id', $this->resort->resort_id);
                    // R11-M5: same visibility as listResponses() — rank 1/2 outside HR only their own department's forms.
                    if (in_array((int) $this->rank, [1, 2], true) && !Common::hasFullDataAccess()) {
                        $q->whereIn('position', \App\Models\ResortPosition::select('id')->where('dept_id', $this->resort->GetEmployee->Dept_id));
                    }
                })
                ->firstOrFail();

            // dd($response);

            // Decode the stored JSON responses
            $responses = json_decode($response->responses, true);

            // Fetch the form structure
            $form = InterviewAssessmentForm::where('resort_id', $this->resort->resort_id)->findOrFail($formId);
            $formStructure = json_decode(json_decode($form->form_structure), true) ?: [];

            return view('resorts.talentacquisition.interview-assessment.viewResponse', compact('response', 'responses', 'formStructure','page_title'));
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            abort(404);   // R11-M5: was swallowed below into an empty 200 page
        } catch (\Exception $e) {
            \Log::error('Error saving interview response: ' . $e->getMessage());

            // return redirect()->back()->withErrors(['error' => 'Failed to load the response. ' . $e->getMessage()]);
        }
    }

    /**
     * Download the submitted response as a PDF — the interviewer's frozen
     * signature (Common::snapshotSignature(), captured in saveResponse()
     * at the moment they submitted) is read straight off the response
     * row, never re-derived from the live ResortAdmin.signature_img.
     * Falls back to a typed-name-only entry for responses submitted
     * before this feature existed.
     */
    public function downloadResponsePdf($formId, $responseId)
    {
        $formId = base64_decode($formId);
        $responseId = base64_decode($responseId);

        $response = InterviewAssessmentResponseForm::with(['interviewer', 'interviewee', 'form'])
            ->where('id', $responseId)
            ->where('form_id', $formId)
            ->whereHas('form', function ($q) {
                $q->where('resort_id', $this->resort->resort_id);
                // R11-M5: same visibility as listResponses() — rank 1/2 outside HR only their own department's forms.
                if (in_array((int) $this->rank, [1, 2], true) && !Common::hasFullDataAccess()) {
                    $q->whereIn('position', \App\Models\ResortPosition::select('id')->where('dept_id', $this->resort->GetEmployee->Dept_id));
                }
            })
            ->firstOrFail();

        $responses = json_decode($response->responses, true) ?: [];
        $form = InterviewAssessmentForm::where('resort_id', $this->resort->resort_id)->findOrFail($formId);
        $formStructure = json_decode(json_decode($form->form_structure), true) ?: [];

        $resort = Resort::find($this->resort->resort_id);
        $letterhead = Common::getLetterheadData($this->resort->resort_id);

        $signatures = !empty($response->signature_name)
            ? [[
                'name'          => $response->signature_name,
                'signature_img' => $response->interviewer_signature,
                'timestamp'     => $response->signed_at,
            ]]
            : [[
                'name'          => $letterhead['signatoryName'] ?: 'Human Resources Department',
                'signature_img' => null,
                'timestamp'     => null,
            ]];

        $pdf = Pdf::loadView('resorts.talentacquisition.interview-assessment.response_pdf', [
            'response'       => $response,
            'responses'      => $responses,
            'formStructure'  => $formStructure,
            'resort'         => $resort,
            'resortLogo'     => Common::GetResortLogo($this->resort->resort_id),
            'letterhead'     => $letterhead,
            'signatures'     => $signatures,
        ])->setPaper('a4', 'portrait');
        $pdf->getDomPDF()->getOptions()->set('isRemoteEnabled', true);

        return $pdf->download('Interview_Assessment_' . $response->id . '.pdf');
    }

}
?>

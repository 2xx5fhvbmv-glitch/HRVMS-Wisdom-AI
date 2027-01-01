<?php

namespace App\Http\Controllers\Resorts\GrievanceAndDisciplinery;
use DB;
use URL;
use Auth;
use Carbon\Carbon;
use App\Models\Resort;
use App\Helpers\Common;
use App\Helpers\StorageHelper;
use App\Models\Employee;
use App\Models\ActionStore;
use App\Models\OffensesModel;
use Illuminate\Http\Request;
use App\Models\GrievanceCategory;
use App\Models\GrievanceSubcategory;
use App\Models\GrivanceSubmissionModel;
use App\Models\GrivanceSubmissionWitness;
use Illuminate\Support\Facades\Validator;

use App\Models\GrievanceCommitteeMemberChild;
use App\Models\GrievanceCommitteeMemberParent;
use App\Models\GrivanceInvestigationChildModel;
use App\Models\GrivanceInvestigationModel;
use App\Models\GrivanceKeyPerson;
use App\Services\AnonymousGrievance;
use App\Http\Controllers\Controller;
use App\Events\ResortNotificationEvent;
use Barryvdh\DomPDF\Facade\Pdf;
class GrivanceController extends Controller
{    public $resort;
    public $reporting_to;
    protected $underEmp_id=[];
    public function __construct()
    {
        $this->resort = $resortId = auth()->guard('resort-admin')->user();
        if(!$this->resort) return;
        if($this->resort->is_master_admin == 0){
            $this->reporting_to = isset($this->resort->GetEmployee) ? $this->resort->GetEmployee->id:3;
            $this->underEmp_id = Common::getSubordinates( $this->reporting_to);
        }
    }
    public function GrivanceIndex(Request $request)
    {

        // W2-F: a committee member of any rank may open the list of their assigned cases without the page tick.
        $isGrievanceCommitteeMember = GrievanceCommitteeMemberChild::where('Committee_Member_Id', optional($this->resort->GetEmployee)->id ?? 0)->exists();
        if(Common::checkRouteWisePermission('GrievanceAndDisciplinery.grivance.GrivanceIndex',config('settings.resort_permissions.view')) == false && !$isGrievanceCommitteeMember){
            return abort(403, 'Unauthorized action.');
        }
        $page_title = 'Grievance List';
        $assinged_id = isset($this->resort->GetEmployee) ? $this->resort->GetEmployee->id:0;
        $current_rank = isset($this->resort->GetEmployee->rank) ? $this->resort->GetEmployee->rank: 3 ;
        $Rank = config('settings.Position_Rank');

        // HR-department HOD/EXCOM (rank 1/2) map to "HOD"/"EXCOM" by raw
        // rank alone, which routes them into the committee-membership+
        // investigation-record join below and hides every unassigned
        // grievance from real HR staff. Promote to "HR" the same way other
        // modules resolve an effective rank from department.
        if (!in_array($current_rank, [3, 8]) && Common::isHRDepartment($this->resort->GetEmployee->Dept_id ?? null)) {
            $current_rank = 3;
        }

        if (isset($Rank[$current_rank]))
        {
            $rankKey = $Rank[ $current_rank];
        }

        if($this->resort->is_master_admin != 0){
            $rankKey = "HR";
        }

        $flag_to_show="";
        $rankKey = $rankKey ?? null;

        // W2-F (founder rule 2026-12-12): HR sees every open case, the GM the escalated ones, anyone else (any
        // rank) only the cases assigned to a committee they sit on. Was: every rank-4 manager of any
        // department shared the GM branch, and non-HR committee members of rank 5+ got an empty list.
        $GrivanceSubmissionModel = Common::scopeGrievancesForViewer(
            GrivanceSubmissionModel::with(['category','GetEmployee'])
                ->where('grivance_submission_models.resort_id', $this->resort->resort_id)
                ->whereNotIn('grivance_submission_models.status', ['resolved','rejected'])
        )->get();


        if($request->ajax())
        {

            $edit_class   = '';
            $delete_class = '';

            if(Common::checkRouteWisePermission('GrievanceAndDisciplinery.grivance.GrivanceIndex', config('settings.resort_permissions.create')) || Common::checkRouteWisePermission('GrievanceAndDisciplinery.grivance.GrivanceIndex', config('settings.resort_permissions.edit'))) {
                $edit_class = '';
            }
            else
            {
                $edit_class = 'd-none';
            }

            if (!Common::checkRouteWisePermission('GrievanceAndDisciplinery.grivance.GrivanceIndex', config('settings.resort_permissions.delete'))) {
                $delete_class = 'd-none';
            }

            // Verify-2 M2: the XHR carried the full model + GetEmployee (name, photo, ...) even when the column
            // showed "Confidential". Send only these fields, and no identity for a confidential ('Yes') or
            // anonymous ('No') submission unless this viewer is in Identity_Disclosed_To.
            $days = \App\Services\CaseDeadlines::days((int) $this->resort->resort_id);
            $rows = collect($GrivanceSubmissionModel ?? [])->map(function ($g) use ($assinged_id, $days) {
                $masked = in_array($g->Grivance_Submission_Type, ['Yes', 'No'], true)
                    && !in_array($assinged_id, $g->Identity_Disclosed_To ?? []);
                $admin = optional($g->GetEmployee)->resortAdmin;
                return [
                    'id'                     => $g->id,
                    'Grievance_Id'           => $g->Grivance_id,
                    'Grivance_CategoryName'  => $g->category->Category_Name ?? '',
                    'Grivance_EmployeeName'  => $masked ? '<span class="text-muted">Confidential</span>'
                                                 : ($admin ? e($admin->first_name . ' ' . $admin->last_name) : 'N/A'),
                    'Confidentiality'        => $g->Grivance_Submission_Type === 'Yes' ? 'Confidential'
                                                 : ($g->Grivance_Submission_Type === 'No' ? 'Anonymous' : 'NotApplicable'),
                    'status'                 => $g->status,
                    'Overdue'                => \App\Services\CaseDeadlines::isOverdue($g, $days),
                    'SentToGM'               => $g->SentToGM,
                    'Gm_Decision'            => $g->Gm_Decision,
                    'created_at'             => $g->getRawOriginal('created_at'),
                    'CreatedAt'              => $g->created_at ? $g->created_at->format('d M Y') : '—',
                ];
            });

            return datatables()->of($rows)
            ->addColumn('Action', function ($row) use ($rankKey ,$edit_class, $delete_class) {
                $id = base64_encode($row['id']);

                    $string='';
                if($row['SentToGM'] =="Yes" &&  $rankKey =="GM")
                {
                    $string='<a target="_blank" href="'. route('GrievanceAndDisciplinery.config.Investigationinfo',$id) .'" class="btn-tableIcon btnIcon-blue me-1 edit-row-btn '.$edit_class.'" data-cat-id="' . e($id) . '">
                    <i class="fas fa-info"></i>
                    </a>';
                }
                elseif($row['SentToGM'] == "No")
                {
                    $string='<a target="_blank" title="View Report" href="'. route('GrievanceAndDisciplinery.config.Investigationinfo',$id) .'" class="btn-tableIcon btnIcon-blue me-1 edit-row-btn '.$edit_class.'" data-cat-id="' . e($id) . '">
                    <i class="fas fa-info"></i>
                    </a>
                    <a target="_blank" title="Investigation Workspace" href="'. route('GrievanceAndDisciplinery.config.Investigation',$id) .'" class="btn-tableIcon btnIcon-blue me-1 edit-row-btn '.$delete_class.'" data-cat-id="' . e($id) . '">
                    <i class="fas fa-balance-scale"></i>
                    </a>';
                }
                else
                {
                    $string='<a target="_blank" href="javascript:Void(0)">Waiting for GM Response</a>';

                }
                if(isset($row['Gm_Decision']))
                {
                    $string.='<a target="_blank" href="javascript:Void(0)">GM Response : '.e($row['Gm_Decision']).'</a>';
                }
                        return '
                            <div  class="d-flex align-items-center">
                                '.$string.'
                            </div>';
            })
            ->addColumn('Status', function ($row) {
                return $row['status'] == "in_review" ? "In Review" : ucfirst((string) $row['status']);
            })
            ->rawColumns(['Grivance_EmployeeName','Action'])
            ->make(true);
        }
        return view('resorts.GrievanceAndDisciplinery.grivance.index',compact('page_title'));
    }

    public function CreateGrivance()
    {
        $page_title="Create Grievance Submission";
        $GrievanceCategory = GrievanceCategory::where("resort_id",$this->resort->resort_id)->get();
        $GrievanceSubcategory =  GrievanceSubcategory::where('resort_id',$this->resort->resort_id)->get();
        $Employee =  Employee::with(['resortAdmin'])->where('resort_id',$this->resort->resort_id)->get();
        return view('resorts.GrievanceAndDisciplinery.grivance.create',compact('page_title','GrievanceCategory','GrievanceSubcategory','Employee'));
    }

    public function GetEmployeeDetails(Request $request)
    {
        // W1-1: grievance module users only (same tick as the grievance list).
        if (Common::checkRouteWisePermission('GrievanceAndDisciplinery.grivance.GrivanceIndex', config('settings.resort_permissions.view')) == false) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        $emp_id = base64_decode($request->emp);


        try
        {
            // Tenant-scoped — this endpoint is reachable directly (not just
            // through the already-scoped dropdown that normally feeds it)
            // and previously returned any resort's employee by id.
            $Employee =  Employee::with(['resortAdmin','department','position'])
                            ->where('id',$emp_id)
                            ->where('resort_id', $this->resort->resort_id)
                            ->first();

            if (!$Employee) {
                return response()->json(['error' => 'Failed to Find Employee Details'], 404);
            }

            $Superviser = Employee::with(['resortAdmin'])
                            ->where('id',$Employee->reporting_to)
                            ->where('resort_id', $this->resort->resort_id)
                            ->first();
            // W1-1: only what the form fills in — never the full row (salary, passport, ...).
            $data=[
                'Employee' => [
                    'Emp_id'         => $Employee->Emp_id,
                    'DepartmentName' => $Employee->department->name ?? null,
                    'PositionName'   => $Employee->position->position_title ?? null,
                ],
                'Superviser' => $Superviser ? ['Main_Name' => trim(($Superviser->resortAdmin->first_name ?? '') . ' ' . ($Superviser->resortAdmin->last_name ?? ''))] : null,
            ];
            return response()->json([
                    'success' => true,
                    'data' =>$data,
                ], 200);
        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Find Employee Details'], 500);
        }
    }

    public function GrievanceSubmiteStore(Request $request)
    {
        // Audit 2026-12-23 M2: nothing was validated — another organization's category id, no sub category (the
        // case page then 404s on its inner join), any file type/size. Same fields the form marks required.
        $resortId = $this->resort->resort_id;
        $anonymous = $request->Confidential != 'option1' && $request->Anonymous == 'option2';
        $validator = Validator::make($request->all(), [
            'Grivance_Cat_id'                   => ['required', \Illuminate\Validation\Rule::exists('grievance_categories', 'id')->where('resort_id', $resortId)],
            'Grivance_Sub_cat'                  => ['required', \Illuminate\Validation\Rule::exists('grievance_subcategories', 'id')->where('resort_id', $resortId)->where('Grievance_Cat_id', $request->Grivance_Cat_id)],
            'Employee_id'                       => [$anonymous ? 'nullable' : 'required', 'string'],
            'date'                              => ['required', 'string', 'max:30'],
            'Grivance_description'              => ['required', 'string', 'max:10000'],
            'Grivance_Eexplination_description' => ['required', 'string', 'max:10000'],
            'location'                          => ['nullable', 'string', 'max:255'],
            'witness_id'                        => ['nullable', 'array'],
            'Attachments'                       => ['nullable', 'array'],
            'Attachments.*'                     => ['file', 'mimes:png,jpg,jpeg,gif,svg,webp,heic,heif,pdf', 'max:5120'],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }
        // Neither the grievant nor any witness id was ever checked against
        // the caller's resort — any employee id from any resort could be
        // written in here (the actual storage-side mechanism behind
        // cross-resort witnesses/grievants showing up).
        // N6: an anonymous case never stores who it is from, whatever the browser sent.
        $employeeId = $anonymous ? null : base64_decode($request->Employee_id);
        if (!$anonymous && !Employee::where('id', $employeeId)->where('resort_id', $this->resort->resort_id)->exists()) {
            return response()->json(['success' => false, 'message' => 'Invalid employee.'], 422);
        }
        $witnessIds = [];
        if (!empty($request->witness_id)) {
            foreach ($request->witness_id as $v) {
                $witnessIds[] = base64_decode($v);
            }
            $validWitnessCount = Employee::whereIn('id', $witnessIds)->where('resort_id', $this->resort->resort_id)->count();
            if ($validWitnessCount !== count(array_unique($witnessIds))) {
                return response()->json(['success' => false, 'message' => 'One or more witnesses are invalid.'], 422);
            }
        }

        $path = config('settings.GrivanceAttachments');
        if($request->Confidential =="option1")
        {
            $Grivance_Submission_Type =  "Yes";
        }
        else if($request->Anonymous =="option2")
        {
            $Grivance_Submission_Type =  "No";
        }
        else
        {
            $Grivance_Submission_Type =  "NotApplicable";
        }


        // M2 / C2: the case row, its files and witnesses are one write; the case number is taken under a lock
        // inside it (Common::getGriveanceID).
        DB::beginTransaction();
        try {
        $GrivanceSubmission = GrivanceSubmissionModel::create([
                                            "Grivance_id"=>Common::getGriveanceID(),
                                            'Grivance_Cat_id'=>$request->Grivance_Cat_id,
                                            'Grivance_Sub_cat'=>$request->Grivance_Sub_cat,
                                            'Employee_id'=>$employeeId,
                                            'status'=>'pending',
                                            'date'=> date('Y-m-d',strtotime($request->date)),
                                            'Grivance_description'=>$request->Grivance_description,
                                            'Grivance_date_time'=>isset($request->Grivance_date_time) ? Carbon::parse($request->Grivance_date_time)->format('Y-m-d H:i:s'):date('Y-m-d H:i:s') ,
                                            'location'=>$request->location,
                                            'Grivance_Eexplination_description'=>$request->Grivance_Eexplination_description,
                                            'Grivance_Submission_Type'=>$Grivance_Submission_Type,
                                            'resort_id'=>$this->resort->resort_id,
                                            
                                            ]);

        $Path = $path."/".$this->resort->resort->resort_id."/".$GrivanceSubmission->Grivance_id;

        $caseCode = $anonymous ? AnonymousGrievance::issueCode($GrivanceSubmission) : null;
        if ($anonymous && $request->hasFile('Attachments')) {
            GrivanceSubmissionModel::where('id', $GrivanceSubmission->id)->toBase()
                ->update(['Attachements' => AnonymousGrievance::storeFiles($request->file('Attachments'), $Path)]);
        }
        elseif($request->hasFile('Attachments'))
        {
            $collection =array();
            foreach($request->Attachments as $file)
            {
                $newsimg = $file->getClientOriginalName();
                StorageHelper::put($Path.'/'.$newsimg, file_get_contents($file->getRealPath()));
                $collection[]= $newsimg;
            }
            GrivanceSubmissionModel::where('Grivance_id', $GrivanceSubmission->Grivance_id)
            ->update(['Attachements' => implode(",", $collection)]);
        }
        foreach ($witnessIds as $witnessId) {
            GrivanceSubmissionWitness::create(["Witness_id" => $witnessId,"G_S_Parent_id" => $GrivanceSubmission->id,'Wintness_Status'=>'Active']);
        }
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Grievance submission failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'error' => 'Failed to submit the grievance.'], 500);
        }

        // Audit 2026-12-23 M3: filed from the portal in someone else's name (created_by keeps the real author) —
        // tell that employee, unless it was filed anonymously (rule 10: nothing goes back to an anonymous filer).
        $filerEmployeeId = optional($this->resort->GetEmployee)->id;
        if ((int) $filerEmployeeId !== (int) $employeeId && $Grivance_Submission_Type !== 'No') {
            try {
                Common::notifyEmployees($resortId, [$employeeId], 'Grievance Filed For You',
                    'Grievance ' . $GrivanceSubmission->Grivance_id . ' was filed on your behalf by ' . trim(($this->resort->first_name ?? '') . ' ' . ($this->resort->last_name ?? '')) . '.',
                    'Grievance And Disciplinery ', $GrivanceSubmission->id);
            } catch (\Exception $e) {
                \Log::warning('Grievance on-behalf notification failed: ' . $e->getMessage());
            }
        }

        // Web submission path never notified HR at all (mobile's
        // GrievanceStore() already does via the same helper) — HR only
        // found out about a new grievance by manually checking the list.
        $hrEmployeeIds = Common::getResortHrEmployeeIds($this->resort->resort_id);
        if (!empty($hrEmployeeIds)) {
            Common::sendMobileNotification(
                $this->resort->resort_id,
                2,
                null,
                null,
                'Grievance Submission',
                'A grievance submission has been sent.',
                'Employee Grievance',
                $hrEmployeeIds,
                $GrivanceSubmission->id,
                false,
                'grievance-submission',
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Grievance Created Successfully',
        ] + ($caseCode ? ['case_code' => $caseCode] : []), 200);
    }
    /** N6: the status of an anonymous case, for whoever holds its code. Nothing about the asker is kept. */
    public function anonymousStatus(Request $request)
    {
        $status = AnonymousGrievance::status((int) $this->resort->resort_id, $request->input('code'));
        return $status
            ? response()->json(['success' => true, 'data' => $status])
            : response()->json(['success' => false, 'message' => 'No anonymous grievance was found for this code.'], 404);
    }

    public function InvestigationReport($id)
    {        
        
        $id = base64_decode($id);
        $page_title="Grievance Investigation Report";

        $assinged_id = isset($this->resort->GetEmployee) ? $this->resort->GetEmployee->id:0;
        $current_rank = isset($this->resort->GetEmployee->rank) ? $this->resort->GetEmployee->rank: 3 ;
        $Rank = config('settings.Position_Rank');
        $flag="";
        if (isset($Rank[$current_rank])) 
        {
            $rankKey = $Rank[ $current_rank];
        }
        if($rankKey =="HOD")
        {
                          
        }
        elseif($rankKey =="EXCOM")
        {

        }
        elseif($rankKey =="HR")
        {
        
        }
        $Grivance_Parent = GrivanceSubmissionModel::leftJoin('employees as t1',"t1.id","=","grivance_submission_models.Employee_id")
                        ->leftJoin('resort_admins as t2',"t2.id","=","t1.Admin_Parent_id")
                        ->leftJoin('resort_departments as t3',"t3.id","=","t1.Dept_id")
                        ->leftJoin('resort_positions as t4',"t4.id","=","t1.Position_id")
                        ->join('grievance_subcategories as t6',"t6.id","=","grivance_submission_models.Grivance_Sub_cat")
                        ->join('grievance_categories as t7',"t7.id","=","grivance_submission_models.Grivance_Cat_id")

                        ->leftjoin('action_stores as t5',"t5.id","=","grivance_submission_models.action_taken")
                        ->where("grivance_submission_models.resort_id",$this->resort->resort_id)
                        ->where("grivance_submission_models.id",$id)
                        ->first(['t7.Category_Name as CatName','t6.Sub_Category_Name as SubCatName','t5.ActionName','t2.personal_phone','t2.id as Parentid','t2.first_name','t2.last_name','t2.profile_picture','t2.gender','grivance_submission_models.*','t3.name as DepartmentName','t4.position_title as PositiontName']);
            if (!$Grivance_Parent) {
                abort(404, 'Grievance record not found.');
            }
            // R11-M3 / W2-F: HR, the GM once escalated, or a member of this case's committee.
            if (!Common::canAccessGrievance($Grivance_Parent)) {
                abort(403, 'Unauthorized action.');
            }
            $flag="CommitteeMode";
            $GrivanceSubmissionHistory =[];
            $GrivanceSubmissionHistory =  GrivanceInvestigationModel::join('grivance_investigation_child_models as t1',"t1.investigation_p_id","=","grivance_investigation_models.id")
                                                                ->join('employees as t2',"t2.id","=","t1.Committee_member_id")   
                                                                ->join('resort_admins as t3',"t3.id","=","t2.Admin_Parent_id")   
                                                                ->where('grivance_investigation_models.Grievance_s_id',$id)
                                                                ->get(['t3.first_name','t3.last_name','grivance_investigation_models.*','t1.*','t3.gender']);
        $GrivanceInvestigationModel = GrivanceInvestigationModel::where('Grievance_s_id',$id)->first();
        $FilePath = config('settings.GrievanceSubmission').'/'.$this->resort->resort->resort_id;

        $GrievanceCommitteeMemberParent = GrievanceCommitteeMemberParent::where('resort_id',$this->resort->resort_id)->get();
        $ActionStore = ActionStore::where('resort_id',$this->resort->resort_id)->get();

        // investigation_files: new uploads (InvestigationReportStore) go to a
        // per-grievance folder now — resolve each stored filename against
        // that path, falling back to the old flat one for files uploaded
        // before that fix. See Common::resolveInvestigationFiles().
        $EveidanceFilePath = config('settings.GrievanceSubmission').'/'.$this->resort->resort->resort_id;
        $investigationFileLinks = Common::resolveInvestigationFiles(
            $GrivanceInvestigationModel->investigation_files ?? null,
            $EveidanceFilePath.'/'.$Grivance_Parent->Grivance_id,
            $EveidanceFilePath
        );
        $path = config('settings.GrivanceAttachments').'/'.$this->resort->resort->resort_id;
        $GrivanceKeys = GrivanceKeyPerson::where('resort_id',$this->resort->resort_id)->get()->pluck('emp_ids')->toArray();
        // GrivanceKeys holds Employee ids (see KeyPersonnel()), so the
        // viewer must be compared by employee id, not resort_admins id —
        // comparing admin id let the wrong person's identity check pass/fail.
        $auth_id  = $assinged_id;
        $identityDisclosedTo = is_array($Grivance_Parent->Identity_Disclosed_To ?? null)
            ? $Grivance_Parent->Identity_Disclosed_To
            : (json_decode($Grivance_Parent->Identity_Disclosed_To ?? '[]', true) ?: []);
        $canViewIdentity = !in_array($Grivance_Parent->Grivance_Submission_Type, ['Yes', 'No'], true) || in_array($auth_id, $identityDisclosedTo); // confidential or anonymous

        // No committee exists yet before the first assignment — anyone
        // with access to this page can do that initial assignment. Once
        // a committee has been assigned, only its own members may see or
        // edit Assign To / investigation dates / findings.
        $isCommitteeMember = true;
        if ($Grivance_Parent->Assigned !== 'No' && !empty($GrivanceInvestigationModel->Committee_id) && !Common::isGrievanceHR()) {
            $isCommitteeMember = in_array($GrivanceInvestigationModel->Committee_id, Common::PartOfCommitteeMember($assinged_id, $this->resort->resort_id));
        }
        return view('resorts.GrievanceAndDisciplinery.grivance.investigationreport',compact('auth_id','GrivanceKeys','canViewIdentity','EveidanceFilePath','investigationFileLinks','GrivanceInvestigationModel','flag','GrivanceSubmissionHistory','ActionStore','FilePath','page_title','Grivance_Parent','GrievanceCommitteeMemberParent','path','isCommitteeMember'));
    }

    public function InvestigationReportStore(Request $request)
    {
        // Every branch below (assign, committee edit, GM decision) acted on
        // a raw Grievant_form_id with no resort_id check, so a POST built
        // with another resort's grievance id would read/write that
        // resort's record. Load it once, scoped, and use its own id
        // everywhere below instead of the raw request value.
        $grievance = GrivanceSubmissionModel::where('id', $request->Grievant_form_id)
            ->where('resort_id', $this->resort->resort_id)
            ->first();
        if (!$grievance) {
            return response()->json(['success' => false, 'message' => 'Grievance not found.'], 404);
        }
        $id = $grievance->id;

        // W2-F: only those who may see the case act on it; HR assigns the committee; the GM decides an escalation.
        $isGm = (int) optional($this->resort->GetEmployee)->rank === 8;
        if (!Common::canAccessGrievance($grievance)
            || ($request->flag == "AssignToComittee" && !Common::isGrievanceHR())
            || (!in_array($request->flag, ["AssignToComittee", "EditModeForCommittee"], true) && !($isGm && $grievance->SentToGM === 'Yes'))) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        // Audit 2026-12-23 H5 (rule 2): a closed case is locked — no re-assigning, findings, status change or decision.
        // The GM still decides an escalation that was sent up when the case was closed (status + approval_request
        // in one save); that decision is the last step, not an edit.
        $isGmDecision = !in_array($request->flag, ["AssignToComittee", "EditModeForCommittee"], true);
        if (in_array($grievance->status, ['resolved', 'rejected'], true) && !$isGmDecision) {
            return response()->json(['success' => false, 'message' => 'This grievance is closed and can no longer be changed.'], 422);
        }

        if($request->flag =="AssignToComittee")
        {
            // A plain <select name="assign_to"> (no []) — a single value,
            // not an array; assign_to.* is silently skipped by the
            // validator when the field isn't an array, so this never
            // actually validated the committee id's shape.
            $committee_ids =  $request->assign_to;

            $validator = Validator::make($request->all(),
            [
                'assign_to'   => ['required', 'integer'],
            ], [
                'assign_to.required' => 'At least one Committee  is required.',
                'assign_to.integer'  => 'Committee must be a valid integer ID.',
            ]);
            if($validator->fails())
            {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            // The committee id itself was never checked to belong to this
            // resort — a foreign committee id would silently attach.
            if (!GrievanceCommitteeMemberParent::where('id', $committee_ids)->where('resort_id', $this->resort->resort_id)->exists()) {
                return response()->json(['success' => false, 'message' => 'Committee not found.'], 404);
            }
            // Audit 2026-12-23 H6 (rule 3): the complainant can never sit on their own case's committee.
            if ($grievance->Employee_id && GrievanceCommitteeMemberChild::where('Parent_id', $committee_ids)->where('Committee_Member_Id', $grievance->Employee_id)->exists()) {
                return response()->json(['success' => false, 'message' => 'The employee who raised this grievance is a member of that committee. Choose another committee.'], 422);
            }

            DB::beginTransaction();
            try
            {
                    // Audit 2026-12-23 M1: one investigation record per case — a re-assignment moves it to the new
                    // committee (was a second row, while the edit check kept reading the first one).
                    GrivanceInvestigationModel::updateOrCreate(
                        ['resort_id' => $this->resort->resort_id, 'Grievance_s_id' => $id],
                        ['Committee_id' => $committee_ids]
                    );
                    GrivanceSubmissionModel::where('id',$id)->update(['Assigned'=>"Yes",'Committee_id'=>$committee_ids,'status'=>"in_review",]);
                    DB::commit();
                    $grievant_committee = GrievanceCommitteeMemberChild::where('Parent_id',$committee_ids)->get();
                    foreach($grievant_committee as $g)
                    {
                        $msg = 'HR has assigned a grievance case to your committee.';
                        $title = ' Grievance Case';
                        $ModuleName = "Grievance And Disciplinery ";
                        event(new ResortNotificationEvent(Common::nofitication($this->resort->resort_id, 10,$title,$msg,0,$g->Committee_Member_Id,$ModuleName)));
                    }
                    return response()->json([
                        'success' => true,
                        'message' => 'Grievance Committee Successfully Assinged',
                        'route'=> route('GrievanceAndDisciplinery.grivance.GrivanceIndex')
                    ], 200);
            }
            catch (\Exception $e)
            {
                DB::rollBack();
                \Log::emergency("File: " . $e->getFile());
                \Log::emergency("Line: " . $e->getLine());
                \Log::emergency("Message: " . $e->getMessage());
                return response()->json(['error' => 'Failed to Assinged Grievance Committee'], 500);
            }
    
        }
        elseif($request->flag =="EditModeForCommittee")
        {
            // Frontend hides these fields from non-committee-members, but a
            // direct POST would otherwise bypass that — same membership
            // check as InvestigationReport() gates the view with.
            $callerEmployeeId = isset($this->resort->GetEmployee) ? $this->resort->GetEmployee->id : 0;
            $investigation = GrivanceInvestigationModel::where('Grievance_s_id', $id)->where('resort_id', $this->resort->resort_id)->first();
            // HR closes the case (rule 1), so HR acts on it without sitting on the committee.
            if ($grievance->Assigned !== 'No' && !empty($investigation->Committee_id) && !Common::isGrievanceHR()) {
                $memberOfCommittees = Common::PartOfCommitteeMember($callerEmployeeId, $this->resort->resort_id);
                if (!in_array($investigation->Committee_id, $memberOfCommittees)) {
                    return response()->json(['success' => false, 'message' => 'You are not part of the assigned investigation committee for this grievance.'], 403);
                }
            }
            // No investigation row yet (never assigned to a committee) —
            // return a clean error instead of crashing further down at
            // $gr_investigation->investigation_files on a null object.
            if (!$investigation) {
                return response()->json(['success' => false, 'message' => 'No investigation record found for this grievance yet.'], 422);
            }
            // Audit 2026-12-23 H4 (rule 1) + H5: the committee recommends, HR closes — resolving or rejecting the
            // case is HR's; and the status must be one of the four real ones (was any text).
            $statusValidator = Validator::make($request->all(), [
                'STATUS'                       => ['nullable', 'in:pending,in_review,resolved,rejected'],
                'inves_find_recommendations'   => ['required', 'array', 'min:1'],
                'inves_find_recommendations.*' => ['required', 'string'],
            ]);
            if ($statusValidator->fails()) {
                return response()->json(['success' => false, 'errors' => $statusValidator->errors()], 422);
            }
            // "Resolved — Send To HR" (DeliverToHr) stays the committee's: it is the hand-over to HR, not a close.
            $closes = $request->outcome_type === 'Resolved'
                || in_array($request->STATUS, ['resolved', 'rejected'], true);
            if ($closes && !Common::isGrievanceHR()) {
                return response()->json(['success' => false, 'message' => 'Only HR can close or reject a grievance. Record your findings and HR will close it.'], 403);
            }

            // The form's own accept/data-parsley-fileextension attributes
            // already declare "pdf,png,jpg,jpeg,gif,svg,webp,heic,heif" —
            // that was never enforced server-side, so any file type could
            // be uploaded and stored under the resort's public file tree.
            if ($request->hasFile('investigation_file')) {
                $fileValidator = Validator::make($request->all(), [
                    'investigation_file.*' => ['file', 'mimes:pdf,png,jpg,jpeg,gif,svg,webp,heic,heif', 'max:5120'],
                ]);
                if ($fileValidator->fails()) {
                    return response()->json(['success' => false, 'errors' => $fileValidator->errors()], 422);
                }
            }

            DB::beginTransaction();
            try
            {   
            // if($request->outcome_type =="DeliverToHr")
            // {
            //         GrivanceSubmissionModel::where('id',$request->Grievant_form_id)->update(['Assigned'=>"DeliverToHr"]);
            // }
            // elseif($request->outcome_type =="Resolved")
            // {
            //         GrivanceSubmissionModel::where('id',$request->Grievant_form_id)->update(['status'=>$request->STATUS,'action_taken'=>base64_decode($request->action_taken),'outcome_type'=>$request->outcome_type,'status'=>"resolved",'outcome_type'=>$request->outcome_type]);
            // }
            // else
            // {  
            //     $SentToGm = ($request->approval_request == "on") ?"Yes":"No";
            //     GrivanceSubmissionModel::where('id',$request->Grievant_form_id)->update(['status'=>$request->STATUS,'action_taken'=>base64_decode($request->action_taken),'SentToGM'=>$SentToGm,'outcome_type'=>$request->outcome_type]);
            // }

            // $file = $request->investigation_file;
            // $assinged_id  = isset($this->resort->GetEmployee) ? $this->resort->GetEmployee->id:0;
            // $current_rank = isset($this->resort->GetEmployee->rank) ? $this->resort->GetEmployee->rank: 3 ;
            // $grievance_id =  $request->Grievant_form_id;
            // $committee_id = Common::PartOfCommitteeMember( $assinged_id,$this->resort->resort_id);

            //     $file =  $request->investigation_file;
            //     $Files=array();
            //     if(isset($file))
            //     {
            //         foreach($file as $f)
            //         {
            //             $FilePath = config('settings.GrievanceSubmission').'/'.$this->resort->resort->resort_id;
            //             $f->move($FilePath, $f->getClientOriginalName());
            //             $Files[] = $f->getClientOriginalName();
            //         }
            //     }
            //     $gr_investigation = GrivanceInvestigationModel::where("Grievance_s_id",$request->Grievant_form_id)->first();
            //     if(isset($gr_investigation->investigation_files))
            //     {
            //         foreach(explode(",",$gr_investigation->investigation_files) as $f)
            //         {
            //             if(!in_array($f,$Files))
            //             {
            //                 $Files[] = $f;
            //             }                       
            //         }
            //     }
            //     $Files = (!empty($Files)) ? implode(',', $Files) : null ;
                 

            //     $gr_investigation->investigation_files=  $Files;
            //     $gr_investigation->inves_start_date=$request->invesigation_date;
            //     $gr_investigation->resolution_date=$request->resolution_date;
            //     $gr_investigation->save();
            //     foreach($request->inves_find_recommendations as $key => $value)
            //     {
            //         GrivanceInvestigationChildModel::create([
            //             'investigation_p_id'=>$request->Grievant_form_id,
            //             'follow_up_action'=>$request->follow_up_action[$key],
            //             'follow_up_description'=>$request->follow_up_description[$key],
            //             'inves_find_recommendations'=>$value,
            //             'investigation_stage'=>$request->investigation_stage[$key],
            //             'Committee_member_id'=> $assinged_id ,
            //             'resolution_note'=>$request->resolution_note[$key],
            //         ]);
            //     }
            
            if($request->outcome_type == "DeliverToHr") {
                GrivanceSubmissionModel::where('id', $id)->update(['Assigned' => "DeliverToHr"]);
            } elseif($request->outcome_type == "Resolved") {
                // Frozen HERE, at the moment the case is marked resolved —
                // never re-derived later from the live ResortAdmin.signature_img.
                $resolutionSignature = Common::snapshotSignature($this->resort->id, 'grievance-resolution', $id);

                GrivanceSubmissionModel::where('id', $id)->update([
                    'status' => "resolved",
                    'action_taken' => base64_decode($request->action_taken),
                    'outcome_type' => $request->outcome_type,
                    'resolved_signature_img' => $resolutionSignature['signature_img'] ?? null,
                    'resolved_signature_name' => $resolutionSignature['name'] ?? null,
                    'resolved_signed_at' => $resolutionSignature['timestamp'] ?? null,
                ]);

                try {
                    if ($grievance->Employee_id) {
                        Common::notifyEmployees(
                            $this->resort->resort_id,
                            [$grievance->Employee_id],
                            'Grievance Resolved',
                            'Your grievance has been resolved.',
                            'Grievance And Disciplinery ',
                            $id
                        );
                    }
                } catch (\Exception $e) {
                    \Log::warning('Grievance resolved notification failed: ' . $e->getMessage());
                }
            } else {
                $SentToGm = ($request->approval_request == "on") ? "Yes" : "No";
                GrivanceSubmissionModel::where('id', $id)->update([
                    'status' => $request->STATUS ?: $grievance->status,
                    'action_taken' => base64_decode($request->action_taken),
                    'SentToGM' => $SentToGm,
                    'outcome_type' => $request->outcome_type
                ]);
            }

            // Process investigation files
            $file = $request->investigation_file;
            $assinged_id = isset($this->resort->GetEmployee) ? $this->resort->GetEmployee->id : 0;
            $current_rank = isset($this->resort->GetEmployee->rank) ? $this->resort->GetEmployee->rank : 3;
            $grievance_id = $id;
            $committee_id = Common::PartOfCommitteeMember($assinged_id, $this->resort->resort_id);

            $file = $request->investigation_file;
            $Files = array();
            if(isset($file)) {
                // Was missing the grievance id that the sibling upload path
                // (store(), for the initial submission's own Attachments)
                // already includes — every investigation in this resort
                // shared one folder, so two grievances' evidence files with
                // the same original filename silently overwrote each other.
                $FilePath = config('settings.GrievanceSubmission').'/'.$this->resort->resort->resort_id.'/'.$grievance->Grivance_id;
                foreach($file as $f) {
                    StorageHelper::put($FilePath.'/'.$f->getClientOriginalName(), file_get_contents($f->getRealPath()));
                    $Files[] = $f->getClientOriginalName();
                }
            }
            // Re-fetch inside the transaction (the earlier $investigation
            // read happened before DB::beginTransaction()).
            $gr_investigation = GrivanceInvestigationModel::where("Grievance_s_id", $id)->where('resort_id', $this->resort->resort_id)->first();
            if(isset($gr_investigation->investigation_files)) {
                foreach(explode(",", $gr_investigation->investigation_files) as $f) {
                    if(!in_array($f, $Files)) {
                        $Files[] = $f;
                    }                       
                }
            }
            $Files = (!empty($Files)) ? implode(',', $Files) : null;
            
            $gr_investigation->investigation_files = $Files;
            $gr_investigation->inves_start_date = $request->invesigation_date;
            $gr_investigation->resolution_date = $request->resolution_date;
            $gr_investigation->save();
            
            // Here's the fixed part - using the correct investigation model ID
            $investigation_id = $gr_investigation->id; 
            
            // Create investigation child records
            foreach($request->inves_find_recommendations as $key => $value) {
                GrivanceInvestigationChildModel::create([
                    'investigation_p_id' => $investigation_id, 
                    'follow_up_action' => $request->follow_up_action[$key] ?? null,
                    'follow_up_description' => $request->follow_up_description[$key] ?? null,
                    // S2-04/PF-06: genuinely CKEditor rich text — sanitize
                    // instead of escaping so formatting survives while
                    // script/on*/javascript: payloads don't. Same fix as
                    // DisciplinaryController's sibling save path (invariant #7).
                    'inves_find_recommendations' => \Mews\Purifier\Facades\Purifier::clean($value, 'richtext'),
                    'investigation_stage' => $request->investigation_stage[$key] ?? null,
                    'Committee_member_id' => $assinged_id,
                    'resolution_note' => $request->resolution_note[$key] ?? null,
                ]);
            }
                         
                DB::commit();
                return response()->json([
                    'success' => true,
                    'message' => 'Grievance  Committee  Feed Back Updated Successfully',
                    'route'=> route('GrievanceAndDisciplinery.grivance.GrivanceIndex')
                ], 200);
                  }
            catch (\Exception $e)
            {
                DB::rollBack();
                \Log::emergency("File: " . $e->getFile());
                \Log::emergency("Line: " . $e->getLine());
                \Log::emergency("Message: " . $e->getMessage());
                return response()->json(['error' => 'Failed to Add Feed Back '], 500);
            }
        }
        else
        {
            // Audit 2026-12-23 M5: the decision is one of the two the GM screen offers; a rejection needs its reason.
            $gmValidator = Validator::make($request->all(), [
                'Gm_Decision'      => ['required', 'in:Approved,Rejected'],
                'Rejection_reason' => ['nullable', 'required_if:Gm_Decision,Rejected', 'string', 'max:5000'],
                'Gm_Resoan'        => ['nullable', 'string', 'max:5000'],
            ]);
            if ($gmValidator->fails()) {
                return response()->json(['success' => false, 'errors' => $gmValidator->errors()], 422);
            }
            DB::beginTransaction();
            try
            {
                $GrivanceSubmissionModel = GrivanceSubmissionModel::where("id",$id)->where('resort_id', $this->resort->resort_id)->first();
                $GrivanceSubmissionModel->Gm_Decision = $request->Gm_Decision;
                $GrivanceSubmissionModel->Rejection_reason = $request->Rejection_reason;
                $GrivanceSubmissionModel->SentToGM ='No';
                $GrivanceSubmissionModel->Gm_Resoan=$request->Gm_Resoan;
                $GrivanceSubmissionModel->save();

                try {
                    if ($GrivanceSubmissionModel->Employee_id) {
                        Common::notifyEmployees(
                            $this->resort->resort_id,
                            [$GrivanceSubmissionModel->Employee_id],
                            'Grievance GM Decision',
                            'The GM has made a decision (' . $request->Gm_Decision . ') on your escalated grievance.',
                            'Grievance And Disciplinery ',
                            $GrivanceSubmissionModel->id
                        );
                    }
                } catch (\Exception $e) {
                    \Log::warning('Grievance GM decision notification failed: ' . $e->getMessage());
                }


                    DB::commit();
                    return response()->json([
                    'success' => true,
                    'message' => 'Grievance  Committee  Feed Back Updated Successfully',
                    'route'=> route('GrievanceAndDisciplinery.grivance.GrivanceIndex')
                ], 200);

            }
            catch (\Exception $e)
            {
                DB::rollBack();
                \Log::emergency("File: " . $e->getFile());
                \Log::emergency("Line: " . $e->getLine());
                \Log::emergency("Message: " . $e->getMessage());
                return response()->json(['success' => false, 'error' => 'Failed to save the GM decision.'], 500);
            }
        }
    }
    public function Investigationinfo($id)
    {

       
        $id = base64_decode($id);
        $page_title="Grievance Investigation Report";

        $assinged_id = isset($this->resort->GetEmployee) ? $this->resort->GetEmployee->id:0;
        $current_rank = isset($this->resort->GetEmployee->rank) ? $this->resort->GetEmployee->rank: 3 ;
        $Rank = config('settings.Position_Rank');
        $flag="";
        if (isset($Rank[$current_rank])) 
        {
            $rankKey = $Rank[ $current_rank];
        }
       
      
            // $Grivance_Parent = GrivanceSubmissionModel::join('employees as t1',"t1.id","=","grivance_submission_models.Employee_id")
            // ->join('resort_admins as t2',"t2.id","=","t1.Admin_Parent_id")
            // ->join('resort_departments as t3',"t3.id","=","t1.Dept_id")
            // ->join('resort_positions as t4',"t4.id","=","t1.Position_id")
            // ->leftjoin('action_stores as t5',"t5.id","=","grivance_submission_models.action_taken")
            // ->where("t1.resort_id",$this->resort->resort_id)
            // ->where("grivance_submission_models.id",$id)
            // ->first(['t5.ActionName','t2.personal_phone','t2.id as Parentid','t2.first_name','t2.last_name','t2.profile_picture','grivance_submission_models.*','t3.name as DepartmentName','t4.position_title as PositiontName']);
            $Grivance_Parent = GrivanceSubmissionModel::leftJoin('employees as t1',"t1.id","=","grivance_submission_models.Employee_id")
                                                        ->leftJoin('resort_admins as t2',"t2.id","=","t1.Admin_Parent_id")
                                                        ->leftJoin('resort_departments as t3',"t3.id","=","t1.Dept_id")
                                                        ->leftJoin('resort_positions as t4',"t4.id","=","t1.Position_id")
                                                        ->join('grievance_subcategories as t6',"t6.id","=","grivance_submission_models.Grivance_Sub_cat")
                                                        ->join('grievance_categories as t7',"t7.id","=","grivance_submission_models.Grivance_Cat_id")
                                                        ->leftjoin('action_stores as t5',"t5.id","=","grivance_submission_models.action_taken")
                                                        ->where("grivance_submission_models.resort_id",$this->resort->resort_id)
                                                        ->where("grivance_submission_models.id",$id)
                                                        ->first(['t7.Category_Name as CatName','t6.Sub_Category_Name as SubCatName','t5.ActionName','t2.personal_phone','t2.id as Parentid','t2.first_name','t2.last_name','t2.profile_picture','t2.gender','grivance_submission_models.*','t3.name as DepartmentName','t4.position_title as PositiontName']);

            // The joins above are all INNER joins (employee, admin, dept,
            // position, sub-category, category) — a grievance whose id
            // doesn't exist, isn't in this resort, or has a deleted/
            // missing category/subcategory/employee record silently
            // vanished from this query, and every access below crashed
            // with "Attempt to read property on null" instead of a clean
            // not-found page.
            if (!$Grivance_Parent) {
                abort(404, 'Grievance record not found.');
            }
            // R11-M3 / W2-F: HR, the GM once escalated, or a member of this case's committee.
            if (!Common::canAccessGrievance($Grivance_Parent)) {
                abort(403, 'Unauthorized action.');
            }

            $flag="CommitteeMode";
            $GrivanceSubmissionHistory =[];
            $GrivanceSubmissionHistory =  GrivanceInvestigationModel::join('grivance_investigation_child_models as t1',"t1.investigation_p_id","=","grivance_investigation_models.id")
                                                                ->join('employees as t2',"t2.id","=","t1.Committee_member_id")
                                                                ->join('resort_admins as t3',"t3.id","=","t2.Admin_Parent_id")
                                                                ->where('grivance_investigation_models.Grievance_s_id',$id)
                                                                ->get(['t3.first_name','t3.last_name','grivance_investigation_models.*','t1.*','t3.gender']);
      
                                                                  $GrivanceInvestigationModel = GrivanceInvestigationModel::where('Grievance_s_id',$id)->first();
        // $offence_models = OffensesModel::where("id",$Grivance_Parent->Grivance_offence_id)->first();
        $FilePath = config('settings.GrievanceSubmission').'/'.$this->resort->resort->resort_id;

        $GrievanceCommitteeMemberParent = GrievanceCommitteeMemberParent::where('resort_id',$this->resort->resort_id)->get();
        $ActionStore = ActionStore::where('resort_id',$this->resort->resort_id)->get();
        
        // investigation_files: see the identical comment in InvestigationReport().
        $EveidanceFilePath = config('settings.GrievanceSubmission').'/'.$this->resort->resort->resort_id;
        $investigationFileLinks = Common::resolveInvestigationFiles(
            $GrivanceInvestigationModel->investigation_files ?? null,
            $EveidanceFilePath.'/'.$Grivance_Parent->Grivance_id,
            $EveidanceFilePath
        );
        $path = config('settings.GrivanceAttachments').'/'.$this->resort->resort->resort_id; 

        $GrivanceKeys = GrivanceKeyPerson::where('resort_id',$this->resort->resort_id)->get()->pluck('emp_ids')->toArray();
        // GrivanceKeys holds Employee ids (see KeyPersonnel()), so the
        // viewer must be compared by employee id, not resort_admins id.
        $auth_id  = $assinged_id;
        $identityDisclosedTo = is_array($Grivance_Parent->Identity_Disclosed_To ?? null)
            ? $Grivance_Parent->Identity_Disclosed_To
            : (json_decode($Grivance_Parent->Identity_Disclosed_To ?? '[]', true) ?: []);
        $canViewIdentity = !in_array($Grivance_Parent->Grivance_Submission_Type, ['Yes', 'No'], true) || in_array($auth_id, $identityDisclosedTo); // confidential or anonymous
        return view('resorts.GrievanceAndDisciplinery.grivance.Investigationinfo',compact('GrivanceKeys','auth_id','canViewIdentity','rankKey','path','EveidanceFilePath','investigationFileLinks','GrivanceInvestigationModel','flag','GrivanceSubmissionHistory','ActionStore','FilePath','page_title','Grivance_Parent','GrievanceCommitteeMemberParent'));

    }
    public function RequestIdentity(Request $request)
    {
        $id = $request->id;
        $requesterId = isset($this->resort->GetEmployee) ? $this->resort->GetEmployee->id : null;
        $GrivanceKeys = GrivanceKeyPerson::where('resort_id',$this->resort->resort_id)->get()->pluck('emp_ids')->toArray();

        if (!$requesterId || !in_array($requesterId, $GrivanceKeys)) {
            return response()->json(['success' => false, 'message' => 'Only designated key personnel can request identity disclosure.'], 403);
        }

        $grievance = GrivanceSubmissionModel::where('id', $id)->where('resort_id', $this->resort->resort_id)->first();
        if (!$grievance || $grievance->Grivance_Submission_Type != "Yes") {
            return response()->json(['success' => false, 'message' => 'Grievance not found or not confidential.'], 404);
        }

        $disclosedTo = $grievance->Identity_Disclosed_To ?? [];
        if (in_array($requesterId, $disclosedTo)) {
            return response()->json(['success' => false, 'message' => 'You already have access to this identity.'], 400);
        }

        if ($grievance->Request_Identity_Disclosure === 'Requested'
            && (int) $grievance->Identity_Disclosure_Requested_By !== (int) $requesterId) {
            return response()->json(['success' => false, 'message' => 'Another key person already has a pending identity disclosure request for this grievance.'], 400);
        }

        $grievance->update([
            'Request_Identity_Disclosure'          => 'Requested',
            'Identity_Disclosure_Requested_By'     => $requesterId,
        ]);

        $requesterName = trim(($this->resort->first_name ?? '') . ' ' . ($this->resort->last_name ?? ''));
        $msg   = $requesterName . ' wants to know who submitted grievance ' . $grievance->Grivance_id . '. Please respond in the mobile app.';
        $title = 'Identity Disclosure Request';
        Common::sendMobileNotification(
            $this->resort->resort_id,
            2,
            null,
            null,
            $title,
            $msg,
            'Grievance Identity Disclosure Request',
            [$grievance->Employee_id],
            $grievance->id,
        );

        return response()->json([
            'success' => true,
            'message' => 'Grievance Identity Disclosure Requested Successfully',

        ], 200);
    }

    
    public function RequestForStatement(Request $request)
    {
        // Audit run-3 M3: asking witnesses for statements is part of running the case — HR only.
        if (!Common::isDisciplinaryHR()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        $id = $request->id;
        // Grivance_id (e.g. "GR-0001") is one global sequence across every
        // resort (see S2-10), and this lookup had no resort_id filter at
        // all — any resort's admin could request a statement on another
        // resort's grievance and its real witnesses would be notified.
        $parent_id = GrivanceSubmissionModel::where('Grivance_id',$id)->where('resort_id', $this->resort->resort_id)->first();
        if (!$parent_id) {
            return response()->json(['success' => false, 'message' => 'Grievance not found.'], 404);
        }
        // Audit 2026-12-23 H10 (rule 8): no statements on a closed case, and a witness who already submitted is
        // never reset to Requested (their statement is locked).
        if (in_array($parent_id->status, ['resolved', 'rejected'], true)) {
            return response()->json(['success' => false, 'message' => 'This grievance is closed. Statements can no longer be requested.'], 422);
        }
        $parent_id->RequestforStatment = 'Yes';
        $parent_id ->save();
        $pending = fn () => GrivanceSubmissionWitness::where("G_S_Parent_id",$parent_id->id)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'Submitted'));
        $pending()->update(['status'=>"Requested"]);
        $witness = $pending()->get();
        foreach($witness as $g)
        {
            $msg = 'Please Give Your Statement for a grievance case No.'.$id;
            $title = ' Rrequest To give your Statement For Grievance';
            $ModuleName = "Grievance And Disciplinery ";
            event(new ResortNotificationEvent(Common::nofitication($this->resort->resort_id, 10,$title,$msg,0,$g->Witness_id,$ModuleName)));

            // Was only ever the in-app DB notification above — nothing
            // actually reached the witness's device, so the mobile app had
            // no way to surface this at all (matches the report: witnesses
            // never got notified, only email). Same push mechanism every
            // other statement-request flow in this app uses.
            Common::sendMobileNotification(
                $this->resort->resort_id,
                2,
                null,
                null,
                'Grievance Witness Statement Required',
                $msg,
                $ModuleName,
                [$g->Witness_id],
                $parent_id->id,
                true,
                'grievance-witness-statement',
            );
        }
        return response()->json([
            'success' => true,
            'message' => ' Requested For Statement  Successfully',
        
        ], 200);
    }

    public function GetGrivanceSubCat(Request $request)
    {

        $GrievanceSubcategory =  GrievanceSubcategory::where("Grievance_Cat_id",$request->id)->where('resort_id',$this->resort->resort_id)->get(['id','Sub_Category_Name']);
     
        return response()->json([
            'success' => true,
            'data'=>$GrievanceSubcategory,
        
        ], 200);
    }
    public function HistoryAndLogs(Request $request)
    {
        
        $emp = $request->emp;    
        $search = $request->search;     
       
        
        if($request->ajax())
        {
    
                                        
            $GrivanceSubmissionModel = GrivanceSubmissionModel::
            leftJoin('employees as t1', 't1.id', '=', 'grivance_submission_models.Employee_id')
            ->leftJoin('resort_admins as t2', 't2.id', '=', 't1.Admin_Parent_id')
            ->leftJoin('resort_departments as t3', 't3.id', '=', 't1.Dept_id')
            ->leftJoin('resort_sections as t4', 't4.id', '=', 't1.Section_id') // corrected join
            ->leftJoin('resort_positions as t5', 't5.id', '=', 't1.Position_id')
            ->join('grievance_categories as t6', 't6.id', '=', 'grivance_submission_models.Grivance_Cat_id')
            ->where('grivance_submission_models.status', 'resolved')
            ->where('grivance_submission_models.resort_id', $this->resort->resort_id)
            // W2-F: resolved cases follow the same who-may-see rule as the open list.
            ->tap(fn ($q) => Common::scopeGrievancesForViewer($q))

            // Verify-2 M2: a person/department/position search or the employee filter would single out a
            // confidential ('Yes') or anonymous ('No') complainant (unmask oracle), so those match open
            // submissions only — same rule as GrievanceReportController::grievanceQuery().
            ->when(!empty($emp), function ($query) use ($emp) {
                $query->where('grivance_submission_models.Employee_id', $emp)
                      ->where(fn ($w) => $w->whereNull('grivance_submission_models.Grivance_Submission_Type')
                                           ->orWhereNotIn('grivance_submission_models.Grivance_Submission_Type', ['Yes', 'No']));
            })

            // Filter by general search term
            ->when(!empty($search), function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where(function ($id) use ($search) {
                        $id->where(fn ($w) => $w->whereNull('grivance_submission_models.Grivance_Submission_Type')
                                                ->orWhereNotIn('grivance_submission_models.Grivance_Submission_Type', ['Yes', 'No']))
                           ->where(function ($m) use ($search) {
                               $m->where('t2.first_name', 'like', "%{$search}%")
                                 ->orWhere('t2.last_name', 'like', "%{$search}%")
                                 ->orWhere('t3.name', 'like', "%{$search}%")
                                 ->orWhere('t4.name', 'like', "%{$search}%")
                                 ->orWhere('t5.position_title', 'like', "%{$search}%");
                           });
                    })
                    ->orWhere('grivance_submission_models.Grivance_id', 'like', "%{$search}%")
                    ->orWhere('t6.Category_Name', 'like', "%{$search}%")
                    ->orWhere('grivance_submission_models.Grivance_Eexplination_description', 'like', "%{$search}%");
                });
            })

            ->get([
                't2.first_name',
                't2.last_name',
                't2.id as Admin_id',
                't3.name as DepartmentName',
                't4.name as SectionName',
                't5.position_title as PositionName',
                'grivance_submission_models.id',
                'grivance_submission_models.Grivance_id',
                'grivance_submission_models.Grivance_Submission_Type',
                'grivance_submission_models.Identity_Disclosed_To',
                'grivance_submission_models.Grivance_Eexplination_description',
                'grivance_submission_models.status',
                'grivance_submission_models.created_at',
                't6.Category_Name'
            ]);

            // Same identity gate as the investigation-detail views; the masked identity is never put in the
            // JSON (explicit fields only), not just hidden by the column renderer.
            $viewerId = isset($this->resort->GetEmployee) ? $this->resort->GetEmployee->id : 0;
            $rows = $GrivanceSubmissionModel->map(function ($row) use ($viewerId) {
                $show = !in_array($row->Grivance_Submission_Type, ['Yes', 'No'], true)
                    || in_array($viewerId, $row->Identity_Disclosed_To ?? []);
                return [
                    'ID'            => $row->Grivance_id,
                    'Employee_Name' => $show
                        ? '<div class="tableUser-block"><div class="img-circle"><img src="' . e(asset(Common::getResortUserPicture($row->Admin_id))) . '" alt="user"></div><span>' . e($row->first_name . ' ' . $row->last_name) . '</span></div>'
                        : '<div class="tableUser-block"><span>Confidential</span></div>',
                    'Department'    => $show ? $row->DepartmentName : '-',
                    'Section'       => $show ? ($row->SectionName ?? '-') : '-',
                    'Position'      => $show ? $row->PositionName : '-',
                    'GrivanceName'  => $row->Category_Name,
                    'Note'          => $row->Grivance_Eexplination_description,
                    'Status'        => ucfirst((string) $row->status),
                    'Action'        => '<a href="javascript:void(0)" class="btn btn-themeSuccess btn-xs">Resolved</a>',
                    'created_at'    => $row->getRawOriginal('created_at'),
                ];
            });

            // Only Employee_Name/Action carry markup (built above with e()); everything else is escaped.
            return datatables()->of($rows)
            ->rawColumns(['Employee_Name','Action'])
            ->make(true);
        }
        $page_title="History And Logs";
        $Employee =  Employee::with(['resortAdmin'])->where('resort_id',$this->resort->resort_id)->get();
        return view('resorts.GrievanceAndDisciplinery.HistoryAndLogs.index',compact('page_title','Employee'));
    }


    public function GrivnanceDestory($id)
    {
        // Audit run-3 M3: any portal user could wipe a grievance case. HR only, and the case is soft-deleted (its
        // investigation and witness records are kept with it).
        if (!Common::isDisciplinaryHR()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        // Audit 2026-12-23 C2 / rule 9: a filed case is never deleted — it is closed or rejected and stays as
        // the record (deleting the newest one also re-issued its case number and blocked every new filing).
        return response()->json([
            'success' => false,
            'message' => 'A grievance case cannot be deleted. Close or reject it instead; it stays as the record.',
        ], 422);
    }

    public function downloadGrievanceReportPdf($id)
    {
        $id = base64_decode($id);
        $grievance = GrivanceSubmissionModel::with(['category', 'GetEmployee.resortAdmin'])
            ->where('resort_id', $this->resort->resort_id)
            ->findOrFail($id);

        // R11-M3 / W2-F: same case rule as the detail pages.
        if (!Common::canAccessGrievance($grievance)) {
            abort(403, 'Unauthorized action.');
        }
        if ($grievance->status !== 'resolved') {
            abort(403, 'The grievance case is not yet resolved.');
        }

        $signatures = [];
        if (!empty($grievance->resolved_signature_name)) {
            $signatures[] = [
                'name'          => $grievance->resolved_signature_name,
                'signature_img' => $grievance->resolved_signature_img,
                'timestamp'     => $grievance->resolved_signed_at,
            ];
        }

        $letterhead = Common::getLetterheadData($this->resort->resort_id);
        $resort = Resort::find($this->resort->resort_id);

        $pdf = Pdf::loadView('resorts.GrievanceAndDisciplinery.grivance.report_pdf', [
            'grievance'  => $grievance,
            'resort'     => $resort,
            'resortLogo' => Common::GetResortLogo($this->resort->resort_id),
            'letterhead' => $letterhead,
            'signatures' => $signatures,
            'canViewIdentity' => Common::canViewGrievanceIdentity($grievance, optional($this->resort->GetEmployee)->id ?? 0),
        ])->setPaper('a4', 'portrait');
        $pdf->getDomPDF()->getOptions()->set('isRemoteEnabled', true);

        return $pdf->download('Grievance_Report_' . $grievance->id . '.pdf');
    }
}

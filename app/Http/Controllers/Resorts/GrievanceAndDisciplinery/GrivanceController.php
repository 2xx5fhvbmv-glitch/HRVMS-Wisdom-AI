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

        if(Common::checkRouteWisePermission('GrievanceAndDisciplinery.grivance.GrivanceIndex',config('settings.resort_permissions.view')) == false){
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

        if($rankKey =="HOD")
        {
            $GrivanceSubmissionModel =  GrivanceSubmissionModel::with(['category','GetEmployee'])->join('grivance_investigation_models as t1','t1.Grievance_s_id',"=","grivance_submission_models.id")
                                                ->join('grievance_committee_member_parents as t2',"t2.id","=","t1.Committee_id")
                                                ->join('grievance_committee_member_children as t3',"t3.Parent_id","=","t2.id")
                                                ->where('grivance_submission_models.resort_id',$this->resort->resort_id)
                                                ->where('t3.Committee_Member_Id',$assinged_id)
                                                ->whereNotIn('grivance_submission_models.status',['resolved','rejected'])
                                                ->groupby('grivance_submission_models.id')
                                                ->where('grivance_submission_models.Assigned',"Yes")
                                                ->get(['grivance_submission_models.*']);
        }
        elseif($rankKey =="EXCOM")
        {
            $GrivanceSubmissionModel =  GrivanceSubmissionModel::with(['category','GetEmployee'])->join('grivance_investigation_models as t1','t1.Grievance_s_id',"=","grivance_submission_models.id")
            ->join('grievance_committee_member_parents as t2',"t2.id","=","t1.Committee_id")
            ->join('grievance_committee_member_children as t3',"t3.Parent_id","=","t2.id")
            ->where('grivance_submission_models.resort_id',$this->resort->resort_id)
            ->where('t3.Committee_Member_Id',$assinged_id)
            ->whereNotIn('grivance_submission_models.status',['resolved','rejected'])
            ->groupby('grivance_submission_models.id')
            ->get(['grivance_submission_models.*']);
        }
        elseif($rankKey =="HR")
        {
            $GrivanceSubmissionModel= GrivanceSubmissionModel::with(['category','GetEmployee'])
            ->whereNotIn('status',['resolved','rejected'])
            ->where('resort_id',$this->resort->resort_id) //show all and history of all the committe members
            ->get();
        }
        elseif($rankKey =="GM" || $rankKey =="MGR")
        {
            $GrivanceSubmissionModel= GrivanceSubmissionModel::with(['category','GetEmployee'])
            ->whereNotIn('status',['resolved','rejected'])
            ->where('resort_id',$this->resort->resort_id)
            ->where('SentToGM',"Yes") // To sent Gm Dashboard
            ->get();

        }
        elseif($rankKey =="GM")
        {
            $GrivanceSubmissionModel= GrivanceSubmissionModel::with(['category','GetEmployee'])
            ->whereNotIn('status',['resolved','rejected'])
            ->where('resort_id',$this->resort->resort_id)
            ->where('SentToGM',"Yes") // To sent Gm Dashboard
            ->get();

        }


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

            return datatables()->of($GrivanceSubmissionModel)
            ->addColumn('Action', function ($row) use ($rankKey ,$edit_class, $delete_class) {
                $id = base64_encode($row->id);

                    $string='';
                if($row->SentToGM =="Yes" &&  $rankKey =="GM")
                {
                    $string='<a target="_blank" href="'. route('GrievanceAndDisciplinery.config.Investigationinfo',$id) .'" class="btn-tableIcon btnIcon-blue me-1 edit-row-btn '.$edit_class.'" data-cat-id="' . e($id) . '">
                    <i class="fas fa-info"></i>
                    </a>';
                }
                elseif($row->SentToGM == "No")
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
                if(isset($row->Gm_Decision))
                {
                    $string.='<a target="_blank" href="javascript:Void(0)">GM Response : '.$row->Gm_Decision.'</a>';
                }
               
                 // <a href="javascript:void(0)" class="btn-tableIcon btnIcon-yellow me-1 edit-row-btn" data-cat-id="' . e($id) . '">
                                //     <i class="fa-solid fa-pen-to-square"></i>
                                // </a>
                        return '
                            <div  class="d-flex align-items-center">
                                '.$string.'

                                <a href="javascript:void(0)" class="btn-tableIcon eb-icon-critical delete-row-btn '.$delete_class.'" data-cat-id="' . e($id) . '">
                                    <i class="fa-regular fa-trash-can"></i>
                                </a>
                            </div>';
            })
            ->addColumn('Grievance_Id', function ($row) {
                return $row->Grivance_id;
            })
            ->addColumn('Grivance_CategoryName', function ($row) 
            {
                return $row->category->Category_Name;
            })
            ->addColumn('Grivance_EmployeeName', function ($row) use ($assinged_id)
            {
                // Confidential submission (Grivance_Submission_Type == "Yes")
                // never showed anything but the real name here — this list
                // was the actual leak the investigation page's own
                // $canViewIdentity gate was built to prevent, just never
                // applied to this column. Same rule: hidden unless this
                // viewer's employee id is in Identity_Disclosed_To (granted
                // via an approved identity-disclosure request).
                $canViewIdentity = !in_array($row->Grivance_Submission_Type, ['Yes', 'No'], true) // confidential or anonymous
                    || in_array($assinged_id, $row->Identity_Disclosed_To ?? []);

                if (!$canViewIdentity) {
                    return '<span class="text-muted">Confidential</span>';
                }

                $admin = optional($row->GetEmployee)->resortAdmin;
                return $admin ? $admin->first_name.' '.$admin->last_name : 'N/A';
            })
            ->addColumn('Status', function ($row) {
                if($row->status == "pending")
                {
                    return ucfirst($row->status);
                }
                elseif($row->status == "in_review")
                {
                    return "In Review";
                }
                else
                {
                    return ucfirst($row->status);
                }
            })
            ->addColumn('Confidentiality', function ($row) {
                if($row->Grivance_Submission_Type =="Yes")
                {
                    $Grivance_Submission_Type =  "Yes";
                }
                else if($row->Anonymous =="No")
                {
                    $Grivance_Submission_Type =  "No";
                }
                else
                {
                    $Grivance_Submission_Type =  "NotApplicable";
                }
                return $Grivance_Submission_Type;
            })
            ->addColumn('CreatedAt', function ($row) {
                return $row->created_at ? $row->created_at->format('d M Y') : '—';
            })
            ->rawColumns(['Grivance_id','Category_Name','Grivance_EmployeeName','Confidentiality','Status','CreatedAt','Action'])
            ->make(true);
        }
        return view('resorts.GrievanceAndDisciplinery.grivance.index',compact('page_title'));
    }

    public function CreateGrivance()
    {
        $page_title="Create Grivanec Submission";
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
        // Neither the grievant nor any witness id was ever checked against
        // the caller's resort — any employee id from any resort could be
        // written in here (the actual storage-side mechanism behind
        // cross-resort witnesses/grievants showing up).
        $employeeId = base64_decode($request->Employee_id);
        if (!Employee::where('id', $employeeId)->where('resort_id', $this->resort->resort_id)->exists()) {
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

        if($request->hasFile('Attachments'))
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
        ], 200);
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
        $Grivance_Parent = GrivanceSubmissionModel::join('employees as t1',"t1.id","=","grivance_submission_models.Employee_id")
                        ->join('resort_admins as t2',"t2.id","=","t1.Admin_Parent_id")
                        ->join('resort_departments as t3',"t3.id","=","t1.Dept_id")
                        ->join('resort_positions as t4',"t4.id","=","t1.Position_id")
                        ->join('grievance_subcategories as t6',"t6.id","=","grivance_submission_models.Grivance_Sub_cat")
                        ->join('grievance_categories as t7',"t7.id","=","grivance_submission_models.Grivance_Cat_id")

                        ->leftjoin('action_stores as t5',"t5.id","=","grivance_submission_models.action_taken")
                        ->where("t1.resort_id",$this->resort->resort_id)
                        ->where("grivance_submission_models.id",$id)
                        ->first(['t7.Category_Name as CatName','t6.Sub_Category_Name as SubCatName','t5.ActionName','t2.personal_phone','t2.id as Parentid','t2.first_name','t2.last_name','t2.profile_picture','t2.gender','grivance_submission_models.*','t3.name as DepartmentName','t4.position_title as PositiontName']);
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
        if ($Grivance_Parent->Assigned !== 'No' && !empty($GrivanceInvestigationModel->Committee_id)) {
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

            DB::beginTransaction();
            try
            {
                    GrivanceInvestigationModel::create(['resort_id'=>$this->resort->resort_id,'Grievance_s_id'=>$id,'Committee_id'=> $committee_ids]);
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
            if ($grievance->Assigned !== 'No' && !empty($investigation->Committee_id)) {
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
                    'status' => $request->STATUS,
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
                    'follow_up_action' => $request->follow_up_action[$key],
                    'follow_up_description' => $request->follow_up_description[$key],
                    // S2-04/PF-06: genuinely CKEditor rich text — sanitize
                    // instead of escaping so formatting survives while
                    // script/on*/javascript: payloads don't. Same fix as
                    // DisciplinaryController's sibling save path (invariant #7).
                    'inves_find_recommendations' => \Mews\Purifier\Facades\Purifier::clean($value, 'richtext'),
                    'investigation_stage' => $request->investigation_stage[$key],
                    'Committee_member_id' => $assinged_id,
                    'resolution_note' => $request->resolution_note[$key],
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
            $Grivance_Parent = GrivanceSubmissionModel::join('employees as t1',"t1.id","=","grivance_submission_models.Employee_id")
                                                        ->join('resort_admins as t2',"t2.id","=","t1.Admin_Parent_id")
                                                        ->join('resort_departments as t3',"t3.id","=","t1.Dept_id")
                                                        ->join('resort_positions as t4',"t4.id","=","t1.Position_id")
                                                        ->join('grievance_subcategories as t6',"t6.id","=","grivance_submission_models.Grivance_Sub_cat")
                                                        ->join('grievance_categories as t7',"t7.id","=","grivance_submission_models.Grivance_Cat_id")
                                                        ->leftjoin('action_stores as t5',"t5.id","=","grivance_submission_models.action_taken")
                                                        ->where("t1.resort_id",$this->resort->resort_id)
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
        $parent_id->RequestforStatment = 'Yes';
        $parent_id ->save();
        $witness = GrivanceSubmissionWitness::where("G_S_Parent_id",$parent_id->id)->update(['status'=>"Requested"]);
        $witness = GrivanceSubmissionWitness::where("G_S_Parent_id",$parent_id->id)->get();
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
            join('employees as t1', 't1.id', '=', 'grivance_submission_models.Employee_id')
            ->join('resort_admins as t2', 't2.id', '=', 't1.Admin_Parent_id')
            ->join('resort_departments as t3', 't3.id', '=', 't1.Dept_id')
            ->leftJoin('resort_sections as t4', 't4.id', '=', 't1.Section_id') // corrected join
            ->join('resort_positions as t5', 't5.id', '=', 't1.Position_id')
            ->join('grievance_categories as t6', 't6.id', '=', 'grivance_submission_models.Grivance_Cat_id')
            ->where('grivance_submission_models.status', 'resolved')
            ->where('grivance_submission_models.resort_id', $this->resort->resort_id)

            // Filter by employee ID if provided
            ->when(!empty($emp), function ($query) use ($emp) {
                $query->where('grivance_submission_models.Employee_id', $emp);
            })

            // Filter by general search term
            ->when(!empty($search), function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('t2.first_name', 'like', "%{$search}%")
                    ->orWhere('t2.last_name', 'like', "%{$search}%")
                    ->orWhere('grivance_submission_models.Grivance_id', 'like', "%{$search}%")
                    ->orWhere('t3.name', 'like', "%{$search}%")
                    ->orWhere('t4.name', 'like', "%{$search}%")
                    ->orWhere('t5.position_title', 'like', "%{$search}%")
                    ->orWhere('t6.Category_Name', 'like', "%{$search}%")
                    ->orWhere('grivance_submission_models.Grivance_Eexplination_description', 'like', "%{$search}%");
                });
            })

            ->get([
                't2.first_name',
                't2.last_name', // Avoid duplicate column names
                't2.id as Admin_id',
                't3.name as DepartmentName',
                't4.name as SectionName',
                't5.position_title as PositionName',
                'grivance_submission_models.*',
                
                't6.Category_Name'
            ])
            ->map(function($ak) {
                $ak->profileImg = Common::getResortUserPicture($ak->Admin_id);
                return $ak;
            });

            // Same identity gate as the investigation-detail views
            // (InvestigationReport()/Investigationinfo()) — this listing
            // showed every grievant's real name and photo unconditionally,
            // including confidential submissions whose identity had never
            // been disclosed to this viewer.
            $viewerId = isset($this->resort->GetEmployee) ? $this->resort->GetEmployee->id : 0;
            $canViewIdentityFor = function ($row) use ($viewerId) {
                $disclosedTo = is_array($row->Identity_Disclosed_To ?? null)
                    ? $row->Identity_Disclosed_To
                    : (json_decode($row->Identity_Disclosed_To ?? '[]', true) ?: []);
                return !in_array($row->Grivance_Submission_Type, ['Yes', 'No'], true) || in_array($viewerId, $disclosedTo); // confidential or anonymous
            };

            return datatables()->of($GrivanceSubmissionModel)
            ->addColumn('ID', function ($row) {
                return $row->Grivance_id;
            })
            ->addColumn('Employee_Name', function ($row) use ($canViewIdentityFor) {
                if (!$canViewIdentityFor($row)) {
                    return '<div class="tableUser-block"><span>Confidential</span></div>';
                }
                $string = '<div class="tableUser-block">
                                <div class="img-circle">
                                    <img src="' . asset($row->profileImg) . '" alt="user">
                                </div>
                                <span>' . e($row->first_name . ' ' . $row->last_name) . '</span>
                            </div>';
                return $string;
            })
            ->addColumn('Department', function ($row) use ($canViewIdentityFor)
            {
                return $canViewIdentityFor($row) ? $row->DepartmentName : '-';
            })
            ->addColumn('Section', function ($row) use ($canViewIdentityFor) {
                if (!$canViewIdentityFor($row)) return '-';
                return isset($row->SectionName) ? $row->SectionName : '-';
            })
            ->addColumn('Position', function ($row) use ($canViewIdentityFor) {
                return $canViewIdentityFor($row) ? $row->PositionName : '-';
            })
            ->addColumn('GrivanceName', function ($row)
            {
                return $row->Category_Name;
            })

            ->addColumn('Note', function ($row) {
                return $row->Grivance_Eexplination_description;
            })
            ->addColumn('Status', function ($row) {
                return ucfirst($row->status);
            })
            ->addColumn('Action', function ($row)
            {

                return $string='<a href="javascript:void(0)" class="btn btn-themeSuccess btn-xs">Resolved</a>';
            })
            // 'Note' is plain employee-written text (Grivance_Eexplination_description),
            // not markup — it was in rawColumns, so DataTables sent it to the
            // browser unescaped (stored XSS). Dropped from rawColumns; the
            // datatables package HTML-escapes any column not listed here.
            ->rawColumns(['ID','GrivanceName','Employee_Name','Department','Section','Status','Action'])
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

       
            $id = base64_decode($id);

            $grievance = GrivanceSubmissionModel::where('id', $id)->where('resort_id', $this->resort->resort_id)->first();
            if (!$grievance) {
                abort(404);
            }
            $id = $grievance->id;

            DB::beginTransaction();
            try
            {


                    $grievance->delete();   // soft delete
                DB::commit();
                return response()->json([
                    'success' => true,
                    'message' => 'Grievance Deleted Successfully',
                ], 200);
            }
            catch (\Exception $e)
            {
                DB::rollBack();
                \Log::emergency("File: " . $e->getFile());
                \Log::emergency("Line: " . $e->getLine());
                \Log::emergency("Message: " . $e->getMessage());
                return response()->json(['error' => 'Failed to Delete Grievance '], 500);
            }
    }

    public function downloadGrievanceReportPdf($id)
    {
        $id = base64_decode($id);
        $grievance = GrivanceSubmissionModel::with(['category', 'GetEmployee.resortAdmin'])
            ->where('resort_id', $this->resort->resort_id)
            ->findOrFail($id);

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
        ])->setPaper('a4', 'portrait');
        $pdf->getDomPDF()->getOptions()->set('isRemoteEnabled', true);

        return $pdf->download('Grievance_Report_' . $grievance->id . '.pdf');
    }
}

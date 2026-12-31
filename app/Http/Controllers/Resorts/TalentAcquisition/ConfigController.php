<?php

namespace App\Http\Controllers\Resorts\TalentAcquisition;

use App\Http\Controllers\Controller;
use Common;
use Auth;
use App\Models\ResortDivision;
use App\Models\ResortDepartment;
use App\Models\ResortSection;
use App\Models\ResortPosition;
use App\Models\TicketAgent;
use App\Models\HiringSource;
use App\Models\ServiceProvider;
use App\Models\TAnotificationChild;
use App\Models\TAnotificationParent;
use App\Models\JobAdvertisement;
use App\Models\ApplicationLink;
use App\Models\ResortAdmin;
use App\Models\TermsAndCondition;
use App\Models\ApplicantInterViewDetails;
use App\Events\ResortNotificationEvent;
use Illuminate\Validation\Rule;
use Illuminate\Http\Request;
use Validator;
use DB;
use App\Models\Employee;
use App\Models\Vacancies;
use App\Models\TaTemplateExtraField;

class ConfigController extends Controller
{
    public $resort;
    public $rank;
    public function __construct()
    {
        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;

        // T-05: recruitment settings had zero role checks — any portal
        // user could change fee/notification/job-advert config. Decided
        // policy: HR only (not even GM).
        // Verify-2: the hiring-request approve/hold/reject actions also serve the Finance stage of the chain
        // (HR -> Finance -> GM), and Finance is not hasFullDataAccess — let Finance approvers reach those three
        // actions only; every config action stays HR/GM.
        $approvalActions = ['TaHoldVcanciesNotification', 'TaRejectionVcanciesNotification', 'TaApprovedVcanciesNotification'];
        $isApprovalAction = in_array(optional(request()->route())->getActionMethod(), $approvalActions, true);
        // Verify-3 L13: PositionSections is a resort-scoped section/position lookup shared by Leave, People, Performance,
        // T&A and Accommodation screens (no people, no pay), so it is open to every portal user like the map says.
        $isSharedLookup = optional(request()->route())->getActionMethod() === 'PositionSections';
        abort_unless(
            $isSharedLookup
            || Common::hasFullDataAccess(optional($this->resort)->GetEmployee)
                || ($isApprovalAction && self::isFinanceApprover(optional($this->resort)->GetEmployee)),
            403, 'Unauthorized action.'
        );

        $this->rank = isset($this->resort->GetEmployee) ? $this->resort->GetEmployee->id:3;

    }

    /** Finance stage of the vacancy chain: rank 7 (Finance), or HOD/EXCOM of a Finance department. */
    private static function isFinanceApprover($emp): bool
    {
        return $emp && ((int) $emp->rank === 7
            || (in_array((int) $emp->rank, [1, 2], true) && Common::isFinanceDepartment($emp->Dept_id ?? null)));
    }

    /**
     * Verify-3 M5: the caller's stage in the vacancy chain (3 HR, 7 Finance, 8 GM) — their rank when it is one of
     * those, else 7 for a Finance department, 3 for an HR department (department rules only, never the position
     * title or a name substring). 0 = no stage (also a portal user with no employee row).
     */
    private function effectiveRank(): int
    {
        $emp = $this->resort->GetEmployee ?? null;
        $rank = (int) ($emp->rank ?? 0);
        if (in_array($rank, [3, 7, 8], true)) return $rank;
        if (Common::isFinanceDepartment($emp->Dept_id ?? null)) return 7;
        if (Common::isHRDepartment($emp->Dept_id ?? null)) return 3;
        return $rank;
    }

    /**
     * Verify-3 M3: the caller's own open stage row of the request $childId belongs to (this resort only).
     * W2-B round 4: only once every earlier stage (lower rank code: 3 HR -> 7 Finance -> 8 GM) is Approved /
     * ForwardedToNext — the same order check approval has; $statuses lets the stage holder act on their own Hold row.
     */
    private function ownActiveStageRow($childId, int $effectiveRank, array $statuses = ['Active']): ?TAnotificationChild
    {
        $parentId = TAnotificationChild::where('id', $childId)
            ->whereIn('Parent_ta_id', TAnotificationParent::where('Resort_id', $this->resort->resort_id)->select('id'))
            ->value('Parent_ta_id');
        if (!$parentId || TAnotificationChild::where('Parent_ta_id', $parentId)->where('Approved_By', '<', $effectiveRank)
                ->whereNotIn('status', ['Approved', 'ForwardedToNext'])->exists()) {
            return null;
        }
        return TAnotificationChild::where('Parent_ta_id', $parentId)->where('Approved_By', $effectiveRank)->whereIn('status', $statuses)->first();
    }

    /**
     * Verify-2 M3: which rank ends the vacancy chain decides who may hire, so only the HR head / master admin
     * may set it, and only to a rank of config('settings.final_rank') (3 HR, 7 Finance, 8 GM). Null = allowed.
     */
    private function refuseFinalApprovalChange(Request $request)
    {
        if (!Common::mayGrantHrRights()) {
            return response()->json(['success' => false, 'msg' => 'Only the HR head or the master admin can change the final approval.', 'message' => 'Only the HR head or the master admin can change the final approval.'], 403);
        }
        if (!in_array((string) $request->FinalApproval, array_map('strval', array_keys(config('settings.final_rank', []))), true)) {
            return response()->json(['success' => false, 'msg' => 'Invalid final approval rank.', 'message' => 'Invalid final approval rank.'], 422);
        }
        return null;
    }

    public function index()
    {
        try
        {
            $page_title = 'Configuration';
            $TicketAgent = TicketAgent::where('resort_id', $this->resort->resort_id)->orderBy('id', 'desc')->pluck('agents_email');
            // No orderBy meant "Current Template" showed whichever row the
            // DB happened to return first (effectively the oldest) once
            // more than one template exists for a resort — should show the
            // most recently uploaded one.
            $configset = JobAdvertisement::where('resort_id', $this->resort->resort_id)->orderBy('id', 'desc')->first();
            $resort_divisions = ResortDivision::where('status', 'active')->where('resort_id',$this->resort->resort_id)->get();
            $termsAndCondition = TermsAndCondition::where('Resort_id', Auth::guard('resort-admin')->user()->resort_id)->first();

            $templateExtraFields = TaTemplateExtraField::where('resort_id', $this->resort->resort_id)->pluck('field_value', 'field_key');

            return view('resorts.talentacquisition.config.index',compact('page_title','termsAndCondition','configset','resort_divisions','TicketAgent','templateExtraFields'));
        }
        catch( \Exception $e )
        {
            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());

            $templateExtraFields = collect();
            return view('resorts.talentacquisition.config.index',compact('resort_divisions','TicketAgent','templateExtraFields'));
        }
    }

    public function PositionSections(Request $request)
    {


        try
        {
            $ResortSection  = ResortSection::where('resort_id', $this->resort->resort_id)->where("dept_id",$request->deptId)->get();
            $ResortPosition  = ResortPosition::where('resort_id', $this->resort->resort_id)->where("dept_id",$request->deptId)->get();

            return response()->json(['success' => true, 'data' => ["ResortSection"=>$ResortSection,"ResortPosition"=>$ResortPosition]], 200);
        }
        catch( \Exception $e )
        {
            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to add Get the data.'], 500);

        }

    }

    public function AddTicketAgent(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'agents_email' => 'required|unique:ticket_agents,agents_email,NULL,id,resort_id,' . $this->resort->resort_id,
            'name' => 'required',
        ], [
            'agents_email.required' => 'Please Enter Email Address.',
            'agents_email.unique' => 'Please Enter Unique Email Address.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }
        DB::beginTransaction();
        try
        {

            TicketAgent::create(['name'=> $request->name,'agents_email' => $request->agents_email,'Resort_id' => $this->resort->resort_id]);
            DB::commit();
            return response()->json(['success' => true, 'msg' => 'Ticket Agent added successfully.'], 200);

        }
        catch( \Exception $e )
        {

            DB::rollBack();
            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to add Agent Email.'], 500);

        }
    }

    public function GetAgentTicketList()
    {

        $TicketAgent = TicketAgent::where('resort_id', $this->resort->resort_id)->orderBy('id', 'desc')->get();

            return datatables()->of($TicketAgent)

                ->addColumn('Name', function ($row) {
                                    return $row->name;
                })
                
                ->addColumn('Email', function ($row) 
                {
                                return $row->agents_email;
                })
                ->addColumn('Email', function ($row) 
                {
                                return $row->agents_email;
                })
                ->addColumn('Action', function ($row) {
                    $editUrl = asset('resorts_assets/images/edit.svg');
                    $deleteUrl = asset('resorts_assets/images/trash-red.svg');

                    return '
                        <div class="d-flex align-items-center">
                            <a href="#" class="btn-lg-icon icon-bg-red edit-row-btn"
                           data-agent-id="'. htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '" data-agent-id="' . htmlspecialchars($row->child_id, ENT_QUOTES, 'UTF-8') . '">
                                <img src="' . $editUrl . '" alt="Edit" class="img-fluid" />
                            </a>
                            <a href="#" class="btn-lg-icon icon-bg-red delete-row-btn"
                           data-center-id="'. htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '" data-dept-id="' . htmlspecialchars($row->child_id, ENT_QUOTES, 'UTF-8') . '">
                                <img src="' . $deleteUrl . '" alt="Delete" class="img-fluid" />
                            </a>
                        </div>';
                })
                ->rawColumns(['Name', 'Email', 'Action'])
                ->make(true);

            try {  } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to fetch data'], 500);
        }

    }

    public function inlineUpdateAgent(Request $request, $id){
        // Find the division by ID
        $agent = TicketAgent::where('resort_id', $this->resort->resort_id)->find($id);
        // dd($request);

        if (!$agent) {
            return response()->json(['success' => false, 'message' => 'Agent not found.']);
        }

        $validator = Validator::make($request->all(), [
            'agents_email' => [
                'required',
                'string',
                'max:255',
                'regex:/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/', // Enforce valid TLD
                Rule::unique('ticket_agents')
                    ->where(function ($query) {
                        return $query->where('Resort_id', $this->resort->resort_id);
                    })
                    ->ignore($id), // Ignore the current record by ID
            ],
            'name' => 'required|string|max:255',
        ], [
            'agents_email.unique' => 'This agent email already exists for the selected organization.',
            'agents_email.regex' => 'Please enter a valid email address with a proper domain (e.g., .com, .in).',
        ]);


        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }
        try {
            // Update the division's attributes
            $agent->name = $request->input('name');
            $agent->agents_email = $request->input('agents_email');
            
            // agent the changes
            $agent->save();

            // Return a JSON response
            return response()->json(['success' => true, 'message' => 'Agent updated successfully.']);
        } catch( \Exception $e ) {
            \Log::emergency( "File: ".$e->getFile() );
            \Log::emergency( "Line: ".$e->getLine() );
            \Log::emergency( "Message: ".$e->getMessage() );

            return response()->json(['success' => false, 'message' => 'Failed to update agent.']);
        }
    }

    public function DestroyAgentList($id)
    {
        DB::beginTransaction();
        try{

            $agent = TicketAgent::where('resort_id', $this->resort->resort_id)->find($id);
            if (!$agent) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Agent not found.'], 404);
            }
            $agent->delete();
            DB::commit();
            return response()->json(['success' => true, 'msg' => 'Ticket Agent Deleted successfully.'], 200);


        }
        catch( \Exception $e )
        {

            DB::rollBack();
            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to add Agent Email.'], 500);

        }

    }

    public function AddServiceProvider(Request $request)
    {
        DB::beginTransaction();
        try
        {
            ServiceProvider::create(['name'=> $request->name,'resort_id' => $this->resort->resort_id]);
            DB::commit();
             return response()->json(['success' => true, 'msg' => 'Service Provider added successfully.'], 200);

        }
        catch( \Exception $e )
        {
            DB::rollBack();
            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to add Service Provider.'], 500);

        }
    }

    public function GetServiceProvider()
    {
        try {
            $service_providers = ServiceProvider::where('resort_id', $this->resort->resort_id)
                ->orderBy('id', 'desc')
                ->get();

            return datatables()->of($service_providers)
                ->addColumn('action', function ($row) {
                    $deleteUrl = asset('resorts_assets/images/trash-red.svg');

                    return '
                        <div class="d-flex align-items-center">
                            <a href="#" class="btn-lg-icon icon-bg-red delete-provider-btn" data-provider-id="' . htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '">
                                <img src="' . $deleteUrl . '" alt="Delete" class="img-fluid" />
                            </a>
                        </div>';
                })
                ->rawColumns(['name', 'action'])
                ->make(true);
        } catch (\Exception $e) {
            \Log::error('DataTables error: ' . $e->getMessage());

            return response()->json([
                'error' => 'An error occurred while processing your request',
                'details' => $e->getMessage()
            ], 500);
        }
    }

    public function DestroyServiceProvider($id)
    {
        DB::beginTransaction();
        try{
            $provider = ServiceProvider::where('resort_id', $this->resort->resort_id)->find($id);
            if (!$provider) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Service Provider not found.'], 404);
            }
            $provider->delete();
            DB::commit();
            return response()->json(['success' => true, 'msg' => 'Service Provider Deleted successfully.'], 200);
        }
        catch( \Exception $e )
        {
            DB::rollBack();
            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to delete Service Provider.'], 500);
        }
    }

    public function AddHiringSource(Request $request)
    {
        DB::beginTransaction();
        try
        {
            HiringSource::create(['source_name'=> $request->source_name,'colour'=> $request->color,'resort_id' => $this->resort->resort_id]);
            DB::commit();
             return response()->json(['success' => true, 'msg' => 'Hiring Source added successfully.'], 200);

        }
        catch( \Exception $e )
        {
            DB::rollBack();
            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to add Hiring Source.'], 500);

        }
    }

    public function GetHiringSource()
    {
        try {
            // Get hiring sources with proper ordering
            $hiring_sources = HiringSource::where('resort_id', $this->resort->resort_id)
                ->orderBy('id', 'desc')
                ->get();
            
            return datatables()->of($hiring_sources)
                ->addColumn('action', function ($row) {
                    $deleteUrl = asset('resorts_assets/images/trash-red.svg');
                    
                    return '
                        <div class="d-flex align-items-center">
                            <a href="#" class="btn-lg-icon icon-bg-red delete-source-btn" data-source-id="' . htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '">
                                <img src="' . $deleteUrl . '" alt="Delete" class="img-fluid" />
                            </a>
                        </div>';
                })
                ->rawColumns(['source_name', 'colour', 'action'])
                ->make(true);
        } catch (\Exception $e) {
            // Log the error
            \Log::error('DataTables error: ' . $e->getMessage());
            
            // Return a proper JSON response for DataTables
            return response()->json([
                'error' => 'An error occurred while processing your request',
                'details' => $e->getMessage()
            ], 500);
        }

    }

    public function DestroyHiringSource($id)
    {
        DB::beginTransaction();
        try{
            $hiringSource = HiringSource::where('resort_id', $this->resort->resort_id)->find($id);
            if (!$hiringSource) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Hiring Source not found.'], 404);
            }
            $hiringSource->delete();
            DB::commit();
            return response()->json(['success' => true, 'msg' => 'Hiring Source Deleted successfully.'], 200);
        }
        catch( \Exception $e )
        {
            DB::rollBack();
            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to delete Hiring Source.'], 500);
        }
    }

    public function TaHoldVcanciesNotification(Request $request)
    {



        //     dd($request->all());
        DB::beginTransaction();
        try
        {
            // t_anotification_children has no Resort_id column of its own —
            // scope via the owning t_anotification_parents row so a client
            // can't hold another resort's hiring-request notification.
            // Fetched as a model (not a mass ->update()) so Parent_ta_id is
            // available below for the notification's requester/vacancy lookup.
            // Verify-3 M3: the posted row only identifies the request; the caller holds their OWN stage row, and
            // only while it is Active (never a row already forwarded, nor another stage's row).
            $effectiveRank = $this->effectiveRank();
            $taupdaetChild = $this->ownActiveStageRow($request->ta_id, $effectiveRank);
            if (!$taupdaetChild) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'This hiring request is not waiting for your approval.'], 422);
            }
            $taupdaetChild->update([
                "status"=>"Hold",
                "holding_date" => $request->HoldDate,
            ]);

            $getNotifications['FreshVacancies'] = Common::GetTheFreshVacancies($this->resort->resort_id,"Active", $effectiveRank);
            $view = view('resorts.renderfiles.FreshVacancies', compact( 'getNotifications'))->render();

            // Mirrors TaApprovedVcanciesNotification's recipient resolution
            // (requester + HR + Finance + GM, minus whoever just acted) so
            // hold gets the same stakeholder fan-out approval already has.
            if ($taupdaetChild) {
                try {
                    $parentNotification = TAnotificationParent::where('Resort_id', $this->resort->resort_id)->find($taupdaetChild->Parent_ta_id);
                    $parentVacancy = $parentNotification ? Vacancies::find($parentNotification->V_id) : null;
                    $requesterId = null;
                    if ($parentVacancy) {
                        $createdByAdminId = $parentVacancy->getRawOriginal('created_by');
                        if ($createdByAdminId) {
                            $requesterId = Employee::where('Admin_Parent_id', $createdByAdminId)->value('id');
                        }
                    }
                    $hrIds = Common::getResortHrEmployeeIds($this->resort->resort_id);
                    $financeIds = Common::getResortFinanceEmployeeIds($this->resort->resort_id);
                    $gmIds = Employee::where('resort_id', $this->resort->resort_id)->where('rank', 8)->pluck('id')->all();
                    $allStakeholderIds = array_values(array_unique(array_filter(
                        array_merge([$requesterId], $hrIds, $financeIds, $gmIds)
                    )));
                    $senttoIds = array_values(array_diff($allStakeholderIds, [(int) $this->resort->GetEmployee->id]));
                    if (!empty($senttoIds)) {
                        $msg = "Hiring request for " . ($parentVacancy && $parentVacancy->Getposition ? $parentVacancy->Getposition->position_title : 'the position') . " has been put on hold.";
                        Common::notifyEmployees(
                            $this->resort->resort_id,
                            $senttoIds,
                            'Hiring Request On Hold',
                            $msg,
                            'Talent Acquisition',
                            $parentNotification->V_id ?? 0
                        );
                    }
                } catch (\Exception $e) {
                    \Log::warning('TA hold notification failed: ' . $e->getMessage());
                }
            }

            DB::commit();
            return response()->json(['success' => true,"view"=>$view , 'message' => 'Hire Requests is on Hold Now.'],200);

        }
        catch( \Exception $e )
        {

            DB::rollBack();
            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to Update Status.'], 500);

        }



    }

    public function TaRejectionVcanciesNotification(Request $request)
    {
        $validator = Validator::make(
            $request->all(),
            ['New_Vacancy_Rejected' => 'required'],
            ['New_Vacancy_Rejected.required' => 'Please Enter a reason for rejecting the new vacancy.']
        );
        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }
        DB::beginTransaction();
        try
        {
            // t_anotification_children has no Resort_id column of its own —
            // scope via the owning t_anotification_parents row so a client
            // can't reject another resort's hiring-request notification.
            // Verify-3 M3: as hold — only the caller's own Active stage row of this request.
            $effectiveRank = $this->effectiveRank();
            // W2-B round 4: a stage holder may still reject the request they put on hold.
            $taupdaet = $this->ownActiveStageRow($request->Rejectio_ta_id, $effectiveRank, ['Active', 'Hold']);
            if (!$taupdaet) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'This hiring request is not waiting for your approval.'], 422);
            }
            $taupdaet->update(['status'=>"Rejected","reason"=>$request->New_Vacancy_Rejected]);
            $getNotifications['FreshVacancies'] = Common::GetTheFreshVacancies($this->resort->resort_id,"Active", $effectiveRank);
            $view = view('resorts.renderfiles.FreshVacancies', compact( 'getNotifications'))->render();



            // $TalentPool = Common::GetTheFreshVacancies($this->resort->resort_id,"Rejected");
            // $talentPoolview = view('resorts.renderfiles.talentPool', compact( 'TalentPool'))->render();

            // Mirrors TaApprovedVcanciesNotification's recipient resolution
            // (requester + HR + Finance + GM, minus whoever just acted) so
            // rejection gets the same stakeholder fan-out approval already has.
            try {
                $parentNotification = TAnotificationParent::where('Resort_id', $this->resort->resort_id)->find($taupdaet->Parent_ta_id);
                $parentVacancy = $parentNotification ? Vacancies::find($parentNotification->V_id) : null;
                $requesterId = null;
                if ($parentVacancy) {
                    $createdByAdminId = $parentVacancy->getRawOriginal('created_by');
                    if ($createdByAdminId) {
                        $requesterId = Employee::where('Admin_Parent_id', $createdByAdminId)->value('id');
                    }
                }
                $hrIds = Common::getResortHrEmployeeIds($this->resort->resort_id);
                $financeIds = Common::getResortFinanceEmployeeIds($this->resort->resort_id);
                $gmIds = Employee::where('resort_id', $this->resort->resort_id)->where('rank', 8)->pluck('id')->all();
                $allStakeholderIds = array_values(array_unique(array_filter(
                    array_merge([$requesterId], $hrIds, $financeIds, $gmIds)
                )));
                $senttoIds = array_values(array_diff($allStakeholderIds, [(int) $this->resort->GetEmployee->id]));
                if (!empty($senttoIds)) {
                    $msg = "Hiring request for " . ($parentVacancy && $parentVacancy->Getposition ? $parentVacancy->Getposition->position_title : 'the position') . " has been rejected. Reason: " . $request->New_Vacancy_Rejected;
                    Common::notifyEmployees(
                        $this->resort->resort_id,
                        $senttoIds,
                        'Hiring Request Rejected',
                        $msg,
                        'Talent Acquisition',
                        $parentNotification->V_id ?? 0
                    );
                }
            } catch (\Exception $e) {
                \Log::warning('TA rejection notification failed: ' . $e->getMessage());
            }

            DB::commit();

            return response()->json(['success' => true,"view"=>$view , 'message' => ' Your response has been Updated  successfully.'],200);

        }
        catch( \Exception $e )
        {

            DB::rollBack();
            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
            return response()->json(['success' => false, 'msg' => 'Failed to to Rejeact hiring.'], 500);

        }
    }

    public function TaApprovedVcanciesNotification(Request $request)
    {
        $type = config('settings.Notifications');
        DB::beginTransaction();
        try
        {
            $config = config('settings.Position_Rank');
            $effectiveRank = $this->effectiveRank();

            // Scope the parent notification by resort so request->ta_id can't
            // point at another resort's row; Child_ta_id likewise has no
            // Resort_id of its own so it's scoped via its own parent.
            $parentNotification = TAnotificationParent::where('Resort_id', $this->resort->resort_id)->find($request->ta_id);
            if (!$parentNotification) {
                DB::rollBack();
                return response()->json(['success' => false, 'msg' => 'Notification record not found.'], 404);
            }
            // Verify-2 M3: the caller approves only their own stage — the chain row of this request whose
            // Approved_By is their effective rank. No fallback to the posted row (that let any rank approve any
            // stage), the posted Child_ta_id must belong to the same request, and whoever raised the vacancy
            // never approves it.
            $taupdaet = TAnotificationChild::where("Parent_ta_id", $parentNotification->id)->where("Approved_By", $effectiveRank)->first();
            $childstatus =  TAnotificationChild::where('id', $request->Child_ta_id)
                ->where('Parent_ta_id', $parentNotification->id)
                ->first();

            if(!$childstatus || !$taupdaet) {
                DB::rollBack();
                return response()->json(['success' => false, 'msg' => 'No matching approval record found.', 'message' => 'No matching approval record found.'], 422);
            }
            // Verify-3 M3: the own stage must still be open (Active — not Hold/Rejected/already forwarded) and every
            // earlier stage (lower rank code: 3 HR -> 7 Finance -> 8 GM) already Approved/ForwardedToNext.
            $earlierOpen = TAnotificationChild::where('Parent_ta_id', $parentNotification->id)
                ->where('Approved_By', '<', $effectiveRank)
                ->whereNotIn('status', ['Approved', 'ForwardedToNext'])
                ->exists();
            // W2-B round 4: a held request resumes when the same stage holder approves it.
            if (!in_array($taupdaet->status, ['Active', 'Hold'], true) || $earlierOpen) {
                DB::rollBack();
                return response()->json(['success' => false, 'msg' => 'This hiring request is not waiting for your approval.', 'message' => 'This hiring request is not waiting for your approval.'], 422);
            }

            $creatorAdminId = Vacancies::where('id', $parentNotification->V_id)->where('Resort_id', $this->resort->resort_id)->first()?->getRawOriginal('created_by');
            if ($creatorAdminId && (int) $creatorAdminId === (int) $this->resort->id) {
                DB::rollBack();
                return response()->json(['success' => false, 'msg' => 'You raised this hiring request, so someone else has to approve it.', 'message' => 'You raised this hiring request, so someone else has to approve it.'], 403);
            }

            // TA audit H1/H2 (rules 1 and 2): only an Active vacancy is approved, and an out-of-budget request only
            // once the GM approved its budget review (Pending / with Finance / Rejected = no approval, no link).
            $approvalVacancy = Vacancies::where('id', $parentNotification->V_id)->where('Resort_id', $this->resort->resort_id)
                ->first(['id', 'status', 'out_of_budget_status']);
            $refusal = !$approvalVacancy || $approvalVacancy->status !== 'Active'
                ? 'Only an Active vacancy can be approved.'
                : (!in_array($approvalVacancy->out_of_budget_status, [null, '', 'Approved'], true)
                    ? 'This request is over the approved headcount; the GM has to approve its budget review first.'
                    : null);
            if ($refusal) {
                DB::rollBack();
                return response()->json(['success' => false, 'msg' => $refusal, 'message' => $refusal], 422);
            }

            // Child_ta_id is whatever row Common::GetTheFreshVacancies() joined
            // into the acting rank's queue — for the final-approval rank
            // (e.g. GM) that's the PRIOR rank's already-approved row (e.g.
            // Finance's), shown for review, not the acting rank's own row.
            // Only stamp/forward it here if it truly belongs to the acting
            // rank; otherwise this save would overwrite the actual approver's
            // modified_by with the current (different-rank) user's identity.
            if ($childstatus->Approved_By == $effectiveRank) {
                $childstatus->update(["status"=>"ForwardedToNext"]);
            }

            // Signature snapshot — this call always represents the current
            // acting rank's approval (whether it forwards to the next
            // stage or is the final one), frozen HERE at the moment
            // $this->resort approves. t_anotification_children.Approved_By
            // only ever stores a RANK CODE (3/7/8), never an individual
            // person's id, so signature_name is the only per-person record
            // of who actually acted at this stage — never re-derived later
            // from the live ResortAdmin.signature_img.
            $signatureFields = Common::snapshotSignature($this->resort->id, 'vacancy-approval', $taupdaet->id);
            $signatureUpdate = [
                'signature_img' => $signatureFields['signature_img'] ?? null,
                'signature_name' => $signatureFields['name'] ?? null,
                'signed_at' => $signatureFields['timestamp'] ?? null,
            ];

            if( $effectiveRank == Common::TaFinalApproval($this->resort->resort_id))
            {
                $taupdaet->update(array_merge(["status"=>"ForwardedToNext"], $signatureUpdate));
                $ApplicationLink = ApplicationLink::updateOrCreate(["ta_child_id"=> $taupdaet->id,"Resort_id"=>$this->resort->resort_id],["ta_child_id"=> $taupdaet->id,"Resort_id"=>$this->resort->resort_id]);
            }
            else
            {
                $taupdaet->update(array_merge(["status"=>"Approved" ,"Approved_By"=>$effectiveRank], $signatureUpdate));
            }
            if($taupdaet->Approved_By == 3 )
            {
                $newRank = 7;
            }
            elseif($taupdaet->Approved_By == 7)
            {
                $newRank = 8;
            }
            else
            {
                $newRank = 8;
            }


                // Previously only the NEXT approver got notified at each
                // step — HR requesting -> Finance never heard about it once
                // approved, Finance approving -> HR and the original
                // requester never heard about it, GM's final approval ->
                // nobody (HR/Finance/requester) heard about it at all, since
                // there's no "next" rank after GM. Every stakeholder in the
                // chain (the original requester, HR, Finance, GM) should
                // know about every step, not just the single next approver.
                $isFinalApproval = $effectiveRank == Common::TaFinalApproval($this->resort->resort_id);

                $parentVacancy = $parentNotification ? Vacancies::find($parentNotification->V_id) : null;
                $requesterId = null;
                if ($parentVacancy) {
                    // Vacancies::created_by has a getCreatedByAttribute()
                    // accessor that returns a formatted "First Last" display
                    // name, not the raw ResortAdmin id — reading it directly
                    // here would compare that name string against
                    // Employee.Admin_Parent_id (an integer column) and never
                    // match. getRawOriginal() bypasses the accessor.
                    $createdByAdminId = $parentVacancy->getRawOriginal('created_by');
                    if ($createdByAdminId) {
                        $requesterId = Employee::where('Admin_Parent_id', $createdByAdminId)->value('id');
                    }
                }

                $hrIds = Common::getResortHrEmployeeIds($this->resort->resort_id);
                $financeIds = Common::getResortFinanceEmployeeIds($this->resort->resort_id);
                $gmIds = Employee::where('resort_id',$this->resort->resort_id)->where('rank',8)->pluck('id')->all();

                $allStakeholderIds = array_values(array_unique(array_filter(
                    array_merge([$requesterId], $hrIds, $financeIds, $gmIds)
                )));
                // Don't notify whoever just took this action.
                $senttoIds = array_values(array_diff($allStakeholderIds, [(int) $this->resort->GetEmployee->id]));

                if (!empty($senttoIds)) {
                    $msg = $isFinalApproval
                        ? "Hiring request for ".($parentVacancy && $parentVacancy->Getposition ? $parentVacancy->Getposition->position_title : 'the position')." has been fully approved by ".$config[$effectiveRank].'.'
                        : "New Vacancy has been Approved by ".$config[$effectiveRank]." and forwarded to ".$config[$newRank]." for further processing.";
                    foreach ($senttoIds as $sentto_id) {
                        event(new ResortNotificationEvent(Common::nofitication(
                                                                                $this->resort->resort_id,
                                                                                10,
                                                                                // Copy-pasted from an unrelated
                                                                                // Investigation Meeting template.
                                                                                $isFinalApproval ? 'Hiring Request Approved' : 'Hiring Request',
                                                                                $msg,
                                                                                0,
                                                                                $sentto_id,
                                                                                'Talent Acquisition'
                                                                            )));
                    }

                    // ResortNotificationEvent only broadcasts to the web
                    // bell icon — every stakeholder in the chain (Finance/
                    // GM/HR/the original requester) never got a mobile push
                    // telling them a vacancy moved forward or was fully
                    // approved.
                    Common::sendMobileNotification(
                        $this->resort->resort_id,
                        1,
                        null,
                        null,
                        'Hiring Request',
                        $msg,
                        'Talent Acquisition (Hiring Request)',
                        $senttoIds,
                        $parentNotification->V_id,
                        false,
                        'talent-acquisition-hiring-request'
                    );
                }


            $getNotifications['FreshVacancies'] = Common::GetTheFreshVacancies($this->resort->resort_id,'Active',$effectiveRank);
            $view = view('resorts.renderfiles.FreshVacancies', compact( 'getNotifications'))->render();

            // Apprved Vacancy GM approved Or Rank With set in specific resort
            $TodoData = Common::GmApprovedVacancy($this->resort->resort_id,$effectiveRank);
            $Todolistview = view('resorts.renderfiles.TaTodoList', compact( 'TodoData'))->render();
            DB::commit();
            return response()->json(['success' => true,"view"=>$view ,'Todolistview'=>$Todolistview, 'message' => ' Your response has been Approved.'],200);

        }
        catch( \Exception $e )
        {

            DB::rollBack();
            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
            return response()->json(['success' => false, 'msg' => 'Failed to Approved hiring.'], 500);
        }
    }

    public function FianlApproval(Request $request)
    {
        if ($refused = $this->refuseFinalApprovalChange($request)) {
            return $refused;
        }
        // DB::beginTransaction();
        // try
        // {


            JobAdvertisement::UpdateOrCreate(["Resort_id"=>$this->resort->resort_id],["Resort_id"=>$this->resort->resort_id,
                                        "FinalApproval"=>(int)$request->FinalApproval]
                                    );
            return response()->json(['success' => true, 'msg' => ' Your Final Approval has been Updated successfully.'],200);
            // DB::commit();
        // }
        // catch( \Exception $e )
        // {

        //     DB::rollBack();
        //     \Log::emergency("File: ".$e->getFile());
        //     \Log::emergency("Line: ".$e->getLine());
        //     \Log::emergency("Message: ".$e->getMessage());
        //     return response()->json(['success' => false, 'msg' => 'Failed to to Update Final Approval .'], 500);
        // }
    }

    public function storeOrUpdateTC(Request $request)
    {
        // Validate the input
        $request->validate([
            'terms_and_condition' => 'required|string|max:65535',
        ]);

        try {
            // Retrieve or create the TermsAndCondition record for the logged-in resort admin
            $termsAndCondition = TermsAndCondition::updateOrCreate(
                ['Resort_id' => Auth::guard('resort-admin')->user()->resort_id], // Find by Resort_id
                ['terms_and_condition' => \Mews\Purifier\Facades\Purifier::clean((string) $request->input('terms_and_condition'), 'richtext')] // shown raw on the public applicant form
            );

            return response()->json([
                'success' => true,
                'message' => 'Terms and Conditions saved successfully!',
                'data' => $termsAndCondition,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while saving Terms and Conditions.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function saveFinalApproval(Request $request)
    {
        $request->validate([
            'FinalApproval' => 'required|string|max:255',
        ]);
        if ($refused = $this->refuseFinalApprovalChange($request)) {
            return $refused;
        }

        $resort_id = Auth::guard('resort-admin')->user()->resort_id;

        $job = JobAdvertisement::updateOrCreate(
            ['Resort_id' => $resort_id], // condition: one record per resort
            ['FinalApproval' => $request->FinalApproval] // update or create this field
        );

        return response()->json([
            'success' => true,
            'message' => 'Final Approval saved successfully',
        ]);
    }

    public function storeOrUpdateExtraFields(Request $request)
    {
        try {
            $fields = $request->except('_token');
            $resortId = $this->resort->resort_id;

            foreach ($fields as $key => $value) {
                TaTemplateExtraField::updateOrCreate(
                    ['resort_id' => $resortId, 'field_key' => $key],
                    ['field_value' => $value]
                );
            }

            return response()->json(['success' => true, 'message' => 'Organization details saved successfully!']);
        } catch (\Exception $e) {
            \Log::emergency("storeOrUpdateExtraFields error: " . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to save organization details.'], 500);
        }
    }
}
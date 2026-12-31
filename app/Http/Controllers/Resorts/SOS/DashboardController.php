<?php

namespace App\Http\Controllers\Resorts\SOS;


use Excel;
use DB;
use URL;
use Auth;
use Carbon\Carbon;
use App\Helpers\Common;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use App\Http\Controllers\Controller;
use Illuminate\Validation\Rule;
use App\Models\Employee;
use App\Models\SOSHistoryModel; 
use App\Models\ChildSosHistory; 
use App\Models\SosTeamMemberActivity; 
use App\Models\SosHistoryEmployeeStatus; 
use App\Models\ResortDepartment;
use App\Models\SOSRolesAndPermission;
use App\Models\ResortGeoLocation;
use Illuminate\Support\Facades\Validator;

class DashboardController extends Controller
{
 
    public $resort;
    public $reporting_to;
    protected $underEmp_id=[];
    public function __construct()
    {
        $this->resort = $resortId = auth()->guard('resort-admin')->user();
        if(!$this->resort) return;
        // $reporting_to = $this->resort->GetEmployee->id;
        // $this->underEmp_id = Common::getSubordinates($reporting_to);
    }

    /**
     * SO-02: destroy(), updateStatus() (marks a real emergency as a drill)
     * and updateMassInstruction() (push to every device) had no role check
     * at all — their routes aren't registered in ResortModulePagesSeeder, so
     * the module_pages permission middleware defaults to allow for any
     * logged-in portal user, any rank. Same Common::hasFullDataAccess()
     * gate used codebase-wide for this "everyone vs HR/GM" decision.
     *
     * Trello "Housekeeping – Request Flow & HOD Visibility Issues": the read
     * routes below (index/view/team-activity/employee-safety/map/mass-
     * instruction history) only had the module_pages permission tick
     * (`sos.dashboard.index`) as their gate — a Position with that box
     * checked, e.g. Housekeeping HOD, got full SOS History access purely
     * from config, with no code-level floor. hasSosHistoryAccess() is that
     * floor, same boundary this method already enforces for the
     * destructive routes; both AND with the permission tick, neither
     * replaces it.
     */
    // Moved to Common::canAccessSOS() (R-01) — SosReportController needs the
    // identical rule now; delegates so both can't drift apart.
    private function hasSosHistoryAccess(): bool
    {
        return Common::canAccessSOS(optional($this->resort)->GetEmployee);
    }

    /**
     * SO-02 correction: destroy()/updateStatus()/updateMassInstruction() were
     * gated with hasSosHistoryAccess() (Security Manager OR HR/GM via
     * Common::hasFullDataAccess()) — but per the decided role rules, HR/GM
     * may only view the live dashboard + history; deciding drill-vs-real,
     * deleting an SOS record, or broadcasting a mass instruction to every
     * employee is Security-Manager-only, live-event territory (same as the
     * mobile app's 'sos.manager' middleware group). Reuses the exact same
     * recognition mechanism as EnsureSOSSecurityManagerAccess (mobile) so
     * web and app can't disagree on who counts as the Security Manager.
     */
    private function isSosManager(): bool
    {
        // SOS rules 1-2 (audit C2): named approvers / HR head / master admin — one rule shared with the app.
        return Common::isSosApprover($this->resort);
    }

    private function requireSosManagerAccess()
    {
        if (!$this->isSosManager()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        return null;
    }
    public function index(Request $request)
    {
        // This page + its DataTables ajax had no permission check at all —
        // the sidebar hid the link, but any resort-admin could open the URL
        // and read the full SOS history.
        if(Common::checkRouteWisePermission('sos.dashboard.index',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized action.');
        }
        if (!$this->hasSosHistoryAccess()) {
            return abort(403, 'Unauthorized action.');
        }

        $page_title="Dashboard";

        $query = SOSHistoryModel::with(['getSos','employee','employee.resortAdmin'])->where('resort_id',$this->resort->resort_id);
        
        if ($request->searchTerm) {
            $searchTerm = $request->searchTerm;

            $query->where(function ($q) use ($searchTerm) {
                $q->Where('location', 'LIKE', "%{$searchTerm}%")
                ->orWhereHas('getSos', function ($sosQuery) use ($searchTerm) {
                    $sosQuery->where('name', 'LIKE', "%{$searchTerm}%");
                })
                ->orWhereHas('employee.resortAdmin', function ($nestedQuery) use ($searchTerm) {
                    $nestedQuery->where(function ($qq) use ($searchTerm) {
                        $qq->where('first_name', 'LIKE', "%{$searchTerm}%")
                            ->orWhere('last_name', 'LIKE', "%{$searchTerm}%")
                            ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", ["%{$searchTerm}%"]);
                    });
                });
            });
        }
    
        if ($request->status) {
            $query->where('status', $request->status);
        }

        if ($request->date) {
            $query->where('date', $request->date);
        }

        // Show archived or active data
        if ($request->has('show_archived') && $request->show_archived == 'true') {
            $query->onlyTrashed(); // show only archived (soft deleted) records
        } else {
            $query->whereNull('deleted_at'); // default: active data
        }
        $query->orderBy('created_at', 'desc');
        $SOSHistory = $query->get();

        if($request->ajax())
        {
            $delete_class = '';
            if(Common::checkRouteWisePermission('sos.dashboard.index',config('settings.resort_permissions.delete')) == false){
                $delete_class = 'd-none';
            }
            return datatables()->of($SOSHistory)
            ->addColumn('sos_type', function ($row) {
                return e(optional($row->getSos)->name ?? '(deleted type)'); // audit H10
            })
            ->addColumn('date', function ($row) {
                return date('d M Y',strtotime($row->date));
            })
            ->addColumn('time', function ($row) {
                return date('h:i A',strtotime($row->time));
            })
            ->addColumn('initiated_by', function ($row) {
                $employeesImage = '';
                    $empDetails = Employee::find($row->emp_initiated_by);
                    if ($empDetails) {
                        $image = Common::getResortUserPicture($empDetails->Admin_Parent_id ?? null);
                        if ($image) {
                            $employeesImage .= '
                                <div class="tableUser-block">
                                    <div class="img-circle">
                                        <img src="' . $image . '" alt="' . e($row->emp_initiated_by) . '">
                                    </div>
                                    <span class="userApplicants-btn">'. e(optional(optional($row->employee)->resortAdmin)->first_name) .' '.  e(optional(optional($row->employee)->resortAdmin)->last_name) .'</span>
                                </div>';
                        }
                    }
                return '<div class="user-ovImg">' . $employeesImage . '</div>';
            })
            ->addColumn('status', function ($row) {
                // sos_history.status drifted across migrations (Drill-active
                // renamed Drill-Active; Real-Active/In-Progress/Drill-Rejected/
                // Drill-Completed added later) and this switch was never
                // updated past the earliest version of that list — every
                // status added since fell through to "Pending", which is
                // wrong for an already-resolved or already-dispatched incident.
                switch($row->status) {
                    case 'Completed':
                    case 'Drill-Completed':
                        return '<span class="badge badge-themeSuccess">'.$row->status.'</span>';
                    case 'Active':
                    case 'Drill-Active':
                    case 'Real-Active':
                    case 'In-Progress':
                        return '<span class="badge badge-infoBorder">'.$row->status.'</span>';
                    case 'Rejected':
                    case 'Drill-Rejected':
                        return '<span class="badge badge-themeDangerNew">'.$row->status.'</span>';
                    default:
                        return '<span class="badge badge-themeDanger">Pending</span>';
                }
            })
            ->addColumn('Action', function ($row) use ($delete_class) {
                $id = base64_encode($row->id);
                $delete_url = route('sos.emergency.destroy', $row->id);
                            return '
                            <div  class="d-flex align-items-center">
                                <a href="' . route('sos.emergency.view', e($id)) . '" title="View SOS Detail" class="btn-tableIcon  btnIcon-skyblue me-1">
                                    <i class="fa-regular fa-eye"></i>
                                </a>

                                <a href="' . route('sos.viewTeamActivityDetails', e($id)) . '" title="View Team Activity Details" class="btn-tableIcon  btnIcon-skyblue me-1">
                                    <i class="fa fa-users"></i>
                                </a>
                                
                                <a href="' . route('sos.viewEmployeeSafetyDetails', e($id)) . '" title="View Employee Safey Status" class="btn-tableIcon  btnIcon-skyblue me-1">
                                    <i class="fa-regular fa-user"></i>
                                </a>

                                <a href="' . route('sos.showMap', e($id)) . '" title="View Employees Live Location" class="btn-tableIcon  btnIcon-skyblue me-1">
                                    <i class="fas fa-location"></i>
                                </a>

                                <a data-toggle="tooltip" data-title="Archive" class="btn-tableIcon btnIcon-skyblue action-delete mx-1 '.$delete_class.'" href="JavaScript:void(0);" data-url="'.$delete_url.'"><i class="fa-solid fa-box-archive"></i></a>
                            </div>';
            })
            ->rawColumns(['sos_type','date','time','initiated_by','status','Action'])
            ->make(true);
        }

        // Was missing resort_id — a Pending SOS in ANY resort made this true
        // for every resort's dashboard, a live cross-tenant leak.
        // Audit L3: the drill/real modal acts on this exact alert, not "whichever Pending is newest" at click time.
        $pendingSosId = SOSHistoryModel::where('status', 'Pending')->where('resort_id', $this->resort->resort_id)->latest('id')->value('id');
        $hasPendingSOS = (bool) $pendingSosId;

        // Rendered server-side from the same status list used everywhere
        // else so the filter dropdown can't drift out of sync with the real
        // enum again — it previously offered a fictional "Drilled" value
        // that matched zero rows and was missing 5 of the 9 real statuses.
        $sosStatusList = array_merge(['Pending'], Common::sosOpenStatuses(), Common::sosClosedStatuses());

        return view('resorts.SOS.dashboard.index', compact('page_title', 'SOSHistory','hasPendingSOS','pendingSosId','sosStatusList'));
        
    }

    public function destroy($id)
    {
      if ($guard = $this->requireSosManagerAccess()) return $guard;
      try {
          $data = SOSHistoryModel::where('resort_id', $this->resort->resort_id)->whereId($id)->first();
          if(!$data){
            $data = SOSHistoryModel::withTrashed()->where('resort_id', $this->resort->resort_id)->whereId($id)->first();

          }
          if(!$data){
            return response()->json(['success' => false, 'msg' => 'SOS record not found.'], 404);
          }
          // SOS rule 7 (audit H9): only a closed SOS can be archived; archived rows are kept (soft delete).
          if (!in_array($data->status, Common::sosClosedStatuses(), true)) {
            return response()->json(['success' => false, 'msg' => 'Only a closed SOS can be archived. Close or reject it first.'], 422);
          }
          if ($data->trashed()) {
            return response()->json(['success' => false, 'msg' => 'This SOS is already archived.'], 422);
          }
          // Soft delete the emergency (sos), recording who archived it (audit M9)
          $data->archived_by = optional($this->resort->GetEmployee)->id;
          $data->save();
          $data->delete();
          $response['success'] = true;
          $response['msg'] = __('messages.archiveSuccess', ['name' => 'SOS']);
      } catch (\Exception $e) {
          \Log::emergency("File: " . $e->getFile());
          \Log::emergency("Line: " . $e->getLine());
          \Log::emergency("Message: " . $e->getMessage());
          $response['success'] = false;
          $response['msg'] = $e->getMessage();
      }
      return response()->json($response);
    }

    public function updateStatus(Request $request)
    {
        if ($guard = $this->requireSosManagerAccess()) return $guard;
        $request->validate([
            'type' => 'required|in:Drilled,Real',
            'sos_id' => 'required|integer', // audit L3: the alert the modal was opened for
        ]);

        try {
            $sos = SOSHistoryModel::where('status', 'Pending')
            ->where('resort_id', $this->resort->resort_id)
            ->where('id', $request->sos_id)
            ->first();

            if (!$sos) {
                return response()->json([
                    'success' => false,
                    'message' => 'No pending SOS found.',
                ]);
            }
            // SOS rule 2, as in the app: the HR head may act once the alert has escalated; named approvers any time.
            if (!Common::isSosApprover($this->resort, false) && !$sos->escalated_at) {
                return response()->json(['success' => false, 'message' => 'This alert is still with the SOS approvers. You can act on it once it has been escalated to you.'], 403);
            }

            $status = $request->type === 'Drilled' ? 'Drill-Active' : 'Real-Active';
            $sos->status = $status;
            $sos->is_drill = $status === 'Drill-Active'; // audit H4: the drill mark is kept to the end
            $sos->save();

            if ($status === 'Real-Active') {
                try {
                    $recipientIds = array_merge(
                        Common::getResortSecurityEmployeeIds($this->resort->resort_id),
                        Common::getResortGmEmployeeIds($this->resort->resort_id)
                    );
                    Common::notifyEmployees(
                        $this->resort->resort_id,
                        $recipientIds,
                        'SOS Alert Escalated',
                        'An SOS alert has been escalated to Real-Active status and requires immediate attention.',
                        'SOS',
                        $sos->id
                    );
                } catch (\Exception $e) {
                    \Log::warning('SOS escalation notification failed: ' . $e->getMessage());
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'SOS status updated to '. $request->type,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update status: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function view($id)
    {
        if(Common::checkRouteWisePermission('sos.dashboard.index',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized action.');
        }
        if (!$this->hasSosHistoryAccess()) {
            return abort(403, 'Unauthorized action.');
        }

        $page_title ='SOS Detail';
        $id = base64_decode($id);
        $resort_id = $this->resort->resort_id;

        $getSOSDetails = SOSHistoryModel::with(['getSos','employee','employee.resortAdmin'])->where('id',$id)->where('resort_id',$resort_id)->first();
        if(!$getSOSDetails){
            abort(404, 'SOS record not found.');
        }

        return view('resorts.SOS.dashboard.view-sos-detail',compact('page_title','getSOSDetails'));
    }

    public function viewTeamActivityDetails(Request $request,$id)
    {
        if(Common::checkRouteWisePermission('sos.dashboard.index',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized action.');
        }
        if (!$this->hasSosHistoryAccess()) {
            return abort(403, 'Unauthorized action.');
        }
        $page_title ='Team Activity';
        $id = base64_decode($id);
        $resort_id = $this->resort->resort_id;

        $sosDetails = SOSHistoryModel::with(['getSos','employee','employee.resortAdmin'])->where('id',$id)->where('resort_id',$resort_id)->first();
        if(!$sosDetails){
            abort(404, 'SOS record not found.');
        }

        $teamMembersQuery = SosTeamMemberActivity::with(['team', 'resortAdmin', 'resortAdmin.GetEmployee', 'memberRole'])
        ->where('sos_history_id', $id);
        $teamMembers = $teamMembersQuery->paginate(10);
        // $teamMembers = $teamMembersQuery->get();

        $onlyAckSosCount = SosTeamMemberActivity::where('status','Acknowledged')->where('sos_history_id', $id)->count();
        $pendingSosCount = SosTeamMemberActivity::where('status','Unacknowledged')->where('sos_history_id', $id)->count();
        $totalMemebersCount = SosTeamMemberActivity::where('sos_history_id', $id)->count();

        $getAllTeams = ChildSosHistory::with('team')->where('sos_history_id', $id)->get();

        return view('resorts.SOS.dashboard.view-team-activity-detail',compact('page_title','sosDetails','teamMembers','totalMemebersCount','onlyAckSosCount','pendingSosCount','id','getAllTeams'));
        
    }

    public function filterTeamActivityDetails(Request $request, $id)
    {
        if(Common::checkRouteWisePermission('sos.dashboard.index',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized action.');
        }
        if (!$this->hasSosHistoryAccess()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        $sosExists = SOSHistoryModel::where('id', $id)->where('resort_id', $this->resort->resort_id)->exists();
        if (!$sosExists) {
            return response()->json(['success' => false, 'message' => 'SOS record not found.'], 404);
        }

        $teamId = $request->teamId;
        $showUnack = $request->show_status;

        $teamMembersQuery = SosTeamMemberActivity::with([
            'team', 
            'resortAdmin', 
            'resortAdmin.GetEmployee', 
            'memberRole'
        ])->where('sos_history_id', $id);

        if (!empty($teamId)) {
            $teamMembersQuery->where('team_id', $teamId);
        }

        if ($showUnack == "true") {
            $teamMembersQuery->where('status', 'Unacknowledged');
        }

        $teamMembers = $teamMembersQuery->paginate(10);

        $html= view( 'resorts.renderfiles.SosTeamMembersActivityList',compact( 'teamMembers'))->render();
        $pagination =  $teamMembers->links()->render();

        return response()->json(['success' => true, 'html' => $html, 'pagination'=>$pagination]);
    }

    public function viewEmployeeSafetyDetails(Request $request,$id)
    {
        if(Common::checkRouteWisePermission('sos.dashboard.index',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized action.');
        }
        // SOS rule 8 (audit M8): each employee's position/answer only for approvers, Security staff, the HR head and the GM.
        if (!$this->hasSosHistoryAccess() || !Common::canSeeSosPositions($this->resort)) {
            return abort(403, 'Unauthorized action.');
        }
        $page_title ='Employee Safety Status';
        $id = base64_decode($id);
        $resort_id = $this->resort->resort_id;

        $sosDetails = SOSHistoryModel::with(['getSos'])->where('id',$id)->where('resort_id',$resort_id)->first();
        if(!$sosDetails){
            abort(404, 'SOS record not found.');
        }

        $employeeListQuery = SosHistoryEmployeeStatus::with(['employee', 'employee.resortAdmin', 'employee.department', 'employee.position'])
        ->where('sos_history_id', $id);
        $employeesStatusList = $employeeListQuery->paginate(10);

        $onlySafeEmpCount = SosHistoryEmployeeStatus::where('status','Safe')->where('sos_history_id', $id)->count();
        // Was misleadingly named "onlyUnsafeEmpCount" but queried
        // status='Unknown' — the Blade label was correctly "Unknown
        // Status" so this was never user-facing wrong, just a wrong
        // variable name. Real "Unsafe" count never existed anywhere on
        // this screen — the single most operationally important number
        // (who explicitly reported being unsafe) was invisible, folded
        // into "everyone who isn't Safe."
        $onlyUnknownEmpCount = SosHistoryEmployeeStatus::where('status','Unknown')->where('sos_history_id', $id)->count();
        $onlyUnsafeEmpCount = SosHistoryEmployeeStatus::where('status','Unsafe')->where('sos_history_id', $id)->count();
        $totalEmployeesCount = SosHistoryEmployeeStatus::where('sos_history_id', $id)->count();

        $getAllDepartments = ResortDepartment::where('resort_id',  $resort_id)->get();

        return view('resorts.SOS.dashboard.ViewEmployeeSafetyStatus',compact('page_title','sosDetails','employeesStatusList','totalEmployeesCount','onlySafeEmpCount','onlyUnknownEmpCount','onlyUnsafeEmpCount','id','getAllDepartments'));
        
    }

    public function filterEmployeeSafetyDetails(Request $request, $id)
    {
        if(Common::checkRouteWisePermission('sos.dashboard.index',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized action.');
        }
        if (!$this->hasSosHistoryAccess() || !Common::canSeeSosPositions($this->resort)) { // audit M8
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        $sosExists = SOSHistoryModel::where('id', $id)->where('resort_id', $this->resort->resort_id)->exists();
        if (!$sosExists) {
            return response()->json(['success' => false, 'message' => 'SOS record not found.'], 404);
        }

        $departmentId = $request->departmentId;
        $showUnsafe = $request->show_status;

        $employeeListQuery = SosHistoryEmployeeStatus::with(['employee', 'employee.resortAdmin', 'employee.department','employee.position'])
        ->where('sos_history_id', $id);

        if (!empty($departmentId)) {
            $employeeListQuery->whereHas('employee', function ($query) use ($departmentId) {
                $query->where('Dept_id', $departmentId);
            });
        }

        if ($showUnsafe == "true") {
            $employeeListQuery->where('status', 'Unknown');
        }

        $employeesStatusList = $employeeListQuery->paginate(10);

        $html= view( 'resorts.renderfiles.SosEmployeesStatusList',compact( 'employeesStatusList'))->render();

        return response()->json(['success' => true, 'html' => $html]);
    }

    public function updateMassInstruction(Request $request)
    {
        if ($guard = $this->requireSosManagerAccess()) return $guard;
        $request->validate([
            'sos_history_id' => ['required', Rule::exists('sos_history', 'id')->where('resort_id', $this->resort->resort_id)],
            'mass_instruction' => 'required|string|max:255',
        ]);
        // SOS rule 7 (audit M7): only for a live, approved SOS.
        if (!Common::isSosLive(SOSHistoryModel::where('resort_id', $this->resort->resort_id)->find($request->sos_history_id))) {
            return response()->json(['success' => false, 'message' => 'A mass instruction can be sent only while the SOS is live.'], 422);
        }

        // Was overwriting sos_history.mass_instructions (a single string
        // column) — every send wiped out the previous message with no way
        // to see what was sent before. Insert a new history row instead;
        // the old column is left alone (untouched) rather than migrated,
        // per the decision to stop writing to it going forward.
        \App\Models\SosMassInstruction::create([
            'resort_id' => $this->resort->resort_id,
            'sos_history_id' => $request->sos_history_id,
            'message' => $request->mass_instruction,
            'created_by' => $this->resort->id,
        ]);

        $allEmpDeviceId                         =   Employee::where('resort_id',$this->resort->resort_id)
                                                        ->where('status', 'Active')
                                                        ->where('device_token', '!=', null)
                                                        ->where('device_token', '!=', '')
                                                        ->pluck('device_token');
        $title                                  =   "SOS Mass Instruction";
        $moduleName                             =   'SOS';
        $allEmpPushNotification             =   Common::sendPushNotificationForMobile($allEmpDeviceId->toArray(), $title, $request->mass_instruction, $moduleName, NULL, NULL,NULL,'mass');

        return response()->json(['success' => true, 'message' => 'Mass instruction sent to ' . $allEmpDeviceId->count() . ' phones.', 'recipients' => $allEmpDeviceId->count()]);
    }

    /**
     * History panel for ViewEmployeeSafetyStatus.blade.php, newest first —
     * the corresponding mobile GET is sos/mass-instructions/{sos_id} in
     * API\SOSController.
     */
    public function massInstructionHistory($id)
    {
        if(Common::checkRouteWisePermission('sos.dashboard.index',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized action.');
        }
        if (!$this->hasSosHistoryAccess()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        // Raw numeric id, not base64 — matches the sibling AJAX filter
        // methods (filterEmployeeSafetyDetails/filterTeamActivityDetails)
        // this is called alongside, both of which take $id as-is.
        $sosExists = SOSHistoryModel::where('id', $id)->where('resort_id', $this->resort->resort_id)->exists();
        if (!$sosExists) {
            return response()->json(['success' => false, 'message' => 'SOS record not found.'], 404);
        }

        $history = \App\Models\SosMassInstruction::with('sender')
            ->where('sos_history_id', $id)
            ->orderByDesc('created_at')
            ->get();

        $html = view('resorts.renderfiles.SosMassInstructionHistory', compact('history'))->render();

        return response()->json(['success' => true, 'html' => $html]);
    }

    public function showMap($id)
    {
        if(Common::checkRouteWisePermission('sos.dashboard.index',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized action.');
        }
        // SOS rule 8 (audit M8): live positions only for approvers, Security staff, the HR head and the GM.
        if (!$this->hasSosHistoryAccess() || !Common::canSeeSosPositions($this->resort)) {
            return abort(403, 'Unauthorized action.');
        }
        $id = base64_decode($id);

        //get lat lng of sos event
        $geoLocation = SOSHistoryModel::where('id',$id)->where('resort_id', $this->resort->resort_id)->first();
        if(!$geoLocation){
            abort(404, 'SOS record not found.');
        }

        $employeesStatusList = SosHistoryEmployeeStatus::with(['employee', 'employee.resortAdmin', 'employee.department', 'employee.position'])->where('sos_history_id', $id)
        // ->whereHas('sosHistory', function ($query) {
        //     $query->where('status', 'active');
        // })
        ->get();
        $getAllTeams = ChildSosHistory::with('team')->where('sos_history_id', $id)->get();
        $Roles = SOSRolesAndPermission::where("resort_id",$this->resort->resort_id)->get();

        //get lat lng of resort
        // $geoLocation = ResortGeoLocation::where('resort_id', $this->resort->resort_id)->first();


        // Audit L1: no coordinates on the SOS -> the organization's own location, never a fixed point in India.
        $orgLocation = ResortGeoLocation::where('resort_id', $this->resort->resort_id)->first();
        // Last resort (nothing recorded anywhere): Malé, so the map still opens over the Maldives.
        $lat = (float) ($geoLocation->latitude ?: (optional($orgLocation)->latitude ?: 4.1755));
        $lng = (float) ($geoLocation->longitude ?: (optional($orgLocation)->longitude ?: 73.5093));
        $page_title = 'Live Location';
        return view('resorts.SOS.dashboard.employeeLiveLocation', compact('page_title','employeesStatusList','getAllTeams','Roles','id','lat', 'lng'));
    }

    public function filterMapEmployeeList(Request $request, $id)
    {
        if(Common::checkRouteWisePermission('sos.dashboard.index',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized action.');
        }
        if (!$this->hasSosHistoryAccess() || !Common::canSeeSosPositions($this->resort)) { // audit M8
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        $sosExists = SOSHistoryModel::where('id', $id)->where('resort_id', $this->resort->resort_id)->exists();
        if (!$sosExists) {
            return response()->json(['success' => false, 'message' => 'SOS record not found.'], 404);
        }

        $roleId = $request->roleId;
        $teamId = $request->teamId;
        $safetyStatus = $request->safety_status;

        $employeeListQuery = SosHistoryEmployeeStatus::with([
            'employee', 
            'employee.resortAdmin', 
            'employee.department',
            'employee.position'
        ])
        ->where('sos_history_id', $id);
        // ->whereHas('sosHistory', function ($query) {
        //     $query->where('status', 'active');
        // })
        // ->whereNotNull('latitude')
        // ->whereNotNull('longitude')
        
        if ($roleId) {
            /* $employeeListQuery->whereHas('employee', function ($query) use ($roleId) {
                $query->whereHas('resortAdmin.sosTeamMemberships', function ($q) use ($roleId) {
                    $q->where('sos_team_members.role_id', $roleId);
                });
            }); */
            $employeeListQuery->whereHas('employee', function ($query) use ($roleId) {
                $query->where('rank', $roleId);
            });
        }

        if ($teamId) {
            $employeeListQuery->whereHas('employee', function ($query) use ($teamId) {
                $query->whereHas('resortAdmin.sosTeamMemberships', function ($q) use ($teamId) {
                    $q->where('sos_team_members.team_id', $teamId);
                });
            });
        }

        if ($safetyStatus) {
            $employeeListQuery->where('status', $safetyStatus);
        }

        // \DB::enableQueryLog();
        // $employeesStatusList = $employeeListQuery->get();
        // dd(\DB::getQueryLog());

        $employeesStatusList = $employeeListQuery->get();
        $locations = $employeesStatusList->map(function ($status) {
            if (!is_numeric($status->latitude) || !is_numeric($status->longitude)) {
                return null;
            }
            $rankConfig = config('settings.Position_Rank');
            $availableRank = array_key_exists($status->employee->rank, $rankConfig) ? $rankConfig[$status->employee->rank] : '';

            return [
                'id' => $status->employee->id,
                'name' => $status->employee->resortAdmin->full_name ?? 'Unknown',
                'department' => $status->employee->department->short_name ?? 'Unknown',
                'lat' => floatval($status->latitude),
                'lng' => floatval($status->longitude),
                'status' => $status->status,
                'image' => Common::getResortUserPicture($status->employee->admin_parent_id ?? null),
                'role' => $availableRank,
                // Wanted on the info window so a manager can contact
                // someone directly during a live incident, not just see
                // their dot on the map.
                'phone' => optional($status->employee->resortAdmin)->personal_phone,
            ];
        })->filter()->values();;

        $html = view('resorts.renderfiles.EmployeeListLiveLocationView', compact('employeesStatusList'))->render();

        return response()->json([
            'success' => true, 
            'html' => $html,
            'locations' => $locations
        ]);
    }
        
}
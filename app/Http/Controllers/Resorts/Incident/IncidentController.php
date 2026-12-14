<?php

namespace App\Http\Controllers\Resorts\Incident;

use App\Http\Controllers\Controller;
use App\Events\ResortNotificationEvent;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Http\Request;
use App\Models\Employee;
use App\Models\Incidents;
use App\Models\ResortAdmin;
use App\Models\IncidentCategory;
use App\Models\IncidentMeeting;
use App\Models\IncidentCommittee;
use App\Models\IncidentSubCategory;
use App\Models\IncidentActionTaken;
use App\Models\IncidentOutcomeType;
use App\Models\IncidentFollowupActions;
use App\Models\IncidentConfiguration;
use App\Models\IncidentCommitteeMember;
use App\Models\IncidentResolutionTimeline;
use App\Models\IncidentsInvestigation;
use App\Models\IncidentsWitness;
use App\Models\IncidentsEmployeeStatements;
use Auth;
use DB;
use App\Helpers\Common;
use Carbon\Carbon;

class IncidentController extends Controller
{
    public $resort;
    public $reporting_to;
    protected $underEmp_id=[];
  
    public function __construct()
    {
        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;
        $this->reporting_to = isset($this->resort->GetEmployee) ? $this->resort->GetEmployee->id:0;
        $this->underEmp_id = Common::getSubordinates($this->reporting_to);
    }
    
    public function index()
    {
        // Page is open to every logged-in user; the list query itself is
        // narrowed by Common::scopeIncidentsForViewer() so non-HR/GM
        // HOD/EXCOM only see their own dept's reported incidents.
        $page_title ='Incident List';
        $resort_id = $this->resort->resort_id;
        $categories = IncidentCategory::where('resort_id',$resort_id)->get();
        return view('resorts.incident.incident.index',compact('page_title','categories'));
    }

    public function list(Request $request)
    {
        if ($request->ajax()) {
            $loggedInEmployee = $this->resort->getEmployee;
            $rank = config('settings.Position_Rank');
            $current_rank = $loggedInEmployee->rank ?? null;
            $available_rank = $rank[$current_rank] ?? '';
            // $isHR / $isGM kept — they drive the action-column buttons below.
            $isHR = ($available_rank === "HR");
            $isGM = ($available_rank === "GM");

            $timelineRecords = DB::table('incident_resolution_timeline')->select('priority', 'timeline')->get();

            $timelines = [];
            foreach ($timelineRecords as $record) {
                preg_match('/(\d+)/', $record->timeline, $matches);
                if (isset($matches[1])) {
                    $timelines[$record->priority] = (int)$matches[1];
                }
            }

            // Apply role-based visibility via the centralised helper. Same
            // rules used by the dashboards/drill-down so a non-HR/GM user
            // can never see incidents outside their committees + own dept.
            $query = Common::scopeIncidentsForViewer(Incidents::query())
                ->where('status', '!=', 'Resolved')
                ->with(['categoryName'])
                ->select('id', 'incident_id', 'incident_name', 'location', 'category', 'incident_date', 'incident_time', 'isWitness', 'involved_employees', 'status', 'priority','created_at');

            if ($request->searchTerm) {
                $searchTerm = $request->searchTerm;
                $query->where(function ($q) use ($searchTerm) {
                    $q->where('incident_name', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('incident_id', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('location', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('incident_date', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('incident_time', 'LIKE', "%{$searchTerm}%");
                });
            }

            if ($request->category) {
                $query->where('category', $request->category);
            }

            if ($request->date) {
                $query->where('incident_date', $request->date);
            }

            // The client's DataTable requests order by the hidden created_at
            // column (order:[[10,'desc']]) but that request never actually
            // reached the query — rows came back in whatever order the DB
            // happened to return them, unsorted. Most-recently-reported-first
            // as the query's own default fixes it regardless of what the
            // client sends.
            $incidents = $query->orderBy('created_at', 'desc')->get();

            $edit_class  = '';
            $delete_class  = '';
            if(Common::checkRouteWisePermission('incident.index',config('settings.resort_permissions.edit')) == false){
                $edit_class = 'd-none';
            }
            if(Common::checkRouteWisePermission('incident.index',config('settings.resort_permissions.delete')) == false){
                $delete_class = 'd-none';
            }

            return datatables()->of($incidents)
                ->addColumn('category', fn($row) => $row->categoryName->category_name ?? 'N/A')
                ->addColumn('date', fn($row) => date('d M Y', strtotime($row->incident_date)))
                ->addColumn('time', fn($row) => date('h:i A', strtotime($row->incident_time)))
                ->addColumn('involved_employees', function ($row) {
                    $employeesImages = '';
                    $involved_employees = explode(',', $row->involved_employees);
                    $count = count($involved_employees);
                    $displayLimit = 5;
                    foreach ($involved_employees as $index => $employee) {
                        $empDetails = Employee::where('resort_id', $this->resort->resort_id)->find($employee);
                        if ($empDetails) {
                            $image = Common::getResortUserPicture($empDetails->Admin_Parent_id ?? null);
                            if ($index < $displayLimit) {
                                $employeesImages .= '
                                    <div class="img-circle">
                                        <img src="' . $image . '" alt="' . e($employee) . '">
                                    </div>';
                            }
                        }
                    }
                    if ($count > $displayLimit) {
                        $employeesImages .= '<div class="num">+' . ($count - $displayLimit) . '</div>';
                    }
                    return '<div class="user-ovImg">' . $employeesImages . '</div>';
                })
                ->addColumn('action', function ($row) use ($isHR, $isGM , $edit_class,$delete_class) {
                    $actions = '';
                    if ($isGM) {
                        $actions .= '<button class="correct-btn '.$edit_class.'" data-id="' . $row->id . '"><i class="fa-solid fa-check"></i></button>';
                        $actions .= '<button class="btn-tableIcon eb-icon-critical reject-btn '.$edit_class.'" data-id="' . $row->id . '"><i class="fa-solid fa-xmark"></i></button>';
                    }
                    if ($isHR) {
                        $actions .= '<a href="' . route('incident.view', base64_encode($row->id)) . '" class="btn-tableIcon btnIcon-skyblue" title="View"><i class="fa-regular fa-eye"></i></a>';
                    }
                    $actions .= '<a href="' . route('incident.investigation', base64_encode($row->id)) . '" class="btn-tableIcon btnIcon-success '.$edit_class.'" title="Investigation"><i class="fa-solid fa-user-secret"></i></a>';
                    $actions .= '<a href="' . route('incident.meeting.create', base64_encode($row->id)) . '" class="btn-tableIcon btnIcon-yellow '.$edit_class.'" title="Meeting"><i class="fa-solid fa-calendar-plus"></i></a>';
                    if ($isHR) {
                        $actions .= '<a href="#" class="btn-tableIcon eb-icon-critical delete-row-btn ' . $delete_class . '" title="Delete" data-id="' . e(base64_encode($row->id)) . '"><i class="fa-regular fa-trash-can"></i></a>';
                    }
                    return $actions;
                })
                ->addColumn('danger_flag', function ($row) use ($timelines) {
                    $investigation = IncidentsInvestigation::where('incident_id',$row->id)->first();
                    // $expected = $investigation->expected_resolution_date ?? null;
                    $start = $investigation->start_date ?? null;

                    if ($row->priority && isset($timelines[$row->priority]) && $start) {
                        $actualDate = Carbon::parse($start);
                        $deadline = $actualDate->copy()->addWeekdays($timelines[$row->priority]);
                        if (now()->gt($deadline)) {
                            return true;
                        }
                    }

                    return false;
                })
                ->rawColumns(['action', 'involved_employees', 'danger_flag'])
                ->make(true);
        }
    }

    public function resolvedList(Request $request)
    {
        if ($request->ajax()) {
            $resort_id = auth()->user()->resort_id; // Adjust based on your authentication setup
            
            $timelineRecords = DB::table('incident_resolution_timeline')->select('priority', 'timeline')->get();

            $timelines = [];
            foreach ($timelineRecords as $record) {
                preg_match('/(\d+)/', $record->timeline, $matches);
                if (isset($matches[1])) {
                    $timelines[$record->priority] = (int)$matches[1];
                }
            }
            // Start Query
            // Scope by viewer (was previously unscoped — every user could
            // see every resolved incident in the resort regardless of dept).
            $query = Common::scopeIncidentsForViewer(Incidents::query())
                ->where('status', 'Resolved')
                ->with('categoryName')
                ->select('id', 'incident_id', 'incident_name', 'location', 'category', 'incident_date', 'incident_time', 'isWitness', 'involved_employees','status','created_at');
    
            // ✅ Apply Search BEFORE fetching data
            if ($request->searchTerm) {
                $searchTerm = $request->searchTerm;
                $query->where(function ($q) use ($searchTerm) {
                    $q->where('incident_name', 'LIKE', "%{$searchTerm}%")
                      ->orWhere('incident_id', 'LIKE', "%{$searchTerm}%")
                      ->orWhere('location', 'LIKE', "%{$searchTerm}%")
                      ->orWhere('incident_date', 'LIKE', "%{$searchTerm}%")
                      ->orWhere('incident_time', 'LIKE', "%{$searchTerm}%");
                });
            }

            if ($request->category) {
                $query->where('category', $request->category);
            }

            if ($request->date) {
                $query->where('incident_date', $request->date);
            }
    
            // ✅ Fetch data only after filtering
            // Same missing-order bug as list() above — most-recently-reported
            // first as the query's own default.
            $incidents = $query->orderBy('created_at', 'desc')->get();
               
            $delete_class  = '';
            if(Common::checkRouteWisePermission('incident.index',config('settings.resort_permissions.delete')) == false){
                $delete_class = 'd-none';
            }

            return datatables()->of($incidents)
                ->addColumn('category', function ($row) {
                    return $row->category ? $row->categoryName->category_name : 'N/A';
                })
                ->addColumn('date', function ($row) {
                    return date('d M Y', strtotime($row->incident_date));
                })
                ->addColumn('time', function ($row) {
                    return date('h:i A', strtotime($row->incident_time));
                })
                ->addColumn('involved_employees', function ($row) {
                    $employeesImages = '';
                    $involved_employees = explode(',', $row->involved_employees);
                    $count = count($involved_employees);
                    $displayLimit = 5;
    
                    foreach ($involved_employees as $index => $employee) {
                        $empDetails = Employee::where('resort_id', $this->resort->resort_id)->find($employee); // ✅ Use find() instead of findOrFail()
                        if ($empDetails) { // Ensure employee exists
                            $image = Common::getResortUserPicture($empDetails->Admin_Parent_id ?? null);
                            if ($index < $displayLimit) {
                                $employeesImages .= '
                                    <div class="img-circle">
                                        <img src="' . $image . '" alt="' . e($employee) . '">
                                    </div>
                                ';
                            }
                        }
                    }
    
                    if ($count > $displayLimit) {
                        $employeesImages .= '<div class="num">+' . ($count - $displayLimit) . '</div>';
                    }
    
                    return '<div class="user-ovImg">' . $employeesImages . '</div>';
                })
                ->addColumn('action', function ($row) use ($delete_class) {
                    return '<a href="' . route('incident.view', base64_encode($row->id)) . '" class="btn-tableIcon btnIcon-skyblue">
                                <i class="fa-regular fa-eye"></i>
                            </a>
                            <a href="#" class="btn-tableIcon eb-icon-critical delete-row-btn ' . $delete_class . '" data-cat-id="' . e($row->id) . '">
                                <i class="fa-regular fa-trash-can"></i>
                            </a>';
                })
                ->addColumn('danger_flag', function ($row) use ($timelines) {
                    $investigation = IncidentsInvestigation::where('incident_id',$row->id)->first();
                    // $expected = $investigation->expected_resolution_date ?? null;
                    $start = $investigation->start_date ?? null;

                    if ($row->priority && isset($timelines[$row->priority]) && $start) {
                        $actualDate = Carbon::parse($start);
                        $deadline = $actualDate->copy()->addWeekdays($timelines[$row->priority]);
                        if (now()->gt($deadline)) {
                            return true;
                        }
                    }

                    return false;
                })
                ->rawColumns(['action', 'involved_employees','danger_flag'])
                ->make(true);
        }
    }
    
    public function view($id)
    {
        if(Common::checkRouteWisePermission('incident.index',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized access');
        }
        $page_title ='Incident Detail';
        $id = base64_decode($id);
        $resort_id = $this->resort->resort_id;
        // Re-apply the same role-based scope used by the listing endpoint —
        // a non-HR user must not be able to load an out-of-scope incident
        // by guessing/typing the URL.
        $incident = Common::scopeIncidentsForViewer(Incidents::query())
            ->with(['reporter.resortAdmin','reporter.position','witness.employee.resortAdmin'])
            ->where('id', $id)
            ->first();
        if (!$incident) {
            abort(404, 'Incident not found or not accessible.');
        }
        $incident_committee = IncidentCommittee::where('resort_id',$resort_id)->get();
        $status = IncidentConfiguration::where('resort_id', $resort_id)
        ->where('setting_key', 'status')
        ->first(); 
        $statuses =  explode(",",$status->setting_value);
  
        return view('resorts.incident.incident.view',compact('page_title','incident','incident_committee','statuses'));
    }

    public function assign(Request $request)
    {
        // Audit run-3 §5: assigning an incident / sending it to the GM is HR's step.
        if (!(\App\Helpers\Common::isIncidentHR())) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        // dd($request->all());
        $request->validate([
            'incident_id' => [
                'required',
                Rule::exists('incidents', 'id')->where('resort_id', $this->resort->resort_id),
            ],
            'priority' => 'nullable|in:Low,Medium,High',
            'assigned_commiteee' => 'nullable|array',
            'assigned_commiteee.*' => [
                Rule::exists('incident_committee', 'id')->where('resort_id', $this->resort->resort_id),
            ],
            'comments' => 'nullable|string|max:1000',
            'status' => 'required',
        ]);

        // Find the Incident Report (resort_id already proven by the
        // validator above, but scope the fetch too — defense in depth)
        $incident = Incidents::where('resort_id', $this->resort->resort_id)->findOrFail($request->incident_id);

        // Update the Incident Report
        $incident->update([
            'priority' => $request->priority,
            'assigned_to' => json_encode($request->assigned_commiteee), // Store as JSON for multiple assignments
            'comments' => $request->comments,
            'status' => $request->status
        ]);

        // Send Notifications to Assigned Committee Members. Dedupe by
        // member_id — a person sitting on multiple assigned committees
        // would otherwise get one notification per committee.
        if (!empty($request->assigned_commiteee)) {
            $committeeMembers = IncidentCommitteeMember::whereIn('commitee_id', $request->assigned_commiteee)
                ->get()
                ->unique('member_id')
                ->values();

            foreach ($committeeMembers as $member) {
                $msg = 'HR has assigned a '.$incident->incident_name.' incident to your committee.';
                $title = 'Assign Incident';
                $ModuleName = "Incident";


                event(new ResortNotificationEvent(Common::nofitication(
                    $this->resort->resort_id,
                    10,
                    $title,
                    $msg,
                    0,
                    $member->member_id,
                    $ModuleName
                )));

                $this->notifyByEmail(
                    $member->member_id,
                    'New incident assigned: ' . $incident->incident_name,
                    $msg,
                    [
                        'Incident' => $incident->incident_name,
                        'Priority' => $incident->priority,
                        'Status'   => $incident->status,
                    ],
                    route('incident.investigation', base64_encode($incident->id)),
                    'Open Investigation'
                );
            }
        }

        return response()->json([
            'message' => 'Incident assigned to committee successfully!',
            'incident' => $incident,
            'redirect_url' => route('incident.index'),
        ], 200);
    }

    public function investigation($id)
    {
         if(Common::checkRouteWisePermission('incident.index',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized access');
        }
        $page_title ='Incident Investigation';
        $resort_id = $this->resort->resort_id;
        $id = base64_decode($id);
        $loggedInEmployee = $this->resort->getEmployee;
        $loggedInUserId = $loggedInEmployee->id;
        $rank = config('settings.Position_Rank');
        $current_rank = $loggedInEmployee->rank ?? null;
        $available_rank = $rank[$current_rank] ?? '';
        $isHR = ($available_rank === "HR");
        // The investigation page exposes the full case file (statements,
        // findings, follow-ups). Apply a STRICTER gate than the listing —
        // only HR / HR-equivalent, GM, and committee members assigned to
        // THIS incident may open it. A reporter from the same dept can see
        // the incident on the list/view page but not the investigation.
        $incident = Incidents::with(['reporter.resortAdmin','reporter.position','witness.employee'])
            ->where('resort_id', $resort_id)
            ->where('id', $id)
            ->first();
        if (!$incident) {
            abort(404, 'Incident not found.');
        }
        if (!Common::canViewIncidentInvestigation($incident)) {
            abort(403, 'Only HR and committee members assigned to this incident can view the investigation.');
        }
        $investigations = IncidentsInvestigation::with(['addedBy.employee.resortAdmin','followupAction'])->where('incident_id',$id)->orderBy('created_at','desc')->get();
        // dd($investigations);
        $incident_committee = IncidentCommittee::where('resort_id',$resort_id)->get();
        $incident_witness_statements = IncidentsWitness::with('employee.resortAdmin')->where('incident_id',$id)->get();
        // dd($incident_witness_statements);
        $incident_employee_statements = IncidentsEmployeeStatements::with('employee.resortAdmin')->where('incident_id',$id)->get();
        
        // dd($incident_employee_statements);
        $followup_actions = IncidentFollowupActions::where('resort_id',$resort_id)->get(); 
        $action_takens = IncidentActionTaken::where('resort_id',$resort_id)->get(); 
        $outcome_types = IncidentOutcomeType::where('resort_id',$resort_id)->get(); 
        $status = IncidentConfiguration::where('resort_id', $resort_id)
        ->where('setting_key', 'status')
        ->first(); 
        $statuses =  explode(",",$status->setting_value);
        $severity_levels = IncidentConfiguration::where('resort_id', $resort_id)
        ->where('setting_key', 'severity_levels')
        ->first(); 
        $severities =  explode(",",$severity_levels->setting_value);
  
        return view('resorts.incident.incident.investigation',compact('page_title','incident','incident_committee','statuses','severities','followup_actions','action_takens','outcome_types','investigations','incident_witness_statements','incident_employee_statements','isHR'));
    }

    public function storeInvestigation(Request $request)
    {
        // Helper function to convert dd/mm/yyyy to yyyy-mm-dd
        $convertToYmd = function ($dateStr) {
            if (!$dateStr) return null;
            try {
                return Carbon::createFromFormat('d/m/Y', $dateStr)->format('Y-m-d');
            } catch (\Exception $e) {
                return $dateStr; // or log the error if needed
            }
        };

        $loggedInEmployee = $this->resort->getEmployee;
        if (!$loggedInEmployee) {
            abort(403, "Access Denied");
        }

        $rank = config('settings.Position_Rank');
        $current_rank = $this->resort->getEmployee->rank ?? null;
        $available_rank = $rank[$current_rank] ?? '';
        $isHOD = ($available_rank === "HOD");
        $isHR = ($available_rank === "HR");
        $isGM = ($available_rank === "GM");

        $request->validate([
            'priority' => 'nullable|string',
            'severity' => 'nullable|string',
            'police' => 'nullable|string',
            'police_date' => 'nullable',
            'police_time' => 'nullable',
            'mdf' => 'nullable|string',
            'mndf_date' => 'nullable',
            'mndf_time' => 'nullable',
            'firerescue' => 'nullable|string',
            'fire_date' => 'nullable',
            'fire_time' => 'nullable',
            'start_date' => 'nullable',
            'expResoDate' => 'nullable',
            'investFind' => 'nullable|string',
            'followUpActions' => 'nullable|integer',
            'resolutionNotes' => 'nullable|string',
            'outcomeType' => 'nullable|integer',
            'pre_mea' => 'nullable|string',
            'action_taken' => 'nullable|integer',
            'status' => 'nullable|string',
        ]);

        // IN-02: was loaded with a bare resort_id filter and no viewer gate
        // at all — any resort-portal user could POST findings on any
        // incident id in the resort. Gate through the same per-record check
        // the investigation PAGE uses (canViewIncidentInvestigation), so
        // "can I view the case file" and "can I write to it" never diverge:
        // HR / HR-equivalent / GM / the reporter's own dept HOD-EXCOM /
        // committee members assigned to THIS incident.
        $incident_details = Incidents::where('resort_id', $this->resort->resort_id)->find($request->incident_id);
        if (!$incident_details) {
            abort(404, 'Incident not found.');
        }
        if (!Common::canViewIncidentInvestigation($incident_details)) {
            abort(403, 'Only HR and committee members assigned to this incident can submit an investigation.');
        }

        // Priority/Severity are only editable on the FIRST investigation
        // submission — an existing IncidentsInvestigation row means they've
        // already been classified, so keep whatever was saved then and
        // ignore any value posted now (the select is disabled client-side
        // for this same reason, but that alone doesn't stop a bypassed
        // request from reaching here).
        $alreadyClassified = IncidentsInvestigation::where('incident_id', $incident_details->id)->exists();
        if (!$alreadyClassified) {
            $incident_details->priority = $request->priority;
            $incident_details->severity = $request->severity;
        }

        // IN-02: this wrote $request->status onto the SAME status column
        // approveOrReject() (GM/GM-delegate only) uses for the final
        // Approved/Rejected decision — any committee member submitting an
        // investigation entry could set status to Approved/Resolved
        // directly, skipping GM approval entirely. Those values (and the
        // `approval` flag, which the "forward to approvers" checkbox posts
        // to the separate approve() endpoint — see investigation.blade.php)
        // are reserved for that approval flow; block/drop them here
        // regardless of what the caller is.
        if (in_array(strtolower((string) $request->status), ['approved', 'rejected', 'resolved'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'This status can only be set via the GM approval decision.',
            ], 403);
        }
        $incident_details->status = $request->status;
        $incident_details->outcome_type =  $request->outcomeType;
        $incident_details->preventive_measures =  $request->pre_mea;
        $incident_details->action_taken =  $request->action_taken;
        $incident_details->save();

        $incident = new IncidentsInvestigation();

        if ($request->police_date && $request->police_time) {
            $incident->police_notified = $request->police;
            $incident->police_date = $convertToYmd($request->police_date);
            $incident->police_time = $request->police_time;
        }
        
        if ($request->mndf_date && $request->mndf_time) {
            $incident->mdf_notified = $request->mdf;
            $incident->mndf_date = $convertToYmd($request->mndf_date);
            $incident->mndf_time = $request->mndf_time;
        }
        
        if ($request->fire_date && $request->fire_time) {
            $incident->fire_rescue_notified = $request->firerescue;
            $incident->fire_rescue_date = $convertToYmd($request->fire_date);
            $incident->fire_rescue_time = $request->fire_time;
        }
        if ($request->Ministry_notified_date && $request->Ministry_notified_date) 
        {
         
            $incident->Ministry_notified_date =  $convertToYmd($request->Ministry_notified_date);
            $incident->Ministry_time = $request->Ministry_time;
            $incident->Ministry_notified = $request->Ministry_notified;
        }

        if (!$isHR && !$isGM) {
            // GM is allowed past canViewIncidentInvestigation() above (view
            // all) but isn't necessarily a committee member — don't require
            // committee assignment to also write findings.
            $employeeId = $loggedInEmployee->id;

            // IN-02: was matching ANY committee the caller sits on, not
            // necessarily one this incident was actually assigned to
            // (assign() stores the assigned committee ids on
            // incidents.assigned_to) — a member of committee A could post
            // findings against an incident only ever assigned to committee B.
            $assignedCommitteeIds = Common::incidentAssignedCommitteeIds($incident_details);
            $committeeMember = empty($assignedCommitteeIds)
                ? null
                : IncidentCommitteeMember::where('member_id', $employeeId)
                    ->whereIn('commitee_id', $assignedCommitteeIds)
                    ->first();

            if ($committeeMember) {
                $incident->committee_id = $committeeMember->commitee_id;
                $incident->added_by_member_id = $committeeMember->id; // <-- Correct value here
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'You are not on a committee assigned to this incident.'
                ], 403);
            }
        }
        
        $incident->incident_id =$request->incident_id;
        $incident->start_date = $convertToYmd($request->start_date);
        $incident->expected_resolution_date = $convertToYmd($request->expResoDate);
        $incident->investigation_findings = $request->investFind;
        $incident->folloup_action = $request->followUpActions;
        $incident->resolution_notes = $request->resolutionNotes;
    
        $incident->save();

       
        

        return response()->json([
            'success' => true,
            'message' => 'Investigation data saved successfully.'
        ]);
    }
    
    public function requestEmployeeStatements(Request $request)
    {
        $request->validate([
            'incident_id' => [
                'required',
                Rule::exists('incidents', 'id')->where('resort_id', $this->resort->resort_id),
            ],
        ]);

        // IN-03: was resort-scoped only, no visibility/role check — any
        // resort-portal user could trigger a statement request on any
        // incident id in the resort. Gate it the same way the investigation
        // page (where this action is launched from) is gated.
        $incident = Incidents::with(['witness.employee', 'witness.employee.resortAdmin'])
            ->where('resort_id', $this->resort->resort_id)
            ->find($request->incident_id);
        if (!$incident) {
            abort(404, 'Incident not found.');
        }
        if (!Common::canViewIncidentInvestigation($incident)) {
            abort(403, 'Only HR and committee members assigned to this incident can request statements.');
        }

        $userIds = collect();
        // dd($incident->involved_employees)
        // Involved employees (comma-separated IDs)
        if (!empty($incident->involved_employees)) {
            $involvedEmployeeIds = explode(',', $incident->involved_employees);
            // dd($involvedEmployeeIds);
            $userIds = $userIds->merge($involvedEmployeeIds);
        }
        
        // Witnesses (get employee_id from witness relation)
        if ($incident->witness) {
            foreach ($incident->witness as $witness) {
                // dd($witness);
                if (!empty($witness->witness_id)) {
                    $userIds->push($witness->witness_id);
                }
            }
        }
       
        $userIds = $userIds->unique()->filter(); // remove duplicates/nulls
              
        foreach ($userIds as $user) {
            // dd($user);
            $msg = 'You are requested to provide a statement regarding an incident.';
            $title = 'Employee Statement Required';
            $ModuleName = "Incident";

            event(new ResortNotificationEvent(Common::nofitication(
                $this->resort->resort_id,
                10,
                $title,
                $msg,
                0,
                $user,
                $ModuleName
            )));

            // No ctaUrl/ctaLabel — the button pointed at the web portal
            // login screen, useless for an employee who's meant to respond
            // via the mobile app's statement flow (see
            // docs/mobile-incident-statement.md), not by logging into the
            // portal.
            $this->notifyByEmail(
                $user,
                'Statement requested for an incident',
                $msg,
                []
            );

            // Common::nofitication(type=10) already inserted the
            // resort_notifications row above. Pass skipDbInsert=true so
            // sendMobileNotification only sends the mobile push and does
            // not duplicate the DB row (which made the bell dropdown
            // show every notification twice).
            // Signature: ($resortId, $type, $feedbackFormId, $trainingId,
            //            $title, $message, $module, $sendto, $request_id,
            //            $skipDbInsert)
            // Earlier call omitted $trainingId, which shifted every later
            // arg one position left: $sendto received `null` and the
            // foreach crashed; skipDbInsert never landed at its real slot
            // so the DB row would have double-inserted too.
            // type=2 is the generic "Request / Incident request" notification
            // (see Common::sendMobileNotification — only types 1-4 build a
            // payload; passing '' left $payload undefined and 500'd).
            Common::sendMobileNotification(
                $this->resort->resort_id,
                2,
                '',
                '',
                $title,
                $msg,
                $ModuleName,
                [$user],
                $incident->id,
                true,
                'incident-notification'
            );
        }    
        return response()->json(['message' => 'Statement request sent to involved employees and witnesses.']);
    }

    public function approve(Request $request)
    {
        // Audit run-3 §5: assigning an incident / sending it to the GM is HR's step.
        if (!(\App\Helpers\Common::isIncidentHR())) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        $incident = Incidents::where('resort_id', $this->resort->resort_id)->find($request->incident_id);

        if (!$incident) {
            return response()->json(['message' => 'Incident not found.'], 404);
        }

        $incident->approval = 1;
        $incident->status = "Approval Pending";
        $incident->save();

        // Notify GM (and their delegate if GM is on leave). Was picking
        // whichever rank-8 employee happened to be first in the ENTIRE
        // employees table — any resort's GM, not this one's — and
        // emailing them this resort's incident details.
        $gm = Employee::with(['position','resortAdmin'])->where('Rank', 8)->where('resort_id', $this->resort->resort_id)->first();
        if ($gm) {
            $msg = 'An investigation report is awaiting your approval.';
            $title = 'Approval Required';
            $ModuleName = "Incident";

            event(new ResortNotificationEvent(Common::nofitication(
                $this->resort->resort_id,
                10,
                $title,
                $msg,
                0,
                $gm->id,
                $ModuleName
            )));

            $this->notifyByEmail(
                $gm->id,
                'Incident approval required: ' . $incident->incident_name,
                $msg,
                [
                    'Incident' => $incident->incident_name,
                    'Status'   => $incident->status,
                ],
                route('incident.investigation', base64_encode($incident->id)),
                'Review for approval'
            );

            // Also notify GM's delegate if GM is on leave
            $gmDelegateIds = Common::getDelegatedEmployeeIds($gm->id, $this->resort->resort_id);
            // getDelegatedEmployeeIds returns IDs of employees on leave, we need the reverse — delegates FOR the GM
            $today = now()->format('Y-m-d');
            $gmDelegates = \App\Models\EmployeeLeave::where('emp_id', $gm->id)
                ->where('status', 'Approved')
                ->where('from_date', '<=', $today)
                ->where('to_date', '>=', $today)
                ->whereNotNull('task_delegation')
                ->pluck('task_delegation')->unique();
            foreach ($gmDelegates as $delegateId) {
                event(new ResortNotificationEvent(Common::nofitication(
                    $this->resort->resort_id, 10, $title,
                    $msg . ' (Delegated from GM)',
                    0, $delegateId, $ModuleName
                )));

                $this->notifyByEmail(
                    $delegateId,
                    'Delegated incident approval: ' . $incident->incident_name,
                    $msg . ' (Delegated from GM)',
                    [
                        'Incident'   => $incident->incident_name,
                        'Status'     => $incident->status,
                        'Delegated by' => 'GM (on leave)',
                    ],
                    route('incident.investigation', base64_encode($incident->id)),
                    'Review for approval'
                );
            }
        }

        return response()->json(['message' => 'Approval request sent to GM.']);
    }

    public function approveOrReject(Request $request)
    {
        $incident = Incidents::where('resort_id', $this->resort->resort_id)->findOrFail($request->id);
        $currentEmpId = $this->resort->getEmployee->id ?? null;

        // Only GM (rank 8) or delegate of GM can approve/reject incidents
        $currentRank = $this->resort->getEmployee->rank ?? null;
        $isGM = ($currentRank == 8);
        $isDelegateForGM = false;
        if (!$isGM) {
            $gm = Employee::where('rank', 8)->where('resort_id', $this->resort->resort_id)->first();
            if ($gm && \App\Helpers\Common::hasDelegationAuthority($currentEmpId, $gm->id, $this->resort->resort_id)) {
                $isDelegateForGM = true;
            }
        }

        if (!$isGM && !$isDelegateForGM) {
            return response()->json(['success' => false, 'message' => 'Only GM or their delegate can approve/reject incidents.'], 403);
        }

        $incident->approved_by = $currentEmpId;
        $incident->approved_at = now();
        $incident->approval_remarks = $request->remarks . ($isDelegateForGM ? ' (Acted by delegate)' : '');

        if ($request->status === 'approved') {
            $incident->status = 'Approved';

            $gmSignature = Common::snapshotSignature($this->resort->id, 'incident-gm-approval', $incident->id);
            $incident->gm_signature_img = $gmSignature['signature_img'] ?? null;
            $incident->gm_signature_name = $gmSignature['name'] ?? null;
            $incident->gm_signed_at = $gmSignature['timestamp'] ?? null;
        } elseif ($request->status === 'rejected') {
            $incident->status = 'Rejected';
        }

        $incident->save();

        try {
            $recipientIds = collect();
            if ($incident->reporter_id) {
                $recipientIds->push($incident->reporter_id);
            }
            if (!empty($incident->involved_employees)) {
                $recipientIds = $recipientIds->merge(explode(',', $incident->involved_employees));
            }
            $recipientIds = $recipientIds->filter()->unique()->values()->all();
            Common::notifyEmployees(
                $this->resort->resort_id,
                $recipientIds,
                'Incident ' . $incident->status,
                'Incident "' . $incident->incident_name . '" has been ' . strtolower($incident->status) . ' by the GM.',
                'Incident',
                $incident->id
            );
        } catch (\Exception $e) {
            \Log::warning('Incident approve/reject notification failed: ' . $e->getMessage());
        }

        return response()->json(['success' => true]);
    }

    public function downloadIncidentReportPdf($id)
    {
        $id = base64_decode($id);
        $incident = Incidents::with(['reporter.resortAdmin', 'reporter.position'])
            ->where('resort_id', $this->resort->resort_id)
            ->findOrFail($id);
        // R11-M5: same viewer rule as the incident investigation page.
        if (!Common::canViewIncidentInvestigation($incident)) {
            abort(403, 'Unauthorized access');
        }

        if ($incident->status !== 'Approved') {
            abort(403, 'The incident report is not yet finalized (GM-approved).');
        }

        $employeeStatements = IncidentsEmployeeStatements::with('employee.resortAdmin')->where('incident_id', $id)->get();
        $witnessStatements = IncidentsWitness::with('employee.resortAdmin')->where('incident_id', $id)->get();

        $signatures = [];
        foreach ($employeeStatements as $statement) {
            if (!empty($statement->signature_name)) {
                $signatures[] = [
                    'name'          => $statement->signature_name,
                    'signature_img' => $statement->signature_img,
                    'timestamp'     => $statement->signed_at,
                ];
            }
        }
        foreach ($witnessStatements as $witness) {
            if (!empty($witness->witness_signature_name)) {
                $signatures[] = [
                    'name'          => $witness->witness_signature_name . ' (Witness)',
                    'signature_img' => $witness->witness_signature_img,
                    'timestamp'     => $witness->witness_signed_at,
                ];
            }
        }
        if (!empty($incident->gm_signature_name)) {
            $signatures[] = [
                'name'          => $incident->gm_signature_name . ' (GM)',
                'signature_img' => $incident->gm_signature_img,
                'timestamp'     => $incident->gm_signed_at,
            ];
        }

        $letterhead = Common::getLetterheadData($this->resort->resort_id);
        $resort = \App\Models\Resort::find($this->resort->resort_id);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('resorts.incident.incident.report_pdf', [
            'incident'            => $incident,
            'employeeStatements'  => $employeeStatements,
            'witnessStatements'   => $witnessStatements,
            'resort'              => $resort,
            'resortLogo'          => Common::GetResortLogo($this->resort->resort_id),
            'letterhead'          => $letterhead,
            'signatures'          => $signatures,
        ])->setPaper('a4', 'portrait');
        $pdf->getDomPDF()->getOptions()->set('isRemoteEnabled', true);

        return $pdf->download('Incident_Report_' . $incident->id . '.pdf');
    }

    public function destroy(Request $request)
    {
        if(Common::checkRouteWisePermission('incident.index',config('settings.resort_permissions.delete')) == false){
            return abort(403, 'Unauthorized access');
        }
        $id = base64_decode($request->id);

        try {
            DB::beginTransaction();

            $incident = Incidents::where('resort_id', $this->resort->resort_id)->findOrFail($id);

            // Delete related child records
            $incident->witness()->delete();
            $incident->meeting()->each(function ($meeting) {
                // Optional: delete participants if needed
                $meeting->participant()->delete();
                $meeting->delete();
            });
            $incident->Investigation()->delete();
            $incident->employeeStatements()->delete();

            // Delete the main incident
            $incident->delete();

            DB::commit();

            return response()->json(['success' => true, 'message' => 'Incident and related data deleted successfully.']);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'Incident Deletion failed.']);
        }
    }

    /**
     * Send an incident-related email to a recipient employee. Pairs with
     * each ResortNotificationEvent dispatch so the bell-notification and
     * the email arrive at the same time. Designed to be non-fatal: SMTP
     * failure is logged and the request continues — same pattern used
     * by the leave-applied email earlier in this codebase.
     *
     * @param int    $employeeId  employees.id of recipient
     * @param string $subject     email subject line
     * @param string $body        HTML body (single paragraph; the layout
     *                            already adds greeting + footer)
     * @param array  $details     optional label => value map rendered as
     *                            a key/value table in the email body
     * @param string|null $ctaUrl optional CTA button target URL
     * @param string|null $ctaLabel optional CTA button label
     */
    protected function notifyByEmail($employeeId, string $subject, string $body, array $details = [], $ctaUrl = null, $ctaLabel = null): void
    {
        try {
            $emp = Employee::find($employeeId);
            if (!$emp) return;
            $admin = ResortAdmin::find($emp->Admin_Parent_id ?? 0);
            if (!$admin || !filter_var($admin->email ?? '', FILTER_VALIDATE_EMAIL)) return;
            $recipientName = trim(($admin->first_name ?? '') . ' ' . ($admin->last_name ?? '')) ?: 'there';

            // Was Mail::send() — a blocking SMTP round-trip per recipient,
            // called in a loop from assign()/statement-request (one send per
            // committee member / involved employee / witness). QUEUE_CONNECTION
            // is 'database' here (a real worker, not sync); Mailer::queue()
            // only accepts Mailable instances (not the raw view+closure form
            // Mail::send() takes), hence the small IncidentNotificationMail
            // class instead of a one-line send->queue rename.
            Mail::to($admin->email, $recipientName)->queue(
                new \App\Mail\IncidentNotificationMail($recipientName, $subject, $body, $details, $ctaUrl, $ctaLabel, $this->resort->resort_id)
            );
        } catch (\Throwable $e) {
            \Log::warning('Incident email failed for employee ' . $employeeId . ': ' . $e->getMessage());
        }
    }
}
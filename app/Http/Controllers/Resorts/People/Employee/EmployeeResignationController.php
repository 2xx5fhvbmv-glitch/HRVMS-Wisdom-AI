<?php
namespace App\Http\Controllers\Resorts\People\Employee;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Support\Facades\Validator;
use App\Models\ExitClearanceFormResponse;
use App\Models\Resort;
use App\Models\Employee;
use App\Models\ResortAdmin;
use App\Models\ResortDepartment;
use App\Models\ResortPosition;
use App\Models\ExitClearanceForm;
use App\Models\EmployeeResignation;
use App\Models\ExitClearanceFormAssignment;
use App\Models\ProbationLetterTemplate;
use App\Models\ResignationMeetingSchedule;
use Illuminate\Support\Facades\Storage;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Events\ExitClearanceNotificationEvent;
use App\Mail\EmployementCertificateMail;
use Illuminate\Support\Facades\Mail;
use Auth;
use Config;
use Common;
use DB;
use Carbon\Carbon;

class EmployeeResignationController extends Controller 
{
    public $resort;
    
    public function __construct()
    {
        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;
    }

    /**
     * R11-M5 (round 4): one resignation's detail page / approval PDF — the master admin, the GM, the
     * resignation's own HOD or HR approver (or someone they delegated to), or the employee themselves.
     * Same people the index() list shows it to.
     */
    private function canViewResignation(EmployeeResignation $r): bool
    {
        if (($this->resort->type ?? null) === 'super' || (int) ($this->resort->is_master_admin ?? 0) === 1) {
            return true;
        }
        $me = $this->resort->GetEmployee;
        if (!$me) {
            return false;
        }
        if ((int) $me->rank === 8 || $this->isHrHead($me) || in_array((int) $me->id, array_map('intval', array_filter([$r->hod_id, $r->hr_id, $r->employee_id])), true)) {
            return true;
        }
        foreach (array_filter([$r->hod_id, $r->hr_id]) as $approverId) {
            if (Common::hasDelegationAuthority($me->id, $approverId, $this->resort->resort_id)) {
                return true;
            }
        }
        return false;
    }

    /** HR department EXCOM/HOD: every resignation of the resort (incl. legacy rows with no hr_id). */
    private function isHrHead($me): bool
    {
        return $me && in_array((int) $me->rank, [1, 2], true) && Common::isHRDepartment($me->Dept_id, $me->resort_id);
    }

    public function index(Request $request)
    {
        
        $page_title = 'Employee Resignation';
        $resort_id = $this->resort->resort_id;  
        $employee = $this->resort->GetEmployee;
        $departments = ResortDepartment::where('resort_id', $resort_id)->where('status','active')->get();
        $positions = ResortPosition::where('resort_id', $resort_id)->where('status','active')->get();
        $templates = ExitClearanceForm::where('resort_id', $resort_id)
            ->where('form_type', 'department')
            ->get();

        if ($request->ajax()) {
            $empResignations = EmployeeResignation::with(['employee.resortAdmin', 'employee.department', 'employee.position'])
                ->where('resort_id', $resort_id);


            if($this->resort->is_master_admin == 0){
                // HOD (2) and EXCOM (1) — was HOD-only, so an EXCOM fell
                // into neither branch and saw every resignation resort-wide
                // unfiltered instead of just their own department's queue.
                // HR (Common::isHR — rank 3, HR-dept HOD/EXCOM or the designated HR position) sees the
                // resignations it is HR approver for, plus any it heads as HOD.
                if ($this->isHrHead($employee)) {
                    // whole resort
                } elseif (Common::isHR($employee)) {
                    $empResignations = $empResignations->where(fn ($q) => $q->where('hr_id', $employee->id)->orWhere('hod_id', $employee->id));
                } elseif (in_array((int) $employee->rank, [1, 2], true)) {
                    $empResignations = $empResignations->where('hod_id', $employee->id);
                } elseif ((int) $employee->rank !== 8) {
                    // R11-M5 round 4: anyone else (was: every resignation in the resort) — the ones they approve or filed.
                    $empResignations = $empResignations->where(fn ($q) => $q->where('hod_id', $employee->id)
                        ->orWhere('hr_id', $employee->id)->orWhere('employee_id', $employee->id));
                }
            }

            // Honour the index-page filters (none of these were applied
            // before — controller dropped department / position / status
            // / search on the floor).
            $deptId     = $request->filled('department_id') ? (int) $request->department_id : null;
            $positionId = $request->filled('position_id')   ? (int) $request->position_id   : null;
            $statusVal  = $request->filled('status')        ? trim((string) $request->status) : null;
            $searchTerm = $request->filled('search_term')   ? trim((string) $request->search_term) : null;

            if ($statusVal) {
                // BUG FIX: the Pending dropdown option was matching only
                // rows with status='Pending' literally, but the badge
                // renderer below falls through `default => Pending` for
                // ANY unknown / null / legacy status value. Result was
                // "3 rows showing Pending badge, filter shows only 1".
                // For Pending, include the same set of values the badge
                // treats as Pending — i.e. anything that isn't one of
                // the explicitly-named buckets.
                if ($statusVal === 'Pending') {
                    $knownStatuses = ['Completed', 'Approved', 'Rejected', 'On Hold', 'In Progress'];
                    $empResignations->where(function ($q) use ($knownStatuses) {
                        $q->whereNull('status')
                          ->orWhere('status', '')
                          ->orWhereNotIn('status', $knownStatuses);
                    });
                } else {
                    $empResignations->where('status', $statusVal);
                }
            }
            if ($deptId) {
                $empResignations->whereHas('employee', fn($q) => $q->where('Dept_id', $deptId));
            }
            if ($positionId) {
                $empResignations->whereHas('employee', fn($q) => $q->where('Position_id', $positionId));
            }
            if ($searchTerm) {
                // Search across the canonical "Employee Name, ID or
                // Manager Name" hint shown in the input placeholder.
                // Manager Name = the employee's reporting supervisor.
                $empResignations->whereHas('employee', function ($q) use ($searchTerm) {
                    $q->where('Emp_id', 'like', "%{$searchTerm}%")
                      ->orWhereHas('resortAdmin', function ($raQ) use ($searchTerm) {
                          $raQ->where('first_name', 'like', "%{$searchTerm}%")
                              ->orWhere('last_name', 'like', "%{$searchTerm}%");
                      })
                      ->orWhereHas('reportingTo.resortAdmin', function ($mgrQ) use ($searchTerm) {
                          $mgrQ->where('first_name', 'like', "%{$searchTerm}%")
                               ->orWhere('last_name', 'like', "%{$searchTerm}%");
                      });
                });
            }

            $employeeResignations = $empResignations->get();
            
            
            return datatables()->of($employeeResignations)
                ->addColumn('Emp_id', function ($employeeResignation) {
                    return $employeeResignation->employee ? $employeeResignation->employee->Emp_id : 'N/A';
                })
                ->addColumn('employee_name', function ($employeeResignation) {
                    $image = Common::getResortUserPicture($employeeResignation->employee->Admin_Parent_id ?? null);
                    $name = optional(@$employeeResignation->employee->resortAdmin)->full_name;

                    return '<div class="tableUser-block">
                                <div class="img-circle"><img src="' . $image . '" alt="user"></div>
                                <span class="userApplicants-btn">' . ($name ? e(ucwords($name)) : 'N/A') . '</span>
                            </div>';
                })
                ->addColumn('position', function ($employeeResignation) {
                    return $employeeResignation->employee && $employeeResignation->employee->position
                        ? $employeeResignation->employee->position->position_title
                        : 'N/A';
                })
                ->addColumn('department', function ($employeeResignation) {
                    return $employeeResignation->employee && $employeeResignation->employee->department
                        ? $employeeResignation->employee->department->name
                        : 'N/A';
                })
                ->addColumn('resignation_date', function ($employeeResignation) {
                    return $employeeResignation->resignation_date
                        ? \Carbon\Carbon::parse($employeeResignation->resignation_date)->format('d M Y')
                        : 'N/A';
                })
                ->addColumn('last_working_day', function ($employeeResignation) {
                    return $employeeResignation->last_working_day
                        ? \Carbon\Carbon::parse($employeeResignation->last_working_day)->format('d M Y')
                        : 'N/A';
                })
                ->addColumn('status', function ($employeeResignation) {
                    return match ($employeeResignation->status) {
                        'Completed' => '<span class="badge badge-themeSuccess">Completed</span>',
                        'Approved' => '<span class="badge badge-themeSuccess">Approved</span>',
                        'Rejected' => '<span class="badge badge-themeDanger">Rejected</span>',
                        'On Hold'  => '<span class="badge badge-themeSkyblue">On Hold</span>',
                        'In Progress' => '<span class="badge badge-themePrimary">In Progress</span>',
                        default    => '<span class="badge badge-themeWarning">Pending</span>',
                    };
                })
                          
                ->addColumn('action', function ($employeeResignation) {
                    $action_url = route('people.employee-resignation.show', base64_encode($employeeResignation->id));
                    if ($employeeResignation->status === 'Pending') {
                        $user = $this->resort->GetEmployee;
                        $is_hod = false;
                        $is_hr = false;

                        // HR / HOD of THIS resignation — an HR Director is rank 1, so rank
                        // alone can't tell the two roles apart.
                        if (Common::isHR($user) && (int) $employeeResignation->hr_id === (int) $user->id) {
                            $is_hr = true;
                        }
                        // HOD (2) and EXCOM (1) — was HOD-only, so EXCOM
                        // never got the "Schedule Meeting" action.
                        if (in_array((int) $user->rank, [1, 2], true) && (int) $employeeResignation->hod_id === (int) $user->id) {
                            $is_hod = true;
                        }
                        $schedule_status = false;
                        if($is_hod == true && $employeeResignation->hod_meeting_status === 'Not Scheduled'){
                            $schedule_status = true;
                        }elseif($is_hr == true && $employeeResignation->hr_meeting_status === 'Not Scheduled'){
                            $schedule_status = true;
                        }


                        return '
                        <div class="d-flex align-items-center">

                            ' . ($schedule_status ? '<a href="javascript:void(0);" title="Schedule Meeting" class="btn-lg-icon btnIcon-success meeting-schedule" data-id="' . base64_encode($employeeResignation->id) . '">
                                <i class="fa-regular fa-calendar-days"></i>
                            </a>' : '') . '
                            <a href="' . $action_url . '" title="View Resignation Details" class="btn-lg-icon btnIcon-skyblue">
                                <i class="fa-regular fa-eye"></i>
                            </a>
                        </div>';
                    } else {
                        return '<div class="d-flex align-items-center">
                            <a href="' . $action_url . '" title="View Resignation Details" class="btn-lg-icon btnIcon-skyblue">
                                <i class="fa-regular fa-eye"></i>
                            </a>
                        </div>';
                    }
                })
                ->rawColumns(['employee_name', 'status', 'action'])
                ->make(true);
        }

        return view('resorts.people.employee-resignation.index', compact(
            'page_title', 
            'resort_id', 
            'departments',
            'positions',
            'templates'
        ));
    }

    public function show($id)
    {
        if(Common::checkRouteWisePermission('people.employee-resignation.index',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized access');
        }
        $resignationId = base64_decode($id);
        // Eager-load hod + hr (with their resortAdmin) so the show.blade
        // can resolve names without lazy-load round-trips. Without this
        // the relations get lazy-fetched and the chain still works, but
        // it's wasteful — and it doesn't help the rows where hod_id /
        // hr_id were never recorded at create time (see fallback below).
        // Was unscoped — cross-tenant read of another resort's resignation
        // details.
        $employeeResignation = EmployeeResignation::with([
                'employee.resortAdmin',
                'employee.department',
                'employee.position',
                'hod.resortAdmin',
                'hod.position',
                'hr.resortAdmin',
                'hr.position',
            ])
            ->where('resort_id', $this->resort->resort_id)
            ->findOrFail($resignationId);
        abort_unless($this->canViewResignation($employeeResignation), 403, 'Unauthorized access');   // R11-M5

        // Some resignations were created before hod_id / hr_id started
        // being captured (or via a code path that skipped FindResortHOD /
        // FindResortHR). Fall back to resolving them from the employee's
        // current department HOD and the resort's HR so the view shows
        // SOMEONE instead of a blank "HOD Name:" line. We attach the
        // resolved Employees to the resignation as dynamic properties so
        // the existing blade markup keeps working unchanged.
        if (empty($employeeResignation->hod_id) && $employeeResignation->employee) {
            $hodFallback = \App\Helpers\Common::FindResortHODDepartment(
                $this->resort->resort_id,
                $employeeResignation->employee->Dept_id
            );
            if ($hodFallback) {
                $hodFallback->load(['resortAdmin', 'position']);
                $employeeResignation->setRelation('hod', $hodFallback);
            }
        }
        if (empty($employeeResignation->hr_id)) {
            $hrFallback = \App\Helpers\Common::FindResortHR($this->resort);
            if ($hrFallback) {
                $hrFallback->load(['resortAdmin', 'position']);
                $employeeResignation->setRelation('hr', $hrFallback);
            }
        }

        $user = $this->resort->GetEmployee;

        // Authority resolution — mirror what updateStatus actually accepts
        // so the show page can't render Approve/Reject/On Hold buttons
        // that the server would then reject. Three accepted paths:
        //   1. User IS the assigned HOD (rank 2 + id matches hod_id)
        //   2. User IS the assigned HR  (rank 3 + id matches hr_id)
        //   3. User is GM/XCOM (rank 8/1) — senior override; can act as
        //      either HOD or HR. Common pattern across this codebase
        //      where senior leadership unblocks stuck approvals.
        //   4. Delegation authority — covered by updateStatus's
        //      Common::hasDelegationAuthority() check; mirrored here.
        $is_hod = false;
        $is_hr = false;

        if ($user) {
            $rank   = (int) ($user->rank ?? 0);
            $userId = (int) ($user->id ?? 0);
            $hodId  = (int) ($employeeResignation->hod_id ?? 0);
            $hrId   = (int) ($employeeResignation->hr_id ?? 0);
            // NULL/empty hod_status or hr_status → treat as Pending so
            // legacy resignations created before the dual-status flow
            // don't fall through every gate and end up button-less.
            $hodStatus = $employeeResignation->hod_status ?: 'Pending';
            $hrStatus  = $employeeResignation->hr_status  ?: 'Pending';

            // Loose equality on ids — both sides are numeric employees.id
            // values but the DB driver returns them as strings on some
            // hosts. === would silently miss those cases.
            if ($userId == $hodId) {
                $is_hod = true;
            }
            if (Common::isHR($user) && $userId == $hrId) {
                $is_hr = true;
            }
            // GM (rank 8) only — senior override (rule 8).
            if ($rank === 8) {
                if ($hodStatus === 'Pending') {
                    $is_hod = true;
                }
                if ($hrStatus === 'Pending' && $hodStatus === 'Approved') {
                    $is_hr = true;
                }
            }
            // Delegation authority — same check updateStatus does.
            if (!$is_hod && $hodId && \App\Helpers\Common::hasDelegationAuthority($userId, $hodId, $this->resort->resort_id)) {
                $is_hod = true;
            }
            if (!$is_hr && $hrId && \App\Helpers\Common::hasDelegationAuthority($userId, $hrId, $this->resort->resort_id)) {
                $is_hr = true;
            }
            // Same refusals as updateStatus(): own resignation, or both steps by one person.
            if ($userId == (int) $employeeResignation->employee_id) {
                $is_hod = $is_hr = false;
            }
            if ($is_hr && $hodId !== $hrId && $userId === (int) ($employeeResignation->hod_decided_by ?: $hodId)) {
                $is_hr = false;
            }
        }

        $withdrawStage = $this->withdrawalStage($employeeResignation, $user);

        $page_title = 'Employee Resignation Details';
        return view('resorts.people.employee-resignation.show', compact('page_title', 'employeeResignation','is_hr','is_hod','withdrawStage'));
    }


    public function updateStatus(Request $request)
    {
        // Audit M6 M1: an unknown status used to be saved and treated as Rejected.
        $request->validate(['status' => 'required|in:Approved,Rejected,On Hold']);

        $resignationId = base64_decode($request->resignation_id);
        $status = $request->status;

        $user = $this->resort->GetEmployee;

        // Was unscoped — the GM/EXCOM override branch below doesn't check
        // the resignation belongs to the caller's resort either, so a
        // GM/EXCOM at Resort A could approve/reject/hold Resort B's
        // resignation. Scoping the fetch itself closes the gap for every
        // branch below.
        $employeeResignation = EmployeeResignation::where('resort_id', $this->resort->resort_id)
            ->findOrFail($resignationId);
        $is_hod = false;
        $is_hr = false;

        // Treat NULL hod_status/hr_status as 'Pending' so legacy rows
        // can still be approved (the strict comparison missed them
        // before, the server returned 403, and the show page's
        // diagnostic banner couldn't explain why).
        $hodStatus = $employeeResignation->hod_status ?: 'Pending';
        $hrStatus  = $employeeResignation->hr_status  ?: 'Pending';

        // Rule 8 (audit M6 H3): nobody decides their own resignation.
        if (!$user || (int) $user->id === (int) $employeeResignation->employee_id) {
            return response()->json(['success' => false, 'message' => 'You cannot decide your own resignation.'], 403);
        }

        if (Common::isHR($user) && $employeeResignation->hr_id == $user->id) {
            $is_hr = true;
        }

        // The assigned HOD step owner (the department head may be an EXCOM, rank 1).
        if ($employeeResignation->hod_id == $user->id) {
            $is_hod = true;
        }

        // Rule 8: only the GM (rank 8) can stand in for either step — mirrors show().
        if ((int) $user->rank === 8) {
            if ($hodStatus === 'Pending') {
                $is_hod = true;
            }
            if ($hrStatus === 'Pending' && $hodStatus === 'Approved') {
                $is_hr = true;
            }
        }

        // Delegation authority: if current user is not the HOD/HR but is their delegate
        if (!$is_hod && $employeeResignation->hod_id && \App\Helpers\Common::hasDelegationAuthority($user->id, $employeeResignation->hod_id, $this->resort->resort_id)) {
            $is_hod = true;
        }
        if (!$is_hr && $employeeResignation->hr_id && \App\Helpers\Common::hasDelegationAuthority($user->id, $employeeResignation->hr_id, $this->resort->resort_id)) {
            $is_hr = true;
        }

        // "On Hold" is a non-terminal pause. Either approver can flip
        // the overall row into On Hold while keeping their own
        // hod_status / hr_status as 'Pending' (so they can come back
        // and Approve or Reject later). The required reason lands in
        // the new `hold_reason` column and renders on the show page.
        $isOnHold = $status === 'On Hold';

        if($hodStatus === 'Pending' && $is_hod == true) {
            if ($isOnHold) {
                $employeeResignation->status = 'On Hold';
                $employeeResignation->hold_reason = $request->hold_reason ?? $request->reject_reason;
                // Persist the optional reviewer note alongside the reason
                // so the show page's "comments" trail doesn't lose context
                // when a reviewer types something in the textarea before
                // hitting On Hold.
                if ($request->filled('meeting_comment')) {
                    $employeeResignation->hod_comments = $request->meeting_comment;
                }
                // hod_status stays 'Pending' — HR isn't unblocked until
                // HOD actually approves. The pause is visible via the
                // overall status.
            } else {
                $employeeResignation->hod_status = $status;
                $employeeResignation->hod_decided_by = $user->id;
                $employeeResignation->hod_meeting_status = 'Completed';
                $employeeResignation->hod_comments = $request->meeting_comment;

                // Signature snapshot — only an Approve represents this
                // person actually signing off. Frozen HERE
                // (Common::snapshotSignature()) — never re-derived later
                // from the live ResortAdmin.signature_img. Separate
                // columns from the exit-clearance stage's own snapshot
                // (same table, later lifecycle stage).
                if ($status === 'Approved') {
                    $hodSignature = Common::snapshotSignature($this->resort->id, 'resignation-approval', $employeeResignation->id . '-hod');
                    $employeeResignation->hod_signature_img = $hodSignature['signature_img'] ?? null;
                    $employeeResignation->hod_signature_name = $hodSignature['name'] ?? null;
                    $employeeResignation->hod_signed_at = $hodSignature['timestamp'] ?? null;
                }
                // Clear any prior On Hold state on a fresh decision.
                // Approve unfreezes the row back to 'Pending' so HR can
                // take over; Reject is handled below by the terminal
                // status block and also clears the stale hold_reason.
                if ($employeeResignation->status === 'On Hold') {
                    if ($status === 'Approved') {
                        $employeeResignation->status = 'Pending';
                    }
                    $employeeResignation->hold_reason = null;
                }
            }
            $employeeResignation->save();

            // Notify HR — they're the next stage in the chain. Without
            // this they had to chase the bell list manually to learn
            // that HOD had signed off.
            if ($status === 'Approved' && $employeeResignation->hr_id) {
                $hodName = $user->resortAdmin ? $user->resortAdmin->full_name : 'HOD';
                $empName = $employeeResignation->employee && $employeeResignation->employee->resortAdmin
                    ? $employeeResignation->employee->resortAdmin->full_name
                    : 'employee';
                $msg = "📝 {$hodName} approved the resignation for {$empName}. Please review and approve.";
                $notificationHtml = Common::nofitication(
                    $this->resort->resort_id,
                    10,
                    'Resignation Awaiting HR Approval',
                    $msg,
                    0,
                    $employeeResignation->hr_id,
                    'People'
                );
                event(new \App\Events\ResortNotificationEvent($notificationHtml));
            }
        }elseif($hrStatus === 'Pending' && $is_hr == true) {
            // Rule 8: one person never does both steps (unless the organization had nobody
            // else and assigned the same person to both at submission).
            $hodDecider = (int) ($employeeResignation->hod_decided_by ?: $employeeResignation->hod_id);
            if ($hodDecider === (int) $user->id && (int) $employeeResignation->hod_id !== (int) $employeeResignation->hr_id) {
                return response()->json(['success' => false, 'message' => 'You already decided the HOD step of this resignation; the HR step must be decided by someone else.'], 403);
            }
            if($hodStatus == 'Approved'){
                if ($isOnHold) {
                    $employeeResignation->status = 'On Hold';
                    $employeeResignation->hold_reason = $request->hold_reason ?? $request->reject_reason;
                    // Same pattern as the HOD branch — persist the
                    // reviewer's optional note alongside the reason.
                    if ($request->filled('meeting_comment')) {
                        $employeeResignation->hr_comments = $request->meeting_comment;
                    }
                } else {
                    $employeeResignation->hr_status = $status;
                    $employeeResignation->hr_meeting_status = 'Completed';
                    $employeeResignation->hr_comments = $request->meeting_comment;
                    $employeeResignation->status = $status;

                    // Signature snapshot — same reasoning as the HOD
                    // branch above.
                    if ($status === 'Approved') {
                        $hrSignature = Common::snapshotSignature($this->resort->id, 'resignation-approval', $employeeResignation->id . '-hr');
                        $employeeResignation->hr_signature_img = $hrSignature['signature_img'] ?? null;
                        $employeeResignation->hr_signature_name = $hrSignature['name'] ?? null;
                        $employeeResignation->hr_signed_at = $hrSignature['timestamp'] ?? null;
                    }
                    // Approve or Reject is a terminal decision — clear
                    // any lingering On Hold reason so the row reads
                    // consistently if queried later.
                    $employeeResignation->hold_reason = null;
                }
                $employeeResignation->save();

                // Both acceptances in (HOD/XCOM, then HR) → exit process
                // starts: employee moves to Offboarding (founder, 2026-10-05).
                if (!$isOnHold && $status === 'Approved') {
                    $this->startOffboarding($employeeResignation);
                }
            }else{
                return response()->json(['success' => false, 'message' => 'HOD approval is required before HR can approve.'], 403);
            }
        }else{
            return response()->json(['success' => false, 'message' => 'You are not authorized to update this resignation status.'], 403);
        }

        // On Hold short-circuits the downstream notification block (it
        // isn't a final disposition — the employee shouldn't get an
        // "approved/rejected" ping yet). Notify the OTHER approver
        // instead so they know the row is paused.
        if ($isOnHold) {
            $empName = optional(optional($employeeResignation->employee)->resortAdmin)->full_name ?: 'an employee';
            $actorName = $user->resortAdmin ? $user->resortAdmin->full_name : 'A reviewer';
            $notifyTarget = $is_hod ? $employeeResignation->hr_id : $employeeResignation->hod_id;
            if ($notifyTarget) {
                try {
                    $notificationHtml = Common::nofitication(
                        $this->resort->resort_id,
                        10,
                        'Resignation Put On Hold',
                        "⏸ {$actorName} put the resignation for {$empName} on hold. Reason: " . ($employeeResignation->hold_reason ?: '—'),
                        0,
                        $notifyTarget,
                        'People'
                    );
                    event(new \App\Events\ResortNotificationEvent($notificationHtml));
                } catch (\Throwable $e) { \Log::warning('On Hold notify failed: '.$e->getMessage()); }
            }
            return response()->json(['success' => true, 'message' => 'Resignation put on hold.']);
        }

        $employee = $employeeResignation->employee;
        if ($employee && $employee->resortAdmin) {
            // HOD/XCOM approval is only the first of two acceptances — the
            // employee hears "approved, proceed with exit clearance" once HR
            // has accepted too (HR was already notified above).
            if ($status === 'Approved' && $employeeResignation->hr_status !== 'Approved') {
                // Progress notice at the HOD step (founder, 2026-10-15) — the final
                // "approved, proceed with exit clearance" still comes after HR.
                try {
                    Common::notifyEmployees(
                        $this->resort->resort_id,
                        [$employee->id],
                        'Resignation Accepted by HOD',
                        'Your resignation has been accepted by your HOD and is now with HR for final approval.',
                        'Resignation',
                        $employeeResignation->id
                    );
                } catch (\Throwable $e) {
                    \Log::warning('HOD-acceptance notice failed for resignation ' . $employeeResignation->id . ': ' . $e->getMessage());
                }
                return response()->json(['success' => true, 'message' => 'Resignation approved. It now needs HR approval.']);
            }
            if ($status === 'Approved') {

                $employeeName = $employee->resortAdmin->full_name;
                $statusText = ucfirst(strtolower($status));
                $message = "Congratulations {$employeeName}, your resignation request has been {$statusText}. Please proceed with the exit clearance process as per HR instructions.";
                $notificationHtml = Common::nofitication(
                    $this->resort->resort_id,
                    10,
                    'Resignation Approved',
                    $message,
                    0,
                    $employee->id, 
                    'People'
                );
                event(new \App\Events\ResortNotificationEvent($notificationHtml));            
                return response()->json(['success' => true, 'message' => 'Employee resignation approved successfully.']);    
            }else{

                $employeeResignation->status = 'Rejected';
                $employeeResignation->rejected_reason = $request->reject_reason;
                $employeeResignation->save();

                $employeeName = $employee->resortAdmin->full_name;
                $statusText = ucfirst(strtolower($status));
                $message = "Your resignation request has been {$statusText}.";
                $notificationHtml = Common::nofitication(
                    $this->resort->resort_id,
                    10,
                    'Resignation Status Update',
                    $message,
                    0,
                    $employee->id, // Send to employee
                    'People'
                );
                event(new \App\Events\ResortNotificationEvent($notificationHtml));
                return response()->json(['success' => true, 'message' => 'Employee resignation rejected successfully.']);
            }
        }else{
            return response()->json(['success' => false, 'message' => 'Employee not found or invalid resignation ID.'], 404);
        }


    }

    /**
     * Resignation approval record PDF — §6.10 of the e-signature spec.
     * Available at any point (shows whichever of HOD/HR have signed so
     * far), not gated to fully-approved only.
     */
    public function downloadApprovalPdf($id)
    {
        $id = base64_decode($id);
        $employeeResignation = EmployeeResignation::with(['employee.resortAdmin', 'employee.department'])
            ->where('resort_id', $this->resort->resort_id)
            ->findOrFail($id);
        abort_unless($this->canViewResignation($employeeResignation), 403, 'Unauthorized access');   // R11-M5

        $signatures = [];
        foreach (['hod' => 'HOD', 'hr' => 'HR'] as $prefix => $label) {
            $name = $employeeResignation->{$prefix . '_signature_name'} ?? null;
            if ($name) {
                $signatures[] = [
                    'name'          => $name,
                    'signature_img' => $employeeResignation->{$prefix . '_signature_img'} ?? null,
                    'timestamp'     => $employeeResignation->{$prefix . '_signed_at'} ?? null,
                ];
            }
        }

        $letterhead = Common::getLetterheadData($this->resort->resort_id);
        if (empty($signatures)) {
            $signatures[] = [
                'name'          => $letterhead['signatoryName'] ?: 'Human Resources Department',
                'signature_img' => null,
                'timestamp'     => null,
            ];
        }

        $resort = Resort::find($this->resort->resort_id);

        $pdf = Pdf::loadView('resorts.people.employee-resignation.approval_pdf', [
            'employeeResignation' => $employeeResignation,
            'resort'              => $resort,
            'resortLogo'          => Common::GetResortLogo($this->resort->resort_id),
            'letterhead'          => $letterhead,
            'signatures'          => $signatures,
        ])->setPaper('a4', 'portrait');
        $pdf->getDomPDF()->getOptions()->set('isRemoteEnabled', true);

        return $pdf->download('Resignation_Approval_' . $employeeResignation->id . '.pdf');
    }

    public function scheduleMeeting(Request $request)
    {
        $resignationId = base64_decode($request->resignationId);

        // Was unscoped — same missing filter as updateStatus, cross-tenant
        // write of a resignation meeting schedule.
        $employeeResignation = EmployeeResignation::where('resort_id', $this->resort->resort_id)
            ->findOrFail($resignationId);

        $user = $this->resort->GetEmployee;
        $is_hod = false;
        $is_hr = false;
        $meeting_date = Carbon::createFromFormat('d/m/Y', $request->meetingDate)->format('Y-m-d');
        $meeting_time = Carbon::createFromFormat('H:i', $request->meetingTime)->format('H:i:s');

        // HOD (2) and EXCOM (1) — was HOD-only, so EXCOM could never
        // schedule the HOD-stage meeting even when they're the effective
        // department head.
        if (in_array((int) $user->rank, [1, 2], true) && (int) $employeeResignation->hod_id === (int) $user->id) {
            $is_hod = true;
            $meeting_type = 'HOD';
        }
        // HR approver of this resignation. When the same person is also its HOD
        // (an HR-department resignation), the HOD meeting comes first.
        if (Common::isHR($user) && (int) $employeeResignation->hr_id === (int) $user->id
            && !($is_hod && $employeeResignation->hod_meeting_status !== 'Completed')) {
            $is_hr = true;
            $meeting_type = 'HR';
        }
       
        if($is_hod == false && $is_hr == false) {
            return response()->json(['success' => false, 'message' => 'You are not authorized to schedule a meeting.']);
        }

        if($is_hr == true && $employeeResignation->hod_meeting_status !== 'Completed') {
            return response()->json(['success' => false, 'message' => 'HOD meeting must be completed before scheduling HR meeting.']);
        }

        $scheduleMeeting = [
            'resignationId' => $employeeResignation->id,
            'title' => $request->meetingTitle,
            'meeting_date' => $meeting_date,   
            'meeting_time' => $meeting_time,
            'meeting_with' => $meeting_type,
            'status' => 'Pending',
            'created_by' => $user->id,  
        ];

        $scheduleMeeting = ResignationMeetingSchedule::create($scheduleMeeting);
        if ($scheduleMeeting) {
            if($meeting_type == 'HOD') {
                $employeeResignation->hod_meeting_status = 'Scheduled';
            } else {
                $employeeResignation->hr_meeting_status = 'Scheduled';
            }  
             $employeeResignation->save();
            $message = "Your meeting has been scheduled with " . $meeting_type . " successfully.";
            $notificationHtml = Common::nofitication(
                $this->resort->resort_id,
                10,
                'Meeting Scheduled',
                $message,
                0,
                $employeeResignation->employee->id, 
                'People'
            );
            event(new \App\Events\ResortNotificationEvent($notificationHtml));
            return response()->json(['success' =>true , 'message' => 'Meeting scheduled successfully.']);
        } else {
            return response()->json(['success' => false, 'message' => 'Failed to schedule meeting.']);
        }        
    }

    /**
     * HR accepted after HOD/XCOM: employee → Offboarding and HR is told the
     * exit clearance has started (the employee already gets "Resignation
     * Approved, proceed with exit clearance" further down updateStatus()).
     */
    private function startOffboarding(EmployeeResignation $resignation): void
    {
        $employee = $resignation->employee;
        if (!$employee || $employee->status !== 'Active') {
            return;
        }
        $employee->update(['status' => 'Offboarding']);

        try {
            $empName = optional($employee->resortAdmin)->full_name ?: 'An employee';
            Common::notifyEmployees(
                $this->resort->resort_id,
                Common::getResortHrEmployeeIds($this->resort->resort_id),
                'Exit Clearance Started',
                "{$empName}'s resignation has been accepted by HOD and HR. The employee is now Offboarding; exit clearance has started.",
                'People',
                $resignation->id
            );
        } catch (\Throwable $e) {
            \Log::warning('Offboarding notification failed: ' . $e->getMessage());
        }
    }

    /**
     * Which step of a pending withdrawal (after both acceptances) $user may
     * decide: 'hod' (HOD/XCOM first), then 'hr', else null. Same actors as
     * updateStatus(): the assigned HOD/HR, their delegate, or GM/EXCOM.
     */
    private function withdrawalStage(EmployeeResignation $resignation, $user): ?string
    {
        if (!$user || $resignation->withdraw_hod_status === null) {
            return null;
        }
        $senior = in_array((int) $user->rank, [1, 8], true);
        $actsFor = fn($id) => $id && ($user->id == $id
            || Common::hasDelegationAuthority($user->id, $id, $this->resort->resort_id));

        if ($resignation->withdraw_hod_status === 'Pending') {
            return ($actsFor($resignation->hod_id) || $senior) ? 'hod' : null;
        }
        if ($resignation->withdraw_hod_status === 'Approved' && $resignation->withdraw_hr_status === 'Pending') {
            return ($actsFor($resignation->hr_id) || $senior) ? 'hr' : null;
        }
        return null;
    }

    /**
     * HOD then HR decision on a withdrawal requested while Offboarding.
     * HR's approval is final: employee back to Active, resignation marked
     * Withdraw, open exit-clearance forms removed — one transaction.
     * A rejection at either step leaves everything as it is (Offboarding).
     */
    public function withdrawDecision(Request $request)
    {
        $decision = $request->decision;
        if (!in_array($decision, ['Approved', 'Rejected'], true)) {
            return response()->json(['success' => false, 'message' => 'Invalid decision.'], 422);
        }
        if ($decision === 'Rejected' && !trim((string) $request->reason)) {
            return response()->json(['success' => false, 'message' => 'Please give a reason for rejecting the withdrawal.'], 422);
        }

        $resignation = EmployeeResignation::where('resort_id', $this->resort->resort_id)
            ->findOrFail(base64_decode($request->resignation_id));
        $user = $this->resort->GetEmployee;
        $stage = $this->withdrawalStage($resignation, $user);
        if (!$stage) {
            return response()->json(['success' => false, 'message' => 'You cannot decide this withdrawal request at its current stage.'], 403);
        }

        $employee = $resignation->employee;
        $final = $stage === 'hr' && $decision === 'Approved';

        DB::transaction(function () use ($resignation, $stage, $decision, $user, $employee, $final, $request) {
            $resignation->{"withdraw_{$stage}_status"} = $decision;
            $resignation->{"withdraw_{$stage}_by"} = $user->id;
            $resignation->{"withdraw_{$stage}_at"} = now();
            if ($decision === 'Rejected') {
                $resignation->withdraw_rejected_reason = $request->reason;
                if ($stage === 'hod') {
                    $resignation->withdraw_hr_status = null; // never reaches HR
                }
            }
            if ($final) {
                $resignation->status = 'Withdraw';
                ExitClearanceFormAssignment::where('emp_resignation_id', $resignation->id)
                    ->where('resort_id', $resignation->resort_id)
                    ->where('status', 'Pending')
                    ->delete();
                if ($employee && $employee->status === 'Offboarding') {
                    $employee->update(['status' => 'Active']); // audit-logged by EmployeeEmploymentAuditObserver
                }
            }
            $resignation->save();
        });

        try {
            $empName = optional(optional($employee)->resortAdmin)->full_name ?: 'the employee';
            if ($final) {
                Common::notifyEmployees($this->resort->resort_id,
                    array_merge([$resignation->employee_id, $resignation->hod_id], Common::getResortHrEmployeeIds($this->resort->resort_id)),
                    'Resignation Withdrawn',
                    "The resignation withdrawal for {$empName} has been approved. The employee is Active again and the exit clearance is cancelled.",
                    'People', $resignation->id);
            } elseif ($decision === 'Approved') {
                Common::notifyEmployees($this->resort->resort_id, [$resignation->hr_id],
                    'Resignation Withdrawal Awaiting HR',
                    "The HOD approved {$empName}'s request to withdraw their resignation. Please give the final approval.",
                    'People', $resignation->id);
            } else {
                Common::notifyEmployees($this->resort->resort_id, [$resignation->employee_id],
                    'Resignation Withdrawal Rejected',
                    "Your request to withdraw your resignation was not approved. Reason: {$request->reason}",
                    'People', $resignation->id);
            }
        } catch (\Throwable $e) {
            \Log::warning('Withdrawal decision notification failed: ' . $e->getMessage());
        }

        return response()->json(['success' => true, 'message' => $final
            ? 'Withdrawal approved. The employee is Active again.'
            : ($decision === 'Approved' ? 'Withdrawal approved; it now needs HR approval.' : 'Withdrawal rejected.')]);
    }
}

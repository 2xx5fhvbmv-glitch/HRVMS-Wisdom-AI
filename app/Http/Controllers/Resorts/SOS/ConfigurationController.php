<?php

namespace App\Http\Controllers\Resorts\SOS;


use Excel;
use DB;
use URL;
use Auth;
use Carbon\Carbon;
use App\Helpers\Common;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Illuminate\Validation\Rule;
use App\Models\Employee;
use App\Models\ResortAdmin;
use App\Models\SOSRolesAndPermission;
use App\Models\SOSTeamManagementModel; 
use App\Models\SOSTeamMemeberModel;
use App\Models\SOSEmergencyTypesModel;
use App\Models\SOSChildEmergencyType;
use App\Models\ResortSiteSettings;
use App\Models\SOSHistoryModel;
use Illuminate\Support\Facades\Validator;

class ConfigurationController extends Controller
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

        // SO-03: every action here (teams, responders, roles/permissions,
        // emergency types + their default team, emergency contact numbers)
        // had no role/permission check at all — any logged-in portal user
        // could change SOS settings. Decided rule: Security Manager ONLY,
        // not HR/GM. One constructor-level gate covers every method in this
        // controller instead of repeating the check per action. Same
        // recognition mechanism as EnsureSOSSecurityManagerAccess (mobile's
        // sos.manager middleware) so web and app can't disagree on who
        // counts as the Security Manager.
        // SOS rule 1 (audit C2): the named SOS approvers (or, until any are named, a "Security Manager"
        // titled employee) and master admin — Common::isSosApprover, shared with the app.
        if (!Common::isSosApprover($this->resort, false)) {
            abort(403, 'Unauthorized action.');
        }
    }

    /**
     * SOS rule 7 (audit H9): a team, role, member or emergency type used by an SOS that is not closed
     * cannot be deleted or changed. Returns the refusal message, or null when it is free to change.
     */
    private function usedByOpenSos(string $kind, $id): ?string
    {
        $rid = $this->resort->resort_id;
        $open = SOSHistoryModel::where('resort_id', $rid)->whereNotIn('status', Common::sosClosedStatuses())->pluck('id');
        if ($open->isEmpty()) return null;
        $dispatchedTeams = DB::table('child_sos_history')->whereIn('sos_history_id', $open)->select('team_id');
        $used = match ($kind) {
            'type'   => SOSHistoryModel::whereIn('id', $open)->where('emergency_id', $id)->exists(),
            'team'   => DB::table('child_sos_history')->whereIn('sos_history_id', $open)->where('team_id', $id)->exists(),
            'role'   => SOSTeamMemeberModel::where('resort_id', $rid)->where('role_id', $id)->whereIn('team_id', $dispatchedTeams)->exists(),
            'member' => SOSTeamMemeberModel::where('resort_id', $rid)->where('id', $id)->whereIn('team_id', $dispatchedTeams)->exists(),
        };
        return $used ? 'This ' . ($kind === 'type' ? 'emergency type' : $kind) . ' is in use by an SOS that is still open. Change it after the SOS is closed.' : null;
    }
    /** Audit run-5: null when every posted employee / SOS role / SOS team id belongs to this resort, else an error message. */
    private function foreignSosIds(array $empIds, array $roleIds = [], array $teamIds = []): ?string
    {
        $rid = $this->resort->resort_id;
        $check = function (string $table, array $ids) use ($rid) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
            return count($ids) === DB::table($table)->where('resort_id', $rid)->whereIn('id', $ids)->count();
        };
        // Audit H7: team members are resort_admins ids (the form's option values, sos_team_members.emp_id and the
        // dispatch join all use them) — checking them against employees refused real picks and let stray ids through.
        if (!$check('resort_admins', $empIds)) return 'One or more selected employees are not in this organization.';
        if (!$check('sos_role_management', $roleIds)) return 'One or more selected roles are not in this organization.';
        if (!$check('sos_teams', $teamIds)) return 'The selected team is not in this organization.';
        return null;
    }

    public function index()
    {
        $page_title = "Configuration";
        
        $getMembers = ResortAdmin::where("resort_id",$this->resort->resort_id)
                            ->where("is_employee",'1')
                            ->where("type","sub")
                            ->where("status","active")
                            ->get();
        $Roles = SOSRolesAndPermission::where("resort_id",$this->resort->resort_id)->get();
        $allTeams = SOSTeamManagementModel::where("resort_id",$this->resort->resort_id)->get();
        $siteSettings = ResortSiteSettings::where("resort_id",$this->resort->resort_id)->first();

        // SOS rule 1 (audit C2): approvers are named here (employees.id).
        $approverChoices = Employee::join('resort_admins as ra', 'ra.id', '=', 'employees.Admin_Parent_id')
            ->where('employees.resort_id', $this->resort->resort_id)->where('employees.status', 'Active')
            ->orderBy('ra.first_name')
            ->get(['employees.id', 'employees.Emp_id', 'ra.first_name', 'ra.last_name']);
        $namedApproverIds = DB::table('sos_approvers')->where('resort_id', $this->resort->resort_id)->pluck('employee_id')->map(fn ($id) => (int) $id)->all();

        return view('resorts.SOS.configuration.index', compact('page_title', 'Roles', 'getMembers', 'allTeams', 'siteSettings', 'approverChoices', 'namedApproverIds'));
    }

    /**
     * SOS rules 1-2 (audit C2/H2): save the organization's SOS approvers (all are alerted, the first to act wins)
     * and the escalation delay (minutes before Security staff and the HR head are alerted). An empty list
     * falls back to "Security Manager"-titled employees (Common::sosApproverIds).
     */
    public function SOSApproversStore(Request $request)
    {
        $resort_id = $this->resort->resort_id;
        $validator = Validator::make($request->all(), [
            'approvers' => 'nullable|array',
            'approvers.*' => ['integer', Rule::exists('employees', 'id')->where('resort_id', $resort_id)->where('status', 'Active')],
            'sos_escalation_minutes' => 'required|integer|min:1|max:60',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $new = array_values(array_unique(array_map('intval', $request->approvers ?? [])));
        $old = DB::table('sos_approvers')->where('resort_id', $resort_id)->pluck('employee_id')->map(fn ($id) => (int) $id)->all();

        DB::transaction(function () use ($resort_id, $new, $request) {
            DB::table('sos_approvers')->where('resort_id', $resort_id)->delete();
            $now = now();
            DB::table('sos_approvers')->insert(array_map(fn ($id) => [
                'resort_id' => $resort_id, 'employee_id' => $id, 'created_by' => $this->resort->id, 'created_at' => $now, 'updated_at' => $now,
            ], $new));
            ResortSiteSettings::updateOrCreate(['resort_id' => $resort_id], ['sos_escalation_minutes' => (int) $request->sos_escalation_minutes]);
        });

        try {
            if ($added = array_diff($new, $old)) {
                Common::notifyEmployees($resort_id, array_values($added), 'SOS Approver', 'You have been named an SOS approver. You will be alerted to every SOS raised.', 'SOS');
            }
            if ($removed = array_diff($old, $new)) {
                Common::notifyEmployees($resort_id, array_values($removed), 'SOS Approver', 'You are no longer an SOS approver.', 'SOS');
            }
        } catch (\Throwable $e) {
            \Log::warning('SOS approver notification failed: ' . $e->getMessage());
        }

        return response()->json(['success' => true, 'message' => 'SOS approvers saved.'], 200);
    }

    public function EmergencyContactsStore(Request $request)
    {
        $resort_id = $this->resort->resort_id;

        $validator = Validator::make($request->all(), [
            // Audit L4: a dialable number only (digits, optional leading +, spaces/dashes/brackets).
            'emergency_police_number' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9][0-9 \-()]{1,19}$/'],
            'emergency_fire_number' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9][0-9 \-()]{1,19}$/'],
            'emergency_mndf_number' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9][0-9 \-()]{1,19}$/'],
        ], [
            'regex' => 'Enter a phone number (digits, +, spaces or dashes only).',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        ResortSiteSettings::updateOrCreate(
            ['resort_id' => $resort_id],
            [
                'emergency_police_number' => $request->emergency_police_number,
                'emergency_fire_number' => $request->emergency_fire_number,
                'emergency_mndf_number' => $request->emergency_mndf_number,
            ]
        );

        $this->notifySosConfig([], 'SOS Emergency Contacts Updated', 'The organization emergency contact numbers (police / fire / MNDF) have been updated.');

        return response()->json([
            'success' => true,
            'message' => 'Emergency contact numbers updated successfully',
        ], 200);
    }

    public function SOSRolesAndPermissionStore(Request $request)
    {
        $resort_id = $this->resort->resort_id;
        $validator = Validator::make($request->all(), [
            'sos' => 'required|array|min:1',
            'sos.*.role_name' => ['required', 'string', 'max:255'],
            'sos.*.role_name.*' => ['required', 'distinct'],

            // Was both keyed 'sos.*.assign_permission.*' — a PHP array
            // literal can't hold the same key twice, so the second
            // (per-element 'string') silently overwrote the first
            // (array-level required|array|min:1), which never actually
            // validated. The array-level rule needs no trailing '.*'.
            'sos.*.assign_permission' => 'required|array|min:1',
            'sos.*.assign_permission.*' => 'string'

            // Custom Rule to ensure uniqueness for each role and permission
        ], [
            'sos.*.role_name.required' => 'Please Enter Role Name.',
            'sos.*.role_name.*.required' => 'Role Name is required.',
            'sos.*.role_name.*.distinct' => 'Duplicate Role Name are not allowed.',

            'sos.*.assign_permission.required' => 'Please select at least one Permission.',
            'sos.*.assign_permission.*.required' => 'Each Permission is required.'
        ]);

        $validator->after(function ($validator) use ($request, $resort_id) {

            foreach ($request->sos as $index => $value) {
        
                if ($value) {
                    $exists = DB::table('sos_role_management')
                        ->where('resort_id', $resort_id)
                        ->where('name', $value['role_name'])
                        ->exists();
        
                    if ($exists) {
                        $validator->errors()->add("role_name.$index", "This Role is already exists for this organization.");
                    }
                }
            }
        });
        
       
        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }
        
        DB::beginTransaction();
        try
        {
            foreach($request->sos as $ak=>$val)
            {
                $permission = implode(',', $val['assign_permission']);
                SOSRolesAndPermission::create(
                    [
                        'resort_id'=>$resort_id,
                        'name'=>$val['role_name'],
                        'permission'=>$permission
                    ]
                );
            }
       
            DB::commit();
            $this->notifySosConfig([], 'SOS Role Created', 'New SOS role(s) have been created: ' . collect($request->sos)->pluck('role_name')->implode(', ') . '.');
            return response()->json([
                'success' => true,
                'message' => 'SOS Roles and Permission Create Successfully',
            ], 200);
        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Create SOS Roles and Permission'], 500);
        }
    }

    public function SOSTeamStore(Request $request)
    {
        $resort_id = $this->resort->resort_id;
        
        $validator = Validator::make($request->all(), [
            'employee' => 'required|array|min:1',
            'team_name' => [
                'required',
                Rule::unique('sos_teams', 'name')->where(function ($query) use ($resort_id) {
                    return $query->where('resort_id', $resort_id);
                })
            ],
            'employee.*.team_member' => 'required|array|min:1', // expects array of IDs
            'employee.*.member_role' => 'required',
            'description' => ['required', 'string'],
        ], [
            'team_name.required' => 'The Team Name field is required.',
            'employee.*.team_member.required' => 'Please select at least one Employee.',
            'employee.*.team_member.*.required' => 'Each Employee is required.',
            'employee.*.member_role.required' => 'Please select at least one Role.',
            'employee.*.member_role.*.required' => 'Each Role is required.',
            'description.required' => 'The Description field is required.',
        ]);

        $validator->after(function ($validator) use ($request, $resort_id) {
            // Audit run-5: member and role ids must be this resort's (a foreign employee id put them on our SOS team).
            if ($msg = $this->foreignSosIds(
                collect($request->employee ?? [])->pluck('team_member')->flatten()->all(),
                collect($request->employee ?? [])->pluck('member_role')->flatten()->all()
            )) {
                $validator->errors()->add('employee', $msg);
                return;
            }
            $pairs = [];
            foreach ((array) $request->employee as $index => $employeeData) {
                $role = $employeeData['member_role'] ?? null;
                $members = $employeeData['team_member'] ?? [];
                if (!is_array($members)) {
                    $members = [$members];
                }
                foreach ($members as $member) {
                    if ($role) {
                        $pair = $member . '-' . $role;
                        if (in_array($pair, $pairs)) {
                            $validator->errors()->add('team_member.' . $index, 'Duplicate employee-role pair found: ' . $pair);
                        } else {
                            $pairs[] = $pair;
                        }
                    }
                    if ($role) {
                        $exists = DB::table('sos_teams as t1')->join('sos_team_members as t2', 't1.id', '=', 't2.team_id')
                            ->where('t1.resort_id', $resort_id)
                            ->where('t2.emp_id', $member)
                            ->where('t2.role_id', $role)
                            ->where('t1.name', $request->team_name)
                            ->exists();
                        if ($exists) {
                            $validator->errors()->add("team_member.$index", "This team member-role already exists for this organization.");
                        }
                    }
                }
            }
        });
        
        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }
    
        DB::beginTransaction();
        try
        {
            $teamExists = DB::table('sos_teams')
                        ->where('resort_id', $resort_id)
                        ->where('name', $request->team_name)
                        ->get();
            
            $insertedId = "";
            
            if (!$teamExists->isEmpty()) {
                $insertedId = $teamExists[0]->id;
            } else {
                $insert = SOSTeamManagementModel::create(
                    [
                        'resort_id'=>$resort_id,
                        'name'=>$request->team_name,
                        'description'=>strip_tags($request->description)
                        ]
                    );
                $insertedId = $insert->id;
            }
            
            $assignedEmpIds = [];
            if ($insertedId) {
                foreach($request->employee as $block) {
                    $roleId = $block['member_role'];
                    $members = $block['team_member'];
                    if (!is_array($members)) {
                        $members = [$members];
                    }
                    foreach ($members as $memberId) {
                        SOSTeamMemeberModel::create([
                            'resort_id' => $resort_id,
                            'team_id' => $insertedId,
                            'emp_id' => $memberId,
                            'role_id' => $roleId
                        ]);
                        $assignedEmpIds[] = $memberId;
                    }
                }
            }

            DB::commit();

            try {
                $recipientIds = array_merge($this->employeeIdsForAdmins($assignedEmpIds), Common::getResortGmEmployeeIds($resort_id));
                Common::notifyEmployees(
                    $resort_id,
                    $recipientIds,
                    'SOS Team Assignment',
                    'You have been assigned to the SOS team "' . $request->team_name . '".',
                    'SOS',
                    $insertedId
                );
            } catch (\Exception $e) {
                \Log::warning('SOS team assignment notification failed: ' . $e->getMessage());
            }

            return response()->json([
                'success' => true,
                'message' => 'SOS Team Create Successfully',
            ], 200);
        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Create SOS Team'], 500);
        }
    }

    public function IndexSOSRolesAndPermission(Request $request)
    {
        $page_title = "SOS Roles And Permissions";
        $SOSRolesAndPermissions = SOSRolesAndPermission::where('resort_id', $this->resort->resort_id)->get();
        $sosAssignPermissions = config('settings.sosAssignPermissions');

        if ($request->ajax()) {
            return datatables()->of($SOSRolesAndPermissions)
                ->addColumn('assigned_permission', function ($row) use ($sosAssignPermissions) {
                    // Handle both array and comma-separated string
                    $ids = is_array($row->permission) ? $row->permission : explode(',', $row->permission);
                    $names = [];
                    foreach ($ids as $id) {
                        $id = trim($id);
                        if (isset($sosAssignPermissions[$id])) {
                            $names[] = $sosAssignPermissions[$id];
                        }
                    }
                    return implode(', ', $names);
                })
                ->addColumn('Action', function ($row) {
                    $id = base64_encode($row->id);
                    // Pass permission IDs as JSON for JS edit
                    $permissionIds = is_array($row->permission) ? $row->permission : explode(',', $row->permission);
                    return '
                        <div  class="d-flex align-items-center">
                            <a href="javascript:void(0)" class="btn-tableIcon btnIcon-yellow me-1 edit-row-btn" 
                            data-role_name ="' . $row->name . '"  
                            data-id="' . e($id) . '"
                            data-assign_permission=\'' . json_encode($permissionIds) . '\'
                            >
                                <i class="fa-solid fa-pen-to-square"></i>
                            </a>
                            <a href="javascript:void(0)" class="btn-tableIcon eb-icon-critical delete-row-btn" data-id="' . e($id) . '">
                                <i class="fa-regular fa-trash-can"></i>
                            </a>
                        </div>';
                })
                ->rawColumns(['assigned_permission', 'Action'])
                ->make(true);
        }

        return view('resorts.SOS.configuration.IndexRoleAndPermission', compact('SOSRolesAndPermissions', 'page_title'));
    }

    public function SOSRolesAndPermissionDestory($id)
    {   
        $id = base64_decode($id);
        if ($msg = $this->usedByOpenSos('role', $id)) return response()->json(['success' => false, 'message' => $msg], 422);
        DB::beginTransaction();
        try
        {

            $roleName = SOSRolesAndPermission::where('id', $id)->where('resort_id', $this->resort->resort_id)->value('name');
            $affectedEmpIds = SOSTeamMemeberModel::where('resort_id', $this->resort->resort_id)->where('role_id', $id)->pluck('emp_id')->all();
            $deleted = SOSRolesAndPermission::where("id",$id)->where('resort_id', $this->resort->resort_id)->delete();
            if (!$deleted) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'SOS Role not found.'], 404);
            }

            DB::commit();
            $this->notifySosConfig($affectedEmpIds, 'SOS Role Deleted', 'The SOS role "' . $roleName . '" has been deleted.');
            return response()->json([
                'success' => true,
                'message' => 'SOS Roles And Permission Delete Successfully',
            ], 200);
        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Delete SOS Role'], 500);
        }
    }

    public function SOSRoleAndPerminlineUpdate(Request $request)
    {
 
        $Main_id = (int) base64_decode($request->Main_id);
        $resort_id = $this->resort->resort_id;

        $validator = Validator::make($request->all(), [
            'role_name' => [
                'required',
                Rule::unique('sos_role_management', 'name')->where(function ($query) use ($resort_id, $Main_id,$request) {
                    return $query->where('resort_id', $resort_id);
                })->ignore($Main_id),  
            ],
            'assign_permission' => 'required'
        ], [
            'assign_permission.required' => 'Please Select Permission.',
            'role_name.required' => 'The Role name field is required.',
            'role_name.unique' => 'The Role already exists for this organization.',
        ]);

            if($validator->fails())
            {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors()
                ], 422);
            }
            if ($msg = $this->usedByOpenSos('role', $Main_id)) return response()->json(['success' => false, 'message' => $msg], 422);

    
            DB::beginTransaction();
            try
            {
                $permission = implode(',', $request->assign_permission);
                
                SOSRolesAndPermission::where('resort_id', $this->resort->resort_id)
                ->where('id', $Main_id)
                ->update([
                    'name' => $request->role_name,
                    'permission' => $permission,
                ]);

                DB::commit();

                try {
                    $affectedEmpIds = SOSTeamMemeberModel::where('resort_id', $resort_id)
                        ->where('role_id', $Main_id)
                        ->pluck('emp_id')
                        ->all();
                    $recipientIds = array_merge($this->employeeIdsForAdmins($affectedEmpIds), Common::getResortGmEmployeeIds($resort_id));
                    Common::notifyEmployees(
                        $resort_id,
                        $recipientIds,
                        'SOS Role Permissions Updated',
                        'The permissions for the SOS role "' . $request->role_name . '" have been updated.',
                        'SOS',
                        $Main_id
                    );
                } catch (\Exception $e) {
                    \Log::warning('SOS role permission update notification failed: ' . $e->getMessage());
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Role And Permission Updated Successfully',
                ], 200);
            }
            catch (\Exception $e)
            {
                DB::rollBack();
                \Log::emergency("File: " . $e->getFile());
                \Log::emergency("Line: " . $e->getLine());
                \Log::emergency("Message: " . $e->getMessage());
                return response()->json(['error' => 'Failed to Updated Role And Permission '], 500);
            }
    }

    
    public function IndexSOSTeamManagement(Request $request)
    {
        $page_title="Team Management";

        $query= SOSTeamManagementModel::with(['members', 'members.teamMember'])->where('resort_id',$this->resort->resort_id);
        if ($request->searchTerm) {
            $searchTerm = $request->searchTerm;
            $query->where(function ($q) use ($searchTerm) {
                $q->where('name', 'LIKE', "%{$searchTerm}%")
                ->orWhere('description', 'LIKE', "%{$searchTerm}%")
                ->orWhereHas('members.teamMember', function ($nestedQuery) use ($searchTerm) {
                    $nestedQuery->where(function ($qq) use ($searchTerm) {
                        $qq->where('first_name', 'LIKE', "%{$searchTerm}%")
                            ->orWhere('last_name', 'LIKE', "%{$searchTerm}%")
                            ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", ["%{$searchTerm}%"]);
                    });
                });
            });
        }

        $SOSTeamManagement = $query->get();

        if($request->ajax())
        {
            return datatables()->of($SOSTeamManagement)
            ->addColumn('assigned_employees', function ($row) {
                $employeesImages = '';
                $teamMember = $row->members;
                $count = count($teamMember);
                $displayLimit = 5;
    
                foreach ($teamMember as $index => $p) {
                    $emp = $p->teamMember;
                    if ($emp) {
                        $image = Common::getResortUserPicture($emp->Admin_Parent_id ?? null);
                        if ($index < $displayLimit) {
                            $employeesImages .= '
                                <div class="img-circle" title="' . e($emp->first_name . ' ' . $emp->last_name) . '">
                                    <img src="' . $image . '" alt="' . e($emp->full_name) . '">
                                </div>
                            ';
                        }
                    }
                }
    
                if ($count > $displayLimit) {
                    $employeesImages .= '<div class="num">+' . ($count - $displayLimit) . '</div>';
                }
    
                return '<div class="user-ovImg d-flex">' . $employeesImages . '</div>';
            })
            ->addColumn('Action', function ($row) {
                $id = base64_encode($row->id);
                            return '
                            <div  class="d-flex align-items-center">
                                <a href="' . route('sos.team.detail', e($id)) . '" title="View Team Detail" class="btn-tableIcon btnIcon-blue me-1">
                                    <i class="fa-regular fa-eye"></i>
                                </a>
                                <a href="#editTeam-modal" data-bs-toggle="modal" class="btn-tableIcon btnIcon-yellow me-1 edit-team-btn"
                                data-name ="'.$row->name.'"  
                                data-id="' . e($id) . '"
                                data-description="'.$row->description.'"
                                >
                                    <i class="fa-solid fa-pen-to-square"></i>
                                </a>
                                <a href="javascript:void(0)" class="btn-tableIcon eb-icon-critical delete-row-btn" data-id="' . e($id) . '">
                                    <i class="fa-regular fa-trash-can"></i>
                                </a>
                            </div>';
            })
            ->rawColumns(['assigned_employees','Action'])
            ->make(true);
        }
        $getMembers = ResortAdmin::where("resort_id",$this->resort->resort_id)
                            ->where("is_employee",'1')
                            ->where("type","sub")
                            ->where("status","active")
                            ->get();
        $Roles = SOSRolesAndPermission::where("resort_id",$this->resort->resort_id)->get();

        return view('resorts.SOS.configuration.IndexSOSTeamManagement',compact('SOSTeamManagement','getMembers','Roles','page_title'));
    }
    
    public function SOSTeamManagementDestory($id)
    {   
        $id = base64_decode($id);
        if ($msg = $this->usedByOpenSos('team', $id)) return response()->json(['success' => false, 'message' => $msg], 422);
        DB::beginTransaction();
        try
        {

            $teamName = SOSTeamManagementModel::where('id', $id)->where('resort_id', $this->resort->resort_id)->value('name');
            $affectedEmpIds = $this->sosTeamMemberIds([$id]);
            $team = SOSTeamManagementModel::where("id",$id)->where('resort_id', $this->resort->resort_id)->delete();
            if (!$team) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'SOS Team not found.'], 404);
            }

            if ($team) {
                SOSTeamMemeberModel::where("team_id",$id)->delete();
            }
            
            DB::commit();
            $this->notifySosConfig($affectedEmpIds, 'SOS Team Deleted', 'The SOS team "' . $teamName . '" has been deleted.');
            return response()->json([
                'success' => true,
                'message' => 'SOS Team Delete Successfully',
            ], 200);
        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Delete SOS Team'], 500);
        }
    }

    
    public function SOSTeamManagementinlineUpdate(Request $request)
    {
 
        $Main_id = (int) base64_decode($request->Main_id);
        $resort_id = $this->resort->resort_id;

        $validator = Validator::make($request->all(), [
            'team_name' => [
                'required',
                Rule::unique('sos_teams', 'name')->where(function ($query) use ($resort_id, $Main_id,$request) {
                    return $query->where('resort_id', $resort_id);
                })->ignore($Main_id),  
            ],
            'description' => 'required'
        ], [
            'description.required' => 'Please Enter Description.',
            'team_name.required' => 'The team name field is required.',
            'team_name.unique' => 'The team already exists for this organization.',
        ]);

            if($validator->fails())
            {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors()
                ], 422);
            }
            if ($msg = $this->usedByOpenSos('team', $Main_id)) return response()->json(['success' => false, 'message' => $msg], 422);

    
            DB::beginTransaction();
            try
            {
                SOSTeamManagementModel::where('resort_id', $this->resort->resort_id)
                ->where('id', $Main_id)
                ->update([
                    'name' => $request->team_name,
                    'description' => strip_tags($request->description),
                ]);
                
                DB::commit();
                $this->notifySosConfig($this->sosTeamMemberIds([$Main_id]), 'SOS Team Updated', 'The SOS team "' . $request->team_name . '" has been updated.', $Main_id);
                return response()->json([
                    'success' => true,
                    'message' => 'SOS Team Updated Successfully',
                ], 200);
            }
            catch (\Exception $e)
            {
                DB::rollBack();
                \Log::emergency("File: " . $e->getFile());
                \Log::emergency("Line: " . $e->getLine());
                \Log::emergency("Message: " . $e->getMessage());
                return response()->json(['error' => 'Failed to Updated SOS Team '], 500);
            }
    }

    public function team_details($id, Request $request)
    {
        $page_title ='Team Detail';
        $id = base64_decode($id);
        $resort_id = $this->resort->resort_id;

        $team = SOSTeamManagementModel::with(['members', 'members.teamMember'])->where('id',$id)->where('resort_id',$resort_id)->first();
        if(!$team){
            abort(404, 'SOS Team not found.');
        }
        $Roles = SOSRolesAndPermission::where("resort_id",$this->resort->resort_id)->get();
        $getMembers = ResortAdmin::where("resort_id",$this->resort->resort_id)
                            ->where("is_employee",'1')
                            ->where("type","sub")
                            ->where("status","active")
                            ->get();

        return view('resorts.SOS.configuration.SOSTeamDetail',compact('team','Roles','getMembers','page_title'));
    }

    public function get_team_details($id, Request $request)
    {
        $teamExists = SOSTeamManagementModel::where('id', $id)->where('resort_id', $this->resort->resort_id)->exists();
        if (!$teamExists) {
            abort(404, 'SOS Team not found.');
        }

        $team_members = SOSTeamMemeberModel::with(['teamMember', 'memberRole'])->where('team_id',$id)->get();

        if($request->ajax())
        {
            return datatables()->of($team_members)
            ->addColumn('team_member_name', function ($member) {
                return $member->teamMember->first_name." ". $member->teamMember->last_name;
            })
            ->addColumn('member_role', function ($member) {
                return $member->memberRole->name;
            })
            ->addColumn('Action', function ($row) {
                $id = base64_encode($row->id);
                            return '
                            <div  class="d-flex align-items-center">
                                <a href="javascript:void(0)" class="btn-tableIcon btnIcon-yellow me-1 edit-row-btn" 
                                data-member_id ="'.$row->emp_id.'"  
                                data-role_id ="'.$row->role_id.'"  
                                data-id="' . e($id) . '"
                                >
                                    <i class="fa-solid fa-pen-to-square"></i>
                                </a>
                                <a href="javascript:void(0)" class="btn-tableIcon eb-icon-critical delete-row-btn" data-id="' . e($id) . '">
                                    <i class="fa-regular fa-trash-can"></i>
                                </a>
                            </div>';
            })
            ->rawColumns(['team_member_name','member_role','Action'])
            ->make(true);
        }
    }

    
    public function SOSTeamMemberDestory($id)
    {   
        $id = base64_decode($id);
        if ($msg = $this->usedByOpenSos('member', $id)) return response()->json(['success' => false, 'message' => $msg], 422);
        DB::beginTransaction();
        try
        {
            $removedMember = SOSTeamMemeberModel::where('id', $id)->where('resort_id', $this->resort->resort_id)->first();
            $team = SOSTeamMemeberModel::where("id",$id)->where('resort_id', $this->resort->resort_id)->delete();
            if (!$team) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'SOS Team Member not found.'], 404);
            }

            DB::commit();
            if ($removedMember) {
                $this->notifySosConfig([$removedMember->emp_id], 'Removed from SOS Team', 'You have been removed from an SOS team.', $removedMember->team_id);
            }
            return response()->json([
                'success' => true,
                'message' => 'SOS Team Member Delete Successfully',
            ], 200);
        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Delete SOS Team Member'], 500);
        }
    }

    public function SOSTeamMemberinlineUpdate(Request $request)
    {
        $Main_id = (int) base64_decode($request->Main_id);

        $validator = Validator::make($request->all(), [
            'member_id' => [
                'required' 
            ],
            'role_id' => 'required'
        ], [
            'role_id.required' => 'Please select role.',
            'member_id.required' => 'The assigned member field is required.',
        ]);

        $validator->after(function ($validator) use ($request, $Main_id) {
            if ($msg = $this->foreignSosIds([$request->member_id], [$request->role_id], array_filter([$request->team_id]))) { // audit run-5
                $validator->errors()->add('member_id', $msg);
                return;
            }
            if ($request->role_id && $request->member_id) {

                $exists = SOSTeamMemeberModel::where('emp_id', $request->member_id) 
                        ->where('role_id', $request->role_id)
                        ->where('team_id', $request->team_id)
                        ->where('id', '!=', $Main_id)
                        ->exists();
    
                if ($exists) {
                    $validator->errors()->add("team_member", "This team already exists for this organization.");
                }
                
            }
        });

        if($validator->fails())
        {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }
        if ($msg = $this->usedByOpenSos('member', $Main_id)) return response()->json(['success' => false, 'message' => $msg], 422);

        DB::beginTransaction();
        try
        {
            $oldEmpId = SOSTeamMemeberModel::where('id', $Main_id)->where('resort_id', $this->resort->resort_id)->value('emp_id');
            $updated = SOSTeamMemeberModel::where('id', $Main_id)
            ->where('resort_id', $this->resort->resort_id)
            ->update([
                'emp_id' => $request->member_id,
                'role_id' => $request->role_id,
            ]);
            if (!$updated) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'SOS Team Member not found.'], 404);
            }

            DB::commit();
            $this->notifySosConfig(array_filter([$oldEmpId, $request->member_id]), 'SOS Team Assignment Updated', 'Your SOS team assignment has been updated.', $request->team_id);
            return response()->json([
                'success' => true,
                'message' => 'SOS Team Member Updated Successfully',
            ], 200);
        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Updated SOS Team Member'], 500);
        }
    }
    
    public function getTeamData($id)
    {
        $id = base64_decode($id);

        $team = SOSTeamManagementModel::with(['members','members.teamMember'])->where('resort_id', $this->resort->resort_id)->findOrFail($id);

        $allEmployees = ResortAdmin::where("resort_id",$this->resort->resort_id)
                            ->where("is_employee",'1')
                            ->where("type","sub")
                            ->where("status","active")
                            ->get();
        $allRoles = SOSRolesAndPermission::where("resort_id",$this->resort->resort_id)->get();

        return response()->json([
            'id' => $team->id,
            'name' => $team->name,
            'description' => $team->description,
            'members' => $team->members->map(function ($member) {
                return [
                    'team_member_id' => $member->emp_id,
                    'team_member_name' => $member->teamMember->first_name . ' ' . $member->teamMember->last_name,
                    'member_role' => $member->role_id,
                ];
            }),
            'all_employees' => $allEmployees->map(function ($emp) {
                return [
                    'id' => $emp->id,
                    'name' => $emp->first_name . ' ' . $emp->last_name
                ];
            }),
            'all_roles' => $allRoles->map(function ($role) {
                return [
                    'id' => $role->id,
                    'name' => $role->name
                ];
            }),
        ]);
    }

    public function update_team_details(Request $request, $id)
    {   
        $resort_id = $this->resort->resort_id;
        $validator = Validator::make($request->all(), [
            'employee' => 'required|array|min:1',
            'team_name' => [
                'required',
                Rule::unique('sos_teams', 'name')->where(function ($query) use ($resort_id, $id, $request) {
                    return $query->where('resort_id', $resort_id);
                })->ignore($id),
            ],
            'employee.*.team_member' => 'required|array|min:1', // expects array of IDs
            'employee.*.member_role' => 'required',
            'description' => 'required|string',
        ], [
            'team_name.required' => 'The Team Name field is required.',
            'employee.*.team_member.required' => 'Please select at least one Employee.',
            'employee.*.team_member.*.required' => 'Each Employee is required.',
            'employee.*.member_role.required' => 'Please select at least one Role.',
            'employee.*.member_role.*.required' => 'Each Role is required.',
            'description.required' => 'The Description field is required.',
        ]);

        $validator->after(function ($validator) use ($request, $resort_id, $id) {
            // Audit run-5: member and role ids must be this resort's (a foreign employee id put them on our SOS team).
            if ($msg = $this->foreignSosIds(
                collect($request->employee ?? [])->pluck('team_member')->flatten()->all(),
                collect($request->employee ?? [])->pluck('member_role')->flatten()->all()
            )) {
                $validator->errors()->add('employee', $msg);
                return;
            }
            $pairs = [];
            foreach ($request->employee as $index => $employeeData) {
                $role = $employeeData['member_role'] ?? null;
                $members = $employeeData['team_member'] ?? [];
                if (!is_array($members)) {
                    $members = [$members];
                }
                foreach ($members as $member) {
                    if ($role) {
                        $pair = $member . '-' . $role;
                        if (in_array($pair, $pairs)) {
                            $validator->errors()->add('team_member.' . $index, 'Duplicate employee-role pair found: ' . $pair);
                        } else {
                            $pairs[] = $pair;
                        }
                    }
                    if ($role) {
                        $exists = DB::table('sos_teams as t1')->join('sos_team_members as t2', 't1.id', '=', 't2.team_id')
                            ->where('t1.resort_id', $resort_id)
                            ->where('t2.emp_id', $member)
                            ->where('t2.role_id', $role)
                            ->where('t1.name', $request->team_name)
                            ->where('t1.id', '!=', $id)
                            ->exists();
                        if ($exists) {
                            $validator->errors()->add("team_member.$index", "This team member-role already exists for this organization.");
                        }
                    }
                }
            }
        });

        if($validator->fails())
        {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }
        if ($msg = $this->usedByOpenSos('team', $id)) return response()->json(['success' => false, 'message' => $msg], 422);

        DB::beginTransaction();
        try
        {
            $SOSTeamExists = SOSTeamManagementModel::where('resort_id', $resort_id)->find($id);
            if (!$SOSTeamExists) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'SOS Team not found.'], 404);
            }
            if ($SOSTeamExists) {
                SOSTeamManagementModel::where('id', $id)
                    ->where('resort_id', $resort_id)
                    ->update([
                        'name' => $request->team_name,
                        'description' => strip_tags($request->description),
                    ]);

                $affectedEmpIds = $this->sosTeamMemberIds([$id]);
                SOSTeamMemeberModel::where("team_id", $id)->where('resort_id', $resort_id)->delete();

                foreach($request->employee as $block) {
                    $roleId = $block['member_role'];
                    $members = $block['team_member'];
                    if (!is_array($members)) {
                        $members = [$members];
                    }
                    foreach ($members as $memberId) {
                        SOSTeamMemeberModel::create([
                            'resort_id' => $resort_id,
                            'team_id' => $id,
                            'emp_id' => $memberId,
                            'role_id' => $roleId
                        ]);
                        $affectedEmpIds[] = $memberId;
                    }
                }
            }
            
            DB::commit();
            $this->notifySosConfig($affectedEmpIds, 'SOS Team Updated', 'The SOS team "' . $request->team_name . '" has been updated.', $id);
            return response()->json([
                'success' => true,
                'message' => 'SOS Team Updated Successfully',
            ], 200);
        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json([
                'error' => 'Failed to update SOS Team',
                'message' => $e->getMessage()
            ], 500);
        }

    }
    public function SOSEmergencyTypeStore(Request $request)
    {
        $resort_id = $this->resort->resort_id;

        $validator = Validator::make($request->all(), [
            'emergency_name' => [
                'required',
                'max:50',
                Rule::unique('sos_emergency_types', 'name')->where(function ($query) use ($resort_id) {
                    return $query->where('resort_id', $resort_id);
                })
            ],
            'description' => ['required', 'string'],
            'assign_default_team' => 'required|array|min:1',
            'assign_default_team.*' => ['required', 'integer', Rule::exists('sos_teams', 'id')->where('resort_id', $resort_id)],
        ], [
            'emergency_name.required' => 'The Emergency Type field is required.',
            'assign_default_team.required' => 'Please select at least one team.',
            'assign_default_team.*.required' => 'Please select at least one team.',
            'description.required' => 'The Description field is required.',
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
            $customFields = [];
            if ($request->has('custom_field_names') && $request->has('custom_field_values')) {
                foreach ($request->input('custom_field_names') as $index => $name) {
                    if (!empty($name)) {
                        $customFields[] = [
                            'name' => $name,
                            'value' => $request->input('custom_field_values')[$index],
                        ];
                    }
                }
            }

            // Store team IDs as JSON array
            $insert = SOSEmergencyTypesModel::create([
                'resort_id' => $resort_id,
                'name' => $request->emergency_name,
                'description' => strip_tags($request->description),
                'custom_fields' => json_encode($customFields)
            ]);

            // Insert into sos_child_emergency_types for each selected team
            if ($insert && !empty($request->assign_default_team)) {
                foreach ($request->assign_default_team as $teamId) {
                    SOSChildEmergencyType::create([
                        'emergency_id' => $insert->id,
                        'team_id' => $teamId,
                    ]);
                }
            }

            DB::commit();
            $this->notifySosConfig($this->sosTeamMemberIds($request->assign_default_team), 'SOS Emergency Type Created', 'A new SOS emergency type "' . $request->emergency_name . '" has been assigned to your team.', $insert->id);
            return response()->json([
                'success' => true,
                'message' => 'SOS Emergency Type Create Successfully',
            ], 200);
        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Create SOS Emergency Type'], 500);
        }
    }

    public function IndexSOSEmergencyTypes(Request $request)
    {
        $page_title = "Emergency Types";

        $query = SOSEmergencyTypesModel::with(['assignedTeams.team'])->where('resort_id', $this->resort->resort_id);
        if ($request->searchTerm) {
            $searchTerm = $request->searchTerm;
            $query->where(function ($q) use ($searchTerm) {
                $q->where('name', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('description', 'LIKE', "%{$searchTerm}%")
                    ->orWhereHas('assignedTeams.team', function ($teamQuery) use ($searchTerm) {
                        $teamQuery->where('name', 'LIKE', "%{$searchTerm}%");
                    });
            });
        }

        $SOSEmergencyTypes = $query->get();

        if ($request->ajax()) {
            return datatables()->of($SOSEmergencyTypes)
                ->addColumn('assigned_default_team', function ($row) {
                    // Get all assigned team names as comma separated
                    $teamNames = $row->assignedTeams->map(function ($assignedTeam) {
                        return $assignedTeam->team ? $assignedTeam->team->name : '';
                    })->filter()->toArray();
                    return implode(', ', $teamNames);
                })
                ->addColumn('Action', function ($row) {
                    $id = base64_encode($row->id);
                    $custom_fields = json_decode($row->custom_fields, true) ?? [];

                    return '
                    <div  class="d-flex align-items-center">
                        <a href="#editEmergencyType-modal" data-bs-toggle="modal" class="btn-tableIcon btnIcon-yellow me-1 edit-emergency-btn" 
                        data-name ="' . $row->name . '"  
                        data-id="' . e($id) . '"
                        data-description="' . $row->description . '"
                        data-assigned_default_team="' . htmlspecialchars(json_encode($row->assignedTeams->pluck('team_id')->toArray()), ENT_QUOTES, 'UTF-8') . '"
                        data-custom_fields="' . e(json_encode($custom_fields)) . '"
                        >
                            <i class="fa-solid fa-pen-to-square"></i>
                        </a>
                        <a href="javascript:void(0)" class="btn-tableIcon eb-icon-critical delete-row-btn" data-id="' . e($id) . '">
                            <i class="fa-regular fa-trash-can"></i>
                        </a>
                    </div>';
                })
                ->rawColumns(['Action'])
                ->make(true);
        }

        $allTeams = SOSTeamManagementModel::where("resort_id", $this->resort->resort_id)->get();

        return view('resorts.SOS.configuration.IndexEmergencyTypes', compact('SOSEmergencyTypes', 'allTeams', 'page_title'));
    }

    public function SOSEmergencyTypesDestory($id)
    {   
        $id = base64_decode($id);
        if ($msg = $this->usedByOpenSos('type', $id)) return response()->json(['success' => false, 'message' => $msg], 422);
        // SOS rule 8 (audit H10): incident records are kept 7 years and point at their type — a type with any
        // history (archived included) cannot be deleted.
        if (SOSHistoryModel::withTrashed()->where('resort_id', $this->resort->resort_id)->where('emergency_id', $id)->exists()) {
            return response()->json(['success' => false, 'message' => 'This emergency type has SOS history and cannot be deleted. Rename it instead.'], 422);
        }
        DB::beginTransaction();
        try
        {
            $typeName = SOSEmergencyTypesModel::where('id', $id)->where('resort_id', $this->resort->resort_id)->value('name');
            $affectedEmpIds = $this->sosTeamMemberIds(SOSChildEmergencyType::where('emergency_id', $id)->pluck('team_id')->all());
            $deleted = SOSEmergencyTypesModel::where("id",$id)->where('resort_id', $this->resort->resort_id)->delete();
            if (!$deleted) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'SOS Emergency Type not found.'], 404);
            }

            DB::commit();
            $this->notifySosConfig($affectedEmpIds, 'SOS Emergency Type Deleted', 'The SOS emergency type "' . $typeName . '" has been deleted.');
            return response()->json([
                'success' => true,
                'message' => 'SOS Emergency Type Delete Successfully',
            ], 200);
        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Delete SOS Emergency Type'], 500);
        }
    }

    public function updateEmergencyTypes(Request $request, $id)
    {   
        $id = base64_decode($id);
        $resort_id = $this->resort->resort_id;
        
        $validator = Validator::make($request->all(), [
            'emergency_name' => [
                'required',
                'max:50',
                Rule::unique('sos_emergency_types', 'name')->where(function ($query) use ($resort_id) {
                    return $query->where('resort_id', $resort_id);
                })->ignore($id),
            ],
            'description' => ['required', 'string'],
            'assign_default_team' => 'required|array|min:1',
            'assign_default_team.*' => ['required', 'integer', Rule::exists('sos_teams', 'id')->where('resort_id', $resort_id)],
        ], [
            'emergency_name.required' => 'The Emergency Type field is required.',
            'assign_default_team.required' => 'Please select at least one team.',
            'assign_default_team.*.required' => 'Please select at least one team.',
            'description.required' => 'The Description field is required.',
        ]);
        
        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }
        if ($msg = $this->usedByOpenSos('type', $id)) return response()->json(['success' => false, 'message' => $msg], 422);

        DB::beginTransaction();
        try
        {
            $SOSEmergencyExists = SOSEmergencyTypesModel::where('resort_id', $resort_id)->find($id);
            if (!$SOSEmergencyExists) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'SOS Emergency Type not found.'], 404);
            }
            if ($SOSEmergencyExists) {
                $customFields = [];
                if ($request->has('custom_field_names') && $request->has('custom_field_values')) {
                    foreach ($request->input('custom_field_names') as $index => $name) {
                        if (!empty($name)) {
                            $customFields[] = [
                                'name' => $name,
                                'value' => $request->input('custom_field_values')[$index],
                            ];
                        }
                    }
                }
                SOSEmergencyTypesModel::where('id', $id)
                ->where('resort_id', $resort_id)
                ->update([
                    'name' => $request->emergency_name,
                    'description' => strip_tags($request->description),
                    'custom_fields' => json_encode($customFields)
                ]);

                // Remove old assigned teams
                $oldTeamIds = SOSChildEmergencyType::where('emergency_id', $id)->pluck('team_id')->all();
                SOSChildEmergencyType::where('emergency_id', $id)->delete();

                // Insert new assigned teams
                if (!empty($request->assign_default_team)) {
                    foreach ($request->assign_default_team as $teamId) {
                        SOSChildEmergencyType::create([
                            'emergency_id' => $id,
                            'team_id' => $teamId,
                        ]);
                    }
                }
            }
            
            DB::commit();
            $this->notifySosConfig($this->sosTeamMemberIds(array_merge($oldTeamIds, $request->assign_default_team)), 'SOS Emergency Type Updated', 'The SOS emergency type "' . $request->emergency_name . '" has been updated.', $id);
            return response()->json([
                'success' => true,
                'message' => 'SOS Emergency Type Updated Successfully',
            ], 200);
        }
        catch (\Exception $e)
        {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to Update SOS Emergency Type'], 500);
        }
    }

    private function sosTeamMemberIds(array $teamIds): array
    {
        return SOSTeamMemeberModel::where('resort_id', $this->resort->resort_id)
            ->whereIn('team_id', $teamIds)->pluck('emp_id')->all();
    }

    /** Team members are stored as resort_admins ids; notifications need this organization's employees.id (audit H8). */
    private function employeeIdsForAdmins(array $adminIds): array
    {
        $adminIds = array_values(array_unique(array_filter(array_map('intval', $adminIds))));
        return $adminIds ? Employee::where('resort_id', $this->resort->resort_id)->whereIn('Admin_Parent_id', $adminIds)->pluck('id')->map(fn ($id) => (int) $id)->all() : [];
    }

    // Config-change notice to affected team members (resort_admins ids) + resort GM; never breaks the request.
    private function notifySosConfig(array $adminIds, string $title, string $message, $requestId = null): void
    {
        try {
            $resort_id = $this->resort->resort_id;
            Common::notifyEmployees($resort_id, array_merge($this->employeeIdsForAdmins($adminIds), Common::getResortGmEmployeeIds($resort_id)), $title, $message, 'SOS', $requestId);
        } catch (\Throwable $e) {
            \Log::warning('SOS config notification failed: ' . $e->getMessage());
        }
    }

}

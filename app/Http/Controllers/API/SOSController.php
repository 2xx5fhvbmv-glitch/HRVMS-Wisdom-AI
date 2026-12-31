<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Auth;
use App\Models\SOSEmergencyTypesModel;
use App\Models\SOSHistoryModel;
use App\Models\SosHistoryEmployeeStatus;
use App\Models\SOSTeamManagementModel;
use App\Models\SOSTeamMemeberModel;
use App\Models\ChildSosHistory;
use App\Models\SosTeamMemberActivity;
use App\Models\Employee;
use App\Models\ChildSOSHistoryStatus;
use App\Models\SOSRolesAndPermission;
use App\Models\SOSChildEmergencyType;
use App\Models\ResortSiteSettings;
use Illuminate\Support\Facades\Http;
use App\Helpers\Common;
use GuzzleHttp\Client;
use Carbon\Carbon;
use Validator;
use DB;

class SOSController extends Controller
{
    protected $user;
    protected $resort_id;
    protected $underEmp_id = [];

    public function __construct()
    {
        if (Auth::guard('api')->check()) {
            $this->user                                 =   Auth::guard('api')->user();
            $this->resort_id                            =   $this->user->resort_id;
            $this->reporting_to                         =   $this->user->GetEmployee->id;
            $this->underEmp_id                          =   Common::getSubordinates($this->reporting_to);
        }
    }

    public function getEmergencyTypes()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $SOSEmergencyTypesModel                      =   SOSEmergencyTypesModel::where('resort_id',$this->resort_id)
                                                                ->get();

            if (!$SOSEmergencyTypesModel) {
                return response()->json(['status' => false, 'message' => 'SOS Emergency Types not found'], 200);
            }

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  "SOS types retrieved successfully.",
                'data'                                  =>  $SOSEmergencyTypesModel,
            ], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }
    
    public function getEmergencyContacts()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $siteSettings = ResortSiteSettings::where('resort_id', $this->resort_id)->first();

            return response()->json([
                'success' => true,
                'message' => "Emergency contact numbers retrieved successfully.",
                'data' => [
                    'police' => $siteSettings->emergency_police_number ?? null,
                    'fire' => $siteSettings->emergency_fire_number ?? null,
                    'mndf' => $siteSettings->emergency_mndf_number ?? null,
                ],
            ], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function SOSStore(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        
        $validator = Validator::make($request->all(), [
            // A hard requirement on a typed location string blocked every
            // SOS trigger that had real GPS coordinates but an empty
            // location field — exactly backwards for a panic button, where
            // speed matters and lat/long are the authoritative source of
            // location anyway. Only require the text fallback when
            // coordinates genuinely aren't available.
            'location'                                  =>  'nullable|required_without_all:latitude,longitude',
            // Audit M5: a type of this organization and real coordinates only.
            'emergency_id'                              =>  ['required', \Illuminate\Validation\Rule::exists('sos_emergency_types', 'id')->where('resort_id', $this->resort_id)],
            'latitude'                                  =>  'required|numeric|between:-90,90',
            'longitude'                                 =>  'required|numeric|between:-180,180',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }
        
        try {
            // SOS rule 3 (audit H1): one live (approved) SOS per organization; a Pending alert only blocks
            // the same type at the same place (a duplicate), never a different place or type.
            // Locked check + insert in one transaction so two simultaneous triggers can't both pass.
            DB::beginTransaction();
            $existingSos                                =   Common::activeSosForResort($this->resort_id, true)
                                                            ?: (filled($request->location)
                                                                ? SOSHistoryModel::where('resort_id', $this->resort_id)->where('status', 'Pending')
                                                                    ->where('emergency_id', $request->emergency_id)->where('location', $request->location)
                                                                    ->lockForUpdate()->first()
                                                                : null);
            if ($existingSos) {
                DB::rollBack();
                return response()->json([
                    'success'                           =>  false,
                    'code'                              =>  'SOS_ALREADY_ACTIVE',
                    'message'                           =>  $existingSos->status === 'Pending'
                                                            ? 'The same alert was already raised here and is waiting for an approver.'
                                                            : 'An SOS is already in progress. Please wait until it is closed before raising a new one.',
                    'data'                              =>  ['sos_id' => $existingSos->id, 'status' => $existingSos->status, 'raised_at' => optional($existingSos->created_at)->toDateTimeString()],
                ], 409);
            }

            $SOSHistoryAdd                              =   SOSHistoryModel::create([
                'resort_id'                             =>  $this->resort_id,
                'emergency_id'                          =>  $request->emergency_id,
                'emp_initiated_by'                      =>  $this->user->GetEmployee->id,
                'location'                              =>  $request->location,
                'latitude'                              =>  $request->latitude,
                'longitude'                             =>  $request->longitude,
                'status'                                =>  'Pending',
                'date'                                  =>  Carbon::now()->format('Y-m-d'),
                'time'                                  =>  Carbon::now()->format('H:i:s'),
                'emergency_description'                 =>  $request->emergency_description,
            ]);
            DB::commit();

            // Web dashboard had no way to know a new SOS came in except
            // manually refreshing — see routes/channels.php's
            // resort.{resort_id}.sos authorizer.
            try {
                $emergencyName = SOSEmergencyTypesModel::where('id', $request->emergency_id)->value('name');
                event(new \App\Events\SosTriggered(
                    $this->resort_id,
                    $SOSHistoryAdd->id,
                    $SOSHistoryAdd->status,
                    $emergencyName,
                    $SOSHistoryAdd->location,
                    trim($this->user->first_name . ' ' . $this->user->last_name),
                    Common::getResortUserPicture($this->user->id)
                ));
            } catch (\Throwable $e) {
                \Log::warning('SosTriggered broadcast failed on SOSStore: ' . $e->getMessage());
            }

            // SOS rules 1-2 (audit C2): every named approver gets the alert (first to act wins). With nobody
            // named, the alert escalates at once to Security staff and the HR head, and the employee is told.
            $approverIds                                 =   Common::sosApproverIds($this->resort_id);
            $title                                       =   "SOS Alert";
            $body                                        =   "SOS Alert!\n"
                                                            . "Name: " . $this->user->first_name . ' ' . $this->user->last_name . "\n"
                                                            . "Date: " . Common::formatDate(Carbon::now()) . "\n"
                                                            . "Time: " . Common::formatDisplayTime(Carbon::now()) . "\n"
                                                            . "Location: " . $request->location . "\n"
                                                            . "Please respond immediately!";
            $noApprover                                  =   empty($approverIds);
            try {
                if ($noApprover) {
                    $approverIds                         =   array_merge(Common::getResortSecurityEmployeeIds($this->resort_id), Common::sosHrHeadIds($this->resort_id));
                    $SOSHistoryAdd->escalated_at         =   now();
                    $SOSHistoryAdd->save();
                    \Log::warning("SOSStore: no SOS approver for resort_id {$this->resort_id}; SOS #{$SOSHistoryAdd->id} escalated to Security staff and the HR head.");
                }
                $approverIds                             =   array_values(array_diff(array_unique($approverIds), [(int) $this->user->GetEmployee->id]));
                if ($approverIds) {
                    $tokens                              =   Employee::where('resort_id', $this->resort_id)->whereIn('id', $approverIds)->pluck('device_token')->filter()->values()->all();
                    Common::sendPushNotificationForMobile($tokens, $title, $body, 'SOS', 'Pending', 'siren_sound', 'custom_sound_channel', NULL);
                    Common::sendMobileNotification($this->resort_id, 2, null, null, $title, $body, 'SOS', $approverIds, $SOSHistoryAdd->id, false, 'sos-alert-security-manager');
                }
            } catch (\Throwable $e) {
                \Log::warning('SOSStore approver alert failed: ' . $e->getMessage());
            }

            // DB::commit();
            if (!$SOSHistoryAdd) {
                return response()->json(['status' => false, 'message' => 'SOS not added'], 200);
            }
            return response()->json([
                'success'                               =>  true,
                'message'                               =>  $noApprover
                                                            ? "SOS raised. No SOS approver is set up, so Security staff and the HR head have been alerted."
                                                            : "SOS Add Successfully.",
                'data'                                  =>  $SOSHistoryAdd,
            ], 200);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        } 
    }

    public function handleSOSActionWithTeam(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'action'                                    => 'required|in:Drill-Active,Active,Rejected,Drill-Rejected',
            'team_id'                                   => 'required_if:action,Active,Drill-Active|array|nullable', // team_id is required and must be an array if action is Active
            // Audit M6: only this organization's teams can be dispatched.
            'team_id.*'                                 => ['integer', \Illuminate\Validation\Rule::exists('sos_teams', 'id')->where('resort_id', $this->resort_id)],
            'sos_id'                                    => 'required',
            'team_message'                              => 'required_if:action,Active,Drill-Active|nullable|string', // team_message is required only if action is Active
            'rejected_message'                          => 'required_if:action,Rejected,Drill-Rejected|nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }
        $title                                          =   "SOS Alert";
        $moduleName                                     =   'SOS';
        $sound                                          =   'siren_sound';
        $custom_sound_channel                           =   'custom_sound_channel';
        $employee_id                                    =   $this->user->GetEmployee->id;
        $isReject                                       =   in_array($request->action, ['Rejected', 'Drill-Rejected'], true);

        // Audit M6: every write below is one transaction (it was commented out, so a failure part-way left an
        // Active SOS with no team rows); notifications go out only after the commit.
        DB::beginTransaction();
        try {
            $sosHistory                                 =   SOSHistoryModel::where('id',$request->sos_id)
                                                                ->where('resort_id', $this->resort_id)
                                                                ->lockForUpdate()
                                                                ->first();
            // Check if SOS exists
            if (!$sosHistory) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'SOS Not Exist'], 200);
            }

            if (!in_array($sosHistory->status, ['Pending','Drill-Active','Real-Active'], true) || $sosHistory->sos_approved_by) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'SOS Already '.$request->action], 200);
            }

            // SOS rule 2 / N1: the HR head may act once the alert has escalated; named approvers any time.
            if (!Common::isSosApprover($this->user, false) && !$sosHistory->escalated_at) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'This alert is still with the SOS approvers. You can act on it once it has been escalated to you.'], 403);
            }

            // SOS rule 3 (audit H1): one live SOS at a time.
            if (!$isReject && ($live = Common::activeSosForResort($this->resort_id, true)) && (int) $live->id !== (int) $sosHistory->id) {
                DB::rollBack();
                return response()->json([
                    'success'                           =>  false,
                    'code'                              =>  'SOS_ALREADY_ACTIVE',
                    'message'                           =>  'Another SOS (#' . $live->id . ') is live. Close it before approving this one.',
                    'data'                              =>  ['sos_id' => $live->id, 'status' => $live->status, 'raised_at' => optional($live->created_at)->toDateTimeString()],
                ], 409);
            }

            // SOS rule 4 (audit H4): the drill mark is a flag set here (or at classification) and never cleared;
            // the status keeps the phase, and a drill also ends as Drill-Rejected / Drill-Completed.
            $isDrill                                    =   (bool) $sosHistory->is_drill || str_starts_with($request->action, 'Drill-') || $sosHistory->status === 'Drill-Active';
            $sosHistory->is_drill                       =   $isDrill;
            $sosHistory->status                         =   $isReject ? Common::sosClosedStatusFor($sosHistory, true) : ($isDrill ? 'Drill-Active' : 'Active');
            $sosHistory->sos_approved_by                =   $employee_id;
            $sosHistory->sos_approved_time              =   Carbon::now();
            $sosHistory->sos_approved_date              =   Carbon::now()->format('Y-m-d');
            $sosHistory->employee_message               =   $request->employee_message ?? null;
            $sosHistory->team_message                   =   $request->team_message ?? null;
            $sosHistory->rejected_message               =   $request->rejected_message ?? null;
            if ($isReject) {
                $sosHistory->closed_by                  =   $employee_id;
                $sosHistory->closed_at                  =   now();
            }
            $sosHistory->save();

            $getTeamMemeber                             =   collect();
            if (!$isReject) {
                $now                                    =   now();
                // Raw insert: timestamps set explicitly (audit M3 — they were NULL and displayed as "now").
                ChildSOSHistoryStatus::insert([
                    ['sos_history_id' => $sosHistory->id, 'sos_status' => 'sos_activation', 'created_at' => $now, 'updated_at' => $now],
                    ['sos_history_id' => $sosHistory->id, 'sos_status' => 'manager_acknowledgement', 'created_at' => $now, 'updated_at' => $now],
                ]);

                // Insert SosHistoryEmployeeStatus in bulk
                $statusInsertData                       =   Employee::where('resort_id', $this->resort_id)
                                                                ->where('status', 'Active')
                                                                ->select('id', 'latitude', 'longitude')
                                                                ->get()
                                                                ->map(fn ($emp) => [
                                                                    'latitude'          =>  $emp->latitude,
                                                                    'longitude'         =>  $emp->longitude,
                                                                    'sos_history_id'    =>  $sosHistory->id,
                                                                    'emp_id'            =>  $emp->id,
                                                                    'status'            =>  'Unknown',
                                                                    'created_at'        =>  $now,
                                                                    'updated_at'        =>  $now,
                                                                ])->toArray();
                foreach (array_chunk($statusInsertData, 500) as $chunk) {
                    DB::table('sos_history_employee_status')->insert($chunk);
                }

                $teamIds                                =   array_values(array_unique(array_map('intval', $request->team_id ?? [])));
                $getTeamMemeber                         =   SOSTeamMemeberModel::join('resort_admins as ra', 'ra.id', '=', 'sos_team_members.emp_id')
                                                                ->join('employees as e', 'e.Admin_Parent_id', '=', 'ra.id')
                                                                ->whereIn('sos_team_members.team_id', $teamIds)
                                                                ->where('sos_team_members.resort_id', $this->resort_id)
                                                                ->where('e.resort_id', $this->resort_id)
                                                                ->select('e.device_token', 'e.id','e.Emp_id','sos_team_members.team_id', 'ra.id as admin_id')
                                                                ->get();

                $teamHistoryInsertData                  =   [];
                $memberActivityData                     =   [];
                foreach ($teamIds as $teamId) {
                    $teamHistoryInsertData[]            =   ['sos_history_id' => $sosHistory->id, 'team_id' => $teamId, 'created_at' => $now, 'updated_at' => $now];
                    foreach ($getTeamMemeber->where('team_id', $teamId) as $member) {
                        $memberActivityData[]           =   [
                            'sos_history_id'            =>  $sosHistory->id,
                            'team_id'                   =>  $teamId,
                            'emp_id'                    =>  $member->admin_id,
                            'status'                    =>  'Unacknowledged',
                            'created_at'                =>  $now,
                            'updated_at'                =>  $now,
                        ];
                    }
                }
                ChildSosHistory::insert($teamHistoryInsertData);
                if ($memberActivityData) {
                    SosTeamMemberActivity::insert($memberActivityData);
                }

                ChildSOSHistoryStatus::create([
                    'sos_history_id'                    =>  $sosHistory->id,
                    'sos_status'                        =>  'team_notifications_sent',
                ]);
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }

        // ---- Notifications, after the commit; a failure here never undoes the decision. ----
        try {
            $emergencyName                              =   SOSEmergencyTypesModel::where('id', $sosHistory->emergency_id)->value('name');
            // Web dashboard real-time alert — same event as SOSStore(), now
            // reflecting the Approved/Rejected/Dispatched transition.
            try {
                $sosInitiatorName = Employee::join('resort_admins as ra', 'ra.id', '=', 'employees.Admin_Parent_id')
                    ->where('employees.id', $sosHistory->emp_initiated_by)
                    ->select('ra.first_name', 'ra.last_name')
                    ->first();
                event(new \App\Events\SosTriggered(
                    $this->resort_id,
                    $sosHistory->id,
                    $sosHistory->status,
                    $emergencyName,
                    $sosHistory->location,
                    $sosInitiatorName ? trim($sosInitiatorName->first_name . ' ' . $sosInitiatorName->last_name) : null
                ));
            } catch (\Throwable $e) {
                \Log::warning('SosTriggered broadcast failed on handleSOSActionWithTeam: ' . $e->getMessage());
            }

            // Looked up by id, whatever their employment status (an Inactive initiator used to null-crash this).
            $empInitiatedDeviceToken                    =   Employee::where('resort_id', $this->resort_id)
                                                                ->where('id', $sosHistory->emp_initiated_by)
                                                                ->first();
            $actorName                                  =   trim(($this->user->first_name ?? '') . ' ' . ($this->user->last_name ?? ''));

            if ($isReject) {
                $body                                   =   "{$actorName} SOS Rejected";
                if ($empInitiatedDeviceToken) {
                    Common::sendPushNotificationForMobile([$empInitiatedDeviceToken['device_token']], $title, $body, $moduleName, 'Rejected', null, null,NULL);
                    Common::sendMobileNotification($this->resort_id,2,null, null, $title, $body, $moduleName, [$empInitiatedDeviceToken['id']], $sosHistory->id,false,'sos-status-update');
                }
            } else {
                // Audit M2: the real emergency type, not always "Fire".
                $body                                   =   "SOS Active : " . ($emergencyName ?: 'Emergency') . ". Please proceed to the nearest assembly point";
                $deviceTokens                           =   $getTeamMemeber->pluck('device_token')->unique()->filter()->values()->toArray();
                $empIds                                 =   $getTeamMemeber->pluck('id')->unique()->values()->toArray();

                //Send in app and push notification to the team member
                Common::sendPushNotificationForMobile($deviceTokens, $title, $request->team_message, $moduleName,'Active',$sound,$custom_sound_channel,NULL);
                Common::sendMobileNotification($this->resort_id,2,null,null, $title,$request->team_message,$moduleName,$empIds,$sosHistory->id,false,'sos-team-alert');

                //Send in app and push notification to the who initiated the SOS
                if ($empInitiatedDeviceToken) {
                    Common::sendPushNotificationForMobile([$empInitiatedDeviceToken['device_token']], $title, $body, $moduleName,'Active',$sound,$custom_sound_channel,NULL);
                    Common::sendMobileNotification($this->resort_id,2,null,null,$title, $body,$moduleName,[$empInitiatedDeviceToken['id']],$sosHistory->id,false,'sos-status-update');
                }

                // Every other active employee: sent after the response (audit M6), like the all-clear.
                $resortId                               =   $this->resort_id;
                $sosId                                  =   $sosHistory->id;
                $employeeMessage                        =   $request->employee_message ?? 'Please help us, SOS Alert has been raised.';
                dispatch(function () use ($resortId, $employee_id, $sosId, $title, $employeeMessage, $moduleName, $sound, $custom_sound_channel) {
                    $allEmp                             =   Employee::where('resort_id', $resortId)->where('status', 'Active')->where('id', '!=', $employee_id)->get(['id', 'device_token']);
                    Common::sendPushNotificationForMobile($allEmp->pluck('device_token')->filter()->values()->all(), $title, $employeeMessage, $moduleName, 'Active', $sound, $custom_sound_channel, NULL);
                    Common::sendMobileNotification($resortId, 2, null, null, $title, $employeeMessage, $moduleName, $allEmp->pluck('id')->all(), $sosId, false, 'sos-team-alert');
                })->afterResponse();
            }
        } catch (\Throwable $e) {
            \Log::warning('SOS dispatch notifications failed: ' . $e->getMessage());
        }

        return response()->json([
            'success'                                   =>  true,
            'message'                                   =>  "SOS {$request->action} successfully.",
            'data'                                      =>  $sosHistory,
        ], 200);
    }

    public function SOSTeamListing()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $employee_id                                    =  $this->user->GetEmployee->id;
        try {
            $sosTeamData                                =   SOSTeamManagementModel::where('resort_id', $this->resort_id)->get();

            if ($sosTeamData->isEmpty()) {
                return response()->json(['success' => false, 'message' => 'SOS team not found'], 200);
            }
            return response()->json([
                'success'                               =>  true,
                'message'                               =>  "SOS team listing fetched successfully.",
                'data'                                  =>  $sosTeamData,
            ], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function SOSSafeStatus(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator                                      =   Validator::make($request->all(), [
            'sos_history_id'                            =>  'required',
            'status'                                    =>  'required|in:Safe,Unsafe',
            'address'                                   =>  'required',
            'latitude'                                  =>  'required',
            'longitude'                                 =>  'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }
        // Audit C1: the SOS must be this organization's and live — the posted id was trusted, so an employee
        // could write into (and alert the teams of) another organization's SOS, or a closed one.
        $liveSos                                        =   SOSHistoryModel::where('id', $request->sos_history_id)
                                                                ->where('resort_id', $this->resort_id)
                                                                ->first();
        if (!Common::isSosLive($liveSos)) {
            return response()->json(['success' => false, 'message' => 'SOS event not found or no longer active.'], 404);
        }
        try {
            // updateOrCreate, not find-or-404: the row only pre-exists here
            // because handleSOSActionWithTeam() bulk-seeds one per employee
            // who was status='Active' at the moment the SOS was raised. An
            // employee activated afterward (or otherwise missed by that
            // snapshot) has no row yet, so a plain find-or-fail silently
            // 200'd "SOS not found" and never recorded Safe — the employee
            // saw a normal-looking response, but the row stayed at whatever
            // SOSLocationUpdate's own updateOrCreate later created it as
            // (status defaults to 'Unknown'), and employeeOpenSOS/
            // employeeAndTeamLocation never learned they were Safe.
            $sosHistoryEmployeeStatus                   =   SosHistoryEmployeeStatus::updateOrCreate(
                                                                [
                                                                    'sos_history_id'     =>  $request->sos_history_id,
                                                                    'emp_id'             =>  $this->user->GetEmployee->id,
                                                                ],
                                                                [
                                                                    'status'             =>  $request->status,
                                                                    'address'            =>  $request->address,
                                                                    'latitude'           =>  $request->latitude,
                                                                    'longitude'          =>  $request->longitude,
                                                                ]
                                                            );

            // Safe/Unsafe self-report during an active SOS goes to everyone
            // who needs to know: the team dispatched to this incident, HR,
            // Security, and GM. sos_team_member_activity.emp_id is a
            // resort_admins.id (see the identical bridge join at L350-354),
            // so it's routed through employees.Admin_Parent_id before being
            // handed to notifyEmployees(), which requires employees.id.
            try {
                $dispatchedTeamEmpIds                   =   SosTeamMemberActivity::join('resort_admins as ra', 'ra.id', '=', 'sos_team_member_activity.emp_id')
                                                                ->join('employees as e', 'e.Admin_Parent_id', '=', 'ra.id')
                                                                ->where('sos_team_member_activity.sos_history_id', $sosHistoryEmployeeStatus->sos_history_id)
                                                                ->where('e.resort_id', $this->resort_id)
                                                                ->pluck('e.id');

                $recipientIds                           =   $dispatchedTeamEmpIds
                                                                ->merge(Common::getResortHrEmployeeIds($this->resort_id))
                                                                ->merge(Common::getResortSecurityEmployeeIds($this->resort_id))
                                                                ->merge(Common::getResortGmEmployeeIds($this->resort_id))
                                                                ->merge(Common::sosApproverIds($this->resort_id))
                                                                ->unique()
                                                                ->reject(fn ($id) => (int) $id === (int) $this->user->GetEmployee->id)
                                                                ->values()
                                                                ->all();

                if (!empty($recipientIds)) {
                    $employeeName                        =   trim(($this->user->first_name ?? '') . ' ' . ($this->user->last_name ?? ''));
                    $body                                =   "{$employeeName} reported {$request->status} during an active SOS.\nLocation: {$request->address}";

                    Common::notifyEmployees(
                        $this->resort_id,
                        $recipientIds,
                        'SOS Alert',
                        $body,
                        'SOS',
                        $sosHistoryEmployeeStatus->sos_history_id,
                        $request->status === 'Unsafe' ? 'sos-unsafe-status' : 'sos-safe-status'
                    );
                }
            } catch (\Exception $e) {
                \Log::warning('SOS safe-status notification failed: ' . $e->getMessage());
            }

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  "You are marked as {$request->status}. SOS alert successfully updated",
                'data'                                  =>  $sosHistoryEmployeeStatus,
            ], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * Continuous live-location ping during an active SOS. The triggering
     * employee's (and any responding team member's) app calls this on an
     * interval while the event is open; it overwrites the "last known
     * location" already read by employeeAndTeamLocation/showMap/
     * filterMapEmployeeList — no new trail table, those endpoints already
     * render off sos_history_employee_status / sos_team_member_activity's
     * current lat/lng, so updating the same rows in place is all a live
     * map needs. sos_history_id is resort-and-status gated the same way
     * as employeeAndTeamLocation/getTeamAcknowledged (this session's fix
     * pattern) so a ping can never be written into another resort's, or a
     * closed-out, SOS event.
     */
    public function SOSLocationUpdate(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator                                      =   Validator::make($request->all(), [
            'sos_history_id'                            =>  'required',
            'latitude'                                  =>  'required',
            'longitude'                                 =>  'required',
            'address'                                   =>  'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {
            $sosHistory                                 =   SOSHistoryModel::where('id', $request->sos_history_id)
                                                                ->where('resort_id', $this->resort_id)
                                                                ->whereNotIn('status', ['Completed', 'Rejected', 'Drill-Completed', 'Drill-Rejected'])
                                                                ->first();

            if (!$sosHistory) {
                return response()->json(['success' => false, 'message' => 'SOS event not found or no longer active.'], 404);
            }

            $employeeStatus                             =   SosHistoryEmployeeStatus::updateOrCreate(
                                                                [
                                                                    'sos_history_id'     =>  $request->sos_history_id,
                                                                    'emp_id'             =>  $this->user->GetEmployee->id,
                                                                ],
                                                                [
                                                                    'latitude'           =>  $request->latitude,
                                                                    'longitude'          =>  $request->longitude,
                                                                    'address'            =>  $request->address,
                                                                ]
                                                            );

            // Also refresh the caller's team-activity pin if they're a
            // responding team member on this event — employeeAndTeamLocation
            // merges both sources for the live map.
            SosTeamMemberActivity::where('sos_history_id', $request->sos_history_id)
                                                                ->where('emp_id', $this->user->id)
                                                                ->update([
                                                                    'latitude'           =>  $request->latitude,
                                                                    'longitude'          =>  $request->longitude,
                                                                    'address'            =>  $request->address,
                                                                ]);

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  "Location updated successfully.",
                'data'                                  =>  $employeeStatus,
            ], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function employeeAndTeamLocation($sosId)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $sosId                                          =   base64_decode($sosId);
        $employee                                       =   $this->user->GetEmployee;
        // SOS rule 8 (audit M8): positions are seen only by approvers, Security staff, the HR head and the GM.
        // Everyone else — a department HOD or a dispatched responder included — sees only their own entry.
        $canSeePositions                                =   Common::canSeeSosPositions($this->user);

        try {
            // No resort ownership check at all — any authenticated user,
            // any resort, could pull live GPS + name/photo for every
            // employee/SOS-team member tied to another resort's active
            // emergency just by enumerating sos_id.
            $SOSHistoryModel                            =   SOSHistoryModel::where('id', $sosId)
                                                                ->where('resort_id', $this->resort_id)
                                                                // 'Real-Active' (a genuine, non-drill emergency — see
                                                                // drillRealSOS()) was missing from this list, so live
                                                                // location tracking silently refused to show anyone's
                                                                // position for exactly the emergencies where it matters
                                                                // most, returning a misleading "No employee location
                                                                // found" instead.
                                                                ->whereIn('sos_history.status', Common::sosOpenStatuses())
                                                                ->first();


            if (!$SOSHistoryModel) {
                // A Pending SOS has no team or locations until the Security Manager
                // approves it — say so instead of "not found" (mobile QA #15).
                $pending = SOSHistoryModel::where('id', $sosId)->where('resort_id', $this->resort_id)->where('status', 'Pending')->exists();
                return response()->json([
                    'success'                           =>  false,
                    'sos_status'                        =>  $pending ? 'Pending' : null,
                    'message'                           =>  $pending ? 'This SOS is waiting for an SOS approver to approve or reject it.' : 'No employee location found'
                ], 200);
            }

            $sosHistoryEmployeeStatus                   =   SosHistoryEmployeeStatus::join('employees as e', 'sos_history_employee_status.emp_id', '=', 'e.id')
                                                                ->join('resort_admins as ra', 'e.Admin_Parent_id', '=', 'ra.id')
                                                                ->leftJoin('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
                                                                ->where('sos_history_employee_status.sos_history_id', $sosId)
                                                                // ->where('sos_history_employee_status.status', '!=', 'Unknown')
                                                                ->select(
                                                                    'sos_history_employee_status.id',
                                                                    'sos_history_employee_status.sos_history_id',
                                                                    'sos_history_employee_status.emp_id',
                                                                    'sos_history_employee_status.status',
                                                                    'sos_history_employee_status.address',
                                                                    'sos_history_employee_status.latitude',
                                                                    'sos_history_employee_status.longitude',
                                                                    'sos_history_employee_status.updated_at as location_updated_at',
                                                                    'ra.first_name',
                                                                    'ra.last_name',
                                                                    'ra.profile_picture',
                                                                    'e.Admin_Parent_id',
                                                                    'rd.name as department',
                                                                );
                                                                // SO-01 / audit M8: see $canSeePositions above.
                                                                if (!$canSeePositions) {
                                                                    $sosHistoryEmployeeStatus->where('e.id', $employee->id);
                                                                }

            $sosHistoryEmployeeStatus                   =   $sosHistoryEmployeeStatus->get()->map(function ($item) {
                                                                    $item->profile_picture = Common::getResortUserPicture($item->Admin_Parent_id);
                                                                     $item->type = 'employee'; 
                                                                    return $item;
                                                                });

            $sosTeamMemberActivity                      =   SosTeamMemberActivity::join('resort_admins as ra', 'sos_team_member_activity.emp_id', '=', 'ra.id')
                                                                ->join('sos_teams as st', 'sos_team_member_activity.team_id', '=', 'st.id')
                                                                ->leftJoin('employees as e', 'e.Admin_Parent_id', '=', 'ra.id')
                                                                ->leftJoin('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
                                                                ->where('sos_team_member_activity.sos_history_id', $sosId)
                                                                ->where('sos_team_member_activity.status','!=', 'Unacknowledged')
                                                                ->when(!$canSeePositions, fn ($q) => $q->where('sos_team_member_activity.emp_id', $this->user->id))
                                                                ->select(
                                                                    // 'sos_team_member_activity.*',
                                                                    'sos_team_member_activity.id as team_member_id',
                                                                    'sos_team_member_activity.emp_id',
                                                                    'sos_team_member_activity.status',
                                                                    'sos_team_member_activity.address',
                                                                    'sos_team_member_activity.latitude',
                                                                    'sos_team_member_activity.longitude',
                                                                    'sos_team_member_activity.team_id',
                                                                    'sos_team_member_activity.sos_history_id',
                                                                    'sos_team_member_activity.updated_at as location_updated_at',
                                                                    'ra.id as resort_admin_id',
                                                                    'ra.first_name',
                                                                    'ra.last_name',
                                                                    'ra.profile_picture',
                                                                    'st.name as team_name',
                                                                    'rd.name as department',
                                                                )
                                                                ->get()->map(function ($item) {
                                                                    $item->profile_picture = Common::getResortUserPicture($item->resort_admin_id);
                                                                    $item->type = 'team_member'; 
                                                                    return $item;
                                                                });

            // Merge both collections into one
            $merged = $sosHistoryEmployeeStatus->merge($sosTeamMemberActivity)->values();

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  'SOS Security Staff Fetched successfully.',
                // 'data'                                  =>  $SOSHistoryModel,
                'data'                                  =>  $merged,
            ], 200);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function SOSDetails($sosId)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        $sosId                                          =   base64_decode($sosId);
        try {
            // Security Manager must be able to open ANY incident for their
            // resort, not only ones they personally happen to be dispatched
            // to — the inner join below used to require
            // stma.emp_id === caller, which is correct for a regular
            // dispatched team member checking their own assignment, but
            // wrongly 404'd the Security Manager for every incident they
            // weren't personally on a response team for.
            $employee                                   =   $this->user->GetEmployee ?? null;
            $isSecurityManager                          =   Common::isSosApprover($this->user); // audit C2: named approvers / HR head

            $sosData                                    =   SOSHistoryModel::leftJoin('sos_team_member_activity as stma', function ($join) {
                                                                    $join->on('sos_history.id', '=', 'stma.sos_history_id')
                                                                        ->where('stma.emp_id', $this->user->id);
                                                                })
                                                                ->leftJoin('sos_emergency_types as set', 'sos_history.emergency_id', '=', 'set.id')
                                                                ->where('sos_history.id', $sosId)
                                                                ->where('sos_history.resort_id', $this->resort_id)
                                                                // 'Real-Active' (a genuine, non-drill emergency — see
                                                                // drillRealSOS()) was missing from this list, so live
                                                                // location tracking silently refused to show anyone's
                                                                // position for exactly the emergencies where it matters
                                                                // most, returning a misleading "No employee location
                                                                // found" instead.
                                                                ->whereIn('sos_history.status', Common::sosOpenStatuses())
                                                                ->select('sos_history.*','stma.status as team_member_status', 'stma.address as team_member_address', 'stma.latitude as team_member_latitude', 'stma.longitude as team_member_longitude','stma.id as team_member_id','stma.emp_id as team_member_emp_id',DB::raw("COALESCE(`set`.name, '(deleted type)') as emergency_name"))
                                                                ->first();
            if (!$sosData) {
                return response()->json([
                    'success'                           =>  false,
                    'message'                           =>  'SOS Details not found.',
                     'data'                             =>  (object)[],
                ], 200);
            }

            // Not the Security Manager and not a dispatched team member on
            // this specific incident (the left join above found no matching
            // row) — same access boundary the old inner join enforced for
            // everyone else.
            if (!$isSecurityManager && !$sosData->team_member_emp_id) {
                return response()->json([
                    'success'                           =>  false,
                    'message'                           =>  'SOS Details not found.',
                    'data'                              =>  (object)[],
                ], 200);
            }

            $sosHistoryEmployees                        =   SosHistoryEmployeeStatus::join('employees as e', 'sos_history_employee_status.emp_id', '=', 'e.id')
                                                                ->join('resort_admins as ra', 'e.Admin_Parent_id', '=', 'ra.id')
                                                                ->where('sos_history_employee_status.sos_history_id', $sosId)
                                                                // SOS rule 8 (audit M8): other people's positions only for approvers, Security, HR head, GM.
                                                                ->when(!Common::canSeeSosPositions($this->user), fn ($q) => $q->where('e.id', optional($employee)->id))
                                                                ->select(
                                                                    'sos_history_employee_status.id',
                                                                    'sos_history_employee_status.sos_history_id',
                                                                    'sos_history_employee_status.emp_id',
                                                                    'sos_history_employee_status.status',
                                                                    'sos_history_employee_status.latitude',
                                                                    'sos_history_employee_status.longitude',
                                                                )
                                                                ->get();

            
            if($sosHistoryEmployees){
                $sosData->sos_history_employee          =   $sosHistoryEmployees;
            }

            // date/time/emergency_description already come through via
            // sos_history.* above — but nothing here ever resolved WHO
            // raised it, so the Security Manager's detail screen had no
            // name or photo to show for the initiating employee.
            $initiator                                  =   Employee::join('resort_admins as ra', 'ra.id', '=', 'employees.Admin_Parent_id')
                                                                ->where('employees.id', $sosData->emp_initiated_by)
                                                                ->select('ra.id as admin_id', 'ra.first_name', 'ra.last_name', 'employees.Emp_id')
                                                                ->first();
            $sosData->initiator_name                    =   $initiator ? trim($initiator->first_name . ' ' . $initiator->last_name) : null;
            $sosData->initiator_emp_id                  =   $initiator->Emp_id ?? null;
            $sosData->initiator_photo                   =   $initiator ? Common::getResortUserPicture($initiator->admin_id) : null;

            // Configured on the web Configuration page (Emergency Types'
            // default team) but never reached the manager's dispatch/detail
            // screen before — the manager had no server-suggested default
            // and had to already know/remember what was configured. Same
            // sos_child_emergency_types lookup getAnySOSEmergency() already
            // uses for the initiator's own status check.
            $sosData->default_teams                     =   SOSChildEmergencyType::join('sos_teams as st', 'st.id', '=', 'sos_child_emergency_types.team_id')
                                                                ->where('sos_child_emergency_types.emergency_id', $sosData->emergency_id)
                                                                ->select('st.id as team_id', 'st.name as team_name')
                                                                ->get();

            $teamMemberStats                            =   SosTeamMemberActivity::where('sos_history_id', $sosId)
                                                                ->selectRaw("
                                                                    COUNT(*) as total,
                                                                    SUM(CASE WHEN status = 'Acknowledged' THEN 1 ELSE 0 END) as acknowledged
                                                                ")->first();

            $sosData->sos_team_member_activity          =   SosTeamMemberActivity::join('resort_admins as ra', 'sos_team_member_activity.emp_id', '=', 'ra.id')
                                                                ->where('sos_team_member_activity.sos_history_id', $sosId)
                                                                ->join('sos_teams as st', 'sos_team_member_activity.team_id', '=', 'st.id')
                                                                ->select(
                                                                    'sos_team_member_activity.*',
                                                                    'ra.first_name',
                                                                    'ra.last_name',
                                                                    'ra.profile_picture',
                                                                    'ra.id as resort_admin_id',
                                                                    'st.name as team_name',
                                                                )
                                                                ->get()->map(function ($item) {
                                                                    $item->profile_picture = Common::getResortUserPicture($item->resort_admin_id);
                                                                    return $item;
                                                                });

            $sosData->sos_team_member_total             =   (int) ($teamMemberStats->total ?? 0);
            $sosData->sos_team_member_acknowledged      =   (int) ($teamMemberStats->acknowledged ?? 0);

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  'SOS Details fetched successfully.',
                'data'                                  =>  $sosData,
            ], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function SOSAcknowledge(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator                                      =   Validator::make($request->all(), [
            'sos_history_id'                            =>  'required',
            'team_member_id'                            =>  'required',
            'status'                                    =>  'required',
            'address'                                   =>  'required',
            'latitude'                                  =>  'required',
            'longitude'                                 =>  'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }
        // Audit H3 / SOS rule 6: a closed SOS is final — a late acknowledgement is refused and never reopens it.
        $sosForAck                                      =   SOSHistoryModel::where('id', $request->sos_history_id)
                                                                ->where('resort_id', $this->resort_id)
                                                                ->first();
        if (!$sosForAck) {
            return response()->json(['success' => false, 'message' => 'SOS event not found.'], 404);
        }
        if (!Common::isSosLive($sosForAck)) {
            return response()->json(['success' => false, 'code' => 'SOS_CLOSED', 'message' => 'This SOS is closed. Acknowledgements are no longer accepted.'], 200);
        }
        try {
            $sosAcknowledged                            =   SosTeamMemberActivity::where('sos_history_id', $request->sos_history_id)
                                                            ->where('emp_id', $this->user->id)
                                                            ->where('id', $request->team_member_id)
                                                            ->where('status', 'Unacknowledged')
                                                            ->first();
            if (!$sosAcknowledged) {
                // Was a silent no-op — if the app sends a stale/mismatched
                // team_member_id (e.g. a cached row id from an earlier
                // fetch that no longer matches the current
                // sos_team_member_activity.id on the server), this branch
                // returns success:false with nothing ever written, and the
                // web dashboard's "Not Acknowledged" is accurately reporting
                // the DB truth. Log so this is distinguishable from a
                // genuine double-submit from server logs alone.
                \Log::warning('SOSAcknowledge: no matching Unacknowledged row', [
                    'sos_history_id' => $request->sos_history_id,
                    'team_member_id' => $request->team_member_id,
                    'emp_id' => $this->user->id,
                ]);
                return response()->json(['success' => false, 'message' => 'SOS Already Acknowledged'], 200);
            }

            $sosAcknowledged->status                    =   'Acknowledged';
            $sosAcknowledged->address                   =   $request->address;
            $sosAcknowledged->latitude                  =   $request->latitude;
            $sosAcknowledged->longitude                 =   $request->longitude;
            $sosAcknowledged->save();

            ChildSOSHistoryStatus::create([
                'sos_history_id'                        =>  $request->sos_history_id,
                'sos_status'                            =>  'acknowledgements_received_from_team_members',
            ]);

            // Only from a dispatched phase; the drill mark lives in is_drill, so it survives (audit H4).
            SOSHistoryModel::where('id', $sosForAck->id)->where('resort_id', $this->resort_id)
                ->whereIn('status', ['Active', 'Real-Active', 'Drill-Active'])->update(['status' => 'In-Progress']);

            // The person who raised the SOS had no way to know a team member
            // acknowledged and is responding.
            $sosHistoryForInitiator                     =   SOSHistoryModel::where('id', $request->sos_history_id)
                                                                ->where('resort_id', $this->resort_id)
                                                                ->first();
            if ($sosHistoryForInitiator && $sosHistoryForInitiator->emp_initiated_by) {
                $initiatorEmployee                      =   Employee::where('id', $sosHistoryForInitiator->emp_initiated_by)
                                                                ->where('resort_id', $this->resort_id)
                                                                ->first();
                if ($initiatorEmployee) {
                    $ackName                            =   trim(($this->user->first_name ?? '') . ' ' . ($this->user->last_name ?? ''));
                    $ackBody                            =   ($ackName !== '' ? $ackName : 'A team member') . ' acknowledged the SOS and is responding.';
                    Common::sendPushNotificationForMobile([$initiatorEmployee->device_token], 'SOS Alert', $ackBody, 'SOS', 'In-Progress', 'siren_sound', 'custom_sound_channel', NULL);
                    Common::sendMobileNotification($this->resort_id, 2, null, null, 'SOS Alert', $ackBody, 'SOS', [$initiatorEmployee->id], $sosHistoryForInitiator->id, false, 'sos-status-update');
                }
            }

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  "SOS acknowledged successfully.",
                'data'                                  =>  $sosAcknowledged,
            ], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * SOS History exposes who raised every past incident, their live
     * location trail, and the full response-team roster for the resort —
     * unlike "raise your own SOS" or "acknowledge your own team
     * assignment", this was never meant to be an any-employee action. It
     * sat in this file's "any authenticated employee" route group with no
     * role check at all, so e.g. a Housekeeping HOD could pull every other
     * department's SOS history. Restricted to the same Security
     * Manager/Security-staff boundary the manager-dashboard/
     * security-staff-dashboard routes already enforce.
     */
    private function isAuthorizedForSOSHistory(): bool
    {
        if (Common::isSosApprover($this->user)) { // audit C2: named approvers / HR head / master admin
            return true;
        }
        $employee = $this->user->GetEmployee ?? null;
        return $employee && Common::isSecurityDepartment($employee->Dept_id);
    }

    public function SOSHistoryListing()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        if (!$this->isAuthorizedForSOSHistory()) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Security access only'], 403);
        }

        try {
            $sosHistoryData                             =   SOSHistoryModel::leftJoin('sos_emergency_types as set', 'sos_history.emergency_id', '=', 'set.id')
                                                                ->join('employees as e', 'sos_history.emp_initiated_by', '=', 'e.id')
                                                                ->join('resort_admins as ra', 'e.Admin_Parent_id', '=', 'ra.id')
                                                                ->where('sos_history.resort_id', $this->resort_id)
                                                                ->whereIn('sos_history.status', ['Completed', 'Rejected', 'Drill-Completed', 'Drill-Rejected'])
                                                                ->orderBy('sos_history.created_at', 'desc')
                                                                ->select(
                                                                    'sos_history.*',
                                                                    DB::raw("COALESCE(`set`.name, '(deleted type)') as emergency_name"),
                                                                    'ra.first_name',
                                                                    'ra.last_name',
                                                                    'ra.profile_picture'
                                                                )
                                                                ->get()->map(function ($item) {
                                                                    $item->profile_picture = Common::getResortUserPicture($item->Admin_Parent_id);
                                                                    return $item;
                                                                });

            if ($sosHistoryData->isEmpty()) {
                return response()->json(['success' => false, 'message' => 'SOS history not found'], 200);
            }

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  "SOS history fetched successfully.",
                'data'                                  =>  $sosHistoryData,
            ], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function SOSHistoryDetails($sosId)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        if (!$this->isAuthorizedForSOSHistory()) {
            return response()->json(['success' => false, 'message' => 'Forbidden: Security access only'], 403);
        }
        $sosId                                          =   base64_decode($sosId);
        try {
            $sosHistoryData                             =   SOSHistoryModel::leftJoin('sos_emergency_types as set', 'sos_history.emergency_id', '=', 'set.id')
                                                                ->join('employees as e', 'sos_history.emp_initiated_by', '=', 'e.id')
                                                                ->join('resort_admins as ra', 'e.Admin_Parent_id', '=', 'ra.id')
                                                                ->leftJoin('resort_positions as rp', 'e.position_id', '=', 'rp.id')
                                                                ->where('sos_history.resort_id', $this->resort_id)
                                                                ->select(
                                                                    'sos_history.*',
                                                                    DB::raw("COALESCE(`set`.name, '(deleted type)') as emergency_name"),
                                                                    'ra.first_name',
                                                                    'ra.last_name',
                                                                    'ra.profile_picture',
                                                                    'rp.position_title',
                                                                    'e.Admin_Parent_id',
                                                                )
                                                                ->where('sos_history.id', $sosId)
                                                                ->first();
            if (!$sosHistoryData) {
                return response()->json(['success' => false, 'message' => 'SOS history not found'], 200);
            }

            // sos_approved_by is null until someone actually approves/
            // acknowledges the SOS — every alert not yet acted on crashed
            // this endpoint with "assign property on null".
            $sosHistoryData->sos_approved_by_name       =   $sosHistoryData->sos_approved_by
                                                                ? Employee::join('resort_admins as ra', 'employees.Admin_Parent_id', '=', 'ra.id')
                                                                    ->where('employees.id', $sosHistoryData->sos_approved_by)
                                                                    ->select('employees.id','employees.Admin_Parent_id', 'ra.first_name', 'ra.last_name', 'ra.profile_picture')
                                                                    ->first()
                                                                : null;

            if ($sosHistoryData->sos_approved_by_name) {
                $sosHistoryData->sos_approved_by_name->profile_picture =   Common::getResortUserPicture( $sosHistoryData->sos_approved_by_name->Admin_Parent_id);
            }
            $sosHistoryData->profile_picture            =   Common::getResortUserPicture($sosHistoryData->Admin_Parent_id);

            // Fetch team member activity stats
            $teamMemberStats                            =   SosTeamMemberActivity::where('sos_history_id', $sosId)
                                                                ->selectRaw("
                                                                    COUNT(*) as total,
                                                                    SUM(CASE WHEN status = 'Acknowledged' THEN 1 ELSE 0 END) as acknowledged
                                                                ")->first();

            $sosHistoryData->sos_team_member_activity   =   SosTeamMemberActivity::join('resort_admins as ra', 'sos_team_member_activity.emp_id', '=', 'ra.id')
                                                                ->where('sos_team_member_activity.sos_history_id', $sosId)
                                                                ->join('sos_teams as st', 'sos_team_member_activity.team_id', '=', 'st.id')
                                                                ->select(
                                                                    'sos_team_member_activity.*',
                                                                    'ra.first_name',
                                                                    'ra.last_name',
                                                                    'ra.profile_picture',
                                                                    'ra.id as resort_admin_id',
                                                                    'st.name as team_name',
                                                                )
                                                                ->get()->pipe(fn ($items) => $this->withTeamMemberDivisions($items));

            $sosHistoryData->sos_team_total_count       =   (int) ($teamMemberStats->total ?? 0);
            $sosHistoryData->sos_team_acknowledged_count =   (int) ($teamMemberStats->acknowledged ?? 0);

            $sosHistory = ChildSOSHistoryStatus::where('sos_history_id',$sosId)->get();

            if (!$sosHistory) {
                return response()->json(['success' => false, 'message' => 'SOS history not found'], 200);
            }


            $displayedStatuses                          = ['data' => []];
            // Was checking in_array($m->sos_status, $displayedStatuses) —
            // $displayedStatuses is ['data' => [...]], an associative array
            // whose only "value" is that inner array, so the status string
            // could never actually be found in it and this never
            // deduplicated anything. Track seen statuses in a flat list
            // instead. Real impact: an incident with 2+ acknowledging team
            // members duplicated the "acknowledgements received" timeline
            // step once per member (ChildSOSHistoryStatus gets a new row
            // per acknowledgement, no dedupe on the write side either).
            $seenStatuses                                = [];

            foreach($sosHistory as $m)
            {
                $dateTime                               =   Carbon::parse($m->created_at);
                $date                                   =   $dateTime->format('Y-m-d');
                $time                                   =   $dateTime->format('H:i:s');

                if(!in_array($m->sos_status, $seenStatuses, true))
                {
                    $seenStatuses[]                     =   $m->sos_status;
                    $displayedStatuses['data'][]        =   [
                        'sos_status'                    =>  $m->sos_status,
                        'date'                          =>  $date,
                        'time'                          =>  $time
                    ];
                }
            }

            $sosHistoryDataArr                          = [
                'sos_history'                           => $sosHistoryData,
                'timeline'                              => $displayedStatuses,
            ];
            
            if (empty($sosHistoryDataArr)) {
                return response()->json(['success' => false, 'message' => 'SOS history not found'], 200);
            }

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  "SOS history fetched successfully.",
                'data'                                  =>  $sosHistoryDataArr,
            ], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function getAnySOSEmergency()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $currentDate                                =   Carbon::today()->format('Y-m-d');
            $SOSEmergencyTypesModel                     =   SOSHistoryModel::join('employees as e', 'sos_history.emp_initiated_by', '=', 'e.id')
                                                                ->join('resort_admins as ra', 'e.Admin_Parent_id', '=', 'ra.id')
                                                                ->join('resort_positions as rp', 'e.position_id', '=', 'rp.id')
                                                                ->leftJoin('sos_emergency_types as set', 'sos_history.emergency_id', '=', 'set.id')
                                                                ->where('sos_history.resort_id', $this->resort_id)
                                                                ->whereNotIn('sos_history.status', Common::sosClosedStatuses())
                                                                ->select('sos_history.*', DB::raw("COALESCE(`set`.name, '(deleted type)') as emergency_name"), 'ra.first_name', 'ra.last_name', 'ra.profile_picture','rp.position_title', 'e.Admin_Parent_id')
                                                                ->orderByDesc('sos_history.id')->first();
            if (!$SOSEmergencyTypesModel) {
                return response()->json(['success' => false, 'message' => 'SOS not found'], 200);
            }

            $SOSEmployee                                =   SOSTeamMemeberModel::join('sos_team_member_activity as stma', 'sos_team_members.team_id', '=', 'stma.team_id')
                                                                ->where('sos_team_members.resort_id', $this->resort_id)
                                                                ->where('sos_team_members.emp_id',$this->user->id)
                                                                ->where('stma.emp_id',$this->user->id)
                                                                ->where('stma.sos_history_id', $SOSEmergencyTypesModel->id)
                                                                ->first();
                                                                
            if($SOSEmployee){

                $SOSEmployee->role_assigned             =   SOSRolesAndPermission::where('sos_role_management.resort_id', $this->resort_id)
                                                                ->where('id', $SOSEmployee->role_id)
                                                                ->first();
                if ($SOSEmployee->role_assigned) {
                    // Convert permissions to array
                    $SOSEmployee->role_assigned->permission         = explode(',', $SOSEmployee->role_assigned->permission);

                    // Map permission names
                    $SOSEmployee->role_assigned->permission_names   = collect($SOSEmployee->role_assigned->permission)
                        ->filter(function ($id) {
                            return !empty($id) && isset(config('settings.sosAssignPermissions')[$id]);
                        })
                        ->map(function ($id) {
                            return config('settings.sosAssignPermissions')[$id];
                        })
                        ->values()
                        ->toArray();
                } 

            }

            $SOSEmergencyTypesModel->profile_picture    =   Common::getResortUserPicture($SOSEmergencyTypesModel->Admin_Parent_id);
            $SOSEmergencyTypesModel->employee_status    =   SosHistoryEmployeeStatus::where('emp_id', $this->user->GetEmployee->id)->where('sos_history_id', $SOSEmergencyTypesModel->id)->first();
            $SOSEmergencyTypesModel->sos_employee       =   $SOSEmployee ?? null;
            $SOSEmergencyTypesModel->sos_team_id        =   SOSChildEmergencyType::where('emergency_id',$SOSEmergencyTypesModel->emergency_id)->get();

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  "SOS details fetched successfully.",
                'data'                                  =>  $SOSEmergencyTypesModel
            ]);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * Home-banner chip source for regular employees. getAnySOSEmergency()
     * always returns today's open incident regardless of the caller's own
     * response status, so a non-dispatched employee who already tapped
     * Safe/Unsafe keeps seeing the chip forever. This scopes to incidents
     * the caller hasn't responded to yet, and returns an empty list — not
     * a "not found" error — when there's nothing to show.
     */
    public function employeeOpenSOS()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $employeeId                                 =   $this->user->GetEmployee->id;
            $currentDate                                =   Carbon::today()->format('Y-m-d');

            $openIncidents                              =   SOSHistoryModel::join('employees as e', 'sos_history.emp_initiated_by', '=', 'e.id')
                                                                ->join('resort_admins as ra', 'e.Admin_Parent_id', '=', 'ra.id')
                                                                ->join('resort_positions as rp', 'e.position_id', '=', 'rp.id')
                                                                ->leftJoin('sos_emergency_types as set', 'sos_history.emergency_id', '=', 'set.id')
                                                                ->where('sos_history.resort_id', $this->resort_id)
                                                                ->whereIn('sos_history.status', Common::sosOpenStatuses())
                                                                ->whereNotExists(function ($query) use ($employeeId) {
                                                                    $query->select(DB::raw(1))
                                                                        ->from('sos_history_employee_status')
                                                                        ->whereColumn('sos_history_employee_status.sos_history_id', 'sos_history.id')
                                                                        ->where('sos_history_employee_status.emp_id', $employeeId)
                                                                        ->whereIn('sos_history_employee_status.status', ['Safe', 'Unsafe']);
                                                                })
                                                                ->select('sos_history.*', DB::raw("COALESCE(`set`.name, '(deleted type)') as emergency_name"), 'ra.first_name', 'ra.last_name', 'ra.profile_picture', 'rp.position_title', 'e.Admin_Parent_id')
                                                                ->orderByDesc('sos_history.id')
                                                                ->get();

            $data                                        =   $openIncidents->map(function ($incident) use ($employeeId) {
                $sosEmployee                             =   SOSTeamMemeberModel::join('sos_team_member_activity as stma', 'sos_team_members.team_id', '=', 'stma.team_id')
                                                                ->where('sos_team_members.resort_id', $this->resort_id)
                                                                ->where('sos_team_members.emp_id', $this->user->id)
                                                                ->where('stma.emp_id', $this->user->id)
                                                                ->where('stma.sos_history_id', $incident->id)
                                                                ->first();

                if ($sosEmployee) {
                    $sosEmployee->role_assigned          =   SOSRolesAndPermission::where('sos_role_management.resort_id', $this->resort_id)
                                                                ->where('id', $sosEmployee->role_id)
                                                                ->first();
                    if ($sosEmployee->role_assigned) {
                        $sosEmployee->role_assigned->permission         = explode(',', $sosEmployee->role_assigned->permission);
                        $sosEmployee->role_assigned->permission_names   = collect($sosEmployee->role_assigned->permission)
                            ->filter(function ($id) {
                                return !empty($id) && isset(config('settings.sosAssignPermissions')[$id]);
                            })
                            ->map(function ($id) {
                                return config('settings.sosAssignPermissions')[$id];
                            })
                            ->values()
                            ->toArray();
                    }
                }

                $incident->profile_picture              =   Common::getResortUserPicture($incident->Admin_Parent_id);
                $incident->employee_status              =   SosHistoryEmployeeStatus::where('emp_id', $employeeId)->where('sos_history_id', $incident->id)->first();
                $incident->sos_employee                 =   $sosEmployee ?? null;
                $incident->sos_team_id                  =   SOSChildEmergencyType::where('emergency_id', $incident->emergency_id)->get();

                return $incident;
            });

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  $data->isEmpty() ? 'No open SOS found' : 'Open SOS fetched successfully.',
                'data'                                  =>  $data->values(),
            ]);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function getTeamAcknowledged($sosId)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        
        $sosId                                          =   base64_decode($sosId);

        // Same gap as employeeAndTeamLocation() — no resort ownership
        // check at all, so this leaked acknowledged/unacknowledged SOS
        // team member names/photos/division/rank for any resort's event.
        if (!SOSHistoryModel::where('id', $sosId)->where('resort_id', $this->resort_id)->exists()) {
            return response()->json(['success' => false, 'message' => 'SOS event not found.'], 404);
        }

        try{
            $sosTeamMemberAcknowledged                  =   SosTeamMemberActivity::join('resort_admins as ra', 'sos_team_member_activity.emp_id', '=', 'ra.id')
                                                                    ->where('sos_team_member_activity.sos_history_id', $sosId)
                                                                    ->join('sos_teams as st', 'sos_team_member_activity.team_id', '=', 'st.id')
                                                                    ->where('sos_team_member_activity.status', 'Acknowledged')
                                                                    ->select(
                                                                        'sos_team_member_activity.*',
                                                                        'ra.first_name',
                                                                        'ra.last_name',
                                                                        'ra.profile_picture',
                                                                        'ra.id as resort_admin_id',
                                                                        'st.name as team_name',
                                                                    )
                                                                    ->get()->pipe(fn ($items) => $this->withTeamMemberDivisions($items));

            $sosTeamMemberUnacknowledged                =   SosTeamMemberActivity::join('resort_admins as ra', 'sos_team_member_activity.emp_id', '=', 'ra.id')
                                                                    ->where('sos_team_member_activity.sos_history_id', $sosId)
                                                                    ->join('sos_teams as st', 'sos_team_member_activity.team_id', '=', 'st.id')
                                                                    ->where('sos_team_member_activity.status', 'Unacknowledged')
                                                                    ->select(
                                                                        'sos_team_member_activity.*',
                                                                        'ra.first_name',
                                                                        'ra.last_name',
                                                                        'ra.profile_picture',
                                                                        'ra.id as resort_admin_id',
                                                                        'st.name as team_name',
                                                                    )
                                                                    ->get()->pipe(fn ($items) => $this->withTeamMemberDivisions($items));

            

            return response()->json([
                'success'                               => true,
                'message'                               => "SOS history fetched successfully.",
                'data'                                  => [
                    'acknowledged'                      => $sosTeamMemberAcknowledged,
                    'unacknowledged'                    => $sosTeamMemberUnacknowledged,
                ],], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function drillRealSOS(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'sos_id'                                    => 'required',
            'action'                                    => 'required|in:Real-Active,Drill-Active',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $employee_id                                    =  $this->user->GetEmployee->id;
        try {
            $sosHistory                                 =   SOSHistoryModel::where('id',$request->sos_id)
                                                                ->where('resort_id', $this->resort_id)
                                                                ->where('status', 'Pending')
                                                                ->first();

            if (!$sosHistory) {
                return response()->json(['success' => false, 'message' => 'SOS Not Found'], 200);
            }
            // SOS rule 2: the HR head classifies only once the alert has escalated (same gate as handleSOSActionWithTeam).
            if (!Common::isSosApprover($this->user, false) && !$sosHistory->escalated_at) {
                return response()->json(['success' => false, 'message' => 'This alert is still with the SOS approvers. You can act on it once it has been escalated to you.'], 403);
            }

            $sosHistory->status                         =   $request->action;
            $sosHistory->is_drill                       =   $request->action === 'Drill-Active'; // audit H4: the drill flag, kept to the end
            $sosHistory->save();

            // The initiating employee had no way to know whether their alert
            // was classified as a drill or a real emergency — no team is
            // assigned yet at this point (that happens in
            // handleSOSActionWithTeam), so they're the only recipient who
            // needs to know right now.
            $initiatorEmployee                          =   Employee::where('id', $sosHistory->emp_initiated_by)
                                                                ->where('resort_id', $this->resort_id)
                                                                ->first();
            if ($initiatorEmployee) {
                $classification                          =   $request->action === 'Real-Active' ? 'a REAL emergency' : 'a drill';
                Common::sendPushNotificationForMobile([$initiatorEmployee->device_token], 'SOS Alert', "Your SOS alert has been classified as {$classification}.", 'SOS', $request->action, 'siren_sound', 'custom_sound_channel', NULL);
                Common::sendMobileNotification($this->resort_id, 2, null, null, 'SOS Alert', "Your SOS alert has been classified as {$classification}.", 'SOS', [$initiatorEmployee->id], $sosHistory->id, false, 'sos-status-update');
            }

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  "SOS {$request->action} successfully.",
                'data'                                  =>  $sosHistory,
            ], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function completeSOSUpdateStatus(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'sos_id'                                    => 'required',
            'status'                                    => 'required|in:Completed',
            'closing_note'                              => 'nullable|string|max:2000',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }
        // DB::beginTransaction();
        try {
            $sosHistory                                 =   SOSHistoryModel::where('id', $request->sos_id)
                                                                ->where('resort_id', $this->resort_id)
                                                                // 'Real-Active' (a real, non-drill SOS) was missing here —
                                                                // same class of bug fixed for employee-team-location/
                                                                // SOSDetails: a live SOS could never be marked Completed
                                                                // by the security manager, only a drill could.
                                                                ->whereIn('status', Common::sosOpenStatuses())
                                                                ->first();
            if (!$sosHistory) {
                return response()->json(['success' => false, 'message' => 'SOS Not Found'], 200);
            }
            // SOS rule 6: an alert nobody approved can only be Rejected (no "under control" message for it).
            if (!$sosHistory->sos_approved_by) {
                return response()->json(['success' => false, 'message' => 'This SOS was never approved. Reject it instead of closing it.'], 422);
            }

            // Audit M1 / rule 6: the manager sees Safe / Unsafe / Unknown first; a note is required when
            // anyone is Unsafe or Unknown.
            $counts                                     =   SosHistoryEmployeeStatus::where('sos_history_id', $sosHistory->id)
                                                                ->selectRaw("SUM(status = 'Safe') as safe, SUM(status = 'Unsafe') as unsafe, SUM(status NOT IN ('Safe','Unsafe') OR status IS NULL) as unknown")
                                                                ->first();
            $counts                                     =   ['safe' => (int) ($counts->safe ?? 0), 'unsafe' => (int) ($counts->unsafe ?? 0), 'unknown' => (int) ($counts->unknown ?? 0)];
            if (($counts['unsafe'] + $counts['unknown']) > 0 && !filled($request->closing_note)) {
                return response()->json([
                    'success'                           =>  false,
                    'code'                              =>  'CLOSING_NOTE_REQUIRED',
                    'message'                           =>  "{$counts['unsafe']} Unsafe and {$counts['unknown']} Unknown. Add a closing note to close this SOS.",
                    'data'                              =>  ['counts' => $counts],
                ], 422);
            }

            // A drill ends as Drill-Completed (rule 4, audit H4); who closed it, when and why are kept (M9).
            $sosHistory->status                         =   Common::sosClosedStatusFor($sosHistory);
            $sosHistory->closed_by                      =   $this->user->GetEmployee->id;
            $sosHistory->closed_at                      =   now();
            $sosHistory->closing_note                   =   $request->closing_note;
            $sosHistory->save();
            $sosHistory->setAttribute('counts', $counts);

            ChildSOSHistoryStatus::create([
                'sos_history_id'                        =>  $sosHistory->id,
                'sos_status'                            =>  'situation_was_marked_as_under_control',
            ]);

            ChildSOSHistoryStatus::create([
                'sos_history_id'                        =>  $sosHistory->id,
                'sos_status'                            =>  'sos_completed',
             ]);

            $title                                  =   "SOS Under Controlled";
            $body                                   =   "SOS Alert: Incident was reported and is now under control. For your safety, please remain calm and proceed to the nearest designated assembly point.";
            $moduleName                             =   'SOS';
            
            // Web dashboards otherwise only learn of the close on refresh.
            try {
                event(new \App\Events\SosTriggered($this->resort_id, $sosHistory->id, $sosHistory->status, SOSEmergencyTypesModel::where('id', $sosHistory->emergency_id)->value('name'), $sosHistory->location, null));
            } catch (\Throwable $e) {
                \Log::warning('SosTriggered broadcast failed on completeSOSUpdateStatus: ' . $e->getMessage());
            }

            // All-clear fan-out (one DB row + broadcast per employee) took
            // 10s+ inline, holding the manager's spinner. Respond first,
            // notify after — notifyEmployees() writes the row and pushes once.
            $resortId                                   =   $this->resort_id;
            $managerEmpId                               =   $this->user->GetEmployee->id;
            $sosId                                      =   $sosHistory->id;
            dispatch(function () use ($resortId, $managerEmpId, $sosId, $title, $body, $moduleName) {
                $allEmpIds                              =   Employee::where('resort_id', $resortId)->where('status', 'Active')->where('id', '!=', $managerEmpId)->pluck('id')->toArray();
                Common::notifyEmployees($resortId, $allEmpIds, $title, $body, $moduleName, $sosId, 'sos-all-clear');
            })->afterResponse();

            // DB::commit();
            return response()->json([
                'success'                               =>  true,
                'message'                               =>  "SOS status updated successfully.",
                'data'                                  =>  $sosHistory,
            ], 200);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * All SOS response teams for the resort, each with its members
     * (name/photo/role) — the mobile "Fire Team Members" screen.
     * SOSTeamListing() only returns team name/description, not members.
     */
    public function fireTeamMembers()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            // One members query for all teams instead of one per team (audit L4).
            $members                                     =   SOSTeamMemeberModel::join('resort_admins as ra', 'sos_team_members.emp_id', '=', 'ra.id')
                                                                ->leftJoin('sos_role_management as role', 'sos_team_members.role_id', '=', 'role.id')
                                                                ->where('sos_team_members.resort_id', $this->resort_id)
                                                                ->select(
                                                                    'sos_team_members.id',
                                                                    'sos_team_members.team_id',
                                                                    'ra.id as resort_admin_id',
                                                                    'ra.first_name',
                                                                    'ra.last_name',
                                                                    'role.name as role_name'
                                                                )
                                                                ->get()
                                                                ->map(function ($member) {
                                                                    $member->profile_picture = Common::getResortUserPicture($member->resort_admin_id);
                                                                    return $member;
                                                                })
                                                                ->groupBy('team_id');
            $teams                                       =   SOSTeamManagementModel::where('resort_id', $this->resort_id)
                                                                ->get()
                                                                ->map(function ($team) use ($members) {
                                                                    $team->members = ($members->get($team->id) ?? collect())
                                                                        ->map(fn ($m) => collect($m->toArray())->except('team_id'))->values();
                                                                    return $team;
                                                                });

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  "Fire team members fetched successfully.",
                'data'                                  =>  $teams,
            ], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * Open/active SOS incidents for Security department staff (sos.security
     * middleware: Common::isSecurityDepartment). View only.
     */
    public function securityStaffDashboard()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $activeSos                                  =   SOSHistoryModel::leftJoin('sos_emergency_types as set', 'sos_history.emergency_id', '=', 'set.id')
                                                                ->join('employees as e', 'sos_history.emp_initiated_by', '=', 'e.id')
                                                                ->join('resort_admins as ra', 'e.Admin_Parent_id', '=', 'ra.id')
                                                                ->where('sos_history.resort_id', $this->resort_id)
                                                                ->whereIn('sos_history.status', ['Pending', 'Active', 'Real-Active', 'In-Progress'])
                                                                ->orderBy('sos_history.created_at', 'desc')
                                                                ->select(
                                                                    'sos_history.*',
                                                                    DB::raw("COALESCE(`set`.name, '(deleted type)') as emergency_name"),
                                                                    'ra.first_name',
                                                                    'ra.last_name',
                                                                    'e.Admin_Parent_id'
                                                                )
                                                                ->get()->map(function ($item) {
                                                                    $item->profile_picture = Common::getResortUserPicture($item->Admin_Parent_id);
                                                                    return $item;
                                                                });

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  "Security staff dashboard fetched successfully.",
                'data'                                  =>  [
                    'active_sos_count'                  =>  $activeSos->count(),
                    'active_sos'                         =>  $activeSos,
                ],
            ], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * Live dashboard for the SOS approvers (Common::isSosApprover, sos.manager
     * middleware) — alerts awaiting approve/reject/team-assignment, the
     * currently-active incidents and the live SOS blocking new approvals.
     */
    public function managerDashboard()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $pendingSos                                  =   SOSHistoryModel::leftJoin('sos_emergency_types as set', 'sos_history.emergency_id', '=', 'set.id')
                                                                ->join('employees as e', 'sos_history.emp_initiated_by', '=', 'e.id')
                                                                ->join('resort_admins as ra', 'e.Admin_Parent_id', '=', 'ra.id')
                                                                ->leftJoin('resort_positions as rp', 'e.position_id', '=', 'rp.id')
                                                                ->where('sos_history.resort_id', $this->resort_id)
                                                                // Classified (drill/real) but never approved alerts wait here too, so a
                                                                // forgotten drill is visible and can be rejected (audit H1).
                                                                ->whereIn('sos_history.status', ['Pending', 'Drill-Active', 'Real-Active'])
                                                                ->whereNull('sos_history.sos_approved_by')
                                                                ->orderBy('sos_history.created_at', 'desc')
                                                                ->select(
                                                                    'sos_history.*',
                                                                    DB::raw("COALESCE(`set`.name, '(deleted type)') as emergency_name"),
                                                                    'ra.first_name',
                                                                    'ra.last_name',
                                                                    'rp.position_title',
                                                                    'e.Admin_Parent_id'
                                                                )
                                                                ->get()->map(function ($item) {
                                                                    $item->profile_picture = Common::getResortUserPicture($item->Admin_Parent_id);
                                                                    return $item;
                                                                });

            $activeSos                                  =   SOSHistoryModel::leftJoin('sos_emergency_types as set', 'sos_history.emergency_id', '=', 'set.id')
                                                                ->join('employees as e', 'sos_history.emp_initiated_by', '=', 'e.id')
                                                                ->join('resort_admins as ra', 'e.Admin_Parent_id', '=', 'ra.id')
                                                                ->leftJoin('resort_positions as rp', 'e.position_id', '=', 'rp.id')
                                                                ->where('sos_history.resort_id', $this->resort_id)
                                                                // Deliberately excludes Drill-Active — a drill shouldn't inflate the
                                                                // "active emergency" count a manager sees. Confirmed with product.
                                                                // Do not swap this to Common::sosOpenStatuses().
                                                                ->whereIn('sos_history.status', ['Active', 'Real-Active', 'In-Progress'])
                                                                ->orderBy('sos_history.created_at', 'desc')
                                                                ->select(
                                                                    'sos_history.*',
                                                                    DB::raw("COALESCE(`set`.name, '(deleted type)') as emergency_name"),
                                                                    'ra.first_name',
                                                                    'ra.last_name',
                                                                    'rp.position_title',
                                                                    'e.Admin_Parent_id'
                                                                )
                                                                ->get()->map(function ($item) {
                                                                    $item->profile_picture = Common::getResortUserPicture($item->Admin_Parent_id);
                                                                    return $item;
                                                                });

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  "Manager dashboard fetched successfully.",
                'data'                                  =>  [
                    'pending_approval_count'             =>  $pendingSos->count(),
                    'pending_approval'                   =>  $pendingSos,
                    'active_sos_count'                   =>  $activeSos->count(),
                    'active_sos'                          =>  $activeSos,
                    // The SOS blocking new approvals (rule 3), with its age, so a forgotten one gets closed (audit H1).
                    'live_sos'                            =>  ($live = Common::activeSosForResort($this->resort_id))
                                                                ? ['sos_id' => $live->id, 'status' => $live->status, 'is_drill' => (bool) $live->is_drill, 'raised_at' => optional($live->created_at)->toDateTimeString(), 'age' => optional($live->created_at)->diffForHumans()]
                                                                : null,
                ],
            ], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * Chat log for a single SOS incident. New dedicated table (see
     * migration comment) — the shared `conversation` table's type enum is
     * hard-limited to group/individual, so this stays isolated instead of
     * widening shared chat infra.
     */
    public function sosChatLogs($sosId)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $sosId                                          =   base64_decode($sosId);
        // SOS rule 5 (audit H5): only the people involved in this SOS read its chat.
        if (!$this->isInvolvedInSos(SOSHistoryModel::where('id', $sosId)->where('resort_id', $this->resort_id)->first())) {
            return response()->json(['success' => false, 'message' => 'SOS event not found.'], 404);
        }
        try {
            $messages                                   =   \App\Models\SosChatMessage::join('resort_admins as ra', 'sos_chat_messages.sender_id', '=', 'ra.id')
                                                                ->where('sos_chat_messages.resort_id', $this->resort_id)
                                                                ->where('sos_chat_messages.sos_history_id', $sosId)
                                                                ->orderBy('sos_chat_messages.created_at', 'asc')
                                                                ->select(
                                                                    'sos_chat_messages.*',
                                                                    'ra.first_name',
                                                                    'ra.last_name'
                                                                )
                                                                ->get()->map(function ($item) {
                                                                    $item->profile_picture = Common::getResortUserPicture($item->sender_id);
                                                                    return $item;
                                                                });

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  "SOS chat log fetched successfully.",
                'data'                                  =>  $messages,
            ], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * Ordered history (newest first) of mass instructions sent for an
     * incident — the web side writes to sos_mass_instructions (a real
     * history table) instead of overwriting sos_history.mass_instructions
     * as it used to. Readable by the people involved in the SOS
     * (isInvolvedInSos), same as sosChatLogs() above.
     */
    public function sosMassInstructions($sosId)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $sosId                                          =   base64_decode($sosId);
        // SOS rule 5 (audit H5): same people as the chat.
        if (!$this->isInvolvedInSos(SOSHistoryModel::where('id', $sosId)->where('resort_id', $this->resort_id)->first())) {
            return response()->json(['success' => false, 'message' => 'SOS event not found.'], 404);
        }
        try {
            $instructions                               =   \App\Models\SosMassInstruction::join('resort_admins as ra', 'sos_mass_instructions.created_by', '=', 'ra.id')
                                                                ->where('sos_mass_instructions.resort_id', $this->resort_id)
                                                                ->where('sos_mass_instructions.sos_history_id', $sosId)
                                                                ->orderBy('sos_mass_instructions.created_at', 'desc')
                                                                ->select(
                                                                    'sos_mass_instructions.*',
                                                                    'ra.first_name',
                                                                    'ra.last_name'
                                                                )
                                                                ->get();

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  "Mass instructions fetched successfully.",
                'data'                                  =>  $instructions,
            ], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * Post a chat message during an active SOS. Not explicitly in the
     * mobile spec (which only listed the GET log), but a log screen with
     * no way to populate it isn't testable — thin, isolated addition.
     */
    public function sosSendChatMessage(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator                                      =   Validator::make($request->all(), [
            'sos_history_id'                            =>  'required',
            'message'                                   =>  'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        // sos_history_id was never checked against the resort before
        // insert — a message could be attached to another resort's SOS
        // event log.
        $sosHistory                                      =   SOSHistoryModel::where('id', $request->sos_history_id)->where('resort_id', $this->resort_id)->first();
        if (!$sosHistory || !$this->isInvolvedInSos($sosHistory)) {
            return response()->json(['success' => false, 'message' => 'SOS event not found.'], 404);
        }
        // SOS rule 5 (audit H5): messages only while the SOS is live.
        if (!Common::isSosLive($sosHistory)) {
            return response()->json(['success' => false, 'code' => 'SOS_CLOSED', 'message' => 'This SOS is not live. Messages can no longer be sent.'], 200);
        }

        try {
            $chatMessage                                 =   \App\Models\SosChatMessage::create([
                'resort_id'                              =>  $this->resort_id,
                'sos_history_id'                          =>  $request->sos_history_id,
                'sender_id'                               =>  $this->user->id,
                'message'                                 =>  $request->message,
            ]);

            // The chat log only ever updated if the employee's app happened
            // to poll it — nothing told them a new instruction arrived, so
            // it never showed "in real time". Push it immediately, same as
            // every other SOS status change.
            //
            // Recipient used to be hardcoded to emp_initiated_by, so a reply
            // FROM the initiating employee (to the SM) always resolved back
            // to themself — the guard below then silently skipped sending,
            // and the Security Manager never learned of the reply. Resolve
            // whoever ISN'T the sender instead: the initiator texts the SM,
            // the SM (or any other responder) texts the initiator back.
            $senderEmpId                                 =   $this->user->GetEmployee->id ?? null;
            $recipientIds                                =   ($senderEmpId && (int) $senderEmpId === (int) $sosHistory->emp_initiated_by)
                                                                ? Common::sosApproverIds($this->resort_id)
                                                                : [(int) $sosHistory->emp_initiated_by];
            $recipientIds                                =   array_values(array_diff($recipientIds, [(int) $senderEmpId]));

            if ($recipientIds) {
                // Audit H5: the sender's real name and role, not an official-looking "Security Instructions".
                $senderName                              =   trim(($this->user->first_name ?? '') . ' ' . ($this->user->last_name ?? ''));
                $senderRole                              =   optional(optional($this->user->GetEmployee)->position)->position_title;
                $chatTitle                               =   'SOS message from ' . ($senderName ?: 'a colleague') . ($senderRole ? " ({$senderRole})" : '');
                $tokens                                  =   Employee::where('resort_id', $this->resort_id)->whereIn('id', $recipientIds)->pluck('device_token')->filter()->values()->all();
                Common::sendPushNotificationForMobile($tokens, $chatTitle, $request->message, 'SOS', 'Active', null, null, NULL);
                Common::sendMobileNotification($this->resort_id, 2, null, null, $chatTitle, $request->message, 'SOS', $recipientIds, $sosHistory->id, false, 'sos-chat-message');
            }

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  "Message sent successfully.",
                'data'                                  =>  $chatMessage,
            ], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * Division, rank and photo of each team-member row in one query instead of one per row (audit L4).
     * Same shape as before: team_member_division = {division_name, rank, rank_type} or null.
     */
    private function withTeamMemberDivisions($items)
    {
        $rankConfig = config('settings.Position_Rank');
        $divisions  = Employee::join('resort_divisions as rd', 'rd.id', '=', 'employees.division_id')
            ->whereIn('employees.Admin_Parent_id', $items->pluck('resort_admin_id')->filter()->unique()->all())
            ->get(['employees.Admin_Parent_id', 'rd.name as division_name', 'employees.rank'])
            ->keyBy('Admin_Parent_id');
        return $items->map(function ($item) use ($divisions, $rankConfig) {
            $d = $divisions->get($item->resort_admin_id);
            $item->team_member_division = $d ? (object) ['division_name' => $d->division_name, 'rank' => $d->rank, 'rank_type' => $rankConfig[$d->rank] ?? null] : null;
            $item->profile_picture = Common::getResortUserPicture($item->resort_admin_id);
            return $item;
        });
    }

    /**
     * SOS rule 5 (audit H5): the people involved in an SOS — the person who raised it, its dispatched team
     * members, the approvers and HR head, Security staff and the GM.
     */
    private function isInvolvedInSos($sos): bool
    {
        if (!$sos) return false;
        $employee = $this->user->GetEmployee ?? null;
        if ($employee && (int) $employee->id === (int) $sos->emp_initiated_by) return true;
        if (SosTeamMemberActivity::where('sos_history_id', $sos->id)->where('emp_id', $this->user->id)->exists()) return true;
        return Common::canSeeSosPositions($this->user); // approvers, HR head, Security staff, GM, master admin
    }

}

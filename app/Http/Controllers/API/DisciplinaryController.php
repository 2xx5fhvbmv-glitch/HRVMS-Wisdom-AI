<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Employee;
use App\Models\disciplinarySubmit;
use Illuminate\Support\Facades\Auth;
use Validator;
use DB;
use App\Helpers\Common;
use Illuminate\Support\Facades\URL;

class DisciplinaryController extends Controller
{
    protected $user;
    protected $resort_id;
  
    public function __construct()
    {
        if (Auth::guard('api')->check()) {
            $this->user = Auth::guard('api')->user();
            $this->resort_id = $this->user->resort_id;
        }
    }

    public function disciplinaryDashboard()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try
        { 
            $employee_id                                        =   $this->user->GetEmployee->id;

            // Was hard-restricted to the current calendar month via
            // whereBetween('Expiry_date', [start,end]) — Expiry_date is the
            // form's "Action Valid Until" field, unrelated to when the case
            // was raised, and often '0000-00-00' (unset). The web portal's
            // own disciplinary listing (Resorts/GrievanceAndDisciplinery/
            // DisciplinaryController) has no such restriction — every real
            // case outside the current month (i.e. almost always) was
            // invisible on mobile while showing correctly on web.
            $activeDisciplinaryCount                            =   disciplinarySubmit::with(['offence'])
                                                                        ->where('resort_id',$this->resort_id) //show all and history of all the committe members
                                                                        ->where('Employee_id',$employee_id)
                                                                        ->whereIn('status', ['In_Review', 'Acknowledged'])
                                                                        ->count();

            $pastDisciplinaryCount                              =   disciplinarySubmit::with(['offence'])
                                                                        ->where('resort_id',$this->resort_id) //show all and history of all the committe members
                                                                        ->where('Employee_id',$employee_id)
                                                                        ->where('status', 'resolved')
                                                                        ->count();

            $DisciplinarySubmissionModel                        =   disciplinarySubmit::with(['offence'])
                                                                        ->where('resort_id', $this->resort_id) //show all and history of all the committe members
                                                                        ->where('Employee_id',$employee_id)
                                                                        ->orderByDesc('id')
                                                                        ->get();

            $response['status']                                 =   true;
            $response['message']                                =   'Disciplinary Dashboard Retrieved successfully';
            $response['data']                                   =   [
                'active_disciplinary_count'                     =>  $activeDisciplinaryCount,
                'past_disciplinary_count'                       =>  $pastDisciplinaryCount,
                'recent_disciplinary'                           =>  $DisciplinarySubmissionModel,
            ];
            
            return response()->json($response);
            
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to fetch disciplinary dashboard'], 500);
        }
    }

    public function disciplinaryDetails($disciplinary_id)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $disciplinary_id = base64_decode($disciplinary_id);
        try
        { 
            $employee_id                                        =   $this->user->GetEmployee->id;
            $DisciplinaryModel                                  =   disciplinarySubmit::with(['offence',
                                                                        'action:id,ActionName',
                                                                        'GetEmployee:id,Admin_Parent_id,Position_id,Emp_id,reporting_to',
                                                                        'GetEmployee.resortAdmin:id,first_name,last_name,profile_picture',
                                                                        // No column restriction here — hasOneThrough's join makes a
                                                                        // qualified 'id,...' list ambiguous (ProfileController does
                                                                        // the same for this relation for the same reason).
                                                                        'GetEmployee.reportingToAdmin',
                                                                       ])
                                                                        ->where('resort_id', $this->resort_id) //show all and history of all the committe members
                                                                        ->where('Employee_id',$employee_id)
                                                                        ->where('id',$disciplinary_id)
                                                                        ->first();

            $DisciplinaryModel->GetEmployee->resortAdmin->profile_picture =   Common::getResortUserPicture( $DisciplinaryModel->GetEmployee->resortAdmin->id);

            // reporting_to defaults to 0 (no manager set) — reportingToAdmin
            // then resolves to null, which is exactly the "not provided" case.
            if ($DisciplinaryModel->GetEmployee->reportingToAdmin) {
                $DisciplinaryModel->GetEmployee->reportingToAdmin->profile_picture = Common::getResortUserPicture($DisciplinaryModel->GetEmployee->reportingToAdmin->id);
            }


            $path = config('settings.DisciplinaryAttachments');
            $Path = $path."/".$this->user->resort->resort_id."/".$DisciplinaryModel->Disciplinary_id;

            $DisciplinaryModel->Attachements =  URL::asset($Path . "/" . $DisciplinaryModel->Attachements);
            $DisciplinaryModel->upload_signed_document =  URL::asset($Path . "/" . $DisciplinaryModel->upload_signed_document);

            $response['status']                                 =   true;
            $response['message']                                =   'Disciplinary Details Retrieved successfully';
            $response['disciplinary_details']                   =   $DisciplinaryModel;

            return response()->json($response);
            
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to fetch disciplinary dashboard'], 500);
        }
    }

    public function AcknowledgmentSubmit(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

         $validator = Validator::make($request->all(), [
            'disciplinary_id'                                   => 'required', 
            'Acknowledgment_description'                        => 'required',   
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try
        {
            $employee_id                                        =   $this->user->GetEmployee->id;
            // Was find()-only — no resort filter and no check that the
            // caller is even the subject of this case, so any
            // authenticated user could overwrite the acknowledgment on
            // any disciplinary record, any resort, any employee.
            $DisciplinaryModel                                  =   disciplinarySubmit::where('id', $request->disciplinary_id)
                                                                        ->where('resort_id', $this->resort_id)
                                                                        ->where('Employee_id', $employee_id)
                                                                        ->first();

            if (!$DisciplinaryModel) {
                return response()->json([
                    'success'                                   =>  false,
                    'message'                                   =>  'Disciplinary record not found'
                ], 200);
            }
            $DisciplinaryModel->Acknowledgment_description      =   $request->Acknowledgment_description;
            // Only advance In_Review -> Acknowledged. Leaves resolved/rejected
            // untouched so a re-submitted acknowledgment can never undo an
            // HR/committee decision that already landed on the case — status
            // moves forward from here only through the committee's own
            // investigation-report flow (DisciplinaryController@InvestigationReportStore).
            if ($DisciplinaryModel->status === 'In_Review') {
                $DisciplinaryModel->status                      =   'Acknowledged';
            }
            $DisciplinaryModel->save();

            // F8 ledger: the employee acknowledged this case (hash of the case as they saw it + their statement).
            \App\Services\AcknowledgementService::record([
                'resort_id' => $this->resort_id, 'employee_id' => $employee_id, 'resort_admin_id' => $this->user->id,
                'subject_type' => 'disciplinary-acknowledgement', 'subject_id' => $DisciplinaryModel->id,
                'document' => json_encode($DisciplinaryModel->only(['id', 'Disciplinary_id', 'Category_id', 'Offence_id', 'Action_id', 'Severity_id', 'Expiry_date', 'Incident_description', 'Acknowledgment_description'])),
                'signature_name' => trim(($this->user->first_name ?? '') . ' ' . ($this->user->last_name ?? '')),
            ]);

            // Notify HR and the case's assigned committee members. A
            // notification failure must never turn a successfully saved
            // acknowledgment into a false "failed" response to the employee.
            try {
                $hrEmployee = Common::FindResortHR($this->user);
                if ($hrEmployee) {
                    Common::sendMobileNotification(
                        $this->resort_id,
                        2,
                        null,
                        null,
                        'Employee Disciplinary Acknowledgment',
                        'A disciplinary acknowledgment has been sent by ' . $this->user->first_name . ' ' . $this->user->last_name . '.',
                        'Employee Disciplinary',
                        [$hrEmployee->id],
                        $DisciplinaryModel->id,
                        false,
                        'disciplinary-acknowledgment',
                    );
                }

                if ($DisciplinaryModel->Committee_id) {
                    $committeeEmpIds = \App\Models\DisciplineryCommitteeMembers::where('Parent_committee_id', $DisciplinaryModel->Committee_id)
                        ->pluck('MemberId')
                        ->filter()
                        ->unique()
                        ->values()
                        ->all();
                    if (!empty($committeeEmpIds)) {
                        Common::notifyEmployees(
                            $this->resort_id,
                            $committeeEmpIds,
                            'Employee Disciplinary Acknowledgment',
                            $this->user->first_name . ' ' . $this->user->last_name . ' has acknowledged their disciplinary case.',
                            'Disciplinary',
                            $DisciplinaryModel->id
                        );
                    }
                }
            } catch (\Exception $notifyEx) {
                \Log::warning('Disciplinary acknowledgment notification failed: ' . $notifyEx->getMessage());
            }

            $response['status']                                 =   true;
            $response['message']                                =   'Acknowledgment Disciplinary Submitted Successfully';
        
            return response()->json($response);
            
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to fetch disciplinary dashboard'], 500);
        }
    }

    /**
     * POST disciplinary/appeal-submit — mirrors AcknowledgmentSubmit()
     * exactly (same table, same ownership/resort checks, same HR
     * notification pattern). The mobile app already calls this route
     * (employeeDisciplinaryDetailsScreen's Appeal action); it just never
     * existed server-side, hence the raw 404.
     */
    public function AppealSubmit(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'disciplinary_id'                                   => 'required',
            'Appeal_description'                                => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try
        {
            $employee_id                                        =   $this->user->GetEmployee->id;
            $DisciplinaryModel                                  =   disciplinarySubmit::where('id', $request->disciplinary_id)
                                                                        ->where('resort_id', $this->resort_id)
                                                                        ->where('Employee_id', $employee_id)
                                                                        ->first();

            if (!$DisciplinaryModel) {
                return response()->json([
                    'success'                                   =>  false,
                    'message'                                   =>  'Disciplinary record not found'
                ], 200);
            }
            $DisciplinaryModel->Appeal_description              =   $request->Appeal_description;
            $DisciplinaryModel->save();

            // Send mobile notification to HR employee
            $hrEmployee = Common::FindResortHR($this->user);
            if ($hrEmployee) {
                Common::sendMobileNotification(
                    $this->resort_id,
                    2,
                    null,
                    null,
                    'Employee Disciplinary Appeal',
                    'A disciplinary appeal has been submitted by ' . $this->user->first_name . ' ' . $this->user->last_name . '.',
                    'Employee Disciplinary',
                    [$hrEmployee->id],
                    $DisciplinaryModel->id,
                    false,
                    'disciplinary-appeal',
                );
            }
            $response['status']                                 =   true;
            $response['message']                                =   'Appeal Submitted Successfully';

            return response()->json($response);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to submit appeal'], 500);
        }
    }

    /**
     * GET disciplinary/appeal-list — the caller's own disciplinary cases
     * that have an appeal on them (Appeal_description IS NOT NULL,
     * written by AppealSubmit() above). Appeal is a single free-text field
     * per case (mirrors Acknowledgment_description's shape — see the
     * Sep-2026 migration comment), not a separate history table, so "list"
     * here means "which of my cases have one," same
     * resort/employee-scoping as disciplinaryDashboard().
     */
    public function AppealList()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $employee_id = $this->user->GetEmployee->id;

            $appeals = disciplinarySubmit::with(['offence'])
                ->where('resort_id', $this->resort_id)
                ->where('Employee_id', $employee_id)
                ->whereNotNull('Appeal_description')
                ->orderByDesc('id')
                ->get();

            return response()->json([
                'status'  => true,
                'message' => 'Appeal list retrieved successfully',
                'data'    => $appeals,
            ]);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to fetch appeal list'], 500);
        }
    }
}

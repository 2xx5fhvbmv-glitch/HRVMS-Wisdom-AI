<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use App\Models\Employee;
use App\Models\AssingAccommodation;
use App\Models\AvailableAccommodationModel;
use App\Models\AvailableAccommodationInvItem;
use App\Models\BuildingModel;
use App\Models\MaintanaceRequest;
use App\Models\InventoryModule;
use App\Models\BulidngAndFloorAndRoom;
use App\Models\EscalationDay;
use App\Models\AccommodationType;
use App\Models\HousekeepingSchedules;
use App\Models\ChildHouseKeepingSchedules;
use App\Models\HousekeepingSchedulesImg;
use App\Helpers\Common;
use App\Models\ChildMaintananceRequest;
use Carbon\Carbon;
use DateTime;
use Validator;
use File;
use Auth;
use URL;
use DB;

class StaffAccommodationController extends Controller
{
    protected $user;
    protected $resort_id;
    protected $underEmp_id = [];

    public function __construct()
    {
        if (Auth::guard('api')->check()) {
            $this->user                                     =   Auth::guard('api')->user();
            $this->resort_id                                =   $this->user->resort_id;
            $this->reporting_to                             =   $this->user->GetEmployee->id;
            $this->underEmp_id                              =   Common::getSubordinates($this->reporting_to);
        }
    }

    public function staffAccommodationDashboard()
    {

        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $employee                                       =   $this->user->GetEmployee;
            $EscalationDay                                  =   EscalationDay::where('resort_id', $this->resort_id)->first();

            $inventoryItems                                 =   InventoryModule::where('resort_id', $this->resort_id)->pluck('ItemName', 'id');

            $accommodationDetails                           =   AvailableAccommodationModel::join('assing_accommodations as t1', 't1.available_a_id', '=', 'available_accommodation_models.id')
                                                                    ->join('building_models as bm', 'bm.id', '=', 'available_accommodation_models.BuildingName')
                                                                    ->where('available_accommodation_models.resort_id', $this->resort_id)
                                                                    ->where("t1.emp_id", $employee->id)
                                                                    // bm.BuildingName (the actual building name string) must alias to
                                                                    // BName, not the bare 'BuildingName' the wildcard already selects —
                                                                    // available_accommodation_models.BuildingName is itself a distinct
                                                                    // (string-typed) column, and two columns sharing one output key
                                                                    // collapse to whichever comes last in the result set, silently
                                                                    // dropping the wildcard's value. Same convention already used by
                                                                    // AccommodationController::mainRequestDetails and
                                                                    // AssignAccommodationController for this identical join.
                                                                    ->select('available_accommodation_models.*','t1.id as assing_acc_id','t1.BedNo','t1.emp_id','bm.BuildingName as BName')
                                                                    ->first();

            // available_accommodation_models.BuildingName is actually a
            // foreign key into building_models.id (see the join above),
            // not the building's name — a legacy column name that never
            // got renamed. The wildcard select above returns it under the
            // literal key "BuildingName", which reads as if it WERE the
            // name; the real resolved name only exists under "BName".
            // Overwrite BuildingName with the real name so a client
            // reading the field its name promises gets the right value.
            // BedNo formats are inconsistent across real rows ("#2",
            // "BedNo-1", etc.) — the section/label already says "Bed
            // Number", so strip everything but the digits.
            if ($accommodationDetails) {
                $accommodationDetails->BuildingName = $accommodationDetails->BName;
                $accommodationDetails->BedNo = preg_replace('/\D/', '', (string) $accommodationDetails->BedNo) ?: $accommodationDetails->BedNo;
            }

            // Check if accommodation details exist to avoid errors
            $accommodationId = $accommodationDetails->id ?? null;

            $accommodationsharedPeople = 0;
            if ($accommodationId) {
                $accommodationsharedPeople                  =   AvailableAccommodationModel::join('assing_accommodations as t1', 't1.available_a_id', '=', 'available_accommodation_models.id')
                                                                    ->where('available_accommodation_models.resort_id', $this->resort_id)
                                                                    ->where('t1.available_a_id', $accommodationId)
                                                                    ->where('available_accommodation_models.Accommodation_type_id', 2)
                                                                    ->count();
            }

            $maintanaceRequest                              =   MaintanaceRequest::join("employees as t3", "t3.id", "=", "maintanace_requests.Raised_By")
                                                                    ->where('maintanace_requests.resort_id', $this->resort_id)
                                                                    ->where('maintanace_requests.Raised_By', $employee->id)
                                                                    ->orderBy('maintanace_requests.created_at', 'desc')
                                                                    ->whereNotIn("maintanace_requests.Status", [\App\Support\MaintenanceStatus::AWAITING])
                                                                    ->take(2)
                                                                    ->get(['maintanace_requests.*'])
                                                                    // Third duplicate path returning raw Image values
                                                                    // unresolved (viewMaintenanceRequest and
                                                                    // staffMaintenanceReqList already went through
                                                                    // resolveMaintenanceAttachmentUrl — this dashboard
                                                                    // card list didn't).
                                                                    ->map(function ($row) {
                                                                        if (!empty($row->Image)) {
                                                                            $row->Image = Common::resolveMaintenanceAttachmentUrl($row->Image, $this->resort_id);
                                                                        }
                                                                        return $row;
                                                                    });
            
            $completeMaintananceReqQuery                    =   MaintanaceRequest::join("employees as t3", "t3.id", "=", "maintanace_requests.Raised_By")
                                                                    ->join("resort_admins as t1", "t1.id", "=", "t3.Admin_Parent_id")
                                                                    ->join("child_maintanance_requests as cmr", function ($join) {
                                                                        $join->on("cmr.maintanance_request_id", "=", "maintanace_requests.id")
                                                                            ->where("cmr.rank", "=", 3)
                                                                            ->where("cmr.Status", "=", "Open");
                                                                    })

                                                                    ->join("child_approved_maintanace_requests as camr", function ($join)  {
                                                                        $join->on("camr.maintanance_request_id", "=", "maintanace_requests.id")
                                                                            ->where("camr.rank", "=", 3)
                                                                            ->where("camr.Status", "=", "Approved");
                                                                    })
                                                                    ->where("maintanace_requests.resort_id", $this->resort_id)
                                                                    ->whereNotIn("maintanace_requests.Status", ['Closed'])
                                                                    ->get([
                                                                        'maintanace_requests.*',
                                                                        'cmr.id as child_maint_req_id',
                                                                        'cmr.Status as child_maint_req_status',
                                                                        'cmr.ApprovedBy as child_maint_req_ApprovedBy',
                                                                        'camr.id as child_appr_maint_req_id',
                                                                        'camr.Status as child_appr_maint_req_status',
                                                                        't1.id as Parentid',
                                                                        't1.first_name',
                                                                        't1.last_name',
                                                                    ])->map(function ($row) use ($EscalationDay, $inventoryItems) {
                                                                            return $this->formatMaintenanceRow($row, $EscalationDay, $inventoryItems);
                                                                    });
            // Prepare response data
            $accomData = [
                'accomodation_details'                      =>  $accommodationDetails,
                'accomodation_shared_people'                =>  $accommodationsharedPeople,
                'maintanace_request'                        =>  $maintanaceRequest,
                'complete_task'                             =>  $completeMaintananceReqQuery,
            ];

            $response['status']                             =   true;
            $response['message']                            =   'Accommodation Dashboard Data Retrieved Successfully';
            $response['accomodation_data']                  =   $accomData;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }

    }

    public function staffAccommodationDetails($accommodationId)
    {

        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $accommodationId                                =   base64_decode($accommodationId, true);
            if (!$accommodationId) {
                return response()->json(['success' => false, 'message' => 'Invalid accommodation ID'], 200);
            }
            $employee                                       =   $this->user->GetEmployee;
            $accommodationDetailsQuery                      =   AvailableAccommodationModel::join('assing_accommodations as t1', 't1.available_a_id', '=', 'available_accommodation_models.id')
                                                                    ->join('accommodation_types as at', 'at.id', '=', 'available_accommodation_models.Accommodation_type_id')
                                                                    ->join('employees as e', 'e.id', '=', 't1.emp_id')
                                                                    ->join('resort_admins as ra', 'ra.id', "=", 'e.Admin_Parent_id')
                                                                    ->join("resort_departments as rd", "rd.id", "e.Dept_id")
                                                                    ->join('building_models as bm', 'bm.id', '=', 'available_accommodation_models.BuildingName')
                                                                    ->where('available_accommodation_models.resort_id', $this->resort_id)
                                                                    ->where("available_accommodation_models.id", $accommodationId)
                                                                    ->where("t1.emp_id", $employee->id)
                                                                    ->with('availableAccommodationInvItem.inventoryModule')
                                                                    // Same wildcard/alias collision as staffAccommodationDashboard() above —
                                                                    // bm.BuildingName must not reuse the 'BuildingName' key already
                                                                    // produced by available_accommodation_models.*.
                                                                    ->select('available_accommodation_models.*','at.AccommodationName','t1.id as assing_acc_id','t1.BedNo','t1.emp_id as employee_id','bm.BuildingName as BName','e.Emp_id','ra.first_name','ra.last_name','rd.name as department_name','ra.id as Parentid');
                                                                    
            $accommodationDetails                           =   $accommodationDetailsQuery->first();

            if (!$accommodationDetails) {
                return response()->json(['success' => false, 'message' => 'No accommodation details found'], 200);
            }

            // Same BuildingName/BedNo display fix as staffAccommodationDashboard().
            $accommodationDetails->BuildingName = $accommodationDetails->BName;
            $accommodationDetails->BedNo = preg_replace('/\D/', '', (string) $accommodationDetails->BedNo) ?: $accommodationDetails->BedNo;

            $accommodationDetails->profileImg               =   Common::getResortUserPicture($accommodationDetails->Parentid);                                               

           
            // Fetch assigned accommodation employees
            $AssingAccommodation                            =   AssingAccommodation::where("available_a_id", $accommodationId)
                                                                    ->join('employees as t2', 't2.id', '=', 'assing_accommodations.emp_id')
                                                                    ->join('resort_admins as t3', 't3.id', '=', 't2.Admin_Parent_id')
                                                                    ->get(['t3.first_name', 't3.last_name', 't3.id as Parentid'])
                                                                    ->map(function ($row) {
                                                                        $row->EmployeeName = ucfirst($row->first_name . ' ' . $row->last_name);
                                                                        $row->profileImg = Common::getResortUserPicture($row->Parentid);
                                                                        return $row;
                                                                    });
                                                                    
            $accommodationDetails->shared_accommodation_users  =    $AssingAccommodation;
          
            $response['status']                             =   true;
            $response['message']                            =   'Accommodation Details Fetched Successfully for the Employee';
            $response['accomodation_data']                  =   $accommodationDetails;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }

    }

    public function inventoryItems()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            // Affected Amenities must only list items actually stocked in the
            // employee's own assigned room, not every resort-wide inventory
            // item — this previously had no accommodation scope at all.
            $employee                                   =   $this->user->GetEmployee;
            $assignment                                 =   AssingAccommodation::where('emp_id', $employee->id)->first();

            // No accommodation assigned means no room to scope amenities to —
            // matches createMaintenanceRequests()'s hard-block for the same
            // precondition, instead of silently falling back to every
            // resort-wide item (the exact bug being fixed here).
            if (!$assignment) {
                $InventoryItems = collect();
            } else {
                $InventoryItems = InventoryModule::where('resort_id', $this->resort_id)
                    ->whereIn('id', AvailableAccommodationInvItem::where('Available_Acc_id', $assignment->available_a_id)->pluck('Item_id'))
                    ->get();
            }

            $response['status']                         =   true;
            $response['message']                        =   'InventoryItems Fetched successfully';
            $response['data']                           =   $InventoryItems;
            return response()->json($response);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function createMaintenanceRequests(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        // M9: a fixed priority list and an item of this organization's inventory.
        $validator = Validator::make($request->all(), [
            'item_id'                                   =>  ['required', \Illuminate\Validation\Rule::exists('inventory_modules', 'id')->where('resort_id', $this->resort_id)],
            'descriptionIssues'                         =>  'required',
            'priority'                                  =>  'required|in:Low,Medium,High',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {
            DB::beginTransaction();
            // createFromFormat() returns false (not an exception) on any
            // mismatch — a date sent in the wrong format (or any format
            // other than exactly d/m/Y) made $parsedDate false, and
            // ->format() on false was a fatal "call to member function on
            // bool", not a clean validation error.
            $parsedDate                                 =   $request->filled('date') ? DateTime::createFromFormat('d/m/Y', $request->date) : false;
            $date                                       =   $parsedDate ? $parsedDate->format('Y-m-d') : date('Y-m-d');
            $path_path                                  =   config('settings.MaintanceRequest') . '/' . Auth::guard('api')->user()->resort->resort_id;

            // Building/floor/room must come from the employee's own accommodation
            // assignment, not a client-supplied value — previously required the
            // employee to manually pick these even though the assignment already
            // exists (staffAccommodationDetails resolves the exact same data).
            $employee                                   =   $this->user->GetEmployee;
            $assignment                                 =   AssingAccommodation::where('emp_id', $employee->id)
                                                                ->join('available_accommodation_models as aam', 'aam.id', '=', 'assing_accommodations.available_a_id')
                                                                ->select('aam.BuildingName as building_id', 'aam.Floor as FloorNo', 'aam.RoomNo')
                                                                ->first();
            if (!$assignment) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'No accommodation is assigned to this employee.'], 200);
            }

            $collection                                 =   [
                'resort_id'                             =>  $this->resort_id,
                'item_id'                               =>  $request->item_id,
                'building_id'                           =>  $assignment->building_id,
                'FloorNo'                               =>  $assignment->FloorNo,
                'RoomNo'                                =>  $assignment->RoomNo,
                'descriptionIssues'                     =>  $request->descriptionIssues,
                'priority'                              =>  isset($request->priority)? $request->priority:'Low',
                'date'                                  =>  $date,
                'Raised_By'                             =>  Auth::guard('api')->user()->GetEmployee->id,
            ];

            $filePath                                   =   null;
            $attachmentUploadFailed                     =   false;
            $attachmentUploadError                      =   null;
            if ($request->hasFile('Image')) {
                $file       =   $request->file('Image');
                $SubFolder  =   "MaintanceRequest";
                $status     =   Common::AWSEmployeeFileUpload($this->resort_id, $file, $this->user->GetEmployee->Emp_id, $SubFolder, true);

                if ($status['status'] == false) {
                    // Was blocking the ENTIRE request over a photo upload
                    // failure — a storage-provider outage (e.g. Wasabi
                    // account suspended) meant no employee could submit any
                    // maintenance request at all, even a text-only one,
                    // until the storage provider was fixed. The description/
                    // priority/room details are still valid and worth
                    // saving; degrade instead of blocking — create the
                    // request without the photo and tell the caller it
                    // didn't attach, so the app can say "submitted, but add
                    // your photo later" instead of "failed, try again"
                    // (retrying would hit the same outage every time).
                    $attachmentUploadFailed             =   true;
                    $attachmentUploadError              =   $status['msg'] ?? 'Attachment upload failed.';
                } else {
                    if($status['status'] == true && isset($status['Chil_file_id']) && !empty($status['Chil_file_id'])) {
                        $filename                       =   $file->getClientOriginalName();
                       $filePath                        =   ['Filename' => $filename, 'Child_id' => $status['Chil_file_id']];
                    }
                }
            }
            // json_encode(null) produces the literal 4-character string "null"
            // (not a real SQL NULL), which broke resolveMaintenanceAttachmentUrl()'s
            // empty()-based guard downstream and built a garbage file URL for
            // requests submitted with no image.
            $collection['Image']                        =   $filePath ? json_encode($filePath) : null;

            $m_id                                       =   MaintanaceRequest::create($collection);

            if(isset($m_id->id)) {
                $status                                 =   ['Open',\App\Support\MaintenanceStatus::STEP_ASSIGNED,'In-Progress',\App\Support\MaintenanceStatus::STEP_AWAITING,'Closed'];

                    ChildMaintananceRequest::create([
                        'maintanance_request_id'        =>  $m_id->id,
                        'resort_id'                     =>  $this->resort_id,
                        'ApprovedBy'                    =>  0,
                        'Status'                        =>  'pending',
                        'date'                          =>  date('Y-m-d'),
                    ]);

                // Rule 3 (H5): a new request goes to the HR head and all HR staff, and to the Engineering head.
                $newRequestRecipients                   =   array_values(array_unique(array_merge(Common::getResortHrEmployeeIds($this->resort_id), Common::engineeringHeadIds($this->resort_id))));
                $emp_id                                 =   Auth::guard('api')->user()->GetEmployee->Emp_id;
                
                if ($newRequestRecipients) {
                    Common::sendMobileNotification(
                        $this->resort_id,
                        2,
                        null,
                        null,
                        'Maintenance Request Created',
                        "The Maintenance Request for #$emp_id has been Created.".$request->descriptionIssues,
                        'Maintenance',
                        $newRequestRecipients,
                        $m_id->id,
                        false,
                        'maintenance-request-created',
                    );
                }
            }
            
            DB::commit();
            $response['status']                         =   true;
            $response['message']                        =   $attachmentUploadFailed
                ? 'Maintenance request created successfully, but your photo could not be uploaded. You can add it later by editing this request.'
                : 'Maintanance Request Created Successfully';
            $response['attachment_upload_failed']       =   $attachmentUploadFailed;
            if ($attachmentUploadFailed) {
                $response['attachment_upload_error']    =   $attachmentUploadError;
            }

            return response()->json($response);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function staffMaintenanceReqList()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $employee                                   =   $this->user->GetEmployee;

            $maintenanceRequests                        =   MaintanaceRequest::where('resort_id', $this->resort_id)
                                                                ->where('Raised_By', $employee->id)
                                                                ->orderBy('created_at', 'desc')
                                                                ->get();

            if ($maintenanceRequests->isEmpty()) {
                return response()->json([
                    'status'                            =>  true,
                    'message'                           =>  'No maintenance requests found',
                    'data'                              =>  []
                ]);
            }

            // List endpoint returned Image as the raw stored value (plain
            // filename, JSON blob, or the literal string "null") with no
            // resolution at all — only the detail endpoint did this.
            $maintenanceRequests->transform(function ($item) {
                if (!empty($item->Image)) {
                    $item->Image = Common::resolveMaintenanceAttachmentUrl($item->Image, $this->resort_id);
                }
                return $item;
            });

            $response['status']                         =   true;
            $response['message']                        =   'Maintenance Requests Retrieved Successfully';
            $response['data']                           =   $maintenanceRequests;

            return response()->json($response);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function viewMaintenanceRequest($maintanaceId)
    {

        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $maintanaceId                                   =   base64_decode($maintanaceId, true);
            $employee                                        =   $this->user->GetEmployee;

            // Was scoped to resort_id only — any employee in the resort could
            // view a colleague's maintenance request (description, photos,
            // room) by guessing/incrementing the base64 id. Sibling methods
            // (staffMaintenanceReqList, the dashboard card list above) already
            // scope to the requester; this one didn't.
            $maintanaceRequest                              =   MaintanaceRequest::join("employees as t3", "t3.id", "=", "maintanace_requests.Raised_By")
                                                                    ->join('inventory_modules as t2', 't2.id', '=', 'maintanace_requests.item_id')
                                                                    ->where('maintanace_requests.resort_id', $this->resort_id)
                                                                    ->where('maintanace_requests.Raised_By', $employee->id)
                                                                    ->where('maintanace_requests.id', $maintanaceId)
                                                                    ->first(['maintanace_requests.*','t2.ItemName']);

            $MaintanaceRequestChild                         =   MaintanaceRequest::join('child_maintanance_requests as t1',"t1.maintanance_request_id","=","maintanace_requests.id")
                                                                    ->where('maintanace_requests.resort_id',$this->resort_id)
                                                                    ->where('maintanace_requests.Raised_By', $employee->id)
                                                                    ->where('maintanace_requests.id',$maintanaceId)
                                                                    ->where('t1.ApprovedBy','!=',0)
                                                                    ->orderBy("t1.id", "ASC")
                                                                    ->get(['t1.id','t1.Status','t1.date']);
            if (!empty($maintanaceRequest->Image)) {
                // Image can be a plain filename (web upload) or a
                // json_encode(['Filename'=>..,'Child_id'=>..]) value (mobile
                // "raise request" upload via AWSEmployeeFileUpload) —
                // resolveMaintenanceAttachmentUrl() handles both; the old
                // URL::asset() here always produced a broken URL for the
                // JSON case (a literal JSON path segment) and only ever
                // worked for the local disk otherwise.
                $maintanaceRequest->Image               =   Common::resolveMaintenanceAttachmentUrl($maintanaceRequest->Image, Auth::guard('api')->user()->resort->resort_id);
            }

            if (!empty($maintanaceRequest->Completed_Image )) {
                // Completed_Image is now written via AWSEmployeeFileUpload()
                // (see engDepartmentStaffMaintenanceReqComplete's AC-01 fix), so
                // it's the same json_encode(['Filename'=>..,'Child_id'=>..])
                // shape as Image above — resolve it the same way instead of a
                // raw temporaryUrl() concatenation, which only ever worked for
                // the old flat-filename value.
                $maintanaceRequest->Completed_Image     =   Common::resolveMaintenanceAttachmentUrl($maintanaceRequest->Completed_Image, Auth::guard('api')->user()->resort->resort_id);
            }
                                                                                                            
            $displayedStatuses = ['data' => []];

                foreach($MaintanaceRequestChild as $m)
                {
                    if(!in_array($m->Status, $displayedStatuses))
                    {
                        $displayedStatuses['data'][] = [
                            'status' => $m->Status,
                            'date' => $m->date
                        ];
                    }
                }

                // Reject/On-Hold never create a child_maintanance_requests
                // row (only the Approve branch of handleMaintananceAction()
                // does), so the loop above leaves this block empty for
                // those two terminal statuses — the detail screen showed no
                // status at all. Surface the current status + reason here
                // directly from the parent record.
                if (in_array($maintanaceRequest->Status, ['Rejected', 'On-Hold'])) {
                    $displayedStatuses['data'][] = [
                        'status'     => $maintanaceRequest->Status,
                        'date'       => $maintanaceRequest->updated_at,
                        'reason'     => $maintanaceRequest->Status === 'Rejected'
                            ? $maintanaceRequest->RejactionReason
                            : $maintanaceRequest->ReasonOnHold,
                        'hold_until' => $maintanaceRequest->Status === 'On-Hold' ? $maintanaceRequest->hold_until : null,
                    ];
                }

                // Who it's assigned to right now — was never resolved past
                // the raw employees.id for the requester's own view either.
                $assignedEmployee = $maintanaceRequest->Assigned_To
                    ? Common::GetEmployeeDetails($maintanaceRequest->Assigned_To, $this->resort_id)
                    : null;
                $maintanaceRequest->assigned_to_details = $assignedEmployee ? [
                    'id'              => $maintanaceRequest->Assigned_To,
                    'name'            => ucfirst($assignedEmployee->first_name . ' ' . $assignedEmployee->last_name),
                    'profile_picture' => Common::getResortUserPicture($assignedEmployee->Parent_id),
                    'position_title'  => $assignedEmployee->position_title,
                    'Emp_id'          => $assignedEmployee->Emp_id,
                    'department_name' => $assignedEmployee->department_name,
                    'personal_phone'  => $assignedEmployee->personal_phone,
                ] : null;

                $assignMaintReqStaffDetails                 =   ChildMaintananceRequest::join("employees as t3", "t3.id", "=", "child_maintanance_requests.ApprovedBy")
                                                                    ->join("resort_admins as t1", "t1.id", "=", "t3.Admin_Parent_id")
                                                                    ->where('child_maintanance_requests.Status','In-Progress')
                                                                    ->where('child_maintanance_requests.maintanance_request_id',$maintanaceId)
                                                                    ->select('t3.id','t1.first_name', 't1.last_name','t1.id as Parentid','t1.personal_phone')
                                                                    ->first();
                if($assignMaintReqStaffDetails) {
                    $assignMaintReqStaffDetails->profileImg     =   Common::getResortUserPicture($assignMaintReqStaffDetails->Parentid);
                }                                                    
                
            $maintanaceArr = [
                'maintanace_request'                        =>  $maintanaceRequest,
                'status'                                    =>  $displayedStatuses,
                'assign_staff'                              =>  $assignMaintReqStaffDetails ,
            ];
            $response['status']                             =   true;
            $response['message']                            =   'Accommodation Details Fetched Successfully for the Employee';
            $response['accomodation_data']                  =   $maintanaceArr;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }

    }

    public function completeTaskStatus(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'request_id'                                    =>  'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {

            
            DB::beginTransaction();
            $employee_id                                    =   $this->user->GetEmployee->id;
            $employee                                       =   $this->user->GetEmployee;
            $requestId                                      =   $request->input('request_id');
           
            // Was scoped to resort_id + Status only — any employee in the resort
            // could close a colleague's request by guessing/incrementing the id.
            // This is the requester's own self-service confirm-complete, so it
            // must be scoped to the requester too (same gap as viewMaintenanceRequest/
            // editMaintenanceRequests above).
            $maintanaceRequest = MaintanaceRequest::where('id',$requestId)->where('resort_id', $this->resort_id)->where('Raised_By', $employee->id)->where('Status',\App\Support\MaintenanceStatus::AWAITING)->first();

                if (!$maintanaceRequest) {
                    return response()->json(['success' => false, 'message' => 'Already complete the task'], 200);
                }

            if($maintanaceRequest) {
                // Captured before the update below overwrites $maintanaceRequest
                // with the update()'s int return value.
                $assignedEngineerId                         =   $maintanaceRequest->Assigned_To;

                $maintanaceRequest                          =   MaintanaceRequest::where('id',$requestId)->where('resort_id', $this->resort_id)->where('Raised_By', $employee->id)->where('Status',\App\Support\MaintenanceStatus::AWAITING)->update([
                                                                    'Status'     => "Closed",
                                                                ]);
                ChildMaintananceRequest::create([
                    'maintanance_request_id'                    =>  $requestId,
                    'resort_id'                                 =>  $this->resort_id,
                    'ApprovedBy'                                =>  $employee_id ,
                    'Status'                                    =>  'Closed',
                    'rank'                                      =>  $employee->rank,
                    'date'                                      =>  date('Y-m-d'),
                ]);

                // Notify HR (all HR, not just one) and the engineering staff
                // who did the work — neither was told the employee confirmed
                // the repair complete.
                $notifyIds                                  =   Common::getResortHrEmployeeIds($this->resort_id);
                if (!empty($assignedEngineerId)) {
                    $notifyIds[]                             =   $assignedEngineerId;
                }
                $notifyIds                                  =   array_values(array_unique($notifyIds));

                if (!empty($notifyIds)) {
                    Common::sendMobileNotification(
                        $this->resort_id,
                        2,
                        null,
                        null,
                        'Maintenance Request Closed',
                        "The Maintenance Request for #{$employee->Emp_id} has been Closed by the employee.",
                        'Maintenance',
                        $notifyIds,
                        $requestId,
                        false,
                        'maintenance-request-closed',
                    );
                }
            }
            
            DB::commit(); // Commit Transaction

            $response['status']                             =   true;
            $response['message']                            =   'Complete the task successfully.';
            return response()->json($response);

            
        } catch (\Exception $e) {
            DB::rollBack(); // Rollback if any error occurs
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function editMaintenanceRequests(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'request_id'                                =>  'required',
            'item_id'                                   =>  ['required', \Illuminate\Validation\Rule::exists('inventory_modules', 'id')->where('resort_id', $this->resort_id)],
            'building_id'                               =>  'required|exists:building_models,id,resort_id,' . $this->resort_id,
            'FloorNo'                                   =>  'required',
            'RoomNo'                                    =>  'required',
            'descriptionIssues'                         =>  'required',
            'priority'                                  =>  'required|in:Low,Medium,High',
            'Image'                                     =>  'nullable|file|mimes:jpeg,png,jpg,heic,heif',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {
            DB::beginTransaction();
            // createFromFormat() returns false (not an exception) on any
            // mismatch — a date sent in the wrong format (or any format
            // other than exactly d/m/Y) made $parsedDate false, and
            // ->format() on false was a fatal "call to member function on
            // bool", not a clean validation error.
            $parsedDate                                 =   $request->filled('date') ? DateTime::createFromFormat('d/m/Y', $request->date) : false;
            $date                                       =   $parsedDate ? $parsedDate->format('Y-m-d') : date('Y-m-d');

            // Was scoped to resort_id only — any employee in the resort could
            // edit a colleague's maintenance request. This endpoint is the
            // requester's own self-service edit (Eng-dept actions go through
            // handleMaintananceAction/engDepartmentStaffMaintenanceReqComplete),
            // so it must be scoped to the requester too.
            $maintanaceRequestEdit                      =   MaintanaceRequest::where('id', $request->request_id)->where('resort_id', $this->resort_id)->where('Raised_By', $this->user->GetEmployee->id)->first();

            if (!$maintanaceRequestEdit) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Maintenance Request not found'], 200);
            }
            // M9: the requester edits only while nobody has acted on it yet.
            if ($maintanaceRequestEdit->Status !== 'pending') {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Only a pending request can be edited.'], 200);
            }

            $maintanaceRequestEdit->item_id             =  $request->item_id;
            $maintanaceRequestEdit->building_id         =  $request->building_id;
            $maintanaceRequestEdit->FloorNo             =  $request->FloorNo;
            $maintanaceRequestEdit->RoomNo              =  $request->RoomNo;
            $maintanaceRequestEdit->descriptionIssues   =  $request->descriptionIssues;
            $maintanaceRequestEdit->priority            =  isset($request->priority)? $request->priority:'Low';
             
            if ($request->hasFile('Image')) {
                $imageFile                              =   $request->file('Image');
                // Was UploadedFile::move() into a raw relative path (web root,
                // guessable time()+originalname filename), then briefly routed
                // through a raw StorageHelper::put() at that same guessable
                // path. Use the same AWSEmployeeFileUpload() call
                // createMaintenanceRequests() uses for this exact field, so
                // the stored value is the same {Filename, Child_id} JSON shape
                // resolveMaintenanceAttachmentUrl() already expects.
                $uploadStatus                           =   Common::AWSEmployeeFileUpload($this->resort_id, $imageFile, $this->user->GetEmployee->Emp_id, 'MaintanceRequest', true);
                if ($uploadStatus['status'] == true && !empty($uploadStatus['Chil_file_id'])) {
                    $maintanaceRequestEdit->Image        =   json_encode(['Filename' => $imageFile->getClientOriginalName(), 'Child_id' => $uploadStatus['Chil_file_id']]);
                } else {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => $uploadStatus['msg'] ?? 'Attachment upload failed.'], 200);
                }
            }

            $maintanaceRequestEdit->save();
            
            DB::commit();
            $response['status']                         =   true;
            $response['message']                        =   'Maintanance Request Updated Successfully';
           
            return response()->json($response);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }
    
    private function formatMaintenanceRow($row, $EscalationDay, $inventoryItems)
    {
        $row->RequestedBy                                   =   $row->first_name . ' ' . $row->last_name;
        $row->AssgingedStaff                                =   $row->Assigned_To;
        $row->Location                                      =   optional($row->BuilidngData)->BuildingName . ', Room No - ' . $row->RoomNo . ', Floor No -' . $row->FloorNo;
        // $row->Priority                                      =   $row->priority;
        $row->NewStatus                                     =   $row->Status;
        $row->Date                                          =   date('d M Y', strtotime($row->date));

        // **Calculate Escalation Time**
        $daysSinceRequest                                   =   (int) now()->diffInDays(Carbon::parse($row->date), true);
        $row->EscalationTimeOver                            =   ($daysSinceRequest > ($EscalationDay->EscalationDay ?? 0)) ? 'Alert' : 'Regular';

        // **Set Profile Image**
        $row->profileImg                                    =   Common::getResortUserPicture($row->Parentid);

        // Was passed through raw (plain filename, JSON blob, or the literal
        // string "null") — every other maintenance-request read path
        // (staffMaintenanceReqList, viewMaintenanceRequest) already resolves
        // this, but the dashboard's own preview list never did.
        if (!empty($row->Image)) {
            $row->Image = Common::resolveMaintenanceAttachmentUrl($row->Image, $row->resort_id);
        }

        // **Get Inventory Item Name**
        $row->EffectedAmenity                               =   ucfirst($inventoryItems[$row->item_id] ?? 'N/A');

        // **Assigned Staff Details**
        if (!empty($row->Assigned_To)) {
            $emp                                            =   Common::GetEmployeeDetails($row->Assigned_To, $this->resort_id);
            if ($emp) {
                $row->Assign_profileImg                     =   Common::getResortUserPicture($emp->Parent_id);
                $row->Assign_toName                         =   $emp->first_name . ' ' . $emp->last_name;
            }
        }

        return $row;
    }
}

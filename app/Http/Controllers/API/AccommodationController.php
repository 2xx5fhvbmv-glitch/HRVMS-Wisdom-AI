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
use App\Models\BuildingModel;
use App\Models\MaintanaceRequest;
use App\Models\InventoryModule;
use App\Models\BulidngAndFloorAndRoom;
use App\Models\EscalationDay;
use App\Models\AccommodationType;
use App\Models\HousekeepingSchedules;
use App\Models\ChildHouseKeepingSchedules;
use App\Models\HousekeepingSchedulesImg;
use App\Models\HousekeepingRequest;
use App\Helpers\Common;
use App\Models\ChildMaintananceRequest;
use App\Models\ChildApprovedMaintanaceRequests;
use Carbon\Carbon;
use Validator;
use File;
use Auth;
use URL;
use DB;

class AccommodationController extends Controller
{
    protected $user;
    protected $resort_id;
    protected $underEmp_id = [];

    public function __construct()
    {

        if (Auth::guard('api')->check()) {
            $this->user = Auth::guard('api')->user();
            $this->resort_id = $this->user->resort_id;
            $this->reporting_to = $this->user->GetEmployee->id;
            $this->underEmp_id = Common::getSubordinates($this->reporting_to);
        }
    }

    /** run-5 P1: department ids a non-HR/GM HOD/EXCOM may see on these HR-group screens; null = whole resort. */
    private function scopedDeptIds(): ?array
    {
        return Common::getScopedDepartmentIds($this->user->GetEmployee);
    }

    /** W2-D (round 4): the same rule as the web lists and detail page — Common::scopeMaintenanceRequestsForViewer(). */
    private function mayViewMaintenanceRequest($req): bool
    {
        $me = $this->user->GetEmployee;
        return $me && Common::scopeMaintenanceRequestsForViewer(
            MaintanaceRequest::where('maintanace_requests.id', $req->id), $me
        )->exists();
    }

    public function HR_Dashobard()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {

            $employee                                       = $this->user->GetEmployee;
            $rank                                           = config('settings.Position_Rank');
            $current_rank                                   = $employee->rank ?? null;
            $available_rank                                 = $rank[$current_rank] ?? '';

            $accomodationData                               =   [];
            $EmployeesCount                                 =   Employee::join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")
                                                                    ->where("t1.resort_id", $this->resort_id)
                                                                    ->when(($d = $this->scopedDeptIds()) !== null, fn ($q) => $q->whereIn('employees.Dept_id', $d))
                                                                    ->count();

            // W1-3: a non-HR HOD/EXCOM counts only beds held by their own department's staff. Rooms carry no
            // department, so free beds and capacity cannot be scoped: L10 returns null for them to scoped users.
            $scopedOccupants                                =   ($d = $this->scopedDeptIds()) !== null
                                                                    ? Employee::where('resort_id', $this->resort_id)->whereIn('Dept_id', $d)->select('id')
                                                                    : null;
            $OccupiedBed                                    =   AssingAccommodation::where("resort_id", $this->resort_id)
                                                                    ->where('emp_id', '!=', 0)
                                                                    ->when($scopedOccupants, fn ($q) => $q->whereIn('emp_id', $scopedOccupants))
                                                                    ->count();

            $AvailableAccomodation                          =   $scopedOccupants ? null : AssingAccommodation::where("resort_id", $this->resort_id)->where('emp_id', 0)->count();

            $bedStatic                                      =   [];
            $totalOccupiedMaleBeds                          =   0;
            $totalMaleBeds                                  =   0;
            $totalOccupiedFemaleBeds                        =   0;
            $totalFemaleBeds                                =   0;

            // Resort-wide bed totals in three grouped queries (was three queries per building), over the same rooms:
            // those whose BuildingName is one of this resort's buildings.
            $resortBuildings                                =   BuildingModel::where('resort_id', $this->resort_id)->select('id');
            $occupiedByGender                               =   AvailableAccommodationModel::join('assing_accommodations as t1', 't1.available_a_id', '=', 'available_accommodation_models.id')
                                                                    ->where('available_accommodation_models.resort_id', $this->resort_id)
                                                                    ->whereIn('BuildingName', $resortBuildings)
                                                                    ->where('t1.emp_id', '!=', 0)
                                                                    ->whereIn('available_accommodation_models.blockFor', ['Male', 'Female'])
                                                                    ->when($scopedOccupants, fn ($q) => $q->whereIn('t1.emp_id', $scopedOccupants))
                                                                    ->groupBy('available_accommodation_models.blockFor')
                                                                    ->toBase()->selectRaw('available_accommodation_models.blockFor as g, COUNT(t1.id) as c')->pluck('c', 'g');
            $capacity                                       =   AvailableAccommodationModel::where('resort_id', $this->resort_id)
                                                                    ->whereIn('BuildingName', $resortBuildings)
                                                                    ->select(
                                                                        DB::RAW('SUM(CASE WHEN available_accommodation_models.blockFor = \'Female\' THEN available_accommodation_models.Capacity ELSE 0 END) as FemaleAvailableBeds'),
                                                                        DB::RAW('SUM(CASE WHEN available_accommodation_models.blockFor = \'Male\' THEN available_accommodation_models.Capacity ELSE 0 END) as MaleAvailableBeds')
                                                                    )
                                                                    ->first();
            $totalOccupiedMaleBeds                          =   (int) ($occupiedByGender['Male'] ?? 0);
            $totalOccupiedFemaleBeds                        =   (int) ($occupiedByGender['Female'] ?? 0);
            $totalMaleBeds                                  =   0 + ($capacity->MaleAvailableBeds ?? 0);
            $totalFemaleBeds                                =   0 + ($capacity->FemaleAvailableBeds ?? 0);

            // Format output as occupied/total
            $bedStatic                                         = [
                'male_beds_total'                           => $scopedOccupants ? null : $totalMaleBeds,
                'male_beds_occupied'                        => $totalOccupiedMaleBeds,
                'female_beds_total'                         => $scopedOccupants ? null : $totalFemaleBeds,
                'female_beds_occupied'                      => $totalOccupiedFemaleBeds,
            ];

            // Free beds per room for every occupied room in one query (was one query per occupant row).
            // Free = emp_id 0 or NULL, matching the old collection where('emp_id', 0) loose compare.
            $freeBedsByRoom                                 =   AssingAccommodation::whereIn('available_a_id', AvailableAccommodationModel::where('resort_id', $this->resort_id)->select('id'))
                                                                    ->where(fn ($q) => $q->where('emp_id', 0)->orWhereNull('emp_id'))
                                                                    ->groupBy('available_a_id')
                                                                    ->toBase()->selectRaw('available_a_id, count(*) as c')->pluck('c', 'available_a_id');

            $BuildingModel                                  =   BuildingModel::join('bulidng_and_floor_and_rooms as t1', 't1.building_id', '=', 'building_models.id')
                                                                    ->where("building_models.resort_id", $this->resort_id)
                                                                    ->groupBy('building_models.id', 'building_models.id')
                                                                    ->get(['building_models.*', DB::RAW('Count(t1.building_id) as TotalRoom')])
                                                                    ->map(function ($building) use ($freeBedsByRoom, $scopedOccupants) {

                    $accommodations                         =   AvailableAccommodationModel::join('assing_accommodations as t1', 't1.available_a_id', '=', 'available_accommodation_models.id')
                                                                    ->join('employees as t2', 't2.id', '=', 't1.emp_id')
                                                                    ->join('resort_admins as t3', 't3.id', '=', 't2.Admin_Parent_id')
                                                                    ->where('available_accommodation_models.resort_id', $this->resort_id)
                                                                    ->where("BuildingName", $building->id)
                                                                    ->when(($d = $this->scopedDeptIds()) !== null, fn ($q) => $q->whereIn('t2.Dept_id', $d))
                                                                    ->with('availableAccommodationInvItem.inventoryModule', 'accommodationType')
                                                                    ->get(['t1.emp_id', 't3.id as Parentid', 't3.first_name', 't3.last_name', 'available_accommodation_models.*'])
                                                                    ->map(function ($accommodation) use ($freeBedsByRoom, $scopedOccupants) {
                                                                        $accommodation->EmployeeName                    =   ucfirst($accommodation->first_name . ' ' . $accommodation->last_name);
                                                                        $accommodation->profileImg                      =   Common::getResortUserPicture($accommodation->Parentid);
                                                                        $accommodation->AssingAccommodationCount        =   (int) ($freeBedsByRoom[$accommodation->id] ?? 0);
                                                                        $accommodation->bedAvailable                    =   ($accommodation->Capacity == $accommodation->AssingAccommodationCount) ? $accommodation->Capacity : $accommodation->AssingAccommodationCount;
                                                                        if ($scopedOccupants) { // Verify-3 L10: room capacity/free beds belong to no department
                                                                            $accommodation->Capacity = $accommodation->AssingAccommodationCount = $accommodation->bedAvailable = null;
                                                                        }

                                                                        return $accommodation;
                                                                    });

                    $a                                      =   AvailableAccommodationModel::join('assing_accommodations as t1', 't1.available_a_id', '=', 'available_accommodation_models.id')
                                                                    ->where('available_accommodation_models.resort_id', $this->resort_id)
                                                                    ->where("BuildingName", $building->id)
                                                                    ->where("t1.emp_id", 0)
                                                                    ->groupBy('t1.available_a_id')
                                                                    ->first(['available_accommodation_models.id', 'available_accommodation_models.Capacity', DB::raw('COUNT(t1.id ) as AvailableRooms')]);
                    $AvailableRooms                             =   0;
                    if (isset($a->AvailableRooms)) {
                        if ($a->AvailableRooms < $a->Capacity) {
                            $AvailableRooms                     =   1;
                        } else {
                            $AvailableRooms                     =   $a->AvailableRooms;
                        }
                    }

                    $BedCapacity                                =   AvailableAccommodationModel::where('resort_id', $this->resort_id)
                                                                        ->where("BuildingName", $building->id)
                                                                        ->get([DB::RAW('SUM(available_accommodation_models.Capacity) as BedCapacity')]);

                    $AvailableBed                               =   AvailableAccommodationModel::join('assing_accommodations as t1', 't1.available_a_id', '=', 'available_accommodation_models.id')
                                                                        ->where('available_accommodation_models.resort_id', $this->resort_id)
                                                                        ->where("BuildingName", $building->id)
                                                                        ->where("emp_id", 0)
                                                                        // ->groupBy('t1.availabl  e_a_id')
                                                                        ->first([DB::raw('COUNT(t1.id ) as BedCapacity')]);

                    $building->TotalRoom                        =   $scopedOccupants ? null : $building->TotalRoom; // Verify-3 L10
                    $building->AvailableRooms                   =   $scopedOccupants ? null : $AvailableRooms;
                    $building->BedCapacity                      =   $scopedOccupants ? null : (isset($BedCapacity[0]) ? (int)$BedCapacity[0]->BedCapacity : 0);
                    $building->AvailableBed                     =   $scopedOccupants ? null : (isset($AvailableBed) ? $AvailableBed->BedCapacity : 0);
                    return $building;
                });
            $BuildingCountData                              =   BuildingModel::where('resort_id', $this->resort_id)
                                                                    ->orderBy("id", "DESC")
                                                                    ->count();

            $BulidingRoomCountData                          =   BulidngAndFloorAndRoom::where('resort_id', $this->resort_id)->orderBy("id", "DESC")
                                                                    ->count();

            $MaintanaceRequest                              =   MaintanaceRequest::join("employees as t3", "t3.id", "maintanace_requests.Raised_By")
                                                                    ->join("resort_admins as t1", "t1.id", "t3.Admin_Parent_id")
                                                                    ->join("resort_departments as t4", "t4.id", "t3.Dept_id")
                                                                    ->where('maintanace_requests.resort_id', $this->resort_id) // run-5: was every resort's latest requests
                                                                    ->tap(fn ($q) => Common::scopeMaintenanceRequestsForViewer($q, $this->user->GetEmployee)) // W1-A round 4: shared rule
                                                                    ->orderBy('maintanace_requests.created_at', 'desc') // Order by latest
                                                                    ->take(2) // Get only the last 2 records
                                                                    ->whereNotIn('maintanace_requests.Status', ['Closed', 'On-Hold']);

            $MaintanaceRequest                              =   $MaintanaceRequest->leftjoin("resort_admins as t2", "t2.id", "maintanace_requests.Assigned_To")
                                                                    ->with('BuilidngData')->get(['maintanace_requests.*','t1.id as Parentid', 't1.first_name', 't1.last_name', 't3.Emp_id', 't2.id as Assign_Parentid', 't2.first_name as Assign_first_name', 't2.last_name as Assign_last_name'])
                                                                    ->map(function ($row) {
                                                                        $row->RequestedBy = $row->first_name . ' ' . $row->last_name;
                                                                        $row->AssgingedStaff = $row->Assigned_To;
                                                                        $row->Location = $row->BuilidngData->BuildingName . ',Room No - ' . $row->RoomNo . ',Floor No -' . $row->FloorNo;
                                                                        // $row->Date =$row->created_at->format('d M Y');
                                                                        $row->profileImg = Common::getResortUserPicture($row->Parentid);
                                                                        $InventoryModule = InventoryModule::where('resort_id', $this->resort_id)
                                                                            ->where("id", $row->item_id)
                                                                            ->first('ItemName');

                                                                        if (isset($row->Assigned_To)) {
                                                                            $emp = Common::GetEmployeeDetails($row->Assigned_To, $this->resort_id);
                                                                            if ($emp) {
                                                                                $row->Assign_profileImg = Common::getResortUserPicture($emp->Parent_id);
                                                                                $row->Assign_toName     = $emp->first_name . ' ' . $row->last_name;
                                                                            }
                                                                        }
                                                                        $row->EffectedAmenity = isset($InventoryModule) ? ucfirst($InventoryModule->ItemName) : '';
                                                                        return  $row;
                                                                    });

            $currentDate                                    =   Carbon::now()->format('Y-m-d');
            $housekeepingSchedules                          =   HousekeepingSchedules::join('building_models as bm', 'bm.id', '=', 'housekeeping_schedules.BuildingName')
                                                                    ->where('housekeeping_schedules.resort_id', $this->resort_id)
                                                                    ->where('housekeeping_schedules.date',  $currentDate)
                                                                    ->select('housekeeping_schedules.*', 'bm.BuildingName as BName')
                                                                    ->get();

            $accomodationData['total_employee']             =   $EmployeesCount;
            $accomodationData['occupied_bed']               =   $OccupiedBed;
            $accomodationData['available_bed']              =   $AvailableAccomodation;
            $accomodationData['bed_static']                 =   $bedStatic;
            $accomodationData['building_static']            =   $BuildingModel;
            // Verify-3 L10: resort-wide inventory totals, null for a department-scoped HOD/EXCOM like the bed totals.
            $accomodationData['accommodation_building']     =   $scopedOccupants ? null : $BuildingCountData;
            $accomodationData['accommodation_room']         =   $scopedOccupants ? null : $BulidingRoomCountData;
            $accomodationData['MaintanaceRequest']          =   $MaintanaceRequest->toArray();
            $accomodationData['housekeeping_schedules']     =   $housekeepingSchedules;

            $response['status']                             =   true;
            $response['message']                            =   'Accomodation ' . $available_rank . ' Dashboard';
            $response['accomodation_data']                  =   $accomodationData;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function getBuilding()
    {

        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {

            $BuildingData                                   =   BuildingModel::where('resort_id', $this->resort_id)
                                                                    ->orderBy("id", "DESC")
                                                                    ->get();

            $response['status']                             =   true;
            $response['message']                            =   'Building data retrieved successfully';
            $response['building_data']                      =   $BuildingData;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function getBuildingWiseFloor(Request $request)
    {

        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'building_id'                                 =>  'required'
        ]);


        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {
            $building_id                                    =   $request->building_id;
            $BulidngAndFloorAndRoom                         =   BulidngAndFloorAndRoom::where('resort_id', $this->resort_id)
                ->where("building_id", $building_id)
                ->groupBy('Floor')
                ->pluck('Floor');

            $response['status']                             =   true;
            $response['message']                            =   'Floor data retrieved successfully';
            $response['floor_data']                         =   $BulidngAndFloorAndRoom;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function getFloorWiseRooms(Request $request)
    {

        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'building_id'                                   =>    'required',
            'floor'                                         =>    'required'
        ]);


        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {
            $floor                                          =   $request->floor;
            $building_id                                    =   $request->building_id;

            $BulidngAndFloorAndRoom                         =   BulidngAndFloorAndRoom::where('resort_id', $this->resort_id)
                ->where("building_id", $building_id)
                ->where("Floor", $floor)
                ->pluck('Room');

            $response['status']                             =   true;
            $response['message']                            =  'Rooms data retrieved successfully';
            $response['room_data']                          =   $BulidngAndFloorAndRoom;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function getAccommodationType()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {

            $AccommodationType                              =   AccommodationType::where('resort_id', $this->resort_id)->get();

            if ($AccommodationType->isEmpty()) {
                $response['status']                         =   false;
                $response['message']                        =   'No accommodation types found';
                $response['accommodation_type']             =   [];
                return response()->json($response);
            }

            $response['status']                             =   true;
            $response['message']                            =   'Accommodation Type retrieved successfully';
            $response['accommodation_type']                 =   $AccommodationType;
            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function getBuildingWiseEmployee(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'building_id'                                   =>    'required',
            'floor'                                         =>    'required',
            'room'                                          =>    'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }
        try {

            $building_id                                    =   $request->building_id;
            $floor                                          =   $request->floor;
            $room                                           =   $request->room;
            $scopedOccupants                                =   $this->scopedDeptIds() !== null;

            $accommodations                                 =   AvailableAccommodationModel::join('assing_accommodations as t1', 't1.available_a_id', '=', 'available_accommodation_models.id')
                                                                    ->join('employees as t2', 't2.id', '=', 't1.emp_id')
                                                                    ->join('resort_positions as rp', 'rp.id', '=', 't2.Position_id')
                                                                    ->join('resort_admins as t3', 't3.id', '=', 't2.Admin_Parent_id')
                                                                    ->where('available_accommodation_models.resort_id', $this->resort_id)
                                                                    ->where('available_accommodation_models.RoomNo', $room)
                                                                    ->where('available_accommodation_models.Floor', $floor)
                                                                    ->where('available_accommodation_models.BuildingName', $building_id)
                                                                    ->when(($d = $this->scopedDeptIds()) !== null, fn ($q) => $q->whereIn('t2.Dept_id', $d))
                                                                    ->get([
                                                                        't1.emp_id',
                                                                        't3.id as Parentid',
                                                                        't3.first_name',
                                                                        't3.last_name',
                                                                        'rp.position_title',
                                                                        'available_accommodation_models.*'
                                                                    ]);

            // Fetch all assigned accommodations
            $assignedAccommodations                             =   AssingAccommodation::join('employees as t2', 't2.id', '=', 'assing_accommodations.emp_id')
                                                                        ->join('resort_admins as t3', 't3.id', '=', 't2.Admin_Parent_id')
                                                                        ->whereIn("assing_accommodations.available_a_id", $accommodations->pluck('id')) // Get all IDs in one query
                                                                        ->when(($d = $this->scopedDeptIds()) !== null, fn ($q) => $q->whereIn('t2.Dept_id', $d))
                                                                        ->get(['assing_accommodations.available_a_id', 't3.first_name', 't3.last_name', 't3.id as Parentid'])
                                                                        ->groupBy('available_a_id');
            // Group accommodations
            $groupedData                                        =   [];

            foreach ($accommodations as $key => $acc) {
                if (!isset($groupedData[$key])) {
                    $groupedData[$key]                          =   [
                        'emp_id'                                =>  $acc->emp_id,
                        'Parentid'                              =>  $acc->Parentid,
                        'first_name'                            =>  $acc->first_name,
                        'last_name'                             =>  $acc->last_name,
                        'position_title'                        =>  $acc->position_title,
                        'id'                                    =>  $acc->id,
                        'resort_id'                             =>  $acc->resort_id,
                        'BuildingName'                          =>  $acc->BuildingName,
                        'Floor'                                 =>  $acc->Floor,
                        'RoomNo'                                =>  $acc->RoomNo,
                        'Accommodation_type_id'                 =>  $acc->Accommodation_type_id,
                        'RoomType'                              =>  $acc->RoomType,
                        'BedNo'                                 =>  $acc->BedNo,
                        'blockFor'                              =>  $acc->blockFor,
                        'Capacity'                              =>  $acc->Capacity,
                        'CleaningSchedule'                      =>  $acc->CleaningSchedule,
                        'RoomStatus'                            =>  $acc->RoomStatus,
                        'Occupancytheresold'                    =>  $acc->Occupancytheresold,
                        'created_by'                            =>  $acc->created_by,
                        'modified_by'                           =>  $acc->modified_by,
                        'Colour'                                =>  $acc->Colour,
                        'created_at'                            =>  $acc->created_at,
                        'updated_at'                            =>  $acc->updated_at,
                        'AssingAccommodation'                   =>  []
                    ];
                }

                // Assign accommodation data if exists
                $assingAccomData                                =   $assignedAccommodations->get($acc->id, collect())->map(function ($row) {
                    return [
                        'first_name'                            =>  $row->first_name,
                        'last_name'                             =>  $row->last_name,
                        'Parentid'                              =>  $row->Parentid,
                        'EmployeeName'                          =>  ucfirst($row->first_name . ' ' . $row->last_name),
                        'profileImg'                            =>  Common::getResortUserPicture($row->Parentid)
                    ];
                });

                $groupedData[$key]['AssingAccommodation']       =   $assingAccomData;
                $groupedData[$key]['AssingAccommodationCount']  =   $assingAccomData->count();
                $groupedData[$key]['AvailableBedCount']         =   $acc->Capacity - $assingAccomData->count();
                if ($scopedOccupants) { // W1-B round 4: room capacity/free beds belong to no department (as Verify-3 L10)
                    $groupedData[$key]['Capacity'] = $groupedData[$key]['AssingAccommodationCount'] = $groupedData[$key]['AvailableBedCount'] = null;
                }
            }

            $response['status']                             =   true;
            $response['message']                            =   'Building-wise employee data retrieved successfully';
            $response['building_emp_data']                  =   $groupedData;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function accommodationEmployeeDetails($id)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {

            $id                                             =   base64_decode($id);
            $employeData                                    =   AvailableAccommodationModel::join('assing_accommodations as t1', 't1.available_a_id', '=', 'available_accommodation_models.id')
                                                                    ->join('employees as t2', 't2.id', '=', 't1.emp_id')
                                                                    ->join('resort_positions as t4', 't4.id', '=', 't2.Position_id')
                                                                    ->join('resort_departments as t6', 't6.id', '=', 't2.Dept_id')
                                                                    ->join('resort_admins as t3', 't3.id', '=', 't2.Admin_Parent_id')
                                                                    ->join('building_models as t5', 't5.id', '=', 'available_accommodation_models.BuildingName')
                                                                    ->join('bulidng_and_floor_and_rooms as t7', 't7.building_id', '=', 'available_accommodation_models.BuildingName')
                                                                    ->join('accommodation_types as t8', 't8.id', '=', 'available_accommodation_models.Accommodation_type_id')
                                                                    ->where('t2.id', $id)
                                                                    ->where('available_accommodation_models.resort_id', $this->resort_id)
                                                                    ->groupBy('t2.id')
                                                                    ->first(['available_accommodation_models.id as AvailableAccommodation_ID', 'available_accommodation_models.CleaningSchedule', 't8.AccommodationName', 't7.Floor', 't7.Room', 't5.BuildingName as BName', 't6.name as DepartmentName', 't4.position_title', 't2.id as employee_id', 't2.Emp_id', 't3.id as Parentid', 't3.first_name', 't3.last_name', 'available_accommodation_models.*', 't1.effected_date']);

            if (!$employeData) {
                return response()->json(['success' => false, 'message' => 'No accommodation found for this employee.'], 404);
            }
            // HR/GM and Housekeeping HOD/XCOM see every employee's room; any other HOD/EXCOM only their own
            // department's (CLAUDE.md invariant #5) — was resort-wide for every HOD.
            $me = $this->user->GetEmployee;
            $scoped = Common::isHousekeepingHodXcom($me) ? null : Common::getScopedDepartmentIds($me);
            if ($scoped !== null && !in_array((int) Employee::where('id', $employeData->employee_id)->value('Dept_id'), array_map('intval', $scoped), true)) {
                return response()->json(['success' => false, 'message' => 'You can only view employees of your own department.'], 403);
            }

            $AssingAccommodation                            =   AssingAccommodation::where("available_a_id", $employeData->AvailableAccommodation_ID)
                                                                ->where("t2.id", "!=", $employeData->employee_id)
                                                                ->join('employees as t2', 't2.id', '=', 'assing_accommodations.emp_id')
                                                                ->join('resort_admins as t3', 't3.id', '=', 't2.Admin_Parent_id')
                                                                ->get(['t3.first_name', 't3.last_name', 't3.id as Parentid'])->map(function ($row) {
                                                                    $row->EmployeeName = ucfirst($row->first_name . ' ' . $row->last_name);
                                                                    $row->profileImg = Common::getResortUserPicture($row->Parentid);
                                                                    return $row;
                                                                });

            $employeData->profileImg                        =   Common::getResortUserPicture($employeData->Parentid);
            $employeData->EmployeeName                      =   ucfirst($employeData->first_name . ' ' . $employeData->last_name);
            $employeData->effected_date                     =   Carbon::parse($employeData->effected_date)->format('d M Y');
            $now                                            =   Carbon::now();
            $effectedDate                                   =   Carbon::parse($employeData->effected_date);
            $years                                          =   (int) $effectedDate->diffInYears($now, true);
            $months                                         =   (int) $effectedDate->copy()->addYears($years)->diffInMonths($now, true);
            $employeData->effected_date_diff                =   "{$years} year(s), {$months} month(s)";
            $InventoryModule                                =   InventoryModule::where('resort_id', $this->resort_id)->get();
            $empArr                                         =   [];
            $empArr['emp_data']                             =   $employeData;
            $empArr['Inventory']                            =   $InventoryModule;
            $empArr['assign_wtih']                          =   $AssingAccommodation;

            $response['status']                             =   true;
            $response['message']                            =   'Building-wise employee data retrieved successfully';
            $response['building_emp_data']                  =   $empArr;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function hrMaintenanceRequestDashboard()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {

            $employee                                       =   $this->user->GetEmployee;
            $employee_id                                    =   $this->user->GetEmployee->id;

            $baseQuery                                      =   MaintanaceRequest::join("employees as t3", "t3.id", "=", "maintanace_requests.Raised_By")
                                                                    ->join("resort_admins as t1", "t1.id", "=", "t3.Admin_Parent_id")
                                                                    ->join("resort_departments as t4", "t4.id", "=", "t3.Dept_id")
                                                                    ->where('maintanace_requests.resort_id', $this->resort_id)
                                                                    ->tap(fn ($q) => Common::scopeMaintenanceRequestsForViewer($q, $this->user->GetEmployee)); // W1-A round 4: shared rule

            $MaintanaceReqOpenCount                         =   (clone $baseQuery)->where('maintanace_requests.Status', 'Open')->count();
            $MaintanaceReqHighCount                         =   (clone $baseQuery)->where('maintanace_requests.priority', 'High')->count();
            $MaintanaceReqCompleteCount                     =   (clone $baseQuery)->where('maintanace_requests.Status', 'Closed')->count();
            $MaintanaceReqNearingCompletionCount            =   (clone $baseQuery)->where('maintanace_requests.Status', 'In-Progress')->count();

            $EscalationDay                                  =   EscalationDay::where('resort_id', $this->resort_id)->first();

            $inventoryItems                                 =   InventoryModule::where('resort_id', $this->resort_id)->pluck('ItemName', 'id');

            $MaintanaceRequest                              =   (clone $baseQuery)
                                                                    ->whereNotIn('maintanace_requests.Status', ['Closed',\App\Support\MaintenanceStatus::AWAITING])
                                                                    ->orderBy('maintanace_requests.created_at', 'desc')
                                                                    ->get(['maintanace_requests.*','t1.id as Parentid', 't1.first_name', 't1.last_name'])
                                                                    ->map(function ($row) use ($EscalationDay, $inventoryItems) {
                                                                        return $this->formatMaintenanceRow($row, $EscalationDay, $inventoryItems);
                                                                    });

            $completeMaintananceReqQuery                    =   MaintanaceRequest::join("employees as t3", "t3.id", "=", "maintanace_requests.Raised_By")
                                                                    ->join("resort_admins as t1", "t1.id", "=", "t3.Admin_Parent_id")
                                                                    ->join("child_maintanance_requests as cmr", function ($join) use ($employee_id) {
                                                                        $join->on("cmr.maintanance_request_id", "=", "maintanace_requests.id")
                                                                            ->where("cmr.ApprovedBy", "=", $employee_id);
                                                                    })

                                                                    ->join("child_approved_maintanace_requests as camr", function ($join) use ($employee_id) {
                                                                        $join->on("camr.maintanance_request_id", "=", "maintanace_requests.id")
                                                                            ->where("camr.ApprovedBy", "=", $employee_id)
                                                                            ->where("camr.Status", "=", \App\Support\MaintenanceStatus::STEP_ASSIGNED);
                                                                    })
                                                                    ->where("maintanace_requests.resort_id", $this->resort_id)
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

            $data                                           =   [
                'open_req_count'                            =>  $MaintanaceReqOpenCount,
                'high_req_count'                            =>  $MaintanaceReqHighCount,
                'nearing_comp_req_count'                    =>  $MaintanaceReqNearingCompletionCount,
                'complete_req_count'                        =>  $MaintanaceReqCompleteCount,
                'maintanace_request'                        =>  $MaintanaceRequest,
                'maintanace_comp_task'                      =>  $completeMaintananceReqQuery,
            ];

            $response['status']                             =   true;
            $response['message']                            =   'Maintances Request retrieved successfully';
            $response['maintanace_request_data']                 =   $data;
            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * **Helper Function: Format Maintenance Request Row**
     */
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

    public function mainRequestDetails($id)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        try {
            $id                                             =   base64_decode($id);
            $MaintanaceRequest                              =   MaintanaceRequest::join("employees as t3", "t3.id", "=", "maintanace_requests.Raised_By")
                                                                    ->join("resort_admins as t1", "t1.id", "=", "t3.Admin_Parent_id")
                                                                    ->join('resort_positions as rp', 'rp.id', '=', 't3.Position_id')
                                                                    ->where('maintanace_requests.resort_id', $this->resort_id)
                                                                    ->where("maintanace_requests.id", $id)
                                                                    ->first(['maintanace_requests.*','t1.id as Parentid', 't1.first_name', 't1.last_name', 'rp.position_title', 't3.Emp_id']);

            // The join above drops the row (returns null) whenever the
            // request id doesn't exist, was deleted, or belongs to a
            // different resort than the caller — every property write
            // below used to run unconditionally before this check, so a
            // stale/invalid id threw "Attempt to assign property on null"
            // instead of a clean not-found response.
            if (!$MaintanaceRequest) {
                return response()->json(['success' => false, 'message' => 'Maintenance request not found.'], 200);
            }
            if (!$this->mayViewMaintenanceRequest($MaintanaceRequest)) {
                return response()->json(['success' => false, 'message' => 'You are not allowed to view this maintenance request.'], 403);
            }

            $childApprMaintReq                              =   ChildMaintananceRequest::join('child_approved_maintanace_requests as camr','camr.child_maintanance_request_id', '=','child_maintanance_requests.id')
                                                                    ->where('camr.maintanance_request_id',$id)
                                                                    ->get(['camr.id as child_appr_maint_req_id','camr.Status as child_appr_maint_req_status']);

            $childMaintReq                                  =   ChildMaintananceRequest::where('maintanance_request_id',$id)->where('rank',6)->where('Status','In-Progress')
                                                                    ->first();


            $MaintanaceRequest->child_approved_data         =   $childApprMaintReq;
            $MaintanaceRequest->child_accept_status_data    =   $childMaintReq;

            if ($MaintanaceRequest) { // Ensure request exists before processing
                $MaintanaceRequest->profileImg               =   Common::getResortUserPicture($MaintanaceRequest->Parentid);

                // Who it's assigned to (Engineering HOD after approval, or
                // the engineer they hand it to) — was never resolved past
                // the raw employees.id here, unlike the list endpoints.
                $assignedEmployee = $MaintanaceRequest->Assigned_To
                    ? Common::GetEmployeeDetails($MaintanaceRequest->Assigned_To, $this->resort_id)
                    : null;
                $MaintanaceRequest->assigned_to_details = $assignedEmployee ? [
                    'id'               => $MaintanaceRequest->Assigned_To,
                    'name'             => ucfirst($assignedEmployee->first_name . ' ' . $assignedEmployee->last_name),
                    'profile_picture'  => Common::getResortUserPicture($assignedEmployee->Parent_id),
                    'position_title'   => $assignedEmployee->position_title,
                    'Emp_id'           => $assignedEmployee->Emp_id,
                    'department_name'  => $assignedEmployee->department_name,
                    'personal_phone'   => $assignedEmployee->personal_phone,
                ] : null;
                // **Check & Assign Image Path**
                // Image can be a plain filename (web upload) or a
                // json_encode(['Filename'=>..,'Child_id'=>..]) value (mobile
                // "raise request" upload via AWSEmployeeFileUpload) —
                // resolveMaintenanceAttachmentUrl() handles both; the old
                // URL::asset() here always produced a broken URL for the
                // JSON case and only worked for the local disk otherwise.
                if (!empty($MaintanaceRequest->Image)) {
                    $MaintanaceRequest->Image               =   Common::resolveMaintenanceAttachmentUrl($MaintanaceRequest->Image, $this->resort_id);
                }

                // **Check & Assign Video Path**
                if (!empty($s->Video)) {
                    $path_path                              =   config('settings.MaintanceRequest') . '/' . $this->resort_id;
                    $MaintanaceRequest->Video               =   \App\Helpers\StorageHelper::temporaryUrl($path_path . '/' . $MaintanaceRequest->Video);
                }

                // **Check & Assign Image Path**
                // Completed_Image is now written via AWSEmployeeFileUpload()
                // (see engDepartmentStaffMaintenanceReqComplete's AC-01 fix), so
                // it's the same json_encode(['Filename'=>..,'Child_id'=>..])
                // shape as Image above — resolve it the same way instead of a
                // raw temporaryUrl() concatenation, which only ever worked for
                // the old flat-filename value.
                if (!empty($MaintanaceRequest->Completed_Image )) {
                    $MaintanaceRequest->Completed_Image     =   Common::resolveMaintenanceAttachmentUrl($MaintanaceRequest->Completed_Image, $this->resort_id);
                }

                $MaintanaceRequest->BuilidngData;

                $InventoryModule                            =   InventoryModule::where('resort_id', $this->resort_id)
                                                                    ->where("id", $MaintanaceRequest->item_id)
                                                                    ->first('ItemName');

                // item_id is nullable on maintanace_requests (a request isn't
                // always raised against a specific inventory item) — every
                // other EffectedAmenity assignment in this codebase already
                // null-guards $InventoryModule, this one didn't, and threw
                // "Attempt to read property on null" (caught as a generic
                // 500) whenever item_id was null.
                $MaintanaceRequest->EffectedAmenity         =   $InventoryModule ? ucfirst($InventoryModule->ItemName) : '';
            }

            $childMaintCompleteComment                       =   ChildMaintananceRequest::where('maintanance_request_id',$id)->where('rank',6)->where('Status',\App\Support\MaintenanceStatus::STEP_AWAITING)
                                                                    ->first();
                                                                   
            if ($childMaintCompleteComment) {
                $MaintanaceRequest->complete_comment        = $childMaintCompleteComment->comments;
            } else {
                $MaintanaceRequest->complete_comment        = '';
            }

            $response['status']                             =   true;
            $response['message']                            =   'Maintances request details retrieved successfully';
            $response['maintanace_request']                 =   $MaintanaceRequest;
            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function employeeList()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        try {
            $Employeelist                                   =   Employee::join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")
                                                                    ->join('resort_positions as t2', "t2.id", "=", "employees.Position_id")
                                                                    ->select(
                                                                        'employees.id',
                                                                        't1.id as Parentid',
                                                                        't1.first_name',
                                                                        't1.last_name',
                                                                        't1.profile_picture',
                                                                        'employees.Emp_id as EmployeeId',
                                                                        't2.position_title',
                                                                        'employees.rank',
                                                                    )
                                                                    ->groupBy('employees.id')
                                                                    ->where("t1.resort_id", $this->resort_id)
                                                                    ->get()
                                                                    ->map(function ($item) {
                                                                        $item->EmployeeName = ucfirst($item->first_name . ' ' . $item->last_name);
                                                                        $item->Position = ucfirst($item->position_title);
                                                                        $item->profileImg = Common::getResortUserPicture($item->Parentid);
                                                                        $item->Emp_id = $item->EmployeeId;
                                                                        return $item;
                });
            $response['status']                             =   true;
            $response['message']                            =   'Maintances request details retrieved successfully';
            $response['employee_list']                      =   $Employeelist;
            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function hrBedAssign($empId)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $employeeRank                                   =   Employee::where('resort_id', $this->resort_id)->when(($d = $this->scopedDeptIds()) !== null, fn ($q) => $q->whereIn('Dept_id', $d))->find($empId);
            if (!$employeeRank) {
                return response()->json(['success' => false, 'message' => 'Employee not found.'], 404);
            }
            $availableAccommodation                         =   AvailableAccommodationModel::join('accommodation_types as at', 'at.id', '=', 'available_accommodation_models.Accommodation_type_id')
                                                                    ->join('building_models as bm', 'bm.id', '=', 'available_accommodation_models.BuildingName')
                                                                    ->leftJoin('bulidng_and_floor_and_rooms as bf', function ($join) {
                                                                        $join->on('bf.id', '=', 'available_accommodation_models.Floor')
                                                                            ->on('bf.building_id', '=', 'available_accommodation_models.BuildingName');
                                                                    })
                                                                    ->leftJoin('bulidng_and_floor_and_rooms as bfr', function ($join) {
                                                                        $join->on('bfr.Room', '=', 'available_accommodation_models.RoomNo')
                                                                            ->on('bfr.building_id', '=', 'available_accommodation_models.BuildingName')
                                                                            ->on('bfr.Floor', '=', 'available_accommodation_models.Floor');
                                                                    })
                                                                    // ->leftJoin('assing_accommodations as ac', function ($join) {
                                                                    //     $join->on('ac.available_a_id', '=', 'available_accommodation_models.BedNo')->where('ac.emp_id',0); 
                                                                    // })
                                                                    ->where('available_accommodation_models.resort_id', $this->resort_id)
                                                                    ->where('available_accommodation_models.RoomType', $employeeRank->rank)
                                                                    ->select(
                                                                        'available_accommodation_models.*',
                                                                        'at.id as acc_type_id',
                                                                        'at.AccommodationName',
                                                                        'bm.BuildingName as BName',
                                                                        'bm.id as building_id',
                                                                        'bfr.id as room_id',
                                                                        'bfr.Room as room_num',
                                                                        // 'ac.id as Bed_id',   
                                                                        // 'ac.BedNo as bed_no'
                                                                    )
                                                                    ->groupBy(
                                                                        'available_accommodation_models.id',
                                                                        'bm.id',
                                                                        'bf.id',
                                                                        'bfr.id',
                                                                        // 'ac.id' 
                                                                    )
                                                                    ->get()
                                                                    ->groupBy('building_id') // Group accommodations by building
                                                                    ->map(function ($buildingGroup) {
                                                                    return $buildingGroup->map(function ($item) use ($buildingGroup) {
                                                                        $itemArray  =   $item->toArray();
                                                                        $bed_data   =   AssingAccommodation::where('resort_id', $this->resort_id)
                                                                                            ->where('available_a_id', $item->id)
                                                                                            ->where('emp_id', 0)
                                                                                            ->get(['BedNo', 'id'])
                                                                                            ->map(function ($bed) {
                                                                                                return [
                                                                                                    'asssign_id'    => $bed->id,
                                                                                                    'Bed_no'        => $bed->BedNo
                                                                                                ];
                                                                                            });

                                                                        // Collect all floors under the same building
                                                                        $floors = $buildingGroup->groupBy('Floor')->map(function ($floorGroup) use ($bed_data) {
                                                                            return [
                                                                                'Floor'                     => $floorGroup->first()->Floor,
                                                                                'roomData'                  => $floorGroup->groupBy('room_id')->map(function ($roomGroup) use ($bed_data) {
                                                                                    return [
                                                                                        'room_id'           => $roomGroup->first()->room_id,
                                                                                        'room_num'          => $roomGroup->first()->room_num,
                                                                                        'bed_data'          => $bed_data,
                                                                                    ];
                                                                                })->values()
                                                                            ];
                                                                        })->values(); // Ensure unique floors

                                                                        // Add nested structure
                                                                        $itemArray['BuildingData']              = [
                                                                            [
                                                                                'building_id'                   => $itemArray['building_id'],
                                                                                'BuildingName'                  => $itemArray['BName'],
                                                                                'flootData'                     => $floors
                                                                            ]
                                                                        ];

                                                                        return $itemArray;
                                                                    });
                                                                })
                                                                ->collapse() // Flatten back to a single array
                                                                ->toArray();

            // W1-B round 4: free beds / room capacity belong to no department and only HR assigns beds (AC-03) —
            // a department-scoped HOD/EXCOM gets the same empty list as a resort with no free bed.
            if ($this->scopedDeptIds() !== null) {
                $availableAccommodation = [];
            }

            $response['status']                             =   true;
            $response['message']                            =   'Bed assignments data retrieved successfully';
            $response['bed_assign']                 =   $availableAccommodation;

            // Always surface the employee's existing allocation (most are
            // already housed); null only when they truly have no bed.
            $currentBed                                     =   AssingAccommodation::where('emp_id', $empId)->where('resort_id', $this->resort_id)->first();
            $currentAcc                                     =   $currentBed
                                                                ? AvailableAccommodationModel::where('id', $currentBed->available_a_id)
                                                                    ->where('resort_id', $this->resort_id)
                                                                    ->with('accommodationType')
                                                                    ->first()
                                                                : null;
            $response['current_accommodation']              =   $currentAcc ? [
                'accommodation_name'                        =>  $currentAcc->accommodationType->AccommodationName ?? null,
                'building_name'                             =>  BuildingModel::where('id', $currentAcc->BuildingName)->value('BuildingName'),
                'floor'                                     =>  $currentAcc->Floor,
                'room_no'                                   =>  $currentAcc->RoomNo,
                'bed_no'                                    =>  $currentBed->BedNo,
            ] : null;
            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function assignAccommodationToEmp(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        // Audit run-3 §4: housing someone or moving them is the accommodation team's job (web's canWriteAccommodation rule).
        if (!Common::canWriteAccommodation($this->user->GetEmployee)) {
            return response()->json(['success' => false, 'message' => 'You are not allowed to change accommodation.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'emp_id'                                        =>    'required',
            'assign_id'                                     =>    'required',
            'accommodation_type_id'                         =>    'required',
            'building_id'                                   =>    'required',
            'floor'                                         =>    'required',
            'room'                                          =>    'required',
            'bed'                                           =>    'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $assignId                                           =   $request->assign_id;
        $emp_id                                             =   $request->emp_id;

        // Neither the bed record nor the target employee were checked
        // against this resort — a bed could be assigned an emp_id from
        // another resort, or another resort's bed record hijacked by id.
        if (!AssingAccommodation::where('id', $assignId)->where('resort_id', $this->resort_id)->exists()) {
            return response()->json(['success' => false, 'message' => 'Accommodation not found.'], 404);
        }
        if (!Employee::where('id', $emp_id)->where('resort_id', $this->resort_id)->exists()) {
            return response()->json(['success' => false, 'message' => 'Employee not found.'], 404);
        }

        // AC-03: nobody, including HR, may assign themselves a bed.
        if (isset($this->user->GetEmployee) && (int) $emp_id === (int) $this->user->GetEmployee->id) {
            return response()->json(['success' => false, 'message' => 'You cannot assign accommodation to yourself.'], 403);
        }
        try {
            DB::beginTransaction();
            // Inside the transaction: the guard locks the bed row, so two users can't both take it.
            $rankReason = trim((string) $request->input('rank_reason', ''));
            if ($refusal = \App\Services\BedAssignmentGuard::refusal($assignId, $emp_id, $this->resort_id, $rankReason)) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => $refusal], 422);
            }

            $anyAssigned                                    =   AssingAccommodation::where('emp_id', $emp_id)->where('resort_id', $this->resort_id)->first();
            if (!$anyAssigned) {
                AssingAccommodation::where("id", $assignId)->where('resort_id', $this->resort_id)->first()?->update(['emp_id' => $emp_id, "effected_date" => date('Y-m-d')]);

                Common::recordAccommodationHistory(
                    $this->resort_id,
                    $emp_id,
                    null,
                    $assignId,
                    null,
                    date('Y-m-d'),
                    'Initial Assignment' . ($rankReason !== '' ? ' (rank exception: ' . $rankReason . ')' : '')
                );

                $Employeelist                           =   Employee::join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")
                                                                ->join('resort_positions as t2', "t2.id", "=", "employees.Position_id")
                                                                ->join('assing_accommodations as t3', "t3.emp_id", "=", "employees.id")
                                                                ->select(
                                                                    't1.id as Parentid',
                                                                    't1.first_name',
                                                                    't1.last_name',
                                                                    't1.profile_picture',
                                                                    'employees.Emp_id as EmployeeId',
                                                                    't2.position_title',
                                                                    't3.available_a_id',
                                                                    'employees.id as new_emp_id'
                                                                )
                                                                ->where("t3.id", $assignId)
                                                                ->first();
                if ($Employeelist) {
                    $availableAccommodation             =   AvailableAccommodationModel::where("id", $Employeelist->available_a_id)
                        ->where('resort_id', $this->resort_id)
                        ->with('availableAccommodationInvItem.inventoryModule', 'accommodationType') // Eager load relationships
                        ->first();
                    if ($availableAccommodation) {
                        $itemData                       =   [];
                        $item_id                        =   [];
                        // Process inventory items
                        foreach ($availableAccommodation->availableAccommodationInvItem as $item) {
                            $inventoryItem              =   $item->inventoryModule ? ucfirst($item->inventoryModule->ItemName) : 'Unknown';
                            $itemData[]                 =   $inventoryItem;
                        }
                        $data = [
                            'employee'                  =>  [
                                'name'                  =>  ucfirst($Employeelist->first_name . ' ' . $Employeelist->last_name),
                                'position'              =>  ucfirst($Employeelist->position_title),
                                'profile_picture'       =>  Common::getResortUserPicture($Employeelist->Parentid),
                                'emp_id'                =>  $Employeelist->EmployeeId,
                            ],
                            'accommodation'             =>  [
                                'building_name'         =>  $availableAccommodation->BuildingName ?? 'Not Available',
                                'floor'                 =>  $availableAccommodation->Floor ?? 'Not Available',
                                'room_no'               =>  $availableAccommodation->RoomNo ?? 'Not Available',
                                'facilities'            =>  $itemData,
                                'RoomStatus'            =>  $availableAccommodation->RoomStatus ?? 'Not Available',
                                'color'                 =>  $availableAccommodation->accommodationType->Color ?? 'DefaultColor',
                                'accommodation_name'    =>  $availableAccommodation->accommodationType->AccommodationName ?? 'Not Available',
                            ],
                        ];
                    }
                    // Inventory "In use" = units placed in rooms (rule 7); housing someone never changes it.
                } else {
                    $data                               =   [];
                }

                DB::commit();

                try {
                    $assignedBedNo = AssingAccommodation::where('id', $assignId)->value('BedNo');
                    Common::notifyEmployees(
                        $this->resort_id,
                        [(int) $emp_id],
                        'Accommodation Assigned',
                        'You have been assigned to bed ' . ($assignedBedNo ?? '') . '.',
                        'Accommodation',
                        $assignId
                    );
                } catch (\Exception $ne) {
                    \Log::warning('Accommodation assign notification failed: ' . $ne->getMessage());
                }

                $response['status']                             =   true;
                $response['message']                            =   'Bed assigned successfully.';
                $response['bed_assign_data']                    =   $data;
            } else {
                $response['status']                             =   false;
                $response['message']                            =   'Bed Already assigned.';
            }

            return response()->json($response);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['success' => false, 'error' => 'Failed to bed Assigned', 'message' => 'Failed to Assign Bed  '], 500);
        }
    }

    /**
     * Mobile "move" — same purpose as the web portal's
     * AssignAccommodationController::MoveToNext(), for an employee who
     * already has a bed (most employees do — see assignAccommodationToEmp()
     * above, which refuses to reassign someone already housed). Unlike
     * MoveToNext(), the client never has to know/send the employee's OLD
     * bed id — it's resolved server-side from emp_id, matching how this
     * exact lookup already works in assignAccommodationToEmp()'s
     * "already assigned" branch just above.
     */
    public function moveAccommodationForEmp(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        // Audit run-3 §4: housing someone or moving them is the accommodation team's job (web's canWriteAccommodation rule).
        if (!Common::canWriteAccommodation($this->user->GetEmployee)) {
            return response()->json(['success' => false, 'message' => 'You are not allowed to change accommodation.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'emp_id'                                        =>    'required',
            'assign_id'                                     =>    'required',
            'accommodation_type_id'                         =>    'required',
            'building_id'                                   =>    'required',
            'floor'                                         =>    'required',
            'room'                                          =>    'required',
            'bed'                                            =>    'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $assignId                                           =   $request->assign_id;
        $emp_id                                             =   $request->emp_id;
        $reason                                              =   $request->reason ?? 'Moved via mobile';
        $rankReason                                          =   trim((string) ($request->input('rank_reason') ?: $request->reason));

        $newBed = AssingAccommodation::where('id', $assignId)->where('resort_id', $this->resort_id)->first();
        if (!$newBed) {
            return response()->json(['success' => false, 'message' => 'Accommodation not found.'], 404);
        }
        if (!Employee::where('id', $emp_id)->where('resort_id', $this->resort_id)->exists()) {
            return response()->json(['success' => false, 'message' => 'Employee not found.'], 404);
        }

        // AC-03: nobody, including HR, may move themselves to another bed.
        if (isset($this->user->GetEmployee) && (int) $emp_id === (int) $this->user->GetEmployee->id) {
            return response()->json(['success' => false, 'message' => 'You cannot move your own accommodation.'], 403);
        }

        // The whole point of "move" vs "assign": the employee must already
        // be housed somewhere. assignAccommodationToEmp() is first-assign
        // only and actively refuses a re-assignment — this is its
        // counterpart for everyone already in a bed.
        $oldBed = AssingAccommodation::where('emp_id', $emp_id)->where('resort_id', $this->resort_id)->first();
        if (!$oldBed) {
            return response()->json(['success' => false, 'message' => 'Employee has no current accommodation to move from — use assign-accommodation-to-emp instead.'], 422);
        }
        if ($oldBed->id == $newBed->id) {
            return response()->json(['success' => false, 'message' => 'Employee is already assigned to this bed.'], 422);
        }
        try {
            DB::beginTransaction();
            // Inside the transaction: the guard locks the bed row, so two users can't both take it.
            if ($refusal = \App\Services\BedAssignmentGuard::refusal($newBed->id, $emp_id, $this->resort_id, $rankReason)) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => $refusal], 422);
            }

            $oldAvailableAccommodationId = $oldBed->available_a_id;
            $oldEffectedDate = $oldBed->effected_date;

            // Free the old bed, occupy the new one. (effected_date is now
            // in AssingAccommodation::$fillable — was missing, which
            // silently dropped it from every update() call across this
            // module; fixed at the model, see AssingAccommodation.php.)
            $oldBed->update(['emp_id' => 0, 'effected_date' => null]);
            $newBed->update(['emp_id' => $emp_id, 'effected_date' => date('Y-m-d')]);

            Common::recordAccommodationHistory(
                $this->resort_id,
                $emp_id,
                $oldBed->id,
                $newBed->id,
                $oldEffectedDate,
                date('Y-m-d'),
                $rankReason !== '' ? $rankReason : $reason
            );

            // Inventory "In use" = units placed in rooms (rule 7); moving people never changes it.
            $oldAccommodation = $oldAvailableAccommodationId
                ? AvailableAccommodationModel::where('id', $oldAvailableAccommodationId)
                    ->where('resort_id', $this->resort_id)
                    ->first()
                : null;

            $Employeelist = Employee::join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                ->join('resort_positions as t2', 't2.id', '=', 'employees.Position_id')
                ->join('assing_accommodations as t3', 't3.emp_id', '=', 'employees.id')
                ->select(
                    't1.id as Parentid',
                    't1.first_name',
                    't1.last_name',
                    't1.profile_picture',
                    'employees.Emp_id as EmployeeId',
                    't2.position_title',
                    't3.available_a_id',
                    'employees.id as new_emp_id'
                )
                ->where('t3.id', $newBed->id)
                ->where('employees.resort_id', $this->resort_id)
                ->first();

            $data = [];
            if ($Employeelist) {
                $newAccommodation = AvailableAccommodationModel::where('id', $Employeelist->available_a_id)
                    ->where('resort_id', $this->resort_id)
                    ->with('availableAccommodationInvItem.inventoryModule', 'accommodationType')
                    ->first();
                if ($newAccommodation) {
                    $itemData = [];
                    foreach ($newAccommodation->availableAccommodationInvItem as $item) {
                        $inventoryItem = $item->inventoryModule ? ucfirst($item->inventoryModule->ItemName) : 'Unknown';
                        $itemData[] = $inventoryItem;
                    }
                    $buildingModel = BuildingModel::find($newAccommodation->BuildingName);

                    $previousAccommodation = null;
                    if ($oldAccommodation) {
                        $oldBuildingModel = BuildingModel::find($oldAccommodation->BuildingName);
                        $previousAccommodation = [
                            'building_name' => $oldBuildingModel ? $oldBuildingModel->BuildingName : 'N/A',
                            'floor'         => $oldAccommodation->Floor ?? 'N/A',
                            'room_no'       => $oldAccommodation->RoomNo ?? 'N/A',
                            'bed_no'        => $oldBed->BedNo ?? 'N/A',
                        ];
                    }

                    $data = [
                        'employee' => [
                            'name'             => ucfirst($Employeelist->first_name . ' ' . $Employeelist->last_name),
                            'position'         => ucfirst($Employeelist->position_title),
                            'profile_picture'  => Common::getResortUserPicture($Employeelist->Parentid),
                            'emp_id'           => $Employeelist->EmployeeId,
                        ],
                        'accommodation' => [
                            'building_name'      => $buildingModel ? $buildingModel->BuildingName : 'Not Available',
                            'floor'              => $newAccommodation->Floor ?? 'Not Available',
                            'room_no'            => $newAccommodation->RoomNo ?? 'Not Available',
                            'bed_no'             => $newBed->BedNo ?? '-',
                            'facilities'         => $itemData,
                            'RoomStatus'         => $newAccommodation->RoomStatus ?? 'Not Available',
                            'color'              => $newAccommodation->accommodationType->Color ?? 'DefaultColor',
                            'accommodation_name' => $newAccommodation->accommodationType->AccommodationName ?? 'Not Available',
                        ],
                        'previous_accommodation' => $previousAccommodation,
                    ];
                }
            }

            DB::commit();

            try {
                Common::notifyEmployees(
                    $this->resort_id,
                    [(int) $emp_id],
                    'Accommodation Moved',
                    'You have been moved to bed ' . ($newBed->BedNo ?? '') . '.',
                    'Accommodation',
                    $newBed->id
                );
            } catch (\Exception $ne) {
                \Log::warning('Accommodation move notification failed: ' . $ne->getMessage());
            }

            return response()->json([
                'status'          => true,
                'message'         => 'Bed moved successfully.',
                'bed_assign_data' => $data,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency('File: ' . $e->getFile());
            \Log::emergency('Line: ' . $e->getLine());
            \Log::emergency('Message: ' . $e->getMessage());
            return response()->json(['success' => false, 'error' => 'Failed to move bed', 'message' => 'Failed to move accommodation'], 500);
        }
    }

    public function hrRoomInfo(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $accomodationData                               =   [];
            $deptIds                                        =   $this->scopedDeptIds();
            $EmployeesCount                                 =   Employee::join('resort_admins as t1', "t1.id", "=", "employees.Admin_Parent_id")->where("t1.resort_id", $this->resort_id)->when($deptIds !== null, fn ($q) => $q->whereIn('employees.Dept_id', $deptIds))->count();
            // L10: same rule as HR_Dashobard — occupied beds of the viewer's departments; free beds belong to no department (null when scoped).
            $OccupiedBed                                    =   AssingAccommodation::where("resort_id", $this->resort_id)->where('emp_id', '!=', 0)
                                                                    ->when($deptIds !== null, fn ($q) => $q->whereIn('emp_id', Employee::where('resort_id', $this->resort_id)->whereIn('Dept_id', $deptIds ?: [0])->select('id')))
                                                                    ->count();
            $AvailableAccomodation                          =   $deptIds !== null ? null : AssingAccommodation::where("resort_id", $this->resort_id)->where('emp_id', 0)->count();


            $data                                           =   AvailableAccommodationModel::leftJoin('assing_accommodations as t1', 't1.available_a_id', '=', 'available_accommodation_models.id')
                                                                    // run-5 P1: rooms stay visible, but an occupant outside the viewer's departments shows no name/photo.
                                                                    ->leftJoin('employees as e', function ($join) use ($deptIds) {
                                                                        $join->on('e.id', '=', 't1.emp_id');
                                                                        if ($deptIds !== null) {
                                                                            $join->whereIn('e.Dept_id', $deptIds ?: [0]);
                                                                        }
                                                                    })
                                                                    ->leftJoin('resort_admins as rd', "rd.id", "=", "e.Admin_Parent_id")
                                                                    ->leftJoin('resort_positions as rp', "rp.id", "=", "e.Position_id")
                                                                    ->leftJoin('building_models as bm', 'bm.id', '=', 'available_accommodation_models.BuildingName')
                                                                    ->where('available_accommodation_models.resort_id', $this->resort_id)
                                                                    ->when($request->accommodation_type_id, function ($query) use ($request) {
                                                                        return $query->where('available_accommodation_models.Accommodation_type_id', $request->accommodation_type_id);
                                                                    })
                                                                    ->when($request->building_id, function ($query) use ($request) {
                                                                        return $query->where('available_accommodation_models.BuildingName', $request->building_id);
                                                                    })
                                                                    ->when($request->floor, function ($query) use ($request) {
                                                                        return $query->where('available_accommodation_models.Floor', $request->floor);
                                                                    })
                                                                    ->when($request->room_no, function ($query) use ($request) {
                                                                        return $query->where('available_accommodation_models.RoomNo', $request->room_no);
                                                                    })
                                                                    // Verify-3 L10: a department-scoped HOD/EXCOM sees only the beds their own staff hold (the
                                                                    // assignment row carries the occupant's emp_id), not the resort's whole room inventory.
                                                                    ->when($deptIds !== null, fn ($q) => $q->whereNotNull('e.id'))
                                                                    // ->groupBy('available_accommodation_models.id')
                                                                    ->get(['available_accommodation_models.id as available_a_id', 'available_accommodation_models.*', 't1.*', 'rd.id as Parentid', 'rd.first_name', 'rd.last_name', 'rp.position_title', 'bm.BuildingName as BName'])
                                                                    ->map(function ($accommodation) use ($deptIds) {

                                                                        $accommodation->AccommodationName           =   $accommodation->accommodationType->AccommodationName ?? 'Not Available';

                                                                        // Fetch Assigned Accommodation Count where emp_id = 0
                                                                        $AssingAccommodationCount                   =   AssingAccommodation::where("available_a_id", $accommodation->available_a_id)
                                                                            ->where("emp_id", 0) // Filter employees with ID 0
                                                                            ->count();
                                                                        // Calculate Available Beds
                                                                        $accommodation->AssingAccommodationCount    =  $AssingAccommodationCount;

                                                                        // Real occupant photo/name for the room-info card — previously
                                                                        // absent, and BuildingName (an FK, despite the name) came back
                                                                        // as a raw id instead of display text.
                                                                        $accommodation->profileImg                  =  Common::getResortUserPicture($accommodation->Parentid);
                                                                        $accommodation->EmployeeName                 =  $accommodation->Parentid ? ucfirst(trim($accommodation->first_name . ' ' . $accommodation->last_name)) : null;
                                                                        if ($deptIds !== null) { // Verify-3 L10: same as HR_Dashobard — room capacity/free beds are not shown to scoped users
                                                                            $accommodation->Capacity = $accommodation->AssingAccommodationCount = null;
                                                                        }

                                                                        return $accommodation;
                                                                    });

            $accomodationData['total_employee']             =   $EmployeesCount;
            $accomodationData['occupied_bed']               =   $OccupiedBed;
            $accomodationData['available_bed']              =   $AvailableAccomodation;
            $accomodationData['data']                       =   $data;

            $response['status']                             =   true;
            $response['message']                            =   'Room Information retrive successfully.';
            $response['accomodation_data']                  =   $accomodationData;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function empListWithAvailableBed(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'room_type'                                         =>    'required',
            'available_a_id'                                    =>    'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {
            $RoomType                                           =   $request->room_type;
            $available_a_id                                     =   $request->available_a_id;


            if ($RoomType == 1) {
                $emp_grade                                      =   [1, 3, 7, 8];
            } else if ($RoomType == 4) {
                $emp_grade                                      =   [4];
            } else if ($RoomType == 2) {
                $emp_grade                                      =   [2];
            } else if ($RoomType == 5) {
                $emp_grade                                      =   [5];
            } else {
                $emp_grade                                      =   [6];
            }

            $AvailableAccommodationModel                        =   AvailableAccommodationModel::where("id", $available_a_id)
                ->where('resort_id', $this->resort_id)
                ->pluck('blockFor')
                ->map(function ($value) {
                    return strtolower($value);
                });

            // The resort_id filter only appeared inside the LEFT JOIN
            // condition on assing_accommodations, not on employees itself
            // — every employee company-wide (any resort) matching
            // gender+rank with no bed row in the caller's own resort
            // (i.e. every employee outside the caller's resort) was
            // returned, with name/photo/Emp_id.
            $Employees                                          =   Employee::leftJoin('assing_accommodations as t3', function ($join) {
                $join->on('t3.emp_id', '=', 'employees.id')
                    ->where('t3.resort_id', '=', $this->resort_id);
            })
                ->join('resort_admins as t1', 't1.id', '=', 'employees.Admin_Parent_id')
                ->join('resort_positions as t2', 't2.id', '=', 'employees.Position_id')
                ->where('employees.resort_id', $this->resort_id)
                ->when(($d = $this->scopedDeptIds()) !== null, fn ($q) => $q->whereIn('employees.Dept_id', $d))
                ->select(
                    't1.id as Parentid',
                    't1.first_name',
                    't1.last_name',
                    't1.profile_picture',
                    'employees.Emp_id',
                    'employees.id as EmployeeId',
                    't2.position_title',
                    't3.available_a_id'
                )
                ->whereIn('t1.gender', $AvailableAccommodationModel)
                ->whereIn('employees.rank',  $emp_grade) // Normal where for comparison with $RoomType

                ->whereNull('t3.available_a_id')
                ->get();

            // W1-B round 4: a room's free beds belong to no department — empty for a department-scoped HOD/EXCOM.
            $AssingAccommodation                                =  $this->scopedDeptIds() !== null
                ? collect()
                : AssingAccommodation::where('resort_id', $this->resort_id)->where("emp_id", 0)->where("available_a_id", $available_a_id)->get();

            $accomodationData['employee_data']                  =   $Employees;
            $accomodationData['bed_data']                       =   $AssingAccommodation;

            $response['status']                                 =   true;
            $response['message']                                =   'Employee and bed data retrive successfully.';
            $response['accomodation_data']                      =   $accomodationData;

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function houseKeepingAddSchedules(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        // Raised by HR or by the Housekeeping HOD/XCOM (who are notified below); other departments' HOD/EXCOM/GM pass the
        // route's rank check but don't run housekeeping.
        $emp = $this->user->GetEmployee;
        if (!Common::canWriteAccommodation($emp) && !in_array($emp->id ?? null, Common::getResortHousekeepingHodXcomEmployeeIds($this->resort_id))) {
            return response()->json(['success' => false, 'message' => 'Unauthorized: HR or Housekeeping HOD only.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'building_id'                                       =>    'required',
            'floor'                                             =>    'required',
            'room'                                              =>    'required',
            'date'                                              =>    'required|date|after_or_equal:today',   // M11: no past dates
            'time'                                              =>    'required',
            'special_instructions'                              =>    'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {
            DB::beginTransaction();

            $AvailableAccommodationModel                    =   AvailableAccommodationModel::join('assing_accommodations as t1', 't1.available_a_id', '=', 'available_accommodation_models.id')
                                                                    ->where('available_accommodation_models.resort_id', $this->resort_id)
                                                                    ->where("BuildingName", $request->building_id)
                                                                    ->where("Floor", $request->floor)
                                                                    ->where("RoomNo", $request->room)
                                                                    ->first();

            // M11: a room that doesn't exist in this organization was answered "created successfully" with nothing saved.
            if (empty($AvailableAccommodationModel)) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Room ' . $request->room . ' on floor ' . $request->floor . ' was not found in this building.'], 422);
            }

            $housekeepingSchCheck                           =   HousekeepingSchedules::where('resort_id', $this->resort_id)->where('BuildingName', $request->building_id)
                                                                    ->where('Floor', $request->floor)
                                                                    ->where('RoomNo', $request->room)
                                                                    ->where('date',  $request->date)
                                                                    ->where('status', 'Pending')
                                                                    ->first();

            if ($housekeepingSchCheck) {
                DB::rollBack();
                $response['status']                         =   true;
                $response['message']                        =   'Room no-' . $request->room . ' Already Schedule.';
                // $response['data']                           =   $housekeepingSchCheck;
                return response()->json($response);
            }
            // Initialize housekeeping schedule variable
            $houseKeepingSchAdd                             =   null;
            if (!empty($AvailableAccommodationModel)) {
                $roomType                                   =   $AvailableAccommodationModel->RoomType;
                $cleanType                                  =   in_array($roomType, [1, 2, 5]) ? 'Standard' : 'Deep Cleaning';

                $houseKeepingSchAdd                         =   HousekeepingSchedules::create([
                    'resort_id'                             =>  $this->resort_id,
                    'available_a_id'                        =>  $AvailableAccommodationModel->id,
                    'BuildingName'                          =>  $request->building_id,
                    'Floor'                                 =>  $request->floor,
                    'RoomNo'                                =>  $request->room,
                    'date'                                  =>  $request->date,
                    'time'                                  =>  $request->time,
                    'special_instructions'                  =>  $request->special_instructions,
                    'clean_type'                            =>  $cleanType,
                    'status'                                =>  'Pending',
                ]);

                $childHouseKeepingSchedules                 =   ChildHouseKeepingSchedules::create([
                    'resort_id'                             =>  $this->resort_id,
                    'housekeeping_id'                       =>  $houseKeepingSchAdd->id,
                    'ApprovedBy'                            =>  0,
                    'date'                                  =>  date('Y-m-d'),
                    'status'                                =>  'Pending',
                ]);
            }

            DB::commit();

            // HR raising a schedule never told the Housekeeping HOD/XCOM —
            // the request only surfaced if they happened to open the app.
            if ($houseKeepingSchAdd) {
                try {
                    Common::notifyEmployees(
                        $this->resort_id,
                        array_diff(Common::getResortHousekeepingHodXcomEmployeeIds($this->resort_id), [$this->user->GetEmployee->id ?? null]),
                        'New Housekeeping Schedule',
                        'A housekeeping schedule for room ' . $request->room . ' on ' . $request->date . ' has been raised by ' . $this->user->first_name . ' ' . $this->user->last_name . '.',
                        'Accommodation',
                        $houseKeepingSchAdd->id,
                        'housekeeping-schedule-created'
                    );
                } catch (\Throwable $e) {
                    \Log::warning('houseKeepingAddSchedules HOD notify failed: ' . $e->getMessage());
                }
            }

            $response['status']                             =   true;
            $response['message']                            =   'Housekeeping schedule created successfully.';
            $response['accomodation_data']                  =   $houseKeepingSchAdd;
            return response()->json($response);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function hrHouseKeepingDashboard(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $currentDate                                    =   Carbon::now()->format('Y-m-d');

        try {

            $housekeepingSchedules                      =   HousekeepingSchedules::join('building_models as bm', 'bm.id', '=', 'housekeeping_schedules.BuildingName')
                                                                ->where('housekeeping_schedules.resort_id', $this->resort_id);

            if ($request->date) {
                $housekeepingSchedules->where('housekeeping_schedules.date', $request->date);
            } else {
                $housekeepingSchedules->where('housekeeping_schedules.date',  $currentDate);
            }

            $housekeepingSchedules                      =   $housekeepingSchedules->select('housekeeping_schedules.*', 'bm.BuildingName as BName')->get();

            $response['status']                         =   true;
            $response['message']                        =   $housekeepingSchedules->isEmpty() ? 'No schedules found.' : 'Housekeeping Schedule Dashboard.';
            $response['accomodation_data']              =   $housekeepingSchedules;
            return response()->json($response);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function houseKeepingScheView($scheduleId)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            // Decode Schedule ID
            $scheduleId                                     =   base64_decode($scheduleId, true);

            // Check if decoding was successful
            if (!$scheduleId || !is_numeric($scheduleId)) {
                return response()->json(['success' => false, 'message' => 'Invalid Schedule ID'], 200);
            }

            $housekeepingScheView                           =   HousekeepingSchedules::join('building_models as bm', 'bm.id', '=', 'housekeeping_schedules.BuildingName')
                                                                    ->where('housekeeping_schedules.resort_id', $this->resort_id)
                                                                    ->select('housekeeping_schedules.*', 'bm.BuildingName as BName')
                                                                    ->where('housekeeping_schedules.id', $scheduleId)
                                                                    ->first();

            // HOD (2) and EXCOM (1) — was HOD-only, so an EXCOM-headed
            // department showed no contact here at all.
            // "Please Select Employee" only ever offered rank 1/2 — HR could not
            // pick anyone else. Now every active employee in the resort, with
            // an optional ?search= (name / employee id) for the picker.
            $search                                         =   trim((string) request('search', ''));
            $hodData                                        =   Employee::join('resort_admins', 'resort_admins.id', "=", 'employees.Admin_Parent_id')
                                                                    ->leftJoin('resort_departments as rd', 'rd.id', '=', 'employees.Dept_id')
                                                                    ->where('employees.resort_id', $this->resort_id)
                                                                    ->where('employees.status', 'Active')
                                                                    ->when($search !== '', function ($q) use ($search) {
                                                                        $q->where(function ($w) use ($search) {
                                                                            $w->where('resort_admins.first_name', 'like', "%{$search}%")
                                                                              ->orWhere('resort_admins.last_name', 'like', "%{$search}%")
                                                                              ->orWhere('employees.Emp_id', 'like', "%{$search}%")
                                                                              ->orWhereRaw("CONCAT(resort_admins.first_name, ' ', resort_admins.last_name) like ?", ["%{$search}%"]);
                                                                        });
                                                                    })
                                                                    ->orderBy('resort_admins.first_name')
                                                                    ->get(['employees.id', 'employees.Admin_Parent_id', 'employees.resort_id', 'employees.Emp_id', 'employees.rank', 'employees.Dept_id', 'rd.name as department_name', 'resort_admins.first_name', 'resort_admins.last_name']);
            // Prepare response data
            // Who the request was already sent to, so the app can show it and
            // keep the picker locked instead of asking HR to choose again.
            $scheduleRes                                    =   [
                'housekeeping_data'                         =>  $housekeepingScheView,
                'hod_data'                                  =>  $hodData,
                'assigned_to_data'                          =>  $housekeepingScheView ? $this->housekeepingAssigneeInfo($housekeepingScheView->Assigned_To) : null,
            ];

            // Check if the record exists
            if (!$housekeepingScheView) {
                $response['status']                         =   false;
                $response['message']                        =   'No housekeeping schedule found for the given ID.';
                return response()->json($response);
            }

            $response['status']                             =   true;
            $response['message']                            =   'Housekeeping Schedule retrive data successfully.';
            $response['accomodation_data']                  =   $scheduleRes;
            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function houseKeepingAssingHRtoHOD(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        if (!Common::canWriteAccommodation($this->user->GetEmployee)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized: HR access only.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'hod_id'                                            =>    'required',
            'housekeeping_id'                                   =>    'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {

            DB::beginTransaction();
            // Both ids came straight from the client with no resort check.
            $scheduleRow                                    =   HousekeepingSchedules::where('id', $request->housekeeping_id)->where('resort_id', $this->resort_id)->first();
            $assignee                                       =   Employee::where('id', $request->hod_id)->where('resort_id', $this->resort_id)->first();
            if (!$scheduleRow || !$assignee) {
                DB::rollBack();
                return response()->json(['status' => false, 'message' => 'Housekeeping schedule or employee not found.'], 404);
            }

            $assignToHODExists                              =   ChildHouseKeepingSchedules::where("housekeeping_id", $request->housekeeping_id)->where('ApprovedBy', $request->hod_id)->exists();

            if ($assignToHODExists) {
                DB::rollBack();
                return response()->json([
                    'status'                                =>  false,
                    'message'                               =>  'This housekeeping schedule is already assigned to the specified HOD.',
                ], 200);
            }

            $housekeepingSchedules                      =   HousekeepingSchedules::where("id", $request->housekeeping_id)->where('resort_id', $this->resort_id)->update(['Assigned_To' =>  $request->hod_id, 'Status' => 'Open']);
            $assignToHOD                                =   ChildHouseKeepingSchedules::where("housekeeping_id", $request->housekeeping_id)->update(['ApprovedBy' => $this->user->GetEmployee->id, 'Status' => 'Open']);

            if (!$assignToHOD) {
                DB::rollBack();
                return response()->json([
                    'status'                            =>  false,
                    'message'                           =>  'Failed to update housekeeping schedule. Please try again.',
                ], 500);
            }

            $childHouseKeepingSchedules                 =   ChildHouseKeepingSchedules::create([
                'resort_id'                             =>  $this->resort_id,
                'housekeeping_id'                       =>  $request->housekeeping_id,
                'ApprovedBy'                            =>  0,
                'date'                                  =>  date('Y-m-d'),
                'status'                                =>  'Pending',
            ]);

            DB::commit();

            // The picked assignee AND the Housekeeping HOD/XCOM — HR could
            // pick any employee, and the Housekeeping HOD then heard
            // nothing. Deep-link to the schedule (not the child row).
            try {
                Common::notifyEmployees(
                    $this->resort_id,
                    array_diff(
                        array_merge([$assignee->id], Common::getResortHousekeepingHodXcomEmployeeIds($this->resort_id)),
                        [$this->user->GetEmployee->id ?? null]
                    ),
                    'Housekeeping Request',
                    'Housekeeping request for room ' . $scheduleRow->RoomNo . ' has been assigned by ' . $this->user->first_name . ' ' . $this->user->last_name . '.',
                    'Accommodation',
                    $scheduleRow->id,
                    'housekeeping-request-assigned'
                );
            } catch (\Throwable $e) {
                \Log::warning('houseKeepingAssingHRtoHOD notify failed: ' . $e->getMessage());
            }

            // Return the fresh schedule so the app can refresh in place
            // instead of the user leaving and re-entering the screen. The
            // new child row is an internal 'Pending' placeholder for the
            // next hop; showing its status made detail read "Pending" while
            // the listing (schedule status) read "Open". One status, the
            // schedule's, everywhere.
            $freshSchedule                                  =   HousekeepingSchedules::join('building_models as bm', 'bm.id', '=', 'housekeeping_schedules.BuildingName')
                                                                    ->where('housekeeping_schedules.id', $scheduleRow->id)
                                                                    ->select('housekeeping_schedules.*', 'bm.BuildingName as BName')
                                                                    ->first();
            $childArr                                       =   $childHouseKeepingSchedules->toArray();
            $childArr['status']                             =   $freshSchedule->status;

            $response['status']                             =   true;
            $response['message']                            =   'Housekeeping schedule successfully assigned to HOD.';
            $response['hr_to_assing_data']                  =   $childArr;
            $response['housekeeping_data']                  =   $freshSchedule;
            $response['assigned_to_data']                   =   $this->housekeepingAssigneeInfo($assignee->id);
            return response()->json($response);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    private function housekeepingAssigneeInfo($employeeId)
    {
        if (!$employeeId) {
            return null;
        }
        return Employee::join('resort_admins as ra', 'ra.id', '=', 'employees.Admin_Parent_id')
            ->leftJoin('resort_departments as rd', 'rd.id', '=', 'employees.Dept_id')
            ->where('employees.id', $employeeId)
            ->where('employees.resort_id', $this->resort_id)
            ->first(['employees.id', 'employees.Emp_id', 'employees.rank', 'ra.first_name', 'ra.last_name', 'rd.name as department_name']);
    }

    public function hodHouseKeepingDashboard(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $currentDate                                    =   Carbon::now()->format('Y-m-d');
            $filterDate                                     =   $request->input('date', $currentDate); // Use provided date or default to today
            $callerEmployee                                 =   $this->user->GetEmployee;
            $callerDeptId                                   =   $callerEmployee->Dept_id ?? null;

            // Was a strict 1:1 identity match against whichever single employee
            // HR literally picked as Assigned_To/ApprovedBy — any other HOD or
            // EXCOM in that same department got "No schedules found" for a
            // schedule that belongs to their department just as much. Widened
            // to "assigned to me, OR assigned to anyone in my department".
            $housekeepingSchedules                          =   HousekeepingSchedules::join('building_models as bm', 'bm.id', '=', 'housekeeping_schedules.BuildingName')
                                                                    ->leftJoin('employees as assignedEmp', 'assignedEmp.id', '=', 'housekeeping_schedules.Assigned_To')
                                                                    ->where('housekeeping_schedules.resort_id', $this->resort_id)
                                                                    ->where(function ($q) use ($callerEmployee, $callerDeptId) {
                                                                        $q->where('housekeeping_schedules.Assigned_To', $callerEmployee->id);
                                                                        if ($callerDeptId) {
                                                                            $q->orWhere('assignedEmp.Dept_id', $callerDeptId);
                                                                        }
                                                                        // HR can assign to any employee (e.g. an F&B HOD by
                                                                        // mistake); housekeeping schedules are still the
                                                                        // Housekeeping HOD/XCOM's queue, so they see every
                                                                        // schedule that has been sent on to a HOD.
                                                                        if (Common::isHousekeepingHodXcom($callerEmployee)) {
                                                                            $q->orWhereNotNull('housekeeping_schedules.Assigned_To');
                                                                        }
                                                                    })
                                                                    ->whereDate('housekeeping_schedules.date', $filterDate);

            $housekeepingSchedules                          =   $housekeepingSchedules->select('housekeeping_schedules.*', 'bm.BuildingName as BName')->get();

            $assignedHousekeeping                           =   HousekeepingSchedules::join('child_housekeeping_schedules as ch', 'ch.housekeeping_id', '=', 'housekeeping_schedules.id')
                                                                    ->join('employees as e', 'e.id', '=', 'ch.ApprovedBy')
                                                                    ->join('resort_admins', 'e.Admin_Parent_id', '=', 'resort_admins.id')
                                                                    ->where(function ($q) use ($callerEmployee, $callerDeptId) {
                                                                        $q->where('ch.ApprovedBy', $callerEmployee->id);
                                                                        if ($callerDeptId) {
                                                                            $q->orWhere('e.Dept_id', $callerDeptId);
                                                                        }
                                                                    })
                                                                    ->where('ch.status', '=', 'Assigned')
                                                                    ->whereDate('housekeeping_schedules.date', $filterDate)
                                                                    ->select('ch.id', 'housekeeping_schedules.RoomNo', 'housekeeping_schedules.special_instructions', 'housekeeping_schedules.status', 'housekeeping_schedules.clean_type', 'resort_admins.first_name', 'resort_admins.last_name')
                                                                    ->orderBy('housekeeping_schedules.created_at', 'desc')
                                                                    ->distinct()
                                                                    ->get();

            $data                                           =   [
                'housekeepingSchedules'                     =>  $housekeepingSchedules,
                'assignedHousekeeping'                      =>  $assignedHousekeeping
            ];

            $isEmpty = $housekeepingSchedules->isEmpty() && $assignedHousekeeping->isEmpty();

            $response['status']                             =   true;
            $response['message']                            =   $isEmpty ? 'No schedules found.' : 'Housekeeping Schedule Dashboard.';
            $response['accomodation_data']                  =   $data;
            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * HOD's work queue for the Benefit-Grid-driven Housekeeping Request
     * system (HousekeepingRequestController) — this route existed with no
     * controller method behind it at all (500 on every call), which is the
     * concrete reason a Housekeeping HOD could never find a request HR had
     * submitted anywhere in the app. Department-scoped the same way
     * HousekeepingRequestController::requestList() now is, so a HOD only
     * sees their own department's requests while HR/GM (hasFullDataAccess)
     * calling the same rank group would see all of them.
     */
    public function hodAssignedCleaning(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $scopedDeptIds = Common::isHousekeepingHodXcom($this->user->GetEmployee)
                ? null
                : Common::getScopedDepartmentIds($this->user->GetEmployee);

            $requests = HousekeepingRequest::leftJoin('employees as t1', 't1.id', '=', 'housekeeping_requests.employee_id')
                ->leftJoin('resort_admins as t2', 't2.id', '=', 't1.Admin_Parent_id')
                ->join('housekeeping_service_catalog as hsc', 'hsc.id', '=', 'housekeeping_requests.housekeeping_service_id')
                ->where('housekeeping_requests.resort_id', $this->resort_id)
                ->when($scopedDeptIds !== null, function ($query) use ($scopedDeptIds) {
                    return $query->whereIn('t1.Dept_id', $scopedDeptIds);
                })
                ->select(
                    'housekeeping_requests.*',
                    't2.first_name', 't2.last_name',
                    'hsc.name as service_name'
                )
                ->orderBy('housekeeping_requests.created_at', 'desc')
                ->get();

            return response()->json([
                'status'  => true,
                'message' => $requests->isEmpty() ? 'No housekeeping requests found.' : 'Housekeeping requests retrieved successfully.',
                'data'    => $requests,
            ]);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function housekeepingEmployee(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $currentDate                                        =   Carbon::now()->format('Y-m-d');
            $dateToUse = $request->date ?? $currentDate;

            $user                                               =   Auth::guard('api')->user();
            $employee                                           =   $user->GetEmployee;
            $emp_id                                             =   $employee->id;

            $employeeHousekeeping                               =   HousekeepingSchedules::
                                                                        // join("resort_admins as t1", "t1.id", "=", "employees.Admin_Parent_id")
                                                                        join("employees as e", "housekeeping_schedules.assigned_to", "=", 'e.id')
                                                                        ->join("child_housekeeping_schedules as ch", 'ch.housekeeping_id', '=', 'housekeeping_schedules.id')
                                                                        ->where('housekeeping_schedules.date', $dateToUse)
                                                                        ->where(function ($query) use ($emp_id) {
                                                                            $query->where('housekeeping_schedules.Assigned_To', $emp_id)
                                                                                ->orWhere('ch.ApprovedBy', '=', $emp_id)
                                                                                ->orWhere('housekeeping_schedules.created_by', '=', $emp_id);
                                                                        })
                                                                        ->where('ch.ApprovedBy', '!=', '0')
                                                                        ->where('ch.date', $dateToUse)
                                                                        ->select('housekeeping_schedules.id', 'housekeeping_schedules.RoomNo', 'housekeeping_schedules.clean_type', 'housekeeping_schedules.special_instructions', 'housekeeping_schedules.status', 'housekeeping_schedules.time')
                                                                        //             ->distinct())
                                                                        ->distinct()
                                                                        ->get();

            if ($employeeHousekeeping->isempty()) {
                $response['status']                             =   true;
                $response['message']                            =   'No Housekeeping Employee data found on this request.';
                return response()->json($response);
            }

            $response['status']                             =   true;
            $response['message']                            =   'Housekeeping Employee.';
            $response['housekeeping_data']                  =   $employeeHousekeeping;
            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function availableStaffUnderHOD(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {

            // Ensure underEmp_id is an array and not empty
            if (empty($this->underEmp_id) || !is_array($this->underEmp_id)) {
                return response()->json(['success' => false, 'message' => 'No employees found under HOD'], 200);
            }

            $filterAssigned = $request->input('filter_assigned', false); // Default to false if not provided

            $underHODEmployee                                   =   Employee::join('resort_admins', 'resort_admins.id', "=", 'employees.Admin_Parent_id')
                                                                        ->leftJoin('housekeeping_schedules as hs', 'hs.Assigned_To', '=', 'employees.id')
                                                                        ->where('employees.resort_id', $this->resort_id)
                                                                        ->whereIn('employees.id', $this->underEmp_id);

            if ($filterAssigned) {
                $underHODEmployee->where('hs.status', 'Assigned');
            }

            $underHODEmployee = $underHODEmployee->select([
                'employees.id',
                'resort_admins.first_name',
                'resort_admins.last_name'
            ])
                ->groupBy('employees.id', 'resort_admins.first_name', 'resort_admins.last_name') // Ensuring unique employees
                ->get()
                ->map(function ($row) {
                    $row->profileImg = Common::getResortUserPicture($row->id);
                    return $row;
                });

            $response['status']                                 =   true;
            $response['message']                                =   'Housekeeping Schedule Dashboard.';
            $response['available_staff_list']                   =   $underHODEmployee;
            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function hodAssignDeadline(Request $request, $emp_id)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'time'                                              =>    'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {
            $emp_id                                     =   base64_decode($emp_id, true);

            if (!$emp_id || !is_numeric($emp_id)) {
                return response()->json(['success' => false, 'message' => 'Invalid Room ID'], 200);
            }

            $underHODEmployee = Employee::join('resort_admins', 'resort_admins.id', "=", 'employees.Admin_Parent_id')
                ->where('employees.resort_id', $this->resort_id)
                ->whereIn('employees.id', $this->underEmp_id)
                ->get(['employees.id', 'resort_admins.first_name', 'resort_admins.last_name'])
                ->map(function ($row) {
                    $row->profileImg = Common::getResortUserPicture($row->id);
                    return $row;
                });

            // Extract employee IDs from the list
            $allowedEmpIds = $underHODEmployee->pluck('id')->toArray();

            // Check if the given emp_id is in the list
            if (!in_array($emp_id, $allowedEmpIds)) {
                return response()->json(['success' => false, 'message' => 'Employee not under HOD'], 200);
            }

            $updated = HousekeepingSchedules::where('Assigned_to', $emp_id)
                ->update(['time' => $request->time]);

            $updatedRecord = HousekeepingSchedules::where('Assigned_to', $emp_id)->select('id', 'RoomNo', 'time')->get();

            if ($updated) {
                return response()->json([
                    $response['success']                                    =   true,
                    $response['message']                                    =   'Housekeeping available staff under HOD.',
                    $response['deadline_assigned_to']                       =   $updatedRecord,

                ]);
            } else {
                return response()->json([
                    $response['success']                                 =   false,
                    $response['message']   = 'No record found for the given employee.',
                ], 200);
            }

            $response['message']                                =   'Housekeeping available staff under HOD.';
            // $response['available_staff_list']                   =   $underHODEmployee;
            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function houseKeepingAssingHODtoEmp(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'emp_id'                                            =>    ['required', \Illuminate\Validation\Rule::in($this->underEmp_id)],
            'housekeeping_id'                                   =>    'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {

            DB::beginTransaction();
            // Scoped to this resort — was an unscoped id lookup, letting a
            // HOD of resort A write into a housekeeping schedule that
            // belongs to resort B (X-02b). emp_id is scoped above to
            // $this->underEmp_id (this HOD's own subordinates).
            $housekeepingScheduleExists                     =   HousekeepingSchedules::where('resort_id', $this->resort_id)->where('id', $request->housekeeping_id)->exists();
            if (!$housekeepingScheduleExists) {
                return response()->json(['success' => false, 'message' => 'Housekeeping schedule not found.'], 404);
            }

            $assignToHODExists                              =   ChildHouseKeepingSchedules::where("housekeeping_id", $request->housekeeping_id)->where('ApprovedBy', $request->emp_id)->exists();

            if ($assignToHODExists) {
                return response()->json([
                    'status'                                =>  false,
                    'message'                               =>  'This housekeeping schedule is already assigned to the specified HOD.',
                ], 200);
            }

            $housekeepingSchedules                      =   HousekeepingSchedules::where('resort_id', $this->resort_id)->where("id", $request->housekeeping_id)->update(['Assigned_To' =>  $request->emp_id, 'Status' => 'Assigned']);
            $assignToHOD                                =   ChildHouseKeepingSchedules::where("housekeeping_id", $request->housekeeping_id)->where('Status', '=', 'Pending')->update(['ApprovedBy' => $this->user->GetEmployee->id, 'Status' => 'Assigned']);

            if (!$assignToHOD) {
                DB::rollBack();
                return response()->json([
                    'status'                            =>  false,
                    'message'                           =>  'Failed to update housekeeping schedule. Please try again.',
                ], 500);
            }

            $childHouseKeepingSchedules                 =   ChildHouseKeepingSchedules::create([
                'resort_id'                             =>  $this->resort_id,
                'housekeeping_id'                       =>  $request->housekeeping_id,
                'ApprovedBy'                            =>  0,
                'date'                                  =>  date('Y-m-d'),
                'status'                                =>  'Pending',
            ]);

            // Send In App Notification to the assigned employee — HR->HOD leg
            // above already notifies the HOD; the HOD->employee leg (the
            // actual line worker who'll do the task) never did.
            Common::sendMobileNotification(
                $this->resort_id,
                2,
                null,
                null,
                'Housekeeping Task Assigned',
                'A housekeeping task has been assigned to you by ' . $this->user->first_name . ' ' . $this->user->last_name,
                'Accommodation',
                [$request->emp_id],
                $childHouseKeepingSchedules->id,
                false,
                'housekeeping-task-assigned'
            );

            DB::commit();

            $response['status']                             =   true;
            $response['message']                            =   'Housekeeping schedule successfully assigned to HOD.';
            $response['hr_to_assing_data']                  =   $childHouseKeepingSchedules;
            return response()->json($response);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function empAcceptHousekeeping($room_Id)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $roomId                                     =   base64_decode($room_Id, true);

            if (!$roomId || !is_numeric($roomId)) {
                return response()->json(['success' => false, 'message' => 'Invalid Room ID'], 200);
            }

            $user                                               =   Auth::guard('api')->user();
            $employee                                           =   $user->GetEmployee;
            $emp_id                                             =   $employee->id;

            $acceptHousekeeping = HousekeepingSchedules::join('child_housekeeping_schedules as ch', 'ch.housekeeping_id', '=', 'housekeeping_schedules.id')
                ->join('employees as e', 'e.id', '=', 'housekeeping_schedules.Assigned_To')
                ->where('housekeeping_schedules.resort_id', $this->resort_id)
                ->where('housekeeping_schedules.id', $roomId)
                ->where('ch.ApprovedBy', '!=', '0')
                ->where('housekeeping_schedules.status', 'Assigned')
                ->where(function ($query) use ($emp_id) {
                    $query->where('housekeeping_schedules.Assigned_To', $emp_id)
                        ->orWhere('ch.ApprovedBy', '=', $emp_id)
                        ->orWhere('housekeeping_schedules.created_by', '=', $emp_id);
                })
                ->select('ch.id', 'housekeeping_schedules.id as hs_id', 'ch.status')
                ->distinct()
                ->get();

            if (!$acceptHousekeeping->isEmpty()) {
                $housekeepingIds = $acceptHousekeeping->pluck('hs_id')->toArray();
                DB::table('housekeeping_schedules')
                    ->whereIn('id', $housekeepingIds)
                    ->update(['status' => 'In-Progress']);

                $updatedHousekeeping = DB::table('housekeeping_schedules as hs')
                    ->whereIn('id', $housekeepingIds)
                    ->select('hs.id', 'hs.RoomNo', 'hs.status')
                    ->get();

                // Notify the HOD who assigned this task — they never learned
                // it was picked up otherwise.
                $hodIds = ChildHouseKeepingSchedules::whereIn('housekeeping_id', $housekeepingIds)
                    ->where('Status', 'Assigned')
                    ->pluck('ApprovedBy')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                if (!empty($hodIds)) {
                    Common::sendMobileNotification(
                        $this->resort_id,
                        2,
                        null,
                        null,
                        'Housekeeping Task Accepted',
                        $user->first_name . ' ' . $user->last_name . ' has accepted the housekeeping task for Room No- ' . ($updatedHousekeeping->first()->RoomNo ?? ''),
                        'Accommodation',
                        $hodIds,
                        $roomId,
                        false,
                        'housekeeping-task-accepted'
                    );
                }

                $response['status']                             =   true;
                $response['message']                            =   'Housekeeping Schedule status changed successfully.';
                $response['accomodation_data']                  =   $updatedHousekeeping;
                return response()->json($response);
            }

            $response['status']                             =   true;
            $response['message']                            =   'Housekeeping Schedule status is not Assigned.';
            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function empAddTaskHousekeeping(Request $request, $room_Id)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $roomId                                     =   base64_decode($room_Id, true);

            if (!$roomId || !is_numeric($roomId)) {
                return response()->json(['success' => false, 'message' => 'Invalid Room ID'], 200);
            }

            $validator = Validator::make(
                $request->all(),
                [
                    'document_path' => 'file|mimes:jpg,jpeg,png,gif,svg,webp,heic,heif|max:2048',
                    'status' => 'required|in:Complete,On-Hold',
                ],
                [
                    'document_path.mimes' => 'The image must be a type of:jpg,jpeg,png,gif,svg,webp,heic,heif',
                ]
            );

            if ($validator->fails()) {
                return response()->json($validator->errors(), 400);
            }

            $user                                               =   Auth::guard('api')->user();
            $employee                                           =   $user->GetEmployee;
            $emp_id                                             =   $employee->id;

            $updateHousekeeping                                 =   HousekeepingSchedules::join('child_housekeeping_schedules as ch', 'ch.housekeeping_id', '=', 'housekeeping_schedules.id')
                                                                        ->join('employees as e', 'e.id', '=', 'housekeeping_schedules.Assigned_To')
                                                                        ->where('housekeeping_schedules.resort_id', $this->resort_id)
                                                                        ->where('housekeeping_schedules.id', $roomId)
                                                                        ->where('ch.ApprovedBy', '!=', '0')
                                                                        ->where('housekeeping_schedules.status', 'In-Progress')
                                                                        ->where(function ($query) use ($emp_id) {
                                                                            $query->where('housekeeping_schedules.Assigned_To', $emp_id)
                                                                                ->orWhere('ch.ApprovedBy', '=', $emp_id)
                                                                                ->orWhere('housekeeping_schedules.created_by', '=', $emp_id);
                                                                        })
                                                                        ->select('housekeeping_schedules.id as housekeeping_id', 'housekeeping_schedules.Assigned_To as emp_id')
                                                                        ->distinct()
                                                                        ->first();

            if (!$updateHousekeeping) {
                return response()->json(['status' => 'false', 'message' => 'Unauthorized to update status for this room or no data found for given room'], 200);
            }

            $housekeeping_id = $updateHousekeeping->housekeeping_id;
            $emp_id = $updateHousekeeping->emp_id;

            $housekeeping = HousekeepingSchedules::find($roomId);
            $housekeeping->status = $request->status;
            $housekeeping->save();

            // Fetch Employee ID for folder naming
            $getEmp = Employee::find($emp_id);
            $Emp_id = $getEmp->Emp_id;

            // $housekeeping_doc_path = config('settings.Housekeeping_Images');
            // $dynamic_path = $housekeeping_doc_path . '/' . $Emp_id; // Employee-specific folder

            // Create directory if it doesn’t exist
            // $absolute_path = public_path($dynamic_path);
            // if (!File::exists($absolute_path)) {
            //     File::makeDirectory($absolute_path, 0755, true);
            // }

            $imagePaths = [];
            if ($request->hasFile('document_path')) {
                foreach ($request->file('document_path') as $uploadedFile) {

                   $SubFolder="HousekeepingImages";
                    $status =   Common::AWSEmployeeFileUpload($this->resort_id,$uploadedFile, $Emp_id,$SubFolder,true);

                    if ($status['status'] == false) {
                        break;
                    } else {
                        if($status['status'] == true && isset($status['Chil_file_id']) && !empty($status['Chil_file_id'])) {
                            $filename = $uploadedFile->getClientOriginalName();
                            $imagePaths[] = ['Filename' => $filename, 'Child_id' => $status['Chil_file_id']];
                        }
                    }
                    
                    $image = new HousekeepingSchedulesImg();
                    $image->resort_id = $this->resort_id;
                    $image->housekeeping_id = $housekeeping_id;
                    $image->emp_id = $emp_id;
                    $image->document_path =  $imagePaths? json_encode($imagePaths) : null;
                    $image->save();

                    $imagePaths[] = '';
                }
            }

            // Notify the HOD who assigned this task — they never learned it
            // was logged/completed otherwise.
            $hodId = ChildHouseKeepingSchedules::where('housekeeping_id', $housekeeping_id)
                ->where('Status', 'Assigned')
                ->value('ApprovedBy');

            if ($hodId) {
                Common::sendMobileNotification(
                    $this->resort_id,
                    2,
                    null,
                    null,
                    'Housekeeping Task Updated',
                    $user->first_name . ' ' . $user->last_name . ' has logged the housekeeping task for Room No- ' . $housekeeping->RoomNo . ' as ' . $housekeeping->status . '.',
                    'Accommodation',
                    [$hodId],
                    $housekeeping_id,
                    false,
                    'housekeeping-task-updated'
                );
            }

            $response['status']                             =   true;
            $response['message']                            =   'Housekeeping status change successfully.';
            $response['updated_emp']                  =   ['id' => $housekeeping->id, 'status' => $housekeeping->status, 'img_path' => $imagePaths];

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function handleMaintananceAction(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        if (!Common::canWriteAccommodation($this->user->GetEmployee)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized: HR access only.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'request_id'                                    =>  'required',
            'action'                                        =>  'required|in:Approved,Rejected,On-Hold',
            // Rejected didn't require a reason either, and the branch below
            // never stored one even when the caller sent it — every
            // rejected request lost its reason, which the detail/listing
            // screens then had nothing to display.
            'reason'                                        =>  'required_if:action,On-Hold,Rejected',
            'hold_until'                                    =>  'required_if:action,On-Hold|date|after_or_equal:today',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {

            // Rule 1 (C3): the Engineering department's EXCOM/HOD, found automatically (rank 11 alone matched nobody).
            $engineeringHeadIds                             =   Common::engineeringHeadIds($this->resort_id);
            $engineeringDepHOD                              =   $engineeringHeadIds ? Employee::find($engineeringHeadIds[0]) : null;

            $requestId                                      =   $request->input('request_id');
            $action                                         =   $request->input('action'); // Approve or Reject
            $reason                                         =   $request->input('reason', null); // Optional comments
            $user                                           =   Auth::guard('api')->user();
            $employee                                       =   $user->GetEmployee;
            $currentApproverId                              =   $employee->id;
            $maintanance                                    =   MaintanaceRequest::where('id', $requestId)->where('resort_id', $this->resort_id)->first();

            if (!$maintanance) {
                return response()->json([
                    'status'                                =>  'error',
                    'message'                               =>  'Maintanance request not found.',
                ], 200);
            }

            // Rule 2: approve / reject only from Pending; hold from Pending or Approved (Open).
            $allowedFrom                                    =   $action === 'On-Hold' ? ['pending', 'Open'] : ['pending'];
            if (!in_array($maintanance->Status, $allowedFrom, true)) {
                return response()->json([
                    'status'                                =>  false,
                    'message'                               =>  $action === 'On-Hold' ? 'Only a pending or approved request can be put on hold.' : 'Action can only be performed on Pending requests.',
                ], 200);
            }

            // Approval assigns the request to the resort's Engineering Dept
            // HOD (rank 11) — without one configured for this resort,
            // $engineeringDepHOD->id below threw on null and this whole
            // action 500'd instead of telling HR what to fix.
            if ($action == 'Approved' && !$engineeringDepHOD) {
                return response()->json([
                    'status'                                =>  false,
                    'message'                               =>  'No Engineering head found: the Engineering department needs an active EXCOM or HOD before maintenance requests can be approved.',
                ], 200);
            }

            if ($action == 'Approved') {
                $maintanance->Status                        =   "Open";
                $maintanance->Assigned_To                   =   $engineeringDepHOD->id;
            } elseif ($action === 'Rejected') {
                $maintanance->Status                        =   "Rejected";
                $maintanance->RejactionReason                =   $reason;
            } elseif ($action === 'On-Hold') {
                $maintanance->status_before_hold            =   $maintanance->Status;   // M8: the hold returns it here
                $maintanance->Status                        =   "On-Hold";
                $maintanance->ReasonOnHold                  =   $reason;
                $maintanance->hold_until                    =   $request->input('hold_until');
                // Cleared so a fresh hold on a previously-expired request
                // fires the expiry notice again (see hold-expiry cron).
                $maintanance->hold_expiry_notified_at       =   null;
            }

            $maintanance->save();
            if ($action == 'Approved') {
                ChildMaintananceRequest::where('maintanance_request_id', $maintanance->id) ->where('resort_id', $this->resort_id)
                    ->update([
                        'Status'                                =>  'Open',
                        'ApprovedBy'                            =>  $action === 'Approved' ? $currentApproverId : DB::raw('ApprovedBy'),
                        'rank'                                  =>  $employee->rank,
                    ]);

                ChildMaintananceRequest::create([
                    'maintanance_request_id'                =>  $requestId,
                    'resort_id'                             =>  $this->resort_id,
                    'ApprovedBy'                            =>  0,
                    'Status'                                =>  'pending',
                    'date'                                  =>  date('Y-m-d'),
                ]);
                
                $hrEmployee                             =   Common::FindResortHR($this->user);
                $hrEmpCode                              =   $hrEmployee->Emp_id ?? ''; // W2-C round 4: a resort with no active HR head

                // Send Mobile Notification to the Engineering head(s), and tell the requester (rule 3)
                Common::sendMobileNotification(
                    $this->resort_id,
                    2,
                    null,
                    null,
                    'Maintenance Request Assigned',
                    "The Maintenance Request for #{$hrEmpCode} has been Approved and assigned to you.{$maintanance->descriptionIssues}",
                    'Maintenance',
                    $engineeringHeadIds,
                    $maintanance->id,
                    false,
                    'maintenance-request-assigned',
                );
                try {
                    Common::notifyEmployees($this->resort_id, [(int) $maintanance->Raised_By], 'Maintenance Request Approved',
                        'Your maintenance request has been approved and sent to Engineering.', 'Accommodation', $maintanance->id);
                } catch (\Throwable $ne) {
                    \Log::warning('Maintenance approve notice failed: ' . $ne->getMessage());
                }

                return response()->json([
                    'status' => true,
                    'message' => "The maintenance request has been successfully {$action} and assigned to the Head of the Engineering Department.",
                ], 200);
            }

            // H5: the requester is told of a rejection (with the reason) or a hold.
            try {
                Common::notifyEmployees($this->resort_id, [(int) $maintanance->Raised_By],
                    $action === 'Rejected' ? 'Maintenance Request Rejected' : 'Maintenance Request On Hold',
                    $action === 'Rejected' ? 'Your maintenance request has been rejected. Reason: ' . $reason
                        : 'Your maintenance request has been put on hold until ' . $maintanance->hold_until . '. Reason: ' . $reason,
                    'Accommodation', $maintanance->id);
            } catch (\Throwable $ne) {
                \Log::warning('Maintenance decision notice failed: ' . $ne->getMessage());
            }

            return response()->json([
                'status' => true,
                'message' => "The maintenance request has been successfully {$action}",
            ], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function engDepartmentHODMaintenanceReqDashboard()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $employee_id                                    =   $this->user->GetEmployee->id;
            $employee                                       =   $this->user->GetEmployee;
            $baseQuery                                      =   MaintanaceRequest::join("employees as t3", "t3.id", "=", "maintanace_requests.Raised_By")
                                                                    ->leftJoin('child_maintanance_requests as cmr', function($join) {
                                                                        $join->on('cmr.maintanance_request_id', '=', 'maintanace_requests.id')
                                                                             ->whereRaw('cmr.id = (SELECT MAX(id) FROM child_maintanance_requests WHERE maintanance_request_id = maintanace_requests.id AND Status != "Pending")');
                                                                        
                                                                    })
                                                                    ->leftJoin("employees as approver", "approver.id", "=", "cmr.ApprovedBy") 
                                                                    ->join("resort_admins as t1", "t1.id", "=", "t3.Admin_Parent_id")
                                                                    ->join("resort_departments as t4", "t4.id", "=", "t3.Dept_id")
                                                                    ->where('maintanace_requests.resort_id', $this->resort_id);

            $EscalationDay                                  =   EscalationDay::where('resort_id', $this->resort_id)->first();

            $inventoryItems                                 =   InventoryModule::where('resort_id', $this->resort_id)->pluck('ItemName', 'id');

            $MaintanaceRequestData                          =   (clone $baseQuery)
                                                                    ->where('maintanace_requests.Assigned_To', $employee_id)
                                                                    ->whereNotIn('maintanace_requests.Status', ['Closed','On-Hold'])
                                                                    ->orderBy('maintanace_requests.created_at', 'desc')
                                                                    ->take(2)
                                                                    ->get(['maintanace_requests.*','t1.id as Parentid', 't1.first_name', 't1.last_name','cmr.ApprovedBy','approver.rank as ApprovedByRank'])
                                                                    ->map(function ($row) use ($EscalationDay, $inventoryItems) {
                                                                        return $this->formatMaintenanceRow($row, $EscalationDay, $inventoryItems);
                                                                    });

            $MaintanaceRequest                              = $MaintanaceRequestData->map(function($MaintanaceRequests) {
                $role                                       = ucfirst(strtolower($MaintanaceRequests->ApprovedByRank ?? ''));
                $rank                                       = config('settings.Position_Rank');
                $role                                       = $rank[$role] ?? '';
                $MaintanaceRequests->status_text            = 'Approved by '.$role ;
                return $MaintanaceRequests;
            });

            $MaintanaceAssignTask                           =   (clone $baseQuery)
                                                                    ->where('cmr.ApprovedBy',$employee_id)
                                                                    ->where('maintanace_requests.Status', 'Assigned')
                                                                    ->orderBy('maintanace_requests.created_at', 'desc')
                                                                    ->take(2)
                                                                    ->groupBy('maintanace_requests.id')
                                                                    ->get(['maintanace_requests.*','t1.id as Parentid', 't1.first_name', 't1.last_name'])
                                                                    ->map(function ($row) use ($EscalationDay, $inventoryItems) {
                                                                        return $this->formatMaintenanceRow($row, $EscalationDay, $inventoryItems);
                                                                    });

            $completeMaintananceReqQuery                    =   MaintanaceRequest::join("employees as t3", "t3.id", "=", "maintanace_requests.Raised_By")
                                                                    ->join("resort_admins as t1", "t1.id", "=", "t3.Admin_Parent_id")
                                                                    ->join("child_maintanance_requests as cmr", function ($join) use ($employee_id) {
                                                                        $join->on("cmr.maintanance_request_id", "=", "maintanace_requests.id")
                                                                            ->where("cmr.ApprovedBy", "=", $employee_id)
                                                                            ->where("cmr.Status", "=", \App\Support\MaintenanceStatus::STEP_ASSIGNED);
                                                                    })
                                                                   
                                                                    ->join("child_approved_maintanace_requests as camr", function ($join) use ($employee_id) {
                                                                        $join->on("camr.maintanance_request_id", "=", "maintanace_requests.id")
                                                                            ->where("camr.ApprovedBy", "=", $employee_id)
                                                                            ->where("camr.Status", "=", \App\Support\MaintenanceStatus::STEP_ASSIGNED);
                                                                    })

                                                                    ->where("maintanace_requests.resort_id", $this->resort_id)
                                                                    ->groupBy('maintanace_requests.id')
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
            $data                                           =   [
                'maintanace_request'                        =>  $MaintanaceRequest,
                'maintanace_assign'                         =>  $MaintanaceAssignTask,
                'maintanace_comp_task'                      =>  $completeMaintananceReqQuery,
            ];

            $response['status']                             =   true;
            $response['message']                            =   'Maintances Request retrieved successfully';
            $response['maintanace_request_data']            =   $data;
            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function engDepartmentHODMaintenanceReqList()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $employee_id                                    =   $this->user->GetEmployee->id;
            $baseQuery                                      =   MaintanaceRequest::join("employees as t3", "t3.id", "=", "maintanace_requests.Raised_By")
                                                                    ->leftJoin('child_maintanance_requests as cmr', function($join) {
                                                                        $join->on('cmr.maintanance_request_id', '=', 'maintanace_requests.id')
                                                                             ->whereRaw('cmr.id = (SELECT MAX(id) FROM child_maintanance_requests WHERE maintanance_request_id = maintanace_requests.id AND Status != "Pending")');
                                                                        
                                                                    })
                                                                    ->leftJoin("employees as approver", "approver.id", "=", "cmr.ApprovedBy") 
                                                                    ->join("resort_admins as t1", "t1.id", "=", "t3.Admin_Parent_id")
                                                                    ->join("resort_departments as t4", "t4.id", "=", "t3.Dept_id")
                                                                    ->where('maintanace_requests.resort_id', $this->resort_id)
                                                                    ->where('maintanace_requests.Assigned_To', $employee_id);


            $EscalationDay                                  =   EscalationDay::where('resort_id', $this->resort_id)->first();

            $inventoryItems                                 =   InventoryModule::where('resort_id', $this->resort_id)->pluck('ItemName', 'id');

            $MaintanaceRequestData                           =   (clone $baseQuery)
                                                                    ->whereNotIn('maintanace_requests.Status', ['Closed','On-Hold'])
                                                                    ->orderBy('maintanace_requests.created_at', 'desc')
                                                                    ->get(['maintanace_requests.*','t1.id as Parentid', 't1.first_name', 't1.last_name','cmr.ApprovedBy','approver.rank as ApprovedByRank'])
                                                                    ->map(function ($row) use ($EscalationDay, $inventoryItems) {
                                                                        return $this->formatMaintenanceRow($row, $EscalationDay, $inventoryItems);
                                                                    });

            $MaintanaceRequest                              = $MaintanaceRequestData->map(function($MaintanaceRequests) {
                $role                                       = ucfirst(strtolower($MaintanaceRequests->ApprovedByRank ?? ''));
                $rank                                       = config('settings.Position_Rank');
                $role                                       = $rank[$role] ?? '';
                $MaintanaceRequests->status_text            = 'Approved by '.$role ;
                return $MaintanaceRequests;
            });
            
            $response['status']                             =   true;
            $response['message']                            =   'Maintances Request retrieved successfully';
            $response['maintanace_request_data']            =   $MaintanaceRequest;
            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function getEmployeesUnderEngHOD()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $employee_id                                    =   $this->user->GetEmployee->id;

            $underEDHODEmployee                             =   Employee::join('resort_admins', 'resort_admins.id', "=", 'employees.Admin_Parent_id')
                                                                        ->where('employees.resort_id', $this->resort_id)
                                                                        ->where('employees.reporting_to', $employee_id)
                                                                        ->select([
                                                                            'employees.id',
                                                                            'resort_admins.first_name',
                                                                            'resort_admins.last_name'
                                                                        ])->get();

            if ($underEDHODEmployee->isEmpty()) {
                return response()->json([
                'status'                                    => false,
                'message'                                   => 'No employees found under this HOD',
                'employees'                                 => []
                ], 200);
            }
            
            $response['status']                             =   true;
            $response['message']                            =   'Employees retrieved successfully';
            $response['employee_list']                      =   $underEDHODEmployee;
            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function engHODAssignEmployees(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'request_id'                                    =>  'required',
            'assing_employee_id'                            =>  'required',
            'comments'                                      =>  'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {
            DB::beginTransaction();
            $employee_id                                    =   $this->user->GetEmployee->id;
            $employee                                       =   $this->user->GetEmployee;
            $requestId                                      =   $request->input('request_id');
            $assingEmployeeId                               =   $request->input('assing_employee_id');
            $maintanance                                    =   MaintanaceRequest::where('id', $requestId)->where('resort_id', $this->resort_id)->first();

            if (!$maintanance) {
                return response()->json(['success' => false, 'message' => 'Maintenance request not found'], 200);
            }
    
            // Rule 2 (H4): an engineer is assigned only to an approved request (Open), never a closed/rejected one.
            if ($maintanance->Status !== "Open") {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => $maintanance->Status === 'Assigned' ? 'This request is already assigned' : 'Only an approved request can be assigned.'
                ], 200);
            }
            // M5: the engineer must be active Engineering staff of this organization.
            if (!Common::isEngineeringStaff($this->resort_id, $assingEmployeeId)) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'The assignee must be an active member of the Engineering department.'], 200);
            }

            $maintanance->Status                            =   "Assigned";
            $maintanance->Assigned_To                       =   $assingEmployeeId;
            $maintanance->save();
            
            ChildMaintananceRequest::where('maintanance_request_id', $maintanance->id)->where('Status','pending')
                ->update([
                    'Status'                                =>  \App\Support\MaintenanceStatus::STEP_ASSIGNED,
                    'ApprovedBy'                            =>  $employee_id,
                    'rank'                                  =>  $employee->rank,
                ]);

            ChildMaintananceRequest::create([
                'maintanance_request_id'                    =>  $requestId,
                'resort_id'                                 =>  $this->resort_id,
                'ApprovedBy'                                =>  0,
                'Status'                                    =>  'pending',
                'date'                                      =>  date('Y-m-d'),
                ]);
            

            Common::sendMobileNotification(
                $this->resort_id,
                2,
                null,
                null,
                'Maintenance Request Assigned',
                "The Maintenance Request for #{$this->user->GetEmployee->Emp_id} has been Approved and assigned to you.{$maintanance->descriptionIssues}",
                'Maintenance',
                [$assingEmployeeId],
                $maintanance->id,
                false,
                'maintenance-request-assigned',
            );

            DB::commit(); // Commit Transaction

            try {
                Common::notifyEmployees($this->resort_id, [(int) $maintanance->Raised_By], 'Maintenance Update',
                    'Your maintenance request has been assigned to a technician.', 'Accommodation', $maintanance->id);
            } catch (\Throwable $ne) {
                \Log::warning('Maintenance assign notice failed: ' . $ne->getMessage());
            }

            $response['status']                             =   true;
            $response['message']                            =   'Task assigned successfully';
            $response['maintanance_request']                =   $maintanance;
            return response()->json($response);
        } catch (\Exception $e) {
            DB::rollBack(); // Rollback if any error occurs
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function engDepartmentHODMaintenanceReqAssignList()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $employee_id                                    =   $this->user->GetEmployee->id;
            $baseQuery                                      =   MaintanaceRequest::join("employees as t3", "t3.id", "=", "maintanace_requests.Raised_By")
                                                                    ->leftJoin('child_maintanance_requests as cmr', function($join) {
                                                                        $join->on('cmr.maintanance_request_id', '=', 'maintanace_requests.id')
                                                                             ->whereRaw('cmr.id = (SELECT MAX(id) FROM child_maintanance_requests WHERE maintanance_request_id = maintanace_requests.id AND Status != "Pending")');
                                                                        
                                                                    })
                                                                    ->leftJoin("employees as approver", "approver.id", "=", "cmr.ApprovedBy") 
                                                                    ->join("resort_admins as t1", "t1.id", "=", "t3.Admin_Parent_id")
                                                                    ->join("resort_departments as t4", "t4.id", "=", "t3.Dept_id")
                                                                    ->where('maintanace_requests.resort_id', $this->resort_id)
                                                                    ->where('maintanace_requests.Status', 'Assigned');
             // Ensure the employee is assigned to the request (if cmr is present)
            $baseQuery                                      =   $baseQuery->where(function ($query) use ($employee_id) {
                                                                $query->where('cmr.ApprovedBy', $employee_id)
                                                                    ->orWhereNull('cmr.ApprovedBy'); // Ensure requests without cmr records are included
                                                                });

            $EscalationDay                                  =   EscalationDay::where('resort_id', $this->resort_id)->first();

            $inventoryItems                                 =   InventoryModule::where('resort_id', $this->resort_id)->pluck('ItemName', 'id');

            $assignRequestData                              =   (clone $baseQuery)
                                                                    ->whereNotIn('maintanace_requests.Status', ['Closed','On-Hold'])
                                                                    ->orderBy('maintanace_requests.created_at', 'desc')
                                                                    ->get(['maintanace_requests.*','t1.id as Parentid', 't1.first_name', 't1.last_name','cmr.ApprovedBy','approver.rank as ApprovedByRank'])
                                                                    ->map(function ($row) use ($EscalationDay, $inventoryItems) {
                                                                        return $this->formatMaintenanceRow($row, $EscalationDay, $inventoryItems);
                                                                    });
            
            $response['status']                             =   true;
            $response['message']                            =   'Assigned Maintenance Requests retrieved successfully';
            $response['assign_maintanace_request_list']            =   $assignRequestData;
            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function engDepartmentStaffMaintenanceReqDashboard()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try
        {
            $employee_id                                    =   $this->user->GetEmployee->id;
            $baseQuery                                      =   MaintanaceRequest::join("employees as t3", "t3.id", "=", "maintanace_requests.Raised_By")
                                                                    ->leftJoin('child_maintanance_requests as cmr', function($join) {
                                                                        $join->on('cmr.maintanance_request_id', '=', 'maintanace_requests.id')
                                                                             ->whereRaw('cmr.id = (SELECT MAX(id) FROM child_maintanance_requests WHERE maintanance_request_id = maintanace_requests.id AND Status != "Pending")');
                                                                        
                                                                    })
                                                                    ->leftJoin("employees as approver", "approver.id", "=", "cmr.ApprovedBy") 
                                                                    ->join("resort_admins as t1", "t1.id", "=", "t3.Admin_Parent_id")
                                                                    ->join("resort_departments as t4", "t4.id", "=", "t3.Dept_id")
                                                                    ->where('maintanace_requests.resort_id', $this->resort_id);

            $EscalationDay                                  =   EscalationDay::where('resort_id', $this->resort_id)->first();

            $inventoryItems                                 =   InventoryModule::where('resort_id', $this->resort_id)->pluck('ItemName', 'id');

            $MaintanaceRequestData                          =   (clone $baseQuery)
                                                                    ->where('maintanace_requests.Assigned_To', $employee_id)
                                                                    // ->where('maintanace_requests.Status','Assigned')
                                                                    ->orderBy('maintanace_requests.created_at', 'desc')
                                                                    ->get(['maintanace_requests.*','t1.id as Parentid', 't1.first_name', 't1.last_name','cmr.ApprovedBy','approver.rank as ApprovedByRank'])
                                                                    ->map(function ($row) use ($EscalationDay, $inventoryItems) {
                                                                        return $this->formatMaintenanceRow($row, $EscalationDay, $inventoryItems);
                                                                    });

            $response['status']                             =   true;
            $response['message']                            =   'Maintances Request retrieved successfully';
            $response['maintanace_request_list']            =   $MaintanaceRequestData;
            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function engDepartmentStaffMaintenanceReqAccept(Request $request)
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
            // $maintanance                                    =   MaintanaceRequest::find($requestId);
            
            $maintanance                                    =   MaintanaceRequest::where('id', $requestId)
                                                                    ->where('Status', 'Assigned')
                                                                    ->where('Assigned_To', $employee_id)
                                                                    ->where('resort_id', $this->resort_id)
                                                                    ->first();
            
            if (!$maintanance) {
                return response()->json(['success' => false, 'message' => 'Maintenance request not found'], 200);
            }
    
            // Check if Maintenance Request is already in progress
            $existingChildRequest                           =   ChildMaintananceRequest::where('maintanance_request_id', $maintanance->id)
                                                                    ->where('Status', 'In-Progress')
                                                                    ->where('resort_id', $this->resort_id)
                                                                    ->first();

            if ($existingChildRequest) {
                return response()->json(['success' => false, 'message' => 'This maintenance request is already in progress'], 200);
            }


            $updatedRows                                    =   ChildMaintananceRequest::where('maintanance_request_id', $maintanance->id)
                                                                    ->where('Status', 'pending')
                                                                    ->where('resort_id', $this->resort_id)
                                                                    ->update([
                                                                        'Status'    => "In-Progress",
                                                                        'ApprovedBy'=> $employee_id,
                                                                        'rank'      => $employee->rank,
                                                                    ]);
            $maintananceUpdateStatus                        =   MaintanaceRequest::where('id', $maintanance->id)
                                                                    ->where('Status', 'Assigned')
                                                                    ->where('resort_id', $this->resort_id)
                                                                    ->update([
                                                                        'Status'    => "In-Progress",
                                                                    ]);
            
            // If no records were updated, return an error
            if (!$updatedRows) {
                return response()->json(['success' => false, 'message' => 'No pending maintenance request found to update'], 200);
            }

            ChildMaintananceRequest::create([
                'maintanance_request_id'                =>  $requestId,
                'resort_id'                             =>  $this->resort_id,
                'ApprovedBy'                            =>  $employee_id,
                'Status'                                =>  'pending',
                'date'                                  =>  date('Y-m-d'),
            ]);

            // Notify the Engineering Dept HOD who assigned this request —
            // every other transition in this chain notifies someone, this
            // one didn't. Same rank-11 lookup engDepartmentStaffMaintenanceReqComplete()
            // uses below to find who to notify next.
            // C4: the Engineering head(s) by rule 1 (web rows carry no rank), and the requester (rule 3).
            $notifyAccept                                   =   array_values(array_unique(array_merge(Common::engineeringHeadIds($this->resort_id), [(int) $maintanance->Raised_By])));
            Common::sendMobileNotification(
                $this->resort_id,
                2,
                null,
                null,
                'Maintenance Request Accepted',
                "The Maintenance Request for #{$this->user->GetEmployee->Emp_id} has been Accepted by {$employee->first_name} {$employee->last_name}.{$maintanance->descriptionIssues}",
                'Maintenance',
                $notifyAccept,
                $maintanance->id,
                false,
                'maintenance-request-accepted',
            );

            $maintananceReq                                   =   MaintanaceRequest::find($requestId);
            DB::commit(); // Commit Transaction

            $response['status']                             =   true;
            $response['message']                            =   'Approved the task successfully';
            $response['maintanance_request']                =   $maintananceReq;
            return response()->json($response);
        } catch (\Exception $e) {
            DB::rollBack(); // Rollback if any error occurs
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }
    
    public function engDepartmentStaffMaintenanceReqComplete(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'request_id'                                    =>  'required',
            'status'                                        =>  'required',
            'Image'                                         =>  'required|file|mimes:jpeg,png,jpg,heic,heif',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {

            DB::beginTransaction();
            $employee_id                                    =   $this->user->GetEmployee->id;
            $employee                                       =   $this->user->GetEmployee;
            $requestId                                      =   $request->input('request_id');
            $maintanance                                    =   MaintanaceRequest::where('id', $requestId)->where('resort_id', $this->resort_id)->first();

            if (!$maintanance) {
                return response()->json(['success' => false, 'message' => 'Maintenance request not found'], 200);
            }

            if ($request->status == 'Completed') {

                // Was checked only via the ApprovedBy-scoped update() further down,
                // AFTER the uploaded photo was already saved — any authenticated
                // employee could POST any other resort employee's pending
                // request_id and have their file written/stored (and, before the
                // resort_id scope above, even a request from another resort's
                // Completed_Image field overwritten). Verify the caller actually
                // holds this request's pending assignment BEFORE touching the file.
                $assignedChildRequest                           =   ChildMaintananceRequest::where('maintanance_request_id', $maintanance->id)
                                                                    ->where('ApprovedBy', $employee_id)
                                                                    ->where('Status', 'pending')
                                                                    ->where('resort_id', $this->resort_id)
                                                                    ->first();
                if (!$assignedChildRequest) {
                    return response()->json(['success' => false, 'message' => 'You are not assigned to this maintenance request'], 200);
                }

                if ($request->hasFile('Image')) {
                    $imageFile                                  =   $request->file('Image');
                    // Was UploadedFile::move() into a raw relative path, which lands
                    // under public/ (the web root) on a standard request with a
                    // guessable time()+originalname filename — any file type was
                    // accepted, so a crafted filename was a code-execution path.
                    // Use the same AWSEmployeeFileUpload() call createMaintenanceRequests()
                    // uses for this request's own Image field, so Completed_Image is
                    // the same {Filename, Child_id} JSON shape resolveMaintenanceAttachmentUrl()
                    // already expects.
                    $uploadStatus                               =   Common::AWSEmployeeFileUpload($this->resort_id, $imageFile, $employee->Emp_id, 'MaintanceRequest', true);
                    if ($uploadStatus['status'] == true && !empty($uploadStatus['Chil_file_id'])) {
                        $maintanance->Completed_Image           =   json_encode(['Filename' => $imageFile->getClientOriginalName(), 'Child_id' => $uploadStatus['Chil_file_id']]);
                    } else {
                        DB::rollBack();
                        return response()->json(['success' => false, 'message' => $uploadStatus['msg'] ?? 'Attachment upload failed.'], 200);
                    }
                }

                $maintanance->save();

                // Check if Maintenance Request is already in progress
                $existingChildRequest                           =   ChildMaintananceRequest::where('maintanance_request_id', $maintanance->id)
                                                                    ->where('Status', \App\Support\MaintenanceStatus::STEP_AWAITING)
                                                                    ->where('resort_id', $this->resort_id)
                                                                    ->first();
                if ($existingChildRequest) {
                    return response()->json(['success' => false, 'message' => 'This maintenance request is already in progress'], 200);
                }
                $updatedRows                                    =   ChildMaintananceRequest::where('maintanance_request_id', $maintanance->id)
                                                                        ->where('ApprovedBy',$employee_id)
                                                                        ->where('Status', 'pending')
                                                                        ->update([
                                                                            'Status'    => \App\Support\MaintenanceStatus::STEP_AWAITING,
                                                                            'rank'      => $employee->rank,
                                                                            'comments'  => $request->input('comments', null),
                                                                        ]);
                // If no records were updated, return an error
                if (!$updatedRows) {
                    return response()->json(['success' => false, 'message' => 'No pending maintenance request found to update'], 200);
                }

                // C4: the next person is the Engineering head (rule 1), found the same way for web- and phone-routed
                // jobs (web child rows carry no rank, so the old rank-11 lookup found nobody and the job died here).
                $heads                                          =   Common::engineeringHeadIds($this->resort_id);
                $assignStep                                     =   ChildMaintananceRequest::where('maintanance_request_id', $maintanance->id)
                                                                        ->where('Status', \App\Support\MaintenanceStatus::STEP_ASSIGNED)->where('resort_id', $this->resort_id)
                                                                        ->orderByDesc('id')->first();
                $headId                                         =   ($assignStep && in_array((int) $assignStep->ApprovedBy, $heads, true)) ? (int) $assignStep->ApprovedBy : ($heads[0] ?? null);
                if ($headId) {
                    ChildApprovedMaintanaceRequests::create([
                        'resort_id'                     => $this->resort_id,
                        'child_maintanance_request_id'  => $assignStep->id ?? ChildMaintananceRequest::where('maintanance_request_id', $maintanance->id)->orderByDesc('id')->value('id'),
                        'maintanance_request_id'        => $maintanance->id,
                        'ApprovedBy'                    => $headId,
                        'Status'                        => \App\Support\MaintenanceStatus::STEP_ASSIGNED,
                        'date'                          => date('Y-m-d'),
                        'rank'                          => Employee::where('id', $headId)->value('rank'),
                    ]);
                    Common::sendMobileNotification(
                        $this->resort_id,
                        2,
                        null,
                        null,
                        'Maintenance Request Completed',
                        "The Maintenance Request for #{$this->user->GetEmployee->Emp_id} has been Completed and assigned to you.{$request->input('comments', null)}",
                        'Maintenance',
                        [$headId],
                       $maintanance->id,
                        false,
                        'maintenance-request-completed',
                        );
                } else {
                    // No Engineering head at all: the job goes straight to the requester to confirm, never stalls.
                    $maintanance->update(['Status' => \App\Support\MaintenanceStatus::AWAITING]);
                    Common::notifyEmployees($this->resort_id, array_values(array_unique(array_merge([(int) $maintanance->Raised_By], Common::getResortHrEmployeeIds($this->resort_id)))),
                        'Maintenance Request Completed', 'The repair is done. Please confirm it in the app.', 'Accommodation', $maintanance->id);
                }
                
                
            }
            DB::commit(); // Commit Transaction

            $response['status']                             =   true;
            $response['message']                            =   'Comelete the task successfully and assigned to the Head of the Engineering Department for the approval.';
            return response()->json($response);

        } catch (\Exception $e) {
            DB::rollBack(); // Rollback if any error occurs
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function engHODCompleteSendToHR(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'request_id'                                    =>  'required',
            'child_appr_maint_req_id'                       =>  'required', 
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {

            DB::beginTransaction();
            $employee_id                                    =   $this->user->GetEmployee->id;
            $requestId                                      =   $request->input('request_id');
            $childApprMaintReqId                            =   $request->input('child_appr_maint_req_id');
            $maintanance                                    =   MaintanaceRequest::where('id', $requestId)->where('resort_id', $this->resort_id)->first();

            if (!$maintanance) {
                return response()->json(['success' => false, 'message' => 'Maintenance request not found'], 200);
            }

                // Check if Maintenance Request is already in Approved
                $existingChildApprRequest                           =   ChildApprovedMaintanaceRequests::where('id', $childApprMaintReqId)
                                                                            ->where('maintanance_request_id', $requestId)
                                                                            ->where('Status', \App\Support\MaintenanceStatus::STEP_ASSIGNED)
                                                                            ->where('resort_id', $this->resort_id)
                                                                            ->first();
                if (!$existingChildApprRequest) {
                    return response()->json(['success' => false, 'message' => 'This maintenance request is already Approved'], 200);
                }

                                            
            
                $updatedRows                                    =   ChildApprovedMaintanaceRequests::where('id', $childApprMaintReqId)
                                                                        ->where('maintanance_request_id', $maintanance->id)
                                                                        ->where('Status', \App\Support\MaintenanceStatus::STEP_ASSIGNED)
                                                                        ->update([
                                                                            'Status'     => "Approved",
                                                                        ]);
                $maintanance->Status                            = \App\Support\MaintenanceStatus::AWAITING;                                   
                $maintanance->save();

                // C4: the HR person who approved it (the HR head is rank 1/2, not 3), else the organization's HR head.
                $hrIds                                        =   Common::getResortHrEmployeeIds($this->resort_id);
                $findHRChildRequest                           =   ChildMaintananceRequest::where('maintanance_request_id', $maintanance->id)
                                                                        ->whereIn('ApprovedBy', $hrIds ?: [0])
                                                                        ->where('resort_id', $this->resort_id)
                                                                        ->orderBy('id')
                                                                        ->first();
                $hrApproverId                                 =   $findHRChildRequest->ApprovedBy ?? (Common::FindResortHR($this->resort_id)->id ?? ($hrIds[0] ?? null));
                if ($hrApproverId) {
                    ChildApprovedMaintanaceRequests::create([
                        'resort_id'                     => $this->resort_id,
                        'child_maintanance_request_id'  => $findHRChildRequest->id ?? ChildMaintananceRequest::where('maintanance_request_id', $maintanance->id)->orderByDesc('id')->value('id'),
                        'maintanance_request_id'        => $maintanance->id,
                        'ApprovedBy'                    => $hrApproverId,
                        'Status'                        => \App\Support\MaintenanceStatus::STEP_ASSIGNED,
                        'date'                          => date('Y-m-d'),
                        'rank'                          => Employee::where('id', $hrApproverId)->value('rank'),
                    ]);

                    Common::sendMobileNotification(
                        $this->resort_id,
                        2,
                        null,
                        null,
                        'Maintenance Request Completed',
                        "The Maintenance Request for #{$this->user->GetEmployee->Emp_id} has been Completed and assigned to you.{$maintanance->descriptionIssues}",
                        'Maintenance',
                        [$hrApproverId],
                        $maintanance->id,
                        false,
                        'maintenance-request-completed',
                    );
                }

                // If no records were updated, return an error
                if (!$updatedRows) {
                    return response()->json(['success' => false, 'message' => 'No pending maintenance request found to update'], 200);
                }
            
            DB::commit(); // Commit Transaction

            try {
                Common::notifyEmployees($this->resort_id, [(int) $maintanance->Raised_By], 'Maintenance Request Completed',
                    'The repair is done. Please confirm it in the app.', 'Accommodation', $maintanance->id);
            } catch (\Throwable $ne) {
                \Log::warning('Maintenance done notice failed: ' . $ne->getMessage());
            }

            $response['status']                             =   true;
            $response['message']                            =   'Comelete the task successfully and assigned to the HR for the approval.';
            return response()->json($response);

            
        } catch (\Exception $e) {
            DB::rollBack(); // Rollback if any error occurs
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function completeTaskHRSendToStaffAccEmp(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        if (!Common::canWriteAccommodation($this->user->GetEmployee)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized: HR access only.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'request_id'                                    =>  'required',
            'child_appr_maint_req_id'                       =>  'required', 
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {

            DB::beginTransaction();
            $employee_id                                    =   $this->user->GetEmployee->id;
            $requestId                                      =   $request->input('request_id');
            $childApprMaintReqId                            =   $request->input('child_appr_maint_req_id');
            $maintanance                                    =   MaintanaceRequest::where('id', $requestId)->where('resort_id', $this->resort_id)->first();
           
            if (!$maintanance) {
                return response()->json(['success' => false, 'message' => 'Maintenance request not found'], 200);
            }

                // Check if Maintenance Request is already in Approved
                $existingChildApprRequest                   =   ChildApprovedMaintanaceRequests::where('id', $childApprMaintReqId)
                                                                    ->where('maintanance_request_id', $requestId)
                                                                    ->where('Status', \App\Support\MaintenanceStatus::STEP_ASSIGNED)
                                                                    ->where('resort_id', $this->resort_id)
                                                                    ->first();
                if (!$existingChildApprRequest) {
                    return response()->json(['success' => false, 'message' => 'This maintenance request is already Approved'], 200);
                }

                $updatedRows                                =   ChildApprovedMaintanaceRequests::where('id', $childApprMaintReqId)
                                                                    ->where('maintanance_request_id', $maintanance->id)
                                                                    ->where('Status', \App\Support\MaintenanceStatus::STEP_ASSIGNED)
                                                                    ->update([
                                                                        'Status'     => "Approved",
                                                                    ]);


                $employee                                   =   Employee::find($maintanance->Raised_By);
                if (!$employee) {
                    return response()->json(['success' => false, 'message' => 'Employee not found'], 200);
                }   
                // Send Mobile Notification to Staff/Acc/Emp
                Common::sendMobileNotification(
                    $this->resort_id,
                    4,
                    null,
                    null,
                    'Maintenance Request Completed',
                    "The Maintenance Request for #{$employee->Emp_id} has been Completed.".$maintanance->descriptionIssues,
                    'Maintenance',
                    [$maintanance->Raised_By],
                    $maintanance->id,
                    false,
                    'maintenance-request-completed',
                );

                // If no records were updated, return an error
                if (!$updatedRows) {
                    return response()->json(['success' => false, 'message' => 'No pending maintenance request found to update'], 200);
                }
            
            DB::commit(); // Commit Transaction

            $response['status']                             =   true;
            $response['message']                            =   'Successfully request sent to Employee';
            return response()->json($response);

            
        } catch (\Exception $e) {
            DB::rollBack(); // Rollback if any error occurs
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }
}

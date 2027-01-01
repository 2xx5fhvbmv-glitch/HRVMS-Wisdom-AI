<?php

namespace App\Http\Controllers\Resorts\TimeAndAttendance;

use DB;
use Auth;
use Illuminate\Http\Request;
use App\Models\ShiftSettings;
use App\Models\PublicHoliday;
use App\Models\ResortGeoLocation;
use App\Models\ResortHoliday;
use App\Models\ColorTheme;
use App\Helpers\Common;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Validator;
use App\Models\ResortDivision;
use App\Models\ResortDepartment;
use App\Models\ResortSection;
use App\Models\ResortPosition;
use App\Exports\EmployeeAttendanceExport;
use Maatwebsite\Excel\Facades\Excel;
use App\Jobs\ResortHolidayImportJob;
use App\Models\ResortGeofence;
use Carbon\Carbon;
use DateTime;
class ConfigrationController extends Controller
{
    public $resort;
    public function __construct()
    {
        $this->resort = Auth::guard('resort-admin')->user();
    }

    /**
     * A-06 (decided 2026-09-27): T&A settings (shifts, geofence zones,
     * holidays, color themes, attendance export) are HR-only — GM's T&A
     * role is view-only, HOD/EXCOM/MGR get rosters/corrections/OT approval
     * for their own department only, not settings. These actions had zero
     * role check before (resort-portal-login only).
     */
    private function requireHrAccess()
    {
        if (!Common::isHR()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        return null;
    }

    public function index()
    {
            $page_title = 'Configuration';
            $resort_id          = $this->resort->resort_id;
            $ShiftSettings      = ShiftSettings::where("resort_id",$resort_id)->whereNull('retired_at')->get(); // QA M5-H7: retired shifts stay only on old days
            $ResortGeoLocation  = ResortGeoLocation::where("resort_id",$resort_id)->first();
            $PublicHoliday      = PublicHoliday::orderByDesc("id")->get();
            $resort_divisions   = ResortDivision::where('status', 'active')->where('resort_id',$this->resort->resort_id)->get();
            $resort_departments = ResortDepartment::where('status','active')->where('resort_id',$resort_id)->get();
            $colorThemes        = ColorTheme::where('resort_id', $resort_id)->get();
            $geofenceZones      = ResortGeofence::where('resort_id', $resort_id)->orderBy('name')->get();

            return view('resorts.timeandattendance.Configration.index',compact('page_title','resort_divisions','resort_departments','ResortGeoLocation','resort_id','ShiftSettings','PublicHoliday','colorThemes','geofenceZones'));
    }
    public function ShiftStore(Request $request)
    {
        if ($deny = $this->requireHrAccess()) return $deny;

        $ShiftName = $request->ShiftName;
        $StartTime = $request->StartTime;
        $EndTime = $request->EndTime;
        $resort_id = $this->resort->resort_id;
        $Shiftid = $request->id ?? [];
        $validator = Validator::make($request->all(), [
            'ShiftName.*' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                function ($attribute, $value, $fail) use ($request, $Shiftid, $resort_id) {
                    $index = explode('.', $attribute)[1];
                    $startTime = $request->input('StartTime.' . $index);
                    $endTime = $request->input('EndTime.' . $index);
                    $ShiftName = $value;  // Use the current ShiftName value for this index

                    // Skip validation if any time or shift name is empty
                    if (empty($startTime) || empty($endTime) || empty($ShiftName)) {
                        return; // No validation if any of these fields are empty
                    }

                    $query = ShiftSettings::where('ShiftName', $ShiftName)
                        // ->Orwhere('StartTime', $startTime)
                        // ->Orwhere('EndTime', $endTime)
                        ->where('resort_id', $resort_id)->whereNull('retired_at');

                    if (isset($Shiftid[$index]) && !empty($Shiftid[$index])) {
                        $query->where('id', '!=', $Shiftid[$index]);  // Exclude current shift ID if editing
                    }
                    $existingShift = $query->first();
                    if ($existingShift) {
                        $fail("A shift with this name, start time, and end time already exists for this organization.");
                    }
                }
            ],

        ]);
        // QA M5-H7: the rules above were built but never checked.
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }
        foreach ((array) $request->input('ShiftName', []) as $index => $shiftName)
        {
            $totalHours =0;
            $start = new DateTime($request->input('StartTime.' . $index));
            $end = new DateTime($request->input('EndTime.' . $index));
            if ($end < $start)
            {
                $end->modify('+1 day');
            }
            $interval = $start->diff($end);
            $totalHours = $interval->h + ($interval->days * 24);
            $totalMinutes = $interval->i;
            $TotalHours =  $totalHours . ":" . $totalMinutes;
            $shiftData = [
                'ShiftName' => $shiftName,
                'StartTime' => $request->input('StartTime.' . $index),
                'EndTime' => $request->input('EndTime.' . $index),
                // Was $request->input('resort_id') — fully client-controlled,
                // letting any resort-admin create/reassign a shift under any
                // resort_id. $resort_id (above) is the caller's own resort.
                'resort_id' => $resort_id,
                'TotalHours' => $TotalHours
            ];

            // Check if this is an update or a new record
            if (!empty($Shiftid) && isset($Shiftid[$index])) {
                // Update existing shift — was ShiftSettings::find() with zero
                // ownership check, letting any resort-admin edit (and via the
                // resort_id above, even re-tag) another resort's shift.
                $shift = ShiftSettings::where('id', $Shiftid[$index])
                    ->where('resort_id', $resort_id)
                    ->first();
                if ($shift) {
                    $timesChanged = substr((string) $shift->StartTime, 0, 5) !== substr((string) $shiftData['StartTime'], 0, 5)
                        || substr((string) $shift->EndTime, 0, 5) !== substr((string) $shiftData['EndTime'], 0, 5);
                    if ($timesChanged && $this->shiftUsedBefore($shift->id, Carbon::today()->toDateString())) {
                        // QA M5-H7 (rule 9): new times apply from today; past days keep the old shift. The old row is
                        // retired and today's and later roster days move to a new shift with the new times.
                        DB::transaction(function () use ($shift, $shiftData, $resort_id) {
                            $today = Carbon::today()->toDateString();
                            $new = ShiftSettings::create($shiftData);
                            $shift->update(['retired_at' => now()]);
                            DB::table('duty_roster_entries')->where('resort_id', $resort_id)->where('Shift_id', $shift->id)->whereDate('date', '>=', $today)
                                ->update(['Shift_id' => $new->id, 'CheckingTime' => $new->StartTime, 'CheckingOutTime' => $new->EndTime]);
                            DB::table('parent_attendaces')->where('resort_id', $resort_id)->where('Shift_id', $shift->id)->whereDate('date', '>=', $today)
                                ->update(['Shift_id' => $new->id]);
                            DB::table('duty_rosters')->where('resort_id', $resort_id)->where('Shift_id', $shift->id)
                                ->whereIn('id', DB::table('duty_roster_entries')->where('Shift_id', $new->id)->select('roster_id'))
                                ->update(['Shift_id' => $new->id]);
                        });
                    } else {
                        $shift->update($shiftData);
                    }
                }
            }
            else
            {
                $ShiftSettings = ShiftSettings::where('ShiftName', $shiftName)->where('resort_id', $resort_id)->whereNull('retired_at')->first();  
                if(!$ShiftSettings) 
                {
                      ShiftSettings::create($shiftData);
                }
            }
        }
        return response()->json(['success'=>true,'message' => 'Shift settings updated successfully.']);
    }
    /** Whether any roster day or attendance day uses the shift (before $beforeDate when given). */
    private function shiftUsedBefore($shiftId, ?string $beforeDate): bool
    {
        $resortId = $this->resort->resort_id;
        foreach (['duty_roster_entries', 'parent_attendaces'] as $table) {
            $q = DB::table($table)->where('resort_id', $resortId)->where('Shift_id', $shiftId);
            if ($beforeDate) {
                $q->whereDate('date', '<', $beforeDate);
            }
            if ($q->exists()) {
                return true;
            }
        }
        return false;
    }

    public function removeshift(Request $request)
    {
        if ($deny = $this->requireHrAccess()) return $deny;

        try
        {
            DB::beginTransaction();
            $id = $request->id;
            // Was ShiftSettings::find($id) — no resort_id check, letting any
            // resort-admin delete another resort's shift.
            $shift = ShiftSettings::where('id', $id)->where('resort_id', $this->resort->resort_id)->first();
            if (!$shift) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Shift not found.'], 404);
            }
            // QA M5-H7 (rule 9): a shift on any roster day or attendance day is retired (hidden from new rosters,
            // kept for those days) — a hard delete orphaned hundreds of days. The reply said success:false too.
            if ($this->shiftUsedBefore($shift->id, null)) {
                $shift->update(['retired_at' => now()]);
                $message = 'Shift retired: it is hidden from new rosters and kept on the days that already use it.';
            } else {
                $shift->delete();
                $message = 'Shift removed successfully.';
            }

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => $message,
            ]);
        }
        catch (\Exception $e) {

            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Shift Not Delete.'
            ]);
        }
    }
    //    Geo Location
    public function GeoLocation(Request $request)
    {
        if ($guard = $this->requireHrAccess()) return $guard; // audit run-5 W21: base geofence decides every punch
        try
        {
            DB::beginTransaction();
            $page_title = "Geo Location";
            // Was $request->resort_id — fully client-controlled, letting any
            // resort-admin overwrite another resort's base geofence
            // location/polygon. Always use the caller's own resort.
            $resort_id = $this->resort->resort_id;
            $latitude = $request->latitude;
            $longitude = $request->longitude;

            $polygonCoords = $request->polygon_coords;

            $GeoLocation = ResortGeoLocation::updateOrCreate(["resort_id"=>$resort_id],["resort_id"=>$resort_id,'latitude'=>$latitude,'longitude'=>$longitude,'polygon_coords'=>$polygonCoords]);

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => 'Geo Loction Updated'
            ]);
        }
        catch (\Exception $e)
        {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            DB::Rollback();
            return response()->json([
                'success' => false,
                'message' => 'Geo Loction Not Updated'
            ]);
        }
    }

    // ── Geofence Zone CRUD ──────────────────────────────────────────

    public function geofenceList()
    {
        $resort_id = $this->resort->resort_id;
        $zones = ResortGeofence::where('resort_id', $resort_id)->orderBy('name')->get();
        return response()->json(['success' => true, 'zones' => $zones]);
    }

    public function geofencePage()
    {
        $page_title = 'Geofence Zones';
        $resort_id = $this->resort->resort_id;
        $geofenceZones = ResortGeofence::where('resort_id', $resort_id)->orderBy('name')->get();
        $ResortGeoLocation = ResortGeoLocation::where('resort_id', $resort_id)->first();
        return view('resorts.timeandattendance.Configration.geofence-zones', compact('page_title', 'resort_id', 'geofenceZones', 'ResortGeoLocation'));
    }

    public function geofenceStore(Request $request)
    {
        if ($deny = $this->requireHrAccess()) return $deny;

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'color' => 'required|string|max:20',
            'shape_type' => 'required|in:polygon,circle',
            'coordinates' => 'required|string',
            'grace_period' => 'nullable|integer|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        try {
            $zone = ResortGeofence::create([
                'resort_id' => $this->resort->resort_id,
                'name' => $request->name,
                'color' => $request->color,
                'shape_type' => $request->shape_type,
                'coordinates' => $request->coordinates,
                'grace_period' => $request->grace_period ?? 10,
                'status' => 'active',
            ]);

            try {
                Common::notifyEmployees(
                    $this->resort->resort_id,
                    Common::getResortHrEmployeeIds($this->resort->resort_id),
                    'Geofence Zone Created',
                    'Geofence zone "' . $zone->name . '" was created.',
                    'TimeAndAttendance',
                    $zone->id
                );
            } catch (\Exception $ne) {
                \Log::warning('Geofence create notification failed: ' . $ne->getMessage());
            }

            return response()->json(['success' => true, 'message' => 'Geofence zone created.', 'zone' => $zone]);
        } catch (\Exception $e) {
            \Log::error('Geofence store error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to create zone.'], 500);
        }
    }

    public function geofenceUpdate(Request $request, $id)
    {
        if ($deny = $this->requireHrAccess()) return $deny;

        $zone = ResortGeofence::where('id', $id)->where('resort_id', $this->resort->resort_id)->first();
        if (!$zone) {
            return response()->json(['success' => false, 'message' => 'Zone not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'color' => 'required|string|max:20',
            'shape_type' => 'required|in:polygon,circle',
            'coordinates' => 'required|string',
            'grace_period' => 'nullable|integer|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        try {
            $zone->update([
                'name' => $request->name,
                'color' => $request->color,
                'shape_type' => $request->shape_type,
                'coordinates' => $request->coordinates,
                'grace_period' => $request->grace_period ?? 10,
            ]);

            try {
                Common::notifyEmployees(
                    $this->resort->resort_id,
                    Common::getResortHrEmployeeIds($this->resort->resort_id),
                    'Geofence Zone Updated',
                    'Geofence zone "' . $zone->name . '" was updated.',
                    'TimeAndAttendance',
                    $zone->id
                );
            } catch (\Exception $ne) {
                \Log::warning('Geofence update notification failed: ' . $ne->getMessage());
            }

            return response()->json(['success' => true, 'message' => 'Geofence zone updated.', 'zone' => $zone]);
        } catch (\Exception $e) {
            \Log::error('Geofence update error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to update zone.'], 500);
        }
    }

    public function geofenceDelete(Request $request, $id)
    {
        if ($deny = $this->requireHrAccess()) return $deny;

        $zone = ResortGeofence::where('id', $id)->where('resort_id', $this->resort->resort_id)->first();
        if (!$zone) {
            return response()->json(['success' => false, 'message' => 'Zone not found.'], 404);
        }

        $zoneId = $zone->id;
        $zoneName = $zone->name;
        $zone->delete();

        try {
            Common::notifyEmployees(
                $this->resort->resort_id,
                Common::getResortHrEmployeeIds($this->resort->resort_id),
                'Geofence Zone Deleted',
                'Geofence zone "' . $zoneName . '" was deleted.',
                'TimeAndAttendance',
                $zoneId
            );
        } catch (\Exception $ne) {
            \Log::warning('Geofence delete notification failed: ' . $ne->getMessage());
        }

        return response()->json(['success' => true, 'message' => 'Geofence zone deleted.']);
    }

    public function geofenceToggle(Request $request, $id)
    {
        if ($deny = $this->requireHrAccess()) return $deny;

        $zone = ResortGeofence::where('id', $id)->where('resort_id', $this->resort->resort_id)->first();
        if (!$zone) {
            return response()->json(['success' => false, 'message' => 'Zone not found.'], 404);
        }

        $zone->status = $zone->status === 'active' ? 'paused' : 'active';
        $zone->save();

        try {
            Common::notifyEmployees(
                $this->resort->resort_id,
                Common::getResortHrEmployeeIds($this->resort->resort_id),
                'Geofence Zone ' . ucfirst($zone->status),
                'Geofence zone "' . $zone->name . '" was set to ' . $zone->status . '.',
                'TimeAndAttendance',
                $zone->id
            );
        } catch (\Exception $ne) {
            \Log::warning('Geofence toggle notification failed: ' . $ne->getMessage());
        }

        return response()->json(['success' => true, 'message' => 'Zone status updated.', 'zone' => $zone]);
    }

    public function Publicholidaylist(Request $request)
    {
        if(Common::checkRouteWisePermission('resort.upcomingholiday.list',config('settings.resort_permissions.view')) == false) {
            return abort(403, 'Unauthorized action.');
        }
        $ResortHoliday = ResortHoliday::where('resort_id', $this->resort->resort_id)->whereYear('PublicHolidaydate', date('Y'))->get();

        if ($request->ajax()) {
            return datatables()->of($ResortHoliday)
                ->addColumn('action', function ($row) {
                    return '
                        <div class="d-flex justify-content-start gap-1">
                            <a href="javascript:void(0)"
                                class="btn-tableIcon taa-btn-secondary edit-row-btn"
                                data-id="' . e($row->id) . '">
                                <i class="fa-solid fa-pen AddPublicHolidays" data-id="' . e($row->id) . '" data-publicholidaydate="'. e($row->PublicHolidaydate) .'" data-publicholidescription="'. e($row->description) .'"   data-publicholidayname="'. e($row->PublicHolidayName) .'" data-holidayid="'. e($row->HolidayId) .'"></i>
                            </a>
                            <a href="javascript:void(0)"
                                class="btn-tableIcon taa-btn-critical delete-row-btn"
                                data-id="' . e($row->id) . '">
                                <i class="fa-solid fa-trash"></i>
                            </a>
                        </div>
                    ';
                })
                ->editColumn('PublicHolidaydate', function ($row) {
                    return $row->PublicHolidaydate ? Carbon::parse($row->PublicHolidaydate)->format('d M Y') :'--';
                })
                    ->addColumn('day', function ($row) {
                        return $row->PublicHolidaydate ? Carbon::parse($row->PublicHolidaydate)->format('l') : '--';
                    })
                ->rawColumns(['action'])
                ->make(true);
        }

        $page_title = "Public Holiday List";
        $PublicHoliday = PublicHoliday::orderByDesc("id")->get();
        $resort_id = $this->resort->resort_id;
        return view('resorts.timeandattendance.Configration.publicholidaylist', compact('ResortHoliday', 'PublicHoliday','page_title','resort_id'));
    }
    public function ResortHoliday(Request $request)
    {
            if ($deny = $this->requireHrAccess()) return $deny;

            // Was $request->resort_id — fully client-controlled. It's used
            // both to stamp new holidays AND, further down, to scope the
            // update-by-id query, so an attacker could create holidays under
            // an arbitrary resort_id or, by passing the target resort's real
            // id, pass the where('resort_id',...) check and edit another
            // resort's holiday. Always use the caller's own resort.
            $resort_id = $this->resort->resort_id;
            $PublicHoliday = $request->PublicHoliday; // Default Super Admin Resort data
            $ResortPublicHolidayDate = $request->ResortPublicHolidayDate;  // Default Super Admin Resort data
            $holiday_date = $request->holiday_date;

            if (isset($request->PublicHoliday))
            {
                $data = PublicHoliday::find($request->PublicHoliday);
                $PublicHolidaydate = date('Y-m-d',strtotime($data->holiday_date));
                $PublicHolidayName = $data->name;
                $HolidayId = $data->id;
                $request->merge(['PublicHolidayName' => $data->name]);
            }
            else
            {
                $PublicHolidaydate = $request->PublicHolidaydate;
                $PublicHolidayName = $request->PublicHolidayName;
                $request->merge(['PublicHolidayName' => $PublicHolidayName]);
                $HolidayId = 0;

            }


            $validator = Validator::make($request->all(), [
                'PublicHolidayName' => 'required|exists:resortholidays,id',
                'PublicHolidayName' => [
                    'required',
                    'string',
                    'max:255',
                    function ($attribute, $value, $fail) use ($request, $resort_id) {
                        $query = ResortHoliday::where('PublicHolidayName', $value)
                            ->where('resort_id', $resort_id);

                        if ($request->id) {
                            $query->where('id', '!=', $request->id);
                        }

                        $existingHoliday = $query->first();

                        if ($existingHoliday) {
                            $fail("A holiday with this name already exists for this organization.");
                        }
                    }
                ]
            ], [
                'PublicHolidayName.unique' => 'A holiday with this name already exists for this organization.'
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['errors' => $validator->errors()], 422);
            }



                $holidayData = [
                    'resort_id' => $resort_id,
                    'PublicHolidayName' => $PublicHolidayName,
                    'PublicHolidaydate' => $PublicHolidaydate,
                    'HolidayId'=>$HolidayId,
                    'description'=>$request->description,
                ];

                if ($request->id) {
                    $PublicHoliday = ResortHoliday::where('id', $request->id)
                        ->where('resort_id', $resort_id)
                        ->update($holidayData);
                } else {
                    $PublicHoliday = ResortHoliday::create($holidayData);
                }
                try {
                    DB::beginTransaction();

                DB::commit();

                return response()->json([
                    'success' => true,
                    'message' => 'Holiday Added or Updated Successfully',
                    'data' => $PublicHoliday
                ]);
                } catch (\Exception $e) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'Error processing holiday',
                        'error' => $e->getMessage()
                    ], 500);
                }

    }
    public function ResortHolidaydelete(Request $request)
    {
        if ($deny = $this->requireHrAccess()) return $deny;

        try
        {
            DB::beginTransaction();
            $id = $request->id;
            // Was ResortHoliday::find($id) — no resort_id check, letting any
            // resort-admin delete another resort's holiday.
            $resortHoliday = ResortHoliday::where('id', $id)->where('resort_id', $this->resort->resort_id)->first();
            if (!$resortHoliday) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Holiday not found.'], 404);
            }
            $resortHoliday->delete();
            DB::commit();
            return response()->json(['success' => true, 'message' => 'Holiday Removed Succesfully.']);


        }
        catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Error processing holiday',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    public function ResortHolidayUpdate(Request $request)
    {
            if ($deny = $this->requireHrAccess()) return $deny;

            // Was $request->resort_id (twice) — fully client-controlled;
            // always use the caller's own resort.
            $resort_id = $this->resort->resort_id;
            $PublicHoliday = $request->PublicHoliday; // Default Super Admin Resort data
            $ResortPublicHolidayDate = $request->ResortPublicHolidayDate;  // Default Super Admin Resort data
            $holiday_date = $request->holiday_date;
            $id = $request->id;
            $validator = Validator::make($request->all(), [
                'PublicHolidayName' => [
                    'required',
                    'string',
                    'max:255',
                    // Unique validation logic
                    function ($attribute, $value, $fail) use ($request, $id, $resort_id) {
                        $query = ResortHoliday::where('PublicHolidayName', $value)
                            ->where('resort_id', $resort_id);

                        if ($id) {
                            $query->where('id', '!=', $id);
                        }

                        $existingHoliday = $query->first();

                        if ($existingHoliday) {
                            $fail("A holiday with this name already exists for this organization.");
                        }
                    }
                ]
            ], [
                'PublicHolidayName.required' => 'The holiday name field is required.',
                'PublicHolidayName.string' => 'The holiday name must be a string.',
                'PublicHolidayName.max' => 'The holiday name must not exceed 255 characters.',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'errors' => $validator->errors()
                ], 422);
            }


            try{
                DB::beginTransaction();

                // Proceed with the update logic — was ResortHoliday::find($id)
                // with zero resort ownership check, letting any resort-admin
                // edit another resort's holiday.
                $resortHoliday = ResortHoliday::where('id', $id)->where('resort_id', $resort_id)->first();
                if (!$resortHoliday)
                {
                    return response()->json(['success' => false, 'message' => 'Holiday not found.']);
                }
                $resortHoliday->PublicHolidayName = $request->PublicHolidayName;
                $resortHoliday->description = $request->description;
                $resortHoliday->save();
                DB::commit();
                return response()->json(['success' => true, 'message' => 'Holiday updated successfully.']);

            } catch (\Exception $e) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Error processing holiday',
                    'error' => $e->getMessage()
                ], 500);
            }

    }
    public function HolidayfileUpload(Request $request)
    {
        if ($deny = $this->requireHrAccess()) return $deny;

        $file= $request->file('fileUpload')->getClientOriginalName();
        $ResortLocation =  $this->resort->resort->resort_id;

        $logo =  config('settings.Resort_Holidays').'/'.$ResortLocation;



        $validator = Validator::make($request->all(), [
            'fileUpload' => 'required|mimes:csv,xls,xlsx,ods,xlsb,xlt,xltx,xltm|max:2048',
        ], [
            'fileUpload.required' => 'Import file is required.',
            'fileUpload.mimes' => 'The file must be a file of type: csv, xls, xlsx, ods, xlsb, xlt, xltx, xltm.',
            'fileUpload.max' => 'The file may not be greater than 2MB.',
        ]);

        if ($validator->fails())
        {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()]);
        }

        try{


                $file = $request->file('fileUpload')->store('imports');


                $check =  ResortHolidayImportJob::dispatch($file,$this->resort->resort_id);
                $response['success'] = true;
                $response['message'] ="Holiday  Datas Imported  successfully";


            }
            catch(\Exception $e)
            {
            \Log::emergency( "File: ".$e->getFile() );
            \Log::emergency( "Line: ".$e->getLine() );
            \Log::emergency( "Message: ".$e->getMessage() );

            $response['success'] = false;
            $response['message'] = $e->getMessage();
        }


        return response()->json($response);

    }
    //color theme
    public function saveColorThemes(Request $request)
    {
        if ($deny = $this->requireHrAccess()) return $deny;

        $resort_id = $this->resort->resort_id;

        // Validate the request data
        $request->validate([
            'themes' => 'required|array',
            'themes.*.name' => 'required|string',
            'themes.*.color' => 'required|string',
        ]);

        // Loop through themes to check for color uniqueness
        foreach ($request->themes as $theme) {
            // Check if the color already exists for the resort (excluding the current theme being updated)
            $existingTheme = ColorTheme::where('resort_id', $resort_id)
                ->where('color', $theme['color'])
                ->where('name', '!=', $theme['name'])  // Exclude current theme by name
                ->first();

            if ($existingTheme) {
                return response()->json([
                    'success' => false,
                    'message' => 'The color for "' . $theme['name'] . '" is already in use for this resort.Please select different color.'
                ], 400);
            }

            // Save or update the theme
            ColorTheme::updateOrCreate(
                [
                    'resort_id' => $resort_id,  // Matching criteria (condition to find existing record)
                    'name' => $theme['name'],   // Make sure to match by resort_id and name
                ],
                [
                    'color' => $theme['color'],  // Data to update or insert
                ]
            );
        }

        // Fetch all saved themes to display
        $savedThemes = ColorTheme::where('resort_id', $resort_id)->get();

        return response()->json([
            'success' => true,
            'message' => 'Themes saved successfully.',
            'themes' => $savedThemes
        ]);
    }
    public function delete(Request $request)
    {
        if ($deny = $this->requireHrAccess()) return $deny;

        $themeId = $request->input('theme_id');
        // dd($themeId);
        // Check if theme exists and delete it — was ColorTheme::find($themeId)
        // with no resort_id check, letting any resort-admin delete another
        // resort's color theme.
        $theme = ColorTheme::where('id', $themeId)->where('resort_id', $this->resort->resort_id)->first();

        if ($theme) {
            $theme->delete();
            return response()->json(['success' => true, 'message' => 'Theme deleted successfully.']);
        }

        return response()->json(['success' => false, 'message' => 'Theme not found.']);
    }
    public function exportAttendance(Request $request)
    {
        if ($deny = $this->requireHrAccess()) return $deny;

        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');

            // Return Excel download
        return Excel::download(new EmployeeAttendanceExport($startDate, $endDate), 'attendance.xlsx');
    }
}
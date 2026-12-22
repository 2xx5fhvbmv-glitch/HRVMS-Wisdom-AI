<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use App\Models\Employee;
use App\Models\Resort;
use App\Models\ResortAdmin;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use App\Models\EmployeeLeave;
use App\Models\EmployeeLeaveStatus;
use App\Services\Approval\ApprovalChainResolver;
use App\Models\LeaveCategory;
use App\Models\ResortDepartment;
use App\Models\ResortBenifitGrid;
use App\Models\ResortBenifitGridChild;
use App\Models\ResortTransportation;
use App\Models\EmployeeTravelQuota;
use App\Models\EmployeeTravelPass;
use App\Models\EmployeeTravelPassStatus;
use App\Models\EmployeesLeaveTransportation;
use App\Models\EmployeeResignation;
use App\Models\ResortHoliday;
use App\Models\Compliance;
use App\Models\ResortPosition;
use App\Helpers\Common;
use Carbon\Carbon;
use Validator;
use File;
use Auth;
use DB;

class LeaveController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth:api');
    }

    public function leaveAdd(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        // Validate request data
        $validator = Validator::make($request->all(), [
            'leave_category_id'         => 'required|array',
            'leave_category_id.*'       => 'required|integer',
            'from_date'                 => 'required|array',
            'from_date.*'               => 'required|date_format:Y-m-d',
            'to_date'                   => 'required|array',
            'to_date.*'                 => 'required|date_format:Y-m-d',
            'reason'                    => 'required|string',
            'task_delegation'           => ['nullable', \Illuminate\Validation\Rule::exists('employees', 'id')->where('resort_id', Auth::guard('api')->user()->resort_id)], // L-09: same-resort only
            // Extending an already-approved leave: this is just a normal
            // leave request for the additional days, tagged back to the
            // original. Ownership + Approved-status of the referenced
            // leave is checked below (Validator can't reach $emp_id yet).
            'extends_leave_id'          => 'nullable|integer|exists:employees_leaves,id',

            // Conditional validation for transportation
            'transportation'            => 'nullable|array',
            'transportation.*'          => 'nullable|integer',

            // Conditional fields for transportation
            'trans_arrival_date'        => 'required_with:transportation|array',
            'trans_arrival_date.*'      => 'required_with:transportation.*|date_format:Y-m-d',
            'trans_departure_date'      => 'required_with:transportation|array',
            'trans_departure_date.*'    => 'required_with:transportation.*|date_format:Y-m-d',

            // Additional fields for transportation and destination — was
            // required_with_all:destination,transportation, blocking
            // submission (e.g. a single Maternity Leave with a destination
            // picked but exact departure/arrival times not yet known) even
            // though nothing downstream requires these to be set. Made
            // optional per request; still validated (date/time format,
            // integer id) whenever a value is actually provided.
            'dept_date'                 => 'nullable|date_format:Y-m-d',
            'dept_time'                 => 'nullable|date_format:H:i',
            'dept_transportation'       => 'nullable|integer',
            'arrival_date'              => 'nullable|date_format:Y-m-d',
            'arrival_time'              => 'nullable|date_format:H:i',
            'arrival_transportation'    => 'nullable|integer',
            'dept_reason'               => 'nullable',
            'arrival_reason'            => 'nullable',

            // Opt-in to use accumulated Day Off credit against this leave —
            // system-generated split, not a manual category combine, so it
            // bypasses the combine_with_other/allow-list check entirely.
            'include_day_off_days'      => 'nullable|integer|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $user                                           =   Auth::guard('api')->user();
        $employee                                       =   $user->GetEmployee;
        $emp_id                                         =   $employee->id;
        $rank                                           =   $employee->rank;
        $resortId                                       =   $user->resort_id;

        if ($request->filled('extends_leave_id')) {
            $originalLeave                              =   EmployeeLeave::where('id', $request->extends_leave_id)
                                                                ->where('emp_id', $emp_id)
                                                                ->where('resort_id', $resortId)
                                                                ->first();
            if (!$originalLeave) {
                return response()->json(['success' => false, 'message' => 'The leave you are trying to extend was not found.'], 200);
            }
            if ($originalLeave->status !== 'Approved') {
                return response()->json(['success' => false, 'message' => 'You can only extend a leave that has already been approved.'], 200);
            }
        }

        try {
            // Start a database transaction
            DB::beginTransaction();

            // Validate transportation ID
            $transportationId                           =   $request->transportation;

            if (isset($transportationId)) {
                if (!ResortTransportation::where('id', $transportationId)->exists()) {
                    return response()->json([
                        'success'                       =>  false,
                        'message'                       =>  'Invalid transportation ID provided.',
                    ], 200);
                }
            }

            // Get the leave category IDs from the request
            $leaveCategoryIds                           =   $request->leave_category_id;

            // Handle the case for single-category leave applications
            if (count($leaveCategoryIds) == 1) {
                // Fetch the leave category from the database
                $categories                             =   LeaveCategory::whereIn('id', $leaveCategoryIds)->where('resort_id',$user->resort_id)->get();
                if ($categories->isEmpty()) {
                    return response()->json([
                        'success'                       =>  false,
                        'message'                       =>  'Invalid leave category selected.'
                    ], 200);
                }
            } else {
                // Fetch the leave categories for the selected IDs
                $categories                             =   LeaveCategory::whereIn('id', $leaveCategoryIds)->where('resort_id',$user->resort_id)->get();

                // Check if there are exactly 2 categories and if they can be combined
                if ($categories->count() != 2) {
                    return response()->json([
                        'success'                       => false,
                        'message'                       => 'The selected leave categories are not combined with each other.'
                    ], 200);
                }

                $firstCategory                          = $categories->first();
                $secondCategory                         = $categories->last();

                // leave_category is stored comma-separated (e.g. "58,61"),
                // so a direct == against a single id here never matched real
                // data — this combine check was always failing. Parse it
                // the same way the web form's getCombineInfo() does.
                $firstAllowed                           = array_map('intval', array_filter(array_map('trim', explode(',', $firstCategory->leave_category ?? ''))));
                $secondAllowed                          = array_map('intval', array_filter(array_map('trim', explode(',', $secondCategory->leave_category ?? ''))));

                // Validate that the categories can be combined
                if (!(
                    ($firstCategory->combine_with_other  == 1 && in_array((int) $secondCategory->id, $firstAllowed, true)) ||
                    ($secondCategory->combine_with_other == 1 && in_array((int) $firstCategory->id, $secondAllowed, true))
                )) {
                    return response()->json([
                        'success'                       => false,
                        'message'                       => 'The selected leave categories are not combined with each other.'
                    ], 200);
                }
            }

            // Was: unconditional raw Storage::exists()/makeDirectory() on
            // EVERY leave submission (even with no attachment at all), then
            // a config('filesystems.default')==='s3' branch that picked the
            // real upload path (Common::AWSEmployeeFileUpload, StorageHelper-
            // backed) — but that reads the WRONG env var. STORAGE_DRIVER
            // (what AWSEmployeeFileUpload/downloads actually key off) and
            // FILESYSTEM_DRIVER (what this branch checked) can and do
            // diverge on this server, so this always fell into the 'else'
            // local-fallback: a raw $file->move(public_path(...)) after a
            // raw Storage::makeDirectory() that isn't guaranteed to
            // succeed/be writable — exactly the "Unable to create the
            // .../leave_attachments/{emp_id} directory" crash reported here
            // (500, employee 170). AWSEmployeeFileUpload() already handles
            // the employee-folder + LeaveAttachments-subfolder bookkeeping
            // internally (firstOrCreate on filemangement_systems) - the
            // manual DB inserts that used to duplicate that here are gone.
            $filePath                                   =   null;
            if ($request->hasFile('attachments')) {
                $file = $request->file('attachments');

                $status = Common::AWSEmployeeFileUpload($resortId, $file, $employee->Emp_id, 'LeaveAttachments', true);

                if ($status['status'] == false) {
                    return response()->json([
                        'success' => false,
                        'message' => 'File upload failed: ' . ($status['msg'] ?? 'Unknown error')
                    ], 400);
                } elseif (isset($status['Chil_file_id']) && !empty($status['Chil_file_id'])) {
                    $filePath = ['Filename' => $file->getClientOriginalName(), 'Child_id' => $status['Chil_file_id']];
                }
            }

            // Process each leave category and create leave records
            //
            // combine_with_other == 1 on a category only means it's ALLOWED
            // to be paired with another category — it says nothing about
            // whether THIS submission actually is a pairing. Annual Leave
            // (and any other combinable category) submitted alone, as the
            // overwhelming majority of leave requests are, was still
            // getting flag set below purely because the category itself
            // permits combining — and a non-null flag makes the row
            // invisible in the web portal's leave-requests grid
            // (filterLeaveGridRequests()'s whereNull('el.flag')). That's
            // why a plain single-category Annual Leave extension (and the
            // original leave, if it was ever submitted the same way)
            // vanished from the web portal even though nothing was ever
            // actually combined with anything.
            $isCombinedSubmission                       =   count($leaveCategoryIds) == 2;

            // Day Off opt-in split (only for a plain single-category
            // submission — combining a manual 2-category pairing with a
            // Day Off split isn't a supported combination). Re-check the
            // balance server-side rather than trusting the client's
            // requested quantity; cap it at whatever's actually available.
            $dayOffSplitQty                             =   0;
            if (count($leaveCategoryIds) == 1 && (int) ($request->include_day_off_days ?? 0) > 0) {
                $requestedDayOffQty                     =   (int) $request->include_day_off_days;
                $primaryFromDate                        =   Carbon::parse($request->from_date[0]);
                $primaryToDate                           =   Carbon::parse($request->to_date[0]);
                $primaryWorkingDays                     =   Common::calculateLeaveWorkingDays($primaryFromDate, $primaryToDate);
                $dayOffBalance                          =   Common::getDayOffBalance($emp_id, $resortId);
                $dayOffSplitQty                          =   max(0, min($requestedDayOffQty, (int) $dayOffBalance, $primaryWorkingDays));
            }

            foreach ($request->leave_category_id as $key => $categoryId) {
                $leaveDetails                           =   LeaveCategory::where('id', $categoryId)->where('resort_id',$user->resort_id)->first();

                $currentFlag                            =   null;
                if ($isCombinedSubmission && $leaveDetails->combine_with_other == 1) {
                    $currentFlag                        =   $leaveDetails->leave_category;
                }

                $fromDate                               =   Carbon::parse($request->from_date[$key]);
                $toDate                                 =   Carbon::parse($request->to_date[$key]);


                // Validate the date range
                if ($toDate->lt($fromDate)) {
                    return response()->json([
                        'success'                       =>  false,
                        'message'                       =>  'To date must be the same or after from date for leave category ID ' . $categoryId,
                    ], 200);
                }

                // Calculate the total days for the leave, excluding Fridays
                // and active public holidays — matches the web portal
                // exactly via the shared Common::calculateLeaveWorkingDays().
                $totalDays                              =   Common::calculateLeaveWorkingDays($fromDate, $toDate);
                // Day Off opt-in: the days charged to Day Off aren't charged
                // to this category too — reduce what's persisted/checked
                // against this category's own balance.
                if ($dayOffSplitQty > 0) {
                    $totalDays                          -=  $dayOffSplitQty;
                }

                $leaveCategory                          =   DB::table('leave_categories')->where('id', $categoryId)->first();
                if (!$leaveCategory) {
                    return response()->json([
                        'status'                        =>  'error',
                        'message'                       =>  "Leave category with ID $categoryId does not exist.",
                    ]);
                }

                // Get the employee grade and leave balances
                $emp_grade                              =   Common::resolveEmpGrade($resortId, $rank, $employee->benefit_grid_level);

                // Fetch the benefit grid (allocated days) for the employee's grade and rank
                $benefit_grid                           =   DB::table('resort_benifit_grid as rbg')
                                                            ->join('resort_benefit_grid_child as rbgc', 'rbg.id', '=', 'rbgc.benefit_grid_id')
                                                            ->where('rbg.emp_grade', $emp_grade)
                                                            ->where('rbgc.rank', $rank)
                                                            ->where('rbgc.leave_cat_id', $categoryId)
                                                            ->where('rbg.resort_id', $resortId)
                                                            ->select('rbgc.allocated_days')
                                                            ->first();

                if (!$benefit_grid) {
                    return response()->json([
                        'status'                        =>  'error',
                        'message'                       =>  "No benefit grid found for this employee's rank and leave category.",
                    ]);
                }

                // Earned so far, same rule as the web apply check (Annual Leave: anniversary accrual).
                $allocatedDays                          =   Common::prorateLeaveByJoiningDate($benefit_grid->allocated_days, $employee->joining_date ?? null, $categoryId);

                // Get the total used days for the current leave category within the current year
                $currentYearStart                       =   Carbon::now()->startOfYear()->format('Y-m-d');
                $currentYearEnd                         =   Carbon::now()->endOfYear()->format('Y-m-d');

               $approvedLeaves                         =    DB::table('employees_leaves')
                                                                ->where('emp_id', $emp_id)
                                                                ->where('resort_id', $user->resort_id)
                                                                ->where('status', 'Approved')
                                                                ->where('leave_category_id', $categoryId)
                                                                ->where(function ($query) use ($currentYearStart, $currentYearEnd) {
                                                                    $query->whereBetween('from_date', [$currentYearStart, $currentYearEnd])
                                                                        ->orWhereBetween('to_date', [$currentYearStart, $currentYearEnd]);
                                                                })
                                                                ->sum('total_days');

                // Get pending leave requests for this category to prevent double booking
                $pendingLeaves                          =   DB::table('employees_leaves')
                                                                ->where('emp_id', $emp_id)
                                                                ->where('resort_id', $user->resort_id)
                                                                ->where('status', 'Pending')
                                                                ->where('leave_category_id', $categoryId)
                                                                ->where('id', '!=', $request->leave_id ?? 0) // Exclude current leave if it's an update
                                                                ->where(function ($query) use ($currentYearStart, $currentYearEnd) {
                                                                    $query->whereBetween('from_date', [$currentYearStart, $currentYearEnd])
                                                                        ->orWhereBetween('to_date', [$currentYearStart, $currentYearEnd]);
                                                                })
                                                                ->sum('total_days');

                $usedDays                               =   $approvedLeaves;
                $pendingDays                            =   $pendingLeaves;
                $availableDays                          =   $allocatedDays - $usedDays - $pendingDays;

                // Carry forward when leave is eligible and not used by employee (unused from last year)
                $apiAddCarryEnabled                     =   !empty($leaveCategory->carry_forward) && $leaveCategory->carry_forward != '0';
                if ($apiAddCarryEnabled) {
                    $apiAddLastYearStart                =   Carbon::now()->subYear()->startOfYear()->format('Y-m-d');
                    $apiAddLastYearEnd                  =   Carbon::now()->subYear()->endOfYear()->format('Y-m-d');
                    $apiAddLastYearUsed                 =   DB::table('employees_leaves')
                        ->select(DB::raw('SUM(total_days) as used_days'))
                        ->where('emp_id', $emp_id)
                        ->where('leave_category_id', $categoryId)
                        ->where('status', 'Approved')
                        ->where(function ($query) use ($apiAddLastYearStart, $apiAddLastYearEnd) {
                            $query->whereBetween('from_date', [$apiAddLastYearStart, $apiAddLastYearEnd])
                                ->orWhereBetween('to_date', [$apiAddLastYearStart, $apiAddLastYearEnd]);
                        })
                        ->value('used_days') ?? 0;
                    $apiAddUnused                       =   max($allocatedDays - $apiAddLastYearUsed, 0);
                    $apiAddCarryMax                     =   isset($leaveCategory->carry_max) && $leaveCategory->carry_max !== null && $leaveCategory->carry_max !== '' ? (int) $leaveCategory->carry_max : null;
                    $apiAddCarryForward                 =   $apiAddCarryMax !== null ? min($apiAddUnused, $apiAddCarryMax) : $apiAddUnused;
                    $availableDays                      +=  $apiAddCarryForward;
                }

                // Check if the requested leave exceeds the available days
                if ($totalDays > $availableDays) {
                    return response()->json([
                        'status'                        =>  false,
                        'message'                       =>  "You can only apply for {$availableDays} days in the {$leaveCategory->leave_type} category. You have already used or applied for " . ($usedDays + $pendingDays) . " days out of your {$allocatedDays} allocated days.",
                    ]);
                }

                // Process optional departure and arrival dates
                $departure_date                         =   $request->departure_date ? $request->departure_date : null;
                $arrival_date                           =   $request->arrival_date ? $request->arrival_date : null;
                $existingLeave                          =   EmployeeLeave::where('emp_id', $emp_id)
                                                                ->whereDate('from_date', $fromDate)
                                                                ->whereDate('to_date', $toDate)
                                                                ->first();

                if (stripos($leaveDetails->leave_type, 'birthday') !== false) {
                    // Check if a birthday leave already exists for the employee
                    $birthdayLeaveExists                =   EmployeeLeave::where('emp_id', $emp_id)
                                                                ->whereHas('leaveCategory', function ($query) {
                                                                    $query->where('leave_type', 'like', '%birthday%');
                                                                })
                                                                ->exists();
                    if ($birthdayLeaveExists) {
                        return response()->json([
                            'success'                   =>  false,
                            'message'                   =>  'Birthday leave can only be applied once.',
                        ], 200);
                    }
                }

                if ($existingLeave) {
                    if ($existingLeave->leave_category_id != $categoryId) {
                        return response()->json([
                            'success'                   =>  false,
                            'message'                   =>  'Leave already exists with a different category for this date range.',
                        ], 200);
                    }

                    return response()->json([
                        'success'                       =>  false,
                        'message'                       =>  'Leave already exists for this date range.',
                    ], 200);
                }

                $leaveExistDate                         =   EmployeeLeave::where('emp_id', $emp_id)
                                                                ->where(function ($query) use ($fromDate, $toDate) {
                                                                    $query->where(function ($q) use ($fromDate, $toDate) {
                                                                        $q->where('from_date', '<=', $toDate)
                                                                        ->where('to_date', '>=', $fromDate);
                                                                    });
                                                                })
                                                                ->exists();
                if ($leaveExistDate) {
                    return response()->json([
                        'success'                       => false,
                        'message'                       => 'Leave already exists with overlapping date range.',
                    ], 200);
                }

                // Create the leave record in the database
                $leave                                  =   EmployeeLeave::create([
                    'resort_id'                         =>  $user->resort_id,
                    'emp_id'                            =>  $emp_id,
                    'leave_category_id'                 =>  $categoryId,
                    'from_date'                         =>  $fromDate,
                    'to_date'                           =>  $toDate,
                    'flag'                              =>  $currentFlag,
                    'extends_leave_id'                  =>  $request->extends_leave_id ?? null,
                    'total_days'                        =>  $totalDays,
                    'reason'                            =>  $request->reason,
                    'task_delegation'                   =>  $request->task_delegation,
                    'destination'                       =>  $request->destination,
                    // Local uploads produce a plain path string —
                    // json_encode()ing it wrapped the path in literal quotes
                    // ("uploads\/...") which then got concatenated into the
                    // download URL and 404'd. Only the S3 array shape
                    // (Filename/Child_id) needs JSON.
                    'attachments'                       =>  $filePath ? (is_array($filePath) ? json_encode($filePath) : $filePath) : null,
                    'status'                            =>  "Pending",
                ]);
                $travelWarnings[$leave->id]             =   \App\Services\Leave\LeaveTravelGate::attach($leave, $employee, $leaveDetails); // W2: warns, never blocks

                // Check for holidays within the leave period
                $LeaveOverlapHoliday = $this->processLeaveWithHolidayCheck($user->resort_id,$emp_id,$fromDate,$toDate,'LeaveOverlapHoliday');
                $CheckEmployeeNoticePeriod = $this->processLeaveWithHolidayCheck($user->resort_id,$emp_id,$fromDate,$toDate,'CheckEmployeeNoticePeriod');

                if ($transportationId) {

                    foreach ($transportationId as $key  => $transportMode) {


                        // Ensure all fields exist for the current index
                        if (isset($request->trans_arrival_date[$key], $request->trans_departure_date[$key])) {
                            // Transportation Entry
                            $entryPass                  = EmployeesLeaveTransportation::create([
                                'leave_request_id'      => $leave->id,
                                'transportation'        => $transportMode,
                                'trans_arrival
                                _date'    => \Carbon\Carbon::createFromFormat('Y-m-d', $request->trans_arrival_date[$key]),
                                'trans_departure_date'  => \Carbon\Carbon::createFromFormat('Y-m-d', $request->trans_departure_date[$key]),
                            ]);
                        }
                    }
                }

                // L-06: shared chain builder — applicant never approves their own pass
                $passChain = Common::buildIslandPassApprovalChain($user->resort_id, $employee);
                if ($passChain['blocked'] && isset($request->arrival_date, $request->dept_date)) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => $passChain['blocked']], 200);
                }
                $passApprovalFlow = $passChain['flow'];

                if (isset($request->arrival_date, $request->dept_date)) {
                    $boardingPass                       =   EmployeeTravelPass::create([
                        'resort_id'                     =>  $user->resort_id,
                        'employee_id'                   =>  $employee->id,
                        'leave_request_id'              =>  $leave->id,
                        'arrival_mode'                  =>  $request->arrival_transportation ?? null,  // Set transportation based on arrival or departure
                        'arrival_date'                  =>  $request->arrival_date ? \Carbon\Carbon::createFromFormat('Y-m-d', $request->arrival_date) : null,
                        'arrival_time'                  =>  $request->arrival_time,
                        'arrival_reason'                =>  $request->arrival_reason,
                        'departure_date'                =>  $request->dept_date ? \Carbon\Carbon::createFromFormat('Y-m-d', $request->dept_date) : null,
                        'departure_time'                =>  $request->dept_time,
                        'departure_mode'                =>  $request->dept_transportation ?? null, // Set transportation based on arrival or departure
                        'departure_reason'              =>  $request->dept_reason,
                        'status'                        =>  'Pending',
                    ]);
                }

                if (!empty($boardingPass)) {
                    foreach ($passApprovalFlow as $approverFlw) {
                        EmployeeTravelPassStatus::create([
                            'travel_pass_id'            =>  $boardingPass->id,
                            'approver_id'               =>  $approverFlw->id,
                            'approver_rank'             =>  $approverFlw->rank,
                            'approver_role'             =>  $approverFlw->approver_role ?? null,
                            'status'                    =>  'Pending',
                        ]);
                    }

                    // Same $passApprovalFlow shape BoardingPassController::boardingPassAdd()
                    // builds for a standalone pass — that endpoint notifies SM/HR/HOD,
                    // this one never did. Shared helper so both stay in sync.
                    Common::notifyBoardingPassApprovalFlow(
                        $user->resort_id,
                        $passApprovalFlow,
                        $boardingPass,
                        $employee,
                        $user->first_name . ' ' . $user->last_name
                    );
                }
                $approvalFlow                           =   collect(); // Store the approval flow dynamically


                $findSickLeaveCategory                  =   LeaveCategory::where('leave_type', 'LIKE', '%Sick%')
                                                                ->where('resort_id',$user->resort_id)
                                                                ->first();

                // No Sick category at this resort => nothing to count (was a
                // null-property crash on every mobile submission). Same as web.
                $leaveCount                             =   $findSickLeaveCategory
                                                            ? EmployeeLeave::where('emp_id', $emp_id)
                                                                ->where('leave_category_id', $findSickLeaveCategory->id)
                                                                ->where('total_days', '1')
                                                                ->whereYear('from_date', Carbon::now()->year)
                                                                ->count()
                                                            : 0;

                // Get the clinic staff if the leave type is sick
                $getClinicStaff                         =   Common::findClinicStaff($employee->resort_id);

                if (stripos($leaveDetails->leave_type, 'sick') !== false && $totalDays >= 2) {
                    if ($getClinicStaff) {
                        $approvalFlow->push($getClinicStaff); // Clinic staff approves
                    }
                }

                if (stripos($leaveDetails->leave_type, 'Maternity') !== false && $totalDays >= 30) {
                    if ($getClinicStaff) {
                        $approvalFlow->push($getClinicStaff); // Clinic staff approves
                    }
                }

                if($leaveCount > 15) {
                    if($fromDate == $toDate) {
                        if ($getClinicStaff) {
                            $approvalFlow->push($getClinicStaff); // Clinic staff approves
                        }
                    }
                }

                // Approval chain per the documented leave-approval-flow spec
                // (same rules already implemented correctly in
                // Resorts/Leave/LeaveController.php's leaveAdd() — ported
                // here so mobile submissions follow the same rules instead
                // of the old broken version: a tautological rank check
                // that always added an extra approver regardless of rank,
                // an undefined $resortId (typo for $user->resort_id) that
                // silently made every EXCOM/HOD/HR/GM lookup below it
                // resolve nothing, and no GM step at all for Manager/HOD.
                //
                // Line Worker (6) / Supervisor (5) -> Reporting Manager only (1 approval)
                // Manager (4) -> HOD or EXCOM -> then GM (2 approvals)
                // HOD (2) -> EXCOM -> then GM (2 approvals)
                // EXCOM (1) -> GM only (1 approval)
                // GM (8) -> HR dept EXCOM, else HR dept HOD, else any EXCOM (1 approval)
                $directReportingManagerId               =   $employee->reporting_to;
                $directReportingManager                 =   $directReportingManagerId
                                                                ? Employee::select('id', 'rank', 'reporting_to')->where('resort_id', $user->resort_id)->find($directReportingManagerId)
                                                                : null;

                // Line Worker/Supervisor: only fall back to a department-wide
                // Supervisor/Manager search when reporting_to is genuinely
                // unset. Previously this also triggered whenever the direct
                // manager simply wasn't rank 4/5 — which silently replaced a
                // CORRECTLY configured direct report to an HOD/EXCOM with
                // whatever unrelated rank-4/5 employee happened to exist
                // anywhere else in the department (no supervision check on
                // that substitute at all), excluding the real HOD from the
                // approval chain entirely. A reporting_to that already points
                // at a valid employee (any rank) is a valid immediate
                // approver — the intended chain is reporting manager first,
                // whoever that is.
                if (
                    in_array($rank, ['5', '6'], true)
                    && !$directReportingManager
                ) {
                    $deptSupervisorOrManager             =   Employee::select('id', 'rank', 'reporting_to')
                                                                ->where('resort_id', $user->resort_id)
                                                                ->where('Dept_id', $employee->Dept_id)
                                                                ->where('id', '!=', $emp_id)
                                                                ->whereIn('rank', ['5', '4'])
                                                                ->orderByRaw("FIELD(rank, '5', '4')")
                                                                ->first();
                    if ($deptSupervisorOrManager) {
                        $directReportingManager          =   $deptSupervisorOrManager;
                    }
                }

                $approvalIds                             =   $approvalFlow->pluck('id')->toArray();

                if ($rank === '8') {
                    // GM leave: HR dept EXCOM, else HR dept HOD, else any EXCOM
                    $hrDeptIds                            = Common::hrDepartmentIds($user->resort_id); // Verify-3 M5: same alias rule as isHRDepartment
                    $gmApproverFound                     =   false;
                    if ($hrDeptIds) {
                        $hrExcom                          =   Employee::select('id', 'rank')
                                                                ->where('resort_id', $user->resort_id)
                                                                ->whereIn('Dept_id', $hrDeptIds)
                                                                ->where('rank', 1)
                                                                ->where('id', '!=', $emp_id)
                                                                ->first();
                        if ($hrExcom && !in_array($hrExcom->id, $approvalIds)) {
                            $approvalFlow->push($hrExcom);
                            $approvalIds[]                = $hrExcom->id;
                            $gmApproverFound              = true;
                        }
                    }
                    if (!$gmApproverFound && $hrDeptIds) {
                        $hrHod                            =   Employee::select('id', 'rank')
                                                                ->where('resort_id', $user->resort_id)
                                                                ->whereIn('Dept_id', $hrDeptIds)
                                                                ->where('rank', 2)
                                                                ->where('id', '!=', $emp_id)
                                                                ->first();
                        if ($hrHod && !in_array($hrHod->id, $approvalIds)) {
                            $approvalFlow->push($hrHod);
                            $approvalIds[]                = $hrHod->id;
                            $gmApproverFound              = true;
                        }
                    }
                    if (!$gmApproverFound) {
                        $anyExcom                         =   Employee::select('id', 'rank')
                                                                ->where('resort_id', $user->resort_id)
                                                                ->where('rank', 1)
                                                                ->where('id', '!=', $emp_id)
                                                                ->first();
                        if ($anyExcom && !in_array($anyExcom->id, $approvalIds)) {
                            $approvalFlow->push($anyExcom);
                        }
                    }
                } elseif ($rank === '1') {
                    // EXCOM leave: GM only
                    $gmApprover                          =   Employee::select('id', 'rank')
                                                                ->where('resort_id', $user->resort_id)
                                                                ->where('rank', 8)
                                                                ->where(fn ($q) => $q->whereNull('status')->orWhereIn('status', ['Active', 'Probationary'])) // W2-C round 4: never a departed approver
                                                                ->where('id', '!=', $emp_id)
                                                                ->first();
                    if ($gmApprover && !in_array($gmApprover->id, $approvalIds)) {
                        $approvalFlow->push($gmApprover);
                    }
                } elseif ($rank === '2') {
                    // HOD leave: EXCOM (reporting manager, with fallback) -> then GM
                    if ($directReportingManager && $directReportingManager->rank) {
                        $approvalFlow->push($directReportingManager);
                        $approvalIds[]                    = $directReportingManager->id;
                    } else {
                        $excomApprover                    =   Employee::select('id', 'rank')
                                                                ->where('resort_id', $user->resort_id)
                                                                ->where('rank', 1)
                                                                ->where('id', '!=', $emp_id)
                                                                ->first();
                        if ($excomApprover && !in_array($excomApprover->id, $approvalIds)) {
                            $approvalFlow->push($excomApprover);
                            $approvalIds[]                = $excomApprover->id;
                        }
                    }
                    $gmApprover                          =   Employee::select('id', 'rank')
                                                                ->where('resort_id', $user->resort_id)
                                                                ->where('rank', 8)
                                                                ->where(fn ($q) => $q->whereNull('status')->orWhereIn('status', ['Active', 'Probationary'])) // W2-C round 4: never a departed approver
                                                                ->where('id', '!=', $emp_id)
                                                                ->first();
                    if ($gmApprover && !in_array($gmApprover->id, $approvalIds)) {
                        $approvalFlow->push($gmApprover);
                    }
                } elseif ($rank === '4') {
                    // Manager leave: HOD/EXCOM (reporting manager, with fallback) -> then GM
                    if ($directReportingManager && $directReportingManager->rank) {
                        $approvalFlow->push($directReportingManager);
                        $approvalIds[]                    = $directReportingManager->id;
                    } else {
                        // HOD (rank 2), falls back to EXCOM (rank 1) for a
                        // department with no rank-2 employee.
                        $hodApprover                      =   Common::FindResortHODDepartment($user->resort_id, $employee->Dept_id);
                        if ($hodApprover && $hodApprover->id != $emp_id && !in_array($hodApprover->id, $approvalIds)) {
                            $approvalFlow->push($hodApprover);
                            $approvalIds[]                = $hodApprover->id;
                        }
                    }
                    $gmApprover                          =   Employee::select('id', 'rank')
                                                                ->where('resort_id', $user->resort_id)
                                                                ->where('rank', 8)
                                                                ->where(fn ($q) => $q->whereNull('status')->orWhereIn('status', ['Active', 'Probationary'])) // W2-C round 4: never a departed approver
                                                                ->where('id', '!=', $emp_id)
                                                                ->first();
                    if ($gmApprover && !in_array($gmApprover->id, $approvalIds)) {
                        $approvalFlow->push($gmApprover);
                    }
                } else {
                    // Line Worker (6) / Supervisor (5) / others: reporting manager only
                    if ($directReportingManager && $directReportingManager->rank) {
                        $approvalFlow->push($directReportingManager);
                    }
                }

                // Decision 1 / W1: same as the web store() — a configured
                // chain replaces the rank chain; no approver (clinic staff
                // aside) => the HR head instead of Pending forever.
                $chainSteps                             =   ApprovalChainResolver::approversFor($employee, 'leave');
                if ($chainSteps !== null) {
                    // The clinic stage (sick / maternity) still acts first; the
                    // configured steps replace only the rank-based approvers.
                    $clinicStage = $approvalFlow->filter(fn ($a) => (int) $a->rank === 12)->unique('id');
                    $approvalFlow = $clinicStage->concat(collect($chainSteps)->map(fn ($s) => (object) $s)
                        ->reject(fn ($s) => $clinicStage->contains('id', $s->id)))->values();
                }
                if ($approvalFlow->reject(fn ($a) => (int) $a->rank === 12)->isEmpty()
                    && ($hrHead = ApprovalChainResolver::hrHead($user->resort_id, $emp_id))) {
                    $approvalFlow->push($hrHead);
                }

                // Log the approvers for the leave request
                foreach ($approvalFlow->values() as $approverIndex => $approver) {
                    $EmployeeLeaveStatusData = EmployeeLeaveStatus::create([
                        'leave_request_id'              =>  $leave->id,
                        'approver_rank'                 =>  $approver->rank,
                        'approver_id'                   =>  $approver->id,
                        'status'                        =>  'Pending',
                    ]);

                    // Configured chain: only the first approver is told now;
                    // handleLeaveAction tells the next one on each approval.
                    if ($chainSteps !== null && $approverIndex > 0) {
                        continue;
                    }

                    // Send In App Notification to each approver. When this
                    // step is the department HOD (rank 2), also cc the
                    // department's EXCOM — informational only, not a new
                    // formal approval step (no extra EmployeeLeaveStatus
                    // row, chain step count unchanged), per "XCOM should
                    // mirror HOD" notification visibility requirement.
                    $sendto = [$approver->id];
                    if ((int) $approver->rank === 2) {
                        $sendto = array_unique(array_merge(
                            $sendto,
                            Common::getDepartmentApproverIds($user->resort_id, $employee->Dept_id)
                        ));
                    }

                    Common::sendMobileNotification(
                       $user->resort_id,
                       2,
                        null,
                        null,
                        'Leave Request',
                        'A request has been sent by ' . $user->first_name . ' ' . $user->last_name . '.',
                        'Leave',
                        $sendto,
                        $leave->id,
                        false,
                        'leave-pending-approval'
                    );
                }
            }

            // Day Off opt-in split: a second employees_leaves row for the
            // quantity the employee chose to charge to their accumulated
            // Day Off balance, sharing the primary row's dates. Linked via
            // `flag` the same way a manual 2-category combine links its
            // rows (see $currentFlag above), and reuses the same
            // $approvalFlow/$leave the single-category loop just built —
            // Day Off doesn't get the sick/maternity clinic-staff routing,
            // it gets whatever chain the primary leave got. Bypasses the
            // combine_with_other/allow-list check entirely: this is a
            // system-generated split from the employee's yes/no + quantity
            // answer, not a manual category pairing.
            if ($dayOffSplitQty > 0) {
                $dayOffCategory                         =   LeaveCategory::where('resort_id', $resortId)->where('leave_type', 'Day Off')->first();
                if ($dayOffCategory) {
                    $dayOffLeave                         =   EmployeeLeave::create([
                        'resort_id'                     =>  $resortId,
                        'emp_id'                         =>  $emp_id,
                        'leave_category_id'              =>  $dayOffCategory->id,
                        'from_date'                      =>  $primaryFromDate,
                        'to_date'                        =>  $primaryToDate,
                        'flag'                           =>  $leave->leave_category_id,
                        'total_days'                     =>  $dayOffSplitQty,
                        'reason'                         =>  $request->reason,
                        'status'                         =>  'Pending',
                    ]);

                    foreach ($approvalFlow->values() as $approverIndex => $approver) {
                        EmployeeLeaveStatus::create([
                            'leave_request_id'          =>  $dayOffLeave->id,
                            'approver_rank'              =>  $approver->rank,
                            'approver_id'                =>  $approver->id,
                            'status'                     =>  'Pending',
                        ]);

                        if (isset($chainSteps) && $chainSteps !== null && $approverIndex > 0) {
                            continue;
                        }

                        $sendto = [$approver->id];
                        if ((int) $approver->rank === 2) {
                            $sendto = array_unique(array_merge(
                                $sendto,
                                Common::getDepartmentApproverIds($resortId, $employee->Dept_id)
                            ));
                        }

                        Common::sendMobileNotification(
                            $resortId,
                            2,
                            null,
                            null,
                            'Leave Request',
                            'A request has been sent by ' . $user->first_name . ' ' . $user->last_name . '.',
                            'Leave',
                            $sendto,
                            $dayOffLeave->id,
                            false,
                            'leave-pending-approval'
                        );
                    }
                }
            }

            DB::commit();
            \App\Services\Leave\LeaveTravelGate::notifyHr($travelWarnings ?? []); // W2
            \App\Services\Leave\LeaveInsights::queueRiskBrief(array_keys($travelWarnings ?? [])); // Wave C: AI brief ready before the approver opens the card
            return response()->json(['success' => true, 'message' => 'Leave application submitted successfully!',
                'travel_warnings' => array_merge(...array_values($travelWarnings ?? []))], 200); // W2
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error("Error: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'An unexpected error occurred. Please try again later.',
            ], 500);
        }
    }

    public function leaveCategory()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $user                                       =   Auth::guard('api')->user();
            $employee                                   =   $user->GetEmployee;
            $emp_id                                     =   $employee->id;
            $resort_id                                  =   $user->resort_id;
            $gender                                     =   $user->gender;

            $targetRanks                                =   [
                array_search('HOD', config('settings.Position_Rank')),
                array_search('MGR', config('settings.Position_Rank')),
                array_search('GM', config('settings.Position_Rank')),
                array_search('HR', config('settings.Position_Rank'))
            ];

            if ($user->is_master_admin == 0) {

                $religion                               =   $employee->religion;
                if ($religion == "1") {
                    $religion = "muslim";
                }

                $rank                                   =   $employee->rank;
                $emp_grade                              =   Common::resolveEmpGrade($resort_id, $rank, $employee->benefit_grid_level);
                $benefit_grid                           =   Common::getBenefitGrid($emp_grade, $resort_id);

                if (!$benefit_grid) {
                    return response()->json([
                        'success'                       =>  false,
                        'message'                       =>  'Leave Category is not found.',
                        'leave_category'                =>  [],
                    ], 200);
                }

                $leave_categories                       =   ResortBenifitGridChild::select(
                                                                'resort_benefit_grid_child.*',
                                                                'lc.leave_type',
                                                                'lc.color',
                                                                'lc.leave_category',
                                                                'lc.combine_with_other',
                                                                DB::raw("(SELECT SUM(el.total_days)
                                                                                FROM employees_leaves el
                                                                                WHERE el.emp_id = {$emp_id}
                                                                                AND el.leave_category_id = lc.id
                                                                                AND el.status = 'Approved'
                                                                                AND (
                                                                                    (el.from_date BETWEEN '" . Carbon::now()->startOfYear()->startOfMonth()->format('Y-m-d') . "' AND '" . Carbon::now()->endOfYear()->endOfMonth()->format('Y-m-d') . "')
                                                                                    OR
                                                                                    (el.to_date BETWEEN '" . Carbon::now()->startOfYear()->startOfMonth()->format('Y-m-d') . "' AND '" . Carbon::now()->endOfYear()->endOfMonth()->format('Y-m-d') . "')
                                                                                )
                                                                                ) as total_leave_days")
                                                            )
                                                            ->join('leave_categories as lc', 'lc.id', '=', 'resort_benefit_grid_child.leave_cat_id')
                                                            // resort_benefit_grid_child.rank stores the employee RANK
                                                            // the grid's row was saved under (BenifitGridController's
                                                            // rankArray loop), not the grid's own emp_grade — filtering
                                                            // by $benefit_grid->emp_grade matched only by coincidence
                                                            // when a grid's emp_grade equaled its mapped rank, and
                                                            // returned zero rows (surfaced to mobile as "Leave Category
                                                            // is not found") for every other grid.
                                                            ->where('resort_benefit_grid_child.rank', $rank)
                                                            ->where('resort_benefit_grid_child.benefit_grid_id', $benefit_grid->id)
                                                            ->where('lc.resort_id', $resort_id)
                                                            // lc.eligibility is a comma-separated list of rank ids the
                                                            // web portal's leave-category config restricts this leave
                                                            // to (e.g. "8,1,2" = GM/EXCOM/HOD only). The mobile API
                                                            // never checked it, so a rank not in the list (e.g. a Line
                                                            // Worker, rank 6) still saw the category returned — this
                                                            // was true even though resort_benefit_grid_child.rank
                                                            // matched, since that table controls day allocation, not
                                                            // the category's own rank restriction.
                                                            ->whereRaw('FIND_IN_SET(?, lc.eligibility)', [$rank])
                                                            ->where(function ($query) use ($religion, $gender) {
                                                                $query->where('resort_benefit_grid_child.eligible_emp_type', $gender)
                                                                    ->orWhere('resort_benefit_grid_child.eligible_emp_type', 'all');
                                                                if ($religion == 'muslim') {
                                                                    $query->orWhere('resort_benefit_grid_child.eligible_emp_type', $religion);
                                                                }
                                                            })
                                                            ->get()
                                                            ->map(function ($item) {
                                                                $item->combine_with_other = $item->combine_with_other ?? 0;
                                                                $item->leave_category = $item->leave_category ?? 0;
                                                                $item->total_leave_days =  (int) ($item->total_leave_days ?? 0); // Default if null
                                                                return $item;
                                                            });
            } else {

                $benefit_grid                           =   ResortBenifitGrid::where('emp_grade', 1)
                                                                ->where('resort_id', $resort_id)
                                                                ->where('status', 'active') // Ensure to check for active status
                                                                ->first();

                $leave_categories                       =   ResortBenifitGridChild::select(
                                                                'resort_benefit_grid_child.*',
                                                                'lc.leave_type',
                                                                'lc.color',
                                                                'lc.leave_category',
                                                                'lc.combine_with_other',
                                                                DB::raw('SUM(el.total_days) as total_days') // Use DB::raw for aggregation
                                                            )
                                                            ->join('leave_categories as lc', 'lc.id', '=', 'resort_benefit_grid_child.leave_cat_id')
                                                            ->leftJoin('employees_leaves as el', 'el.leave_category_id', '=', 'lc.id')
                                                            ->where('resort_benefit_grid_child.rank', $benefit_grid->emp_grade)
                                                            ->where(function ($query) use ($gender) { // Pass $gender into the closure
                                                                $query->where('resort_benefit_grid_child.eligible_emp_type', $gender)
                                                                    ->orWhere('resort_benefit_grid_child.eligible_emp_type', 'all');
                                                            })
                                                            ->where('lc.resort_id', $resort_id)
                                                            ->groupBy('el.leave_category_id') // Correct the method name to groupBy
                                                            ->get()
                                                            ->map(function ($item) {
                                                                $item->combine_with_other = $item->combine_with_other ?? 0;
                                                                $item->leave_category = $item->leave_category ?? 0;
                                                                return $item;
                                                            });
            }

            //format leave type
            $leave_categories                           =   $leave_categories->map(function ($item) {
                if (preg_match('/leaves$/i', $item->leave_type)) {
                    $item->leave_type                   =   preg_replace('/leaves$/i', 'Leave', $item->leave_type);
                }
                return $item;
            });

            if ($leave_categories->isEmpty()) {
                return response()->json(['success' => false, 'message' => 'Leave Category is not found.'], 200);
            }

            $dayOffCategory                             =   LeaveCategory::where('resort_id', $resort_id)->where('leave_type', 'Day Off')->first();

            return response()->json([
                'success' => true,
                'message' => 'Leave Category Listing.',
                'leave_category' => $leave_categories,
                'day_off_balance' => Common::getDayOffBalance($emp_id, $resort_id),
                'day_off_max' => $dayOffCategory->carry_max ?? null,
            ], 200);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function taskDelegation(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $user                                       =   Auth::guard('api')->user();
            $employee                                   =   $user->GetEmployee;
            $emp_id                                     =   $employee->id;
            $resort_id                                  =   $user->resort_id;
            $gender                                     =   $user->gender;

            $hodRank                                     =   array_search('HOD', config('settings.Position_Rank'));
            $mgrRank                                     =   array_search('MGR', config('settings.Position_Rank'));
            $gmRank                                      =   array_search('GM',  config('settings.Position_Rank'));
            $hrRank                                      =   array_search('HR',  config('settings.Position_Rank'));
            $excomRank                                   =   array_search('EXCOM', config('settings.Position_Rank'));

            $applicantRank                                =   (int) $employee->rank;
            // Explicit columns only (run-5 U1): a delegate picker needs no salary/passport/religion/grid.
            $delegateCols                                 =   ['employees.id', 'employees.Emp_id', 'employees.Admin_Parent_id', 'employees.Dept_id', 'employees.Position_id',
                                                                'employees.rank', 'employees.status', 'employees.resort_id',
                                                                'resort_admins.first_name as first_name', 'resort_admins.last_name as last_name',
                                                                'resort_admins.email as admin_email', 'resort_admins.profile_picture'];

            if ($user->is_master_admin == 0) {

                if (in_array($applicantRank, [$excomRank, $gmRank], true)) {
                    // XCOM / GM: all HODs + XCOM-level users, resort-wide.
                    $delegations                        =   DB::table('employees')
                                                                ->join('resort_admins', 'employees.Admin_Parent_id', '=', 'resort_admins.id')
                                                                ->where('employees.resort_id', $resort_id)
                                                                ->whereIn('employees.rank', [$hodRank, $excomRank])
                                                                ->select($delegateCols)
                                                                ->get();
                } else {
                    // Line Worker / Supervisor / Manager / HOD (and anyone else):
                    // own department, any rank — task delegation means
                    // "who can cover my shift while I'm on leave", which is
                    // normally a peer, not necessarily a manager. Was
                    // restricted to whereIn('rank', [HOD,MGR,GM,HR]) only,
                    // so Line Workers/Supervisors in the same department
                    // (the most common delegate) never showed up at all —
                    // and neither did soft-deleted/non-Active employees get
                    // excluded.
                    $Dept_id                            =   $employee->Dept_id;
                    $delegations                        =   DB::table('employees')
                                                                ->join('resort_admins', 'employees.Admin_Parent_id', '=', 'resort_admins.id')
                                                                ->where('employees.resort_id', $resort_id)
                                                                ->where('employees.Dept_id', $Dept_id)
                                                                ->where('employees.status', 'Active')
                                                                ->whereNull('employees.deleted_at')
                                                                ->where('employees.id', '!=', $emp_id)
                                                                ->select($delegateCols)
                                                                ->get();
                }
            } else {

                // Master admin: no department of their own — show every
                // active employee in the resort. ($targetRanks was
                // referenced here but never defined, which 500'd every
                // master-admin call.)
                $delegations                            =   DB::table('employees')
                                                                ->join('resort_admins', 'employees.Admin_Parent_id', '=', 'resort_admins.id')
                                                                ->where('employees.resort_id', $resort_id)
                                                                ->where('employees.status', 'Active')
                                                                ->whereNull('employees.deleted_at')
                                                                ->select($delegateCols)->get();
            }

            // Optional server-side search so the app dropdown can filter as
            // the user types (?search=...) — matches name or email.
            $search                                     =   trim((string) $request->query('search', ''));
            if ($search !== '') {
                $needle                                 =   mb_strtolower($search);
                $delegations                            =   $delegations->filter(function ($row) use ($needle) {
                    $haystack                           =   mb_strtolower(trim(($row->first_name ?? '') . ' ' . ($row->last_name ?? '') . ' ' . ($row->admin_email ?? '')));
                    return strpos($haystack, $needle) !== false;
                })->values();
            }

            if ($delegations->isEmpty()) {
                return response()->json(['success' => false, 'message' => 'No delegations found.'], 200);
            }

            return response()->json(['success' => true, 'message' => 'Delegations Listing.', 'delegations' => $delegations], 200);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * Pre-check for combining leave types — the web form calls the
     * equivalent (Leave\LeaveController@getCombineInfo) as soon as a second
     * leave type is picked, and blocks the "Add Another" UI if it fails.
     * Mobile had no equivalent, so nothing stopped the user filling out a
     * whole second leave-type block before hitting an error.
     *
     * leave_category is stored comma-separated (e.g. "58,61" — verified
     * against live data), so this parses it the same way web's
     * getCombineInfo() does. leaveStore()'s own combine check did a direct
     * == against a single id, which can never match a comma string — fixed
     * alongside this so submit-time enforcement actually works too.
     */
    public function checkCombineLeave(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator                                       =   Validator::make($request->all(), [
            'leave_category_id'                          =>  'required|array',
            'leave_category_id.*'                        =>  'required|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        $user                                            =   Auth::guard('api')->user();
        $leaveCategoryIds                                =   array_values(array_unique($request->leave_category_id));

        if (count($leaveCategoryIds) <= 1) {
            return response()->json(['success' => true, 'message' => 'Valid selection.'], 200);
        }

        try {
            $categories                                  =   LeaveCategory::whereIn('id', $leaveCategoryIds)
                                                                ->where('resort_id', $user->resort_id)
                                                                ->get();

            $hasRelation                                 =   $categories->contains(function ($category) use ($leaveCategoryIds) {
                                                                    if ((int) $category->combine_with_other !== 1) {
                                                                        return false;
                                                                    }
                                                                    $allowed = array_filter(array_map('trim', explode(',', $category->leave_category ?? '')));
                                                                    $allowed = array_map('intval', $allowed);
                                                                    $others  = array_diff($leaveCategoryIds, [(int) $category->id]);
                                                                    return count(array_intersect($others, $allowed)) > 0;
                                                                });

            if (!$hasRelation) {
                return response()->json([
                    'success'                            =>  false,
                    'message'                            =>  'The selected leave categories are not combined with each other.',
                ], 200);
            }

            return response()->json(['success' => true, 'message' => 'Valid selection.'], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function transportations()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $user                                       =   Auth::guard('api')->user();
            $resort_id                                  =   $user->resort_id;
            $transportations                            =   ResortTransportation::where('resort_id', $resort_id)->get()->toArray();

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  'Transportations Listing.',
                'transportations'                       =>  $transportations
            ], 200);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function leaveDashboard()
    {
        $user                                           =   Auth::guard('api')->user();
        $employee                                       =   $user->GetEmployee;
        $emp_id                                         =   $employee->id;
        $resort_id                                      =   $user->resort_id;

        if ($user->is_master_admin == 0) {
            $reporting_to                               =   $employee->id;
            $underEmp_id                                =   Common::getSubordinates($reporting_to);
        }

        try {
            $leave_details_query                        =   DB::table('employees_leaves as el')
                                                            ->join('employees_leaves_status as els', 'els.leave_request_id', '=', 'el.id')
                                                            ->join('employees as e', 'e.id', '=', 'el.emp_id') // Main employee
                                                            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id') // Main employee admin details
                                                            ->leftJoin('employees as delegated_emp', 'delegated_emp.id', '=', 'el.task_delegation') // Delegated employee
                                                            ->leftJoin('resort_admins as ra_td', 'ra_td.id', '=', 'delegated_emp.Admin_Parent_id') // Task delegation admin details
                                                            ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                                                            ->join('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
                                                            ->join('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
                                                            ->join('resorts as rs', 'rs.id', '=', 'lc.resort_id')
                                                            ->where('el.emp_id', $emp_id);

            $leaveDetails                               =   $leave_details_query->select(
                                                                'el.*',
                                                                'e.Emp_id as employee_id',
                                                                'e.rank',
                                                                'els.status as leave_status',
                                                                'els.approver_rank',
                                                                'els.approver_id',
                                                                // Main employee details
                                                                'ra.first_name as employee_first_name',
                                                                'ra.last_name as employee_last_name',
                                                                'ra.profile_picture as employee_profile_picture',
                                                                'rp.position_title as position',
                                                                'rd.name as department',
                                                                // Task delegation details
                                                                'delegated_emp.Emp_id as task_delegation_emp_id',
                                                                'ra_td.first_name as task_delegation_first_name',
                                                                'ra_td.last_name as task_delegation_last_name',
                                                                'ra_td.profile_picture as task_delegation_profile_picture',
                                                                // Leave category details
                                                                'lc.leave_type as leave_type',
                                                                'lc.color',
                                                            )->get();

            $leaveData                                  =   [];
            $leaveData['leave_balances']                =   null;
            $leaveData['total_allocated_days']          =   null;
            $leaveData['total_available_days']          =   null;
            // Employee's saved default destination (set via web portal
            // Employee Details > Additional Information) — the mobile Apply
            // Leave screen should prefill its editable Destination field
            // with this instead of leaving it blank.
            $leaveData['default_destination']           =   $employee->leave_destination;

            $emp_grade                                  =   Common::resolveEmpGrade($user->resort_id, $user->GetEmployee->rank, $user->GetEmployee->benefit_grid_level);

            $benefit_grids                              =   DB::table('resort_benifit_grid as rbg')
                                                                ->join('resort_benefit_grid_child as rbgc', 'rbg.id', '=', 'rbgc.benefit_grid_id')
                                                                ->join('leave_categories as lc', 'lc.id', '=', 'rbgc.leave_cat_id')
                                                                ->where('rbg.emp_grade', $emp_grade)
                                                                ->where('rbgc.rank',$user->GetEmployee->rank)
                                                                ->where('rbg.resort_id', $resort_id)
                                                                ->where('lc.resort_id', $resort_id)
                                                                ->select(
                                                                    'lc.id as leave_category_id',
                                                                    'lc.leave_type',
                                                                    'lc.color',
                                                                    'lc.carry_forward',
                                                                    'lc.carry_max',
                                                                    'rbgc.allocated_days'
                                                                )
                                                                ->get();

                    $apiLastYearStart                   =   Carbon::now()->subYear()->startOfYear()->format('Y-m-d');
                    $apiLastYearEnd                     =   Carbon::now()->subYear()->endOfYear()->format('Y-m-d');

                    // Calculate total leaves taken for each category for the current year
                    $currentYearStart                   =   Carbon::now()->startOfYear()->format('Y-m-d');
                    $currentYearEnd                     =   Carbon::now()->endOfYear()->format('Y-m-d');
                    $leaveUsage                         =   DB::table('employees_leaves')
                                                                ->select('leave_category_id', DB::raw('SUM(total_days) as used_days'))
                                                                ->where('emp_id', $emp_id)
                                                                ->where('status', 'Approved')
                                                                ->where(function ($query) use ($currentYearStart, $currentYearEnd) {
                                                                    $query->whereBetween('from_date', [$currentYearStart, $currentYearEnd])
                                                                        ->orWhereBetween('to_date', [$currentYearStart, $currentYearEnd]);
                                                                })
                                                                ->groupBy('leave_category_id')
                                                                ->get()
                                                                ->keyBy('leave_category_id');


                    if($leaveUsage) {

                        // Combine leave balances and usage (carry forward when leave is eligible and not used by employee)
                        $leaveBalances                  =   $benefit_grids->map(function ($grid) use ($leaveUsage, $emp_id, $apiLastYearStart, $apiLastYearEnd, $employee) {
                            $usageRow                   =   $leaveUsage->get($grid->leave_category_id);
                            $usedDays                   =   $usageRow ? (int) $usageRow->used_days : 0;
                            $grid->used_days            =   $usedDays;
                            $fullAllocation             =   $grid->allocated_days; // last year's carry-forward is measured against the full grid figure
                            // Earned so far, as on the web (Annual Leave: anniversary accrual).
                            $grid->allocated_days       =   Common::prorateLeaveByJoiningDate($grid->allocated_days, $employee->joining_date ?? null, $grid->leave_category_id);
                            $available                 =   $grid->allocated_days - $usedDays;
                            $apiCarryEnabled            =   !empty($grid->carry_forward) && $grid->carry_forward != '0';
                            if ($apiCarryEnabled) {
                                $lastYearUsed           =   DB::table('employees_leaves')
                                                                    ->select(DB::raw('SUM(total_days) as used_days'))
                                                                    ->where('emp_id', $emp_id)
                                                                    ->where('leave_category_id', $grid->leave_category_id)
                                                                    ->where('status', 'Approved')
                                                                    ->where(function ($query) use ($apiLastYearStart, $apiLastYearEnd) {
                                                                        $query->whereBetween('from_date', [$apiLastYearStart, $apiLastYearEnd])
                                                                            ->orWhereBetween('to_date', [$apiLastYearStart, $apiLastYearEnd]);
                                                                    })
                                                                    ->value('used_days') ?? 0;
                                $unused                 =   max($fullAllocation - $lastYearUsed, 0);
                                $carryMax               =   isset($grid->carry_max) && $grid->carry_max !== null && $grid->carry_max !== '' ? (int) $grid->carry_max : null;
                                $carryForward           =   $carryMax !== null ? min($unused, $carryMax) : $unused;
                                $available              +=  $carryForward;
                            }
                            $grid->available_days       =   max(0, $available);
                            return $grid;
                        });


                        $leaveData['leave_balances']    =   $leaveBalances;
                        $total_leaves_allocated         =   0;
                        $total_taken_laves              =   0;
                        foreach($leaveBalances as $leaves) {
                            $total_leaves_allocated     =   $total_leaves_allocated +  $leaves->allocated_days;
                            $total_taken_laves          =   $total_taken_laves +  $leaves->available_days;
                        }
                        $leaveData['total_allocated_days']  =   $total_leaves_allocated;
                        $leaveData['total_available_days']  =   $total_taken_laves;
                    }

            $loggedInEmployee                           =   $employee;

            if (!$loggedInEmployee) {
                return response()->json(['success' => false, 'message' => 'Access Denied.'], 200);
            }

            $rank                                       =   config('settings.Position_Rank');
            $current_rank                               =   $employee->rank ?? null;
            $available_rank                             =   $rank[$current_rank] ?? '';
            $isHOD                                      =   ($available_rank === "HOD");
            $isHR                                       =   ($available_rank === "HR");

            $islandPassQuery                            =   DB::table('employee_travel_passes as etp')
                                                                ->join('employees as e', 'e.id', '=', 'etp.employee_id') // Main employee
                                                                ->join('employee_travel_pass_status as etps', 'etps.travel_pass_id', '=', 'etp.id')
                                                                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id') // Main employee admin details
                                                                ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                                                                ->join('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
                                                                ->select(
                                                                    'etp.*',
                                                                    'e.Admin_Parent_id as Admin_Parent_id',
                                                                    'ra.first_name',
                                                                    'ra.last_name',
                                                                    'ra.profile_picture',
                                                                    'rp.position_title as position',
                                                                    'etps.approver_rank',
                                                                    'etps.approver_id',
                                                                    'etps.approved_at',
                                                                )
                                                                ->where('etp.resort_id', $resort_id) // Order by ID descending
                                                                ->orderBy('etp.id', 'desc') // Order by ID descending
                                                                ->first();

            if ($islandPassQuery) {
                $approveData                            =   DB::table('employee_travel_pass_status as etps')
                                                                ->where('etps.travel_pass_id', $islandPassQuery->id)
                                                                ->select('etps.approver_rank', 'etps.approver_id')
                                                                ->get();

                // Map the approver_rank to rank type using the config
                $rankConfig                             =   config('settings.Position_Rank');
                $approveData                            =   $approveData->map(function ($item) use ($rankConfig) {
                    $item->rank_type                    =   $rankConfig[$item->approver_rank] ?? 'Unknown';
                    return $item;
                });

                // Attach approve_data to the main island pass object
                $islandPassQuery->approve_data          =   $approveData;
            }

            $leaveData['island_pass']                   =   $islandPassQuery;
            $myLeaveRequest                             =   null;

            // if ($employee->rank == 6 || $employee->rank == 5 || $employee->rank == 4) {
                // Retrieve only the upcoming leave request with role-specific logic
                $leave_requests_query                   =   DB::table('employees_leaves as el')
                                                                ->join('employees as e', 'e.id', '=', 'el.emp_id')
                                                                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id') // Main employee admin details
                                                                ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                                                                ->join('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
                                                                // ->where('el.status', 'Pending')
                                                                ->whereDate('el.from_date', '>=', Carbon::now()->format('Y-m-d')) // Only future leaves
                                                                ->where('el.flag', null);

                $leave_requests_query->where('el.emp_id', $emp_id);
                $leave_requests_query->where('el.resort_id', $resort_id);

                $myLeaveRequest                         =    $leave_requests_query
                                                                ->select(
                                                                    'el.id',
                                                                    'el.emp_id',
                                                                    'el.from_date',
                                                                    'el.to_date',
                                                                    'el.status',
                                                                    'el.reason',
                                                                    'el.created_at',
                                                                    'lc.leave_type as leave_category',
                                                                    'ra.first_name',
                                                                    'ra.last_name',
                                                                    'ra.profile_picture',
                                                                    'rp.position_title as position',
                                                                )
                                                                ->orderBy('el.created_at', 'DESC')
                                                                ->first();
            // }

            // Get the  leave request
            $leaveRequest                               =   DB::table('employees_leaves as el')
                                                                ->join('employees as e', 'e.id', '=', 'el.emp_id')
                                                                ->join('employees_leaves_status as els', 'els.leave_request_id', '=', 'el.id')
                                                                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id') // Main employee admin details
                                                                ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                                                                ->join('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
                                                                ->where('el.status', 'Pending')
                                                                ->where('el.flag', null)
                                                                ->where('els.status', 'Pending')
                                                                ->where('els.approver_id', $emp_id)
                                                                ->select(
                                                                    'el.id',
                                                                    'el.emp_id',
                                                                    'el.from_date',
                                                                    'el.to_date',
                                                                    'el.status',
                                                                    'el.reason',
                                                                    'el.created_at',
                                                                    'lc.leave_type as leave_category',
                                                                    'ra.first_name',
                                                                    'ra.last_name',
                                                                    'ra.profile_picture',
                                                                    'rp.position_title as position',
                                                                )
                                                            ->orderBy('el.created_at', 'DESC')
                                                            ->first();

            if($leaveRequest) {

                $leaveRequest->approve_data             =   EmployeeLeaveStatus::where('leave_request_id', $leaveRequest->id)
                                                                ->get()->map(function ($empAppr) {
                                                                    $role = ucfirst(strtolower($empAppr->approver_rank ?? ''));
                                                                    $rank = config('settings.Position_Rank');
                                                                    $role = $rank[$role] ?? '';

                                                                    return [
                                                                        'approver_rank'     => $empAppr->approver_rank,
                                                                        'approver_id'       => $empAppr->approver_id,
                                                                        'status'            => $empAppr->status,
                                                                        'rank_type'         => $role,
                                                                    ];
                                                                })->values();

                foreach (Common::buildLeaveApprovalFlow($leaveRequest->id, $emp_id) as $key => $value) {
                    $leaveRequest->{$key} = $value;
                }
            }

            if ($myLeaveRequest) {

                $approveData                            =   DB::table('employees_leaves_status as els')
                                                                ->where('els.leave_request_id', $myLeaveRequest->id)
                                                                ->select('els.approver_rank', 'els.approver_id', 'els.status')
                                                                ->get();

                // Map the approver_rank to rank type using the config
                $rankConfig                             =   config('settings.Position_Rank');
                $approveData                            =   $approveData->map(function ($item) use ($rankConfig) {
                    $item->rank_type                    =   $rankConfig[$item->approver_rank] ?? 'Unknown';
                    return $item;
                });

                // Attach leave approve_data to the
                $myLeaveRequest->approve_data           =   $approveData;
                $myLeaveRequest->from_date              =   Carbon::parse($myLeaveRequest->from_date)->format('Y-m-d');
                $myLeaveRequest->to_date                =   Carbon::parse($myLeaveRequest->to_date)->format('Y-m-d');

                foreach (Common::buildLeaveApprovalFlow($myLeaveRequest->id, $emp_id) as $key => $value) {
                    $myLeaveRequest->{$key} = $value;
                }
            }

            //Leave Request data end here
            $leaveHistory                               =   DB::table('employees_leaves')
                                                                ->join('leave_categories', 'employees_leaves.leave_category_id', '=', 'leave_categories.id')
                                                                ->join('employees_leaves_status as els', 'els.leave_request_id', '=', 'employees_leaves.id')
                                                                ->select(
                                                                    'employees_leaves.id',
                                                                    'employees_leaves.emp_id',
                                                                    'leave_categories.leave_type as leave_category',
                                                                    'employees_leaves.reason',
                                                                    'employees_leaves.from_date',
                                                                    'employees_leaves.to_date',
                                                                    'employees_leaves.total_days',
                                                                    'employees_leaves.attachments',
                                                                    'employees_leaves.status',
                                                                    'employees_leaves.created_at',
                                                                )
                                                                ->whereDate('employees_leaves.from_date', '<', Carbon::now()->format('Y-m-d')) // Past dates only
                                                                ->whereDate('employees_leaves.to_date', '<=', Carbon::now()->format('Y-m-d')) // Past dates only
                                                                ->where('employees_leaves.emp_id', $emp_id) // Filter by the given employee ID
                                                                ->where('employees_leaves.resort_id', $resort_id) // Filter by the given resort ID
                                                                ->whereIn('employees_leaves.status', ['Approved', 'Rejected']) // Filter by the Status
                                                                ->orderBy('employees_leaves.from_date', 'desc') // Optional: Order by most recent past leave first
                                                                ->take(2)
                                                                // $emp_id wasn't captured into this closure — every call
                                                                // below silently passed null as the viewer id instead of
                                                                // the real employee, a warning locally but possibly fatal
                                                                // on a server that escalates warnings to exceptions
                                                                // (confirmed happens on this app's prod once already).
                                                                ->get()->map(function ($item) use ($emp_id) {
                                                                    $item->approve_data         =   EmployeeLeaveStatus::where('leave_request_id', $item->id)->get()->map(function ($empAppr) {
                                                                        $role                   =   ucfirst(strtolower($empAppr->approver_rank ?? ''));
                                                                        $rank                   =   config('settings.Position_Rank');
                                                                        $role                   =   $rank[$role] ?? '';

                                                                        return [
                                                                            'approver_rank'     => $empAppr->approver_rank,
                                                                            'approver_id'       => $empAppr->approver_id,
                                                                            'status'            => $empAppr->status,
                                                                            'rank_type'         => $role,
                                                                        ];
                                                                    })->values();

                                                                foreach (Common::buildLeaveApprovalFlow($item->id, $emp_id) as $key => $value) {
                                                                    $item->{$key} = $value;
                                                                }

                                                                return $item;
                                                            });

                $leaveData['my_leave_request']          =   (object)[];
                $leaveData['leave_request']             =   $leaveRequest;
            if ($myLeaveRequest) {
                $leaveData['my_leave_request']          =   $myLeaveRequest;
            }

            $leaveData['leave_history']                 =   $leaveHistory;

            // Travel category stats (Seaplane/Domestic/International boxes on
            // the mobile "My Leave" screen) — these were hardcoded client-side
            // before; now sourced from real per-employee quotas + this year's
            // approved travel-pass usage, same "Approved" + current-year-window
            // recipe used above for leave-balance usage.
            $travelQuotas                               =   EmployeeTravelQuota::where('employee_id', $emp_id)->get()->keyBy('transportation');
            $travelYearStart                            =   Carbon::now()->startOfYear()->format('Y-m-d');
            $travelYearEnd                               =   Carbon::now()->endOfYear()->format('Y-m-d');
            $travelUsage                                =   DB::table('employee_travel_passes')
                                                                ->select('transportation', DB::raw('COUNT(*) as used_count'))
                                                                ->where('employee_id', $emp_id)
                                                                ->where('status', 'Approved')
                                                                ->where(function ($q) use ($travelYearStart, $travelYearEnd) {
                                                                    $q->whereBetween('arrival_date', [$travelYearStart, $travelYearEnd])
                                                                      ->orWhereBetween('departure_date', [$travelYearStart, $travelYearEnd]);
                                                                })
                                                                ->groupBy('transportation')
                                                                ->get()
                                                                ->keyBy('transportation');
            $travelCategories                           =   ResortTransportation::where('resort_id', $resort_id)->get()->map(function ($option) use ($travelQuotas, $travelUsage) {
                $quota                                   =   $travelQuotas->get($option->id);
                $usage                                   =   $travelUsage->get($option->id);
                return [
                    'category' => $option->transportation_option,
                    'used'     => $usage->used_count ?? 0,
                    'total'    => $quota->total_allowed ?? 0,
                ];
            })->values();
            $leaveData['travel_categories']             =   $travelCategories;

            $response['status']                         =   true;
            $response['message']                        =   'Leave Details';
            $response['leave_detail']                   =   $leaveData;
            return response()->json($response);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function viewLeaveRequest($leave_id)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $user                                       =   Auth::guard('api')->user();
            $resortId                                   =   $user->resort_id;
            $decodedId                                  =   base64_decode($leave_id);

            if (!$leave_id || !base64_decode($leave_id, true)) {
                return response()->json(['success' => false, 'message' => 'Invalid or missing leave ID.'], 200);
            }

            if (!$resortId) {
                return response()->json(['success' => false, 'message' => 'Invalid organization ID.'], 200);
            }

            if ($resortId) {
                // Fetch the leave details for the specific leave ID
                $leave_details_query                    =   DB::table('employees_leaves as el')
                                                                ->join('employees_leaves_status as els', 'els.leave_request_id', '=', 'el.id')
                                                                ->join('employees as e', 'e.id', '=', 'el.emp_id') // Main employee
                                                                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id') // Main employee admin details
                                                                ->leftJoin('employees as delegated_emp', 'delegated_emp.id', '=', 'el.task_delegation') // Delegated employee
                                                                ->leftJoin('resort_admins as ra_td', 'ra_td.id', '=', 'delegated_emp.Admin_Parent_id') // Task delegation admin details
                                                                ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                                                                ->join('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
                                                                ->join('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
                                                                ->leftJoin('employee_travel_passes as etp', 'etp.leave_request_id', '=', 'el.id') // Join for travel passes
                                                                ->leftJoin('resort_transportations as rt', 'rt.id', '=', 'etp.transportation') // Join for transportation options
                                                                ->where('el.id', $decodedId)
                                                                ->where('el.resort_id', $resortId);

                $leaveDetail                            =   $leave_details_query->select(
                                                                'el.*',
                                                                'e.Emp_id as employee_id',
                                                                'ra.id as admin_parent_id',
                                                                'e.rank',
                                                                'e.benefit_grid_level',
                                                                'els.status as leave_status',
                                                                'els.approver_rank',
                                                                'els.approver_id',
                                                                // Main employee details
                                                                'ra.first_name as employee_first_name',
                                                                'ra.last_name as employee_last_name',
                                                                'ra.profile_picture as employee_profile_picture',
                                                                'rp.position_title as position',
                                                                'rd.name as department',
                                                                // Task delegation details
                                                                'delegated_emp.Emp_id as task_delegation_emp_id',
                                                                'ra_td.first_name as task_delegation_first_name',
                                                                'ra_td.last_name as task_delegation_last_name',
                                                                'ra_td.profile_picture as task_delegation_profile_picture',
                                                                // Leave category details
                                                                'lc.leave_type as leave_type',
                                                                'lc.color',
                                                                // Transportation details
                                                                DB::raw('JSON_ARRAYAGG(JSON_OBJECT(
                                                                    "transportation_name", rt.transportation_option,
                                                                    "transportation_id", rt.id,
                                                                    "id", etp.id,
                                                                    "arrival_date", etp.arrival_date,
                                                                    "arrival_time", etp.arrival_time,
                                                                    "departure_date", etp.departure_date,
                                                                    "departure_time", etp.departure_time
                                                                )) as transportation_details'))->groupBy('el.id')->first();

                if ($leaveDetail) {
                    // L-01: applicant, approval chain, HR/GM or scoped HOD only —
                    // same gate as viewLeaveHistory(). Runs before the sick-note
                    // attachment URL is resolved below.
                    if (!Common::canViewLeave($leaveDetail, $user->GetEmployee)) {
                        return response()->json(['success' => false, 'message' => 'You are not authorized to view this leave.'], 403);
                    }

                    // Fetch total leave allocation for the employee
                    $emp_grade                          =   Common::resolveEmpGrade($resortId, $leaveDetail->rank, $leaveDetail->benefit_grid_level);
                    $benefit_grid                       =   DB::table('resort_benifit_grid as rbg')
                                                                    ->join('resort_benefit_grid_child as rbgc', 'rbg.id', '=', 'rbgc.benefit_grid_id')
                                                                    ->where('rbg.emp_grade', $emp_grade)
                                                                    ->where('rbg.resort_id', $resortId)
                                                                    ->get();

                    // Calculate total leaves taken by the employee for the current year
                    $currentYearStart                   =   Carbon::now()->startOfYear()->format('Y-m-d');
                    $currentYearEnd                     =   Carbon::now()->endOfYear()->format('Y-m-d');

                    $leavesTaken                        =   DB::table('employees_leaves')
                                                                ->where('emp_id', $leaveDetail->emp_id)
                                                                ->where('status', 'Approved')
                                                                ->where(function ($query) use ($currentYearStart, $currentYearEnd) {
                                                                    $query->whereBetween('from_date', [$currentYearStart, $currentYearEnd])
                                                                        ->orWhereBetween('to_date', [$currentYearStart, $currentYearEnd]);
                                                                })
                                                                ->sum('total_days');

                    // Total allocation (sum of all allocated days across leave categories)
                    $totalAllocation                   =    $benefit_grid->sum('allocated_days');

                    // Attach leave balance information
                    $leaveDetail->total_leave_allocation    =   $totalAllocation;
                    $leaveDetail->leaves_taken              =   $leavesTaken;

                    // Update profile picture dynamically — getResortUserPicture()
                    // needs resort_admins.id, not the employee display code.
                    $leaveDetail->employee_profile_picture  =   Common::getResortUserPicture($leaveDetail->admin_parent_id);
                    $leaveDetail->transportation_details    =   json_decode($leaveDetail->transportation_details, true);

                    $baseUrl = url('/');
                    $leaveDetail->attachments               =   Common::resolveLeaveAttachmentUrl($leaveDetail->attachments);

                    // Give the approver context in one call instead of
                    // requiring a second lookup for the leave this one
                    // extends.
                    $leaveDetail->original_leave             =   $leaveDetail->extends_leave_id
                                                                    ? DB::table('employees_leaves')
                                                                        ->where('id', $leaveDetail->extends_leave_id)
                                                                        ->where('resort_id', $resortId)
                                                                        ->select('id', 'from_date', 'to_date', 'total_days', 'status')
                                                                        ->first()
                                                                    : null;
                }

                if (!$leaveDetail) {
                    return response()->json(['success' => false, 'message' => 'Leave details not found.'], 200);
                }

                $leaveDetail->travel_warnings           =   \App\Services\Leave\LeaveTravelGate::stored($leaveDetail); // W2
                $response['status']                     =   true;
                $response['message']                    =   'Leave Details';
                $response['leave_request']              =   $leaveDetail;

                return response()->json($response);
            }
        } catch (QueryException $qe) {
            \Log::emergency("File: " . $qe->getFile());
            \Log::emergency("Line: " . $qe->getLine());
            \Log::error("Database Query Error: " . $qe->getMessage());
            return response()->json(['success' => false, 'message' => 'A database error occurred. Please contact support.'], 500);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error("Error: " . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'An unexpected error occurred. Please try again later.'], 500);
        }
    }

    public function leaveRequestList(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {

            $user                                       =   Auth::guard('api')->user();
            $employee                                   =   $user->GetEmployee;
            $resortId                                   =   $user->resort_id;

            if ($user->is_master_admin == 0) {
                $reporting_to                           =   $employee->id;
                $underEmp_id                            =   Common::getSubordinates($reporting_to);
            }

            if (!$resortId) {
                return response()->json(['success' => false, 'message' => 'Invalid organization ID.'], 200);
            }

            $resort_departments                         =   ResortDepartment::where('resort_id', $resortId)->where('status', 'active')->get();

            if (!$employee) {
                return response()->json(['success' => false, 'message' => 'Access Denied.'], 200);
            }

            $rank                                       =   config('settings.Position_Rank');
            $current_rank                               =   $employee->rank ?? null;
            $available_rank                             =   $rank[$current_rank] ?? '';
            $isHOD                                      =   ($available_rank === "HOD");
            $isHR                                       =   ($available_rank === "HR");

            // Get month and year from the request
            if ($request->has('year') && $request->has('month')) {
                // Use the provided year and month
                $year                                   =   $request->year;
                $month                                  =   $request->month;
            } else {
                // Default to the current year and month
                $year                                   =   Carbon::now()->year;
                $month                                  =   Carbon::now()->month;
            }

            // Calculate the start and end dates for the specified or default month
            $startDate                                  =   Carbon::create($year, $month, 1)->startOfMonth()->format('Y-m-d');
            $endDate                                    =   Carbon::create($year, $month, 1)->endOfMonth()->format('Y-m-d');

            $leave_requests_query                       =   DB::table('employees_leaves as el')
                                                            ->join('employees_leaves_status as els', 'els.leave_request_id', '=', 'el.id')
                                                            ->join('employees as e', 'e.id', '=', 'el.emp_id')
                                                            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                                                            ->join('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id');

            // if ($employee->rank == 6 || $employee->rank == 5 || $employee->rank == 4) {
                $leave_requests_query->where('el.emp_id', $employee->id);
            // }

            $leave_requests_query->where('el.resort_id', $resortId) // Filter by resort Id
                ->whereBetween('el.from_date', [$startDate, $endDate]); // Filter by date range

            $leaveRequests                              =   $leave_requests_query->select(
                                                                'el.*',
                                                                'e.Emp_id as employee_id',
                                                                'e.rank',
                                                                'el.status as leave_status',
                                                                'ra.first_name as first_name',
                                                                'ra.last_name as last_name',
                                                                'ra.profile_picture',
                                                                'lc.leave_type as leave_type',
                                                                'lc.color',
                                                                'els.status as leave_status',
                                                                'els.approver_rank',
                                                                'els.approver_id',
                                                                'els.comments',
                                                            )->get();


            // Group data by 'id'
            $leaveRequests                              =   $leaveRequests->groupBy('id')->map(function ($group) use ($employee) {
                // Use the first record as the base
                $base                                   =   $group->first();

                // Collect approver details for the grouped records
                $approveData                            =   $group->map(function ($item) {

                    $role                               =   ucfirst(strtolower($item->approver_rank ?? ''));
                    $rank                               =   config('settings.Position_Rank');
                    $role                               =   $rank[$role] ?? '';

                    return [
                        'approver_rank'                 =>  $item->approver_rank,
                        'approver_id'                   =>  $item->approver_id,
                        'status'                        =>  $item->leave_status,
                        'rank_type'                     =>  $role,
                        // Was saved on employees_leaves_status but never
                        // returned anywhere — the mobile "my leaves" screen
                        // had no way to show why a leave was rejected.
                        'comments'                      =>  $item->comments,
                    ];
                })->unique()->values();

                // Add approve_data to the base record
                $base->approve_data                     =   $approveData;

                foreach (Common::buildLeaveApprovalFlow($base->id, $employee->id) as $key => $value) {
                    $base->{$key} = $value;
                }

                return $base;
            })->values();

            if ($leaveRequests->isEmpty()) {
                $response['status']                     =   false;
                $response['message']                    =   'No leave requests found';
                $response['leave_request_list']         =   [];
            } else {
                $response['status']                     =   true;
                $response['message']                    =   'Leave Details';
                $response['leave_request_list']         =   $leaveRequests;
            }

            return response()->json($response);
        } catch (QueryException $qe) {
            \Log::emergency("File: " . $qe->getFile());
            \Log::emergency("Line: " . $qe->getLine());
            \Log::error("Database Query Error: " . $qe->getMessage());
            return response()->json(['success' => false, 'message' => 'A database error occurred. Please contact support.'], 500);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error("Error: " . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'An unexpected error occurred. Please try again later.'], 500);
        }
    }

    public function leaveHistoryList(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $user           = Auth::guard('api')->user();
            $resortId       = $user->resort_id;
            $employee       = $user->GetEmployee;
            $leaveCatId     = $request->leave_cat_id;

            if (!$resortId) {
                return response()->json(['success' => false, 'message' => 'Invalid organization ID.'], 200);
            }

            if ($request->filter        === 'weekly' || !$request->has('filter')) {
                // Default to weekly if filter is 'weekly' or no filter is provided
                $startDate      =   Carbon::now()->startOfWeek(Carbon::SUNDAY)->format('Y-m-d');
                $endDate        =   Carbon::now()->endOfWeek(Carbon::SATURDAY)->format('Y-m-d');
            } elseif ($request->filter  === 'monthly') {
                // For monthly filter
                $startDate      =   Carbon::now()->startOfMonth()->format('Y-m-d');
                $endDate        =   Carbon::now()->endOfMonth()->format('Y-m-d');
            } elseif ($request->filter  === 'yearly') {
                // For yearly filter
                $startDate      =   Carbon::now()->startOfYear()->format('Y-m-d');
                $endDate        =   Carbon::now()->endOfYear()->format('Y-m-d');
            }

            if ($request->has('year') && $request->has('month')) {
                // Use the provided year and month
                $year           =   $request->year;
                $month          =   $request->month;

                // Calculate the start and end dates for the specified or default month
                $startDate      =   Carbon::create($year, $month, 1)->startOfMonth()->format('Y-m-d');
                $endDate        =   Carbon::create($year, $month, 1)->endOfMonth()->format('Y-m-d');
            }

            if ($resortId) {
                $empId                  =   $employee->id;

                // Build the initial query to fetch leave details
                $combineLeaveDetails    =   DB::table('employees_leaves as el')
                                                // ->join('employees_leaves_status as els', 'els.leave_request_id', '=', 'el.id')
                                                ->join('employees_leaves_status as els', function ($join) {
                                                    $join->on('els.leave_request_id', '=', 'el.id')
                                                        ->whereRaw('els.id = (SELECT MAX(id) FROM employees_leaves_status WHERE leave_request_id = el.id)');
                                                })
                                                ->join('employees as e', 'e.id', '=', 'el.emp_id') // Main employee
                                                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id') // Main employee admin details
                                                ->leftJoin('employees as delegated_emp', 'delegated_emp.id', '=', 'el.task_delegation') // Delegated employee
                                                ->leftJoin('resort_admins as ra_td', 'ra_td.id', '=', 'delegated_emp.Admin_Parent_id') // Task delegation admin details
                                                ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                                                ->join('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
                                                ->join('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
                                                ->where('el.resort_id', $resortId)
                                                ->whereBetween('el.from_date', [$startDate, $endDate]) // Filter by date range
                                                // ->where('el.status', 'Approved')
                                                // ->where('els.status', 'Approved')
                                                ->where('el.emp_id', $empId)
                                                ->where(function ($query) {
                                                    $query->whereNull('el.flag') // Include rows where flag is NULL
                                                        ->orWhereExists(function ($subQuery) {
                                                            $subQuery->select(DB::raw(1))
                                                                ->from('employees_leaves as el2')
                                                                ->whereColumn('el2.leave_category_id', '=', 'el.flag') // Match flag with leave_category_id
                                                                ->whereColumn('el2.emp_id', '=', 'el.emp_id') // Ensure same employee
                                                                ->whereColumn('el2.resort_id', '=', 'el.resort_id'); // Ensure same resort
                                                        });
                                                })
                                                ->distinct();

                // Add leave_category_id condition only if it is provided
                if ($request->filled('leave_cat_id')) {
                    $combineLeaveDetails->where('el.leave_category_id', $leaveCatId);
                }

                // Select the necessary fields
                $combineLeaveDetails    =   $combineLeaveDetails->select(
                                                'el.*',
                                                'e.Emp_id as employee_id',
                                                'ra.id as admin_parent_id',
                                                'e.rank',
                                                'els.status as leave_status',
                                                'els.approver_rank',
                                                'els.approver_id',
                                                // Main employee details
                                                'ra.first_name as employee_first_name',
                                                'ra.last_name as employee_last_name',
                                                'ra.profile_picture as employee_profile_picture',
                                                'rp.position_title as position',
                                                'rd.name as department',
                                                // Task delegation details
                                                'delegated_emp.Emp_id as task_delegation_emp_id',
                                                'ra_td.first_name as task_delegation_first_name',
                                                'ra_td.last_name as task_delegation_last_name',
                                                'ra_td.profile_picture as task_delegation_profile_picture',
                                                // Leave category details
                                                'lc.leave_type as leave_type',
                                                'lc.color'
                                            )->get();

                $combinedData       = $combineLeaveDetails->map(function ($leave) use ($combineLeaveDetails) {
                    // Initialize leave_data if not already set
                    if (!isset($leave->leave_data)) {
                        $leave->leave_data = [];
                    }

                    // If the leave has a flag, find the matching leave and add it to the leave_data array
                    if ($leave->flag) {
                        $parentLeave    = $combineLeaveDetails->firstWhere('leave_category_id', $leave->flag);

                        // If a matching parent leave exists, add the current leave to its leave_data
                        if ($parentLeave) {
                            $parentLeave->leave_data[] = $leave;
                        }
                    }

                    $leave->approve_data         =   EmployeeLeaveStatus::where('leave_request_id', $leave->id)->get()->map(function ($empAppr) {
                                                                        $role                   =   ucfirst(strtolower($empAppr->approver_rank ?? ''));
                                                                        $rank                   =   config('settings.Position_Rank');
                                                                        $role                   =   $rank[$role] ?? '';

                                                                        return [
                                                                            'approver_rank'     => $empAppr->approver_rank,
                                                                            'approver_id'       => $empAppr->approver_id,
                                                                            'status'            => $empAppr->status,
                                                                            'rank_type'         => $role,
                                                                            // Was saved but never returned — no way for
                                                                            // the employee to see why a leave was rejected.
                                                                            'comments'          => $empAppr->comments,
                                                                        ];
                                                                    })->values();

                    return $leave;
                });

                // Collect all `leave_id`s that are part of `leave_data`
                $leaveIdsInData     = $combinedData->flatMap(function ($leave) {
                    return collect($leave->leave_data)->pluck('id');
                })->unique();

                // Filter out the items whose `leave_id` exists in `leaveIdsInData`
                $filteredData       = $combinedData->reject(function ($leave) use ($leaveIdsInData) {
                    return $leaveIdsInData->contains($leave->id);
                });

                // Re-index the collection
                $finalData = $filteredData->values();
                $baseUrl = url('/');

                if ($finalData) {
                    foreach ($finalData as $leaveDetail) {

                        if ($leaveDetail->leave_data) {
                            foreach ($leaveDetail->leave_data as $leaveData) {
                                $leaveData->employee_profile_picture    = Common::getResortUserPicture($leaveData->admin_parent_id);
                                $leaveData->attachments                 = Common::resolveLeaveAttachmentUrl($leaveData->attachments);
                            }
                        }

                        // Update profile picture dynamically — getResortUserPicture()
                        // needs resort_admins.id, not the employee display code.
                        $leaveDetail->employee_profile_picture  = Common::getResortUserPicture($leaveDetail->admin_parent_id);
                        $leaveDetail->attachments               = Common::resolveLeaveAttachmentUrl($leaveDetail->attachments);
                    }
                }

                // Check if finalData is empty
                if($finalData->isEmpty()){

                    return response()->json([
                        'success'           => false,
                        'message'           => 'No leave history found for the specified criteria.',
                        'leave_request'     => []
                    ], 200);
                }

                $response['status']                 = true;
                $response['message']                = 'Fetched leave history successfully';
                $response['leave_request']          = $finalData;

                return response()->json($response);
            }
        } catch (QueryException $qe) {
            \Log::emergency("File: " . $qe->getFile());
            \Log::emergency("Line: " . $qe->getLine());
            \Log::error("Database Query Error: " . $qe->getMessage());
            return response()->json(['success' => false, 'message' => 'A database error occurred. Please contact support.'], 500);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error("Error: " . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'An unexpected error occurred. Please try again later.'], 500);
        }
    }

    public function viewLeaveHistory($leave_id)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $user       = Auth::guard('api')->user();
            $resortId   = $user->resort_id;
            $decodedId  = base64_decode($leave_id);

            if (!$leave_id || !base64_decode($leave_id, true)) {
                return response()->json(['success' => false, 'message' => 'Invalid or missing leave ID.'], 200);
            }

            if (!$resortId) {
                return response()->json(['success' => false, 'message' => 'Invalid organization ID.'], 200);
            }

            if ($resortId) {
                // Was excluding Pending leaves entirely, so tapping a
                // still-pending leave in the mobile "My Leave" list (any
                // newly-applied leave, before HOD/HR acts on it) 404'd with
                // "Leave ID not found" — this is a single-record detail
                // view, it should show a leave regardless of status.
                $leaveDetails = DB::table('employees_leaves')
                    ->where('id', $decodedId)
                    ->where('resort_id', $resortId)
                    ->first();

                if (!$leaveDetails) {
                    return response()->json(['success' => false, 'message' => 'Leave ID not found.',], 200);
                }

                // L-01: applicant, approval chain, HR/GM or scoped HOD only
                if (!Common::canViewLeave($leaveDetails, $user->GetEmployee)) {
                    return response()->json(['success' => false, 'message' => 'You are not authorized to view this leave.'], 403);
                }

                $leaveCategoryId = $leaveDetails->leave_category_id;
                $empId = $leaveDetails->emp_id;

                // Fetch the leave details for the specific leave ID
                $combineLeaveDetails = DB::table('employees_leaves as el')
                    ->join('employees_leaves_status as els', 'els.leave_request_id', '=', 'el.id')
                    ->join('employees as e', 'e.id', '=', 'el.emp_id') // Main employee
                    ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id') // Main employee admin details
                    ->leftJoin('employees as delegated_emp', 'delegated_emp.id', '=', 'el.task_delegation') // Delegated employee
                    ->leftJoin('resort_admins as ra_td', 'ra_td.id', '=', 'delegated_emp.Admin_Parent_id') // Task delegation admin details
                    ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                    ->join('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
                    ->join('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
                    ->where('el.resort_id', $resortId)
                    ->where(function ($query) use ($leaveCategoryId, $decodedId) {
                        $query->where('el.flag', $leaveCategoryId) // Matches flag with leave_category_id
                            ->orWhere('el.id', $decodedId); // Include the original record
                    })
                    ->where('el.emp_id', $empId);

                $combineLeaveDetails = $combineLeaveDetails->select(
                    'el.*',
                    'e.Emp_id as employee_id',
                    'ra.id as admin_parent_id',
                    'e.rank',
                    'e.benefit_grid_level',
                    'els.status as leave_status',
                    'els.approver_rank',
                    'els.approver_id',
                    // Main employee details
                    'ra.first_name as employee_first_name',
                    'ra.last_name as employee_last_name',
                    'ra.profile_picture as employee_profile_picture',
                    'rp.position_title as position',
                    'rd.name as department',
                    // Task delegation details
                    'delegated_emp.Emp_id as task_delegation_emp_id',
                    'ra_td.first_name as task_delegation_first_name',
                    'ra_td.last_name as task_delegation_last_name',
                    'ra_td.profile_picture as task_delegation_profile_picture',
                    // Leave category details
                    'lc.leave_type as leave_type',
                    'lc.color'
                )->get();

                if ($combineLeaveDetails) {
                    foreach ($combineLeaveDetails as $leaveDetail) {

                        // Fetch total leave allocation for the employee
                        $emp_grade          = Common::resolveEmpGrade($user->resort_id, $leaveDetail->rank, $leaveDetail->benefit_grid_level);
                        $benefit_grid       = DB::table('resort_benifit_grid as rbg')
                            ->join('resort_benefit_grid_child as rbgc', 'rbg.id', '=', 'rbgc.benefit_grid_id')
                            ->where('rbg.emp_grade', $emp_grade)
                            ->where('rbg.resort_id', $resortId)
                            ->get();

                        // Calculate total leaves taken by the employee for the current year
                        $currentYearStart   = Carbon::now()->startOfYear()->format('Y-m-d');
                        $currentYearEnd     = Carbon::now()->endOfYear()->format('Y-m-d');

                        // Only approved leaves deduct from balance
                        $leavesTaken        = DB::table('employees_leaves')
                            ->where('emp_id', $leaveDetail->emp_id)
                            ->where('status', 'Approved')
                            ->where(function ($query) use ($currentYearStart, $currentYearEnd) {
                                $query->whereBetween('from_date', [$currentYearStart, $currentYearEnd])
                                    ->orWhereBetween('to_date', [$currentYearStart, $currentYearEnd]);
                            })
                            ->sum('total_days');

                        // Total allocation (sum of all allocated days across leave categories)
                        $totalAllocation                        = $benefit_grid->sum('allocated_days');

                        // Attach leave balance information
                        $leaveDetail->total_leave_allocation    = $totalAllocation;
                        $leaveDetail->leaves_taken              = $leavesTaken;

                        // Update profile picture dynamically — getResortUserPicture()
                        // needs resort_admins.id, not the employee display code.
                        $leaveDetail->employee_profile_picture  = Common::getResortUserPicture($leaveDetail->admin_parent_id);
                    }
                }
                $totalLeave                         = $combineLeaveDetails->sum('total_days');

                $combineLeaveDetails = $combineLeaveDetails->map(function ($item) {
                    if (preg_match('/leaves$/i', $item->leave_type)) {
                        $item->leave_type = preg_replace('/leaves$/i', 'Leave', $item->leave_type);
                    }
                    return $item;
                });

                if (!$combineLeaveDetails) {
                    return response()->json(['success' => false, 'message' => 'Leave details not found.'], 200);
                }
                $baseUrl = url('/');

                $response['status']                 = true;
                $response['message']                = 'Leave Details';
                $response['leave_request']          = $combineLeaveDetails;
                $response['total_leave']            = $totalLeave;
                $response['attachments']            = Common::resolveLeaveAttachmentUrl($combineLeaveDetails[0]->attachments);

                return response()->json($response);
            }
        } catch (QueryException $qe) {
            \Log::emergency("File: " . $qe->getFile());
            \Log::emergency("Line: " . $qe->getLine());
            \Log::error("Database Query Error: " . $qe->getMessage());
            return response()->json(['success' => false, 'message' => 'A database error occurred. Please contact support.'], 500);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error("Error: " . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'An unexpected error occurred. Please try again later.'], 500);
        }
    }

    public function leaveUpdate(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        $leave_id                                       =   $request->leave_id;

        // Validate request data
        $validator                                      =   Validator::make($request->all(), [
            'leave_id'                                  =>  'required|integer',
            'leave_category_id'                         =>  'required|array',
            'leave_category_id.*'                       =>  'required|integer',
            'from_date'                                 =>  'required|array',
            'from_date.*'                               =>  'required|date_format:Y-m-d',
            'to_date'                                   =>  'required|array',
            'to_date.*'                                 =>  'required|date_format:Y-m-d',
            'reason'                                    =>  'required|string',

            'transportation'                            =>  'nullable|array',
            'transportation.*'                          =>  'nullable|integer',

            // Conditional fields for transportation
            'trans_arrival_date'                        => 'required_with:transportation|array',
            'trans_arrival_date.*'                      => 'required_with:transportation.*|date_format:Y-m-d',
            'trans_departure_date'                      => 'required_with:transportation|array',
            'trans_departure_date.*'                    => 'required_with:transportation.*|date_format:Y-m-d',

            // Additional fields for transportation and destination
            'dept_date'                                 => 'nullable|date_format:Y-m-d',
            'dept_time'                                 => 'nullable|date_format:H:i',
            'dept_transportation'                       => 'nullable|integer',
            'arrival_date'                              => 'nullable|date_format:Y-m-d',
            'arrival_time'                              => 'nullable|date_format:H:i',
            'arrival_transportation'                    => 'nullable|integer',
            'dept_reason'                               => 'nullable',
            'task_delegation'                           => ['nullable', \Illuminate\Validation\Rule::exists('employees', 'id')->where('resort_id', Auth::guard('api')->user()->resort_id)], // L-09

        ]);

        // $validator->sometimes(['departure_date', 'arrival_date'], 'required|date_format:Y-m-d', function ($input) use ($leave_id) {
        //     $leaveFind      = EmployeeLeave::find($leave_id);

        //     // Combine the two conditions:
        //     return $leaveFind && $leaveFind->status !== 'Approved' && isset($input->transportation) && $input->transportation == 2;
        // });

        // $validator->sometimes('arrival_date', 'required|date_format:Y-m-d', function ($input) use ($leave_id) {
        //     $leaveFind      = EmployeeLeave::find($leave_id);
        //     // return $leaveFind && $leaveFind->status == 'Approved' && isset($input->transportation) && $input->transportation == 2;
        //     return $leaveFind && $leaveFind->status == 'Approved' && isset($input->transportation);
        // });

        $validator->sometimes('destination', 'required|string', function ($input) use ($request) {
            // Fetch the leave record
            $leaveFind                                  =   EmployeeLeave::find($request->leave_id);

            // Make "destination" required only if leave status is not "Approved"
            return $leaveFind && $leaveFind->status !== 'Approved';
        });

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $user                                           =   Auth::guard('api')->user();
        $employee                                       =   $user->GetEmployee;
        $emp_id                                         =   $employee->id;
        $rank                                           =   $employee->rank;

        $leaveFind                                      =   EmployeeLeave::where('id', $request->leave_id)
                                                                ->where('resort_id', $user->resort_id)
                                                                ->where('emp_id', $emp_id)
                                                                ->first();

        if (!$leaveFind) {
            return response()->json([
                'success'                               =>  false,
                'message'                               =>  'Invalid Leave ID .',
            ], 200);
        }

        try {
            DB::beginTransaction();

            // Validate transportation ID — 'transportation' is nullable
            // (most leave updates have no travel component), but this was
            // missing the isset() guard that leaveAdd() (the create path,
            // line ~115) already has. where('id', null)->exists() is always
            // false, so every update with no transportation unconditionally
            // failed with "Invalid transportation ID provided."
            $transportationId                           =   $request->transportation;

            if (isset($transportationId) && !ResortTransportation::where('id', $transportationId)->exists()) {
                return response()->json([
                    'success'                           =>  false,
                    'message'                           =>  'Invalid transportation ID provided.',
                ], 200);
            }

            // Get the leave category IDs from the request
            $leaveCategoryIds                           =   $request->leave_category_id;

            // Handle the case for single-category leave applications
            if (count($leaveCategoryIds) == 1) {
                // Fetch the leave category from the database
                $categories                             =   LeaveCategory::whereIn('id', $leaveCategoryIds)->get();
                if ($categories->isEmpty()) {
                    return response()->json(['success' => false, 'message' => 'Invalid leave category selected.'], 200);
                }
            } else {
                // Fetch the leave categories for the selected IDs
                $categories                             =   LeaveCategory::whereIn('id', $leaveCategoryIds)->get();

                // Check if there are exactly 2 categories and if they can be combined
                if ($categories->count() != 2) {
                    return response()->json(['success' => false, 'message' => 'The selected leave categories are not combined with each other.'], 200);
                }

                $firstCategory                          =   $categories->first();
                $secondCategory                         =   $categories->last();

                // Validate that the categories can be combined
                if (!(($firstCategory->combine_with_other == 1 && $firstCategory->leave_category == $secondCategory->id) ||
                    ($secondCategory->combine_with_other == 1 && $secondCategory->leave_category == $firstCategory->id))) {
                    return response()->json(['success' => false, 'message' => 'The selected leave categories are not combined with each other.'], 200);
                }
            }

            // Same raw Storage::/public_path() bug as leaveAdd() (see the
            // comment there) — a directory-creation failure here 500s an
            // edit the same way it did a create. Routed through the same
            // StorageHelper-backed helper.
            $filePath                                   =   null;

            if ($request->hasFile('attachments')) {
                $status = Common::AWSEmployeeFileUpload($user->resort_id, $request->attachments, $employee->Emp_id, 'LeaveAttachments', true);

                if ($status['status'] == false) {
                    return response()->json([
                        'success' => false,
                        'message' => 'File upload failed: ' . ($status['msg'] ?? 'Unknown error')
                    ], 400);
                } elseif (isset($status['Chil_file_id']) && !empty($status['Chil_file_id'])) {
                    $filePath = ['Filename' => $request->attachments->getClientOriginalName(), 'Child_id' => $status['Chil_file_id']];
                }
            }

            // Process each leave category and create leave records
            foreach ($request->leave_category_id as $key => $categoryId) {

                $fromDate                               =   Carbon::parse($request->from_date[$key]);
                $toDate                                 =   Carbon::parse($request->to_date[$key]);

                // Validate the date range
                if ($toDate->lt($fromDate)) {
                    return response()->json([
                        'success'                       =>  false,
                        'message'                       =>  'To date must be the same or after from date for leave category ID ' . $categoryId,
                    ], 200);
                }

                // Calculate the total days for the leave, excluding Fridays
                // and active public holidays — matches the web portal
                // exactly via the shared Common::calculateLeaveWorkingDays().
                $totalDays                              =   Common::calculateLeaveWorkingDays($fromDate, $toDate);

                $leaveCategory                          =   DB::table('leave_categories')->where('id', $categoryId)->first();
                if (!$leaveCategory) {
                    return response()->json([
                        'status'                        =>  false,
                        'message'                       =>  "Leave category with ID $categoryId does not exist.",
                    ]);
                }

                // Get the employee grade and leave balances
                $emp_grade                              =   Common::resolveEmpGrade($user->resort_id, $rank, $employee->benefit_grid_level);

                // Fetch the benefit grid (allocated days) for the employee's grade and rank
                $benefit_grid                           =   DB::table('resort_benifit_grid as rbg')
                                                                ->join('resort_benefit_grid_child as rbgc', 'rbg.id', '=', 'rbgc.benefit_grid_id')
                                                                ->where('rbg.emp_grade', $emp_grade)
                                                                ->where('rbg.resort_id', $user->resort_id)
                                                                ->where('rbgc.rank', $rank)
                                                                ->where('rbgc.leave_cat_id', $categoryId)
                                                                ->select('rbgc.allocated_days')
                                                                ->first();

                if (!$benefit_grid) {
                    return response()->json([
                        'status'                        =>  false,
                        'message'                       => "No benefit grid found for this employee's rank and leave category.",
                    ]);
                }

                // Earned so far, same rule as the web apply check (Annual Leave: anniversary accrual).
                $allocatedDays                          =   Common::prorateLeaveByJoiningDate($benefit_grid->allocated_days, $employee->joining_date ?? null, $categoryId);

                // Get the total used days for the current leave category within the current year
                $currentYearStart                       =   Carbon::now()->startOfYear()->format('Y-m-d');
                $currentYearEnd                         =   Carbon::now()->endOfYear()->format('Y-m-d');

                $leaveUsage                             =   DB::table('employees_leaves')
                                                            ->select(DB::raw('SUM(total_days) as used_days'))
                                                            ->where('emp_id', $emp_id)
                                                            ->where('status', 'Approved')
                                                            ->where('leave_category_id', $categoryId)
                                                            ->where(function ($query) use ($currentYearStart, $currentYearEnd) {
                                                                $query->whereBetween('from_date', [$currentYearStart, $currentYearEnd])
                                                                    ->orWhereBetween('to_date', [$currentYearStart, $currentYearEnd]);
                                                            })
                                                            ->groupBy('leave_category_id')
                                                            ->first();

                $usedDays                               =   $leaveUsage->used_days ?? 0;
                $availableDays                          =   $allocatedDays - $usedDays;

                // Carry forward when leave is eligible and not used by employee (unused from last year)
                $apiCarryForwardEnabled                 =   !empty($leaveCategory->carry_forward) && $leaveCategory->carry_forward != '0';
                if ($apiCarryForwardEnabled) {
                    $apiLastYearStartApply              =   Carbon::now()->subYear()->startOfYear()->format('Y-m-d');
                    $apiLastYearEndApply                =   Carbon::now()->subYear()->endOfYear()->format('Y-m-d');
                    $apiLastYearUsed                    =   DB::table('employees_leaves')
                        ->select(DB::raw('SUM(total_days) as used_days'))
                        ->where('emp_id', $emp_id)
                        ->where('leave_category_id', $categoryId)
                        ->where('status', 'Approved')
                        ->where(function ($query) use ($apiLastYearStartApply, $apiLastYearEndApply) {
                            $query->whereBetween('from_date', [$apiLastYearStartApply, $apiLastYearEndApply])
                                ->orWhereBetween('to_date', [$apiLastYearStartApply, $apiLastYearEndApply]);
                        })
                        ->value('used_days') ?? 0;
                    $apiUnused                          =   max($allocatedDays - $apiLastYearUsed, 0);
                    $apiCarryMax                        =   isset($leaveCategory->carry_max) && $leaveCategory->carry_max !== null && $leaveCategory->carry_max !== '' ? (int) $leaveCategory->carry_max : null;
                    $apiCarryForward                    =   $apiCarryMax !== null ? min($apiUnused, $apiCarryMax) : $apiUnused;
                    $availableDays                      +=  $apiCarryForward;
                }

                // Check if the requested leave exceeds the available days for the category
                if ($totalDays > $availableDays) {
                    return response()->json([
                        'status'                        =>  false,
                        'message'                       =>  "You cannot apply for more days than your remaining balance in the {$leaveCategory->leave_type} category! Available: $availableDays days.",
                    ]);
                }

                // Process optional departure and arrival dates
                $departure_date                         =   $request->departure_date ? $request->departure_date : null;
                $arrival_date                           =   $request->arrival_date ? $request->arrival_date : null;

                // Update the leave record in the database

                $leaveUpdate                            =   EmployeeLeave::where('id', $request->leave_id)
                                                                ->where('resort_id', $user->resort_id)
                                                                ->where('emp_id', $emp_id)
                                                                ->first();

                if (!$leaveUpdate) {
                    return response()->json([
                        'success'                       =>  false,
                        'message'                       =>  'Invalid Leave ID .',
                    ], 200);
                }

                $leaveUpdate->leave_category_id         =   $categoryId;
                $leaveUpdate->from_date                 =   $fromDate;
                $leaveUpdate->to_date                   =   $toDate;
                $leaveUpdate->total_days                =   $totalDays;
                $leaveUpdate->reason                    =   $request->reason;
                $leaveUpdate->task_delegation           =   $request->task_delegation;
                // attachments is a plain string column (no array cast) —
                // $filePath is now an array when a new file was uploaded
                // (see fix above), so it must be encoded same as
                // leaveAdd() does, or Eloquent would try to save a raw PHP
                // array into a string column. Same null-when-no-new-file
                // behavior as before this fix — not changing that here.
                $leaveUpdate->attachments               =   $filePath ? (is_array($filePath) ? json_encode($filePath) : $filePath) : null;

                // Only update 'destination' if status is not 'Approved'
                if ($leaveUpdate->status !== "Approved") {
                    $leaveUpdate->destination           =   $request->destination;
                }

                $leaveUpdate->arrival_date              =   $arrival_date;
                $leaveUpdate->status                    =   "Pending";
                $leaveUpdate->save();
                $travelWarnings[$leaveUpdate->id]       =   \App\Services\Leave\LeaveTravelGate::attach($leaveUpdate, $employee, $categoryId); // W2: dates/category may have changed

                if ($transportationId) {

                    if ($leaveUpdate->status == 'Pending') {

                        $travelPassIds                  =   DB::table('employee_travel_passes')
                                                                ->where('leave_request_id', $request->leave_id)
                                                                ->pluck('id')
                                                                ->toArray();

                        if (!empty($travelPassIds)) {
                            // Delete related travel pass statuses first
                            DB::table('employee_travel_pass_status')
                                ->whereIn('travel_pass_id', $travelPassIds)
                                ->delete();

                            // Delete travel passes
                            DB::table('employee_travel_passes')
                                ->whereIn('id', $travelPassIds)
                                ->delete();
                        }
                    }

                        foreach ($transportationId as $key  => $transportMode) {
                            // Ensure all fields exist for the current index
                            if (isset($request->trans_arrival_date[$key], $request->trans_departure_date[$key])) {
                                // Transportation Entry
                                $entryPass                  = EmployeesLeaveTransportation::create([
                                    'leave_request_id'      => $leaveUpdate->id,
                                    'transportation'        => $transportMode,
                                    'trans_arrival_date'    => \Carbon\Carbon::createFromFormat('Y-m-d', $request->trans_arrival_date[$key]),
                                    'trans_departure_date'  => \Carbon\Carbon::createFromFormat('Y-m-d', $request->trans_departure_date[$key]),
                                ]);
                            }
                        }

                        // L-06: shared chain builder — applicant never approves their own pass
                        $passChain = Common::buildIslandPassApprovalChain($user->resort_id, $employee);
                        if ($passChain['blocked'] && isset($request->arrival_date, $request->dept_date)) {
                            DB::rollBack();
                            return response()->json(['success' => false, 'message' => $passChain['blocked']], 200);
                        }
                        $passApprovalFlow = $passChain['flow'];

                        if (isset($request->arrival_date, $request->dept_date)) {
                            if ($leaveUpdate->status == 'Pending') {
                                // Generate Entry Pass
                               $boardingPass                       =   EmployeeTravelPass::create([
                                'resort_id'                     =>  $user->resort_id,
                                'employee_id'                   =>  $emp_id,
                                'leave_request_id'              =>  $request->leave_id,
                                'arrival_mode'                  =>  $request->arrival_transportation ?? null,  // Set transportation based on arrival or departure
                                'arrival_date'                  =>  $request->arrival_date ? \Carbon\Carbon::createFromFormat('Y-m-d', $request->arrival_date) : null,
                                'arrival_time'                  =>  $request->arrival_time??null,
                                'arrival_reason'                =>  $request->arrival_reason,
                                'departure_date'                =>  $request->dept_date ? \Carbon\Carbon::createFromFormat('Y-m-d', $request->dept_date) : null,
                                'departure_time'                =>  $request->dept_time??null,
                                'departure_mode'                =>  $request->dept_transportation ?? null, // Set transportation based on arrival or departure
                                'departure_reason'              =>  $request->dept_reason,
                                'status'                        =>  'Pending',
                            ]);

                            if (!empty($boardingPass)) {
                                // Add the same approval flow for Exit Pass as well
                               foreach ($passApprovalFlow as $approverFlw) {

                                    // Create approval status for Entry Pass.
                                    // Was $entryPass->id — $entryPass is the
                                    // EmployeesLeaveTransportation row from the
                                    // unrelated loop above (a completely
                                    // different table), not this travel pass.
                                    // Every leave UPDATE that included travel
                                    // dates created approval rows pointing at
                                    // the wrong travel_pass_id entirely — this
                                    // is almost certainly the real source of
                                    // the "stray wrong-department HOD" rows
                                    // two prior data migrations had to clean
                                    // up, not a department-scoping mismatch.
                                    EmployeeTravelPassStatus::create([
                                        'travel_pass_id'    =>  $boardingPass->id,
                                        'approver_id'       =>  $approverFlw->id,
                                        'approver_rank'     =>  $approverFlw->rank,
                                        'approver_role'     =>  $approverFlw->approver_role ?? null,
                                        'status'            =>  'Pending',
                                    ]);
                                }
                            }
                        }
                    }
                }
            }

            // Whichever approver stage(s) are still Pending on this leave
            // were never told the request they're about to review just
            // changed underneath them.
            $pendingApproverIds                         =   EmployeeLeaveStatus::where('leave_request_id', $request->leave_id)
                                                                ->where('status', 'Pending')
                                                                ->pluck('approver_id')
                                                                ->unique()
                                                                ->values()
                                                                ->all();
            if (!empty($pendingApproverIds)) {
                Common::notifyEmployees(
                    $user->resort_id,
                    $pendingApproverIds,
                    'Leave Request Updated',
                    $user->first_name . ' ' . $user->last_name . ' updated a pending leave request awaiting your review.',
                    'Leave',
                    $request->leave_id
                );
            }

            DB::commit();
            \App\Services\Leave\LeaveTravelGate::notifyHr($travelWarnings ?? []); // W2
            \App\Services\Leave\LeaveInsights::queueRiskBrief(array_keys($travelWarnings ?? [])); // Wave C: AI brief ready before the approver opens the card
            return response()->json(['success' => true, 'message' => 'Leave application updated successfully!',
                'travel_warnings' => array_merge(...array_values($travelWarnings ?? []))], 200); // W2
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error("Error: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'An unexpected error occurred. Please try again later.',
            ], 500);
        }
    }

    public function leaveDashboardHR()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $user                               =   Auth::guard('api')->user();
        $employee                           =   $user->GetEmployee;
        $resort_id                          =   $user->resort_id;
        $reporting_to                       =   $employee->reporting_to;
        $emp_id                             =   $employee->id;

        try {
            $rank                           =   config('settings.Position_Rank');
            $current_rank                   =   $employee->rank ?? null;
            $available_rank                 =   $rank[$current_rank] ?? '';
            $isHR                           =   ($available_rank === "HR");
            $isGM                           =   ($available_rank === "GM");
            $isHOD                          =   ($available_rank === "HOD");

            $leaveCounts                    =   $this->getLeaveCounts($resort_id, $isHR, $isGM, $reporting_to);
            $upcomingEmployeeLeave          =   $this->getUpcomingEmployeeLeave($resort_id, $isHOD, $employee->Dept_id);
            $leaveRequest                   =   $this->getUpcomingLeaveRequest($resort_id, $emp_id, $available_rank,$employee->rank);
            $upcomingHolidays               =   $this->getUpcomingHolidays($resort_id);
            $employeesOnLeaveToday          =   $this->getEmployeesOnLeaveToday($resort_id, $isHOD, $employee->Dept_id);
            $islandPassHR                   =   $this->islandPassHR($resort_id);
            $upcomingBirthdays              =   $this->upcomingBirthdays($resort_id);

            $leaveData = [
                'total_applied_leaves'      =>  $leaveCounts['totalApplied'],
                'total_approved_leaves'     =>  $leaveCounts['totalApproved'],
                'total_rejected_leaves'     =>  $leaveCounts['totalRejected'],
                'total_pending_leaves'      =>  $leaveCounts['totalPending'],
                'employees_on_leave_today'  =>  $employeesOnLeaveToday,
                'upcoming_employee_leave'   =>  $upcomingEmployeeLeave,
                'leave_request'             =>  $leaveRequest,
                'island_pass'               =>  $islandPassHR,
                'upcoming_birthdays'        =>  $upcomingBirthdays,
                'upcoming_holidays'         =>  $upcomingHolidays,
            ];

            return response()->json([
                'status'                    =>  true,
                'message'                   =>  $available_rank . ' Leave Deshboard Details',
                'leave_detail'              =>  $leaveData
            ]);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    private function getLeaveCounts($resort_id, $isHR, $isGM, $reporting_to)
    {
        $query                                          =   DB::table('employees_leaves as el')
                                                            ->where('el.resort_id', $resort_id)
                                                            ->whereNull('flag');

        // Standard data scope (CLAUDE.md invariant #5): HR / GM / HR-department heads see the resort, everyone else
        // their own department. It used to filter on the caller's OWN manager (e.reporting_to = their reporting_to),
        // which counted colleagues' leave instead of their team's (mobile QA #6).
        $deptIds                                        =   Common::getScopedDepartmentIds(Auth::guard('api')->user()?->GetEmployee);   // the app user, not the web guard
        if ($deptIds !== null) {
            $query->join('employees as e', 'e.id', '=', 'el.emp_id')->whereIn('e.Dept_id', $deptIds ?: [0]);
        }

        return [
            'totalApplied'                              =>  $query->count(),
            'totalApproved'                             =>  (clone $query)->where('el.status', 'Approved')->count(),
            'totalPending'                              =>  (clone $query)->where('el.status', 'Pending')->count(),
            'totalRejected'                             =>  (clone $query)->where('el.status', 'Rejected')->count()
        ];
    }

    private function getUpcomingEmployeeLeave($resort_id, $isHOD, $dept_id)
    {
        $startDate                                      =   Carbon::now()->startOfWeek();
        $endDate                                        =   Carbon::now()->endOfWeek();

        $query                                          =   DB::table('employees_leaves as el')
                                                            ->join('employees as e', 'e.id', '=', 'el.emp_id')
                                                            ->join('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
                                                            ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                                                            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                                                            ->where('el.resort_id', $resort_id)
                                                            ->where('el.status', 'Approved')
                                                            ->whereDate('el.from_date', '<=', $endDate)
                                                            ->whereDate('el.to_date', '>=', $startDate);

        if ($isHOD) {
            $query->where('e.Dept_id', $dept_id);
        }

        $data                                           =   $query->select(
                                                                'ra.id',
                                                                'ra.first_name',
                                                                'ra.last_name',
                                                                'ra.profile_picture',
                                                                'rp.position_title as position',
                                                                'lc.leave_type',
                                                                'lc.color',
                                                                'el.from_date',
                                                                'el.to_date',
                                                                DB::raw("DATEDIFF(el.to_date, el.from_date) + 1 as total_days")
                                                            )->get();


        $upcomingEmployeeLeave                          =   $data->map(function ($employee) {
            $employee->profile_picture                  =   Common::getResortUserPicture($employee->id);
            return $employee;
        });

        return $upcomingEmployeeLeave;
    }

    private function getUpcomingLeaveRequest($resort_id, $emp_id, $available_rank,$emp_rank)
    {
        $isHOD                                          = ($available_rank === "HOD");
        $leaveRequest                                   =   collect();

        // Leaves whose CURRENT approval step is this user's — the same set Approve/Reject accepts and the T&A
        // dashboards list (Common::leavesAwaitingApprover). It used to pick stages by rank (any approver of that rank,
        // or by reporting line for HODs) and stop at 2 rows, so the lists disagreed (mobile QA #6).
        $awaiting                                       =   Common::leavesAwaitingApprover((int) $resort_id, (int) $emp_id);
        $leaveRequest                                   =   DB::table('employees_leaves as el')
                                                            ->join('employees_leaves_status as els', 'els.leave_request_id', '=', 'el.id')
                                                            ->join('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
                                                            ->join('employees as e', 'e.id', '=', 'el.emp_id')
                                                            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                                                            ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                                                            ->where('el.resort_id', $resort_id)
                                                            ->whereIn('el.id', array_keys($awaiting) ?: [0])
                                                            ->where('els.approver_id', $emp_id)
                                                            ->where('els.status', 'Pending')
                                                            ->select(
                                                                'el.id',
                                                                'el.emp_id',
                                                                'el.resort_id',
                                                                'el.leave_category_id',
                                                                'el.flag',
                                                                'el.total_days',
                                                                'el.from_date',
                                                                'el.to_date',
                                                                'el.status',
                                                                'el.reason',
                                                                'el.created_at',
                                                                'ra.first_name',
                                                                'ra.last_name',
                                                                'e.Admin_Parent_id as admin_parent_id',
                                                                'lc.leave_type as leave_category',
                                                                'rp.position_title as position',
                                                                'els.id as emp_l_s_id',
                                                                'els.approver_rank',
                                                                'els.approver_id',
                                                                'els.approved_at',
                                                                'els.status as approve_status',
                                                            )
                                                            ->orderBy('el.created_at', 'DESC')
                                                            ->take(50)
                                                            ->get();

        // Group data by 'id'
        $finalData                                      =   $leaveRequest->groupBy('id')->map(function ($group) use ($emp_id) {
            // Use the first record as the base
            $base                                       =   $group->first();

            // Collect approver details for the grouped records
            $approveData                                =   EmployeeLeaveStatus::where('leave_request_id', $base->id)
                                                                ->get()
                                                                ->map(function ($empAppr) {
                                                                    $role = ucfirst(strtolower($empAppr->approver_rank ?? ''));
                                                                    $rank = config('settings.Position_Rank');
                                                                    $role = $rank[$role] ?? '';

                                                                    return [
                                                                        'approver_rank'     => $empAppr->approver_rank,
                                                                        'approver_id'       => $empAppr->approver_id,
                                                                        'status'            => $empAppr->status,
                                                                        'rank_type'         => $role,
                                                                    ];
                                                                })->values();


            // Add approve_data to the base record
            $base->approve_data                         =   $approveData;

            // Clear duplicate fields in the base record
            unset($base->approver_rank, $base->approver_id);

            if (isset($base->admin_parent_id)) {
                $base->employee_profile_picture         =   Common::getResortUserPicture($base->admin_parent_id);
            }

            foreach (Common::buildLeaveApprovalFlow($base->id, $emp_id) as $key => $value) {
                $base->{$key} = $value;
            }
            // Additive (mobile Dec-1): requested_at, user_id, leave_balance_days — same as the T&A dashboards.
            foreach (\App\Http\Controllers\API\TimeAndAttendanceController::leaveApprovalExtras((int) $base->resort_id, $base) as $key => $value) {
                $base->{$key} = $value;
            }

            return $base;
        })->values();

        // Group combined-submission pairs into one entry — see
        // Common::groupCombinedLeaves() / markCombinedLeaves() below.
        $finalData = self::markCombinedLeaves($finalData);

        return $finalData;
    }

    private function getUpcomingHolidays($resort_id)
    {
        return ResortHoliday::where('resort_id', $resort_id)
            ->where('PublicHolidaydate', '>=', Carbon::now()->toDateString())
            ->orderBy('PublicHolidaydate', 'asc')
            ->get();
    }

    private function getEmployeesOnLeaveToday($resort_id, $isHOD, $dept_id)
    {
        $date = Carbon::today();

        $query = DB::table('employees_leaves as el')
            ->join('employees as e', 'e.id', '=', 'el.emp_id')
            ->join('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
            ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
            ->join('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->where('el.resort_id', $resort_id)
            ->where('el.status', 'Approved')
            ->whereDate('el.from_date', '<=', $date)
            ->whereDate('el.to_date', '>=', $date);

        if ($isHOD) {
            $query->where('e.Dept_id', $dept_id);
        }

        $data = $query->select(
            'el.id as leave_id',
            'ra.id',
            'ra.first_name',
            'ra.last_name',
            'ra.profile_picture',
            'lc.leave_type',
            'lc.color',
            'e.Emp_id as employee_id',
            'rp.position_title as position',
            'rd.name as department'
        )->get();

        $getEmployeesOnLeaveToday  = $data->map(function ($employee) {
            $employee->profile_picture  = Common::getResortUserPicture($employee->id);
            return $employee;
        });

        return $getEmployeesOnLeaveToday;
    }

    private function upcomingBirthdays($resort_id, $deptId = null)
    {
        // dob is stored "YYYY-MM-DD" (verified against live data, e.g.
        // "1992-02-25") — SUBSTRING(dob,1,5) pulled "1992-" (the year
        // prefix), which can never equal a "d-m"/"m-d" string. This made
        // the whole Upcoming Birthdays card empty for every resort, not
        // just this one employee. Month-day lives at position 6 (SUBSTRING
        // is 1-indexed): SUBSTRING('1992-02-25',6,5) = '02-25'.
        $today              = Carbon::today()->format('m-d');
        $tomorrow           = Carbon::tomorrow()->format('m-d');
        $dayAfterTomorrow   = Carbon::today()->addDays(2)->format('m-d');

        $query = DB::table('employees as e')
            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id') // Join with resort_admins
            ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id') // Join with positions
            ->whereRaw('SUBSTRING(e.dob, 6, 5) IN (?, ?, ?)', [$today, $tomorrow, $dayAfterTomorrow]) // Compare month and day
            ->where('ra.resort_id', $resort_id);

        // HOD callers only see their own department's birthdays — matches
        // the same dept-scoping every other HOD dashboard section uses.
        if ($deptId) {
            $query->where('e.Dept_id', $deptId);
        }

        $upcomingBirthdays = $query->select(
                'e.id as employee_id',
                'e.Admin_Parent_id as Admin_Parent_id',
                'e.dob',
                'ra.first_name',
                'ra.last_name',
                'rp.position_title',
                'e.dob',
            )
            ->orderByRaw("SUBSTRING(e.dob, 6, 5)")
            ->get();

        // Map the profile picture for each employee
        $upcomingBirthdays              = $upcomingBirthdays->map(function ($employee) {
            $employee->profile_picture  = Common::getResortUserPicture($employee->Admin_Parent_id);
            return $employee;
        });

        return $upcomingBirthdays;
    }

    private function islandPassHR($resort_id)
    {
        $islandPassQuery    = DB::table('employee_travel_passes as etp')
            ->join('employees as e', 'e.id', '=', 'etp.employee_id') // Main employee
            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id') // Main employee admin details
            ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
            ->join('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
            ->select(
                'etp.*',
                'e.Admin_Parent_id as Admin_Parent_id',
                'ra.first_name',
                'ra.last_name',
                'ra.profile_picture',
                'rp.position_title as position',
            )
            ->where('etp.resort_id', $resort_id) // was missing: showed another resort's latest pass
            ->orderBy('etp.id', 'desc') // Order by ID descending
            ->first();

        if ($islandPassQuery) {
            $approveData = DB::table('employee_travel_pass_status as etps')
                ->where('etps.travel_pass_id', $islandPassQuery->id)
                ->select('etps.approver_rank', 'etps.approver_id','etps.status')
                ->get();

            // Map the approver_rank to rank type using the config
            $rankConfig = config('settings.Position_Rank');
            $approveData = $approveData->map(function ($item) use ($rankConfig) {
                $item->rank_type = $rankConfig[$item->approver_rank] ?? 'Unknown';
                return $item;
            });

            // Attach approve_data to the main island pass object
            $islandPassQuery->approve_data = $approveData;
            // employee_id here is etp.employee_id (via etp.*) — a real
            // employees.id, but still the wrong domain: getResortUserPicture()
            // needs resort_admins.id, which is Admin_Parent_id (already selected).
            $islandPassQuery->profile_picture    = Common::getResortUserPicture($islandPassQuery->Admin_Parent_id);
        }

        return $islandPassQuery;
    }

    public function whoIsOnLeave()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {

            $user           = Auth::guard('api')->user();
            $resort_id      = $user->resort_id;
            $employee       = $user->GetEmployee;

            if (!$employee) {
                return response()->json(['success' => false, 'message' => 'Employee record not found'], 200);
            }

            $date           = Carbon::today();

            $query = DB::table('employees_leaves as el')
                ->join('employees as e', 'e.id', '=', 'el.emp_id')
                ->join('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
                ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                ->join('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                ->where('el.resort_id', $resort_id)
                ->where('el.status', 'Approved')
                ->whereDate('el.from_date', '<=', $date)
                ->whereDate('el.to_date', '>=', $date)
                ->when(($deptIds = Common::getScopedDepartmentIds($employee)) !== null, fn ($q) => $q->whereIn('e.Dept_id', $deptIds)); // run-5 P1: non-HR/GM HOD/EXCOM see own department

            $data = $query->select(
                'el.id as leave_id',
                'ra.id',
                'ra.first_name',
                'ra.last_name',
                'ra.profile_picture',
                'lc.leave_type',
                'lc.color',
                'e.Emp_id as employee_id',
                'rp.position_title as position',
                'rd.name as department'
            )->get();

            $getEmployeesOnLeaveToday       = $data->map(function ($employee) {
                $employee->profile_picture  = Common::getResortUserPicture($employee->id);
                return $employee;
            });

            return response()->json([
                'status'        => true,
                'message'       => 'Who is on leave details in HR.',
                'leave_detail'  => $getEmployeesOnLeaveToday
            ]);
        } catch (\Exception $e) {
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function hodWhoIsOnLeave()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {

            $user           = Auth::guard('api')->user();
            $resort_id      = $user->resort_id;
            $employee       = $user->GetEmployee;

            if (!$employee) {
                return response()->json(['success' => false, 'message' => 'Employee record not found'], 200);
            }

            $date           = Carbon::today();
            $reporting_to   = $employee->id;
            $underEmp_id    = Common::getSubordinates($reporting_to);

            if (empty($underEmp_id)) {
                return response()->json(['status' => true, 'message' => 'No employees on leave today.', 'leave_detail' => []]);
            }

            $query = DB::table('employees_leaves as el')
                ->join('employees as e', 'e.id', '=', 'el.emp_id')
                ->join('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
                ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                ->join('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                ->where('el.resort_id', $resort_id)
                ->whereIn('el.emp_id', $underEmp_id)
                ->where('el.status', 'Approved')
                ->whereDate('el.from_date', '<=', $date)
                ->whereDate('el.to_date', '>=', $date);

            $data = $query->select(
                'el.id as leave_id',
                'ra.id',
                'ra.first_name',
                'ra.last_name',
                'ra.profile_picture',
                'lc.leave_type',
                'lc.color',
                'e.Emp_id as employee_id',
                'rp.position_title as position',
                'rd.name as department'
            )->get();

            $getEmployeesOnLeaveToday       = $data->map(function ($employee) {
                $employee->profile_picture  = Common::getResortUserPicture($employee->id);
                return $employee;
            });

            return response()->json([
                'status'        => true,
                'message'       => 'Who is on leave details in HOD.',
                'leave_detail'  => $getEmployeesOnLeaveToday
            ]);
        } catch (\Exception $e) {
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function hrUpcomingEmployeeLeaveList(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $user           = Auth::guard('api')->user();
            $resort_id      =   $user->resort_id;
            $employee       =   $user->GetEmployee;
            $rank               = config('settings.Position_Rank');

            if ($request->filter        === 'weekly' || !$request->has('filter')) {
                // Default to weekly if filter is 'weekly' or no filter is provided
                $startDate      = Carbon::now()->startOfWeek(Carbon::SUNDAY)->format('Y-m-d');
                $endDate        = Carbon::now()->endOfWeek(Carbon::SATURDAY)->format('Y-m-d');
            } elseif ($request->filter  === 'monthly') {
                // For monthly filter
                $startDate      = Carbon::now()->startOfMonth()->format('Y-m-d');
                $endDate        = Carbon::now()->endOfMonth()->format('Y-m-d');
            } elseif ($request->filter  === 'yearly') {
                // For yearly filter
                $startDate      = Carbon::now()->startOfYear()->format('Y-m-d');
                $endDate        = Carbon::now()->endOfYear()->format('Y-m-d');
            }

            $query  = DB::table('employees_leaves as el')
                ->join('employees as e', 'e.id', '=', 'el.emp_id')
                ->join('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
                ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                ->where('el.resort_id', $resort_id)
                ->where('el.status', 'Approved')
                ->whereDate('el.from_date', '<=', $endDate)
                ->whereDate('el.to_date', '>=', max($startDate, Carbon::today()->format('Y-m-d')))   // upcoming = not yet finished (mobile QA #8)
                ->when(($deptIds = Common::getScopedDepartmentIds($employee)) !== null, fn ($q) => $q->whereIn('e.Dept_id', $deptIds)); // run-5 P1: non-HR/GM HOD/EXCOM see own department

            $data =  $query->select(
                'ra.id as emp_id',
                'ra.first_name',
                'ra.last_name',
                'ra.profile_picture',
                'rp.position_title as position',
                'lc.leave_type',
                'lc.color',
                'lc.color',
                'e.Emp_id',
                'el.id as leave_id',
                'el.from_date',
                'el.to_date',
                DB::raw("DATEDIFF(el.to_date, el.from_date) + 1 as total_days")
            )->get();


            $upcomingEmployeeLeave = $data->map(function ($employee) {
                $employee->profile_picture      = Common::getResortUserPicture($employee->emp_id);
                return $employee;
            });


            if ($upcomingEmployeeLeave->isEmpty()) {
                $response['status']         = false;
                $response['message']        = 'No Upcoming Employee Leave Found';
                $response['upcoming_employee_leave']  = [];
            } else {
                $response['status']         = true;
                $response['message']        = 'Upcoming Employee Leave';
                $response['upcoming_employee_leave']  = $upcomingEmployeeLeave->toArray();
            }

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function hodUpcomingEmployeeLeaveList(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $user               = Auth::guard('api')->user();
            $resort_id          =   $user->resort_id;
            $employee   = $user->GetEmployee;
            // $rank               = config('settings.Position_Rank');
            // $current_rank       = $employee->rank ?? null;
            // $available_rank     = $rank[$current_rank] ?? '';
            // $isHR               = ($available_rank === "HR");
            // $isHOD              = ($available_rank === "HOD");

            $reporting_to   = $employee->id;
            $underEmp_id    = Common::getSubordinates($reporting_to);

            if ($request->filter        === 'weekly' || !$request->has('filter')) {
                // Default to weekly if filter is 'weekly' or no filter is provided
                $startDate      = Carbon::now()->startOfWeek(Carbon::SUNDAY)->format('Y-m-d');
                $endDate        = Carbon::now()->endOfWeek(Carbon::SATURDAY)->format('Y-m-d');
            } elseif ($request->filter  === 'monthly') {
                // For monthly filter
                $startDate      = Carbon::now()->startOfMonth()->format('Y-m-d');
                $endDate        = Carbon::now()->endOfMonth()->format('Y-m-d');
            } elseif ($request->filter  === 'yearly') {
                // For yearly filter
                $startDate      = Carbon::now()->startOfYear()->format('Y-m-d');
                $endDate        = Carbon::now()->endOfYear()->format('Y-m-d');
            }

            $query  = DB::table('employees_leaves as el')
                ->join('employees as e', 'e.id', '=', 'el.emp_id')
                ->join('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
                ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                ->where('el.resort_id', $resort_id)
                ->whereIn('el.emp_id', $underEmp_id)
                ->where('el.status', 'Approved')
                ->whereDate('el.from_date', '<=', $endDate)
                ->whereDate('el.to_date', '>=', max($startDate, Carbon::today()->format('Y-m-d')));   // upcoming = not yet finished (mobile QA #8)

            // if ($isHOD) {
            //     $query->where('e.Dept_id', $dept_id);
            // }

            $data =  $query->select(
                'ra.id as emp_id',
                'ra.first_name',
                'ra.last_name',
                'ra.profile_picture',
                'rp.position_title as position',
                'lc.leave_type',
                'lc.color',
                'lc.color',
                'e.Emp_id',
                'el.id as leave_id',
                'el.from_date',
                'el.to_date',
                DB::raw("DATEDIFF(el.to_date, el.from_date) + 1 as total_days")
            )->get();


            $upcomingEmployeeLeave = $data->map(function ($employee) {
                $employee->profile_picture      = Common::getResortUserPicture($employee->emp_id);
                return $employee;
            });


            if ($upcomingEmployeeLeave->isEmpty()) {
                $response['status']         = false;
                $response['message']        = 'No Upcoming Employee Leave Found';
                $response['upcoming_employee_leave']  = [];
            } else {
                $response['status']         = true;
                $response['message']        = 'Upcoming Employee Leave';
                $response['upcoming_employee_leave']  = $upcomingEmployeeLeave->toArray();
            }

            return response()->json($response);
        } catch (\Exception $e) {
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function employeeLeaveRequestListHRHOD(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $user           = Auth::guard('api')->user();
            $resortId       = $user->resort_id;
            $employee       = $user->GetEmployee;
            $rank           = config('settings.Position_Rank');
            $current_rank   = $employee->rank ?? null;
            $available_rank = $rank[$current_rank] ?? '';
            $isHR           = ($available_rank === "HR");
            $isHOD          = ($available_rank === "HOD");

            if (!$resortId) {
                return response()->json(['success' => false, 'message' => 'Invalid organization ID.'], 403);
            }

            if ($request->filter        === 'weekly' || !$request->has('filter')) {
                // Default to weekly if filter is 'weekly' or no filter is provided
                $startDate      = Carbon::now()->startOfWeek(Carbon::SUNDAY)->format('Y-m-d');
                $endDate        = Carbon::now()->endOfWeek(Carbon::SATURDAY)->format('Y-m-d');
            } elseif ($request->filter  === 'monthly') {
                // For monthly filter
                $startDate      = Carbon::now()->startOfMonth()->format('Y-m-d');
                $endDate        = Carbon::now()->endOfMonth()->format('Y-m-d');
            } elseif ($request->filter  === 'yearly') {
                // For yearly filter
                $startDate      = Carbon::now()->startOfYear()->format('Y-m-d');
                $endDate        = Carbon::now()->endOfYear()->format('Y-m-d');
            }

            if ($request->has('year') && $request->has('month')) {
                // Use the provided year and month
                $year           = $request->year;
                $month          = $request->month;

                // Calculate the start and end dates for the specified or default month
                $startDate      = Carbon::create($year, $month, 1)->startOfMonth()->format('Y-m-d');
                $endDate        = Carbon::create($year, $month, 1)->endOfMonth()->format('Y-m-d');
            }

            if ($resortId) {
                $empId                  =   $employee->id;

                $leaveDetails           =   DB::table('employees_leaves as el')
                                            ->join('employees_leaves_status as els', 'els.leave_request_id', '=', 'el.id')
                                            ->join('employees as e', 'e.id', '=', 'el.emp_id') // Main employee
                                            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id') // Main employee admin details
                                            ->leftJoin('employees as delegated_emp', 'delegated_emp.id', '=', 'el.task_delegation') // Delegated employee
                                            ->leftJoin('resort_admins as ra_td', 'ra_td.id', '=', 'delegated_emp.Admin_Parent_id') // Task delegation admin details
                                            ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                                            ->join('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
                                            ->join('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
                                            ->where('el.resort_id', $resortId)
                                            ->whereBetween('el.from_date', [$startDate, $endDate]) // Filter by date range
                                            ->where('el.status', 'Pending')
                                            // ->where('els.status', 'Pending')
                                            ->where('els.approver_id', $empId);

                if ($isHOD) {
                    if ($request->dept_id) {
                        $leaveDetails->where('e.Dept_id', $request->dept_id);
                    }
                }

                // // Select the necessary fields
                $leaveDetails           =   $leaveDetails->select(
                                                'el.*',
                                                'e.Emp_id as employee_id',
                                                'e.rank',
                                                'els.approver_rank',
                                                'els.approver_id',
                                                // Main employee details
                                                'ra.id as admin_parent_id',
                                                'ra.first_name as employee_first_name',
                                                'ra.last_name as employee_last_name',
                                                'ra.profile_picture as employee_profile_picture',
                                                'rp.position_title as position',
                                                'rd.id as department_id',
                                                'rd.name as department',
                                                // Task delegation details
                                                'delegated_emp.Emp_id as task_delegation_emp_id',
                                                'ra_td.first_name as task_delegation_first_name',
                                                'ra_td.last_name as task_delegation_last_name',
                                                'ra_td.profile_picture as task_delegation_profile_picture',
                                                // Leave category details
                                                'lc.leave_type as leave_type',
                                                'lc.color'
                                            )->get();

                $baseUrl                =   url('/');

                // Group data by 'id'
                $leaveDetails       = $leaveDetails->groupBy('id')->map(function ($group) use ($empId) {


                    // Use the first record as the base
                    $base           = $group->first();
                    $baseUrl        = url('/');

                    // Collect approver details for the grouped records
                    $approveData    = EmployeeLeaveStatus::where('leave_request_id', $base->id)
                                        ->get()
                                        ->map(function ($empAppr) {
                                            $role = ucfirst(strtolower($empAppr->approver_rank ?? ''));
                                            $rank = config('settings.Position_Rank');
                                            $role = $rank[$role] ?? '';

                                            return [
                                                'approver_rank'     => $empAppr->approver_rank,
                                                'approver_id'       => $empAppr->approver_id,
                                                'status'            => $empAppr->status,
                                                'rank_type'         => $role,
                                            ];
                                        })->values();

                    // Add approve_data to the base record
                    $base->approve_data                 = $approveData;
                    // getResortUserPicture() needs the resort_admins.id
                    // (Admin_Parent_id) — employee_id here is e.Emp_id, the
                    // display CODE (e.g. "DR-20"), never a real id, so this
                    // always missed and fell back to the default picture.
                    $base->employee_profile_picture     = Common::getResortUserPicture($base->admin_parent_id);
                    $base->attachments                  = Common::resolveLeaveAttachmentUrl($base->attachments);
                    // Clear duplicate fields in the base record
                    unset($base->approver_rank, $base->approver_id);

                    foreach (Common::buildLeaveApprovalFlow($base->id, $empId) as $key => $value) {
                        $base->{$key} = $value;
                    }

                    return $base;
                })->values(); // Re-index the collection

                // Combined submissions (2 leave categories submitted together
                // via the combine feature) previously showed here as two
                // disconnected cards with no indication they belong together.
                // Group them into one entry — see Common::groupCombinedLeaves().
                $leaveDetails = self::markCombinedLeaves($leaveDetails);

                // Wave C inbox prioritisation (deterministic): score each leave, most urgent first inside each day and
                // days ordered by their most urgent leave.
                $leaveDetails = $leaveDetails->each(function ($l) {
                    $l->priority = \App\Services\Leave\LeaveInsights::priority($l);
                })->sortByDesc(fn ($l) => $l->priority['score'])->values();

                // Group the leave records by 'created_at' date (Access 'created_at' correctly as an object property)
                $groupedByDate = $leaveDetails->groupBy(function ($item) {
                    return \Carbon\Carbon::parse($item->created_at)->format('Y-m-d');
                });

                // Format the results with 'applied_on' as the key
                $formattedLeaveDetails          = [];
                foreach ($groupedByDate as $createdAt => $leaves) {
                    $formattedLeaveDetails[]    = [
                        'applied_on'            => $createdAt, // This will be the key
                        'leaves'                => $leaves,
                    ];
                }

                if (!$formattedLeaveDetails) {
                    return response()->json(['success' => false, 'message' => 'Leave details not found.'], 200);
                }
                $response['status'] = true;
                $response['message'] = 'Leave Details';
                $response['leave_request'] = $formattedLeaveDetails;

                return response()->json($response);
            }
        } catch (QueryException $qe) {
            \Log::emergency("File: " . $qe->getFile());
            \Log::emergency("Line: " . $qe->getLine());
            \Log::error("Database Query Error: " . $qe->getMessage());
            return response()->json(['success' => false, 'message' => 'A database error occurred. Please contact support.'], 500);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error("Error: " . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'An unexpected error occurred. Please try again later.'], 500);
        }
    }

    /** Flight-ticket tracking from the app: HR answers Yes/No for an employee's current Annual Leave cycle (editable within it). */
    public function saveAnnualLeaveTicket(Request $request)
    {
        $employee = Auth::guard('api')->user()?->GetEmployee;
        if (!$employee || !Common::isHR($employee)) {
            return response()->json(['success' => false, 'message' => 'Only HR can answer this.'], 403);
        }
        $request->validate(['employee_id' => ['required', 'integer'], 'company_provided' => ['required', 'boolean']]);
        $target = Employee::where('id', $request->employee_id)->where('resort_id', $employee->resort_id)->first();
        if (!$target) {
            return response()->json(['success' => false, 'message' => 'Employee not found.'], 404);
        }
        $state = Common::saveAnnualTicket($target, $request->boolean('company_provided'), Auth::guard('api')->id());
        return $state
            ? response()->json(['success' => true, 'message' => 'Ticket answer saved.', 'annual_ticket' => $state])
            : response()->json(['success' => false, 'message' => 'This employee has no joining date, so there is no leave cycle yet.'], 422);
    }

    public function leaveRequestViewHRHOD($leave_id)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $user           = Auth::guard('api')->user();
            $employee       = $user->GetEmployee;
            $emp_id         = $employee->id;
            $resortId       = $user->resort_id;
            $decodedId      = base64_decode($leave_id);

            $rankConfig      = config('settings.Position_Rank');
            $currentRank     = $employee->rank ?? null;
            $availableRank   = $rankConfig[$currentRank] ?? '';
            $isHOD           = ($availableRank === "HOD");

            if (!$leave_id || !base64_decode($leave_id, true)) {
                return response()->json(['success' => false, 'message' => 'Invalid or missing leave ID.'], 200);
            }

            if (!$resortId) {
                return response()->json(['success' => false, 'message' => 'Invalid organization ID.'], 200);
            }

            if ($resortId) {
                // Fetch the leave details for the specific leave ID
                $leave_details_query = DB::table('employees_leaves as el')
                    // ->join('employees_leaves_status as els', 'els.leave_request_id', '=', 'el.id')
                    ->join('employees as e', 'e.id', '=', 'el.emp_id') // Main employee
                    ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id') // Main employee admin details
                    ->leftJoin('employees as delegated_emp', 'delegated_emp.id', '=', 'el.task_delegation') // Delegated employee
                    ->leftJoin('resort_admins as ra_td', 'ra_td.id', '=', 'delegated_emp.Admin_Parent_id') // Task delegation admin details
                    ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                    ->join('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
                    ->join('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
                    ->leftJoin('employee_travel_passes as etp', 'etp.leave_request_id', '=', 'el.id') // Join for travel passes
                    ->leftJoin('resort_transportations as rt', 'rt.id', '=', 'etp.transportation') // Join for transportation options
                    ->where('el.id', $decodedId)
                    ->where('el.resort_id', $resortId);

                $leaveDetail = $leave_details_query->select(
                    'el.*',
                    'e.Emp_id as employee_id',
                    'e.rank',
                    'e.benefit_grid_level',
                    // Main employee details
                    'ra.id as admin_parent_id',
                    'ra.first_name as employee_first_name',
                    'ra.last_name as employee_last_name',
                    'ra.profile_picture as employee_profile_picture',
                    'rp.position_title as position',
                    'rd.name as department',
                    // Task delegation details
                    'delegated_emp.Emp_id as task_delegation_emp_id',
                    'ra_td.first_name as task_delegation_first_name',
                    'ra_td.last_name as task_delegation_last_name',
                    'ra_td.profile_picture as task_delegation_profile_picture',
                    // Leave category details
                    'lc.leave_type as leave_type',
                    'lc.color',
                    'etp.arrival_date as island_arrival_date',
                    'etp.arrival_time as island_arrival_time',
                    'etp.departure_date as island_departure_date',
                    'etp.departure_time as island_departure_time',
                    'etp.arrival_reason',
                    'etp.departure_reason',
                    DB::raw('JSON_ARRAYAGG(JSON_OBJECT(
                        "transportation_name", rt.transportation_option,
                        "transportation_id", rt.id,
                        "id", etp.id,
                        "arrival_date", etp.arrival_date,
                        "arrival_time", etp.arrival_time,
                        "departure_date", etp.departure_date,
                        "departure_time", etp.departure_time
                    )) as transportation_details')
                )->groupBy('el.id')->first();

                // Same gate as viewLeaveRequest(): owner, anyone in the approval chain, or HR/GM.
                if ($leaveDetail) {
                    $isOwner    = (int) $emp_id === (int) $leaveDetail->emp_id;
                    $isApprover = DB::table('employees_leaves_status')
                        ->where('leave_request_id', $decodedId)
                        ->where('approver_id', $emp_id)
                        ->exists();
                    if (!$isOwner && !$isApprover && !Common::hasFullDataAccess($employee)) {
                        return response()->json(['success' => false, 'message' => 'You are not authorized to view this leave.'], 403);
                    }
                }

                if ($isHOD) {
                    $from_date  = $leaveDetail->from_date;
                    $end_date   = $leaveDetail->to_date;

                    $alreadyEmpLeaveQuery = DB::table('employees_leaves as el')
                        ->join('employees as e', 'e.id', '=', 'el.emp_id') // Main employee
                        ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id') // Main employee admin details
                        ->where('e.resort_id', $resortId) // run-5 U2: was every resort's overlapping leave
                        ->where(function ($query) use ($from_date, $end_date) {
                            // Check if the leave period overlaps with the given date range
                            $query->whereBetween('el.from_date', [$from_date, $end_date])  // 'from_date' is within the range
                                ->orWhereBetween('el.to_date', [$from_date, $end_date])    // 'to_date' is within the range
                                ->orWhere(function ($subQuery) use ($from_date, $end_date) {
                                    // Handle the case where the leave period completely encompasses the given range
                                    $subQuery->where('el.from_date', '<=', $end_date)
                                        ->where('el.to_date', '>=', $from_date);
                                });
                        })
                        ->where('el.id', '!=', $leaveDetail->id)
                        ->select(
                            'e.id',
                            'e.Dept_id',
                            'e.Position_id',
                            'e.Emp_id as employee_id',
                            'e.rank',
                            'el.id as emp_leave_id',
                            'el.from_date',
                            'el.to_date',
                            'ra.first_name as employee_first_name',
                            'ra.last_name as employee_last_name'
                        )
                        ->get();
                }

                if ($leaveDetail) {
                    // Fetch total leave allocation for the employee
                    $emp_grade      = Common::resolveEmpGrade($resortId, $leaveDetail->rank, $leaveDetail->benefit_grid_level);
                    // Was missing a resort_id scope entirely — summed
                    // every resort's benefit grid at this emp_grade, not
                    // just this resort's, massively inflating the total
                    // (verified: 378 unscoped vs 139 scoped to resort 26
                    // for this exact employee/grade — 378 is the literal
                    // value this bug reported).
                    $benefit_grid   = DB::table('resort_benifit_grid as rbg')
                        ->join('resort_benefit_grid_child as rbgc', 'rbg.id', '=', 'rbgc.benefit_grid_id')
                        ->where('rbg.emp_grade', $emp_grade)
                        ->where('rbg.resort_id', $resortId)
                        ->get();

                    // Calculate total leaves taken by the employee for the current year
                    $currentYearStart   = Carbon::now()->startOfYear()->format('Y-m-d');
                    $currentYearEnd     = Carbon::now()->endOfYear()->format('Y-m-d');

                    // employees_leaves.emp_id is the numeric employees.id —
                    // $leaveDetail->employee_id is e.Emp_id, the display CODE
                    // (e.g. "DR-20"), never a real id, so this matched zero
                    // rows and leaves_taken silently reported 0 regardless
                    // of actual usage. el.emp_id (from el.* above) is the
                    // same numeric column already on this exact leave row.
                    $leavesTaken    = DB::table('employees_leaves')
                        ->where('emp_id', $leaveDetail->emp_id)
                        ->where('status', 'Approved')
                        ->where(function ($query) use ($currentYearStart, $currentYearEnd) {
                            $query->whereBetween('from_date', [$currentYearStart, $currentYearEnd])
                                ->orWhereBetween('to_date', [$currentYearStart, $currentYearEnd]);
                        })
                        ->sum('total_days');

                    // Total allocation (sum of all allocated days across leave categories)
                    $totalAllocation                        = $benefit_grid->sum('allocated_days');

                    // Attach leave balance information
                    $leaveDetail->total_leave_allocation    = $totalAllocation;
                    $leaveDetail->leaves_taken              = $leavesTaken;

                    // Update profile picture dynamically — getResortUserPicture()
                    // needs the resort_admins.id (Admin_Parent_id), not the
                    // employee display code.
                    $leaveDetail->employee_profile_picture  = Common::getResortUserPicture($leaveDetail->admin_parent_id);
                    // JSON_ARRAYAGG over the LEFT JOIN to employee_travel_passes
                    // still produces one array entry even when there's no
                    // matching travel pass (e.g. a plain Sick Leave with no
                    // island pass) — every field in that entry is just
                    // null, but a non-empty array made the app think there
                    // was real island-pass data to show. Collapse it to a
                    // genuinely empty array when the sole entry has no
                    // real travel pass id.
                    $transportationDetails                  = json_decode($leaveDetail->transportation_details, true) ?? [];
                    if (count($transportationDetails) === 1 && empty($transportationDetails[0]['id'])) {
                        $transportationDetails = [];
                    }
                    $leaveDetail->transportation_details    = $transportationDetails;
                    // $leaveDetail->island_pass               = json_decode($leaveDetail->island_pass, true);
                    $baseUrl                                = url('/');
                    $leaveDetail->attachments               = Common::resolveLeaveAttachmentUrl($leaveDetail->attachments);
                    // Flight-ticket tracking: HR answers for the employee's current cycle (POST resort/annual-leave-ticket); null otherwise.
                    $leaveDetail->annual_ticket              = Common::isHR($employee) && Common::isAnnualLeaveCategory($leaveDetail->leave_category_id)
                                                                    ? Common::annualTicketState(Employee::find($leaveDetail->emp_id)) : null;
                    // Wave C: deterministic risk signals + the stored 2-sentence AI brief (null until the queued job ran).
                    $leaveDetail->risk_card                  = ($leaveDetail->status ?? '') === 'Pending' && Common::moduleEnabled((int) $resortId, 'leave')
                                                                    ? \App\Services\Leave\LeaveInsights::riskCard(DB::table('employees_leaves')->where('resort_id', $resortId)->find($leaveDetail->id)) : null;

                    // Give the approver context in one call instead of
                    // requiring a second lookup for the leave this one
                    // extends — same enrichment viewLeaveRequest() already
                    // has for the employee's own view.
                    $leaveDetail->original_leave             = $leaveDetail->extends_leave_id
                                                                    ? DB::table('employees_leaves')
                                                                        ->where('id', $leaveDetail->extends_leave_id)
                                                                        ->where('resort_id', $resortId)
                                                                        ->select('id', 'from_date', 'to_date', 'total_days', 'status')
                                                                        ->first()
                                                                    : null;

                    // Combined submission (2 leave categories submitted together
                    // via the combine feature) — an approver opening this exact
                    // detail screen needs to see and act on BOTH categories, not
                    // just whichever one they happened to tap into. `flag` holds
                    // the PAIRED category's leave_category_id (see
                    // Common::groupCombinedLeaves()); the sibling could be on
                    // either side of that relationship depending on which half
                    // of the pair was opened. Common::findCombinedSibling()
                    // is the one disambiguated implementation of this lookup.
                    $combinedSiblingRow = Common::findCombinedSibling($leaveDetail);
                    $combinedSibling = $combinedSiblingRow
                        ? DB::table('employees_leaves as cl')
                            ->join('leave_categories as clc', 'clc.id', '=', 'cl.leave_category_id')
                            ->where('cl.id', $combinedSiblingRow->id)
                            ->select('cl.id', 'cl.from_date', 'cl.to_date', 'cl.total_days', 'cl.status', 'clc.leave_type', 'clc.color')
                            ->first()
                        : null;

                    // Day Off standing for the applicant — no per-category
                    // balance list exists on mobile for HOD/HR the way the
                    // web portal's Leave Details page has one, so surface
                    // it here on the one detail screen an approver actually
                    // opens.
                    $dayOffCategory = LeaveCategory::where('resort_id', $resortId)->where('leave_type', 'Day Off')->first();
                    $leaveDetail->day_off_balance = Common::getDayOffBalance($leaveDetail->emp_id, $resortId);
                    $leaveDetail->day_off_max = $dayOffCategory->carry_max ?? null;

                    $leaveDetail->is_combined = (bool) $combinedSibling;
                    if ($combinedSibling) {
                        $leaveDetail->components = [
                            [
                                'leave_type' => $leaveDetail->leave_type,
                                'from_date'  => $leaveDetail->from_date,
                                'to_date'    => $leaveDetail->to_date,
                                'total_days' => $leaveDetail->total_days,
                            ],
                            [
                                'leave_type' => $combinedSibling->leave_type,
                                'from_date'  => $combinedSibling->from_date,
                                'to_date'    => $combinedSibling->to_date,
                                'total_days' => $combinedSibling->total_days,
                            ],
                        ];
                        $leaveDetail->combined_total_days = (int) $leaveDetail->total_days + (int) $combinedSibling->total_days;
                    }
                    // $role                                   = ucfirst(strtolower($leaveDetail->approver_rank ?? ''));
                    // $rank                                   = config('settings.Position_Rank');
                    // $role                                   = $rank[$role] ?? '';
                    // $leaveDetail->rank_type                 = $role;

                    $approveData    = DB::table('employees_leaves_status as els')
                        ->where('els.leave_request_id', $leaveDetail->id)
                        ->select('els.approver_rank', 'els.approver_id', 'approved_at', 'status')
                        ->get();


                    // Map the approver_rank to rank type using the config
                    $rankConfig             =   config('settings.Position_Rank');
                    $approveData            =   $approveData->map(function ($item) use ($rankConfig) {
                        $item->rank_type    =   $rankConfig[$item->approver_rank] ?? 'Unknown';
                        return $item;
                    });

                    // Full chain, not filtered to the viewer's own row — a
                    // timeline needs every stage, and per-stage
                    // can_approve/can_reject (from approval_flow below)
                    // already tell the viewer whether THEY can act.
                    $leaveDetail->approve_data  =   $approveData->values();

                    foreach (Common::buildLeaveApprovalFlow($leaveDetail->id, $emp_id) as $key => $value) {
                        $leaveDetail->{$key} = $value;
                    }

                    if ($isHOD) {
                        $leaveDetail->already_emp_leave = $alreadyEmpLeaveQuery;
                    }
                }

                if (!$leaveDetail) {
                    return response()->json(['success' => false, 'message' => 'Leave details not found.'], 200);
                }

                $leaveDetail->travel_warnings        = \App\Services\Leave\LeaveTravelGate::stored($leaveDetail); // W2: for the approver
                $response['status']                  = true;
                $response['message']                 = 'Leave Details';
                $response['leave_request']           = $leaveDetail;

                return response()->json($response);
            }
        } catch (QueryException $qe) {
            \Log::emergency("File: " . $qe->getFile());
            \Log::emergency("Line: " . $qe->getLine());
            \Log::error("Database Query Error: " . $qe->getMessage());
            return response()->json(['success' => false, 'message' => 'A database error occurred. Please contact support.'], 500);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error("Error: " . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'An unexpected error occurred. Please try again later.'], 500);
        }
    }

    public function getUpcomingBirthdaysList(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $user       = Auth::guard('api')->user();
            $resortId   = $user->resort_id;

            // dob is stored "YYYY-MM-DD" (e.g. "1992-02-25"), not "d-m-Y" —
            // the old SUBSTRING(dob,1,5) pulled the year prefix ("1992-"),
            // and the regex/createFromFormat('d-m-Y', ...) below it expected
            // a completely different string shape. Both silently matched
            // nothing for every employee, on every date, at every resort —
            // Carbon::parse() reads the actual stored format natively.
            $today    = Carbon::today();
            $tomorrow = Carbon::tomorrow();

            $upcomingBirthdays = Employee::with(['resortAdmin', 'position', 'department'])
                ->where('resort_id', $resortId)
                ->whereNotNull('dob')
                ->where('dob', '!=', '')
                ->get()
                ->filter(function ($employee) {
                    return !empty($employee->dob) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $employee->dob);
                })
                ->map(function ($employee) {
                    $employee->profile_picture = Common::getResortUserPicture($employee->Admin_Parent_id);
                    $dob = Carbon::parse($employee->dob);
                    // Next occurrence of this birthday from today, so Dec->Jan
                    // wraparound sorts correctly instead of "12" > "01" as strings.
                    $nextOccurrence = Carbon::createFromDate(Carbon::today()->year, $dob->month, $dob->day);
                    if ($nextOccurrence->lt(Carbon::today()->startOfDay())) {
                        $nextOccurrence->addYear();
                    }
                    $employee->next_birthday   = $nextOccurrence->format('Y-m-d');
                    $employee->formatted_dob   = $dob->format('l M, d');
                    return $employee;
                })
                // Next 12 months only, matching the original window's intent.
                ->filter(function ($employee) {
                    return Carbon::parse($employee->next_birthday)->lte(Carbon::today()->addMonths(12));
                })
                ->sortBy('next_birthday')
                // run-5 U1: explicit fields only — the full employee/admin rows carried salary, passport, religion, grid.
                ->map(fn ($e) => (object) [
                    'id' => $e->id, 'Emp_id' => $e->Emp_id, 'Admin_Parent_id' => $e->Admin_Parent_id, 'Dept_id' => $e->Dept_id,
                    'Position_id' => $e->Position_id, 'profile_picture' => $e->profile_picture,
                    'next_birthday' => $e->next_birthday, 'formatted_dob' => $e->formatted_dob,
                    'department' => $e->department?->name,
                    'resort_admin' => $e->resortAdmin ? ['id' => $e->resortAdmin->id, 'first_name' => $e->resortAdmin->first_name, 'last_name' => $e->resortAdmin->last_name] : null,
                    'position' => $e->position ? ['id' => $e->position->id, 'position_title' => $e->position->position_title] : null,
                ])
                ->values();

            // Separate today's and tomorrow's birthdays
            $todayBirthdays = $upcomingBirthdays->filter(function ($employee) use ($today) {
                return $employee->next_birthday === $today->format('Y-m-d');
            });

            $tomorrowBirthdays = $upcomingBirthdays->filter(function ($employee) use ($tomorrow) {
                return $employee->next_birthday === $tomorrow->format('Y-m-d');
            });

            // Filter out remaining upcoming birthdays
            $remainingBirthdays = $upcomingBirthdays->filter(function ($employee) use ($today, $tomorrow) {
                return $employee->next_birthday !== $today->format('Y-m-d')
                    && $employee->next_birthday !== $tomorrow->format('Y-m-d');
            });


            $bithdayArray = [];
            $bithdayArray['todayBirthdays']     = $todayBirthdays->values(); // Reset keys
            $bithdayArray['tomorrowBirthdays']  = $tomorrowBirthdays->values(); // Reset keys
            $bithdayArray['remainingBirthdays'] = $remainingBirthdays->values(); // Reset keys


            $response['status']                     = true;
            $response['message']                    = 'Leave Details';
            $response['upcoming_birthday_list']     = $bithdayArray;

            return response()->json($response);
        } catch (QueryException $qe) {
            \Log::emergency("File: " . $qe->getFile());
            \Log::emergency("Line: " . $qe->getLine());
            \Log::error("Database Query Error: " . $qe->getMessage());
            return response()->json(['success' => false, 'message' => 'A database error occurred. Please contact support.'], 500);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error("Error: " . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'An unexpected error occurred. Please try again later.'], 500);
        }
        $page_title = "Upcoming Birthdays";
        return view('resorts.leaves.dashboard.upcoming_birthdays', compact(
            'page_title',
            'resort_id',
            'todayBirthdays',
            'tomorrowBirthdays',
            'remainingBirthdays',
            'today',
            'tomorrow'
        ));
    }

    public function leaveDashboardHOD()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $user           = Auth::guard('api')->user();
        $employee       = $user->GetEmployee;
        $resort_id      = $user->resort_id;
        $reporting_to   = $employee->reporting_to;
        $emp_id         = $employee->id;

        try {
            $rank               = config('settings.Position_Rank');
            $current_rank       = $employee->rank ?? null;
            $available_rank     = $rank[$current_rank] ?? '';
            $isHR               = ($available_rank === "HR");
            $isGM               = ($available_rank === "GM");
            $isHOD              = ($available_rank === "HOD");

            $leaveCounts            = $this->getLeaveCounts($resort_id, $isHR, $isGM, $reporting_to);
            $upcomingEmployeeLeave  = $this->getUpcomingEmployeeLeave($resort_id, $isHOD, $employee->Dept_id);
            $leaveRequest           = $this->getUpcomingLeaveRequest($resort_id, $emp_id, $available_rank,$employee->rank);
            $upcomingHolidays       = $this->getUpcomingHolidays($resort_id);
            $islandPassHOD          = $this->islandPassHOD($resort_id, $employee);
            $employeesOnLeaveToday  = $this->getEmployeesOnLeaveToday($resort_id, $isHOD, $employee->Dept_id);
            $upcomingBirthdays      = $this->upcomingBirthdays($resort_id, $isHOD ? $employee->Dept_id : null);
            $leaveData = [
                'total_applied_leaves'      => $leaveCounts['totalApplied'],
                'total_approved_leaves'     => $leaveCounts['totalApproved'],
                'total_rejected_leaves'     => $leaveCounts['totalRejected'],
                'total_pending_leaves'      => $leaveCounts['totalPending'],
                'employees_on_leave_today'  => $employeesOnLeaveToday,
                'upcoming_employee_leave'   => $upcomingEmployeeLeave,
                'leave_request'             => $leaveRequest,
                'island_pass'               => $islandPassHOD,
                'upcoming_holidays'         => $upcomingHolidays,
                'upcoming_birthdays'        => $upcomingBirthdays,
            ];

            return response()->json([
                'status' => true,
                'message' => 'HOD Leave Deshboard Details',
                'leave_detail' => $leaveData
            ]);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    private function islandPassHOD($resort_id, $employee)
    {
        $islandPassQuery    = DB::table('employee_travel_passes as etp')
            ->join('employees as e', 'e.id', '=', 'etp.employee_id') // Main employee
            ->join('employee_travel_pass_status as etps', 'etps.travel_pass_id', '=', 'etp.id')
            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id') // Main employee admin details
            ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
            ->join('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
            ->select(
                'etp.*',
                'e.Admin_Parent_id as Admin_Parent_id',
                'ra.first_name',
                'ra.last_name',
                'ra.profile_picture',
                'rp.position_title as position',
                'etps.approver_rank',
                'etps.approver_id',
                'etps.approved_at',
                'etps.status',
            )
            ->where('etp.resort_id', $resort_id) // Order by ID descending
            ->where('e.reporting_to', $employee->id)
            ->orderBy('etp.id', 'desc') // Order by ID descending
            ->first();

        if ($islandPassQuery) {
            $approveData = DB::table('employee_travel_pass_status as etps')
                ->where('etps.travel_pass_id', $islandPassQuery->id)
                ->select('etps.approver_rank', 'etps.approver_id', 'etps.status')
                ->get();

            // Map the approver_rank to rank type using the config
            $rankConfig = config('settings.Position_Rank');
            $approveData = $approveData->map(function ($item) use ($rankConfig) {
                $item->rank_type = $rankConfig[$item->approver_rank] ?? 'Unknown';
                return $item;
            });

            // Attach approve_data to the main island pass object
            $islandPassQuery->approve_data = $approveData;
            // employee_id here is etp.employee_id (via etp.*) — a real
            // employees.id, but still the wrong domain: getResortUserPicture()
            // needs resort_admins.id, which is Admin_Parent_id (already selected).
            $islandPassQuery->profile_picture    = Common::getResortUserPicture($islandPassQuery->Admin_Parent_id);
        }

        return $islandPassQuery;
    }

    public function islandPassViewHR(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $user           = Auth::guard('api')->user();
        $employee       = $user->GetEmployee;
        $resort_id      = $user->resort_id;
        $reporting_to   = $employee->reporting_to;
        $emp_id         = $employee->id;

        try {

            $islandPassQuery    = DB::table('employee_travel_passes as etp')
                ->join('employees as e', 'e.id', '=', 'etp.employee_id') // Main employee
                ->join('employee_travel_pass_status as etps', 'etps.travel_pass_id', '=', 'etp.id')
                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id') // Main employee admin details
                ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                ->join('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
                ->select(
                    'etp.*',
                    'e.Admin_Parent_id as Admin_Parent_id',
                    'ra.first_name',
                    'ra.last_name',
                    'ra.profile_picture',
                    'rp.position_title as position',
                    'etps.approver_rank',
                    'etps.approver_id',
                    'etps.approved_at',
                    // etp.* (selected above) already has its own `status`
                    // column (the parent pass's overall status) — without
                    // aliasing this, $item->status below silently read that
                    // instead of the per-stage status.
                    'etps.status as stage_status',
                )
                ->where('etp.resort_id', $resort_id) // was missing: HR saw every resort's passes
                ->when(($deptIds = Common::getScopedDepartmentIds($employee)) !== null, fn ($q) => $q->whereIn('e.Dept_id', $deptIds)) // run-5 P1: non-HR/GM HOD/EXCOM see own department
                ->orderBy('etp.id', 'desc') // Order by ID descending
                ->get();


            // Group data by 'id'
            $islandPassQuery  = $islandPassQuery->groupBy('id')->map(function ($group) use ($emp_id) {
                // Use the first record as the base
                $base           = $group->first();
                // Collect approver details for the grouped records
                $approveData    = $group->map(function ($item) {

                    $role           = ucfirst(strtolower($item->approver_rank ?? ''));
                    $rank           = config('settings.Position_Rank');
                    $role           = $rank[$role] ?? '';

                    return [
                        'approver_rank' => $item->approver_rank,
                        'approver_id'   => $item->approver_id,
                        'rank_type'     => $role,
                        'status'        => $item->stage_status,
                    ];
                })->unique()->values();

                // Add approve_data to the base record
                $base->approve_data     = $approveData;
                // Clear duplicate fields in the base record
                unset($base->approver_rank, $base->approver_id);
                $base->profile_picture  = Common::getResortUserPicture($base->Admin_Parent_id);

                // Built from its own independent, unfiltered stage query —
                // unlike approve_data above (which, on islandPassViewHOD,
                // only ever contains the viewer's own row because of that
                // method's approver_id-filtered join), this always reflects
                // the FULL chain regardless of how the base query is scoped.
                foreach (Common::buildIslandPassApprovalFlow($base->id, $emp_id) as $key => $value) {
                    $base->{$key} = $value;
                }

                return $base;
            })->values();

            return response()->json([
                'status'            => true,
                'message'           => 'Island Pass view',
                'island_view_hr'    => $islandPassQuery
            ]);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function islandPassViewHOD()
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $user           = Auth::guard('api')->user();
        $employee       = $user->GetEmployee;
        $resort_id      = $user->resort_id;
        $reporting_to   = $employee->reporting_to;
        $emp_id         = $employee->id;

        try {

            $islandPassQuery    = DB::table('employee_travel_passes as etp')
                ->join('employees as e', 'e.id', '=', 'etp.employee_id') // Main employee
                ->join('employee_travel_pass_status as etps', 'etps.travel_pass_id', '=', 'etp.id')
                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id') // Main employee admin details
                ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                ->join('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
                ->select(
                    'etp.*',
                    'e.Admin_Parent_id as Admin_Parent_id',
                    'ra.first_name',
                    'ra.last_name',
                    'ra.profile_picture',
                    'rp.position_title as position',
                    'etps.approver_rank',
                    'etps.approver_id',
                    'etps.approved_at',
                    // etp.* (selected above) already has its own `status`
                    // column (the parent pass's overall status) — without
                    // aliasing this, $item->status below silently read that
                    // instead of the per-stage status.
                    'etps.status as stage_status',
                )
                ->where('etp.resort_id', $resort_id)
                // Approvers are assigned per-pass in employee_travel_pass_status
                // (department+rank lookup at submission time — see
                // EmployeeTravelPassStatus::create() above), which does NOT
                // guarantee the requesting employee's reporting_to points at
                // this HOD. Filtering by reporting_to silently hid passes
                // this HOD was actually assigned to approve.
                ->where('etps.approver_id', $employee->id)
                ->orderBy('etp.id', 'desc') // Order by ID descending
                ->get();

            // Group data by 'id'
            $islandPassQuery  = $islandPassQuery->groupBy('id')->map(function ($group) use ($emp_id) {
                // Use the first record as the base
                $base           = $group->first();
                // Collect approver details for the grouped records
                $approveData    = $group->map(function ($item) {

                    $role           = ucfirst(strtolower($item->approver_rank ?? ''));
                    $rank           = config('settings.Position_Rank');
                    $role           = $rank[$role] ?? '';

                    return [
                        'approver_rank' => $item->approver_rank,
                        'approver_id'   => $item->approver_id,
                        'rank_type'     => $role,
                        'status'        => $item->stage_status,
                    ];
                })->unique()->values();

                // Add approve_data to the base record
                $base->approve_data     = $approveData;
                // Clear duplicate fields in the base record
                unset($base->approver_rank, $base->approver_id);
                $base->profile_picture  = Common::getResortUserPicture($base->Admin_Parent_id);

                // Built from its own independent, unfiltered stage query —
                // unlike approve_data above (which, on islandPassViewHOD,
                // only ever contains the viewer's own row because of that
                // method's approver_id-filtered join), this always reflects
                // the FULL chain regardless of how the base query is scoped.
                foreach (Common::buildIslandPassApprovalFlow($base->id, $emp_id) as $key => $value) {
                    $base->{$key} = $value;
                }

                return $base;
            })->values();

            return response()->json([
                'status'            => true,
                'message'           => 'Island Pass view',
                'island_view_hod'   => $islandPassQuery
            ]);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function islandPassRequestViewHODAndHR($pass_id)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $user           = Auth::guard('api')->user();
        $employee       = $user->GetEmployee;
        $resort_id      = $user->resort_id;
        $reporting_to   = $employee->reporting_to;
        $emp_id         = $employee->id;
        $pass_id        = base64_decode($pass_id);

        try {

            $islandPassRequestView    = DB::table('employee_travel_passes as etp')
                ->join('employees as e', 'e.id', '=', 'etp.employee_id') // Main employee
                ->join('employee_travel_pass_status as etps', 'etps.travel_pass_id', '=', 'etp.id')
                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id') // Main employee admin details
                ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                ->join('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
                ->select(
                    'etp.*',
                    'e.Admin_Parent_id as Admin_Parent_id',
                    'ra.first_name',
                    'ra.last_name',
                    'ra.profile_picture',
                    'rp.position_title as position',
                    'etps.approver_rank',
                    'etps.approver_id',
                    'etps.approved_at',
                    // etp.* (selected above) already has its own `status`
                    // column (the parent pass's overall status) — without
                    // aliasing this, $item->status below silently read that
                    // instead of the per-stage status.
                    'etps.status as stage_status',
                )
                ->where('etp.resort_id', $resort_id)
                // Same fix as islandPassViewHOD() above — approver_id (from
                // employee_travel_pass_status, department+rank assigned at
                // submission time) is the real source of "am I an approver
                // for this pass", not the employee's reporting_to.
                ->where('etps.approver_id', $employee->id)
                ->where('etp.id', $pass_id) // Order by ID descending
                ->orderBy('etp.id', 'desc') // Order by ID descending
                ->first();

            if ($islandPassRequestView) {
                $approveData    = DB::table('employee_travel_pass_status as etps')
                    ->where('etps.travel_pass_id', $islandPassRequestView->id)
                    ->select('etps.approver_rank', 'etps.approver_id')
                    ->get();

                // Map the approver_rank to rank type using the config
                $rankConfig     = config('settings.Position_Rank');
                $approveData    = $approveData->map(function ($item) use ($rankConfig) {
                    $item->rank_type = $rankConfig[$item->approver_rank] ?? 'Unknown';
                    return $item;
                });

                // Attach approve_data to the main island pass object
                $islandPassRequestView->approve_data = $approveData;
            }

            return response()->json([
                'status'                        => true,
                'message'                       => 'Island Pass Request view',
                'island_pass_request_view'      => $islandPassRequestView
            ]);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function handleLeaveAction(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'leave_id'                                  => 'required',
            'action'                                    => 'required',
            'reason'                                    => 'required_if:action,Rejected',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {
            $leaveId                                    =   $request->input('leave_id');
            $action                                     =   $request->input('action'); // Approve or Reject
            $comments                                   =   $request->input('reason', null); // Optional comments
            $user                                       =   Auth::guard('api')->user();
            $employee                                   =   $user->GetEmployee;
            $currentApproverId                          =   $employee->id; // Assuming the logged-in user is the approver
            $leave                                      =   EmployeeLeave::where('resort_id', $user->resort_id)->find($leaveId); // L-05: tenant scope

            if (!$leave) {
                return response()->json([
                    'status'                            => false,
                    'message'                           =>  'Leave request not found.',
                ], 200);
            }

            // Already finalized (e.g. a retried/duplicate submit after an earlier
            // successful approve) — no pending stage is left, so $lastStatus below
            // would be null and crash on ->approver_rank. Same guard the web
            // portal's handleLeaveAction already has.
            if (in_array($leave->status, ['Approved', 'Rejected'])) {
                return response()->json([
                    'status'                            => false,
                    'message'                           => 'This leave request is already ' . $leave->status . '.',
                ], 200);
            }

            // Check if the current approver is authorized to take action
            $lastStatus                                 =   EmployeeLeaveStatus::where('leave_request_id', $leaveId)
                                                                ->where('status', 'Pending')
                                                                ->orderBy('id')
                                                                ->first();

            if (!$lastStatus) {
                // A pending leave with no approval steps (created before its chain was built) can't be approved here.
                return response()->json([
                    'status'                            =>  false,
                    'success'                           =>  false,
                    'message'                           =>  'This leave request has no approval steps. Please ask HR to review it.',
                ], 200);
            }

            $rankConfig                                 =   config('settings.Position_Rank');
            $currentApproverRank                        =   array_key_exists($employee->rank, $rankConfig) ? $rankConfig[$employee->rank] : '';
            $lastApproverRank                           =   array_key_exists($lastStatus->approver_rank, $rankConfig) ? $rankConfig[$lastStatus->approver_rank] : '';
            $actionname                                 =   ($action == "Rejected") ? "reject" : "approve";

            // A7: HR acts on a clinic step whose clinic staff cannot sign in.
            $isClinicOverride                           =   $lastStatus->approver_id != $currentApproverId
                                                            && Common::canOverrideClinicStep($lastStatus, (int) $currentApproverId, (int) $user->resort_id);

            if ($lastStatus && $lastStatus->approver_id != $currentApproverId && !$isClinicOverride) {
                return response()->json(array_merge([
                    'status'                            =>  false,
                    'message'                           =>  "You cannot $actionname this request. The request must first be approved by the $lastApproverRank.",
                ], Common::buildLeaveApprovalFlow($leaveId, $currentApproverId)), 200);
            }

            // Leave requests are never downloaded/emailed as a PDF, so
            // there's nowhere for a signature to appear — no gate here.
            // (Island Pass shares this same handler/code path and was
            // never in scope either.) employees_leaves_status's
            // signature_img/signature_name/signed_at columns stay
            // unused/nullable — not written to from this path anymore.
            EmployeeLeaveStatus::where('leave_request_id', $leave->id)
                ->when($isClinicOverride, fn ($q) => $q->where('id', $lastStatus->id), fn ($q) => $q->where('approver_id', $currentApproverId))
                ->update(array_filter([
                'leave_request_id'                      =>  $leave->id,
                'approver_id'                           =>  $isClinicOverride ? null : $currentApproverId, // the clinic row keeps its approver
                'status'                                =>  $action,
                'comments'                              =>  $isClinicOverride ? trim(($comments ?? '') . ' (Acted by HR: clinic staff unavailable)') : $comments, // Save comments if provided
                'approved_at'                           =>  now(),
            ], fn($v) => $v !== null));

                $empName            =   Employee::join('resort_admins as ra','ra.id','=','employees.Admin_Parent_id')
                                            ->where('employees.id', $leave->emp_id)
                                            ->select('ra.first_name', 'ra.last_name')
                                            ->first();

                $role               =   ucfirst(strtolower($user->GetEmployee->rank ?? ''));
                $rank               =   config('settings.Position_Rank');
                $role               =   $rank[$role] ?? '';

                    // Send In App Notification to each approver
                    Common::sendMobileNotification(
                        $user->resort_id,
                        2,
                        null,
                        null,
                        'Leave Request',
                        $empName->first_name . ' ' . $empName->last_name . ' Your leave request from '.$action . ' by '.$role,
                        'Leave',
                        [$leave->emp_id],
                        $leave->id,
                        false,
                        'leave-' . strtolower($action),
                    );


            // $employeeLeaveStatus    = EmployeeLeaveStatus::where('leave_request_id' , $leave->id)->where('status','Approved')->get();

            // Approved once no stage is left Pending — a clinic stage's
            // comment-only "reject" (rank 12) must not block the leave forever.
            $allApproved                                =   $action === 'Approved'
                                                            && EmployeeLeaveStatus::where('leave_request_id', $leave->id)
                                                                ->where('status', 'Pending')
                                                                ->doesntExist();
            if ($allApproved) {
                EmployeeLeave::where('id', $leave->id)->update(['status' => $action]);
            }

            if ($action == 'Approved') {

                // HR/GM shortcut-approve stays on the legacy chain; a
                // configured chain runs every step it was given.
                if (($lastStatus->approver_rank == 3 || $lastStatus->approver_rank == 8)
                    && !ApprovalChainResolver::usesSteps((int) $leave->resort_id, 'leave')) {
                    $leave->status                      =   "Approved";
                    $leave->save();

                    // Send In App Notification to each approver
                    Common::sendMobileNotification(
                        $user->resort_id,
                        2,
                        null,
                        null,
                        'Leave Request',
                        $empName->first_name . ' ' . $empName->last_name . ' Your leave request from ' . Common::formatDate($leave->from_date) . ' to ' . Common::formatDate($leave->to_date) . ' has been ' . $action . '.',
                        'Leave',
                        [$leave->emp_id],
                        $leave->id,
                        false,
                        'leave-approved',
                    );
                }

                // Tell the next approver in the chain their action is now due —
                // port of BoardingPassController.php's identical
                // "advance the chain" pattern (its handleTravelPassAction
                // equivalent), which this method never had: it only ever
                // notified the applicant, never the next pending approver.
                // Lowest id = the next step (same order the gate above and
                // Common::leavesAwaitingApprover use); 'desc' picked the last one.
                $nextPendingStatus                      =   EmployeeLeaveStatus::where('leave_request_id', $leave->id)
                                                                ->where('status', 'Pending')
                                                                ->orderBy('id')
                                                                ->first();
                if ($nextPendingStatus && $nextPendingStatus->approver_id) {
                    Common::sendMobileNotification(
                        $user->resort_id,
                        2,
                        null,
                        null,
                        'Leave Approval Required',
                        'A leave request is awaiting your approval.',
                        'Leave',
                        [$nextPendingStatus->approver_id],
                        $leave->id,
                        false,
                        'leave-approval-required',
                    );
                }

                \App\Services\Leave\LeaveTravelGate::onApproved($leave->fresh()); // W2: renewal task once fully approved

                return response()->json(array_merge([
                    'status'                            =>  true,
                    'message'                           =>  'Leave approved successfully.',
                ], Common::buildLeaveApprovalFlow($leave->id, $currentApproverId)));

            } else if ($action === 'Rejected') {

                if($employee->rank != 12 && !$isClinicOverride) // a clinic step never rejects the leave, whoever acts on it
                {
                    $leave->status                          =   "Rejected";
                    $leave->save();
                }
                elseif (ApprovalChainResolver::usesSteps((int) $leave->resort_id, 'leave')
                    && ($nextApproverId = EmployeeLeaveStatus::where('leave_request_id', $leave->id)->where('status', 'Pending')->orderBy('id')->value('approver_id')))
                {
                    // Clinic comment: the chain moves on, and a configured
                    // chain only tells each approver when it is their turn.
                    Common::sendMobileNotification(
                        $user->resort_id, 2, null, null,
                        'Leave Approval Required',
                        'A leave request is awaiting your approval.',
                        'Leave',
                        [$nextApproverId],
                        $leave->id,
                        false,
                        'leave-approval-required',
                    );
                }

                // Send In App Notification to each approver
                Common::sendMobileNotification(
                    $user->resort_id,
                    2,
                    null,
                    null,
                    'Leave Request',
                    $empName->first_name . ' ' . $empName->last_name . ' Your leave request from ' . Common::formatDate($leave->from_date) . ' to ' . Common::formatDate($leave->to_date) . ' has been ' . $action . '.',
                    'Leave',
                    [$leave->emp_id],
                    $leave->id,
                    false,
                    'leave-rejected',
                );

                return response()->json(array_merge([
                    'status'                            =>  true,
                    'message'                           =>  'Leave Rejected.',
                ], Common::buildLeaveApprovalFlow($leave->id, $currentApproverId)), 200);
            } else {
                return response()->json(array_merge([
                    'status'                            =>  false,
                    'message'                           =>  'Invalid action.',
                ], Common::buildLeaveApprovalFlow($leaveId, $currentApproverId)), 200);
            }
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    private function processLeaveWithHolidayCheck($resortId, $employeeId, $fromDate, $toDate,$type)
    {
        // Convert string dates to Carbon if needed
        $startDate                                      =   $fromDate instanceof Carbon ? $fromDate : Carbon::parse($fromDate);
        $endDate                                        =   $toDate instanceof Carbon ? $toDate : Carbon::parse($toDate);

        try {
            if($type == 'LeaveOverlapHoliday')
            {
                // Get all holidays within the date range
                $holidays                                       =   ResortHoliday::select([
                                                                    'resortholidays.id',
                                                                    'resortholidays.PublicHolidaydate as date',
                                                                    'resortholidays.PublicHolidayName as title',
                                                                ])
                                                                ->where('resort_id', $resortId)
                                                                ->whereRaw("DATE(PublicHolidaydate) BETWEEN ? AND ?", [
                                                                    $startDate->format('Y-m-d'),
                                                                    $endDate->format('Y-m-d')
                                                                ])
                                                                ->get();

                // If holidays exist within the leave period, record each as a compliance breach
                if ($holidays->isNotEmpty()) {
                    $employee                                   =   Employee::find($employeeId);

                    foreach ($holidays as $holiday) {
                        // Create compliance record for each holiday day that overlaps with leave
                        Compliance::create([
                            'resort_id'                         =>  $resortId,
                            'employee_id'                       =>  $employeeId,
                            'module_name'                       =>  'Leave',
                            'compliance_breached_name'          =>  'Leave taken on holiday',
                            'description'                       =>  'In leave request ' .  $startDate->format('Y-m-d') . ' to ' . $endDate->format('Y-m-d') . ', the ' . $holiday->title . ' on ' . $holiday->date . ' has been included in the leave.',
                            'reported_on'                       =>  Carbon::now(),
                            'status'                            =>  'Breached',
                        ]);
                    }
                }

                return $holidays;
            }

            if($type == 'CheckEmployeeNoticePeriod')
            {
                // Get all holidays within the date range
                $employeeResignation                        =   EmployeeResignation::select('id','employee_id')
                                                                    ->where('resort_id', $resortId)
                                                                    ->where('employee_id', $employeeId)
                                                                    ->where('status', 'Approved')
                                                                    ->first();
                if($employeeResignation) {
                    Compliance::create([
                        'resort_id'                         =>  $resortId,
                        'employee_id'                       =>  $employeeId,
                        'module_name'                       =>  'Resignation',
                        'compliance_breached_name'          =>  'Leave taken on notice period',
                        'description'                       =>  'In leave request ' .  $startDate->format('Y-m-d') . ' to ' . $endDate->format('Y-m-d') . ', the employee has taken leave during their notice period.',
                        'reported_on'                       =>  Carbon::now(),
                        'status'                            =>  'Breached',
                    ]);

                    return $employeeResignation;
                }
            }
            return null;
        } catch (\Exception $e) {
            \Log::error("Error in processLeaveWithHolidayCheck: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Marks each item in a leave-list collection with is_combined/components/
     * combined_total_days for the mobile approver views (list, dashboard),
     * grouping the flagged half of a combined submission into its sibling
     * instead of leaving it as a second, disconnected card. See
     * Common::groupCombinedLeaves() for the flag contract; each row here
     * must already carry id, flag, leave_category_id, emp_id, resort_id and
     * total_days.
     */
    private static function markCombinedLeaves($leaves)
    {
        return Common::groupCombinedLeaves($leaves)->map(function ($leave) {
            $siblings = $leave->combined_siblings ?? [];
            $leave->is_combined = !empty($siblings);
            if ($leave->is_combined) {
                $components = collect($siblings)->push($leave)->map(function ($row) {
                    return [
                        'leave_type' => $row->leave_category ?? $row->leave_type ?? null,
                        'from_date'  => $row->from_date,
                        'to_date'    => $row->to_date,
                        'total_days' => $row->total_days,
                    ];
                })->values()->all();
                $leave->components = $components;
                $leave->combined_total_days = collect($components)->sum('total_days');
            }
            unset($leave->combined_siblings);
            return $leave;
        })->values();
    }

    // resolveLeaveAttachmentUrl() moved to Common.php (L-07) — web
    // LeaveController needs the same logic now that both sides write the
    // StorageHelper-backed {Filename,Child_id} shape.
}

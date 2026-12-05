<?php
namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Employee; // Ensure you import your model
use App\Models\ResortBenifitGrid;
use App\Models\ResortBenifitGridChild;
use App\Models\EmployeeLeave;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Helpers\Common;
use Carbon\Carbon;
use DB;

class EmployeeController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth:api'); // This will protect all methods in this controller
    }

    public function getEmployees($resortId)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            // $resortId was trusted directly from the URL with no
            // cross-check — any authenticated user could pull any other
            // resort's employee/leave-benefit data by changing this path
            // segment. The caller's own resort is the only trustworthy
            // source; the path param is kept only because the route/view
            // still passes one, but it's never used below this point.
            $user           = Auth::guard('api')->user();
            $resortId       = $user->resort_id;
            $employee       = $user->GetEmployee;

            // Audit run-4: the list doubles as the calendar-event invitee
            // picker (createEvent has no rank gate), so every employee keeps
            // the resort-wide name list — but leave balances and personal
            // fields (religion, gender, grade, joining date) are only filled
            // in for the employees the caller may see per invariant #5:
            // HR/GM all, HOD/EXCOM own department, MGR/SUP their reports,
            // everyone else only themselves.
            $visibleIds = $this->leaveVisibleIds($employee, $resortId);

            $employeesAndLeaveData      = DB::table('employees as e')
                                        ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                                        ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                                        ->join('resort_departments as rd', 'rd.id', '=', 'e.Dept_id')
                                        // Left join: an employee with no / a missing division still lists.
                                        ->leftJoin('resort_divisions as rdv', function ($j) {
                                            $j->on('rdv.id', '=', 'e.division_id')->on('rdv.resort_id', '=', 'e.resort_id');
                                        })
                                        ->where('e.resort_id', $resortId);
                $employeesAndLeaveData = $employeesAndLeaveData->where('e.deleted_at', null)
                ->select(
                    'ra.id',
                    // 'emp_id' is employees.id (the primary key) — kept as-is,
                    // it's the id every subsequent mobile call (leave-add,
                    // task-action, etc.) actually needs and this convention
                    // is used across the app. 'employee_code' is new: the
                    // real human-readable Employee ID (e.g. "DR-15") the
                    // ticket asked for — was missing from this response
                    // entirely, so the UI had nothing to show but the
                    // technical id.
                    'e.id as emp_id',
                    'e.Emp_id as employee_code',
                    'e.resort_id',
                    'e.rank',
                    'e.religion',
                    'e.benefit_grid_level',
                    'e.joining_date',
                    'ra.first_name as employee_first_name',
                    'ra.last_name as employee_last_name',
                    'ra.profile_picture as employee_profile_picture',
                    'ra.gender',
                    'rp.position_title as position',
                    'rd.name as department',
                    'rdv.name as division',
                    'e.nationality',
                )->get();

                // This year's approved leave days per employee and category, one query for the whole list
                // (same filter as employeeLeaveCounts(), which ran once per employee per category).
                $yearStart = Carbon::now()->startOfYear()->startOfMonth()->format('Y-m-d');
                $yearEnd   = Carbon::now()->endOfYear()->endOfMonth()->format('Y-m-d');
                $usedDays  = EmployeeLeave::whereIn('emp_id', $employeesAndLeaveData->pluck('emp_id'))
                    ->where('status', 'Approved')
                    ->where(function ($query) use ($yearStart, $yearEnd) {
                        $query->whereBetween('from_date', [$yearStart, $yearEnd])
                              ->orWhereBetween('to_date', [$yearStart, $yearEnd]);
                    })
                    ->groupBy('emp_id', 'leave_category_id')
                    ->selectRaw('emp_id, leave_category_id, sum(total_days) as days')
                    ->toBase()->get()
                    ->keyBy(fn ($r) => $r->emp_id . ':' . $r->leave_category_id);

                $leaveData = [];
                foreach ($employeesAndLeaveData as $key => $value) {

                    $value->employee_profile_picture = Common::getResortUserPicture($value->id);

                    // Mobile 5 Dec: gender is "male"/"female" or null; local = Maldivian nationality.
                    $g = strtolower(trim((string) $value->gender));
                    $value->gender = in_array($g, ['male', 'female'], true) ? $g : null;
                    $nat = trim((string) $value->nationality);
                    $value->nationality = $nat === '' ? null : $value->nationality;
                    $value->is_local = $nat === '' ? null : strcasecmp(preg_replace('/\s+/', '', $nat), 'Maldivian') === 0;

                    if ($visibleIds !== null && !in_array((int) $value->emp_id, $visibleIds, true)) {
                        // division stays (org fact, like department/position); nationality is personal.
                        foreach (['rank', 'religion', 'benefit_grid_level', 'joining_date', 'gender', 'nationality', 'is_local'] as $field) {
                            $value->$field = null;
                        }
                        $value->rank_type = null;
                        $leaveData[] = [
                            'total_allocated_days' => null,
                            'total_available_days' => null,
                            'employee'             => $value,
                        ];
                        continue;
                    }

                    // Use fields already fetched in the join above — the previous
                    // re-query by Admin_Parent_id could return null for an
                    // orphaned/soft-deleted employee row and crash with
                    // "Attempt to read property on null" (PHP warnings are
                    // promoted to ErrorException here), producing the 500s
                    // reported on /resort/employees/{resort_id}.
                    $emp_id = $value->emp_id;

                    $gender         = $value->gender;
                    $religion       = $value->religion;

                    if($religion == "1"){
                        $religion = "muslim";
                    }

                    $rank      = $value->rank;
                    $emp_grade = Common::resolveEmpGrade($resortId, $rank, $value->benefit_grid_level);

                    $benefit_grid = ResortBenifitGrid::where('emp_grade', $emp_grade)
                                                    ->where('resort_id', $resortId)
                                                    ->where('status', 'active') // Ensure to check for active status
                                                    ->first();

                        $leave_categories = ResortBenifitGridChild::select(
                            'resort_benefit_grid_child.*',
                                        'lc.leave_type',
                                        'lc.color',
                                        'lc.leave_category',
                                        'lc.combine_with_other','lc.id as leave_cat_id'
                                    )
                                    ->join('leave_categories as lc', 'lc.id', '=', 'resort_benefit_grid_child.leave_cat_id')
                                    ->leftJoin('employees_leaves as el', 'el.leave_category_id', '=', 'lc.id')
                                    // resort_benefit_grid_child.rank stores the employee RANK the
                                    // row was saved under, not the grid's emp_grade — filtering by
                                    // $emp_grade matched only by coincidence. benefit_grid_id scopes
                                    // to the one grid resolveEmpGrade actually picked, since multiple
                                    // grids can share a rank.
                                    ->where('resort_benefit_grid_child.rank', $rank)
                                    ->where('resort_benefit_grid_child.benefit_grid_id', $benefit_grid->id ?? null)
                                    ->where('lc.resort_id', $resortId)
                                    ->where(function ($query) use ($religion,$gender) {
                                            $query->where('resort_benefit_grid_child.eligible_emp_type', $gender)
                                                ->orWhere('resort_benefit_grid_child.eligible_emp_type', 'all');
                                            if ($religion == 'muslim') {
                                                $query->orWhere('resort_benefit_grid_child.eligible_emp_type', $religion);
                                            }

                                        })
                                    ->groupBy('resort_benefit_grid_child.id')
                                    ->get()
                                    ->map(function ($i) use ($emp_id, $usedDays) {
                                        $i->combine_with_other = isset($i->combine_with_other) ? $i->combine_with_other : 0;
                                        $i->leave_category = isset($i->leave_category) && $i->leave_category != "" ? $i->leave_category : 0;
                                        $i->ThisYearOfused_days = $usedDays->get($emp_id . ':' . $i->leave_cat_id)?->days ?: 0;
                                        return $i;
                        });


                        $role                               = ucfirst(strtolower($value->rank ?? ''));
                        $rank                               = config('settings.Position_Rank');
                        $role                               = $rank[$role] ?? ''; // Fallback if rank is not in the config
                        $value->rank_type                   = $role;

                        $totalAllocatedDays        = collect($leave_categories)->sum('allocated_days');
                        $thisYearOfused_days       = collect($leave_categories)->sum('ThisYearOfused_days');

                        $leaveData[]               = [
                            'total_allocated_days' => $totalAllocatedDays,
                            'total_available_days' => $thisYearOfused_days,
                            'employee'             => $value, // Include employee data here
                        ];
                }

            $response['success']            =   true;
            $response['status']             =   true;
            $response['message']            =   'Employee list fetched successfully';
            $response['employee_data']       =   $leaveData;
            return response()->json($response);
        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'An unexpected error occurred. Please try again.'], 500);
        }
    }

    public function getEmployeesLeaves($emp_id)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $user           = Auth::guard('api')->user();
            $resortId       = $user->resort_id;

            // $emp_id is a raw path param — the caller's own resort_id was
            // fetched above but never actually checked against this
            // target employee, so any authenticated user could view any
            // other resort's employee's name/leave-balance breakdown by
            // changing the id in the URL.
            $profile        =   Employee::join('resort_admins', 'employees.Admin_Parent_id', '=', 'resort_admins.id')
                                    ->where('employees.id', $emp_id)
                                    ->where('employees.resort_id', $resortId)
                                    ->select('employees.*','resort_admins.first_name','resort_admins.last_name','resort_admins.profile_picture')
                                    ->first();
            if (!$profile) {
                return response()->json(['success' => false, 'message' => 'Employee not found.'], 404);
            }
            // Audit run-4: same visibility as getEmployees() — any employee
            // of the resort could read anyone's leave breakdown.
            $visibleIds = $this->leaveVisibleIds($user->GetEmployee, $resortId);
            if ($visibleIds !== null && !in_array((int) $profile->id, $visibleIds, true)) {
                return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
            }
            $gender         = $profile->gender;
            $religion       = $profile->religion;

            if($religion == "1"){
                $religion   = "muslim";
            }

            $rank           = $profile->rank;
            $emp_grade = Common::resolveEmpGrade($resortId, $rank, $profile->benefit_grid_level);

                $benefit_grid = ResortBenifitGrid::where('emp_grade', $emp_grade)
                ->where('resort_id', $resortId)
                ->where('status', 'active') // Ensure to check for active status
                ->first();

             $leave_categories = ResortBenifitGridChild::select(
                'resort_benefit_grid_child.*',
                            'lc.leave_type',
                            'lc.color',
                            'lc.leave_category',
                            'lc.combine_with_other','lc.id as leave_cat_id'
                        )
                        ->join('leave_categories as lc', 'lc.id', '=', 'resort_benefit_grid_child.leave_cat_id')
                        ->leftJoin('employees_leaves as el', 'el.leave_category_id', '=', 'lc.id')
                        // resort_benefit_grid_child.rank stores the employee RANK the
                        // row was saved under, not the grid's emp_grade — filtering by
                        // $emp_grade matched only by coincidence. benefit_grid_id scopes
                        // to the one grid resolveEmpGrade actually picked, since multiple
                        // grids can share a rank.
                        ->where('resort_benefit_grid_child.rank', $rank)
                        ->where('resort_benefit_grid_child.benefit_grid_id', $benefit_grid->id ?? null)
                        ->where('lc.resort_id', $resortId)
                        ->where(function ($query) use ($religion,$gender) {
                                $query->where('resort_benefit_grid_child.eligible_emp_type', $gender)
                                    ->orWhere('resort_benefit_grid_child.eligible_emp_type', 'all');
                                if ($religion == 'muslim') {
                                    $query->orWhere('resort_benefit_grid_child.eligible_emp_type', $religion);
                                }
                            })
                        ->groupBy('resort_benefit_grid_child.id')
                        ->get()
                        ->map(function ($i) use ($emp_id) {
                            $i->combine_with_other = isset($i->combine_with_other) ? $i->combine_with_other : 0;
                            $i->leave_category = isset($i->leave_category) && $i->leave_category != "" ? $i->leave_category : 0;
                            $i->ThisYearOfused_days = $this->getLeaveCount($emp_id, $i->leave_cat_id);
                            return $i;
            });


                $totalAllocatedDays                     = collect($leave_categories)->sum('allocated_days');
                $thisYearOfused_days                    = collect($leave_categories)->sum('ThisYearOfused_days');
                $leaveData['leave_balances']            =  $leave_categories;
                $leaveData['total_allocated_days']      =  $totalAllocatedDays;
                $leaveData['this_year_of_used_days']    =  $thisYearOfused_days;
                $leaveData['first_name']                =  $profile->first_name;
                $leaveData['last_name']                 =  $profile->last_name;

                $response['status']                     =   true;
                $response['message']                    =   'Employee Leave Details';
                $response['leave_detail']               =   $leaveData;

                return response()->json($response);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'An unexpected error occurred. Please try again.'], 500);
        }
    }

    /**
     * Employees whose leave data the caller may see: null = whole resort
     * (HR/GM, and HR-department rank 1-4 per W1-28 option A), else an id list.
     */
    private function leaveVisibleIds($employee, $resortId): ?array
    {
        if (!$employee) {
            return [];
        }
        $rank = (int) $employee->rank;
        if (Common::hasFullDataAccess($employee)
            || (in_array($rank, [1, 2, 3, 4], true) && Common::isHRDepartment($employee->Dept_id ?? null))) {
            return null;
        }
        // Anyone with reports sees their reports (run-5: was MGR/SUP only, so e.g. a line-rank
        // reporting manager lost their team's balances); HOD/EXCOM also see their department.
        $ids = array_merge([(int) $employee->id], (array) Common::getSubordinates($employee->id));
        if (in_array($rank, [1, 2], true)) {
            $deptIds = Common::getScopedDepartmentIds($employee) ?? [];
            $ids = array_merge($ids, Employee::where('resort_id', $resortId)->whereIn('Dept_id', $deptIds)->pluck('id')->all());
        }
        return array_values(array_unique(array_map('intval', $ids)));
    }

    public function getLeaveCount($emp_id, $leave_cat_id)
    {
        $employee = Employee::where('id',$emp_id)->first();
        $currentYearStart = Carbon::now()->startOfYear()->startOfMonth()->format('Y-m-d');
        $currentMonthEnd = Carbon::now()->endOfYear()->endOfMonth()->format('Y-m-d');

        $total_leave_days = EmployeeLeave::where('emp_id', $employee->id)
        ->where('leave_category_id', $leave_cat_id)
        ->where('status', 'Approved')
        ->where(function ($query) use ($currentYearStart, $currentMonthEnd) {
            $query->whereBetween('from_date', [$currentYearStart, $currentMonthEnd])
                  ->orWhereBetween('to_date', [$currentYearStart, $currentMonthEnd]);
        })
        ->sum('total_days');
        return  isset($total_leave_days) ? $total_leave_days:"0";
    }

    public function employeeLeaveCounts($emp_id, $leave_cat_id)
    {
        // $employee = Employee::where('Admin_Parent_id',$emp_id)->first();
        $currentYearStart = Carbon::now()->startOfYear()->startOfMonth()->format('Y-m-d');
        $currentMonthEnd = Carbon::now()->endOfYear()->endOfMonth()->format('Y-m-d');

        $total_leave_days = EmployeeLeave::where('emp_id', $emp_id)
        ->where('leave_category_id', $leave_cat_id)
        ->where('status', 'Approved')
        ->where(function ($query) use ($currentYearStart, $currentMonthEnd) {
            $query->whereBetween('from_date', [$currentYearStart, $currentMonthEnd])
                  ->orWhereBetween('to_date', [$currentYearStart, $currentMonthEnd]);
        })
        ->sum('total_days');
        return  isset($total_leave_days) ? $total_leave_days:"0";
    }

}

?>

<?php

namespace App\Http\Controllers\Resorts;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Auth;
use App\Models\ResortAdmin;
use App\Models\ResortRole;
use App\Models\ResortModule;
use App\Models\ResortPermission;
use App\Models\ResortModulePermission;
use App\Models\ResortRoleModulePermission;
use App\Models\Division;
use App\Models\Department;
use App\Models\Section;
use App\Models\Position;
use App\Models\ResortDivision;
use App\Models\ResortDepartment;
use App\Models\ResortSection;
use App\Models\ResortPosition;
use App\Helpers\Common;
use App\Models\ResortInteralPagesPermission;
use App\Models\Employee;
use DB;
use Illuminate\Validation\Rule;

class ManningController extends Controller
{
    public $resort_id;
    function __construct() {
        $this->resort_id = optional(Auth::guard('resort-admin')->user())->resort_id;
        if(!$this->resort_id) return;
    }

    public function index()
    {
        if(Common::checkRouteWisePermission('resort.budget.manning',config('settings.resort_permissions.view')) == false)
        {
           return abort(403, 'Unauthorized access');
        }
        $page_title = 'Organization Configuration';
        $resort_id = Auth::guard('resort-admin')->user()->resort_id;
        $divisions = Division::where('status', 'active')->get();
        $resort_divisions = ResortDivision::where('status', 'active')->where('resort_id',$resort_id)->get();
        $resort_departments = ResortDepartment::where('status', 'active')->where('resort_id',$resort_id)->get();
        $departments = Department::where('status', 'active')->get();
        $sections = Section::where('status', 'active')->get();
        $positions = Position::where('status', 'active')->get();
        $resort_sections = ResortSection::where('status', 'active')->where('resort_id',$resort_id)->get();
        $resort_positions = ResortPosition::where('status', 'active')->where('resort_id',$resort_id)->get();

        return view('resorts.manning.index')->with(
            compact(
            'page_title',
            'divisions','departments','sections','positions',
            'resort_divisions','resort_departments','resort_sections','resort_positions'
            )
        );
    }

    /**
     * Position -> Rank -> Employee Grade is the real mapping chain (an
     * employee assigned this position inherits its Rank, and the Benefit
     * Grid that applies to them is resolved from that rank) — but picking
     * a rank here gave no indication of which grade(s) it maps to. A rank
     * can be shared by more than one grade (documented, intentional), so
     * this returns every grade name currently mapped to it, not just one.
     */
    public function getRankGradeMapping(Request $request)
    {
        $resort_id = Auth::guard('resort-admin')->user()->resort_id;
        $rank = $request->input('rank');

        $gradeLevelIds = \App\Models\ResortBenefitGradeLevelRank::where('resort_id', $resort_id)
            ->where('rank', (int) $rank)
            ->pluck('grade_level_id');

        $grades = \App\Models\ResortBenefitGradeLevel::where('resort_id', $resort_id)
            ->where('status', 'active')
            ->whereIn('id', $gradeLevelIds)
            ->get(['id', 'name']);

        // 'grades' kept as plain names for the existing read-only hint text;
        // 'gradeOptions' adds ids so the Employee Grade select can be
        // filtered to only the grades actually mapped to this rank.
        return response()->json([
            'grades' => $grades->pluck('name')->values(),
            'gradeOptions' => $grades->values(),
        ]);
    }

    public function getDropdownData()
    {
        $resort_id = Auth::guard('resort-admin')->user()->resort_id;

        $divisions = Division::where('status', 'active')->get(['id', 'name']);
        $resort_divisions = ResortDivision::where('status', 'active')->where('resort_id', $resort_id)->get(['id', 'name']);
        $resort_departments = ResortDepartment::where('status', 'active')->where('resort_id', $resort_id)->get(['id', 'name']);
        $departments = Department::where('status', 'active')->get(['id', 'name']);
        $sections = Section::where('status', 'active')->get(['id', 'name']);
        $positions = Position::where('status', 'active')->get(['id', 'position_title']);
        $resort_sections = ResortSection::where('status', 'active')->where('resort_id', $resort_id)->get(['id', 'name']);
        // Was config('settings.eligibilty') — a stale, incomplete copy of
        // Position_Rank missing HR, Finance, MD, SO, EDHOD, and
        // CLINIC_STAFF. Same fix already applied to the Add Position
        // create form; this feeds the inline-edit row's Rank dropdown,
        // which had the identical gap.
        $eligibility = config('settings.Position_Rank');

        return response()->json([
            'divisions' => $divisions,
            'resort_divisions' => $resort_divisions,
            'resort_departments' => $resort_departments,
            'departments' => $departments,
            'sections' => $sections,
            'positions' => $positions,
            'resort_sections' => $resort_sections,
            'eligibility' => $eligibility,
        ]);
    }

    public function get_divisions()
    {
        $edit_class = '';
        $delete_class = '';

        if (!Common::checkRouteWisePermission('resort.budget.manning', config('settings.resort_permissions.edit'))) {
            $edit_class = 'd-none';
        }

        if (!Common::checkRouteWisePermission('resort.budget.manning', config('settings.resort_permissions.delete'))) {
            $delete_class = 'd-none';
        }

        $resort_id = Auth::guard('resort-admin')->user()->resort_id;

        // Eloquent query without fixed ordering
        $query = ResortDivision::where('resort_id', $resort_id);

        return datatables()->of($query)
            ->addColumn('action', function ($row) use ($edit_class, $delete_class) {
                return '
                    <div class="d-flex align-items-center">
                        <a href="#" class="btn-lg-icon icon-bg-green me-1 edit-row-btn ' . $edit_class . '"
                        data-division-id="' . htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '">
                            <img src="' . asset('resorts_assets/images/edit.svg') . '" alt="" class="img-fluid" />
                        </a>
                        <a href="#" class="btn-lg-icon icon-bg-red delete-row-btn ' . $delete_class . '"
                        data-division-id="' . htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '">
                            <img src="' . asset('resorts_assets/images/trash-red.svg') . '" alt="" class="img-fluid" />
                        </a>
                    </div>';
            })
            ->editColumn('status', function ($row) {
                $statusClass = $row->status === "active" ? 'text-success' : 'text-danger';
                $statusLabel = ucfirst($row->status);
                return '<span class="' . $statusClass . '">' . $statusLabel . '</span>';
            })
            ->rawColumns(['action', 'status']) // Allow HTML rendering
            ->make(true);
    }

    /**
     * The form's Code field is optional but the code column is NOT NULL:
     * a blank code keeps the current one (edit) or gets one generated from
     * the name, unique within the resort — same idea as positions.
     */
    private function codeOrGenerated(string $table, $code, ?string $name, ?string $current = null): string
    {
        if (trim((string) $code) !== '') {
            return $code;
        }
        if (trim((string) $current) !== '') {
            return $current;
        }
        $base = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string) $name), 0, 5)) ?: 'CODE';
        do {
            $generated = $base . '_' . rand(1, 999);
        } while (DB::table($table)->where('resort_id', $this->resort_id)->where('code', $generated)->exists());
        return $generated;
    }

    public function store_divisions(Request $request)
    {
        // Audit run-3 §5: the org structure is HR/Finance's (as OccupancyController).
        if (!(\App\Helpers\Common::budgetAccessLevel() === 'full')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        if ($request->filled('division_id')) {
            $request->merge(['name' => $request->division_id]);
        }

        $validator = Validator::make($request->all(), [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('resort_divisions')->where(fn($query) => $query->where('resort_id', $this->resort_id)),
            ],
            'code' => [
                'nullable',
                'string',
                'max:10',
                Rule::unique('resort_divisions')->where(fn($query) => $query->where('resort_id', $this->resort_id)),
            ],
            'short_name' => 'nullable|string|max:50',
            'status' => 'required|in:active,inactive',
        ], [
            'name.unique' => 'This division name already exists for the selected organization.',
            'code.unique' => 'This division code already exists for the selected organization.',
        ]);
        if ($validator->fails())
        {
            return response()->json(['success' => false,'errors' => $validator->errors()], 422);
        }

        try {

            $division = ResortDivision::create([
                'resort_id' => $this->resort_id,
                'name' => $request->name,
                'code' => $this->codeOrGenerated('resort_divisions', $request->code, $request->name),
                'short_name' => $request->filled('short_name') ? $request->short_name : '',
                'status' => $request->status,
            ]);

            try {
                Common::notifyEmployees(
                    $this->resort_id,
                    Common::getResortHrEmployeeIds($this->resort_id),
                    'Division Created',
                    'Division "' . $division->name . '" was created.',
                    'WorkForce Planning',
                    $division->id
                );
            } catch (\Exception $ne) {
                \Log::warning('Division create notification failed: ' . $ne->getMessage());
            }

            return response()->json(['success' => true, 'message' => 'Division added successfully.']);
        } catch (\Exception $e) {
            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());

            return response()->json(['success' => false, 'message' => 'Failed to add division.'], 500);
        }
    }

    public function inlineDivisionUpdate(Request $request, $id)
    {
        // Audit run-3 §5: the org structure is HR/Finance's (as OccupancyController).
        if (!(\App\Helpers\Common::budgetAccessLevel() === 'full')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }

        // Find the division by ID, scoped to this resort — bare find($id)
        // let any resort-admin edit another resort's division.
        $division = ResortDivision::where('resort_id', $this->resort_id)->find($id);

        if (!$division) {
            return response()->json(['success' => false, 'message' => 'Division not found.']);
        }

        $validator = Validator::make($request->all(), [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('resort_divisions')
                    ->where(function ($query)  {
                        return $query->where('resort_id', $this->resort_id);
                    })
                    ->ignore($id), // Ignore the current record by ID
            ],
            'code' => [
                'nullable',
                'string',
                'max:10',
                Rule::unique('resort_divisions')
                    ->where(function ($query) {
                        return $query->where('resort_id', $this->resort_id);
                    })
                    ->ignore($id), // Ignore the current record by ID
            ],
            'short_name' => 'nullable|string|max:50',
            'status' => 'required|in:active,inactive',
        ], [
            'name.unique' => 'This division name already exists for the selected organization.',
            'code.unique' => 'This division code already exists for the selected organization.',
        ]);


        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }
        try {
            // Update the division's attributes (short_name column may be NOT NULL)
            $division->name = $request->input('name');
            $division->code = $this->codeOrGenerated('resort_divisions', $request->input('code'), $division->name, $division->getRawOriginal('code'));
            $division->short_name = $request->filled('short_name') ? $request->short_name : ($division->getRawOriginal('short_name') ?? '');
            $division->status = $request->input('status');

            // Save the changes
            $division->save();

            try {
                Common::notifyEmployees(
                    $this->resort_id,
                    Common::getResortHrEmployeeIds($this->resort_id),
                    'Division Updated',
                    'Division "' . $division->name . '" was updated.',
                    'WorkForce Planning',
                    $division->id
                );
            } catch (\Exception $ne) {
                \Log::warning('Division update notification failed: ' . $ne->getMessage());
            }

            // Return a JSON response
            return response()->json(['success' => true, 'message' => 'Division updated successfully.']);
        } catch( \Exception $e ) {
            \Log::emergency( "File: ".$e->getFile() );
            \Log::emergency( "Line: ".$e->getLine() );
            \Log::emergency( "Message: ".$e->getMessage() );

            return response()->json(['success' => false, 'message' => 'Failed to update division.']);
        }
    }

    public function destroy_division($id)
    {
        // Audit run-3 §5: the org structure is HR/Finance's (as OccupancyController).
        if (!(\App\Helpers\Common::budgetAccessLevel() === 'full')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        try {
            // Find the division, scoped to this resort — bare findOrFail($id)
            // let any resort-admin delete another resort's division.
            $division = ResortDivision::where('resort_id', $this->resort_id)->findOrFail($id);

            // Check if there are departments associated with this division
            $departments = ResortDepartment::where('division_id', $division->id)->get();

            // If there are any departments, return an error message
            if ($departments->count() > 0) {
                return response()->json(['success' => false, 'message' => 'Cannot delete division, departments are associated with it.']);
            }

            // If no departments are associated, delete the division
            $divisionName = $division->name ?? '';
            $divisionId = $division->id;
            $division->delete();  // Use forceDelete() if soft deletes are not used

            try {
                Common::notifyEmployees(
                    $this->resort_id,
                    Common::getResortHrEmployeeIds($this->resort_id),
                    'Division Deleted',
                    'Division "' . $divisionName . '" was deleted by ' . (\Auth::guard('resort-admin')->user()->full_name ?? 'someone') . '.', // WFP audit L4: who
                    'WorkForce Planning',
                    $divisionId
                );
            } catch (\Exception $ne) {
                \Log::warning('Division delete notification failed: ' . $ne->getMessage());
            }

            return response()->json(['success' => true, 'message' => 'Division deleted successfully.']);
        } catch (\Exception $e) {
            // Log the error and return failure response
            \Log::error("Error deleting division: " . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to delete division.']);
        }
    }

    public function get_departments(Request $request)
    {
        $resort_id = Auth::guard('resort-admin')->user()->resort_id;

        if ($request->ajax()) {
              $edit_class = '';
                $delete_class = '';
                if(Common::checkRouteWisePermission('resort.budget.manning',config('settings.resort_permissions.edit')) == false){
                    $edit_class = 'd-none';
                }
                if(Common::checkRouteWisePermission('resort.budget.manning',config('settings.resort_permissions.delete')) == false){
                    $delete_class = 'd-none';
                }

            $departments = ResortDepartment::select([
                'resort_departments.id',
                'resort_divisions.name as division',
                'resort_departments.code',
                'resort_departments.name',
                'resort_departments.short_name',
                'resort_departments.status',
                'resort_departments.created_by',
                'resort_departments.created_at',
                'resort_departments.updated_at'
            ])
            ->join('resort_divisions', 'resort_departments.division_id', '=', 'resort_divisions.id')
            ->where('resort_departments.resort_id',$resort_id)
            ->orderBy('resort_departments.created_at', 'DESC');

            return datatables()->of($departments)
                ->filterColumn('division', function ($q, $kw) {
                    $q->where('resort_divisions.name', 'like', "%{$kw}%");
                })
                ->addColumn('action', function ($row) use ($edit_class, $delete_class) {

                    return '
                        <div class="d-flex align-items-center">
                            <a href="#" class="btn-lg-icon icon-bg-green me-1 edit-row-btn ' . $edit_class . '"
                            data-dept-id="' . htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '">
                                <img src="' . asset('resorts_assets/images/edit.svg') . '" alt="" class="img-fluid" />
                            </a>
                            <a href="#" class="btn-lg-icon icon-bg-red delete-row-btn ' . $delete_class . '"
                            data-dept-id="' . htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '">
                                <img src="' . asset('resorts_assets/images/trash-red.svg') . '" alt="" class="img-fluid" />
                            </a>
                        </div>';
                })
                ->editColumn('status', function ($row) {
                    $statusClass = $row->status === "active" ? 'text-success' : 'text-danger';
                    $statusLabel = ucfirst($row->status);
                    return '<span class="' . $statusClass . '">' . $statusLabel . '</span>';
                })
                ->rawColumns(['name', 'division','code', 'short_name', 'status', 'action'])
                ->make(true);
        }

        // A data endpoint for the DataTable — opened directly it rendered the host page
        // without its variables (500, "Undefined variable $page_title"); send it to that page.
        return redirect()->route('resort.manning.index');
    }

   

    public function store_departments(Request $request)
    {
        // Audit run-3 §5: the org structure is HR/Finance's (as OccupancyController).
        if (!(\App\Helpers\Common::budgetAccessLevel() === 'full')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        if ($request->filled('dept_id')) {
            $request->merge(['name' => $request->dept_id]);
        }

        $validator = Validator::make($request->all(), [
            // W-05: was 'required' only — proved a division_id was sent,
            // never that it belongs to this resort.
            'division_id' => [
                'required',
                Rule::exists('resort_divisions', 'id')->where('resort_id', $this->resort_id),
            ],
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('resort_departments')
                    ->where(function ($query) use ($request) {
                        return $query->where('resort_id', $this->resort_id)
                                     ->where('division_id', $request->division_id);
                    })
                    ->ignore($request->id), // Ignore current record ID if updating
            ],
            'code' => [
                'nullable',
                'string',
                'max:10',
                Rule::unique('resort_departments')
                    ->where(function ($query) use ($request) {
                        return $query->where('resort_id', $this->resort_id)
                                     ->where('division_id', $request->division_id);
                    })
                    ->ignore($request->id), // Ignore current record ID if updating
            ],
            'short_name' => 'nullable|string|max:50',
            'status' => 'required|in:active,inactive',
        ], [
            'name.unique' => 'This Department name already exists for the selected Division and organization.',
            'code.unique' => 'This Department code already exists for the selected Division and organization.',
        ]);

        // Check if validation fails
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }
        try {
                $department = new ResortDepartment();
                $department->resort_id = $this->resort_id;
                $department->division_id = $request->division_id;
                $department->name = $request->name;
                $department->code = $this->codeOrGenerated('resort_departments', $request->code, $request->name);
                $department->short_name = $request->filled('short_name') ? $request->short_name : '';
                $department->status = $request->status;
                $department->save();

                try {
                    Common::notifyEmployees(
                        $this->resort_id,
                        Common::getResortHrEmployeeIds($this->resort_id),
                        'Department Created',
                        'Department "' . $department->name . '" was created.',
                        'WorkForce Planning',
                        $department->id
                    );
                } catch (\Exception $ne) {
                    \Log::warning('Department create notification failed: ' . $ne->getMessage());
                }

            return response()->json(['success' => true, 'message' => 'Department added successfully.']);

        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) { // W2-3 refusal from ResortDepartment
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getStatusCode());
        } catch( \Exception $e ) {
            \Log::emergency( "File: ".$e->getFile() );
            \Log::emergency( "Line: ".$e->getLine() );
            \Log::emergency( "Message: ".$e->getMessage() );

            return response()->json(['success' => false, 'message' => 'Failed to add department.']);
        }
    }

    public function inlineDepartmentUpdate(Request $request, $id)
    {
        // Audit run-3 §5: the org structure is HR/Finance's (as OccupancyController).
        if (!(\App\Helpers\Common::budgetAccessLevel() === 'full')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        // Find the division by ID, scoped to this resort — bare find($id)
        // let any resort-admin edit another resort's department.
        $dept = ResortDepartment::where('resort_id', $this->resort_id)->find($id);

        if (!$dept) {
            return response()->json(['success' => false, 'message' => 'Department not found.']);
        }
        if ($request->has('dept_id')) {
            $request->merge(['name' => $request->dept_id]);
        }

            $validator = Validator::make($request->all(), [
            // W-05: 'division' becomes this department's new parent — was
            // accepted with no check at all that it belongs to this resort.
            'division' => [
                'required',
                Rule::exists('resort_divisions', 'id')->where('resort_id', $this->resort_id),
            ],
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('resort_departments')
                    ->ignore($id)
                    ->where(function ($query) use ($request) {
                        return $query->where('resort_id', $this->resort_id)
                                ->where('division_id', $request->division);
                    })
            ],
            'code' => [
                'nullable',
                'string',
                'max:10',
                Rule::unique('resort_departments')
                    ->ignore($id)
                    ->where(function ($query) use ($request) {
                        return $query->where('resort_id', $this->resort_id)
                                ->where('division_id', $request->division);
                    })
            ],
            'short_name' => 'nullable|string|max:50',
            'status' => 'required|in:active,inactive',
        ], [
            'name.unique' => 'This Department name already exists for the selected Division and organization.',
            'code.unique' => 'This Department code already exists for the selected Division and organization.',
        ]);
        // Usage example:
        if ($validator->fails()) {
            return response()->json([
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            // Update the department's attributes (short_name column may be NOT NULL)
            $dept->division_id = $request->input('division');
            $dept->name = $request->input('name');
            $dept->code = $this->codeOrGenerated('resort_departments', $request->input('code'), $dept->name, $dept->getRawOriginal('code'));
            $dept->short_name = $request->filled('short_name') ? $request->short_name : ($dept->getRawOriginal('short_name') ?? '');
            $dept->status = $request->input('status');

            // Save the changes
            $dept->save();

            try {
                Common::notifyEmployees(
                    $this->resort_id,
                    Common::getResortHrEmployeeIds($this->resort_id),
                    'Department Updated',
                    'Department "' . $dept->name . '" was updated.',
                    'WorkForce Planning',
                    $dept->id
                );
            } catch (\Exception $ne) {
                \Log::warning('Department update notification failed: ' . $ne->getMessage());
            }

            // Get the updated division name
            // W-05: resort-scoped — input is validated above, but scope defensively too.
            $divisionName = ResortDivision::where('resort_id', $this->resort_id)->find($request->input('division'))->name;

            // Return success response with division name
            return response()->json([
                'success' => true,
                'message' => 'Department updated successfully.',
                'divisionName' => $divisionName // Return division name
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) { // W2-3 refusal from ResortDepartment
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getStatusCode());
        } catch( \Exception $e ) {
            \Log::emergency( "File: ".$e->getFile() );
            \Log::emergency( "Line: ".$e->getLine() );
            \Log::emergency( "Message: ".$e->getMessage() );

            return response()->json(['success' => false, 'message' => 'Failed to update department.']);
        }
    }

    public function destroy_department($id)
    {
        // Audit run-3 §5: the org structure is HR/Finance's (as OccupancyController).
        if (!(\App\Helpers\Common::budgetAccessLevel() === 'full')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        try {
            // Scoped to this resort — bare findOrFail($id) let any
            // resort-admin delete another resort's department.
            $dept = ResortDepartment::where('resort_id', $this->resort_id)->findOrFail($id);

            $hasPositions = ResortPosition::where('dept_id', $dept->id)->exists();

            if ($hasPositions) {
                return response()->json(['success' => false, 'message' => 'Cannot delete department, positions are associated with it.']);
            }

            $hasSections = ResortSection::where('dept_id', $dept->id)->exists();

            if ($hasSections) {
                return response()->json(['success' => false, 'message' => 'Cannot delete department, sections are associated with it.']);
            }

            // WFP audit H5 (rule 7): employees or budget plans also keep a department in use (an approved plan was
            // orphaned). Make it inactive instead.
            if (Employee::where('resort_id', $this->resort_id)->where('Dept_id', $dept->id)->exists()
                || \App\Models\ManningResponse::where('resort_id', $this->resort_id)->where('dept_id', $dept->id)->exists()
                || \App\Models\StoreManningResponseParent::where('Resort_id', $this->resort_id)->where('Department_id', $dept->id)->exists()) {
                return response()->json(['success' => false, 'message' => 'Cannot delete department: employees or budget plans use it. Make it inactive instead.']);
            }

            $deptName = $dept->name ?? '';
            $deptId = $dept->id;
            $dept->delete();

            try {
                Common::notifyEmployees(
                    $this->resort_id,
                    Common::getResortHrEmployeeIds($this->resort_id),
                    'Department Deleted',
                    'Department "' . $deptName . '" was deleted by ' . (\Auth::guard('resort-admin')->user()->full_name ?? 'someone') . '.', // WFP audit L4: who
                    'WorkForce Planning',
                    $deptId
                );
            } catch (\Exception $ne) {
                \Log::warning('Department delete notification failed: ' . $ne->getMessage());
            }

            return response()->json(['success' => true, 'message' => 'Department deleted successfully.']);
        } catch (\Exception $e) {
            // Log the error for debugging
            \Log::error("Error deleting department: " . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'Failed to delete department.']);
        }
    }


    public function get_sections(Request $request)
    {
        $resort_id = Auth::guard('resort-admin')->user()->resort_id;

        if ($request->ajax()) {

            $sections = ResortSection::select([
                'resort_sections.id',
                'resort_sections.dept_id',
                'resort_departments.name as department',
                'resort_sections.name',
                'resort_sections.code',
                'resort_sections.status',
                'resort_sections.created_by',
                'resort_divisions.name as division',
                'resort_sections.created_at',
                'resort_sections.updated_at'
            ])
            ->join('resort_departments', 'resort_sections.dept_id', '=', 'resort_departments.id')
            ->join('resort_divisions', 'resort_divisions.id', '=', 'resort_departments.division_id')
            ->where('resort_sections.resort_id',$resort_id)
            ->orderBy('resort_sections.id', 'DESC');
            // ->get();

            $edit_class = '';
                    $delete_class = '';
                    if(Common::checkRouteWisePermission('resort.budget.manning',config('settings.resort_permissions.edit')) == false){
                        $edit_class = 'd-none';
                    }
                    if(Common::checkRouteWisePermission('resort.budget.manning',config('settings.resort_permissions.delete')) == false){
                        $delete_class = 'd-none';
                    }

            return datatables()->of($sections)
                ->filterColumn('department', function ($q, $kw) {
                    $q->where('resort_departments.name', 'like', "%{$kw}%");
                })
                ->filterColumn('division', function ($q, $kw) {
                    $q->where('resort_divisions.name', 'like', "%{$kw}%");
                })
                ->addColumn('action', function ($row) use ($edit_class,$delete_class) {

                    return '
                        <div class="d-flex align-items-center">
                            <a href="#" class="btn-lg-icon icon-bg-green me-1 edit-row-btn ' . $edit_class . '"
                            data-section-id="' . htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '">
                                <img src="' . asset('resorts_assets/images/edit.svg') . '" alt="" class="img-fluid" />
                            </a>
                            <a href="#" class="btn-lg-icon icon-bg-red delete-row-btn ' . $delete_class . '"
                            data-section-id="' . htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '">
                                <img src="' . asset('resorts_assets/images/trash-red.svg') . '" alt="" class="img-fluid" />
                            </a>
                        </div>';
                })
                ->editColumn('status', function ($row) {
                    $statusClass = $row->status === "active" ? 'text-success' : 'text-danger';
                    $statusLabel = ucfirst($row->status);
                    return '<span class="' . $statusClass . '">' . $statusLabel . '</span>';
                })
                ->rawColumns(['name', 'division','department','code', 'status', 'action'])
                ->make(true);
        }

        // A data endpoint for the DataTable — opened directly it rendered the host page
        // without its variables (500, "Undefined variable $page_title"); send it to that page.
        return redirect()->route('resort.manning.index');
    }

    public function store_sections(Request $request)
    {
        // Audit run-3 §5: the org structure is HR/Finance's (as OccupancyController).
        if (!(\App\Helpers\Common::budgetAccessLevel() === 'full')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        if ($request->filled('section_id')) {
            $request->merge(['name' => $request->section_id]);
        }

        $validator = Validator::make($request->all(), [
            // W-05: was 'required' only — see store_departments() above.
            'dept_id' => [
                'required',
                Rule::exists('resort_departments', 'id')->where('resort_id', $this->resort_id),
            ],
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('resort_sections')
                    ->where(function ($query) use ($request) {
                        return $query->where('resort_id', $this->resort_id)
                                       ->where('dept_id', $request->dept_id);
                    })
            ],
            'code' => [
                'nullable',
                'string',
                'max:10',
                Rule::unique('resort_sections')

                    ->where(function ($query) use ($request) {
                        return $query->where('resort_id', $this->resort_id)
                                ->where('dept_id', $request->dept_id);
                    })
            ],
            'short_name' => 'nullable|string|max:50',
            'status' => 'required|in:active,inactive',
        ], [
            'name.unique' => 'This Section  name already exists for the selected Division and organization.',
            'code.unique' => 'This Section  code already exists for the selected Division and organization.',
        ]);
        // Usage example:
        if ($validator->fails()) {
            return response()->json([
                'errors' => $validator->errors()
            ], 422);
        }
        try {
            $resort_id = Auth::guard('resort-admin')->user()->resort_id;
            // No division selected, so create a new division
            $section = new ResortSection();
            $section->resort_id = $resort_id;
            $section->dept_id = $request->dept_id;
            $section->name = $request->name;
            $section->code = $this->codeOrGenerated('resort_sections', $request->code, $request->name);
            $section->short_name = $request->filled('short_name') ? $request->short_name : '';
            $section->status = $request->status;
            $section->save();

            try {
                Common::notifyEmployees(
                    $this->resort_id,
                    Common::getResortHrEmployeeIds($this->resort_id),
                    'Section Created',
                    'Section "' . $section->name . '" was created.',
                    'WorkForce Planning',
                    $section->id
                );
            } catch (\Exception $ne) {
                \Log::warning('Section create notification failed: ' . $ne->getMessage());
            }

            return response()->json(['success' => true, 'message' => 'Section added successfully.']);
        } catch( \Exception $e ) {
            \Log::emergency( "File: ".$e->getFile() );
            \Log::emergency( "Line: ".$e->getLine() );
            \Log::emergency( "Message: ".$e->getMessage() );
            return response()->json(['success' => false, 'message' => 'Failed to add section.']);
        }
    }

    public function inlinesectionsUpdate(Request $request)
    {
        // Audit run-3 §5: the org structure is HR/Finance's (as OccupancyController).
        if (!(\App\Helpers\Common::budgetAccessLevel() === 'full')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }


         // Scoped to this resort — bare find($request->id) let any
         // resort-admin edit another resort's section.
         $section = ResortSection::where('resort_id', $this->resort_id)->find($request->id);

        if (!$section) {
            return response()->json(['success' => false, 'message' => 'Section not found.']);
        }
        else
        {
                $existingDepartment = DB::table('resort_sections')
                    ->where('name', $request->name)
                    ->where('dept_id', $request->department)
                    ->where('resort_id', $this->resort_id)
                    ->where('id', '!=', $request->id)
                    ->first();
                if ($existingDepartment) {
                    return response()->json([
                        'errors' => [
                            'name' => ['This Section name already exists for the selected Department and organization.']
                        ]
                    ], 422);
                }

                $validator = Validator::make($request->all(), [
                    // W-05: 'department' becomes this section's new parent,
                    // 'division' is only echoed back in the response below —
                    // neither was ever checked against this resort.
                    'department' => [
                        'required',
                        Rule::exists('resort_departments', 'id')->where('resort_id', $this->resort_id),
                    ],
                    'division' => [
                        'nullable',
                        Rule::exists('resort_divisions', 'id')->where('resort_id', $this->resort_id),
                    ],
                    'name' => [
                        'required',
                        'string',
                        'max:255',
                        Rule::unique('resort_sections')
                            ->where(function ($query) use ($request) {
                                return $query->where('resort_id', $this->resort_id)
                                             ->where('dept_id', $request->department);
                            })
                            ->ignore($request->id), // Ignore the current record ID when updating
                    ],
                    'code' => [
                        'nullable',
                        'string',
                        'max:10',
                        Rule::unique('resort_sections')
                            ->where(function ($query) use ($request) {
                                return $query->where('resort_id', $this->resort_id)
                                             ->where('dept_id', $request->department);
                            })
                            ->ignore($request->id),
                    ],
                    'short_name' => 'nullable|string|max:50',
                    'status' => 'required|in:active,inactive',
                ], [
                    'name.unique' => 'This Section name already exists for the selected Department and Organization.',
                    'code.unique' => 'This Section code already exists for the selected Department and Organization.',
                ]);
                if ($validator->fails()) {
                    return response()->json([
                        'errors' => $validator->errors()
                    ], 422);
                }
                $section->dept_id = $request->input('department');
                $section->name = $request->input('name');
                $section->code = $this->codeOrGenerated('resort_sections', $request->input('code'), $section->name, $section->getRawOriginal('code'));
                $section->short_name = $request->filled('short_name') ? $request->short_name : ($section->getRawOriginal('short_name') ?? '');
                $section->status = $request->input('status');

                // Save the changes
                $section->save();

                try {
                    Common::notifyEmployees(
                        $this->resort_id,
                        Common::getResortHrEmployeeIds($this->resort_id),
                        'Section Updated',
                        'Section "' . $section->name . '" was updated.',
                        'WorkForce Planning',
                        $section->id
                    );
                } catch (\Exception $ne) {
                    \Log::warning('Section update notification failed: ' . $ne->getMessage());
                }

                // Get the updated division name
                // W-05: resort-scoped — input is validated above, but scope defensively too.
            $divisionName = ResortDivision::where('resort_id', $this->resort_id)->find($request->input('division'))->name;
                // W-05: resort-scoped — see the divisionName lookup above.
                $deptName = ResortDepartment::where('resort_id', $this->resort_id)->find($request->input('department'))->name;
                return response()->json([
                    'success' => true,
                    'message' => 'Section updated successfully.',
                    'divisionName' => $divisionName, // Return division name
                    'deptName' => $deptName // Return division name
                ]);
        }
    }

    public function destroy_sections($id)
    {
        // Audit run-3 §5: the org structure is HR/Finance's (as OccupancyController).
        if (!(\App\Helpers\Common::budgetAccessLevel() === 'full')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        try {
            // Scoped to this resort — bare findOrFail($id) let any
            // resort-admin delete another resort's section.
            $section = ResortSection::where('resort_id', $this->resort_id)->findOrFail($id);
            // WFP audit H5 (rule 7): say why instead of a database error.
            if (Employee::where('Section_id', $section->id)->exists() || ResortPosition::where('section_id', $section->id)->exists()) {
                return response()->json(['success' => false, 'message' => 'Cannot delete section: employees or positions use it. Make it inactive instead.']);
            }
            $sectionName = $section->name ?? '';
            $sectionId = $section->id;
            $section->delete();  // Soft delete if you're using soft deletes, otherwise use forceDelete()

            try {
                Common::notifyEmployees(
                    $this->resort_id,
                    Common::getResortHrEmployeeIds($this->resort_id),
                    'Section Deleted',
                    'Section "' . $sectionName . '" was deleted by ' . (\Auth::guard('resort-admin')->user()->full_name ?? 'someone') . '.', // WFP audit L4: who
                    'WorkForce Planning',
                    $sectionId
                );
            } catch (\Exception $ne) {
                \Log::warning('Section delete notification failed: ' . $ne->getMessage());
            }

            return response()->json(['success' => true, 'message' => 'Section deleted successfully.']);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to delete section.']);
        }
    }

    public function get_positions(Request $request)
    {
        $resort_id = Auth::guard('resort-admin')->user()->resort_id;

        if ($request->ajax()) {
            $positions = ResortPosition::select([
                    'resort_positions.id',
                    'resort_positions.dept_id',
                    'resort_departments.name as department',
                    'resort_sections.name as section',
                    'resort_positions.position_title',
                    DB::raw('COUNT(employees.id) as no_of_positions'), // Count employees for each position
                    'resort_positions.code',
                    'resort_positions.short_title',
                    'resort_positions.status',
                    'resort_positions.created_by',
                    'resort_positions.Rank',
                    'resort_divisions.name as division',
                    'resort_positions.created_at',
                    'resort_positions.updated_at'
                ])
                ->leftJoin('resort_departments', 'resort_positions.dept_id', '=', 'resort_departments.id')
                ->leftJoin('resort_sections', 'resort_positions.section_id', '=', 'resort_sections.id')
                ->leftJoin('resort_divisions', 'resort_divisions.id', '=', 'resort_departments.division_id')
                ->leftJoin('employees', function ($join) {
                    $join->on('employees.position_id', '=', 'resort_positions.id')
                        ->where('employees.resort_id', '=', Auth::guard('resort-admin')->user()->resort_id); // Ensure you're counting only employees from the same resort
                })
                ->where('resort_positions.resort_id', $resort_id)
                ->groupBy('resort_positions.id', 'resort_positions.dept_id', 'resort_positions.position_title', 'resort_positions.code', 'resort_positions.short_title', 'resort_positions.status', 'resort_positions.created_by', 'resort_divisions.name', 'resort_positions.created_at', 'resort_positions.updated_at')
                ->orderBy('resort_positions.id', 'DESC');
                // ->get();
                $edit_class = '';
                    $delete_class = '';
                    if(Common::checkRouteWisePermission('resort.budget.manning',config('settings.resort_permissions.edit')) == false){
                        $edit_class = 'd-none';
                    }
                    if(Common::checkRouteWisePermission('resort.budget.manning',config('settings.resort_permissions.delete')) == false){
                        $delete_class = 'd-none';
                    }

            return datatables()->of($positions)
                ->filterColumn('department', function ($q, $kw) {
                    $q->where('resort_departments.name', 'like', "%{$kw}%");
                })
                ->filterColumn('section', function ($q, $kw) {
                    $q->where('resort_sections.name', 'like', "%{$kw}%");
                })
                ->filterColumn('division', function ($q, $kw) {
                    $q->where('resort_divisions.name', 'like', "%{$kw}%");
                })
                ->filterColumn('Rank', function ($q, $kw) {
                    $ranks = config('settings.Position_Rank');
                    $match = array_filter($ranks, fn($label) => stripos($label, $kw) !== false);
                    $q->whereIn('resort_positions.Rank', array_keys($match ?: [-1 => null]));
                })
                ->filterColumn('no_of_positions', fn () => null) // aggregated column — no-op filter
                ->addColumn('action', function ($row) use ($edit_class,$delete_class) {
                    
                    return '
                        <div class="d-flex align-items-center">
                            <a href="#" class="btn-lg-icon icon-bg-green me-1 edit-row-btn ' . $edit_class . '"
                            data-position-id="' . htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '">
                                <img src="' . asset('resorts_assets/images/edit.svg') . '" alt="" class="img-fluid" />
                            </a>
                            <a href="#" class="btn-lg-icon icon-bg-red delete-row-btn ' . $delete_class . '"
                            data-position-id="' . htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '">
                                <img src="' . asset('resorts_assets/images/trash-red.svg') . '" alt="" class="img-fluid" />
                            </a>
                        </div>';
                })
                ->editColumn('Rank', function ($row) {

                    $ranks = config('settings.Position_Rank');
                    $rankName = isset($ranks[$row->Rank]) ? $ranks[$row->Rank] : 'Unknown Rank';
                    $rankId = $row->Rank;
                    return '<span class="primary"><input type="hidden" name="rankId" value="' . $rankId . '" >'. $rankName . '</span>';
                })
                ->editColumn('status', function ($row) {
                    $statusClass = $row->status === "active" ? 'text-success' : 'text-danger';
                    $statusLabel = ucfirst($row->status);
                    return '<span class="' . $statusClass . '">' . $statusLabel . '</span>';
                })
                ->rawColumns(['position_title', 'no_of_positions','division','department','section','code', 'short_title', 'Rank','status', 'action'])
                ->make(true);
        }

        // A data endpoint for the DataTable — opened directly it rendered the host page
        // without its variables (500, "Undefined variable $page_title"); send it to that page.
        return redirect()->route('resort.manning.index');
    }

    public function store_positions(Request $request)
    {
        // Audit run-3 §5: the org structure is HR/Finance's (as OccupancyController).
        if (!(\App\Helpers\Common::budgetAccessLevel() === 'full')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        if ($request->filled('position_id')) {
            $request->merge(['position_title' => $request->position_id]);
        }

        $validator = Validator::make($request->all(), [
            // W-05: was 'required' only — see store_departments() above.
            'dept_id' => [
                'required',
                Rule::exists('resort_departments', 'id')->where('resort_id', $this->resort_id),
            ],
            'section_id' => [
                'nullable',
                Rule::exists('resort_sections', 'id')->where('resort_id', $this->resort_id),
            ],
            'position_title' => [
                'required',
                'string',
                'max:255',
                Rule::unique('resort_positions')
                    ->where(function ($query) use ($request) {
                        $query->where('resort_id', $this->resort_id);
                        if ($request->filled('section_id')) {
                            $query->where('section_id', $request->section_id);
                        } else {
                            $query->where('dept_id', $request->dept_id)->whereNull('section_id');
                        }
                        return $query;
                    })
            ],
            'short_title' => 'nullable|string|max:50',
            'status' => 'required|in:active,inactive',
            // Verify-3 M4: a whole rank code of Position_Rank ("6.9" passed the hook as 6 and was stored as 7).
            'Rank' => ['required', 'integer', Rule::in(array_map('intval', array_keys(config('settings.Position_Rank'))))],
        ], [
            'position_title.unique' => 'This position name already exists for the selected section.',
        ]);
        // Usage example:
        if ($validator->fails()) {
            return response()->json([
                'errors' => $validator->errors()
            ], 422);
        }

        try
        {
            $position = new ResortPosition();
            $position->resort_id = $this->resort_id;
            $position->dept_id = $request->dept_id;
            $position->section_id = $request->filled('section_id') ? $request->section_id : null;
            $position->position_title = $request->position_title;
            $position->no_of_positions = $request->input('no_of_positions', 0);
            $position->code = $request->filled('code') ? $request->code : strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $request->position_title), 0, 5)) . '_' . rand(1, 99);
            $position->short_title = $request->filled('short_title') ? $request->short_title : '';
            $position->status = $request->status;
            $position->Rank = (int) $request->Rank;
            // Optional per-position grade override — lets two positions
            // sharing the same rank sit on different Benefit Grids. Left
            // unset, the position falls back to its rank's default grade
            // exactly as before.
            $position->benefit_grid_level = $request->filled('benefit_grid_level') ? $request->benefit_grid_level : null;
            $position->save();

            // New resort's HR head gets full page access by default (only if it has none yet).
            if (Common::isHrHeadPosition($this->resort_id, $position->dept_id, $position->Rank)) {
                Common::grantDefaultPageAccess($this->resort_id, $position->id);
            }

            try {
                Common::notifyEmployees(
                    $this->resort_id,
                    Common::getResortHrEmployeeIds($this->resort_id),
                    'Position Created',
                    'Position "' . $position->position_title . '" was created.',
                    'WorkForce Planning',
                    $position->id
                );
            } catch (\Exception $ne) {
                \Log::warning('Position create notification failed: ' . $ne->getMessage());
            }

            // Return success message
            return response()->json(['success' => true, 'message' => 'Position added successfully.']);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            // Verify-2 M4: ResortPosition's saving hook refuses a privileged rank / HR department / HR title.
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Exception $e) {
            // Log the detailed error message
            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to add position.']);
        }
    }

    public function inlinePositionUpdate(Request $request, $id)
    {
        // Audit run-3 §5: the org structure is HR/Finance's (as OccupancyController).
        if (!(\App\Helpers\Common::budgetAccessLevel() === 'full')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        if ($request->has('name')) {
            $request->merge(['position_title' => $request->name]);
        }
        if ($request->has('short_name')) {
            $request->merge(['short_title' => $request->short_name]);
        }
        // Scoped to this resort — bare find($id) let any resort-admin edit
        // another resort's position.
        $position = ResortPosition::where('resort_id', $this->resort_id)->find($id);
        if (!$position) {
            return response()->json(['success' => false, 'message' => 'Position not found.']);
        }
        else
        {
            $sectionId = ($request->input('section') && $request->input('section') != '') ? $request->input('section') : null;
            $existingQuery = DB::table('resort_positions')
                ->where('position_title', $request->position_title)
                ->where('resort_id', $this->resort_id)
                ->where('id', '!=', $id);
            if ($sectionId) {
                $existingQuery->where('section_id', $sectionId);
            } else {
                $existingQuery->where('dept_id', $request->department)->whereNull('section_id');
            }
            if ($existingQuery->first()) {
                return response()->json([
                    'errors' => [
                        'name' => ['This position name already exists for the selected section.']
                    ]
                ], 422);
            }

            $validator = Validator::make($request->all(), [
                // W-05: 'department'/'section' become this position's new
                // parent, 'division' is only echoed back below — none of
                // the three was ever checked against this resort.
                'department' => [
                    'required',
                    Rule::exists('resort_departments', 'id')->where('resort_id', $this->resort_id),
                ],
                'section' => [
                    'nullable',
                    Rule::exists('resort_sections', 'id')->where('resort_id', $this->resort_id),
                ],
                'division' => [
                    'nullable',
                    Rule::exists('resort_divisions', 'id')->where('resort_id', $this->resort_id),
                ],
                'position_title' => [
                    'required',
                    'string',
                    'max:255',
                    Rule::unique('resort_positions')
                        ->where(function ($query) use ($request) {
                            $query->where('resort_id', $this->resort_id);
                            $sectionId = ($request->input('section') && $request->input('section') != '') ? $request->input('section') : null;
                            if ($sectionId) {
                                $query->where('section_id', $sectionId);
                            } else {
                                $query->where('dept_id', $request->input('department'))->whereNull('section_id');
                            }
                            return $query;
                        })
                        ->ignore($id),
                ],
                'short_title' => 'nullable|string|max:50',
                'status' => 'required|in:active,inactive',
                // Verify-3 M4: as store_positions — omitting it used to write null/0.
                'Rank' => ['required', 'integer', Rule::in(array_map('intval', array_keys(config('settings.Position_Rank'))))],
            ], [
                'position_title.unique' => 'This position name already exists for the selected section.',
            ]);
            // Usage example:
            if ($validator->fails()) {
                return response()->json([
                    'errors' => $validator->errors()
                ], 422);
            }

            try {
                // dd($request);
                // Update the division's attributes
                $position->dept_id = $request->input('department');
                $position->section_id = ($request->input('section') && $request->input('section') != '') ? $request->input('section') : null;
                $position->position_title = $request->input('name');
                $position->no_of_positions = $request->input('no_of_positions');
                $position->code = $request->filled('code') ? $request->input('code') : $position->code;
                // short_title not edited from UI; keep existing value
                $position->status = $request->input('status');
                $position->Rank = (int) $request->input('Rank');
                // benefit_grid_level intentionally left untouched here — the
                // inline-edit row doesn't have a Grade field yet, so there's
                // nothing in $request to read; touching it would silently
                // wipe out an override set via the create form.
                $update = $position->save();

                // Rank or department changed to the HR head: default full access (only if it has none yet).
                if ($update && Common::isHrHeadPosition($this->resort_id, $position->dept_id, $position->Rank)) {
                    Common::grantDefaultPageAccess($this->resort_id, $position->id);
                }

                try {
                    Common::notifyEmployees(
                        $this->resort_id,
                        Common::getResortHrEmployeeIds($this->resort_id),
                        'Position Updated',
                        'Position "' . $position->position_title . '" was updated.',
                        'WorkForce Planning',
                        $position->id
                    );
                } catch (\Exception $ne) {
                    \Log::warning('Position update notification failed: ' . $ne->getMessage());
                }

                // Get the updated division name
                // W-05: resort-scoped — input is validated above, but scope defensively too.
                // 'division' is optional in the request — fall back to the department's own division.
                $dept = ResortDepartment::where('resort_id', $this->resort_id)->find($request->input('department'));
                $divisionName = ResortDivision::where('resort_id', $this->resort_id)->find($request->input('division') ?: $dept?->division_id)?->name ?? '';
                $deptName = $dept?->name ?? '';
                // W-05: resort-scoped — see the divisionName lookup above.
                $sectionName = $request->input('section') ? (ResortSection::where('resort_id', $this->resort_id)->find($request->input('section'))?->name ?? '') : '';
                $Rank = config('settings.Position_Rank');

                // Return success response with division name
                return response()->json([
                    'success' => true,
                    'message' => 'Position updated successfully.',
                    'divisionName' => $divisionName, // Return division name
                    'deptName' => $deptName ,// Return division name
                    'sectionName' => $sectionName ,// Return sectin name
                    'Rank'=>array_key_exists($request->input('Rank'), $Rank) ? $Rank[$request->input('Rank')] : $request->input('Rank'),
                ]);
            } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
                // Verify-2 M4: ResortPosition's saving hook refuses a privileged rank / HR department / HR title.
                return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getStatusCode());
} catch( \Exception $e ) {
                \Log::emergency( "File: ".$e->getFile() );
                \Log::emergency( "Line: ".$e->getLine() );
                \Log::emergency( "Message: ".$e->getMessage() );

                return response()->json(['success' => false, 'message' => 'Failed to update position.']);
            }

        }
        // Validate incoming request

    }

    public function destroy_position($id)
    {
        // Audit run-3 §5: the org structure is HR/Finance's (as OccupancyController).
        if (!(\App\Helpers\Common::budgetAccessLevel() === 'full')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
        }
        try {
            // Scoped to this resort — bare findOrFail($id) let any
            // resort-admin delete another resort's position.
            $position = ResortPosition::where('resort_id', $this->resort_id)->findOrFail($id);

            $associatedPermissions = ResortInteralPagesPermission::where('position_id', $position->id)->count();

            $associatedEmployees = Employee::where('position_id', $position->id)->count();

            if ($associatedPermissions > 0) {
                return response()->json(['success' => false, 'message' => 'Cannot delete position, permissions or modules are associated with it.']);
            }

            if ($associatedEmployees > 0) {
                return response()->json(['success' => false, 'message' => 'Cannot delete position, employees are associated with it.']);
            }

            // WFP audit H5 (rule 7): a position in a manning/budget plan is in use too.
            if (\App\Models\PositionMonthlyData::where('position_id', $position->id)->exists()) {
                return response()->json(['success' => false, 'message' => 'Cannot delete position: budget plans use it. Make it inactive instead.']);
            }

            $positionTitle = $position->position_title ?? '';
            $positionId = $position->id;
            $position->delete();

            try {
                Common::notifyEmployees(
                    $this->resort_id,
                    Common::getResortHrEmployeeIds($this->resort_id),
                    'Position Deleted',
                    'Position "' . $positionTitle . '" was deleted by ' . (\Auth::guard('resort-admin')->user()->full_name ?? 'someone') . '.', // WFP audit L4: who
                    'WorkForce Planning',
                    $positionId
                );
            } catch (\Exception $ne) {
                \Log::warning('Position delete notification failed: ' . $ne->getMessage());
            }

            return response()->json(['success' => true, 'message' => 'Position deleted successfully.']);
        } catch (\Exception $e) {
            \Log::error("Failed to delete position with ID {$id}: " . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to delete position.']);
        }
    }
}

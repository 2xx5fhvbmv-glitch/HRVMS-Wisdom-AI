<?php

namespace App\Http\Controllers\Resorts\Learning;

use App\Http\Controllers\Controller;
use App\Events\ResortNotificationEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use App\Models\LearningCategory;
use App\Models\LearningProgram;
use App\Models\LearningMaterials;
use App\Models\ResortPosition;
use App\Models\ResortDepartment;
use App\Models\Employee;
use App\Models\MandatoryLearningProgram;
use App\Models\ProbationaryLearningProgram;
use App\Models\AttendanceParameters;
use Auth;
use DB;
use Common;
use Carbon\Carbon;

class ConfigurationController extends Controller
{
    public $resort;
    public $reporting_to;
    protected $underEmp_id=[];
    public function __construct()
    {
        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;
        if($this->resort->is_master_admin == 0){
            $this->reporting_to = $this->resort->GetEmployee->id ?? '';
            $this->underEmp_id = Common::getSubordinates($this->reporting_to);
        }
    }

    /**
     * LR-06 (security audit, product decision 2026-09-30): Learning settings
     * (categories, mandatory/probationary rules, attendance parameters) are
     * HR / L&D Manager full-access; GM may view but not edit; everyone else
     * (HOD/EXCOM, other L&D staff, regular employees) has no access at all.
     */
    private function canViewLearningSettings(): bool
    {
        // hasFullDataAccess() = HR / L&D Manager / GM / HR-dept HOD-EXCOM —
        // exactly "view" per the LR-06 decision (GM view-only is enforced by
        // using canManageLearning(), not this, on every mutating action).
        return Common::hasFullDataAccess();
    }

    public function index()
    {
        if(Common::checkRouteWisePermission('learning.configration',config('settings.resort_permissions.view')) == false){
            return abort(403, 'Unauthorized access');
        }
        if (!$this->canViewLearningSettings()) {
            return abort(403, 'Unauthorized access');
        }
        $resort_id = $this->resort->resort_id;
        $page_title ='Learning Configuration';
        $categories= LearningCategory::where('resort_id',$resort_id)->get();
        $programs= LearningProgram::where('resort_id',$resort_id)->get();

        $scopedDeptIds = Common::getScopedDepartmentIds();
        $positions = ResortPosition::where('status','active')->where('resort_id',$resort_id)->get();
        $departments = ResortDepartment::where('status','active')->where('resort_id',$resort_id)
            ->when(is_array($scopedDeptIds), fn($q) => $q->whereIn('id', $scopedDeptIds))
            ->get();
        $employees = Employee::with('resortAdmin')->where('resort_id',$resort_id)
            ->whereIn('status', ['Active', 'Probationary'])
            ->when(is_array($scopedDeptIds), fn($q) => $q->whereIn('Dept_id', $scopedDeptIds))
            ->get();
        // Position_Rank also contains functional roles (HR=3, Finance=7) that aren't
        // hierarchy grades — drop them so only true grade levels appear in the
        // Learning Program audience selector.
        $grades = collect(config('settings.Position_Rank'))
            ->except([3, 7, '3', '7'])
            ->all();
        $trainers = Employee::with('resortAdmin')->where('resort_id',$resort_id)
            ->whereIn('rank',['1','2','3','4','5','7','8','9'])
            ->whereIn('status', ['Active', 'Probationary'])
            ->when(is_array($scopedDeptIds), fn($q) => $q->whereIn('Dept_id', $scopedDeptIds))
            ->get();
        $attenndanceParameters = AttendanceParameters::where('resort_id', $resort_id)->first();
        // dd($attenndanceParameters);
        return view('resorts.learning.config.index',compact('page_title','attenndanceParameters','categories','programs','positions','departments','employees','grades','trainers'));
    }

    public function saveCategories(Request $request)
    {
        if (!Common::canManageLearning()) {
            return response()->json(['success' => false, 'message' => 'Only HR and L&D Managers can manage Learning settings.'], 403);
        }
        $resort_id = $this->resort->resort_id;
        // Validate the incoming data
        $validator = Validator::make($request->all(), [
            'category' => [
                'required',
                'max:255',
                Rule::unique('learning_categories')->where(function ($query) use ($resort_id) {
                    return $query->where('resort_id', $resort_id);
                })
            ],
        ], [
            'category.required' => 'The Category field is required.',
            'category.unique' => 'The Category already exists for this organization.',
            'category.max' => 'The maximum allowed length for the Category Name is 255 characters.',
        ]);

        if($validator->fails())
        {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        LearningCategory::create([
            'resort_id' => $this->resort->resort_id,
            'category' => $request->category,
            'color' => $request->color
        ]);

        return response()->json(['success' => true, 'msg' => 'Category created successfully.']);
    }

    public function listCategories()
    {
        if (!$this->canViewLearningSettings()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $categories = LearningCategory::where('resort_id', $this->resort->resort_id)->orderBy('id', 'desc')->get();

            return datatables()->of($categories)
                ->addColumn('category', function ($row) {
                    return e($row->category);
                })
                ->addColumn('color', function ($row) {
                    return e($row->color);
                })
                ->addColumn('action', function ($row) {
                    $id = htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8');

                    return '
                        <div class="d-flex align-items-center">
                            <a href="#" class="btn-tableIcon btnIcon-yellow me-1 edit-row-btn" title="Edit"
                           data-category-id="'. $id . '">
                                <i class="fa-solid fa-pen-to-square"></i>
                            </a>
                            <a href="#" class="btn-tableIcon lnd-icon-critical delete-row-btn" title="Delete"
                           data-category-id="'. $id . '">
                                <i class="fa-regular fa-trash-can"></i>
                            </a>
                        </div>';
                })
                ->rawColumns(['category', 'color','action'])
                ->make(true);

            try {  } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
            return response()->json(['error' => 'Failed to fetch data'], 500);
        }

    }

    public function inlineCategoryUpdate(Request $request, $id){
        if (!Common::canManageLearning()) {
            return response()->json(['success' => false, 'message' => 'Only HR and L&D Managers can manage Learning settings.'], 403);
        }
        $categoryId = $id;

        $resort_id = $this->resort->resort_id;
        $validator = Validator::make($request->all(), [
            'category' => [
                'required',
                'max:255',
                Rule::unique('learning_categories')->where(function ($query) use ($resort_id,$categoryId) {
                    return $query->where('resort_id', $resort_id);
                })->ignore( $categoryId),
            ],
        ], [
            'category.required' => 'The Category field is required.',
            'category.unique' => 'The Category already exists for this organization.',
            'category.max' => 'The maximum allowed length for the Category Name is 255 characters.',
        ]);

        if($validator->fails())
        {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }
        // Find the division by ID — scoped to this resort so a client-supplied
        // id belonging to another resort can't be read/written from here.
        $category = LearningCategory::where('resort_id', $resort_id)->find($id);
        // dd($request);

        if (!$category) {
            return response()->json(['success' => false, 'message' => 'Category not found.']);
        }
        try {
            // Update the division's attributes
            $category->category = $request->input('category');
            $category->color = $request->input('color');
                        
            // agent the changes
            $category->save();
            
            // Return a JSON response
            return response()->json(['success' => true, 'message' => 'Category updated successfully.']);
        } catch( \Exception $e ) {
            \Log::emergency( "File: ".$e->getFile() );
            \Log::emergency( "Line: ".$e->getLine() );
            \Log::emergency( "Message: ".$e->getMessage() );

            return response()->json(['success' => false, 'message' => 'Failed to update category.']);
        }
    }

    public function destroyCategory($id)
    {
        if (!Common::canManageLearning()) {
            return response()->json(['success' => false, 'message' => 'Only HR and L&D Managers can manage Learning settings.'], 403);
        }
        DB::beginTransaction();
        try{

            // Scoped — bare find($id) let any resort-admin delete another
            // resort's learning category.
            $category = LearningCategory::where('resort_id', $this->resort->resort_id)->find($id);
            if (!$category) {
                DB::rollBack();
                return response()->json(['success' => false, 'msg' => 'Category not found.'], 404);
            }
            // M5 / rule 9: a category used by programs cannot be deleted.
            if (LearningProgram::where('resort_id', $this->resort->resort_id)->where('learning_category_id', $category->id)->exists()) {
                DB::rollBack();
                return response()->json(['success' => false, 'msg' => 'This category is used by learning programs and cannot be deleted.', 'message' => 'This category is used by learning programs and cannot be deleted.'], 422);
            }
            $category->delete();
            DB::commit();
            return response()->json(['success' => true, 'msg' => 'category Deleted successfully.'], 200);


        }
        catch( \Exception $e )
        {

            DB::rollBack();
            \Log::emergency("File: ".$e->getFile());
            \Log::emergency("Line: ".$e->getLine());
            \Log::emergency("Message: ".$e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to delete category.'], 500);

        }

    }

    public function getMandatoryPositions(Request $request)
    {
        if (!$this->canViewLearningSettings()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }
        $departmentId = $request->input('department_id');

        if (!$departmentId) {
            return response()->json(['success' => false, 'message' => 'Invalid department ID']);
        }

        $positions = ResortPosition::where('dept_id', $departmentId)
            ->where('resort_id', $this->resort->resort_id)
            ->get(['id', 'position_title']);

        if ($positions->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'No positions found']);
        }

        return response()->json(['success' => true, 'positions' => $positions]);
    }

    public function save_mandatory_program(Request $request){
        if (!Common::canManageLearning()) {
            return response()->json(['success' => false, 'message' => 'Only HR and L&D Managers can manage Learning settings.'], 403);
        }
        $resortId = $this->resort->resort_id;
        // H5: every id must belong to this organization.
        $validatedData = $request->validate([
            'programs' => 'required|array|min:1',
            'programs.*.mandatory_program' => ['required', Rule::exists('learning_programs', 'id')->where('resort_id', $resortId)],
            'programs.*.mandatory_department' => ['required', Rule::exists('resort_departments', 'id')->where('resort_id', $resortId)],
            'programs.*.mandatory_position' => ['required', Rule::exists('resort_positions', 'id')->where('resort_id', $resortId)],
            // Rule 7: "remind N days before" the deadline …
            'programs.*.notify_before_days' => 'required|integer|min:1|max:7',
            // … and "complete within N days" of joining (or of the rule's creation for existing staff).
            'programs.*.complete_within_days' => 'nullable|integer|min:1|max:365',
        ]);

        try {
            DB::beginTransaction();
            foreach ($validatedData['programs'] as $program) {
                // M5: a duplicate rule is refused (unique key mandatory_learning_rule_unique backs this).
                $exists = MandatoryLearningProgram::where('resort_id', $resortId)
                    ->where('program_id', $program['mandatory_program'])
                    ->where('department_id', $program['mandatory_department'])
                    ->where('position_id', $program['mandatory_position'])
                    ->exists();
                if ($exists) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'message' => 'This mandatory rule already exists for that program, department and position.',
                    ], 422);
                }
                MandatoryLearningProgram::create([
                    'resort_id' => $resortId,
                    'program_id' => $program['mandatory_program'],
                    'department_id' => $program['mandatory_department'],
                    'position_id' => $program['mandatory_position'],
                    'notify_before_days' => $program['notify_before_days'],
                    'complete_within_days' => $program['complete_within_days'] ?? 30,
                ]);
            }
            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Mandatory Learning Programs saved successfully.'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('save_mandatory_program: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to save mandatory programs.',
            ], 500);
        }
    }

    public function get_mandatory_program(){
        if (!$this->canViewLearningSettings()) {
            return abort(403, 'Unauthorized access');
        }
        $resort_id = $this->resort->resort_id;
        $page_title ='Mandatory Learning';
        $categories= LearningCategory::where('resort_id',$resort_id)->get();
        $programs= LearningProgram::where('resort_id',$resort_id)->get();
        $positions = ResortPosition::where('status','active')->where('resort_id',$resort_id)->get();
        $departments = ResortDepartment::where('status','active')->where('resort_id',$resort_id)->get();
        return view('resorts.learning.program.mandatory',compact('page_title','categories','programs','positions','departments'));
    }

    public function list_mandatory_program(Request $request){
        if (!$this->canViewLearningSettings()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }
        try {
            $resort_id = $this->resort->resort_id;
    
            // Fetch programs with department, position, and category relationships
            $query = MandatoryLearningProgram::with(['department', 'position'])
                ->where('resort_id', $resort_id);
    
            // Apply search filter
            
            if ($request->searchTerm) {
                $query->where(function ($q) use ($request) {
                    $q->whereHas('program', function ($q2) use ($request) {
                        $q2->where('name', 'LIKE', "%{$request->searchTerm}%");
                    })->orWhereHas('department', function ($q2) use ($request) {
                        $q2->where('name', 'LIKE', "%{$request->searchTerm}%");
                    })->orWhereHas('position', function ($q2) use ($request) {
                        $q2->where('position_title', 'LIKE', "%{$request->searchTerm}%");
                    });
                });
            }
    
            // Apply department filter
            if ($request->department) {
                $query->where('department_id', $request->department);
            }
    
            // Apply position filter
            if ($request->position) {
                $query->where('position_id', $request->position);
            }
    
            $programs = $query->get();
    
            return datatables()->of($programs)
                ->addColumn('program', function ($row) {
                    return optional($row->program)->name ?? 'N/A'; // ✅ Returns 'N/A' if null
                })
                ->addColumn('department', function ($row) {
                    return optional($row->department)->name ?? 'N/A';
                })
                ->addColumn('position', function ($row) {
                    return optional($row->position)->position_title ?? 'N/A';
                })
                ->addColumn('notify_before_days', function ($row) {
                    return $row->notify_before_days ?? 'N/A'; // Fixed Notify Before Days column
                })
                ->rawColumns(['program', 'department', 'position', 'notify_before_days'])
                ->make(true);
        } catch (\Exception $e) {
            \Log::error("Error fetching Learning Programs: " . $e->getMessage());
            return response()->json(['error' => 'Failed to fetch data'], 500);
        }
    }

    public function get_probationary_program(){
        if (!$this->canViewLearningSettings()) {
            return abort(403, 'Unauthorized access');
        }
        $resort_id = $this->resort->resort_id;
        $page_title ='Probationary Learning';
        $programs= LearningProgram::where('resort_id',$resort_id)->get();
        return view('resorts.learning.program.probationary',compact('page_title','programs'));
    }

    public function list_probationary_program(Request $request){
        if (!$this->canViewLearningSettings()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }
        try {
            $resort_id = $this->resort->resort_id;
    
            // Fetch programs with department, position, and category relationships
            $query = ProbationaryLearningProgram::with(['program'])
                ->where('resort_id', $resort_id);
    
            // Apply search filter
            
            if ($request->searchTerm) {
                $query->where(function ($q) use ($request) {
                    $q->whereHas('program', function ($q2) use ($request) {
                        $q2->where('name', 'LIKE', "%{$request->searchTerm}%");
                    });
                });
            }
        
            $programs = $query->get();
    
            return datatables()->of($programs)
                ->addColumn('program', function ($row) {
                    return optional($row->program)->name ?? 'N/A'; // ✅ Returns 'N/A' if null
                })
                ->addColumn('notify_before_days', function ($row) {
                    return $row->notify_before_days ?? 'N/A'; // Fixed Notify Before Days column
                })
                ->rawColumns(['program', 'department', 'position', 'completion_days'])
                ->make(true);
        } catch (\Exception $e) {
            \Log::error("Error fetching Learning Programs: " . $e->getMessage());
            return response()->json(['error' => 'Failed to fetch data'], 500);
        }
    }

    public function save_probationary_program(Request $request){
        if (!Common::canManageLearning()) {
            return response()->json(['success' => false, 'message' => 'Only HR and L&D Managers can manage Learning settings.'], 403);
        }
        // H5 / L1: the program must be this organization's, completion days 1-365; no raw DB errors.
        $resortId = $this->resort->resort_id;
        $request->validate([
            'probationary_programs' => ['required', Rule::exists('learning_programs', 'id')->where('resort_id', $resortId)],
            'completion_days' => 'required|integer|min:1|max:365',
        ]);
        if (ProbationaryLearningProgram::where('resort_id', $resortId)->where('program_id', $request->probationary_programs)->exists()) {
            return response()->json(['success' => false, 'message' => 'This program is already a probation program.'], 422);
        }
        try {
            ProbationaryLearningProgram::create([
                'resort_id' => $resortId,
                'program_id' => $request->probationary_programs,
                'completion_days' => (int) $request->completion_days,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Probationary Learning Programs saved successfully.',
                'redirect_url'=>route('probationary.learning.get')
            ]);

        } catch (\Exception $e) {
            \Log::error('save_probationary_program: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to save the probation program.',
            ], 500);
        }
    }

    public function saveAttendanceParameters(Request $request)
    {
        if (!Common::canManageLearning()) {
            return response()->json(['success' => false, 'message' => 'Only HR and L&D Managers can manage Learning settings.'], 403);
        }
        $request->validate([
            'threshold_percentage' => 'nullable|integer|min:0|max:100',
            'auto_notifications' => 'nullable',
            'feedback_expiry_days' => 'nullable|integer|min:1|max:365',
        ], [
            'feedback_expiry_days.min' => 'Feedback form expiry must be between 1 and 365 days.',
            'feedback_expiry_days.max' => 'Feedback form expiry must be between 1 and 365 days.',
        ]);

        AttendanceParameters::updateOrCreate(
            ['resort_id' => $this->resort->resort_id],
            [
                'threshold_percentage' => $request->threshold_percentage,
                'auto_notifications' => $request->has('auto_notifications'),
                // Blank = default 7 days (Common::trainingFeedbackDueDate).
                'feedback_expiry_days' => $request->filled('feedback_expiry_days') ? (int) $request->feedback_expiry_days : null,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Attendance Parameters saved successfully.',
        ]);
    }
}
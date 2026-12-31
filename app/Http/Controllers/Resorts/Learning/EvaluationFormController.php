<?php
namespace App\Http\Controllers\resorts\Learning;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\EvaluationForm;
use App\Models\EvaluationFormResponse;
use App\Models\Resort;
use App\Models\ResortPosition;
use App\Models\ResortAdmin;
use App\Models\TrainingSchedule;

use Validator;
use DB;
use App\Helpers\Common;
use Carbon\Carbon;
use URL;

class EvaluationFormController extends Controller
{
    public function __construct()
    {
        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;
        $this->rank=  $this->resort->GetEmployee->rank ?? '';
    }
    public function index(){
        // LR-06: forms management is HR / L&D Manager (full) or GM (view-only).
        if (!Common::hasFullDataAccess()) {
            return abort(403, 'Unauthorized access');
        }
        $page_title="Evaluation Form";
        $trainings = TrainingSchedule::where('status','Completed')->where('resort_id',$this->resort->resort_id)->get();

        return view('resorts.learning.evaluation.index',compact('page_title','trainings'));
    }

    public function list(Request $request)
    {
        if (!Common::hasFullDataAccess()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }
        $searchTerm = $request->get('searchTerm');
    
        $forms = EvaluationForm::where('resort_id', $this->resort->resort_id)
            ->orderBy('id', 'DESC');
    
        // Apply search filter
        if ($searchTerm) {
            $forms->where('form_name', 'like', "%$searchTerm%");
        }
    
        // Do NOT call get() here; pass the query builder to DataTables
        return datatables()->of($forms)
            ->addColumn('form_name', function ($row) {
                return e($row->form_name);
            })
            ->addColumn('action', function ($row) {
                $view_url = route('evaluation-form.preview', $row->id);
                $edit_url = route('evaluation-form.edit', $row->id);

                return "<a href='$view_url' class='btn-tableIcon btnIcon-blue view-row-btn me-1' title='View'><i class='fa-solid fa-eye'></i></a>
                        <a href='$edit_url' class='btn-tableIcon btnIcon-yellow edit-row-btn me-1' title='Edit'><i class='fa-solid fa-pen-to-square'></i></a>
                        <a href='#' class='btn-tableIcon lnd-icon-critical delete-row-btn' title='Delete' data-id='$row->id'><i class='fa-regular fa-trash-can'></i></a>";
            })
            ->rawColumns(['form_name', 'action'])
            ->make(true);
    }
    
    public function create(Request $request)
    {
        // LR-06: only HR / L&D Manager may create/edit/delete evaluation forms.
        if (!Common::canManageLearning()) {
            return abort(403, 'Unauthorized access');
        }
        $resort_id = $this->resort->resort_id;
        $page_title = 'Create Evaluation Form';
        $trainings = TrainingSchedule::with(['learningProgram', 'participants.employee.resortAdmin'])
            ->where('resort_id', $this->resort->resort_id)
            ->where(function ($q) {
                $q->where('status', 'Completed')->orWhere('status', 'Ongoing');
            })
            ->get();
        // dd($trainings);
        return view('resorts.learning.evaluation.create',compact('resort_id','trainings','page_title'));
    }
    public function store(Request $request)
    {
        if (!Common::canManageLearning()) {
            return response()->json(['success' => false, 'message' => 'Only HR and L&D Managers can manage evaluation forms.'], 403);
        }
        // dd($request->input('position'));
        $resortId = $this->resort->resort_id;

        $form = EvaluationForm::create([
            'resort_id' => $resortId,
            'form_name' => $request->input('form_name'),
            // 'position' => $request->input('position'),
            'form_structure' => json_encode($request->input('form_structure')) // Save form as JSON
        ]);
        // dd($form);

        return response()->json(['success' => true, 'form' => $form]);
    }

    public function edit($id)
    {
        if (!Common::canManageLearning()) {
            return abort(403, 'Unauthorized access');
        }
        $page_title = 'Edit Evaluation Form';
        $resortId = $this->resort->resort_id;
        $form = EvaluationForm::where('resort_id', $resortId)->find($id);
        if (!$form) {
            abort(404, 'Evaluation form not found.');
        }
        $form->form_structure = json_decode($form->form_structure, true);
        return view('resorts.learning.evaluation.edit',compact('resortId','form','page_title'));
    }

    public function preview($id)
    {
        if (!Common::hasFullDataAccess()) {
            return abort(403, 'Unauthorized access');
        }
        $page_title = 'Preview Evaluation Form';
        $form = EvaluationForm::where('resort_id', $this->resort->resort_id)->findOrFail($id);
        $structure = json_decode($form->form_structure, true);
        if (is_string($structure)) $structure = json_decode($structure, true);
        $structure = is_array($structure) ? $structure : [];
        return view('resorts.learning.evaluation.preview', compact('page_title', 'form', 'structure'));
    }

    public function update(Request $request, $id)
    {
        if (!Common::canManageLearning()) {
            return abort(403, 'Unauthorized access');
        }
        $form = EvaluationForm::where('resort_id', $this->resort->resort_id)->find($id);
        if (!$form) {
            abort(404, 'Evaluation form not found.');
        }

        $validatedData = $request->validate([
            'form_name' => 'required|string|max:255',
            'form_structure' => 'required|string', // Ensure the form structure is valid JSON
        ]);

        // M5 / rule 9: once answered, the questions are locked (the name can still change).
        if (\App\Models\EvaluationFormResponse::where('form_id', $form->id)->exists()
            && json_decode($validatedData['form_structure'], true) != json_decode($form->getRawOriginal('form_structure'), true)) {
            return redirect()->back()->withInput()->withErrors(['form_structure' => 'This form already has answers, so its questions can no longer be changed.']);
        }

        $form->update([
            'form_name' => $validatedData['form_name'],
            'form_structure' => $validatedData['form_structure'], // Save updated structure
        ]);

        return redirect()->route('evaluation-form.index')->with('success', 'Form updated successfully.');
    }

    public function delete($id)
    {
        if (!Common::canManageLearning()) {
            return response()->json(['success' => false, 'message' => 'Only HR and L&D Managers can manage evaluation forms.'], 403);
        }
        $form = EvaluationForm::where('resort_id', $this->resort->resort_id)->find($id);
        if (!$form) {
            return response()->json(['success' => false, 'message' => 'Form not found.'], 404);
        }
        // M5 / rule 9: a form with answers is never deleted (its answers would be orphaned).
        if (\App\Models\EvaluationFormResponse::where('form_id', $form->id)->exists()) {
            return response()->json(['success' => false, 'message' => 'This form already has answers and cannot be deleted.'], 422);
        }
        $form->delete();

        return response()->json(['success' => 'Form deleted successfully.']);
    }

    // L3: saveResponse() (copied from the interview module, crashed on a missing class) removed with its route;
    // training answers are submitted from the mobile app (API\LearningController).

    // LR-01: viewResponse() removed — it had no live route (no
    // evaluation-form.viewResponse entry in routes/resort_route.php, unlike
    // its feedback-form counterpart), so it was unreachable dead code.


}
?>

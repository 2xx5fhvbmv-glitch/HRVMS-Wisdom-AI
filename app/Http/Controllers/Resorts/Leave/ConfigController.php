<?php

namespace App\Http\Controllers\Resorts\Leave;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Exports\EmployeeLeaveExport;
use App\Imports\ImportLeaves;
use Maatwebsite\Excel\Facades\Excel;
use App\Models\LeaveCategory;
use App\Models\TicketAgent;
use App\Models\ResortDivision;
use App\Models\ResortTransportation;
use App\Models\ResortBenifitGridChild;
use App\Models\ResortBenefitGradeLevelRank;
use App\Models\ResortBenefitGradeLevel;
use App\Jobs\ImportLeavesJob;
use App\Helpers\Common;
use Auth;
use Config;
use DB;
use Illuminate\Validation\Rule;

class ConfigController extends Controller
{
    public $resort;
    public function __construct()
    {
        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;
    }

    /**
     * L-08 (decided 2026-09-27): leave settings/categories/transport options/
     * import/export/template are HR-only — deliberately excludes GM (whose
     * Leave role is view-all + approve only, no settings), unlike the
     * hasFullDataAccess() gate used elsewhere. These actions had zero role
     * check before (resort-portal-login only).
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
        $page_title ='Leave Configuration';
        $resort_id = $this->resort->resort_id;
        $transportations = Config::get('settings.Transportations');
        $savedOptions = ResortTransportation::where('resort_id', $resort_id)
        ->pluck('transportation_option')
        ->toArray();
        $excludedLeaveTypes = ['Absent', 'Present'];
        $resort_divisions = ResortDivision::where('status', 'active')->where('resort_id',$resort_id)->get();
        $LeaveCategories = LeaveCategory::where('resort_id',$resort_id)
        ->whereNotIn('leave_type', $excludedLeaveTypes)->get();
        $eligibilty = config('settings.eligibilty');
        $TicketAgent = TicketAgent::where('resort_id', $this->resort->resort_id)->orderBy('id', 'desc')->pluck('agents_email');
        return view('resorts.leaves.config.index',compact('page_title','LeaveCategories','eligibilty','TicketAgent','transportations','savedOptions','resort_divisions'));
    }

    public function store_leaves_category(Request $request)
    {
        if ($deny = $this->requireHrAccess()) return $deny;

        // Validate input fields with conditional rules
        $resort_id = $this->resort->resort_id;
        $validatedData = $request->validate([
            'leave_type' => 'required|string|max:255',
            'number_of_days' => 'required|integer|min:1',
            'carry_forward' => 'required|in:1,0',
            'carry_max' => 'nullable|integer|min:0',
            'earned_leave' => 'required|in:1,0',
            'earned_max' => 'required_if:earned_leave,1|nullable|integer|min:0',
            'eligibility' => 'required|array',
            'frequency' => 'required|in:Weekly,Monthly,Quarterly,Yearly',
            'number_of_times' => 'nullable|integer|min:1',
            'color' => 'nullable|string|max:7',
            'is_paid' => 'required|in:paid,unpaid',
            'combine_with_other' => 'nullable|in:1,0',
            'leave_category' => [
                'nullable',
                'array',
                'required_if:combine_with_other,1',
                Rule::when((int) $request->input('combine_with_other') === 1, 'min:1'),
            ],
            'leave_category.*' => 'exists:leave_categories,id',
            'requires_travel_check' => 'nullable|in:0,1', // W2 expat travel gate
        ]);

        // "Day Off" is system-managed: guaranteed on resort creation (see
        // Admin/ResortsController::store()), so a second one here would
        // break every lookup that assumes exactly one per resort
        // (Common::getDayOffBalance() etc).
        if ($validatedData['leave_type'] === 'Day Off'
            && LeaveCategory::where('resort_id', $resort_id)->where('leave_type', 'Day Off')->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'A "Day Off" category already exists for this organization and is system-managed — it cannot be duplicated.'
            ], 422);
        }
        if ($validatedData['leave_type'] === 'Day Off'
            && ((int) ($validatedData['carry_max'] ?? 0) < 1 || (int) ($validatedData['carry_max'] ?? 0) > 12)) {
            return response()->json([
                'success' => false,
                'message' => 'Max Day Off accumulation must be between 1 and 12.'
            ], 422);
        }

        // When carry forward is Yes and no max is set, store null so all days can carry forward
        if (isset($validatedData['carry_forward']) && (int) $validatedData['carry_forward'] === 1) {
            $validatedData['carry_max'] = isset($validatedData['carry_max']) && $validatedData['carry_max'] !== '' && $validatedData['carry_max'] !== null
                ? (int) $validatedData['carry_max'] : null;
        } else {
            $validatedData['carry_max'] = null;
        }
        // Normalize leave_category: store as comma-separated string (1 or more IDs when combining)
        $validatedData['leave_category'] = isset($validatedData['leave_category']) && is_array($validatedData['leave_category'])
            ? implode(',', array_filter(array_map('trim', $validatedData['leave_category'])))
            : '';
        if ((int) ($request->combine_with_other ?? 0) !== 1) {
            $validatedData['leave_category'] = '';
        }
        // Ensure NOT NULL string columns get a value (DB may not accept null)
        $validatedData['number_of_times'] = isset($validatedData['number_of_times']) && $validatedData['number_of_times'] !== '' && $validatedData['number_of_times'] !== null
            ? (string) $validatedData['number_of_times'] : '';
        $validatedData['color'] = !empty($validatedData['color']) ? $validatedData['color'] : '#A264F7';
        $validatedData['leave_category'] = $validatedData['leave_category'] ?? '';

        $validatedData['requires_travel_check'] = (int) $request->boolean('requires_travel_check');

        try {
            $validatedData['resort_id'] = $resort_id;
            $validatedData['eligibility'] = is_array($request->eligibility ?? null)
                ? implode(',', $request->eligibility)
                : '';

            // Store data in the database
            LeaveCategory::create($validatedData);
        
            // Fetch updated leave categories for this resort
            $savedLeaveCategory = LeaveCategory::where('resort_id', $resort_id)->get();
        
            return response()->json([
                'success' => true,
                'message' => 'Leave category added successfully!',
                'leaveCategoriesHtml' => view('resorts.renderfiles.leave_categories', ['LeaveCategories' => $savedLeaveCategory])->render()
            ]);
        } catch (\Exception $e) {
            \Log::error('Leave Category Store Error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            $message = config('app.debug') ? 'Failed to save: ' . $e->getMessage() : 'Failed to save data. Please try again later.';
            return response()->json([
                'success' => false,
                'message' => $message
            ], 500);
        }
        
    }

    public function update_leaves_category(Request $request, $id)
    {
        if ($deny = $this->requireHrAccess()) return $deny;

        // dd($request);
        $validatedData = $request->validate([
            'leave_type' => 'required|string|max:255',
            'number_of_days' => 'required|integer|min:1',
            'carry_forward' => 'required|in:1,0',
            'carry_max' => 'nullable|integer|min:0',
            'earned_leave' => 'required|in:1,0',
            'earned_max' => 'required_if:earned_leave,1|nullable|integer|min:0',
            'eligibility' => 'required|array',
            'frequency' => 'required|in:Weekly,Monthly,Quarterly,Yearly',
            'number_of_times' => 'nullable|integer|min:1',
            'color' => 'nullable|string|max:7',
            'is_paid' => 'required|in:paid,unpaid',
            'combine_with_other' => 'required|in:1,0',
            'leave_category' => [
                'nullable',
                'array',
                'required_if:combine_with_other,1',
                Rule::when((int) $request->input('combine_with_other') === 1, 'min:1'),
            ],
            'leave_category.*' => 'exists:leave_categories,id',
            'requires_travel_check' => 'nullable|in:0,1', // W2 expat travel gate
        ]);

        $leaveCategory = LeaveCategory::where('id', $id)
            ->where('resort_id', $this->resort->resort_id)
            ->first();
        if (!$leaveCategory) {
            return response()->json(['success' => false, 'message' => 'Leave category not found.'], 404);
        }

        // "Day Off" is system-managed (drives duty-roster accumulation) —
        // its leave_type can't be renamed away, though every other field
        // (color, eligibility, etc.) stays editable normally.
        if ($leaveCategory->leave_type === 'Day Off' && $validatedData['leave_type'] !== 'Day Off') {
            return response()->json([
                'success' => false,
                'message' => 'The "Day Off" category is system-managed and cannot be renamed.'
            ], 422);
        }
        if ($leaveCategory->leave_type === 'Day Off'
            && ((int) ($validatedData['carry_max'] ?? 0) < 1 || (int) ($validatedData['carry_max'] ?? 0) > 12)) {
            return response()->json([
                'success' => false,
                'message' => 'Max Day Off accumulation must be between 1 and 12.'
            ], 422);
        }

        // When carry forward is Yes and no max is set, store null so all days can carry forward
        if (isset($validatedData['carry_forward']) && (int) $validatedData['carry_forward'] === 1) {
            $validatedData['carry_max'] = isset($validatedData['carry_max']) && $validatedData['carry_max'] !== '' && $validatedData['carry_max'] !== null
                ? (int) $validatedData['carry_max'] : null;
        } else {
            $validatedData['carry_max'] = null;
        }
        // Normalize leave_category: store as comma-separated string (1 or more IDs when combining)
        if ((int) ($request->combine_with_other ?? 0) === 1 && !empty($validatedData['leave_category']) && is_array($validatedData['leave_category'])) {
            $validatedData['leave_category'] = implode(',', array_filter(array_map('trim', $validatedData['leave_category'])));
        } else {
            $validatedData['leave_category'] = '';
        }
        $validatedData['eligibility'] = implode(',', $request->eligibility);
        if ($request->has('requires_travel_check')) {
            $validatedData['requires_travel_check'] = (int) $request->boolean('requires_travel_check');
        }

        $leaveCategory->update($validatedData);
        return response()->json(['success' => true,'message' => 'Leave category updated successfully!']);
    }

    public function delete_leaves_category($id)
    {
        if ($deny = $this->requireHrAccess()) return $deny;

        DB::beginTransaction();
        try {
            $resort_id = $this->resort->resort_id;

            // Check if the leave category exists and belongs to this resort
            $leaveCategory = LeaveCategory::where('id', $id)->where('resort_id', $resort_id)->first();
            if (!$leaveCategory) {
                return response()->json([
                    'success' => false,
                    'message' => 'Leave category not found.'
                ], 404);
            }

            // "Day Off" is system-managed (drives duty-roster accumulation)
            // and can never be deleted.
            if ($leaveCategory->leave_type === 'Day Off') {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'The "Day Off" category is system-managed and cannot be deleted.'
                ], 422);
            }

            // Check if the leave category is in use
            if (ResortBenifitGridChild::where('leave_cat_id', $id)->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot delete leave category because it is in use.'
                ], 400);
            }

            // Delete the leave category
            $leaveCategory->delete();
            DB::commit();
            $savedLeaveCategory = LeaveCategory::where('resort_id', $resort_id)->get();

            return response()->json([
                'success' => true,
                'message' => 'Leave category deleted successfully!',
                'leaveCategoriesHtml' => view('resorts.renderfiles.leave_categories', ['LeaveCategories' => $savedLeaveCategory])->render()
            ]);
        }
        catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::emergency("Message: " . $e->getMessage());
    
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete Leave Category: ' . $e->getMessage(),
            ], 500);
        }
    } 

    public function getEligibleLeaves(Request $request)
    {
        // The Benefit Grid form's "Applies to Rank(s)" multi-select sends
        // ranks directly — that's the primary path now (leave eligibility
        // is rank-based, not grade-based). Fall back to resolving via the
        // grade NAME (e.g. "HOD L1") only when ranks weren't sent, for any
        // caller still using the older emp_grade-only lookup.
        $ranks = collect($request->input('ranks', []))->filter(fn ($r) => $r !== null && $r !== '')->values();

        if ($ranks->isEmpty()) {
            $empGradeName = trim((string) $request->input('emp_grade'));
            $gradeLevelId = ResortBenefitGradeLevel::where('resort_id', $this->resort->resort_id)
                ->where('name', $empGradeName)
                ->value('id');

            // leave_categories.eligibility is a CSV of numeric RANK ids
            // (matches FinalSettlementService's own FIND_IN_SET usage and
            // how this table is seeded) — NOT the Benefit Grid grade
            // tag/id. Translate the selected grade tag to its mapped
            // rank(s) first, then match on any of those.
            $ranks = $gradeLevelId
                ? ResortBenefitGradeLevelRank::where('resort_id', $this->resort->resort_id)
                    ->where('grade_level_id', $gradeLevelId)
                    ->pluck('rank')
                : collect();
        }

        $query = LeaveCategory::where('resort_id', $this->resort->resort_id);
        $query->where(function ($q) use ($ranks) {
            foreach ($ranks as $rank) {
                $q->orWhereRaw("FIND_IN_SET(?, eligibility)", [$rank]);
            }
        });
        $leaves = $ranks->isEmpty() ? collect() : $query->get();

        return response()->json([
            'success' => true,
            'data' => $leaves,
            'isViewMode' => false, // Add this if you need to check for view mode dynamically
        ]);
    }

    public function submitTransportationOptions(Request $request)
    {
        if ($deny = $this->requireHrAccess()) return $deny;

        $resort_id = $this->resort->resort_id;
        $transportationOptions = $request->input('transportation_options');

        // Normalize to array (unchecked = not sent, so we get null; allow empty array to clear all)
        $selected = is_array($transportationOptions) ? array_values(array_filter($transportationOptions)) : [];

        // Remove any saved options for this resort that are no longer selected
        ResortTransportation::where('resort_id', $resort_id)->delete();

        // Save selected options
        foreach ($selected as $option) {
            $option = is_string($option) ? trim($option) : $option;
            if ($option !== '') {
                ResortTransportation::create([
                    'resort_id' => $resort_id,
                    'transportation_option' => $option,
                ]);
            }
        }

        $message = count($selected) > 0
            ? 'Transportation options updated successfully.'
            : 'Transportation options cleared.';
        return redirect()->back()->with('success', $message);
    }

    public function storeOccupancy(Request $request)
    {
        // Validate the incoming data
        $request->validate([
            'start_date' => 'required|date',
            'end_date' => 'required|date',
            'occupancy_percentage' => 'required|numeric|max:100',
        ]);

        $startDate = Carbon::createFromFormat('m/d/Y', $request->start_date);
        $endDate = Carbon::createFromFormat('m/d/Y', $request->end_date);
        $occupancyPercentage = $request->occupancy_percentage;

        // Loop through each day in the selected date range
        $currentDate = $startDate;
        while ($currentDate->lte($endDate)) {
            // Save the occupancy for each date
            Occupancy::create([
                'date' => $currentDate->format('Y-m-d'),
                'occupancy_percentage' => $occupancyPercentage,
                'resort_id' => auth()->user()->resort_id, // Assuming the resort_id is associated with the logged-in user
            ]);

            // Move to the next day
            $currentDate->addDay();
        }

        return response()->json(['success' => true, 'msg' => 'Occupancy percentages saved successfully.']);
    }

    public function exportLeave(Request $request)
    {
        if ($deny = $this->requireHrAccess()) return $deny;

        $request->validate([
            'start_date' => 'required|string|regex:/^\d{2}-\d{2}-\d{4}$/',
            'end_date'   => 'required|string|regex:/^\d{2}-\d{2}-\d{4}$/',
        ], [
            'start_date.required' => 'Start date is required.',
            'end_date.required'   => 'End date is required.',
            'start_date.regex'   => 'Start date must be in dd-mm-yyyy format.',
            'end_date.regex'     => 'End date must be in dd-mm-yyyy format.',
        ]);

        $resort_id = $this->resort->resort_id;
        $start_date = \Carbon\Carbon::createFromFormat('d-m-Y', $request->start_date)->format('Y-m-d');
        $end_date   = \Carbon\Carbon::createFromFormat('d-m-Y', $request->end_date)->format('Y-m-d');

        if ($start_date > $end_date) {
            return back()->withErrors(['end_date' => 'End date must be on or after start date.']);
        }

        return Excel::download(
            new EmployeeLeaveExport($resort_id, null, null, null, null, $start_date, $end_date),
            'EmployeesLeaves.xlsx'
        );
    }

    public function downloadLeaveTemplate()
    {
        if ($deny = $this->requireHrAccess()) return $deny;

        $resort_id = $this->resort->resort_id;
        return Excel::download(
            new EmployeeLeaveExport($resort_id, null, null, null, null, null, null),
            'Leave_Import_Template.xlsx'
        );
    }

    public function ImportLeave(Request $request)
    {
        if ($deny = $this->requireHrAccess()) return $deny;

        $validator = \Validator::make($request->all(), [
            'UploadImportleave' => [
                'required',
                'file',
                'mimes:xlsx',
                'mimetypes:application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ],
        ], [
            'UploadImportleave.required' => 'Please select a file to upload.',
            'UploadImportleave.file'     => 'The uploaded file must be a valid file.',
            'UploadImportleave.mimes'    => 'Only Excel (.xlsx) files are allowed. Please upload an xlsx file.',
            'UploadImportleave.mimetypes'=> 'Only Excel (.xlsx) files are allowed. Please upload an xlsx file.',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first('UploadImportleave')]);
        }

        $filePath = $request->file('UploadImportleave')->store('imports');

        ImportLeavesJob::dispatch($filePath, auth('resort-admin')->user()->resort_id);

        return response()->json([
            'success'  => true,
            'message'  => 'Leave import has been queued. Data will be saved shortly.',
        ]);
    }
}
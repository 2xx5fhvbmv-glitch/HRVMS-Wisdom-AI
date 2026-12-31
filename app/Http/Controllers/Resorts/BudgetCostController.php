<?php

namespace App\Http\Controllers\Resorts;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Auth;
use App\Models\ResortAdmin;
use App\Models\ResortRole;
use App\Models\ResortModule;
use App\Models\ResortPermission;
use App\Models\ResortModulePermission;
use App\Models\ResortRoleModulePermission;
use App\Models\ResortBudgetCost;
use App\Helpers\Common;

class BudgetCostController extends Controller
{
    public function __construct()
    {
        // W-03: budget cost items (allowances/benefits/rates) — HR/Finance only.
        if (Common::budgetAccessLevel() !== 'full') {
            abort(403, 'Unauthorized access');
        }
    }

    public function index()
    {
        
        $page_title = 'Budget Cost';
        $resort_id = Auth::guard('resort-admin')->user()->resort_id;
        
        return view('resorts.budgetcost.index')->with(
            compact('page_title','resort_id'));
    }

    public function costlist(Request $request)
    {
        if ($request->ajax()) 
        {
            $search =  $request->input('search');
            $resort_id = Auth::guard('resort-admin')->user()->resort_id;

            $tableData = ResortBudgetCost::where('resort_id', $resort_id)
                ->when($search, function ($query, $search) {
                    $query->where(function ($q) use ($search) {
                        $q->where('cost_title', 'LIKE', '%' . $search . '%')
                        ->orWhere('particulars', 'LIKE', '%' . $search . '%')
                        ->orWhere('amount', 'LIKE', '%' . $search . '%')
                        ->orWhere('amount_unit', 'LIKE', '%' . $search . '%')
                        ->orWhere('cost_type', 'LIKE', '%' . $search . '%')
                        ->orWhere('details', 'LIKE', '%' . $search . '%')
                        ->orWhere('cost_type', 'LIKE', '%' . $search . '%')
                        ->orWhere('frequency', 'LIKE', '%' . $search . '%');
                    });
                })
                ->orderBy('updated_at', 'DESC')
                ->get();
                // dd($tableData);

            return datatables()->of($tableData)
                ->addColumn('action', function ($row) {
                    return '
                        <div class="d-flex align-items-center">
                            <a href="#" class="btn-lg-icon icon-bg-green me-1 edit-row-btn"
                            data-cost-id="' . htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '">
                                <img src="' . asset('resorts_assets/images/edit.svg') . '" alt="" class="img-fluid" />
                            </a>
                            <a href="#" class="btn-lg-icon icon-bg-red delete-row-btn"
                            data-cost-id="' . htmlspecialchars($row->id, ENT_QUOTES, 'UTF-8') . '">
                                <img src="' . asset('resorts_assets/images/trash-red.svg') . '" alt="" class="img-fluid" />
                            </a>
                        </div>';
                })
                ->editColumn('status', function ($row) {
                    $statusClass = $row->status === "active" ? 'text-success' : 'text-danger';
                    $statusLabel = e(ucfirst((string) $row->status));
                    return '<span class="' . $statusClass . '">' . $statusLabel . '</span>';
                })
                ->editColumn('is_payroll_allowance', function ($row) {
                    $isPayrollAllowanceClass = $row->is_payroll_allowance === 1 ? 'text-success' : 'text-danger';
                    $isPayrollAllowanceLabel = ucfirst($row->is_payroll_allowance === 1 ? 'yes' : 'no');
                    return '<span class="' . $isPayrollAllowanceClass . '">' . $isPayrollAllowanceLabel . '</span>';
                })
                // Audit run-5: was escapeColumns([]) — every HR-typed column (cost_title, particulars, details…) went out raw.
                ->rawColumns(['action', 'status', 'is_payroll_allowance'])
                ->make(true);
        }
    }
    public function store_costs(Request $request)
    {
        // WFP audit M6 (rules 6 and 9): the create path checks what the inline edit already checks — a name, an
        // amount of 0 or more, status active/inactive, payroll flag yes/no (was copied in as typed: -500, 'banana', 5).
        $v = \Validator::make($request->all(), [
            'cost' => 'nullable|string|max:255|required_without:cost_name',
            'cost_name' => 'nullable|string|max:255',
            'particulars' => 'nullable|string|max:255',
            'amount' => 'required|numeric|min:0',
            'status' => 'required|in:active,inactive',
            'is_payroll_allowance' => 'nullable|in:0,1',
        ], ['amount.min' => 'Amount is not accepted negative value', 'cost.required_without' => 'The cost name is required.']);
        if ($v->fails()) {
            return response()->json(['success' => false, 'message' => $v->errors()->first(), 'errors' => $v->errors()], 422);
        }

        try {
            $resort_id = Auth::guard('resort-admin')->user()->resort_id;

            // Comma-serialise the multi-select benefit_grid_levels list
            // before persist. The form posts an array (e.g. ["1","8"]);
            // we store "1,8" so Common::computeBudgetCostMonthlyValue's
            // explode(',') reader picks it up. NULL when the user didn't
            // tick anything = "all grades" (backward-compatible default).
            $gridLevels = $request->input('benefit_grid_levels');
            if (is_array($gridLevels)) {
                $gridLevels = implode(',', array_filter(array_map('intval', $gridLevels)));
            }
            $gridLevels = $gridLevels === '' ? null : $gridLevels;

            $cost = new ResortBudgetCost();
            $cost->resort_id = $resort_id;
            $cost->cost_title = $request->filled('cost') ? $request->cost : $request->cost_name;
            $cost->particulars = ucwords($request->particulars);
            $cost->amount = $request->amount;
            $cost->amount_unit = $request->amount_unit;
            $cost->cost_type = $request->cost_type;
            $cost->frequency = $request->frequency;
            $cost->details = $request->details;
            $cost->benefit_grid_levels = $gridLevels;
            $cost->status = $request->status;
            $cost->is_payroll_allowance = $request->is_payroll_allowance ?? 0;
            $cost->save();

            return response()->json(['success' => true, 'message' => 'Cost added successfully.']);

        } catch( \Exception $e ) {
            \Log::emergency( "File: ".$e->getFile() );
            \Log::emergency( "Line: ".$e->getLine() );
            \Log::emergency( "Message: ".$e->getMessage() );
      
            return response()->json(['success' => false, 'message' => 'Failed to add cost.']);
        }
    }

    public function inlinecostUpdate(Request $request, $id)
    {
        // Scoped — bare find($id) let any resort-admin rewrite another
        // resort's budget cost line item.
        $cost = ResortBudgetCost::where('resort_id', Auth::guard('resort-admin')->user()->resort_id)->find($id);

        if (!$cost) {
            return response()->json(['success' => false, 'message' => 'Cost not found.']);
        }
        
        // Validate incoming request
        $request->validate([
            'cost_title' => 'required|string|max:255',
            'particulars' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0',
            'amount_unit' => 'required',
            'cost_type' => 'required|string|max:255',
            'frequency' => 'required|string|max:255',
            'details' => 'required|string|max:255',
            'status' => 'required|in:active,inactive',
            'is_payroll_allowance' => 'required|in:0,1',
        ], [
            'amount.min' => 'Amount is not accepted negative value',
        ]);

        try {
            // Update the division's attributes
            $cost->cost_title = $request->input('cost_title');
            $cost->particulars = ucwords($request->input('particulars'));
            $cost->amount = $request->input('amount');
            $cost->amount_unit = $request->input('amount_unit');
            $cost->cost_type = $request->input('cost_type');
            $cost->frequency = $request->input('frequency');
            $cost->details = $request->input('details');
            $cost->status = $request->input('status');
            $cost->is_payroll_allowance = $request->input('is_payroll_allowance', 0); // Default to 0 if not provided

            // Benefit-grade scope. Accepts either the array form posted
            // by the multi-select or the comma-string form posted by the
            // inline-edit row. NULL when blank = "all grades".
            $gridLevels = $request->input('benefit_grid_levels');
            if (is_array($gridLevels)) {
                $gridLevels = implode(',', array_filter(array_map('intval', $gridLevels)));
            }
            $cost->benefit_grid_levels = $gridLevels === '' ? null : $gridLevels;

            // Save the changes
            $cost->save();

            // Return a JSON response
            return response()->json(['success' => true, 'message' => 'Cost updated successfully.']);
        } catch( \Exception $e ) {
            \Log::emergency( "File: ".$e->getFile() );
            \Log::emergency( "Line: ".$e->getLine() );
            \Log::emergency( "Message: ".$e->getMessage() );
      
            return response()->json(['success' => false, 'message' => 'Failed to update cost.']);
        }
    }

    public function destroy_costs($id)
    {
        try {
            // Scoped — bare findOrFail($id) let any resort-admin delete
            // another resort's budget cost line item.
            $cost = ResortBudgetCost::where('resort_id', Auth::guard('resort-admin')->user()->resort_id)->findOrFail($id);
            // WFP audit H5 (rule 7): a cost item used by employees' allowances or budget cost settings is kept (the
            // allowance FK cascaded and silently removed payroll allowances; now RESTRICT, migration 2026_12_31_1401).
            $inUse = \DB::table('employees_allowance')->where('allowance_id', $cost->id)->exists();
            foreach (['resort_employee_budget_cost_configurations', 'resort_vacant_budget_cost_configurations', 'resort_vacant_budget_cost_assignments', 'resort_budget_cost_assignments'] as $t) {
                if (!$inUse && \Schema::hasTable($t) && \Schema::hasColumn($t, 'resort_budget_cost_id')) {
                    $inUse = \DB::table($t)->where('resort_budget_cost_id', $cost->id)->exists();
                }
            }
            if ($inUse) {
                return response()->json(['success' => false, 'message' => 'Cannot delete this cost: employees\' allowances or budget settings use it. Make it inactive instead.']);
            }
            $cost->delete();  // Soft delete if you're using soft deletes, otherwise use forceDelete()

            return response()->json(['success' => true, 'message' => 'Cost deleted successfully.']);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to delete cost.']);
        }
    }
}
?>
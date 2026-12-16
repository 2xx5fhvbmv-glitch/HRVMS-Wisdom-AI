<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\LeaveCategory;
use App\Services\Leave\LeaveTravelGate;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** W2: the mobile app asks this while the employee picks leave dates; the same check runs again on submit. */
class LeaveTravelCheckController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth:api');
    }

    public function __invoke(Request $request)
    {
        $user = Auth::guard('api')->user();
        $employee = $user?->GetEmployee;
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Employee not found.'], 403);
        }
        $request->validate([
            'leave_category_id' => ['required', 'integer', Rule::exists('leave_categories', 'id')->where('resort_id', $employee->resort_id)],
            'from_date' => 'required|date_format:Y-m-d',
            'to_date' => 'required|date_format:Y-m-d|after_or_equal:from_date',
        ]);
        $warnings = LeaveTravelGate::check($employee, Carbon::parse($request->from_date), Carbon::parse($request->to_date),
            LeaveCategory::find($request->leave_category_id));

        return response()->json(['success' => true, 'travel_warnings' => $warnings]);
    }
}

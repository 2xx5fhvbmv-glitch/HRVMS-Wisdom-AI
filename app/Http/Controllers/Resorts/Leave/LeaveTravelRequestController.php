<?php

namespace App\Http\Controllers\Resorts\Leave;

use App\Helpers\Common;
use App\Http\Controllers\Controller;
use App\Services\Leave\LeaveTravelRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Wave B: Leave › Travel requests — employees ask for a typed transfer or a ticket; HR books or cancels. */
class LeaveTravelRequestController extends Controller
{
    public function index(Request $request)
    {
        $admin = Auth::guard('resort-admin')->user();
        $employee = $admin->GetEmployee;
        $isHr = Common::isHR();
        $requests = DB::table('leave_travel_requests as r')
            ->join('employees as e', 'e.id', '=', 'r.employee_id')->join('resort_admins as a', 'a.id', '=', 'e.Admin_Parent_id')
            ->leftJoin('child_file_management as f', 'f.id', '=', 'r.ticket_file_id')
            ->where('r.resort_id', $admin->resort_id)
            ->when(!$isHr, fn ($q) => $q->where('r.employee_id', $employee->id ?? 0))
            ->when($request->filled('status'), fn ($q) => $q->where('r.status', $request->query('status')))
            ->orderByRaw("r.status = 'requested' desc")->orderBy('r.travel_date')->limit(300)
            ->get(['r.*', 'a.first_name', 'a.last_name', 'e.Emp_id', 'f.unique_id as ticket_unique_id']);
        $leaves = $employee ? DB::table('employees_leaves')->where('resort_id', $admin->resort_id)->where('emp_id', $employee->id)
            ->whereIn('status', ['Pending', 'Approved'])->where('to_date', '>=', now()->subDays(30)->toDateString())
            ->orderBy('from_date')->get(['id', 'from_date', 'to_date']) : collect();
        $page_title = 'Travel requests';
        $transferTypes = LeaveTravelRequests::TRANSFER_TYPES;
        return view('resorts.leaves.travel_requests', compact('requests', 'leaves', 'isHr', 'page_title', 'transferTypes'));
    }

    public function store(Request $request)
    {
        $admin = Auth::guard('resort-admin')->user();
        $employee = $admin->GetEmployee;
        abort_unless($employee, 403);
        $data = $request->validate(LeaveTravelRequests::rules((int) $admin->resort_id, (int) $employee->id));
        LeaveTravelRequests::create($employee, $data);
        return back()->with('success', 'Request sent to HR.');
    }

    public function decide(Request $request, $id)
    {
        abort_unless(Common::isHR(), 403);
        $admin = Auth::guard('resort-admin')->user();
        $data = $request->validate([
            'status' => 'required|in:booked,cancelled',
            'booking_reference' => 'nullable|string|max:60',
            'ticket' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240',
        ]);
        $row = DB::table('leave_travel_requests')->where('resort_id', $admin->resort_id)->where('id', (int) $id)->first();
        abort_unless($row, 404);
        $result = LeaveTravelRequests::decide($row, $data['status'], $data['booking_reference'] ?? null, $request->file('ticket'), (int) $admin->id);
        return back()->with($result['ok'] ? 'success' : 'error', $result['ok'] ? 'Request updated.' : $result['message']);
    }

    /** JSON for the employee profile: one employee's transfers and tickets (HR, or the employee themself). */
    public function forEmployee($employeeId)
    {
        $admin = Auth::guard('resort-admin')->user();
        $employeeId = (int) $employeeId;
        abort_unless(Common::isHR() || (int) ($admin->GetEmployee->id ?? 0) === $employeeId, 403);
        $rows = LeaveTravelRequests::forEmployee((int) $admin->resort_id, $employeeId)->map(fn ($r) => [
            'id' => $r->id, 'label' => LeaveTravelRequests::label((array) $r), 'travel_date' => $r->travel_date, 'status' => $r->status,
            'booking_reference' => $r->booking_reference,
            'ticket_url' => $r->ticket_unique_id ? route('FileManage.download', $r->ticket_unique_id) : null,
        ]);
        return response()->json(['success' => true, 'data' => $rows]);
    }
}

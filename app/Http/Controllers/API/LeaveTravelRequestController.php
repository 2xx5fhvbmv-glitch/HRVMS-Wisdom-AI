<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Leave\LeaveTravelRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/** Wave B: the employee's own transfer / ticket requests from the mobile app. */
class LeaveTravelRequestController extends Controller
{
    public function index()
    {
        $employee = $this->employee();
        return response()->json(['success' => true, 'data' => LeaveTravelRequests::forEmployee((int) $employee->resort_id, (int) $employee->id)
            ->map(fn ($r) => collect((array) $r)->except(['ticket_file_id', 'ticket_unique_id'])->put('label', LeaveTravelRequests::label((array) $r))->put('has_ticket', (bool) $r->ticket_unique_id))]);
    }

    public function store(Request $request)
    {
        $employee = $this->employee();
        $v = Validator::make($request->all(), LeaveTravelRequests::rules((int) $employee->resort_id, (int) $employee->id));
        if ($v->fails()) {
            return response()->json(['success' => false, 'errors' => $v->errors()], 422);
        }
        return response()->json(['success' => true, 'data' => ['id' => LeaveTravelRequests::create($employee, $v->validated())]], 201);
    }

    /** The ticket file of one of the employee's OWN requests (mobile-safe: api guard, ownership checked, StorageHelper). */
    public function ticket($id)
    {
        $employee = $this->employee();
        $row = \Illuminate\Support\Facades\DB::table('leave_travel_requests')->where('resort_id', $employee->resort_id)
            ->where('employee_id', $employee->id)->where('id', (int) $id)->whereNotNull('ticket_file_id')->first();
        $file = $row ? \App\Models\ChildFileManagement::where('resort_id', $employee->resort_id)->find($row->ticket_file_id) : null;
        $data = $file ? \App\Services\Files\FileAccess::read($file) : null;
        if ($data === null) {
            return response()->json(['success' => false, 'message' => 'Ticket not found.'], 404);
        }
        \Illuminate\Support\Facades\DB::table('file_download_logs')->insert([
            'resort_id' => $file->resort_id, 'file_id' => $file->id, 'downloaded_by' => \Illuminate\Support\Facades\Auth::guard('api')->id(),
            'ip' => request()->ip(), 'user_agent' => substr((string) request()->userAgent(), 0, 255), 'created_at' => now(),
        ]);
        return response()->streamDownload(fn () => print($data), basename(str_replace('\\', '/', (string) $file->File_Name)) ?: 'ticket', ['Content-Type' => 'application/octet-stream']);
    }

    private function employee()
    {
        $employee = Auth::guard('api')->user()->GetEmployee ?? null;
        abort_unless($employee, 403);
        return $employee;
    }
}

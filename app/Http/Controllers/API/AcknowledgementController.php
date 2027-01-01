<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\AcknowledgementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** F8 mobile: accept a document (e-signature "Accept") and list my acknowledgements. Own employee only. */
class AcknowledgementController extends Controller
{
    public function store(Request $request)
    {
        $employee = Auth::guard('api')->user()?->GetEmployee;
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Employee not found'], 404);
        }
        $data = $request->validate([
            'subject_type' => 'required|string|in:' . implode(',', AcknowledgementService::SUBJECTS),
            'subject_id'   => 'required|integer',
            'method'       => 'required|in:file,draw,type',
            'signature'    => 'nullable|string|max:700000',
            'typed_name'   => 'nullable|string|max:100',
            'accept'       => 'accepted',
        ]);
        $row = AcknowledgementService::accept($employee, $data['subject_type'], $data['subject_id'], $data['method'],
            $data['signature'] ?? null, $data['typed_name'] ?? null);
        return response()->json(['success' => true, 'message' => 'Accepted.', 'data' => $row], 201);
    }

    /** Client CR item 5: documents I still have to sign (policy files carry no preview text; open them via the file list). */
    public function pending()
    {
        $employee = Auth::guard('api')->user()?->GetEmployee;
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Employee not found'], 404);
        }
        return response()->json(['success' => true, 'data' => AcknowledgementService::pendingFor($employee)]);
    }

    public function index()
    {
        $employee = Auth::guard('api')->user()?->GetEmployee;
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Employee not found'], 404);
        }
        $rows = DB::table('acknowledgements')->where('resort_id', $employee->resort_id)->where('employee_id', $employee->id)
            ->orderByDesc('id')->limit(200)->get(['id', 'subject_type', 'subject_id', 'document_hash', 'channel', 'signed_at']);
        return response()->json(['success' => true, 'data' => $rows]);
    }
}

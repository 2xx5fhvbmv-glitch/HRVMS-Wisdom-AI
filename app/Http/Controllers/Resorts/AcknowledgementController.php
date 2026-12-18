<?php

namespace App\Http\Controllers\Resorts;

use App\Http\Controllers\Controller;
use App\Services\AcknowledgementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** F8 web: the shared e-signature modal (resorts/partials/esign-modal) posts its Accept here. */
class AcknowledgementController extends Controller
{
    public function store(Request $request)
    {
        $employee = Auth::guard('resort-admin')->user()?->GetEmployee;
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Only employees can accept documents.'], 403);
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
        return response()->json(['success' => true, 'message' => 'Accepted.', 'data' => $row]);
    }
}

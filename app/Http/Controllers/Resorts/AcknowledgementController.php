<?php

namespace App\Http\Controllers\Resorts;

use App\Helpers\Common;
use App\Http\Controllers\Controller;
use App\Models\ChildFileManagement;
use App\Services\AcknowledgementService;
use App\Services\Files\FileAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** F8 web: the shared e-signature modal (resorts/partials/esign-modal) posts its Accept here. */
class AcknowledgementController extends Controller
{
    /** Client CR item 5: "Documents to sign" — my policies / do's & don'ts, and for HR who has signed each. */
    public function index()
    {
        $admin = Auth::guard('resort-admin')->user();
        $employee = $admin?->GetEmployee;
        if (!$employee) {
            abort(403, 'Only employees have documents to sign.');
        }
        $items = AcknowledgementService::pendingFor($employee);
        $signedCounts = [];
        $staff = 0;
        if (Common::isHR($employee)) {
            $staff = DB::table('employees')->where('resort_id', $employee->resort_id)->whereIn('status', \App\Models\Employee::LOGIN_ALLOWED_STATUSES)->count();
            // Counted per subject (any version); a changed document shows the employee as unsigned on their own list.
            $signedCounts = DB::table('acknowledgements')->where('resort_id', $employee->resort_id)
                ->whereIn('subject_type', ['policy-file', 'onboarding-dos-donts'])->whereNotNull('employee_id')
                ->selectRaw("CONCAT(subject_type, '|', subject_id) k, COUNT(DISTINCT employee_id) n")->groupBy('subject_type', 'subject_id')
                ->pluck('n', 'k')->all();
        }
        return view('resorts.acknowledgements.index', [
            'page_title' => 'Documents to sign', 'items' => $items, 'signedCounts' => $signedCounts, 'staff' => $staff,
        ]);
    }

    /** Inline preview of a Company Policies file for the Accept modal — only files AcknowledgementService allows. */
    public function file($id)
    {
        $admin = Auth::guard('resort-admin')->user();
        if (AcknowledgementService::documentFor('policy-file', $id, (int) $admin->resort_id) === null) {
            abort(404);
        }
        $file = ChildFileManagement::where('resort_id', $admin->resort_id)->findOrFail((int) $id);
        $data = FileAccess::read($file);
        if ($data === null) {
            abort(404, 'This file is no longer available or cannot be opened.');
        }
        $name = basename(str_replace('\\', '/', (string) $file->File_Name));
        $ext = strtolower(pathinfo(str_replace('.enc', '', $name ?: $file->File_Path), PATHINFO_EXTENSION));
        $types = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'txt' => 'text/plain'];
        $type = $types[$ext] ?? 'application/octet-stream';
        return response($data, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => ($type === 'application/octet-stream' ? 'attachment' : 'inline') . '; filename="' . addslashes($name) . '"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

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

<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\JobDescriptionEmployeeRecord;
use App\Models\ResortDepartment;
use App\Models\ResortPosition;
use App\Helpers\Common;
use App\Helpers\StorageHelper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Validator;

/**
 * Mobile side of Part 2.5 — an employee's own view of the job descriptions
 * issued to them, plus consent/decline. The web-portal controller
 * (Resorts\TalentAcquisition\JobDescriptionController) owns issuance;
 * this one only ever touches the current employee's own records.
 */
class JobDescriptionController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth:api');
    }

    public function index()
    {
        $employee = Auth::guard('api')->user()->GetEmployee;
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Employee not found'], 200);
        }

        $records = JobDescriptionEmployeeRecord::where('employee_id', $employee->id)
            ->orderBy('id', 'DESC')
            ->with('jobDescription:id,Position_id,Department_id')
            ->get(['id', 'job_description_id', 'status', 'sent_at', 'signed_at', 'decline_reason', 'created_at',
                'employer_signatory_name', 'employer_signatory_designation', 'employer_name', 'employer_signature_path', 'employee_signature_path'])
            ->map(fn ($r) => [
                'id'             => $r->id,
                'job_title'      => optional(ResortPosition::find(optional($r->jobDescription)->Position_id))->position_title,
                'department'     => optional(ResortDepartment::find(optional($r->jobDescription)->Department_id))->name,
                'status'         => $r->status,
                'can_act'        => $r->status === 'Pending',
                'sent_at'        => $r->sent_at,
                'signed_at'      => $r->signed_at,
                'decline_reason' => $r->decline_reason,
            ] + $this->signatures($r));

        return response()->json(['success' => true, 'data' => $records]);
    }

    public function show($id)
    {
        $employee = Auth::guard('api')->user()->GetEmployee;
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Employee not found'], 200);
        }

        $record = JobDescriptionEmployeeRecord::where('employee_id', $employee->id)->find($id);
        if (!$record) {
            return response()->json(['success' => false, 'message' => 'Job description not found'], 404);
        }

        // Only what the app shows. The record also holds the employee's DOB, ID card number, addresses, both signature
        // storage paths and the HR signatory's ID card number — none of that goes to the app.
        $jd = $record->jobDescription;
        $data = [
            'id'              => $record->id,
            'job_title'       => optional(ResortPosition::find(optional($jd)->Position_id))->position_title,
            'department'      => optional(ResortDepartment::find(optional($jd)->Department_id))->name,
            'status'          => $record->status,
            'can_act'         => $record->status === 'Pending',
            'sent_at'         => $record->sent_at,
            'signed_at'       => $record->signed_at,
            'decline_reason'  => $record->decline_reason,
            'job_description' => ['jobdescription' => optional($jd)->jobdescription],   // same shape the app already reads
        ] + $this->signatures($record);

        return response()->json([
            'success' => true,
            'data' => $data,
            // The stored PDF is encrypted at rest, so a storage temporary URL
            // would hand the app ciphertext — serve it decrypted via pdf().
            'pdf_url' => $record->pdf_path ? url('api/job-description/' . $record->id . '/pdf') : null,
            'has_signature' => $this->hasUsableSignature($employee),
        ]);
    }

    /**
     * Streams the decrypted PDF to the owning employee only.
     */
    public function pdf($id)
    {
        $employee = Auth::guard('api')->user()->GetEmployee;
        $record = $employee ? JobDescriptionEmployeeRecord::where('employee_id', $employee->id)->find($id) : null;
        if (!$record || !$record->pdf_path) {
            return response()->json(['success' => false, 'message' => 'Job description not found'], 404);
        }

        try {
            $bytes = Common::decryptFileBytes(StorageHelper::get($record->pdf_path));
        } catch (\Throwable $e) {
            \Log::error('JobDescription pdf() failed for record #' . $record->id . ': ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Unable to load the document.'], 500);
        }

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="Job Description.pdf"',
        ]);
    }

    /**
     * employer_signer: the HR signatory frozen on the record at issue (name/designation columns), signed when
     * the record was created — the employer signature is snapshotted then and resend doesn't re-sign.
     * employee_signature_url: the copy snapshotted at consent (Common::snapshotSignature), not the live
     * profile signature. Both files are encrypted at rest, so each is served as a short-lived decrypted copy.
     */
    private function signatures(JobDescriptionEmployeeRecord $r): array
    {
        return [
            'employer_signer' => [
                'name'          => $r->employer_signatory_name ?: $r->employer_name,
                'role'          => $r->employer_signatory_designation,
                'signed_at'     => $r->employer_signature_path ? optional($r->created_at)->toIso8601String() : null,
                'signature_url' => $this->signatureUrl($r->employer_signature_path),
            ],
            'employee_signature_url' => $this->signatureUrl($r->employee_signature_path),
        ];
    }

    private function signatureUrl(?string $path): ?string
    {
        if (empty($path)) {
            return null;
        }
        // One decrypted copy per signature file, reused for 25 min (the URL lives 30) so a list doesn't write files per call.
        return Cache::remember('jd_sig_url_' . md5($path), now()->addMinutes(25), function () use ($path) {
            try {
                if (!StorageHelper::exists($path)) {
                    return null;
                }
                $bytes = Common::decryptFileBytes(StorageHelper::get($path));
                if (@getimagesizefromstring($bytes) === false) {
                    return null;
                }
                $viewPath = 'temp/decrypted_jd_sig_' . md5($path) . '.png';   // decrypted_: removed by the hourly temp cleanup
                StorageHelper::put($viewPath, $bytes);
                return StorageHelper::temporaryUrl($viewPath, 30);
            } catch (\Throwable $e) {
                \Log::warning('JobDescription signatureUrl failed for ' . $path . ': ' . $e->getMessage());
                return null;
            }
        });
    }

    // True only when the profile signature actually decrypts to an image,
    // not merely when a path is stored.
    private function hasUsableSignature($employee): bool
    {
        $admin = $employee->resortAdmin;
        return $admin && Common::signatureImageDataUri($admin->signature_img) !== null;
    }

    /**
     * Snapshots the employee's own signature (same source as their profile
     * signature — ResortAdmin.signature_img via Admin_Parent_id) onto the
     * record, marks it Signed, and re-renders the PDF with both signatures
     * now present.
     */
    public function consent($id)
    {
        $employee = Auth::guard('api')->user()->GetEmployee;
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Employee not found'], 200);
        }

        $record = JobDescriptionEmployeeRecord::where('employee_id', $employee->id)->find($id);
        if (!$record) {
            return response()->json(['success' => false, 'message' => 'Job description not found'], 404);
        }
        if ($record->status !== 'Pending') {
            return response()->json(['success' => false, 'message' => 'This job description has already been actioned.'], 422);
        }
        if (!$this->hasUsableSignature($employee)) {
            return response()->json(['success' => false, 'message' => 'No signature on file. Please add your signature in your profile first.'], 422);
        }

        // Own file per signer: records issued before the employer side moved to 'job_description_employer' still have
        // their employer signature at .../job_description/{id}/signature.png, which this used to overwrite.
        $signature = Common::snapshotSignature($employee->Admin_Parent_id, 'job_description_employee', $record->id);
        if (empty($signature['signature_img']) || !Common::signatureImageDataUri($signature['signature_img'])) {
            return response()->json(['success' => false, 'message' => 'No signature on file. Please add your signature in your profile first.'], 422);
        }

        $record->employee_signature_path = $signature['signature_img'];
        $record->status = 'Signed';
        $record->signed_at = now();
        $record->save();

        Common::generateAndStoreJobDescriptionPdf($record);

        return response()->json(['success' => true, 'message' => 'Job description signed.']);
    }

    /**
     * The reverse side of "Job Description Ready for Review" — HR gets
     * notified on decline too, not just silence (CLAUDE.md's most common
     * notification gap in this codebase).
     */
    public function decline(Request $request, $id)
    {
        $employee = Auth::guard('api')->user()->GetEmployee;
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Employee not found'], 200);
        }

        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|max:1000',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        $record = JobDescriptionEmployeeRecord::where('employee_id', $employee->id)->find($id);
        if (!$record) {
            return response()->json(['success' => false, 'message' => 'Job description not found'], 404);
        }
        if ($record->status !== 'Pending') {
            return response()->json(['success' => false, 'message' => 'This job description has already been actioned.'], 422);
        }

        $record->status = 'Declined';
        $record->decline_reason = $request->reason;
        $record->save();

        $hrEmployeeIds = array_values(array_diff(Common::getResortHrEmployeeIds($record->resort_id), [$employee->id]));
        if (!empty($hrEmployeeIds)) {
            // employees has no first_name of its own — that identity lives
            // on the linked resort_admins row (Admin_Parent_id).
            $declinerName = optional($employee->resortAdmin)->first_name ?: $employee->Emp_id;
            Common::notifyEmployees(
                $record->resort_id,
                $hrEmployeeIds,
                'Job Description Declined',
                trim($declinerName . ' declined their job description: ' . $request->reason),
                'TalentAcquisition',
                $record->id,
                'job-description-declined'
            );
        }

        return response()->json(['success' => true, 'message' => 'Job description declined.']);
    }
}

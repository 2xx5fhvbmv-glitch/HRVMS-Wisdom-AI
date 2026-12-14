<?php
namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Employee; // Ensure you import your model
use App\Models\EmployeesDocument; // Ensure you import your model
use App\Models\ResortAdmin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Helpers\Common;
use Validator;

class EmployeeDocumentController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth:api'); // This will protect all methods in this controller
    }

    public function employeeDocument(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'document_title' => 'required',
            'document_path' => 'required|file|mimes:xls,xlsx,pdf,jpg,jpeg,png,heic,heif',
            'document_category' => 'required',
        ],
            [
            'document_path.mimes' => 'The Benifit Grid file must be a type of: xls, xlsx ,pdf,jpg,jpeg,png,heic,heif',
        ]);

        if ($validator->fails()) {
            return response()->json($validator->errors(), 400);
        }
       
        try {
            $user = Auth::guard('api')->user();
            $employee = $user->GetEmployee;
            $resortId = $user->resort_id;

            // Upload first; the document row is created only once the file is stored (mobile QA #12: a failed upload
            // used to leave a row with no file behind, shown in the app as a document that can't be opened).
            $file   = $request->file('document_path');
            $status = Common::AWSEmployeeFileUpload($user->resort_id, $file, $employee->Emp_id, 'EmployeesDocument', true);
            if (empty($status['status']) || empty($status['Chil_file_id'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'File upload failed: ' . ($status['msg'] ?? 'the file could not be stored'),
                ], 400);
            }

            // Store the file-management reference (Child_id), not a raw path —
            // getEmployeeDocument() resolves this to a signed URL via
            // Common::GetAWSFile(), same pattern as IncidentController.
            $employeesDoc = EmployeesDocument::create([
                'employee_id'        => $employee->id,
                'resort_id'          => $resortId,
                'document_title'     => $request->document_title,
                'document_category'  => $request->document_category,
                'document_file_size' => $this->formatFileSize($file->getSize()),
                'document_path'      => json_encode(['Filename' => $file->getClientOriginalName(), 'Child_id' => $status['Chil_file_id']]),
            ]);

            if (!$employeesDoc) {
                return response()->json(['success' => false, 'message' => 'File not uploaded'], 200);
            }

            // HR never learned a passport/visa document was uploaded via this
            // endpoint — FileManagementController's own upload path already
            // notifies HR on upload, this one didn't.
            $hrEmployeeIds = array_values(array_diff(Common::getResortHrEmployeeIds($resortId), [$employee->id]));
            if (!empty($hrEmployeeIds)) {
                Common::notifyEmployees(
                    $resortId,
                    $hrEmployeeIds,
                    'Document Uploaded',
                    ($user->first_name ?? $employee->Emp_id) . ' uploaded a document: ' . $request->document_title,
                    'Employee Document',
                    $employeesDoc->id
                );
            }

            return response()->json(['success' => true, 'message' => 'File upload succesfully'],200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
        
    }

    public function getEmployeeDocument(Request $request)
    {
        // Check if the user is authenticated
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        // Validate the incoming request
        $validator = Validator::make($request->all(), [
            'document_category' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {
            $user = Auth::guard('api')->user();
            $resortId = $user->resort_id;
            $employee = $user->GetEmployee;

            // Had no per-employee scoping at all — any authenticated mobile
            // user could pull every employee's documents in a category
            // (passports, contracts, medical certs) resort-wide, with no id
            // even needed. Only HR/GM see everyone; anyone else sees their
            // own documents only, same rule this codebase already uses
            // everywhere else for "everyone vs just me" (Common::hasFullDataAccess).
            $employeesDoc = EmployeesDocument::where('resort_id', $resortId)
                ->where('document_category', $request->document_category)
                // R11-L2: everyone = HR (canManageEmployeeRecords) or the GM (rank 8) only; hasFullDataAccess
                // also admits L&D titles, who must not get every passport/contract.
                ->when(!($employee && (Common::canManageEmployeeRecords($employee) || (int) $employee->rank === 8)), function ($query) use ($employee) {
                    return $query->where('employee_id', $employee->id ?? 0);
                })
                ->get();

            // Check if no documents were found
            if ($employeesDoc->isEmpty()) {
                return response()->json(['success' => false, 'message' => 'No documents found'], 200);
            }

            // document_path stores a file-management reference
            // ({"Filename":..,"Child_id":..}), not a raw path — resolve each
            // to a real signed URL via Common::GetAWSFile(), same pattern as
            // IncidentController::resolveAttachmentUrls(). Older rows that
            // predate this format (plain text, e.g. stray HTML page titles)
            // have no Child_id and resolve to null instead of crashing.
            foreach ($employeesDoc as $doc) {
                $decoded = json_decode((string) $doc->document_path, true);
                $childId = is_array($decoded) ? ($decoded['Child_id'] ?? null) : null;
                $doc->document_path = null;
                if (!empty($childId)) {
                    try {
                        $aws = Common::GetAWSFile($childId, $resortId);
                        if (!empty($aws['success'])) {
                            $doc->document_path = $aws['NewURLshow'];
                        }
                    } catch (\Throwable $e) {
                        // Leave document_path null for entries that fail to resolve.
                    }
                }
            }

            // Return the documents
            return response()->json(['success' => true, 'data' => $employeesDoc], 200);

        } catch (\Exception $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            // Log the exception for debugging
            \Log::error('Error fetching employee documents: ' . $e->getMessage());

            // Return a server error response
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    function formatFileSize($bytes)
    {
        if ($bytes >= 1024 * 1024) {
            return round($bytes / (1024 * 1024), 2) . ' MB';
        } elseif ($bytes >= 1024) {
            return round($bytes / 1024, 2) . ' KB';
        } else {
            return $bytes . ' bytes';
        }
    }
}

?>
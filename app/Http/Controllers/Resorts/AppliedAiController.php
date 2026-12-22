<?php

namespace App\Http\Controllers\Resorts;

use App\Helpers\Common;
use App\Helpers\StorageHelper;
use App\Http\Controllers\Controller;
use App\Services\Ai\DocumentSorter;
use App\Services\Leave\LeaveInsights;
use App\Services\Visa\VisaAi;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Wave C applied AI endpoints (web portal). Every action is a user's POST or an AJAX GET that only reads stored
 * results; AI never runs while a page renders. Each action checks the module is enabled and the screen's own
 * permission; the AI output is a suggestion the user confirms.
 */
class AppliedAiController extends Controller
{
    private function user()
    {
        return Auth::guard('resort-admin')->user();
    }

    private function resortId(): int
    {
        return (int) $this->user()->resort_id;
    }

    private function deny(string $message, int $status = 403)
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }

    private static function upload(Request $request, string $field = 'file'): array
    {
        $request->validate([$field => 'required|file|mimes:pdf,jpg,jpeg,png,webp|max:10240']);
        $file = $request->file($field);
        $ext = strtolower($file->getClientOriginalExtension());
        $mime = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext] ?? 'application/pdf';
        return [(string) file_get_contents($file->getRealPath()), $mime, $file->getClientOriginalName()];
    }

    // ---- Visa -----------------------------------------------------------------------------------------

    /** Plain-English request -> validated Xpat-list filter + the chips shown to the user. */
    public function xpatFilter(Request $request)
    {
        $request->validate(['q' => 'required|string|max:300']);
        if (!Common::moduleEnabled($this->resortId(), 'visa')) {
            return $this->deny('The Visa module is not enabled for this organization.');
        }
        $parsed = VisaAi::parseXpatFilter($this->resortId(), $request->input('q'));
        if (!$parsed) {
            return response()->json(['success' => false, 'message' => 'Could not turn that into a filter. Try e.g. "work permits expiring in 60 days, Indian nationals".'], 422);
        }
        return response()->json(['success' => true] + $parsed);
    }

    /** Read a receipt and propose matching unpaid installments. Marks nothing. */
    public function readReceipt(Request $request)
    {
        $resortId = $this->resortId();
        if (!Common::moduleEnabled($resortId, 'visa')) {
            return $this->deny('The Visa module is not enabled for this organization.');
        }
        [$bytes, $mime, $name] = self::upload($request);
        $receipt = VisaAi::readReceipt($resortId, $bytes, $mime, $name);
        if (!$receipt) {
            return response()->json(['success' => false, 'message' => 'The receipt could not be read. Please use Mark as Paid by hand.'], 422);
        }
        return response()->json(['success' => true, 'receipt' => $receipt,
            'candidates' => VisaAi::receiptCandidates($resortId, $receipt, Common::getScopedDepartmentIds())]);
    }

    /** HR confirmed one proposed match: mark it Paid through the existing Mark as Paid action, then sync the ledger. */
    public function receiptConfirm(Request $request)
    {
        $data = $request->validate([
            'type' => 'required|in:work_permit,quota_slot',
            'id' => 'required|integer',
            'receipt_number' => 'required|string|max:60',
            'payment_date' => 'nullable|date',
        ]);
        $resortId = $this->resortId();
        if (!Common::moduleEnabled($resortId, 'visa')) {
            return $this->deny('The Visa module is not enabled for this organization.');
        }
        $table = $data['type'] === 'work_permit' ? 'work_permits' : 'quota_slot_renewals';
        // Double click / two tabs: only one confirm per installment at a time (the Paid check below then stops the second).
        $lock = \Illuminate\Support\Facades\Cache::lock("visa:receipt-confirm:{$resortId}:{$table}:" . (int) $data['id'], 30);
        if (!$lock->get()) {
            return $this->deny('This installment is already being marked as paid.', 409);
        }
        try {
            return $this->confirmReceiptLocked($data, $resortId, $table);
        } finally {
            $lock->release();
        }
    }

    private function confirmReceiptLocked(array $data, int $resortId, string $table)
    {
        $row = DB::table($table)->where('resort_id', $resortId)->where('id', $data['id'])->first();
        if (!$row) {
            return $this->deny('Installment not found.', 404);
        }
        if (strcasecmp((string) $row->Status, 'Paid') === 0) {
            return $this->deny('This installment is already paid.', 422);
        }
        $deptIds = Common::getScopedDepartmentIds();
        if ($deptIds !== null && !DB::table('employees')->where('resort_id', $resortId)->where('id', $row->employee_id)->whereIn('Dept_id', $deptIds ?: [0])->exists()) {
            return $this->deny('Installment not found.', 404);
        }

        $response = app(\App\Http\Controllers\Resorts\Visa\XpactEmployeeController::class)->QuotaSlotMakrasPaid(new Request([
            'TypeofModel' => $data['type'] === 'work_permit' ? 'WorkPermit' : 'QuotaSlot',
            'Mark_id' => base64_encode((string) $row->id),
            'Receipt_number' => $data['receipt_number'],
        ]));
        $ok = (bool) ($response->getData(true)['status'] ?? false);
        if ($ok) {
            if (!empty($data['payment_date'])) {
                DB::table($table)->where('resort_id', $resortId)->where('id', $row->id)->update(['Payment_Date' => Carbon::parse($data['payment_date'])->toDateString()]);
            }
            VisaAi::syncLiabilityPaid($resortId, $table, (int) $row->id);
        }
        return response()->json(['success' => $ok, 'message' => $ok ? 'Marked as Paid.' : ($response->getData(true)['message'] ?? 'Could not mark as paid.')], $ok ? 200 : 422);
    }

    // ---- File Management: sort a bulk upload ----------------------------------------------------------

    private function canSortFiles(): bool
    {
        return Common::moduleEnabled($this->resortId(), 'file-management') && Common::isFileManagementPrivileged($this->user()->GetEmployee ?? null);
    }

    public function sortUpload(Request $request)
    {
        if (!$this->canSortFiles()) {
            return $this->deny('Only HR heads can sort documents into employee folders.');
        }
        $request->validate(['files' => 'required|array|min:1|max:25', 'files.*' => 'required|file|max:10240']);
        $resortId = $this->resortId();
        foreach ($request->file('files') as $file) {
            if (!in_array(strtolower($file->getClientOriginalExtension()), Common::UPLOAD_EXTENSIONS, true) || preg_match('/[<>]/', $file->getClientOriginalName())) {
                return $this->deny('File type or name not allowed: ' . e($file->getClientOriginalName()), 422);
            }
        }
        $out = [];
        foreach ($request->file('files') as $file) {
            $token = (string) Str::uuid();
            $path = DocumentSorter::park($resortId, $token, (string) file_get_contents($file->getRealPath()), strtolower($file->getClientOriginalExtension()));
            DocumentSorter::put($resortId, $token, ['status' => 'queued', 'file' => $file->getClientOriginalName(), 'path' => $path]);
            \App\Jobs\ClassifyUploadedDocument::dispatch($resortId, $token, $path, $file->getClientOriginalName());
            $out[] = ['token' => $token, 'file' => $file->getClientOriginalName()];
        }
        return response()->json(['success' => true, 'files' => $out], 202);
    }

    public function sortStatus(Request $request)
    {
        if (!$this->canSortFiles()) {
            return $this->deny('Only HR heads can sort documents into employee folders.');
        }
        $tokens = array_slice(array_filter((array) $request->input('tokens', []), 'is_string'), 0, 25);
        $states = [];
        foreach ($tokens as $t) {
            $s = DocumentSorter::state($this->resortId(), $t);
            $states[$t] = $s ? array_diff_key($s, ['path' => 1]) : ['status' => 'missing'];
        }
        return response()->json(['success' => true, 'files' => $states, 'types' => DocumentSorter::TYPES]);
    }

    /** User confirmed type + employee: file it through File Management's own upload (permissions, encryption). */
    public function sortFile(Request $request)
    {
        if (!$this->canSortFiles()) {
            return $this->deny('Only HR heads can sort documents into employee folders.');
        }
        $data = $request->validate(['token' => 'required|string|max:64', 'employee_id' => 'required|integer',
            'doc_type' => 'required|in:' . implode(',', array_keys(DocumentSorter::TYPES))]);
        $resortId = $this->resortId();
        // One filing per upload: a double click must not file the document twice.
        $lock = \Illuminate\Support\Facades\Cache::lock("ai-sort-file:{$resortId}:{$data['token']}", 120);
        if (!$lock->get()) {
            return $this->deny('This document is already being filed.', 409);
        }
        try {
            return $this->fileParked($resortId, $data);
        } finally {
            $lock->release();
        }
    }

    private function fileParked(int $resortId, array $data)
    {
        $state = DocumentSorter::state($resortId, $data['token']);
        if (!$state || empty($state['path'])) {
            return $this->deny('This upload has expired. Please upload it again.', 404);
        }
        $folderId = DocumentSorter::targetFolderId($resortId, (int) $data['employee_id'], $data['doc_type']);
        if (!$folderId) {
            return $this->deny('That employee has no document folder yet.', 422);
        }
        $local = tempnam(sys_get_temp_dir(), 'aisort');
        try {
            file_put_contents($local, DocumentSorter::parkedBytes($state['path']));
            $upload = new UploadedFile($local, $state['file'], null, null, true);
            $req = Request::create('', 'POST', ['FolderName' => base64_encode((string) $folderId)], [], ['FolderFiles' => [$upload]]);
            $response = app(\App\Http\Controllers\Resorts\FileManagment\FileManageController::class)->StoreFolderFiles($req);
        } finally {
            @unlink($local);
        }
        $body = method_exists($response, 'getData') ? (array) $response->getData(true) : [];
        $ok = $response->getStatusCode() < 300 && ($body['success'] ?? true) !== false;
        if ($ok) {
            DocumentSorter::discard($resortId, $data['token']);
        }
        return response()->json(['success' => $ok, 'message' => $ok ? 'Filed.' : ($body['message'] ?? 'Could not file the document.')], $ok ? 200 : 422);
    }

    /** The user dropped an upload without filing it: delete the parked copy now. */
    public function sortDiscard(Request $request)
    {
        if (!$this->canSortFiles()) {
            return $this->deny('Only HR heads can sort documents into employee folders.');
        }
        $data = $request->validate(['token' => 'required|string|max:64']);
        DocumentSorter::discard($this->resortId(), $data['token']);
        return response()->json(['success' => true, 'message' => 'Discarded.']);
    }

    // ---- Leave ----------------------------------------------------------------------------------------

    private function hrLeave($leaveId)
    {
        $id = ctype_digit((string) $leaveId) ? (int) $leaveId : (int) base64_decode((string) $leaveId);
        if (!Common::moduleEnabled($this->resortId(), 'leave') || !Common::isHR()) {
            return null;
        }
        return DB::table('employees_leaves')->where('resort_id', $this->resortId())->where('id', $id)->first();
    }

    /** Read an uploaded e-ticket and suggest the leave's travel fields. Saves nothing. */
    public function readTicket(Request $request)
    {
        $leave = $this->hrLeave($request->input('leave_id'));
        if (!$leave) {
            return $this->deny('Leave not found.', 404);
        }
        [$bytes, $mime, $name] = self::upload($request);
        $empName = (string) DB::table('employees as e')->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->where('e.id', $leave->emp_id)->value(DB::raw("CONCAT(ra.first_name, ' ', ra.last_name)"));
        $ticket = LeaveInsights::readTicket($this->resortId(), $bytes, $mime, $name, $empName);
        if (!$ticket) {
            return response()->json(['success' => false, 'message' => 'The ticket could not be read. Please enter the details by hand.'], 422);
        }
        return response()->json(['success' => true, 'ticket' => $ticket, 'employee_name' => $empName]);
    }

    /** HR confirmed the suggested fields: departure/return dates on the leave, PNR on a booked ticket record. */
    public function applyTicket(Request $request)
    {
        $leave = $this->hrLeave($request->input('leave_id'));
        if (!$leave) {
            return $this->deny('Leave not found.', 404);
        }
        $data = $request->validate([
            'departure_date' => 'nullable|date',
            'arrival_date' => 'nullable|date|after_or_equal:departure_date',
            'pnr' => 'nullable|string|max:20|regex:/^[A-Za-z0-9]+$/',
            'destination' => 'nullable|string|max:120',
        ]);
        $update = array_filter(['departure_date' => $data['departure_date'] ?? null, 'arrival_date' => $data['arrival_date'] ?? null]);
        if (!empty($data['destination']) && empty($leave->destination)) {
            $update['destination'] = $data['destination'];
        }
        DB::transaction(function () use ($leave, $update, $data) {
            if ($update) {
                DB::table('employees_leaves')->where('id', $leave->id)->update($update + ['updated_at' => now()]);
            }
            if (!empty($data['pnr']) && Schema::hasTable('leave_travel_requests')) {
                $where = ['resort_id' => $leave->resort_id, 'leave_request_id' => $leave->id, 'kind' => 'ticket', 'direction' => 'departure'];
                $values = ['employee_id' => $leave->emp_id, 'travel_date' => $data['departure_date'] ?? $leave->from_date, 'destination' => $data['destination'] ?? $leave->destination,
                    'status' => 'booked', 'booking_reference' => strtoupper($data['pnr']), 'handled_by' => $this->user()->id, 'updated_at' => now()];
                DB::table('leave_travel_requests')->where($where)->exists()
                    ? DB::table('leave_travel_requests')->where($where)->update($values)
                    : DB::table('leave_travel_requests')->insert($where + $values + ['created_at' => now()]);
            }
        });
        return response()->json(['success' => true, 'message' => 'Ticket details saved.']);
    }

    /** Seasonal leave patterns card (Leave dashboard): deterministic aggregates + stored AI bullets (queued on miss). */
    public function seasonal()
    {
        $resortId = $this->resortId();
        if (!Common::moduleEnabled($resortId, 'leave')) {
            return $this->deny('The Leave module is not enabled for this organization.');
        }
        $deptIds = Common::getScopedDepartmentIds();
        $data = \Illuminate\Support\Facades\Cache::remember('leave:seasonal:' . $resortId . ':' . md5(json_encode($deptIds)) . ':' . now()->format('Y-m'), 3600,
            fn () => LeaveInsights::seasonal($resortId, $deptIds));
        return response()->json(['success' => true, 'data' => $data] + LeaveInsights::seasonalSummary($resortId, $data));
    }
}

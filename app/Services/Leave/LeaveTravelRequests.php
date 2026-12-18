<?php

namespace App\Services\Leave;

use App\Helpers\Common;
use App\Models\Employee;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Wave B: typed transfer (airport | ferry | seaplane) and ticket booking requests for leave, shared by web and mobile.
 * The employee asks; HR books (booking reference + ticket file, filed in the employee's own Flight_Ticket_Received
 * folder so it stays on their profile) or cancels; both sides are notified.
 */
class LeaveTravelRequests
{
    public const TRANSFER_TYPES = ['airport', 'ferry', 'seaplane'];

    public static function rules(int $resortId, int $employeeId): array
    {
        return [
            'kind'             => 'required|in:transfer,ticket',
            'transfer_type'    => ['required_if:kind,transfer', 'nullable', Rule::in(self::TRANSFER_TYPES)],
            'direction'        => 'required|in:departure,return',
            'travel_date'      => 'required|date_format:Y-m-d',
            'leave_request_id' => ['nullable', 'integer', Rule::exists('employees_leaves', 'id')->where('resort_id', $resortId)->where('emp_id', $employeeId)],
            'destination'      => 'nullable|string|max:255',
            'notes'            => 'nullable|string|max:1000',
        ];
    }

    public static function create(Employee $employee, array $data): int
    {
        $id = DB::table('leave_travel_requests')->insertGetId([
            'resort_id' => $employee->resort_id, 'employee_id' => $employee->id, 'leave_request_id' => $data['leave_request_id'] ?? null,
            'kind' => $data['kind'], 'transfer_type' => $data['kind'] === 'transfer' ? $data['transfer_type'] : null,
            'direction' => $data['direction'], 'travel_date' => $data['travel_date'], 'destination' => $data['destination'] ?? null,
            'notes' => $data['notes'] ?? null, 'status' => 'requested', 'created_at' => now(), 'updated_at' => now(),
        ]);
        self::notify($employee->resort_id, Common::getResortHrEmployeeIds($employee->resort_id), 'New travel request',
            self::label($data) . ' on ' . $data['travel_date'], $id);
        return $id;
    }

    /** HR decision: booked (reference and/or ticket file) or cancelled. $ticketFile = UploadedFile|null. */
    public static function decide(object $request, string $status, ?string $reference, $ticketFile, int $adminId): array
    {
        $update = ['status' => $status, 'booking_reference' => $reference ?: $request->booking_reference, 'handled_by' => $adminId, 'updated_at' => now()];
        if ($ticketFile) {
            $empCode = DB::table('employees')->where('id', $request->employee_id)->value('Emp_id');
            $up = Common::AWSEmployeeFileUpload($request->resort_id, $ticketFile, $empCode, 'Flight_Ticket_Received', true);
            if (empty($up['status'])) {
                return ['ok' => false, 'message' => $up['msg'] ?? 'Ticket upload failed.'];
            }
            $update['ticket_file_id'] = $up['Chil_file_id'];
        }
        DB::table('leave_travel_requests')->where('id', $request->id)->update($update);
        self::notify($request->resort_id, [$request->employee_id], 'Travel request ' . $status,
            self::label((array) $request) . ' on ' . $request->travel_date . ($status === 'booked' && $update['booking_reference'] ? ' — ref ' . $update['booking_reference'] : ''), $request->id);
        return ['ok' => true];
    }

    /** One employee's requests with the ticket file's unique id (for FileManage.download), newest first. */
    public static function forEmployee(int $resortId, int $employeeId)
    {
        return DB::table('leave_travel_requests as r')->leftJoin('child_file_management as f', 'f.id', '=', 'r.ticket_file_id')
            ->where('r.resort_id', $resortId)->where('r.employee_id', $employeeId)->orderByDesc('r.travel_date')
            ->get(['r.*', 'f.unique_id as ticket_unique_id', 'f.File_Name as ticket_name']);
    }

    public static function label(array $r): string
    {
        return $r['kind'] === 'transfer' ? ucfirst((string) $r['transfer_type']) . ' transfer (' . $r['direction'] . ')' : 'Ticket booking (' . $r['direction'] . ')';
    }

    private static function notify($resortId, array $ids, string $title, string $message, int $id): void
    {
        try {
            Common::notifyEmployees((int) $resortId, $ids, $title, $message, 'Leave', $id, 'leave-travel-request');
        } catch (\Throwable $e) {
            \Log::warning('Leave travel notification failed: ' . $e->getMessage());
        }
    }
}

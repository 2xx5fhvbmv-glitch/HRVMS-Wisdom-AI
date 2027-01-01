<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Auth;
use App\Models\Employee;
use App\Models\ClinicAppointmentCategories;
use App\Models\ClinicAppointment;
use App\Models\ClinicAppointmentAttachment;
use App\Models\ClinicTreatment;
use App\Models\ClinicTreatmentAttachments;
use App\Models\ClinicMedicalCertificate;
use App\Models\EmployeeLeave;
use App\Models\LeaveCategory;
use App\Models\EmployeeLeaveStatus;
use App\Models\TemporaryClinicDoctor;
use App\Models\ChildFileManagement;
use App\Helpers\Common;
use App\Helpers\StorageHelper;
use Carbon\Carbon;
use Illuminate\Validation\Rule;
use Validator;
use DB;

class ClinicController extends Controller
{
    protected $user;
    protected $resort_id;
    protected $underEmp_id = [];

    public function __construct()
    {
        // Clinic Manager-tier routes are reachable by either a real
        // rank-12 employee (guard 'api') or an HR-managed third-party
        // TemporaryClinicDoctor (guard 'temp-clinic-doctor', mobile-only,
        // never an Employee row — see EnsureClinicManagerAccess). Every
        // Employee-tier method below only ever sees an 'api' actor, since
        // those routes never accept the second guard.
        if (Auth::guard('api')->check()) {
            $this->user                             =   Auth::guard('api')->user();
            $this->resort_id                        =   $this->user->resort_id;
        } elseif (Auth::guard('temp-clinic-doctor')->check() && Auth::guard('temp-clinic-doctor')->user()->isActive()) { // expired contract = no actor
            $this->user                             =   Auth::guard('temp-clinic-doctor')->user();
            $this->resort_id                        =   $this->user->resort_id;
        }
    }

    // A TemporaryClinicDoctor actor has no Employee row, so GetEmployee is
    // null — bare `$this->user->GetEmployee->id` reads a property off null,
    // which is only a non-fatal warning locally but a fatal error under
    // prod's stricter handling (confirmed: 500 on live, 200 locally for the
    // identical call). optional() gives the same "no employee, no id" outcome
    // without ever dereferencing the null.
    private function actorEmployeeId()
    {
        return optional($this->user->GetEmployee)->id;
    }

    // Audit L5: clinic-tier methods check the role themselves too, not only through the route —
    // a rank-12 clinic employee, or an agency doctor holding $capability.
    private function isClinicActor(?string $capability = null): bool
    {
        if ($this->user instanceof TemporaryClinicDoctor) {
            return $capability === null || (bool) $this->user->{$capability};
        }
        return (int) ($this->user->GetEmployee->rank ?? 0) === 12;
    }

    // Clinic M9 (owner decision 2027-01-01): "View Medical History" = the full treatment notes, read-only. Editing
    // stays behind can_manage_treatment.
    private function canReadTreatments(): bool
    {
        return $this->isClinicActor('can_manage_treatment') || $this->isClinicActor('can_view_medical_history');
    }

    private function forbidden()
    {
        return response()->json(['success' => false, 'message' => 'You are not allowed to do this.'], 403);
    }

    // Audit H9 / rule 6: who wrote a record — an agency doctor has no employee row, so type + id.
    private function author(): array
    {
        if ($this->user instanceof TemporaryClinicDoctor) {
            return ['doctor', $this->user->id];
        }
        $empId = $this->actorEmployeeId();
        return $empId ? ['employee', $empId] : ['admin', $this->user->id];
    }

    private function authorName(?string $type, $id): ?string
    {
        if ($type === 'doctor') {
            return TemporaryClinicDoctor::where('resort_id', $this->resort_id)->whereKey($id)->value('name');
        }
        if ($type === 'employee') {
            $ra = Employee::join('resort_admins as ra', 'ra.id', '=', 'employees.Admin_Parent_id')
                ->where('employees.resort_id', $this->resort_id)->where('employees.id', $id)->first(['ra.first_name', 'ra.last_name']);
            return $ra ? trim($ra->first_name . ' ' . $ra->last_name) : null;
        }
        return null;
    }

    // Audit L4 / H9: the doctor is the record's author (an agency doctor too), not the first clinic employee.
    // Rows written before the author was stored fall back to their creator's employee row.
    private function treatmentDoctorName($treatment): ?string
    {
        return $treatment->author_type
            ? $this->authorName($treatment->author_type, $treatment->author_id)
            : $this->authorName('employee', Employee::where('resort_id', $this->resort_id)->where('Admin_Parent_id', $treatment->created_by)->value('id'));
    }

    // Audit H10 / rule 8: who opened whose medical record, and when — never the medical content.
    // $patient: an employee id, or [employee id => record id] when one screen shows several patients.
    private function logAccess($patient, string $recordType, $recordId = null): void
    {
        // The patient reading their own record is not a clinic access.
        if (!is_array($patient) && (int) $patient === (int) $this->actorEmployeeId() && !$this->isClinicActor()) {
            return;
        }
        try {
            [$type, $id] = $this->author();
            $rows = collect(is_array($patient) ? $patient : [$patient => $recordId])->map(fn ($record, $employeeId) => [
                'resort_id' => $this->resort_id, 'viewer_type' => $type, 'viewer_id' => $id,
                'patient_employee_id' => (int) $employeeId, 'record_type' => $recordType, 'record_id' => $record,
                'ip' => request()->ip(), 'created_at' => now(),
            ])->values();
            foreach ($rows->chunk(500) as $chunk) {
                DB::table('clinic_record_access_logs')->insert($chunk->all());
            }
        } catch (\Throwable $e) {
            \Log::warning('Clinic access log failed: ' . $e->getMessage());
        }
    }

    // Rule 7: an employee who has left is read-only for the clinic.
    private function patientHasLeft($employeeId): bool
    {
        return in_array(Employee::where('resort_id', $this->resort_id)->whereKey($employeeId)->value('status'), Employee::LEAVER_STATUSES, true);
    }

    // CLAUDE.md notification checklist #4: a failed push never undoes the clinic record (always called after commit).
    private function notify(array $employeeIds, string $title, string $message, $requestId, string $pageId): void
    {
        $employeeIds = array_values(array_unique(array_filter($employeeIds)));
        if (!$employeeIds) {
            return;
        }
        try {
            Common::sendMobileNotification($this->resort_id, 2, null, null, $title, $message, 'Clinic', $employeeIds, $requestId, false, $pageId);
        } catch (\Throwable $e) {
            \Log::warning('Clinic notification failed: ' . $e->getMessage());
        }
    }

    // Active rank-12 clinic employees of this organization (owner rule 1: everyone who takes bookings is told).
    private function clinicStaffIds(): array
    {
        return Employee::where('resort_id', $this->resort_id)->where('rank', 12)->where('status', 'Active')->pluck('id')->all();
    }

    // Audit M3: uploaded files of a request that then failed are removed again (their rows roll back with the request).
    private function discardUploads(array $childIds): void
    {
        foreach (ChildFileManagement::whereIn('id', array_filter($childIds) ?: [0])->pluck('File_Path') as $path) {
            try {
                StorageHelper::disk()->delete($path);
            } catch (\Throwable $e) {
                \Log::warning('Clinic upload cleanup failed: ' . $e->getMessage());
            }
        }
    }

    // Uploads every file under the patient's folder; returns [[{Filename, Child_id}, ...], error|null].
    private function uploadClinicFiles($files, string $empCode, string $subFolder): array
    {
        $files = is_array($files) ? $files : [$files];
        $stored = [];
        foreach ($files as $file) {
            $status = Common::AWSEmployeeFileUpload($this->resort_id, $file, $empCode, $subFolder, true);
            if (empty($status['status']) || empty($status['Chil_file_id'])) {
                $this->discardUploads(array_column($stored, 'Child_id'));
                return [[], 'File upload failed (' . $file->getClientOriginalName() . '): ' . ($status['msg'] ?? 'Unknown error')];
            }
            $stored[] = ['Filename' => $file->getClientOriginalName(), 'Child_id' => $status['Chil_file_id']];
        }
        return [$stored, null];
    }

    // clinic_appointment_attechements.attachment and
    // clinic_treatment_attachments.attachment both hold JSON written by
    // Common::AWSEmployeeFileUpload(), but not in the same shape as each
    // other — appointment attachments are a JSON array of
    // {Filename,Child_id} objects, treatment attachments are one bare
    // {Filename,Child_id} object per row. Normalizes both into
    // GetAWSFile()-resolved [{filename,url}] entries.
    private function resolveClinicAttachments($rawValues)
    {
        $items = [];
        foreach ($rawValues as $raw) {
            if (empty($raw)) {
                continue;
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                continue;
            }
            $decoded = array_key_exists('Child_id', $decoded) ? [$decoded] : $decoded;
            foreach ($decoded as $item) {
                if (empty($item['Child_id'])) {
                    continue;
                }
                $aws = Common::GetAWSFile($item['Child_id'], $this->resort_id);
                if (!empty($aws['success'])) {
                    $items[] = ['filename' => $item['Filename'] ?? null, 'url' => $aws['NewURLshow']];
                }
            }
        }
        return $items;
    }

    public function appointmentCategoriesStore(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'appointment_type'                      => 'required',
            'color'                                 => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }
        DB::beginTransaction();
        try {
            $ClinicAppointmentCategories             =   ClinicAppointmentCategories::where('resort_id', $this->resort_id)
                                                            ->where('appointment_type', $request->appointment_type)
                                                            ->first();
            if($ClinicAppointmentCategories){
                return response()->json([
                    'success'                           => false,
                    'message'                           => 'Category already added. Please enter a new category'
                ], 200);
            }
            
            $categories                             =   ClinicAppointmentCategories::create([
                'resort_id'                         => $this->resort_id,
                'appointment_type'                  => $request->appointment_type,
                'color'                             => $request->color,
            ]);
           DB::commit();
            return response()->json([
                'success'                           => true,
                'message'                           => 'Appointment Categories Created Successfully',
                'appointment_category_data'         => $categories
                ], 200);

        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function appointmentCategories()
    {
    
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $categories                             =   ClinicAppointmentCategories::where('resort_id', $this->resort_id)
                                                            ->orderBy('created_at', 'desc')
                                                            ->get();
          
            return response()->json([
                'success'                           => true,
                'message'                           => 'Appointment Categories Fetched Successfully',
                'appointment_category_data'         => $categories
                ], 200);

        } catch (\Throwable $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function appointmentStore(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        // Audit M2: a bad date/time was a 500, a past date or another organization's category was stored.
        $validator = Validator::make($request->all(), [
            'date'                                  => 'required|date|after_or_equal:today',
            'time'                                  => 'required|date_format:H:i,H:i:s,h:i A',
            'appointment_category_id'               => ['required', Rule::exists('clinic_appointment_categories', 'id')->where('resort_id', $this->resort_id)],
            'description'                           => 'nullable|string|max:5000',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }
        $employee                                   =   $this->user->GetEmployee;
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        $employee_id                                =   $employee->id;
        $time                                       =   Carbon::parse($request->time)->format('H:i:s');
        $staffIds                                   =   $this->clinicStaffIds();

        // One open booking per person per slot (Pending, Approved or Reschedule — not only Pending).
        $duplicate                                  =   ClinicAppointment::where('resort_id', $this->resort_id)
                                                            ->where('employee_id', $employee_id)
                                                            ->whereDate('date', $request->date)
                                                            ->where('time', $time)
                                                            ->whereIn('status', ['Pending', 'Approved', 'Reschedule'])
                                                            ->when($request->filled('appointment_id'), fn ($q) => $q->where('id', '!=', $request->appointment_id))
                                                            ->exists();
        if ($duplicate) {
            return response()->json(['success' => false, 'message' => 'Appointment already exists for this date and time'], 200);
        }

        DB::beginTransaction();
        $stored                                     =   [];
        try {
            if ($request->filled('appointment_id')) {
                // Audit H1 / rule 4: the patient reschedules their own Pending or Approved appointment; it goes back
                // to Pending for the clinic to approve again.
                $appointment                        =   ClinicAppointment::where('id', $request->appointment_id)
                                                                ->where('employee_id', $employee_id)
                                                                ->where('resort_id', $this->resort_id)
                                                                ->first();
                if (!$appointment) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => 'Appointment not found'], 200);
                }
                if (!in_array($appointment->status, ['Pending', 'Approved', 'Reschedule'], true)) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => 'Only a pending or approved appointment can be rescheduled.'], 200);
                }

                $appointment->update([
                    'appointment_category_id'       =>  $request->appointment_category_id,
                    'date'                          =>  $request->date,
                    'time'                          =>  $time,
                    'description'                   =>  $request->description,
                    'status'                        =>  'Pending',
                    'status_reason'                 =>  null,
                ]);
                $message                            =   'Appointment updated successfully';
                $title                              =   'Appointment Rescheduled';
                $body                               =   $this->user->first_name . ' ' . $this->user->last_name . ' has rescheduled an appointment to ' . $request->date . ' ' . substr($time, 0, 5) . '.';
                $recipients                         =   array_merge($staffIds, $appointment->doctor_id ? [$appointment->doctor_id] : []);
            } else {
                // Audit H2 / rule 1: every active clinic employee and every allowed agency doctor takes bookings; with
                // nobody available the employee is told and nothing is saved (was a 500 with no rank-12 employee).
                $doctorAvailable            =   TemporaryClinicDoctor::where('resort_id', $this->resort_id)->where('can_view_appointments', true)
                                                    ->get()->contains(fn ($d) => $d->isActive());
                if (!$staffIds && !$doctorAvailable) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => 'No clinic staff is available to receive bookings right now. Please contact HR.'], 200);
                }

                $appointment                        =   ClinicAppointment::create([
                    'resort_id'                     =>  $this->resort_id,
                    'employee_id'                   =>  $employee_id,
                    'doctor_id'                     =>  $staffIds[0] ?? null,
                    'appointment_category_id'       =>  $request->appointment_category_id,
                    'date'                          =>  $request->date,
                    'time'                          =>  $time,
                    'description'                   =>  $request->description,
                    'status'                        =>  'Pending',
                ]);

                // Audit M3: one row per file (the list was not reset, so row 2 repeated file 1), a refused file is
                // reported instead of dropped, files go to the clinic folder, a failure removes what was stored.
                if ($request->hasFile('attachments')) {
                    [$stored, $error]               =   $this->uploadClinicFiles($request->file('attachments'), $employee->Emp_id, 'ClinicAppointmentAttachments');
                    if ($error) {
                        DB::rollBack();
                        return response()->json(['success' => false, 'message' => $error], 400);
                    }
                    foreach ($stored as $item) {
                        ClinicAppointmentAttachment::create([
                            'resort_id'             =>  $this->resort_id,
                            'appointment_id'        =>  $appointment->id,
                            'attachment'            =>  json_encode([$item]),
                        ]);
                    }
                }

                $message                            =   'Appointment created successfully';
                $title                              =   'Appointment Request';
                $body                               =   'An appointment request has been sent by ' . $this->user->first_name . ' ' . $this->user->last_name . '.';
                $recipients                         =   $staffIds;
            }

            DB::commit();
        } catch (\Throwable $e) {
            $this->discardUploads(array_column($stored, 'Child_id'));
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }

        // Agency doctors see new bookings in their appointment list (no push yet: their device token is not stored).
        $this->notify($recipients, $title, $body, $appointment->id, 'clinic-appointment-request');

        return response()->json([
            'success'                               =>  true,
            'message'                               =>  $message
        ]);
    }

    // Owner rule 4 / audit M1: the patient cancels their own Pending or Approved appointment.
    public function appointmentCancel(Request $request)
    {
        if (!$this->user || !$this->user->GetEmployee) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        $validator = Validator::make($request->all(), [
            'appointment_id'                        => 'required|integer',
            'reason'                                => 'nullable|string|max:1000',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {
            $appointment                            =   ClinicAppointment::where('resort_id', $this->resort_id)
                                                            ->where('employee_id', $this->user->GetEmployee->id)
                                                            ->where('id', $request->appointment_id)
                                                            ->first();
            if (!$appointment) {
                return response()->json(['success' => false, 'message' => 'Appointment not found'], 200);
            }
            if (!in_array($appointment->status, ['Pending', 'Approved', 'Reschedule'], true)) {
                return response()->json(['success' => false, 'message' => 'Only a pending or approved appointment can be cancelled.'], 200);
            }
            $appointment->update(['status' => 'Cancel', 'status_reason' => $request->reason]);
        } catch (\Throwable $e) {
            \Log::error('Clinic appointment cancel failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }

        $this->notify(array_merge($this->clinicStaffIds(), $appointment->doctor_id ? [$appointment->doctor_id] : []), 'Appointment Cancelled',
            $this->user->first_name . ' ' . $this->user->last_name . ' has cancelled their appointment on ' . Carbon::parse($appointment->date)->format('Y-m-d') . '.',
            $appointment->id, 'clinic-appointment-status');

        return response()->json(['success' => true, 'message' => 'Appointment cancelled successfully']);
    }

    public function employeeClinicDashboard()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $employee_id                                =   $this->user->GetEmployee->id;

        try {
            // Audit M6: live appointments only (Cancelled / Rejected ones are not "upcoming").
            $upcomingAppointmentsCount              =   ClinicAppointment::where('employee_id', $employee_id)
                                                            ->where('resort_id', $this->resort_id)
                                                            ->whereDate('date', '>=', Carbon::today())
                                                            ->whereIn('status', ['Pending', 'Approved', 'Reschedule'])
                                                            ->count();

            // doctor_id may be empty (a booking taken by an agency doctor), so the doctor's name is optional.
            $nextAppointment                        =   ClinicAppointment::where('employee_id', $employee_id)
                                                            ->where('clinic_appointment.resort_id', $this->resort_id)
                                                            ->leftJoin('employees as e', 'e.id', '=', 'clinic_appointment.doctor_id')
                                                            ->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                                                            ->whereDate('clinic_appointment.date', '>=', Carbon::today())
                                                            ->orderBy('clinic_appointment.date', 'asc')
                                                            ->orderBy('clinic_appointment.time', 'asc')
                                                            ->whereIn('clinic_appointment.status', ['Pending','Approved','Reschedule'])
                                                            ->get(['clinic_appointment.*', 'ra.first_name as doctor_first_name', 'ra.last_name as doctor_last_name']);

            $medicalIssueCount                      =   ClinicMedicalCertificate::where('employee_id', $employee_id)
                                                                ->where('resort_id', $this->resort_id)
                                                                ->count();

            $leaveRequest                           =   DB::table('employees_leaves as el')
                                                            ->join('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
                                                            ->join('employees as e', 'e.id', '=', 'el.emp_id')
                                                            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                                                            ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                                                            ->join('employees_leaves_status as els', 'els.leave_request_id', '=', 'el.id')
                                                            ->where('els.status', 'Pending')
                                                            ->where('els.approver_rank', 12)
                                                            ->where('el.emp_id', $employee_id)
                                                            ->where('el.resort_id', $this->resort_id)
                                                            ->select(
                                                                'el.id',
                                                                'el.emp_id',
                                                                'el.from_date',
                                                                'el.to_date',
                                                                'el.status',
                                                                'el.reason',
                                                                'ra.first_name',
                                                                'ra.last_name',
                                                                'lc.leave_type as leave_category',
                                                                'rp.position_title as position',
                                                            )
                                                            ->orderBy('el.from_date', 'asc')
                                                            ->get();

            $appArray                                   =   [
                'upcoming_appointments_count'           =>  $upcomingAppointmentsCount,
                'next_appointment'                      =>  $nextAppointment,
                'pending_leave_request'                 =>  $leaveRequest,
                'medical_certificate_issue_count'       =>  $medicalIssueCount,
            ];

            return response()->json([                           
                'success'                           =>  true,
                'message'                           =>  'Employee Clinic Dashboard Fetched Successfully',
                'dashboard_data'                    =>  $appArray
            ], 200);

        } catch (\Throwable $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function appointmentDetails($appointment_id)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $appointment_id                             =   base64_decode($appointment_id);

        try {
            $appointment                            =   ClinicAppointment::with(['appointmentCategory',
                                                            'employee:id,Admin_Parent_id,Position_id,dob',
                                                            'employee.resortAdmin:id,first_name,last_name,profile_picture,gender',
                                                            'employee.position:id,position_title',
                                                            ])
                                                            ->where('resort_id', $this->resort_id)
                                                            ->where('id', $appointment_id)
                                                            ->first();

            if (!$appointment) {
                return response()->json(['success' => false, 'message' => 'Appointment not found'], 200);
            }

            // Same reachability as treatmentDetails() — patient employee OR
            // clinic staff/doctor. Was scoped only by resort_id, so any
            // employee could view any other employee's appointment by
            // guessing the id.
            $isClinicStaff = ($this->user instanceof \App\Models\TemporaryClinicDoctor && $this->user->can_view_appointments) || (int) ($this->user->GetEmployee->rank ?? 0) === 12;
            if (!$isClinicStaff && (int) $appointment->employee_id !== (int) $this->actorEmployeeId()) {
                return response()->json(['success' => false, 'message' => 'Appointment not found'], 200);
            }

            $age                                    =   null;

            if ($appointment->employee && $appointment->employee->dob) {
                $age                                =   Carbon::parse($appointment->employee->dob)->age;
            }

            $appointment->employee_age              =   $age;
            if ($appointment->employee && $appointment->employee->resortAdmin) {
                $appointment->employee->resortAdmin->profile_picture =   Common::getResortUserPicture( $appointment->employee->resortAdmin->id);
            }

            // Dynamic appointment-details screen needs the treatment record
            // (if the appointment has progressed to/past "Treatment" status)
            // and both the appointment's own and the treatment's attachments
            // — this used to be a stub that only returned the bare
            // appointment + patient info.
            // run-5 W18: treatment records/attachments only for the patient or whoever may read treatments
            // (same rule as treatmentDetails()) — not a doctor who may only view appointments.
            $maySeeTreatment                        =   (int) $appointment->employee_id === (int) $this->actorEmployeeId()
                                                            || $this->canReadTreatments();
            $treatment                              =   $maySeeTreatment ? ClinicTreatment::where('resort_id', $this->resort_id)
                                                            ->where('appointment_id', $appointment->id)
                                                            ->first() : null;

            if ($treatment) {
                $this->logAccess($appointment->employee_id, 'treatment', $treatment->id);
                $treatment->attachments             =   $this->resolveClinicAttachments(
                                                            ClinicTreatmentAttachments::where('clinic_treatment_id', $treatment->id)->pluck('attachment')
                                                        );
            }
            $appointment->treatment                 =   $treatment;

            $appointment->attachments               =   $this->resolveClinicAttachments(
                                                            ClinicAppointmentAttachment::where('resort_id', $this->resort_id)
                                                                ->where('appointment_id', $appointment->id)
                                                                ->pluck('attachment')
                                                        );

            return response()->json([
                'success'                           =>  true,
                'message'                           =>  'Appointment Details Fetched Successfully',
                'appointment_data'                  =>  $appointment
            ], 200);

        } catch (\Throwable $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function clinicStaffDashboard() 
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        if (!$this->isClinicActor('can_view_appointments')) {
            return $this->forbidden();
        }

        try {
            // Audit M6: live appointments only.
            $upcomingAppointmentsCount                  =   ClinicAppointment::where('resort_id', $this->resort_id)
                                                                ->whereDate('date', '>=', Carbon::today())
                                                                ->whereIn('status', ['Pending', 'Approved', 'Reschedule'])
                                                                ->count();

            $todayAppointmentCount                      =   ClinicAppointment::where('resort_id', $this->resort_id)
                                                                ->whereDate('date', Carbon::today())
                                                                ->whereNotIn('status', ['Cancel', 'Rejected'])
                                                                ->count();

            // "Approved" is the appointment status right after HR/doctor
            // acceptance and before a ClinicTreatment row exists for it
            // (see appointmentStatusUpdate's allowed-transitions map) —
            // i.e. the treatment backlog the dashboard needs to surface.
            $pendingTreatmentsCount                     =   ClinicAppointment::where('resort_id', $this->resort_id)
                                                                ->where('status', 'Approved')
                                                                ->count();

            $totalPatientsThisMonth                     =   ClinicTreatment::where('resort_id', $this->resort_id)
                                                                ->whereBetween('date', [Carbon::now()->startOfMonth(), Carbon::now()->endOfMonth()])
                                                                ->distinct('employee_id')
                                                                ->count('employee_id');

            $treatmentCount                             =   ClinicTreatment::where('resort_id', $this->resort_id)
                                                                ->distinct('employee_id')
                                                                ->count();

            $categories                                 =   ClinicAppointmentCategories::select(
                                                                'clinic_appointment_categories.id',
                                                                'clinic_appointment_categories.appointment_type',
                                                                'clinic_appointment_categories.color',
                                                                DB::raw('COUNT(DISTINCT ca.employee_id) as employee_count')
                                                                )->join('clinic_appointment as ca', 'ca.appointment_category_id', '=', 'clinic_appointment_categories.id')
                                                                ->where('clinic_appointment_categories.resort_id', $this->resort_id)
                                                                ->groupBy('clinic_appointment_categories.id', 'clinic_appointment_categories.appointment_type')
                                                                ->get();

            $totalCategoryEmployees                     =   $categories->sum('employee_count');

            $categories                                 =   $categories->map(function($cat) use ($totalCategoryEmployees) {
            $cat->percentage                            =   $totalCategoryEmployees > 0 ? round(($cat->employee_count / $totalCategoryEmployees) * 100) : 0;
                return $cat;
            });

            // "Recently approved" (audit M6): the latest approved appointments from today on, not the two oldest rows.
            $appointmentData                            =   ClinicAppointment::join('employees as e', 'e.id', '=', 'clinic_appointment.employee_id')
                                                                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                                                                 ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                                                                ->orderBy('clinic_appointment.date', 'asc')
                                                                ->orderBy('clinic_appointment.time', 'asc')
                                                                ->where('clinic_appointment.status', 'Approved')
                                                                ->whereDate('clinic_appointment.date', '>=', Carbon::today())
                                                                ->where('clinic_appointment.resort_id', $this->resort_id)
                                                                 ->limit(2)
                                                                ->get(['clinic_appointment.*', 'ra.id as admin_parent_id', 'ra.first_name', 'ra.last_name', 'rp.position_title as position']);

            // Never resolved a photo at all for this list (separate from the
            // temp-clinic-doctor guard fix — that fix only helps callers
            // that already invoke getResortUserPicture(), and this query
            // never did), so "Recently Approved" always had no photo field
            // whatsoever, not even a default-image fallback.
            $appointmentData                            =   $appointmentData->map(function ($appointment) {
                                                                $appointment->profile_picture = Common::getResortUserPicture($appointment->admin_parent_id);
                                                                return $appointment;
                                                            });

            $today                                      =   Carbon::today();
            $startOfWeek                                =   Carbon::now()->startOfWeek();
            $endOfWeek                                  =   Carbon::now()->endOfWeek();
            $startOfMonth                               =   Carbon::now()->startOfMonth();
            $endOfMonth                                 =   Carbon::now()->endOfMonth();

            $medicalCertificateDailyCount               =   ClinicMedicalCertificate::where('resort_id', $this->resort_id)
                                                                ->whereDate('created_at', $today)
                                                                ->count();

            $medicalCertificateWeeklyCount              =   ClinicMedicalCertificate::where('resort_id', $this->resort_id)
                                                                ->whereBetween('created_at', [$startOfWeek, $endOfWeek])
                                                                ->count();

            $medicalCertificateMonthlyCount             =   ClinicMedicalCertificate::where('resort_id', $this->resort_id)
                                                                ->whereBetween('created_at', [$startOfMonth, $endOfMonth])
                                                                ->count();

            $leaveRequestPendingCount                  =   DB::table('employees_leaves as el')
                                                                ->join('employees_leaves_status as els', 'els.leave_request_id', '=', 'el.id')
                                                                ->where('els.status', 'Pending')
                                                                ->where('els.approver_id', $this->actorEmployeeId())
                                                                ->where('el.resort_id', $this->resort_id)
                                                                ->count();

            $leaveRequestApproveCount                   =   DB::table('employees_leaves as el')
                                                                ->join('employees_leaves_status as els', 'els.leave_request_id', '=', 'el.id')
                                                                ->where('els.status', 'Approved')
                                                                ->where('els.approver_id', $this->actorEmployeeId())
                                                                ->where('el.resort_id', $this->resort_id)
                                                                ->count();

            $appArray                                   =   [
                'upcoming_appointments_count'           =>  $upcomingAppointmentsCount,
                'today_appointment_count'                =>  $todayAppointmentCount,
                'pending_treatments_count'               =>  $pendingTreatmentsCount,
                'total_patients_this_month'              =>  $totalPatientsThisMonth,
                'medical_history_count'                 =>  $treatmentCount,
                'medical_certificate_daily'             =>  $medicalCertificateDailyCount,
                'medical_certificate_weekly'            =>  $medicalCertificateWeeklyCount,
                'medical_certificate_monthly'           =>  $medicalCertificateMonthlyCount,
                'categories'                            =>  $categories,
                'medical_leave_requests_pending'        =>  $leaveRequestPendingCount,
                'medical_leave_requests_approved'       =>  $leaveRequestApproveCount,
                'appointment_requests'                  =>  $appointmentData,
            ];

            return response()->json([                           
                'success'                               =>  true,
                'message'                               =>  'Employee Clinic Dashboard Fetched Successfully',
                'dashboard_data'                        =>  $appArray
            ], 200);

        } catch (\Throwable $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function appointmentListBasedonFilter(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        if (!$this->isClinicActor('can_view_appointments')) {
            return $this->forbidden();
        }

        try {
            
            if ($request->filter == 'today') {
                $date   = [now()->startOfDay(), now()->endOfDay()];
            } elseif ($request->filter == 'weekly') {
                $date   = [now()->startOfWeek(), now()->endOfWeek()];
            } elseif ($request->filter == 'monthly') {
                $date   = [now()->startOfMonth(), now()->endOfMonth()];
            } elseif ($request->filter == 'date' && $request->filled('date')) {
                // Doctor's schedule/queue for one specific day (mobile
                // sends an arbitrary date, not just the today/weekly/
                // monthly presets above).
                $date   = [Carbon::parse($request->date)->startOfDay(), Carbon::parse($request->date)->endOfDay()];
            } else {
               $date    = [now()->startOfDay(), now()->endOfDay()];
            }

            $upcomingAppointments                   =   ClinicAppointment::join('employees as e', 'e.id', '=', 'clinic_appointment.employee_id')
                                                            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                                                            ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                                                            ->where('clinic_appointment.resort_id', $this->resort_id)
                                                            ->whereBetween('clinic_appointment.date', [$date[0], $date[1]])
                                                            ->orderBy('clinic_appointment.date', 'asc')
                                                            ->orderBy('clinic_appointment.time', 'asc')
                                                            ->whereIn('clinic_appointment.status', ['Pending', 'Reschedule'])
                                                            ->get(['clinic_appointment.*','e.Admin_Parent_id','ra.first_name', 'ra.last_name','rp.position_title','ra.profile_picture'])->map(function ($item) {
                                                                $item->profile_picture = Common::getResortUserPicture($item->Admin_Parent_id);
                                                                return $item;
                                                            });

            return response()->json([
            'success'                               =>  true,
            'message'                               =>  'Appointment List Fetched Successfully',
            'appointments'                          =>  $upcomingAppointments,
            ], 200);
        } catch (\Throwable $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function appointmentAndLeaveList()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        if (!$this->isClinicActor('can_view_appointments')) {
            return $this->forbidden();
        }
        $emp_id                                         =   $this->actorEmployeeId();
        try {
            
            $treatmentSubquery                          =   ClinicTreatment::select('id')
                                                                ->whereColumn('clinic_treatment.appointment_id', 'clinic_appointment.id')
                                                                ->where('clinic_treatment.resort_id', $this->resort_id)
                                                                ->limit(1);

            $appointmentData                            =   ClinicAppointment::select([
                                                                'clinic_appointment.*',
                                                                'ra.first_name',
                                                                'ra.last_name',
                                                                'rp.position_title as position',
                                                                'cac.appointment_type',
                                                                'e.Admin_Parent_id',
                                                            ])
                                                            ->addSelect(['treatment_id' => $treatmentSubquery]) // Adds the treatment_id using the subquery
                                                            ->join('employees as e', 'e.id', '=', 'clinic_appointment.employee_id')
                                                            ->join('clinic_appointment_categories as cac', 'cac.id', '=', 'clinic_appointment.appointment_category_id')
                                                            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                                                            ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                                                            // ->orderBy('clinic_appointment.date', 'asc')
                                                            // ->orderBy('clinic_appointment.time', 'asc')
                                                            ->orderBy('clinic_appointment.created_at', 'desc')
                                                            ->whereNotIn('clinic_appointment.status', ['Cancel', 'Rejected', 'Medical Certificate'])
                                                            ->where('clinic_appointment.resort_id', $this->resort_id)
                                                            ->limit(200)   // audit M6: bounded (newest first); open items stay on top
                                                            ->get()->map(function ($items) {
                                                                $items->profile_picture = Common::getResortUserPicture($items->Admin_Parent_id);
                                                                return $items;
                                                            });


            $leaveRequest                               =  DB::table('employees_leaves as el')
                                                            ->join('employees_leaves_status as els', 'els.leave_request_id', '=', 'el.id')
                                                            ->join('leave_categories as lc', 'lc.id', '=', 'el.leave_category_id')
                                                            ->join('employees as e', 'e.id', '=', 'el.emp_id')
                                                            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                                                            ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                                                            ->where('els.status', 'Pending')
                                                            ->where('el.resort_id',  $this->resort_id)
                                                            ->where('els.approver_id', $emp_id)
                                                            ->where('els.approver_rank', 12)
                                                            ->select(
                                                                'el.id',
                                                                'el.emp_id as employee_id',
                                                                'el.from_date',
                                                                'el.to_date',
                                                                'el.status',
                                                                'el.reason',
                                                                'e.Admin_Parent_id',
                                                                'ra.first_name',
                                                                'ra.last_name',
                                                                'lc.leave_type as leave_category',
                                                                'rp.position_title as position',
                                                                'els.id as emp_leave_status_id',
                                                                'els.approver_rank',
                                                                'els.approver_id',
                                                                'els.approved_at',
                                                                'els.status as approve_status',
                                                            )
                                                            ->orderBy('el.created_at', 'desc')
                                                            ->get()->map(function ($itemData) {
                                                                $itemData->profile_picture = Common::getResortUserPicture($itemData->Admin_Parent_id);
                                                                return $itemData;
                                                            });
            $appArray                                   =   [
                'appointment_requests'                  =>  $appointmentData,
                'leave_request'                         =>  $leaveRequest,
            ];

            return response()->json([                           
                'success'                               =>  true,
                'message'                               =>  'Employee Clinic Dashboard Fetched Successfully',
                'dashboard_data'                        =>  $appArray
            ], 200);

        } catch (\Throwable $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function appointmentStatusUpdate(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        if (!$this->isClinicActor('can_manage_treatment')) {
            return $this->forbidden();
        }

        $validator = Validator::make($request->all(), [
            'appointment_id'                            => 'required',
            'status'                                    => 'required',
            'reason'                                    => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {
            $appointment                                =   ClinicAppointment::where('id', $request->appointment_id)
                                                                ->where('resort_id', $this->resort_id)
                                                                ->first();
            if (!$appointment) {
                return response()->json([
                    'success'                           =>  false, 
                    'message'                           =>  'Appointment not found'
                ], 200);
            }

            // Owner rule 4 / audit M1: the clinic may cancel an Approved appointment (with a reason); "Treatment" only
            // once a treatment exists and "Medical Certificate" only once a certificate exists for it.
            $allowedTransitions                         =   [
                'Pending'                               =>  ['Approved', 'Cancel', 'Rejected'],
                'Reschedule'                            =>  ['Approved', 'Cancel', 'Rejected'],
                'Approved'                              =>  ['Treatment', 'Cancel'],
                'Treatment'                             =>  ['Medical Certificate'],
            ];

            $currentStatus                              =   $appointment->status;
            $newStatus                                  =   $request->status;

            if (!isset($allowedTransitions[$currentStatus]) || !in_array($newStatus, $allowedTransitions[$currentStatus])) {
                return response()->json([
                    'success'                           =>  false,
                    'message'                           =>  'Invalid status transition from "' . $currentStatus . '" to "' . $newStatus . '"',
                ], 200);
            }
            if ($newStatus === 'Treatment' && !ClinicTreatment::where('resort_id', $this->resort_id)->where('appointment_id', $appointment->id)->exists()) {
                return response()->json(['success' => false, 'message' => 'Add the treatment first; the appointment moves to Treatment when it is saved.'], 200);
            }
            if ($newStatus === 'Medical Certificate' && !ClinicMedicalCertificate::where('resort_id', $this->resort_id)->where('appointment_id', $appointment->id)->exists()) {
                return response()->json(['success' => false, 'message' => 'Issue the medical certificate first.'], 200);
            }
            if ($currentStatus === 'Approved' && $newStatus === 'Cancel' && !$request->filled('reason')) {
                return response()->json(['success' => false, 'message' => 'Please give a reason for cancelling an approved appointment.'], 200);
            }

            $appointment->status                        =   $newStatus;
            if (in_array($newStatus, ['Cancel', 'Rejected'], true)) {
                $appointment->status_reason             =   $request->reason;
            }
            $appointment->save();

        } catch (\Throwable $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }

        $label                                          =   ['Cancel' => 'cancelled', 'Medical Certificate' => 'moved to medical certificate'][$newStatus] ?? strtolower($newStatus);
        $this->notify(
            [$appointment->employee_id],
            'Appointment ' . ucfirst($label),
            'Your appointment request is ' . $label . '.' . ($request->filled('reason') && in_array($newStatus, ['Cancel', 'Rejected'], true) ? ' Reason: ' . $request->reason : ''),
            $appointment->id,
            'clinic-appointment-status'
        );

        return response()->json([
            'success'                               =>  true,
            'message'                               =>  'Appointment status updated successfully'
        ]);
    }

    public function treatmentAdd(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        if (!$this->isClinicActor('can_manage_treatment')) {
            return $this->forbidden();
        }

        $validator = Validator::make($request->all(), [
            // employee_id (the patient) had no resort ownership check at
            // all — a treatment record could be created against an
            // employee id from another resort.
            'employee_id'                               => ['required', Rule::exists('employees', 'id')->where('resort_id', $this->resort_id)],
            'appointment_category_id'                   => ['required', Rule::exists('clinic_appointment_categories', 'id')->where('resort_id', $this->resort_id)],
            // Audit H5 / rule 4: a linked appointment must be this patient's (a walk-in has none).
            'appointment_id'                            => ['nullable', Rule::exists('clinic_appointment', 'id')->where('resort_id', $this->resort_id)->where('employee_id', (int) $request->employee_id)],
            'date'                                      => 'required|date',
            'time'                                      => 'required',
            // Audit H7: notes are text now; an over-long note is refused, never cut.
            'treatment_provided'                        => 'required|string|max:5000',
            'additional_notes'                          => 'required|string|max:5000',
            'priority'                                  => 'required|in:High,Medium,Low',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }
        if ($this->patientHasLeft($request->employee_id)) {
            return response()->json(['success' => false, 'message' => 'This employee has left; their medical records are read-only.'], 200);
        }
        $appointment                                    =   null;
        if ($request->filled('appointment_id')) {
            $appointment                                =   ClinicAppointment::where('resort_id', $this->resort_id)->where('id', $request->appointment_id)->first();
            // Only an Approved appointment, and one treatment per appointment (a follow-up is a note update, which keeps versions).
            if ($appointment->status !== 'Approved') {
                return response()->json(['success' => false, 'message' => 'A treatment can only be added to an approved appointment (this one is ' . $appointment->status . ').'], 200);
            }
            if (ClinicTreatment::where('resort_id', $this->resort_id)->where('appointment_id', $appointment->id)->exists()) {
                return response()->json(['success' => false, 'message' => 'This appointment already has a treatment. Update its notes instead.'], 200);
            }
        }

        DB::beginTransaction();
        $stored                                         =   [];
        try {
            [$authorType, $authorId]                    =   $this->author();
            $treatmentData                              =   ClinicTreatment::create([
                'resort_id'                             =>  $this->resort_id,
                'appointment_id'                        =>  $appointment->id ?? null,
                'employee_id'                           =>  $request->employee_id ,
                'appointment_category_id'               =>  $request->appointment_category_id,
                'date'                                  =>  $request->date,
                'time'                                  =>  $request->time,
                'treatment_provided'                    =>  $request->treatment_provided,
                'additional_notes'                      =>  $request->additional_notes,
                'external_consultation'                 =>  $request->external_consultation ?? null,
                'priority'                              =>  $request->priority,
                'author_type'                           =>  $authorType,
                'author_id'                             =>  $authorId,
            ]);

            if ($request->hasFile('attachments')) {
                $empCode                                =   Employee::where('resort_id', $this->resort_id)->whereKey($request->employee_id)->value('Emp_id');
                [$stored, $error]                       =   $this->uploadClinicFiles($request->file('attachments'), $empCode, 'clinicTreatmentAttachment');
                if ($error) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => $error], 400);
                }
                foreach ($stored as $item) {
                    ClinicTreatmentAttachments::create([
                        'resort_id'                     =>  $this->resort_id,
                        'clinic_treatment_id'           =>  $treatmentData->id,
                        'attachment'                    =>  json_encode($item),
                    ]);
                }
            }

            if ($appointment) {
                $appointment->status                    =   'Treatment';
                $appointment->save();
            }

            DB::commit();
        } catch (\Throwable $e) {
            $this->discardUploads(array_column($stored, 'Child_id'));
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }

        $this->notify([$request->employee_id], 'Treatment Submitted', 'Your doctor has submitted a treatment for your appointment.',
            $treatmentData->id, 'clinic-treatment-submitted');

        return response()->json([
            'success'                           => true,
            'message'                           => 'Treatment Added Successfully',
            'treatment_data'                    => $treatmentData
        ], 200);
    }

    public function medicalHistoryList()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        if (!$this->isClinicActor('can_view_medical_history')) {
            return $this->forbidden();
        }

        try {
            // Audit M7: one line per patient = their LATEST treatment (was an arbitrary row of a GROUP BY that fails
            // under ONLY_FULL_GROUP_BY), plus how many treatments they have.
            $latestIds                                  =   ClinicTreatment::where('resort_id', $this->resort_id)
                                                                ->selectRaw('MAX(id) as id')->groupBy('employee_id');
            $treatmentData                              =   ClinicTreatment::join('employees as e', 'e.id', '=', 'clinic_treatment.employee_id')
                                                                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                                                                ->where('clinic_treatment.resort_id', $this->resort_id)
                                                                ->whereIn('clinic_treatment.id', $latestIds)
                                                                ->orderByDesc('clinic_treatment.date')
                                                                ->get(['clinic_treatment.*', 'ra.first_name', 'ra.last_name',
                                                                    DB::raw('(SELECT COUNT(*) FROM clinic_treatment ct WHERE ct.employee_id = clinic_treatment.employee_id AND ct.resort_id = clinic_treatment.resort_id) as treatment_count')]);
            // The list carries each patient's latest notes, so it is a view of each of those records.
            $this->logAccess($treatmentData->pluck('id', 'employee_id')->all(), 'treatment');

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  'Treatment Fetched Successfully',
                'treatment_data'                        =>  $treatmentData
            ], 200);

        } catch (\Throwable $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function medicalHistoryDetails($emp_id)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        if (!$this->isClinicActor('can_view_medical_history')) {
            return $this->forbidden();
        }

        try {
            $employeeData                               =   Employee::join('resort_admins as ra', 'ra.id', '=', 'employees.Admin_Parent_id')
                                                                ->join('resort_positions as rp', 'rp.id', '=', 'employees.Position_id')
                                                                ->where('employees.id', $emp_id)
                                                                ->where('employees.resort_id', $this->resort_id)
                                                                ->first(['employees.id','employees.Admin_Parent_id','employees.rank','employees.dob','ra.gender','ra.personal_phone','ra.first_name', 'ra.last_name', 'rp.position_title as position']);

            if (!$employeeData) {
                return response()->json(['success' => false, 'message' => 'Employee not found'], 200);
            }

            $this->logAccess($employeeData->id, 'medical_history');
            $employeeData->profile_picture              =   Common::getResortUserPicture( $employeeData->Admin_Parent_id);
            $rankConfig                                 =   config('settings.Position_Rank');
            $availableRank                              =   $rankConfig[$employeeData->rank] ?? '';
            $employeeData->rank                         =   $availableRank;
            $age                                        =   $employeeData->dob ? Carbon::parse($employeeData->dob)->age : null;
            $employeeData->age                          =   $age;
            $appointmentsCount                          =   ClinicAppointment::where('resort_id', $this->resort_id)
                                                                ->where('employee_id', $emp_id)
                                                                ->count();

            $medicalCertificateCount                    =   ClinicMedicalCertificate::where('resort_id', $this->resort_id)
                                                                ->where('employee_id', $emp_id)
                                                                ->count();
            $treatmentData                              =   ClinicTreatment::join('employees as e', 'e.id', '=', 'clinic_treatment.employee_id')
                                                                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                                                                ->where('clinic_treatment.resort_id', $this->resort_id)
                                                                ->where('clinic_treatment.employee_id', $emp_id)
                                                                ->get(['clinic_treatment.*', 'ra.first_name', 'ra.last_name']);
        
            $leaveCategory                              =   LeaveCategory::where('resort_id', $this->resort_id)->get()->toArray();
            $totalSickLeaveDays                         =   0;

            foreach ($leaveCategory as $key => $value) {
                
                if (stripos($value['leave_type'], 'sick') !== false) {

                        $leaveRequest                   =  EmployeeLeave::where('status', 'Approved')
                                                                ->where('resort_id', $this->resort_id)
                                                                ->where('emp_id', $emp_id)
                                                                ->where('leave_category_id', $value['id'])
                                                                ->get(['id','total_days','from_date','to_date','leave_category_id']);

                        $totalSickLeaveDays             +=  $leaveRequest->sum('total_days');
                }
            }

            $appointmentTreatmentData                   =   ClinicTreatment::join('employees as e', 'e.id', '=', 'clinic_treatment.employee_id')
                                                                ->where('clinic_treatment.resort_id', $this->resort_id)
                                                                ->where('clinic_treatment.employee_id', $emp_id)
                                                                ->select('clinic_treatment.*')
                                                                ->get()
                                                                ->map(function ($item) {
                                                                    return [
                                                                            'treatment_id'              =>  $item->id,
                                                                            'resort_id'                 =>  $item->resort_id,
                                                                            'appointment_id'            =>  $item->appointment_id,
                                                                            'employee_id'               =>  $item->employee_id,
                                                                            'appointment_category_id'   =>  $item->appointment_category_id,
                                                                            'date'                      =>  $item->date,
                                                                            'time'                      =>  $item->time,
                                                                            'treatment_provided'        =>  $item->treatment_provided,
                                                                            'additional_notes'          =>  $item->additional_notes,
                                                                            'doctor_name'               =>  $this->treatmentDoctorName($item),
                                                                            'type'                      =>  'appointment'
                                                                        ];
                                                                });

            $medicalCertificateData                     =   ClinicMedicalCertificate::join('employees as e', 'e.id', '=', 'clinic_medical_certificate.employee_id')
                                                                ->where('clinic_medical_certificate.resort_id', $this->resort_id)
                                                                ->where('clinic_medical_certificate.employee_id', $emp_id)
                                                                ->select('clinic_medical_certificate.*')
                                                                ->get()->map(function ($item) {
                                                                   return [
                                                                        'medical_certificate_id'        =>  $item->id,
                                                                        'resort_id'                     =>  $item->resort_id,
                                                                        'appointment_id'                =>  $item->appointment_id,
                                                                        'clinic_treatment_id'           =>  $item->clinic_treatment_id,
                                                                        'employee_id'                   =>  $item->employee_id,
                                                                        'appointment_category_id'       =>  $item->appointment_category_id,
                                                                        // Audit M4: a certificate has start/end dates, not date/time; the start date sorts it.
                                                                        'date'                          =>  $item->start_date,
                                                                        'time'                          =>  null,
                                                                        'start_date'                    =>  $item->start_date,
                                                                        'end_date'                      =>  $item->end_date,
                                                                        'description'                   =>  $item->description,
                                                                        'type'                          =>  'medical_certificate'
                                                                    ];
                                                                });
            // Audit H3: toBase() — merging plain arrays into an (empty) Eloquent collection crashed with no treatment.
            $mergedData                                 =   $appointmentTreatmentData->toBase()
            ->merge($medicalCertificateData)
            ->sortBy([
                ['date', 'asc'],
                ['time', 'asc']
            ])
            ->values(); 
          
            $medicalArr                                 =   [
                'employee_data'                         =>  $employeeData,
                'appointments_count'                    =>  $appointmentsCount,
                'medical_certificate'                   =>  $medicalCertificateCount,
                'sick_leave_count'                      =>  $totalSickLeaveDays,
                'history'                               =>  $mergedData,
            ];

            return response()->json([
                'success'                               =>  true,
                'message'                               =>  'Medical history fetched successfully.',
                'medical_history_details'               =>  $medicalArr
            ], 200);

        } catch (\Throwable $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function treatmentDetails($treatment_id)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $treatmentData                              =   ClinicTreatment::join('employees as e', 'e.id', '=', 'clinic_treatment.employee_id')
                                                                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                                                                ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                                                                ->join('clinic_appointment_categories as cac', 'cac.id', '=', 'clinic_treatment.appointment_category_id')
                                                                ->where('clinic_treatment.resort_id', $this->resort_id)
                                                                ->where('clinic_treatment.id', $treatment_id)
                                                                ->first(['clinic_treatment.*', 'e.Admin_Parent_id','e.rank','e.dob','ra.gender','ra.personal_phone','ra.first_name', 'ra.last_name', 'rp.position_title as position', 'cac.appointment_type']);

            if (!$treatmentData) {
                return response()->json(['success' => false, 'message' => 'Treatment not found'], 200);
            }

            // This route is reachable by a patient employee (to view their
            // own treatment) as well as clinic staff/doctor (to view any
            // patient's) — was scoped only by resort_id, so any employee
            // could view any other employee's treatment by guessing the id.
            if (!$this->canReadTreatments() && (int) $treatmentData->employee_id !== (int) $this->actorEmployeeId()) {
                return response()->json(['success' => false, 'message' => 'Treatment not found'], 200);
            }

            $this->logAccess($treatmentData->employee_id, 'treatment', $treatmentData->id);
            $treatmentData->profile_picture             =   Common::getResortUserPicture($treatmentData->Admin_Parent_id);
            $rankConfig                                 =   config('settings.Position_Rank');
            $availableRank                              =   $rankConfig[$treatmentData->rank] ?? '';
            $treatmentData->rank                        =   $availableRank;
            $age                                        =   $treatmentData->dob ? Carbon::parse($treatmentData->dob)->age : null;
            $treatmentData->age                         =   $age;

            $MedicalCertificate                         =   ClinicMedicalCertificate::where('resort_id', $this->resort_id)
                                                                ->where('clinic_treatment_id', $treatment_id)
                                                                ->first();
            if ($MedicalCertificate) {
                $treatmentData->medical_certificate_issue   = 'Yes';
            } else {
                $treatmentData->medical_certificate_issue   =   'No';
            }

            $treatmentData->doctor_name                 =   $this->treatmentDoctorName($treatmentData);
            $treatmentData->note_versions               =   DB::table('clinic_treatment_versions')->where('resort_id', $this->resort_id)
                                                                ->where('clinic_treatment_id', $treatmentData->id)->orderBy('id')
                                                                ->get(['additional_notes', 'author_type', 'author_id', 'created_at'])
                                                                ->map(fn ($v) => ['additional_notes' => $v->additional_notes, 'replaced_by' => $this->authorName($v->author_type, $v->author_id), 'replaced_at' => $v->created_at]);

            // Audit H8: same resolver as appointmentDetails (the old public-folder URL could never open the file).
            $treatmentData->attachments                 =   $this->resolveClinicAttachments(
                                                                ClinicTreatmentAttachments::where('clinic_treatment_id', $treatmentData->id)->pluck('attachment')
                                                            );
            return response()->json([
                'success'                               =>  true,
                'message'                               =>  'Treatment details fetched successfully',
                'medical_history_details'               =>  $treatmentData
            ], 200);

        } catch (\Throwable $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function treatmentAdditionalNoteUpdate(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        if (!$this->isClinicActor('can_manage_treatment')) {
            return $this->forbidden();
        }
        $validator = Validator::make($request->all(), [
            'clinic_treatment_id'                       => 'required',
            'additional_notes'                          => 'required|string|max:5000',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {
            $treatmentData                              =   ClinicTreatment::where('resort_id', $this->resort_id)
                                                                ->where('id', $request->clinic_treatment_id)
                                                                ->first();

            if (!$treatmentData) {
                return response()->json([
                'success'                               =>  false,
                'message'                               =>  'Appointment and Treatment not found.'
                ], 200);
            }

            if ($this->patientHasLeft($treatmentData->employee_id)) {
                return response()->json(['success' => false, 'message' => 'This employee has left; their medical records are read-only.'], 200);
            }

            // Audit H9 / rule 6: the old text is kept as a version (with who replaced it and when), never overwritten.
            [$authorType, $authorId]                    =   $this->author();
            DB::transaction(function () use ($treatmentData, $request, $authorType, $authorId) {
                DB::table('clinic_treatment_versions')->insert([
                    'resort_id'                         =>  $this->resort_id,
                    'clinic_treatment_id'               =>  $treatmentData->id,
                    'treatment_provided'                =>  $treatmentData->treatment_provided,
                    'additional_notes'                  =>  $treatmentData->additional_notes,
                    'author_type'                       =>  $authorType,
                    'author_id'                         =>  $authorId,
                    'created_at'                        =>  now(),
                ]);
                $treatmentData->additional_notes        =   $request->additional_notes;
                if ($authorType !== 'doctor') {
                    $treatmentData->modified_by         =   $this->user->id;
                }
                $treatmentData->save();
            });
            
            return response()->json([
                'success'                               =>  true,
                'message'                               => 'Additional notes updated successfully.',
            ], 200);

        } catch (\Throwable $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function medicalCertificateStore(Request $request)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        if (!$this->isClinicActor('can_issue_medical_certificate')) {
            return $this->forbidden();
        }

        // Audit H6 / owner rule 5: dates, ownership, category and the leave are all checked BEFORE any file is stored.
        $empId                                          =   (int) $request->employee_id;
        $validator = Validator::make($request->all(), [
            // employee_id was written with no resort check — leaked that
            // foreign employee's name/photo/dob/gender/position when the
            // certificate was later viewed.
            'employee_id'                               =>  ['required', Rule::exists('employees', 'id')->where('resort_id', $this->resort_id)],
            'leave_request_id'                          =>  ['required', Rule::exists('employees_leaves', 'id')->where('resort_id', $this->resort_id)->where('emp_id', $empId)],
            'start_date'                                =>  'required|date',
            'end_date'                                  =>  'required|date|after_or_equal:start_date',
            'appointment_category_id'                   =>  ['required', Rule::exists('clinic_appointment_categories', 'id')->where('resort_id', $this->resort_id)],
            'appointment_id'                            =>  ['nullable', Rule::exists('clinic_appointment', 'id')->where('resort_id', $this->resort_id)->where('employee_id', $empId)],
            'clinic_treatment_id'                       =>  ['nullable', Rule::exists('clinic_treatment', 'id')->where('resort_id', $this->resort_id)->where('employee_id', $empId)],
            'description'                               =>  'required|string|max:5000',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }
        $refuse = fn (string $message) => response()->json(['success' => false, 'message' => $message], 200);

        $patient                                        =   Employee::where('resort_id', $this->resort_id)->whereKey($empId)->first();
        if (in_array($patient->status, Employee::LEAVER_STATUSES, true)) {
            return $refuse('This employee has left; their medical records are read-only.');
        }

        // R11-L1: the leave must be this resort's AND the certificate's employee's — find() took any row.
        $leave                                          =   EmployeeLeave::where('id', $request->leave_request_id)
                                                                ->where('resort_id', $this->resort_id)
                                                                ->where('emp_id', $empId)
                                                                ->first();
        if (in_array($leave->status, ['Rejected', 'Cancelled', 'Cancel'], true)) {
            return $refuse('This leave request is ' . $leave->status . '; a certificate cannot be issued for it.');
        }
        $leaveType                                      =   (string) LeaveCategory::where('resort_id', $this->resort_id)->whereKey($leave->leave_category_id)->value('leave_type');
        if (stripos($leaveType, 'sick') === false) {
            return $refuse('A medical certificate can only be issued for a sick leave request.');
        }
        $from                                           =   Carbon::parse($leave->from_date)->startOfDay();
        $to                                             =   Carbon::parse($leave->to_date)->startOfDay();
        if (Carbon::parse($request->start_date)->lt($from) || Carbon::parse($request->end_date)->gt($to)) {
            return $refuse('The certificate dates must fall inside the leave (' . $from->format('Y-m-d') . ' to ' . $to->format('Y-m-d') . ').');
        }
        $appointment                                    =   $request->filled('appointment_id')
                                                                ? ClinicAppointment::where('resort_id', $this->resort_id)->whereKey($request->appointment_id)->first() : null;
        // 'Medical Certificate' too: a replacement certificate (it supersedes the earlier one) may link the same appointment.
        if ($appointment && !in_array($appointment->status, ['Treatment', 'Medical Certificate'], true)) {
            return $refuse('A certificate can only be linked to an appointment that is in Treatment (this one is ' . $appointment->status . ').');
        }

        DB::beginTransaction();
        $stored                                         =   [];
        try {
            if ($request->hasFile('attachments')) {
                // Was checking hasFile('attachment') (singular) but reading file('attachments') (plural); one file.
                $file                                   =   $request->file('attachments');
                [$stored, $error]                       =   $this->uploadClinicFiles(is_array($file) ? reset($file) : $file, $patient->Emp_id, 'clinicMedicalCertificateAttachments');
                if ($error) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => $error], 400);
                }
            }

            [$authorType, $authorId]                    =   $this->author();
            $certificate                                =   ClinicMedicalCertificate::create([
                'resort_id'                             =>  $this->resort_id,
                'appointment_id'                        =>  $appointment->id ?? null,
                'clinic_treatment_id'                   =>  $request->clinic_treatment_id ?: null,
                'leave_request_id'                      =>  $leave->id,
                'employee_id'                           =>  $empId,
                'appointment_category_id'               =>  $request->appointment_category_id,
                'start_date'                            =>  $request->start_date,
                'end_date'                              =>  $request->end_date,
                'description'                           =>  $request->description,
                'attachment'                            =>  $stored ? json_encode($stored[0]) : null,
                'author_type'                           =>  $authorType,
                'author_id'                             =>  $authorId,
            ]);

            // One active certificate per leave: a new one supersedes the earlier ones, which stay on record.
            ClinicMedicalCertificate::where('resort_id', $this->resort_id)->where('leave_request_id', $leave->id)
                ->where('id', '!=', $certificate->id)->whereNull('superseded_by')
                ->update(['superseded_by' => $certificate->id]);

            if ($appointment) {
                $appointment->status                    =   'Medical Certificate';
                $appointment->save();
            }

            DB::commit();
        } catch (\Throwable $e) {
            $this->discardUploads(array_column($stored, 'Child_id'));
            DB::rollBack();
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }

        // Pending approvers of the leave, and (audit M5 / rule 5) the employee themselves. No diagnosis in either text.
        $approverIds                                    =   EmployeeLeaveStatus::where('leave_request_id', $leave->id)
                                                                ->where('approver_id', '!=', $this->actorEmployeeId())
                                                                ->where('status', 'Pending')
                                                                ->pluck('approver_id')->all();
        $this->notify($approverIds, 'Medical Certificate Issued',
            $patient->Emp_id . ' Medical Certificate has been issued by ' . ($this->user instanceof TemporaryClinicDoctor ? $this->user->name : $this->user->first_name . ' ' . $this->user->last_name),
            $certificate->id, 'clinic-medical-certificate');
        $this->notify([$empId], 'Medical Certificate Issued',
            'Your medical certificate from ' . Carbon::parse($request->start_date)->format('Y-m-d') . ' to ' . Carbon::parse($request->end_date)->format('Y-m-d') . ' has been issued.',
            $certificate->id, 'clinic-medical-certificate');

        return response()->json([
            'success'                               =>  true,
            'message'                               =>  'Medical certificate uploaded successfully.',
        ], 200);
    }

    public function medicalCertificateDetail($medicalCertiId)
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        try {
            $medicalCertificateData                    =   ClinicMedicalCertificate::join('employees as e', 'e.id', '=', 'clinic_medical_certificate.employee_id')
                                                                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                                                                 ->join('resort_positions as rp', 'rp.id', '=', 'e.Position_id')
                                                                ->join('clinic_appointment_categories as cac', 'cac.id', '=', 'clinic_medical_certificate.appointment_category_id')
                                                                ->where('clinic_medical_certificate.resort_id', $this->resort_id)
                                                                ->where('clinic_medical_certificate.id', $medicalCertiId)
                                                                ->first(['clinic_medical_certificate.*','e.Admin_Parent_id','e.rank','e.dob','ra.gender','ra.first_name', 'ra.last_name', 'cac.appointment_type','rp.position_title as position']);

            // Audit H4 / owner rule 3: the patient opens their own certificate; clinic staff or an agency doctor allowed
            // to issue certificates opens any — nobody else (the route is open to every employee now).
            if (!$medicalCertificateData
                || (!$this->isClinicActor('can_issue_medical_certificate') && (int) $medicalCertificateData->employee_id !== (int) $this->actorEmployeeId())) {
                return response()->json(['success' => false, 'message' => 'Medical certificate not found'], 200);
            }
            $this->logAccess($medicalCertificateData->employee_id, 'medical_certificate', $medicalCertificateData->id);

            $medicalCertificateData->profile_picture    =   Common::getResortUserPicture($medicalCertificateData->Admin_Parent_id);
            $rankConfig                                 =   config('settings.Position_Rank');
            $availableRank                              =   $rankConfig[$medicalCertificateData->rank] ?? '';
            $medicalCertificateData->rank               =   $availableRank;
            $medicalCertificateData->age                =   $medicalCertificateData->dob ? Carbon::parse($medicalCertificateData->dob)->age : null;
            $medicalCertificateData->issued_by          =   $this->authorName($medicalCertificateData->author_type, $medicalCertificateData->author_id);
            // Audit H8: a working (decrypted, signed) link instead of a public-folder path with the JSON pasted on.
            $file                                       =   $this->resolveClinicAttachments([$medicalCertificateData->attachment])[0] ?? null;
            $medicalCertificateData->attachment         =   $file['url'] ?? null;
            $medicalCertificateData->attachment_name    =   $file['filename'] ?? null;

            return response()->json(['success' => true, 'data' => $medicalCertificateData], 200);
        } catch (\Throwable $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function pastMedicalHistory()
    {
        if (!$this->user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        $employee_id                                    =   $this->user->GetEmployee->id;

        try {
            $appointmentTreatmentData                   =   ClinicTreatment::join('employees as e', 'e.id', '=', 'clinic_treatment.employee_id')
                                                                ->where('clinic_treatment.resort_id', $this->resort_id)
                                                                ->where('clinic_treatment.employee_id', $employee_id)
                                                                ->select('clinic_treatment.*')
                                                                ->get()
                                                                ->map(function ($item) {
                                                                    return [
                                                                            'treatment_id'              =>  $item->id,
                                                                            'resort_id'                 =>  $item->resort_id,
                                                                            'appointment_id'            =>  $item->appointment_id,
                                                                            'employee_id'               =>  $item->employee_id,
                                                                            'appointment_category_id'   =>  $item->appointment_category_id,
                                                                            'date'                      =>  $item->date,
                                                                            'time'                      =>  $item->time,
                                                                            'treatment_provided'        =>  $item->treatment_provided,
                                                                            'additional_notes'          =>  $item->additional_notes,
                                                                            'type'                      =>  'appointment'
                                                                        ];
                                                                });
                                                                
            $medicalCertificateData                     =   ClinicMedicalCertificate::join('employees as e', 'e.id', '=', 'clinic_medical_certificate.employee_id')
                                                                ->where('clinic_medical_certificate.resort_id', $this->resort_id)
                                                                ->where('clinic_medical_certificate.employee_id', $employee_id)
                                                                ->get(['clinic_medical_certificate.*'])
                                                                ->map(function ($item) {
                                                                   return [
                                                                        'medical_certificate_id'        =>  $item->id,
                                                                        'resort_id'                     =>  $item->resort_id,
                                                                        'appointment_id'                =>  $item->appointment_id,
                                                                        'clinic_treatment_id'           =>  $item->clinic_treatment_id,
                                                                        'employee_id'                   =>  $item->employee_id,
                                                                        'appointment_category_id'       =>  $item->appointment_category_id,
                                                                        // Audit M4: a certificate has start/end dates, not date/time; the start date sorts it.
                                                                        'date'                          =>  $item->start_date,
                                                                        'time'                          =>  null,
                                                                        'start_date'                    =>  $item->start_date,
                                                                        'end_date'                      =>  $item->end_date,
                                                                        'description'                   =>  $item->description,
                                                                        'type'                          =>  'medical_certificate'
                                                                    ];
                                                                });

            // Audit H3: toBase() — merging plain arrays into an (empty) Eloquent collection crashed with no treatment.
            $mergedData                                 =   $appointmentTreatmentData->toBase()
                                                                ->merge($medicalCertificateData)
                                                                ->sortBy([
                                                                    ['date', 'asc'],
                                                                    ['time', 'asc']
                                                                ])
                                                                ->values(); 
            return response()->json([
                'success'                               =>  true,
                'message'                               =>  'Past Medical History Fetched Successfully',
                'past_medical_history'                  =>  $mergedData
            ], 200);

        } catch (\Throwable $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    public function clinicStaffLeaveAction(Request $request)
    {
        if (!Auth::guard('api')->check()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $validator = Validator::make($request->all(), [
            'leave_id'                                  =>  'required',
            'status'                                    =>  'required|in:Approved,Rejected',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {

            $leaveId                                    =   $request->input('leave_id');
            $status                                     =   $request->input('status'); // Approve or Reject
            $leave                                      =   EmployeeLeave::where('resort_id', $this->user->resort_id)->find($leaveId);

            if (!$leave || $leave->status !== 'Pending') {
                return response()->json([
                    'status'                            =>  'error',
                    'message'                           =>  $leave ? 'This leave request is already ' . $leave->status . '.' : 'Leave request not found.',
                ], 200);
            }

            // W1: same order gate as LeaveController::handleLeaveAction — only
            // the first Pending stage (lowest id) may act, and it must be ours.
            $currentStep                                =   EmployeeLeaveStatus::where('leave_request_id', $leave->id)->where('status', 'Pending')->orderBy('id')->first();
            if (!$currentStep || (int) $currentStep->approver_id !== (int) $this->user->GetEmployee->id) {
                return response()->json([
                    'success'                           =>  false,
                    'message'                           =>  'You cannot act on this request yet. It must first be actioned by the previous approver.',
                ], 200);
            }

            // Update the leave request status (the clinic stage never rejects the leave itself)
             $updated                                   =   EmployeeLeaveStatus::where('id', $currentStep->id)->update([
                'status'                                =>  $status,
                'approved_at'                           =>  now(),
            ]);
            if ($updated && $status === 'Approved'
                && !EmployeeLeaveStatus::where('leave_request_id', $leave->id)->where('status', 'Pending')->exists()) {
                $leave->update(['status' => 'Approved']);
                \App\Services\Leave\LeaveTravelGate::onApproved($leave->fresh()); // W2
            }

            if ($updated) {

                if($status == 'Rejected') {
                    // Send In App Notification to each approver
                    Common::sendMobileNotification(
                        $this->user->resort_id,
                        2,
                        null,
                        null,
                        'Leave Request',
                        'Your Leave request has been ' . $status . ' by ' . $this->user->first_name . ' ' . $this->user->last_name,
                        'Leave',
                        [$leave->emp_id],
                        $leave->id,
                        false,
                        'leave-' . strtolower($status)
                    );
                } else {

                    $leaveApprvEmpIds                   =   EmployeeLeaveStatus::where('leave_request_id', $leave->id)
                                                                ->where('approver_id','!=', $this->user->GetEmployee->id)
                                                                ->where('status','Pending')
                                                                ->orderBy('id')
                                                                ->pluck('approver_id')
                                                                ->toArray();
                    // A configured chain tells each approver only when it is their turn.
                    if (\App\Services\Approval\ApprovalChainResolver::usesSteps((int) $leave->resort_id, 'leave')) {
                        $leaveApprvEmpIds               =   array_slice($leaveApprvEmpIds, 0, 1);
                    }

                    $empIdFetch                         =   Employee::where('id', $leave->emp_id)->where('status', 'Active')->first();
                    
                    // Send In App Notification to each approver
                    Common::sendMobileNotification(
                        $this->user->resort_id,
                        2,
                        null,
                        null,
                        'Leave Request',
                        ($empIdFetch->Emp_id ?? 'A') . ' Leave request has been ' . $status . ' by ' . $this->user->first_name . ' ' . $this->user->last_name,
                        'Leave',
                        $leaveApprvEmpIds,
                        $leave->id,
                        false,
                        'leave-' . strtolower($status)
                    );
                }
                
                return response()->json([
                    'success'                           =>  true,
                    'message'                           =>  "Leave has been {$status} successfully.",
                ], 200);

            } else {
                return response()->json([
                    'success'                           =>  false,
                    'message'                           =>  'Failed to update leave status. Maybe already processed.',
                ], 200);
            }

        } catch (\Throwable $e) {
            \Log::emergency("File: " . $e->getFile());
            \Log::emergency("Line: " . $e->getLine());
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

}

<?php

namespace App\Http\Controllers\Resorts\Learning;

use App\Http\Controllers\Controller;
use App\Events\ResortNotificationEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

use App\Models\LearningCategory;
use App\Models\LearningProgram;
use App\Models\TrainingParticipant;
use App\Models\ResortPosition;
use App\Models\ResortDepartment;
use App\Models\Employee;
use App\Models\TrainingSchedule;
use App\Models\TrainingAttendance;
use Auth;
use DB;
use Common;
use Carbon\Carbon;

class AttendanceController extends Controller
{
    public $resort;
    public $reporting_to;
    protected $underEmp_id=[];
    public function __construct()
    {
        $this->resort = Auth::guard('resort-admin')->user();
        if(!$this->resort) return;
        if($this->resort->is_master_admin == 0){
            $this->reporting_to = $this->resort->GetEmployee->id;
            $this->underEmp_id = Common::getSubordinates($this->reporting_to);
        }
    }

    public function index(Request $request)
    {
        $page_title = 'Attendance List';
        // Schedule the page was opened for (base64 in the query string).
        $scheduleId = base64_decode($request->query('schedule_id'));

        // Dropdown of this resort's schedules that can still be marked
        // (Scheduled or Ongoing) — the old query was status='Ongoing' only and
        // had no resort filter, so the schedule just clicked (often still
        // 'Scheduled') never appeared and other resorts' schedules leaked in.
        $trainings = TrainingSchedule::with('learningProgram')
            ->where('resort_id', $this->resort->resort_id)
            ->whereIn('status', ['Scheduled', 'Ongoing', 'Completed'])
            ->orderByDesc('start_date')
            ->get();

        return view('resorts.learning.attendance.index', compact('scheduleId','trainings','page_title'));
    }

    public function list(Request $request)
    {
        $resort_id = $this->resort->resort_id;

        // Department visibility: HR/GM see everything, non-HR HOD/XCOM only trainings
        // that include at least one employee from their department.
        $scopedEmpIds = Common::getPerformanceScopedEmpIds();

        $query = TrainingSchedule::with(['learningProgram', 'participants.employee.resortAdmin'])
            ->where('training_schedules.resort_id', $resort_id)
            ->when(is_array($scopedEmpIds), fn($q) => $q->whereHas('participants', fn($sq) => $sq->whereIn('employee_id', $scopedEmpIds)));

        // Search Filter
        if ($request->searchTerm) {
            $searchTerm = $request->searchTerm;
        
            // Grouped: ungrouped orWhere()s here bypassed the resort, department
            // and schedule filters (another resort's schedules matched a search).
            $query->where(function ($w) use ($searchTerm) {
                $w->whereHas('learningProgram', function ($q) use ($searchTerm) {
                    $q->where('name', 'LIKE', "%{$searchTerm}%")
                      ->orWhere('delivery_mode', 'LIKE', "%{$searchTerm}%");
                })
                ->orWhere('status', 'LIKE', "%{$searchTerm}%")
                ->orWhere('start_date', 'LIKE', "%{$searchTerm}%")
                ->orWhere('end_date', 'LIKE', "%{$searchTerm}%")
                ->orWhere('start_time', 'LIKE', "%{$searchTerm}%")
                ->orWhere('end_time', 'LIKE', "%{$searchTerm}%")
                // Separate whereHas for employee search
                ->orWhereHas('participants.employee.resortAdmin', function ($q) use ($searchTerm) {
                    $q->whereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", ["%{$searchTerm}%"])
                      ->orWhere('first_name', 'LIKE', "%{$searchTerm}%")
                      ->orWhere('last_name', 'LIKE', "%{$searchTerm}%");
                });
            });
        }
        

        // Schedule filter — the page is opened to mark attendance for ONE
        // schedule, so scope to it. The #trainingFilter dropdown carries
        // training_schedules.id values; previously the controller filtered
        // by training_id (the program) and ignored schedule_id entirely, so
        // every schedule's participants showed up regardless.
        $scheduleId = $request->input('schedule_id') ?: $request->input('training');
        if ($scheduleId) {
            $query->where('training_schedules.id', $scheduleId);
        }

        $sessions = $query->get();
        $data = [];

        foreach ($sessions as $session) {
            // Present + Late only (Absent/Pending rows used to count as attended).
            $counts = Common::trainingAttendanceCounts($resort_id, $session->id, $session->participants->pluck('employee_id')->all());
            foreach ($session->participants as $participant) {
                $employee = $participant->employee;
                if ($employee) {
                    $position = ResortPosition::where('id', $employee->Position_id)->first();

                    // Format attendance as Attended/Total
                    $attendance_status = ($counts[$employee->id]['sessions_attended'] ?? 0) . '/' . ($counts[$employee->id]['sessions_total'] ?? 0);

                    // Fix: Add training_schedule_id to the history URL
                    $historyUrl = route('attendance.history.page', [
                        'employee_id' => base64_encode($employee->id),
                        'training_schedule_id' => base64_encode($session->id)
                    ]);

                    // $historyUrl = route('attendance.history.page', [
                    //     'employee_id' => $employee->id,
                    //     'training_schedule_id' => $session->id
                    // ]);
                    
                    $data[] = [
                        'id' => $employee->id,
                        'Emp_ID' => $employee->Emp_id,
                        'gender' => $employee->resortAdmin->gender ?? null,
                        'checkbox' => '<input type="checkbox" class="attendance-checkbox" data-employee-id="'.$employee->id.'" data-training-id="'.$session->id.'">',
                        'employee_name' => '<div class="tableUser-block">
                            <div class="img-circle"><img src="'.e(Common::getResortUserPicture($employee->Admin_Parent_id)).'" alt="user"></div>
                            <span class="userReviewTasks-btn">'.e($employee->resortAdmin->first_name.' '.$employee->resortAdmin->last_name).'</span>
                        </div>',
                        'position' => $position->position_title ?? 'N/A',
                        'training_name' => $session->learningProgram->name,
                        'training_type' => $session->learningProgram->delivery_mode,
                        'start_date' => \Carbon\Carbon::parse($session->start_date)->format('d M Y'),
                        'end_date' => \Carbon\Carbon::parse($session->end_date)->format('d M Y'),
                        'start_time' => $session->start_time,
                        'end_time' => $session->end_time,
                        'attendance' => $attendance_status,
                        'created_at' => $session->created_at,
                        'action' => '<a href="'.$historyUrl.'" class="btn-tableIcon btnIcon-blue" title="View">
                            <i class="fa-regular fa-eye"></i>
                        </a>',
                    ];
                }
            }
        }

        return response()->json(['data' => $data]);
    }

    public function markAttendanceBulk(Request $request)
    {
        $request->validate([
            'training_schedule_id' => ['required', Rule::exists('training_schedules', 'id')->where('resort_id', $this->resort->resort_id)],
            'employees' => 'required|array',
            'employees.*.employee_id' => ['required', Rule::exists('employees', 'id')->where('resort_id', $this->resort->resort_id)],
            'employees.*.status' => 'required|in:Present,Absent,Late',
        ]);

        $trainingSchedule = TrainingSchedule::where('resort_id', $this->resort->resort_id)->find($request->training_schedule_id);
        if (!$trainingSchedule) {
            return response()->json(['success' => false, 'message' => 'Training schedule not found.'], 404);
        }

        // LR-06: HR / L&D Manager may mark attendance on any schedule; other
        // L&D-dept staff and the schedule's own trainer only on this one.
        $isAdmin = (($this->resort->type ?? null) === 'super') || ($this->resort->is_master_admin ?? 0);
        if (!$isAdmin && !Common::canMarkLearningAttendance($this->resort->GetEmployee ?? null, $trainingSchedule)) {
            return response()->json(['success' => false, 'message' => 'You are not authorized to mark attendance for this training.'], 403);
        }

        // The bulk screen has no date input: it marks today's session, so it only works on a
        // training day (L&D rule 5, Common::learningAttendanceDateError). Earlier days are
        // corrected one by one from the attendance history, with a reason.
        $attendanceDate = Carbon::today()->format('Y-m-d');
        if ($error = Common::learningAttendanceDateError($trainingSchedule, $attendanceDate, $this->resort->GetEmployee ?? null, null, (bool) $isAdmin)) {
            return response()->json(['success' => false, 'message' => $error], 422);
        }

        // Only this training's participants can be marked (the mobile endpoint already checks this).
        $participantIds = TrainingParticipant::where('training_schedule_id', $trainingSchedule->id)->pluck('employee_id')->map(fn ($id) => (int) $id)->all();
        $outsiders = collect($request->employees)->pluck('employee_id')->map(fn ($id) => (int) $id)->diff($participantIds);
        if ($outsiders->isNotEmpty()) {
            return response()->json(['success' => false, 'message' => 'Only participants of this training can be marked.'], 422);
        }

        foreach ($request->employees as $employeeData) {
            TrainingAttendance::updateOrCreate(
                [
                    'training_schedule_id' => $request->training_schedule_id,
                    'employee_id' => $employeeData['employee_id'],
                    'attendance_date' => $attendanceDate,
                ],
                [
                    'status' => $employeeData['status'],
                ]
            );
        }

        return response()->json(['success' => true, 'message' => 'Attendance updated successfully']);
    }

    public function attendanceHistoryPage($employee_id)
    {
        $page_title = 'Attendance History';
        $employee = Employee::with('resortAdmin')
            ->where('resort_id', $this->resort->resort_id)
            ->find(base64_decode($employee_id));
        if (!$employee) {
            abort(404, 'Employee not found.');
        }
        if ($this->historyAccess($employee->id) === null) {
            abort(403, 'You are not allowed to view this attendance history.');
        }
        return view('resorts.learning.attendance.history', compact('employee','page_title'));
    }

    /**
     * Verify-4 W2-D: who may read an employee's training attendance history. 'all' = HR / L&D (Common::canManageLearning,
     * L&D department), the employee, or someone in their reporting line; 'trainer' = only the sessions this user trains;
     * null = refused.
     */
    private function historyAccess($employeeId): ?string
    {
        $me = $this->resort->GetEmployee ?? null;
        if (Common::canManageLearning() || ($me && Common::isLDDepartment($me->Dept_id ?? null))) {
            return 'all';
        }
        if (!$me) {
            return null;
        }
        if ((int) $me->id === (int) $employeeId || in_array((int) $employeeId, array_map('intval', (array) $this->underEmp_id), true)) {
            return 'all';
        }
        return LearningProgram::where('resort_id', $this->resort->resort_id)->where('trainer', $me->id)->exists() ? 'trainer' : null;
    }

    public function getAttendanceHistoryData(Request $request, $employee_id)
    {
        $access = $this->historyAccess(base64_decode($employee_id));
        if ($access === null) {
            return response()->json(['data' => [], 'message' => 'You are not allowed to view this attendance history.'], 403);
        }
        $query = TrainingAttendance::with(['schedule.learningProgram'])
            ->when($access === 'trainer', fn ($q) => $q->whereHas('schedule.learningProgram', fn ($p) => $p->where('trainer', $this->resort->GetEmployee->id)))
            ->where('employee_id', base64_decode($employee_id))
            // Scope through the owning schedule so another resort's attendance
            // records can't be read even if employee_id collides across tenants.
            ->whereHas('schedule', fn($sq) => $sq->where('resort_id', $this->resort->resort_id));

        // Apply search filter (training name)
        if ($request->has('searchTerm') && !empty($request->searchTerm)) {
            $search = $request->searchTerm;
            $query->whereHas('schedule.learningProgram', function ($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%");
            });
        }

        // Apply training type filter
        if ($request->has('type') && !empty($request->type)) {
            $query->whereHas('schedule.learningProgram', function ($q) use ($request) {
                $q->where('delivery_mode', $request->type);
            });
        }

        if ($request->date) {
            // Was ->Where(date)->orWhere(date) ungrouped: the orWhere bypassed the
            // employee + resort conditions and returned other resorts' rows.
            $query->where('attendance_date', $request->date);
        }

        // Apply status filter
        if ($request->has('status') && !empty($request->status)) {
            $query->where('status', $request->status);
        }

        $history = $query->orderBy('updated_at', 'desc')->get();

        return response()->json(['data' => $history]);
    }

    public function saveAttendance(Request $request)
    {
        $request->validate([
            'training_schedule_id' => ['required', Rule::exists('training_schedules', 'id')->where('resort_id', $this->resort->resort_id)],
            'employee_id' => ['required', Rule::exists('employees', 'id')->where('resort_id', $this->resort->resort_id)],
            'attendance_date' => 'required|string|max:20', // d/m/Y or Y-m-d, parsed below
            'status' => 'required|in:Present,Absent,Late',
            'notes' => 'nullable|string|max:500',
        ]);

        // LR-06: same attendance-marking gate as markAttendanceBulk() above.
        $trainingSchedule = TrainingSchedule::where('resort_id', $this->resort->resort_id)->find($request->training_schedule_id);
        if (!$trainingSchedule) {
            return response()->json(['success' => false, 'message' => 'Training not found.'], 404);
        }
        $isAdmin = (($this->resort->type ?? null) === 'super') || ($this->resort->is_master_admin ?? 0);
        if (!$isAdmin && !Common::canMarkLearningAttendance($this->resort->GetEmployee ?? null, $trainingSchedule)) {
            return response()->json(['success' => false, 'message' => 'You are not authorized to mark attendance for this training.'], 403);
        }

        // The history modal's date picker sends d/m/Y (Carbon::parse read 05/12 as
        // 12 May); the edit button pre-fills Y-m-d. The day must be a training day.
        $raw = trim($request->attendance_date);
        try {
            $attendanceDate = (preg_match('#^\d{1,2}/\d{1,2}/\d{4}$#', $raw)
                ? Carbon::createFromFormat('!d/m/Y', $raw)
                : Carbon::parse($raw))->format('Y-m-d');
        } catch (\Throwable $e) {
            $attendanceDate = null;
        }
        // L&D rule 5: a training day, never the future; after the training only HR / the L&D
        // manager may correct it, with a reason (the notes box), kept on the row.
        $dateError = $attendanceDate
            ? Common::learningAttendanceDateError($trainingSchedule, $attendanceDate, $this->resort->GetEmployee ?? null, $request->notes, (bool) $isAdmin)
            : 'The attendance date must be within the training dates.';
        if ($dateError) {
            return response()->json([
                'message' => $dateError,
                'errors' => ['attendance_date' => [$dateError]],
            ], 422);
        }
        $isCorrection = $trainingSchedule->end_date && Carbon::parse($trainingSchedule->end_date)->format('Y-m-d') < Carbon::today()->format('Y-m-d');

        // L9: only a participant of this training can be marked (same as markAttendanceBulk).
        if (!TrainingParticipant::where('training_schedule_id', $trainingSchedule->id)->where('employee_id', $request->employee_id)->exists()) {
            return response()->json(['success' => false, 'message' => 'Only participants of this training can be marked.'], 422);
        }

        $attendance = TrainingAttendance::updateOrCreate(
            [
                'training_schedule_id' => $request->training_schedule_id,
                'employee_id' => $request->employee_id,
                'attendance_date' => $attendanceDate,
            ],
            array_merge([
                'status' => $request->status,
                'notes' => $request->notes,
            ], $isCorrection ? [
                'corrected_by' => $this->resort->id,
                'correction_reason' => $request->notes,
            ] : [])
        );

        return response()->json(['message' => 'Attendance saved successfully']);
    }

    public function getAttendanceChartData()
    {
        $resort_id = $this->resort->resort_id;

        // Fetch all training schedules that belong to this resort
        $trainings = TrainingSchedule::with(['trainingAttendances'])
            ->where('resort_id', $resort_id)
            ->get();

        $data = [
            'labels' => [],
            'values' => [],
            'late_percentage' => 0, // Initialize late percentage
            'colors' => ['#014653', '#53CAFF', '#EFB408', '#50B9BF', '#333333', '#8DC9C9']
        ];

        $totalEmployeesOverall = 0;
        $lateCountOverall = 0;

        foreach ($trainings as $training) {
            $totalEmployees = $training->trainingAttendances->count(); // Total employees scheduled
            $presentCount = $training->trainingAttendances->where('status', 'Present')->count(); // Employees marked Present
            $lateCount = $training->trainingAttendances->where('status', 'Late')->count(); // Employees marked Late
            
            // Accumulate for overall late percentage calculation
            $totalEmployeesOverall += $totalEmployees;
            $lateCountOverall += $lateCount;

            // Calculate attendance percentage
            $attendancePercentage = $totalEmployees > 0 ? ($presentCount / $totalEmployees) * 100 : 0;

            $data['labels'][] = $training->learningProgram->name ?? 'Unknown Training';
            $data['values'][] = round($attendancePercentage, 2);
        }

        // Calculate overall late attendance percentage
        $data['late_percentage'] = $totalEmployeesOverall > 0 ? round(($lateCountOverall / $totalEmployeesOverall) * 100, 2) : 0;

        return response()->json([
            'success' => true,
            'data' => $data
        ]);
    }

    public function getTrainingParticipationData()
    {
        $resort_id = $this->resort->resort_id;
        $scopedEmpIds = Common::getPerformanceScopedEmpIds();

        // Fetch trainings that involve at least one employee in scope.
        $trainings = TrainingSchedule::with(['trainingAttendances.employee.department'])
            ->where('resort_id', $resort_id)
            ->when(is_array($scopedEmpIds), fn($q) => $q->whereHas('trainingAttendances', fn($sq) => $sq->whereIn('employee_id', $scopedEmpIds)))
            ->get();

        $data = [
            'labels' => [],
            'datasets' => [],
            'colors' => ['#014653', '#53CAFF', '#EFB408', '#50B9BF', '#333333', '#7AD45A', '#FF4B4B', '#F5738D', '#53CAFF']
        ];

        $departmentWiseParticipation = [];

        foreach ($trainings as $training) {
            $trainingName = $training->learningProgram->name ?? 'Unknown Training';

            // Count participants
            $totalParticipants = $training->trainingAttendances->count();

            // Store label
            $data['labels'][] = $trainingName;

            // Department-wise participation
            foreach ($training->trainingAttendances as $attendance) {
                $department = $attendance->employee->department->name ?? 'Unknown';

                if (!isset($departmentWiseParticipation[$department])) {
                    $departmentWiseParticipation[$department] = [];
                }

                // Store department participation count for this training
                $departmentWiseParticipation[$department][$trainingName] = isset($departmentWiseParticipation[$department][$trainingName]) 
                    ? $departmentWiseParticipation[$department][$trainingName] + 1 
                    : 1;
            }
        }

        // Convert department participation data into datasets
        $colorIndex = 0;
        foreach ($departmentWiseParticipation as $department => $participationData) {
            $data['datasets'][] = [
                'label' => $department,
                'data' => array_map(fn($training) => $participationData[$training] ?? 0, $data['labels']),
                'backgroundColor' => $data['colors'][$colorIndex % count($data['colors'])],
                'borderColor' => '#fff',
                'borderWidth' => 2,
                'borderRadius' => 10,
            ];
            $colorIndex++;
        }

        return response()->json([
            'success' => true,
            'data' => $data
        ]);
    }

   


}
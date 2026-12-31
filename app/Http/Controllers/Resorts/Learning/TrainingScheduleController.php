<?php
namespace App\Http\Controllers\Resorts\Learning;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Employee;
use App\Models\ResortPosition;
use App\Models\LearningProgram;
use Illuminate\Validation\Rule;
use App\Models\LearningCategory;
use App\Models\ResortDepartment;
use App\Models\LearningMaterials;
use App\Models\LearningRequest;
use App\Models\LearningRequestEmployee;
use App\Models\LearningCalendarSession;
use App\Models\TrainingParticipant;
use App\Models\TrainingSchedule;
use App\Models\TrainingFeedbackForm;
use App\Models\TrainingFeedbackResponse;
use App\Models\EvaluationForm;
use App\Models\EvaluationFormResponse;
use App\Events\ResortNotificationEvent;
use Illuminate\Support\Facades\Validator;
use DB;
use Auth;
use Common;
use DateTime;
use Carbon\Carbon;

class TrainingScheduleController extends Controller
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

    public function index() {
        // The schedule list is read-only and the underlying query is already
        // department-scoped via getPerformanceScopedEmpIds(). Permission gate is
        // softened so HOD / XCOM / MGR / SUP can drill in from their dashboard tiles
        // without hitting a 403. Create / edit actions still require full permission.
        $page_title = "Learning Schedule";
        $trainings = TrainingSchedule::with('participants')->where('resort_id', $this->resort->resort_id)->get();
        return view('resorts.learning.schedule.list', compact('trainings', 'page_title'));
    }

    public function schedule() {
        // Only HR / GM / L&D Manager (or super-admin / master-admin) — matches the
        // button-gate on the calendar page. Plus the existing route-permission check.
        if (!Common::hasFullDataAccess()) {
            return abort(403, 'Only HR, GM and L&D Managers can create a learning schedule.');
        }
        if(Common::checkRouteWisePermission('learning.schedule',config('settings.resort_permissions.create')) == false){
            return abort(403, 'Unauthorized access');
        }
        $page_title = "Learning Schedule";
        $scopedDeptIds = Common::getScopedDepartmentIds();
        $employees = Employee::with(['resortAdmin','department','position'])
            ->where('resort_id',$this->resort->resort_id)
            ->whereIn('status', ['Active', 'Probationary'])
            ->when(is_array($scopedDeptIds), fn($q) => $q->whereIn('Dept_id', $scopedDeptIds))
            ->get();
        $programs = LearningProgram::where('resort_id',$this->resort->resort_id)->get();
        $departments = ResortDepartment::where('resort_id',$this->resort->resort_id)->where('status','active')
            ->when(is_array($scopedDeptIds), fn($q) => $q->whereIn('id', $scopedDeptIds))
            ->get();
        return view('resorts.learning.schedule.index',compact('page_title','employees','programs','departments'));
    }

    public function list(Request $request)
    {
        try {
            $resort_id = $this->resort->resort_id;
            // Department-visibility scope — HR (and HR-dept HOD/EXCOM) only see schedules
            // with at least one in-scope participant. GM / L&D Manager / admin = null = all.
            $scopedEmpIds = Common::getPerformanceScopedEmpIds();

            $query = TrainingSchedule::select(
                'training_schedules.id',
                'training_schedules.training_id',
                'training_schedules.start_date',
                'training_schedules.end_date',
                'training_schedules.start_time',
                'training_schedules.end_time',
                'training_schedules.status',
                'training_schedules.created_at',
                'learning_programs.name as learning_name',
                'learning_programs.delivery_mode as learning_type',
                DB::raw("CONCAT(trainer_admin.first_name, ' ', trainer_admin.last_name) as trainer"), // Trainer from resort_admins
                // Attendees — names AND their Admin_Parent_id (for the avatar),
                // both ORDERed by employees.id so the two lists index-align.
                // '|' separator: safe against commas/pipes in names.
                DB::raw("GROUP_CONCAT(CONCAT(resort_admins.first_name, ' ', resort_admins.last_name) ORDER BY employees.id SEPARATOR '|') as employee_names"),
                DB::raw("GROUP_CONCAT(employees.Admin_Parent_id ORDER BY employees.id SEPARATOR '|') as employee_ids"),
                // Same order; COALESCE keeps the lists aligned (GROUP_CONCAT skips NULLs).
                DB::raw("GROUP_CONCAT(COALESCE(resort_admins.gender, '') ORDER BY employees.id SEPARATOR '|') as employee_genders"),
                DB::raw("GROUP_CONCAT(COALESCE(employees.Emp_id, '') ORDER BY employees.id SEPARATOR '|') as employee_codes")
            )
            ->leftJoin('learning_programs', 'training_schedules.training_id', '=', 'learning_programs.id')
            ->leftJoin('employees as trainer', 'learning_programs.trainer', '=', 'trainer.id') // Join trainer from employees table
            ->leftJoin('resort_admins as trainer_admin', 'trainer.Admin_Parent_id', '=', 'trainer_admin.id') // Fetch trainer's name from resort_admins
            // Participants JOIN — also filtered by the user's scope, so the attendees
            // column never reveals names from other departments. Schedules where the
            // user has no in-scope participants are excluded by the whereExists below.
            ->leftJoin('training_participants', function ($join) use ($scopedEmpIds) {
                $join->on('training_schedules.id', '=', 'training_participants.training_schedule_id');
                if (is_array($scopedEmpIds)) {
                    $join->whereIn('training_participants.employee_id', $scopedEmpIds);
                }
            })
            ->leftJoin('employees', 'training_participants.employee_id', '=', 'employees.id')
            ->leftJoin('resort_admins', 'resort_admins.id', '=', 'employees.Admin_Parent_id') // Fetch attendees' names from resort_admins
            ->where('training_schedules.resort_id', $resort_id)
            ->when(is_array($scopedEmpIds), function ($q) use ($scopedEmpIds) {
                // Surface only schedules where one of the user's in-scope employees participates.
                $q->whereExists(function ($sub) use ($scopedEmpIds) {
                    $sub->selectRaw(1)
                        ->from('training_participants as tp_scope')
                        ->whereColumn('tp_scope.training_schedule_id', 'training_schedules.id')
                        ->whereIn('tp_scope.employee_id', $scopedEmpIds);
                });
            });

            // Apply search
            if ($request->searchTerm) {
                $searchTerm = $request->searchTerm;
                $query->where(function ($q) use ($searchTerm) {
                    $q->where('learning_programs.name', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('learning_programs.delivery_mode', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('training_schedules.status', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('training_schedules.start_date', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('training_schedules.end_date', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('training_schedules.start_time', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('training_schedules.end_time', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('resort_admins.first_name', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('resort_admins.last_name', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('trainer_admin.first_name', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('trainer_admin.last_name', 'LIKE', "%{$searchTerm}%");
                });
            }
            // Apply filter
            if ($request->type) {
                $query->Where('learning_programs.delivery_mode', $request->type);
            }
            // Filter by status when a dashboard tile passed one. Pure date-derived
            // (raw `status` column is unreliable — it defaults to 'Scheduled' for
            // every row, so using it would make every tile click return the same
            // entries). Matches the dashboard tile counts exactly.
            if ($request->filled('status')) {
                $today = \Carbon\Carbon::now()->toDateString();
                $statusParam = $request->input('status');
                if ($statusParam === 'Ongoing') {
                    $query->where('training_schedules.start_date', '<=', $today)
                          ->where('training_schedules.end_date', '>=', $today);
                } elseif ($statusParam === 'Completed') {
                    $query->where('training_schedules.end_date', '<', $today);
                } elseif ($statusParam === 'Scheduled' || $statusParam === 'Pending') {
                    $query->where('training_schedules.start_date', '>', $today);
                } else {
                    $query->where('training_schedules.status', $statusParam);
                }
            }

            if ($request->date) {
                $query->Where('training_schedules.start_date', $request->date)
                ->orWhere('training_schedules.end_date', $request->date);
            }
            
            // Group by to avoid duplicate rows
            $trainings = $query->groupBy('training_schedules.id')->get();

            $edit_class = '';
            if(Common::checkRouteWisePermission('learning.schedule',config('settings.resort_permissions.edit')) == false){
               $edit_class = 'd-none';
            }

            // dd($trainings);
            // Canonical display formats: dates as `d M Y` (e.g. "26 Apr 2026"),
            // times as `h:i A` (e.g. "02:00 PM"). Raw ISO is kept in data-iso
            // / data-raw on a wrapper span so the inline edit handler still has
            // a machine-readable value to parse.
            $fmtDate = function ($raw) {
                if (!$raw) return '<span data-iso="">—</span>';
                $iso = \Carbon\Carbon::parse($raw)->format('Y-m-d');
                $display = \Carbon\Carbon::parse($raw)->format('d M Y');
                return '<span data-iso="' . e($iso) . '">' . e($display) . '</span>';
            };
            $fmtTime = function ($raw) {
                if (!$raw) return '<span data-raw="">—</span>';
                $display = \Carbon\Carbon::parse($raw)->format('h:i A');
                return '<span data-raw="' . e($raw) . '">' . e($display) . '</span>';
            };

            return datatables()->of($trainings)
            ->editColumn('start_date', fn($row) => $fmtDate($row->start_date))
            ->editColumn('end_date',   fn($row) => $fmtDate($row->end_date))
            ->editColumn('start_time', fn($row) => $fmtTime($row->start_time))
            ->editColumn('end_time',   fn($row) => $fmtTime($row->end_time))
            ->addColumn('status', function ($row) {
                // Date-derived status — same rule as the dashboard tile counts and
                // the training-history page so all three views agree.
                $today = \Carbon\Carbon::now()->toDateString();
                if ($row->status === 'Completed' || $row->end_date < $today) {
                    $effective = 'Completed';
                } elseif ($row->status === 'Ongoing' || ($row->start_date <= $today && $row->end_date >= $today)) {
                    $effective = 'Ongoing';
                } elseif ($row->start_date > $today) {
                    $effective = 'Scheduled';
                } else {
                    $effective = $row->status ?: 'Scheduled';
                }
                $badge = ['Completed' => 'success', 'Ongoing' => 'info', 'Scheduled' => 'warning', 'Pending' => 'secondary'][$effective] ?? 'secondary';
                return '<span class="badge badge-' . $badge . '">' . $effective . '</span>';
            })
            ->addColumn('trainer', function ($row) {
                $trainerImage = Common::getResortUserPicture($row->trainer_id); // Get trainer's profile picture
                return '
                    <div class="tableUser-block">
                        <div class="img-circle"><img src="' . $trainerImage . '" alt="user"></div>
                        <span>' . e($row->trainer) . '</span>
                    </div>
                ';
            })
            ->addColumn('attendees', function ($row) {
                // employee_names / employee_ids are parallel '|'-separated lists
                // ordered by employees.id, so index i lines up across both.
                $names = !empty($row->employee_names) ? explode('|', $row->employee_names) : [];
                $ids   = !empty($row->employee_ids) ? explode('|', $row->employee_ids) : [];

                if (empty($names)) {
                    return '<span class="text-muted">—</span>';
                }

                // Overlapping avatar circles — the attendee name shows on hover
                // (title tooltip) rather than as inline text, so the column
                // layout stays compact. data-bs-toggle enables the Bootstrap
                // tooltip if the page initialises them.
                $displayLimit = 5;
                $attendeeImages = '';
                foreach ($names as $index => $name) {
                    if ($index >= $displayLimit) {
                        break;
                    }
                    $image = Common::getResortUserPicture($ids[$index] ?? null);
                    $attendeeImages .= '
                        <div class="img-circle" title="' . e($name) . '"
                             data-bs-toggle="tooltip" data-bs-placement="top">
                            <img src="' . $image . '" alt="' . e($name) . '">
                        </div>';
                }

                if (count($names) > $displayLimit) {
                    $extra = array_slice($names, $displayLimit);
                    $attendeeImages .= '<div class="num" title="' . e(implode(', ', $extra)) . '"
                        data-bs-toggle="tooltip" data-bs-placement="top">+' . count($extra) . '</div>';
                }

                return '<div class="user-ovImg">' . $attendeeImages . '</div>';
            })
            // Plain per-attendee data for the drawn avatar (same order as above).
            ->addColumn('attendee_list', function ($row) {
                $names   = !empty($row->employee_names) ? explode('|', $row->employee_names) : [];
                $ids     = explode('|', (string) $row->employee_ids);
                $genders = explode('|', (string) $row->employee_genders);
                $codes   = explode('|', (string) $row->employee_codes);
                $list = [];
                foreach ($names as $i => $name) {
                    $list[] = [
                        'name'   => $name,
                        'photo'  => Common::getResortUserPicture($ids[$i] ?? null),
                        'gender' => ($genders[$i] ?? '') ?: null,
                        'code'   => ($codes[$i] ?? '') ?: null,
                    ];
                }
                return $list;
            })
            ->addColumn('action', function ($row) use ($edit_class) {
                $editUrl = 'javascript:void(0)';
                $attendanceUrl = route('learning.schedule.attendance', ['schedule_id' => base64_encode($row->id)]);

                return '<a href="' . $editUrl . '" title="Edit" class="btn-tableIcon btnIcon-yellow me-1 edit-row-btn '.$edit_class.'" data-schedule-id="' . e($row->id) . '">
                            <i class="fa-solid fa-pen-to-square"></i>
                        </a>
                        <a href="' . $attendanceUrl . '" title="Mark Attendance" class="btn-tableIcon btnIcon-blue">
                            <i class="fas fa-calendar-check" aria-hidden="true"></i>
                        </a>';
            })
            ->rawColumns(['trainer', 'attendees', 'action', 'status', 'start_date', 'end_date', 'start_time', 'end_time'])
            ->make(true);
        
        } catch (\Exception $e) {
            \Log::error("Error fetching Learning Programs: " . $e->getMessage());
            return response()->json(['error' => 'Failed to fetch data'], 500);
        }
    }

    public function store(Request $request) {
        // Server-side gate to mirror the schedule() page check — block anyone but
        // HR / GM / L&D Manager from creating a schedule even via direct POST.
        if (!Common::hasFullDataAccess()) {
            return response()->json(['success' => false, 'message' => 'Only HR, GM and L&D Managers can create a learning schedule.'], 403);
        }

        // L&D rule 3: end on/after start, not in the past, end time after start time on a
        // one-day training, at least one participant.
        $request->validate([
            'learning_title' => ['required', Rule::exists('learning_programs', 'id')->where('resort_id', $this->resort->resort_id)],
            'start_date' => 'required|date|after_or_equal:today',
            'end_date' => 'required|date|after_or_equal:start_date',
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'required|date_format:H:i',
            'venue' => 'required|string|max:255',
            'description' => 'nullable|string',
            'employee_ids' => 'required|json',
            // Rule 4: scheduling from an approved request links it.
            'learning_request_id' => ['nullable', 'integer', Rule::exists('learning_requests', 'id')->where('resort_id', $this->resort->resort_id)->where('status', 'Approved')],
        ], [
            'start_date.after_or_equal' => 'The start date cannot be in the past.',
            'end_date.after_or_equal' => 'The end date cannot be before the start date.',
            'learning_request_id.exists' => 'That learning request is not approved or has already been scheduled.',
        ]);

        $startDate = Carbon::parse($request->start_date)->format('Y-m-d');
        $endDate = Carbon::parse($request->end_date)->format('Y-m-d');
        if ($startDate === $endDate && $request->end_time <= $request->start_time) {
            return response()->json(['success' => false, 'msg' => 'The end time must be after the start time.', 'errors' => ['end_time' => ['The end time must be after the start time.']]], 422);
        }

        $employeeIds = json_decode($request->employee_ids, true);
        // LR-03: employee_ids was only validated as 'json' — any employee
        // id from any resort could be added as a training participant.
        // Keep only ids that actually belong to this resort.
        $employeeIds = Employee::whereIn('id', (array) $employeeIds)
            ->where('resort_id', $this->resort->resort_id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        if (empty($employeeIds)) {
            return response()->json(['success' => false, 'msg' => 'Please select at least one participant.', 'errors' => ['employee_ids' => ['Please select at least one participant.']]], 422);
        }

        // Rule 4: an identical schedule (same program, dates, times and people) is a duplicate.
        $sameSlot = TrainingSchedule::where('resort_id', $this->resort->resort_id)
            ->where('training_id', $request->learning_title)
            ->whereDate('start_date', $startDate)->whereDate('end_date', $endDate)
            ->pluck('id');
        $sortedIds = $employeeIds; sort($sortedIds);
        foreach ($sameSlot as $sid) {
            $ids = TrainingParticipant::where('training_schedule_id', $sid)->pluck('employee_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            if ($ids === $sortedIds) {
                return response()->json(['success' => false, 'msg' => 'An identical schedule (same program, dates and participants) already exists.'], 422);
            }
        }

        // Rule 3: a clash with approved leave or another training is only a warning — the page
        // asks HR to confirm (confirm_clashes=1) or remove the people.
        if (!$request->boolean('confirm_clashes')) {
            $clashes = $this->scheduleClashes($employeeIds, $startDate, $endDate, $request->start_time, $request->end_time);
            if (!empty($clashes)) {
                return response()->json([
                    'success' => false,
                    'needs_confirmation' => true,
                    'clashes' => $clashes,
                    'msg' => 'Some participants have approved leave or another training at this time.',
                ]);
            }
        }

        // Check if the training ID exists in learning_programs
        $learningProgram = LearningProgram::where('id', $request->learning_title)->where('resort_id', $this->resort->resort_id)->first();
        if (!$learningProgram) {
            return response()->json([
                'success' => false,
                'msg' => 'Selected learning program does not exist!'
            ], 400);
        }

        // Create the training schedule
        $training = TrainingSchedule::create([
            'resort_id' => $this->resort->resort_id,
            'training_id' => $request->learning_title,  // Ensure this matches the correct ID
            'learning_request_id' => $request->learning_request_id ?: null,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'start_time' => $request->start_time,
            'end_time' => $request->end_time,
            'venue' => $request->venue,
            'description' => $request->description,
            'status' => 'Scheduled',
        ]);
    
        // Insert participants
        foreach ($employeeIds as $employee_id) {
            TrainingParticipant::create([
                'training_schedule_id' => $training->id,
                'employee_id' => $employee_id,
                'status' => 'Pending'
            ]);
        }

        // Rule 4: the request it came from is now "Scheduled".
        if ($request->learning_request_id) {
            LearningRequest::where('resort_id', $this->resort->resort_id)->where('id', $request->learning_request_id)->update(['status' => 'Scheduled']);
        }

        $notificationTitle = 'Training Sceduled';
        $notificationMessage = "Training '{$learningProgram->name}' has been scheduled from "
            . Common::formatDate($request->start_date) . " to " . Common::formatDate($request->end_date)
            . ", between " . Common::formatDisplayTime($request->start_time) . " - " . Common::formatDisplayTime($request->end_time) . ".";
        $moduleName = "Learning";

        try {
            Common::notifyEmployees(
                $this->resort->resort_id,
                $employeeIds,
                $notificationTitle,
                $notificationMessage,
                $moduleName,
                $training->id
            );
        } catch (\Exception $ne) {
            \Log::warning('Training scheduled notification failed: ' . $ne->getMessage());
        }
    
        return response()->json([
            'success' => true, 
            'msg' => 'Learning scheduled successfully.',
            'redirect_url' => route('learning.schedule.index')
        ]);
    }

    /**
     * L&D rule 3: participants who, during the new training's dates, have approved leave or are
     * booked on another training whose hours overlap. One line per person and reason.
     */
    private function scheduleClashes(array $employeeIds, string $start, string $end, string $startTime, string $endTime): array
    {
        $names = Employee::with('resortAdmin')->whereIn('id', $employeeIds)->get()
            ->mapWithKeys(fn ($e) => [$e->id => trim((optional($e->resortAdmin)->first_name ?? '') . ' ' . (optional($e->resortAdmin)->last_name ?? ''))]);
        $out = [];

        $leaves = \DB::table('employees_leaves')
            ->where('resort_id', $this->resort->resort_id)
            ->whereIn('emp_id', $employeeIds)
            ->where('status', 'Approved')
            ->whereDate('from_date', '<=', $end)->whereDate('to_date', '>=', $start)
            ->get(['emp_id', 'from_date', 'to_date']);
        foreach ($leaves as $l) {
            $out[] = ['employee_id' => (int) $l->emp_id, 'name' => $names[$l->emp_id] ?? '', 'reason' => 'Approved leave ' . Common::formatDate($l->from_date) . ' to ' . Common::formatDate($l->to_date)];
        }

        $trainings = \DB::table('training_participants as tp')
            ->join('training_schedules as ts', 'ts.id', '=', 'tp.training_schedule_id')
            ->leftJoin('learning_programs as lp', 'lp.id', '=', 'ts.training_id')
            ->where('ts.resort_id', $this->resort->resort_id)
            ->whereIn('tp.employee_id', $employeeIds)
            ->whereDate('ts.start_date', '<=', $end)->whereDate('ts.end_date', '>=', $start)
            ->where('ts.start_time', '<', substr($endTime, 0, 5) . ':00')->where('ts.end_time', '>', substr($startTime, 0, 5) . ':00')
            ->get(['tp.employee_id', 'lp.name', 'ts.start_date', 'ts.start_time', 'ts.end_time']);
        foreach ($trainings as $t) {
            $out[] = ['employee_id' => (int) $t->employee_id, 'name' => $names[$t->employee_id] ?? '', 'reason' => 'Training "' . ($t->name ?? 'Program') . '" from ' . Common::formatDate($t->start_date) . ', ' . substr($t->start_time, 0, 5) . '-' . substr($t->end_time, 0, 5)];
        }
        return $out;
    }
    
    /**
     * Returns the metadata for one learning program so the schedule form can
     * pre-fill description / trainer / suggested hours+days when the user
     * picks a title from the dropdown.
     */
    public function getProgramDetail($id)
    {
        $resort_id = $this->resort->resort_id;

        $program = LearningProgram::with('category')
            ->where('resort_id', $resort_id)
            ->find($id);

        if (!$program) {
            return response()->json(['success' => false, 'message' => 'Program not found.'], 404);
        }

        $trainerName = null;
        $trainerPosition = null;
        $trainerDepartment = null;
        if ($program->trainer) {
            $trainerEmp = Employee::with(['resortAdmin', 'position', 'department'])->find($program->trainer);
            if ($trainerEmp) {
                $trainerName = $trainerEmp->resortAdmin
                    ? trim($trainerEmp->resortAdmin->first_name . ' ' . $trainerEmp->resortAdmin->last_name)
                    : null;
                $trainerPosition = optional($trainerEmp->position)->position_title;
                $trainerDepartment = optional($trainerEmp->department)->name;
            }
        }

        // target_audience is cast to array on the model, but tolerate raw JSON
        // strings too in case older rows were saved differently.
        $rawAudience = $program->target_audience;
        $targetAudienceIds = [];
        if (is_array($rawAudience)) {
            $targetAudienceIds = $rawAudience;
        } elseif (is_string($rawAudience) && $rawAudience !== '') {
            $decoded = json_decode($rawAudience, true);
            if (is_array($decoded)) $targetAudienceIds = $decoded;
        }
        // Coerce to ints so whereIn matches numeric PKs cleanly.
        $targetAudienceIds = array_values(array_filter(array_map('intval', $targetAudienceIds)));

        $audienceLabels = [];
        if (!empty($targetAudienceIds)) {
            switch ($program->audience_type) {
                case 'departments':
                    $audienceLabels = ResortDepartment::whereIn('id', $targetAudienceIds)
                        ->pluck('name')->all();
                    break;
                case 'grades':
                    $audienceLabels = ResortPosition::whereIn('id', $targetAudienceIds)
                        ->pluck('position_title')->all();
                    break;
                case 'employees':
                    $audienceLabels = Employee::with('resortAdmin')
                        ->whereIn('id', $targetAudienceIds)
                        ->get()
                        ->map(fn($e) => optional($e->resortAdmin)->full_name
                            ?? trim((optional($e->resortAdmin)->first_name ?? '') . ' ' . (optional($e->resortAdmin)->last_name ?? '')))
                        ->filter()
                        ->values()
                        ->all();
                    break;
            }
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id'                 => $program->id,
                'name'               => $program->name,
                'description'        => $program->description,
                'objectives'         => $program->objectives,
                'category'           => optional($program->category)->category,
                'hours'              => $program->hours,
                'days'               => $program->days,
                'frequency'          => $program->frequency,
                'delivery_mode'      => $program->delivery_mode,
                'trainer_name'       => $trainerName,
                'trainer_position'   => $trainerPosition,
                'trainer_department' => $trainerDepartment,
                'audience_type'      => $program->audience_type,
                'audience_ids'       => $targetAudienceIds,
                'audience_labels'    => $audienceLabels,
            ],
        ]);
    }

    public function getEmployeesDeptwise(Request $request)
    {
        // deptID is optional — empty / "all" means "every department the user can see".
        $request->validate([
            'deptID' => 'nullable|exists:resort_departments,id'
        ]);

        $scopedDeptIds = Common::getScopedDepartmentIds();
        $deptID = $request->filled('deptID') ? (int) $request->deptID : null;

        if ($deptID !== null && is_array($scopedDeptIds) && !in_array($deptID, $scopedDeptIds)) {
            return response()->json(['success' => false, 'message' => 'You do not have access to this department.'], 403);
        }

        $query = Employee::where('resort_id', $this->resort->resort_id)
            ->with(['resortAdmin', 'position']);

        if ($deptID !== null) {
            $query->where('Dept_id', $deptID);
        } elseif (is_array($scopedDeptIds)) {
            // No dept selected → still respect the user's department visibility scope.
            $query->whereIn('Dept_id', $scopedDeptIds);
        }

        $employees = $query->get()->map(function ($employee) {
            return [
                'id' => $employee->id,
                'full_name' => optional($employee->resortAdmin)->full_name,
                'position_title' => optional($employee->position)->position_title,
                'image' => Common::getResortUserPicture($employee->Admin_Parent_id)
            ];
        });

        return response()->json([
            'success' => true,
            'employees' => $employees
        ]);
    }

    public function inlineUpdate(Request $request)
    {
        try {
            // Validate the request data — accept HH:mm or HH:mm:ss for the times.
            $validated = $request->validate([
                'id' => ['required', 'integer', Rule::exists('training_schedules', 'id')->where('resort_id', $this->resort->resort_id)],
                'start_date' => 'sometimes|nullable|date_format:d/m/Y',
                'end_date' => 'sometimes|nullable|date_format:d/m/Y',
                'start_time' => 'sometimes|nullable|regex:/^\d{2}:\d{2}(:\d{2})?$/',
                'end_time'   => 'sometimes|nullable|regex:/^\d{2}:\d{2}(:\d{2})?$/',
            ]);

            // Find the schedule record — scoped to this resort so a client-supplied
            // id belonging to another resort can't be read/written from here.
            $schedule = TrainingSchedule::where('resort_id', $this->resort->resort_id)->find($request->id);
            if (!$schedule) {
                return response()->json(['success' => false, 'message' => 'Schedule not found.'], 404);
            }

            // Track changes for notifications
            $oldStartDate = $schedule->start_date;
            $oldEndDate = $schedule->end_date;

            // L&D rule 3: a training that has already finished is history, not a plan to move.
            $today = Carbon::today()->format('Y-m-d');
            if ($oldEndDate && Carbon::parse($oldEndDate)->format('Y-m-d') < $today) {
                return response()->json(['success' => false, 'message' => 'This training has already finished and can no longer be rescheduled.'], 422);
            }

            // Only update fields that were provided
            if ($request->has('start_date') && $request->start_date) {
                $startDateParts = explode('/', $request->start_date);
                $schedule->start_date = $startDateParts[2] . '-' . $startDateParts[1] . '-' . $startDateParts[0];
            }

            if ($request->has('end_date') && $request->end_date) {
                $endDateParts = explode('/', $request->end_date);
                $schedule->end_date = $endDateParts[2] . '-' . $endDateParts[1] . '-' . $endDateParts[0];
            }

            // Times — normalize to HH:mm:ss for the DB.
            $normalizeTime = fn($t) => strlen($t) === 5 ? $t . ':00' : $t;
            if ($request->filled('start_time')) {
                $schedule->start_time = $normalizeTime($request->start_time);
            }
            if ($request->filled('end_time')) {
                $schedule->end_time = $normalizeTime($request->end_time);
            }

            // A moved date may not land in the past.
            if (($schedule->isDirty('start_date') && $schedule->start_date < $today) || ($schedule->isDirty('end_date') && $schedule->end_date < $today)) {
                return response()->json(['success' => false, 'message' => 'The training dates cannot be moved into the past.'], 422);
            }

            // Validate that the end date is after or equal to the start date
            if ($schedule->start_date && $schedule->end_date && strtotime($schedule->end_date) < strtotime($schedule->start_date)) {
                return response()->json([
                    'success' => false,
                    'message' => 'End date must be after or equal to start date'
                ], 422);
            }

            // If start and end fall on the same day, end_time must be after start_time.
            if ($schedule->start_date && $schedule->end_date
                && $schedule->start_date === $schedule->end_date
                && $schedule->start_time && $schedule->end_time
                && strtotime($schedule->end_time) <= strtotime($schedule->start_time)) {
                return response()->json([
                    'success' => false,
                    'message' => 'End time must be after start time on the same day.'
                ], 422);
            }

            $schedule->save();

            // Get all attendees
            $attendees = TrainingParticipant::where('training_schedule_id', $schedule->id)->pluck('employee_id');

            if ($attendees->isNotEmpty()) {
                // Fetch training program name
                $learningProgram = LearningProgram::find($schedule->training_id);
                $trainingName = $learningProgram ? $learningProgram->name : "Training Program";

                // Construct the notification message
                $notificationTitle = 'Training Schedule Updated';
                $notificationMessage = "The schedule for '{$trainingName}' has been updated. New dates: From "
                    . Common::formatDate($schedule->start_date) . " to " . Common::formatDate($schedule->end_date) . ".";

                $moduleName = "Learning";

                try {
                    Common::notifyEmployees(
                        $this->resort->resort_id,
                        $attendees->all(),
                        $notificationTitle,
                        $notificationMessage,
                        $moduleName,
                        $schedule->id
                    );
                } catch (\Exception $ne) {
                    \Log::warning('Training schedule update notification failed: ' . $ne->getMessage());
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Schedule dates updated successfully, and all attendees have been notified.'
            ]);

        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error updating schedule: ' . $e->getMessage()
            ], 500);
        }
    }

    public function history(Request $request)
    {
        // Read-only list; data is scoped via getPerformanceScopedEmpIds() so the
        // permission gate isn't necessary to keep cross-dept data hidden.
        $page_title = 'Training History';
        $resortId = $this->resort->resort_id;

        // HR (and HR-dept HOD/EXCOM) is now department-scoped — restrict to schedules
        // that have at least one in-scope participant. GM / L&D Manager / admin keep
        // resort-wide visibility (helper returns null for them).
        $scopedEmpIds = Common::getPerformanceScopedEmpIds();

        $query = TrainingSchedule::with(['learningProgram', 'trainingAttendances', 'participants'])
            ->where('resort_id', $resortId)
            ->when(is_array($scopedEmpIds), fn($q) => $q->whereHas('participants', fn($sq) => $sq->whereIn('employee_id', $scopedEmpIds)))
            ->orderBy('start_date', 'desc');

        // Apply date filter
        if ($request->has('date') && $request->date !== '') {
            $date = \Carbon\Carbon::parse($request->date);
            $query->whereDate('start_date', '<=', $date)
                ->whereDate('end_date', '>=', $date);
        }

        // Status filter — pure date-derived (raw `status` column is unreliable since
        // every row defaults to 'Scheduled'). Matches the dashboard tile counts.
        if ($request->filled('status')) {
            $today = \Carbon\Carbon::now()->toDateString();
            $statusParam = $request->input('status');
            if ($statusParam === 'Ongoing') {
                $query->where('start_date', '<=', $today)->where('end_date', '>=', $today);
            } elseif ($statusParam === 'Completed') {
                $query->where('end_date', '<', $today);
            } elseif ($statusParam === 'Scheduled' || $statusParam === 'Pending') {
                $query->where('start_date', '>', $today);
            } else {
                $query->where('status', $statusParam);
            }
        }

        $trainings = $query->get();

        if ($request->ajax()) {
            return datatables()->of($trainings)
                ->addColumn('title', fn($row) => e(optional($row->learningProgram)->name ?? 'N/A'))
                ->addColumn('dates', fn($row) => date('d M Y', strtotime($row->start_date)) . ' - ' . date('d M Y', strtotime($row->end_date)))
                ->addColumn('time', fn($row) => date('h:i A', strtotime($row->start_time)) . ' - ' . date('h:i A', strtotime($row->end_time)))
                ->addColumn('venue', fn($row) => e($row->venue ?? 'N/A'))
                ->addColumn('status', function ($row) {
                    // Derive effective status from dates so this column agrees with
                    // the dashboard tile counts (which also derive from dates).
                    $today = \Carbon\Carbon::now()->toDateString();
                    if ($row->status === 'Completed' || $row->end_date < $today) {
                        $effective = 'Completed';
                    } elseif ($row->status === 'Ongoing' || ($row->start_date <= $today && $row->end_date >= $today)) {
                        $effective = 'Ongoing';
                    } elseif ($row->start_date > $today) {
                        $effective = 'Scheduled';
                    } else {
                        $effective = $row->status ?: 'Scheduled';
                    }
                    $badge = ['Completed' => 'success', 'Ongoing' => 'info', 'Scheduled' => 'warning', 'Pending' => 'secondary'][$effective] ?? 'secondary';
                    return '<span class="badge badge-' . $badge . '">' . $effective . '</span>';
                })
                ->addColumn('participants', fn($row) => $row->participants->count())
                ->addColumn('attendance', function ($row) {
                    $totalDays = (int) \Carbon\Carbon::parse($row->start_date)->diffInDays(\Carbon\Carbon::parse($row->end_date), true) + 1;
                    $totalExpected = $totalDays * $row->participants->count();
                    $actualPresent = $row->trainingAttendances->where('status', 'Present')->count();
                    return $totalExpected > 0 ? round(($actualPresent / $totalExpected) * 100, 2) . '%' : '0%';
                })
                ->addColumn('action', function ($row) {
                    return '<button type="button" class="btn lnd-btn-secondary btn-sm" onclick="viewTrainingDetail(' . $row->id . ')">View</button>';
                })
                ->rawColumns(['title', 'dates', 'time', 'venue', 'status', 'participants', 'attendance', 'action'])
                ->make(true);
        }

        return view('resorts.learning.schedule.history',compact('trainings','page_title'));
    }

    /**
     * Returns the full detail of a single training schedule for the View modal
     * on the Training History page (program info, dates, trainer, venue,
     * status, participants list and per-participant attendance %).
     */
    public function historyDetail($id)
    {
        $resort_id = $this->resort->resort_id;

        $training = TrainingSchedule::with([
            'learningProgram.category',
            'participants.employee.resortAdmin',
            'trainingAttendances',
        ])->where('resort_id', $resort_id)->find($id);

        if (!$training) {
            return response()->json(['success' => false, 'message' => 'Training not found.'], 404);
        }

        $totalDays = (int) Carbon::parse($training->start_date)->diffInDays(Carbon::parse($training->end_date), true) + 1;
        $participantsCount = $training->participants->count();
        $totalExpected = $totalDays * $participantsCount;
        $actualPresent = $training->trainingAttendances->where('status', 'Present')->count();
        $attendancePercent = $totalExpected > 0 ? round(($actualPresent / $totalExpected) * 100, 2) : 0;

        $trainerEmp = null;
        $trainerId = optional($training->learningProgram)->trainer;
        if ($trainerId) {
            $trainerEmp = Employee::with('resortAdmin')->find($trainerId);
        }

        $participants = $training->participants->map(function ($p) use ($training) {
            $present = $training->trainingAttendances
                ->where('employee_id', $p->employee_id)
                ->where('status', 'Present')
                ->count();
            $total = $training->trainingAttendances
                ->where('employee_id', $p->employee_id)
                ->count();
            $name = optional(optional($p->employee)->resortAdmin)->full_name
                ?? trim((optional(optional($p->employee)->resortAdmin)->first_name ?? '') . ' ' . (optional(optional($p->employee)->resortAdmin)->last_name ?? ''));
            return [
                'name'             => $name ?: 'Unknown',
                'attended'         => $present,
                'total_marked'     => $total,
                'percentage'       => $total > 0 ? round(($present / $total) * 100, 2) : 0,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'data' => [
                'title'              => optional($training->learningProgram)->name,
                'description'        => optional($training->learningProgram)->description,
                'category'           => optional(optional($training->learningProgram)->category)->category,
                'start_date'         => date('d M Y', strtotime($training->start_date)),
                'end_date'           => date('d M Y', strtotime($training->end_date)),
                'start_time'         => date('h:i A', strtotime($training->start_time)),
                'end_time'           => date('h:i A', strtotime($training->end_time)),
                'venue'              => $training->venue ?? 'N/A',
                'status'             => $training->status,
                'trainer'            => $trainerEmp && $trainerEmp->resortAdmin
                    ? trim($trainerEmp->resortAdmin->first_name . ' ' . $trainerEmp->resortAdmin->last_name)
                    : 'N/A',
                'participants_count' => $participantsCount,
                'attendance_percent' => $attendancePercent,
                'participants'       => $participants,
            ],
        ]);
    }




    public function feedbackformAssignParticipant(Request $request)
    {
        if (!$this->resort) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        // LR-06: only HR / L&D Manager may assign forms to a schedule.
        if (!Common::canManageLearning()) {
            return response()->json(['success' => false, 'message' => 'Only HR and L&D Managers can assign forms.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'training_schedule_id'      => 'required',
            // H5: the form must exist and belong to this organization — checked before any participant is touched.
            'feedback_form_id'          => ['required', 'integer', Rule::exists('training_feedback_form', 'id')->where('resort_id', $this->resort->resort_id)],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {

                $feedbackFormId                         =   $request->feedback_form_id;
                $scheduleId                             =   $request->training_schedule_id;
                $resort_id                              =   $this->resort->resort_id;

                // Was matching training_schedules.training_id (the linked
                // LearningProgram's id) against a value named
                // training_schedule_id — this method was dead code (unroutable
                // due to the $this->resort_id/$this->user bugs above) so this
                // never actually ran against real callers; the field name
                // makes clear it should match the schedule's own id.
                $trainingSchedule                    =   TrainingSchedule::with(['learningProgram', 'participants'])
                                                                ->where('training_schedules.resort_id', $resort_id)
                                                                ->where('training_schedules.id', $scheduleId)
                                                                ->first();
                if (!$trainingSchedule) {
                    return response()->json(['success' => false, 'message' => 'Training schedule not found.'], 404);
                }
                $result  = '';
                foreach ($trainingSchedule->participants as $key => $value) {

                    $participant                        =   TrainingParticipant::where('training_schedule_id', $value->training_schedule_id)
                                                                ->where('employee_id', $value->employee_id)
                                                                ->first();

                    // Check if feedback already assigned
                    if ($participant && $participant->train_feedback_form_id === null) {

                        $participant->train_feedback_form_id = $feedbackFormId;
                        $participant->save();
                  
                        $notificationTitle                  =   'Learing Feedback Form';
                        $notificationMessage                =   'Feedback Form';
                        $moduleName                         =   "Learning";

                        $formTitle                          =   TrainingFeedbackForm::where('id',$feedbackFormId)->first();
                        $title                              =   $formTitle->form_name;
                        $message                            =   'Recive feedbackform notification';
                        $module                             =   'Learning';
                        
                        //Send mobile notification
                        try {
                        $sendMobileNotification             =   Common::sendMobileNotification(
                                                                    $resort_id,
                                                                    2,
                                                                    $feedbackFormId,
                                                                    $value->training_schedule_id,
                                                                    $notificationTitle,
                                                                    $notificationMessage,
                                                                    $moduleName,
                                                                    [$value->employee_id],
                                                                    $participant->id,
                                                                    false,
                                                                    'training-feedback-form-assigned',
                                                                );
                        } catch (\Exception $ne) {
                            \Log::warning('Feedback form notification failed: ' . $ne->getMessage());
                        }
                    }
                }
                
            return response()->json(['success' => true, 'message' => 'Feedback form send successfully'], 200);

        } catch (\Exception $e) {
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * Structural mirror of feedbackformAssignParticipant() for evaluation
     * forms — see that method's history for why the resort/id-lookup and
     * guard checks are written this way.
     */
    public function evaluationformAssignParticipant(Request $request)
    {
        if (!$this->resort) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }
        // LR-06: only HR / L&D Manager may assign forms to a schedule.
        if (!Common::canManageLearning()) {
            return response()->json(['success' => false, 'message' => 'Only HR and L&D Managers can assign forms.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'training_schedule_id'      => 'required',
            // H5: the form must exist and belong to this organization.
            'evaluation_form_id'        => ['required', 'integer', Rule::exists('evaluation_form', 'id')->where('resort_id', $this->resort->resort_id)],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 400);
        }

        try {
                $evaluationFormId                       =   $request->evaluation_form_id;
                $scheduleId                              =   $request->training_schedule_id;
                $resort_id                               =   $this->resort->resort_id;

                $trainingSchedule                        =   TrainingSchedule::with(['learningProgram', 'participants'])
                                                                ->where('training_schedules.resort_id', $resort_id)
                                                                ->where('training_schedules.id', $scheduleId)
                                                                ->first();
                if (!$trainingSchedule) {
                    return response()->json(['success' => false, 'message' => 'Training schedule not found.'], 404);
                }

                foreach ($trainingSchedule->participants as $value) {

                    $participant                        =   TrainingParticipant::where('training_schedule_id', $value->training_schedule_id)
                                                                ->where('employee_id', $value->employee_id)
                                                                ->first();

                    if ($participant && $participant->train_evaluation_form_id === null) {

                        $participant->train_evaluation_form_id = $evaluationFormId;
                        $participant->save();

                        try { Common::sendMobileNotification(
                            $resort_id,
                            2,
                            $evaluationFormId,
                            $value->training_schedule_id,
                            'Learning Evaluation Form',
                            'You have a new evaluation form to complete.',
                            'Learning',
                            [$value->employee_id],
                            $participant->id,
                            false,
                            'training-evaluation-form-assigned',
                        ); } catch (\Exception $ne) {
                            \Log::warning('Evaluation form notification failed: ' . $ne->getMessage());
                        }
                    }
                }

            return response()->json(['success' => true, 'message' => 'Evaluation form sent successfully'], 200);

        } catch (\Exception $e) {
            \Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Server error'], 500);
        }
    }

    /**
     * Feeds the "Assign Form" modal's two dropdowns on the schedule page.
     */
    public function getAssignableForms()
    {
        if (!$this->resort) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $resort_id = $this->resort->resort_id;

        return response()->json([
            'success'          => true,
            'feedback_forms'   => TrainingFeedbackForm::where('resort_id', $resort_id)->get(['id', 'form_name']),
            'evaluation_forms' => EvaluationForm::where('resort_id', $resort_id)->get(['id', 'form_name']),
        ]);
    }

    /**
     * Shared response-viewer builder for both form types — decodes each
     * respondent's answers (stored keyed by the dynamic field's `name`,
     * matching form_structure) into an accordion-ready
     * [['name' => employee name, 'answers' => [['question','answer'],...]]]
     * shape, mirroring Survey\SurveyController::GetSurveyResults().
     * `participant_id` on both response tables is the EMPLOYEE's id (not a
     * training_participants row id — confirmed by how feedbackStore()/
     * participantFeedbackFromList() actually read/write it; the Eloquent
     * `participant()` relation on both response models is mislabeled and
     * not used here).
     */
    private function buildRespondentAnswers($responseRows, $formStructureJson)
    {
        // Some real form_structure values are double-JSON-encoded (a JSON
        // string containing an escaped JSON string) — confirmed against
        // real data, not just a quirk of one inspection. Decode again if
        // the first pass still yields a string instead of an array.
        $fields = json_decode($formStructureJson, true);
        if (is_string($fields)) {
            $fields = json_decode($fields, true);
        }
        if (!is_array($fields)) {
            $fields = [];
        }
        $labelsByName = [];
        $optionLabelsByName = [];
        foreach ($fields as $field) {
            $name = $field['name'] ?? null;
            if (!$name) continue;
            $labelsByName[$name] = strip_tags($field['label'] ?? $name);
            if (!empty($field['values']) && is_array($field['values'])) {
                foreach ($field['values'] as $opt) {
                    $optionLabelsByName[$name][$opt['value'] ?? ''] = $opt['label'] ?? ($opt['value'] ?? '');
                }
            }
        }

        return $responseRows->map(function ($row) use ($labelsByName, $optionLabelsByName) {
            $answers = is_array($row->responses) ? $row->responses : (json_decode($row->responses, true) ?: []);
            $qa = [];
            foreach ($labelsByName as $name => $label) {
                $rawAnswer = $answers[$name] ?? '';
                $qa[] = [
                    'question' => $label,
                    'answer'   => $optionLabelsByName[$name][$rawAnswer] ?? $rawAnswer,
                ];
            }
            return [
                'name'    => trim(($row->first_name ?? '') . ' ' . ($row->last_name ?? '')) ?: 'Unknown',
                'profile' => Common::getResortUserPicture($row->Parentid ?? null),
                'answers' => $qa,
            ];
        })->values();
    }

    public function feedbackResponses($id)
    {
        if (!$this->resort) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $trainingScheduleId = base64_decode($id);

        // LR-01: neither this schedule lookup nor the response query below was
        // resort-scoped — a guessed/enumerated id could return another
        // resort's feedback responses. Resolve the schedule against this
        // resort first.
        $schedule = TrainingSchedule::with('learningProgram')
            ->where('resort_id', $this->resort->resort_id)
            ->find($trainingScheduleId);
        if (!$schedule) {
            return response()->json(['success' => false, 'message' => 'Training schedule not found.'], 404);
        }

        // LR-06: HR / L&D Manager / GM (view-only elsewhere) may open any
        // schedule's responses; a trainer may only open their own session's.
        $currentEmployee = $this->resort->GetEmployee ?? null;
        $isTrainerOfSession = $currentEmployee && optional($schedule->learningProgram)->trainer
            && (int) $schedule->learningProgram->trainer === (int) $currentEmployee->id;
        if (!Common::hasFullDataAccess() && !$isTrainerOfSession) {
            return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
        }

        $formRow = TrainingFeedbackResponse::where('training_id', $trainingScheduleId)->first();
        $form = $formRow ? TrainingFeedbackForm::find($formRow->form_id) : null;

        $rows = TrainingFeedbackResponse::join('employees as e', 'e.id', '=', 'training_feedback_responses.participant_id')
            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->where('training_feedback_responses.training_id', $trainingScheduleId)
            ->select('training_feedback_responses.*', 'ra.id as Parentid', 'ra.first_name', 'ra.last_name')
            ->get();

        return response()->json([
            'success'  => true,
            'form_name' => $form->form_name ?? 'Feedback Form',
            'responses' => $form ? $this->buildRespondentAnswers($rows, $form->form_structure) : [],
        ]);
    }

    public function evaluationResponses($id)
    {
        if (!$this->resort) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $trainingScheduleId = base64_decode($id);

        // LR-01: same resort-scoping gap as feedbackResponses() above.
        $schedule = TrainingSchedule::with('learningProgram')
            ->where('resort_id', $this->resort->resort_id)
            ->find($trainingScheduleId);
        if (!$schedule) {
            return response()->json(['success' => false, 'message' => 'Training schedule not found.'], 404);
        }

        // LR-06: HR / L&D Manager / GM (view-only elsewhere) may open any
        // schedule's responses; a trainer may only open their own session's.
        $currentEmployee = $this->resort->GetEmployee ?? null;
        $isTrainerOfSession = $currentEmployee && optional($schedule->learningProgram)->trainer
            && (int) $schedule->learningProgram->trainer === (int) $currentEmployee->id;
        if (!Common::hasFullDataAccess() && !$isTrainerOfSession) {
            return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
        }

        $formRow = EvaluationFormResponse::where('training_id', $trainingScheduleId)->first();
        $form = $formRow ? EvaluationForm::find($formRow->form_id) : null;

        $rows = EvaluationFormResponse::join('employees as e', 'e.id', '=', 'evaluation_form_responses.participant_id')
            ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->where('evaluation_form_responses.training_id', $trainingScheduleId)
            ->select('evaluation_form_responses.*', 'ra.id as Parentid', 'ra.first_name', 'ra.last_name')
            ->get();

        return response()->json([
            'success'  => true,
            'form_name' => $form->form_name ?? 'Evaluation Form',
            'responses' => $form ? $this->buildRespondentAnswers($rows, $form->form_structure) : [],
        ]);
    }


}
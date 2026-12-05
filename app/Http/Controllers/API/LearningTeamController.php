<?php

namespace App\Http\Controllers\API;

use App\Helpers\Common;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Mobile 5 Dec: a manager's direct reports with their trainings. Any employee may call it;
 * someone with no direct reports simply gets an empty team.
 */
class LearningTeamController extends Controller
{
    /** Trainings returned per team member, most recent first. */
    const TRAININGS_PER_PERSON = 20;

    public function teamOverview()
    {
        try {
            $user = Auth::guard('api')->user();
            $me = $user?->GetEmployee;
            if (!$me) {
                return response()->json(['success' => true, 'status' => true, 'team' => []]);
            }
            $resortId = (int) $user->resort_id;

            $reports = DB::table('employees as e')
                ->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
                ->leftJoin('resort_positions as rp', function ($j) {
                    $j->on('rp.id', '=', 'e.Position_id')->on('rp.resort_id', '=', 'e.resort_id');
                })
                ->where('e.resort_id', $resortId)
                ->where('e.reporting_to', $me->id)
                ->whereIn('e.status', Employee::LOGIN_ALLOWED_STATUSES)
                ->whereNull('e.deleted_at')
                ->orderBy('ra.first_name')
                ->get(['e.id', 'e.Emp_id', 'e.Admin_Parent_id', 'ra.first_name', 'ra.last_name', 'ra.gender', 'rp.position_title']);

            if ($reports->isEmpty()) {
                return response()->json(['success' => true, 'status' => true, 'team' => []]);
            }
            $empIds = $reports->pluck('id')->map(fn ($id) => (int) $id)->all();

            $rows = DB::table('training_participants as tp')
                ->join('training_schedules as ts', 'ts.id', '=', 'tp.training_schedule_id')
                ->leftJoin('learning_programs as lp', function ($j) {
                    $j->on('lp.id', '=', 'ts.training_id')->on('lp.resort_id', '=', 'ts.resort_id');
                })
                ->where('ts.resort_id', $resortId)
                ->whereIn('tp.employee_id', $empIds)
                ->orderByDesc('ts.start_date')->orderByDesc('ts.id')
                ->get(['tp.employee_id', 'tp.train_feedback_form_id', 'ts.id as schedule_id', 'ts.start_date', 'ts.end_date', 'lp.name', 'lp.hours', 'lp.days'])
                ->unique(fn ($r) => $r->schedule_id . ':' . $r->employee_id)
                ->groupBy('employee_id')
                ->map(fn ($g) => $g->take(self::TRAININGS_PER_PERSON));

            $kept = $rows->flatten(1);
            $scheduleIds = $kept->pluck('schedule_id')->unique()->values()->all();

            // Responses key off participant_id = employees.id and training_id = schedule id
            // (same lookup as LearningController::trainingDetails/feedbackStore).
            $sent = $scheduleIds
                ? DB::table('training_feedback_responses')->whereIn('training_id', $scheduleIds)->whereIn('participant_id', $empIds)
                    ->get(['training_id', 'participant_id'])->mapWithKeys(fn ($r) => [$r->training_id . ':' . $r->participant_id => true])
                : collect();

            // One attendance call per training (not per person); due date per training.
            $attendance = [];
            $dueDates = [];
            foreach ($kept->groupBy('schedule_id') as $scheduleId => $group) {
                $attendance[$scheduleId] = Common::trainingAttendanceCounts($resortId, (int) $scheduleId, $group->pluck('employee_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
                $dueDates[$scheduleId] = Common::trainingFeedbackDueDate($resortId, $group->first()->end_date);
            }

            $pictures = Common::getResortUserPicturesBatch($reports->pluck('Admin_Parent_id')->all());

            $team = $reports->map(function ($e) use ($rows, $sent, $attendance, $dueDates, $pictures) {
                $g = strtolower(trim((string) $e->gender));
                return [
                    'emp_id'          => (int) $e->id,
                    'Emp_ID'          => $e->Emp_id,
                    'name'            => trim(($e->first_name ?? '') . ' ' . ($e->last_name ?? '')),
                    'position'        => $e->position_title,
                    'gender'          => in_array($g, ['male', 'female'], true) ? $g : null,
                    'profile_picture' => $pictures[$e->Admin_Parent_id] ?? Common::getResortUserPicture($e->Admin_Parent_id),
                    'trainings'       => ($rows[$e->id] ?? collect())->map(function ($t) use ($e, $sent, $attendance, $dueDates) {
                        $att = $attendance[$t->schedule_id][$t->employee_id] ?? [];
                        $assigned = !empty($t->train_feedback_form_id);
                        return [
                            'training_schedule_id' => (int) $t->schedule_id,
                            'title'                => $t->name,
                            'start_date'           => $t->start_date,
                            'end_date'             => $t->end_date,
                            'sessions_total'       => $att['sessions_total'] ?? null,
                            'sessions_attended'    => $att['sessions_attended'] ?? null,
                            'hours_per_session'    => ($t->hours > 0 && $t->days > 0) ? round($t->hours / $t->days, 2) : null,
                            'feedback_status'      => !$assigned ? 'none' : (isset($sent[$t->schedule_id . ':' . $e->id]) ? 'sent' : 'pending'),
                            'feedback_due_date'    => $assigned ? $dueDates[$t->schedule_id] : null,
                        ];
                    })->values(),
                ];
            })->values();

            return response()->json(['success' => true, 'status' => true, 'team' => $team]);
        } catch (\Throwable $e) {
            \Log::error('learning/team-overview: ' . $e->getMessage(), ['file' => $e->getFile(), 'line' => $e->getLine()]);
            return response()->json(['success' => false, 'status' => false, 'message' => 'An unexpected error occurred. Please try again.'], 500);
        }
    }
}

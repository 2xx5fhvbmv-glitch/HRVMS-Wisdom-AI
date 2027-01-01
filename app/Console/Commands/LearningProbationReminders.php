<?php

namespace App\Console\Commands;

use App\Helpers\Common;
use App\Models\Employee;
use App\Models\MandatoryLearningProgram;
use App\Models\ProbationaryLearningProgram;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class LearningProbationReminders extends Command
{
    protected $signature = 'learning:probation-reminders';

    protected $description = 'Remind probationary employees (and their manager once overdue) about incomplete compulsory training. Was only fired while the employee happened to open the Learning dashboard; deduped via probationary_program_notifications so both paths stay safe together.';

    public function handle()
    {
        $programsByResort = ProbationaryLearningProgram::with('program')->get()->groupBy('resort_id');

        foreach ($programsByResort as $resortId => $required) {
            Employee::where('resort_id', $resortId)
                ->where('status', 'Active')
                ->where(function ($q) {
                    $q->where('employment_type', 'Probationary')
                      ->orWhereIn('probation_status', ['Active', 'Extended']);
                })
                // Currently on probation (same window as the Probation screen): probation_status
                // defaults to Active for everyone, so also require the probation end not yet passed.
                ->where(function ($q) use ($resortId) {
                    $months = (int) \App\Services\Policy\PolicyResolver::get('people.probation_months', null, null, $resortId);
                    $today = Carbon::today()->toDateString();
                    $q->whereDate('probation_end_date', '>=', $today)
                      ->orWhere(fn ($qq) => $qq->whereNull('probation_end_date')->whereNotNull('joining_date')
                          ->whereRaw("DATE_ADD(joining_date, INTERVAL {$months} MONTH) >= ?", [$today]));
                })
                ->chunk(100, function ($employees) use ($resortId, $required) {
                    foreach ($employees as $emp) {
                        $this->remind($emp, $resortId, $required);
                    }
                });
        }

        $this->remindMandatory();
    }

    /**
     * L&D rule 7: mandatory programs. Due = complete_within_days after the joining date (or after the
     * rule's creation for staff who joined earlier); a reminder goes notify_before_days before the
     * due date, an overdue notice (copied to the manager) once it has passed. Once per employee,
     * program and kind, through the same tracker as the probation reminders.
     */
    private function remindMandatory(): void
    {
        $today = Carbon::today();
        MandatoryLearningProgram::with('program')->get()->groupBy('resort_id')->each(function ($rules, $resortId) use ($today) {
            foreach ($rules as $rule) {
                $employees = Employee::where('resort_id', $resortId)->where('status', 'Active')
                    ->when($rule->department_id, fn ($q) => $q->where('Dept_id', $rule->department_id))
                    ->when($rule->position_id, fn ($q) => $q->where('Position_id', $rule->position_id))
                    ->get(['id', 'joining_date', 'reporting_to']);
                if ($employees->isEmpty()) continue;

                $done = Common::learningProgramCompletions((int) $resortId, $employees->pluck('id')->all(), [(int) $rule->program_id]);
                $name = optional($rule->program)->name ?? '—';

                foreach ($employees as $emp) {
                    if (!empty($done[$emp->id])) continue;
                    $dueOn = Common::mandatoryTrainingStart($emp->joining_date, $rule->getRawOriginal('created_at'))->addDays((int) ($rule->complete_within_days ?: 30));
                    if ($today->gt($dueOn)) {
                        $kind = 'mand_overdue';
                    } elseif ($today->gte((clone $dueOn)->subDays((int) $rule->notify_before_days))) {
                        $kind = 'mand_reminder';
                    } else {
                        continue;
                    }

                    try {
                        DB::table('probationary_program_notifications')->insert([
                            'employee_id' => $emp->id, 'program_id' => $rule->program_id, 'kind' => $kind,
                            'sent_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                        ]);
                    } catch (\Illuminate\Database\QueryException $e) {
                        continue; // already notified
                    }

                    $recipients = [(int) $emp->id];
                    if ($kind === 'mand_overdue' && $emp->reporting_to) $recipients[] = (int) $emp->reporting_to;
                    try {
                        Common::notifyEmployees(
                            $resortId,
                            $recipients,
                            $kind === 'mand_overdue' ? 'Mandatory Training Overdue' : 'Mandatory Training Reminder',
                            $kind === 'mand_overdue'
                                ? 'The mandatory training "' . $name . '" is overdue (due ' . Common::formatDate($dueOn) . '). Please complete it as soon as possible.'
                                : 'Reminder: please complete the mandatory training "' . $name . '" by ' . Common::formatDate($dueOn) . '.',
                            'Learning',
                            $rule->program_id,
                            'learning-mandatory-reminder'
                        );
                    } catch (\Exception $e) {
                        \Log::warning('Mandatory training reminder failed for emp ' . $emp->id . ': ' . $e->getMessage());
                    }
                }
            }
        });
    }

    private function remind($emp, $resortId, $required)
    {
        // L&D rule 6: completed = threshold % of the training days attended (Present or Late).
        $completed = Common::learningProgramCompletions((int) $resortId, [$emp->id], $required->pluck('program_id')->all())[$emp->id] ?? [];

        $joined = $emp->joining_date ? Carbon::parse($emp->joining_date) : null;

        foreach ($required as $r) {
            if (in_array($r->program_id, $completed)) continue;

            $dueOn = ($joined && $r->completion_days) ? (clone $joined)->addDays((int) $r->completion_days) : null;
            $kind = ($dueOn && $dueOn->isPast()) ? 'overdue' : 'pending';

            // Same tracker + unique key as Learning\DashboardController::sendProbationaryReminders.
            try {
                DB::table('probationary_program_notifications')->insert([
                    'employee_id' => $emp->id,
                    'program_id'  => $r->program_id,
                    'kind'        => $kind,
                    'sent_at'     => now(),
                    'created_at'  => now(),
                    'updated_at'  => now(),
                ]);
            } catch (\Illuminate\Database\QueryException $e) {
                continue; // already notified
            }

            $name = optional($r->program)->name ?? '—';
            $recipients = [(int) $emp->id];
            if ($kind === 'overdue' && $emp->reporting_to) $recipients[] = (int) $emp->reporting_to;

            try {
                Common::notifyEmployees(
                    $resortId,
                    $recipients,
                    $kind === 'overdue' ? 'Compulsory Training Overdue' : 'Compulsory Training Reminder',
                    $kind === 'overdue'
                        ? 'Your compulsory probation training "' . $name . '" is overdue. Please complete it as soon as possible.'
                        : 'Reminder: please complete your probation training "' . $name . '"' . ($dueOn ? ' by ' . Common::formatDate($dueOn) : '') . '.',
                    'Learning',
                    $r->program_id,
                    'learning-probationary-reminder'
                );
            } catch (\Exception $e) {
                \Log::warning('Probation reminder failed for emp ' . $emp->id . ': ' . $e->getMessage());
            }
        }
    }
}

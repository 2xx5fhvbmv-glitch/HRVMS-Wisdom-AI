<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Learning & Development QA fixes (consolidated issues, Module 21):
 *  - H2/rule 5: attendance corrections after a training keep who corrected it and why.
 *  - H4/rule 7: mandatory rules get "complete within N days" (notify_before_days stays the
 *    "remind N days before" setting). Existing rows copy their old value, which the calendar used as the deadline.
 *  - M3/rule 4: a schedule remembers the learning request it was made from; requests can be "Scheduled".
 *  - L4/M4/M5: unique keys on attendance, participants, feedback/evaluation answers and mandatory rules
 *    (exact duplicates removed first, the oldest row kept).
 */
return new class extends Migration
{
    private function dedupe(string $table, array $cols): void
    {
        $on = implode(' AND ', array_map(fn ($c) => "a.`$c` <=> b.`$c`", $cols));
        DB::statement("DELETE a FROM `$table` a JOIN `$table` b ON $on AND a.id > b.id");
    }

    private function hasIndex(string $table, string $name): bool
    {
        return !empty(DB::select("SHOW INDEX FROM `$table` WHERE Key_name = ?", [$name]));
    }

    private function addUnique(string $table, array $cols, string $name): void
    {
        if (!Schema::hasTable($table) || $this->hasIndex($table, $name)) {
            return;
        }
        $this->dedupe($table, $cols);
        Schema::table($table, fn (Blueprint $t) => $t->unique($cols, $name));
    }

    public function up(): void
    {
        if (Schema::hasTable('training_attendance')) {
            Schema::table('training_attendance', function (Blueprint $t) {
                if (!Schema::hasColumn('training_attendance', 'corrected_by')) {
                    $t->unsignedBigInteger('corrected_by')->nullable()->after('created_by');
                }
                if (!Schema::hasColumn('training_attendance', 'correction_reason')) {
                    $t->string('correction_reason', 500)->nullable()->after('corrected_by');
                }
            });
        }

        if (Schema::hasTable('mandatory_learning_programs') && !Schema::hasColumn('mandatory_learning_programs', 'complete_within_days')) {
            Schema::table('mandatory_learning_programs', function (Blueprint $t) {
                $t->unsignedInteger('complete_within_days')->nullable()->after('position_id');
            });
            DB::table('mandatory_learning_programs')->update(['complete_within_days' => DB::raw('notify_before_days')]);
        }

        if (Schema::hasTable('training_schedules') && !Schema::hasColumn('training_schedules', 'learning_request_id')) {
            Schema::table('training_schedules', function (Blueprint $t) {
                $t->unsignedInteger('learning_request_id')->nullable()->after('training_id')->index();
            });
        }

        if (Schema::hasTable('learning_requests')) {
            DB::statement("ALTER TABLE learning_requests MODIFY status ENUM('Pending','Approved','Denied','On Hold','Scheduled') NOT NULL DEFAULT 'Pending'");
        }

        $this->addUnique('training_attendance', ['training_schedule_id', 'employee_id', 'attendance_date'], 'training_attendance_sched_emp_date_unique');
        $this->addUnique('training_participants', ['training_schedule_id', 'employee_id'], 'training_participants_sched_emp_unique');
        $this->addUnique('training_feedback_responses', ['form_id', 'training_id', 'participant_id'], 'training_feedback_resp_unique');
        $this->addUnique('evaluation_form_responses', ['form_id', 'training_id', 'participant_id'], 'evaluation_form_resp_unique');
        $this->addUnique('mandatory_learning_programs', ['resort_id', 'program_id', 'department_id', 'position_id'], 'mandatory_learning_rule_unique');
        $this->addUnique('probationary_learning_programs', ['resort_id', 'program_id'], 'probationary_learning_rule_unique');
    }

    public function down(): void
    {
        foreach ([
            'training_attendance' => 'training_attendance_sched_emp_date_unique',
            'training_participants' => 'training_participants_sched_emp_unique',
            'training_feedback_responses' => 'training_feedback_resp_unique',
            'evaluation_form_responses' => 'evaluation_form_resp_unique',
            'mandatory_learning_programs' => 'mandatory_learning_rule_unique',
            'probationary_learning_programs' => 'probationary_learning_rule_unique',
        ] as $table => $index) {
            if (Schema::hasTable($table) && $this->hasIndex($table, $index)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropUnique($index));
            }
        }
        if (Schema::hasColumn('training_schedules', 'learning_request_id')) {
            Schema::table('training_schedules', fn (Blueprint $t) => $t->dropColumn('learning_request_id'));
        }
        if (Schema::hasColumn('mandatory_learning_programs', 'complete_within_days')) {
            Schema::table('mandatory_learning_programs', fn (Blueprint $t) => $t->dropColumn('complete_within_days'));
        }
        if (Schema::hasColumn('training_attendance', 'corrected_by')) {
            Schema::table('training_attendance', fn (Blueprint $t) => $t->dropColumn(['corrected_by', 'correction_reason']));
        }
    }
};

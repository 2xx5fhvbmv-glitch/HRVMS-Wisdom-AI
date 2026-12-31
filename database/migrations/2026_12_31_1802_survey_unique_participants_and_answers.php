<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Survey L4: one participant row per person per survey and one answer per participant per question,
 * so two simultaneous submits cannot double-count. Exact duplicates (none locally) are removed first,
 * keeping the newest answer / the oldest participant row.
 */
return new class extends Migration
{
    private function hasIndex(string $table, string $name): bool
    {
        return !empty(DB::select("SHOW INDEX FROM `$table` WHERE Key_name = ?", [$name]));
    }

    public function up(): void
    {
        if (Schema::hasTable('survey_employees') && !$this->hasIndex('survey_employees', 'survey_employees_survey_emp_unique')) {
            DB::statement('DELETE a FROM survey_employees a JOIN survey_employees b ON a.Parent_survey_id = b.Parent_survey_id AND a.Emp_id = b.Emp_id AND a.id > b.id');
            Schema::table('survey_employees', fn (Blueprint $t) => $t->unique(['Parent_survey_id', 'Emp_id'], 'survey_employees_survey_emp_unique'));
        }
        if (Schema::hasTable('survey_results') && !$this->hasIndex('survey_results', 'survey_results_participant_question_unique')) {
            DB::statement('DELETE a FROM survey_results a JOIN survey_results b ON a.Survey_emp_ta_id = b.Survey_emp_ta_id AND a.Question_id = b.Question_id AND a.id < b.id');
            Schema::table('survey_results', fn (Blueprint $t) => $t->unique(['Survey_emp_ta_id', 'Question_id'], 'survey_results_participant_question_unique'));
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('survey_results') && $this->hasIndex('survey_results', 'survey_results_participant_question_unique')) {
            Schema::table('survey_results', fn (Blueprint $t) => $t->dropUnique('survey_results_participant_question_unique'));
        }
        if (Schema::hasTable('survey_employees') && $this->hasIndex('survey_employees', 'survey_employees_survey_emp_unique')) {
            Schema::table('survey_employees', fn (Blueprint $t) => $t->dropUnique('survey_employees_survey_emp_unique'));
        }
    }
};

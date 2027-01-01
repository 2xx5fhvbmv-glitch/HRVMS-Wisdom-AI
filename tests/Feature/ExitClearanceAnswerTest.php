<?php

namespace Tests\Feature;

use App\Models\ExitClearanceFormAssignment;
use App\Models\ResortAdmin;
use App\Http\Controllers\Resorts\People\ExitClearance\ExitClearanceController;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** People audit L5: a department clearance form is answered by its assignee (or their leave cover), not by any colleague. */
class ExitClearanceAnswerTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    public function test_only_the_assignee_answers_unless_they_have_left()
    {
        $this->buildDemoOrganisation();
        $head = $this->emp('hod.kitchen');
        $colleague = $this->emp('employee');
        DB::table('employees')->where('id', $colleague->id)->update(['Dept_id' => $head->Dept_id]);
        $id = DB::table('exit_clearance_form_assignments')->insertGetId(['resort_id' => $this->resortId, 'emp_resignation_id' => 0, 'form_id' => 0, 'department_id' => $head->Dept_id,
            'assigned_to_type' => 'department', 'assigned_to_id' => $head->id, 'assigned_by' => $head->id, 'assigned_date' => now(), 'deadline_date' => now(), 'status' => 'Pending']);
        $may = function (string $login) use ($id) {
            $this->as($login);
            $c = app(ExitClearanceController::class);
            $scope = (new \ReflectionMethod($c, 'answerableBy'))->invoke($c, $this->emp($login)->fresh());
            return ExitClearanceFormAssignment::whereKey($id)->where($scope)->exists();
        };
        $this->assertTrue($may('hod.kitchen'));
        $this->assertFalse($may('employee'));
        DB::table('employees')->where('id', $head->id)->update(['status' => 'Inactive']);
        $this->assertTrue($may('employee'), 'nobody left to answer it: the department may');
        DB::table('employees')->where('id', $colleague->id)->update(['Dept_id' => 0]);
        $this->assertFalse($may('employee'));
    }
}

<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\ResortAdmin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Mobile requests of 5 Dec 2026: learning attendance counts, feedback due date, setting. */
class MobileDec5LearningTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
    }

    private function app_as(string $login): ResortAdmin
    {
        $this->app['auth']->forgetGuards();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        $admin = ResortAdmin::where('email', "{$login}@demo.thewisdom.ai")->firstOrFail();
        Passport::actingAs($admin, [], 'api');
        return $admin;
    }

    /** A 3-day training (start..start+2) for the given employees. */
    private function training(string $start, ?int $formId, array $empIds): int
    {
        $program = DB::table('learning_programs')->insertGetId(['resort_id' => $this->resortId, 'name' => 'DEC5 Fire Safety', 'description' => '', 'learning_category_id' => 0,
            'target_audience' => '', 'frequency' => 'Once', 'delivery_mode' => 'Classroom', 'hours' => 6, 'days' => 3, 'created_at' => now(), 'updated_at' => now()]);
        $schedule = DB::table('training_schedules')->insertGetId(['resort_id' => $this->resortId, 'training_id' => $program, 'start_date' => $start,
            'end_date' => date('Y-m-d', strtotime($start . ' +2 day')), 'start_time' => '09:00', 'end_time' => '11:00', 'created_by' => 1,
            'status' => 'Scheduled', 'created_at' => now(), 'updated_at' => now()]);
        foreach ($empIds as $id) {
            DB::table('training_participants')->insert(['training_schedule_id' => $schedule, 'employee_id' => $id, 'train_feedback_form_id' => $formId,
                'status' => 'Pending', 'created_at' => now(), 'updated_at' => now()]);
        }
        return $schedule;
    }

    private function mark(int $schedule, int $empId, string $date, string $status): void
    {
        DB::table('training_attendance')->insert(['training_schedule_id' => $schedule, 'employee_id' => $empId, 'attendance_date' => $date,
            'status' => $status, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_absent_and_pending_do_not_count_late_does()
    {
        [$me, $peer, $none] = [$this->emp('employee'), $this->emp('supervisor'), $this->emp('hod.kitchen')];
        $s = $this->training('2026-11-02', null, [$me->id, $peer->id, $none->id]);
        $this->mark($s, $me->id, '2026-11-02', 'Present');
        $this->mark($s, $me->id, '2026-11-03', 'Late');
        $this->mark($s, $me->id, '2026-11-04', 'Absent');
        $this->mark($s, $peer->id, '2026-11-02', 'Pending');

        $c = Common::trainingAttendanceCounts($this->resortId, $s, [$me->id, $peer->id, $none->id]);
        $this->assertSame(2, $c[$me->id]['sessions_attended']);
        $this->assertSame(3, $c[$me->id]['sessions_total']);
        $this->assertTrue($c[$me->id]['attendance_marked']);
        $this->assertSame([true, true, false], array_column($c[$me->id]['sessions'], 'present'));
        $this->assertSame(0, $c[$peer->id]['sessions_attended']);
        $this->assertFalse($c[$peer->id]['attendance_marked'], 'a Pending row is not a mark');
        $this->assertSame([null, null, null], array_column($c[$peer->id]['sessions'], 'present'));
        $this->assertFalse($c[$none->id]['attendance_marked']);

        $foreign = DB::table('resorts')->where('id', '!=', $this->resortId)->value('id');
        $this->assertSame([], Common::trainingAttendanceCounts($foreign, $s, [$me->id]), 'another resort gets nothing');
    }

    public function test_training_details_has_counts_is_me_my_attendance_gender_and_due_date()
    {
        [$me, $peer, $outsider] = [$this->emp('employee'), $this->emp('supervisor'), $this->emp('hod.kitchen')];
        DB::table('resort_admins')->where('id', $me->Admin_Parent_id)->update(['gender' => 'FEMALE']);
        DB::table('resort_admins')->where('id', $peer->Admin_Parent_id)->update(['gender' => 'other']);
        $form = DB::table('training_feedback_form')->insertGetId(['resort_id' => $this->resortId, 'form_name' => 'DEC5', 'form_structure' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        $s = $this->training('2026-11-02', $form, [$me->id, $peer->id]);
        $this->mark($s, $me->id, '2026-11-02', 'Late');
        $this->mark($s, $peer->id, '2026-11-02', 'Absent');
        $this->mark($s, $peer->id, '2026-11-03', 'Pending');

        $this->app_as('employee');
        $d = $this->getJson('api/learning/training-details/' . base64_encode($s))->assertOk()->assertJson(['success' => true, 'status' => true])->json('training_data');
        $people = collect($d['participants'])->keyBy('id');
        $this->assertSame('1/3', $people[$me->id]['attendance']);
        $this->assertSame(1, $people[$me->id]['sessions_attended']);
        $this->assertTrue($people[$me->id]['is_me']);
        $this->assertSame('female', $people[$me->id]['gender']);
        $this->assertSame('0/3', $people[$peer->id]['attendance'], 'Absent/Pending used to count');
        $this->assertFalse($people[$peer->id]['is_me']);
        $this->assertNull($people[$peer->id]['gender']);
        $this->assertTrue($people[$peer->id]['attendance_marked']);
        $this->assertSame(['date' => '2026-11-03', 'present' => null], $people[$peer->id]['sessions'][1]);
        $this->assertSame(['sessions_attended' => 1, 'sessions_total' => 3, 'attendance_marked' => true], $d['my_attendance']);
        $this->assertSame('2026-11-11', $d['feedback_form']['feedback_due_date'], 'end 04 Nov + default 7 days');
        $this->assertEquals(2, $d['hours_per_session']);
        $this->assertArrayHasKey('trainer_gender', $d);

        DB::table('attendance_parameters')->updateOrInsert(['resort_id' => $this->resortId], ['feedback_expiry_days' => 3, 'updated_at' => now()]);
        $this->app_as('employee');
        $d = $this->getJson('api/learning/training-details/' . base64_encode($s))->json('training_data');
        $this->assertSame('2026-11-07', $d['feedback_form']['feedback_due_date'], 'uses the resort setting');

        $this->app_as('hod.kitchen');
        $d = $this->getJson('api/learning/training-details/' . base64_encode($s))->assertOk()->json('training_data');
        $this->assertNull($d['my_attendance'], 'not a participant');
        $this->assertNull($d['feedback_form']['feedback_due_date'], 'no form assigned');
        $this->assertFalse(collect($d['participants'])->contains('is_me', true));
    }

    public function test_dashboard_rows_carry_schedule_id_due_date_and_hours_per_session()
    {
        $me = $this->emp('employee');
        DB::table('training_feedback_form')->insert(['resort_id' => $this->resortId, 'form_name' => 'DEC5', 'form_structure' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        $s = $this->training(now()->subDays(10)->toDateString(), null, [$me->id]);

        $this->app_as('employee');
        $d = $this->getJson('api/learning/employee-learning-dashboard')->assertOk()->json('emp_dashboard_data');
        $done = collect($d['completed_trainings'])->firstWhere('id', $s);
        $this->assertSame($s, $done['training_schedule_id']);
        $this->assertEquals(2, $done['hours_per_session']);
        $pending = collect($d['pending_feedback_forms'])->firstWhere('training_schedule_id', $s);
        $this->assertSame(now()->subDays(8)->addDays(7)->toDateString(), $pending['feedback_due_date']);
        $this->assertEquals(2, collect($d['assign_trainig_programs'])->firstWhere('training_schedule_id', $s)['hours_per_session']);
    }

    public function test_feedback_expiry_setting_validates_and_is_hr_only()
    {
        $url = route('learning.attendance-parameters.save');

        $this->as('hr')->postJson($url, ['threshold_percentage' => 50, 'feedback_expiry_days' => 0])->assertStatus(422);
        $this->as('hr')->postJson($url, ['threshold_percentage' => 50, 'feedback_expiry_days' => 366])->assertStatus(422);
        $this->as('hr')->postJson($url, ['threshold_percentage' => 50, 'feedback_expiry_days' => 14])->assertOk()->assertJson(['success' => true]);
        $this->assertSame(14, (int) DB::table('attendance_parameters')->where('resort_id', $this->resortId)->value('feedback_expiry_days'));
        $this->assertSame('2026-11-18', Common::trainingFeedbackDueDate($this->resortId, '2026-11-04'));

        $this->as('employee')->postJson($url, ['threshold_percentage' => 50, 'feedback_expiry_days' => 30])->assertStatus(403);
        $this->assertSame(14, (int) DB::table('attendance_parameters')->where('resort_id', $this->resortId)->value('feedback_expiry_days'));

        $this->as('hr')->postJson($url, ['threshold_percentage' => 50, 'feedback_expiry_days' => ''])->assertOk();
        $this->assertSame('2026-11-11', Common::trainingFeedbackDueDate($this->resortId, '2026-11-04'), 'blank = default 7');
        $this->assertNull(Common::trainingFeedbackDueDate($this->resortId, null));
    }

    /** Pre-existing leaks: ungrouped orWhere()s in the web attendance history date filter and list search. */
    public function test_web_attendance_history_and_list_stay_in_resort()
    {
        [$me, $peer] = [$this->emp('employee'), $this->emp('supervisor')];
        $s = $this->training('2026-11-02', null, [$me->id, $peer->id]);
        $this->mark($s, $me->id, '2026-11-02', 'Present');
        $this->mark($s, $peer->id, '2026-11-02', 'Present');

        $foreign = DB::table('resorts')->where('id', '!=', $this->resortId)->value('id');
        $fProgram = DB::table('learning_programs')->insertGetId(['resort_id' => $foreign, 'name' => 'DEC5 FOREIGN PROGRAM', 'description' => '', 'learning_category_id' => 0,
            'target_audience' => '', 'frequency' => 'Once', 'delivery_mode' => 'Classroom', 'hours' => 1, 'days' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $fSchedule = DB::table('training_schedules')->insertGetId(['resort_id' => $foreign, 'training_id' => $fProgram, 'start_date' => '2026-11-02',
            'end_date' => '2026-11-02', 'start_time' => '09:00', 'end_time' => '11:00', 'created_by' => 1, 'status' => 'Scheduled', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('training_participants')->insert(['training_schedule_id' => $fSchedule, 'employee_id' => $peer->id, 'status' => 'Pending', 'created_at' => now(), 'updated_at' => now()]);
        $this->mark($fSchedule, $peer->id, '2026-11-02', 'Present');

        $rows = $this->as('hr')->getJson(route('attendance.history.data', ['employee_id' => base64_encode($me->id), 'date' => '2026-11-02']))
            ->assertOk()->json('data');
        $this->assertCount(1, $rows, 'only my row on that date');
        $this->assertSame($me->id, (int) $rows[0]['employee_id']);
        $this->assertSame($s, (int) $rows[0]['training_schedule_id']);

        $list = $this->as('hr')->getJson(route('learning.schedule.attendance.list', ['searchTerm' => 'Scheduled']))->assertOk()->json('data');
        $this->assertNotContains('DEC5 FOREIGN PROGRAM', array_column($list, 'training_name'), 'search must not reach another resort');
        $this->assertContains('DEC5 Fire Safety', array_column($list, 'training_name'));
    }

    /** Web bulk mark had no date: always start_date, so a multi-day training never passed 1 session. */
    public function test_web_bulk_mark_only_on_a_training_day()
    {
        $me = $this->emp('employee');
        $running = $this->training(now()->subDay()->toDateString(), null, [$me->id]);   // yesterday..tomorrow
        $past = $this->training('2026-01-05', null, [$me->id]);

        $mark = fn ($s) => $this->as('hr')->postJson(route('attendance.mark'), ['training_schedule_id' => $s, 'employees' => [['employee_id' => $me->id, 'status' => 'Present']]]);
        $mark($running)->assertOk()->assertJson(['success' => true]);
        $mark($past)->assertStatus(422);   // rule 5: quick mark works only on a day of the training
        $date = fn ($s) => DB::table('training_attendance')->where('training_schedule_id', $s)->where('employee_id', $me->id)->pluck('attendance_date')->all();
        $this->assertSame([now()->toDateString()], $date($running));
        $this->assertSame([], $date($past));
        $this->as('hr')->postJson(route('attendance.save'), ['training_schedule_id' => $past, 'employee_id' => $me->id, 'attendance_date' => '05/01/2026', 'status' => 'Present', 'notes' => 'Paper register'])->assertOk();

        // Someone who is not a participant of the training cannot be marked.
        $outsider = $this->emp('hod.kitchen');
        $this->as('hr')->postJson(route('attendance.mark'), ['training_schedule_id' => $past, 'employees' => [['employee_id' => $outsider->id, 'status' => 'Present']]])
            ->assertStatus(422);
        $this->assertSame(0, DB::table('training_attendance')->where('training_schedule_id', $past)->where('employee_id', $outsider->id)->count());

        // Single save (history modal): d/m/Y from the date picker, must be a training day.
        $url = route('attendance.save');
        $this->as('hr')->postJson($url, ['training_schedule_id' => $past, 'employee_id' => $me->id, 'attendance_date' => '07/01/2026', 'status' => 'Late', 'notes' => 'Paper register'])->assertOk();
        $this->assertSame('Late', DB::table('training_attendance')->where('training_schedule_id', $past)->where('attendance_date', '2026-01-07')->value('status'), '07/01 = 7 Jan, not 1 Jul');
        $this->as('hr')->postJson($url, ['training_schedule_id' => $past, 'employee_id' => $me->id, 'attendance_date' => '2026-01-08', 'status' => 'Present'])->assertStatus(422);
        $this->assertSame(2, Common::trainingAttendanceCounts($this->resortId, $past, [$me->id])[$me->id]['sessions_attended']);
    }
}

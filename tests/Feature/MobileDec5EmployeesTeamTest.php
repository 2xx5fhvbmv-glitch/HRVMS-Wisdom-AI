<?php

namespace Tests\Feature;

use App\Models\ResortAdmin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Mobile requests of 5 Dec 2026: employee list fields + learning team overview. */
class MobileDec5EmployeesTeamTest extends TestCase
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

    private function listed(string $login): \Illuminate\Support\Collection
    {
        $this->app_as($login);
        $res = $this->getJson('api/resort/employees/' . $this->resortId)->assertOk()->assertJson(['success' => true, 'status' => true]);
        return collect($res->json('employee_data'))->pluck('employee')->keyBy('emp_id');
    }

    public function test_employee_list_has_gender_nationality_is_local_and_division()
    {
        [$me, $gm, $sup] = [$this->emp('employee'), $this->emp('gm'), $this->emp('supervisor')];
        $division = DB::table('resort_divisions')->insertGetId(['resort_id' => $this->resortId, 'name' => 'DEC5 Rooms Division', 'code' => 'D5R', 'short_name' => 'D5R', 'created_at' => now(), 'updated_at' => now()]);
        $foreignResort = DB::table('resorts')->where('id', '!=', $this->resortId)->value('id');
        $foreignDivision = DB::table('resort_divisions')->insertGetId(['resort_id' => $foreignResort, 'name' => 'DEC5 FOREIGN', 'code' => 'D5F', 'short_name' => 'D5F', 'created_at' => now(), 'updated_at' => now()]);

        DB::table('employees')->where('id', $me->id)->update(['nationality' => 'MALDIVIAN', 'division_id' => $division]);
        DB::table('employees')->where('id', $gm->id)->update(['nationality' => 'Indian', 'division_id' => $division]);
        DB::table('employees')->where('id', $sup->id)->update(['nationality' => '', 'division_id' => $foreignDivision]);
        DB::table('resort_admins')->where('id', $me->Admin_Parent_id)->update(['gender' => 'MALE']);
        DB::table('resort_admins')->where('id', $sup->Admin_Parent_id)->update(['gender' => 'Other']);

        // Full-access viewer (HR): everything filled in.
        $all = $this->listed('hr');
        $this->assertSame('male', $all[$me->id]['gender']);
        $this->assertSame('MALDIVIAN', $all[$me->id]['nationality']);
        $this->assertTrue($all[$me->id]['is_local']);
        $this->assertSame('DEC5 Rooms Division', $all[$me->id]['division']);
        $this->assertSame('Indian', $all[$gm->id]['nationality']);
        $this->assertFalse($all[$gm->id]['is_local']);
        $this->assertNull($all[$sup->id]['gender']);
        $this->assertNull($all[$sup->id]['nationality']);
        $this->assertNull($all[$sup->id]['is_local']);
        $this->assertNull($all[$sup->id]['division'], 'a division of another resort must not show');
        $this->assertIsString($all[$me->id]['department']);

        // A line employee can't see the GM in detail: gender + nationality hidden, division (org fact) kept.
        $mine = $this->listed('employee');
        $this->assertTrue($mine[$me->id]['is_local']);
        $this->assertNull($mine[$gm->id]['gender']);
        $this->assertNull($mine[$gm->id]['nationality']);
        $this->assertNull($mine[$gm->id]['is_local']);
        $this->assertSame('DEC5 Rooms Division', $mine[$gm->id]['division']);
    }

    private function training(int $resortId, string $name, string $start, ?int $formId, array $empIds): int
    {
        $program = DB::table('learning_programs')->insertGetId(['resort_id' => $resortId, 'name' => $name, 'description' => '', 'learning_category_id' => 0,
            'target_audience' => '', 'frequency' => 'Once', 'delivery_mode' => 'Classroom', 'hours' => 6, 'days' => 2, 'created_at' => now(), 'updated_at' => now()]);
        $schedule = DB::table('training_schedules')->insertGetId(['resort_id' => $resortId, 'training_id' => $program, 'start_date' => $start,
            'end_date' => date('Y-m-d', strtotime($start . ' +1 day')), 'start_time' => '09:00', 'end_time' => '12:00', 'created_by' => 1,
            'status' => 'Scheduled', 'created_at' => now(), 'updated_at' => now()]);
        foreach ($empIds as $id) {
            DB::table('training_participants')->insert(['training_schedule_id' => $schedule, 'employee_id' => $id, 'train_feedback_form_id' => $formId,
                'status' => 'Pending', 'created_at' => now(), 'updated_at' => now()]);
        }
        return $schedule;
    }

    public function test_team_overview_lists_only_my_active_direct_reports_in_my_resort_with_their_trainings()
    {
        [$sup, $report, $inactive] = [$this->emp('supervisor'), $this->emp('employee'), $this->emp('hr')];
        $foreignResort = DB::table('resorts')->where('id', '!=', $this->resortId)->value('id');
        $foreign = DB::table('employees')->where('resort_id', $foreignResort)->whereNull('deleted_at')->value('id');

        DB::table('employees')->where('id', $report->id)->update(['reporting_to' => $sup->id, 'status' => 'Active']);
        DB::table('employees')->where('id', $inactive->id)->update(['reporting_to' => $sup->id, 'status' => 'Inactive']);
        if ($foreign) {
            DB::table('employees')->where('id', $foreign)->update(['reporting_to' => $sup->id]);
        }

        $form = DB::table('training_feedback_form')->insertGetId(['resort_id' => $this->resortId, 'form_name' => 'DEC5', 'form_structure' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        $withForm = $this->training($this->resortId, 'DEC5 Fire Safety', '2026-11-20', $form, [$report->id]);
        $noForm = $this->training($this->resortId, 'DEC5 First Aid', '2026-10-01', null, [$report->id]);
        $this->training($foreignResort, 'DEC5 FOREIGN TRAINING', '2026-11-25', null, [$report->id]);

        $this->app_as('supervisor');
        $res = $this->getJson('api/learning/team-overview')->assertOk()->assertJson(['success' => true, 'status' => true]);
        $team = collect($res->json('team'))->keyBy('emp_id');

        $this->assertTrue($team->has($report->id));
        $this->assertFalse($team->has($inactive->id), 'inactive report must not show');
        $this->assertFalse($team->has($foreign), 'another resort\'s employee must not show');
        foreach ($team->keys() as $id) {
            $this->assertSame($sup->id, (int) DB::table('employees')->where('id', $id)->value('reporting_to'));
        }

        $member = $team[$report->id];
        $this->assertSame($report->Emp_id, $member['Emp_ID']);
        $this->assertArrayHasKey('profile_picture', $member);
        $this->assertStringNotContainsString('DEC5 FOREIGN TRAINING', $res->getContent());
        $trainings = collect($member['trainings'])->keyBy('training_schedule_id');
        $this->assertSame([$withForm, $noForm], array_values(array_intersect(collect($member['trainings'])->pluck('training_schedule_id')->all(), [$withForm, $noForm])), 'most recent first');
        $this->assertSame('pending', $trainings[$withForm]['feedback_status']);
        $this->assertEquals(3, $trainings[$withForm]['hours_per_session']);
        $this->assertSame('none', $trainings[$noForm]['feedback_status']);
        $this->assertNull($trainings[$noForm]['feedback_due_date']);
        foreach (['title', 'start_date', 'end_date', 'sessions_total', 'sessions_attended', 'feedback_due_date'] as $key) {
            $this->assertArrayHasKey($key, $trainings[$withForm]);
        }

        DB::table('training_feedback_responses')->insert(['form_id' => $form, 'training_id' => $withForm, 'participant_id' => $report->id, 'responses' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        $this->app_as('supervisor');
        $sent = collect($this->getJson('api/learning/team-overview')->json('team'))->firstWhere('emp_id', $report->id);
        $this->assertSame('sent', collect($sent['trainings'])->firstWhere('training_schedule_id', $withForm)['feedback_status']);
    }

    public function test_team_overview_is_empty_for_someone_with_no_reports()
    {
        $me = $this->emp('employee');
        DB::table('employees')->where('reporting_to', $me->id)->update(['reporting_to' => null]);

        $this->app_as('employee');
        $this->getJson('api/learning/team-overview')->assertOk()->assertExactJson(['success' => true, 'status' => true, 'team' => []]);
    }
}

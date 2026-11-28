<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckUserRankForAPI;
use App\Models\Employee;
use App\Models\MonthlyCheckingModel;
use App\Models\ResortAdmin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Security audit run-5, mobile API side. */
class SecurityRound5MobileTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        Mail::fake();
        // No real FCM push from test runs.
        Employee::where('resort_id', $this->resortId)->update(['device_token' => null]);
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

    // P2
    public function test_hr_department_manager_passes_hr_routes_but_not_excom_or_hod_only_routes(): void
    {
        DB::table('employees')->where('id', $this->emp('hr.manager')->id)->update(['rank' => 4]);
        $this->app_as('hr.manager');
        $pass = function (string $ranks): int {
            $res = (new CheckUserRankForAPI)->handle(Request::create('/api/x', 'GET'), fn () => response('ok'), $ranks);
            return $res->getStatusCode();
        };
        $this->assertSame(200, $pass('HR,GM,HOD,EXCOM'), 'owner decision W1-28: HR-dept rank 1-4 keep HR routes');
        $this->assertSame(403, $pass('EXCOM'));
        $this->assertSame(403, $pass('HOD,EXCOM'));
    }

    // U1
    public function test_birthday_list_and_task_delegation_return_no_sensitive_columns(): void
    {
        $this->app_as('employee');
        $list = $this->getJson('/api/resort/upcoming-birthday-list')->assertOk()->json('upcoming_birthday_list');
        $rows = collect($list)->flatten(1)->filter(fn ($r) => is_array($r));
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            foreach (['basic_salary', 'passport_number', 'religion', 'benefit_grid_level', 'password'] as $k) {
                $this->assertArrayNotHasKey($k, $row);
            }
        }

        $this->app_as('employee');
        $del = $this->getJson('/api/resort/task-delegation')->json('delegations') ?? [];
        foreach ($del as $row) {
            $this->assertArrayNotHasKey('basic_salary', $row);
            $this->assertArrayNotHasKey('passport_number', $row);
        }
    }

    // P1
    public function test_who_is_on_leave_is_department_scoped_for_a_non_hr_hod(): void
    {
        $housekeeper = $this->emp('employee');
        $catId = DB::table('leave_categories')->where('resort_id', $this->resortId)->value('id');
        if (!$catId) {
            $this->markTestSkipped('needs a leave category');
        }
        $leaveId = DB::table('employees_leaves')->insertGetId(['resort_id' => $this->resortId, 'emp_id' => $housekeeper->id,
            'leave_category_id' => $catId, 'from_date' => now()->toDateString(), 'to_date' => now()->toDateString(), 'total_days' => 1,
            'reason' => 'x', 'task_delegation' => $housekeeper->id, 'status' => 'Approved', 'created_at' => now(), 'updated_at' => now()]);

        $this->app_as('hod.kitchen');
        $ids = collect($this->getJson('/api/resort/who-is-on-leave')->assertOk()->json('leave_detail'))->pluck('leave_id');
        $this->assertNotContains($leaveId, $ids);

        $this->app_as('hod.housekeeping');
        $ids = collect($this->getJson('/api/resort/who-is-on-leave')->assertOk()->json('leave_detail'))->pluck('leave_id');
        $this->assertContains($leaveId, $ids);

        $this->app_as('hr');
        $ids = collect($this->getJson('/api/resort/who-is-on-leave')->assertOk()->json('leave_detail'))->pluck('leave_id');
        $this->assertContains($leaveId, $ids);
    }

    // N2
    public function test_mark_present_refuses_self_and_other_departments(): void
    {
        $housekeeper = $this->emp('employee');
        $chef = $this->emp('hod.kitchen');
        $this->app_as('hod.kitchen');
        $res = $this->postJson('/api/timeandattendance/hod-mark-attendance-present', [
            'hod_location' => 'Office', 'emp_id' => [$housekeeper->id, $chef->id], 'ot_hours' => [$housekeeper->id => 2],
        ]);
        $rows = collect($res->json('mark_attendance'))->keyBy('emp_id');
        $this->assertFalse($rows[$housekeeper->id]['marked']);
        $this->assertFalse($rows[$chef->id]['marked']);
        $this->assertSame('You are not allowed to mark attendance for this employee.', $rows[$chef->id]['message'], 'never self, even with OT');
        $this->assertFalse(DB::table('parent_attendaces')->whereIn('Emp_id', [$housekeeper->id, $chef->id])
            ->whereDate('date', now()->toDateString())->where('Status', 'Present')->exists(), $res->getContent());
    }

    // Monthly check-in
    public function test_check_in_detail_is_limited_to_the_employee_chain_department_heads_and_hr(): void
    {
        $target = $this->emp('employee');
        $hr = $this->app_as('hr');
        $meeting = MonthlyCheckingModel::create(['Checkin_id' => 'RND5', 'resort_id' => $this->resortId, 'emp_id' => $target->id,
            'date_discussion' => now()->addDay()->format('Y-m-d'), 'start_time' => '10:00', 'end_time' => '11:00', 'Meeting_Place' => 'HR',
            'Area_of_Discussion' => 'x', 'Area_of_Improvement' => 'x', 'Time_Line' => 'x', 'comment' => 'x', 'status' => 'Confirm', 'created_by' => $hr->id]);
        $id = base64_encode((string) $meeting->id);

        $this->app_as('hod.kitchen');
        $this->getJson("/api/monthlycheckin/monthly-checkin-meeting-details/{$id}")->assertStatus(404);
        $this->app_as('hod.kitchen');
        $upcoming = collect($this->getJson('/api/monthlycheckin/manager-dashboard')->assertOk()->json('monthly_checkIn_array.upcoming_meeting'))->pluck('id');
        $this->assertNotContains($meeting->id, $upcoming);

        foreach (['hod.housekeeping', 'hr', 'employee'] as $login) {
            $this->app_as($login);
            $this->getJson("/api/monthlycheckin/monthly-checkin-meeting-details/{$id}")->assertOk();
        }
    }

    // W13
    public function test_feedback_store_requires_an_assigned_participant_form(): void
    {
        $this->app_as('employee');
        $this->postJson('/api/learning/feedback-data-store', ['feedback_form_id' => 1, 'training_schedule_id' => 987654321, 'responses' => '{}'])
            ->assertStatus(403);
        $this->app_as('employee');
        $this->postJson('/api/learning/evaluation-data-store', ['evaluation_form_id' => 1, 'training_schedule_id' => 987654321, 'responses' => '{}'])
            ->assertStatus(403);
    }

    // W11
    public function test_birthday_wish_only_on_the_birthday_short_and_once_a_day(): void
    {
        $target = $this->emp('hod.kitchen');
        $send = fn (string $msg) => $this->postJson('/api/notification/delete-message-read', ['request_id' => $target->id, 'message' => $msg]);

        DB::table('employees')->where('id', $target->id)->update(['dob' => now()->subYears(30)->addDay()->toDateString()]);
        $this->app_as('employee');
        $send('Happy birthday')->assertStatus(422);

        DB::table('employees')->where('id', $target->id)->update(['dob' => now()->subYears(30)->toDateString()]);
        $this->app_as('employee');
        $send(str_repeat('a', 301))->assertStatus(422);
        $this->app_as('employee');
        $send('Happy birthday')->assertOk();
        $this->app_as('employee');
        $send('Happy birthday again')->assertStatus(429);
    }

    // Reporting managers of any rank see their reports' leave
    public function test_line_rank_reporting_manager_sees_their_reports_leave(): void
    {
        $me = $this->emp('employee');
        $report = Employee::where('resort_id', $this->resortId)->where('id', '!=', $me->id)
            ->where('Dept_id', $me->Dept_id)->where('rank', $me->rank)->firstOrFail();
        DB::table('employees')->where('id', $report->id)->update(['reporting_to' => $me->id]);

        $this->app_as('employee');
        $this->getJson("/api/resort/employee-leave/{$report->id}")->assertOk();
    }
}

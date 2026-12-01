<?php

namespace Tests\Feature;

use App\Models\ResortAdmin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Mobile requests of 1 Dec 2026: GET timeandattendance/day-people + extra fields on the approval lists. */
class MobileDec1AttendanceTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private int $shiftId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->shiftId = DB::table('shift_settings')->insertGetId(['resort_id' => $this->resortId, 'ShiftName' => 'Day', 'StartTime' => '08:00',
            'EndTime' => '17:00', 'TotalHours' => '9:0', 'created_at' => now(), 'updated_at' => now()]);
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

    private function roster(int $empId, string $date, string $status = ''): void
    {
        DB::table('duty_roster_entries')->insert(['roster_id' => 0, 'resort_id' => $this->resortId, 'Shift_id' => $this->shiftId, 'Emp_id' => $empId,
            'date' => $date, 'Status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function punch(int $empId, string $date, array $extra = []): int
    {
        return DB::table('parent_attendaces')->insertGetId($extra + ['roster_id' => 0, 'resort_id' => $this->resortId, 'Shift_id' => $this->shiftId,
            'Emp_id' => $empId, 'date' => $date, 'CheckingTime' => '08:05:12', 'Status' => 'Present', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function people(string $login, ?string $date = null): array
    {
        $this->app_as($login);
        $res = $this->getJson('api/timeandattendance/day-people' . ($date ? "?date={$date}" : ''))->assertOk()->assertJson(['success' => true, 'status' => true]);
        $this->assertSame($res->json('total'), count($res->json('people')));
        return collect($res->json('people'))->keyBy('employee_id')->all();
    }

    public function test_day_people_scope_hod_own_department_hr_whole_resort_never_another_resort()
    {
        $cook = $this->emp('hod.kitchen');
        $housekeeper = $this->emp('employee');
        $foreign = DB::table('employees')->where('resort_id', '!=', $this->resortId)->where('status', 'Active')->value('id');

        $hod = $this->people('hod.kitchen');
        $this->assertArrayHasKey($cook->id, $hod);
        $this->assertArrayNotHasKey($housekeeper->id, $hod);
        $this->assertSame([(int) $cook->Dept_id], array_values(array_unique(array_map('intval', DB::table('employees')->whereIn('id', array_keys($hod))->pluck('Dept_id')->all()))));

        $hr = $this->people('hr');
        $this->assertArrayHasKey($cook->id, $hr);
        $this->assertArrayHasKey($housekeeper->id, $hr);
        $this->assertCount(DB::table('employees')->where('resort_id', $this->resortId)->where('status', 'Active')->count(), $hr);
        if ($foreign) {
            $this->assertArrayNotHasKey($foreign, $hr);
        }

        $row = $hr[$housekeeper->id];
        foreach (['user_id', 'employee_id', 'emp_code', 'name', 'gender', 'department', 'profile_picture', 'status', 'check_in', 'shift_start', 'shift_end',
                  'leave_until', 'leave_type', 'week_present_days', 'week_rostered_days'] as $key) {
            $this->assertArrayHasKey($key, $row);
        }
        $this->assertSame((int) $housekeeper->Admin_Parent_id, $row['user_id']);

        $this->app_as('employee');
        $this->getJson('api/timeandattendance/day-people')->assertStatus(403);
    }

    public function test_day_people_statuses_and_week_counts()
    {
        $date = now()->subDays(7)->startOfWeek()->addDays(2)->toDateString();   // a past Wednesday
        $monday = now()->subDays(7)->startOfWeek()->toDateString();
        $ids = DB::table('employees')->where('resort_id', $this->resortId)->where('status', 'Active')->orderBy('id')->limit(5)->pluck('id')->all();
        [$present, $absent, $off, $leave, $markedAbsent] = $ids;

        $this->roster($present, $monday);
        $this->punch($present, $monday);
        $this->roster($present, $date);
        $this->punch($present, $date);
        $this->roster($absent, $date);
        $this->roster($off, $date, 'DayOff');
        $this->roster($leave, $date);
        $this->punch($markedAbsent, $date, ['CheckingTime' => null, 'Status' => 'Absent']);
        $cat = DB::table('leave_categories')->where('resort_id', $this->resortId)->value('id')
            ?? DB::table('leave_categories')->insertGetId(['resort_id' => $this->resortId, 'leave_type' => 'Annual Leave', 'number_of_days' => 30,
                'eligibility' => '', 'frequency' => 'Yearly', 'number_of_times' => '1', 'color' => '#000', 'leave_category' => '']);
        $until = now()->subDays(7)->startOfWeek()->addDays(4)->toDateString();
        DB::table('employees_leaves')->insert(['resort_id' => $this->resortId, 'emp_id' => $leave, 'leave_category_id' => $cat, 'from_date' => $monday,
            'to_date' => $until, 'total_days' => 5, 'duration' => '', 'reason' => 'x', 'status' => 'Approved', 'created_at' => now(), 'updated_at' => now()]);

        $p = $this->people('hr', $date);
        $this->assertSame('present', $p[$present]['status']);
        $this->assertSame('08:05', $p[$present]['check_in']);
        $this->assertSame(['08:00', '17:00'], [$p[$present]['shift_start'], $p[$present]['shift_end']]);
        $this->assertSame([2, 2], [$p[$present]['week_present_days'], $p[$present]['week_rostered_days']]);
        $this->assertSame('absent', $p[$absent]['status']);
        $this->assertNull($p[$absent]['check_in']);
        $this->assertSame('day_off', $p[$off]['status']);
        $this->assertSame('on_leave', $p[$leave]['status']);
        $this->assertSame($until, $p[$leave]['leave_until']);
        $this->assertNotNull($p[$leave]['leave_type']);
        $this->assertSame('absent', $p[$markedAbsent]['status']);

        $future = now()->addDays(3)->toDateString();
        $this->roster($absent, $future);
        $this->assertSame('not_in_yet', $this->people('hr', $future)[$absent]['status']);

        $this->app_as('hr');
        $this->getJson('api/timeandattendance/day-people?date=01-12-2026')->assertStatus(400);
    }

    public function test_hod_time_attendance_rows_carry_department()
    {
        $this->app_as('hod.kitchen');
        $rows = $this->postJson('api/timeandattendance/hod-time-attendance', ['filter' => 'weekly'])->assertOk()->json('employee_attendance') ?? [];
        foreach ($rows as $row) {
            $this->assertArrayHasKey('department', $row);
        }
    }

    public function test_approval_lists_carry_requested_at_user_id_balance_and_month_ot()
    {
        $requester = $this->emp('employee');
        $hr = $this->emp('hr');
        $cat = DB::table('leave_categories')->where('resort_id', $this->resortId)->value('id');
        $this->assertNotNull($cat, 'needs a leave category');
        $leaveId = DB::table('employees_leaves')->insertGetId(['resort_id' => $this->resortId, 'emp_id' => $requester->id, 'leave_category_id' => $cat,
            'from_date' => now()->addDays(3)->toDateString(), 'to_date' => now()->addDays(4)->toDateString(), 'total_days' => 2, 'duration' => '', 'reason' => 'x',
            'status' => 'Pending', 'created_at' => '2026-11-30 09:15:00', 'updated_at' => now()]);
        DB::table('employees_leaves_status')->insert(['leave_request_id' => $leaveId, 'approver_id' => $hr->id, 'approver_rank' => $hr->rank,
            'status' => 'Pending', 'created_at' => now(), 'updated_at' => now()]);

        $today = now()->toDateString();
        $pending = $this->punch($requester->id, $today, ['CheckingOutTime' => '19:00', 'DayWiseTotalHours' => '11:00', 'OverTime' => '02:00']);
        $this->punch($requester->id, $today, ['CheckingOutTime' => '18:30', 'DayWiseTotalHours' => '10:30', 'OverTime' => '01:30', 'OTStatus' => 'Approved']);

        $this->app_as('hr');
        $ta = $this->getJson('api/timeandattendance/time-attendance-hr-dashboard?filter=monthly')->assertOk()->json('time_attendance');
        $leave = collect($ta['leave_requests'])->firstWhere('id', $leaveId);
        $this->assertNotNull($leave);
        $this->assertSame((int) $requester->Admin_Parent_id, $leave['user_id']);
        $this->assertStringStartsWith('2026-11-30T09:15:00', $leave['requested_at']);
        $this->assertArrayHasKey('leave_balance_days', $leave);
        $balance = \App\Helpers\Common::getEmployeeLeaveBalance($requester->id, $this->resortId, $cat)[$cat]['balance'] ?? null;
        $this->assertEquals($balance, $leave['leave_balance_days']);

        $ot = collect($ta['over_time_request'])->firstWhere('id', $pending);
        $this->assertNotNull($ot);
        $this->assertSame('01:30', $ot['ot_month_hours']);
        $this->assertSame((int) $requester->Admin_Parent_id, $ot['user_id']);
        $this->assertNotEmpty($ot['requested_at']);

        $dash = collect($this->getJson('api/resort/leave-dashboard-hr')->assertOk()->json('leave_detail.leave_request'))->firstWhere('id', $leaveId);
        $this->assertNotNull($dash);
        $this->assertStringStartsWith('2026-11-30T09:15:00', $dash['requested_at']);
        $this->assertArrayHasKey('leave_balance_days', $dash);
    }
}

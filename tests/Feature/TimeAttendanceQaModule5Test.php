<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\EmployeeOvertime;
use App\Models\ResortAdmin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** QA module 5 (time & attendance): one row per day (C1/H10), overtime follows its day (C2), minimum overtime (M3). */
class TimeAttendanceQaModule5Test extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
    }

    private function rosterToday(int $empId): int
    {
        $shiftId = DB::table('shift_settings')->insertGetId(['resort_id' => $this->resortId, 'ShiftName' => 'QA5 Day', 'StartTime' => '08:00',
            'EndTime' => '16:00', 'TotalHours' => '8:0', 'created_at' => now(), 'updated_at' => now()]);
        $rosterId = DB::table('duty_rosters')->insertGetId(['resort_id' => $this->resortId, 'Shift_id' => $shiftId, 'Emp_id' => $empId,
            'ShiftDate' => now()->format('m/d/Y') . ' - ' . now()->format('m/d/Y'), 'Year' => now()->year, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('duty_roster_entries')->where('Emp_id', $empId)->whereDate('date', now()->toDateString())->delete();
        DB::table('duty_roster_entries')->insert(['roster_id' => $rosterId, 'resort_id' => $this->resortId, 'Shift_id' => $shiftId, 'Emp_id' => $empId,
            'date' => now()->toDateString(), 'Status' => 'Present', 'created_at' => now(), 'updated_at' => now()]);
        return $shiftId;
    }

    public function test_a_second_check_in_on_the_same_day_is_refused_and_approved_leave_blocks_punching()
    {
        $admin = ResortAdmin::where('email', 'employee@demo.thewisdom.ai')->firstOrFail();
        $empId = (int) DB::table('employees')->where('Admin_Parent_id', $admin->id)->value('id');
        DB::table('employees')->where('id', $empId)->update(['device_token' => null]);
        DB::table('parent_attendaces')->where('Emp_id', $empId)->whereBetween('date', [now()->subDay()->toDateString(), now()->toDateString()])->delete();
        $this->rosterToday($empId);
        Passport::actingAs($admin, [], 'api');
        $punch = ['current_time' => '1', 'current_date' => '1', 'in_time_location' => 'x', 'flag' => 'Manual'];

        $id = $this->postJson('/api/timeandattendance/manual-check-in', $punch)->assertOk()->json('attendance_data.parent_attendance_data.id');
        $this->postJson('/api/timeandattendance/manual-check-in', $punch)->assertJson(['message' => 'Already Checked In Today']);
        $this->postJson('/api/timeandattendance/manual-check-out', ['attendace_id' => $id, 'current_time' => '1', 'current_date' => '2000-01-01', 'out_time_location' => 'x'])->assertOk();
        $this->postJson('/api/timeandattendance/manual-check-out', ['attendace_id' => $id, 'current_time' => '1', 'current_date' => '2000-01-01', 'out_time_location' => 'x'])->assertStatus(422);
        $this->postJson('/api/timeandattendance/manual-check-in', $punch)->assertStatus(422);
        $this->assertSame(1, DB::table('parent_attendaces')->where('Emp_id', $empId)->whereDate('date', now()->toDateString())->count());

        DB::table('parent_attendaces')->where('id', $id)->update(['Status' => 'FullDayLeave', 'CheckingTime' => null, 'CheckingOutTime' => null]);
        $this->postJson('/api/timeandattendance/manual-check-in', $punch)->assertStatus(422)
            ->assertJson(['message' => 'You are on approved leave today. Ask HR to cancel the leave first.']);
    }

    public function test_a_day_shift_left_open_yesterday_does_not_block_todays_check_in()
    {
        $admin = ResortAdmin::where('email', 'employee@demo.thewisdom.ai')->firstOrFail();
        $empId = (int) DB::table('employees')->where('Admin_Parent_id', $admin->id)->value('id');
        DB::table('employees')->where('id', $empId)->update(['device_token' => null]);
        DB::table('parent_attendaces')->where('Emp_id', $empId)->whereBetween('date', [now()->subDays(2)->toDateString(), now()->toDateString()])->delete();
        DB::table('duty_roster_entries')->where('Emp_id', $empId)->whereDate('date', now()->subDay()->toDateString())->delete();
        $shiftId = $this->rosterToday($empId);
        $staleId = DB::table('parent_attendaces')->insertGetId(['resort_id' => $this->resortId, 'Emp_id' => $empId, 'Shift_id' => $shiftId,
            'date' => now()->subDay()->toDateString(), 'CheckingTime' => '08:00', 'Status' => 'Present', 'created_at' => now(), 'updated_at' => now()]);
        Passport::actingAs($admin, [], 'api');

        $id = $this->postJson('/api/timeandattendance/manual-check-in', ['current_time' => '1', 'current_date' => '1', 'in_time_location' => 'x', 'flag' => 'Manual'])
            ->assertOk()->json('attendance_data.parent_attendance_data.id');
        $this->assertNotEquals($staleId, $id);
    }

    public function test_overtime_leaves_the_day_when_its_entries_go_or_the_day_is_not_worked()
    {
        $empId = (int) $this->emp('employee')->id;
        $paId = DB::table('parent_attendaces')->insertGetId(['resort_id' => $this->resortId, 'Emp_id' => $empId, 'date' => now()->subDays(2)->toDateString(),
            'CheckingTime' => '08:00', 'CheckingOutTime' => '17:00', 'Status' => 'Present', 'created_at' => now(), 'updated_at' => now()]);
        $entry = EmployeeOvertime::create(['resort_id' => $this->resortId, 'Emp_id' => $empId, 'parent_attendance_id' => $paId, 'date' => now()->subDays(2)->toDateString(),
            'start_time' => '16:00', 'end_time' => '17:00', 'total_time' => '01:00', 'status' => 'approved']);
        Common::syncAttendanceOvertime($paId, 1);
        $this->assertSame('Approved', DB::table('parent_attendaces')->where('id', $paId)->value('OTStatus'));

        $entry->delete();
        Common::syncAttendanceOvertime($paId, 1, true);
        $this->assertNull(DB::table('parent_attendaces')->where('id', $paId)->value('OverTime'));

        EmployeeOvertime::create(['resort_id' => $this->resortId, 'Emp_id' => $empId, 'parent_attendance_id' => $paId, 'date' => now()->subDays(2)->toDateString(),
            'start_time' => '16:00', 'end_time' => '17:00', 'total_time' => '01:00', 'status' => 'approved']);
        DB::table('parent_attendaces')->where('id', $paId)->update(['Status' => 'Absent', 'OverTime' => '01:00', 'OTStatus' => 'Approved']);
        Common::syncAttendanceOvertime($paId, 1);
        $this->assertNull(DB::table('parent_attendaces')->where('id', $paId)->value('OTStatus'));
    }

    public function test_extra_time_under_the_minimum_is_not_overtime_and_a_night_shift_late_arrival_is_not_early_overtime()
    {
        $this->assertSame([], Common::calculateOvertimeEntries('08:00', '16:01', '08:00', '16:00', '2026-12-01', [], '00:00', $this->resortId));
        $this->assertCount(1, Common::calculateOvertimeEntries('08:00', '17:00', '08:00', '16:00', '2026-12-01', [], '00:00', $this->resortId));
        $this->assertSame([], Common::calculateOvertimeEntries('00:30', '06:00', '22:00', '06:00', '2026-12-01', [], '00:00', $this->resortId));
        // Break counts as part of the shift by default (rule 1): a 60-minute break no longer wipes out the hour.
        $breaks = [['Break_OutTime' => '12:00', 'Break_InTime' => '13:00']];
        $this->assertSame('01:00', Common::calculateOvertimeEntries('08:00', '17:00', '08:00', '16:00', '2026-12-01', $breaks, '00:00', $this->resortId)[0]['total_time']);
    }
}

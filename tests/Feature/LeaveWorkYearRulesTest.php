<?php

namespace Tests\Feature;

use App\Helpers\Common;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/**
 * Leave audit 2026-12-16 (consolidated-issues Module 4): work-year balance buckets (C2, H4, H6),
 * Pending counted (H5), the 6-month rule (H7), the sick-certificate rule (H3), the organization's
 * own holiday list (M4) and the Island Pass chain listing one person once (H9).
 */
class LeaveWorkYearRulesTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private object $emp;
    private int $annual;
    private int $sick;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->emp = $this->emp('employee');
        $cat = fn ($type) => (int) DB::table('leave_categories')->where('resort_id', $this->resortId)->where('leave_type', $type)->value('id');
        [$this->annual, $this->sick] = [$cat('Annual Leave'), $cat('Sick Leave')];
        DB::table('employees_leaves')->where('emp_id', $this->emp->id)->delete();
        // Set before the first balance call: getEmployeeLeaveBalance memoises categories per process.
        DB::table('leave_categories')->whereIn('id', [$this->annual, $this->sick])->update(['carry_forward' => 0, 'carry_max' => null, 'number_of_times' => null]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function joined(string $date): void
    {
        DB::table('employees')->where('id', $this->emp->id)->update(['joining_date' => $date, 'created_at' => $date]);
        $this->emp = DB::table('employees')->find($this->emp->id);
    }

    private function leave(int $cat, string $from, string $to, float $days, string $status = 'Approved'): void
    {
        DB::table('employees_leaves')->insert(['resort_id' => $this->resortId, 'emp_id' => $this->emp->id, 'leave_category_id' => $cat,
            'from_date' => $from, 'to_date' => $to, 'total_days' => $days, 'status' => $status, 'reason' => 'test']);
    }

    private function annual(array $opt = []): array
    {
        return Common::getEmployeeLeaveBalance($this->emp->id, $this->resortId, $this->annual, $opt)[$this->annual];
    }

    public function test_last_work_years_days_stay_usable_and_older_days_lapse_without_carry_forward()
    {
        Carbon::setTestNow('2026-12-16');
        $this->joined('2023-12-10');
        $b = $this->annual();
        $this->assertSame(30.0, (float) $b['carry_forward'], 'C2: the finished work year\'s 30 days are still usable');
        $this->assertSame(30.0, (float) $b['balance']);

        // 10 days taken last work year: those come out of the older (2023-24) days first.
        $this->leave($this->annual, '2026-03-01', '2026-03-12', 10);
        $this->assertSame(30.0, (float) $this->annual()['carry_forward'], 'older days used first; last year\'s own 30 carry in');
    }

    public function test_usage_is_counted_in_the_work_year_of_the_dates_and_pending_counts()
    {
        Carbon::setTestNow('2026-12-31');
        $this->joined('2026-01-01');
        $this->leave($this->annual, '2027-02-01', '2027-02-25', 20);
        $this->leave($this->annual, '2027-03-01', '2027-03-25', 20, 'Pending');

        $next = $this->annual(['as_of' => '2027-04-01', 'include_pending' => true]);
        $this->assertSame(40.0, (float) $next['used'] + (float) $next['pending'], 'H6: next work year\'s leave is counted in that year');
        $this->assertLessThan(0, $next['balance']);
        $this->assertNotNull(Common::leaveApplyError($this->emp, $this->resortId, DB::table('leave_categories')->find($this->annual), '2027-05-02', '2027-05-06', 5),
            'H5: a third request is refused once Pending days are counted');
        $this->assertSame(0.0, (float) $this->annual()['used'], 'this work year shows nothing used');
    }

    public function test_carry_forward_is_zero_for_a_year_the_employee_was_not_employed()
    {
        Carbon::setTestNow('2026-12-16');
        $this->joined('2026-01-01');
        DB::table('leave_categories')->whereIn('id', [$this->annual, $this->sick])->update(['carry_forward' => 1]);
        $sick = Common::getEmployeeLeaveBalance($this->emp->id, $this->resortId, $this->sick)[$this->sick] ?? null;
        $this->assertSame(0.0, (float) $this->annual()['carry_forward'], 'H4');
        if ($sick) {
            $this->assertSame(0.0, (float) $sick['carry_forward'], 'H4: no 60 against an allocation of 30');
        }
    }

    public function test_years_before_the_employee_was_in_the_system_do_not_stack_carry_forward()
    {
        Carbon::setTestNow('2026-12-16');
        DB::table('employees')->where('id', $this->emp->id)->update(['joining_date' => '2018-01-01', 'created_at' => '2025-11-13']);
        DB::table('leave_categories')->where('id', $this->sick)->update(['carry_forward' => 1, 'carry_max' => null]);
        $sick = Common::getEmployeeLeaveBalance($this->emp->id, $this->resortId, $this->sick)[$this->sick] ?? null;
        if ($sick) {
            // Only 2025 (the year the record was created) carries in; 2024 is not invented on top.
            $this->assertSame((float) $sick['allocated'], (float) $sick['carry_forward']);
        }
    }

    public function test_annual_leave_is_refused_before_six_months()
    {
        Carbon::setTestNow('2026-04-01');
        $this->joined('2026-01-01');
        $error = Common::leaveApplyError($this->emp, $this->resortId, DB::table('leave_categories')->find($this->annual), '2026-04-05', '2026-04-09', 5);
        $this->assertStringContainsString('01 Jul 2026', (string) $error, 'H7');
    }

    public function test_sick_leave_needs_a_certificate_from_the_third_day_of_a_spell()
    {
        Carbon::setTestNow('2026-12-01');
        $this->joined('2025-01-01');
        $sick = DB::table('leave_categories')->find($this->sick);
        $this->assertFalse(Common::sickLeaveNeedsCertificate($this->emp, $this->resortId, $sick, '2027-01-04', '2027-01-05', 2));
        $this->assertTrue(Common::sickLeaveNeedsCertificate($this->emp, $this->resortId, $sick, '2027-01-04', '2027-01-06', 3), 'H3: 3 days in a row');
        $this->leave($this->sick, '2027-01-04', '2027-01-05', 2);
        $this->assertTrue(Common::sickLeaveNeedsCertificate($this->emp, $this->resortId, $sick, '2027-01-06', '2027-01-06', 1), 'H3: back-to-back requests are one spell');
    }

    public function test_the_organizations_own_holiday_list_wins_for_its_year()
    {
        DB::table('resortholidays')->insert(['resort_id' => $this->resortId, 'PublicHolidayName' => 'Local day', 'PublicHolidaydate' => '2031-08-25', 'HolidayId' => 0]);
        $set = Common::leaveHolidayDates($this->resortId);
        $this->assertArrayHasKey('2031-08-25', $set, 'M4');
        $this->assertSame(0, Common::calculateLeaveWorkingDays('2031-08-25', '2031-08-25', $this->resortId));
    }

    public function test_island_pass_chain_lists_one_person_once()
    {
        $chain = Common::buildIslandPassApprovalChain($this->resortId, $this->emp('employee'))['flow'];
        $this->assertSame($chain->pluck('id')->unique()->count(), $chain->count(), 'H9');
    }
}

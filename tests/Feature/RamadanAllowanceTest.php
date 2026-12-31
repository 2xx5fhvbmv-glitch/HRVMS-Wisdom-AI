<?php

namespace Tests\Feature;

use App\Services\FinalSettlementService;
use App\Services\Payroll\RamadanAllowance;
use Carbon\Carbon;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/**
 * Owner decisions 2026-12-31: the Ramadan allowance is confirmed by HR in the payroll run (N3), and leavers are
 * paid unused Annual Leave of both work years. Anonymous grievances: AnonymousGrievanceTest.
 */
class RamadanAllowanceTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private int $runId;
    private array $people;   // login => employee id

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        DB::table('resort_benifit_grid')->where('resort_id', $this->resortId)
            ->update(['ramadan_bonus' => 3000, 'ramadan_bonus_currency' => 'MVR', 'ramadan_bonus_eligibility' => 'all_muslim', 'status' => 'Active']);
        foreach (['supervisor' => '1', 'employee' => '1', 'hr' => '0'] as $login => $religion) {
            $this->people[$login] = $this->emp($login)->id;
            DB::table('employees')->where('id', $this->people[$login])->update(['religion' => $religion, 'nationality' => 'Maldivian', 'residency_type' => 'local']);
        }
        $this->runId = $this->newRun('2026-12-16', '2027-01-15');
    }

    /** A draft run with everyone present on one day, so every figure can be worked out. */
    private function newRun(string $from, string $to): int
    {
        $id = DB::table('payroll')->insertGetId(['resort_id' => $this->resortId, 'payroll_category' => 'Permanent', 'start_date' => $from, 'end_date' => $to,
            'total_payroll' => 0, 'total_employees' => 3, 'draft_date' => $to, 'payment_date' => $to, 'status' => 'draft']);
        foreach ($this->people as $emp) {
            $e = DB::table('employees')->find($emp);
            DB::table('payroll_employees')->insert(['payroll_id' => $id, 'employee_id' => $emp, 'Emp_id' => $e->Emp_id, 'position' => $e->Position_id, 'department' => $e->Dept_id]);
            DB::table('parent_attendaces')->insert(['roster_id' => 0, 'resort_id' => $this->resortId, 'Shift_id' => 0, 'Emp_id' => $emp, 'date' => $from,
                'Status' => 'Present', 'CheckingTime' => '08:00:00', 'CheckingOutTime' => '16:00:00', 'DayWiseTotalHours' => '08:00']);
        }
        return $id;
    }

    private function names(): array
    {
        return $this->as('hr')->postJson(route('payroll.ramadan.list'), ['payroll_id' => $this->runId])->assertOk()->json();
    }

    private function confirm(array $logins, array $reasons = [], array $more = [])
    {
        return $this->as('hr')->postJson(route('payroll.ramadan.save'), $more + ['payroll_id' => $this->runId, 'who' => 'all',
            'employees' => array_map(fn ($l) => $this->people[$l], $logins), 'reasons' => $reasons]);
    }

    private function review(string $login): ?object
    {
        return DB::table('payroll_reviews')->where('payroll_id', $this->runId)->where('employee_id', $this->people[$login])->first();
    }

    public function test_the_ramadan_dates_need_no_web_lookup()
    {
        foreach (['2027-01-15' => [1448, '2027-02-08'], '2026-02-01' => [1447, '2026-02-18'], '2027-12-31' => [1449, '2028-01-28']] as $day => [$year, $starts]) {
            $r = RamadanAllowance::nearest(Carbon::parse($day));
            $this->assertSame([$year, $starts], [$r['year'], $r['starts']->toDateString()]);
        }
        $this->assertTrue($this->names()['due'], 'the run to 15 January is the last before 8 February');
        DB::table('payroll')->where('id', $this->runId)->update(['end_date' => '2026-12-15']);
        $this->assertFalse($this->names()['due']);
    }

    public function test_hr_confirms_it_and_the_amount_comes_from_the_grid()
    {
        $this->assertFalse(DB::table('ramadan_allowances')->where('payroll_id', $this->runId)->exists(), 'nothing is added by itself');
        $before = $this->as('hr')->postJson(route('payroll.saveReviews'), ['payroll_id' => $this->runId])->assertOk();
        $plain = $this->review('supervisor');

        $this->confirm(['supervisor', 'employee'], [], ['amount' => 999999])->assertOk()->assertJson(['success' => true]);
        $paid = $this->review('supervisor');
        $line = DB::table('payroll_review_allowances')->where('payroll_review_id', $paid->id)->where('allowance_type', 'Ramadan Allowance')->first();
        $rate = (float) DB::table('resort_site_settings')->where('resort_id', $this->resortId)->value('DollertoMVR');
        $expected = $line->amount_unit === 'MVR' ? 3000 : ceil(3000 / $rate * 100) / 100;   // rounded up: never under MVR 3,000
        $this->assertEqualsWithDelta($expected, (float) $line->amount, 0.001);
        $this->assertEqualsWithDelta((float) $plain->total_earnings + $expected, (float) $paid->total_earnings, 0.01, 'counted once');
        $pension = fn () => (float) DB::table('payroll_deductions')->where('payroll_id', $this->runId)->where('employee_id', $this->people['supervisor'])->value('pension');
        $with = $pension();
        $this->assertSame(0, DB::table('payroll_review_allowances')->where('payroll_review_id', $this->review('hr')->id)->where('allowance_type', 'Ramadan Allowance')->count());

        // Taking someone out of the run takes their allowance out too.
        $this->as('hr')->postJson(route('payroll.saveEmployees'), ['payroll_id' => $this->runId, 'employee_ids' => [$this->people['supervisor'], $this->people['hr']]])->assertOk();
        $this->assertSame([$this->people['supervisor']], DB::table('ramadan_allowances')->where('payroll_id', $this->runId)->pluck('employee_id')->map(fn ($i) => (int) $i)->all());

        $this->as('hr')->postJson(route('payroll.ramadan.remove'), ['payroll_id' => $this->runId])->assertOk();
        $this->assertEqualsWithDelta((float) $plain->total_earnings, (float) $this->review('supervisor')->total_earnings, 0.01);
        $this->assertEqualsWithDelta($pension(), $with, 0.001, 'not pensionable');
        $this->assertNotNull(DB::table('ramadan_allowance_confirmations')->where('payroll_id', $this->runId)->value('removed_by'), 'who removed it is kept');
    }

    public function test_it_is_taxed()
    {
        DB::table('employees')->where('id', $this->people['supervisor'])->update(['basic_salary' => 200000, 'basic_salary_currency' => 'MVR']);
        for ($d = 17; $d <= 31; $d++) {
            DB::table('parent_attendaces')->insert(['roster_id' => 0, 'resort_id' => $this->resortId, 'Shift_id' => 0, 'Emp_id' => $this->people['supervisor'],
                'date' => "2026-12-$d", 'Status' => 'Present', 'CheckingTime' => '08:00:00', 'CheckingOutTime' => '16:00:00', 'DayWiseTotalHours' => '08:00']);
        }
        $ewt = fn () => (float) DB::table('payroll_deductions')->where('payroll_id', $this->runId)->where('employee_id', $this->people['supervisor'])->value('ewt');
        $this->as('hr')->postJson(route('payroll.saveReviews'), ['payroll_id' => $this->runId])->assertOk();
        $before = $ewt();
        $this->confirm(['supervisor', 'employee'])->assertOk();
        $this->assertGreaterThan($before, $ewt());
    }

    public function test_leaving_someone_out_needs_a_reason_and_filters_never_add_anyone()
    {
        $this->confirm(['supervisor'])->assertStatus(422);
        $this->confirm(['supervisor', 'employee', 'hr'])->assertStatus(422);   // the grid leaves the third one out
        $this->assertFalse(DB::table('ramadan_allowances')->where('payroll_id', $this->runId)->exists());

        $this->confirm(['supervisor'], [$this->people['employee'] => 'On unpaid leave'])->assertOk();
        DB::table('payroll')->where('id', $this->runId)->update(['status' => 'pending_approval']);
        $this->confirm(['supervisor', 'employee'])->assertStatus(422);   // no change once it is with the approvers

        $this->as('gm')->postJson(route('payroll.ramadan.summary'), ['payroll_id' => $this->runId])->assertForbidden();
        DB::table('payroll_approvals')->insert(['payroll_id' => $this->runId, 'resort_id' => $this->resortId, 'step_order' => 3, 'role_title' => 'GM', 'status' => 'pending']);
        $s = $this->as('gm')->postJson(route('payroll.ramadan.summary'), ['payroll_id' => $this->runId])->assertOk()->json('summary');
        $this->assertSame(1, $s['employees']);
        $this->assertEquals(3000, $s['totals']['MVR']);
        $this->assertSame('On unpaid leave', $s['left_out'][0]['reason']);
        $this->assertCount(1, $s['warnings'], 'a Maldivian was left out');
        $this->as('gm')->postJson(route('payroll.ramadan.list'), ['payroll_id' => $this->runId])->assertForbidden();
    }

    public function test_it_is_paid_once_per_ramadan_across_runs_and_settlements()
    {
        $this->confirm(['supervisor', 'employee'])->assertOk();
        $first = $this->runId;
        $this->runId = $this->newRun('2027-01-16', '2027-02-15');
        $rows = collect($this->names()['rows']);
        $this->assertStringContainsString('Already in the payroll', $rows->firstWhere('id', $this->people['supervisor'])['reason']);
        $this->confirm(['supervisor'])->assertStatus(422);
        try {
            DB::table('ramadan_allowances')->insert(['resort_id' => $this->resortId, 'employee_id' => $this->people['supervisor'], 'hijri_year' => 1448,
                'payroll_id' => $this->runId, 'amount' => 1, 'currency' => 'MVR']);
            $this->fail('the database must refuse a second one');
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
        }
        DB::table('ramadan_allowances')->where('payroll_id', $first)->where('employee_id', $this->people['employee'])->delete();

        // A leaver who had none yet can get it with the settlement, only when HR ticks it.
        $post = ['select_emp' => $this->people['employee'], 'service_charge' => 0];
        $save = fn (array $more) => $this->as('hr')->postJson(route('final.settlement.store'), $post + $more);
        Carbon::setTestNow('2027-01-10');
        $this->as('hr')->get(route('employee.get.details', ['employee_id' => $this->people['employee']]));
        $save([])->assertOk();
        $row = fn () => DB::table('final_settlements')->where('employee_id', $this->people['employee'])->first();
        $plain = $row();
        $this->assertEquals(0, $plain->ramadan_allowance);
        $save(['ramadan_allowance' => 1])->assertOk();
        $this->assertGreaterThan(0, (float) $row()->ramadan_allowance);
        $this->assertEqualsWithDelta((float) $plain->total_earnings + (float) $row()->ramadan_allowance, (float) $row()->total_earnings, 0.02);
        $save(['ramadan_allowance' => 1])->assertOk();   // saving again does not count as a second payment
        $save([])->assertOk();
        $this->assertFalse(DB::table('ramadan_allowances')->where('final_settlement_id', $row()->id)->exists());
        $this->people = ['supervisor' => $this->people['supervisor']];
        $this->as('hr')->postJson(route('final.settlement.store'), ['select_emp' => $this->people['supervisor'], 'service_charge' => 0, 'ramadan_allowance' => 1])->assertStatus(422);
        Carbon::setTestNow();
    }

    public function test_a_reloaded_run_gets_its_period_in_the_format_the_page_reads()
    {
        $this->as('hr')->postJson(route('fetch.time.attendance'), ['payrollId' => $this->runId, 'getEmployeesOnly' => 1])
            ->assertOk()->assertJsonPath('date_range', '16-12-2026 - 15-01-2027');
    }

    public function test_the_emailed_payslip_shows_the_net_salary()
    {
        $html = view('resorts.payroll.payslip.payslip-view', ['employee' => $this->emp('employee'), 'payroll' => \App\Models\Payroll::find($this->runId),
            'net_salary' => 790.8, 'earnedSalary' => 0, 'deductions' => new \App\Models\PayrollDeduction(), 'review' => null, 'serviceCharge' => null, 'currencyCode' => 'USD', 'usdToMvr' => 15.42])->render();
        $this->assertStringContainsString('Net Salary: USD 790.80', $html);
    }

    public function test_a_religion_nobody_entered_stays_missing_and_is_not_saved_as_non_muslim()
    {
        $column = collect(DB::select("SHOW COLUMNS FROM employees LIKE 'religion'"))->first();
        $this->assertSame(['YES', null], [$column->Null, $column->Default]);
        $map = new \ReflectionMethod(\App\Services\ResortDataSetup\ResortDataImporter::class, 'religion');
        $this->assertSame([null, '1', '1', '0'], array_map(fn ($v) => $map->invoke(null, $v), [' ', 'Muslim', 'Islam', 'Non-Muslim']));
    }

    public function test_hr_adds_a_missing_religion_from_the_payroll_screen()
    {
        DB::table('employees')->where('id', $this->people['employee'])->update(['religion' => null]);
        $row = fn () => collect($this->names()['rows'])->firstWhere('id', $this->people['employee']);
        $this->assertSame(['attention', 'Religion missing'], [$row()['status'], $row()['reason']]);

        // Finance runs the payroll and asks HR, who gets a page with only the missing people.
        $page = route('payroll.ramadan.missing-religion', $this->runId);
        $this->as('finance')->postJson(route('payroll.ramadan.ask-hr'), ['payroll_id' => $this->runId])->assertOk();
        $notice = \App\Models\ResortNotification::where('user_id', $this->emp('hr')->id)->where('type', 'Employee Religion Request')->latest('id')->first();
        $this->assertSame($page, \App\Helpers\Common::getNotificationUrl($notice));
        $this->as('finance')->get($page)->assertForbidden();
        $this->as('hr')->get($page)->assertOk()->assertSee($row()['name'], false);

        $set = fn ($who, $religion) => $this->as($who)->postJson(route('payroll.ramadan.religion'),
            ['payroll_id' => $this->runId, 'employee_id' => $this->people['employee'], 'religion' => $religion]);
        $set('finance', '1')->assertForbidden();
        $set('hr', 'x')->assertStatus(422);
        $set('hr', '1')->assertOk();
        $this->assertSame('1', (string) DB::table('employees')->where('id', $this->people['employee'])->value('religion'));
        $this->assertSame('eligible', $row()['status']);
        $this->assertDatabaseHas('resort_notifications', ['user_id' => $this->emp('finance')->id, 'type' => 'Employee Religion Updated']);
        $this->as('finance')->postJson(route('payroll.ramadan.ask-hr'), ['payroll_id' => $this->runId])->assertStatus(422);
        $set('hr', '0')->assertStatus(422);   // already recorded: changed on the profile only
    }

    public function test_a_leaver_is_paid_unused_annual_leave_of_both_work_years()
    {
        $emp = $this->people['employee'];
        $annual = (int) DB::table('leave_categories')->where('resort_id', $this->resortId)->where('leave_type', 'Annual Leave')->value('id');
        DB::table('leave_categories')->where('id', $annual)->update(['carry_forward' => 0, 'carry_max' => null, 'earned_leave' => 0]);
        DB::table('employees')->where('id', $emp)->update(['joining_date' => '2025-03-01', 'created_at' => '2025-03-01']);
        DB::table('employees_leaves')->where('emp_id', $emp)->delete();
        $leave = fn ($from, $to, $days) => DB::table('employees_leaves')->insert(['resort_id' => $this->resortId, 'emp_id' => $emp, 'leave_category_id' => $annual,
            'from_date' => $from, 'to_date' => $to, 'total_days' => $days, 'status' => 'Approved', 'reason' => 'test']);
        $row = function (string $lastDay) use ($emp) {
            $e = \App\Models\Employee::find($emp);
            $e->setRelation('resignation', (object) ['last_working_day' => $lastDay, 'resignation_date' => $lastDay]);
            return collect((new FinalSettlementService)->getLeaveBalance($e, $this->resortId)['details'])->first(fn ($r) => stripos($r['leave_type'], 'annual') !== false);
        };
        $allocated = (float) \App\Helpers\Common::getEmployeeLeaveBalance($emp, $this->resortId, $annual)[$annual]['allocated'];

        Carbon::setTestNow('2026-12-31');
        $leave('2025-10-01', '2025-10-24', 20);
        $leave('2026-05-01', '2026-05-06', 5);
        $leave('2026-11-01', '2026-11-05', 4);   // dated after the last working day: not taken
        $r = $row('2026-08-31');
        $this->assertEqualsWithDelta($allocated - 20, $r['carried_days'], 0.01);
        $this->assertEqualsWithDelta(($allocated - 20) + $allocated / 2 - 5, $r['encashable_days'], 0.15, 'last year unused + this year so far');

        // A year later the first year's days have lapsed.
        Carbon::setTestNow('2027-12-31');
        $this->assertEqualsWithDelta($allocated - 9 + ($allocated - 20 > 9 ? 9 : $allocated - 20), $row('2027-08-31')['carried_days'], 0.01);
        Carbon::setTestNow();
    }

    /** Supervisors are app-only, so the Finance heads who run payroll must get the "Send for approval" button. */
    public function test_finance_heads_can_send_a_run_for_approval()
    {
        $may = fn ($login) => $this->as($login)->postJson(route('payroll.approval.status'), ['payroll_id' => $this->runId])->assertOk()->json('is_supervisor');
        $this->assertTrue($may('finance'));
        $this->assertTrue($may('finance.manager'));
        $this->assertFalse($may('hr'));
    }
}

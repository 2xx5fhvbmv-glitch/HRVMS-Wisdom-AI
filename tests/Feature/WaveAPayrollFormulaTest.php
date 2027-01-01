<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Helpers\StorageHelper;
use App\Http\Controllers\Resorts\Payroll\PayrollController;
use App\Models\EmployeeResignation;
use App\Models\Payroll;
use App\Models\PolicyValue;
use App\Models\ResortAdmin;
use App\Services\FinalSettlementService;
use App\Services\Payroll\PayrollChecks;
use App\Services\Payroll\StatutoryExports;
use App\Services\Policy\FormulaEngine;
use App\Services\Policy\PolicyResolver;
use App\Support\Demo\Demo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * People AI wave A: F2 formula engine, payroll rates / EWT brackets from policy (figures identical with no or equivalent
 * policies), pre-run hard checks, net-pay anomaly baseline, leave accrual formula, BML / MIRA EWT / MRPS exports and
 * the draft final settlement on exit clearance. Runs on a reset Demo ENV resort inside a rolled-back transaction.
 */
class WaveAPayrollFormulaTest extends TestCase
{
    use DatabaseTransactions;

    private int $resortId;

    protected function setUp(): void
    {
        parent::setUp();
        // Early in a month, sample punches still waiting for a zone review fall inside last month's run and rightly stop it.
        if (now()->day < 25) {
            $this->travelTo(now()->subMonthNoOverflow()->setDay(28)->setTime(10, 0));
        }
        config(['cache.default' => 'array', 'demo.enabled' => true, 'demo.password' => 'Demo#Pass2026', 'demo.resort_code' => 'DEMOTEST95',
            'demo.resort_email' => 'resort@demo.thewisdom.ai', 'demo.prefix' => 'DWA']);
        Demo::refresh();
        Storage::fake(config('settings.storage_driver'));
        (new \ReflectionClass(StorageHelper::class))->setStaticPropertyValue('cachedDisk', null);
        Mail::fake();
        Http::fake(['api.aladhan.com/*' => Http::response(['data' => ['hijri' => ['month' => ['number' => 3]]]])]);
        $this->artisan('demo:reset', ['--force' => true])->assertSuccessful();
        Demo::refresh();
        $this->resortId = Demo::resortId();
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);
        PolicyResolver::flush();
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class);
    }

    protected function tearDown(): void
    {
        PolicyResolver::flush();
        parent::tearDown();
    }

    private function policy(string $key, $value): void
    {
        // One tenant row per key: a second create() would tie on version and the older row would keep winning.
        PolicyValue::updateOrCreate(['resort_id' => $this->resortId, 'policy_key' => $key, 'scope_type' => 'tenant'], ['value' => $value]);
        PolicyResolver::flush();
    }

    private function signIn(string $login): void
    {
        auth('resort-admin')->logout();
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        $this->post(route('resort.login'), ['email' => "{$login}@demo.thewisdom.ai", 'password' => 'Demo#Pass2026'])->assertOk();
    }

    /** Recalculate a run through the real payroll calculation and return its saved figures per employee. */
    private function recalc(Payroll $run): array
    {
        Auth::guard('resort-admin')->setUser(ResortAdmin::where('email', 'finance@demo.thewisdom.ai')->firstOrFail());
        $this->assertTrue(app(PayrollController::class)->recalculateRun($run->fresh())['ok']);
        $figures = [];
        foreach (DB::table('payroll_reviews as pr')->join('payroll_deductions as pd', fn ($j) => $j->on('pd.payroll_id', '=', 'pr.payroll_id')->on('pd.employee_id', '=', 'pr.employee_id'))
            ->where('pr.payroll_id', $run->id)->get(['pr.employee_id', 'pr.earnings_overtime', 'pr.total_earnings', 'pr.net_salary', 'pd.pension', 'pd.ewt']) as $r) {
            $figures[$r->employee_id] = array_map('floatval', (array) $r);
        }
        return $figures;
    }

    private function draftRun(string $category = 'Permanent'): Payroll
    {
        $run = Payroll::where('resort_id', $this->resortId)->where('payroll_category', $category)->where('status', 'pending_approval')->firstOrFail();
        $run->update(['status' => 'draft']);
        return $run;
    }

    public function test_formula_engine_evaluates_only_whitelisted_input()
    {
        $this->assertSame(38.75, FormulaEngine::evaluate('ROUND(hourly_rate * multiplier * hours, 2)', ['hourly_rate' => 10.333, 'multiplier' => 1.25, 'hours' => 3]));
        $this->assertSame(10.0, FormulaEngine::evaluate('IF(a > 5, MAX(a, 10), MIN(a, 1))', ['a' => 7]));
        $this->assertSame(7.05, FormulaEngine::evaluate('ROUND_TO(a, 0.05)', ['a' => 7.0333]));
        foreach (['constant("PHP_VERSION")', 'a.foo', 'a.b()', '[1, 2]', '"x" ~ "y"', 'a matches "/x/"', 'b + 1', 'system("id")', 'max(1, 2)', ''] as $bad) {
            $this->assertNotNull(FormulaEngine::validate($bad, ['a']), $bad);
        }
        $this->assertNull(FormulaEngine::validate('a * 2 + 1', ['a']));
        try {
            FormulaEngine::evaluate('a / 0', ['a' => 1]);
            $this->fail('division by zero must not pass');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Division by zero', $e->getMessage());
        }

        // A stored formula policy is validated on save; a map policy checks each entry.
        $this->expectException(InvalidArgumentException::class);
        $this->policy('leave.accrual_formulas', ['1' => 'allocated_days / 2', '2' => 'constant("X")']);
    }

    public function test_payroll_figures_are_identical_with_no_or_equivalent_policies_and_follow_a_changed_one()
    {
        $run = $this->draftRun();
        $before = $this->recalc($run);
        $this->assertNotEmpty($before);

        // Formulas that restate the built-in rules, and the shared bracket table copied into the resort's own policy.
        $this->policy('payroll.ot_pay_formula', 'hourly_rate * multiplier * hours');
        $this->policy('payroll.pension_employee_formula', 'earned * (rate / 100)');
        $this->policy('payroll.ewt_brackets', DB::table('ewt_tax_brackets')->orderBy('min_salary')->get()
            ->map(fn ($b) => ['min' => (float) $b->min_salary, 'max' => $b->max_salary === null ? null : (float) $b->max_salary, 'rate' => (float) $b->tax_rate])->all());
        $same = $this->recalc($run);
        foreach ($before as $id => $row) {
            foreach ($row as $field => $value) {
                $this->assertEqualsWithDelta($value, $same[$id][$field], 0.001, "employee {$id} {$field}");
            }
        }

        // A different pension formula moves every pensioned employee's deduction by exactly 1.
        $this->policy('payroll.pension_employee_formula', 'earned * (rate / 100) + 1');
        $changed = $this->recalc($run);
        $pensioned = array_filter($before, fn ($r) => $r['pension'] > 0);
        $this->assertNotEmpty($pensioned, 'demo has local (pensioned) staff');
        foreach ($pensioned as $id => $row) {
            $this->assertEqualsWithDelta($row['pension'] + 1, $changed[$id]['pension'], 0.011);
        }
    }

    public function test_ewt_brackets_come_from_the_resorts_policy_when_set()
    {
        $shared = Common::calculateEWT(80000);
        $this->assertEqualsWithDelta($shared, Common::calculateEWT(80000, $this->resortId), 0.0001, 'no policy = shared table');
        $this->policy('payroll.ewt_brackets', [['min' => 0, 'max' => 10000, 'rate' => 0], ['min' => 10000, 'max' => null, 'rate' => 10]]);
        $this->assertEqualsWithDelta(1000.0, Common::calculateEWT(20000, $this->resortId), 0.0001);
        $this->assertEqualsWithDelta($shared, Common::calculateEWT(80000, $this->resortId + 1), 0.0001, 'other resorts keep the shared table');
    }

    public function test_send_for_approval_is_blocked_by_hard_checks_with_a_clear_list()
    {
        $run = $this->draftRun();
        $employeeId = (int) DB::table('payroll_employees')->where('payroll_id', $run->id)->value('employee_id');
        $empCode = DB::table('employees')->where('id', $employeeId)->value('Emp_id');
        DB::table('employees')->where('id', $employeeId)->update(['payment_mode' => 'Bank']);
        DB::table('employee_bank_details')->where('employee_id', $employeeId)->delete();
        // The demo run was seeded as pending_approval, so it already carries approval rows; a blocked send must add none.
        $pendingBefore = DB::table('payroll_approvals')->where('payroll_id', $run->id)->where('status', 'pending')->count();

        $this->signIn('finance');
        $res = $this->postJson(route('payroll.send.approval'), ['payroll_id' => $run->id])->assertStatus(422)->assertJson(['success' => false]);
        $this->assertTrue(collect($res->json('blockers'))->contains(fn ($line) => str_contains($line, $empCode) && str_contains($line, 'bank account')));
        $this->assertStringContainsString('Fix these before sending for approval', $res->json('message'));
        $this->assertSame('draft', $run->fresh()->status);
        $this->assertSame($pendingBefore, DB::table('payroll_approvals')->where('payroll_id', $run->id)->where('status', 'pending')->count());

        // Pending overtime in the period and a zero net pay are listed too.
        DB::table('employee_overtimes')->insert(['resort_id' => $this->resortId, 'Emp_id' => $employeeId, 'Shift_id' => 0, 'date' => $run->start_date,
            'start_time' => '18:00', 'end_time' => '20:00', 'total_time' => '02:00', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $lines = PayrollChecks::hardChecks($run, [$employeeId => ['Emp_id' => $empCode, 'review' => ['net_salary' => 0]]]);
        $this->assertTrue(collect($lines)->contains(fn ($l) => str_contains($l, 'zero or negative')));
        $this->assertTrue(collect($lines)->contains(fn ($l) => str_contains($l, 'pending approval')));

        // The policy switch turns the checks off: the run goes through as before.
        $this->policy('payroll.pre_run_hard_checks', false);
        $this->postJson(route('payroll.send.approval'), ['payroll_id' => $run->id])->assertOk()->assertJson(['success' => true]);
        $this->assertSame('pending_approval', $run->fresh()->status);
    }

    public function test_anomalies_flag_net_pay_far_from_the_employees_baseline()
    {
        $emp = DB::table('employees')->where('resort_id', $this->resortId)->first();
        $mk = function (string $start, string $end, string $status, float $net) use ($emp) {
            $id = DB::table('payroll')->insertGetId(['resort_id' => $this->resortId, 'payroll_category' => 'Permanent', 'start_date' => $start,
                'end_date' => $end, 'status' => $status, 'total_payroll' => $net, 'total_employees' => 1, 'draft_date' => $start, 'payment_date' => $end,
                'created_at' => now(), 'updated_at' => now()]);
            DB::table('payroll_reviews')->insert(['payroll_id' => $id, 'employee_id' => $emp->id, 'Emp_id' => $emp->Emp_id, 'net_salary' => $net,
                'created_at' => now(), 'updated_at' => now()]);
            return $id;
        };
        $mk('2001-01-01', '2001-01-31', 'locked', 1000);
        $mk('2001-02-01', '2001-02-28', 'locked', 1100);
        $mk('2001-03-01', '2001-03-31', 'approved', 900);
        $mk('2001-03-15', '2001-03-31', 'draft', 5000);   // a draft never counts towards the baseline
        $current = Payroll::find($mk('2001-04-01', '2001-04-30', 'draft', 1500));

        $rows = PayrollChecks::anomalies($current);
        $this->assertCount(1, $rows);
        $this->assertSame((int) $emp->id, $rows[0]['employee_id']);
        $this->assertEqualsWithDelta(1000.0, $rows[0]['baseline'], 0.001);
        $this->assertEqualsWithDelta(50.0, $rows[0]['deviation_pct'], 0.001);
        $this->assertSame(3, $rows[0]['runs']);

        $this->policy('payroll.anomaly_threshold_pct', 60);
        $this->assertSame([], PayrollChecks::anomalies($current));

        $this->signIn('finance');
        $this->getJson(route('payroll.anomalies', ['payroll_id' => $current->id]))->assertOk()->assertJsonPath('threshold', 60)->assertJsonCount(0, 'rows');
    }

    public function test_leave_accrual_formula_replaces_only_its_own_category()
    {
        $cats = DB::table('leave_categories')->where('resort_id', $this->resortId)->orderBy('id')->limit(2)->pluck('id');
        $this->assertCount(2, $cats);
        $joined = now()->subMonths(5)->subDays(3)->toDateString();
        $otherBefore = Common::prorateLeaveByJoiningDate(30, $joined, $cats[1]);

        $this->policy('leave.accrual_formulas', [(string) $cats[0] => 'MIN(allocated_days, allocated_days / 12 * months_worked) + 0.25']);
        $this->assertEqualsWithDelta(12.8, Common::prorateLeaveByJoiningDate(30, $joined, $cats[0]), 0.001); // 30/12×5 + 0.25 = 12.75 → 12.8
        $this->assertEquals($otherBefore, Common::prorateLeaveByJoiningDate(30, $joined, $cats[1]));
    }

    public function test_statutory_exports_need_an_approved_run_and_follow_the_column_policy()
    {
        $draft = $this->draftRun();
        try {
            StatutoryExports::build($draft, 'bml');
            $this->fail('a draft run must not export');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('approved or locked', $e->getMessage());
        }

        $locked = Payroll::where('resort_id', $this->resortId)->where('status', 'locked')->firstOrFail();
        [$headers, $rows] = StatutoryExports::build($locked, 'mrps');
        $this->assertSame(['ID / Passport No', 'Employee Name', 'Pensionable Wage (MVR)', 'Employee Contribution (MVR)', 'Employer Contribution (MVR)', 'Total Contribution (MVR)', 'Period'], $headers);
        foreach ($rows as $row) {
            $this->assertEqualsWithDelta($row[3] + $row[4], $row[5], 0.011, 'total = employee + employer');
            $this->assertEqualsWithDelta($row[3], $row[4], 0.011, 'employer rate 7 = employee rate 7');
        }

        $this->policy('payroll.export_columns_mira_ewt', ['emp_id', 'ewt_mvr', 'not_a_field']);
        [$headers, $rows] = StatutoryExports::build($locked, 'mira_ewt');
        $this->assertSame(['Employee ID', 'EWT Withheld (MVR)'], $headers, 'unknown columns are dropped');
        $this->assertSame(DB::table('payroll_reviews')->where('payroll_id', $locked->id)->count(), count($rows));

        $this->signIn('finance');
        $this->get(route('payroll.statutory.export', ['payroll_id' => $draft->id, 'format' => 'bml']))->assertStatus(422);
    }

    public function test_exit_clearance_completion_opens_one_draft_final_settlement_and_tells_hr()
    {
        $emp = DB::table('employees')->where('resort_id', $this->resortId)->where('status', 'Active')
            ->whereNotIn('id', DB::table('final_settlements')->pluck('employee_id'))->first();
        $resignation = EmployeeResignation::create(['resort_id' => $this->resortId, 'employee_id' => $emp->id, 'reason' => 1,
            'resignation_date' => now()->subMonth()->toDateString(), 'last_working_day' => now()->toDateString(), 'status' => 'Completed']);

        $settlement = (new FinalSettlementService())->createDraftOnClearance($resignation);
        $this->assertNotNull($settlement);
        $this->assertSame('draft', $settlement->status);
        $this->assertEqualsWithDelta((float) $settlement->total_earnings - (float) $settlement->total_deductions, (float) $settlement->net_pay, 0.011);
        $this->assertNull((new FinalSettlementService())->createDraftOnClearance($resignation), 'idempotent');
        $this->assertSame(1, DB::table('final_settlements')->where('employee_id', $emp->id)->count());
        $this->assertTrue(DB::table('resort_notifications')->where('resort_id', $this->resortId)->where('request_id', $settlement->id)
            ->where('message', 'like', '%draft final settlement%')->exists());

        $this->policy('payroll.final_settlement_auto_draft', false);
        DB::table('final_settlements')->where('id', $settlement->id)->delete();
        $this->assertNull((new FinalSettlementService())->createDraftOnClearance($resignation));
    }
}

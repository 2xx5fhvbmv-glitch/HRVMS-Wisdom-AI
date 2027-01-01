<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Http\Controllers\Resorts\Concerns\PredefinedReportActions;
use App\Jobs\GenerateAiInsight;
use App\Jobs\GenerateReportInsightsAi;
use App\Models\Employee;
use App\Models\Payroll;
use App\Models\ResortAdmin;
use App\Services\Ai\AiNarrative;
use App\Services\Payroll\PayrollCommentary;
use App\Services\People\WorkforceHealth;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Once;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/**
 * Wave C part 2a (Developer 6): payroll commentary, workforce health, "explain this report", relieving letter drafting.
 * Numbers are computed first, AI only rewords them; no AI inside a page GET; every AI endpoint faked.
 */
class WaveCAiPartTwoATest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation(); // also sets cache.default = array
        Mail::fake();
        Http::swap(new Factory());
        Http::fake([]);
        Http::preventStrayRequests();
        config([
            'services.openrouter.key'      => 'test-key',
            'services.openrouter.base_url' => 'https://openrouter.test/api/v1',
            'services.ai_report.url'       => 'http://ai-report.test/analyse',
        ]);
    }

    private function openRouterSays(array $json): void
    {
        Http::fake(['openrouter.test/*' => Http::response([
            'model'   => 'test/model',
            'choices' => [['message' => ['content' => json_encode($json)]]],
            'usage'   => ['prompt_tokens' => 100, 'completion_tokens' => 20, 'cost' => 0.0001],
        ])]);
    }

    /** A locked run (1000 each) and a draft run where one employee doubles: one anomaly. */
    private function payrollRuns(): Payroll
    {
        $a = $this->emp('employee');
        $b = $this->emp('hod.fnb');
        $run = function (string $status, string $from, string $to, array $nets) {
            $id = DB::table('payroll')->insertGetId(['resort_id' => $this->resortId, 'payroll_category' => 'Permanent', 'start_date' => $from,
                'end_date' => $to, 'total_payroll' => 0, 'total_employees' => count($nets), 'draft_date' => $from, 'payment_date' => $to,
                'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($nets as $empId => $net) {
                DB::table('payroll_reviews')->insert(['payroll_id' => $id, 'employee_id' => $empId,
                    'Emp_id' => Employee::find($empId)->Emp_id, 'net_salary' => $net, 'created_at' => now(), 'updated_at' => now()]);
            }
            return $id;
        };
        $run('locked', now()->subMonths(2)->startOfMonth()->toDateString(), now()->subMonths(2)->endOfMonth()->toDateString(), [$a->id => 1000, $b->id => 1000]);
        return Payroll::find($run('draft', now()->subMonth()->startOfMonth()->toDateString(), now()->subMonth()->endOfMonth()->toDateString(), [$a->id => 1000, $b->id => 2000]));
    }

    public function test_payroll_commentary_is_computed_in_the_request_and_ai_worded_once_the_job_stored_it()
    {
        Queue::fake();
        $this->as('hr');
        $payroll = $this->payrollRuns();

        $first = PayrollCommentary::forRun($payroll);
        $this->assertFalse($first['ai']);
        $this->assertSame(1, $first['facts']['anomaly_count']);
        $this->assertSame(50.0, $first['facts']['change_pct']);
        $this->assertStringContainsString('3,000.00 across 2 employees, +50% vs the previous run', $first['text']);
        Queue::assertPushed(GenerateAiInsight::class, 1);
        Http::assertNothingSent();

        // The Review step's anomaly endpoint (a GET) carries the same commentary and makes no AI call.
        $this->getJson(route('payroll.anomalies', $payroll->id))->assertOk()
            ->assertJsonPath('commentary.ai', false)->assertJsonPath('commentary.facts.anomaly_count', 1);
        Queue::assertPushed(GenerateAiInsight::class, 1); // same facts: no second job
        Http::assertNothingSent();

        // The job: names are never sent, only employee codes.
        $job = Queue::pushed(GenerateAiInsight::class)->first();
        $this->assertSame('payroll.commentary', $job->task);
        $this->assertStringNotContainsString((string) $this->emp('hod.fnb')->resortAdmin->first_name, $job->user);
        $this->assertStringContainsString((string) $this->emp('hod.fnb')->Emp_id, $job->user);
        $this->openRouterSays(['summary' => 'Net pay rose 50% against the previous run; one employee doubled and should be checked.', 'bullets' => ['Check ' . $this->emp('hod.fnb')->Emp_id]]);
        $job->handle();

        $second = PayrollCommentary::forRun($payroll);
        $this->assertTrue($second['ai']);
        $this->assertStringStartsWith('Net pay rose 50%', $second['text']);
        $this->assertSame(1, DB::table('ai_usage')->where('feature', 'payroll.commentary')->where('resort_id', $this->resortId)->where('cache_hit', 0)->count());
    }

    public function test_an_ai_answer_with_an_invented_number_is_thrown_away()
    {
        $this->assertTrue(AiNarrative::grounded('Total 53,590.66, up 3.2%', '{"total":53590.66,"change":3.2}'));
        $this->assertFalse(AiNarrative::grounded('Total 53,591', '{"total":53590.66}'));

        Queue::fake();
        $this->as('hr');
        $payroll = $this->payrollRuns();
        PayrollCommentary::forRun($payroll);
        $this->openRouterSays(['summary' => 'Net pay is 99,999 this month.', 'bullets' => []]);
        Queue::pushed(GenerateAiInsight::class)->first()->handle();

        $shown = PayrollCommentary::forRun($payroll);
        $this->assertFalse($shown['ai']);
        $this->assertStringNotContainsString('99,999', $shown['text']);
    }

    public function test_workforce_health_is_department_scoped_for_a_hod_and_gated_by_the_module()
    {
        Queue::fake();
        $hod = $this->emp('hod.fnb');
        $this->as('hod.fnb');
        $scoped = Common::getScopedDepartmentIds();
        $this->assertIsArray($scoped);

        $dept = WorkforceHealth::summary($this->resortId, $scoped);
        $expected = Employee::where('resort_id', $this->resortId)->whereIn('Dept_id', $scoped)->where('status', 'Active')
            ->where(fn ($q) => $q->whereNull('last_working_day')->orWhereDate('last_working_day', '>', now()->toDateString()))->count();
        $this->assertSame($expected, $dept['metrics']['headcount']);
        $whole = WorkforceHealth::summary($this->resortId, null);
        $this->assertGreaterThan($dept['metrics']['headcount'], $whole['metrics']['headcount']);
        $this->assertFalse($dept['ai']);
        $this->assertNotEmpty($dept['bullets']);
        Queue::assertPushed(GenerateAiInsight::class, fn ($j) => $j->task === 'people.workforce_health');
        Http::assertNothingSent();

        $moduleId = DB::table('modules')->where('module_name', 'People')->value('id');
        DB::table('resort_pagewise_permissions')->where('resort_id', $this->resortId)->where('Module_id', $moduleId)->delete();
        Once::flush();
        $this->assertNull(WorkforceHealth::summary($this->resortId, null));
    }

    public function test_explain_this_report_never_waits_on_the_ai_service()
    {
        Queue::fake();
        $this->as('hr');
        $report = new class {
            use PredefinedReportActions;
            public $resort;
            public function explain(bool $export = false): string
            {
                return $this->computeAiInsightsText('Headcount by Department', 'Active staff', ['Department', 'Staff'],
                    [['Department' => 'Kitchen', 'Staff' => '12'], ['Department' => 'Spa', 'Staff' => '3']], $export);
            }
        };
        $report->resort = ResortAdmin::where('email', 'hr@demo.thewisdom.ai')->first();

        $first = $report->explain();
        $this->assertStringContainsString('2 rows', $first);
        $this->assertStringContainsString('Staff: total 15', $first);
        $this->assertStringContainsString('being prepared', $first);
        $this->assertStringNotContainsString('being prepared', $report->explain(true)); // exports carry no "click again" note
        Queue::assertPushed(GenerateReportInsightsAi::class, 1);
        Http::assertNothingSent();

        Http::fake(['ai-report.test/*' => Http::response(['analysis' => 'Kitchen holds most staff in the provided JSON data.'])]);
        Queue::pushed(GenerateReportInsightsAi::class)->first()->handle();
        Http::assertSent(fn (Request $r) => $r->url() === 'http://ai-report.test/analyse' && $r->hasHeader('X-Internal-Key'));

        $this->assertSame('Kitchen holds most staff in the report data.', $report->explain());
        Queue::assertPushed(GenerateReportInsightsAi::class, 1);
        $this->assertSame(1, DB::table('ai_usage')->where('feature', 'ai_service.report_analysis')->where('status', 'ok')->count());
    }

    private function resignation(): array
    {
        $emp = $this->emp('employee');
        $id = DB::table('employee_resignation')->insertGetId(['resort_id' => $this->resortId, 'employee_id' => $emp->id, 'reason' => 0,
            'resignation_date' => now()->subMonth()->toDateString(), 'last_working_day' => now()->addDays(5)->toDateString(),
            'status' => 'Approved', 'created_at' => now(), 'updated_at' => now()]);
        return [$emp, $id];
    }

    public function test_draft_letter_merges_facts_first_and_keeps_ai_wording_only_when_every_fact_survives()
    {
        $this->as('hr');
        [$emp, $id] = $this->resignation();
        $name = (string) $emp->resortAdmin->full_name;
        $lwd = now()->addDays(5)->format('d M Y');
        $url = route('people.exit-clearance.draft-letter', base64_encode($id));

        // AI drops the last working day: the merged letter is returned instead.
        $this->openRouterSays(['html' => "<p>Dear colleague, {$name} ({$emp->Emp_id}) is relieved.</p>"]);
        $this->postJson($url)->assertOk()->assertJsonPath('ai', false)
            ->assertJson(fn ($j) => $j->where('html', fn ($h) => str_contains($h, $name) && str_contains($h, $lwd))->etc());

        // Another resort's resignation is never reachable.
        $foreign = DB::table('employee_resignation')->where('resort_id', '!=', $this->resortId)->value('id');
        if ($foreign) {
            $this->postJson(route('people.exit-clearance.draft-letter', base64_encode($foreign)))->assertNotFound();
        }

        // HR edits and sends through the existing certificate flow (letterhead PDF + email).
        $this->postJson(route('people.exit-clearance.employement-certificate', base64_encode($id)), ['letter_content' => "<p>Edited letter for {$name}.</p><script>x</script>"])
            ->assertOk()->assertJsonPath('success', true);
        $this->assertSame('yes', DB::table('employee_resignation')->where('id', $id)->value('certificate_issue'));
    }

    public function test_draft_letter_uses_the_ai_wording_when_it_keeps_every_fact()
    {
        $this->as('hr');
        [$emp, $id] = $this->resignation();
        $name = (string) $emp->resortAdmin->full_name;
        $joined = $emp->joining_date ? \Carbon\Carbon::parse($emp->joining_date)->format('d M Y') : '';
        $lwd = now()->addDays(5)->format('d M Y');
        $this->openRouterSays(['html' => "<p>We confirm that {$name} ({$emp->Emp_id}) served with us from {$joined} until {$lwd}, and is relieved.</p>"]);

        $this->postJson(route('people.exit-clearance.draft-letter', base64_encode($id)))->assertOk()->assertJsonPath('ai', true);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'openrouter.test'));

        $this->as('employee'); // not HR: refused (403 from the controller, or the route permission gate)
        $this->assertContains($this->postJson(route('people.exit-clearance.draft-letter', base64_encode($id)))->status(), [302, 403]);
    }
}

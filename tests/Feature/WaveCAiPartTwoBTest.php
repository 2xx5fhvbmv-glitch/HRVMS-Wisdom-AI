<?php

namespace Tests\Feature;

use App\Http\Controllers\Resorts\People\Compliances\ComplianceController;
use App\Models\Compliance;
use App\Models\Employee;
use App\Models\ResortAdmin;
use App\Services\Compliance\RiskScore;
use App\Services\Support\HrTickets;
use App\Services\Support\TicketAi;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/**
 * Wave C part 2b: compliance AI over Laravel Http (fakeable, cached across nightly runs), deterministic compliance risk
 * score + queued "top risks" summary, ticket triage (rules first, AI only when no rule decides), AI-chat handoff
 * summary, HR triage override, mobile ticket download.
 */
class WaveCAiPartTwoBTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Mail::fake();
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);
        Http::swap(new Factory());
        Http::fake([]);
        Http::preventStrayRequests();
        config([
            'services.ai_service.url' => 'http://ai.test',
            'services.wisdom_ai.internal_key' => 'internal-test',
            'services.openrouter.key' => 'test-key',
            'services.openrouter.base_url' => 'https://openrouter.test/api/v1',
        ]);
    }

    private function openRouterReplies(array $json): void
    {
        Http::fake(['openrouter.test/*' => Http::response(['choices' => [['message' => ['content' => json_encode($json)]]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5]])]);
    }

    private function breach(Employee $e, string $rule, string $severity, int $daysAgo, string $status = 'Pending'): Compliance
    {
        $row = Compliance::create(['resort_id' => $this->resortId, 'employee_id' => $e->id, 'module_name' => 'People', 'compliance_breached_name' => $rule,
            'description' => $rule . ' for test', 'reported_on' => now()->subDays($daysAgo), 'status' => 'Breached', 'severity_ai' => $severity, 'Dismissal_status' => $status]);
        return $row;
    }

    public function test_compliance_explain_goes_through_fakeable_http_and_is_reused_on_the_next_nightly_run()
    {
        Http::fake(['ai.test/compliance_explain' => Http::response(['severity' => 'High', 'description' => 'Plain words', 'remediation' => 'Fix it'])]);
        Auth::guard('resort-admin')->setUser(ResortAdmin::where('email', 'hr@demo.thewisdom.ai')->firstOrFail());
        $controller = new ComplianceController();
        $enrich = new \ReflectionMethod($controller, 'enrichComplianceWithAi');
        $employee = $this->emp('employee');

        $first = $this->breach($employee, 'Overtime Agreement Lacked', 'High', 0);
        $enrich->invoke($controller, $first, ['position' => 'Cook', 'overtime_logged_at' => now()->toDateString()]);
        $this->assertSame(['ready', 'Plain words', 'Fix it'], [$first->fresh()->ai_status, $first->fresh()->description_ai, $first->fresh()->remediation_ai]);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'http://ai.test/compliance_explain' && $r->hasHeader('X-Internal-Key', 'internal-test')
            && $r['rule_name'] === 'Overtime Agreement Lacked');

        // Next night: same breach re-detected (new row, today's date in the context) — the stored explanation, no AI call.
        $this->travel(1)->days();
        $second = $this->breach($employee, 'Overtime Agreement Lacked', 'High', 0);
        $enrich->invoke($controller, $second, ['position' => 'Cook', 'overtime_logged_at' => now()->toDateString()]);
        $this->assertSame('Plain words', $second->fresh()->description_ai);
        Http::assertSentCount(1);
    }

    public function test_compliance_explain_failure_marks_the_row_failed()
    {
        Http::fake(['ai.test/compliance_explain' => Http::response('oops', 500)]);
        Auth::guard('resort-admin')->setUser(ResortAdmin::where('email', 'hr@demo.thewisdom.ai')->firstOrFail());
        $controller = new ComplianceController();
        $row = $this->breach($this->emp('employee'), 'TIN Requirement', 'Medium', 0);
        (new \ReflectionMethod($controller, 'enrichComplianceWithAi'))->invoke($controller, $row, []);
        $this->assertSame('failed', $row->fresh()->ai_status);
    }

    public function test_risk_score_weighs_severity_age_repeats_and_exposure()
    {
        $employee = $this->emp('employee');
        $old = $this->breach($employee, 'Expired Visa Documents', 'Critical', 30);
        $new = $this->breach($employee, 'TIN Requirement', 'Low', 0);
        // Closed once before (another day) → repeat factor 1.25.
        $closed = $this->breach($employee, 'TIN Requirement', 'Low', 40, 'Resolved');
        DB::table('compliances')->where('id', $closed->id)->update(['updated_at' => now()->subDays(20)]);

        $scores = RiskScore::score($this->resortId, collect([$old, $new]));
        // Critical 10 × (1 + 30/60) × 1 × exposure 1.5 = 22.5; Low 1 × 1 × 1.25 × 1.0 = 1.3 (rounded)
        $this->assertSame(22.5, $scores[$old->id]['score']);
        $this->assertSame(1.3, $scores[$new->id]['score']);
        $this->assertSame(1, $scores[$new->id]['repeats']);

        // Card: no AI in the request — computed bullets now, the AI phrasing is queued (sync queue runs it here).
        $this->openRouterReplies(['summary' => 'Fix Expired Visa Documents first.', 'bullets' => ['Expired Visa Documents — score 22.5']]);
        $rows = Compliance::whereIn('id', [$old->id, $new->id])->with(['employee.department', 'employee.resortAdmin'])->get();
        $card = RiskScore::card($this->resortId, $rows);
        $this->assertSame($old->id, $card['top']->first()->id);
        $this->assertFalse($card['summary']['ai']);
        $this->assertStringContainsString('22.5', $card['summary']['bullets'][0]);
        $again = RiskScore::card($this->resortId, $rows);   // the queued job stored the answer
        $this->assertTrue($again['summary']['ai']);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'openrouter.test') && !str_contains(json_encode($r->data()), $employee->Emp_id));
    }

    public function test_compliance_list_returns_the_risk_column()
    {
        $this->breach($this->emp('employee'), 'Expired Visa Documents', 'Critical', 5);
        $data = $this->as('hr')->getJson(route('people.compliance.list'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->json('data');
        $this->assertNotEmpty($data);
        $this->assertArrayHasKey('risk', $data[0]);
        $this->assertGreaterThan(0, max(array_column($data, 'risk')));
    }

    public function test_triage_uses_rules_first_and_ai_only_when_no_rule_decides()
    {
        $employee = $this->emp('employee');
        $id = HrTickets::create($employee, ['subject' => 'Payslip missing', 'description' => 'My November payslip is not there']);
        $t = json_decode(DB::table('hr_tickets')->where('id', $id)->value('triage'), true);
        $this->assertSame(['rule', 'Payroll', 'Payroll'], [$t['source'], $t['category'], $t['group']]);
        Http::assertNothingSent();

        $this->openRouterReplies(['category' => 'Other', 'priority' => 'urgent', 'group' => 'Made Up Team', 'reason' => 'Sounds serious']);
        $id2 = HrTickets::create($employee, ['subject' => 'Question about my manager', 'description' => 'I need to talk to someone privately']);
        $row = DB::table('hr_tickets')->find($id2);
        $t2 = json_decode($row->triage, true);
        $this->assertSame(['ai', 'Other', 'urgent', null], [$t2['source'], $t2['category'], $t2['priority'], $t2['group']]);   // invented group dropped
        $this->assertSame('open', $row->status);   // never auto-closed
        $this->assertSame('normal', $row->priority); // only a suggestion until HR saves it
        $this->assertSame(1, DB::table('ai_usage')->where('resort_id', $this->resortId)->where('feature', 'support.triage')->where('cache_hit', 0)->count());
    }

    public function test_hr_can_override_the_triage_and_staff_cannot()
    {
        $id = HrTickets::create($this->emp('employee'), ['subject' => 'Room AC broken', 'description' => 'AC not working']);
        $this->as('employee')->post(route('resort.hr_tickets.triage', $id), ['priority' => 'urgent'])->assertStatus(403);
        $this->as('hr')->post(route('resort.hr_tickets.triage', $id), ['priority' => 'high', 'assignee_group' => 'Accommodation', 'category' => 'Accommodation'])->assertRedirect();
        $row = DB::table('hr_tickets')->find($id);
        $this->assertSame(['high', 'Accommodation', 'open'], [$row->priority, $row->assignee_group, $row->status]);
    }

    public function test_handoff_summary_only_when_shared_and_cached_by_transcript_hash()
    {
        $employee = $this->emp('employee');
        $transcript = "Role: Cook\nResort: Demo\n\nUser: How many annual leave days do I have?\nWisdom AI: You have 12 days.\nUser: Can I carry them to next year?";
        $computed = TicketAi::computedSummary($transcript);
        $this->assertSame(['How many annual leave days do I have?', 'You have 12 days.', 'Can I carry them to next year?'],
            [$computed['question'], $computed['answered'], $computed['unresolved']]);

        // Not shared → nothing attached, no AI.
        $plain = HrTickets::create($employee, ['subject' => 'Leave carry over', 'description' => 'Carry over question']);
        $this->assertNull(DB::table('hr_tickets')->where('id', $plain)->value('ai_handoff_summary'));

        $this->openRouterReplies(['question' => 'Leave balance and carry-over.', 'answered' => 'AI said 12 days left.', 'unresolved' => 'Whether days carry over.']);
        $id = HrTickets::create($employee, ['subject' => 'Leave carry over', 'description' => 'see chat', 'ai_transcript' => $transcript]);
        $summary = json_decode(DB::table('hr_tickets')->where('id', $id)->value('ai_handoff_summary'), true);
        $this->assertTrue($summary['ai']);
        $this->assertSame('Whether days carry over.', $summary['unresolved']);

        // Same transcript again (e.g. the onboarding concierge reusing handoffSummary) → cache hit, no new call.
        $calls = count(Http::recorded());
        TicketAi::handoffSummary($this->resortId, $transcript);
        $this->assertSame($calls, count(Http::recorded()));
    }

    public function test_mobile_ticket_download_is_owner_only()
    {
        $owner = $this->emp('employee');
        $path = 'wave-c-test/' . Str::random(6) . '.pdf';
        \App\Helpers\StorageHelper::put($path, 'PDFDATA');
        // Parent_File_ID is a real FK to filemangement_systems: file it under one of the resort's folders.
        $folderId = DB::table('filemangement_systems')->where('resort_id', $this->resortId)->value('id');
        $this->assertNotNull($folderId, 'demo resort has a file-management folder');
        $fileId = DB::table('child_file_management')->insertGetId(['resort_id' => $this->resortId, 'Parent_File_ID' => $folderId, 'File_Name' => 'ticket.pdf',
            'File_Type' => 'pdf', 'File_Size' => 0.01, 'File_Path' => $path, 'File_Extension' => 'pdf', 'unique_id' => Str::random(10), 'created_at' => now(), 'updated_at' => now()]);
        $reqId = DB::table('leave_travel_requests')->insertGetId(['resort_id' => $this->resortId, 'employee_id' => $owner->id, 'kind' => 'ticket', 'direction' => 'departure',
            'travel_date' => now()->addDays(3)->toDateString(), 'status' => 'booked', 'ticket_file_id' => $fileId, 'created_at' => now(), 'updated_at' => now()]);

        Passport::actingAs(ResortAdmin::findOrFail($owner->Admin_Parent_id), [], 'api');
        $res = $this->get("/api/leave/travel-requests/{$reqId}/ticket")->assertOk();
        $this->assertSame('PDFDATA', $res->streamedContent());

        $this->app['auth']->forgetGuards();
        $other = Employee::where('resort_id', $this->resortId)->where('id', '!=', $owner->id)->whereNotNull('Admin_Parent_id')->firstOrFail();
        Passport::actingAs(ResortAdmin::findOrFail($other->Admin_Parent_id), [], 'api');
        $this->getJson("/api/leave/travel-requests/{$reqId}/ticket")->assertStatus(404);
    }
}

<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\EmployeeItineraries;
use App\Models\EmployeeLeave;
use App\Models\ResortAdmin;
use App\Services\LabelOverrides;
use App\Services\Policy\PolicyResolver;
use App\Services\Policy\RuleEngine;
use App\Services\Policy\StarterPacks;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/**
 * Wave D: policy admin + lineage, starter packs, dry-run simulator, advanced rules, per-tenant labels and the
 * onboarding concierge.
 */
class WaveDPolicyToolsTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();   // Storage::fake + Http::fake(['*' => ok])
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Mail::fake();
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);
        PolicyResolver::flush();
    }

    protected function tearDown(): void
    {
        PolicyResolver::flush();
        parent::tearDown();
    }

    private function api(string $login): void
    {
        $this->app['auth']->forgetGuards();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        Passport::actingAs(ResortAdmin::where('email', "{$login}@demo.thewisdom.ai")->firstOrFail(), [], 'api');
    }

    public function test_policy_values_are_validated_versioned_audited_and_show_in_the_lineage()
    {
        $employee = $this->emp('employee');
        $save = fn (array $in) => $this->as('hr')->postJson(route('resort.policy-tools.values.save'), $in);

        $save(['policy_key' => 'payroll.ot_pay_formula', 'scope_type' => 'tenant', 'value' => 'system("ls")'])->assertStatus(422)->assertJsonValidationErrors('value');
        $save(['policy_key' => 'payroll.ot_multiplier_normal', 'scope_type' => 'tenant', 'value' => 'abc'])->assertStatus(422);
        $save(['policy_key' => 'payroll.ot_multiplier_normal', 'scope_type' => 'department', 'scope_id' => 999999, 'value' => 2])->assertStatus(422)->assertJsonValidationErrors('scope_id');
        $save(['policy_key' => 'nope.key', 'scope_type' => 'tenant', 'value' => 1])->assertStatus(422);
        $save(['policy_key' => 'payroll.ot_multiplier_normal', 'scope_type' => 'tenant', 'value' => 2, 'effective_from' => 'not-a-date'])
            ->assertStatus(422)->assertJsonValidationErrors('effective_from');
        $save(['policy_key' => 'payroll.ot_multiplier_normal', 'scope_type' => 'tenant', 'value' => 2, 'effective_from' => '2027-02-01', 'effective_to' => '2027-01-01'])
            ->assertStatus(422)->assertJsonValidationErrors('effective_to');

        $save(['policy_key' => 'payroll.ot_multiplier_normal', 'scope_type' => 'rank', 'scope_id' => (string) $employee->rank, 'value' => '1.75'])->assertOk();
        $save(['policy_key' => 'payroll.ot_multiplier_normal', 'scope_type' => 'rank', 'scope_id' => (string) $employee->rank, 'value' => '1.8'])->assertOk();
        $this->assertSame([1, 2], DB::table('policy_values')->where('resort_id', $this->resortId)->where('policy_key', 'payroll.ot_multiplier_normal')
            ->orderBy('version')->pluck('version')->map(fn ($v) => (int) $v)->all());
        $save(['policy_key' => 'payroll.ot_pay_formula', 'scope_type' => 'tenant', 'value' => 'hourly_rate * hours * multiplier'])->assertOk();
        $this->assertSame(3, DB::table('policy_tool_audits')->where('resort_id', $this->resortId)->where('entity', 'policy_value')->where('action', 'create')->count());

        $row = collect($this->as('hr')->getJson(route('resort.policy-tools.lineage', ['employee_id' => $employee->id]))->assertOk()->json('data'))
            ->firstWhere('key', 'payroll.ot_multiplier_normal');
        $this->assertEquals(1.8, $row['value']);
        $this->assertSame('rank', $row['source']);
        $this->assertSame('default', $row['layers'][0]['scope_type']);
        $this->as('hr')->getJson(route('resort.policy-tools.lineage', ['employee_id' => $employee->id, 'date' => '31/01/2027']))
            ->assertStatus(422)->assertJsonValidationErrors('date');

        // Employment-type scope is resolved too.
        DB::table('policy_values')->insert(['resort_id' => $this->resortId, 'policy_key' => 'people.probation_months', 'scope_type' => 'employment_type',
            'scope_id' => (string) $employee->employment_type, 'value' => json_encode(6), 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        PolicyResolver::flush();
        $this->assertEquals(6, PolicyResolver::get('people.probation_months', $employee->fresh()));

        // Non-HR: no access; HR page renders for the HR head.
        $this->as('employee')->postJson(route('resort.policy-tools.values.save'), ['policy_key' => 'payroll.ot_multiplier_normal', 'value' => 2])->assertForbidden();
        $this->as('employee')->get(route('resort.policy-tools.index'))->assertForbidden();
        $this->as('hr')->get(route('resort.policy-tools.index'))->assertOk()->assertSee('Advanced Rules')->assertSee('payroll.ot_multiplier_normal');
    }

    public function test_starter_packs_preview_apply_and_never_overwrite_customised_values_unless_forced()
    {
        $this->assertSame([], array_values(array_filter(StarterPacks::plan($this->resortId, 'resort'), fn ($c) => $c['action'] !== 'unchanged')),
            'the Resort pack is today\'s state');

        $before = DB::table('policy_values')->where('resort_id', $this->resortId)->count();
        $this->artisan('policy:starter-pack', ['resort' => $this->resortId, 'pack' => 'construction', '--dry-run' => true])->assertExitCode(0);
        $this->assertSame($before, DB::table('policy_values')->where('resort_id', $this->resortId)->count(), 'dry run saves nothing');

        // A value the resort customised is skipped, then overwritten only with force.
        DB::table('policy_values')->insert(['resort_id' => $this->resortId, 'policy_key' => 'people.probation_months', 'scope_type' => 'tenant',
            'value' => json_encode(4), 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        PolicyResolver::flush();
        $plan = collect(StarterPacks::apply($this->resortId, 'banking'));
        $this->assertSame('skip', $plan->firstWhere('item', 'people.probation_months')['action']);
        PolicyResolver::flush();
        $this->assertEquals(4, PolicyResolver::get('people.probation_months', null, null, $this->resortId));
        $this->assertSame([['ranks' => [], 'min_tenure_months' => 0, 'days' => 30], ['ranks' => [1, 2, 4], 'min_tenure_months' => 0, 'days' => 60]],
            PolicyResolver::get('people.notice_period_rules', null, null, $this->resortId));
        $this->assertTrue(DB::table('policy_tool_audits')->where('resort_id', $this->resortId)->where('entity', 'starter_pack')->where('entity_id', 'banking')->exists());

        StarterPacks::apply($this->resortId, 'banking', true);
        PolicyResolver::flush();
        $this->assertEquals(6, PolicyResolver::get('people.probation_months', null, null, $this->resortId));

        // Re-applying changes nothing more; leave categories are only added, never duplicated.
        $this->assertSame([], array_values(array_filter(StarterPacks::plan($this->resortId, 'banking'), fn ($c) => in_array($c['action'], ['add', 'overwrite', 'remove'], true))));
        $this->assertSame(1, DB::table('leave_categories')->where('resort_id', $this->resortId)->where('leave_type', 'Annual Leave')->count());
    }

    public function test_simulator_returns_a_before_after_diff_and_never_persists()
    {
        $employee = $this->emp('employee');
        $values = DB::table('policy_values')->where('resort_id', $this->resortId)->count();
        $chains = DB::table('approval_chains')->where('resort_id', $this->resortId)->count();

        $this->api('hr');
        $data = $this->postJson('/api/policies/simulate', [
            'drafts' => [['policy_key' => 'payroll.pension_employee_rate', 'scope_type' => 'tenant', 'value' => 10],
                ['policy_key' => 'people.notice_period_rules', 'scope_type' => 'tenant', 'value' => [['ranks' => [], 'min_tenure_months' => 0, 'days' => 30]]]],
            'chain' => ['mode' => 'steps', 'steps' => [['approver_type' => 'reporting_manager'], ['approver_type' => 'hr_department']]],
            'employee_ids' => [$employee->id],
        ])->assertOk()->json('data');

        $this->assertFalse($data['persisted']);
        $row = $data['employees'][0];
        $this->assertSame($employee->id, $row['employee_id']);
        if ((float) $employee->basic_salary > 0) {
            $this->assertEqualsWithDelta((float) $employee->basic_salary * 0.10, $row['after']['pension_employee'], 0.01);
        }
        $this->assertNotNull($row['after']['notice_last_working_day']);
        $this->assertArrayHasKey('notice_last_working_day', $row['changes']);
        $this->assertSame($values, DB::table('policy_values')->where('resort_id', $this->resortId)->count());
        $this->assertSame($chains, DB::table('approval_chains')->where('resort_id', $this->resortId)->count());
        $this->assertEquals(7, PolicyResolver::get('payroll.pension_employee_rate', null, null, $this->resortId));

        $this->api('hr');
        $this->postJson('/api/policies/simulate', ['drafts' => [['policy_key' => 'payroll.ot_pay_formula', 'value' => 'evil()']]])->assertStatus(422);
        $this->api('employee');
        $this->postJson('/api/policies/simulate', ['drafts' => []])->assertForbidden();
    }

    public function test_rules_block_leave_raise_tasks_and_validate_fields_with_limits()
    {
        $employee = $this->emp('employee');
        $hr = Common::FindResortHR($this->resortId);
        $this->as('hr')->postJson(route('resort.policy-tools.rules.save'), ['name' => 'No long leave', 'event' => 'leave_applied',
            'condition' => 'leave_days > 20', 'actions' => json_encode([['type' => 'block', 'message' => 'At most 20 days at once.']])])->assertOk();
        $this->as('hr')->postJson(route('resort.policy-tools.rules.save'), ['name' => 'Long leave check', 'event' => 'leave_applied',
            'condition' => 'leave_days >= 10', 'actions' => json_encode([['type' => 'create_task', 'assign_to' => 'hr_head', 'message' => 'Check {name} leave']])])->assertOk();

        // Refused: a field the event doesn't have, a block outside leave, unknown action.
        $this->as('hr')->postJson(route('resort.policy-tools.rules.save'), ['name' => 'x', 'event' => 'employee_created', 'condition' => 'leave_days > 1',
            'actions' => json_encode([['type' => 'notify', 'to' => 'hr_head', 'message' => 'x']])])->assertStatus(422)->assertJsonValidationErrors('condition');
        $this->as('hr')->postJson(route('resort.policy-tools.rules.save'), ['name' => 'x', 'event' => 'employee_created',
            'actions' => json_encode([['type' => 'block', 'message' => 'x']])])->assertStatus(422);
        $this->as('hr')->postJson(route('resort.policy-tools.rules.save'), ['name' => 'x', 'event' => 'employee_created',
            'actions' => json_encode([['type' => 'delete_everything']])])->assertStatus(422);
        $this->as('employee')->postJson(route('resort.policy-tools.rules.save'), ['name' => 'x', 'event' => 'employee_created',
            'actions' => json_encode([['type' => 'notify', 'to' => 'hr_head', 'message' => 'x']])])->assertForbidden();

        $category = (int) (DB::table('leave_categories')->where('resort_id', $this->resortId)->value('id') ?? DB::table('leave_categories')->value('id'));
        $leave = fn (int $days) => EmployeeLeave::create(['resort_id' => $this->resortId, 'emp_id' => $employee->id, 'leave_category_id' => $category,
            'from_date' => now()->addDays(5)->toDateString(), 'to_date' => now()->addDays(4 + $days)->toDateString(), 'total_days' => $days,
            'duration' => 'Full', 'reason' => 'Trip', 'status' => 'Pending']);
        // Console / queue / import (no HTTP route): rules never fire, nothing is blocked. (Reset the request the
        // HTTP calls above left behind.)
        $this->app->instance('request', \Illuminate\Http\Request::create('/'));
        $tasksBefore = DB::table('tasks')->count();
        $imported = $leave(25);
        $this->assertNotNull($imported->id, 'a console-created leave is not blocked');
        $this->assertFalse(DB::table('automation_rule_runs')->where('subject_key', 'leave:' . $imported->id)->exists());
        $this->assertSame($tasksBefore, DB::table('tasks')->count());

        // A user action (request with a matched route).
        $req = \Illuminate\Http\Request::create('/api/leave/apply', 'POST');
        $req->setRouteResolver(fn () => (new \Illuminate\Routing\Route('POST', 'api/leave/apply', []))->bind($req));
        $this->app->instance('request', $req);
        try {
            $leave(25);
            $this->fail('the block rule should refuse a 25-day leave');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('At most 20 days', $e->getMessage());
        }
        $ok = $leave(12);
        $this->assertTrue(DB::table('tasks')->where('assigned_to', $hr->id)->where('title', 'like', 'Check % leave')->exists());
        $this->assertTrue(DB::table('automation_rule_runs')->where('subject_key', 'leave:' . $ok->id)->exists());
        $this->assertTrue(DB::table('policy_tool_audits')->where('resort_id', $this->resortId)->where('entity', 'rule')->where('action', 'create')->exists());

        // Daily document-expiring events fire once per document + expiry date (the command calls the engine directly,
        // so it works without a request).
        $this->app->instance('request', \Illuminate\Http\Request::create('/'));
        DB::table('employees')->where('id', $employee->id)->update(['status' => 'Active', 'visa_expiry_date' => now()->addDays(20)->toDateString()]);
        RuleEngine::save($this->resortId, ['name' => 'Visa soon', 'event' => 'document_expiring', 'condition' => 'is_visa and days_to_expiry <= 30',
            'actions' => [['type' => 'create_task', 'assign_to' => 'hr_head', 'message' => 'Renew visa for {name}']]]);
        RuleEngine::daily();
        RuleEngine::daily();
        $this->assertSame(1, DB::table('automation_rule_runs')->where('event', 'document_expiring')->where('employee_id', $employee->id)->count());
    }

    public function test_label_overrides_rename_menu_pages_and_ranks_per_resort_only()
    {
        $page = DB::table('module_pages')->where('internal_route', 'resort.tasks.index')->value('id');
        $this->as('hr')->postJson(route('resort.policy-tools.labels.save'), ['kind' => 'page', 'ref' => $page, 'label' => 'To-dos'])->assertOk();
        $this->as('hr')->postJson(route('resort.policy-tools.labels.save'), ['kind' => 'rank', 'ref' => 6, 'label' => 'Crew'])->assertOk();
        $this->as('hr')->postJson(route('resort.policy-tools.labels.save'), ['kind' => 'rank', 'ref' => 99, 'label' => 'X'])->assertStatus(422);

        $menu = collect(Common::visibleResortMenu(ResortAdmin::where('email', 'employee@demo.thewisdom.ai')->firstOrFail()))->flatMap(fn ($m) => $m['submenu']);
        $this->assertSame('To-dos', $menu->firstWhere('Page_id', $page)['PageName']);
        $this->assertSame('Crew', LabelOverrides::rank($this->resortId, 6));
        $this->assertSame('LINE WORKERS', config('settings.Position_Rank')['6'], 'code-facing rank labels never change');
        $other = (int) DB::table('resorts')->where('id', '!=', $this->resortId)->value('id');
        $this->assertSame('LINE WORKERS', LabelOverrides::rank($other, 6));

        $this->api('employee');
        $this->getJson('/api/labels')->assertOk()->assertJsonPath('data.ranks.6', 'Crew');

        // Clearing returns the default.
        $this->as('hr')->postJson(route('resort.policy-tools.labels.save'), ['kind' => 'rank', 'ref' => 6, 'label' => ''])->assertOk();
        $this->assertSame('LINE WORKERS', LabelOverrides::rank($this->resortId, 6));
    }

    public function test_onboarding_concierge_answers_from_the_pack_and_falls_back_to_hr()
    {
        $employee = $this->emp('employee');
        $this->api('employee');
        $this->postJson('/api/on-boarding/concierge', ['question' => 'When do I arrive?'])->assertNotFound();

        EmployeeItineraries::create(['resort_id' => $this->resortId, 'employee_id' => $employee->id, 'template_id' => 1, 'greeting_message' => 'Hi',
            'arrival_date' => now()->addDays(5)->toDateString(), 'arrival_time' => '10:00', 'pickup_employee_id' => $this->emp('supervisor')->id,
            'accompany_medical_employee_id' => $this->emp('supervisor')->id, 'hotel_name' => 'Sea Inn', 'hotel_contact_no' => '1', 'booking_reference' => 'B',
            'hotel_address' => 'Male', 'medical_center_name' => 'ADK', 'medical_center_contact_no' => '1', 'medical_type' => 'T', 'approx_time' => '1h']);

        config(['services.openrouter.key' => 'test-key', 'services.openrouter.base_url' => 'https://openrouter.test/api/v1',
            'services.ai_service.url' => 'http://ai.test']);
        Http::swap(new \Illuminate\Http\Client\Factory());   // drop the demo organisation's catch-all fake
        Http::preventStrayRequests();
        Http::fake([
            '*/policies/search' => Http::response(['company_policy' => [['document' => 'Handbook', 'page' => 2, 'text' => 'Uniforms are issued on day one.']], 'law' => []]),
            '*/chat/completions' => Http::response(['choices' => [['message' => ['content' => '{"answered": true, "answer": "You stay at Sea Inn.", "used_policy": false}']]],
                'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 8]]),
        ]);
        $tasks = DB::table('tasks')->count();

        $this->api('employee');
        $this->postJson('/api/on-boarding/concierge', ['question' => 'Where do I stay?'])->assertOk()
            ->assertJsonPath('data.answered', true)->assertJsonPath('data.answer', 'You stay at Sea Inn.');
        $this->api('employee');
        $this->postJson('/api/on-boarding/concierge', ['question' => 'Where do I stay?'])->assertOk();
        Http::assertSentCount(3);   // 2 policy searches + 1 model call: the repeat came from the hash cache
        Http::assertSent(fn ($r) => str_contains($r->url(), 'chat/completions') && str_contains(json_encode($r->data()), 'Sea Inn'));
        // The repeat is logged too, as a cache hit (AiProcessingCache): one real call, one hit.
        $this->assertSame(1, DB::table('ai_usage')->where('feature', 'onboarding.concierge')->where('resort_id', $this->resortId)->where('status', 'ok')->where('cache_hit', 0)->count());
        $this->assertSame(1, DB::table('ai_usage')->where('feature', 'onboarding.concierge')->where('resort_id', $this->resortId)->where('cache_hit', 1)->count());

        // AI off: "please ask HR", nothing created.
        config(['services.openrouter.key' => '']);
        $this->api('employee');
        $res = $this->postJson('/api/on-boarding/concierge', ['question' => 'Can I bring my pet?'])->assertOk()->json('data');
        $this->assertFalse($res['answered']);
        $this->assertStringContainsString('Please ask HR', $res['answer']);
        $hrPhone = optional(Common::FindResortHR($this->resortId))->resortAdmin->personal_phone ?? null;
        if ($hrPhone) {
            $this->assertStringNotContainsString($hrPhone, $res['answer'], 'never the HR head\'s personal phone');
        }
        $this->assertSame($tasks, DB::table('tasks')->count());
        $this->assertTrue($res['can_send_to_hr']);
        $this->assertSame(0, DB::table('hr_tickets')->where('employee_id', $employee->id)->count(), 'nothing created without opt-in');

        // Opt-in: an HR ticket with the exchange as transcript and the computed handoff summary.
        \Illuminate\Support\Facades\Queue::fake();
        $this->api('employee');
        $id = $this->postJson('/api/on-boarding/concierge/send-to-hr', ['question' => 'Can I bring my pet?'])->assertCreated()->json('ticket_id');
        $ticket = DB::table('hr_tickets')->find($id);
        $this->assertSame($employee->id, (int) $ticket->employee_id);
        $this->assertStringContainsString('User: Can I bring my pet?', $ticket->ai_transcript);
        $this->assertStringContainsString('AI: ', $ticket->ai_transcript);
        $this->assertNotNull($ticket->ai_handoff_summary);
    }
}

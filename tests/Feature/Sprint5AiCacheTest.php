<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Jobs\GenerateBudgetRecommendations;
use App\Jobs\GenerateDashboardInsightsAi;
use App\Services\Ai\AiModels;
use App\Services\ResortDataSetup\SheetMapper;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/**
 * Sprint 5 (Developer 2): no AI inside a page GET (dashboard insight cards, Compare Budget), hash cache + ai_usage
 * at the remaining call sites (Resort Data Setup mapping). Every AI endpoint is faked — never a real call.
 */
class Sprint5AiCacheTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation(); // also sets cache.default = array
        Mail::fake();
        Http::swap(new Factory()); // drop the demo organisation's catch-all fake
        Http::fake([]);                 // record requests; each test stubs the endpoint it expects
        Http::preventStrayRequests();   // any other request throws: never a real AI call
        config([
            'services.ai_service.url'      => 'http://ai.test',
            'services.openrouter.key'      => 'test-key',
            'services.openrouter.base_url' => 'https://openrouter.test/api/v1',
        ]);
    }

    private function cards(): array
    {
        return [
            'occupancy' => ['title' => 'Occupancy', 'body' => '12 on leave today.'],
            'peak'      => ['title' => 'Peak', 'body' => 'March is the peak month.'],
        ];
    }

    public function test_dashboard_insights_never_call_ai_in_the_request_and_overlay_once_the_job_stored_it()
    {
        Queue::fake();
        $this->as('hr');

        // Page load 1: computed text as-is, one job queued, no HTTP call.
        $first = Common::enrichDashboardInsights($this->cards(), 'leave management', ['occupancy', 'peak']);
        $this->assertSame('12 on leave today.', $first['occupancy']['body']);
        $this->assertArrayHasKey('_ai_pending', $first);
        Queue::assertPushed(GenerateDashboardInsightsAi::class, 1);
        Http::assertNothingSent();

        // Page load 2 before the job ran: still no second job.
        Common::enrichDashboardInsights($this->cards(), 'leave management', ['occupancy', 'peak']);
        Queue::assertPushed(GenerateDashboardInsightsAi::class, 1);

        // The queued job calls the AI service and stores the answer.
        Http::fake(['ai.test/dashboard_insights' => Http::response(['cards' => [
            'occupancy' => ['body' => 'Leave is light this week.', 'recommendation' => 'Approve pending requests.'],
        ]])]);
        $job = Queue::pushed(GenerateDashboardInsightsAi::class)->first();
        $job->handle();
        Http::assertSent(fn (Request $r) => $r->url() === 'http://ai.test/dashboard_insights'
            && $r['domain'] === 'leave management' && $r->hasHeader('X-Internal-Key'));

        // The cached dashboard (with the marker) now shows the AI text; the marker never reaches the view.
        $shown = Common::applyDashboardAi($first);
        $this->assertArrayNotHasKey('_ai_pending', $shown);
        $this->assertSame('Leave is light this week.', $shown['occupancy']['body']);
        $this->assertSame('Approve pending requests.', $shown['occupancy']['recommendation']);
        $this->assertTrue($shown['occupancy']['ai']);
        $this->assertSame('March is the peak month.', $shown['peak']['body']);

        // A rebuild with the same numbers overlays straight from the cache: no new job, no new call.
        $again = Common::enrichDashboardInsights($this->cards(), 'leave management', ['occupancy', 'peak']);
        $this->assertArrayNotHasKey('_ai_pending', $again);
        $this->assertSame('Leave is light this week.', $again['occupancy']['body']);
        Queue::assertPushed(GenerateDashboardInsightsAi::class, 1);
        Http::assertSentCount(1);

        $this->assertSame(1, DB::table('ai_usage')->where('feature', 'ai_service.dashboard_insights')->where('provider', 'ai_service')
            ->where('status', 'ok')->where('resort_id', $this->resortId)->count());
    }

    public function test_dashboard_ai_failure_stores_nothing_and_keeps_the_computed_text()
    {
        Queue::fake();
        $this->as('hr');
        $first = Common::enrichDashboardInsights($this->cards(), 'payroll', ['occupancy', 'peak']);

        Http::fake(['ai.test/*' => Http::response('upstream down', 502)]);
        Queue::pushed(GenerateDashboardInsightsAi::class)->first()->handle();

        $shown = Common::applyDashboardAi($first);
        $this->assertSame('12 on leave today.', $shown['occupancy']['body']);
        $this->assertArrayNotHasKey('ai', $shown['occupancy']);
        $this->assertNull(Cache::get($first['_ai_pending']['key']));
        $this->assertSame(1, DB::table('ai_usage')->where('feature', 'ai_service.dashboard_insights')->where('status', 'error')->count());
    }

    public function test_ta_insights_use_their_own_endpoint_without_a_domain()
    {
        Queue::fake();
        $this->as('hr');
        Common::enrichDashboardInsights(['funnel' => ['title' => 'Funnel', 'body' => '3 hired.']], '', ['funnel'], 'ta_insights');
        Http::fake(['ai.test/ta_insights' => Http::response(['cards' => ['funnel' => ['body' => 'AI funnel.']]])]);
        Queue::pushed(GenerateDashboardInsightsAi::class)->first()->handle();
        Http::assertSent(fn (Request $r) => $r->url() === 'http://ai.test/ta_insights' && !isset($r['domain']));
    }

    public function test_compare_budget_queues_the_ai_instead_of_calling_it_and_the_job_stores_it()
    {
        $id = DB::table('manning_responses')->insertGetId([
            'resort_id' => $this->resortId, 'dept_id' => 1, 'year' => (int) date('Y'), 'status' => 'Pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $payload = ['department_name' => 'HR', 'currency' => 'USD', 'positions' => [
            ['position_id' => 5, 'position_title' => 'Clerk', 'current_headcount' => 2, 'current_total_basic_salary' => 900.0],
        ]];
        Http::fake(['ai.test/budget_recommendations' => Http::response(['recommendations' => [
            '5' => ['suggested_headcount' => 3, 'suggested_budget' => 1400, 'justification' => 'Peak season.'],
        ]])]);

        $out = (new GenerateBudgetRecommendations($id, $payload))->handle();

        $this->assertSame('ready', $out['status']);
        $row = DB::table('manning_responses')->find($id);
        $this->assertSame('ready', $row->ai_suggestions_status);
        $this->assertSame(3, json_decode($row->ai_suggestions, true)['5']['suggested_headcount']);
        Http::assertSent(fn (Request $r) => $r->url() === 'http://ai.test/budget_recommendations' && $r['positions'][0]['position_id'] === 5);
        $this->assertSame(1, DB::table('ai_usage')->where('feature', 'ai_service.budget_recommendations')->where('status', 'ok')->count());

        // A failed run keeps the previous suggestions and says so.
        Http::swap(new Factory());
        Http::fake(['*' => Http::response('down', 500)]);
        $failed = (new GenerateBudgetRecommendations($id, $payload))->handle();
        $this->assertSame('failed', $failed['status']);
        $this->assertSame(3, $failed['recommendations']['5']['suggested_headcount']);
    }

    public function test_data_setup_mapping_hash_cache_model_tier_and_usage()
    {
        config(['services.openrouter.tiers.fast' => 'test/fast-model']);
        $this->assertSame('test/fast-model', AiModels::for('data_setup.mapping'));
        Http::fake(['openrouter.test/*' => Http::response([
            'model'   => 'test/fast-model',
            'choices' => [['message' => ['content' => '{"type":"unknown","header_row":0,"columns":{}}']]],
            'usage'   => ['prompt_tokens' => 300, 'completion_tokens' => 20, 'total_tokens' => 320, 'cost' => 0.0001],
        ])]);
        // Only one labelled cell: no header fingerprint, so only the hash cache can save the second call.
        $rows = [['Sprint5 unique layout ' . uniqid(), ''], ['1', '2']];

        $first = SheetMapper::guess($rows, 'export.xlsx', $this->resortId);
        $second = SheetMapper::guess($rows, 'export.xlsx', $this->resortId);

        $this->assertNull($first['mapping']);
        $this->assertSame(320, $first['tokens']);
        $this->assertSame($first['error'], $second['error']);
        $this->assertSame(0, $second['tokens']); // stored answer, no call
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r['model'] === 'test/fast-model' && ($r['usage']['include'] ?? false) === true);

        $usage = DB::table('ai_usage')->where('feature', 'data_setup.mapping')->where('resort_id', $this->resortId)->orderBy('id')->get();
        $this->assertCount(2, $usage);
        $this->assertSame(300, (int) $usage[0]->prompt_tokens);
        $this->assertEquals(0.0001, (float) $usage[0]->cost_usd);
        $this->assertSame(0, (int) $usage[0]->cache_hit);
        $this->assertSame(1, (int) $usage[1]->cache_hit);
    }

    public function test_data_setup_mapping_failure_is_not_cached()
    {
        Http::fake(['openrouter.test/*' => Http::response('rate limited', 429)]);
        $rows = [['Sprint5 failing layout ' . uniqid(), ''], ['1', '2']];
        SheetMapper::guess($rows, 'export.xlsx', $this->resortId);
        SheetMapper::guess($rows, 'export.xlsx', $this->resortId);
        Http::assertSentCount(2);
        $this->assertSame(0, DB::table('ai_processing_cache')->where('resort_id', $this->resortId)->where('purpose', 'data_setup.mapping')->count());
    }
}

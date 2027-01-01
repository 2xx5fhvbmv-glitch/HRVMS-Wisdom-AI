<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Services\Ai\AiModels;
use App\Services\Ai\AiUsage;
use App\Services\AiProcessingCache;
use App\Services\Visa\OpenRouterDocExtractor;
use App\Services\Wisdom\OpenRouterClient;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Sprint 5: ai_usage (AiUsage), model tiering (AiModels), cache-hit logging, and the super-admin AI Usage report. */
class Sprint5AiUsageTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private const REPLY = ['model' => 'google/gemini-2.5-flash', 'choices' => [['message' => ['role' => 'assistant', 'content' => '{"Employee Name":"A"}']]],
        'usage' => ['prompt_tokens' => 1200, 'completion_tokens' => 40, 'cost' => 0.0021, 'prompt_tokens_details' => ['cached_tokens' => 900]]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        Mail::fake();
        Http::swap(new Factory()); // drop the demo organisation's catch-all fake
        Http::fake(['*' => Http::response(self::REPLY)]); // never a real AI call
        config(['services.openrouter.key' => 'test-key', 'services.openrouter.base_url' => 'https://openrouter.test/api/v1']);
    }

    private function rows(string $feature)
    {
        return DB::table('ai_usage')->where('resort_id', $this->resortId)->where('feature', $feature)->orderBy('id')->get();
    }

    public function test_record_writes_a_row_and_never_throws()
    {
        AiUsage::record(['resort_id' => $this->resortId, 'feature' => 't.one', 'provider' => 'openrouter', 'model' => 'm', 'prompt_tokens' => 5,
            'cost_usd' => 0.5, 'status' => 'error', 'user_id' => null]);
        $row = $this->rows('t.one')->first();
        $this->assertSame('error', $row->status);
        $this->assertSame(5, (int) $row->prompt_tokens);
        $this->assertEquals(0.5, $row->cost_usd);
        $this->assertSame(0, (int) $row->cache_hit);

        AiUsage::record(['feature' => ['not', 'a', 'string']]); // a bad call is logged, not thrown
        $this->assertSame([
            'model' => 'google/gemini-2.5-flash', 'prompt_tokens' => 1200, 'completion_tokens' => 40, 'cached_tokens' => 900, 'cost_usd' => 0.0021,
        ], AiUsage::fromOpenRouter(self::REPLY));
        $this->assertNull(AiUsage::fromOpenRouter([])['cost_usd']);
    }

    public function test_models_default_to_todays_models_until_a_tier_is_set()
    {
        config(['services.openrouter.model' => 'std/model', 'services.openrouter.vision_model' => 'vis/model', 'services.openrouter.tiers.fast' => null]);
        $this->assertSame('vis/model', AiModels::for('visa.extract'));
        $this->assertSame('std/model', AiModels::for('wisdom.chat'));
        $this->assertSame('std/model', AiModels::for('ta.applicant_summary')); // fast unset = the model used today
        $this->assertSame('std/model', AiModels::for('no.such.task'));

        config(['services.openrouter.tiers.fast' => 'small/model']);
        $this->assertSame('small/model', AiModels::for('ta.applicant_summary'));
        $this->assertSame('small/model', AiModels::for('data_setup.mapping'));
        $this->assertSame('std/model', AiModels::for('wisdom.chat'));
    }

    public function test_cache_hit_is_logged_with_zero_tokens_and_python_calls_are_logged_when_asked()
    {
        $usage = ['feature' => 'ai_service.extract_work_details', 'provider' => 'ai_service', 'record_call' => true];
        $fn = fn () => ['extracted_fields' => ['Visa No.' => 'V1']];
        AiProcessingCache::remember($this->resortId, 'visa.renewal.visa', 's5-bytes', $fn, null, $usage);
        AiProcessingCache::remember($this->resortId, 'visa.renewal.visa', 's5-bytes', $fn, null, $usage);
        AiProcessingCache::remember($this->resortId, 'visa.renewal.visa', 's5-bad', fn () => ['__error' => 'x'], null, $usage);

        $rows = $this->rows('ai_service.extract_work_details');
        $this->assertSame([[0, 'ok'], [1, 'ok'], [0, 'error']], $rows->map(fn ($r) => [(int) $r->cache_hit, $r->status])->all());
        $this->assertSame(0, (int) $rows[1]->prompt_tokens);
        $this->assertSame('ai_service', $rows[1]->provider);

        // Without $usage nothing is logged (unchanged behaviour for other callers).
        AiProcessingCache::remember($this->resortId, 'other', 's5-x', $fn);
        AiProcessingCache::remember($this->resortId, 'other', 's5-x', $fn);
        $this->assertSame(3, DB::table('ai_usage')->where('resort_id', $this->resortId)->count());
    }

    public function test_visa_extractor_logs_tokens_and_cost_and_a_cached_file_logs_a_hit()
    {
        $file = UploadedFile::fake()->createWithContent('xpat.pdf', '%PDF-1.4 sprint5');
        $usage = ['feature' => 'visa.extract', 'provider' => 'openrouter'];
        $read = fn () => AiProcessingCache::remember($this->resortId, 'visa.openrouter.xpat_sync', '%PDF-1.4 sprint5',
            fn () => (new OpenRouterDocExtractor())->extract($file, 'xpat_sync', $this->resortId), AiModels::for('visa.extract'), $usage);

        $this->assertSame('done', $read()['status']);
        $this->assertSame('done', $read()['status']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => ($r->data()['usage'] ?? null) === ['include' => true]);

        $rows = $this->rows('visa.extract');
        $this->assertCount(2, $rows);
        $this->assertSame([0, 1240, 900], [(int) $rows[0]->cache_hit, $rows[0]->prompt_tokens + $rows[0]->completion_tokens, (int) $rows[0]->cached_tokens]);
        $this->assertEquals(0.0021, $rows[0]->cost_usd);
        $this->assertSame([1, 0], [(int) $rows[1]->cache_hit, (int) $rows[1]->prompt_tokens]);
    }

    public function test_wisdom_chat_logs_one_row_per_question_with_cached_tokens()
    {
        Http::swap(new Factory());
        Http::fake(['*' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Hello']]]] + ['usage' => self::REPLY['usage']])]);
        $ctx = ['tier' => 'full', 'can_db' => true, 'can_payroll' => true, 'resort_id' => $this->resortId,
            'resort_name' => 'S5 Resort', 'user_name' => 'Zed', 'role_label' => 'HOD', 'today' => '2031-01-02'];
        $client = new OpenRouterClient();
        $this->assertSame('Hello', $client->chat($ctx, [['role' => 'user', 'content' => 'hi']])['reply']);

        $row = $this->rows('wisdom.chat')->sole();
        $this->assertSame([1200, 40, 900, 'ok'], [(int) $row->prompt_tokens, (int) $row->completion_tokens, (int) $row->cached_tokens, $row->status]);
        $this->assertSame(900, $client->usage['cached_tokens']); // wisdom_usage still reads this, unchanged

        config(['services.openrouter.key' => null]); // never reached the provider = no row
        $client->chat($ctx, [['role' => 'user', 'content' => 'hi']]);
        $this->assertCount(1, $this->rows('wisdom.chat'));
    }

    public function test_admin_report_shows_resort_totals_by_feature_for_the_chosen_month()
    {
        $resortName = DB::table('resorts')->where('id', $this->resortId)->value('resort_name');
        AiUsage::record(['resort_id' => $this->resortId, 'feature' => 's5.feature_a', 'provider' => 'openrouter', 'prompt_tokens' => 100, 'cost_usd' => 0.25, 'user_id' => null]);
        AiUsage::record(['resort_id' => $this->resortId, 'feature' => 's5.feature_a', 'provider' => 'openrouter', 'cache_hit' => true, 'user_id' => null]);
        DB::table('ai_usage')->insert(['resort_id' => $this->resortId, 'feature' => 's5.old_feature', 'provider' => 'openrouter', 'created_at' => '2020-01-15 10:00:00']);

        DB::table('admins')->insert(['first_name' => 'S', 'last_name' => 'A', 'email' => 's5-sa@wisdom.test', 'password' => Hash::make('x'),
            'status' => 'active', 'type' => 'super', 'allow_login' => 1, 'two_factor_confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs(Admin::where('email', 's5-sa@wisdom.test')->first(), 'admin');

        $this->get(route('admin.ai_usage.index'))->assertOk()
            ->assertSee($resortName)->assertSee('s5.feature_a')->assertSee('$0.2500')->assertDontSee('s5.old_feature');
        $this->get(route('admin.ai_usage.index', ['month' => '2020-01']))->assertOk()
            ->assertSee('s5.old_feature')->assertDontSee('s5.feature_a');
        $this->get(route('admin.ai_usage.index', ['month' => 'bogus']))->assertOk(); // falls back to this month
    }
}

<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\ResortAdmin;
use App\Services\AiProcessingCache;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Once;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** F5 (api.module gate, Common::moduleEnabled) and F7 (AiProcessingCache). */
class ModuleGateAndAiCacheTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private const OFF = 'This module is not enabled for your organization.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        Mail::fake();
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);
    }

    private function api(string $login): void
    {
        $this->app['auth']->forgetGuards();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        Passport::actingAs(ResortAdmin::where('email', "{$login}@demo.thewisdom.ai")->firstOrFail(), [], 'api');
    }

    private function moduleOff(string $name): void
    {
        $moduleId = DB::table('modules')->where('module_name', $name)->value('id');
        DB::table('resort_pagewise_permissions')->where('resort_id', $this->resortId)->where('Module_id', $moduleId)->delete();
        Once::flush(); // moduleEnabled() is memoised per request
    }

    public function test_module_enabled_follows_the_resorts_page_grants()
    {
        $this->assertTrue(Common::moduleEnabled($this->resortId, 'survey'));
        $this->assertTrue(Common::moduleEnabled($this->resortId, 'time-and-attendance'));
        $this->assertFalse(Common::moduleEnabled($this->resortId, 'no-such-module'));

        $this->moduleOff('Survey');
        $this->assertFalse(Common::moduleEnabled($this->resortId, 'survey'));
        $this->assertTrue(Common::moduleEnabled($this->resortId, 'leave'));
        $this->assertFalse(Common::moduleEnabled(0, 'survey'));
    }

    public function test_gated_api_route_is_refused_only_when_the_module_is_off()
    {
        $this->api('employee');
        $on = $this->getJson('/api/survey/survey-emp-dashboard');
        $this->assertNotSame(self::OFF, $on->json('message'));
        $this->assertNotSame(403, $on->status());

        $this->moduleOff('Survey');
        $this->api('employee');
        $this->getJson('/api/survey/survey-emp-dashboard')->assertStatus(403)->assertExactJson(['success' => false, 'status' => false, 'message' => self::OFF]); // ApiResultKeys mirrors success into status

        // Another module and an ungated self-service route are unaffected.
        $this->api('employee');
        $this->assertNotSame(self::OFF, $this->getJson('/api/learning/employee-learning-dashboard')->json('message'));
        $this->api('employee');
        $profile = $this->getJson('/api/resort/profile');
        $this->assertNotSame(403, $profile->status());
        $this->assertNotSame(self::OFF, $profile->json('message'));
    }

    public function test_leave_gate_covers_leave_routes_but_not_home_screen_birthdays()
    {
        $this->moduleOff('Leave');
        $this->api('employee');
        $this->getJson('/api/resort/leave-category')->assertStatus(403)->assertJson(['message' => self::OFF]);
        $this->api('employee');
        $this->getJson('/api/boarding/boarding-emp-dashboard')->assertStatus(403)->assertJson(['message' => self::OFF]);
        $this->api('employee');
        $this->assertNotSame(self::OFF, $this->getJson('/api/resort/upcoming-birthday-list')->json('message'));
    }

    public function test_ai_cache_hit_does_not_call_the_extractor_twice()
    {
        $calls = 0;
        $fn = function () use (&$calls) {
            $calls++;
            return ['status' => 'done', 'extracted_fields' => ['Visa No.' => 'V1']];
        };
        $first = AiProcessingCache::remember($this->resortId, 'visa.renewal.visa', 'pdf-bytes', $fn, 'test-model');
        $second = AiProcessingCache::remember($this->resortId, 'visa.renewal.visa', 'pdf-bytes', $fn);
        $this->assertSame(1, $calls);
        $this->assertSame($first, $second);
        $this->assertSame('test-model', DB::table('ai_processing_cache')->where('resort_id', $this->resortId)->value('model'));

        // Different purpose (doc type) or different bytes = a fresh call.
        AiProcessingCache::remember($this->resortId, 'visa.renewal.insurance', 'pdf-bytes', $fn);
        AiProcessingCache::remember($this->resortId, 'visa.renewal.visa', 'other-bytes', $fn);
        $this->assertSame(3, $calls);
    }

    public function test_ai_cache_never_stores_a_failure()
    {
        foreach ([['status' => 'error', 'message' => 'x'], ['__error' => 'curl'], ['success' => false], [], null] as $i => $bad) {
            $calls = 0;
            $fn = function () use (&$calls, $bad) { $calls++; return $bad; };
            AiProcessingCache::remember($this->resortId, "fail.{$i}", 'b', $fn);
            AiProcessingCache::remember($this->resortId, "fail.{$i}", 'b', $fn);
            $this->assertSame(2, $calls, "case {$i}");
        }
        $this->assertSame(0, DB::table('ai_processing_cache')->where('resort_id', $this->resortId)->where('purpose', 'like', 'fail.%')->count());
    }

    public function test_ai_cache_is_per_resort()
    {
        $other = (int) DB::table('resorts')->where('id', '!=', $this->resortId)->value('id');
        $calls = 0;
        $fn = function () use (&$calls) { $calls++; return ['status' => 'done', 'extracted_fields' => ['n' => $calls]]; };
        $mine = AiProcessingCache::remember($this->resortId, 'visa.openrouter.xpat_sync', 'same-file', $fn);
        $theirs = AiProcessingCache::remember($other, 'visa.openrouter.xpat_sync', 'same-file', $fn);
        $this->assertSame(2, $calls);
        $this->assertNotSame($mine, $theirs);
        // Leak 0: the other resort's row never answers for this resort.
        $this->assertSame($mine, AiProcessingCache::remember($this->resortId, 'visa.openrouter.xpat_sync', 'same-file', $fn));
        $this->assertSame(1, DB::table('ai_processing_cache')->where('resort_id', $this->resortId)->where('sha256', hash('sha256', 'same-file'))->count());
    }
}

<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\Admin;
use App\Models\ResortAdmin;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Once;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Client change requests, phase 3 (2026-12-21): industries (CR 7), Organization Configuration under People (CR 9), permission views (CR 10). */
class ClientCrPhase3Test extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware([VerifyCsrfToken::class, ThrottleRequests::class]);
        Mail::fake();
        Once::flush();
    }

    protected function tearDown(): void
    {
        Once::flush();
        parent::tearDown();
    }

    private function superAdmin(): static
    {
        DB::table('admins')->insert(['first_name' => 'T', 'last_name' => 'T', 'email' => 'cr3-test@wisdom.test', 'password' => Hash::make('x'),
            'status' => 'active', 'type' => 'super', 'allow_login' => 1, 'two_factor_confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        return $this->actingAs(Admin::where('email', 'cr3-test@wisdom.test')->first(), 'admin');
    }

    public function test_super_admin_manages_industries_and_an_industry_only_suggests_a_pack()
    {
        $this->assertSame(['Banking', 'Construction', 'Government', 'Hospitality', 'Retail & F&B'],
            DB::table('industries')->orderBy('name')->pluck('name')->all(), 'seeded from the old hard-coded packs');

        $this->superAdmin()->get(route('admin.industries.index'))->assertOk()->assertSee('Industries')->assertSee('Construction');
        $this->post(route('admin.industries.save'), ['name' => 'Healthcare', 'starter_pack' => 'banking', 'is_active' => 1])->assertRedirect();
        $id = (int) DB::table('industries')->where('name', 'Healthcare')->value('id');
        $this->assertSame('banking', DB::table('industries')->where('id', $id)->value('starter_pack'));
        $this->post(route('admin.industries.save', $id), ['name' => 'Healthcare & Clinics', 'starter_pack' => '', 'is_active' => 0])->assertRedirect();
        $this->assertEquals(['Healthcare & Clinics', null, 0], array_values((array) DB::table('industries')->where('id', $id)->first(['name', 'starter_pack', 'is_active'])));
        $this->post(route('admin.industries.save'), ['name' => 'Banking'])->assertSessionHasErrors('name');
        $this->post(route('admin.industries.save'), ['name' => 'X', 'starter_pack' => 'nope'])->assertSessionHasErrors('starter_pack');

        // Giving the client an industry changes nothing by itself; its pack is only pre-selected on the permissions page.
        $construction = (int) DB::table('industries')->where('name', 'Construction')->value('id');
        $before = DB::table('resort_pagewise_permissions')->where('resort_id', $this->resortId)->count();
        DB::table('resorts')->where('id', $this->resortId)->update(['industry_id' => $construction, 'is_hospitality' => 0]);
        $this->assertSame($before, DB::table('resort_pagewise_permissions')->where('resort_id', $this->resortId)->count());

        $html = $this->get(route('admin.resorts.edit_permissions', $this->resortId))->assertOk()
            ->assertSee('Non-hospitality')->assertSee('set up as <strong>non-hospitality</strong>', false)->getContent();
        $this->assertMatchesRegularExpression('/<option value="construction"\s+selected/', $html);

        $this->get(route('admin.resorts.edit', $this->resortId))->assertOk()->assertSee('Client Type')->assertSee('Industry')
            ->assertSee('<option value="' . $construction . '" selected', false);
    }

    public function test_organization_configuration_is_in_the_people_menu()
    {
        $people = (int) DB::table('modules')->where('module_name', 'People')->value('id');
        $row = DB::table('module_pages')->where('internal_route', 'resort.manning.index')->first();
        $this->assertSame('Organization Configuration', $row->page_name);
        $this->assertSame($people, (int) $row->Module_Id);

        // The demo org is built after the migration ran: give it the page the way the migration does for live resorts.
        DB::table('resort_pagewise_permissions')->insertOrIgnore(['resort_id' => $this->resortId, 'Module_id' => $people, 'page_permission_id' => $row->id,
            'created_at' => now(), 'updated_at' => now()]);
        Once::flush();
        $menu = collect(Common::visibleResortMenu(ResortAdmin::where('email', 'admin@demo.thewisdom.ai')->firstOrFail()));
        $this->assertContains('Organization Configuration', collect($menu->firstWhere('ModuleId', $people)['submenu'])->pluck('PageName')->all());

        $this->as('admin')->get(route('resort.manning.index'))->assertOk();
    }
}

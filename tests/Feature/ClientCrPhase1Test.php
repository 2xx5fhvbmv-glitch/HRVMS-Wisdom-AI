<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\EmployeeItineraries;
use App\Models\ResortAdmin;
use App\Services\OnboardingService;
use App\Services\Policy\PolicyResolver;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Once;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Client change requests, phase 1 (2026-12-21): module gate (CR 11), clinic step for hospitality only (CR 1), HR manager Verify & Confirm (CR 4). */
class ClientCrPhase1Test extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Mail::fake();
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);
        PolicyResolver::flush();
        Once::flush();
    }

    protected function tearDown(): void
    {
        PolicyResolver::flush();
        Once::flush();
        parent::tearDown();
    }

    private function switchOff(string $module): int
    {
        $id = (int) DB::table('modules')->where('module_name', $module)->value('id');
        DB::table('resort_pagewise_permissions')->where('resort_id', $this->resortId)->where('Module_id', $id)->delete();
        Once::flush();
        return $id;
    }

    public function test_switched_off_module_is_closed_to_everyone_and_hidden_from_the_menu()
    {
        $this->as('admin')->get(route('resort.budget.config'))->assertStatus(200);

        $wfp = $this->switchOff('Workforce Planning');
        $settings = $this->switchOff('Settings');   // Settings is never switched off, even when its rows are missing

        $this->as('admin')->get(route('resort.budget.config'))->assertStatus(403);
        $this->as('admin')->getJson(route('resort.budget.config'))->assertStatus(403);
        Once::flush();
        $this->as('hr')->get(route('resort.budget.config'))->assertStatus(403);

        // Organization set-up (divisions / departments / positions) lives under Settings and stays open.
        Once::flush();
        $this->as('admin')->get(route('resort.manning.index'))->assertStatus(200)->assertDontSee('WORKFORCE PLANNING');

        Once::flush();
        $menu = collect(Common::visibleResortMenu(ResortAdmin::where('email', 'admin@demo.thewisdom.ai')->firstOrFail()));
        $this->assertFalse($menu->contains('ModuleId', $wfp), 'the super login no longer sees a switched-off module');
        $this->assertTrue($menu->contains('ModuleId', $settings));

        // The data stays: switching off deletes nothing outside the permission rows.
        $this->assertGreaterThan(0, DB::table('resort_departments')->where('resort_id', $this->resortId)->count());
    }

    public function test_routes_resolve_to_their_module()
    {
        $wfp = (int) DB::table('modules')->where('module_name', 'Workforce Planning')->value('id');
        $this->assertSame($wfp, Common::routeModuleId('resort.budget.config'), 'a module_pages route');
        $this->assertSame((int) DB::table('module_pages')->where('internal_route', 'leave.apply')->value('Module_Id'),
            Common::routeModuleId('leave-applications.store'), 'a route mapped to a page in config/route_permissions');
        $this->assertNull(Common::routeModuleId('resort.master.hr_dashboard'), 'any-authenticated routes are not module-bound');
        $this->assertNull(Common::routeModuleId(null));
    }

    public function test_clinic_step_exists_for_hospitality_clients_only()
    {
        $clinic = $this->emp('supervisor');
        DB::table('employees')->where('id', $clinic->id)->update(['rank' => 12]);
        DB::table('resort_admins')->where('id', $clinic->Admin_Parent_id)->update(['status' => 'active']);
        DB::table('employees')->where('resort_id', $this->resortId)->where('rank', 12)->where('id', '<', $clinic->id)->update(['rank' => 6]);

        $this->assertSame(1, (int) DB::table('resorts')->where('id', $this->resortId)->value('is_hospitality'), 'existing clients default to hospitality');
        $this->assertSame($clinic->id, Common::findClinicStaff($this->resortId)?->id);

        DB::table('resorts')->where('id', $this->resortId)->update(['is_hospitality' => 0]);
        $this->assertNull(Common::findClinicStaff($this->resortId), 'non-hospitality: no clinic step on sick / maternity leave');
    }

    public function test_hr_manager_verifies_and_confirms_before_login_details_go_out()
    {
        $hire = $this->emp('employee');
        DB::table('employees')->where('id', $hire->id)->update(['residency_type' => 'local']);
        DB::table('resort_admins')->where('id', $hire->Admin_Parent_id)->update(['password' => null]);
        DB::table('policy_values')->insert(['resort_id' => $this->resortId, 'policy_key' => 'onboarding.readiness_checks', 'scope_type' => 'tenant',
            'scope_id' => null, 'value' => json_encode([]), 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        PolicyResolver::flush();
        $itinerary = EmployeeItineraries::create([
            'resort_id' => $this->resortId, 'employee_id' => $hire->id, 'template_id' => 1, 'greeting_message' => 'Hi',
            'arrival_date' => now()->addDays(5)->toDateString(), 'arrival_time' => '10:00',
            'pickup_employee_id' => $this->emp('supervisor')->id, 'accompany_medical_employee_id' => $this->emp('supervisor')->id,
            'hotel_name' => 'H', 'hotel_contact_no' => '1', 'booking_reference' => 'B', 'hotel_address' => 'A', 'medical_center_name' => 'M',
            'medical_center_contact_no' => '1', 'medical_type' => 'T', 'approx_time' => '1h',
        ]);
        $hire = $hire->fresh('resortAdmin');
        $this->assertTrue(OnboardingService::readiness($hire)['ready']);

        // Ready, but neither the profile button nor the bulk job may send before Verify & Confirm.
        $this->as('hr')->postJson(route('people.employee.send-credentials'), ['employee_id' => $hire->id])
            ->assertJson(['success' => false])->assertJsonFragment(['message' => 'Onboarding is ready; login details go out once an HR manager clicks Verify & Confirm on the onboarding screen.']);
        $this->assertEmpty(DB::table('resort_admins')->where('id', $hire->Admin_Parent_id)->value('password'));

        // Not an HR manager: refused.
        $this->as('employee')->postJson(route('people.onboarding.verifyCredentials'), ['employee_id' => $hire->id])->assertStatus(403);
        $this->as('hod.kitchen')->postJson(route('people.onboarding.verifyCredentials'), ['employee_id' => $hire->id])->assertStatus(403);
        $this->assertNull($itinerary->fresh()->credentials_verified_at);

        // HR manager: recorded and sent.
        $hrManager = $this->emp('hr.manager');
        $this->assertTrue(Common::isHrManager($hrManager));
        $this->as('hr.manager')->postJson(route('people.onboarding.verifyCredentials'), ['employee_id' => $hire->id])->assertJson(['success' => true]);
        $itinerary->refresh();
        $this->assertSame($hrManager->id, (int) $itinerary->credentials_verified_by);
        $this->assertNotNull($itinerary->credentials_verified_at);
        // (A demo login's password write is undone by the model, so success above is the proof the details were sent.)

        $this->as('hr')->get(route('people.onboarding.itinerary.viewDetails', base64_encode($itinerary->id)))->assertOk()
            ->assertSee('Verified & confirmed');
    }

    public function test_verify_refused_while_onboarding_is_not_ready()
    {
        $hire = $this->emp('employee');
        DB::table('employees')->where('id', $hire->id)->update(['residency_type' => 'local']);
        DB::table('assing_accommodations')->where('emp_id', $hire->id)->delete();   // bed check fails
        DB::table('resort_admins')->where('id', $hire->Admin_Parent_id)->update(['password' => null]);
        EmployeeItineraries::create([
            'resort_id' => $this->resortId, 'employee_id' => $hire->id, 'template_id' => 1, 'greeting_message' => 'Hi',
            'arrival_date' => now()->addDays(5)->toDateString(), 'arrival_time' => '10:00', 'pickup_employee_id' => $this->emp('supervisor')->id,
            'hotel_name' => 'H', 'hotel_contact_no' => '1', 'booking_reference' => 'B', 'hotel_address' => 'A', 'medical_center_name' => 'M',
            'medical_center_contact_no' => '1', 'medical_type' => 'T', 'approx_time' => '1h',
        ]);
        $this->as('hr.manager')->postJson(route('people.onboarding.verifyCredentials'), ['employee_id' => $hire->id])
            ->assertJson(['success' => false])->assertJsonFragment(['message' => 'Onboarding is not ready yet — finish the missing items first.']);
        $this->assertNull(DB::table('employee_itineraries')->where('employee_id', $hire->id)->value('credentials_verified_at'));
    }
}

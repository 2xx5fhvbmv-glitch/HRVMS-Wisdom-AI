<?php

namespace Tests\Feature;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Security audit run-5, web portal: salary exports, imports, exit clearance, compliance, appeals, emails, FX, small gates. */
class SecurityRound5WebTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Mail::fake();
    }

    public function test_u4_salary_increment_and_promotion_exports_are_hr_or_approver_only()
    {
        $this->as('manager');
        $this->getJson(route('people.salary-increment.employee.list'))->assertForbidden();
        $this->getJson(route('people.salary-increment.employee.grid-view'))->assertForbidden();
        $this->getJson(route('people.salary-increment.download', ['file' => 'pdf']))->assertForbidden();
        $this->getJson(route('people.salary-increment.view', 999999999))->assertForbidden();
        $this->get(route('promotion.history.export.pdf'))->assertForbidden();
        $this->get(route('promotion.history.export.excel'))->assertForbidden();

        // GM is an increment approver: the view modal is reachable (404 for a missing id, not 403).
        $this->as('gm')->getJson(route('people.salary-increment.view', 999999999))->assertNotFound();
        $this->as('hr')->getJson(route('people.salary-increment.view', 999999999))->assertNotFound();

        // Budget salary history: a line employee never; a HOD only for their own department.
        $hod = $this->emp('hod.kitchen');
        $outsider = \App\Models\Employee::where('resort_id', $this->resortId)->where('Dept_id', '!=', $hod->Dept_id)->firstOrFail();
        $this->as('employee')->getJson(route('employee.salaryincrement.get', ['employee_id' => $outsider->id]))->assertForbidden();
        $this->as('hod.kitchen')->getJson(route('employee.salaryincrement.get', ['employee_id' => $outsider->id]))->assertForbidden();
        $this->as('hod.kitchen')->getJson(route('employee.salaryincrement.get', ['employee_id' => $hod->id]))->assertOk();
    }

    public function test_w3_w5_w6_imports_exit_clearance_and_compliance_are_gated()
    {
        $this->as('manager');
        $this->get(route('resort.employee.importCasualIntern'))->assertForbidden();
        $this->get(route('resort.employee.downloadCasualInternTemplate'))->assertForbidden();
        $this->post(route('resort.employee.uploadCasualIntern'), [])->assertForbidden();
        $this->getJson(route('people.exit-clearance.get-status', ['resignation_id' => 1]))->assertForbidden();
        $this->postJson(route('people.exit-clearance.employement-certificate', base64_encode('1')))->assertForbidden();

        // Compliance: a position without the page gets nothing.
        $line = $this->emp('employee');
        DB::table('resort_interal_pages_permissions')->where('resort_id', $this->resortId)->where('position_id', $line->Position_id)->delete();
        $this->as('employee');
        foreach (['people.compliance.counts', 'people.compliance.list', 'people.compliance.download', 'people.compliance.Calendar'] as $name) {
            $this->getJson(route($name))->assertForbidden();
        }
    }

    public function test_w14_appeal_store_is_the_complainant_or_hr_and_checkin_create_needs_a_role()
    {
        $owner = $this->emp('employee');
        $gid = DB::table('grivance_submission_models')->insertGetId([
            'resort_id' => $this->resortId, 'Employee_id' => $owner->id, 'status' => 'resolved', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->as('manager')->postJson(route('GrievanceAndDisciplinery.Appeals.Store'), ['grievance_id' => $gid, 'reason' => 'x'])->assertForbidden();
        $this->assertSame(0, DB::table('grievance_appeals')->where('grievance_id', $gid)->count());
        $this->as('employee')->postJson(route('GrievanceAndDisciplinery.Appeals.Store'), ['grievance_id' => $gid, 'reason' => 'x'])->assertOk();

        $this->as('employee')->get(route('Performance.CreateMonltyCheckIn'))->assertForbidden();
    }

    public function test_w15_employment_email_is_validated_and_gm_email_is_master_admin_only()
    {
        $gm = $this->emp('gm');
        $this->as('hr');
        $post = fn (array $d) => $this->postJson(route('employee.update.employment-data'), ['employee_id' => $gm->id, 'Position_id' => $gm->Position_id] + $d);
        $post(['email' => 'not-an-email'])->assertStatus(422);
        $post(['email' => $this->emp('hr')->resortAdmin->email])->assertStatus(422); // someone else's login
        $post(['email' => 'takeover@example.test'])->assertForbidden();
        $this->assertSame('gm@demo.thewisdom.ai', $gm->resortAdmin->fresh()->email);
    }

    public function test_w16_fx_rate_must_be_plausible()
    {
        $this->as('admin')->postJson(route('resort.updatesitesettings'), ['currency' => 'Dollar', 'DollertoMVR' => '154.2'])
            ->assertStatus(400)->assertJsonStructure(['DollertoMVR']);
    }

    public function test_hr_only_writes_geofence_maintenance_forward_facility_tour_and_ai_extract()
    {
        $this->as('manager');
        $this->postJson(route('resort.timeandattendance.GeoFencing'), ['latitude' => 1, 'longitude' => 1])->assertForbidden();
        $this->postJson(route('resort.accommodation.MainRequestForwordToEmp'), ['request_id' => base64_encode('1')])->assertForbidden();
        $this->postJson(route('people.onboarding.facility-tour-categories.store'), ['name' => 'x'])->assertForbidden();
        $doc = UploadedFile::fake()->create('cv.pdf', 10, 'application/pdf');
        $this->postJson(route('people.employees.extract-details'), ['document' => $doc, 'doc_type' => 'cv'])->assertForbidden();

        $this->as('hr')->postJson(route('people.employees.extract-details'), ['document' => $doc, 'doc_type' => 'cv&x=1'])
            ->assertStatus(422)->assertJsonValidationErrors(['doc_type']);
    }

    public function test_probation_pdf_housekeeping_and_sos_ids_are_scoped()
    {
        $me = $this->emp('employee');
        $other = \App\Models\Employee::where('resort_id', $this->resortId)->where('Dept_id', '!=', $me->Dept_id)->firstOrFail();
        $this->as('employee');
        $this->getJson(route('employee.probation.export', $other->id))->assertForbidden();
        $this->postJson(route('resort.accommodation.HousekeepingRequestStore'), [
            'emp_id' => $other->id, 'service_ids' => [1], 'scheduled_date' => now()->toDateString(), 'scheduled_time' => '10:00',
        ])->assertForbidden();

        $foreignEmp = DB::table('employees')->where('resort_id', '!=', $this->resortId)->value('id') ?: 999999999;
        $role = DB::table('sos_role_management')->insertGetId(['resort_id' => $this->resortId, 'name' => 'Ours', 'created_at' => now(), 'updated_at' => now()]);
        $this->as('admin')->postJson(route('sos.config.SOSTeamStore'), [
            'team_name' => 'R5 team', 'description' => 'x',
            'employee' => [['team_member' => [$foreignEmp], 'member_role' => $role]],
        ])->assertStatus(422);
        $this->assertFalse(DB::table('sos_teams')->where('resort_id', $this->resortId)->where('name', 'R5 team')->exists());
    }

    // W17: the live SOS channel (person in distress, photo, location) is for the people who can open the SOS dashboard.
    public function test_w17_sos_channel_is_limited_to_sos_dashboard_roles()
    {
        $channel = app(\Illuminate\Contracts\Broadcasting\Factory::class)->connection()->getChannels()['resort.{resort_id}.sos'];
        $login = fn ($l) => \App\Models\ResortAdmin::where('email', "{$l}@demo.thewisdom.ai")->firstOrFail();

        $this->assertFalse((bool) $channel($login('employee'), $this->resortId));
        $this->assertFalse((bool) $channel($login('manager'), $this->resortId));
        $this->assertTrue((bool) $channel($login('hr'), $this->resortId));
        $this->assertTrue((bool) $channel($login('gm'), $this->resortId));
        $this->assertTrue((bool) $channel($login('admin'), $this->resortId));
        $this->assertFalse((bool) $channel($login('hr'), $this->resortId + 1));
    }
}

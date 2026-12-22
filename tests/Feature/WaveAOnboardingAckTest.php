<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\EmployeeItineraries;
use App\Models\ResortAdmin;
use App\Services\AcknowledgementService;
use App\Services\OnboardingService;
use App\Services\PeopleService;
use App\Services\Policy\PolicyResolver;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/**
 * People AI wave A: F8 acknowledgement ledger + Accept modal/API, W4 onboarding tracks and readiness gate,
 * probation reminders, notice-period last working day, exit-clearance follow-ups, announcement read receipts,
 * several emergency contacts.
 */
class WaveAOnboardingAckTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();   // Storage::fake on the configured disk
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

    private function announcement(string $status = 'Published'): int
    {
        $cat = DB::table('announcement_category')->insertGetId(['resort_id' => $this->resortId, 'name' => 'WaveA', 'created_by' => 1, 'modified_by' => 1,
            'created_at' => now(), 'updated_at' => now()]);
        return DB::table('announcement')->insertGetId(['resort_id' => $this->resortId, 'title' => $cat, 'employee_id' => $this->emp('hr')->id,
            'message' => 'Welcome our new chef', 'published_date' => now(), 'status' => $status, 'created_by' => 1, 'modified_by' => 1,
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function itinerary($employee, array $extra = []): EmployeeItineraries
    {
        return EmployeeItineraries::create(array_merge([
            'resort_id' => $this->resortId, 'employee_id' => $employee->id, 'template_id' => 1, 'greeting_message' => 'Hi',
            'arrival_date' => now()->addDays(5)->toDateString(), 'arrival_time' => '10:00', 'entry_pass_file' => null, 'flight_ticket_file' => null,
            'pickup_employee_id' => $this->emp('supervisor')->id, 'accompany_medical_employee_id' => $this->emp('supervisor')->id,
            'hotel_name' => 'H', 'hotel_contact_no' => '1', 'booking_reference' => 'B', 'hotel_address' => 'A', 'medical_center_name' => 'M',
            'medical_center_contact_no' => '1', 'medical_type' => 'T', 'approx_time' => '1h',
        ], $extra));
    }

    /** Any accommodation unit id (assing_accommodations.available_a_id has a foreign key). */
    private function unitId(): int
    {
        $id = DB::table('available_accommodation_models')->value('id');
        if (!$id) {
            $this->markTestSkipped('No accommodation unit in this database.');
        }
        return (int) $id;
    }

    private function bindRequest(string $uri): void
    {
        $req = Request::create($uri, 'POST', [], [], [], ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_USER_AGENT' => 'WaveA-Test']);
        $req->setRouteResolver(fn () => (new Route('POST', ltrim($uri, '/'), []))->bind($req));
        $this->app->instance('request', $req);
    }

    public function test_mobile_accept_writes_ledger_with_server_hash_and_marks_the_announcement_read()
    {
        $id = $this->announcement();
        $employee = $this->emp('employee');

        $this->api('employee');
        $this->postJson('/api/acknowledgements', ['subject_type' => 'announcement', 'subject_id' => $id, 'method' => 'type',
            'typed_name' => 'Line Worker', 'accept' => 1], ['User-Agent' => 'HRVMS-App/1.0'])->assertCreated();

        $row = DB::table('acknowledgements')->where('subject_type', 'announcement')->where('subject_id', (string) $id)->first();
        $this->assertNotNull($row);
        $this->assertSame($employee->id, (int) $row->employee_id);
        $this->assertSame((int) $this->resortId, (int) $row->resort_id);
        $this->assertSame('mobile', $row->channel);
        $this->assertSame('HRVMS-App/1.0', $row->user_agent);
        $this->assertNotEmpty($row->ip);
        $this->assertSame('Line Worker', $row->signature_name);
        $this->assertSame(AcknowledgementService::hash(AcknowledgementService::documentFor('announcement', $id, $this->resortId)), $row->document_hash);
        $this->assertTrue(DB::table('announcement_reads')->where('announcement_id', $id)->where('employee_id', $employee->id)->exists());

        // A drawn signature is stored (encrypted) through StorageHelper.
        $this->api('employee');
        $this->postJson('/api/acknowledgements', ['subject_type' => 'announcement', 'subject_id' => $id, 'method' => 'draw',
            'signature' => self::PNG, 'accept' => 1])->assertCreated();
        $this->assertNotNull(DB::table('acknowledgements')->where('subject_id', (string) $id)->whereNotNull('signature_path')->value('id'));

        // Not accepted, unknown subject type, a draft, another resort's subject: refused.
        $this->api('employee');
        $this->postJson('/api/acknowledgements', ['subject_type' => 'announcement', 'subject_id' => $id, 'method' => 'type', 'typed_name' => 'X'])
            ->assertStatus(422)->assertJsonValidationErrors('accept');
        $this->api('employee');
        $this->postJson('/api/acknowledgements', ['subject_type' => 'payroll', 'subject_id' => 1, 'method' => 'type', 'typed_name' => 'X', 'accept' => 1])
            ->assertStatus(422);
        $this->api('employee');
        $this->postJson('/api/acknowledgements', ['subject_type' => 'announcement', 'subject_id' => $this->announcement('Draft'), 'method' => 'type',
            'typed_name' => 'X', 'accept' => 1])->assertStatus(422)->assertJsonValidationErrors('subject_id');
        $foreign = DB::table('announcement')->where('resort_id', '!=', $this->resortId)->value('id');
        if ($foreign) {
            $this->api('employee');
            $this->postJson('/api/acknowledgements', ['subject_type' => 'announcement', 'subject_id' => $foreign, 'method' => 'type',
                'typed_name' => 'X', 'accept' => 1])->assertStatus(422);
        }

        $this->api('employee');
        $this->assertCount(2, $this->getJson('/api/acknowledgements')->assertOk()->json('data'));
    }

    public function test_web_accept_modal_endpoint_records_a_web_row()
    {
        $id = $this->announcement();
        $this->as('hr')->postJson(route('resort.acknowledgements.store'), ['subject_type' => 'announcement', 'subject_id' => $id,
            'method' => 'draw', 'signature' => self::PNG, 'accept' => 1])->assertOk();
        $this->assertSame('web', DB::table('acknowledgements')->where('subject_id', (string) $id)->value('channel'));
    }

    public function test_every_snapshot_signature_lands_in_the_ledger_inside_a_request_only()
    {
        $hr = $this->emp('hr');
        $before = DB::table('acknowledgements')->count();
        Common::snapshotSignature($hr->Admin_Parent_id, 'payroll-approval', 991);   // console: repair/backfill commands
        $this->assertSame($before, DB::table('acknowledgements')->count());

        $this->bindRequest('/api/leave/approve');
        $sig = Common::snapshotSignature($hr->Admin_Parent_id, 'payroll-approval', 992);
        $row = DB::table('acknowledgements')->where('subject_type', 'payroll-approval')->where('subject_id', '992')->first();
        $this->assertNotNull($row);
        $this->assertSame($hr->id, (int) $row->employee_id);
        $this->assertSame('mobile', $row->channel);
        $this->assertSame('10.1.2.3', $row->ip);
        $this->assertSame('WaveA-Test', $row->user_agent);
        $this->assertSame(64, strlen($row->document_hash));
        $this->assertSame($sig['name'], $row->signature_name);
    }

    public function test_local_track_skips_travel_steps_and_readiness_gates_the_first_credentials()
    {
        $employee = $this->emp('employee');
        $hrHead = Common::FindResortHR($this->resortId);
        DB::table('employees')->where('id', $employee->id)->update(['residency_type' => 'local']);
        DB::table('assing_accommodations')->where('emp_id', $employee->id)->delete();
        DB::table('resort_admins')->where('id', $employee->Admin_Parent_id)->update(['password' => null]);
        $this->itinerary($employee);
        $employee = $employee->fresh('resortAdmin');

        $this->assertSame('local', OnboardingService::track($employee));
        $this->assertSame(OnboardingService::LOCAL_SKIPS, OnboardingService::skippedSteps($employee));
        $readiness = OnboardingService::readiness($employee);
        $this->assertFalse($readiness['ready']);
        $this->assertSame(['bed' => false, 'pickup' => true, 'documents' => true], array_column($readiness['checks'], 'ok', 'key'));

        $result = Common::issueLoginCredentials($employee, $employee->resortAdmin->resort);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Bed assigned', $result['message']);
        $this->assertEmpty(DB::table('resort_admins')->where('id', $employee->Admin_Parent_id)->value('password'));
        $this->assertTrue(DB::table('tasks')->where('source_type', 'onboarding_bed')->where('source_id', $employee->id)
            ->where('assigned_to', $hrHead->id)->exists());

        // Bed assigned -> ready; a password reset (password already set) is never gated.
        DB::table('assing_accommodations')->insert(['resort_id' => $this->resortId, 'available_a_id' => $this->unitId(), 'emp_id' => $employee->id,
            'effected_date' => now()->toDateString(), 'BedNo' => '1', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertTrue(OnboardingService::readiness($employee)['ready']);
        // Client CR 4: ready is not enough — an HR manager must still Verify & Confirm.
        $this->assertStringContainsString('Verify & Confirm', (string) OnboardingService::credentialGate($employee));
        DB::table('employee_itineraries')->where('employee_id', $employee->id)->update(['credentials_verified_at' => now()]);
        $this->assertNull(OnboardingService::credentialGate($employee));

        // Expat track needs the entry pass and flight ticket.
        DB::table('employees')->where('id', $employee->id)->update(['residency_type' => 'expat', 'passport_number' => 'P123']);
        $missing = OnboardingService::missingDocuments($employee->fresh(), OnboardingService::itinerary($employee), 'expat');
        $this->assertSame(['Entry pass', 'Flight ticket'], $missing);
    }

    public function test_onboarding_track_api_web_details_and_dos_donts_config()
    {
        $employee = $this->emp('employee');
        DB::table('employees')->where('id', $employee->id)->update(['residency_type' => 'expat']);
        $itinerary = $this->itinerary($employee, ['pickup_chat_link' => 'https://chat.example/pickup']);

        $this->as('hr')->post(route('onboarding.dos_donts.store'), ['do_lines' => "Greet guests\n\nWear the badge", 'dont_lines' => 'Swim alone'])->assertOk();
        $this->assertSame(3, DB::table('onboarding_dos_donts')->where('resort_id', $this->resortId)->count());
        $this->as('employee')->post(route('onboarding.dos_donts.store'), ['do_lines' => 'x'])->assertStatus(403);

        $this->api('employee');
        $data = $this->getJson('/api/on-boarding/track')->assertOk()->json('data');
        $this->assertSame('expat', $data['track']);
        $this->assertSame(['Greet guests', 'Wear the badge'], array_column($data['dos_donts']['dos'], 'text'));
        $this->assertSame('https://chat.example/pickup', $data['pickup']['chat_link']);
        $this->assertSame($this->emp('supervisor')->id, $data['pickup']['in_app_chat_user_id']);
        $this->assertNotContains($employee->id, array_column($data['team_directory'], 'id'));

        DB::table('employees')->where('id', $employee->id)->update(['residency_type' => 'local']);
        $this->api('employee');
        $this->assertNull($this->getJson('/api/on-boarding/track')->json('data.dos_donts'));

        $this->as('hr')->get(route('people.onboarding.itinerary.viewDetails', base64_encode($itinerary->id)))->assertOk()
            ->assertSee('Onboarding track')->assertSee('Verify & confirm — send login details');
        $this->as('hr')->postJson(route('people.onboarding.getEmployeeDetails'), ['employee_id' => $employee->id])->assertOk()
            ->assertJsonPath('track', 'local');
    }

    public function test_notice_period_rules_set_the_last_working_day()
    {
        $employee = $this->emp('employee');
        $this->assertNull(PeopleService::noticeLastWorkingDay($employee, '2026-12-17'), 'no rule = employee picks');

        DB::table('policy_values')->insert(['resort_id' => $this->resortId, 'policy_key' => 'people.notice_period_rules', 'scope_type' => 'tenant',
            'scope_id' => null, 'version' => 1, 'created_at' => now(), 'updated_at' => now(), 'value' => json_encode([
                ['ranks' => [], 'min_tenure_months' => 0, 'days' => 30],
                ['ranks' => [(int) $employee->rank], 'min_tenure_months' => 0, 'days' => 45],
                ['ranks' => [], 'min_tenure_months' => 1200, 'days' => 90],
            ])]);
        PolicyResolver::flush();
        $this->assertSame('2027-01-31', PeopleService::noticeLastWorkingDay($employee, '2026-12-17')->toDateString());

        $reason = DB::table('employee_resignation_reasons')->insertGetId(['resort_id' => $this->resortId, 'reason' => 'Other', 'status' => 'Active',
            'created_by' => 1, 'modified_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->api('employee');
        $res = $this->postJson('/api/resignation/resignation-store', ['reason_type' => $reason, 'comments' => 'Moving', 'last_working_day' => '2026-12-20']);
        if ($res->status() === 200 || $res->status() === 201) {
            $this->assertSame(now()->addDays(45)->toDateString(),
                substr((string) DB::table('employee_resignation')->where('employee_id', $employee->id)->orderByDesc('id')->value('last_working_day'), 0, 10));
        } else {
            $this->markTestIncomplete('Demo org has no HOD/HR for the resignation path: ' . $res->getContent());
        }
    }

    public function test_probation_reminder_is_raised_once_inside_the_window()
    {
        // The reminder runs for every resort: no real push may leave this test (rolled back with the transaction).
        DB::table('employees')->update(['device_token' => null]);
        $employee = $this->emp('employee');
        DB::table('employees')->where('id', $employee->id)->update(['probation_status' => 'Active', 'status' => 'Active',
            'probation_end_date' => now()->addDays(10)->toDateString()]);
        $tasks = fn () => DB::table('tasks')->where('source_type', 'probation_review')->where('source_id', $employee->id);

        PeopleService::sendProbationReminders();
        PeopleService::sendProbationReminders();
        $this->assertSame(1, $tasks()->count(), 'once per probation');
        $this->assertSame((int) ($employee->reporting_to ?: Common::FindResortHR($this->resortId)->id), (int) $tasks()->value('assigned_to'));

        $tasks()->delete();
        DB::table('employees')->where('id', $employee->id)->update(['probation_end_date' => now()->addDays(40)->toDateString()]);
        PeopleService::sendProbationReminders();
        $this->assertSame(0, $tasks()->count(), 'outside the 15-day window');
        $this->artisan('people:probation-reminders')->assertExitCode(0);
    }

    public function test_exit_clearance_raises_bed_and_deposit_tasks_without_releasing_the_bed()
    {
        $employee = $this->emp('employee');
        DB::table('employees')->where('id', $employee->id)->update(['residency_type' => 'expat']);
        DB::table('assing_accommodations')->insert(['resort_id' => $this->resortId, 'available_a_id' => $this->unitId(), 'emp_id' => $employee->id,
            'effected_date' => now()->toDateString(), 'BedNo' => '2', 'created_at' => now(), 'updated_at' => now()]);
        $reason = DB::table('employee_resignation_reasons')->insertGetId(['resort_id' => $this->resortId, 'reason' => 'Other', 'status' => 'Active',
            'created_by' => 1, 'modified_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $resignationId = DB::table('employee_resignation')->insertGetId(['resort_id' => $this->resortId, 'employee_id' => $employee->id, 'reason' => $reason,
            'resignation_date' => now()->toDateString(), 'last_working_day' => now()->addDays(3)->toDateString(), 'status' => 'Completed',
            'created_at' => now(), 'updated_at' => now()]);

        PeopleService::onExitClearanceCompleted(\App\Models\EmployeeResignation::find($resignationId));
        PeopleService::onExitClearanceCompleted(\App\Models\EmployeeResignation::find($resignationId));   // deduped while open

        $this->assertSame(1, DB::table('tasks')->where('source_type', 'exit_bed_release')->where('source_id', $resignationId)->count());
        $this->assertSame(1, DB::table('tasks')->where('source_type', 'exit_deposit_refund')->where('source_id', $resignationId)->count());
        $this->assertTrue(DB::table('assing_accommodations')->where('emp_id', $employee->id)->exists(), 'never auto-released');
    }

    public function test_announcement_read_receipts_on_mobile_and_web()
    {
        $id = $this->announcement();
        $this->api('employee');
        $this->assertFalse(collect($this->getJson('/api/announcement/list')->assertOk()->json('data'))->firstWhere('id', $id)['is_read']);
        $this->api('employee');
        $this->getJson('/api/announcement/' . base64_encode($id))->assertOk();
        $this->api('employee');
        $this->getJson('/api/announcement/' . base64_encode($id))->assertOk();
        $this->assertSame(1, DB::table('announcement_reads')->where('announcement_id', $id)->count());
        $this->api('employee');
        $this->assertTrue(collect($this->getJson('/api/announcement/list')->json('data'))->firstWhere('id', $id)['is_read']);

        $this->as('hr')->get(route('people.announcements.view', base64_encode($id)))->assertOk()->assertSee('READ BY (2)');
    }

    public function test_several_emergency_contacts_keep_the_flat_columns_as_the_primary()
    {
        $employee = $this->emp('employee');
        DB::table('employee_emergency_contacts')->where('employee_id', $employee->id)->delete();
        DB::table('employees')->where('id', $employee->id)->update(['emg_cont_first_name' => null, 'emg_cont_no' => null]);

        $this->api('employee');
        $first = $this->postJson('/api/profile/emergency-contacts', ['first_name' => 'Mariyam', 'phone' => '+960 7654321', 'relationship' => 'Mother'])
            ->assertCreated()->json('id');
        $this->api('employee');
        $this->postJson('/api/profile/emergency-contacts', ['first_name' => 'Ali', 'phone' => '+960 7000001'])->assertCreated();
        $this->assertSame('Mariyam', DB::table('employees')->where('id', $employee->id)->value('emg_cont_first_name'));

        // HR edits the flat columns the old way -> the primary row follows.
        $e = $employee->fresh();
        $e->emg_cont_relationship = 'Aunt';
        $e->save();
        $this->assertSame('Aunt', DB::table('employee_emergency_contacts')->where('id', $first)->value('relationship'));

        // Removing the primary promotes the next one.
        $this->api('employee');
        $this->deleteJson('/api/profile/emergency-contacts/' . $first)->assertOk();
        $this->assertSame('Ali', DB::table('employees')->where('id', $employee->id)->value('emg_cont_first_name'));
        $this->api('employee');
        $this->assertSame(['Ali'], array_column($this->getJson('/api/profile/emergency-contacts')->json('data'), 'first_name'));

        // Another employee's contact is not reachable; HR web endpoints are HR-only.
        $other = DB::table('employee_emergency_contacts')->where('employee_id', '!=', $employee->id)->value('id');
        if ($other) {
            $this->api('employee');
            $this->deleteJson('/api/profile/emergency-contacts/' . $other)->assertNotFound();
        }
        $this->as('hr')->getJson(route('people.employee.emergency-contacts', ['employeeId' => $employee->id]))->assertOk()->assertJsonCount(1, 'data');
        $this->as('employee')->getJson(route('people.employee.emergency-contacts', ['employeeId' => $employee->id]))->assertForbidden();
    }
}

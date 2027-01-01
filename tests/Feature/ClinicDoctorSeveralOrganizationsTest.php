<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\TemporaryClinicDoctor;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Clinic L3 (one email at several organizations) and M9 ("View Medical History" = full notes, read-only, logged). */
class ClinicDoctorSeveralOrganizationsTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private string $email;
    private int $otherId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware([VerifyCsrfToken::class, ThrottleRequests::class]);
        Mail::fake();
        Notification::fake();
        (require database_path('migrations/2026_10_29_130000_separate_oauth_clients_for_employees_and_clinic_doctors.php'))->up();
        $this->email = 'agency-' . uniqid() . '@example.test';
        $this->otherId = (int) DB::table('resorts')->where('id', '!=', $this->resortId)->whereNull('deleted_at')->value('id');
    }

    private function doctor(int $resortId, string $password = 'Same#Password1', array $extra = []): TemporaryClinicDoctor
    {
        return TemporaryClinicDoctor::create($extra + ['resort_id' => $resortId, 'name' => 'Dr Agency', 'email' => $this->email, 'password' => Hash::make($password), 'status' => 'Active']);
    }

    private function login(string $password, ?int $resortId = null)
    {
        $this->app['auth']->forgetGuards();
        return $this->postJson('/api/clinic-doctor/login', ['email' => $this->email, 'password' => $password] + ($resortId ? ['resort_id' => $resortId] : []))->assertOk();
    }

    public function test_hr_can_add_an_email_used_elsewhere_but_not_twice_here()
    {
        $this->doctor($this->otherId);
        $form = ['name' => 'Dr Agency', 'email' => $this->email];
        $this->as('hr')->postJson(route('resort.clinic.temporary-doctors.store'), $form)->assertOk();
        $this->as('hr')->postJson(route('resort.clinic.temporary-doctors.store'), $form)->assertStatus(422)->assertJsonValidationErrors('email');
        $this->assertSame(2, TemporaryClinicDoctor::where('email', $this->email)->count());
    }

    public function test_the_same_password_at_two_organizations_asks_which_one()
    {
        $here = $this->doctor($this->resortId);
        $there = $this->doctor($this->otherId);

        $res = $this->login('Same#Password1')->assertJson(['success' => false, 'code' => 'CHOOSE_ORGANIZATION'])->assertJsonMissingPath('token');
        $this->assertEqualsCanonicalizing([$this->resortId, $this->otherId], array_column($res->json('organizations'), 'id'));
        $this->assertNotEmpty($res->json('organizations.0.name'));

        $this->login('Same#Password1', $this->resortId)->assertJson(['success' => true, 'doctor' => ['id' => $here->id]])->assertJsonStructure(['token']);
        $this->assertSame([1, 0], [$here->tokens()->count(), $there->tokens()->count()]);

        // A closed account is not offered; one match signs in at once.
        $there->update(['status' => 'Inactive']);
        $this->login('Same#Password1')->assertJson(['success' => true, 'doctor' => ['id' => $here->id]]);
        $this->login('Same#Password1', $this->otherId)->assertJson(['success' => false, 'message' => 'Invalid email or password.'])->assertJsonMissingPath('organizations');
    }

    public function test_a_different_password_opens_only_its_own_account()
    {
        $here = $this->doctor($this->resortId, 'Here#Password1');
        $there = $this->doctor($this->otherId, 'There#Password1');
        $this->login('There#Password1')->assertJson(['success' => true, 'doctor' => ['id' => $there->id]]);
        $this->assertSame(0, (int) $here->fresh()->failed_login_attempts);
        $this->login('There#Password1', $this->resortId)->assertJson(['success' => false, 'message' => 'Invalid email or password.']);
    }

    public function test_a_wrong_password_gives_the_same_answers_whatever_organization_is_named()
    {
        $unrelated = (int) DB::table('resorts')->max('id') + 100;
        $answers = [];
        foreach (['used' => $this->resortId, 'unrelated' => $unrelated] as $case => $resortId) {
            TemporaryClinicDoctor::where('email', $this->email)->delete();
            $this->doctor($this->resortId);
            for ($i = 0; $i < Common::LOGIN_LOCKOUT_THRESHOLD + 1; $i++) {
                $answers[$case][] = $this->login('Wrong#Password1', $resortId)->json();
            }
        }
        $this->assertSame($answers['used'], $answers['unrelated']);
        $this->assertStringNotContainsString('organization', json_encode($answers));
        $this->assertStringContainsString('Too many failed', end($answers['used'])['message']);
        // A locked account stays shut even with the right password.
        $this->login('Same#Password1')->assertJson(['success' => false])->assertJsonMissingPath('token');
    }

    public function test_each_account_has_its_own_set_password_link()
    {
        $here = $this->doctor($this->resortId);
        $there = $this->doctor($this->otherId);
        $first = Password::broker('temp-clinic-doctor')->createToken($here);
        $second = Password::broker('temp-clinic-doctor')->createToken($there);   // must not cancel the first

        foreach ([[$first, 'First#Doctor2026x', $here], [$second, 'Second#Doctor2026x', $there]] as [$token, $password, $doctor]) {
            $this->app['auth']->forgetGuards();
            $this->get(route('resort.clinic-doctor.set-password', ['token' => $token, 'email' => $this->email]))->assertOk()->assertDontSee('link-invalid', false);
            $this->postJson(route('resort.clinic-doctor.set-password.submit'), ['token' => $token, 'email' => $this->email, 'password' => $password, 'password_confirmation' => $password])
                ->assertOk()->assertJson(['success' => true]);
            $this->assertTrue(Hash::check($password, $doctor->fresh()->password));
        }
        $this->assertTrue(Hash::check('First#Doctor2026x', $here->fresh()->password), 'the other account was not touched');
    }

    /** One treatment of the demo employee; returns [treatment id, appointment id, employee id]. */
    private function treatment(): array
    {
        $employee = $this->emp('employee');
        $by = ['created_by' => $employee->Admin_Parent_id, 'modified_by' => $employee->Admin_Parent_id, 'created_at' => now(), 'updated_at' => now()];
        $cat = DB::table('clinic_appointment_categories')->insertGetId(['resort_id' => $this->resortId, 'appointment_type' => 'General', 'color' => '#fff'] + $by);
        $base = ['resort_id' => $this->resortId, 'employee_id' => $employee->id, 'appointment_category_id' => $cat, 'date' => '2026-12-30', 'time' => '10:00:00'] + $by;
        $appointment = DB::table('clinic_appointment')->insertGetId($base + ['status' => 'Treatment']);
        $author = $this->doctor($this->resortId, 'x', ['email' => uniqid() . '@example.test', 'name' => 'Dr Author']);
        $treatment = DB::table('clinic_treatment')->insertGetId($base + ['appointment_id' => $appointment, 'treatment_provided' => 'Rest', 'additional_notes' => 'Private note', 'author_type' => 'doctor', 'author_id' => $author->id]);
        return [$treatment, $appointment, $employee->id];
    }

    private function asDoctor(TemporaryClinicDoctor $doctor): static
    {
        $this->app['auth']->forgetGuards();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        return $this->withHeader('Authorization', 'Bearer ' . $doctor->createToken('t')->accessToken);
    }

    public function test_view_medical_history_reads_full_notes_everywhere_is_logged_and_cannot_edit()
    {
        [$treatment, $appointment, $employeeId] = $this->treatment();
        $reader = $this->doctor($this->resortId, 'x', ['can_view_medical_history' => true]);
        $logs = fn () => DB::table('clinic_record_access_logs')->where(['viewer_type' => 'doctor', 'viewer_id' => $reader->id, 'patient_employee_id' => $employeeId])->count();

        $history = $this->asDoctor($reader)->getJson("/api/clinic/medical-history-details/$employeeId")->assertOk()->json('medical_history_details.history.0');
        $this->assertSame(1, $logs());
        $details = $this->asDoctor($reader)->getJson("/api/clinic/treatment-details/$treatment")->assertOk()->assertJson(['success' => true])->json('medical_history_details');
        $this->assertSame(2, $logs());
        foreach (['date' => '2026-12-30', 'treatment_provided' => 'Rest', 'additional_notes' => 'Private note', 'doctor_name' => 'Dr Author'] as $field => $value) {
            $this->assertSame([$value, $value], [substr($history[$field], 0, 40), substr($details[$field], 0, 40)], $field);
        }
        $this->asDoctor($reader)->getJson('/api/clinic/medical-history-list')->assertOk()->assertJsonPath('treatment_data.0.additional_notes', 'Private note');
        $this->assertSame(3, $logs());

        // Read-only.
        $this->asDoctor($reader)->postJson('/api/clinic/treatment-additional-note-update', ['treatment_id' => $treatment, 'additional_notes' => 'changed'])->assertForbidden();
        $this->asDoctor($reader)->postJson('/api/clinic/treatment-add', [])->assertForbidden();
        $this->assertSame('Private note', DB::table('clinic_treatment')->where('id', $treatment)->value('additional_notes'));

        // Without the permission, or from another organization: nothing, and nothing logged.
        $viewer = $this->doctor($this->resortId, 'x', ['email' => 'v' . $this->email, 'can_view_appointments' => true]);
        $this->asDoctor($viewer)->getJson("/api/clinic/treatment-details/$treatment")->assertJson(['success' => false]);
        $this->asDoctor($viewer)->getJson("/api/clinic/appointment-details/" . base64_encode($appointment))->assertJson(['success' => true])->assertJsonPath('appointment_data.treatment', null);
        $outside = $this->doctor($this->otherId, 'x', ['can_view_medical_history' => true, 'can_manage_treatment' => true]);
        $this->asDoctor($outside)->getJson("/api/clinic/treatment-details/$treatment")->assertJson(['success' => false]);
        $this->assertSame(0, DB::table('clinic_record_access_logs')->where('viewer_type', 'doctor')->whereIn('viewer_id', [$viewer->id, $outside->id])->count());

        // A doctor with both permissions sees the notes inside the appointment too, and that view is logged.
        $reader->update(['can_view_appointments' => true]);
        $this->asDoctor($reader)->getJson("/api/clinic/appointment-details/" . base64_encode($appointment))->assertOk()->assertJsonPath('appointment_data.treatment.additional_notes', 'Private note');
        $this->assertSame(4, $logs());
    }

    public function test_the_hr_form_says_what_view_medical_history_means()
    {
        $this->as('hr')->get(route('resort.clinic.temporary-doctors.index'))->assertOk()->assertSee('full treatment records')->assertSee('Cannot change them');
    }
}

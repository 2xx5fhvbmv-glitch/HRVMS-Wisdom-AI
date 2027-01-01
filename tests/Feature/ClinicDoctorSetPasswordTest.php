<?php

namespace Tests\Feature;

use App\Models\TemporaryClinicDoctor;
use App\Notifications\TemporaryClinicDoctorCredentials;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/**
 * The temporary clinic doctor account email carries a one-time set-password link
 * ('temp-clinic-doctor' password broker), never a plaintext password.
 */
class ClinicDoctorSetPasswordTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private const NEW_PASSWORD = 'Clinic#Doctor2026x';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware([VerifyCsrfToken::class, ThrottleRequests::class]);
        Mail::fake();
        Notification::fake();
    }

    private function createViaHr(): TemporaryClinicDoctor
    {
        $email = 'clinic-doc-' . uniqid() . '@example.test';
        $this->as('hr')->postJson(route('resort.clinic.temporary-doctors.store'), ['name' => 'Dr <Visiting>', 'email' => $email])
            ->assertOk()->assertJson(['success' => true]);
        return TemporaryClinicDoctor::where('email', $email)->firstOrFail();
    }

    private function sentToken(TemporaryClinicDoctor $doctor): string
    {
        $token = null;
        Notification::assertSentTo($doctor, TemporaryClinicDoctorCredentials::class, function ($n) use (&$token) {
            $token = $n->token;
            return true;
        });
        return $token;
    }

    private function submit(TemporaryClinicDoctor $doctor, string $token, string $password = self::NEW_PASSWORD)
    {
        $this->app['auth']->forgetGuards();
        return $this->postJson(route('resort.clinic-doctor.set-password.submit'), [
            'token' => $token, 'email' => $doctor->email, 'password' => $password, 'password_confirmation' => $password,
        ]);
    }

    private function apiLogin(TemporaryClinicDoctor $doctor, string $password = self::NEW_PASSWORD)
    {
        $this->app['auth']->forgetGuards();
        return $this->postJson('/api/clinic-doctor/login', ['email' => $doctor->email, 'password' => $password]);
    }

    public function test_the_email_has_a_set_password_link_and_no_password()
    {
        $doctor = $this->createViaHr();
        $token = $this->sentToken($doctor);

        $html = (string) (new TemporaryClinicDoctorCredentials($token))->toMail($doctor)->render();
        $this->assertStringNotContainsString('Password:', $html);
        $this->assertStringContainsString(e(route('resort.clinic-doctor.set-password', ['token' => $token, 'email' => $doctor->email], false)), $html);
        $this->assertStringContainsString('class="btn"', $html);
        $this->assertStringContainsString('Dr &lt;Visiting&gt;', $html);   // name is escaped in the unescaped mainbody
    }

    public function test_the_link_sets_the_password_and_the_doctor_can_log_in_once()
    {
        (require database_path('migrations/2026_10_29_130000_separate_oauth_clients_for_employees_and_clinic_doctors.php'))->up();
        $doctor = $this->createViaHr();
        $token = $this->sentToken($doctor);

        $this->get(route('resort.clinic-doctor.set-password', ['token' => $token, 'email' => $doctor->email]))
            ->assertOk()->assertSee('id="formSetPassword"', false)->assertDontSee('link-invalid', false);

        $this->submit($doctor, $token)->assertOk()->assertJson(['success' => true]);
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $doctor->fresh()->password));
        $this->apiLogin($doctor)->assertOk()->assertJson(['success' => true])->assertJsonStructure(['token']);

        // Single use: the same link can't set another password.
        $this->submit($doctor, $token, 'Another#Pass2026y')->assertJson(['success' => false]);
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $doctor->fresh()->password));
    }

    public function test_an_expired_or_wrong_token_is_refused()
    {
        $doctor = $this->createViaHr();
        $token = $this->sentToken($doctor);

        $this->submit($doctor, 'not-the-token')->assertJson(['success' => false]);
        $this->get(route('resort.clinic-doctor.set-password', ['token' => 'not-the-token', 'email' => $doctor->email]))
            ->assertOk()->assertSee('link-invalid', false)->assertDontSee('id="formSetPassword"', false);

        DB::table('temp_clinic_doctor_password_resets')->where('email', $doctor->getEmailForPasswordReset())
            ->update(['created_at' => now()->subMinutes(config('auth.passwords.temp-clinic-doctor.expire') + 1)]);
        $this->submit($doctor, $token)->assertJson(['success' => false]);
        $this->assertFalse(Hash::check(self::NEW_PASSWORD, $doctor->fresh()->password));
    }

    public function test_an_inactive_or_expired_doctor_cannot_use_the_link()
    {
        $doctor = $this->createViaHr();
        $token = $this->sentToken($doctor);

        $doctor->forceFill(['status' => 'Inactive'])->save();
        $this->get(route('resort.clinic-doctor.set-password', ['token' => $token, 'email' => $doctor->email]))->assertSee('link-invalid', false);
        $this->submit($doctor, $token)->assertJson(['success' => false]);

        $doctor->forceFill(['status' => 'Active', 'expires_at' => now()->subDay()])->save();
        $this->submit($doctor, $token)->assertJson(['success' => false]);

        $this->assertFalse(Hash::check(self::NEW_PASSWORD, $doctor->fresh()->password));
    }

    public function test_setting_a_password_via_the_link_clears_a_lockout()
    {
        (require database_path('migrations/2026_10_29_130000_separate_oauth_clients_for_employees_and_clinic_doctors.php'))->up();
        $doctor = $this->createViaHr();
        $token = $this->sentToken($doctor);
        $doctor->forceFill(['failed_login_attempts' => 3, 'locked_until' => now()->addMinutes(15)])->save();

        $this->submit($doctor, $token)->assertOk()->assertJson(['success' => true]);

        $fresh = $doctor->fresh();
        $this->assertSame(0, (int) $fresh->failed_login_attempts);
        $this->assertNull($fresh->locked_until);
        $this->apiLogin($doctor)->assertOk()->assertJson(['success' => true])->assertJsonStructure(['token']);
    }

    public function test_hr_reset_disables_the_old_password_and_emails_a_new_link()
    {
        $doctor = TemporaryClinicDoctor::create([
            'resort_id' => $this->resortId, 'name' => 'Reset Doc', 'email' => 'clinic-reset-' . uniqid() . '@example.test',
            'password' => Hash::make('Old#Password2026'), 'status' => 'Active',
        ]);

        $this->as('hr')->postJson(route('resort.clinic.temporary-doctors.resetPassword', $doctor->id))->assertOk()->assertJson(['success' => true]);

        $this->assertFalse(Hash::check('Old#Password2026', $doctor->fresh()->password));
        $token = $this->sentToken($doctor);
        $this->submit($doctor, $token)->assertJson(['success' => true]);
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $doctor->fresh()->password));
    }
}

<?php

namespace Tests\Feature;

use App\Helpers\StorageHelper;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** TA audit C1 / H7 (rules 5 and 6): consent refusal is final, the daily job removes the data, hired people stay. */
class TalentApplicantDataPurgeTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();   // Storage::fake on the configured disk
        $this->withoutMiddleware(VerifyCsrfToken::class);
    }

    private function applicant(array $extra = []): int
    {
        $path = "{$this->resortId}/public/talent_acquisition/test/passport_" . uniqid() . '.pdf';
        StorageHelper::disk()->put($path, '%PDF-1.4 passport');
        return DB::table('applicant_form_data')->insertGetId($extra + [
            'resort_id' => $this->resortId, 'Parent_v_id' => 0, 'Application_date' => now()->subYear()->toDateString(),
            'first_name' => 'Test', 'last_name' => 'Applicant', 'email' => uniqid() . '@example.test', 'passport_no' => 'P' . rand(100000, 999999),
            'passport_img' => $path, 'gender' => 'male', 'marital_status' => 'unmarried', 'terms_conditions' => 'yes', 'NotiesPeriod' => 0,
            'data_retention_month' => 6, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_refused_consent_is_final_and_the_daily_job_removes_the_data_but_keeps_a_stub()
    {
        $id = $this->applicant(['consent_status' => 'pending', 'consent_token' => 'tok-c1-test', 'consent_token_expires_at' => now()->addDay(),
            'data_retention_month' => null]);

        $this->post(route('resort.consent.reject', 'tok-c1-test'))->assertRedirect();
        $this->post(route('resort.consent.approve', 'tok-c1-test'))->assertRedirect();
        $this->assertSame('rejected', DB::table('applicant_form_data')->where('id', $id)->value('consent_status'));

        $passport = DB::table('applicant_form_data')->where('id', $id)->value('passport_img');
        $this->artisan('applicants:purge-data')->assertExitCode(0);

        $row = DB::table('applicant_form_data')->find($id);
        $this->assertNotNull($row->data_purged_at);
        $this->assertNull($row->email);
        $this->assertNull($row->passport_img);
        $this->assertSame('Test', $row->first_name);
        $this->assertFalse(StorageHelper::exists($passport));
    }

    public function test_retention_past_purges_but_a_hired_applicant_is_kept_and_cannot_be_deleted()
    {
        $plain = $this->applicant();
        $hired = $this->applicant();
        DB::table('employees')->where('id', $this->emp('employee')->id)->update(['applicant_id' => $hired]);

        $this->artisan('applicants:purge-data')->assertExitCode(0);
        $this->assertNotNull(DB::table('applicant_form_data')->where('id', $plain)->value('data_purged_at'));
        $this->assertNull(DB::table('applicant_form_data')->where('id', $hired)->value('data_purged_at'));

        $this->as('hr')->postJson(route('resort.ta.deleteTalentPoolApplicant'), ['applicant_id' => base64_encode((string) $hired)])
            ->assertStatus(422);
        $this->assertTrue(DB::table('applicant_form_data')->where('id', $hired)->exists());
    }
}

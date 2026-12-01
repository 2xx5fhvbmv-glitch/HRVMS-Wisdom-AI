<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Helpers\StorageHelper;
use App\Models\Employee;
use App\Models\ResortAdmin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Mobile requests of 1 Dec 2026: profile / signature / job description / password / documents / visa additions. */
class MobileDec1ProfileTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
    }

    private function app_as(string $login): ResortAdmin
    {
        $this->app['auth']->forgetGuards();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        $admin = ResortAdmin::where('email', "{$login}@demo.thewisdom.ai")->firstOrFail();
        Passport::actingAs($admin, [], 'api');
        return $admin;
    }

    /** An encrypted PNG at $path, the way every signature write path stores it. */
    private function storeSignature(string $path): string
    {
        $img = imagecreatetruecolor(40, 20);
        ob_start();
        imagepng($img);
        StorageHelper::put($path, Common::encryptFileBytes(ob_get_clean()));
        return $path;
    }

    public function test_signature_reports_when_it_was_saved()
    {
        $admin = $this->app_as('employee');
        $this->getJson('api/resort/profile-signature')->assertOk()->assertJsonPath('updated_at', null);

        $admin->signature_img = $this->storeSignature('test/sig/signature.png');
        $admin->save();
        $at = $this->getJson('api/resort/profile-signature')->assertOk()->json('updated_at');
        $this->assertNotNull($at);
        $this->assertNotFalse(\DateTime::createFromFormat(\DateTime::ATOM, $at));
    }

    public function test_job_description_carries_employer_signer_and_the_consent_snapshot()
    {
        $me = $this->emp('employee');
        $jdId = DB::table('job_descriptions')->insertGetId(['Resort_id' => $this->resortId, 'Division_id' => $me->division_id,
            'Department_id' => $me->Dept_id, 'Position_id' => $me->Position_id, 'jobdescription' => '<p>Duties</p>', 'created_at' => now(), 'updated_at' => now()]);
        $recId = DB::table('job_description_employee_records')->insertGetId(['resort_id' => $this->resortId, 'job_description_id' => $jdId,
            'employee_id' => $me->id, 'employer_name' => 'Demo Resort', 'employee_full_name' => 'Me',
            'employer_signatory_name' => 'Hana HR', 'employer_signatory_designation' => 'Director Of Human Resources',
            'employer_signature_path' => $this->storeSignature('test/jd/employer.png'),
            'employee_signature_path' => $this->storeSignature('test/jd/employee.png'),
            'status' => 'Signed', 'sent_at' => now(), 'signed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $this->app_as('employee');
        foreach (['data.0' => 'api/job-description', 'data' => "api/job-description/{$recId}"] as $at => $url) {
            $row = $this->getJson($url)->assertOk()->json($at);
            $this->assertSame('Hana HR', $row['employer_signer']['name']);
            $this->assertSame('Director Of Human Resources', $row['employer_signer']['role']);
            $this->assertNotNull($row['employer_signer']['signed_at']);
            $this->assertNotNull($row['employer_signer']['signature_url']);
            $this->assertNotNull($row['employee_signature_url']);
            $this->assertArrayNotHasKey('employer_signature_path', $row);   // storage paths never leave the server
        }
    }

    public function test_change_password_errors_carry_a_machine_code()
    {
        $this->app_as('employee');
        $post = fn ($old, $new) => $this->postJson('api/resort/profile-change-password', ['old_password' => $old, 'password' => $new, 'confirm_password' => $new]);
        $current = config('demo.password');

        $post('wrong-one', 'Another#Pass2026')->assertJson(['success' => false, 'code' => 'current_password_wrong', 'message' => 'Old password is incorrect']);
        $post($current, $current)->assertJson(['success' => false, 'code' => 'password_reused']);
        $post($current, 'short1A')->assertJson(['success' => false, 'code' => 'password_too_weak']);

        $breached = 'Breached#Pass2026';
        $sha = strtoupper(sha1($breached));
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['api.pwnedpasswords.com/*' => Http::response(substr($sha, 5) . ":42\r\n")]);
        $post($current, $breached)->assertJson(['success' => false, 'code' => 'password_breached']);
    }

    public function test_passport_and_present_address_go_through_hr_approval_and_show_as_pending()
    {
        $me = $this->emp('employee');
        $admin = $this->app_as('employee');
        $base = ['first_name' => $admin->first_name, 'last_name' => $admin->last_name, 'personal_phone' => '+960 7654321'];

        $this->postJson('api/resort/profile-personal-update', $base + ['passport_number' => 'AB<12'])->assertStatus(400);
        $this->postJson('api/resort/profile-personal-update', $base + ['passport_number' => 'N1234567', 'present_address' => 'Male, Maldives'])
            ->assertJson(['status' => true]);

        $req = DB::table('employee_info_update_request')->where('employee_id', $me->id)->latest('id')->first();
        $payload = json_decode($req->info_payload, true);
        $this->assertSame('N1234567', $payload['passport_number']);

        $pending = $this->getJson('api/resort/profile')->assertOk()->json('pending_changes');
        $this->assertContains('Personal Information', array_column($pending, 'section'));
        $this->assertTrue($this->getJson('api/resort/profile')->json('has_my_drive'));

        $this->as('hr')->postJson(route('people.info-update.status-change'), ['id' => $req->id, 'status' => 'approve'])->assertOk();
        $this->assertSame('N1234567', Employee::find($me->id)->passport_number);
        $this->assertSame('Male, Maldives', Employee::find($me->id)->present_address);
    }

    public function test_visa_hr_contact_is_the_hr_manager_of_my_own_resort_and_dates_come_from_columns()
    {
        $me = $this->emp('employee');
        Employee::where('id', $me->id)->update(['visa_expiry_date' => '2027-03-04']);
        $hrManager = $this->emp('hr.manager');

        $this->app_as('employee');
        $res = $this->getJson('api/profile/visa-category')->assertOk();
        $this->assertSame($hrManager->Admin_Parent_id, $res->json('hr_contact.user_id'));
        $this->assertSame($this->resortId, (int) ResortAdmin::find($res->json('hr_contact.user_id'))->resort_id);
        $this->assertSame('2027-03-04', $res->json('dates.Visa.expiry_date'));
        $this->assertSame($hrManager->Admin_Parent_id, $this->getJson('api/profile/visa-data/Visa')->json('hr_contact.user_id'));
    }

    public function test_shared_with_me_names_the_sharer_and_never_lists_another_resorts_file()
    {
        $me = $this->emp('employee');
        $sharer = $this->emp('hr');
        $other = DB::table('resorts')->where('id', '!=', $this->resortId)->value('id');
        $file = function ($resort, $name) {
            $folder = DB::table('filemangement_systems')->insertGetId(['resort_id' => $resort, 'Folder_Name' => 'Shared ' . $name,
                'Folder_unique_id' => substr(md5($name), 0, 10), 'Folder_Type' => 'categorized', 'UnderON' => 0, 'created_at' => now(), 'updated_at' => now()]);
            return DB::table('child_file_management')->insertGetId(['resort_id' => $resort, 'Parent_File_ID' => $folder, 'File_Name' => $name,
                'NewFileName' => $name, 'File_Type' => 'pdf', 'File_Size' => 1, 'File_Path' => 'x/' . $name, 'File_Extension' => 'pdf',
                'unique_id' => substr(md5('f' . $name), 0, 10), 'created_at' => now(), 'updated_at' => now()]);
        };
        $share = function ($resort, $fileId, $by) use ($me) {
            $id = DB::table('file_shares')->insertGetId(['shareable_type' => 'file', 'shareable_id' => $fileId, 'share_mode' => 'internal',
                'scope_type' => 'employees', 'shared_by' => $by, 'resort_id' => $resort, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('file_share_employees')->insert(['share_id' => $id, 'employee_id' => $me->id, 'created_at' => now()]);
        };
        $share($this->resortId, $file($this->resortId, 'mine.pdf'), $sharer->Admin_Parent_id);
        $share($other, $file($other, 'OTHER_RESORT.pdf'), $sharer->Admin_Parent_id);

        $this->app_as('employee');
        $res = $this->getJson('api/resort/filemanagement/shared-with-me')->assertOk();
        $this->assertStringNotContainsString('OTHER_RESORT', $res->getContent());
        $mine = collect($res->json('data.files'))->firstWhere('file_name', 'mine.pdf');
        $this->assertSame($sharer->Admin_Parent_id, $mine['shared_by']['user_id']);
    }
}

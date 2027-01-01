<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Helpers\StorageHelper;
use App\Models\ChildFileManagement;
use App\Models\ResortAdmin;
use App\Services\Wisdom\PolicyLibrary;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** File management H6/N3 (versions), H8/N6 (encryption), TA M12 (applicant files), Wisdom AI M6 (policy status). */
class FileVersionsAndEncryptionTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
    }

    private function folder(string $name = 'Notices'): int
    {
        return DB::table('filemangement_systems')->insertGetId(['resort_id' => $this->resortId, 'Folder_unique_id' => Str::random(10), 'Folder_Name' => $name,
            'UnderON' => 0, 'Folder_Type' => 'uncategorized', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function upload(int $folder, string $text, string $name = 'policy.txt')
    {
        return $this->post(route('FileManage.StoreFolderFiles'), ['FolderName' => base64_encode($folder),
            'FolderFiles' => [UploadedFile::fake()->createWithContent($name, $text)]]);
    }

    public function test_same_name_in_an_admin_folder_is_one_file_with_versions_and_restore()
    {
        $folder = $this->folder();
        $this->as('hr');
        foreach (['one', 'two two', 'three'] as $text) {
            $this->upload($folder, $text)->assertOk();
        }
        $file = ChildFileManagement::where('Parent_File_ID', $folder)->sole();
        $this->assertSame('three', StorageHelper::bytes($file->File_Path));
        $versions = DB::table('file_versions')->where('file_id', $file->id)->orderBy('version_number')->get();
        $this->assertSame([1, 2], $versions->pluck('version_number')->map(fn ($v) => (int) $v)->all());
        $this->assertSame('one', StorageHelper::bytes($versions[0]->file_path));

        $this->get(route('FileManage.FileVersionList', ['file' => $file->unique_id]), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->assertJsonCount(2, 'data')->assertSee('Restore');
        $this->assertSame('one', $this->get(route('FileManage.FileVersionOpen', $versions[0]->id))->assertOk()->streamedContent());
        $this->postJson(route('FileManage.FileVersionRestore', $versions[0]->id))->assertOk();
        $this->assertSame('one', StorageHelper::bytes($file->fresh()->File_Path));
        $this->assertSame(3, DB::table('file_versions')->where('file_id', $file->id)->count());

        $this->as('hod.kitchen');
        $this->assertContains($this->get(route('FileManage.FileVersionOpen', $versions[0]->id))->getStatusCode(), [302, 403]);
        $this->assertContains($this->postJson(route('FileManage.FileVersionRestore', $versions[1]->id))->getStatusCode(), [302, 403]);
        $this->assertSame('one', StorageHelper::bytes($file->fresh()->File_Path));

        $this->as('hr');
        $this->postJson(route('FileManage.DeleteFile'), ['file_id' => $file->unique_id])->assertOk();
        $this->assertFalse(StorageHelper::exists($versions[1]->file_path));
    }

    public function test_uploads_are_encrypted_by_default_and_open_again()
    {
        $emp = $this->emp('employee');
        $r = Common::AWSEmployeeFileUpload($this->resortId, UploadedFile::fake()->createWithContent('cv.txt', 'my cv'), $emp->Emp_id);
        $this->assertStringEndsWith('.txt.enc', $r['path']);
        $this->assertStringNotContainsString('my cv', StorageHelper::get($r['path']));
        $this->assertStringContainsString('temp/decrypted_', Common::GetApplicantAWSFile($r['path'])['NewURLshow']);
        $this->assertStringContainsString('temp/decrypted_', StorageHelper::temporaryUrl($r['path']));
        $this->assertFalse(Common::AWSEmployeeFileUpload($this->resortId, UploadedFile::fake()->create('empty.pdf', 0), $emp->Emp_id)['status']);
        $this->assertFalse(Common::AWSEmployeeFileUpload($this->resortId, UploadedFile::fake()->create('big.pdf', 21000), $emp->Emp_id)['status']);
        $picture = Common::AWSEmployeeFileUpload($this->resortId, UploadedFile::fake()->image('me.jpg'), $emp->Emp_id, null, false);
        $this->assertStringEndsWith('.jpg', $picture['path']);
    }

    public function test_applicant_files_are_private_and_the_photo_link_works_for_the_portal_only()
    {
        $r = Common::ApplicantWiseStorefileaws($this->resortId, 5, UploadedFile::fake()->image('p.jpg'));
        $this->assertStringContainsString('/private/talent_acquisition/', $r['path']);
        $this->assertStringEndsWith('.enc', $r['path']);
        $this->as('hr');
        $url = Common::GetApplicantAWSFile($r['path'])['NewURLshow'];
        $this->assertStringContainsString('file-photo', $url);
        $this->assertStringStartsWith("\xFF\xD8", $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->getContent());
        $this->get(route('files.photo', ['t' => 'x']))->assertNotFound();
        $this->travel(31)->minutes();
        $this->get($url)->assertNotFound();
        $this->travelBack();
        auth('resort-admin')->logout();
        $this->assertNotSame(200, $this->get($url)->getStatusCode());
    }

    public function test_one_time_command_encrypts_older_files_and_repoints_every_link()
    {
        $emp = $this->emp('employee');
        $folder = $this->folder();
        $base = DB::table('resorts')->where('id', $this->resortId)->value('resort_id');
        $paths = ["{$base}/public/categorized/aa/cv.pdf", "{$base}/public/categorized/aa/me.jpg"];
        foreach ($paths as $p) {
            StorageHelper::put($p, 'plain ' . $p);
            DB::table('child_file_management')->insert(['resort_id' => $this->resortId, 'Parent_File_ID' => $folder, 'File_Name' => basename($p), 'NewFileName' => '', 'File_Type' => 'pdf', 'File_Size' => 1,
                'File_Path' => $p, 'File_Extension' => 'pdf', 'File_Upload_By' => 1, 'File_Upload_Date' => '', 'File_Upload_Time' => '', 'File_Upload_IP' => '', 'unique_id' => Str::random(8), 'created_at' => now(), 'updated_at' => now()]);
        }
        $doc = DB::table('employees_documents')->insertGetId(['employee_id' => $emp->id, 'resort_id' => $this->resortId, 'document_title' => 'CV', 'document_path' => $paths[0], 'document_category' => 'x', 'document_file_size' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('resort_admins')->where('id', $emp->Admin_Parent_id)->update(['profile_picture' => $paths[1]]);
        $app = "{$base}/public/talent_acquisition/NQ==/applicant_1_a.pdf";
        StorageHelper::put($app, 'passport');
        $applicant = DB::table('applicant_form_data')->insertGetId(['resort_id' => $this->resortId, 'Parent_v_id' => 0, 'marital_status' => 'Single', 'terms_conditions' => 1, 'NotiesPeriod' => 0,
            'first_name' => 'A', 'last_name' => 'B', 'email' => 'a@example.test', 'passport_img' => $app, 'other_document' => json_encode([$app]), 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('files:encrypt-old --dry-run')->assertSuccessful();
        $this->assertTrue(StorageHelper::exists($paths[0]));
        $this->artisan('files:encrypt-old')->assertSuccessful();

        $this->assertFalse(StorageHelper::exists($paths[0]));
        $new = DB::table('employees_documents')->where('id', $doc)->value('document_path');
        $this->assertSame($paths[0] . '.enc', $new);
        $this->assertSame('plain ' . $paths[0], StorageHelper::bytes($new));
        $this->assertSame(1, DB::table('child_file_management')->where('File_Path', $new)->where('is_secure', 1)->count());
        $this->assertTrue(StorageHelper::exists($paths[1]), 'profile pictures stay readable');
        $row = DB::table('applicant_form_data')->find($applicant);
        $this->assertSame([$row->passport_img], json_decode($row->other_document, true));
        $this->assertStringContainsString('/private/talent_acquisition/', $row->passport_img);
        $this->assertSame('passport', StorageHelper::bytes($row->passport_img));
        $this->artisan('files:encrypt-old')->expectsOutputToContain('Encrypted 0')->assertSuccessful();

        // A link that would be cut by its column: reported, and the plain file and its link stay.
        $long = "{$base}/public/talent_acquisition/NQ==/applicant_2_b.pdf";
        StorageHelper::put($long, 'cv');
        $value = str_pad($long . ',', 191, 'x');
        DB::table('applicant_form_data')->where('id', $applicant)->update(['passport_img' => $value]);
        $this->assertSame($value, DB::table('applicant_form_data')->where('id', $applicant)->value('passport_img'));
        $this->artisan('files:encrypt-old')->expectsOutputToContain('does not fit')->assertFailed();
        $this->assertSame('cv', StorageHelper::get($long));
        $this->assertSame($value, DB::table('applicant_form_data')->where('id', $applicant)->value('passport_img'));
    }

    public function test_five_other_documents_of_an_applicant_fit_their_column()
    {
        $list = json_encode(array_map(fn ($i) => "87fca1b014/private/talent_acquisition/NDQ=/applicant_1788844850_2WjXdlW{$i}.pdf.enc", range(1, 5)));
        $id = DB::table('applicant_form_data')->insertGetId(['resort_id' => $this->resortId, 'Parent_v_id' => 0, 'marital_status' => 'Single', 'terms_conditions' => 1, 'NotiesPeriod' => 0,
            'first_name' => 'A', 'last_name' => 'B', 'email' => 'a@example.test', 'other_document' => $list, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame($list, DB::table('applicant_form_data')->where('id', $id)->value('other_document'));
    }

    public function test_policy_files_show_hr_what_wisdom_ai_did_and_a_new_version_is_read_again()
    {
        config(['services.ai_service.url' => 'http://ai.test', 'services.wisdom_ai.internal_key' => 'k']);
        \Illuminate\Support\Facades\Queue::fake();
        $folder = $this->folder('Company Policies');
        $this->as('hr');
        $this->upload($folder, 'scan', 'scan.txt')->assertOk();
        $this->upload($folder, 'uniform', 'uniform.txt')->assertOk();
        $file = ChildFileManagement::where('Parent_File_ID', $folder)->where('File_Name', 'uniform.txt')->sole();
        $scan = ChildFileManagement::where('Parent_File_ID', $folder)->where('File_Name', 'scan.txt')->sole();
        $documents = [];
        $fake = function () use (&$documents, $scan) {
            Http::swap(new HttpFactory());
            Http::fake(fn (HttpRequest $q) => match (true) {
                $q->method() === 'GET' => Http::response(['documents' => $documents]),
                $q->method() === 'DELETE' => Http::response(['deleted' => true]),
                default => Http::response(['chunks' => (int) collect($q->data())->firstWhere('name', 'file_id')['contents'] === $scan->id ? 0 : 2]),
            });
        };
        $fake();
        PolicyLibrary::sync($this->resortId);
        $this->assertSame('indexed', DB::table('child_file_management')->where('id', $file->id)->value('policy_status'));
        $this->assertSame('no_text', DB::table('child_file_management')->where('id', $scan->id)->value('policy_status'));
        $list = $this->postJson(route('FileManage.ShowthefolderWiseData'), ['unique_id' => DB::table('filemangement_systems')->where('id', $folder)->value('Folder_unique_id'), 'Location' => 'FolderFile']);
        $this->assertStringContainsString('Wisdom AI can answer from this file', $list->getContent());
        $this->assertStringContainsString('it has no text', $list->getContent());

        $documents = [['file_id' => $file->id], ['file_id' => $scan->id]];
        $this->upload($folder, 'uniform two', 'uniform.txt')->assertOk();
        $fake();
        $this->assertSame(1, PolicyLibrary::sync($this->resortId)['indexed']);
        Http::assertSent(fn (HttpRequest $q) => $q->method() === 'DELETE' && str_ends_with($q->url(), "/{$file->id}"));
        $this->assertSame(0, PolicyLibrary::sync($this->resortId)['indexed']);
    }

    // An applicant without a photo crashed the department heads' dashboards.
    public function test_no_photo_is_simply_no_picture()
    {
        $this->assertNull(\App\Helpers\Common::GetApplicantAWSFile(null)['NewURLshow']);
    }
}

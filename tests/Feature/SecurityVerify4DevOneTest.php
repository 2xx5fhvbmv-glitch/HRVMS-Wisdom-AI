<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Helpers\StorageHelper;
use App\Jobs\ImportEmployeesJob;
use App\Models\EmployeePipPlan;
use App\Models\ImportHistory;
use App\Models\Professionalform;
use App\Models\ResortAdmin;
use App\Models\ResortPosition;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/**
 * Security verification round 4, developer 1: PIP/PDP file read (R11-H1), File Management scope/XSS/audit/shares
 * (R11-M1, M2, D3, L3, W2-A), mobile documents (L2), clinic certificate (L1), applicant temp video (L4), brand logo
 * (D4), temp sweep (D5), spreadsheet formulas (D2), Master Import (L6), email collision (L7), itinerary escorts (L8),
 * module pages / review grants (W1-C).
 */
class SecurityVerify4DevOneTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Mail::fake();
        // FCM push is raw curl: no device tokens in this resort.
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);
    }

    private function mobileAs(string $login): ResortAdmin
    {
        $this->app['auth']->forgetGuards();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        $admin = ResortAdmin::where('email', "{$login}@demo.thewisdom.ai")->firstOrFail();
        Passport::actingAs($admin, [], 'api');
        return $admin;
    }

    private function admin(string $login): ResortAdmin
    {
        return ResortAdmin::where('email', "{$login}@demo.thewisdom.ai")->firstOrFail();
    }

    private function folder(string $name, int $underOn, string $type = 'categorized'): object
    {
        $id = DB::table('filemangement_systems')->insertGetId([
            'resort_id' => $this->resortId, 'Folder_unique_id' => substr(md5(uniqid($name, true)), 0, 10), 'UnderON' => $underOn,
            'Folder_Name' => $name, 'Folder_Type' => $type, 'created_at' => now(), 'updated_at' => now(),
        ]);
        return DB::table('filemangement_systems')->where('id', $id)->first();
    }

    private function file(int $folderId, string $name, ?string $newName = null, ?int $resortId = null): object
    {
        $id = DB::table('child_file_management')->insertGetId([
            'resort_id' => $resortId ?? $this->resortId, 'Parent_File_ID' => $folderId, 'File_Name' => $name, 'NewFileName' => $newName ?? '',
            'File_Type' => 'application/pdf', 'File_Size' => 1, 'File_Path' => 'x/' . $name, 'File_Extension' => 'pdf', 'File_Upload_By' => 1,
            'File_Upload_Date' => now()->toDateString(), 'File_Upload_Time' => now()->format('H:i:s'), 'File_Upload_IP' => '127.0.0.1',
            'unique_id' => substr(md5(uniqid($name, true)), 0, 10), 'created_at' => now(), 'updated_at' => now(),
        ]);
        return DB::table('child_file_management')->where('id', $id)->first();
    }

    private function ownRoot(string $login): object
    {
        $empId = $this->emp($login)->Emp_id;
        $root = DB::table('filemangement_systems')->where('resort_id', $this->resortId)->where('UnderON', 0)
            ->where('Folder_Type', 'categorized')->where('Folder_Name', $empId)->first();
        return $root ?: $this->folder($empId, 0);
    }

    private function granted($check): bool
    {
        return is_array($check) && ($check['type'] ?? false) === true;
    }

    // R11-H1: a PIP/PDP response keeps template keys only, and a file field serves only this plan's own upload.
    public function test_h1_pip_plan_file_serves_only_the_plans_own_upload()
    {
        Storage::fake('local');
        Storage::disk('local')->put('secret.txt', 'top secret');
        $employee = $this->emp('employee');
        $form = Professionalform::create(['resort_id' => $this->resortId, 'FormName' => 'V4 PIP', 'form_type' => 'pip',
            'form_structure' => json_encode([['type' => 'text', 'name' => 'goal', 'label' => 'Goal'], ['type' => 'file', 'name' => 'evidence', 'label' => 'Evidence']])]);
        $plan = EmployeePipPlan::create(['resort_id' => $this->resortId, 'employee_id' => $employee->id, 'position_id' => $employee->Position_id,
            'template_id' => $form->id, 'duration' => '30 days', 'status' => 'Active']);
        $own = 'pip_pdp_responses/pip/' . $plan->id . '/1_ok.pdf';
        Storage::disk('local')->put($own, 'own upload');
        $setData = fn (array $d) => DB::table('employee_pip_plans')->where('id', $plan->id)->update(['response_data' => json_encode($d)]);

        $this->mobileAs('employee');
        $url = "/api/performance/pip-plan/{$plan->id}/file/";
        $setData(['evidence' => 'secret.txt', 'goal' => $own]);
        $this->get($url . 'evidence')->assertNotFound();
        $this->get($url . 'goal')->assertNotFound();   // not a file field
        $setData(['evidence' => 'pip_pdp_responses/pip/' . $plan->id . '/../../../secret.txt']);
        $this->get($url . 'evidence')->assertNotFound();
        $setData(['evidence' => $own]);
        $this->get($url . 'evidence')->assertOk();

        // web twin
        $setData(['evidence' => 'secret.txt']);
        $this->as('hr')->get(route('Performance.pip.file', [$plan->id, 'evidence']))->assertNotFound();

        // submit: unknown keys and a client-chosen path for the file field are dropped
        $setData([]);
        $this->mobileAs('employee');
        $this->postJson("/api/performance/pip-plan/{$plan->id}/submit", ['goal' => 'Improve', 'evil' => 'x', 'evidence' => 'secret.txt'])->assertOk();
        $this->assertSame(['goal' => 'Improve'], json_decode(DB::table('employee_pip_plans')->where('id', $plan->id)->value('response_data'), true));
    }

    // R11-M1: the name filter stays inside the folder/resort, and FilePermissions checks the file's resort first.
    public function test_m1_advance_search_and_file_permissions_stay_in_scope()
    {
        $a = $this->folder('V4 Search A', 0, 'uncategorized');
        $b = $this->folder('V4 Search B', 0, 'uncategorized');
        $this->file($a->id, 'zzqv4-inside.pdf');
        $this->file($b->id, 'other.pdf', 'zzqv4-elsewhere.pdf');

        $res = $this->as('hr')->postJson(route('FileManage.AdvanceSearch'), ['Folder_id' => $a->Folder_unique_id, 'file_name' => 'zzqv4', 'flag' => 'uncategorized'])->assertOk();
        $this->assertStringContainsString('zzqv4-inside', $res->json('data'));
        $this->assertStringNotContainsString('zzqv4-elsewhere', $res->json('data'));

        $otherResort = (int) DB::table('resorts')->where('id', '!=', $this->resortId)->value('id');
        $foreign = $this->file($b->id, 'foreign.pdf', null, $otherResort);
        $this->assertFalse($this->granted(Common::FilePermissions($foreign->unique_id, $this->admin('hr'), 'uncategorized')));
    }

    // R11-M2: file names are escaped in the audit list, and < > are refused on rename.
    public function test_m2_file_names_are_escaped_and_angle_brackets_refused()
    {
        $folder = $this->folder('V4 XSS', 0, 'uncategorized');
        $file = $this->file($folder->id, '<img src=x onerror=alert(1)>.pdf');
        DB::table('audit_logs')->insert(['resort_id' => $this->resortId, 'file_id' => $file->id, 'TypeofAction' => 'Upload', 'file_path' => 'x',
            'uploaded_by' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $res = $this->as('hr')->getJson(route('FileManage.AuditLogsList'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $row = collect($res->json('data'))->firstWhere('file_id', $file->id);
        $this->assertNotNull($row);
        $this->assertStringNotContainsString('<img', $row['FileName']);
        $this->assertStringContainsString('&lt;img', $row['FileName']);

        $this->postJson(route('FileManage.RenameFile'), ['file_id' => $file->unique_id, 'renameFile' => '<b>bold</b>.pdf'])->assertStatus(422);
        $this->assertSame('<img src=x onerror=alert(1)>.pdf', DB::table('child_file_management')->where('id', $file->id)->value('File_Name'));
    }

    // R11-D3: Audit Logs and Version History (both list endpoints and the dashboard twins) are HR only.
    public function test_d3_audit_logs_and_version_history_are_hr_only()
    {
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->as('employee');
        foreach (['FileManage.AuditLogsList', 'FileManage.FileVersionList', 'FileManage.AuditLogsDashboardList', 'FileManage.FileVersionDashboardList'] as $name) {
            $this->getJson(route($name), $ajax)->assertForbidden();
        }
        $this->as('hr')->getJson(route('FileManage.AuditLogsList'), $ajax)->assertOk();
    }

    // W2-A: a non-HR owner cannot turn a sub-folder into a top-level folder; ownership is decided by the root (at any
    // depth, never by a sub-folder's name); a folder moved to another parent loses its shares.
    public function test_w2a_sub_folder_takeover_and_root_based_ownership()
    {
        $root = $this->ownRoot('employee');
        $sub = $this->folder('V4 Sub', $root->id);
        $deep = $this->folder('V4 Deep', $sub->id);
        $nested = $this->file($deep->id, 'mine.pdf');
        $decoy = $this->folder($this->emp('supervisor')->Emp_id, $root->id);   // named like another employee's code
        $planted = $this->file($decoy->id, 'planted.pdf');

        $this->assertTrue($this->granted(Common::FilePermissions($nested->unique_id, $this->admin('employee'), 'categorized')), 'owner, two levels down');
        $this->assertFalse($this->granted(Common::FilePermissions($planted->unique_id, $this->admin('supervisor'), 'categorized')), 'decoy sub-folder');

        $this->as('employee');
        foreach ([Common::nextEmployeeId($this->resortId), 'V4 New Top'] as $name) {
            $res = $this->postJson(route('FileManage.CreateEmployeeFolder'), ['id' => base64_encode((string) $sub->id), 'flag' => 'Main', 'Folder_Name' => $name]);
            $this->assertFalse((bool) $res->json('success'), $name);
            $this->assertSame((int) $root->id, (int) DB::table('filemangement_systems')->where('id', $sub->id)->value('UnderON'), $name);
        }

        $shareId = DB::table('file_shares')->insertGetId(['shareable_type' => 'folder', 'shareable_id' => $sub->id, 'share_mode' => 'internal',
            'scope_type' => 'organization', 'shared_by' => $this->admin('employee')->id, 'resort_id' => $this->resortId, 'created_at' => now(), 'updated_at' => now()]);
        $other = $this->folder('V4 Other Parent', $this->ownRoot('supervisor')->id);
        $this->as('hr')->postJson(route('FileManage.CreateEmployeeFolder'), ['id' => base64_encode((string) $sub->id), 'flag' => base64_encode((string) $other->id), 'Folder_Name' => 'V4 Sub'])
            ->assertOk()->assertJsonPath('success', true);
        $this->assertFalse(DB::table('file_shares')->where('id', $shareId)->exists());
    }

    // R11-L3: sharing an uncategorized (admin) folder is for the File Management privileged group only.
    public function test_l3_uncategorized_folder_share_needs_hr()
    {
        $folder = $this->folder('V4 Admin Folder', 0, 'uncategorized');
        $this->as('employee')->postJson(route('FileShare.store'), ['shareable_type' => 'folder', 'shareable_id' => $folder->id, 'scope_type' => 'organization'])
            ->assertNotFound()->assertJsonPath('message', 'Item not found or not yours to share');
        $this->assertFalse(DB::table('file_shares')->where('shareable_type', 'folder')->where('shareable_id', $folder->id)->exists());
    }

    // R11-L2: mobile documents list — everyone's only for HR / GM, not an L&D manager title.
    public function test_l2_mobile_documents_for_an_ld_manager_are_own_only()
    {
        $me = $this->emp('employee');
        $other = $this->emp('supervisor');
        DB::table('resort_positions')->where('id', $me->Position_id)->update(['position_title' => Common::ldLeadershipTitles()[0]]);
        foreach ([$me, $other] as $e) {
            DB::table('employees_documents')->insert(['employee_id' => $e->id, 'resort_id' => $this->resortId, 'document_title' => 'V4 doc ' . $e->id,
                'document_path' => 'legacy', 'document_category' => 'V4Cat', 'document_file_size' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->assertTrue(Common::hasFullDataAccess($me->fresh()), 'precondition: the L&D title has full data access');

        $this->mobileAs('employee');
        $ids = collect($this->postJson('/api/resort/get-employees-docs', ['document_category' => 'V4Cat'])->assertOk()->json('data'))->pluck('employee_id')->map(fn ($v) => (int) $v)->all();
        $this->assertSame([(int) $me->id], $ids);
    }

    // R11-L1: a medical certificate can only point at a leave of the same resort AND the same employee.
    public function test_l1_clinic_certificate_needs_the_employees_own_leave()
    {
        $clinic = $this->emp('supervisor');
        DB::table('employees')->where('id', $clinic->id)->update(['rank' => 12]);
        $patient = $this->emp('employee');
        $otherLeave = DB::table('employees_leaves')->insertGetId(['resort_id' => $this->resortId, 'emp_id' => $this->emp('manager')->id,
            'leave_category_id' => 1, 'from_date' => now()->toDateString(), 'to_date' => now()->toDateString(), 'total_days' => 1,
            'duration' => 'Full Day', 'reason' => 'V4', 'created_at' => now(), 'updated_at' => now()]);

        $this->mobileAs('supervisor');
        $res = $this->postJson('/api/clinic/medical-certificate-store', ['employee_id' => $patient->id, 'leave_request_id' => $otherLeave,
            'start_date' => now()->toDateString(), 'end_date' => now()->toDateString(), 'appointment_category_id' => 1, 'description' => 'V4'])
            ->assertStatus(400);
        $this->assertArrayHasKey('leave_request_id', (array) $res->json('errors'));
        $this->assertFalse(DB::table('clinic_medical_certificate')->where('leave_request_id', $otherLeave)->exists());
    }

    // R11-L4: the public form only files temp videos this session uploaded, and keeps that video's own file.
    public function test_l4_application_uses_only_this_sessions_temp_video()
    {
        // Never the real bucket: the form uploads its CV / passport / photos through StorageHelper.
        config(['settings.storage_driver' => 'wasabi']);
        Storage::fake('wasabi');
        (new \ReflectionClass(StorageHelper::class))->setStaticPropertyValue('cachedDisk', null);
        (new \ReflectionClass(StorageHelper::class))->setStaticPropertyValue('cachedDriver', null);
        $positionId = $this->emp('employee')->Position_id;
        $vacancy = DB::table('vacancies')->insertGetId([
            'Resort_id' => $this->resortId, 'position' => $positionId, 'department' => $this->emp('employee')->Dept_id, 'Total_position_required' => 1,
            'budgeted' => 'Yes', 'required_starting_date' => now()->addMonth()->toDateString(), 'reporting_to' => $this->emp('hod.housekeeping')->id, 'rank' => 6,
            'division' => 0, 'employee_type' => 'Permanant', 'budgeted_salary' => 0, 'propsed_salary' => 0, 'service_charge' => 'NO', 'uniform' => 'NO',
            'recruitment' => 'Internal', 'status' => 'Active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $otherResort = (int) DB::table('resorts')->where('id', '!=', $this->resortId)->value('id');
        $video = fn (int $resort, string $path) => DB::table('temp_language_video_store')->insertGetId(['resort_id' => $resort, 'video' => $path, 'os' => '', 'ipAddress' => '127.0.0.1']);
        $own = $video($this->resortId, 'own/video_own.webm');
        $foreign = $video($otherResort, 'foreign/video_foreign.webm');
        $sameResortNotMine = $video($this->resortId, 'other/video_other.webm');
        $pdf = fn (string $n) => UploadedFile::fake()->create($n, 10, 'application/pdf');
        $jpg = fn (string $n) => UploadedFile::fake()->create($n, 10, 'image/jpeg');

        $res = $this->withSession(['applicant_link' => ['resort_id' => $this->resortId, 'vacancy_id' => $vacancy], 'applicant_temp_video_ids' => [$own]])
            ->post(route('resort.applicantFormstore'), [
                'resort_id' => $this->resortId, 'vacancy_id' => $vacancy, 'first_name' => 'V4', 'last_name' => 'Applicant', 'gender' => 'Male', 'dob' => '01/01/1990', 'country_phone_code' => '+960',
                'mobile_number' => '7770000', 'email' => 'v4.applicant@example.test', 'marital_status' => 'unmarried', 'address_line_one' => 'Street 1',
                'country' => (int) DB::table('countries')->value('id'), 'city' => 'Male', 'pin_code' => '20000', 'passport_no' => 'V4P123',
                'passport_expiry_date' => '01/01/2035', 'terms_conditions' => 'yes', 'select_months' => 6, 'notice_period' => 30,
                'job_title' => ['Cook'], 'employer_name' => ['Hotel'], 'work_country_name' => ['MV'], 'work_city' => ['Male'], 'total_experience' => [2],
                'work_start_date' => ['01/01/2020'], 'job_description_work' => ['Cooking'],
                'institute_name' => ['School'], 'educational_level' => ['High School'], 'country_educational' => ['MV'], 'city_educational' => ['Male'], 'pass_out_year' => [2008],
                'curriculum_file' => $pdf('cv.pdf'), 'passport' => $pdf('passport.pdf'), 'profile_picture' => $jpg('p.jpg'), 'full_length_photo' => $jpg('f.jpg'),
                'tempVideoReference_1' => $own, 'video_questionid_1' => 1, 'language_tempVideoReference_1' => 'English',
                'tempVideoReference_2' => $foreign, 'video_questionid_2' => 2, 'language_tempVideoReference_2' => 'English',
                'tempVideoReference_3' => $sameResortNotMine, 'video_questionid_3' => 3, 'language_tempVideoReference_3' => 'English',
            ], ['Accept' => 'application/json']);
        $res->assertOk()->assertJsonPath('success', true);
        $applicantId = (int) $res->json('application_id');

        $videos = DB::table('applicant_form_job_assessment')->where('applicant_form_id', $applicantId)->where('question_type', 'video')->pluck('video_path')->all();
        $this->assertSame(['own/video_own.webm'], $videos);
        $this->assertTrue(DB::table('temp_language_video_store')->where('id', $foreign)->exists(), 'a foreign temp video is untouched');
        $this->assertTrue(DB::table('temp_language_video_store')->where('id', $sameResortNotMine)->exists(), "another session's temp video is untouched");
    }

    // R11-D4: the logo's stored extension comes from the file content, not the uploaded name.
    public function test_d4_brand_logo_extension_comes_from_the_content()
    {
        config(['settings.storage_driver' => 'wasabi']);
        Storage::fake('wasabi');
        (new \ReflectionClass(StorageHelper::class))->setStaticPropertyValue('cachedDisk', null);
        (new \ReflectionClass(StorageHelper::class))->setStaticPropertyValue('cachedDriver', null);
        $png = UploadedFile::fake()->image('logo.png', 60, 60);
        $named = new UploadedFile($png->getPathname(), 'logo.html', 'image/png', null, true);

        $this->as('admin')->post(route('resort.updatesitesettings'), [
            'resort_id' => $this->resortId, 'currency' => 'Dollar', 'DollertoMVR' => '15.42', 'FinalApproval' => 8, 'profile_picture' => $named,
        ], ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])->assertOk()->assertJsonPath('success', true);
        $this->assertStringEndsWith('.png', (string) DB::table('resorts')->where('id', $this->resortId)->value('logo'));
    }

    // R11-D5: the hourly sweep clears every old temp/ copy whatever its name; applicant draft videos keep a day.
    public function test_d5_temp_sweep_covers_every_name_and_keeps_fresh_drafts()
    {
        $disk = Storage::disk(config('settings.storage_driver'));
        (new \ReflectionClass(StorageHelper::class))->setStaticPropertyValue('cachedDisk', null);
        $age = function (string $path, int $seconds) use ($disk) {
            StorageHelper::put($path, 'x');
            touch($disk->path($path), time() - $seconds);
        };
        $age('temp/sig_view_1_old.png', 7200);
        $age('temp/applicant-drafts/sess/old.webm', 2 * 86400);
        $age('temp/applicant-drafts/sess/fresh.webm', 7200);
        clearstatcache();

        $this->artisan('filemanagement:cleanup-temp-files')->assertExitCode(0);
        $this->assertFalse($disk->exists('temp/sig_view_1_old.png'));
        $this->assertFalse($disk->exists('temp/applicant-drafts/sess/old.webm'));
        $this->assertTrue($disk->exists('temp/applicant-drafts/sess/fresh.webm'));
    }

    // R11-D2: typed text starting with = + - @ is written as text (and ' -prefixed in CSV); numbers stay numbers.
    public function test_d2_spreadsheet_exports_never_write_formulas_from_data()
    {
        $export = new \App\Exports\ReportExport([['Name' => '=HYPERLINK("http://x","y")', 'N' => '-5', 'P' => '+960 777']], ['Name', 'N', 'P']);
        $tmp = tempnam(sys_get_temp_dir(), 'v4') . '.xlsx';
        file_put_contents($tmp, Excel::raw($export, ExcelFormat::XLSX));
        $sheet = IOFactory::load($tmp)->getActiveSheet();
        @unlink($tmp);
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('A2')->getDataType());
        $this->assertSame('=HYPERLINK("http://x","y")', $sheet->getCell('A2')->getValue());
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('B2')->getDataType());
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('C2')->getDataType());

        $csv = new \App\Exports\ReportExport([['Name' => '=1+2']], ['Name']);
        $csv->prefixFormulas = true;
        $this->assertStringContainsString("\"'=1+2\"", Excel::raw($csv, ExcelFormat::CSV));

        foreach ([\App\Exports\SurveyResultExport::class, \App\Exports\ResortShopkeeperPaymentsExport::class, \App\Exports\PaymentsExport::class,
                     \App\Exports\PromotionHistoryExport::class, \App\Exports\SalaryIncrementExport::class, \App\Exports\SelectedEmployeesExport::class,
                     \App\Exports\EmployeeAttendanceExport::class, \App\Exports\PaymentRequestExport::class, \App\Exports\LeaveSheet::class,
                     \App\Exports\ServiceChargeExport::class, \App\Exports\ConsolidateBudgetMainSheet::class] as $class) {
            $this->assertContains(WithCustomValueBinder::class, class_implements($class), $class);
        }

        // The consolidated budget sheet keeps its own Total / subtotal / roll-up formulas live; other formulas are text.
        $budget = (new \ReflectionClass(\App\Exports\ConsolidateBudgetMainSheet::class))->newInstanceWithoutConstructor();
        $ws = (new \PhpOffice\PhpSpreadsheet\Spreadsheet)->getActiveSheet();
        foreach (['A1' => '=SUM(K5:T5)', 'A2' => '=IF(I5>0,I5,H5)+SUM(J5:T5)', 'A3' => '=SUM(K5,K9,K12)'] as $ref => $formula) {
            $budget->bindValue($ws->getCell($ref), $formula);
            $this->assertSame(DataType::TYPE_FORMULA, $ws->getCell($ref)->getDataType(), $formula);
        }
        $budget->bindValue($ws->getCell('A4'), '=HYPERLINK("http://x","y")');
        $this->assertSame(DataType::TYPE_STRING, $ws->getCell('A4')->getDataType());
    }

    // R11-L6: Master Import (page, upload, template) is HR only, and the job re-checks the acting admin.
    public function test_l6_master_import_is_hr_only_and_the_job_rechecks()
    {
        $this->as('employee');
        $this->get(route('resort.Add.Employee'))->assertForbidden();
        $this->post(route('resort.Depat_Position_Emp_Import'), [])->assertForbidden();
        $this->get(route('resort.export.Employee'))->assertForbidden();

        $history = ImportHistory::create(['resort_id' => $this->resortId, 'module' => 'employee', 'file_name' => 'v4.xlsx', 'status' => 'queued',
            'created_by' => $this->admin('employee')->id]);
        (new ImportEmployeesJob($history->id, '/nonexistent/v4.xlsx', $this->resortId, $this->admin('employee')->id))->handle();
        $history->refresh();
        $this->assertSame('failed', $history->status);
        $this->assertSame('The user who started this import no longer has HR rights.', $history->failure_message);
    }

    // R11-L7: an email used in another resort is reported without naming its holder; same resort keeps the name.
    public function test_l7_convert_applicant_hides_a_foreign_email_holder()
    {
        DB::table('job_advertisements')->updateOrInsert(['Resort_id' => $this->resortId], ['FinalApproval' => 8, 'created_at' => now(), 'updated_at' => now()]);
        $pos = DB::table('resort_positions')->where('id', $this->emp('employee')->Position_id)->first();
        $vacancy = DB::table('vacancies')->insertGetId([
            'Resort_id' => $this->resortId, 'position' => $pos->id, 'department' => $pos->dept_id, 'Total_position_required' => 1,
            'budgeted' => 'Yes', 'required_starting_date' => now()->addMonth()->toDateString(), 'reporting_to' => $this->emp('hod.housekeeping')->id, 'rank' => (int) $pos->Rank,
            'division' => 0, 'employee_type' => 'Permanant', 'budgeted_salary' => 0, 'propsed_salary' => 0, 'service_charge' => 'NO', 'uniform' => 'NO',
            'recruitment' => 'Internal', 'status' => 'Active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $parent = DB::table('t_anotification_parents')->insertGetId(['Resort_id' => $this->resortId, 'V_id' => $vacancy, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([3 => 'Approved', 7 => 'Approved', 8 => 'ForwardedToNext'] as $rank => $status) {
            DB::table('t_anotification_children')->insert(['Parent_ta_id' => $parent, 'status' => $status, 'Approved_By' => $rank, 'created_at' => now(), 'updated_at' => now()]);
        }
        $applicant = DB::table('applicant_form_data')->insertGetId(['resort_id' => $this->resortId, 'Parent_v_id' => $vacancy, 'first_name' => 'V4', 'last_name' => 'Hire',
            'email' => 'v4.hire@example.test', 'marital_status' => 'unmarried', 'terms_conditions' => 'yes', 'NotiesPeriod' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('applicant_wise_statuses')->insert(['Applicant_id' => $applicant, 'status' => 'Contract Accepted', 'created_at' => now(), 'updated_at' => now()]);
        $foreign = DB::table('resort_admins')->where('resort_id', '!=', $this->resortId)->whereNotNull('email')->where('email', '!=', '')->first(['email', 'first_name', 'last_name']);
        $this->assertNotNull($foreign, 'needs an account in another resort');

        $this->as('hr');
        $res = $this->postJson(route('people.onboarding.convertApplicant'), ['applicant_id' => $applicant, 'override_email' => $foreign->email])
            ->assertStatus(422)->assertJsonPath('code', 'email_collision')->assertJsonPath('owner_name', null);
        if (trim((string) $foreign->first_name) !== '') {
            $this->assertStringNotContainsString(trim($foreign->first_name . ' ' . $foreign->last_name), $res->json('message'));
        }

        $gm = $this->admin('gm');
        $this->postJson(route('people.onboarding.convertApplicant'), ['applicant_id' => $applicant, 'override_email' => $gm->email])
            ->assertStatus(422)->assertJsonPath('owner_name', trim($gm->first_name . ' ' . $gm->last_name));
    }

    // R11-L8: a foreign escort id on an itinerary shows nobody (no name/phone of another resort's employee).
    public function test_l8_itinerary_escort_from_another_resort_is_not_shown()
    {
        $foreign = DB::table('employees as e')->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->where('e.resort_id', '!=', $this->resortId)->where('e.status', 'Active')->first(['e.id']);
        $this->assertNotNull($foreign, 'needs an active employee in another resort');
        DB::table('employee_itineraries')->insert([
            'resort_id' => $this->resortId, 'employee_id' => $this->emp('employee')->id, 'template_id' => 0, 'greeting_message' => 'Hi',
            'arrival_date' => now()->toDateString(), 'arrival_time' => '10:00', 'entry_pass_file' => '', 'flight_ticket_file' => '',
            'pickup_employee_id' => $foreign->id, 'accompany_medical_employee_id' => $foreign->id, 'hotel_name' => 'H', 'hotel_contact_no' => '1',
            'booking_reference' => 'B', 'hotel_address' => 'A', 'medical_center_name' => 'M', 'medical_center_contact_no' => '1', 'medical_type' => 'T',
            'approx_time' => '1h', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->mobileAs('employee');
        $this->getJson('/api/on-boarding/on-boarding-dashboard')->assertOk()
            ->assertJsonPath('on_boarding_data.pickup_employee_name', '')
            ->assertJsonPath('on_boarding_data.medical_employee_name', '');
    }

    // W1-C: new positions get View on My/Team Reviews; the settings/benefit-grid pages have a creating migration; the
    // review-grant migration finds a renamed Performance module; the seeder lists resort.sitesettings once.
    public function test_w1c_review_grants_module_pages_and_seeder()
    {
        $viewPerm = config('settings.resort_permissions.view');
        $reviewPages = DB::table('module_pages')->whereIn('internal_route', ['Performance.Review.mySelf', 'Performance.Review.myTeam'])->pluck('id');
        $this->assertCount(2, $reviewPages, 'precondition: both review pages exist');

        $this->as('hr');
        $position = ResortPosition::create(['resort_id' => $this->resortId, 'dept_id' => $this->emp('employee')->Dept_id, 'position_title' => 'V4 Helper',
            'code' => 'V4H', 'short_title' => '', 'status' => 'active', 'Rank' => 6]);
        foreach ($reviewPages as $pageId) {
            $this->assertTrue(DB::table('resort_interal_pages_permissions')->where('position_id', $position->id)->where('page_id', $pageId)
                ->where('Permission_id', $viewPerm)->exists(), "view on page {$pageId}");
        }

        // renamed module: the 12_11 grant still works
        DB::table('resort_interal_pages_permissions')->where('position_id', $position->id)->whereIn('page_id', $reviewPages)->delete();
        DB::table('modules')->whereRaw('LOWER(TRIM(module_name)) = ?', ['performance'])->update(['module_name' => 'Performance Management']);
        (require base_path('database/migrations/2026_12_11_100000_grant_performance_review_pages_view.php'))->up();
        $this->assertSame(2, DB::table('resort_interal_pages_permissions')->where('position_id', $position->id)->whereIn('page_id', $reviewPages)
            ->where('Permission_id', $viewPerm)->count());

        // creating migration for resort.sitesettings / resort.benifitgrid.index
        DB::table('module_pages')->whereIn('internal_route', ['resort.sitesettings', 'resort.benifitgrid.index'])
            ->update(['internal_route' => DB::raw("CONCAT('v4-moved-', internal_route)")]);
        (require base_path('database/migrations/2026_12_14_100000_ensure_settings_and_benefit_grid_module_pages.php'))->up();
        $settings = DB::table('modules')->where('module_name', 'Settings')->value('id');
        $wfp = DB::table('modules')->where('module_name', 'Workforce Planning')->value('id');
        $this->assertEquals($settings, DB::table('module_pages')->where('internal_route', 'resort.sitesettings')->value('Module_Id'));
        $this->assertEquals($wfp, DB::table('module_pages')->where('internal_route', 'resort.benifitgrid.index')->value('Module_Id'));

        $this->assertSame(1, substr_count(file_get_contents(base_path('database/seeders/ResortModulePagesSeeder.php')), '"resort.sitesettings"'));
    }

    // Follow-up 1: the email-collision prompt escapes the applicant's name/email (from the public form) before building HTML.
    public function test_followup_collision_prompt_escapes_applicant_values()
    {
        $html = $this->as('hr')->get(route('people.onboarding.index'))->assertOk()->getContent();
        $this->assertStringContainsString('esc(body.applicant_name)', $html);
        $this->assertStringContainsString('esc(body.conflicting_email)', $html);
        $this->assertStringNotContainsString('${body.applicant_name}', $html);
        $this->assertStringNotContainsString('${body.conflicting_email}', $html);
    }

    // Follow-up 2: the PIP/PDP form escapes saved answers (incl. rating cells) before writing them into value="...".
    public function test_followup_pip_view_escapes_saved_answers()
    {
        $employee = $this->emp('employee');
        $form = Professionalform::create(['resort_id' => $this->resortId, 'FormName' => 'V4 PIP view', 'form_type' => 'pip',
            'form_structure' => json_encode([['type' => 'text', 'name' => 'goal'], ['type' => 'ratingTable', 'name' => 'rt', 'columnHeadings' => 'A', 'rowLabels' => 'R']])]);
        $payload = '"><script>alert(1)</script>';
        $plan = EmployeePipPlan::create(['resort_id' => $this->resortId, 'employee_id' => $employee->id, 'position_id' => $employee->Position_id,
            'template_id' => $form->id, 'duration' => '30 days', 'status' => 'Active', 'response_data' => json_encode(['goal' => $payload, 'rt_0_0' => $payload])]);

        $html = $this->as('employee')->get(route('Performance.pip.view', $plan->id))->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html, 'the saved data is JSON-hex-encoded in the page');
        $this->assertStringContainsString("value=\"' + escAttr(value) + '\"", $html);
        $this->assertStringContainsString("value=\"' + escAttr(cellVal) + '\"", $html);
        $this->assertStringNotContainsString("value=\"' + value + '\"", $html);
        $this->assertStringNotContainsString("value=\"' + cellVal + '\"", $html);
    }

    // Follow-up 3: raw fputcsv exports neutralise formula-like text with a leading ' (numbers and "-" untouched).
    public function test_followup_raw_csv_export_neutralises_formulas()
    {
        $this->assertSame(["'=1+2", '-5', '-', "'@x", 'ok'], Common::csvSafeRow(['=1+2', '-5', '-', '@x', 'ok']));

        $res = $this->as('hr')->get(route('resort.export.attandanceHisotry', [
            'id' => $this->emp('employee')->id, 'start_date' => '=HYPERLINK("http://x","y")', 'end_date' => '+1+1',
        ]))->assertOk();
        $csv = $res->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'+1+1", $csv);
    }
}

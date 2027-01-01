<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\GrivanceSubmissionModel;
use App\Models\ResortAdmin;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** N6: an anonymous grievance stores nothing that leads to its filer; the filer checks the status with a code. */
class AnonymousGrievanceTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private array $form;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);
        $cat = DB::table('grievance_categories')->insertGetId(['resort_id' => $this->resortId, 'Category_Name' => 'T']);
        $sub = DB::table('grievance_subcategories')->insertGetId(['resort_id' => $this->resortId, 'Grievance_Cat_id' => $cat, 'Sub_Category_Name' => 'T']);
        $this->form = ['Grivance_Cat_id' => $cat, 'Grivance_Sub_cat' => $sub, 'date' => '2026-12-31', 'Grivance_description' => 'Unsafe ladder',
            'Grivance_Eexplination_description' => 'Replace the ladder', 'location' => 'Workshop', 'Anonymous' => 'option2'];
    }

    private function app(string $login): void
    {
        $this->app['auth']->forgetGuards();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        Passport::actingAs(ResortAdmin::find($this->emp($login)->Admin_Parent_id), [], 'api');
    }

    private function fromApp(array $extra = [])
    {
        $this->app('employee');
        return $this->post('/api/grievance/grievance-store', $extra + $this->form
            + ['Grivance_date_time' => '2026-12-30 10:00:00', 'grievance_informally' => 'No'], ['Accept' => 'application/json']);
    }

    private function assertNoTrace(GrivanceSubmissionModel $case, string $login): void
    {
        $filer = $this->emp($login);
        $row = $case->getAttributes();
        $this->assertSame([null, null, null], [$row['Employee_id'], $row['created_by'], $row['modified_by']]);
        $this->assertStringEndsWith('00:00:00', $row['created_at'], 'only the day is kept');
        $name = $filer->resortAdmin->first_name . ' ' . $filer->resortAdmin->last_name;
        $this->assertStringNotContainsString($name, json_encode($row));
        foreach (DB::table('resort_notifications')->where('request_id', $case->id)->where('module', 'like', '%rievance%')->get() as $n) {
            $this->assertNull($n->created_by);
            $this->assertStringNotContainsString($name, $n->message);
        }
    }

    public function test_the_app_files_a_case_without_any_link_and_the_code_opens_its_status()
    {
        $folders = DB::table('child_file_management')->count();
        $res = $this->fromApp(['attachments' => [UploadedFile::fake()->image('my-name-cv.jpg'), UploadedFile::fake()->create('letter from me.pdf', 10, 'application/pdf')]])->assertOk();
        $code = $res->json('case_code');
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/', $code);
        $case = GrivanceSubmissionModel::where('resort_id', $this->resortId)->latest('id')->first();
        $this->assertNoTrace($case, 'employee');
        $this->assertSame('attachment-1.jpg,attachment-2.pdf', $case->Attachements);
        $this->assertSame($folders, DB::table('child_file_management')->count(), 'nothing in an employee folder');
        $this->assertStringNotContainsString(str_replace('-', '', $code), json_encode($case->getAttributes()), 'only the hash is stored');

        // My grievances cannot list it, not even for the filer; the code does, typed in any style, for anyone who holds it.
        $this->assertNotContains($case->id, array_column($this->getJson('/api/grievance/my-grievances')->assertOk()->json('data'), 'id'));
        $this->postJson('/api/grievance/anonymous-status', ['code' => strtolower(str_replace('-', ' ', $code))])->assertOk()
            ->assertJsonPath('data.grievance_id', $case->Grivance_id)->assertJsonPath('data.status', 'Pending')->assertJsonMissingPath('data.id');
        DB::table('grivance_submission_models')->where('id', $case->id)->update(['status' => 'rejected', 'Rejection_reason' => 'No proof']);
        $this->as('hr')->postJson(route('GrievanceAndDisciplinery.grivance.anonymousStatus'), ['code' => $code])->assertOk()
            ->assertJsonPath('data.reason', 'No proof');
        foreach (['', 'AAAA-AAAA-AAAA', null] as $wrong) {
            $this->postJson(route('GrievanceAndDisciplinery.grivance.anonymousStatus'), ['code' => $wrong])->assertNotFound();
        }
    }

    public function test_the_portal_ignores_a_sent_name_and_the_case_pages_still_open()
    {
        $html = $this->as('hr')->get(route('GrievanceAndDisciplinery.grivance.CreateGrivance'))->assertOk()->getContent();
        $this->assertStringContainsString('name="Anonymous"', $html);
        $res = $this->as('hr')->postJson(route('GrievanceAndDisciplinery.grivance.GrievanceSubmiteStore'),
            $this->form + ['Employee_id' => base64_encode((string) $this->emp('employee')->id)])->assertOk();
        $this->assertNotEmpty($res->json('case_code'));
        $case = GrivanceSubmissionModel::where('resort_id', $this->resortId)->latest('id')->first();
        $this->assertNoTrace($case, 'employee');
        $this->assertNoTrace($case, 'hr');

        $id = base64_encode((string) $case->id);
        $this->as('hr')->get(route('GrievanceAndDisciplinery.config.Investigation', $id))->assertOk()->assertSee('Filed anonymously');
        $this->as('hr')->get(route('GrievanceAndDisciplinery.config.Investigationinfo', $id))->assertOk()->assertSee('Filed anonymously');
        DB::table('grivance_submission_models')->where('id', $case->id)->update(['status' => 'resolved']);
        $history = $this->as('hr')->getJson(route('GrievanceAndDisciplinery.Disciplinary.HistoryAndLogs'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $this->assertStringContainsString($case->Grivance_id, $history->getContent());

        // Without the box, or with Confidential ticked as well, a name is still needed and kept (masked).
        $this->as('hr')->postJson(route('GrievanceAndDisciplinery.grivance.GrievanceSubmiteStore'), ['Anonymous' => null] + $this->form)->assertStatus(422);
        $this->as('hr')->postJson(route('GrievanceAndDisciplinery.grivance.GrievanceSubmiteStore'), ['Confidential' => 'option1',
            'Employee_id' => base64_encode((string) $this->emp('employee')->id)] + $this->form)->assertOk()->assertJsonMissingPath('case_code');
        $masked = GrivanceSubmissionModel::where('resort_id', $this->resortId)->latest('id')->first();
        $this->assertSame(['Yes', $this->emp('employee')->id], [$masked->Grivance_Submission_Type, (int) $masked->Employee_id]);
    }

    public function test_nobody_can_ask_who_filed_it_or_appeal_it()
    {
        $this->fromApp()->assertOk();
        $case = GrivanceSubmissionModel::where('resort_id', $this->resortId)->latest('id')->first();
        $this->assertFalse(Common::canViewGrievanceIdentity($case, $this->emp('hr')->id));
        DB::table('grivance_submission_models')->where('id', $case->id)->update(['status' => 'resolved']);
        $this->as('hod.engineering')->postJson(route('GrievanceAndDisciplinery.Appeals.Store'), ['grievance_id' => $case->id, 'reason' => 'mine'])
            ->assertJsonMissing(['success' => true]);
    }
}

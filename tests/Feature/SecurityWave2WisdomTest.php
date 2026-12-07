<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Jobs\SyncCompanyPolicies;
use App\Models\FilemangementSystem;
use App\Models\ResortAdmin;
use App\Services\Wisdom\OpenRouterClient;
use App\Services\Wisdom\PolicyLibrary;
use App\Services\Wisdom\WisdomAccess;
use App\Services\Wisdom\WisdomTools;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use App\Helpers\StorageHelper;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/**
 * Security wave 2 (Wisdom AI) + wave 1 leftovers: WAI tool gating and data minimisation, the logout-during-answer
 * session check, the company-policy index (HR uploads only, withdrawn when the folder goes), promotion rank, the HR
 * department rule and explicit-field employee lookups. Providers and the AI service are always faked.
 */
class SecurityWave2WisdomTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Mail::fake();
        // The demo builder fakes every URL with one '*' stub; start from a clean fake so each test's stubs apply.
        Http::swap(new HttpFactory());
        Http::preventStrayRequests();
    }

    private function wisdomCtx(): array
    {
        $this->as('hr'); // HR Director: the only WAI tier today
        return WisdomAccess::context();
    }

    private function hrDeptId(): int
    {
        return (int) DB::table('resort_departments')->where('resort_id', $this->resortId)->where('name', 'Human Resources')->value('id');
    }

    // ---- N5 -------------------------------------------------------------------------------------------------------

    public function test_n5_logging_out_while_wai_answers_returns_401_and_does_not_resave_the_session()
    {
        $this->as('hr');
        $handler = $this->app['session']->driver()->getHandler();
        $fake = new class extends OpenRouterClient {
            public bool $logout = false;
            public function chat(array $ctx, array $history): array
            {
                if ($this->logout) { // the browser logs out in another tab while the provider is answering
                    app('session')->driver()->getHandler()->destroy(session()->getId());
                }
                return ['ok' => true, 'reply' => 'Answer.', 'error' => null];
            }
        };
        $this->app->instance(OpenRouterClient::class, $fake);

        $id = Str::random(40);
        $handler->write($id, serialize([]));
        $this->withCredentials()->withCookie(config('session.cookie'), $id)
            ->postJson(route('resort.wisdom.chat'), ['message' => 'How many staff?'])->assertOk();

        $fake->logout = true;
        $id = Str::random(40);
        $handler->write($id, serialize([]));
        $this->withCredentials()->withCookie(config('session.cookie'), $id)
            ->postJson(route('resort.wisdom.chat'), ['message' => 'How many staff?'])->assertStatus(401);
        $this->assertSame('', $handler->read($id), 'the logged-out session must stay gone');
    }

    // ---- N7 / Part 8 -----------------------------------------------------------------------------------------------

    public function test_n7_a_tool_not_offered_to_the_tier_is_refused_and_tool_results_are_capped()
    {
        $ctx = $this->wisdomCtx();
        config(['services.openrouter.key' => 'test-key', 'services.openrouter.base_url' => 'https://openrouter.test/api/v1', 'services.openrouter.model' => 'test/model']);
        $call = fn ($id, $name) => ['id' => $id, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => '{}']];
        Http::fake(['openrouter.test/*' => Http::sequence()
            ->push(['choices' => [['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [
                $call('c1', 'get_survey_participation'), // hidden: replaced by the data catalog
                $call('c2', 'run_read_query'),           // retired SQL tool
            ]]]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5]])
            ->push(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Done.']]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5]])]);

        $client = new OpenRouterClient();
        $out = $client->chat($ctx, [['role' => 'user', 'content' => 'Who has not answered the survey?']]);

        $this->assertTrue($out['ok']);
        $second = Http::recorded()[1][0]->data();
        $tools = collect($second['messages'])->where('role', 'tool')->values();
        $this->assertCount(2, $tools);
        foreach ($tools as $t) {
            $this->assertStringContainsString('is not available', $t['content']);
        }
        $this->assertNotContains('run_read_query', array_map(fn ($t) => $t['function']['name'], WisdomTools::definitions($ctx)));
    }

    public function test_n7_anonymous_survey_participation_gives_counts_only()
    {
        $ctx = $this->wisdomCtx();
        $emp = $this->emp('employee');
        $sid = DB::table('parent_surveys')->insertGetId(['resort_id' => $this->resortId, 'Surevey_title' => 'Wave2 Pulse', 'survey_privacy_type' => 'Anonymous', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('survey_employees')->insert(['Parent_survey_id' => $sid, 'Emp_id' => $emp->id, 'emp_status' => 'no']);

        $r = WisdomTools::execute('get_survey_participation', ['survey' => 'Wave2 Pulse'], $ctx);
        $this->assertSame(1, $r['pending']);
        $this->assertIsString($r['non_respondents']);

        DB::table('parent_surveys')->where('id', $sid)->update(['survey_privacy_type' => 'Neutral']);
        $r = WisdomTools::execute('get_survey_participation', ['survey' => 'Wave2 Pulse'], $ctx);
        $this->assertCount(1, $r['non_respondents']);
    }

    public function test_n6_appraisal_comes_from_this_resorts_cycles_only()
    {
        $ctx = $this->wisdomCtx();
        $emp = $this->emp('employee');
        $otherResort = (int) DB::table('resorts')->where('id', '!=', $this->resortId)->value('id');
        $cycle = DB::table('performance_cycles')->insertGetId(['resort_id' => $otherResort, 'Cycle_Name' => 'Other', 'Start_Date' => now(), 'End_Date' => now(), 'CycleSummary' => '-', 'created_at' => now(), 'updated_at' => now()]);
        // Same Emp_id code in another resort's cycle, newest row.
        DB::table('performa_child_cycles')->insert(['Parent_cycle_id' => $cycle, 'Emp_main_id' => $emp->Emp_id, 'self_review_status' => 'LEAKED', 'created_at' => now(), 'updated_at' => now()]);

        $r = WisdomTools::execute('get_employee_performance', ['name' => $emp->Emp_id], $ctx);
        $this->assertNotSame('LEAKED', $r['latest_appraisal']['self_review'] ?? null);
    }

    public function test_find_employee_keeps_passport_numbers_from_the_provider_and_confidential_cases_load()
    {
        $ctx = $this->wisdomCtx();
        $emp = $this->emp('employee');
        DB::table('employees')->where('id', $emp->id)->update(['passport_number' => 'ZX9988776']);

        $r = WisdomTools::execute('find_employee', ['name' => $emp->Emp_id], $ctx);
        $this->assertSame(1, $r['matches']);
        $this->assertArrayNotHasKey('passport_number', $r['employees'][0]);
        $this->assertStringNotContainsString('ZX9988776', json_encode($r));

        $cat = DB::table('grievance_categories')->insertGetId(['resort_id' => $this->resortId, 'Category_Name' => 'Harassment', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('grivance_submission_models')->insert(['resort_id' => $this->resortId, 'Grivance_id' => 'GW2-1', 'Committee_id' => 0, 'Grivance_Cat_id' => $cat,
            'Grivance_Sub_cat' => 0, 'Employee_id' => $emp->id, 'grievance_informally' => 'No', 'Gm_Resoan' => '', 'Grivance_Submission_Type' => 'No',
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $r = WisdomTools::execute('get_confidential_cases', [], $ctx);
        $this->assertArrayNotHasKey('error', $r);
        $this->assertSame('Harassment', $r['cases'][0]['category']);
    }

    // ---- W2-5 / W2-7 -----------------------------------------------------------------------------------------------

    private function policyFile(int $folderId, string $name, int $uploader): int
    {
        $path = "policies-test/" . Str::random(8) . '.txt';
        StorageHelper::disk()->put($path, 'Notice period is 30 days.');
        return DB::table('child_file_management')->insertGetId(['resort_id' => $this->resortId, 'Parent_File_ID' => $folderId, 'File_Name' => $name,
            'NewFileName' => $name, 'File_Type' => 'text/plain', 'File_Size' => 1, 'File_Path' => $path, 'File_Extension' => 'txt',
            'File_Upload_By' => $uploader, 'File_Upload_Date' => now()->toDateString(), 'File_Upload_Time' => now()->toTimeString(), 'File_Upload_IP' => '127.0.0.1',
            'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_w2_5_only_hr_uploads_are_indexed_and_w2_7_a_renamed_policy_folder_is_withdrawn()
    {
        config(['services.ai_service.url' => 'http://ai.test', 'services.wisdom_ai.internal_key' => 'k']);
        $hrAdmin = ResortAdmin::where('email', 'hr@demo.thewisdom.ai')->value('id');
        $outsider = ResortAdmin::where('email', 'hod.kitchen@demo.thewisdom.ai')->value('id');
        $folder = DB::table('filemangement_systems')->insertGetId(['resort_id' => $this->resortId, 'Folder_unique_id' => Str::random(10), 'Folder_Name' => 'Company Policies',
            'UnderON' => 0, 'Folder_Type' => 'uncategorized', 'created_at' => now(), 'updated_at' => now()]);
        $hrFile = $this->policyFile($folder, 'Handbook.txt', $hrAdmin);
        $planted = $this->policyFile($folder, 'Handbook.txt', $outsider);   // newer, same name, not HR
        $plantedOther = $this->policyFile($folder, 'Fake.txt', $outsider);

        Http::fake([
            "ai.test/policies/{$this->resortId}" => Http::response(['documents' => [['file_id' => $planted]]]),
            'ai.test/policies/index' => Http::response(['chunks' => 1]),
            'ai.test/policies/*' => Http::response(['deleted' => true]),
        ]);
        $r = PolicyLibrary::sync($this->resortId);

        $this->assertSame(1, $r['indexed']);
        $this->assertSame(1, $r['removed']);
        $indexedIds = Http::recorded(fn (HttpRequest $q) => str_ends_with($q->url(), '/policies/index'))
            ->map(fn ($pair) => (int) collect($pair[0]->data())->firstWhere('name', 'file_id')['contents'])->values()->all();
        $this->assertSame([$hrFile], $indexedIds);
        Http::assertSent(fn (HttpRequest $q) => $q->method() === 'DELETE' && str_ends_with($q->url(), "/policies/{$this->resortId}/{$planted}"));

        // W2-7: renaming the folder (RenameFile writes `Folder_name`) queues a sync, and the hourly command still
        // syncs this resort although it has no policy folder any more — withdrawing the indexed file.
        Queue::fake();
        $this->as('hr');
        $f = FilemangementSystem::find($folder);
        $f->Folder_name = 'Old stuff';
        $f->save();
        Queue::assertPushed(SyncCompanyPolicies::class, fn ($job) => $job->resortId === $this->resortId);

        Http::swap(new HttpFactory());
        Http::fake([
            'ai.test/policies/*' => fn (HttpRequest $q) => $q->method() === 'GET' ? Http::response(['documents' => [['file_id' => $hrFile]]]) : Http::response(['deleted' => true]),
            '*' => Http::response(['documents' => []]),
        ]);
        $this->artisan('wisdom:sync-policies')->assertSuccessful();
        Http::assertSent(fn (HttpRequest $q) => $q->method() === 'DELETE' && str_ends_with($q->url(), "/policies/{$this->resortId}/{$hrFile}"));
    }

    // ---- W2-4 ------------------------------------------------------------------------------------------------------

    public function test_w2_4_confirm_takes_rank_from_the_position_and_nobody_confirms_their_own()
    {
        $emp = $this->emp('employee');
        $pos = DB::table('resort_positions')->where('resort_id', $this->resortId)->whereNotNull('Rank')->where('id', '!=', $emp->Position_id)->first();
        $hr = $this->emp('hr');
        $promo = DB::table('employee_promotions')->insertGetId(['resort_id' => $this->resortId, 'employee_id' => $emp->id, 'current_position_id' => $emp->Position_id,
            'new_position_id' => $pos->id, 'new_level' => (int) $pos->Rank === 1 ? 2 : 1, 'new_salary' => 1000, 'status' => 'Approved',
            'created_by' => $hr->Admin_Parent_id, 'modified_by' => $hr->Admin_Parent_id, 'created_at' => now(), 'updated_at' => now()]);
        $own = DB::table('employee_promotions')->insertGetId(['resort_id' => $this->resortId, 'employee_id' => $hr->id, 'current_position_id' => $hr->Position_id,
            'new_position_id' => $pos->id, 'new_level' => 1, 'new_salary' => 1, 'status' => 'Approved',
            'created_by' => $hr->Admin_Parent_id, 'modified_by' => $hr->Admin_Parent_id, 'created_at' => now(), 'updated_at' => now()]);

        $this->as('hr')->postJson(route('promotion.confirm'), ['promotionId' => $own])->assertForbidden();
        $this->as('hr')->postJson(route('promotion.confirm'), ['promotionId' => $promo])->assertOk();
        $this->assertSame((int) $pos->Rank, (int) DB::table('employees')->where('id', $emp->id)->value('rank'));

        // A line employee cannot initiate a promotion.
        $this->as('employee')->post(route('promotion.submit'), ['select_employee' => $emp->id])->assertSessionHasErrors('select_employee');
    }

    // ---- HR department rule (Part 8) -------------------------------------------------------------------------------

    public function test_only_the_hr_head_may_move_someone_into_hr()
    {
        $hrDept = $this->hrDeptId();
        $kitchen = $this->emp('hod.kitchen');
        $this->as('hod.kitchen');
        $this->assertFalse(Common::canAssignToHrDepartment($hrDept));
        $this->assertTrue(Common::canAssignToHrDepartment($kitchen->Dept_id));
        $this->as('hr');
        $this->assertTrue(Common::canAssignToHrDepartment($hrDept));

        $cook = \App\Models\Employee::where('resort_id', $this->resortId)->where('Dept_id', $kitchen->Dept_id)->where('id', '!=', $kitchen->id)->firstOrFail();
        $hrPos = DB::table('resort_positions')->where('resort_id', $this->resortId)->where('dept_id', $hrDept)->value('id');
        $this->as('hod.kitchen')->postJson(route('people.transfer.store'), [
            'employee_name' => $cook->id, 'target_dep' => $hrDept, 'target_pos' => $hrPos, 'effective_date' => now()->addWeek()->format('d/m/Y'),
            'transfer_status' => 'Permanent', 'reporting_manager' => $kitchen->id,
        ])->assertForbidden();
    }

    // Verify round 2: promotion into an HR-rights position (rank 3) inside the same department also needs the HR head.
    public function test_promotion_into_an_hr_role_needs_the_hr_head()
    {
        $kitchen = $this->emp('hod.kitchen');
        $cook = \App\Models\Employee::where('resort_id', $this->resortId)->where('Dept_id', $kitchen->Dept_id)->where('id', '!=', $kitchen->id)->firstOrFail();
        $rank3 = DB::table('resort_positions')->insertGetId(['resort_id' => $this->resortId, 'dept_id' => $kitchen->Dept_id, 'position_title' => 'Kitchen HR Officer',
            'Rank' => 3, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);   // DB insert: the position hook itself is tested elsewhere
        $before = DB::table('employee_promotions')->where('employee_id', $cook->id)->count();
        $r = $this->as('hod.kitchen')->postJson(route('promotion.submit'), ['select_employee' => $cook->id, 'new_position' => $rank3,
            'effective_date' => now()->addWeek()->format('d/m/Y'), 'new_salary' => 900]);
        $this->assertFalse($r->isOk() && $r->json('success') === true);
        $this->assertSame($before, DB::table('employee_promotions')->where('employee_id', $cook->id)->count());
        $this->as('hod.kitchen');
        $this->assertFalse(Common::canAssignToPosition($rank3));
        $this->as('hr');
        $this->assertTrue(Common::canAssignToPosition($rank3));
    }

    // ---- W1-1 ------------------------------------------------------------------------------------------------------

    public function test_w1_1_employee_lookups_return_only_the_fields_the_forms_use()
    {
        $emp = $this->emp('employee');
        DB::table('employees')->where('id', $emp->id)->update(['passport_number' => 'ZX1234567']);

        $r = $this->as('hr')->getJson(route('GrievanceAndDisciplinery.grivance.GetEmployeeDetails', ['emp' => base64_encode($emp->id)]))->assertOk();
        $this->assertSame(['Emp_id', 'DepartmentName', 'PositionName'], array_keys($r->json('data.Employee')));

        $r = $this->as('hr')->postJson(route('Performance.Meeting.GetPerformanceEmp'), ['searchValue' => ''])->assertOk();
        $this->assertSame(['Emp_id', 'positionName', 'profileImg', 'EmployeeName'], array_keys($r->json('data.0')));
        $this->assertStringNotContainsString('ZX1234567', $r->getContent());
    }
}

<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\Employee;
use App\Models\ResortAdmin;
use App\Models\ResortDepartment;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Passport\Passport;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/**
 * Security verification round 2, developer 1: grievance identity (M1/M2), vacancy approval (M3), positions (M4),
 * HR-by-name (M5), name rule / upload list, personal-folder root (L3), leaver clean-up (L1).
 */
class SecurityVerify2DevOneTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Mail::fake();
        // FCM push is raw curl: no device tokens in this resort unless a test sets a fake one.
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

    private ?int $grievanceCat = null;

    private function grievance(Employee $by, ?string $type, string $status, string $code): int
    {
        $cat = $this->grievanceCat ??= DB::table('grievance_categories')->insertGetId(['resort_id' => $this->resortId, 'Category_Name' => 'V2 Category', 'created_at' => now(), 'updated_at' => now()]);
        return DB::table('grivance_submission_models')->insertGetId([
            'resort_id' => $this->resortId, 'Grivance_id' => $code, 'Committee_id' => 0, 'Grivance_Cat_id' => $cat, 'Grivance_Sub_cat' => 0,
            'Employee_id' => $by->id, 'grievance_informally' => 'No', 'Gm_Resoan' => '', 'Grivance_Submission_Type' => $type,
            'Grivance_Eexplination_description' => 'v2 note', 'SentToGM' => 'No', 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // M1: a grievance notification never names its creator (the confidential/anonymous submitter); leave still does.
    public function test_m1_notification_actor_only_for_allow_listed_modules()
    {
        $hr = $this->emp('hr');
        $submitter = $this->emp('employee');
        $note = fn (string $module) => DB::table('resort_notifications')->insertGetId([
            'resort_id' => $this->resortId, 'user_id' => $hr->id, 'module' => $module, 'type' => 'x', 'message' => 'x',
            'status' => 'unread', 'created_by' => $submitter->Admin_Parent_id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $grievance = $note('Employee Grievance');
        $disclosure = $note('Grievance Identity Disclosure Response');
        $leave = $note('Leave');

        $this->mobileAs('hr');
        $rows = collect($this->getJson('api/notification/employee-in-app-notification')->assertOk()->json('notification_data'))->keyBy('id');
        $this->assertNull($rows[$grievance]['actor']);
        $this->assertNull($rows[$disclosure]['actor']);
        $this->assertEquals($submitter->Admin_Parent_id, $rows[$leave]['actor']['user_id']);
    }

    // M2: the grievance list/history JSON carries no identity for confidential/anonymous rows; filters don't match them.
    public function test_m2_grievance_lists_never_send_a_masked_identity()
    {
        $secret = $this->emp('employee');
        $open = $this->emp('supervisor');
        $this->grievance($secret, 'Yes', 'pending', 'V2-CONF');
        $this->grievance($secret, 'No', 'pending', 'V2-ANON');
        $this->grievance($open, 'NotApplicable', 'pending', 'V2-OPEN');

        $this->as('hr');
        $res = $this->getJson(route('GrievanceAndDisciplinery.grivance.GrivanceIndex'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $rows = collect($res->json('data'))->keyBy('Grievance_Id');
        $this->assertStringContainsString('Confidential', $rows['V2-CONF']['Grivance_EmployeeName']);
        $this->assertSame('Confidential', $rows['V2-CONF']['Confidentiality']);
        $this->assertSame('Anonymous', $rows['V2-ANON']['Confidentiality']);
        $this->assertArrayNotHasKey('get_employee', $rows['V2-CONF']);
        $this->assertArrayNotHasKey('Employee_id', $rows['V2-CONF']);
        $this->assertStringNotContainsString($secret->Emp_id, $res->getContent());
        $this->assertStringContainsString(e($open->resortAdmin->first_name), $rows['V2-OPEN']['Grivance_EmployeeName']);

        // History (resolved cases): masked row shows no department/photo, and searching by the person finds nothing.
        $this->grievance($secret, 'Yes', 'resolved', 'V2-HCONF');
        $this->grievance($open, 'NotApplicable', 'resolved', 'V2-HOPEN');
        $history = fn (array $q) => collect($this->getJson(route('GrievanceAndDisciplinery.Disciplinary.HistoryAndLogs', $q), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->json('data'))->keyBy('ID');
        $all = $history([]);
        $this->assertSame('-', $all['V2-HCONF']['Department']);
        $this->assertStringNotContainsString('<img', $all['V2-HCONF']['Employee_Name']);
        $this->assertArrayNotHasKey('first_name', $all['V2-HCONF']);
        $this->assertFalse($history(['emp' => $secret->id])->has('V2-HCONF'), 'employee filter must not single out a confidential complainant');
        $this->assertFalse($history(['search' => $secret->resortAdmin->last_name])->has('V2-HCONF'), 'name search must not match a masked row');
        $this->assertTrue($history(['emp' => $open->id])->has('V2-HOPEN'));
    }

    // M3: only the HR head / master admin sets the final approval, to a configured rank.
    public function test_m3_final_approval_is_hr_head_only_and_validated()
    {
        $this->as('gm')->postJson(route('ta.finalApproval.save'), ['FinalApproval' => '3'])->assertForbidden();
        $this->as('gm')->postJson(route('resort.ta.FinalApproval'), ['FinalApproval' => '3'])->assertForbidden();
        $this->as('hr')->postJson(route('ta.finalApproval.save'), ['FinalApproval' => '5'])->assertStatus(422);
        $this->as('hr')->postJson(route('ta.finalApproval.save'), ['FinalApproval' => '7'])->assertOk();
        $this->assertSame(7, (int) Common::TaFinalApproval($this->resortId));
    }

    // M3: own stage only (no fallback to the posted row), posted row must belong to the request, creator never approves;
    // Finance reaches the approval action but not the config pages.
    public function test_m3_vacancy_approval_cannot_be_forged()
    {
        $hr = $this->emp('hr');
        $positionId = $this->emp('employee')->Position_id;
        $vacancy = DB::table('vacancies')->insertGetId(['Resort_id' => $this->resortId, 'position' => $positionId, 'Total_position_required' => 1,
            'status' => 'Active', 'created_by' => $hr->Admin_Parent_id, 'created_at' => now(), 'updated_at' => now()]);
        $parent = DB::table('t_anotification_parents')->insertGetId(['Resort_id' => $this->resortId, 'V_id' => $vacancy, 'created_at' => now(), 'updated_at' => now()]);
        $child = [];
        foreach ([3, 7, 8] as $rank) {
            $child[$rank] = DB::table('t_anotification_children')->insertGetId(['Parent_ta_id' => $parent, 'status' => 'Active', 'Approved_By' => $rank, 'created_at' => now(), 'updated_at' => now()]);
        }
        $otherParent = DB::table('t_anotification_parents')->insertGetId(['Resort_id' => $this->resortId, 'V_id' => $vacancy, 'created_at' => now(), 'updated_at' => now()]);
        $foreignChild = DB::table('t_anotification_children')->insertGetId(['Parent_ta_id' => $otherParent, 'status' => 'Active', 'Approved_By' => 3, 'created_at' => now(), 'updated_at' => now()]);
        $approve = fn ($childId) => $this->postJson(route('resort.ta.ApprovedVcancies'), ['ta_id' => $parent, 'Child_ta_id' => $childId]);

        $this->as('hr');
        $approve($child[3])->assertForbidden();   // raised it himself
        DB::table('vacancies')->where('id', $vacancy)->update(['created_by' => $this->emp('hod.housekeeping')->Admin_Parent_id]);
        $this->as('hr');
        $approve($foreignChild)->assertStatus(422); // row of another request
        $this->assertSame('Active', DB::table('t_anotification_children')->where('id', $foreignChild)->value('status'));

        // Finance approves its own stage (rank-7 row) while reviewing the HR row — but only after HR's stage is done.
        $this->as('finance');
        $approve($child[3])->assertStatus(422); // HR stage still open
        $this->assertSame('Active', DB::table('t_anotification_children')->where('id', $child[7])->value('status'));
        DB::table('t_anotification_children')->where('id', $child[3])->update(['status' => 'Approved']);
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]); // the approval sends push (raw curl)
        $this->as('finance');
        $approve($child[3])->assertOk()->assertJson(['success' => true]);
        $this->assertContains(DB::table('t_anotification_children')->where('id', $child[7])->value('status'), ['Approved', 'ForwardedToNext'],
            'Finance approval moved its own stage on');
        $this->assertSame('Approved', DB::table('t_anotification_children')->where('id', $child[3])->value('status'), 'HR row left as it was');
        $this->assertSame('Active', DB::table('t_anotification_children')->where('id', $child[8])->value('status'), 'GM stage untouched');
        $this->as('finance')->get(route('resort.ta.configration'))->assertForbidden();
    }

    // M4: privileged rank / HR department on a position is HR head / master admin only, surfaced as 403.
    public function test_m4_position_rank_and_hr_department_need_the_hr_head()
    {
        $hk = $this->emp('hod.housekeeping')->Dept_id;
        $hrDept = $this->emp('hr')->Dept_id;
        $store = fn ($dept, $title, $rank) => $this->postJson(route('manning.positions.store'), ['dept_id' => $dept, 'position_title' => $title,
            'status' => 'active', 'Rank' => $rank, 'no_of_positions' => 1]);

        $this->as('finance');
        $store($hk, 'V2 Fake Head', 2)->assertForbidden();
        $store($hk, 'V2 Fake GM', 8)->assertForbidden();
        $store($hrDept, 'V2 HR Clerk', 6)->assertForbidden();
        $store($hk, 'V2 Linen Runner', 6)->assertOk();
        $id = DB::table('resort_positions')->where('resort_id', $this->resortId)->where('position_title', 'V2 Linen Runner')->value('id');
        $this->as('finance')->putJson(route('manning.positions.inlineUpdate', $id), ['department' => $hrDept, 'name' => 'V2 Linen Runner', 'status' => 'active', 'Rank' => 6])
            ->assertForbidden();
        $this->as('finance')->putJson(route('manning.positions.inlineUpdate', $id), ['department' => $hk, 'name' => 'V2 Linen Runner', 'status' => 'active', 'Rank' => 1])
            ->assertForbidden();
        $this->assertSame(6, (int) DB::table('resort_positions')->where('id', $id)->value('Rank'));

        $this->as('hr');
        $store($hk, 'V2 Real Head', 2)->assertOk();
    }

    // M5: HR is the exact alias of the caller's own resort; a non-head cannot give a department an HR-sounding name.
    public function test_m5_hr_department_checks_are_exact_and_resort_scoped()
    {
        $hrDept = $this->emp('hr')->Dept_id;
        $hkDept = ResortDepartment::find($this->emp('hod.housekeeping')->Dept_id);

        $this->as('finance');
        try {
            $hkDept->update(['name' => 'Housekeeping & Human Resources']);
            $this->fail('A non-HR-head renamed a department to contain an HR word.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        try {
            ResortDepartment::find($this->emp('hod.kitchen')->Dept_id)->update(['name' => 'Kitchen Engineering']);
            $this->fail('A non-HR-head gave a department an Engineering name (maintenance calendar access).');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        try {
            ResortDepartment::find($this->emp('hod.kitchen')->Dept_id)->update(['short_name' => 'Accounts']);
            $this->fail('A non-HR-head gave a department a Finance name (payroll access for its HOD/EXCOM).');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertTrue(Common::containsHrWords('HR Ops'));
        $this->assertTrue(Common::containsHrWords('Human  Resource Admin'));
        $this->assertFalse(Common::containsHrWords('Christina Chrome'));

        // A name that merely contains "Human Resources" (written past the hook) is not HR.
        DB::table('resort_departments')->where('id', $hkDept->id)->update(['name' => 'Human Resources Support']);
        $this->assertFalse(Common::isHRDepartment($hkDept->id));
        $this->assertFalse(Common::isHrHeadPosition($this->resortId, $hkDept->id, 1));
        $this->assertTrue(Common::isHRDepartment($hrDept));

        // Another resort's HR department never counts for this resort's user; with its own resort id it does.
        $otherResort = DB::table('resort_departments')->where('resort_id', '!=', $this->resortId)->whereRaw('LOWER(name) = ?', ['human resources'])->first();
        if ($otherResort) {
            $this->assertFalse(Common::isHRDepartment($otherResort->id));
            $this->assertTrue(Common::isHRDepartment($otherResort->id, $otherResort->resort_id));
        }

        $this->as('hr');
        ResortDepartment::find($this->emp('hod.kitchen')->Dept_id)->update(['short_name' => 'HR-K']);   // the HR head may
    }

    // M6 follow-up: the maintenance calendar is off the shared menu (navbar + WAI ModuleGuide) for non HR/Engineering leaders.
    public function test_calendar_hidden_from_shared_menu_for_others()
    {
        $routes = fn (string $login) => collect(Common::visibleResortMenu(ResortAdmin::where('email', "{$login}@demo.thewisdom.ai")->firstOrFail()))
            ->flatMap(fn ($m) => array_column($m['submenu'], 'route'))->all();
        $this->assertNotContains('resort.accommodation.event', $routes('employee'));
        $this->assertNotContains('resort.accommodation.event', $routes('hod.kitchen'));
    }

    // M5: transfer — target position must be in the target department, an HR position needs the HR head.
    public function test_m5_transfer_uses_the_target_position()
    {
        $who = $this->emp('employee');
        $hrManagerPos = $this->emp('hr.manager')->Position_id;
        $hrDept = $this->emp('hr')->Dept_id;
        $post = fn (int $dept, int $pos) => $this->postJson(route('people.transfer.store'), [
            'employee_name' => $who->id, 'target_dep' => $dept, 'target_pos' => $pos, 'effective_date' => now()->addDays(5)->format('d/m/Y'),
            'transfer_status' => 'Permanent', 'reporting_manager' => $this->emp('hr')->id,
        ]);

        $this->as('hod.housekeeping');
        $post($who->Dept_id, $who->Position_id)->assertForbidden();   // only HR starts a transfer
        $post($hrDept, $hrManagerPos)->assertForbidden();
        $this->as('hr');
        $post($who->Dept_id, $hrManagerPos)->assertStatus(422);   // HR position, housekeeping department
        $this->assertSame(0, DB::table('employee_transfers')->where('employee_id', $who->id)->count());
    }

    // Name rule accepts apostrophes; the upload list takes the office/drawing types and still no markup.
    public function test_person_name_rule_and_upload_list()
    {
        $rule = substr(Common::PERSON_NAME_RULE, strlen('regex:'));
        foreach (["D'Souza", 'O’Neil', 'Jean-Luc', 'Ana María'] as $ok) {
            $this->assertSame(1, preg_match($rule, $ok), $ok);
        }
        foreach (['R2D2', '<b>', '"x"', "'lead"] as $bad) {
            $this->assertSame(0, preg_match($rule, $bad), $bad);
        }
        foreach (['dwg', 'dxf', 'kmz', 'vsd', 'vsdx', 'amr', 'm4v', 'odp', 'pages', 'numbers', 'key'] as $ext) {
            $this->assertContains($ext, Common::UPLOAD_EXTENSIONS);
        }
        foreach (['html', 'htm', 'svg', 'js', 'php', 'xml', 'xhtml', 'kml'] as $ext) {
            $this->assertNotContains($ext, Common::UPLOAD_EXTENSIONS);
        }

        $this->as('employee')->postJson(route('resort.Updateuser.profile'), ['first_name' => 'R2D2'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['first_name']]);
    }

    // L3: the personal root is the UnderON = 0 row; a planted sub-folder named like an Emp_id is never used,
    // and mobile refuses creating a folder named after an employee code.
    public function test_l3_personal_root_lookup_and_folder_name()
    {
        $victim = $this->emp('supervisor');
        DB::table('filemangement_systems')->where('resort_id', $this->resortId)->where('Folder_Name', $victim->Emp_id)->delete();
        $planted = DB::table('filemangement_systems')->insertGetId(['resort_id' => $this->resortId, 'Folder_unique_id' => 'v2planted', 'UnderON' => 999999,
            'Folder_Name' => $victim->Emp_id, 'Folder_Type' => 'categorized', 'created_at' => now(), 'updated_at' => now()]);

        $tmp = tempnam(sys_get_temp_dir(), 'v2');
        file_put_contents($tmp, "%PDF-1.4\n%%EOF");
        $res = Common::AWSEmployeeFileUpload($this->resortId, new UploadedFile($tmp, 'a.pdf', null, null, true), $victim->Emp_id, 'EmployeesDocument', false);
        $this->assertTrue((bool) $res['status'], $res['msg'] ?? '');
        $this->assertTrue(DB::table('filemangement_systems')->where('resort_id', $this->resortId)->where('Folder_Name', $victim->Emp_id)->where('UnderON', 0)->exists());
        $this->assertSame(0, DB::table('filemangement_systems')->where('UnderON', $planted)->count(), 'nothing filed under the planted folder');

        $this->mobileAs('employee');
        $this->postJson('api/resort/filemanagement/create-folder', ['Folder_Name' => $victim->Emp_id])->assertStatus(422);
        $this->postJson('api/resort/filemanagement/create-folder', ['Folder_Name' => 'V2 Receipts'])->assertOk();
    }

    // L1: only Inactive/Terminated run the leaver clean-up, and a save from a partial select still runs it.
    public function test_l1_leaver_cleanup_only_for_leavers()
    {
        $emp = $this->emp('supervisor');
        $token = json_encode(['test-token-not-real']);
        DB::table('employees')->where('id', $emp->id)->update(['device_token' => $token]);

        Employee::find($emp->id)->update(['status' => 'Suspended']);
        $this->app->terminate();
        $this->assertSame($token, DB::table('employees')->where('id', $emp->id)->value('device_token'), 'Suspended is not a leaver');

        $partial = Employee::where('id', $emp->id)->first(['id', 'resort_id', 'Admin_Parent_id']);   // no status column, as the daily job
        $partial->status = 'Inactive';
        $partial->save();
        $this->app->terminate();
        $this->assertNull(DB::table('employees')->where('id', $emp->id)->value('device_token'));
    }
}

<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\ChildFileManagement;
use App\Models\Employee;
use App\Models\ResortAdmin;
use App\Models\ResortDepartment;
use App\Models\ResortNotification;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Passport\Passport;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/**
 * Security verification round 3, developer 1: web bell (M1), vacancy hire/approval paths (M3), position rank (M4),
 * department names (M5), profile names (L14), upload IP (L15).
 */
class SecurityVerify3DevOneTest extends TestCase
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

    private function refused(callable $fn, int $status = 403): void
    {
        try {
            $fn();
            $this->fail("Expected HTTP {$status}.");
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }

    /** A vacancy on $positionId raised by the housekeeping HOD, with one chain row per stage up to the final rank (8). */
    private function vacancyChain(int $positionId, array $statuses, string $type = 'Permanant'): array
    {
        DB::table('job_advertisements')->updateOrInsert(['Resort_id' => $this->resortId], ['FinalApproval' => 8, 'created_at' => now(), 'updated_at' => now()]);
        $hod = $this->emp('hod.housekeeping');
        $pos = DB::table('resort_positions')->where('id', $positionId)->first();
        $vacancy = DB::table('vacancies')->insertGetId([
            'Resort_id' => $this->resortId, 'position' => $positionId, 'department' => $pos->dept_id, 'Total_position_required' => 1,
            'budgeted' => 'Yes', 'required_starting_date' => now()->addMonth()->toDateString(), 'reporting_to' => $hod->id, 'rank' => (int) $pos->Rank,
            'division' => 0, 'employee_type' => $type, 'budgeted_salary' => 0, 'propsed_salary' => 0, 'service_charge' => 'NO', 'uniform' => 'NO',
            'recruitment' => 'Internal', 'status' => 'Active', 'created_by' => $hod->Admin_Parent_id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $parent = DB::table('t_anotification_parents')->insertGetId(['Resort_id' => $this->resortId, 'V_id' => $vacancy, 'created_at' => now(), 'updated_at' => now()]);
        $child = [];
        foreach ($statuses as $rank => $status) {
            $child[$rank] = DB::table('t_anotification_children')->insertGetId(['Parent_ta_id' => $parent, 'status' => $status, 'Approved_By' => $rank, 'created_at' => now(), 'updated_at' => now()]);
        }
        return [$vacancy, $parent, $child];
    }

    private function chainStatus(int $childId): string
    {
        return (string) DB::table('t_anotification_children')->where('id', $childId)->value('status');
    }

    // M1: the web bell shows the Wisdom mark for every module outside the actor allow-list (old rows too), and a
    // grievance notification no longer records who triggered it.
    public function test_m1_web_bell_hides_the_creator_outside_the_allow_list()
    {
        $hr = $this->emp('hr');
        $submitter = $this->emp('employee');
        DB::table('resort_notifications')->where('user_id', $hr->id)->update(['status' => 'read']);   // the bell shows the latest 10
        $note = fn (string $module) => DB::table('resort_notifications')->insertGetId([
            'resort_id' => $this->resortId, 'user_id' => $hr->id, 'module' => $module, 'type' => 'V3 ' . $module, 'message' => 'x',
            'status' => 'unread', 'created_by' => $submitter->Admin_Parent_id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $ids = ['grievance' => $note('Employee Grievance'), 'disclosure' => $note('Grievance Identity Disclosure Response'),
            'survey' => $note('Survey'), 'leave' => $note('Leave')];

        $this->as('hr');
        $html = Common::ResortNotification($hr->id, $this->resortId);
        $box = function (int $id) use ($html) {
            $this->assertSame(1, preg_match('/class_remove_me_' . $id . '">(.*?)data-id="' . $id . '"/s', $html, $m), "bell row {$id}");
            return $m[1];
        };
        foreach (['grievance', 'disclosure', 'survey'] as $k) {
            $this->assertStringContainsString('ntf-av-wisdom', $box($ids[$k]), $k);
            $this->assertStringNotContainsString('ntf-av-person', $box($ids[$k]), $k);
            $this->assertStringNotContainsString('<img', $box($ids[$k]), $k);
        }
        $this->assertStringNotContainsString('ntf-av-wisdom', $box($ids['leave']), 'an allow-listed module still shows the person');

        // Saving hook: grievance rows keep no creator; others still do.
        $this->as('employee');
        $make = fn (string $module) => ResortNotification::create(['resort_id' => $this->resortId, 'user_id' => $hr->id, 'module' => $module,
            'type' => 'x', 'message' => 'x', 'status' => 'unread']);
        $this->assertNull($make('Employee Grievance')->getRawOriginal('created_by'));
        $this->assertNull($make('Grievance Identity Disclosure Response')->getRawOriginal('created_by'));
        $this->assertEquals($submitter->Admin_Parent_id, $make('Leave')->getRawOriginal('created_by'));
    }

    // M3: a contract for an HR position is sent only by the HR head / master admin (the public accept has no user).
    public function test_m3_send_contract_for_an_hr_position_needs_the_hr_head()
    {
        [$vacancy] = $this->vacancyChain($this->emp('hr.manager')->Position_id, [3 => 'Approved', 7 => 'Approved', 8 => 'ForwardedToNext']);
        $applicant = DB::table('applicant_form_data')->insertGetId(['resort_id' => $this->resortId, 'Parent_v_id' => $vacancy, 'first_name' => 'V3', 'last_name' => 'Candidate',
            'email' => 'v3.candidate@example.test', 'marital_status' => 'unmarried', 'terms_conditions' => 'yes', 'NotiesPeriod' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $status = DB::table('applicant_wise_statuses')->insertGetId(['Applicant_id' => $applicant, 'status' => 'Selected', 'created_at' => now(), 'updated_at' => now()]);
        $send = fn () => $this->postJson(route('resort.ta.sendContract'), ['applicant_id' => base64_encode((string) $applicant), 'applicant_status_id' => base64_encode((string) $status)]);

        $this->as('gm');   // full data access, not the HR head
        $send()->assertForbidden()->assertJsonPath('message', 'Only the HR head or the master admin can send a contract for an HR position.');
        $this->as('hr');   // HR head: passes this check (whatever the template step then says)
        $this->assertNotSame('Only the HR head or the master admin can send a contract for an HR position.', $send()->json('message'));
    }

    // M3: Mark as Recruited uses the full approved-chain rule and refuses an HR position to a non-head.
    public function test_m3_mark_as_recruited_uses_placement_and_hr_head_rule()
    {
        $hrStaff = $this->emp('employee');
        DB::table('employees')->where('id', $hrStaff->id)->update(['rank' => 3]);   // HR staff: canManageEmployeeRecords, not the HR head
        $form = ['first_name' => 'Vthree', 'last_name' => 'Casual', 'passport_number' => 'V3P123', 'nationality' => 'Maldivian', 'reporting_to' => $this->emp('hr')->id];

        // GM row forwarded but Finance still on Hold: not an approved chain (the old GM-row-only check let it through).
        [$held] = $this->vacancyChain($this->emp('supervisor')->Position_id, [3 => 'Approved', 7 => 'Hold', 8 => 'ForwardedToNext'], 'Casual/Agency');
        $this->as('employee')->postJson(route('resort.vacancies.markRecruited', $held), $form)->assertStatus(422);
        $this->assertNull(Common::approvedVacancyPlacement($this->resortId, $held));

        [$hrVacancy] = $this->vacancyChain($this->emp('hr.manager')->Position_id, [3 => 'Approved', 7 => 'Approved', 8 => 'ForwardedToNext'], 'Casual/Agency');
        $this->assertNotNull(Common::approvedVacancyPlacement($this->resortId, $hrVacancy));
        $this->as('employee')->postJson(route('resort.vacancies.markRecruited', $hrVacancy), $form)
            ->assertForbidden()->assertJsonPath('message', 'Only the HR head or the master admin can hire into an HR position.');
        $this->assertSame(0, DB::table('employees')->where('vacancy_id', $hrVacancy)->count());
    }

    // M3: hold/reject touch only the caller's own Active stage row — never a row already forwarded, never another stage's.
    public function test_m3_hold_and_reject_only_touch_the_callers_active_row()
    {
        $pos = $this->emp('supervisor')->Position_id;

        // Fully approved request: Finance cannot hold or reject the GM's forwarded row (that blocked every hire).
        [, , $done] = $this->vacancyChain($pos, [3 => 'Approved', 7 => 'Approved', 8 => 'ForwardedToNext']);
        $this->as('finance')->postJson(route('resort.ta.HiringNotification'), ['ta_id' => $done[8], 'HoldDate' => now()->addWeek()->toDateString()])->assertStatus(422);
        $this->as('finance')->postJson(route('resort.ta.RejectionVcancies'), ['Rejectio_ta_id' => $done[8], 'New_Vacancy_Rejected' => 'no'])->assertStatus(422);
        $this->assertSame('ForwardedToNext', $this->chainStatus($done[8]));
        $this->assertSame('Approved', $this->chainStatus($done[7]));

        // Finance's turn: the queue posts the HR row, but only Finance's own row is held.
        [, , $open] = $this->vacancyChain($pos, [3 => 'Approved', 7 => 'Active', 8 => 'Active']);
        $this->as('finance')->postJson(route('resort.ta.HiringNotification'), ['ta_id' => $open[3], 'HoldDate' => now()->addWeek()->toDateString()])->assertOk();
        $this->assertSame('Hold', $this->chainStatus($open[7]));
        $this->assertSame('Approved', $this->chainStatus($open[3]));

        [, , $rej] = $this->vacancyChain($pos, [3 => 'Approved', 7 => 'Active', 8 => 'Active']);
        $this->as('finance')->postJson(route('resort.ta.RejectionVcancies'), ['Rejectio_ta_id' => $rej[3], 'New_Vacancy_Rejected' => 'over budget'])->assertOk();
        $this->assertSame('Rejected', $this->chainStatus($rej[7]));
        $this->assertSame('Approved', $this->chainStatus($rej[3]));
    }

    // M3: approve needs the own row Active and every earlier stage approved.
    public function test_m3_approve_waits_for_earlier_stages()
    {
        [, $parent, $child] = $this->vacancyChain($this->emp('supervisor')->Position_id, [3 => 'Approved', 7 => 'Active', 8 => 'Active']);
        $approve = fn () => $this->postJson(route('resort.ta.ApprovedVcancies'), ['ta_id' => $parent, 'Child_ta_id' => $child[7]]);

        $this->as('gm');
        $approve()->assertStatus(422);   // Finance has not approved yet
        $this->assertSame('Active', $this->chainStatus($child[8]));

        DB::table('t_anotification_children')->where('id', $child[7])->update(['status' => 'Approved']);
        DB::table('t_anotification_children')->where('id', $child[8])->update(['status' => 'Rejected']);
        $this->as('gm');
        $approve()->assertStatus(422);   // own row closed (verify-4 W2-B: a Hold row resumes on approve)
        $this->assertSame('Rejected', $this->chainStatus($child[8]));

        DB::table('t_anotification_children')->where('id', $child[8])->update(['status' => 'Active']);
        $this->as('gm');
        $approve()->assertOk();
        $this->assertSame('ForwardedToNext', $this->chainStatus($child[8]));
    }

    // M3: Finance's queue (rank 7) leaves out requests HR has not approved yet — the approve endpoint would refuse them.
    public function test_m3_finance_queue_hides_requests_hr_has_not_approved()
    {
        [$vacancy, , $child] = $this->vacancyChain($this->emp('supervisor')->Position_id, [3 => 'Active', 7 => 'Active', 8 => 'Active']);
        $queue = fn () => Common::GetTheFreshVacancies($this->resortId, 'Active', 7, 'all')->pluck('V_id')->all();

        $this->assertNotContains($vacancy, $queue());

        DB::table('t_anotification_children')->where('id', $child[3])->update(['status' => 'Approved']);
        $this->assertContains($vacancy, $queue());
    }

    // M4: Rank must be a whole Position_Rank code (6.9 used to pass as 6 and be stored as 7), the inline edit cannot drop
    // it, ranks 10/11/12 and moves into Finance/Engineering/Executive Office need the HR head.
    public function test_m4_position_rank_validation_and_protected_departments()
    {
        $hk = $this->emp('hod.housekeeping')->Dept_id;
        $store = fn ($dept, $title, $rank) => $this->postJson(route('manning.positions.store'), ['dept_id' => $dept, 'position_title' => $title,
            'status' => 'active', 'Rank' => $rank, 'no_of_positions' => 1]);

        $this->as('finance');
        $store($hk, 'V3 Fraction Rank', '6.9')->assertStatus(422)->assertJsonValidationErrors('Rank');
        $store($hk, 'V3 Zero Point', '0.9')->assertStatus(422)->assertJsonValidationErrors('Rank');
        $store($hk, 'V3 No Such Rank', 13)->assertStatus(422)->assertJsonValidationErrors('Rank');
        $this->assertSame(0, DB::table('resort_positions')->where('resort_id', $this->resortId)->where('position_title', 'like', 'V3 %')->count());
        $store($hk, 'V3 Clinic Lead', 12)->assertForbidden();
        $store($hk, 'V3 Eng Head', 11)->assertForbidden();
        $store($hk, 'V3 Arrival Officer', 10)->assertForbidden();
        $store($hk, 'V3 Linen Lead', 4)->assertOk();
        $id = DB::table('resort_positions')->where('resort_id', $this->resortId)->where('position_title', 'V3 Linen Lead')->value('id');

        $inline = fn (array $data) => $this->as('finance')->putJson(route('manning.positions.inlineUpdate', $id), $data + ['name' => 'V3 Linen Lead', 'status' => 'active']);
        $inline(['department' => $hk])->assertStatus(422);   // Rank omitted
        $this->assertSame(4, (int) DB::table('resort_positions')->where('id', $id)->value('Rank'));
        foreach (['hod.engineering', 'finance', 'gm'] as $deptOf) {   // Engineering, Finance, Executive Office
            $inline(['department' => $this->emp($deptOf)->Dept_id, 'Rank' => 4])->assertForbidden();
        }
        $this->assertSame((int) $hk, (int) DB::table('resort_positions')->where('id', $id)->value('dept_id'));

        $this->as('hr');
        $store($hk, 'V3 Clinic Lead', 12)->assertOk();   // the HR head may

        // Hook backstop for any other save path.
        $this->refused(fn () => \App\Models\ResortPosition::find($id)->update(['Rank' => '6.9']), 422);
    }

    // M5: names fold accents and drop invisible characters; Executive Office is protected like HR/Finance/Engineering.
    public function test_m5_department_names_fold_accents_and_invisible_characters()
    {
        $this->assertTrue(Common::containsHrWords('Human Résources'));
        $this->assertTrue(Common::containsHrWords("H\u{200B}R Ops"));
        $this->assertTrue(Common::isHrAliasName("Human\u{00A0}Résources"));
        $this->assertTrue(Common::isHrAliasName("H\u{200D}R"));
        $this->assertTrue(Common::isFinanceName('Fïnance'));
        $this->assertTrue(Common::isEngineeringName("Engineering\u{FEFF}"));
        $this->assertTrue(Common::isExecutiveOfficeName('Exécutive Office'));
        $this->assertFalse(Common::containsHrWords('Christina'));
        $this->assertFalse(Common::isHrAliasName('Human Resources Support'));

        $kitchen = ResortDepartment::find($this->emp('hod.kitchen')->Dept_id);
        $this->as('finance');
        $this->refused(fn () => $kitchen->update(['name' => 'Human Résources']));
        $this->refused(fn () => $kitchen->fresh()->update(['short_name' => "H\u{200B}R"]));
        $this->refused(fn () => $kitchen->fresh()->update(['name' => 'Executive Office Annex']));
        $this->refused(fn () => $kitchen->fresh()->update(['code' => 'EO_1']));
        $this->assertSame('Kitchen', $kitchen->fresh()->name);

        // The department checks themselves use the same rule (here: an accented name written past the hook).
        DB::table('resort_departments')->where('id', $kitchen->id)->update(['name' => "Human Re\u{0301}sources"]);
        $this->assertTrue(Common::isHRDepartment($kitchen->id, $this->resortId));
        $this->assertContains((int) $kitchen->id, Common::hrDepartmentIds($this->resortId));
        $this->assertTrue(Common::isExecutiveOfficeDepartment($this->emp('gm')->Dept_id, $this->resortId));
    }

    // M5: FindResortHR (resignation hr_id) and the Leave HR checks find the HR department by the alias rule, this resort only,
    // in a fixed order — not by an exact SQL name.
    public function test_m5_find_resort_hr_uses_the_alias_rule()
    {
        $hrDept = $this->emp('hr')->Dept_id;
        DB::table('resort_departments')->where('id', $hrDept)->update(['name' => 'People & Culture', 'short_name' => 'P&C', 'code' => 'HR']);

        $this->assertSame([(int) $hrDept], Common::hrDepartmentIds($this->resortId));
        $found = Common::FindResortHR($this->resortId);
        $this->assertNotNull($found, 'the HR department named by code only is still found');
        $this->assertSame((int) $hrDept, (int) $found->Dept_id);
        $this->assertContains((int) $found->rank, [1, 2]);
        $this->assertSame($found->id, Common::FindResortHR($this->resortId)->id);
        $expected = Employee::where('resort_id', $this->resortId)->where('Dept_id', $hrDept)->whereIn('rank', [1, 2])->orderBy('id')->value('id');
        $this->assertSame($expected, $found->id);
    }

    // M5: the master admin has no employee row — the applicants page must not crash on GetEmployee->Dept_id.
    public function test_m5_applicants_page_for_master_admin()
    {
        [$vacancy] = $this->vacancyChain($this->emp('supervisor')->Position_id, [3 => 'Approved', 7 => 'Approved', 8 => 'ForwardedToNext']);
        $this->assertNull(ResortAdmin::where('email', 'admin@demo.thewisdom.ai')->firstOrFail()->GetEmployee);
        $this->as('admin')->get(route('resort.ta.Applicants', base64_encode((string) $vacancy)))->assertOk();
    }

    // L14: an unchanged legacy name never blocks an unrelated save (web and mobile); a changed bad name still does.
    public function test_l14_unchanged_legacy_name_does_not_block_profile_saves()
    {
        $emp = $this->emp('employee');
        DB::table('resort_admins')->where('id', $emp->Admin_Parent_id)->update(['first_name' => 'Ali2', 'last_name' => 'Legacy3']);

        $this->as('employee')->postJson(route('resort.Updateuser.profile'), ['first_name' => 'Ali2', 'last_name' => 'Legacy3', 'personal_phone' => '+960 7654321'])
            ->assertOk()->assertJsonPath('success', true);
        $this->as('employee')->postJson(route('resort.Updateuser.profile'), ['first_name' => 'R2D2', 'last_name' => 'Legacy3'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['first_name']]);

        $this->mobileAs('employee');
        $this->postJson('api/resort/profile-personal-update', ['first_name' => 'Ali2', 'last_name' => 'Legacy3', 'personal_phone' => '+960 7654321'])
            ->assertOk()->assertJsonPath('status', true);
        $bad = $this->postJson('api/resort/profile-personal-update', ['first_name' => 'R2D2', 'last_name' => 'Legacy3', 'personal_phone' => '+960 7654321'])
            ->assertStatus(400);
        $this->assertStringContainsString('apostrophes', $bad->json('first_name.0'));
    }

    // L15: the upload audit IP is Laravel's request IP (proxies only via TrustProxies), not a client-set header.
    public function test_l15_upload_ip_ignores_client_headers()
    {
        $server = ['REMOTE_ADDR' => '10.9.8.7', 'HTTP_CLIENT_IP' => '6.6.6.6', 'HTTP_X_FORWARDED_FOR' => '7.7.7.7'];
        $saved = $_SERVER;
        $_SERVER = $server + $_SERVER;
        $this->app->instance('request', Request::create('/', 'POST', [], [], [], $server));
        try {
            $file = new ChildFileManagement(['resort_id' => $this->resortId,
                'Parent_File_ID' => DB::table('filemangement_systems')->where('resort_id', $this->resortId)->value('id'), 'File_Name' => 'v3.pdf', 'NewFileName' => 'v3.pdf',
                'File_Type' => 'pdf', 'File_Size' => '1', 'File_Path' => 'v3/v3.pdf', 'File_Extension' => 'pdf', 'File_Upload_By' => 0]);
            $file->save();
        } finally {
            $_SERVER = $saved;
        }
        $this->assertSame('10.9.8.7', DB::table('child_file_management')->where('id', $file->id)->value('File_Upload_IP'));
    }
    // M5 siblings: getEmployeeRankPosition decides HR/Finance by the department rules and GM by rank 8 (not by a
    // department called "General Manager"); ResortHelper and the mobile calendar use the HR alias rule.
    public function test_m5_role_and_calendar_checks_use_department_rules()
    {
        $hrDept = $this->emp('hr')->Dept_id;
        $finDept = $this->emp('finance')->Dept_id;
        DB::table('resort_departments')->where('id', $hrDept)->update(['name' => 'People & Culture', 'short_name' => 'P&C', 'code' => 'HR']);
        DB::table('resort_departments')->where('id', $finDept)->update(['name' => 'Accounts', 'short_name' => 'ACC', 'code' => 'ACC']);

        $this->assertSame('HR', Common::getEmployeeRankPosition($this->emp('hr.manager')->fresh())['position']);
        $this->assertSame('Finance', Common::getEmployeeRankPosition($this->emp('finance')->fresh())['position']);
        $this->assertSame('GM', Common::getEmployeeRankPosition($this->emp('gm')->fresh())['position']);   // rank 8 in Executive Office
        $this->assertNull(Common::getEmployeeRankPosition($this->emp('hod.kitchen')->fresh())['position']);
        $this->assertTrue(\App\Helpers\ResortHelper::GetEmployeeRank($this->emp('hr.manager')->fresh())['isHR']);

        // HR sees an event it is not invited to (department matched by code, not by the exact name).
        $event = DB::table('events')->insertGetId(['resort_id' => $this->resortId, 'title' => 'V3 Townhall', 'date' => now()->addDay()->toDateString(),
            'time' => '10:00', 'events_for' => 'All', 'status' => 'Active', 'created_by' => $this->emp('gm')->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->mobileAs('hr.manager');
        $this->getJson("api/calendar/event/{$event}")->assertOk();
        $this->mobileAs('hod.kitchen');
        $this->getJson("api/calendar/event/{$event}")->assertForbidden();
    }

    // M4/M5 siblings: titles that grant rights by themselves and L&D/Security departments need the HR head.
    public function test_m4_privileged_titles_and_ld_security_departments_need_the_hr_head()
    {
        $hk = $this->emp('hod.housekeeping')->Dept_id;
        $store = fn ($dept, $title) => $this->postJson(route('manning.positions.store'), ['dept_id' => $dept, 'position_title' => $title,
            'status' => 'active', 'Rank' => 4, 'no_of_positions' => 1]);

        $this->as('finance');
        $store($hk, 'Finance Manager')->assertForbidden();     // Finance approver pool goes by this title
        $store($hk, 'Security Manager')->assertForbidden();    // SOS security manager
        $store($hk, 'Assistant General Manager')->assertForbidden();
        $store($hk, 'V3 Linen Planner')->assertOk();

        $this->refused(fn () => ResortDepartment::find($this->emp('hod.kitchen')->Dept_id)->update(['name' => 'Security']));
        $this->refused(fn () => ResortDepartment::find($this->emp('hod.kitchen')->Dept_id)->update(['code' => 'L&D']));

        $ld = $this->emp('hod.frontoffice')->Dept_id;
        DB::table('resort_departments')->where('id', $ld)->update(['name' => 'Learning and Development']);   // written past the hook
        $id = DB::table('resort_positions')->where('resort_id', $this->resortId)->where('position_title', 'V3 Linen Planner')->value('id');
        $this->as('finance')->putJson(route('manning.positions.inlineUpdate', $id), ['department' => $ld, 'name' => 'V3 Linen Planner', 'status' => 'active', 'Rank' => 4])
            ->assertForbidden();

        $this->as('hr');
        $store($hk, 'Finance Manager')->assertOk();   // the HR head may
    }
}

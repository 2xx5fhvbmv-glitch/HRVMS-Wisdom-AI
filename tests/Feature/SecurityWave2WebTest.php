<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\Employee;
use App\Models\ResortDepartment;
use App\Models\ResortNotification;
use App\Models\ResortPosition;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/**
 * Security wave 2 (web, developer 1): chat, notifications, file management, vacancies, departments, small gates.
 * JS-only parts: node tests/js/pusher-shim.check.js.
 */
class SecurityWave2WebTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Mail::fake();
        // FCM push is raw curl: no test row may carry a real-looking token except where a test sets one.
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);
    }

    private function group(array $adminIds): int
    {
        $gid = DB::table('chat_group')->insertGetId(['resort_id' => $this->resortId, 'name' => 'W2 group', 'created_by' => $adminIds[0], 'created_at' => now(), 'updated_at' => now()]);
        foreach ($adminIds as $i => $id) {
            DB::table('chat_group_member')->insert(['chat_group_id' => $gid, 'user_id' => $id, 'role' => $i ? 'member' : 'admin', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
        return $gid;
    }

    private function folder(string $name, string $type, int $under = 0): int
    {
        return DB::table('filemangement_systems')->insertGetId([
            'resort_id' => $this->resortId, 'Folder_unique_id' => substr(md5(uniqid($name, true)), 0, 10), 'UnderON' => $under,
            'Folder_Name' => $name, 'Folder_Type' => $type, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function rootOf(Employee $e): int
    {
        return (int) (DB::table('filemangement_systems')->where('resort_id', $this->resortId)->where('Folder_Type', 'categorized')
            ->where('UnderON', 0)->where('Folder_Name', $e->Emp_id)->value('id') ?: $this->folder($e->Emp_id, 'categorized'));
    }

    // Part 7: the live bell card escapes the title and purifies the text, like the on-load bell.
    public function test_part7_live_notification_card_is_escaped()
    {
        $n = (new ResortNotification)->forceFill(['id' => 1, 'type' => '<img src=x onerror=alert(1)>', 'message' => 'Hi <script>alert(2)</script><b>ok</b>']);
        $html = view('resorts.renderfiles.birthday_notification', ['name' => 'x', 'message' => '', 'other' => null, 'message1' => $n])->render();
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('&lt;img', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }

    // Part 3A: colleague chat for every web user; the WAI panel and its header button only with WAI access.
    public function test_3a_chat_panel_renders_for_every_user_and_wai_only_for_hr_heads()
    {
        $page = $this->as('manager')->get(route('resort.user.profile'))->assertOk();
        $page->assertSee('id="uc-panel"', false)->assertSee('id="ha-wrap"', false)->assertSee('data-wai-open="messages"', false);
        $page->assertDontSee('id="wai-panel"', false)->assertDontSee('class="wai-island-opt" data-wai-open="waibot"', false)->assertDontSee('data-chat-url', false);

        $page = $this->as('hr')->get(route('resort.user.profile'))->assertOk();
        $page->assertSee('id="uc-panel"', false)->assertSee('id="wai-panel"', false)->assertSee('class="wai-island-opt" data-wai-open="waibot"', false);
    }

    // W2-6: a removed member no longer gets the group (or its newest message) in chat/list.
    public function test_w2_6_removed_member_does_not_see_the_group()
    {
        $owner = $this->emp('hod.fnb')->resortAdmin;
        $member = $this->emp('manager')->resortAdmin;
        $gid = $this->group([$owner->id, $member->id]);
        DB::table('chat_group_member')->where('chat_group_id', $gid)->where('user_id', $member->id)->update(['deleted_at' => now()]);
        DB::table('conversation')->insert(['resort_id' => $this->resortId, 'type' => 'group', 'type_id' => $gid, 'sender_id' => $owner->id, 'message' => 'after removal', 'created_at' => now(), 'updated_at' => now()]);

        $chats = collect($this->as('manager')->getJson(route('resort.chat.list'))->assertOk()->json('chats'));
        $this->assertFalse($chats->contains(fn ($c) => $c['type'] === 'group' && (int) $c['id'] === $gid));
        $chats = collect($this->as('hod.fnb')->getJson(route('resort.chat.list'))->assertOk()->json('chats'));
        $this->assertTrue($chats->contains(fn ($c) => $c['type'] === 'group' && (int) $c['id'] === $gid));
    }

    // Part 8: no duplicate members when the creator or a repeated id is in the list.
    public function test_part8_group_members_are_unique()
    {
        $me = $this->emp('hr')->resortAdmin;
        $other = $this->emp('hr.manager')->resortAdmin;
        $this->as('hr')->postJson(route('resort.chat.createGroup'), ['name' => 'Dup', 'members' => [$other->id, $other->id, $me->id]])->assertStatus(201);
        $gid = DB::table('chat_group')->where('resort_id', $this->resortId)->where('name', 'Dup')->value('id');
        $this->assertSame(2, DB::table('chat_group_member')->where('chat_group_id', $gid)->count());
        $this->assertFileDoesNotExist(app_path('Http/Controllers/Resorts/ChatBoat/ChatController.php'));
        $this->assertFileDoesNotExist(resource_path('views/resorts/chat/view.blade.php'));
    }

    /** A real upload: UploadedFile::fake() reports the type of the file NAME, so content sniffing would not run. */
    private function realUpload(string $name, string $bytes): UploadedFile
    {
        $tmp = tempnam(sys_get_temp_dir(), 'w2');
        file_put_contents($tmp, $bytes);
        return new UploadedFile($tmp, $name, null, null, true);
    }

    // N1: the stored extension comes from an allow-list (or the content), never a client-chosen .html.
    public function test_n1_upload_extension_is_allow_listed()
    {
        $_SERVER['REMOTE_ADDR'] ??= '127.0.0.1';   // the upload audit row stores it; absent on the CLI
        $emp = $this->emp('manager');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
        $ok = Common::AWSEmployeeFileUpload($this->resortId, $this->realUpload('photo.html', $png), $emp->Emp_id, 'EmployeesChatAttachments', false);
        $this->assertTrue($ok['status'], $ok['msg'] ?? '');
        $this->assertStringEndsWith('.png', $ok['path']);

        $bad = Common::AWSEmployeeFileUpload($this->resortId, $this->realUpload('x.html', '<html><script>alert(1)</script></html>'), $emp->Emp_id, 'EmployeesChatAttachments', false);
        $this->assertFalse($bad['status']);
    }

    // N2: deactivation clears the phone token and chat memberships (after the request, so exit notices still go out).
    public function test_n2_deactivation_clears_device_token_and_chat_groups()
    {
        $leaver = $this->emp('supervisor');
        DB::table('employees')->where('id', $leaver->id)->update(['device_token' => json_encode(['test-token-not-real'])]);
        $gid = $this->group([$this->emp('hod.housekeeping')->Admin_Parent_id, $leaver->Admin_Parent_id]);

        $this->as('hr')->postJson(route('people.employee.change-status'), ['emp_id' => $leaver->id, 'status' => 'Inactive'])->assertOk();

        $this->assertNull(DB::table('employees')->where('id', $leaver->id)->value('device_token'));
        $this->assertNotNull(DB::table('chat_group_member')->where('chat_group_id', $gid)->where('user_id', $leaver->Admin_Parent_id)->value('deleted_at'));
        $this->assertNull(DB::table('chat_group_member')->where('chat_group_id', $gid)->where('user_id', $this->emp('hod.housekeeping')->Admin_Parent_id)->value('deleted_at'));
    }

    // W2-1: no editing someone else's personal folder (or its sub-folders); a personal root keeps its name.
    public function test_w2_1_personal_folders_cannot_be_taken_over()
    {
        $victim = $this->emp('employee');
        $root = $this->rootOf($victim);
        $sub = $this->folder('EmployeesDocument', 'categorized', $root);
        $this->as('manager');

        $this->postJson(route('FileManage.CreateEmployeeFolder'), ['id' => base64_encode($root), 'Folder_Name' => 'Taken', 'flag' => 'Main'])->assertForbidden();
        $this->postJson(route('FileManage.CreateEmployeeFolder'), ['id' => base64_encode($sub), 'Folder_Name' => 'Taken2', 'flag' => base64_encode($root)])->assertForbidden();
        $this->postJson(route('FileManage.CreateFolder'), ['id' => base64_encode($root), 'Folder_Name' => 'Taken3', 'flag' => 'Main'])->assertForbidden();
        $row = DB::table('filemangement_systems')->find($root);
        $this->assertSame($victim->Emp_id, $row->Folder_Name);
        $this->assertSame('categorized', $row->Folder_Type);
        $this->assertSame('EmployeesDocument', DB::table('filemangement_systems')->where('id', $sub)->value('Folder_Name'));

        // Even the owner cannot rename their own root (it is matched by Emp_id).
        $own = DB::table('filemangement_systems')->find($this->rootOf($this->emp('manager')));
        $this->postJson(route('FileManage.RenameFile'), ['file_id' => $own->Folder_unique_id, 'renameFile' => $victim->Emp_id])->assertForbidden();
        // The two steps of the reported attack: free your own Emp_id by renaming your root, then pull a colleague's sub-folder to the top level.
        $this->postJson(route('FileManage.CreateEmployeeFolder'), ['id' => base64_encode($own->id), 'Folder_Name' => 'tmp-1', 'flag' => 'Main'])->assertForbidden();
        $this->postJson(route('FileManage.CreateEmployeeFolder'), ['id' => base64_encode($sub), 'Folder_Name' => 'TakenSub', 'flag' => 'Main'])->assertForbidden();
        $this->assertSame($own->Folder_Name, DB::table('filemangement_systems')->where('id', $own->id)->value('Folder_Name'));
        $this->assertSame($root, (int) DB::table('filemangement_systems')->where('id', $sub)->value('UnderON'));
        // A new personal root named after someone else is refused.
        $this->postJson(route('FileManage.CreateEmployeeFolder'), ['Folder_Name' => 'NEW-' . $victim->Emp_id, 'flag' => 'Main'])->assertForbidden();
    }

    // W2-5: the Company Policies tree (what WAI quotes) is HR-only to change.
    public function test_w2_5_policy_folders_are_hr_only()
    {
        $policy = $this->folder('Company Policies', 'uncategorized');
        $policyUid = DB::table('filemangement_systems')->where('id', $policy)->value('Folder_unique_id');
        $this->as('manager');
        $this->postJson(route('FileManage.CreateFolder'), ['Folder_Name' => 'Fake rules', 'flag' => base64_encode($policy)])->assertForbidden();
        $this->postJson(route('FileManage.CreateFolder'), ['Folder_Name' => 'Policies', 'flag' => 'Main'])->assertForbidden();
        $this->postJson(route('FileManage.CreateFolder'), ['id' => base64_encode($policy), 'Folder_Name' => 'Renamed', 'flag' => 'Main'])->assertForbidden();
        $this->postJson(route('FileManage.StoreFolderFiles'), ['FolderName' => base64_encode($policy), 'FolderFiles' => [UploadedFile::fake()->create('p.pdf', 5, 'application/pdf')]])->assertForbidden();
        $this->postJson(route('FileManage.MoveFolder'), ['FolderName' => [$policyUid], 'FilesName' => ['whatever']])->assertForbidden();
        $this->postJson(route('FileManage.RenameFile'), ['file_id' => $policyUid, 'renameFile' => 'Old'])->assertForbidden();
        $this->assertSame(0, DB::table('filemangement_systems')->where('UnderON', $policy)->count());
        $this->assertSame('Company Policies', DB::table('filemangement_systems')->where('id', $policy)->value('Folder_Name'));

        $this->as('hr')->postJson(route('FileManage.CreateFolder'), ['Folder_Name' => 'Leave', 'flag' => base64_encode($policy)])->assertOk();
    }

    // W2-2: a hire's rank and department come from an approved vacancy's position; vacancy saves are gated.
    public function test_w2_2_vacancy_placement_and_store_are_gated()
    {
        $attendant = ResortPosition::where('resort_id', $this->resortId)->where('position_title', 'Room Attendant')->firstOrFail();
        $hrDept = ResortDepartment::where('resort_id', $this->resortId)->where('name', 'Human Resources')->firstOrFail();
        $vid = DB::table('vacancies')->insertGetId([
            'Resort_id' => $this->resortId, 'budgeted' => 'Budgeted', 'department' => $hrDept->id, 'position' => $attendant->id, 'rank' => 1,
            'required_starting_date' => now()->toDateString(), 'reporting_to' => 0, 'division' => 0, 'employee_type' => 'Permanant',
            'budgeted_salary' => 0, 'propsed_salary' => 0, 'service_charge' => 'NO', 'uniform' => 'NO', 'recruitment' => '', 'status' => 'Active',
            'Total_position_required' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertNull(Common::approvedVacancyPlacement($this->resortId, $vid)); // not approved yet

        $this->as('hr');
        $this->postJson(route('people.employees.store'), ['vacancy_id' => $vid, 'email_address' => 'w2.newhire@example.test'])
            ->assertJson(['success' => false]);
        $this->assertFalse(DB::table('resort_admins')->where('email', 'w2.newhire@example.test')->exists());
        $this->postJson(route('offline-interview.saveStep1'), ['vacancy_id' => $vid])->assertStatus(422);

        $tap = DB::table('t_anotification_parents')->insertGetId(['Resort_id' => $this->resortId, 'V_id' => $vid, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('t_anotification_children')->insert(['Parent_ta_id' => $tap, 'Approved_By' => Common::TaFinalApproval($this->resortId), 'status' => 'Active', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull(Common::approvedVacancyPlacement($this->resortId, $vid));   // submitted, final approval still pending
        DB::table('t_anotification_children')->where('Parent_ta_id', $tap)->update(['status' => 'ForwardedToNext']);
        $placement = Common::approvedVacancyPlacement($this->resortId, $vid);
        $this->assertSame((int) $attendant->dept_id, $placement['dept_id']);   // not the vacancy's HR department
        $this->assertEquals($attendant->Rank, $placement['rank']);             // not the vacancy's rank 1

        $payload = fn ($dept, $pos) => ['status' => 'Draft', 'budgeted' => 'Budgeted', 'dept_id' => $dept, 'position' => (string) $pos,
            'Total_position_required' => 1, 'is_required_local' => 'No', 'rank_id' => 1,
            'employee_type' => 'Permanant', 'reporting_to' => $this->emp('hr')->id, 'division_id' => ResortDepartment::where('id', $dept)->value('division_id') ?: 0, 'section_id' => null];
        $finance = ResortDepartment::where('resort_id', $this->resortId)->where('name', 'Finance')->firstOrFail();
        $this->postJson(route('resort.vacancies.store'), $payload($finance->id, $attendant->id))->assertStatus(422); // position of another department
        $this->postJson(route('resort.vacancies.store'), $payload($attendant->dept_id, $attendant->id))->assertOk();
        $this->assertEquals($attendant->Rank, DB::table('vacancies')->where('Resort_id', $this->resortId)->where('position', $attendant->id)->orderByDesc('id')->value('rank'));

        $manager = $this->emp('manager');
        DB::table('resort_interal_pages_permissions')->where('resort_id', $this->resortId)->where('position_id', $manager->Position_id)->delete();
        $this->as('manager')->postJson(route('resort.vacancies.store'), $payload($manager->Dept_id, $manager->Position_id))->assertForbidden();
    }

    // W2-3: Finance cannot make its own department count as HR.
    public function test_w2_3_only_hr_head_or_master_admin_sets_an_hr_alias()
    {
        $finance = ResortDepartment::where('resort_id', $this->resortId)->where('name', 'Finance')->firstOrFail();
        $put = fn () => $this->putJson(route('manning.departments.inlineUpdate', $finance->id), [
            'division' => $finance->division_id, 'name' => $finance->name, 'code' => $finance->getRawOriginal('code'), 'short_name' => 'HR', 'status' => 'active',
        ]);
        $this->as('finance');
        $put()->assertForbidden();
        $this->assertNotSame('HR', DB::table('resort_departments')->where('id', $finance->id)->value('short_name'));
        $this->assertFalse(Common::isHRDepartment($finance->id));

        // The rule sits on the model, so every department-saving path gets it.
        \Illuminate\Support\Facades\Auth::guard('resort-admin')->setUser($this->emp('finance.manager')->resortAdmin);
        try {
            $f = ResortDepartment::find($finance->id);
            $f->code = 'HR';
            $f->save();
            $this->fail('Finance saved an HR alias');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        // The master admin may.
        $this->as('admin');
        $put()->assertOk();
        $this->assertTrue(Common::isHRDepartment($finance->id));
    }

    // W1-2: the page checks name real seeded pages.
    public function test_w1_2_page_checks_name_seeded_pages()
    {
        foreach (['resort.accommodation.inventory', 'resort.accommodation.CreateMaintenanceRequest', 'resort.budget.consolidatebudget'] as $route) {
            $this->assertTrue(DB::table('module_pages')->where('internal_route', $route)->exists(), $route);
        }
        $src = file_get_contents(app_path('Http/Controllers/Resorts/Accommodation/InventoryController.php'))
            . file_get_contents(app_path('Http/Controllers/Resorts/Accommodation/MaintananceContorller.php'))
            . file_get_contents(app_path('Http/Controllers/Resorts/BudgetController.php'));
        $this->assertStringNotContainsString("'resort.accommodation.Inventory'", $src);
        $this->assertStringNotContainsString("'resort.accommodation.CreateMaintenance'", $src);
        $this->assertStringNotContainsString("'resort.budget.consolidatedbudget'", $src);
    }

    // W1-3: a non-HR HOD's occupied-bed count covers their own department only.
    public function test_w1_3_mobile_accommodation_dashboard_counts_own_department_beds()
    {
        $outsider = $this->emp('employee'); // housekeeping
        $type = DB::table('accommodation_types')->insertGetId(['resort_id' => $this->resortId, 'created_at' => now(), 'updated_at' => now()]);
        $room = DB::table('available_accommodation_models')->insertGetId(['resort_id' => $this->resortId, 'Accommodation_type_id' => $type, 'Capacity' => 2, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('assing_accommodations')->insert(['resort_id' => $this->resortId, 'available_a_id' => $room, 'emp_id' => $outsider->id, 'effected_date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);

        $count = function (string $login) {
            foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
                $route->flushController();
            }
            $this->app['auth']->forgetGuards();
            Passport::actingAs($this->emp($login)->resortAdmin, [], 'api');
            return $this->getJson('/api/accommodation/accommodation-hr-dashboard')->assertOk()->json('accomodation_data.occupied_bed');
        };
        $this->assertSame(0, $count('hod.kitchen'));
        $this->assertGreaterThanOrEqual(1, $count('hr'));
    }

    // W1-4: profile names are validated.
    public function test_w1_4_profile_name_is_validated()
    {
        $this->as('manager')->postJson(route('resort.Updateuser.profile'), ['first_name' => '<b>x</b>', 'last_name' => 'Ok'])->assertStatus(422);
        $this->assertNotSame('<b>x</b>', $this->emp('manager')->resortAdmin->fresh()->first_name);
    }

    // Maintenance: HR raises for anyone, an HOD for their own department, everyone else only for themselves.
    public function test_maintenance_request_is_raised_only_for_people_you_may_act_for()
    {
        $building = DB::table('building_models')->insertGetId(['resort_id' => $this->resortId, 'BuildingName' => 'B-W2', 'created_at' => now(), 'updated_at' => now()]);
        $store = fn ($raisedBy) => $this->postJson(route('resort.accommodation.StoreMaintenanceRequest'),
            ['raised_by' => $raisedBy, 'building_id' => $building, 'descriptionIssues' => 'Tap leaking', 'priority' => 'Low']);
        $count = fn () => DB::table('maintanace_requests')->where('resort_id', $this->resortId)->where('descriptionIssues', 'Tap leaking')->count();

        $employee = $this->emp('employee');
        $otherDept = Employee::where('resort_id', $this->resortId)->where('Dept_id', '!=', $employee->Dept_id)->where('status', 'Active')->firstOrFail();

        $this->as('employee');
        $store($otherDept->id)->assertForbidden();
        $this->getJson(route('resort.accommodation.getEmployeeAccommodation', ['emp_id' => $otherDept->id]))->assertForbidden();
        $this->assertSame(0, $count());
        $store($employee->id)->assertJson(['success' => true]);
        $this->assertSame(1, $count());

        $hod = $this->emp('hod.kitchen');
        $sameDept = Employee::where('resort_id', $this->resortId)->where('Dept_id', $hod->Dept_id)->where('id', '!=', $hod->id)->where('status', 'Active')->first();
        $this->as('hod.kitchen');
        $store($employee->Dept_id === $hod->Dept_id ? $otherDept->id : $employee->id)->assertForbidden();
        if ($sameDept) {
            $store($sameDept->id)->assertJson(['success' => true]);
        }

        $this->as('hr');
        $store($otherDept->id)->assertJson(['success' => true]);
    }
}

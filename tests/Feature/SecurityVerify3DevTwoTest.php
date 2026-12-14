<?php

namespace Tests\Feature;

use App\Events\ChatMemberRemoved;
use App\Helpers\Common;
use App\Http\Controllers\Resorts\FileManagment\FileManageController;
use App\Http\Controllers\Resorts\FileManagment\FileShareController;
use App\Models\Employee;
use App\Models\ResortAdmin;
use App\Services\Wisdom\PolicyLibrary;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Security verify round 3, developer 2: M7, L2, L3, L5, L10, L12, L13, L14, L15. Every test builds its own data. */
class SecurityVerify3DevTwoTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Mail::fake();
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);
    }

    private function api(string $login): ResortAdmin
    {
        $this->app['auth']->forgetGuards();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        $admin = ResortAdmin::where('email', "{$login}@demo.thewisdom.ai")->firstOrFail();
        Passport::actingAs($admin, [], 'api');
        return $admin;
    }

    private function folder(string $name, int $under = 0): int
    {
        return DB::table('filemangement_systems')->insertGetId([
            'resort_id' => $this->resortId, 'Folder_unique_id' => substr(md5(uniqid($name, true)), 0, 10), 'UnderON' => $under,
            'Folder_Name' => $name, 'Folder_Type' => 'categorized', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function rootOf(Employee $e): int
    {
        return (int) (DB::table('filemangement_systems')->where('resort_id', $this->resortId)->where('Folder_Type', 'categorized')
            ->where('UnderON', 0)->where('Folder_Name', $e->Emp_id)->value('id') ?: $this->folder($e->Emp_id));
    }

    private function uid(int $folderId): string
    {
        return DB::table('filemangement_systems')->where('id', $folderId)->value('Folder_unique_id');
    }

    private function building(string $name = 'V3 Block'): int
    {
        return DB::table('building_models')->insertGetId(['resort_id' => $this->resortId, 'BuildingName' => $name, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function deptEmployee(string $login, ?string $title = null): Employee
    {
        return Employee::where('resort_id', $this->resortId)->where('Dept_id', $this->emp($login)->Dept_id)
            ->where('id', '!=', $this->emp($login)->id)
            ->when($title, fn ($q) => $q->whereHas('position', fn ($p) => $p->where('position_title', $title)))
            ->firstOrFail();
    }

    // M7: a maintenance request's detail page (web + mobile) follows the list rule.
    public function test_m7_maintenance_detail_only_for_hr_requester_assignee_and_department_heads()
    {
        $requester = $this->emp('employee');                     // Housekeeping
        $assignee = $this->emp('hod.engineering');
        $id = DB::table('maintanace_requests')->insertGetId([
            'resort_id' => $this->resortId, 'building_id' => $this->building(), 'FloorNo' => 1, 'RoomNo' => '101', 'Raised_By' => $requester->id,
            'Assigned_To' => $assignee->id, 'descriptionIssues' => 'Leaking tap', 'date' => now()->toDateString(), 'priority' => 'Low',
            'Status' => 'Assigned', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $key = base64_encode($id);

        foreach (['hr', 'employee', 'hod.engineering', 'hod.housekeeping'] as $login) {
            $this->as($login)->get(route('resort.accommodation.MainRequestDetails', $key))->assertOk();
        }
        $this->as('hod.engineering')->get(route('resort.accommodation.HODMainRequestDetails', $key))->assertOk();
        foreach (['hod.fnb', 'hod.frontoffice', 'supervisor'] as $login) {
            $this->as($login)->get(route('resort.accommodation.MainRequestDetails', $key))->assertForbidden();
            $this->as($login)->get(route('resort.accommodation.HODMainRequestDetails', $key))->assertForbidden();
        }

        $this->api('hod.fnb');
        $this->getJson("/api/accommodation/maintenance-request-details/{$key}")->assertForbidden();
        $this->api('employee');
        // Verify-4: the content, not just a 200 (the 'not found' branch also answers 200).
        $this->getJson("/api/accommodation/maintenance-request-details/{$key}")->assertOk()->assertJsonPath('status', true)
            ->assertJsonPath('maintanace_request.id', $id)->assertJsonPath('maintanace_request.descriptionIssues', 'Leaking tap');
    }

    // L2: removal and leaver cut-off tell the member's own channel; an orphaned group gets a new admin — verify-4 W2-D:
    // the most senior remaining member: GM (8) and EXCOM (1) before HOD (2) and MGR (4), not the earliest (Room Attendant, rank 6).
    public function test_l2_removed_member_is_told_and_orphaned_group_gets_an_admin()
    {
        Event::fake([ChatMemberRemoved::class]);
        $owner = $this->emp('hod.fnb');
        $first = $this->emp('employee')->resortAdmin;
        $second = $this->emp('supervisor')->resortAdmin;
        $manager = $this->emp('manager')->resortAdmin;
        $hod = $this->emp('hod.housekeeping')->resortAdmin;
        $heir = $this->emp('gm')->resortAdmin;
        $this->assertSame(8, (int) $this->emp('gm')->rank);
        $gid = DB::table('chat_group')->insertGetId(['resort_id' => $this->resortId, 'name' => 'V3', 'created_by' => $owner->resortAdmin->id, 'created_at' => now(), 'updated_at' => now()]);
        $row = fn ($id, $role) => ['chat_group_id' => $gid, 'user_id' => $id, 'role' => $role, 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()];
        DB::table('chat_group_member')->insert([$row($owner->resortAdmin->id, 'admin'), $row($first->id, 'member'), $row($second->id, 'member'), $row($manager->id, 'member'), $row($hod->id, 'member'), $row($heir->id, 'member')]);

        $this->as('hod.fnb')->postJson(route('resort.chat.removeMember', $gid), ['member_id' => $second->id])->assertOk();
        Event::assertDispatched(ChatMemberRemoved::class, fn ($e) => $e->userId === $second->id && $e->groupId === $gid
            && $e->broadcastOn()->name === 'private-chat.' . $second->id
            && $e->broadcastWith() === ['type' => 'group', 'type_id' => $gid, 'status' => 'removed']);

        DB::table('employees')->where('id', $owner->id)->update(['status' => 'Inactive']);   // no model hook: call it directly
        Employee::cutOffLeaver($owner->id);
        Event::assertDispatched(ChatMemberRemoved::class, fn ($e) => $e->userId === $owner->resortAdmin->id && $e->groupId === $gid);
        $this->assertSame($heir->id, (int) DB::table('chat_group')->where('id', $gid)->value('created_by'));
        $this->assertSame('admin', DB::table('chat_group_member')->where('chat_group_id', $gid)->where('user_id', $heir->id)->whereNull('deleted_at')->value('role'));
        $this->assertSame('member', DB::table('chat_group_member')->where('chat_group_id', $gid)->where('user_id', $first->id)->whereNull('deleted_at')->value('role'));
        // The new admin can now manage the group.
        $this->as('gm')->postJson(route('resort.chat.removeMember', $gid), ['member_id' => $first->id])->assertOk();
        $this->assertFalse(DB::table('chat_group_member')->where('chat_group_id', $gid)->where('user_id', $owner->resortAdmin->id)->whereNull('deleted_at')->exists());
    }

    // L3: reserved names on rename (web + mobile, incl. the next Emp_id); own root = UnderON 0; owner uploads/shares in
    // sub-folders; no move into an own descendant.
    public function test_l3_reserved_names_root_lookup_owner_sub_folders_and_move_cycle()
    {
        $me = $this->emp('employee');
        $root = $this->rootOf($me);
        $sub = $this->folder('Certificates', $root);
        $other = Employee::where('resort_id', $this->resortId)->where('id', '!=', $me->id)->value('Emp_id');
        foreach ([$other, Common::nextEmployeeId($this->resortId)] as $name) {
            $this->as('employee')->postJson(route('FileManage.RenameFile'), ['file_id' => $this->uid($sub), 'renameFile' => $name])->assertStatus(422);
        }
        $this->api('employee');
        $this->postJson('/api/resort/filemanagement/rename', ['type' => 'folder', 'unique_id' => $this->uid($sub), 'new_name' => $other])->assertStatus(422);
        $this->assertSame('Certificates', DB::table('filemangement_systems')->where('id', $sub)->value('Folder_Name'));

        // A sub-folder named like my Emp_id, older than my root, is not my root.
        DB::table('filemangement_systems')->where('id', $root)->delete();
        $decoy = $this->folder($me->Emp_id, $this->rootOf($this->emp('supervisor')));
        $root = $this->folder($me->Emp_id);
        $sub = $this->folder('Certificates', $root);
        $this->as('employee');
        $ids = (new \ReflectionMethod(FileManageController::class, 'visibleFolderIdsForCurrentUser'))->invoke(app(FileManageController::class));
        $this->assertContains($root, $ids);
        $this->assertNotContains($decoy, $ids);

        $upload = $this->as('employee')->post(route('FileManage.StoreFolderFiles'), [
            'FolderName' => base64_encode($sub), 'FolderFiles' => [UploadedFile::fake()->create('cert.pdf', 4, 'application/pdf')],
        ], ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
        $this->assertNotSame(403, $upload->status(), (string) $upload->getContent());
        $this->as('employee');
        $owns = new \ReflectionMethod(FileShareController::class, 'ownsShareable');
        $this->assertTrue($owns->invoke(app(FileShareController::class), 'folder', $sub));
        $this->assertFalse($owns->invoke(app(FileShareController::class), 'folder', $decoy));

        $child = $this->folder('Inside', $sub);
        $this->as('employee')->postJson(route('FileManage.MoveFolder'), ['FolderName' => [$this->uid($child)], 'FilesName' => [$this->uid($sub)]])
            ->assertStatus(422);
        $this->assertSame($root, (int) DB::table('filemangement_systems')->where('id', $sub)->value('UnderON'));
    }

    // L5: visa wizard documents are stored encrypted; raw curl / storage errors are replaced by a fixed message.
    public function test_l5_visa_documents_encrypted_and_errors_generic()
    {
        $target = $this->emp('employee');
        DB::table('employees')->where('id', $target->id)->update(['passport_number' => 'V3P123456']);
        $this->as('hr')->post(route('resort.visa.CreateEmployee'), [
            'passport_numb' => 'v3p 123456', 'document_types' => ['Passport'],
            'documents' => [UploadedFile::fake()->create('passport.pdf', 8, 'application/pdf')],
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('success', true);
        $path = DB::table('employees_documents')->where('employee_id', $target->id)->orderByDesc('id')->value('document_path');
        $this->assertStringEndsWith('.enc', $path);
        $this->assertSame(1, (int) DB::table('child_file_management')->where('File_Path', $path)->value('is_secure'));

        foreach ([\App\Http\Controllers\Resorts\Visa\RenewalController::class, \App\Http\Controllers\Resorts\Visa\XpactEmployeeController::class] as $class) {
            $m = new \ReflectionMethod($class, 'genericError');
            $msg = $m->invoke((new \ReflectionClass($class))->newInstanceWithoutConstructor(), 'ai', 'Could not resolve host: secret-ai.internal');
            $this->assertStringNotContainsString('secret-ai', $msg);
        }
        $this->assertStringNotContainsString("'message' =>  \$err", file_get_contents(app_path('Http/Controllers/Resorts/Visa/RenewalController.php')));
        $this->assertStringNotContainsString("\$aws['msg'],'status'", file_get_contents(app_path('Http/Controllers/Resorts/Visa/RenewalController.php')));
    }

    // L10: a department-scoped HOD gets no resort-wide room inventory; rooms list only their own staff's beds.
    public function test_l10_room_inventory_hidden_from_department_scoped_heads()
    {
        $building = $this->building();
        DB::table('bulidng_and_floor_and_rooms')->insert(['resort_id' => $this->resortId, 'building_id' => $building, 'Floor' => 1, 'Room' => '101', 'created_at' => now(), 'updated_at' => now()]);
        $room = DB::table('available_accommodation_models')->insertGetId(['resort_id' => $this->resortId, 'BuildingName' => $building, 'Floor' => 1,
            'Accommodation_type_id' => DB::table('accommodation_types')->insertGetId(['resort_id' => $this->resortId, 'created_at' => now(), 'updated_at' => now()]),
            'RoomNo' => '101', 'blockFor' => 'Male', 'Capacity' => 2, 'created_at' => now(), 'updated_at' => now()]);
        $fnb = $this->deptEmployee('hod.fnb');
        DB::table('assing_accommodations')->insert([
            ['resort_id' => $this->resortId, 'available_a_id' => $room, 'emp_id' => $fnb->id, 'created_at' => now(), 'updated_at' => now()],
            ['resort_id' => $this->resortId, 'available_a_id' => $room, 'emp_id' => 0, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->api('hr');
        $hr = $this->getJson('/api/accommodation/accommodation-hr-dashboard')->assertOk()->json('accomodation_data');
        $this->assertNotNull($hr['accommodation_room']);
        $this->assertSame(2, (int) collect($hr['building_static'])->firstWhere('id', $building)['BedCapacity']);
        $hrRooms = $this->postJson('/api/accommodation/hr-room-info', ['building_id' => $building])->assertOk()->json('accomodation_data.data');
        $this->assertCount(2, $hrRooms);

        $this->api('hod.fnb');
        $d = $this->getJson('/api/accommodation/accommodation-hr-dashboard')->assertOk()->json('accomodation_data');
        $this->assertNull($d['accommodation_room']);
        $this->assertNull($d['accommodation_building']);
        $b = collect($d['building_static'])->firstWhere('id', $building);
        $this->assertNull($b['TotalRoom']);
        $this->assertNull($b['BedCapacity']);
        $rooms = $this->postJson('/api/accommodation/hr-room-info', ['building_id' => $building])->assertOk()->json('accomodation_data.data');
        $this->assertCount(1, $rooms);
        $this->assertSame($fnb->id, (int) $rooms[0]['emp_id']);
        $this->assertNull($rooms[0]['Capacity']);
        $this->assertNull($rooms[0]['AssingAccommodationCount']);
    }

    // L12: the Performance menu migration finds the module by name; the review pages are granted to every position.
    public function test_l12_performance_migrations()
    {
        $moduleId = DB::table('modules')->whereRaw('LOWER(TRIM(module_name)) = ?', ['performance'])->value('id');
        $this->assertNotNull($moduleId);
        $pageId = DB::table('module_pages')->where('internal_route', 'Performance.bonusConfig')->value('id');
        if ($pageId) {
            DB::table('resort_interal_pages_permissions')->where('page_id', $pageId)->delete();
            DB::table('resort_pagewise_permissions')->where('page_permission_id', $pageId)->delete();
            DB::table('module_pages')->where('id', $pageId)->delete();
        }
        $ensure = require database_path('migrations/2026_12_07_100100_ensure_performance_menu_pages.php');
        DB::table('modules')->where('id', $moduleId)->update(['module_name' => 'Performance (renamed)']);
        $ensure->up();
        // Verify-4 W1-C: a renamed module is still found through its Performance.Hrdashboard page.
        $this->assertSame((int) $moduleId, (int) DB::table('module_pages')->where('internal_route', 'Performance.bonusConfig')->value('Module_Id'), 'renamed module found by its dashboard page');
        DB::table('modules')->where('id', $moduleId)->update(['module_name' => 'Performance']);
        $ensure->up();
        $this->assertSame((int) $moduleId, (int) DB::table('module_pages')->where('internal_route', 'Performance.bonusConfig')->value('Module_Id'));

        $mine = DB::table('module_pages')->where('internal_route', 'Performance.Review.mySelf')->value('id');
        $position = $this->emp('employee')->Position_id;
        $view = config('settings.resort_permissions.view');
        DB::table('resort_interal_pages_permissions')->where('page_id', $mine)->where('position_id', $position)->delete();
        $grant = require database_path('migrations/2026_12_11_100000_grant_performance_review_pages_view.php');
        $grant->up();
        $grant->up();   // idempotent
        $this->assertSame(1, DB::table('resort_interal_pages_permissions')->where('page_id', $mine)->where('position_id', $position)->where('Permission_id', $view)->count());

        $src = file_get_contents(app_path('Console/Commands/SecurityProdCheck.php'));
        foreach (['2026_12_07_100000', '2026_12_07_100100', '2026_12_11_100000'] as $prefix) {
            $this->assertStringContainsString("'{$prefix}'", $src);
        }
    }

    // L13: shared lookups are open to every portal user, and safe to be.
    public function test_l13_shared_lookups_mapped_and_safe()
    {
        $map = config('route_permissions.map');
        foreach (['resort.ta.PositionSections', 'resort.ta.getResortAgentTicketList', 'resort.ta.add.Agent', 'resort.ta.inlineUpdateAgent',
            'resort.ta.destroyAgentList', 'people.getDepartmentsByDivision', 'people.getSectionByDepartment', 'people.getPositionBySection',
            'people.getReportingPerson', 'people.getBenefitGridByPosition', 'employee.get.details', 'getCurrencyRates'] as $r) {
            $this->assertSame(['*', 'any_authenticated'], $map[$r] ?? null, $r);
        }

        $ownDept = $this->emp('employee')->Dept_id;
        $this->as('employee')->postJson(route('resort.ta.PositionSections'), ['deptId' => $ownDept])->assertOk()->assertJsonPath('success', true);
        $this->as('employee')->postJson(route('resort.ta.add.Agent'), ['name' => 'X', 'agents_email' => 'x@example.com'])->assertForbidden();

        $fnbDept = $this->emp('hod.fnb')->Dept_id;
        $rows = $this->as('hr')->getJson(route('people.getReportingPerson', ['department_id' => $fnbDept, 'rank' => '6']))->assertOk()->json('data');
        $this->assertNotEmpty($rows);
        $this->assertSame(['id', 'Emp_id', 'first_name', 'last_name', 'rank', 'Dept_id'], array_keys($rows[0]));
        $this->as('employee')->getJson(route('people.getReportingPerson', ['department_id' => $fnbDept, 'rank' => '6']))->assertOk()->assertJsonPath('data', []);
        $this->as('employee')->getJson(route('employee.get.details', ['employee_id' => $this->emp('hod.fnb')->id]))->assertForbidden();
    }

    // L14: a 5xx from the AI service stops the hourly sync; a resort with no policy folder and nothing indexed is skipped.
    public function test_l14_policy_sync_stops_on_server_error_and_skips_empty_resorts()
    {
        config(['services.ai_service.url' => 'http://ai.test', 'services.wisdom_ai.internal_key' => 'k']);
        Http::swap(new \Illuminate\Http\Client\Factory);
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            return Http::response('Bad gateway', 502);
        });
        $this->artisan('wisdom:sync-policies')->assertExitCode(1);
        $this->assertSame(1, $calls);

        Http::swap(new \Illuminate\Http\Client\Factory);
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            return Http::response(['documents' => []]);
        });
        $empty = 987654321;   // no folders at all
        $this->assertSame(0, PolicyLibrary::sync($empty)['indexed']);
        $this->assertSame(1, $calls);
        $this->assertTrue(PolicyLibrary::sync($empty)['skipped'] ?? false);
        $this->assertSame(1, $calls, 'the second run asks the AI service nothing');
    }

    // L15: an EXCOM sees a training's participants only for their own department; HR sees everyone.
    public function test_l15_training_participants_scoped_for_excom()
    {
        $program = DB::table('learning_programs')->insertGetId(['resort_id' => $this->resortId, 'name' => 'V3 Safety', 'created_at' => now(), 'updated_at' => now()]);
        $schedule = DB::table('training_schedules')->insertGetId(['resort_id' => $this->resortId, 'training_id' => $program, 'start_date' => now()->toDateString(),
            'end_date' => now()->toDateString(), 'status' => 'Ongoing', 'created_at' => now(), 'updated_at' => now()]);
        $part = fn ($empId) => ['training_schedule_id' => $schedule, 'employee_id' => $empId, 'created_at' => now(), 'updated_at' => now()];
        DB::table('training_participants')->insert([$part($this->emp('employee')->id)]);
        $url = '/api/learning/training-based-participant/' . base64_encode($program);

        $this->api('excom');
        $this->getJson($url)->assertForbidden();
        $assistant = $this->deptEmployee('excom', 'Executive Assistant');
        DB::table('training_participants')->insert([$part($assistant->id)]);
        $this->assertSame([$assistant->id], collect($this->getJson($url)->assertOk()->json('participant_list'))->pluck('id')->all());

        $this->api('hr');
        $this->assertCount(2, $this->getJson($url)->assertOk()->json('participant_list'));

        foreach (['grivance/create.blade.php', 'grivance/investigationreport.blade.php'] as $view) {
            $src = file_get_contents(resource_path("views/resorts/GrievanceAndDisciplinery/{$view}"));
            $this->assertStringNotContainsString('.val(response.data.Superviser.Main_Name)', $src, $view);
        }
    }

    // L15 follow-up: attendance marking is HR / L&D / the session's trainer only (a bare EXCOM is refused, on any
    // training); the trainer sees the whole participant list; the L&D-manager endpoint marks participants only.
    public function test_l15_training_attendance_marking_gates()
    {
        $program = DB::table('learning_programs')->insertGetId(['resort_id' => $this->resortId, 'name' => 'V3 Fire Drill', 'created_at' => now(), 'updated_at' => now()]);
        $schedule = DB::table('training_schedules')->insertGetId(['resort_id' => $this->resortId, 'training_id' => $program, 'start_date' => now()->toDateString(),
            'end_date' => now()->toDateString(), 'status' => 'Ongoing', 'created_at' => now(), 'updated_at' => now()]);
        $housekeeping = $this->emp('employee');
        $fnb = $this->emp('hod.fnb');
        $part = fn ($empId) => ['training_schedule_id' => $schedule, 'employee_id' => $empId, 'created_at' => now(), 'updated_at' => now()];
        DB::table('training_participants')->insert([$part($housekeeping->id), $part($fnb->id)]);
        $mark = fn ($empId, $url = '/api/learning/mark-attendance') => $this->postJson($url,
            ['training_schedule_id' => $schedule, 'employees' => [['employee_id' => $empId, 'status' => 'Present']]]);
        $marked = fn ($empId) => DB::table('training_attendance')->where('training_schedule_id', $schedule)->where('employee_id', $empId)->exists();

        // A bare EXCOM (no participant of theirs, not the trainer, not L&D) can neither mark nor list.
        $this->api('excom');
        $mark($housekeeping->id)->assertForbidden();
        $this->assertFalse($marked($housekeeping->id));
        $this->getJson('/api/learning/training-based-participant/' . base64_encode($program))->assertForbidden();

        // The same EXCOM as this session's trainer: marks it and sees every participant.
        DB::table('learning_programs')->where('id', $program)->update(['trainer' => $this->emp('excom')->id]);
        $this->api('excom');
        $mark($housekeeping->id)->assertOk()->assertJson(['success' => true]);
        $this->assertTrue($marked($housekeeping->id));
        $this->assertEqualsCanonicalizing([$housekeeping->id, $fnb->id],
            collect($this->getJson('/api/learning/training-based-participant/' . base64_encode($program))->assertOk()->json('participant_list'))->pluck('id')->all());

        // L&D manager endpoint: a participant yes, anyone else in the resort no.
        DB::table('resort_positions')->where('id', $fnb->Position_id)->update(['position_title' => 'L&D Manager']);
        $this->api('hod.fnb');
        $mark($this->emp('supervisor')->id, '/api/ld-manager/mark-attendance')->assertStatus(422);
        $this->assertFalse($marked($this->emp('supervisor')->id));
        $mark($fnb->id, '/api/ld-manager/mark-attendance')->assertOk()->assertJson(['success' => true]);
        $this->assertTrue($marked($fnb->id));
    }
}

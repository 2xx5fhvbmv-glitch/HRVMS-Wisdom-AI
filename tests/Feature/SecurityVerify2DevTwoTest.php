<?php

namespace Tests\Feature;

use App\Http\Controllers\Resorts\Accommodation\EventController;
use App\Http\Controllers\Resorts\WisdomChatController;
use App\Models\Employee;
use App\Models\ResortAdmin;
use App\Services\Visa\OpenRouterDocExtractor;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Security verify round 2, developer 2: M6, L2, L4, L5, L6, L7, L9, L10, L11, file folders, policy sync, permission preconditions. */
class SecurityVerify2DevTwoTest extends TestCase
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

    // M6: the maintenance calendar is for HR / Engineering EXCOM, HOD, Manager only.
    public function test_m6_calendar_only_for_hr_and_engineering_leaders()
    {
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        foreach (['hr', 'hr.manager', 'hod.engineering'] as $login) {
            $this->as($login)->get(route('resort.accommodation.getClanderData'), $ajax)->assertOk();
            $this->assertTrue(EventController::mayViewCalendar(ResortAdmin::where('email', "{$login}@demo.thewisdom.ai")->first()), $login);
        }
        foreach (['hod.fnb', 'manager', 'employee', 'gm'] as $login) {
            $this->as($login)->get(route('resort.accommodation.getClanderData'), $ajax)->assertForbidden();
            $this->as($login)->get(route('resort.accommodation.event.sidelist'), $ajax)->assertForbidden();
            $this->as($login)->get(route('resort.accommodation.event'))->assertForbidden();
        }
        $menu = $this->as('hod.fnb')->getJson(route('resort.getMenuData') . '?deviceType=desktop')->json('menuHtml');
        $this->assertStringNotContainsString(route('resort.accommodation.event'), (string) $menu);
    }

    // L7: a building from another resort is refused.
    public function test_l7_maintenance_request_refuses_another_resorts_building()
    {
        $other = DB::table('resorts')->where('id', '!=', $this->resortId)->value('id');
        $this->assertNotNull($other);
        $foreign = DB::table('building_models')->insertGetId(['resort_id' => $other, 'BuildingName' => 'Foreign block', 'created_at' => now(), 'updated_at' => now()]);
        $this->as('hr')->postJson(route('resort.accommodation.StoreMaintenanceRequest'), [
            'building_id' => $foreign, 'descriptionIssues' => 'Leak', 'date' => now()->format('d/m/Y'),
        ])->assertStatus(422)->assertJsonPath('errors.building_id.0', 'Please select a building.');
        $this->assertFalse(DB::table('maintanace_requests')->where('building_id', $foreign)->exists());
    }

    // L2: one live membership row per person; removal clears every row.
    public function test_l2_chat_member_unique_and_removed_completely()
    {
        $owner = $this->emp('hod.fnb')->resortAdmin;
        $member = $this->emp('manager')->resortAdmin;
        $gid = DB::table('chat_group')->insertGetId(['resort_id' => $this->resortId, 'name' => 'L2', 'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now()]);
        $row = fn ($id, $role) => ['chat_group_id' => $gid, 'user_id' => $id, 'role' => $role, 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()];
        DB::table('chat_group_member')->insert([$row($owner->id, 'admin'), $row($member->id, 'member')]);
        // Soft-deleted history rows may repeat; a second live row may not.
        DB::table('chat_group_member')->insert($row($member->id, 'member') + ['deleted_at' => now()]);
        try {
            DB::transaction(fn () => DB::table('chat_group_member')->insert($row($member->id, 'member')));
            $this->fail('a second live membership row was accepted');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertStringContainsString('chat_group_member_live_unique', $e->getMessage());
        }

        $this->as('hod.fnb')->postJson(route('resort.chat.removeMember', $gid), ['member_id' => $member->id])->assertOk();
        $this->assertSame(0, DB::table('chat_group_member')->where('chat_group_id', $gid)->where('user_id', $member->id)->whereNull('deleted_at')->count());
        // Re-adding after removal works (the soft-deleted rows do not collide).
        DB::table('chat_group_member')->insert($row($member->id, 'member'));
        $this->assertFileDoesNotExist(resource_path('views/resorts/chat/index.blade.php'));
    }

    // L4: a login drops the previous Wisdom chat history.
    public function test_l4_login_clears_wisdom_history()
    {
        session([WisdomChatController::SESSION_KEY => [['role' => 'user', 'content' => 'previous user']]]);
        event(new \Illuminate\Auth\Events\Login('resort-admin', $this->emp('hr')->resortAdmin, false));
        $this->assertFalse(session()->has(WisdomChatController::SESSION_KEY));
    }

    // L5: plaintext visa scans download again; the provider's error text never reaches the browser.
    public function test_l5_plaintext_visa_file_downloads_and_provider_error_is_generic()
    {
        $hr = $this->emp('hr');
        $path = "{$this->resortId}/visa/plain-scan.pdf";
        \App\Helpers\StorageHelper::disk()->put($path, '%PDF-1.4 plain');
        $id = DB::table('child_file_management')->insertGetId([
            'resort_id' => $this->resortId, 'Parent_File_ID' => $this->rootOf($hr), 'File_Name' => 'plain-scan.pdf', 'NewFileName' => 'plain-scan.pdf',
            'is_secure' => 0, 'File_Type' => 'pdf', 'File_Size' => 1, 'File_Path' => $path, 'File_Extension' => 'pdf',
            'File_Upload_By' => $hr->resortAdmin->id, 'unique_id' => 'l5' . uniqid(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $r = $this->as('hr')->getJson(route('resort.visa.XpactEmpFileDownload', base64_encode($id)))->assertOk();
        $this->assertNotSame('No', $r->json('NewURLshow'));
        $this->assertSame('application/pdf', $r->json('mimeType'));

        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response(['error' => ['message' => 'PROVIDER-SECRET-TEXT']], 400)]);
        config(['services.openrouter.key' => 'test-key']);
        $out = (new OpenRouterDocExtractor)->extract(UploadedFile::fake()->create('p.pdf', 4, 'application/pdf'), 'passport');
        $this->assertSame('error', $out['status']);
        $this->assertStringNotContainsString('PROVIDER-SECRET-TEXT', $out['message']);
    }

    // L6: a non-HR HOD gets no expat document dates from hr/due-soon.
    public function test_l6_due_soon_hides_expat_documents_from_non_visa_users()
    {
        // Verify-3: own data — an expat F&B employee whose visa expires in 10 days, so HR provably sees a document row.
        $expat = Employee::where('resort_id', $this->resortId)->where('Dept_id', $this->emp('hod.fnb')->Dept_id)
            ->where('status', 'Active')->where('id', '!=', $this->emp('hod.fnb')->id)->firstOrFail();
        DB::table('employees')->where('id', $expat->id)->update(['nationality' => 'Indian', 'residency_type' => 'expat']); // raw update skips Employee's residency hook
        DB::table('visa_employee_expiry_data')->insert(['resort_id' => $this->resortId, 'employee_id' => $expat->id, 'DocumentName' => 'Other',
            'Ai_extracted_data' => json_encode(['extracted_fields' => ['Visa Expiry Date' => now()->addDays(10)->toDateString()]]),
            'created_at' => now(), 'updated_at' => now()]);
        $kinds = fn ($r) => collect($r->assertOk()->json('data'))->pluck('kind')->all();

        $this->api('hr');
        $this->assertContains('document', $kinds($this->getJson('/api/hr/due-soon?days=365')));
        $this->api('hod.fnb');
        $this->assertNotContains('document', $kinds($this->getJson('/api/hr/due-soon?days=365')));
    }

    // L9: a resort employee outside the training sees it without the participant list; web marking needs a participant.
    public function test_l9_training_participants_only_for_participants_managers_and_ld()
    {
        // Verify-3: own training, one participant (the Room Attendant), so the test cannot skip.
        $program = DB::table('learning_programs')->insertGetId(['resort_id' => $this->resortId, 'name' => 'V2 L9', 'created_at' => now(), 'updated_at' => now()]);
        $schedule = (object) ['id' => DB::table('training_schedules')->insertGetId(['resort_id' => $this->resortId, 'training_id' => $program,
            'start_date' => now()->toDateString(), 'end_date' => now()->toDateString(), 'status' => 'Ongoing', 'created_at' => now(), 'updated_at' => now()])];
        DB::table('training_participants')->insert(['training_schedule_id' => $schedule->id, 'employee_id' => $this->emp('employee')->id, 'created_at' => now(), 'updated_at' => now()]);
        $participantIds = DB::table('training_participants')->where('training_schedule_id', $schedule->id)->pluck('employee_id')->all();
        $managerIds = DB::table('employees')->whereIn('id', $participantIds)->pluck('reporting_to')->all();
        $outsider = Employee::where('resort_id', $this->resortId)->whereNotIn('id', array_merge($participantIds, $managerIds))
            ->whereHas('resortAdmin', fn ($q) => $q->where('email', 'like', '%@demo.thewisdom.ai'))->get()
            ->first(fn ($e) => !\App\Helpers\Common::canMarkLearningAttendance($e, \App\Models\TrainingSchedule::find($schedule->id)));
        $this->assertNotNull($outsider, 'a demo login outside the training');
        Passport::actingAs($outsider->resortAdmin, [], 'api');
        $this->getJson('/api/learning/training-details/' . base64_encode($schedule->id))->assertOk()->assertJsonPath('training_data.participants', []);

        $nonParticipant = Employee::where('resort_id', $this->resortId)->whereNotIn('id', $participantIds)->value('id');
        $this->as('hr')->postJson(route('attendance.save'), [
            'training_schedule_id' => $schedule->id, 'employee_id' => $nonParticipant,
            'attendance_date' => DB::table('training_schedules')->where('id', $schedule->id)->value('start_date'), 'status' => 'Present',
        ])->assertStatus(422);
    }

    // L10: a non-HR HOD gets no resort-wide free-bed / capacity totals.
    public function test_l10_accommodation_totals_null_for_department_scoped_users()
    {
        // Verify-3: own room with a free bed, so HR provably gets numbers and the HOD's nulls mean something.
        $building = DB::table('building_models')->insertGetId(['resort_id' => $this->resortId, 'BuildingName' => 'V2 L10', 'created_at' => now(), 'updated_at' => now()]);
        $room = DB::table('available_accommodation_models')->insertGetId(['resort_id' => $this->resortId, 'BuildingName' => $building, 'Floor' => 1,
            'Accommodation_type_id' => DB::table('accommodation_types')->insertGetId(['resort_id' => $this->resortId, 'created_at' => now(), 'updated_at' => now()]),
            'RoomNo' => '1', 'blockFor' => 'Male', 'Capacity' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('assing_accommodations')->insert(['resort_id' => $this->resortId, 'available_a_id' => $room, 'emp_id' => 0, 'created_at' => now(), 'updated_at' => now()]);

        $this->api('hr');
        $hr = $this->getJson('/api/accommodation/accommodation-hr-dashboard')->assertOk()->json('accomodation_data');
        $this->assertGreaterThanOrEqual(1, $hr['available_bed']);
        $this->assertGreaterThanOrEqual(1, $hr['bed_static']['male_beds_total']);

        $this->api('hod.fnb');
        $data = $this->getJson('/api/accommodation/accommodation-hr-dashboard')->assertOk()->json('accomodation_data');
        $this->assertArrayHasKey('available_bed', $data);
        $this->assertNull($data['available_bed']);
        $this->assertNull($data['bed_static']['male_beds_total']);
    }

    // L11: the SQL guard is gone and the static prompt no longer points at custom-query tools.
    public function test_l11_read_query_guard_removed_and_prompt_fixed()
    {
        $this->assertFalse(class_exists(\App\Services\Wisdom\ReadQueryGuard::class));
        $src = file_get_contents(app_path('Services/Wisdom/OpenRouterClient.php'));
        $this->assertStringNotContainsString('custom-query tools', $src);
        $this->assertStringNotContainsString('passport number, probation status', $src);
    }

    // Folders: the owner may rename and add beneath their own sub-folders; not rename their root; no sub-folder named as an Emp_id.
    public function test_owner_manages_own_sub_folders_but_not_root_or_reserved_names()
    {
        $me = $this->emp('employee');
        $root = $this->rootOf($me);
        $sub = $this->folder('Certificates', $root);
        $subUid = DB::table('filemangement_systems')->where('id', $sub)->value('Folder_unique_id');
        $this->as('employee')->postJson(route('FileManage.RenameFile'), ['file_id' => $subUid, 'renameFile' => 'Certs'])->assertOk();
        $rootUid = DB::table('filemangement_systems')->where('id', $root)->value('Folder_unique_id');
        $this->as('employee')->postJson(route('FileManage.RenameFile'), ['file_id' => $rootUid, 'renameFile' => 'Mine'])->assertForbidden();

        $this->as('employee')->postJson(route('FileManage.CreateEmployeeFolder'), ['Folder_Name' => 'Deeper', 'flag' => base64_encode($sub)])
            ->assertJsonMissing(['message' => 'You do not have permission to add to this folder.']);
        $this->assertNotSame(403, $this->as('employee')->postJson(route('FileManage.CreateEmployeeFolder'), ['Folder_Name' => 'Deeper2', 'flag' => base64_encode($sub)])->status());

        $otherCode = Employee::where('resort_id', $this->resortId)->where('id', '!=', $me->id)->value('Emp_id');
        $this->as('employee')->postJson(route('FileManage.CreateEmployeeFolder'), ['Folder_Name' => $otherCode, 'flag' => base64_encode($sub)])->assertStatus(422);

        $otherSub = $this->folder('Theirs', $this->rootOf($this->emp('supervisor')));
        $otherUid = DB::table('filemangement_systems')->where('id', $otherSub)->value('Folder_unique_id');
        $this->as('employee')->postJson(route('FileManage.RenameFile'), ['file_id' => $otherUid, 'renameFile' => 'X'])->assertForbidden();
    }

    // wisdom:sync-policies stops at the first unreachable AI service instead of trying every resort.
    public function test_policy_sync_stops_when_ai_service_is_unreachable()
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        $calls = 0;
        Http::fake(function ($request) use (&$calls) {
            $calls++;
            return (Http::failedConnection('Connection refused'))($request);
        });
        $this->artisan('wisdom:sync-policies')->assertExitCode(1);
        $this->assertSame(1, $calls);
    }

    // Permission-blocking preconditions.
    public function test_permission_preconditions()
    {
        // Verify-3: read the route FILES — the router has already dropped a route that a later one with the same
        // method + URI replaced, so counting its names could never find the duplicate. One name may only be declared
        // for one method + URI (an identical repeated line is harmless); routes/resort_routemain.php is dead code.
        $defs = [];
        foreach (['web', 'api', 'resort_route', 'admin_route', 'shopkeeper_route'] as $file) {
            $src = preg_replace('~/\*.*?\*/~s', '', file_get_contents(base_path("routes/{$file}.php")));
            $src = preg_replace('~^\s*//.*$~m', '', $src);
            // Verify-4: one route STATEMENT at a time (up to its `;`, never into another Route::), so a definition whose
            // ->name() sits on a later line is counted too.
            preg_match_all('~Route::(\w+)\(\s*[\'"]([^\'"]*)[\'"](?:(?!Route::)[^;])*?->name\(\s*[\'"]([^\'"]+)[\'"]~', $src, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($m as $r) {
                $defs[$r[3][0]][strtolower($r[1][0]) . ' ' . trim($r[2][0], '/')] = "{$file}.php:" . (substr_count($src, "\n", 0, $r[0][1]) + 1);
            }
        }
        // Multi-line definitions are read with their method + URI (the old line-by-line scan recorded them as '? ?').
        $this->assertSame(['get resorts/{resortId}/budget/consolidated'], array_keys($defs['resort.budget.viewconsolidated'] ?? []));
        $this->assertSame(['get people/benefit-grid/view/{level}'], array_keys($defs['benefit.grid.view'] ?? []));
        $this->assertCount(1, $defs['Performance.HODdashboard'] ?? []);
        $this->assertSame([], array_filter($defs, fn ($d) => count($d) > 1), 'one route name declared for two different routes breaks route:cache');

        $map = config('route_permissions.map');
        foreach (['FileShare.index', 'FileShare.received', 'FileShare.employees', 'FileShare.departments', 'FileShare.store', 'FileShare.destroy'] as $r) {
            $this->assertSame('Employees.Documents', $map[$r][0], $r);
        }
        $this->assertSame(['*', 'any_authenticated'], $map['Performance.Meeting.GetPerformanceEmp']);
        foreach (['Performance.employees', 'Performance.kpi.KpiList', 'Performance.pip.index', 'Performance.Review.mySelf', 'Performance.bonusConfig'] as $r) {
            $this->assertTrue(DB::table('module_pages')->where('internal_route', $r)->exists(), $r);
        }
    }
}

<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\Employee;
use App\Models\ResortAdmin;
use App\Models\ResortPosition;
use App\Models\Task;
use App\Services\TaskService;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Once;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Sprint 4: A6 manual tasks (who may assign, notifications, task_events, My Tasks menu page) and A8 api.module gaps. */
class Sprint4TasksModuleGateTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private const OFF = 'This module is not enabled for your organization.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();   // Storage::fake on the configured disk
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Mail::fake();
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);
    }

    private function api(string $login): void
    {
        $this->app['auth']->forgetGuards();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        Passport::actingAs(ResortAdmin::where('email', "{$login}@demo.thewisdom.ai")->firstOrFail(), [], 'api');
    }

    private function notified(Task $task, string $page, string $login): int
    {
        return DB::table('resort_notifications')->where('request_id', $task->id)->where('page_id', $page)
            ->where('user_id', $this->emp($login)->id)->count();
    }

    private function events(Task $task): array
    {
        return DB::table('task_events')->where('task_id', $task->id)->orderBy('id')->pluck('event')->all();
    }

    /** An active employee of the HOD's own department (not the HOD). */
    private function fnbStaff(): Employee
    {
        $hod = $this->emp('hod.fnb');
        return Employee::where('resort_id', $this->resortId)->where('Dept_id', $hod->Dept_id)->where('id', '!=', $hod->id)
            ->where(fn ($w) => $w->whereNull('status')->orWhereIn('status', ['Active', 'Probationary']))->firstOrFail();
    }

    private function moduleOff(string $name): void
    {
        $moduleId = DB::table('modules')->where('module_name', $name)->value('id');
        DB::table('resort_pagewise_permissions')->where('resort_id', $this->resortId)->where('Module_id', $moduleId)->delete();
        Once::flush();
    }

    public function test_who_may_assign_to_whom_through_the_api()
    {
        $staff = $this->fnbStaff();
        $foreign = Employee::where('resort_id', '!=', $this->resortId)->firstOrFail();
        $new = fn (int $to) => ['title' => 'Restock linen', 'assigned_to' => $to, 'priority' => 'high', 'due_at' => now()->addDays(2)->toDateString()];

        // HR: anyone in the resort, never another resort.
        $this->api('hr.manager');
        $this->postJson('/api/tasks', $new($this->emp('employee')->id))->assertCreated()
            ->assertJsonPath('data.assigned_to.id', $this->emp('employee')->id)->assertJsonPath('data.priority', 'high');
        $this->api('hr.manager');
        $this->postJson('/api/tasks', $new($foreign->id))->assertStatus(422)->assertJsonValidationErrors('assigned_to');

        // HOD: own department and self, not another department.
        $this->api('hod.fnb');
        $this->postJson('/api/tasks', $new($staff->id))->assertCreated();
        $this->api('hod.fnb');
        $this->postJson('/api/tasks', $new($this->emp('hod.fnb')->id))->assertCreated();
        $this->api('hod.fnb');
        $this->postJson('/api/tasks', $new($this->emp('employee')->id))->assertStatus(422);
        $this->api('hod.fnb');
        $ids = collect($this->getJson('/api/tasks/assignees')->assertOk()->json('data'))->pluck('id');
        $this->assertContains($staff->id, $ids);
        $this->assertNotContains($this->emp('employee')->id, $ids);

        // Line worker: only themselves.
        $this->api('employee');
        $this->postJson('/api/tasks', $new($this->emp('employee')->id))->assertCreated();
        $this->api('employee');
        $this->postJson('/api/tasks', $new($this->emp('supervisor')->id))->assertStatus(422);
        $this->api('employee');
        $this->assertSame([$this->emp('employee')->id], collect($this->getJson('/api/tasks/assignees')->json('data'))->pluck('id')->all());

        // Validation.
        $this->api('employee');
        $this->postJson('/api/tasks', ['assigned_to' => $this->emp('employee')->id, 'due_at' => now()->subDay()->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors(['title', 'due_at']);
    }

    public function test_create_comment_complete_notify_the_other_party_and_write_task_events()
    {
        $this->api('hod.fnb');
        $staff = $this->fnbStaff();
        $id = $this->postJson('/api/tasks', ['title' => 'Polish cutlery', 'assigned_to' => $staff->id])->assertCreated()->json('data.id');
        $task = Task::findOrFail($id);
        $this->assertSame($this->emp('hod.fnb')->id, (int) $task->created_by);
        $this->assertSame(1, DB::table('resort_notifications')->where('request_id', $id)->where('page_id', 'task-assigned')->where('user_id', $staff->id)->count());

        // Creator comments → assignee told; assignee comments → creator told.
        TaskService::comment($task, $this->emp('hod.fnb'), 'Before lunch please');
        $this->assertSame(1, DB::table('resort_notifications')->where('request_id', $id)->where('page_id', 'task-comment')->where('user_id', $staff->id)->count());
        TaskService::comment($task, $staff, 'On it');
        $this->assertSame(1, $this->notified($task, 'task-comment', 'hod.fnb'));

        TaskService::setStatus($task, 'in_progress', $staff);
        TaskService::complete($task->fresh(), $staff, null);
        $this->assertSame(1, $this->notified($task, 'task-completed', 'hod.fnb'));
        $this->assertSame(['created', 'comment', 'comment', 'status', 'completed'], $this->events($task));
        $row = DB::table('task_events')->where('task_id', $id)->where('event', 'status')->first();
        $this->assertSame((int) $this->resortId, (int) $row->resort_id);
        $this->assertSame($staff->id, (int) $row->employee_id);
        $this->assertSame(['from' => 'open', 'to' => 'in_progress'], json_decode($row->meta, true));

        // System task (no creator): the assignee's comment tells nobody; cancel is logged.
        $system = TaskService::create(['resort_id' => $this->resortId, 'title' => 'Renew visa', 'assigned_to' => $staff->id, 'source_type' => 'leave', 'source_id' => 77]);
        $before = DB::table('resort_notifications')->where('request_id', $system->id)->count();
        TaskService::comment($system, $staff, 'Booked');
        $this->assertSame($before, DB::table('resort_notifications')->where('request_id', $system->id)->count());
        TaskService::setStatus($system, 'cancelled', $this->emp('hr.manager'));
        $this->assertSame(['created', 'comment', 'cancelled'], $this->events($system));
        $this->assertNull(DB::table('task_events')->where('task_id', $system->id)->where('event', 'created')->value('employee_id'));
    }

    public function test_web_form_creates_a_task_and_refuses_an_out_of_scope_assignee()
    {
        $this->as('hod.fnb')->get(route('resort.tasks.index'))->assertOk()
            ->assertSee(route('resort.tasks.store'), false)->assertSee('value="' . $this->fnbStaff()->id . '"', false);

        $this->as('hod.fnb')->post(route('resort.tasks.store'), ['title' => 'Fold napkins', 'assigned_to' => $this->fnbStaff()->id, 'priority' => 'low'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue(Task::where('resort_id', $this->resortId)->where('title', 'Fold napkins')->where('assigned_to', $this->fnbStaff()->id)->exists());

        $this->as('hod.fnb')->post(route('resort.tasks.store'), ['title' => 'Elsewhere', 'assigned_to' => $this->emp('employee')->id])
            ->assertSessionHasErrors('assigned_to');
        $this->assertFalse(Task::where('title', 'Elsewhere')->exists());
    }

    public function test_my_tasks_is_a_people_menu_page_every_position_may_view()
    {
        $page = DB::table('module_pages')->where('internal_route', 'resort.tasks.index')->first();
        $this->assertNotNull($page, 'migration 2026_12_16_160100 ran');
        $this->assertSame((int) DB::table('modules')->where('module_name', 'People')->value('id'), (int) $page->Module_Id);
        $this->assertContains('resort.tasks.index', Common::SELF_SERVICE_PAGE_ROUTES);

        $this->as('hr.manager');
        $position = ResortPosition::create(['resort_id' => $this->resortId, 'dept_id' => $this->emp('employee')->Dept_id, 'position_title' => 'S4 Helper',
            'code' => 'S4H', 'short_title' => '', 'status' => 'active', 'Rank' => 6]);
        $this->assertTrue(DB::table('resort_interal_pages_permissions')->where('position_id', $position->id)->where('page_id', $page->id)
            ->where('Permission_id', config('settings.resort_permissions.view'))->exists(), 'new positions get View on My Tasks');

        $menu = collect(Common::visibleResortMenu(ResortAdmin::where('email', 'employee@demo.thewisdom.ai')->firstOrFail()))
            ->firstWhere('ModuleName', 'People');
        $this->assertContains('resort.tasks.index', array_column($menu['submenu'], 'route'));
    }

    public function test_newly_gated_mobile_routes_follow_their_module()
    {
        $this->moduleOff('People');
        foreach (['/api/resignation/resignation-dashboard', '/api/announcement/list', '/api/request/request-dashboard', '/api/on-boarding/on-boarding-dashboard'] as $url) {
            $this->api('employee');
            $this->getJson($url)->assertStatus(403)->assertJson(['message' => self::OFF]);
        }
        // Tasks, profile and notifications stay ungated.
        $this->api('employee');
        $this->getJson('/api/tasks')->assertOk();
        $this->api('employee');
        $this->assertNotSame(self::OFF, $this->getJson('/api/resort/profile')->json('message'));

        $this->moduleOff('Payroll');
        $this->api('employee');
        $this->getJson('/api/shop/employee-dashboard')->assertStatus(403)->assertJson(['message' => self::OFF]);

        $this->moduleOff('Leave');
        $this->api('employee');
        $this->getJson('/api/resort/employee-leave/' . $this->emp('employee')->id)->assertStatus(403)->assertJson(['message' => self::OFF]);
    }
}

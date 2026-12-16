<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\ResortAdmin;
use App\Models\Task;
use App\Services\TaskService;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** F6 task module: TaskService (dedupe, complete with proof, reminders), mobile API scoping, web "My Tasks". */
class TaskModuleTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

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

    private function task(string $assignee, ?string $creator = 'hod.fnb', array $extra = []): Task
    {
        return TaskService::create($extra + [
            'resort_id' => $this->resortId, 'title' => 'Check fire exits', 'assigned_to' => $this->emp($assignee)->id,
            'created_by' => $creator ? $this->emp($creator)->id : null, 'priority' => 'normal', 'due_at' => now()->addDays(3),
        ]);
    }

    /** A task in another resort (no DEMOTEST rows touched outside this transaction). */
    private function foreignTask(): Task
    {
        $other = Employee::where('resort_id', '!=', $this->resortId)->firstOrFail();
        return Task::create(['resort_id' => $other->resort_id, 'title' => 'Foreign', 'assigned_to' => $other->id, 'priority' => 'normal', 'status' => 'open']);
    }

    public function test_create_dedupes_an_open_task_from_the_same_source_and_notifies_the_assignee()
    {
        $a = $this->task('employee', 'hod.fnb', ['source_type' => 'leave', 'source_id' => 991]);
        $b = $this->task('employee', 'hod.fnb', ['source_type' => 'leave', 'source_id' => 991]);
        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, DB::table('resort_notifications')->where('request_id', $a->id)->where('page_id', 'task-assigned')
            ->where('user_id', $this->emp('employee')->id)->count());

        $this->assertNotSame($a->id, $this->task('supervisor', 'hod.fnb', ['source_type' => 'leave', 'source_id' => 991])->id, 'other assignee');
        $a->update(['status' => 'done']);
        $this->assertNotSame($a->id, $this->task('employee', 'hod.fnb', ['source_type' => 'leave', 'source_id' => 991])->id, 'a closed task does not block a new one');
        $this->assertNotSame($a->id, $this->task('employee')->id, 'no source: never deduped');
    }

    public function test_only_assignee_creator_or_hr_of_the_same_resort_see_a_task()
    {
        $task = $this->task('employee', 'hod.fnb');
        $foreign = $this->foreignTask();

        foreach (['employee', 'hod.fnb', 'hr'] as $login) {
            $this->api($login);
            $this->getJson("/api/tasks/{$task->id}")->assertOk()->assertJsonPath('data.title', 'Check fire exits');
        }
        $this->api('supervisor');
        $this->getJson("/api/tasks/{$task->id}")->assertNotFound();
        $this->postJson("/api/tasks/{$task->id}/complete")->assertNotFound();
        $this->assertSame('open', $task->fresh()->status);

        $this->api('hr');
        $this->getJson("/api/tasks/{$foreign->id}")->assertNotFound();
        $this->postJson("/api/tasks/{$foreign->id}/comment", ['body' => 'x'])->assertNotFound();
        $ids = collect($this->getJson('/api/tasks?scope=all')->assertOk()->json('data.tasks'))->pluck('id');
        $this->assertContains($task->id, $ids);
        $this->assertNotContains($foreign->id, $ids, 'leak 0: no task of another resort');

        $this->api('employee');
        $mine = collect($this->getJson('/api/tasks?scope=all&status=active')->assertOk()->json('data.tasks'))->pluck('id');
        $this->assertSame([$task->id], $mine->all(), 'scope=all is HR only; an employee sees their own');
    }

    public function test_status_comment_and_complete_with_proof_through_the_api()
    {
        $task = $this->task('employee', 'hod.fnb');
        $this->api('employee');
        $this->postJson("/api/tasks/{$task->id}/status", ['status' => 'in_progress'])->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->postJson("/api/tasks/{$task->id}/status", ['status' => 'bogus'])->assertStatus(422);
        $this->postJson("/api/tasks/{$task->id}/comment", ['body' => 'Started on level 2'])->assertOk()
            ->assertJsonPath('data.comments.0.body', 'Started on level 2');

        $this->post("/api/tasks/{$task->id}/complete", ['proof' => UploadedFile::fake()->create('exit.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.status', 'done');
        $task->refresh();
        $this->assertNotNull($task->completed_at);
        $this->assertStringStartsWith("task_proofs/{$this->resortId}/{$task->id}/", $task->proof_path);
        Storage::disk(config('settings.storage_driver'))->assertExists($task->proof_path);
        $this->assertSame(1, DB::table('resort_notifications')->where('request_id', $task->id)->where('page_id', 'task-completed')
            ->where('user_id', $this->emp('hod.fnb')->id)->count(), 'creator told on completion');

        $this->post("/api/tasks/{$task->id}/complete", ['proof' => UploadedFile::fake()->create('x.php', 1, 'application/x-php')], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_remind_sends_the_day_before_and_one_overdue_alert_for_high_tasks()
    {
        $tomorrow = $this->task('employee', 'hod.fnb', ['due_at' => now()->addDay()->setTime(10, 0)]);
        $overdue = $this->task('supervisor', 'hod.fnb', ['priority' => 'urgent', 'due_at' => now()->subDays(2)]);
        $overdueLow = $this->task('supervisor', 'hod.fnb', ['priority' => 'low', 'due_at' => now()->subDays(2)]);

        $this->artisan('tasks:remind')->assertSuccessful();
        $this->artisan('tasks:remind')->assertSuccessful();

        $count = fn (Task $t, string $page, string $login) => DB::table('resort_notifications')->where('request_id', $t->id)
            ->where('page_id', $page)->where('user_id', $this->emp($login)->id)->count();
        $this->assertSame(1, $count($tomorrow, 'task-due-reminder', 'employee'));
        $this->assertSame(1, $count($overdue, 'task-overdue', 'hod.fnb'));
        $this->assertSame(0, $count($overdueLow, 'task-overdue', 'hod.fnb'), 'low priority is not escalated');
    }

    public function test_web_my_tasks_lists_own_tasks_and_completes()
    {
        $mine = $this->task('hr.manager', 'hod.fnb');
        $notMine = $this->task('supervisor', 'hod.fnb');

        $this->as('hr.manager')->get(route('resort.tasks.index'))->assertOk()->assertSee('Check fire exits')
            ->assertSee(route('resort.tasks.complete', $mine->id), false)
            ->assertDontSee(route('resort.tasks.complete', $notMine->id), false);

        $this->as('hr.manager')->post(route('resort.tasks.comment', $mine->id), ['body' => 'Noted'])->assertRedirect();
        $this->as('hr.manager')->post(route('resort.tasks.complete', $mine->id))->assertRedirect();
        $this->assertSame('done', $mine->fresh()->status);
        $this->assertSame('Noted', $mine->comments()->value('body'));

        $this->as('employee')->post(route('resort.tasks.complete', $notMine->id))->assertNotFound();
    }
}

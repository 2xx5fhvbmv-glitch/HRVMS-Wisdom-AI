<?php

namespace Tests\Feature;

use App\Models\ManningResponse;
use App\Models\ResortAdmin;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/**
 * Module 15 C1/C2 and Module 16 C1/C2 (consolidated-issues.md): manager calendar scope, announcement category
 * in-use guard, budget stage order and the approved-budget lock.
 */
class ChatWfpCriticalFixesTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);
    }

    private function api(string $login): void
    {
        $this->app['auth']->forgetGuards();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();   // controllers read the user in their constructor
        }
        Passport::actingAs(ResortAdmin::where('email', "{$login}@demo.thewisdom.ai")->firstOrFail(), [], 'api');
    }

    public function test_manager_calendar_is_refused_to_staff_and_open_to_hr()
    {
        $this->api('employee');
        $this->postJson('/api/calendar/manager-dashboard', ['filter' => 'monthly'])->assertStatus(403);

        $this->api('hr');
        $this->postJson('/api/calendar/manager-dashboard', ['filter' => 'monthly'])->assertOk()->assertJson(['success' => true]);
    }

    public function test_a_used_announcement_category_cannot_be_deleted()
    {
        $cat = DB::table('announcement_category')->insertGetId(['resort_id' => $this->resortId, 'name' => 'Employee of the Month', 'created_at' => now(), 'updated_at' => now()]);
        $ann = DB::table('announcement')->insertGetId(['resort_id' => $this->resortId, 'title' => $cat, 'employee_id' => $this->emp('employee')->id,
            'message' => 'Well done', 'status' => 'Published', 'archived' => 0, 'created_at' => now(), 'updated_at' => now()]);

        $this->as('hr')->deleteJson(route('announcement.category.destory', base64_encode($cat)))->assertStatus(422);
        $this->assertDatabaseHas('announcement', ['id' => $ann]);
    }

    public function test_budget_stages_go_in_order_and_an_approved_budget_is_locked()
    {
        $year = now()->year + 1;
        foreach (DB::table('resort_departments')->where('resort_id', $this->resortId)->where('status', 'active')->pluck('id') as $dept) {
            ManningResponse::create(['resort_id' => $this->resortId, 'dept_id' => $dept, 'year' => $year, 'employment_type' => 'Permanent',
                'status' => 'submitted', 'total_headcount' => 1, 'total_filled_positions' => 1, 'total_vacant_positions' => 0]);
        }
        $stages = fn () => ManningResponse::where('resort_id', $this->resortId)->where('year', $year)->pluck('budget_process_status')->unique()->values()->all();

        // Finance cannot skip HR.
        $this->as('finance')->postJson(route('resort.SendToFinance.manning.notification'), ['year' => $year, 'employment_type' => 'Permanent'])
            ->assertJson(['success' => false]);
        $this->assertSame([null], $stages());

        $this->as('hr')->postJson(route('resort.SendToFinance.manning.notification'), ['year' => $year, 'employment_type' => 'Permanent'])
            ->assertJson(['success' => true]);
        $this->assertSame(['Finance'], $stages());

        // Approved: HR can neither send it again nor send it back, and its total cannot be edited.
        $approved = ManningResponse::where('resort_id', $this->resortId)->where('year', $year)->first();
        $approved->update(['budget_process_status' => 'Approved']);
        $this->as('hr')->postJson(route('resort.ReviseBudget.manning.notification'),
            ['budget_id' => $approved->id, 'department_id' => $approved->dept_id, 'ReviseBudgetComment' => 'x'])->assertStatus(423);
        DB::table('store_manning_response_parents')->insert(['Resort_id' => $this->resortId, 'Budget_id' => $approved->id,
            'Department_id' => $approved->dept_id, 'Total_Department_budget' => 1000, 'created_at' => now(), 'updated_at' => now()]);
        $this->as('hr')->putJson(route('resort.budget.updateParentTotal'),
            ['Budget_id' => $approved->id, 'Department_id' => $approved->dept_id, 'Total_Department_budget' => 5])->assertStatus(423);
        $this->assertSame('Approved', $approved->fresh()->budget_process_status);
    }
}

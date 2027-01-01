<?php

namespace Tests\Feature;

use App\Models\PerformaChildCycle;
use App\Models\PerformanceCycle;
use App\Models\ResortAdmin;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Performance audit C1/C2: reviews are submitted once and in order; a cycle with submitted reviews is cancelled, not erased. */
class PerformanceReviewLockTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        DB::table('employees')->update(['device_token' => null]);
    }

    private function actingAsEmployeeId(int $empId): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        $admin = ResortAdmin::findOrFail(\App\Models\Employee::findOrFail($empId)->Admin_Parent_id);
        return $this->actingAs($admin, 'resort-admin');
    }

    private function cycleFor(int $empId, ?int $managerId): array
    {
        $cycle = PerformanceCycle::create([
            'resort_id' => $this->resortId, 'Cycle_Name' => 'Lock test', 'CycleSummary' => 'x',
            'Start_Date' => now()->subDays(5)->toDateString(), 'End_Date' => now()->addDays(30)->toDateString(),
            'CycleReminders' => 'OFF',
        ]);
        $child = PerformaChildCycle::create([
            'Parent_cycle_id' => $cycle->id, 'Emp_main_id' => $empId, 'Manager_id' => $managerId,
            'self_review_status' => 'pending', 'manager_review_status' => 'pending',
        ]);
        return [$cycle, $child];
    }

    public function test_manager_waits_for_self_review_and_each_part_is_locked_once_submitted()
    {
        $employee = $this->emp('employee');
        $this->assertNotEmpty($employee->reporting_to, 'demo employee needs a manager');
        [, $child] = $this->cycleFor($employee->id, (int) $employee->reporting_to);
        $id = base64_encode($child->id);

        $this->actingAsEmployeeId((int) $employee->reporting_to)
            ->postJson(route('Performance.Review.submitManager', $id), ['note' => 'early'])
            ->assertStatus(422);

        $this->as('employee')->postJson(route('Performance.Review.submitSelf', $id), [])->assertOk();
        $this->as('employee')->postJson(route('Performance.Review.submitSelf', $id), [])->assertStatus(422);
        $this->assertSame('completed', $child->fresh()->self_review_status);

        $this->actingAsEmployeeId((int) $employee->reporting_to)
            ->postJson(route('Performance.Review.submitManager', $id), [])->assertOk();
        $this->actingAsEmployeeId((int) $employee->reporting_to)
            ->postJson(route('Performance.Review.submitManager', $id), [])->assertStatus(422);
    }

    public function test_deleting_a_cycle_with_a_submitted_review_cancels_it_and_keeps_the_rows()
    {
        $employee = $this->emp('employee');
        [$cycle, $child] = $this->cycleFor($employee->id, (int) $employee->reporting_to);
        $child->update(['self_review_status' => 'completed']);

        $this->as('hr')->deleteJson(route('Performance.cycle.destory', base64_encode($cycle->id)))->assertOk();

        $this->assertSame('Cancelled', $cycle->fresh()->status);
        $this->assertNotNull($child->fresh());

        [$empty] = $this->cycleFor($employee->id, (int) $employee->reporting_to);
        $this->as('hr')->deleteJson(route('Performance.cycle.destory', base64_encode($empty->id)))->assertOk();
        $this->assertNull(PerformanceCycle::find($empty->id));
    }
}

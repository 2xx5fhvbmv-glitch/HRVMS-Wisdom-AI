<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\Admin;
use App\Models\Employee;
use App\Models\EmployeeLeave;
use App\Models\EmployeeLeaveStatus;
use App\Models\ResortAdmin;
use App\Services\Approval\ApprovalChainResolver;
use Carbon\Carbon;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/**
 * F3 + W1 (decision 1): per-resort leave approval chain. No approval_chains row
 * = today's rank chain; 'steps' = the configured approvers; a leave with no
 * approver goes to the HR head; the web portal approves in chain order.
 */
class ApprovalChainLeaveTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private Employee $worker;     // rank 6, local
    private Employee $manager;    // rank 4/5 in the worker's department
    private int $categoryId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware([VerifyCsrfToken::class, ThrottleRequests::class, \Illuminate\Session\Middleware\AuthenticateSession::class]);
        Mail::fake();
        // FCM push is raw curl: no device tokens in this resort.
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null,
            // Annual Leave accrues from the joining anniversary: 11 months into the cycle, whatever today is.
            'joining_date' => now()->subYears(2)->subMonths(11)->subDays(5)->toDateString()]);

        $this->manager = Employee::where('resort_id', $this->resortId)->whereIn('rank', [4, 5])->where('status', 'Active')
            ->whereExists(fn ($q) => $q->from('employees as w')->whereColumn('w.Dept_id', 'employees.Dept_id')->where('w.rank', 6)->where('w.status', 'Active'))
            ->orderBy('id')->firstOrFail();
        $this->worker = Employee::where('resort_id', $this->resortId)->where('Dept_id', $this->manager->Dept_id)->where('rank', 6)
            ->where('status', 'Active')->orderByRaw("residency_type = 'local' DESC")->orderBy('id')->firstOrFail();
        $this->worker->reporting_to = $this->manager->id;
        $this->worker->saveQuietly();

        $this->categoryId = $this->categoryFor($this->worker);
        // One leave of a kind per year in the demo config; these tests submit several.
        DB::table('leave_categories')->where('resort_id', $this->resortId)->update(['number_of_times' => null]);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** A non-sick leave category the employee's grid gives days for. */
    private function categoryFor(Employee $e): int
    {
        $grade = Common::resolveEmpGrade($this->resortId, $e->rank, $e->benefit_grid_level);
        $id = (int) DB::table('resort_benifit_grid as g')->join('resort_benefit_grid_child as c', 'c.benefit_grid_id', '=', 'g.id')
            ->join('leave_categories as lc', 'lc.id', '=', 'c.leave_cat_id')
            ->where('g.resort_id', $this->resortId)->where('g.emp_grade', $grade)->where('c.rank', $e->rank)
            ->where('c.allocated_days', '>=', 5)->where('lc.leave_type', 'not like', '%Sick%')->where('lc.leave_type', '!=', 'Day Off')
            ->orderByRaw("lc.leave_type = 'Annual Leave' DESC")->value('lc.id');
        $this->assertGreaterThan(0, $id, "employee {$e->id} has a leave category with days");
        return $id;
    }

    private function login(Employee $e): ResortAdmin
    {
        DB::table('resort_admins')->where('id', $e->Admin_Parent_id)->update(['status' => 'active', 'must_change_password' => 0]);
        // Only the named demo logins' positions get the menu; give this one the same pages.
        Common::grantDefaultPageAccess($this->resortId, (int) $e->Position_id);
        return ResortAdmin::findOrFail($e->Admin_Parent_id);
    }

    private function web(Employee $e): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        return $this->withServerVariables(['HTTPS' => 'on'])->actingAs($this->login($e), 'resort-admin');
    }

    private function mobile(Employee $e): static
    {
        $this->app['auth']->forgetGuards();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        Passport::actingAs($this->login($e), [], 'api');
        return $this;
    }

    /** A Sunday→Monday pair well in the future (Friday is never a working day). */
    private function dates(int $weeksAhead): array
    {
        $from = Carbon::now()->addMonths(3)->next(Carbon::SUNDAY)->addWeeks($weeksAhead);
        return [$from, $from->copy()->addDay()];
    }

    private function colleague(): Employee
    {
        return Employee::where('resort_id', $this->resortId)->where('Dept_id', $this->worker->Dept_id)->where('status', 'Active')
            ->whereNotIn('id', [$this->worker->id])->orderBy('id')->firstOrFail();
    }

    private function submitWeb(Employee $e, int $weeksAhead = 0): EmployeeLeave
    {
        [$from, $to] = $this->dates($weeksAhead);
        $this->web($e)->postJson(route('leave-applications.store'), [
            'leave_category_id' => [$this->categoryId],
            'from_date' => [$from->format('d/m/Y')], 'to_date' => [$to->format('d/m/Y')],
            'reason' => 'Family visit', 'task_delegation' => $this->colleague()->id,
        ])->assertJson(['status' => 'success']);
        return EmployeeLeave::where('emp_id', $e->id)->whereDate('from_date', $from->toDateString())->latest('id')->firstOrFail();
    }

    private function submitApi(Employee $e, int $weeksAhead = 1): EmployeeLeave
    {
        [$from, $to] = $this->dates($weeksAhead);
        $this->mobile($e)->postJson('/api/resort/leave-add', [
            'leave_category_id' => [$e->is($this->worker) ? $this->categoryId : $this->categoryFor($e)],
            'from_date' => [$from->toDateString()], 'to_date' => [$to->toDateString()],
            'reason' => 'Family visit',
        ])->assertJson(['success' => true]);
        return EmployeeLeave::where('emp_id', $e->id)->whereDate('from_date', $from->toDateString())->latest('id')->firstOrFail();
    }

    private function chainOf(EmployeeLeave $leave): array
    {
        return EmployeeLeaveStatus::where('leave_request_id', $leave->id)->orderBy('id')->get()
            ->map(fn ($s) => [(int) $s->approver_id, (string) $s->approver_rank, $s->status])->all();
    }

    private function hrHeadId(?int $exclude = null): int
    {
        $hr = ApprovalChainResolver::hrHead($this->resortId, $exclude);
        $this->assertNotNull($hr, 'the demo resort has an HR head');
        return (int) $hr->id;
    }

    private function stepsChain(array $types): void
    {
        ApprovalChainResolver::save($this->resortId, 'leave', 'steps', array_map(fn ($t) => ['approver_type' => $t], $types));
    }

    // ── tests ────────────────────────────────────────────────────────────

    public function test_a_resort_without_a_chain_keeps_the_rank_chain()
    {
        $this->assertNull(ApprovalChainResolver::chainFor($this->resortId, 'leave'));
        $this->assertNull(ApprovalChainResolver::approversFor($this->worker, 'leave'));

        $leave = $this->submitWeb($this->worker);
        $this->assertSame([[$this->manager->id, (string) $this->manager->rank, 'Pending']], $this->chainOf($leave), 'rank 6: reporting manager only');
    }

    public function test_a_steps_resort_routes_to_the_reporting_manager_then_hr()
    {
        $this->stepsChain(['reporting_manager', 'hr_department']);
        $leave = $this->submitWeb($this->worker);
        $this->assertSame([$this->manager->id, $this->hrHeadId($this->worker->id)], array_column($this->chainOf($leave), 0));
    }

    public function test_a_step_that_is_the_requester_is_skipped()
    {
        $this->stepsChain(['reporting_manager', 'hr_department']);
        $this->worker->reporting_to = $this->worker->id;
        $this->worker->saveQuietly();
        $this->assertSame([$this->hrHeadId($this->worker->id)], array_column(ApprovalChainResolver::approversFor($this->worker->fresh(), 'leave'), 'id'));

        // The HR head's own leave goes to the other HR head, never to themselves.
        $hrHead = Employee::find($this->hrHeadId());
        $ids = array_column(ApprovalChainResolver::approversFor($hrHead, 'leave'), 'id');
        $this->assertNotContains($hrHead->id, $ids);
    }

    public function test_a_missing_reporting_manager_falls_through_to_hr()
    {
        $this->stepsChain(['reporting_manager', 'hr_department']);
        $this->worker->reporting_to = null;
        $this->worker->saveQuietly();
        $leave = $this->submitApi($this->worker->fresh());
        $this->assertSame([$this->hrHeadId($this->worker->id)], array_column($this->chainOf($leave), 0), 'missing RM -> HR, duplicate HR step skipped');
    }

    public function test_a_legacy_leave_with_no_approver_goes_to_hr()
    {
        // EXCOM outside HR: legacy chain is the GM alone. With no active GM it used to stay Pending forever.
        $hrDepts = Common::hrDepartmentIds($this->resortId);
        $excom = Employee::where('resort_id', $this->resortId)->where('rank', 1)->where('status', 'Active')->whereNotIn('Dept_id', $hrDepts)->orderBy('id')->firstOrFail();
        DB::table('employees')->where('resort_id', $this->resortId)->where('rank', 8)->update(['status' => 'Resigned']);

        $leave = $this->submitApi($excom);
        $this->assertSame([$this->hrHeadId($excom->id)], array_column($this->chainOf($leave), 0));
    }

    public function test_web_and_api_build_the_same_rows()
    {
        $this->stepsChain(['reporting_manager', 'department_hod', 'gm', 'hr_department']);
        $web = $this->chainOf($this->submitWeb($this->worker, 0));
        $api = $this->chainOf($this->submitApi($this->worker, 2));
        $this->assertGreaterThanOrEqual(2, count($web));
        $this->assertSame($web, $api);
    }

    public function test_the_web_portal_approves_in_chain_order()
    {
        $gm = Employee::where('resort_id', $this->resortId)->where('rank', 8)->where('status', 'Active')->firstOrFail();
        $leave = EmployeeLeave::create(['resort_id' => $this->resortId, 'emp_id' => $this->worker->id, 'leave_category_id' => $this->categoryId,
            'from_date' => $this->dates(4)[0], 'to_date' => $this->dates(4)[1], 'total_days' => 2, 'reason' => 'x', 'status' => 'Pending']);
        foreach ([$this->manager, $gm] as $approver) {
            EmployeeLeaveStatus::create(['leave_request_id' => $leave->id, 'approver_id' => $approver->id, 'approver_rank' => $approver->rank, 'status' => 'Pending']);
        }
        $act = fn (Employee $e) => $this->web($e)->postJson(route('leave.handleAction'), ['leave_id' => $leave->id, 'action' => 'Approved']);

        $act($gm)->assertStatus(403);
        $this->assertSame(['Pending', 'Pending'], array_column($this->chainOf($leave), 2), 'GM cannot approve before the reporting manager');

        $act($this->manager)->assertOk()->assertJson(['status' => 'success']);
        $this->assertSame('Pending', $leave->fresh()->status);
        $act($gm)->assertOk()->assertJson(['status' => 'success']);
        $this->assertSame('Approved', $leave->fresh()->status);
    }

    public function test_the_super_admin_saves_a_resort_chain()
    {
        $super = Admin::find(DB::table('admins')->insertGetId(['first_name' => 'S', 'last_name' => 'A', 'email' => uniqid('ac') . '@wisdom.test',
            'password' => Hash::make('x'), 'status' => 'active', 'type' => 'super', 'allow_login' => 1, 'two_factor_confirmed_at' => now(),
            'created_at' => now(), 'updated_at' => now()]));
        $this->app['auth']->forgetGuards();
        $save = fn (array $body) => $this->actingAs($super, 'admin')->withSession(['admin_reauth_at' => time()])->withHeader('Sec-Fetch-Site', 'same-origin')
            ->postJson(route('admin.resorts.update_approval_flow', $this->resortId), $body);
        $foreignEmployee = Employee::where('resort_id', '!=', $this->resortId)->value('id');
        $foreignPosition = DB::table('resort_positions')->where('resort_id', '!=', $this->resortId)->value('id');
        $ownPosition = DB::table('resort_positions')->where('resort_id', $this->resortId)->value('id');

        $save(['mode' => 'steps', 'steps' => [['approver_type' => 'janitor']]])->assertJson(['success' => false]);
        $save(['mode' => 'steps', 'steps' => []])->assertJson(['success' => false]);
        $save(['mode' => 'steps', 'steps' => array_fill(0, 7, ['approver_type' => 'gm'])])->assertJson(['success' => false]);
        $save(['mode' => 'steps', 'steps' => [['approver_type' => 'employee', 'approver_ref' => $foreignEmployee]]])->assertJson(['success' => false]);
        $save(['mode' => 'steps', 'steps' => [['approver_type' => 'position', 'approver_ref' => $foreignPosition]]])->assertJson(['success' => false]);
        $this->assertNull(ApprovalChainResolver::chainFor($this->resortId, 'leave'), 'nothing saved on a refused request');

        $save(['mode' => 'steps', 'steps' => [
            ['approver_type' => 'reporting_manager', 'approver_ref' => 999, 'sla_hours' => 24],
            ['approver_type' => 'position', 'approver_ref' => $ownPosition],
            ['approver_type' => 'employee', 'approver_ref' => $this->manager->id],
            ['approver_type' => 'hr_department'],
        ]])->assertJson(['success' => true]);
        $chain = ApprovalChainResolver::chainFor($this->resortId, 'leave');
        $this->assertSame('steps', $chain->mode);
        $this->assertSame([['reporting_manager', null, 24], ['position', $ownPosition, null], ['employee', $this->manager->id, null], ['hr_department', null, null]],
            $chain->steps->map(fn ($s) => [$s->approver_type, $s->approver_ref === null ? null : (int) $s->approver_ref, $s->sla_hours === null ? null : (int) $s->sla_hours])->all());

        // Back to legacy: the resort uses the rank chain again; its steps are kept for later.
        $save(['mode' => 'legacy'])->assertJson(['success' => true]);
        $this->assertNull(ApprovalChainResolver::approversFor($this->worker, 'leave'));
        $this->assertCount(4, ApprovalChainResolver::chainFor($this->resortId, 'leave')->steps);
        $this->assertSame(0, DB::table('approval_chains')->where('resort_id', '!=', $this->resortId)->where('updated_at', '>=', now()->subMinute())->count(), 'no other resort touched');
    }
}

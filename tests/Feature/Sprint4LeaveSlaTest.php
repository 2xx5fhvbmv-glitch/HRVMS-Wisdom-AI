<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\Employee;
use App\Models\EmployeeLeave;
use App\Models\EmployeeLeaveStatus;
use App\Models\PolicyValue;
use App\Models\ResortAdmin;
use App\Services\Approval\ApprovalChainResolver;
use App\Services\Leave\LeaveTravelGate;
use App\Services\Policy\PolicyResolver;
use Carbon\Carbon;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/**
 * Sprint 4: A1 leave approval SLA (leave:sla-escalate), A4 travel-risk alert to the first approver + dashboard
 * widget, A7 clinic stage nobody can sign in for (skipped when building, escalated + HR override when stuck).
 */
class Sprint4LeaveSlaTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private Employee $worker;     // rank 6
    private Employee $manager;    // the worker's reporting manager
    private Employee $clinic;     // rank 12, no active login
    private int $hrHeadId;
    private int $categoryId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware([VerifyCsrfToken::class, ThrottleRequests::class, \Illuminate\Session\Middleware\AuthenticateSession::class]);
        Mail::fake();
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);
        PolicyResolver::flush();

        $this->manager = Employee::where('resort_id', $this->resortId)->whereIn('rank', [4, 5])->where('status', 'Active')
            ->whereExists(fn ($q) => $q->from('employees as w')->whereColumn('w.Dept_id', 'employees.Dept_id')->where('w.rank', 6)->where('w.status', 'Active'))
            ->orderBy('id')->firstOrFail();
        $this->worker = Employee::where('resort_id', $this->resortId)->where('Dept_id', $this->manager->Dept_id)->where('rank', 6)
            ->where('status', 'Active')->orderBy('id')->firstOrFail();
        $this->worker->reporting_to = $this->manager->id;
        $this->worker->joining_date = now()->subYears(2)->subMonths(8)->toDateString();   // 8 months earned, no anniversary before the leave
        $this->worker->saveQuietly();

        $hrDepts = Common::hrDepartmentIds($this->resortId);
        $this->clinic = Employee::where('resort_id', $this->resortId)->where('status', 'Active')->where('rank', 6)
            ->whereNotIn('Dept_id', $hrDepts)->where('id', '!=', $this->worker->id)->orderByDesc('id')->firstOrFail();
        DB::table('employees')->where('resort_id', $this->resortId)->where('rank', 12)->update(['rank' => 6]);
        DB::table('employees')->where('id', $this->clinic->id)->update(['rank' => 12]);
        DB::table('resort_admins')->where('id', $this->clinic->Admin_Parent_id)->update(['status' => 'inactive']);
        $this->clinic = $this->clinic->fresh();

        $this->hrHeadId = (int) ApprovalChainResolver::hrHead($this->resortId)->id;
        $this->categoryId = (int) DB::table('leave_categories')->where('resort_id', $this->resortId)->where('leave_type', 'not like', '%Sick%')->value('id');
    }

    protected function tearDown(): void
    {
        PolicyResolver::flush();
        parent::tearDown();
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function login(Employee $e): ResortAdmin
    {
        DB::table('resort_admins')->where('id', $e->Admin_Parent_id)->update(['status' => 'active', 'must_change_password' => 0]);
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

    /** A Pending leave whose approval rows were all created $hoursAgo. */
    private function leave(array $approvers, int $hoursAgo): EmployeeLeave
    {
        $from = Carbon::now()->addMonths(2)->next(Carbon::SUNDAY);
        $leave = EmployeeLeave::create(['resort_id' => $this->resortId, 'emp_id' => $this->worker->id, 'leave_category_id' => $this->categoryId,
            'from_date' => $from->toDateString(), 'to_date' => $from->copy()->addDay()->toDateString(), 'total_days' => 2, 'reason' => 'x', 'status' => 'Pending']);
        foreach ($approvers as $a) {
            EmployeeLeaveStatus::create(['leave_request_id' => $leave->id, 'approver_id' => $a->id, 'approver_rank' => $a->rank, 'status' => 'Pending']);
        }
        DB::table('employees_leaves_status')->where('leave_request_id', $leave->id)
            ->update(['created_at' => now()->subHours($hoursAgo), 'updated_at' => now()->subHours($hoursAgo)]);
        return $leave;
    }

    private function sent(EmployeeLeave $leave, string $pageId, ?int $to = null): int
    {
        return DB::table('resort_notifications')->where('request_id', $leave->id)->where('page_id', $pageId)
            ->when($to, fn ($q) => $q->where('user_id', $to))->count();
    }

    private function policySla(int $hours): void
    {
        PolicyValue::create(['resort_id' => $this->resortId, 'policy_key' => 'leave.approval_sla_hours', 'scope_type' => 'tenant', 'scope_id' => null, 'value' => $hours]);
        PolicyResolver::flush();
    }

    private function escalate(): void
    {
        $this->artisan('leave:sla-escalate')->assertSuccessful();
    }

    // ── A1 ───────────────────────────────────────────────────────────────

    public function test_legacy_chain_without_the_policy_does_nothing()
    {
        $leave = $this->leave([$this->manager], 500);
        $this->escalate();
        $this->assertSame(0, $this->sent($leave, 'leave-sla-reminder') + $this->sent($leave, 'leave-sla-escalation'));
    }

    public function test_legacy_chain_reminds_once_then_escalates_once_to_hr()
    {
        $this->policySla(24);
        $fresh = $this->leave([$this->manager], 2);
        $leave = $this->leave([$this->manager], 25);

        $this->escalate();
        $this->assertSame(1, $this->sent($leave, 'leave-sla-reminder', $this->manager->id), 'approver reminded');
        $this->assertSame(0, $this->sent($fresh, 'leave-sla-reminder'), 'inside the SLA: nothing');
        $this->escalate();
        $this->assertSame(1, $this->sent($leave, 'leave-sla-reminder'), 'reminded once');
        $this->assertSame(0, $this->sent($leave, 'leave-sla-escalation'), 'HR not told before a second SLA window');

        $this->travel(25)->hours();
        $this->escalate();
        $this->escalate();
        $this->assertSame(1, $this->sent($leave, 'leave-sla-escalation', $this->hrHeadId), 'HR head told once');
        $this->assertSame('Pending', $leave->fresh()->status, 'never auto-approved');
        $this->assertSame('Pending', EmployeeLeaveStatus::where('leave_request_id', $leave->id)->value('status'));
    }

    public function test_a_pending_leave_that_has_already_ended_is_never_chased()
    {
        $this->policySla(24);
        $leave = $this->leave([$this->manager], 500);
        DB::table('employees_leaves')->where('id', $leave->id)->update([
            'from_date' => now()->subDays(5)->toDateString(), 'to_date' => now()->subDay()->toDateString()]);
        $clinicLeave = $this->leave([$this->clinic, $this->manager], 500);
        DB::table('employees_leaves')->where('id', $clinicLeave->id)->update([
            'from_date' => now()->subDays(5)->toDateString(), 'to_date' => now()->subDay()->toDateString()]);

        $this->escalate();
        $this->travel(100)->hours();
        $this->escalate();
        foreach ([$leave, $clinicLeave] as $l) {
            $this->assertSame(0, $this->sent($l, 'leave-sla-reminder') + $this->sent($l, 'leave-sla-escalation'), 'to_date in the past: no reminder/escalation');
        }
    }

    public function test_running_the_command_twice_sends_exactly_one_notification()
    {
        $this->policySla(24);
        $leave = $this->leave([$this->manager], 25);
        $this->escalate();
        $this->escalate();
        $total = DB::table('resort_notifications')->where('request_id', $leave->id)
            ->whereIn('page_id', ['leave-sla-reminder', 'leave-sla-escalation'])->count();
        $this->assertSame(1, $total, 'two back-to-back runs: one notification');
        $this->assertNotNull(DB::table('employees_leaves_status')->where('leave_request_id', $leave->id)->value('sla_reminded_at'));
    }

    public function test_waiting_time_starts_when_the_previous_step_was_decided()
    {
        $this->policySla(24);
        $gm = Employee::where('resort_id', $this->resortId)->where('rank', 8)->where('status', 'Active')->firstOrFail();
        $leave = $this->leave([$this->manager, $gm], 30);
        DB::table('employees_leaves_status')->where('leave_request_id', $leave->id)->where('approver_id', $this->manager->id)
            ->update(['status' => 'Approved', 'updated_at' => now()->subHours(2)]);

        $this->escalate();
        $this->assertSame(0, $this->sent($leave, 'leave-sla-reminder'), 'the GM step has waited 2 hours, not 30');
    }

    public function test_a_steps_chain_uses_the_step_sla_not_the_policy()
    {
        $this->policySla(1);
        ApprovalChainResolver::save($this->resortId, 'leave', 'steps', [['approver_type' => 'reporting_manager', 'sla_hours' => 48]]);
        $leave = $this->leave([$this->manager], 30);
        $this->escalate();
        $this->assertSame(0, $this->sent($leave, 'leave-sla-reminder'), '30h is inside the step\'s 48h');

        ApprovalChainResolver::save($this->resortId, 'leave', 'steps', [['approver_type' => 'reporting_manager', 'sla_hours' => 12]]);
        $this->escalate();
        $this->assertSame(1, $this->sent($leave, 'leave-sla-reminder', $this->manager->id));

        $other = $this->leave([$this->manager], 30);
        ApprovalChainResolver::save($this->resortId, 'leave', 'steps', [['approver_type' => 'reporting_manager']]);
        $this->escalate();
        $this->assertSame(0, $this->sent($other, 'leave-sla-reminder'), 'a step with no SLA is never chased');
    }

    // ── A7 ───────────────────────────────────────────────────────────────

    public function test_clinic_stage_is_skipped_when_no_clinic_staff_can_sign_in()
    {
        $this->assertFalse(Common::hasActiveLogin($this->clinic->id));
        $this->assertNull(Common::findClinicStaff($this->resortId));

        DB::table('resort_admins')->where('id', $this->clinic->Admin_Parent_id)->update(['status' => 'active']);
        $this->assertSame($this->clinic->id, (int) Common::findClinicStaff($this->resortId)->id);

        DB::table('employees')->where('id', $this->clinic->id)->update(['status' => 'Inactive']);
        $this->assertNull(Common::findClinicStaff($this->resortId), 'a departed clinic employee is no approver either');
    }

    public function test_a_soft_deleted_clinic_login_counts_as_cannot_sign_in()
    {
        DB::table('resort_admins')->where('id', $this->clinic->Admin_Parent_id)->update(['status' => 'active', 'deleted_at' => now()]);
        $this->assertFalse(Common::hasActiveLogin($this->clinic->id), 'a soft-deleted login cannot sign in');
        $this->assertNull(Common::findClinicStaff($this->resortId), 'so the clinic stage is skipped');

        $leave = $this->leave([$this->clinic, $this->manager], 1);
        $this->assertTrue(Common::canActOnLeaveNow($leave->id, $this->hrHeadId, $this->resortId), 'HR may act on the stuck step');
    }

    public function test_a_stuck_clinic_step_goes_to_hr_at_once_and_hr_can_act_on_it_on_the_web()
    {
        $leave = $this->leave([$this->clinic, $this->manager], 1);   // no SLA policy at all
        $this->escalate();
        $this->escalate();
        $this->assertSame(1, $this->sent($leave, 'leave-sla-escalation', $this->hrHeadId), 'HR told once, straight away');
        $this->assertSame(0, $this->sent($leave, 'leave-sla-reminder'), 'no reminder to someone who cannot sign in');

        $this->assertTrue(Common::canActOnLeaveNow($leave->id, $this->hrHeadId, $this->resortId));
        $this->assertFalse(Common::canActOnLeaveNow($leave->id, $this->manager->id, $this->resortId), 'the next approver still waits');

        $act = fn (Employee $e) => $this->web($e)->postJson(route('leave.handleAction'), ['leave_id' => $leave->id, 'action' => 'Approved']);
        $act($this->manager)->assertStatus(403);
        $act(Employee::find($this->hrHeadId))->assertOk()->assertJson(['status' => 'success']);

        $clinicRow = EmployeeLeaveStatus::where('leave_request_id', $leave->id)->orderBy('id')->first();
        $this->assertSame('Approved', $clinicRow->status);
        $this->assertSame($this->clinic->id, (int) $clinicRow->approver_id, 'the clinic row keeps its approver');
        $this->assertStringContainsString('Acted by HR', (string) $clinicRow->comments);
        $this->assertSame('Pending', $leave->fresh()->status, 'the manager still decides');
        $act($this->manager)->assertOk()->assertJson(['status' => 'success']);
        $this->assertSame('Approved', $leave->fresh()->status);
    }

    public function test_hr_can_pass_a_stuck_clinic_step_from_the_app_without_rejecting_the_leave()
    {
        $leave = $this->leave([$this->clinic, $this->manager], 1);
        $hr = Employee::find($this->hrHeadId);
        $this->mobile($hr)->postJson('/api/resort/handle-leave-action', ['leave_id' => $leave->id, 'action' => 'Rejected', 'reason' => 'No clinic review'])
            ->assertJson(['status' => true]);

        $rows = EmployeeLeaveStatus::where('leave_request_id', $leave->id)->orderBy('id')->get();
        $this->assertSame(['Rejected', 'Pending'], $rows->pluck('status')->all(), 'only the clinic row changed');
        $this->assertSame('Pending', $leave->fresh()->status, 'a clinic step never rejects the leave');

        // With an active clinic login HR has no override.
        DB::table('resort_admins')->where('id', $this->clinic->Admin_Parent_id)->update(['status' => 'active']);
        $other = $this->leave([$this->clinic, $this->manager], 1);
        $this->assertFalse(Common::canActOnLeaveNow($other->id, $this->hrHeadId, $this->resortId));
        $this->mobile($hr)->postJson('/api/resort/handle-leave-action', ['leave_id' => $other->id, 'action' => 'Approved'])
            ->assertJson(['status' => false]);
    }

    // ── A4 ───────────────────────────────────────────────────────────────

    public function test_travel_warning_also_reaches_the_first_non_clinic_approver()
    {
        $leave = $this->leave([$this->clinic, $this->manager], 0);
        $warnings = [['doc' => 'Visa', 'expiry_date' => now()->addMonths(2)->toDateString(), 'days_after_return' => 1, 'status' => 'inside_buffer']];
        LeaveTravelGate::notifyHr([$leave->id => $warnings]);

        $this->assertSame(1, $this->sent($leave, 'leave-travel-warning', $this->manager->id), 'reporting manager told');
        $this->assertSame(0, $this->sent($leave, 'leave-travel-warning', $this->clinic->id), 'the clinic stage is not');
        $this->assertSame(1, $this->sent($leave, 'leave-travel-warning', $this->hrHeadId), 'HR still told');
    }

    public function test_the_leave_dashboard_lists_travel_risks_by_department()
    {
        $leave = $this->leave([$this->manager], 0);
        DB::table('employees_leaves')->where('id', $leave->id)->update(['travel_warnings' => json_encode([
            ['doc' => 'Work Permit', 'expiry_date' => now()->addMonths(2)->toDateString(), 'days_after_return' => -1, 'status' => 'expires_during_leave'],
        ])]);

        $this->web(Employee::find($this->hrHeadId))->get(route('leave.dashboard'))
            ->assertOk()->assertSee('Expat Travel Risks')->assertSee('Work Permit expires during the leave');

        $otherHod = Employee::where('resort_id', $this->resortId)->where('rank', 2)->where('status', 'Active')
            ->whereNotIn('Dept_id', array_merge(Common::hrDepartmentIds($this->resortId), [(int) $this->worker->Dept_id]))->orderBy('id')->first();
        if ($otherHod) {
            $this->web($otherHod)->get(route('leave.hoddashboard'))->assertOk()->assertDontSee('Expat Travel Risks');
        }
    }
}

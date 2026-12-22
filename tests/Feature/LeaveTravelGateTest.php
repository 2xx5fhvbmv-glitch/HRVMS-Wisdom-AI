<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\Employee;
use App\Models\EmployeeLeave;
use App\Models\LeaveCategory;
use App\Models\PolicyValue;
use App\Models\ResortAdmin;
use App\Models\Task;
use App\Services\Leave\LeaveTravelGate;
use App\Services\Policy\PolicyResolver;
use Carbon\Carbon;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Once;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** W2 expat travel gate: LeaveTravelGate::check, the submit hooks (web + API), approver views and the renewal task. */
class LeaveTravelGateTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private Employee $worker;     // rank 6, made expat
    private Employee $manager;    // the worker's only approver (rank chain)
    private LeaveCategory $category;
    private Carbon $from;
    private Carbon $to;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware([VerifyCsrfToken::class, ThrottleRequests::class, \Illuminate\Session\Middleware\AuthenticateSession::class]);
        Mail::fake();
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null,
            // Annual Leave accrues from the joining anniversary: 11 months into the cycle, whatever today is.
            'joining_date' => now()->subYears(2)->subMonths(11)->subDays(5)->toDateString()]);
        PolicyResolver::flush();
        Once::flush();

        $this->manager = Employee::where('resort_id', $this->resortId)->whereIn('rank', [4, 5])->where('status', 'Active')
            ->whereExists(fn ($q) => $q->from('employees as w')->whereColumn('w.Dept_id', 'employees.Dept_id')->where('w.rank', 6)->where('w.status', 'Active'))
            ->orderBy('id')->firstOrFail();
        $worker = Employee::where('resort_id', $this->resortId)->where('Dept_id', $this->manager->Dept_id)->where('rank', 6)
            ->where('status', 'Active')->orderBy('id')->firstOrFail();
        DB::table('employees')->where('id', $worker->id)->update([
            'reporting_to' => $this->manager->id, 'nationality' => 'Indian', 'residency_type' => 'expat',
            'visa_expiry_date' => now()->addYears(2)->toDateString(), 'work_permit_expiry_date' => now()->addYears(2)->toDateString(),
        ]);
        $this->worker = $worker->fresh();
        $this->passportExpires(now()->addYears(3)); // CR 2: a missing passport is flagged now, so give the worker one

        $grade = Common::resolveEmpGrade($this->resortId, $this->worker->rank, $this->worker->benefit_grid_level);
        $catId = (int) DB::table('resort_benifit_grid as g')->join('resort_benefit_grid_child as c', 'c.benefit_grid_id', '=', 'g.id')
            ->join('leave_categories as lc', 'lc.id', '=', 'c.leave_cat_id')
            ->where('g.resort_id', $this->resortId)->where('g.emp_grade', $grade)->where('c.rank', $this->worker->rank)
            ->where('c.allocated_days', '>=', 5)->where('lc.leave_type', 'not like', '%Sick%')->where('lc.leave_type', '!=', 'Day Off')
            ->orderByRaw("lc.leave_type = 'Annual Leave' DESC")->value('lc.id');
        $this->assertGreaterThan(0, $catId, 'the worker has a leave category with days');
        DB::table('leave_categories')->where('resort_id', $this->resortId)->update(['number_of_times' => null, 'requires_travel_check' => false]);
        DB::table('leave_categories')->where('id', $catId)->update(['requires_travel_check' => true]);
        $this->category = LeaveCategory::find($catId);

        // Sunday -> Monday (Friday is never a working day), three months out.
        $this->from = Carbon::now()->addMonths(3)->next(Carbon::SUNDAY)->startOfDay();
        $this->to = $this->from->copy()->addDay();
    }

    protected function tearDown(): void
    {
        PolicyResolver::flush();
        Once::flush();
        parent::tearDown();
    }

    private function passportExpires(Carbon $date): void
    {
        DB::table('visa_employee_expiry_data')->insert([
            'resort_id' => $this->resortId, 'employee_id' => $this->worker->id, 'DocumentName' => 'Passport_Copy',
            'Ai_extracted_data' => json_encode(['extracted_fields' => ['Date of Expiry' => $date->toDateString()]]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function permitExpires(Carbon $date): void
    {
        DB::table('employees')->where('id', $this->worker->id)->update(['work_permit_expiry_date' => $date->toDateString()]);
        $this->worker = $this->worker->fresh();
    }

    private function check(?LeaveCategory $category = null): array
    {
        return LeaveTravelGate::check($this->worker->fresh(), $this->from, $this->to, $category ?? $this->category);
    }

    private function login(Employee $e): ResortAdmin
    {
        DB::table('resort_admins')->where('id', $e->Admin_Parent_id)->update(['status' => 'active', 'must_change_password' => 0]);
        Common::grantDefaultPageAccess($this->resortId, (int) $e->Position_id);
        return ResortAdmin::findOrFail($e->Admin_Parent_id);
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

    private function web(Employee $e): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        return $this->withServerVariables(['HTTPS' => 'on'])->actingAs($this->login($e), 'resort-admin');
    }

    private function submitApi(): array
    {
        $r = $this->mobile($this->worker)->postJson('/api/resort/leave-add', [
            'leave_category_id' => [$this->category->id],
            'from_date' => [$this->from->toDateString()], 'to_date' => [$this->to->toDateString()],
            'reason' => 'Home visit',
        ])->assertJson(['success' => true]);
        $leave = EmployeeLeave::where('emp_id', $this->worker->id)->whereDate('from_date', $this->from->toDateString())->latest('id')->firstOrFail();
        return [$r->json(), $leave];
    }

    public function test_nothing_for_a_local_a_resort_without_visa_or_a_non_travel_category()
    {
        $this->passportExpires($this->to->copy()->subDays(10));
        $this->assertCount(1, $this->check(), 'baseline: the expat is flagged');

        $other = LeaveCategory::where('resort_id', $this->resortId)->where('id', '!=', $this->category->id)->firstOrFail();
        $this->assertSame([], $this->check($other), 'category without requires_travel_check');

        DB::table('employees')->where('id', $this->worker->id)->update(['residency_type' => 'local', 'nationality' => 'Maldivian']);
        $this->assertSame([], $this->check(), 'local employee');
        DB::table('employees')->where('id', $this->worker->id)->update(['residency_type' => 'expat', 'nationality' => 'Indian']);

        $visa = DB::table('modules')->where('module_name', 'Visa')->value('id');
        DB::table('resort_pagewise_permissions')->where('resort_id', $this->resortId)->where('Module_id', $visa)->delete();
        Once::flush();
        $this->assertFalse(Common::moduleEnabled($this->resortId, 'visa'));
        $this->assertSame([], $this->check(), 'Visa module off');
    }

    public function test_flags_a_passport_expiring_during_leave_and_a_permit_inside_the_buffer()
    {
        $this->passportExpires($this->to->copy()->subDay());            // the day before return
        $this->permitExpires($this->to->copy()->addDays(10));           // inside the 30-day default buffer
        $this->assertSame(30, (int) PolicyResolver::get('leave.travel_buffer_days', $this->worker));

        $warnings = collect($this->check())->keyBy('doc');
        $this->assertSame(['Passport', 'Work Permit'], $warnings->keys()->sort()->values()->all(), 'visa is valid for two years: not flagged');
        $this->assertSame('expires_during_leave', $warnings['Passport']['status']);
        $this->assertSame(-1, $warnings['Passport']['days_after_return']);
        $this->assertSame('inside_buffer', $warnings['Work Permit']['status']);
        $this->assertSame(10, $warnings['Work Permit']['days_after_return']);
        $this->assertSame($this->to->copy()->addDays(10)->toDateString(), $warnings['Work Permit']['expiry_date']);

        $this->passportExpires(now()->subDays(3));
        $this->assertSame('already_expired', collect($this->check())->firstWhere('doc', 'Passport')['status']);
    }

    public function test_the_buffer_follows_the_policy_override()
    {
        $this->permitExpires($this->to->copy()->addDays(10));
        $this->assertCount(1, $this->check());

        PolicyValue::create(['resort_id' => $this->resortId, 'policy_key' => 'leave.travel_buffer_days', 'scope_type' => 'tenant', 'scope_id' => null, 'value' => 5]);
        PolicyResolver::flush();
        $this->assertSame([], $this->check(), '10 days after return is outside a 5-day buffer');
    }

    public function test_warnings_are_stored_returned_shown_to_approvers_and_hr_is_told()
    {
        $this->passportExpires($this->to->copy()->addDays(3));
        $this->mobile($this->worker)->postJson('/api/leave/travel-check', [
            'leave_category_id' => $this->category->id, 'from_date' => $this->from->toDateString(), 'to_date' => $this->to->toDateString(),
        ])->assertOk()->assertJsonPath('travel_warnings.0.doc', 'Passport');

        [$json, $leave] = $this->submitApi();
        $this->assertSame('Passport', $json['travel_warnings'][0]['doc'] ?? null, 'API response carries travel_warnings');
        $this->assertSame('inside_buffer', LeaveTravelGate::stored($leave)[0]['status'], 'stored on the leave');

        $hrHeads = Employee::where('resort_id', $this->resortId)->whereIn('Dept_id', Common::hrDepartmentIds($this->resortId))
            ->whereIn('rank', [1, 2])->where('status', 'Active')->pluck('id');
        $this->assertNotEmpty($hrHeads);
        $this->assertSame($hrHeads->count(), DB::table('resort_notifications')->where('request_id', $leave->id)
            ->whereIn('user_id', $hrHeads)->where('page_id', 'leave-travel-warning')->count(), 'each HR head told once');

        // The approver's web detail page. (The mobile approver views use JSON_ARRAYAGG, which local MariaDB 10.4 lacks.)
        $this->web($this->manager)->get(route('leave.details', base64_encode($leave->id)))
            ->assertOk()->assertSee('Travel documents')->assertSee('inside the buffer');
    }

    public function test_web_submit_returns_and_stores_the_warnings()
    {
        $this->permitExpires($this->to->copy()->addDays(1));
        $r = $this->web($this->worker)->postJson(route('leave-applications.store'), [
            'leave_category_id' => [$this->category->id],
            'from_date' => [$this->from->format('d/m/Y')], 'to_date' => [$this->to->format('d/m/Y')], 'reason' => 'Home visit',
            'task_delegation' => Employee::where('resort_id', $this->resortId)->where('Dept_id', $this->worker->Dept_id)->where('status', 'Active')
                ->where('id', '!=', $this->worker->id)->orderBy('id')->value('id'),
        ])->assertJson(['status' => 'success']);
        $this->assertSame('Work Permit', $r->json('travel_warnings.0.doc'));
        $leave = EmployeeLeave::where('emp_id', $this->worker->id)->latest('id')->firstOrFail();
        $this->assertSame('Work Permit', LeaveTravelGate::stored($leave)[0]['doc']);
    }

    public function test_no_warning_means_nothing_stored()
    {
        [$json, $leave] = $this->submitApi();
        $this->assertSame([], $json['travel_warnings']);
        $this->assertNull(DB::table('employees_leaves')->where('id', $leave->id)->value('travel_warnings'));
    }

    public function test_final_approval_creates_one_high_priority_renewal_task_for_hr()
    {
        $this->passportExpires($this->to->copy()->addDays(3));
        [, $leave] = $this->submitApi();
        $this->assertSame(0, Task::where('source_type', 'leave')->where('source_id', $leave->id)->count(), 'no task while pending');

        $this->mobile($this->manager)->postJson('/api/resort/handle-leave-action', ['leave_id' => $leave->id, 'action' => 'Approved'])
            ->assertJson(['status' => true]);
        $this->assertSame('Approved', $leave->fresh()->status);

        $tasks = Task::where('resort_id', $this->resortId)->where('source_type', 'leave')->where('source_id', $leave->id)->get();
        $this->assertCount(1, $tasks);
        $this->assertSame('high', $tasks[0]->priority);
        $this->assertSame((int) Common::FindResortHR($this->resortId)->id, (int) $tasks[0]->assigned_to);
        $this->assertStringContainsString('Renew Passport for', $tasks[0]->title);

        LeaveTravelGate::onApproved($leave->fresh());
        $this->assertSame(1, Task::where('source_type', 'leave')->where('source_id', $leave->id)->count(), 'repeat trigger dedupes');
    }

    public function test_passport_has_its_own_configurable_buffer()
    {
        $this->passportExpires($this->to->copy()->addDays(100));        // fine for a 30-day permit buffer, not for 180 days
        $this->permitExpires($this->to->copy()->addDays(100));
        $this->assertSame(180, (int) PolicyResolver::get('leave.passport_buffer_days', $this->worker));
        $warnings = $this->check();
        $this->assertSame(['Passport'], array_column($warnings, 'doc'));
        $this->assertSame('inside_buffer', $warnings[0]['status']);

        PolicyValue::create(['resort_id' => $this->resortId, 'policy_key' => 'leave.passport_buffer_days', 'scope_type' => 'tenant', 'scope_id' => null, 'value' => 90]);
        PolicyResolver::flush();
        $this->assertSame([], $this->check(), '100 days after return is outside a 90-day passport buffer');
    }

    public function test_a_document_with_no_expiry_on_record_is_flagged()
    {
        DB::table('visa_employee_expiry_data')->where('employee_id', $this->worker->id)->where('DocumentName', 'Passport_Copy')->delete();
        Once::flush();
        $warnings = $this->check();
        $this->assertSame([['doc' => 'Passport', 'expiry_date' => null, 'days_after_return' => null, 'status' => 'missing',
            'message' => 'Passport has no expiry date on record']], $warnings);
        $this->assertSame('Passport has no expiry date on record', LeaveTravelGate::describe($warnings));
    }

    public function test_web_apply_form_warns_before_submitting()
    {
        $this->passportExpires($this->to->copy()->addDays(3));
        $leavesBefore = EmployeeLeave::where('emp_id', $this->worker->id)->count();
        $r = $this->web($this->worker)->postJson(route('leave.travel-check'), [
            'leave_category_id' => $this->category->id, 'from_date' => $this->from->format('d/m/Y'), 'to_date' => $this->to->format('d/m/Y'),
        ])->assertOk();
        $this->assertSame('Passport', $r->json('travel_warnings.0.doc'));
        $this->assertStringContainsString('Passport expires soon after return', $r->json('text'));
        $this->assertSame($leavesBefore, EmployeeLeave::where('emp_id', $this->worker->id)->count(), 'a check never creates a leave');

        // Applying for someone outside your scope returns nothing about them.
        $other = Employee::where('resort_id', $this->resortId)->where('Dept_id', '!=', $this->worker->Dept_id)->where('status', 'Active')->orderBy('id')->firstOrFail();
        $this->web($this->worker)->postJson(route('leave.travel-check'), [
            'leave_category_id' => $this->category->id, 'from_date' => $this->from->format('d/m/Y'), 'to_date' => $this->to->format('d/m/Y'),
            'apply_for_employee_id' => $other->id,
        ])->assertOk()->assertJsonPath('travel_warnings', []);
    }
}

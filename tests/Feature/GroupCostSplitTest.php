<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Once;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Client CR Part 2 — Group of Companies, cost split: Super Admin groups + Payroll › Cost Sharing + the charged-cost report. */
class GroupCostSplitTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware([VerifyCsrfToken::class, ThrottleRequests::class]);
        Mail::fake();
        Once::flush();
    }

    protected function tearDown(): void
    {
        Once::flush();
        parent::tearDown();
    }

    public function test_group_cost_split_end_to_end()
    {
        [$sister, $outsider] = DB::table('resorts')->where('id', '!=', $this->resortId)->whereNull('deleted_at')->orderBy('id')->limit(2)->pluck('id')->all();
        $this->assertNotNull($outsider, 'needs two other organizations in the database');

        // Super admin: create + rename a group, put the demo org and its sister org in it.
        DB::table('admins')->insert(['first_name' => 'T', 'last_name' => 'T', 'email' => 'gcs-test@wisdom.test', 'password' => Hash::make('x'),
            'status' => 'active', 'type' => 'super', 'allow_login' => 1, 'two_factor_confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs(Admin::where('email', 'gcs-test@wisdom.test')->first(), 'admin');
        $this->post(route('admin.company_groups.save'), ['name' => 'Test Group Co'])->assertRedirect();
        $gid = (int) DB::table('company_groups')->where('name', 'Test Group Co')->value('id');
        $this->post(route('admin.company_groups.save', $gid), ['name' => 'Test Group Holdings'])->assertRedirect();
        $this->post(route('admin.company_groups.save'), ['name' => 'Test Group Holdings'])->assertSessionHasErrors('name');
        foreach ([$this->resortId, $sister] as $rid) {
            $this->post(route('admin.company_groups.assign'), ['resort_id' => $rid, 'company_group_id' => $gid])->assertRedirect();
        }
        DB::table('resorts')->where('id', $outsider)->update(['company_group_id' => null]);
        $this->get(route('admin.company_groups.index'))->assertOk()->assertSee('Test Group Holdings');

        // HR adds a split to the sister org.
        $emp = $this->emp('employee');
        $this->as('hr')->get(route('payroll.cost-split.index'))->assertOk()->assertSee('Test Group Holdings')->assertDontSee('not part of a group');
        $this->post(route('payroll.cost-split.save'), ['employee_id' => $emp->id, 'target_resort_id' => $sister, 'percent' => 30])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals(30, DB::table('employee_cost_splits')->where(['employee_id' => $emp->id, 'target_resort_id' => $sister, 'resort_id' => $this->resortId])->value('percent'));

        // Outside the group, and over 100% in total, are refused.
        $this->post(route('payroll.cost-split.save'), ['employee_id' => $emp->id, 'target_resort_id' => $outsider, 'percent' => 10])->assertSessionHasErrors('target_resort_id');
        $this->post(route('payroll.cost-split.save'), ['employee_id' => $emp->id, 'target_resort_id' => $this->resortId, 'percent' => 10])->assertSessionHasErrors('target_resort_id');
        $third = DB::table('resorts')->whereNotIn('id', [$this->resortId, $sister, $outsider])->whereNull('deleted_at')->value('id');
        if ($third) {
            DB::table('resorts')->where('id', $third)->update(['company_group_id' => $gid]);
            $this->post(route('payroll.cost-split.save'), ['employee_id' => $emp->id, 'target_resort_id' => $third, 'percent' => 80])->assertSessionHasErrors('percent');
            $this->assertFalse(DB::table('employee_cost_splits')->where(['employee_id' => $emp->id, 'target_resort_id' => $third])->exists());
            DB::table('resorts')->where('id', $third)->update(['company_group_id' => null]);
        }
        $this->post(route('payroll.cost-split.save'), ['employee_id' => $emp->id, 'target_resort_id' => $sister, 'percent' => 100.5])->assertSessionHasErrors('percent');

        // Report: 30% of the employee's stored total earnings for the month's run.
        $pid = DB::table('payroll')->insertGetId(['resort_id' => $this->resortId, 'payroll_category' => 'Permanent', 'start_date' => '2026-10-21', 'end_date' => '2026-11-20',
            'total_payroll' => 1000, 'total_employees' => 1, 'draft_date' => '2026-11-21', 'payment_date' => '2026-11-25', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('payroll_reviews')->insert(['payroll_id' => $pid, 'employee_id' => $emp->id, 'Emp_id' => $emp->Emp_id, 'total_earnings' => 1000, 'net_salary' => 900, 'created_at' => now(), 'updated_at' => now()]);
        $sisterName = DB::table('resorts')->where('id', $sister)->value('resort_name');
        $this->get(route('payroll.cost-split.index', ['month' => '2026-11']))->assertOk()->assertSeeInOrder([$sisterName, '1', '300.00']);
        $this->get(route('payroll.cost-split.index', ['month' => '2026-10']))->assertOk()->assertSee('No payroll for this month');

        // Non-HR: Finance may view but not change; an employee is refused outright.
        $split = DB::table('employee_cost_splits')->where('employee_id', $emp->id)->value('id');
        $this->as('finance')->get(route('payroll.cost-split.index'))->assertOk()->assertDontSee('Add split');
        $this->post(route('payroll.cost-split.save'), ['employee_id' => $emp->id, 'target_resort_id' => $sister, 'percent' => 10])->assertForbidden();
        $this->delete(route('payroll.cost-split.destroy', $split))->assertForbidden();
        $this->as('employee')->post(route('payroll.cost-split.save'), ['employee_id' => $emp->id, 'target_resort_id' => $sister, 'percent' => 10])->assertForbidden();
        $this->assertEquals(30, DB::table('employee_cost_splits')->where('id', $split)->value('percent'));

        // HR removes it; taking the sister org out of the group drops cross-group splits.
        $this->as('hr')->delete(route('payroll.cost-split.destroy', $split))->assertRedirect();
        $this->assertFalse(DB::table('employee_cost_splits')->where('id', $split)->exists());
        $this->post(route('payroll.cost-split.save'), ['employee_id' => $emp->id, 'target_resort_id' => $sister, 'percent' => 20])->assertSessionHasNoErrors();
        $this->actingAs(Admin::where('email', 'gcs-test@wisdom.test')->first(), 'admin')
            ->post(route('admin.company_groups.assign'), ['resort_id' => $sister, 'company_group_id' => ''])->assertRedirect();
        $this->assertFalse(DB::table('employee_cost_splits')->where('employee_id', $emp->id)->exists());
    }

    public function test_organization_without_a_group_sees_the_message()
    {
        DB::table('resorts')->where('id', $this->resortId)->update(['company_group_id' => null]);
        $this->as('hr')->get(route('payroll.cost-split.index'))->assertOk()->assertSee('Your organization is not part of a group');
        $this->post(route('payroll.cost-split.save'), ['employee_id' => $this->emp('employee')->id, 'target_resort_id' => 1, 'percent' => 10])->assertForbidden();
    }
}

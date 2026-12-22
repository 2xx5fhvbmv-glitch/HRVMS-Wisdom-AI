<?php

namespace Tests\Feature;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Once;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** NPC pay scales (client CR item 8): HR types scales in with Dhivehi + English labels; compare is display only. */
class NpcPayScaleTest extends TestCase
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

    public function test_hr_builds_a_scale_assigns_an_employee_and_sees_labels_and_mismatch()
    {
        $this->as('hr')->post(route('payroll.pay-scales.save-scale'), ['name' => 'Civil Service Scale', 'name_dv' => 'ސިވިލް ސަރވިސް', 'source_document' => 'NPC circular 2026/1'])->assertRedirect();
        $scaleId = (int) DB::table('pay_scales')->where('resort_id', $this->resortId)->where('name', 'Civil Service Scale')->value('id');
        $this->assertGreaterThan(0, $scaleId);

        $this->post(route('payroll.pay-scales.save-step'), ['pay_scale_id' => $scaleId, 'grade' => 'GS3', 'step' => 1, 'grade_dv' => 'ޖީއެސް ތިނެއް', 'amount_mvr' => 10000])->assertRedirect();
        $this->post(route('payroll.pay-scales.save-allowance'), ['pay_scale_id' => $scaleId, 'name' => 'Living allowance', 'name_dv' => 'ދިރިއުޅުމުގެ', 'kind' => 'percent', 'value' => 20])->assertRedirect();
        $stepId = (int) DB::table('pay_scale_steps')->where('pay_scale_id', $scaleId)->value('id');

        $emp = $this->emp('employee');
        $salaryBefore = $emp->basic_salary;
        $this->post(route('payroll.pay-scales.assign'), ['employee_id' => $emp->id, 'pay_scale_step_id' => $stepId])->assertRedirect();
        $this->assertSame($stepId, (int) DB::table('employees')->where('id', $emp->id)->value('pay_scale_step_id'));
        $this->assertEquals($salaryBefore, DB::table('employees')->where('id', $emp->id)->value('basic_salary'), 'display only: salary untouched');

        // basic 100 USD × the organization's DollertoMVR (15.42 default) ≠ 10000 MVR
        DB::table('employees')->where('id', $emp->id)->update(['basic_salary' => 100]);
        $rate = (float) \App\Models\ResortSiteSettings::where('resort_id', $this->resortId)->value('DollertoMVR') ?: 15.42;
        $this->get(route('payroll.pay-scales.index'))->assertOk()
            ->assertSee('ސިވިލް ސަރވިސް')->assertSee('ޖީއެސް ތިނެއް')->assertSee('Living allowance')->assertSee('ދިރިއުޅުމުގެ')
            ->assertSee('Dhivehi')->assertSee('English')->assertSee('10,000.00')->assertSee(number_format(100 * $rate, 2))->assertSee('Mismatch');

        $this->get(route('payroll.configration'))->assertOk()->assertSee('NPC Pay Scales');
    }

    public function test_another_organizations_scale_is_refused_and_non_hr_cannot_write()
    {
        $other = DB::table('pay_scales')->insertGetId(['resort_id' => $this->resortId + 100000, 'name' => 'Other', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $otherStep = DB::table('pay_scale_steps')->insertGetId(['resort_id' => $this->resortId + 100000, 'pay_scale_id' => $other, 'grade' => 'X', 'step' => 1, 'amount_mvr' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $this->as('hr')->post(route('payroll.pay-scales.save-step'), ['pay_scale_id' => $other, 'grade' => 'A', 'step' => 1, 'amount_mvr' => 5])->assertNotFound();
        $this->post(route('payroll.pay-scales.save-scale'), ['id' => $other, 'name' => 'Hijack'])->assertNotFound();
        $this->post(route('payroll.pay-scales.assign'), ['employee_id' => $this->emp('employee')->id, 'pay_scale_step_id' => $otherStep])->assertNotFound();
        $this->delete(route('payroll.pay-scales.delete-step', $otherStep))->assertNotFound();
        $this->assertSame('Other', DB::table('pay_scales')->where('id', $other)->value('name'));

        $this->as('employee')->post(route('payroll.pay-scales.save-scale'), ['name' => 'Nope'])->assertForbidden();
        $this->get(route('payroll.pay-scales.index'))->assertForbidden();
        $this->assertFalse(DB::table('pay_scales')->where('name', 'Nope')->exists());
    }
}

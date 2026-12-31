<?php

namespace Tests\Feature;

use App\Http\Controllers\Resorts\People\Transfer\TransferController;
use App\Models\Employee;
use App\Models\EmployeeTransfer;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** consolidated-issues.md, Module 6 (People: onboarding, transfers and exit) — Critical / High fixes. */
class PeopleOnboardingTransferExitAuditTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private int $staffId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        DB::table('employees')->update(['device_token' => null]);   // push is raw curl
        $this->staffId = $this->emp('employee')->id;
    }

    private function resignation(array $extra = []): int
    {
        return DB::table('employee_resignation')->insertGetId(array_merge([
            'resort_id' => $this->resortId, 'employee_id' => $this->staffId, 'reason' => 'Relocation',
            'resignation_date' => now()->toDateString(), 'last_working_day' => now()->addDays(20)->toDateString(),
            'hod_id' => $this->emp('hod.housekeeping')->id, 'hr_id' => $this->emp('hr')->id,
            'status' => 'Pending', 'hod_status' => 'Pending', 'hr_status' => 'Pending', 'created_at' => now(), 'updated_at' => now(),
        ], $extra));
    }

    public function test_c1_settlement_still_finds_the_resignation_after_clearance_is_completed()
    {
        $id = $this->resignation(['status' => 'Completed', 'hod_status' => 'Approved', 'hr_status' => 'Approved']);
        $this->assertSame($id, (int) Employee::find($this->staffId)->resignation?->id);
    }

    public function test_c2_return_from_a_temporary_transfer_never_touches_salary_and_skips_a_changed_record()
    {
        $this->as('hr');
        $emp = Employee::find($this->staffId);
        $transfer = EmployeeTransfer::create([
            'resort_id' => $this->resortId, 'employee_id' => $emp->id,
            'current_department_id' => 999001, 'current_position_id' => 999002,
            'target_department_id' => $emp->Dept_id, 'target_position_id' => $emp->Position_id,
            'reason_for_transfer' => 'Cover', 'effective_date' => now()->subDays(10)->toDateString(),
            'transfer_status' => 'Temporary', 'status' => 'Approved', 'reporting_manager' => $emp->reporting_to,
            'temporary_from' => now()->subDays(10)->toDateString(), 'temporary_to' => now()->subDay()->toDateString(),
        ]);
        $transfer->pre_transfer_snapshot = ['Dept_id' => 999001, 'Position_id' => 999002, 'basic_salary' => 1];
        $transfer->effective_day_notified_at = now()->subDays(10);
        $transfer->save();
        // The person was promoted during the window: nothing is restored, HR decides.
        DB::table('employees')->where('id', $emp->id)->update(['Position_id' => 999003, 'basic_salary' => 999]);

        TransferController::revertTemporaryTransfer($transfer->fresh());

        $after = Employee::find($emp->id);
        $this->assertSame(999003, (int) $after->Position_id);
        $this->assertEquals(999, (float) $after->basic_salary);
        $this->assertNotNull($transfer->fresh()->reverted_at);
    }

    public function test_h1_mark_as_complete_refuses_a_resignation_that_is_not_approved()
    {
        $id = $this->resignation();
        DB::table('employees')->where('id', $this->staffId)->update(['status' => 'Offboarding']);
        $this->as('hr')->withoutMiddleware(VerifyCsrfToken::class)
            ->post(route('people.exit-clearance.markAsComplete', base64_encode($id)));
        $this->assertSame('Pending', DB::table('employee_resignation')->where('id', $id)->value('status'));
        $this->assertSame('Offboarding', DB::table('employees')->where('id', $this->staffId)->value('status'));
    }

    public function test_h3_nobody_decides_their_own_resignation_and_one_person_never_does_both_steps()
    {
        $hod = $this->emp('hod.housekeeping');
        $own = $this->resignation(['employee_id' => $hod->id, 'hod_id' => $hod->id]);
        $this->as('hod.housekeeping')->withoutMiddleware(VerifyCsrfToken::class)
            ->postJson(route('people.employee-resignation.status-update'), ['resignation_id' => base64_encode($own), 'status' => 'Approved'])
            ->assertForbidden();

        $id = $this->resignation();
        $this->as('gm')->withoutMiddleware(VerifyCsrfToken::class)
            ->postJson(route('people.employee-resignation.status-update'), ['resignation_id' => base64_encode($id), 'status' => 'Approved'])
            ->assertJson(['success' => true]);
        $this->as('gm')->withoutMiddleware(VerifyCsrfToken::class)
            ->postJson(route('people.employee-resignation.status-update'), ['resignation_id' => base64_encode($id), 'status' => 'Approved'])
            ->assertForbidden();
        $this->assertSame('Pending', DB::table('employee_resignation')->where('id', $id)->value('hr_status'));
    }

    public function test_m1_an_unknown_resignation_status_is_refused()
    {
        $id = $this->resignation();
        $this->as('hod.housekeeping')->withoutMiddleware(VerifyCsrfToken::class)
            ->postJson(route('people.employee-resignation.status-update'), ['resignation_id' => base64_encode($id), 'status' => 'banana'])
            ->assertStatus(422);
        $this->assertSame('Pending', DB::table('employee_resignation')->where('id', $id)->value('status'));
    }

    public function test_h4_h5_only_hr_starts_a_transfer_and_never_in_the_past()
    {
        $this->as('hod.housekeeping')->withoutMiddleware(VerifyCsrfToken::class)
            ->postJson(route('people.transfer.store'), ['employee_name' => $this->staffId])
            ->assertForbidden();
        $this->as('hr')->withoutMiddleware(VerifyCsrfToken::class)
            ->postJson(route('people.transfer.store'), ['employee_name' => $this->staffId, 'effective_date' => '01/01/2020'])
            ->assertStatus(422)->assertJsonValidationErrors(['effective_date']);
    }

    public function test_h7_a_live_approved_transfer_blocks_another()
    {
        $this->as('hr');
        EmployeeTransfer::create([
            'resort_id' => $this->resortId, 'employee_id' => $this->staffId, 'current_department_id' => 1, 'current_position_id' => 1,
            'target_department_id' => 1, 'target_position_id' => 1, 'reason_for_transfer' => 'x',
            'effective_date' => now()->addYear()->toDateString(), 'transfer_status' => 'Permanent', 'status' => 'Approved',
        ]);
        $this->assertTrue(TransferController::hasLiveTransfer($this->resortId, $this->staffId));
    }
}

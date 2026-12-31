<?php

namespace Tests\Feature;

use App\Console\Commands\AccommodationEscalationReminder;
use App\Models\Compliance;
use App\Models\Employee;
use App\Services\BedAssignmentGuard;
use Carbon\Carbon;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/**
 * People AI deterministic list (plan 6.3): bed gender / double-booking guard on every assign path, inventory
 * low-stock + inspection reminders, bed buffer before planned arrivals, tiered maintenance SLA, compliance breaches
 * closing themselves, leave calendar conflict markers.
 */
class Sprint3AccommodationComplianceTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private int $buildingId;
    private int $maleRoom;
    private int $femaleRoom;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware([VerifyCsrfToken::class, ThrottleRequests::class, \Illuminate\Session\Middleware\AuthenticateSession::class]);
        Mail::fake();
        // The accommodation command scans every resort and FCM push is raw curl: no device token anywhere.
        DB::table('employees')->update(['device_token' => null]);

        $typeId = DB::table('accommodation_types')->insertGetId(['resort_id' => $this->resortId, 'AccommodationName' => 'Staff Room', 'Color' => '#ccc', 'created_at' => now()]);
        $this->buildingId = DB::table('building_models')->insertGetId(['resort_id' => $this->resortId, 'BuildingName' => 'Block T', 'gender' => 'X', 'created_at' => now()]);
        $room = fn ($no, $for) => DB::table('available_accommodation_models')->insertGetId([
            'resort_id' => $this->resortId, 'BuildingName' => $this->buildingId, 'Floor' => 1, 'RoomNo' => $no,
            'Accommodation_type_id' => $typeId, 'RoomType' => 6, 'blockFor' => $for, 'Capacity' => 2, 'RoomStatus' => 'Available', 'created_at' => now(),
        ]);
        $this->maleRoom = $room('T1', 'Male');
        $this->femaleRoom = $room('T2', 'Female');
        foreach ([$this->maleRoom, $this->femaleRoom] as $r) {
            foreach ([1, 2] as $b) {
                DB::table('assing_accommodations')->insert(['resort_id' => $this->resortId, 'available_a_id' => $r, 'emp_id' => 0, 'BedNo' => "Bed No {$b}", 'created_at' => now()]);
            }
        }
    }

    private function bed(int $room, int $n = 1): int
    {
        return (int) DB::table('assing_accommodations')->where('available_a_id', $room)->where('BedNo', "Bed No {$n}")->value('id');
    }

    private function employeeOfGender(string $gender, array $except = []): Employee
    {
        $e = Employee::where('resort_id', $this->resortId)->where('status', 'Active')->whereNotIn('id', $except)
            ->whereHas('resortAdmin', fn ($q) => $q->where('email', 'not like', 'hr@%'))->orderBy('id')->firstOrFail();
        DB::table('resort_admins')->where('id', $e->Admin_Parent_id)->update(['gender' => $gender]);
        DB::table('employees')->where('id', $e->id)->update(['rank' => 6]);   // the rooms' rank; the rank rule has its own test
        return $e;
    }

    private function notified(string $pageId): int
    {
        return DB::table('resort_notifications')->where('resort_id', $this->resortId)->where('page_id', $pageId)->count();
    }

    // ── Assign: gender rule + double booking ─────────────────────────────

    public function test_guard_refuses_wrong_gender_and_a_taken_bed(): void
    {
        $man = $this->employeeOfGender('male');
        $woman = $this->employeeOfGender('female', [$man->id]);

        $this->assertNull(BedAssignmentGuard::refusal($this->bed($this->maleRoom), $man->id, $this->resortId));
        $this->assertStringContainsString('female staff only', BedAssignmentGuard::refusal($this->bed($this->femaleRoom), $man->id, $this->resortId));

        DB::table('assing_accommodations')->where('id', $this->bed($this->femaleRoom))->update(['emp_id' => $woman->id]);
        $other = $this->employeeOfGender('female', [$man->id, $woman->id]);
        $this->assertStringContainsString('already taken', BedAssignmentGuard::refusal($this->bed($this->femaleRoom), $other->id, $this->resortId));
        $this->assertNull(BedAssignmentGuard::refusal($this->bed($this->femaleRoom), $woman->id, $this->resortId), 'own bed is not a clash');

        // A male-only building overrides a room without a stricter rule; a mixed floor lifts the building rule.
        DB::table('building_models')->where('id', $this->buildingId)->update(['gender' => 'M']);
        $this->assertStringContainsString('floor/building rule', BedAssignmentGuard::refusal($this->bed($this->femaleRoom, 2), $other->id, $this->resortId));
        DB::table('building_floors')->insert(['resort_id' => $this->resortId, 'building_id' => $this->buildingId, 'floor' => 1, 'gender' => 'X', 'created_at' => now()]);
        $this->assertNull(BedAssignmentGuard::refusal($this->bed($this->femaleRoom, 2), $other->id, $this->resortId));

        $this->assertSame('Bed not found.', BedAssignmentGuard::refusal($this->bed($this->maleRoom), $man->id, $this->resortId + 100000));
    }

    public function test_web_assign_refuses_gender_violation_and_keeps_the_bed_free(): void
    {
        $man = $this->employeeOfGender('male');
        $bed = $this->bed($this->femaleRoom);

        $this->as('hr')->postJson(route('resort.accommodation.AssignAccommodationToEmp'), ['assignId' => $bed, 'emp_id' => $man->id])
            ->assertStatus(422)->assertJsonPath('success', false)->assertJsonPath('errors.bed.0', fn ($m) => str_contains($m, 'female staff only'));
        $this->assertSame(0, (int) DB::table('assing_accommodations')->where('id', $bed)->value('emp_id'));

        $this->as('hr')->postJson(route('resort.accommodation.AssignAccommodationToEmp'), ['assignId' => $this->bed($this->maleRoom), 'emp_id' => $man->id])
            ->assertOk()->assertJsonPath('success', true);
        $this->assertSame($man->id, (int) DB::table('assing_accommodations')->where('id', $this->bed($this->maleRoom))->value('emp_id'));
    }

    // ── Inventory: low stock + inspection ────────────────────────────────

    public function test_low_stock_alerts_once_and_inspection_reminder_once_per_cycle(): void
    {
        $catId = DB::table('inventory_category_models')->insertGetId(['resort_id' => $this->resortId, 'CategoryName' => 'Bedding', 'created_at' => now()]);
        $item = DB::table('inventory_modules')->insertGetId(['resort_id' => $this->resortId, 'Inv_Cat_id' => $catId, 'ItemName' => 'Pillow T',
            'Quantity' => 10, 'Occupied' => 8, 'MinMumStockQty' => 5, 'created_at' => now()->subDays(200)]);

        $this->artisan('accommodation:escalation-reminder')->assertSuccessful();
        $this->assertGreaterThan(0, $this->notified('accommodation-inventory-low-stock'));
        $this->assertNotNull(DB::table('inventory_modules')->where('id', $item)->value('low_stock_notified_at'));
        $this->assertGreaterThan(0, $this->notified('accommodation-inventory-inspection'));

        $low = $this->notified('accommodation-inventory-low-stock');
        $insp = $this->notified('accommodation-inventory-inspection');
        $this->artisan('accommodation:escalation-reminder')->assertSuccessful();
        $this->assertSame($low, $this->notified('accommodation-inventory-low-stock'), 'no repeat while still low');
        $this->assertSame($insp, $this->notified('accommodation-inventory-inspection'), 'no repeat in the same overdue cycle');

        // Restocked: flag clears. Counted today: no reminder.
        DB::table('inventory_modules')->where('id', $item)->update(['Quantity' => 20, 'last_inspected_at' => now()]);
        $this->artisan('accommodation:escalation-reminder')->assertSuccessful();
        $this->assertNull(DB::table('inventory_modules')->where('id', $item)->value('low_stock_notified_at'));
        $this->assertSame($insp, $this->notified('accommodation-inventory-inspection'));
    }

    // ── Bed buffer before planned arrivals ───────────────────────────────

    public function test_bed_buffer_shortfall_counts_unhoused_planned_arrivals_by_gender(): void
    {
        // Demo resort: only this test's 2 female beds. Everyone housed or not arriving, except one Onboarding woman.
        DB::table('employees')->where('resort_id', $this->resortId)->where('status', 'Onboarding')->update(['status' => 'Active']);
        DB::table('employees')->where('resort_id', $this->resortId)->where('joining_date', '>', today())->update(['joining_date' => today()->subYear()]);
        $this->assertSame([], AccommodationEscalationReminder::bedShortfall($this->resortId));

        $joiner = $this->employeeOfGender('female');
        DB::table('employees')->where('id', $joiner->id)->update(['status' => 'Onboarding', 'joining_date' => today()->addDays(10)]);
        $short = AccommodationEscalationReminder::bedShortfall($this->resortId);   // 2 free − 1 arrival = 1 < buffer 2
        $this->assertCount(1, $short);
        $this->assertSame(['gender' => 'Female', 'free' => 2, 'arrivals' => 1, 'left' => 1, 'buffer' => 2], $short[0]);

        // Beyond the 30-day window: not a planned arrival yet.
        DB::table('employees')->where('id', $joiner->id)->update(['joining_date' => today()->addDays(45)]);
        $this->assertSame([], AccommodationEscalationReminder::bedShortfall($this->resortId));
    }

    // ── Maintenance tiered SLA ───────────────────────────────────────────

    public function test_maintenance_escalates_by_priority_sla(): void
    {
        $raiser = Employee::where('resort_id', $this->resortId)->where('status', 'Active')->orderBy('id')->firstOrFail();
        $req = fn ($priority, $ref) => DB::table('maintanace_requests')->insertGetId([
            'resort_id' => $this->resortId, 'building_id' => $this->buildingId, 'Request_id' => $ref, 'Raised_By' => $raiser->id,
            'descriptionIssues' => 'Leak', 'date' => today()->subDays(2)->toDateString(), 'priority' => $priority, 'Status' => 'Open',
            'created_at' => now()->subHours(30),
        ]);
        $high = $req('High', 'REQ-T-HIGH');   // 30h > 24h SLA
        $low = $req('Low', 'REQ-T-LOW');      // 30h < 168h SLA
        DB::table('escalation_days')->where('resort_id', $this->resortId)->delete();

        $this->artisan('accommodation:escalation-reminder')->assertSuccessful();
        $this->assertNotNull(DB::table('maintanace_requests')->where('id', $high)->value('escalation_notified_at'));
        $this->assertNull(DB::table('maintanace_requests')->where('id', $low)->value('escalation_notified_at'));
    }

    // ── Compliance closes itself ─────────────────────────────────────────

    public function test_breach_resolves_when_the_recheck_no_longer_finds_it(): void
    {
        Compliance::where('resort_id', $this->resortId)->where('compliance_breached_name', 'Expired Visa Documents')->forceDelete();
        [$a, $b] = Employee::where('resort_id', $this->resortId)->orderBy('id')->limit(2)->get()->all();
        $row = fn ($e) => Compliance::create(['resort_id' => $this->resortId, 'employee_id' => $e->id, 'module_name' => 'Visa',
            'compliance_breached_name' => 'Expired Visa Documents', 'description' => 'Visa expired', 'reported_on' => now(), 'status' => 'Breached', 'Dismissal_status' => 'Pending']);
        $fixed = $row($a);
        $still = $row($b);
        $dismissed = $row($a);
        $dismissed->update(['Dismissal_status' => 'Rejected']);

        $closed = Compliance::resolveMissing('Expired Visa Documents', ["{$this->resortId}|{$b->id}"], $this->resortId);

        $this->assertSame(1, $closed);
        $this->assertSame(['Resolved', 'Resolved'], [$fixed->fresh()->status, $fixed->fresh()->Dismissal_status]);
        $this->assertSame('Pending', $still->fresh()->Dismissal_status);
        $this->assertSame('Rejected', $dismissed->fresh()->Dismissal_status, 'a manual dismiss is left alone');
    }

    // ── Calendar conflict markers ────────────────────────────────────────

    public function test_leave_calendar_marks_department_overlap(): void
    {
        $hr = $this->emp('hr');
        DB::table('employees')->where('id', $hr->id)->update(['rank' => 3]);   // whole-resort calendar
        $catId = (int) DB::table('leave_categories')->where('resort_id', $this->resortId)->value('id');
        [$a, $b] = Employee::where('resort_id', $this->resortId)->where('status', 'Active')->whereNotNull('Dept_id')
            ->whereIn('Dept_id', fn ($q) => $q->from('employees')->select('Dept_id')->where('resort_id', $this->resortId)->groupBy('Dept_id')->havingRaw('count(*) > 1'))
            ->orderBy('Dept_id')->orderBy('id')->limit(2)->get()->all();
        $this->assertSame($a->Dept_id, $b->Dept_id);
        $from = Carbon::today()->addMonths(2)->startOfMonth()->addDays(9);
        $leave = fn ($e, $start, $days) => DB::table('employees_leaves')->insertGetId(['resort_id' => $this->resortId, 'emp_id' => $e->id,
            'leave_category_id' => $catId, 'from_date' => $start->toDateString(), 'to_date' => $start->copy()->addDays($days - 1)->toDateString(),
            'total_days' => $days, 'duration' => 'Full Day', 'reason' => 'Test', 'status' => 'Approved', 'created_at' => now()]);
        $la = $leave($a, $from, 3);
        $lb = $leave($b, $from->copy()->addDays(2), 2);
        $alone = $leave($a, $from->copy()->addDays(10), 1);

        $events = collect($this->as('hr')->getJson(route('calendar.leaves.get', ['start' => $from->copy()->startOfMonth()->toDateString(),
            'end' => $from->copy()->addMonth()->startOfMonth()->toDateString()]))->assertOk()->json())->keyBy('id');

        $this->assertStringContainsString('colleague(s)', (string) $events[$la]['conflict']);
        $this->assertStringContainsString('colleague(s)', (string) $events[$lb]['conflict']);
        $this->assertNull($events[$alone]['conflict']);
    }
}

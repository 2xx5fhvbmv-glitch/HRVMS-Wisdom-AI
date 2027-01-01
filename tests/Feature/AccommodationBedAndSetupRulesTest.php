<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Services\BedAssignmentGuard;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Accommodation audit C1 / C2 / H2 / C3: setup in use can't be deleted, a taken bed is refused, rules apply on save. */
class AccommodationBedAndSetupRulesTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private int $typeId;
    private int $roomId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);

        $this->typeId = DB::table('accommodation_types')->insertGetId(['resort_id' => $this->resortId, 'AccommodationName' => 'Staff room', 'created_at' => now(), 'updated_at' => now()]);
        $building = DB::table('building_models')->insertGetId(['resort_id' => $this->resortId, 'BuildingName' => 'Block T', 'created_at' => now(), 'updated_at' => now()]);
        $this->roomId = DB::table('available_accommodation_models')->insertGetId(['resort_id' => $this->resortId, 'BuildingName' => $building, 'Floor' => 1,
            'RoomNo' => 'T1', 'Accommodation_type_id' => $this->typeId, 'RoomType' => 6, 'Capacity' => 2, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([1, 2] as $n) {
            DB::table('assing_accommodations')->insert(['resort_id' => $this->resortId, 'available_a_id' => $this->roomId, 'BedNo' => "Bed No {$n}",
                'emp_id' => 0, 'effected_date' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function bed(int $n): int
    {
        return (int) DB::table('assing_accommodations')->where('available_a_id', $this->roomId)->where('BedNo', "Bed No {$n}")->value('id');
    }

    public function test_a_taken_bed_and_a_rank_mismatch_without_reason_are_refused()
    {
        $a = $this->emp('employee');
        DB::table('employees')->where('id', $a->id)->update(['status' => 'Active', 'rank' => 6]);
        DB::table('assing_accommodations')->where('id', $this->bed(1))->update(['emp_id' => $a->id]);

        $b = $this->emp('hr');
        DB::table('employees')->where('id', $b->id)->update(['status' => 'Active']);
        $this->assertStringContainsString('already taken', (string) BedAssignmentGuard::refusal($this->bed(1), $b->id, $this->resortId));

        DB::table('employees')->where('id', $b->id)->update(['rank' => 2]);
        DB::table('resort_admins')->where('id', $b->Admin_Parent_id)->update(['gender' => null]);
        $this->assertStringContainsString('written reason', (string) BedAssignmentGuard::refusal($this->bed(2), $b->id, $this->resortId));
        $this->assertNull(BedAssignmentGuard::refusal($this->bed(2), $b->id, $this->resortId, 'Short stay while HOD block is repaired'));

        DB::table('employees')->where('id', $b->id)->update(['status' => 'Inactive']);
        $this->assertNotNull(BedAssignmentGuard::refusal($this->bed(2), $b->id, $this->resortId, 'any'));
    }

    public function test_an_accommodation_type_used_by_rooms_cannot_be_deleted()
    {
        $this->as('hr')->deleteJson(route('resort.accommodation.Accommodationdestory', base64_encode($this->typeId)))->assertStatus(422);
        $this->assertDatabaseHas('available_accommodation_models', ['id' => $this->roomId]);
        $this->assertSame(2, DB::table('assing_accommodations')->where('available_a_id', $this->roomId)->count());
    }

    public function test_engineering_head_is_found_without_rank_11()
    {
        $division = (int) DB::table('resort_departments')->where('resort_id', $this->resortId)->value('division_id');
        $dept = DB::table('resort_departments')->insertGetId(['resort_id' => $this->resortId, 'division_id' => $division, 'name' => 'Engineering',
            'code' => 'ENGT', 'short_name' => 'ENG', 'created_at' => now(), 'updated_at' => now()]);
        $head = $this->emp('employee');
        DB::table('employees')->where('id', $head->id)->update(['Dept_id' => $dept, 'rank' => 2, 'status' => 'Active']);
        $this->assertContains((int) $head->id, Common::engineeringHeadIds($this->resortId));
    }
}

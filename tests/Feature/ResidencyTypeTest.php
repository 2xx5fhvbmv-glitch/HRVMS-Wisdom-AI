<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\Employee;
use App\Services\Policy\PolicyResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** F4: employees.residency_type — backfill, saving hook (people.local_nationality policy), Common::isExpat/isLocal. */
class ResidencyTypeTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        Mail::fake();
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);
        PolicyResolver::flush();
    }

    protected function tearDown(): void
    {
        PolicyResolver::flush();
        parent::tearDown();
    }

    public function test_backfill_rules()
    {
        $ids = Employee::where('resort_id', $this->resortId)->orderBy('id')->limit(5)->pluck('id')->all();
        $this->assertCount(5, $ids);
        $cases = [' maldivian ' => 'local', 'MALDIVIAN' => 'local', 'Indian' => 'expat', '' => null, null => null];
        $i = 0;
        $expect = [];
        foreach ([' maldivian ', 'MALDIVIAN', 'Indian', '', null] as $nat) {
            DB::table('employees')->where('id', $ids[$i])->update(['nationality' => $nat, 'residency_type' => null]);
            $expect[$ids[$i]] = $nat === null ? null : $cases[$nat];
            $i++;
        }
        (require database_path('migrations/2026_12_15_120100_add_residency_type_to_employees.php'))->up();
        foreach ($expect as $id => $type) {
            $this->assertSame($type, DB::table('employees')->where('id', $id)->value('residency_type'), "employee {$id}");
        }
    }

    public function test_saving_hook_follows_nationality_and_the_resort_policy()
    {
        $e = $this->emp('employee');
        $e->nationality = 'Maldivian';
        $e->save();
        $this->assertSame('local', $e->fresh()->residency_type);

        $e->nationality = 'Indian';
        $e->save();
        $this->assertSame('expat', $e->fresh()->residency_type);

        // An explicit residency_type change wins over the derived one.
        $e = $e->fresh();
        $e->nationality = 'Bangladeshi';
        $e->residency_type = 'local';
        $e->save();
        $this->assertSame('local', $e->fresh()->residency_type);

        // Saving something else leaves it alone.
        $e = $e->fresh();
        $e->notes = 'touch';
        $e->save();
        $this->assertSame('local', $e->fresh()->residency_type);

        // A resort whose local nationality is different.
        DB::table('policy_values')->insert([
            'resort_id' => $this->resortId, 'policy_key' => 'people.local_nationality', 'scope_type' => 'tenant', 'scope_id' => null,
            'value' => json_encode('Sri Lankan'), 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        PolicyResolver::flush();
        $e = $e->fresh();
        $e->nationality = 'Sri Lankan';
        $e->save();
        $this->assertSame('local', $e->fresh()->residency_type);
        $e = $e->fresh();
        $e->nationality = 'Maldivian';
        $e->save();
        $this->assertSame('expat', $e->fresh()->residency_type);
    }

    public function test_is_expat_and_is_local()
    {
        $e = $this->emp('employee');
        $e->nationality = 'Indian';
        $e->save();
        $e = $e->fresh();
        $this->assertTrue(Common::isExpat($e));
        $this->assertFalse(Common::isLocal($e));

        // Rows without the column (query-builder selects) fall back to nationality.
        $this->assertTrue(Common::isLocal((object) ['nationality' => ' Maldivian']));
        $this->assertTrue(Common::isExpat(['nationality' => 'Nepalese']));
        $this->assertFalse(Common::isExpat((object) ['nationality' => '']));
        $this->assertFalse(Common::isLocal((object) ['nationality' => null]));
        $this->assertFalse(Common::isExpat(null));
        // The stored value wins over nationality.
        $this->assertTrue(Common::isLocal((object) ['nationality' => 'Indian', 'residency_type' => 'local']));
    }
}

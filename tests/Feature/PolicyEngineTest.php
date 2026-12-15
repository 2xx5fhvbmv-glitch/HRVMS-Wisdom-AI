<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PolicyValue;
use App\Services\Policy\PolicyResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * F1 policy engine: PolicyResolver precedence, effective dating, versions, lineage, and that the payroll OT
 * figures are unchanged with no overrides. Uses an unused resort id and unsaved employees; every row is
 * rolled back, nothing is left behind.
 */
class PolicyEngineTest extends TestCase
{
    use DatabaseTransactions;

    private const RID = 987654321;

    protected function setUp(): void
    {
        parent::setUp();
        PolicyResolver::flush();
    }

    protected function tearDown(): void
    {
        PolicyResolver::flush();
        parent::tearDown();
    }

    private function employee(array $attrs = []): Employee
    {
        return (new Employee())->forceFill($attrs + [
            'id' => 555001, 'resort_id' => self::RID, 'division_id' => 11, 'Dept_id' => 22, 'rank' => 6, 'nationality' => 'Indian',
        ]);
    }

    private function override(string $key, string $scope, $scopeId, $value, array $extra = []): void
    {
        PolicyValue::create($extra + [
            'resort_id' => self::RID, 'policy_key' => $key, 'scope_type' => $scope,
            'scope_id' => $scopeId === null ? null : (string) $scopeId, 'value' => $value,
        ]);
        PolicyResolver::flush();
    }

    public function test_defaults_match_the_values_that_were_hardcoded()
    {
        $this->assertSame(1.25, PolicyResolver::get('payroll.ot_multiplier_normal'));
        $this->assertSame(1.5, PolicyResolver::get('payroll.ot_multiplier_friday', $this->employee()));
        $this->assertSame(1.5, PolicyResolver::get('payroll.ot_multiplier_holiday', null, null, self::RID));
        $this->assertSame(8, PolicyResolver::get('payroll.ot_hours_per_day'));
        $this->assertSame(7, PolicyResolver::get('payroll.pension_employee_rate'));
        $this->assertSame(7, PolicyResolver::get('payroll.pension_employer_rate'));
        $this->assertSame(8021, PolicyResolver::get('compliance.min_wage_mvr'));
        $this->assertSame(520, PolicyResolver::get('compliance.min_wage_usd'));
        $this->assertSame(3, PolicyResolver::get('people.probation_months'));
        $this->assertSame([5, 6], PolicyResolver::get('auth.app_only_ranks'));
        $this->assertSame('Maldivian', PolicyResolver::get('people.local_nationality', null, null, self::RID));
    }

    public function test_tenant_override_applies_to_its_resort_only()
    {
        $this->override('people.probation_months', 'tenant', null, 6);
        $this->assertSame(6, PolicyResolver::get('people.probation_months', null, null, self::RID));
        $this->assertSame(6, PolicyResolver::get('people.probation_months', $this->employee()));
        $this->assertSame(3, PolicyResolver::get('people.probation_months', null, null, self::RID + 1));
    }

    public function test_department_beats_tenant_and_other_departments_keep_tenant()
    {
        $this->override('payroll.ot_multiplier_normal', 'tenant', null, 1.3);
        $this->override('payroll.ot_multiplier_normal', 'department', 22, 1.4);
        $this->assertSame(1.4, PolicyResolver::get('payroll.ot_multiplier_normal', $this->employee()));
        $this->assertSame(1.3, PolicyResolver::get('payroll.ot_multiplier_normal', $this->employee(['Dept_id' => 99])));
    }

    public function test_employee_beats_rank_and_residency()
    {
        $this->override('payroll.pension_employee_rate', 'rank', 6, 8);
        $this->override('payroll.pension_employee_rate', 'residency', 'expat', 9);
        $this->assertSame(9, PolicyResolver::get('payroll.pension_employee_rate', $this->employee()));
        $this->assertSame(8, PolicyResolver::get('payroll.pension_employee_rate', $this->employee(['nationality' => 'Maldivian'])));
        $this->override('payroll.pension_employee_rate', 'employee', 555001, 10);
        $this->assertSame(10, PolicyResolver::get('payroll.pension_employee_rate', $this->employee()));
        $this->assertSame(9, PolicyResolver::get('payroll.pension_employee_rate', $this->employee(['id' => 555002])));
    }

    public function test_effective_dating_window()
    {
        $this->override('compliance.min_wage_mvr', 'tenant', null, 9000, ['effective_from' => '2027-01-01', 'effective_to' => '2027-12-31']);
        $this->assertSame(8021, PolicyResolver::get('compliance.min_wage_mvr', null, '2026-12-31', self::RID));
        $this->assertSame(9000, PolicyResolver::get('compliance.min_wage_mvr', null, '2027-01-01', self::RID));
        $this->assertSame(9000, PolicyResolver::get('compliance.min_wage_mvr', null, '2027-12-31', self::RID));
        $this->assertSame(8021, PolicyResolver::get('compliance.min_wage_mvr', null, '2028-01-01', self::RID));
    }

    public function test_higher_version_wins_then_latest_effective_from()
    {
        $this->override('compliance.min_wage_usd', 'tenant', null, 600, ['version' => 2, 'effective_from' => '2026-01-01']);
        $this->override('compliance.min_wage_usd', 'tenant', null, 550, ['version' => 1, 'effective_from' => '2026-06-01']);
        $this->assertSame(600, PolicyResolver::get('compliance.min_wage_usd', null, '2026-07-01', self::RID));
        $this->override('compliance.min_wage_usd', 'tenant', null, 650, ['version' => 2, 'effective_from' => '2026-03-01']);
        $this->assertSame(650, PolicyResolver::get('compliance.min_wage_usd', null, '2026-07-01', self::RID));
    }

    public function test_lineage_lists_layers_lowest_first_with_the_winner_last()
    {
        $this->override('payroll.ot_hours_per_day', 'employee', 555001, 9);
        $this->override('payroll.ot_hours_per_day', 'tenant', null, 10);
        $this->override('payroll.ot_hours_per_day', 'division', 11, 11);
        $lineage = PolicyResolver::lineage('payroll.ot_hours_per_day', $this->employee());
        $this->assertSame(['default', 'tenant', 'division', 'employee'], array_column($lineage, 'scope_type'));
        $this->assertSame([8, 10, 11, 9], array_column($lineage, 'value'));
        $this->assertSame(9, PolicyResolver::get('payroll.ot_hours_per_day', $this->employee()));
    }

    public function test_unknown_key_throws()
    {
        $this->expectException(InvalidArgumentException::class);
        PolicyResolver::get('payroll.ot_multiplier_normall');
    }

    /** Same formula as PayrollController / CasualPayrollController's OT block. */
    private function otPay(Employee $e, float $basic, int $days, float $regular, float $friday, float $holiday): float
    {
        $perHour = $basic / $days / PolicyResolver::get('payroll.ot_hours_per_day', $e);
        return round(round($perHour * PolicyResolver::get('payroll.ot_multiplier_normal', $e) * $regular, 2)
            + round($perHour * PolicyResolver::get('payroll.ot_multiplier_friday', $e) * $friday, 2)
            + round($perHour * PolicyResolver::get('payroll.ot_multiplier_holiday', $e) * $holiday, 2), 2);
    }

    public function test_payroll_ot_is_unchanged_without_overrides_and_follows_an_override()
    {
        [$basic, $days, $regular, $friday, $holiday] = [1234.56, 31, 7.5, 3.25, 2.0];
        $perHour = $basic / $days / 8;
        $hardcoded = round(round($perHour * 1.25 * $regular, 2) + round($perHour * 1.50 * $friday, 2) + round($perHour * 1.50 * $holiday, 2), 2);
        $this->assertSame($hardcoded, $this->otPay($this->employee(), $basic, $days, $regular, $friday, $holiday));

        $this->override('payroll.ot_multiplier_normal', 'tenant', null, 2);
        $this->assertNotSame($hardcoded, $this->otPay($this->employee(), $basic, $days, $regular, $friday, $holiday));
        $this->assertSame(round(round($perHour * 2 * $regular, 2) + round($perHour * 1.50 * $friday, 2) + round($perHour * 1.50 * $holiday, 2), 2),
            $this->otPay($this->employee(), $basic, $days, $regular, $friday, $holiday));
    }
}

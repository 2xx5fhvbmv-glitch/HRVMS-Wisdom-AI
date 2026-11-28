<?php

namespace Tests\Feature;

use App\Models\Compliance;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Rule-based compliance rows get a fixed severity on create (Compliance::DEFAULT_SEVERITY). */
class ComplianceDefaultSeverityTest extends TestCase
{
    use DatabaseTransactions;

    private function make(string $breach, array $extra = []): Compliance
    {
        return Compliance::create($extra + ['module_name' => 'Test', 'compliance_breached_name' => $breach, 'status' => 'Breached'])->fresh();
    }

    public function test_new_row_without_severity_gets_the_rule_default(): void
    {
        $this->assertSame('Critical', $this->make('Expired Visa Documents')->severity_ai);
        $this->assertSame('High', $this->make('48 hours per week')->severity_ai);
        $this->assertSame('High', $this->make('Reserved Position ')->severity_ai); // stored with a trailing space by one create site
    }

    public function test_explicit_severity_is_kept(): void
    {
        $this->assertSame('Low', $this->make('Minimum Wage', ['severity_ai' => 'Low'])->severity_ai);
    }

    public function test_unknown_rule_gets_medium(): void
    {
        $this->assertSame('Medium', $this->make('Some Rule Nobody Mapped')->severity_ai);
    }

    public function test_bulk_insert_helper_fills_severity(): void
    {
        Compliance::insert(Compliance::withDefaultSeverity([
            ['module_name' => 'Test', 'compliance_breached_name' => 'Leave taken on holiday', 'status' => 'Breached'],
        ]));
        $this->assertSame('Low', DB::table('compliances')->orderByDesc('id')->value('severity_ai'));
    }
}

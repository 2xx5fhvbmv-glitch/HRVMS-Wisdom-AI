<?php

namespace Tests\Feature;

use App\Models\Payment;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * QA Module 19 C1 (shop purchases priced in MVR) and Module 20 C1 (custom Payslips report leaked every
 * organization's payslips).
 */
class ShopAndReportsQaTest extends TestCase
{
    use DatabaseTransactions;

    /** Every custom-report source is resort-bound: its own resort_id or a declared resort_via parent. */
    public function test_every_custom_report_source_is_bound_to_one_organization(): void
    {
        foreach ((array) config('report_fields') as $module => $entities) {
            foreach ((array) $entities as $entity => $def) {
                $table = $def['table'] ?? null;
                if (!$table || !Schema::hasTable($table)) {
                    continue;
                }
                $via = $def['resort_via'] ?? null;
                $bound = Schema::hasColumn($table, 'resort_id')
                    || ($via && Schema::hasColumn($via['table'], 'resort_id') && Schema::hasColumn($table, $via['fk']));
                $this->assertTrue($bound, "$module / $entity ($table) has no resort binding");
            }
        }
    }

    /** A purchase's amounts are in its own currency; payroll converts MVR with the organization's rate. */
    public function test_mvr_purchase_converts_to_usd(): void
    {
        $this->assertTrue(Schema::hasColumn('payments', 'currency'));
        $this->assertEqualsWithDelta(9.73, Payment::toUsd(150, 'MVR', 15.42), 0.01);
        $this->assertSame(150.0, Payment::toUsd(150, 'USD', 15.42));
    }
}

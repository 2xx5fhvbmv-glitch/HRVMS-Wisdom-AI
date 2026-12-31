<?php

namespace Tests\Unit;

use App\Helpers\Common;
use PHPUnit\Framework\TestCase;

/** Payroll audit C4 / H14: final settlement uses the run's period (cutoff+1 → cutoff), no month overflow. */
class PayrollPeriodContainingTest extends TestCase
{
    public function test_period_matches_the_payroll_run_rule(): void
    {
        $cases = [
            // date, cutoff, start, end
            ['2027-01-15', 15, '2026-12-16', '2027-01-15'], // last day = cutoff: the whole month, not a 1-day window
            ['2027-01-16', 15, '2027-01-16', '2027-02-15'],
            ['2027-01-31', 15, '2027-01-16', '2027-02-15'], // was 15 Jan .. 14 Mar (59 days)
            ['2027-03-31', 15, '2027-03-16', '2027-04-15'],
            ['2027-02-28', 31, '2027-02-01', '2027-02-28'], // cutoff clamped to the month's length
            ['2027-03-01', 30, '2027-03-01', '2027-03-30'],
        ];
        foreach ($cases as [$date, $cutoff, $start, $end]) {
            [$s, $e] = Common::payrollPeriodContaining($date, $cutoff);
            $this->assertSame([$start, $end], [$s->format('Y-m-d'), $e->format('Y-m-d')], "$date cutoff $cutoff");
        }
    }
}

<?php

namespace Tests\Feature;

use App\Models\Payroll;
use App\Models\ResortSiteSettings;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Settings audit M3 (rule 4): changing the exchange rate or currency never changes an earlier payroll run. */
class PayrollRunRateTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->setting(15.42, 'Dollar');
    }

    private function setting(float $rate, string $currency): void
    {
        DB::table('resort_site_settings')->where('resort_id', $this->resortId)->update(['DollertoMVR' => $rate, 'currency' => $currency]);
    }

    public function test_a_run_keeps_its_rate_and_currency()
    {
        DB::table('payroll_config')->updateOrInsert(['resort_id' => $this->resortId], ['cutoff_day' => 15]);
        $id = $this->as('finance')->postJson(route('payroll.save.draft'), ['start_date' => '2026-11-16', 'end_date' => '2026-12-15', 'status' => 'draft'])->assertOk()->json('payroll_id');
        $run = Payroll::find($id);
        $this->assertSame([15.42, 'Dollar'], [(float) $run->fx_rate, $run->fx_currency]);

        $emp = DB::table('employees')->find($this->emp('employee')->id);
        DB::table('employees')->where('id', $emp->id)->update(['payment_mode' => 'Bank', 'basic_salary_currency' => 'MVR']);
        DB::table('employee_bank_details')->where('employee_id', $emp->id)->delete();
        DB::table('payroll_employees')->insert(['payroll_id' => $id, 'employee_id' => $emp->id, 'Emp_id' => $emp->Emp_id, 'position' => $emp->Position_id, 'department' => $emp->Dept_id]);
        DB::table('payroll_reviews')->insert(['payroll_id' => $id, 'employee_id' => $emp->id, 'Emp_id' => $emp->Emp_id, 'net_salary' => 100, 'total_earnings' => 100, 'earned_salary' => 100]);
        DB::table('payroll')->where('id', $id)->update(['status' => 'locked']);
        $before = $this->sheet($id);
        $this->assertStringContainsString('1542', $before);

        $this->setting(18, 'MVR');
        $this->assertSame($before, $this->sheet($id), 'the bank sheet of a locked run does not move');
        $this->assertSame(18.0, (float) ResortSiteSettings::where('resort_id', $this->resortId)->value('DollertoMVR'), 'outside a run the live rate applies');
        $this->assertSame('MVR', ResortSiteSettings::where('resort_id', $this->resortId)->value('currency'));
        $this->assertSame(15.42, $run->mvrPerUnit(18));

        // Another organization's run id changes nothing.
        DB::table('payroll')->where('id', $id)->update(['resort_id' => DB::table('resorts')->where('id', '!=', $this->resortId)->value('id')]);
        $this->assertNotSame(200, $this->as('finance')->get(route('payroll.bankcashsheet.download', $id))->getStatusCode());
    }

    private function sheet(int $id): string
    {
        $file = $this->as('finance')->get(route('payroll.bankcashsheet.download', $id))->assertOk()->baseResponse->getFile()->getPathname();
        $text = '';
        foreach (IOFactory::load($file)->getAllSheets() as $sheet) {
            $text .= json_encode($sheet->toArray(null, true, false));
        }
        return $text;
    }
}

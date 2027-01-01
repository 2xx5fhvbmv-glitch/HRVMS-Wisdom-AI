<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Jobs\SyncXpatDocuments;
use App\Models\Employee;
use App\Services\Policy\PolicyResolver;
use App\Services\Visa\CashFlowForecast;
use App\Services\Visa\DepositWallets;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Wave B (Visa): W3 deposit wallets + fee ledger report, multi-stage reminders, bulk Xpat sync, fee configuration, cash-flow forecast. */
class WaveBVisaWalletTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Mail::fake();
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);
        PolicyResolver::flush();
    }

    protected function tearDown(): void
    {
        PolicyResolver::flush();
        parent::tearDown();
    }

    private function policy(string $key, $value): void
    {
        DB::table('policy_values')->insert(['resort_id' => $this->resortId, 'policy_key' => $key, 'scope_type' => 'tenant', 'scope_id' => null,
            'value' => json_encode($value), 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        PolicyResolver::flush();
    }

    private function expat(): Employee
    {
        $e = $this->emp('employee');
        DB::table('employees')->where('id', $e->id)->update(['residency_type' => 'expat', 'status' => 'Active']);
        return $e->fresh();
    }

    private function seedOldHistory(Employee $e): array
    {
        $w = fn ($name, $amt) => DB::table('visa_wallets')->insertGetId(['resort_id' => $this->resortId, 'WalletName' => $name, 'Amt' => $amt, 'created_at' => now(), 'updated_at' => now()]);
        $ids = ['available' => $w('Available', 5000), 'reserved' => $w('Reserved', 3000), 'deposited' => $w('Deposited', 2000), 'withdrawn' => $w('Withdrawn', 700), 'odd' => $w('Petty cash', 50)];
        DB::table('visa_transection_histories')->insert([
            ['resort_id' => $this->resortId, 'transaction_id' => 'T-WB-1', 'from_wallet' => $ids['available'], 'to_wallet' => $ids['reserved'], 'Amt' => 100, 'comments' => 'move', 'Employee_id' => null, 'created_at' => now(), 'updated_at' => now()],
            ['resort_id' => $this->resortId, 'transaction_id' => 'T-WB-2', 'from_wallet' => $ids['available'], 'to_wallet' => $ids['withdrawn'], 'Amt' => 700, 'comments' => 'fees', 'Employee_id' => null, 'created_at' => now(), 'updated_at' => now()],
            ['resort_id' => $this->resortId, 'transaction_id' => 'T-WB-3', 'from_wallet' => $ids['withdrawn'], 'to_wallet' => $ids['available'], 'Amt' => 10, 'comments' => 'undo', 'Employee_id' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('work_permits')->insert([
            ['resort_id' => $this->resortId, 'employee_id' => $e->id, 'Month' => '01', 'Currency' => 'MVR', 'Amt' => '350', 'Due_Date' => now()->addDays(10)->toDateString(), 'Status' => 'Unpaid', 'created_at' => now()],
            ['resort_id' => $this->resortId, 'employee_id' => $e->id, 'Month' => '02', 'Currency' => 'MVR', 'Amt' => '350', 'Due_Date' => now()->subDays(20)->toDateString(), 'Status' => 'Paid', 'created_at' => now()],
        ]);
        DB::table('quota_slot_renewals')->insert(['resort_id' => $this->resortId, 'employee_id' => $e->id, 'Month' => '1', 'Currency' => 'MVR', 'Amt' => '166', 'Due_Date' => now()->addDays(40)->toDateString(), 'Status' => 'Unpaid', 'created_at' => now()]);
        return $ids;
    }

    public function test_report_classifies_old_history_and_only_writes_with_apply_and_policy_on()
    {
        $e = $this->expat();
        $ids = $this->seedOldHistory($e);
        $oldWallets = DB::table('visa_wallets')->where('resort_id', $this->resortId)->orderBy('id')->get()->toArray();

        // Dry run: report, nothing written.
        $this->assertSame(0, Artisan::call('visa:wallet-migration-report', ['resort' => $this->resortId]));
        $out = Artisan::output();
        $this->assertStringContainsString('Available MVR 5,000.00, Reserved MVR 3,000.00, Deposited MVR 2,000.00', $out);
        $this->assertStringContainsString('"Withdrawn" wallet (left out of the deposit wallets): MVR 700.00', $out);
        $this->assertStringContainsString('1 deposit moves (MVR 100.00), 1 fee payments from deposit wallets (MVR 700.00)', $out);
        $this->assertStringContainsString('Petty cash', $out);           // unknown wallet listed
        $this->assertStringContainsString('transfer fee -> deposit', $out); // reversal listed
        $this->assertSame(0, DB::table('visa_deposit_movements')->where('resort_id', $this->resortId)->count());

        // --apply with the policy off: still nothing.
        Artisan::call('visa:wallet-migration-report', ['resort' => $this->resortId, '--apply' => true]);
        $this->assertStringContainsString('--apply skipped', Artisan::output());
        $this->assertSame(0, DB::table('visa_liability_entries')->where('resort_id', $this->resortId)->count());

        // Policy on: opening balances + ledger; old rows untouched; re-run changes nothing.
        $this->policy('visa.wallet_ledger_enabled', true);
        Artisan::call('visa:wallet-migration-report', ['resort' => $this->resortId, '--apply' => true]);
        Artisan::call('visa:wallet-migration-report', ['resort' => $this->resortId, '--apply' => true]);
        $this->assertEquals(['available' => 5000.0, 'reserved' => 3000.0, 'deposited' => 2000.0, 'refund_pending' => 0.0], DepositWallets::balances($this->resortId));
        $this->assertSame(3, DB::table('visa_deposit_movements')->where('resort_id', $this->resortId)->where('reason', 'opening_balance')->count());
        $summary = DepositWallets::ledgerSummary($this->resortId);
        $this->assertEquals(['total' => 700.0, 'paid' => 350.0, 'balance' => 350.0, 'count' => 2], array_intersect_key($summary['work_permit'], array_flip(['total', 'paid', 'balance', 'count'])));
        $this->assertEquals(166.0, $summary['quota_slot']['balance']);
        $this->assertEquals($oldWallets, DB::table('visa_wallets')->where('resort_id', $this->resortId)->orderBy('id')->get()->toArray());
        $this->assertSame(3, DB::table('visa_transection_histories')->where('resort_id', $this->resortId)->count());

        // A paid installment is picked up on the next run (upsert by source row).
        DB::table('work_permits')->where('employee_id', $e->id)->where('Status', 'Unpaid')->update(['Status' => 'Paid']);
        Artisan::call('visa:wallet-migration-report', ['resort' => $this->resortId, '--apply' => true]);
        $this->assertEquals(0.0, DepositWallets::ledgerSummary($this->resortId)['work_permit']['balance']);
    }

    public function test_hire_reserves_and_exit_releases_only_with_the_policy_on()
    {
        $e = $this->expat();
        $this->assertFalse(DepositWallets::reserveForHire($this->resortId, $e->id, 4000));
        $this->assertSame(0, DB::table('visa_deposit_movements')->where('resort_id', $this->resortId)->count());

        $this->policy('visa.wallet_ledger_enabled', true);
        DepositWallets::move($this->resortId, null, 'available', 10000, 'opening_balance', null, 'test', 1);
        $this->assertTrue(DepositWallets::reserveForHire($this->resortId, $e->id, 4000, 'test_hire', 7));
        $this->assertFalse(DepositWallets::reserveForHire($this->resortId, $e->id, 4000, 'test_hire', 7)); // same hire twice
        $this->assertEquals(['reserved' => 4000.0], DepositWallets::heldBy($this->resortId, $e->id));

        $this->assertTrue(DepositWallets::releaseOnExit($this->resortId, $e->id));
        $this->assertEquals(['available' => 6000.0, 'reserved' => 0.0, 'deposited' => 0.0, 'refund_pending' => 4000.0], DepositWallets::balances($this->resortId));
        $this->assertSame([], DepositWallets::heldBy($this->resortId, $e->id));
    }

    public function test_fee_configuration_overrides_the_budget_fee_everywhere()
    {
        $before = Common::VisaRenewalCost($this->resortId);

        $this->as('hod.fnb')->post('/resort/visa/fee-config', ['fees' => ['VISA FEE' => ['amount' => 1]]])->assertForbidden();

        $this->as('hr.manager')->postJson('/resort/visa/fee-config', ['fees' => [
            'VISA FEE' => ['amount' => '750', 'unit' => 'MVR'],
            'WORK PERMIT FEE' => ['amount' => '', 'unit' => 'MVR'],          // empty = keep the budget row
            'MEDICAL INSURANCE - INTERNATIONAL' => ['amount' => '200', 'unit' => '$'],
        ]])->assertOk()->assertJsonPath('success', true);
        PolicyResolver::flush();

        $after = Common::VisaRenewalCost($this->resortId);
        $this->assertEquals(['amount' => 750.0, 'unit' => 'MVR'], $after['VISA FEE']);
        $this->assertEquals(['amount' => 200.0, 'unit' => '$'], $after['MEDICAL INSURANCE - INTERNATIONAL']);
        $this->assertEquals($before['WORK PERMIT FEE'], $after['WORK PERMIT FEE']);
        $this->as('hr.manager')->get('/resort/visa/fee-config')->assertOk()->assertSee('750.00');
        // GM reads the page (no Save button) but can't save (owner decision 2026-12-18).
        $this->as('gm')->get('/resort/visa/fee-config')->assertOk()->assertSee('750.00')->assertDontSee('>Save</button>', false);
        $this->as('gm')->post('/resort/visa/fee-config', ['fees' => ['VISA FEE' => ['amount' => 1]]])->assertForbidden();

        // Clearing every field drops the overrides.
        $this->as('hr.manager')->postJson('/resort/visa/fee-config', ['fees' => ['VISA FEE' => ['amount' => '']]])->assertOk();
        PolicyResolver::flush();
        $this->assertEquals($before, Common::VisaRenewalCost($this->resortId));
    }

    public function test_stage_reminders_send_the_reached_stage_once_to_employee_and_hr()
    {
        $e = $this->expat();
        DB::table('employees')->where('id', $e->id)->update(['visa_expiry_date' => now()->addDays(25)->toDateString()]);
        $count = fn () => DB::table('resort_notifications')->where('resort_id', $this->resortId)->where('module', 'Visa')->where('request_id', $e->id)->count();

        // No stages = off (legacy single reminder only).
        Artisan::call('visa:stage-reminders', ['resort' => $this->resortId]);
        $this->assertSame(0, $count());

        $this->policy('visa.reminder_stages', [90, 60, 30, 15]);
        Artisan::call('visa:stage-reminders', ['resort' => $this->resortId]);
        $this->assertGreaterThanOrEqual(2, $count()); // the employee + at least one HR
        $this->assertDatabaseHas('visa_reminder_logs', ['employee_id' => $e->id, 'document' => 'Visa', 'stage' => 30]);
        $this->assertDatabaseMissing('visa_reminder_logs', ['employee_id' => $e->id, 'document' => 'Visa', 'stage' => 60]); // skipped-over stage not sent late
        $this->assertSame(1, DB::table('resort_notifications')->where('module', 'Visa')->where('request_id', $e->id)->where('user_id', $e->id)->count());

        $sent = $count();
        Artisan::call('visa:stage-reminders', ['resort' => $this->resortId]);
        $this->assertSame($sent, $count()); // deduped
    }

    public function test_cash_flow_forecast_buckets_by_window()
    {
        $e = $this->expat();
        $this->seedOldHistory($e);
        DB::table('employee_insurances')->insert(['resort_id' => $this->resortId, 'employee_id' => $e->id, 'insurance_company' => 'X', 'insurance_policy_number' => 'P',
            'insurance_coverage' => 'C', 'Premium' => '1', 'Currency' => 'MVR', 'insurance_start_date' => now()->subYear()->addDays(45)->toDateString(),
            'insurance_end_date' => now()->addDays(45)->toDateString(), 'Status' => 'Pending', 'created_at' => now()]);
        $this->policy('visa.fee_overrides', ['MEDICAL INSURANCE - INTERNATIONAL' => ['amount' => 100, 'unit' => '$']]);
        $rate = (float) (optional(Common::getCachedResortSettings($this->resortId))->DollertoMVR ?: 15.42);

        $f = CashFlowForecast::forResort($this->resortId, [$e->Dept_id]);
        $this->assertEquals(350.0, $f['windows'][30]['by_type']['work_permit']['amount']);
        $this->assertEquals(0.0, $f['windows'][30]['by_type']['insurance']['amount']);
        $this->assertEquals(round(100 * $rate, 2), $f['windows'][60]['by_type']['insurance']['amount']);
        $this->assertEquals(166.0, $f['windows'][60]['by_type']['quota_slot']['amount']);
        $this->assertEquals($f['windows'][60]['total'], $f['windows'][90]['total']);
        $this->assertSame(0, $f['stale']);

        // A renewal more than 90 days overdue stays out of the totals but is counted as stale.
        DB::table('employees')->where('id', $e->id)->update(['visa_expiry_date' => now()->subDays(200)->toDateString()]);
        $stale = CashFlowForecast::forResort($this->resortId, [$e->Dept_id]);
        $this->assertSame(1, $stale['stale']);
        $this->assertEquals($f['windows'][90]['total'], $stale['windows'][90]['total']);

        // Another department's scope sees none of it.
        $other = DB::table('employees')->where('resort_id', $this->resortId)->where('Dept_id', '!=', $e->Dept_id)->value('Dept_id');
        $this->assertEquals(0.0, CashFlowForecast::forResort($this->resortId, [$other])['windows'][90]['by_type']['work_permit']['amount']);

        $this->as('hr.manager')->get('/resort/visa/hr-dashboard')->assertOk()->assertSee('Cash-flow forecast');
        $this->as('employee')->get('/resort/visa/hr-dashboard')->assertDontSee('Cash-flow forecast'); // visa costs: HR / Finance / GM only
    }

    public function test_bulk_xpat_sync_queues_one_job_per_employee()
    {
        Queue::fake();
        $pdf = fn ($n) => UploadedFile::fake()->create("{$n}.pdf", 20, 'application/pdf');

        $this->as('hr.manager')->postJson('/resort/visa/xpact-sync/bulk', ['xpat_files' => [$pdf('a'), $pdf('b')], 'quota_files' => [$pdf('qa')]])
            ->assertStatus(422)->assertJsonValidationErrors('quota_files');

        $res = $this->as('hr.manager')->postJson('/resort/visa/xpact-sync/bulk', ['xpat_files' => [$pdf('a'), $pdf('b')], 'quota_files' => [$pdf('qa'), $pdf('qb')]])
            ->assertStatus(202);
        $this->assertCount(2, $res->json('jobs'));
        Queue::assertPushed(SyncXpatDocuments::class, 2);
        $this->assertSame(2, DB::table('visa_sync_jobs')->where('resort_id', $this->resortId)->where('status', 'queued')->count());

        // The status route reports a queued row as processing (no AI call).
        $this->as('hr.manager')->getJson($res->json('jobs.0.status_url'))->assertOk()->assertJsonPath('status', 'processing');
    }

    public function test_wallet_ledger_page_is_behind_the_policy()
    {
        $this->as('hr.manager')->get('/resort/visa/wallet-ledger')->assertOk()->assertSee('are off for this organization');
        $this->policy('visa.wallet_ledger_enabled', true);
        $this->as('hr.manager')->get('/resort/visa/wallet-ledger')->assertOk()->assertSee('Fee liabilities')->assertSee('Withdrawn / Refund pending');
        $this->as('hod.fnb')->get('/resort/visa/wallet-ledger')->assertForbidden();
        $this->as('gm')->get('/resort/visa/wallet-ledger')->assertOk()->assertSee('Fee liabilities');
    }

    public function test_confirming_the_deposit_payment_moves_reserved_to_deposited()
    {
        $e = $this->expat();
        $this->policy('visa.wallet_ledger_enabled', true);
        DepositWallets::move($this->resortId, null, 'available', 10000, 'opening_balance', null, 'test', 1);
        DepositWallets::reserveForHire($this->resortId, $e->id, 4000, 'test_hire', 7);
        $this->assertSame([$e->id => 4000.0], DepositWallets::awaitingDeposit($this->resortId));

        $this->as('hr.manager')->get('/resort/visa/wallet-ledger')->assertOk()->assertSee('Confirm deposit paid');
        $this->as('gm')->get('/resort/visa/wallet-ledger')->assertOk()->assertDontSee('Confirm deposit paid');
        $this->as('gm')->postJson(route('resort.visa.WalletLedger.confirmDeposit'), ['employee_id' => $e->id])->assertForbidden();

        $this->as('hr.manager')->postJson(route('resort.visa.WalletLedger.confirmDeposit'), ['employee_id' => $e->id])->assertJson(['success' => true]);
        $this->assertEquals(['available' => 6000.0, 'reserved' => 0.0, 'deposited' => 4000.0, 'refund_pending' => 0.0], DepositWallets::balances($this->resortId));
        $this->assertSame([], DepositWallets::awaitingDeposit($this->resortId));
        $this->as('hr.manager')->postJson(route('resort.visa.WalletLedger.confirmDeposit'), ['employee_id' => $e->id])->assertJson(['success' => false]);

        // Exit afterwards releases the deposited amount.
        $this->assertTrue(DepositWallets::releaseOnExit($this->resortId, $e->id));
        $this->assertEquals(4000.0, DepositWallets::balances($this->resortId)['refund_pending']);

        // Nobody reserved: an explicit amount comes from Available.
        $other = $this->emp('supervisor');
        $this->assertTrue(DepositWallets::confirmDeposit($this->resortId, $other->id, 1500));
        $this->assertEquals(4500.0, DepositWallets::balances($this->resortId)['available']);
    }
}

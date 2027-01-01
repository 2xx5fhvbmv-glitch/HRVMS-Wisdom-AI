<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\Shopkeeper;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Shop N3 (expiry, one re-send, reject reason), N4 (employee-confirmed cash), N5 (switch off). */
class ShopNewFeaturesTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private Shopkeeper $shop;
    private int $product;
    private $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->employee = $this->emp('employee');
        DB::table('employees')->where('id', $this->employee->id)->update(['device_token' => null, 'status' => 'Active']);   // no real push
        DB::table('payroll_config')->updateOrInsert(['resort_id' => $this->resortId], ['cutoff_day' => 28]);
        $this->travelTo(now()->startOfMonth()->addHours(10));   // before the payroll cutoff
        $id = DB::table('shopkeepers')->insertGetId(['resort_id' => $this->resortId, 'name' => 'Test Shop', 'email' => uniqid() . '@example.test', 'password' => Hash::make('Secret-Shop-123'),
            'contact_no' => '7771234', 'must_change_password' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->shop = Shopkeeper::find($id);
        $this->product = DB::table('products')->insertGetId(['shopkeeper_id' => $id, 'name' => 'Soap', 'price' => 50, 'currency_type' => 'USD', 'qr_code' => '', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function sale(string $status, array $more = []): int
    {
        return DB::table('payments')->insertGetId($more + ['shopkeeper_id' => $this->shop->id, 'order_id' => uniqid('T-'), 'emp_id' => $this->employee->id, 'purchased_date' => now()->toDateString(),
            'product_id' => $this->product, 'product_name' => 'Soap', 'quantity' => 2, 'unit_price' => 50, 'price' => 100, 'currency' => 'USD', 'status' => $status, 'qr_code' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function asShop(): void
    {
        $this->actingAs($this->shop->fresh(), 'shopkeeper');
    }

    private function phone(string $uri, array $data, string $method = 'POST')
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs(\App\Models\ResortAdmin::find($this->employee->Admin_Parent_id), 'api');

        return $this->json($method, "/api/{$uri}", $data);
    }

    private function notices(int $user, string $type): int
    {
        return DB::table('resort_notifications')->where('resort_id', $this->resortId)->where('user_id', $user)->where('type', $type)->count();
    }

    public function test_unanswered_requests_expire_after_seven_days_and_can_be_sent_again_once()
    {
        $old = $this->sale('Pending Consent', ['created_at' => now()->subDays(8)]);
        $fresh = $this->sale('Pending Consent', ['created_at' => now()->subDays(6)]);
        $owed = $this->sale('Consented', ['created_at' => now()->subDays(30)]);
        $this->artisan('shop:expire-consents')->assertSuccessful();
        $this->artisan('shop:expire-consents')->assertSuccessful();
        $this->assertSame(['Expired', 'Pending Consent', 'Consented'], array_map(fn ($id) => DB::table('payments')->where('id', $id)->value('status'), [$old, $fresh, $owed]));
        $this->assertSame(1, $this->notices($this->shop->id, 'Consent Expired'));

        $this->phone('shop/consent-request-handle', ['consent_request_id' => $old, 'status' => 'Approved'])->assertStatus(422);

        $this->asShop();
        $list = fn () => $this->get(route('dashboard.payment.list'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->getContent();
        $this->assertStringContainsString('Send again', $list());
        $this->postJson(route('shopkeeper.payment.sendConsent'), ['paymentID' => $old])->assertOk();
        $new = DB::table('payments')->where('resent_from', $old)->first();
        $this->assertSame(['Pending Consent', '100.00', 'Soap'], [$new->status, $new->price, $new->product_name]);
        $this->assertNotSame(DB::table('payments')->where('id', $old)->value('order_id'), $new->order_id);
        $this->assertStringNotContainsString('Send again', $list());
        $this->assertSame(1, $this->notices($this->employee->id, 'Payment consent request'));

        $this->postJson(route('shopkeeper.payment.sendConsent'), ['paymentID' => $old])->assertStatus(422);   // once
        DB::table('payments')->where('id', $new->id)->update(['status' => 'Expired']);
        $this->postJson(route('shopkeeper.payment.sendConsent'), ['paymentID' => $new->id])->assertStatus(422);   // not a chain
        $this->assertSame(1, DB::table('payments')->where('resent_from', $old)->count());
    }

    public function test_the_shopkeeper_sees_why_a_purchase_was_rejected()
    {
        $id = $this->sale('Pending Consent');
        $this->phone('shop/consent-request-handle', ['consent_request_id' => $id, 'status' => 'Rejected', 'reason' => 'Not <b>mine</b>'])->assertOk();
        $this->assertSame('Not <b>mine</b>', DB::table('payments')->where('id', $id)->value('reject_reason'));
        $this->asShop();
        $row = $this->get(route('dashboard.payment.list'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->json('data.0');
        $this->assertStringContainsString('Not &lt;b&gt;mine', $row['status']);
    }

    public function test_cash_counts_at_once_and_the_employee_is_told_while_confirmation_is_off()
    {
        config(['settings.shop_cash_confirmation' => false]);
        $id = $this->sale('Consented');
        $this->asShop();
        $this->postJson(route('payments.deduct'), ['paymentID' => $id, 'deduction_amt' => 100])->assertOk();
        $row = DB::table('payments')->find($id);
        $this->assertSame(['Paid', '100.00', '0.00'], [$row->status, $row->cash_paid, $row->cash_pending]);
        $this->assertSame(1, $this->notices($this->employee->id, 'Cash payment recorded'));
    }

    public function test_cash_stays_owed_until_the_employee_confirms_it()
    {
        config(['settings.shop_cash_confirmation' => true]);
        $id = $this->sale('Consented');
        $row = fn () => DB::table('payments')->find($id);
        $record = function ($amount) use ($id) {
            $this->asShop();
            return $this->postJson(route('payments.deduct'), ['paymentID' => $id, 'deduction_amt' => $amount]);
        };
        $record(40)->assertOk();
        $record(10)->assertStatus(422);   // one at a time
        $this->assertSame(['Consented', '0.00', '40.00'], [$row()->status, $row()->cash_paid, $row()->cash_pending]);
        $dash = $this->phone('shop/employee-dashboard', [], 'GET')->assertOk();
        $this->assertSame([$id], array_column($dash->json('emp_shop_data.pending_cash_confirmations'), 'id'));
        $this->assertEquals(100, $dash->json('emp_shop_data.amount_owed'));

        $this->phone('shop/cash-confirm', ['payment_id' => $id, 'status' => 'Rejected'])->assertOk();
        $this->assertSame(['Consented', '0.00', '0.00'], [$row()->status, $row()->cash_paid, $row()->cash_pending]);

        $record(40)->assertOk();
        $this->phone('shop/cash-confirm', ['payment_id' => $id, 'status' => 'Confirmed'])->assertOk()->assertJson(['payment_status' => 'Partial Paid', 'amount_owed' => 60]);
        $this->phone('shop/cash-confirm', ['payment_id' => $id, 'status' => 'Confirmed'])->assertStatus(422);   // not twice
        $this->assertSame('40.00', $row()->cash_paid);

        // Payroll took the balance while the cash was waiting: never counted twice, the shopkeeper returns it.
        $record(60)->assertOk();
        DB::table('payments')->where('id', $id)->update(['payroll_deducted' => 60, 'status' => 'Paid']);
        $this->phone('shop/cash-confirm', ['payment_id' => $id, 'status' => 'Confirmed'])->assertStatus(422);
        $this->assertSame(['Paid', '40.00', '0.00'], [$row()->status, $row()->cash_paid, $row()->cash_pending]);
        $this->assertSame(1, $this->notices($this->shop->id, 'Cash Not Counted'));
    }

    public function test_total_receivable_is_what_is_still_owed_in_one_currency()
    {
        DB::table('resort_site_settings')->where('resort_id', $this->resortId)->update(['DollertoMVR' => 20]);
        $this->sale('Consented');
        $this->sale('Partial Paid', ['cash_paid' => 30, 'payroll_deducted' => 20]);
        $this->sale('Consented', ['price' => 200, 'currency' => 'MVR']);   // 10 USD
        foreach (['Paid', 'Rejected', 'Pending Consent', 'Expired'] as $notOwed) {
            $this->sale($notOwed);
        }
        $this->asShop();
        $json = $this->get(route('dashboard.payment.list', ['draw' => 1, 'start' => 0, 'length' => 1]), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->json();
        $this->assertCount(1, $json['data']);   // the total covers every page
        $this->assertEquals(160, $json['total_receivable']);
    }

    public function test_the_purchase_report_leaves_out_rejected_purchases()
    {
        DB::table('payments')->where('emp_id', $this->employee->id)->delete();
        $this->sale('Consented');
        $this->sale('Rejected');
        $this->as('hr');
        $report = app(\App\Http\Controllers\Resorts\PayrollReportController::class)->tuckshopPurchases(['payroll' => null, 'department' => null, 'employee' => $this->employee->id]);
        $this->assertSame([2], array_column($report['rows'], 'Total Quantity'));
    }

    public function test_the_eye_button_opens_the_product()
    {
        $this->asShop();
        $row = $this->get(route('shopkeeper.products.list'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->json('data.0');
        $this->assertStringContainsString('view-row-btn', $row['action']);
        $this->get(route('shopkeeper.products.show', $this->product))->assertOk()->assertJson(['name' => 'Soap']);
    }

    public function test_another_employee_cannot_confirm_the_cash()
    {
        $other = DB::table('employees')->where('resort_id', $this->resortId)->where('id', '!=', $this->employee->id)->value('id');
        $id = $this->sale('Consented', ['cash_pending' => 20, 'emp_id' => $other]);
        $this->phone('shop/cash-confirm', ['payment_id' => $id, 'status' => 'Confirmed'])->assertStatus(422);
        $this->assertSame('20.00', DB::table('payments')->where('id', $id)->value('cash_pending'));
    }

    public function test_a_switched_off_product_cannot_be_sold()
    {
        $this->asShop();
        $sell = fn () => $this->postJson(route('shopkeeper.payment.store'), ['emp_id' => $this->employee->id, 'product_id' => $this->product, 'quantity' => 1, 'price' => 50, 'qr_code' => 'data:image/png;base64,AA']);
        $this->postJson(route('shopkeeper.products.switch', $this->product), ['active' => 0])->assertOk();
        $sell()->assertStatus(422)->assertJsonValidationErrors('product_id');
        $this->get(route('shopkeeper.payment.add'))->assertOk()->assertDontSee('data-product-name="Soap"', false);
        $this->get(route('shopkeeper.products.list'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->assertSee('Switched off');
        $this->postJson(route('shopkeeper.products.switch', $this->product), ['active' => 1])->assertOk();
        $sell()->assertOk();
        $foreign = DB::table('products')->insertGetId(['shopkeeper_id' => 999999, 'name' => 'X', 'price' => 1, 'currency_type' => 'USD', 'qr_code' => '', 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson(route('shopkeeper.products.switch', $foreign), ['active' => 0])->assertNotFound();
    }

    public function test_a_switched_off_shopkeeper_is_signed_out_and_cannot_sign_in()
    {
        $login = fn () => $this->postJson(route('shopkeeper.login'), ['email' => $this->shop->email, 'password' => 'Secret-Shop-123']);
        $page = DB::table('module_pages')->where('internal_route', 'shopkeepers.create')->value('id');   // the demo ticks every page for everyone
        DB::table('resort_interal_pages_permissions')->where('resort_id', $this->resortId)->where('page_id', $page)->where('position_id', $this->emp('hod.kitchen')->Position_id)->delete();
        $this->as('hod.kitchen');
        $this->postJson(route('shopkeeper.switch', $this->shop->id), ['active' => 0])->assertForbidden();
        $this->assertEquals(1, $this->shop->fresh()->is_active);
        $this->as('hr');
        $this->get(route('shopkeepers.index'))->assertOk();
        $this->postJson(route('shopkeeper.switch', $this->shop->id), ['active' => 0])->assertOk()->assertJson(['success' => true]);

        $this->asShop();
        $this->get(route('shopkeeper.dashboard'))->assertRedirect(route('shopkeeper.loginindex'));
        $this->assertFalse(auth('shopkeeper')->check());
        $login()->assertJson(['success' => false, 'msg' => 'This account is switched off. Please contact HR.']);

        $this->as('hr');
        $this->postJson(route('shopkeeper.switch', $this->shop->id), ['active' => 1])->assertOk();
        $login()->assertJson(['success' => true]);
    }
}

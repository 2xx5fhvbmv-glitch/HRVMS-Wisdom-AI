<?php

namespace Tests\Feature;

use App\Exceptions\AttendancePeriodLockedException;
use App\Helpers\Common;
use App\Http\Controllers\Resorts\People\Promotion\PromotionController;
use App\Http\Controllers\Resorts\WisdomChatController;
use App\Mail\PromotionLetterMail;
use App\Models\EmployeeOvertime;
use App\Models\EmployeePromotion;
use App\Models\ParentAttendace;
use App\Models\ResortAdmin;
use App\Models\ResortPosition;
use App\Services\Policy\PolicyResolver;
use Carbon\Carbon;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/**
 * People AI sprint 3 (deterministic): payroll cut-off locks attendance/OT edits, information updates split into
 * instant vs HR-approved, promotion letter on the effective date, scheduled announcements notify, and support
 * tickets carry the user's earlier Wisdom AI chat.
 */
class Sprint3PayrollPeopleSupportTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware([VerifyCsrfToken::class, ThrottleRequests::class, \Illuminate\Session\Middleware\AuthenticateSession::class]);
        Mail::fake();
        Storage::fake();   // letters go to the default disk
        // FCM push is raw curl: no device tokens in this resort.
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);
        DB::table('payroll_config')->updateOrInsert(['resort_id' => $this->resortId], ['cutoff_day' => 25, 'created_at' => now(), 'updated_at' => now()]);
        PolicyResolver::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function attendance(string $date): ParentAttendace
    {
        $emp = $this->emp('employee');
        return ParentAttendace::create(['resort_id' => $this->resortId, 'roster_id' => 1, 'Shift_id' => 1, 'Emp_id' => $emp->id,
            'date' => $date, 'Status' => 'Present', 'CheckingTime' => '08:00', 'CheckingOutTime' => '17:00']);
    }

    /** The time-based lock is opt-in: this resort sets payroll.attendance_lock_grace_days. */
    private function setGraceDays(int $days): void
    {
        DB::table('policy_values')->insert(['resort_id' => $this->resortId, 'policy_key' => 'payroll.attendance_lock_grace_days',
            'scope_type' => 'tenant', 'scope_id' => null, 'value' => json_encode($days), 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        PolicyResolver::flush();
    }

    // ── 1. payroll cut-off lock ─────────────────────────────────────────

    public function test_without_the_grace_policy_a_past_cut_off_day_stays_open_until_a_payroll_run_covers_it()
    {
        Carbon::setTestNow('2027-01-20 10:00:00');   // weeks past the 25 Dec cut-off
        $this->assertNull(Common::attendanceLockReason($this->resortId, '2026-12-20'));

        DB::table('payroll')->insert(['resort_id' => $this->resortId, 'payroll_category' => 'Permanent', 'start_date' => '2026-11-26',
            'end_date' => '2026-12-25', 'total_payroll' => 0, 'total_employees' => 0, 'draft_date' => '2026-12-26', 'payment_date' => '2026-12-31',
            'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull(Common::attendanceLockReason($this->resortId, '2026-12-20'));   // a draft run doesn't lock

        DB::table('payroll')->where('resort_id', $this->resortId)->update(['status' => 'pending_approval']);
        $this->assertStringContainsString('sent for approval or locked', Common::attendanceLockReason($this->resortId, '2026-12-20'));
    }

    public function test_cut_off_plus_grace_closes_the_cycle_and_a_payroll_run_closes_it_early()
    {
        $this->setGraceDays(2);
        Carbon::setTestNow('2026-12-27 10:00:00');   // cut-off 25 + 2 grace days = last open day
        $this->assertNull(Common::attendanceLockReason($this->resortId, '2026-12-20'));

        Carbon::setTestNow('2026-12-28 10:00:00');
        $this->assertStringContainsString('closed payroll cycle', Common::attendanceLockReason($this->resortId, '2026-12-20'));
        $this->assertNull(Common::attendanceLockReason($this->resortId, '2026-12-26'));   // next cycle (26 Dec - 25 Jan)

        DB::table('payroll')->insert(['resort_id' => $this->resortId, 'payroll_category' => 'Permanent', 'start_date' => '2026-12-26',
            'end_date' => '2027-01-25', 'total_payroll' => 0, 'total_employees' => 0, 'draft_date' => '2027-01-26', 'payment_date' => '2027-01-31',
            'status' => 'pending_approval', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertStringContainsString('sent for approval or locked', Common::attendanceLockReason($this->resortId, '2026-12-26'));
    }

    public function test_signed_in_users_cannot_edit_closed_attendance_or_overtime_but_system_jobs_can()
    {
        $this->setGraceDays(2);
        Carbon::setTestNow('2026-12-28 10:00:00');
        $closed = $this->attendance('2026-12-20');    // created by a system job: no one signed in
        $open = $this->attendance('2026-12-27');
        $closed->update(['note' => 'auto check-out']);
        $this->assertSame('auto check-out', $closed->fresh()->note);

        Auth::guard('resort-admin')->setUser(ResortAdmin::where('email', 'hr@demo.thewisdom.ai')->firstOrFail());
        $open->update(['note' => 'fixed']);
        $this->assertSame('fixed', $open->fresh()->note);

        foreach ([fn () => $closed->update(['CheckingOutTime' => '18:00']), fn () => $closed->delete(),
                  fn () => $open->update(['date' => '2026-12-20']),
                  fn () => EmployeeOvertime::create(['resort_id' => $this->resortId, 'Emp_id' => $closed->Emp_id, 'Shift_id' => 1,
                      'date' => '2026-12-20', 'start_time' => '17:00', 'end_time' => '18:00', 'total_time' => '01:00', 'status' => 'pending'])] as $edit) {
            try {
                $edit();
                $this->fail('closed-cycle edit was allowed');
            } catch (AttendancePeriodLockedException $e) {
                $this->assertStringContainsString('closed payroll cycle', $e->getMessage());
            }
        }
        $this->assertSame('17:00', $closed->fresh()->CheckingOutTime);
        Auth::guard('resort-admin')->logout();
    }

    public function test_own_app_punch_on_a_locked_day_is_kept_but_an_hod_edit_of_someone_else_is_refused()
    {
        Carbon::setTestNow('2026-12-20 18:00:00');
        $row = $this->attendance('2026-12-20');
        DB::table('payroll')->insert(['resort_id' => $this->resortId, 'payroll_category' => 'Permanent', 'start_date' => '2026-11-26',
            'end_date' => '2026-12-25', 'total_payroll' => 0, 'total_employees' => 0, 'draft_date' => '2026-12-26', 'payment_date' => '2026-12-31',
            'status' => 'pending_approval', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNotNull(Common::attendanceLockReason($this->resortId, '2026-12-20'));

        // The employee checks out from the app: their own row, allowed (with the OT the check-out creates).
        Auth::guard('api')->setUser(ResortAdmin::findOrFail($this->emp('employee')->Admin_Parent_id));
        $row->update(['CheckingOutTime' => '18:00']);
        $this->assertSame('18:00', $row->fresh()->CheckingOutTime);
        EmployeeOvertime::create(['resort_id' => $this->resortId, 'Emp_id' => $row->Emp_id, 'Shift_id' => 1,
            'date' => '2026-12-20', 'start_time' => '17:00', 'end_time' => '18:00', 'total_time' => '01:00', 'status' => 'pending']);
        $this->app['auth']->forgetGuards();

        // The HOD edits that employee's row on the web: refused.
        Auth::guard('resort-admin')->setUser(ResortAdmin::where('email', 'hod.housekeeping@demo.thewisdom.ai')->firstOrFail());
        try {
            $row->fresh()->update(['CheckingOutTime' => '19:00']);
            $this->fail('HOD edit of a locked day was allowed');
        } catch (AttendancePeriodLockedException $e) {
            $this->assertStringContainsString('sent for approval or locked', $e->getMessage());
        }
        $this->assertSame('18:00', $row->fresh()->CheckingOutTime);
        $this->app['auth']->forgetGuards();
    }

    // ── 2. information update: instant vs HR approval ───────────────────

    public function test_phone_applies_now_and_a_name_change_waits_for_hr_with_only_the_changed_field()
    {
        $me = $this->emp('employee');
        $admin = ResortAdmin::findOrFail($me->Admin_Parent_id);
        $this->app['auth']->forgetGuards();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        Passport::actingAs($admin, [], 'api');

        $this->postJson('api/resort/profile-personal-update', ['first_name' => $admin->first_name, 'last_name' => 'Newname', 'personal_phone' => '+960 7650001'])
            ->assertOk()->assertJson(['status' => true]);
        $this->assertSame('+9607650001', $admin->fresh()->personal_phone);
        $this->assertSame($admin->last_name, $admin->fresh()->last_name);
        $req = DB::table('employee_info_update_request')->where('employee_id', $me->id)->latest('id')->first();
        $this->assertSame(['last_name' => 'Newname'], json_decode($req->info_payload, true));

        // Nothing sensitive changed: no request, no HR ping.
        $before = DB::table('employee_info_update_request')->where('employee_id', $me->id)->count();
        $this->postJson('api/resort/profile-personal-update', ['first_name' => $admin->first_name, 'last_name' => $admin->last_name, 'personal_phone' => '+960 7650002'])
            ->assertOk()->assertJson(['status' => true, 'message' => 'Profile updated successfully.']);
        $this->assertSame($before, DB::table('employee_info_update_request')->where('employee_id', $me->id)->count());
        $this->assertSame('+9607650002', $admin->fresh()->personal_phone);
    }

    // ── 3. promotion letter on the effective date ──────────────────────

    public function test_promotion_letter_is_emailed_when_the_promotion_takes_effect()
    {
        $emp = $this->emp('employee');
        $newPosition =ResortPosition::where('resort_id', $this->resortId)->where('id', '!=', $emp->Position_id)->orderBy('id')->firstOrFail();
        DB::table('probation_letter_templates')->insert(['resort_id' => $this->resortId, 'type' => 'promotion', 'subject' => 'Promotion Letter',
            'content' => '<p>Dear {{employee_name}}, you are promoted to {{new_position}} from {{effective_date}}.</p>', 'placeholers' => '[]',
            'created_at' => now(), 'updated_at' => now()]);
        $id = DB::table('employee_promotions')->insertGetId(['resort_id' => $this->resortId, 'employee_id' => $emp->id,
            'current_position_id' => $emp->Position_id, 'new_position_id' => $newPosition->id, 'effective_date' => now()->toDateString(),
            'status' => 'Approved', 'letter_dispatched' => 'No', 'created_by' => 0, 'modified_by' => 0, 'created_at' => now(), 'updated_at' => now()]);

        PromotionController::dispatchEffectiveDateNotifications(EmployeePromotion::findOrFail($id));

        Mail::assertSent(PromotionLetterMail::class, fn ($m) => (int) $m->promotion->id === $id && $m->type === 'promotion');
        $this->assertSame('Yes', EmployeePromotion::find($id)->letter_dispatched);
        $this->assertNotNull(EmployeePromotion::find($id)->effective_day_notified_at);
    }

    public function test_promotion_letter_stays_undispatched_when_the_mail_fails()
    {
        $emp = $this->emp('employee');
        $newPosition = ResortPosition::where('resort_id', $this->resortId)->where('id', '!=', $emp->Position_id)->orderBy('id')->firstOrFail();
        DB::table('probation_letter_templates')->insert(['resort_id' => $this->resortId, 'type' => 'promotion', 'subject' => 'Promotion Letter',
            'content' => '<p>Dear {{employee_name}}.</p>', 'placeholers' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        $id = DB::table('employee_promotions')->insertGetId(['resort_id' => $this->resortId, 'employee_id' => $emp->id,
            'current_position_id' => $emp->Position_id, 'new_position_id' => $newPosition->id, 'effective_date' => now()->toDateString(),
            'status' => 'Approved', 'letter_dispatched' => 'No', 'created_by' => 0, 'modified_by' => 0, 'created_at' => now(), 'updated_at' => now()]);
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP down'));

        PromotionController::dispatchEffectiveDateNotifications(EmployeePromotion::findOrFail($id));

        $this->assertSame('No', EmployeePromotion::find($id)->letter_dispatched);
        $this->assertNotNull(EmployeePromotion::find($id)->effective_day_notified_at);   // the day-of notices still went
    }

    // ── 5. scheduled announcement publishes and notifies ───────────────

    public function test_scheduled_announcement_is_published_and_notifies_the_employee()
    {
        $emp = $this->emp('employee');
        $catId = DB::table('announcement_category')->insertGetId(['resort_id' => $this->resortId, 'name' => 'Work Anniversary', 'created_by' => 0, 'modified_by' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $id = DB::table('announcement')->insertGetId(['resort_id' => $this->resortId, 'title' => $catId, 'employee_id' => $emp->id, 'message' => 'Five years!',
            'published_date' => now()->subMinute(), 'status' => 'Scheduled', 'archived' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $later = DB::table('announcement')->insertGetId(['resort_id' => $this->resortId, 'title' => $catId, 'employee_id' => $emp->id, 'message' => 'Later',
            'published_date' => now()->addDay(), 'status' => 'Scheduled', 'archived' => 0, 'created_at' => now(), 'updated_at' => now()]);
        // Only this resort's announcements: other resorts' due ones would push to real devices.
        DB::table('announcement')->where('status', 'Scheduled')->where('resort_id', '!=', $this->resortId)->update(['archived' => 1]);

        $this->artisan('announcements:publish-scheduled')->assertExitCode(0);

        $this->assertSame('Published', DB::table('announcement')->where('id', $id)->value('status'));
        $this->assertSame('Scheduled', DB::table('announcement')->where('id', $later)->value('status'));
        Event::assertDispatched(\App\Events\ResortNotificationEvent::class);
    }

    public function test_editing_a_published_announcement_does_not_notify_again()
    {
        $emp = $this->emp('employee');
        $catId = DB::table('announcement_category')->insertGetId(['resort_id' => $this->resortId, 'name' => 'Work Anniversary', 'created_by' => 0, 'modified_by' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $id = DB::table('announcement')->insertGetId(['resort_id' => $this->resortId, 'title' => $catId, 'employee_id' => $emp->id, 'message' => 'Five years!',
            'published_date' => now()->subDay(), 'status' => 'Published', 'archived' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $rows = fn () => DB::table('resort_notifications')->where('resort_id', $this->resortId)->where('module', 'People - Announcement')->count();
        $before = $rows();

        $this->as('hr')->postJson(route('people.announcements.update', base64_encode($id)), ['announcement_title' => $catId,
            'employee_name' => $emp->id, 'congratulatory_message' => 'Five wonderful years!', 'action_type' => 'Published'])
            ->assertOk()->assertJson(['success' => true]);

        $this->assertSame('Five wonderful years!', DB::table('announcement')->where('id', $id)->value('message'));
        $this->assertSame($before, $rows());
        Event::assertNotDispatched(\App\Events\ResortNotificationEvent::class);
    }

    // ── 6. support ticket carries the Wisdom AI transcript ─────────────

    public function test_support_ticket_attaches_the_earlier_wisdom_chat_with_role_and_resort()
    {
        DB::table('resorts')->where('id', $this->resortId)->update(['Support_SLA' => '24/7 support']);
        $category = DB::table('support_categories')->where('status', 'active')->value('id');
        $history = [['role' => 'user', 'content' => 'How many staff are on leave?'], ['role' => 'assistant', 'content' => 'Three people are on leave today.', 'lookups' => 'query_data {...}']];

        $this->as('hr')->withSession([WisdomChatController::SESSION_KEY => $history])
            ->postJson(route('support.store'), ['category' => $category, 'subject' => 'Leave report wrong', 'description' => 'Numbers look off', 'share_ai_chat' => 1])
            ->assertOk()->assertJson(['success' => true]);

        $transcript = DB::table('support')->where('resort_id', $this->resortId)->latest('id')->value('ai_transcript');
        $this->assertStringContainsString('Role: ', $transcript);
        $this->assertStringContainsString('Resort: ', $transcript);
        $this->assertStringContainsString('User: How many staff are on leave?', $transcript);
        $this->assertStringContainsString('Wisdom AI: Three people are on leave today.', $transcript);
        $this->assertStringNotContainsString('query_data', $transcript);   // lookups never leave the session

        $this->as('hr')->postJson(route('support.store'), ['category' => $category, 'subject' => 'No chat', 'description' => 'x'])->assertOk();
        $this->assertNull(DB::table('support')->where('resort_id', $this->resortId)->latest('id')->value('ai_transcript'));

        // A chat in the session but the box not ticked: nothing is shared (opt-in).
        $this->as('hr')->withSession([WisdomChatController::SESSION_KEY => $history])
            ->postJson(route('support.store'), ['category' => $category, 'subject' => 'Chat not shared', 'description' => 'x'])->assertOk();
        $this->assertNull(DB::table('support')->where('resort_id', $this->resortId)->latest('id')->value('ai_transcript'));
    }
}

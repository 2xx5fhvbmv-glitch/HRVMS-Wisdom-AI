<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Helpers\StorageHelper;
use App\Mail\StoredFileMail;
use App\Models\Compliance;
use App\Models\Employee;
use App\Models\EmployeeOvertime;
use App\Models\FilemangementSystem;
use App\Models\ResortAdmin;
use App\Services\Billing\Billing;
use App\Services\Calendar\CalendarSync;
use App\Services\Policy\PolicyResolver;
use App\Services\Reports\ReportDistribution;
use App\Services\Support\HrTickets;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/**
 * Wave B (Phase 2 module gaps): compliance snooze/resolve/audit + rule policies, file subfolders + server downloads
 * with inherited shares, stored calendar + RSVP, scheduled report distribution, HR tickets + SLA, manager OT approval
 * and roster leave warnings, leave travel requests, billing invoices + reminders.
 */
class WaveBModulesBillingTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();   // Storage::fake on the configured disk, Http::fake
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Mail::fake();
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);
        config(['services.ai_report.url' => null]);
    }

    private function asAdmin(ResortAdmin $admin): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        return $this->actingAs($admin, 'resort-admin');
    }

    private function api(string $login): void
    {
        $this->app['auth']->forgetGuards();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        Passport::actingAs(ResortAdmin::where('email', "{$login}@demo.thewisdom.ai")->firstOrFail(), [], 'api');
    }

    /** A plain staff member (not HR, not a manager) other than the given employee. */
    private function otherStaff(Employee $not): Employee
    {
        $hrIds = Common::getResortHrEmployeeIds($this->resortId);
        return Employee::where('resort_id', $this->resortId)->where('id', '!=', $not->id)->whereNotIn('id', $hrIds)
            ->whereIn('rank', [5, 6])->where('Dept_id', '!=', $not->Dept_id)->whereNotNull('Admin_Parent_id')->firstOrFail();
    }

    public function test_compliance_rule_thresholds_are_policies_with_todays_values()
    {
        $this->assertEquals(48, PolicyResolver::get('compliance.weekly_hours_limit', null, null, $this->resortId));
        $this->assertEquals(3, PolicyResolver::get('compliance.max_probation_months', null, null, $this->resortId));
        $this->assertEquals(48, PolicyResolver::get('compliance.ministry_notify_hours', null, null, $this->resortId));
        $this->assertEquals(50, PolicyResolver::get('compliance.senior_hr_min_headcount', null, null, $this->resortId));
        $this->assertArrayHasKey('compliance:run-nightly', \Artisan::all());
    }

    public function test_compliance_snooze_and_resolve_are_audited_and_hidden()
    {
        $employee = $this->emp('employee');
        $row = Compliance::create(['resort_id' => $this->resortId, 'employee_id' => $employee->id, 'module_name' => 'People',
            'compliance_breached_name' => 'TIN Requirement', 'description' => 'No TIN', 'reported_on' => now(), 'status' => 'Breached',
            'Dismissal_status' => 'Pending']);
        $id = base64_encode((string) $row->id);

        // Reason is required; a plain employee may not act.
        $this->as('employee')->postJson(route('people.compliances.snooze', $id), ['days' => 7, 'reason' => 'x'])->assertStatus(403);
        $this->as('hr')->postJson(route('people.compliances.snooze', $id), ['days' => 7])->assertStatus(422);
        $this->as('hr')->postJson(route('people.compliances.snooze', $id), ['days' => 7, 'reason' => 'Waiting for MIRA'])->assertOk();
        $this->assertNotNull($row->fresh()->snoozed_until);
        $this->assertFalse(Compliance::whereKey($row->id)->notSnoozed()->exists());

        $this->as('hr')->postJson(route('people.compliances.resolve', $id), ['reason' => 'TIN entered'])->assertOk();
        $this->assertSame('Resolved', $row->fresh()->Dismissal_status);

        $events = $this->as('hr')->getJson(route('people.compliance.events', $row->id))->assertOk()->json('data');
        $this->assertSame(['resolved', 'snoozed'], array_column($events, 'action'));
        $this->assertSame('TIN entered', $events[0]['reason']);
        $this->assertSame((int) $this->emp('hr')->Admin_Parent_id, (int) DB::table('compliance_events')->where('compliance_id', $row->id)->value('acted_by'));
    }

    public function test_new_employee_gets_the_full_standard_subfolder_tree()
    {
        $this->as('hr');
        $new = $this->emp('employee')->replicate();
        $new->Emp_id = 'DMXWB' . random_int(1000, 9999);
        $new->save();
        $rootId = DB::table('filemangement_systems')->where('resort_id', $this->resortId)->where('Folder_Name', $new->Emp_id)->where('UnderON', 0)->value('id');
        $this->assertNotNull($rootId);
        $names = DB::table('filemangement_systems')->where('UnderON', $rootId)->pluck('Folder_Name')->all();
        $this->assertEqualsCanonicalizing(FilemangementSystem::STANDARD_EMPLOYEE_SUBFOLDERS, $names);
    }

    public function test_download_is_served_logged_and_follows_folder_shares()
    {
        $owner = $this->emp('employee');
        $viewer = $this->otherStaff($owner);
        $rootId = DB::table('filemangement_systems')->where('resort_id', $this->resortId)->where('Folder_Name', $owner->Emp_id)->where('UnderON', 0)->value('id')
            ?: DB::table('filemangement_systems')->insertGetId(['resort_id' => $this->resortId, 'Folder_unique_id' => Str::random(10), 'UnderON' => 0,
                'Folder_Name' => $owner->Emp_id, 'Folder_Type' => 'categorized', 'created_at' => now(), 'updated_at' => now()]);
        $subId = DB::table('filemangement_systems')->insertGetId(['resort_id' => $this->resortId, 'Folder_unique_id' => Str::random(10), 'UnderON' => $rootId,
            'Folder_Name' => 'WaveB', 'Folder_Type' => 'categorized', 'created_at' => now(), 'updated_at' => now()]);
        $path = 'wave-b-test/' . Str::random(6) . '.txt';
        StorageHelper::put($path, 'hello file');
        $fileId = DB::table('child_file_management')->insertGetId(['resort_id' => $this->resortId, 'Parent_File_ID' => $subId, 'File_Name' => 'note.txt',
            'File_Type' => 'txt', 'File_Size' => 0.01, 'File_Path' => $path, 'File_Extension' => 'txt', 'unique_id' => $u = Str::random(10),
            'created_at' => now(), 'updated_at' => now()]);

        // The owner (own employee folder) downloads it; the download is logged server-side.
        $res = $this->as('employee')->get(route('FileManage.download', $u))->assertOk();
        $this->assertSame('hello file', $res->streamedContent());
        $this->assertSame(1, DB::table('file_download_logs')->where('file_id', $fileId)->where('downloaded_by', $owner->Admin_Parent_id)->count());

        // Someone else may not — until the PARENT folder is shared with them (inheritance).
        $viewerAdmin = ResortAdmin::findOrFail($viewer->Admin_Parent_id);
        $this->asAdmin($viewerAdmin)->get(route('FileManage.download', $u))->assertStatus(403);
        $shareId = DB::table('file_shares')->insertGetId(['shareable_type' => 'folder', 'shareable_id' => $rootId, 'share_mode' => 'internal',
            'scope_type' => 'employees', 'shared_by' => $owner->Admin_Parent_id, 'resort_id' => $this->resortId, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('file_share_employees')->insert(['share_id' => $shareId, 'employee_id' => $viewer->id]);
        $this->asAdmin($viewerAdmin)->get(route('FileManage.download', $u))->assertOk();
    }

    public function test_calendar_stores_events_and_takes_rsvp()
    {
        $hr = $this->emp('hr');
        $guest = $this->emp('employee');
        $outsider = $this->otherStaff($guest);
        DB::table('resortholidays')->insert(['resort_id' => $this->resortId, 'PublicHolidaydate' => now()->addDays(3)->toDateString(),
            'PublicHolidayName' => 'Wave B Day', 'HolidayId' => '0', 'created_at' => now(), 'updated_at' => now()]);
        $eventId = DB::table('events')->insertGetId(['resort_id' => $this->resortId, 'title' => 'Town hall', 'date' => now()->addDays(5)->toDateString(),
            'time' => '10:00', 'reminder_days' => 1, 'events_for' => 'employee', 'status' => 'accept', 'created_by' => $hr->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('child_events')->insert(['event_id' => $eventId, 'resort_id' => $this->resortId, 'employee_id' => $guest->id, 'created_at' => now(), 'updated_at' => now()]);

        CalendarSync::syncResort($this->resortId, now()->subDay(), now()->addDays(30));
        CalendarSync::syncResort($this->resortId, now()->subDay(), now()->addDays(30));   // idempotent
        $this->assertSame(1, DB::table('calendar_events')->where('resort_id', $this->resortId)->where('source_type', 'holiday')->where('title', 'Wave B Day')->count());

        $q = ['start' => now()->toDateString(), 'end' => now()->addDays(10)->toDateString()];
        $events = $this->as('employee')->getJson(route('resort.calendar.events', $q))->assertOk()->json();
        $this->assertContains('Wave B Day', array_column($events, 'title'));
        $this->assertContains($eventId, array_column($events, 'event_id'));

        $this->as('employee')->postJson(route('resort.calendar.rsvp', $eventId), ['status' => 'accepted'])->assertOk();
        $this->assertSame('accepted', DB::table('child_events')->where('event_id', $eventId)->where('employee_id', $guest->id)->value('rsvp_status'));
        $this->assertSame(1, DB::table('resort_notifications')->where('user_id', $hr->id)->where('request_id', $eventId)->where('page_id', 'calendar-event')->count());

        $this->asAdmin(ResortAdmin::findOrFail($outsider->Admin_Parent_id))->postJson(route('resort.calendar.rsvp', $eventId), ['status' => 'accepted'])->assertStatus(404);
        $this->api('employee');
        $this->postJson("/api/calendar/event/{$eventId}/rsvp", ['status' => 'declined'])->assertOk();
        $this->assertSame('declined', DB::table('child_events')->where('event_id', $eventId)->where('employee_id', $guest->id)->value('rsvp_status'));
    }

    public function test_scheduled_report_runs_archives_and_emails_resort_recipients_only()
    {
        $hr = $this->emp('hr');
        $this->as('hr')->post(route('resort.report.schedules.store'), ['report_group' => 'employee', 'report_key' => 'active', 'format' => 'csv',
            'frequency' => 'weekly', 'emails' => 'outsider@example.com'])->assertSessionHasErrors('emails');
        $this->as('hr')->post(route('resort.report.schedules.store'), ['report_group' => 'nope', 'report_key' => 'active', 'format' => 'csv',
            'frequency' => 'weekly', 'employee_ids' => [$hr->id]])->assertSessionHasErrors('report_group');
        $this->as('hr')->post(route('resort.report.schedules.store'), ['report_group' => 'employee', 'report_key' => 'active', 'format' => 'csv',
            'frequency' => 'weekly', 'employee_ids' => [$hr->id, $this->emp('employee')->id]])->assertRedirect();
        $schedule = DB::table('report_schedules')->where('resort_id', $this->resortId)->latest('id')->first();
        $this->assertNotNull($schedule->next_run_at);

        DB::table('report_schedules')->where('id', $schedule->id)->update(['next_run_at' => now()->subMinute()]);
        $this->artisan('reports:distribute')->assertExitCode(0);
        $run = DB::table('report_runs')->where('report_schedule_id', $schedule->id)->first();
        $this->assertSame('done', $run->status, (string) $run->error);
        $this->assertSame(2, (int) $run->recipient_count);
        $this->assertTrue(StorageHelper::exists($run->file_path));
        Mail::assertQueued(StoredFileMail::class, 2);
        $this->assertTrue(now()->lt(DB::table('report_schedules')->where('id', $schedule->id)->value('next_run_at')));

        $this->as('hr')->get(route('resort.report.schedules.download', $run->id))->assertOk();
        $this->assertContains($this->as('employee')->get(route('resort.report.schedules.download', $run->id))->status(), [403, 404]);
    }

    public function test_hr_ticket_flow_and_sla_reminds_once()
    {
        $employee = $this->emp('employee');
        $this->api('employee');
        $id = $this->postJson('/api/hr-tickets', ['subject' => 'Payslip missing', 'description' => 'November payslip', 'category' => 'Payroll'])
            ->assertCreated()->json('data.id');
        $ticket = DB::table('hr_tickets')->find($id);
        $this->assertSame(24.0, round(now()->diffInMinutes($ticket->response_due_at, true) / 60));

        // Another employee cannot see it; HR sees it on the web.
        $this->asAdmin(ResortAdmin::findOrFail($this->otherStaff($employee)->Admin_Parent_id))->post(route('resort.hr_tickets.reply', $id), ['body' => 'x'])->assertStatus(404);

        $this->travel(25)->hours();
        $this->artisan('hr-tickets:sla')->assertExitCode(0);
        $this->artisan('hr-tickets:sla')->assertExitCode(0);
        $hrIds = Common::getResortHrEmployeeIds($this->resortId);
        $this->assertSame(count($hrIds), DB::table('resort_notifications')->where('request_id', $id)->where('page_id', 'hr-ticket')
            ->where('message', 'like', '%past its response time%')->count());

        $this->as('hr')->post(route('resort.hr_tickets.reply', $id), ['body' => 'Sent again'])->assertRedirect();
        $ticket = DB::table('hr_tickets')->find($id);
        $this->assertSame('answered', $ticket->status);
        $this->assertNotNull($ticket->first_response_at);
        $this->as('hr')->post(route('resort.hr_tickets.resolve', $id))->assertRedirect();
        $this->assertSame('resolved', DB::table('hr_tickets')->where('id', $id)->value('status'));
    }

    public function test_manager_marked_overtime_waits_for_approval()
    {
        $employee = $this->emp('employee');
        $shiftId = DB::table('shift_settings')->insertGetId(['resort_id' => $this->resortId, 'ShiftName' => 'Day', 'StartTime' => '08:00', 'EndTime' => '17:00', 'created_at' => now(), 'updated_at' => now()]);
        $pa = \App\Models\ParentAttendace::create(['Emp_id' => $employee->id, 'date' => now()->toDateString(), 'resort_id' => $this->resortId,
            'Shift_id' => $shiftId, 'CheckingTime' => '08:00', 'CheckingOutTime' => '17:00', 'Status' => 'Present', 'CheckInCheckOut_Type' => 'Manual']);

        Common::submitManagerOvertime($pa, 1.5, $this->emp('hr')->Admin_Parent_id);
        $entry = EmployeeOvertime::where('parent_attendance_id', $pa->id)->firstOrFail();
        $this->assertSame(['pending', '01:30', '17:00', '18:30'], [$entry->status, $entry->total_time, $entry->start_time, $entry->end_time]);
        $this->assertNull($pa->fresh()->OTStatus);   // not paid until approved

        Common::submitManagerOvertime($pa, 2, $this->emp('hr')->Admin_Parent_id);   // re-mark replaces the pending one
        $this->assertSame(1, EmployeeOvertime::where('parent_attendance_id', $pa->id)->count());

        EmployeeOvertime::where('parent_attendance_id', $pa->id)->update(['status' => 'approved']);
        Common::syncAttendanceOvertime($pa->id, $this->emp('hr')->Admin_Parent_id);
        $this->assertSame(['02:00', 'Approved'], [$pa->fresh()->OverTime, $pa->fresh()->OTStatus]);
    }

    public function test_manager_mark_tops_up_checkout_overtime_instead_of_adding_to_it()
    {
        $employee = $this->emp('employee');
        $shiftId = DB::table('shift_settings')->insertGetId(['resort_id' => $this->resortId, 'ShiftName' => 'Day', 'StartTime' => '08:00', 'EndTime' => '17:00', 'created_at' => now(), 'updated_at' => now()]);
        $pa = \App\Models\ParentAttendace::create(['Emp_id' => $employee->id, 'date' => now()->toDateString(), 'resort_id' => $this->resortId,
            'Shift_id' => $shiftId, 'CheckingTime' => '08:00', 'CheckingOutTime' => '18:00', 'Status' => 'Present', 'CheckInCheckOut_Type' => 'Manual']);
        // 1h logged at a late checkout.
        Common::createOvertimeEntries($this->resortId, $employee->id, $shiftId, null, $pa->id, now()->toDateString(),
            [['start_time' => '17:00', 'end_time' => '18:00', 'total_time' => '01:00', 'overtime_type' => 'after_shift']]);

        // The manager marks 2h for the day: only the extra hour becomes a manager entry.
        Common::submitManagerOvertime($pa, 2, $this->emp('hr')->Admin_Parent_id);
        $manager = EmployeeOvertime::where('parent_attendance_id', $pa->id)->where('notes', Common::MANAGER_OT_NOTE)->firstOrFail();
        $this->assertSame(['01:00', '18:00', '19:00'], [$manager->total_time, $manager->start_time, $manager->end_time]);

        EmployeeOvertime::where('parent_attendance_id', $pa->id)->update(['status' => 'approved']);
        Common::syncAttendanceOvertime($pa->id, $this->emp('hr')->Admin_Parent_id);
        $this->assertSame(['02:00', 'Approved'], [$pa->fresh()->OverTime, $pa->fresh()->OTStatus]);   // 2h payable, not 3h

        // Marking no more than what is already logged creates no manager entry.
        EmployeeOvertime::where('id', $manager->id)->delete();
        Common::submitManagerOvertime($pa, 1, $this->emp('hr')->Admin_Parent_id);
        $this->assertFalse(EmployeeOvertime::where('parent_attendance_id', $pa->id)->where('notes', Common::MANAGER_OT_NOTE)->exists());

        // An APPROVED manager entry counts too: approved manager 1h alone, re-mark 2h → new manager entry 01:00 only.
        EmployeeOvertime::where('parent_attendance_id', $pa->id)->delete();
        Common::submitManagerOvertime($pa, 1, $this->emp('hr')->Admin_Parent_id);
        EmployeeOvertime::where('parent_attendance_id', $pa->id)->update(['status' => 'approved']);
        Common::submitManagerOvertime($pa, 2, $this->emp('hr')->Admin_Parent_id);
        $pending = EmployeeOvertime::where('parent_attendance_id', $pa->id)->where('notes', Common::MANAGER_OT_NOTE)->where('status', 'pending')->get();
        $this->assertSame(['01:00'], $pending->pluck('total_time')->all());
        EmployeeOvertime::where('parent_attendance_id', $pa->id)->update(['status' => 'approved']);
        Common::syncAttendanceOvertime($pa->id, $this->emp('hr')->Admin_Parent_id);
        $this->assertSame('02:00', $pa->fresh()->OverTime);
    }

    public function test_roster_leave_warnings_cover_pending_and_approved_leave()
    {
        $employee = $this->emp('employee');
        $cat = DB::table('leave_categories')->where('resort_id', $this->resortId)->value('id');
        foreach (['Pending' => 10, 'Approved' => 20, 'Rejected' => 30] as $status => $offset) {
            DB::table('employees_leaves')->insert(['resort_id' => $this->resortId, 'emp_id' => $employee->id, 'leave_category_id' => $cat,
                'from_date' => now()->addDays($offset)->toDateString(), 'to_date' => now()->addDays($offset + 1)->toDateString(), 'total_days' => 2,
                'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        }
        $w = Common::rosterLeaveWarnings($this->resortId, [$employee->id], now()->addDays(5)->toDateString(), now()->addDays(40)->toDateString());
        $this->assertCount(2, $w);
        $this->assertStringContainsString('pending', $w[0]);
        $this->assertStringContainsString('approved', $w[1]);
    }

    public function test_leave_travel_request_typed_and_booked_by_hr()
    {
        $employee = $this->emp('employee');
        $this->api('employee');
        $this->postJson('/api/leave/travel-requests', ['kind' => 'transfer', 'direction' => 'departure', 'travel_date' => now()->addDays(7)->toDateString()])
            ->assertStatus(422);   // transfer needs its type
        $id = $this->postJson('/api/leave/travel-requests', ['kind' => 'transfer', 'transfer_type' => 'seaplane', 'direction' => 'departure',
            'travel_date' => now()->addDays(7)->toDateString()])->assertCreated()->json('data.id');

        $this->as('employee')->post(route('leave.travel_requests.decide', $id), ['status' => 'booked'])->assertStatus(403);
        $this->as('hr')->post(route('leave.travel_requests.decide', $id), ['status' => 'booked', 'booking_reference' => 'TMA123'])->assertRedirect();
        $row = DB::table('leave_travel_requests')->find($id);
        $this->assertSame(['booked', 'TMA123', 'seaplane'], [$row->status, $row->booking_reference, $row->transfer_type]);
        $this->assertSame(1, DB::table('resort_notifications')->where('user_id', $employee->id)->where('request_id', $id)->where('page_id', 'leave-travel-request')->count());

        $this->as('employee')->getJson(route('leave.travel_requests.employee', $employee->id))->assertOk()->assertJsonPath('data.0.booking_reference', 'TMA123');
    }

    public function test_billing_invoice_per_headcount_and_module_with_weekly_reminders()
    {
        DB::table('subscriptions')->insert(['resort_id' => $this->resortId, 'price_per_employee' => 4, 'price_per_module' => 10, 'currency' => 'USD',
            'payment_terms_days' => 0, 'billing_email' => 'billing@example.com', 'created_at' => now(), 'updated_at' => now()]);
        $sub = DB::table('subscriptions')->where('resort_id', $this->resortId)->first();
        $id = Billing::generate($sub, now());
        $this->assertNull(Billing::generate($sub, now()));   // one per month
        $invoice = DB::table('invoices')->find($id);
        $expected = Billing::activeHeadcount($this->resortId) * 4 + count(Billing::enabledModules($this->resortId)) * 10;
        $this->assertEquals($expected, (float) $invoice->total);
        $this->assertEquals((float) $invoice->total, (float) DB::table('invoice_lines')->where('invoice_id', $id)->sum('amount'));

        $this->travel(2)->days();
        $this->assertSame(1, Billing::remindUnpaid());
        $this->assertSame(0, Billing::remindUnpaid());   // at most once a week
        Mail::assertQueued(StoredFileMail::class, fn ($m) => $m->hasTo('billing@example.com'));
        $this->assertTrue(StorageHelper::exists('billing/invoices/' . $this->resortId . '/' . $invoice->number . '.pdf'));

        DB::table('invoices')->where('id', $id)->update(['status' => 'paid']);
        $this->travel(8)->days();
        $this->assertSame(0, Billing::remindUnpaid());
    }
}

<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Models\ResortAdmin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Mobile requests of 1 Dec 2026: hr/due-soon, notification fields + dismiss, FCM data payload. No network. */
class MobileDec1NotificationsTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        // Never reach FCM from a test: no device tokens in this resort.
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);
    }

    private function app_as(string $login): ResortAdmin
    {
        $this->app['auth']->forgetGuards();
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
        $admin = ResortAdmin::where('email', "{$login}@demo.thewisdom.ai")->firstOrFail();
        Passport::actingAs($admin, [], 'api');
        return $admin;
    }

    private function note(int $empId, array $over = []): int
    {
        return DB::table('resort_notifications')->insertGetId($over + [
            'resort_id' => $this->resortId, 'user_id' => $empId, 'module' => 'People', 'type' => 'Profile Update Approved',
            'message' => 'x', 'status' => 'unread', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_due_soon_scope_and_ordering()
    {
        $kitchenDept = $this->emp('hod.kitchen')->Dept_id;
        $cook = DB::table('employees')->where('resort_id', $this->resortId)->where('Dept_id', $kitchenDept)->where('status', 'Active')->value('id');
        $outsider = $this->emp('hod.housekeeping')->id;
        $this->assertNotNull($cook);
        DB::table('employees')->where('id', $cook)->update(['contract_end_date' => now()->addDays(10)->toDateString()]);
        DB::table('employees')->where('id', $outsider)->update(['probation_status' => 'Active', 'probation_end_date' => now()->addDays(3)->toDateString()]);
        DB::table('employees')->where('id', $this->emp('hr')->id)->update(['contract_end_date' => now()->addDays(60)->toDateString()]);   // outside 30 days

        $this->app_as('hr');
        $items = collect($this->getJson('api/hr/due-soon?days=30')->assertOk()->assertJson(['success' => true, 'status' => true])->json('data'));
        $ids = $items->pluck('id')->all();
        $this->assertContains("contract-{$cook}", $ids);
        $this->assertContains("probation-{$outsider}", $ids);
        $this->assertNotContains('contract-' . $this->emp('hr')->id, $ids);
        $this->assertSame($items->pluck('due_date')->sort()->values()->all(), $items->pluck('due_date')->all(), 'nearest first');
        $this->assertSame(count($ids), count(array_unique($ids)), 'one per deadline');
        $p = $items->firstWhere('id', "probation-{$outsider}");
        $this->assertSame(['probation', 'ends', now()->addDays(3)->toDateString()], [$p['kind'], $p['action'], $p['due_date']]);
        $this->assertEquals($this->emp('hod.housekeeping')->Admin_Parent_id, $p['employee']['user_id']);
        $this->assertEquals(['module' => 'probation', 'id' => $outsider], $p['open']);

        $this->app_as('hod.kitchen');
        $ids = collect($this->getJson('api/hr/due-soon?days=30')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains("contract-{$cook}", $ids);
        $this->assertNotContains("probation-{$outsider}", $ids, 'HOD sees own department only');

        $this->app_as('employee');
        $this->getJson('api/hr/due-soon')->assertForbidden();
    }

    public function test_notification_fields_and_30_day_update_filter()
    {
        $me = $this->emp('employee');
        $actor = $this->emp('hr');
        Schema::disableForeignKeyConstraints();
        $leaveId = DB::table('employees_leaves')->insertGetId(['resort_id' => $this->resortId, 'emp_id' => $me->id, 'leave_category_id' => 0,
            'from_date' => now()->toDateString(), 'to_date' => now()->toDateString(), 'total_days' => 1, 'duration' => 'Full', 'reason' => 't', 'status' => 'Pending']);
        Schema::enableForeignKeyConstraints();

        $approval = $this->note($me->id, ['module' => 'Leave', 'type' => 'Leave Request', 'page_id' => 'leave-pending-approval', 'request_id' => $leaveId, 'created_by' => $actor->Admin_Parent_id]);
        $reminder = $this->note($me->id, ['module' => 'Visa', 'type' => 'Visa Expiry Reminder', 'message' => 'Your Visa expires on 01/01/2027 (29 days remaining). Please action it.']);
        $oldUpdate = $this->note($me->id, ['created_at' => now()->subDays(31), 'updated_at' => now()->subDays(31)]);
        $oldApproval = $this->note($me->id, ['module' => 'Leave', 'type' => 'Leave Approval Required', 'created_at' => now()->subDays(31)]);

        $this->app_as('employee');
        $rows = collect($this->getJson('api/notification/employee-in-app-notification')->assertOk()->json('notification_data'))->keyBy('id');

        $a = $rows[$approval];
        $this->assertSame('approval', $a['category']);
        $this->assertEquals(['module' => 'leave', 'id' => $leaveId], $a['record']);
        $this->assertFalse($a['resolved']);
        $this->assertEquals($actor->Admin_Parent_id, $a['actor']['user_id']);
        $this->assertArrayHasKey('gender', $a['actor']);
        $this->assertArrayHasKey('profile_picture', $a['actor']);

        $r = $rows[$reminder];
        $this->assertSame('deadline', $r['category']);
        $this->assertSame(now()->addDays(29)->toDateString(), $r['due_date']);
        $this->assertNull($r['record']);

        $this->assertFalse($rows->has($oldUpdate), 'updates older than 30 days drop out');
        $this->assertTrue($rows->has($oldApproval), 'only updates expire');

        DB::table('employees_leaves')->where('id', $leaveId)->update(['status' => 'Approved']);
        $this->app_as('employee');
        $rows = collect($this->getJson('api/notification/active-list')->assertOk()->json('notification_data'))->keyBy('id');
        $this->assertTrue($rows[$approval]['resolved']);
    }

    public function test_dismiss_own_only()
    {
        $mine = $this->note($this->emp('employee')->id);
        $theirs = $this->note($this->emp('supervisor')->id);

        $this->app_as('employee');
        $this->postJson("api/notifications/{$theirs}/dismiss")->assertNotFound();
        $this->assertSame('unread', DB::table('resort_notifications')->where('id', $theirs)->value('status'));

        $this->postJson("api/notifications/{$mine}/dismiss")->assertOk()->assertJson(['success' => true, 'status' => true]);
        $this->assertSame('deleted', DB::table('resort_notifications')->where('id', $mine)->value('status'));
        $ids = collect($this->getJson('api/notification/employee-in-app-notification')->json('notification_data') ?? [])->pluck('id')->all();
        $this->assertNotContains($mine, $ids);
    }

    public function test_push_data_payload_is_all_strings()
    {
        $data = Common::fcmDataPayload(
            ['title' => 'T', 'module' => 'Chat', 'body' => 'B', 'status' => null, 'sound' => null, 'type' => null, 'channel_id' => null],
            ['notification_id' => 15, 'category' => 'update', 'type' => 'group', 'type_id' => 3, 'sender_id' => 250, 'sender_name' => 'Fatima', 'message_id' => 99, 'attachment_name' => 'a.pdf', 'attachment_size' => 1024, 'flag' => true, 'list' => [1]]
        );
        foreach ($data as $k => $v) {
            $this->assertIsString($v, "data.$k must be a string");
        }
        $this->assertSame(['15', 'group', '1024', 'true', '[1]', ''], [$data['notification_id'], $data['type'], $data['attachment_size'], $data['flag'], $data['list'], $data['status']]);
    }

    public function test_dead_fcm_token_detection_and_category_mapping()
    {
        $this->assertTrue(Common::isDeadFcmTokenResponse(404, ['error' => ['status' => 'NOT_FOUND', 'message' => 'Requested entity was not found.', 'details' => [['errorCode' => 'UNREGISTERED']]]]));
        $this->assertTrue(Common::isDeadFcmTokenResponse(400, ['error' => ['status' => 'INVALID_ARGUMENT', 'message' => 'The registration token is not a valid FCM registration token']]));
        $this->assertFalse(Common::isDeadFcmTokenResponse(400, ['error' => ['status' => 'INVALID_ARGUMENT', 'message' => "Invalid value at 'message.data[0].value'"]]), 'bad payload is not a dead token');
        $this->assertFalse(Common::isDeadFcmTokenResponse(500, null));

        $this->assertSame('approval', Common::notificationCategory('Boarding Pass', 'boarding-pass-approval-required', 'Boarding Pass Approval Required'));
        $this->assertSame('update', Common::notificationCategory('Leave', 'leave-approved', 'Leave Request'));
        $this->assertSame('approval', Common::notificationCategory('People', 'info-update-request', 'Profile Update Request'));
        $this->assertSame('deadline', Common::notificationCategory('Visa', null, 'Passport Expiry Reminder'));
        $this->assertSame('follow_up', Common::notificationCategory('Incident', null, 'Employee Statement Required'));
        $this->assertSame('update', Common::notificationCategory('Chat', null, 'Request from Ali'));
    }
}

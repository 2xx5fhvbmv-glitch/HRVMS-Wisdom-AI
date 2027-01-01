<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Http\Controllers\API\SOSController;
use App\Models\ResortAdmin;
use App\Models\SOSHistoryModel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** SOS audit (consolidated-issues module 13): C1, C2, H1, H3, H4, M1. Controllers are called directly with the api guard set. */
class SosAuditFixesTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private int $typeId;
    private int $teamId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        Bus::fake();
        Event::fake();
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);

        // The GM is the named SOS approver (rule 1); the employee is on the response team.
        DB::table('sos_approvers')->insert(['resort_id' => $this->resortId, 'employee_id' => $this->emp('gm')->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->typeId = DB::table('sos_emergency_types')->insertGetId(['resort_id' => $this->resortId, 'name' => 'Security', 'description' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $this->teamId = DB::table('sos_teams')->insertGetId(['resort_id' => $this->resortId, 'name' => 'Guards', 'description' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $role = DB::table('sos_role_management')->insertGetId(['resort_id' => $this->resortId, 'name' => 'Responder', 'permission' => '1', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sos_team_members')->insert(['resort_id' => $this->resortId, 'team_id' => $this->teamId, 'emp_id' => $this->emp('employee')->Admin_Parent_id, 'role_id' => $role, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function api(string $login): SOSController
    {
        Auth::guard('api')->setUser(ResortAdmin::where('email', "{$login}@demo.thewisdom.ai")->firstOrFail());
        return new SOSController();
    }

    private function trigger(string $login, string $place): int
    {
        $res = $this->api($login)->SOSStore(new Request(['emergency_id' => $this->typeId, 'latitude' => 4.17, 'longitude' => 73.5, 'location' => $place]));
        $this->assertSame(200, $res->status());
        return $res->getData()->data->id;
    }

    public function test_named_approver_is_used_and_a_pending_alert_never_blocks_another_place(): void
    {
        $this->assertSame([$this->emp('gm')->id], Common::sosApproverIds($this->resortId));
        $this->assertTrue(Common::isSosApprover(ResortAdmin::find($this->emp('gm')->Admin_Parent_id)));

        $first = $this->trigger('employee', 'Kitchen');
        $this->trigger('hr', 'Jetty');                                  // H1: a Pending alert does not block
        $dup = $this->api('employee')->SOSStore(new Request(['emergency_id' => $this->typeId, 'latitude' => 4.17, 'longitude' => 73.5, 'location' => 'Kitchen']));
        $this->assertSame(409, $dup->status());                         // same type, same place = duplicate

        $bad = $this->api('employee')->SOSStore(new Request(['emergency_id' => 999999, 'latitude' => 999, 'longitude' => -500]));
        $this->assertSame(400, $bad->status());                         // M5
        $this->assertNotNull($first);
    }

    public function test_drill_stays_a_drill_closing_needs_a_note_and_a_closed_sos_is_final(): void
    {
        $id = $this->trigger('employee', 'Kitchen');
        $this->api('gm')->handleSOSActionWithTeam(new Request(['action' => 'Drill-Active', 'sos_id' => $id, 'team_id' => [$this->teamId], 'team_message' => 'go']));
        $this->assertTrue((bool) SOSHistoryModel::find($id)->is_drill);

        $act = DB::table('sos_team_member_activity')->where('sos_history_id', $id)->first();
        $this->api('employee')->SOSAcknowledge(new Request(['sos_history_id' => $id, 'team_member_id' => $act->id, 'status' => 'Acknowledged', 'address' => 'a', 'latitude' => 1, 'longitude' => 1]));
        $this->assertSame('In-Progress', SOSHistoryModel::find($id)->status);

        // M1: Unknown employees -> a closing note is required.
        $this->assertSame(422, $this->api('gm')->completeSOSUpdateStatus(new Request(['sos_id' => $id, 'status' => 'Completed']))->status());
        $this->api('gm')->completeSOSUpdateStatus(new Request(['sos_id' => $id, 'status' => 'Completed', 'closing_note' => 'Drill over']));
        $sos = SOSHistoryModel::find($id);
        $this->assertSame('Drill-Completed', $sos->status);             // H4
        $this->assertNotNull($sos->closed_by);

        // H3: a late acknowledgement is refused and does not reopen it.
        DB::table('sos_team_member_activity')->where('id', $act->id)->update(['status' => 'Unacknowledged']);
        $late = $this->api('employee')->SOSAcknowledge(new Request(['sos_history_id' => $id, 'team_member_id' => $act->id, 'status' => 'Acknowledged', 'address' => 'a', 'latitude' => 1, 'longitude' => 1]));
        $this->assertSame('SOS_CLOSED', $late->getData()->code);
        $this->assertSame('Drill-Completed', SOSHistoryModel::find($id)->status);
    }

    public function test_safe_status_refuses_another_organizations_or_a_closed_sos(): void
    {
        $id = $this->trigger('employee', 'Kitchen');
        $foreign = SOSHistoryModel::find($id)->replicate();
        $foreign->resort_id = $this->resortId + 100000;
        $foreign->status = 'Active';
        $foreign->sos_approved_by = $this->emp('gm')->id;
        $foreign->save();

        $res = $this->api('employee')->SOSSafeStatus(new Request(['sos_history_id' => $foreign->id, 'status' => 'Unsafe', 'address' => 'x', 'latitude' => 1, 'longitude' => 1]));
        $this->assertSame(404, $res->status());                         // C1
        $this->assertFalse(DB::table('sos_history_employee_status')->where('sos_history_id', $foreign->id)->exists());

        $pending = $this->api('employee')->SOSSafeStatus(new Request(['sos_history_id' => $id, 'status' => 'Safe', 'address' => 'x', 'latitude' => 1, 'longitude' => 1]));
        $this->assertSame(404, $pending->status());                     // not live yet
    }

    public function test_each_old_sos_address_is_logged_once_a_day_and_still_works(): void
    {
        $file = storage_path('logs/test-old-api-urls-' . uniqid() . '.log');
        config(['logging.channels.old_api_urls.path' => $file]);
        \Illuminate\Support\Facades\Log::forgetChannel('old_api_urls');
        try {
            $this->withoutMiddleware(\App\Http\Middleware\EnsureResortModuleEnabled::class);   // the demo organization has no SOS module
            \Laravel\Passport\Passport::actingAs(ResortAdmin::find($this->emp('gm')->Admin_Parent_id), [], 'api');
            $this->getJson('/api/sos/sos-history-listing')->assertOk();
            $this->assertFileDoesNotExist($file);
            $this->getJson('/api/sos/history-list')->assertOk();
            $this->getJson('/api/sos/history-list')->assertOk();
            $this->getJson('/api/sos/track/' . base64_encode('0'));
            $lines = file($file, FILE_IGNORE_NEW_LINES);
            $this->assertCount(2, $lines);
            $this->assertStringContainsString('GET api/sos/history-list', $lines[0]);
            $this->assertStringContainsString('GET api/sos/track/{sos_id}', $lines[1]);
        } finally {
            @unlink($file);
        }
    }
}

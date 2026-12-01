<?php

namespace Tests\Feature;

use App\Models\ResortAdmin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Mobile asks of 1 Dec 2026 (§6): room-list last_message, message_type/file_size, member department, group created_at/by. */
class MobileDec1ChatTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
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

    private function msg(string $type, int $typeId, int $from, ?string $text, ?string $attachment = null): int
    {
        return DB::table('conversation')->insertGetId(['resort_id' => $this->resortId, 'type' => $type, 'type_id' => $typeId,
            'sender_id' => $from, 'message' => $text, 'attachment' => $attachment, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** An uploaded file the way AWSEmployeeFileUpload records it (File_Size in KB). */
    private function file(string $path, string $name, string $kb): void
    {
        DB::table('child_file_management')->insert(['resort_id' => $this->resortId,
            'Parent_File_ID' => DB::table('filemangement_systems')->where('resort_id', $this->resortId)->value('id'),
            'File_Name' => $name, 'NewFileName' => basename($path), 'File_Type' => 'png', 'File_Size' => $kb, 'File_Path' => $path,
            'File_Extension' => 'png', 'File_Upload_By' => 0, 'File_Upload_Date' => now()->toDateString(), 'File_Upload_Time' => '10:00',
            'File_Upload_IP' => '127.0.0.1', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_room_list_last_message_object_for_an_attachment_only_message()
    {
        [$me, $friend] = [$this->emp('employee')->Admin_Parent_id, $this->emp('supervisor')->Admin_Parent_id];
        $path = 'X/public/categorized/aa/bb/photo1.png';
        $this->file($path, 'holiday.png', '2.00');
        $this->msg('individual', $friend, $me, 'older text');
        $id = $this->msg('individual', $friend, $me, null, $path);
        DB::table('chat_message_read')->insert(['conversation_id' => $id, 'user_id' => $friend, 'status' => 'Read', 'read_at' => now()]);

        $this->app_as('employee');
        $row = collect($this->getJson('api/chat/list')->assertOk()->json('chats'))->firstWhere('id', $friend);
        $this->assertSame('Photo', $row['last_msg']);
        $this->assertSame($id, $row['last_message']['id']);
        $this->assertNull($row['last_message']['text']);
        $this->assertSame('image', $row['last_message']['message_type']);
        $this->assertSame('holiday.png', $row['last_message']['attachment_name']);
        $this->assertSame($me, $row['last_message']['sender_id']);
        $this->assertSame('read', $row['last_message']['read_status']);
        $this->assertNotFalse(\DateTime::createFromFormat(DATE_ATOM, $row['last_message']['created_at']));

        // The other side sees the same message, with no read_status (it isn't theirs).
        $this->app_as('supervisor');
        $row = collect($this->getJson('api/chat/list')->json('chats'))->firstWhere('id', $me);
        $this->assertNull($row['last_message']['read_status']);
    }

    public function test_messages_carry_message_type_and_file_size()
    {
        [$me, $friend] = [$this->emp('employee')->Admin_Parent_id, $this->emp('supervisor')->Admin_Parent_id];
        $this->file('X/public/categorized/aa/bb/p.png', 'p.png', '2.00');
        $text = $this->msg('individual', $friend, $me, 'hello');
        $img = $this->msg('individual', $friend, $me, null, 'X/public/categorized/aa/bb/p.png');
        $doc = $this->msg('individual', $friend, $me, 'see doc', 'X/public/categorized/aa/bb/unknown.pdf');

        $this->app_as('employee');
        $msgs = collect($this->getJson("api/chat/view/individual/{$friend}")->assertOk()->json('messages'))->keyBy('id');
        $this->assertSame('text', $msgs[$text]['message_type']);
        $this->assertNull($msgs[$text]['file_size']);
        $this->assertSame('image', $msgs[$img]['message_type']);
        $this->assertSame(2048, $msgs[$img]['file_size']);
        $this->assertSame('file', $msgs[$doc]['message_type']);
        $this->assertNull($msgs[$doc]['file_size']);   // no file record: size unknown, not a storage call
    }

    public function test_group_list_and_members_carry_created_and_resort_scoped_department()
    {
        $meEmp = $this->emp('hr');
        $friendEmp = $this->emp('hod.kitchen');
        $me = $meEmp->Admin_Parent_id;
        $friend = $friendEmp->Admin_Parent_id;
        $gid = DB::table('chat_group')->insertGetId(['resort_id' => $this->resortId, 'name' => 'Kitchen crew', 'created_by' => $me,
            'created_at' => now(), 'updated_at' => now()]);
        foreach ([$me => 'admin', $friend => 'member'] as $uid => $role) {
            DB::table('chat_group_member')->insert(['chat_group_id' => $gid, 'user_id' => $uid, 'role' => $role, 'joined_at' => now()]);
        }
        $this->msg('group', $gid, $friend, 'hi team');

        $this->app_as('hr');
        $row = collect($this->getJson('api/chat/list')->assertOk()->json('chats'))->where('type', 'group')->firstWhere('id', $gid);
        $this->assertSame($me, $row['created_by']);
        $this->assertNotEmpty($row['created_by_name']);
        $this->assertNotEmpty($row['created_at']);
        $this->assertSame('hi team', $row['last_message']['text']);

        $members = collect($this->getJson("api/chat/view/group/{$gid}")->assertOk()->json('data.members'))->keyBy('id');
        $this->assertSame(DB::table('resort_departments')->where('id', $friendEmp->Dept_id)->value('name'), $members[$friend]['department']);

        // A department id belonging to another resort is never shown.
        $foreignDept = DB::table('resort_departments')->where('resort_id', '!=', $this->resortId)->value('id');
        DB::table('employees')->where('id', $friendEmp->id)->update(['Dept_id' => $foreignDept]);
        $this->app_as('hr');
        $members = collect($this->getJson("api/chat/view/group/{$gid}")->json('data.members'))->keyBy('id');
        $this->assertNull($members[$friend]['department']);
    }
}

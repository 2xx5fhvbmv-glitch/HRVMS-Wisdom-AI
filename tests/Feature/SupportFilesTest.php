<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Helpers\StorageHelper;
use App\Mail\SupportReplyEmail;
use App\Models\Admin;
use App\Models\AdminModulePermission;
use App\Models\AdminRoleModulePermission;
use App\Models\ResortAdmin;
use App\Models\Support;
use App\Models\SupportMessages;
use App\Services\Support\TicketFiles;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/** Support H6 / N2: ticket files live in their own encrypted area; only the owner, HR and the assigned support person open them. */
class SupportFilesTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        Mail::fake();
        Event::fake([\App\Events\NewChatMessage::class]);
        Storage::fake('public');
        DB::table('employees')->where('resort_id', $this->resortId)->update(['device_token' => null]);
    }

    private function pdf(string $name = 'shot.pdf', string $text = 'secret text'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n" . $text);
    }

    private function raise(array $files): Support
    {
        $this->as('employee')->post(route('support.store'), [
            'category' => DB::table('support_categories')->where('status', 'active')->value('id'),
            'subject' => 'Broken page', 'description' => 'See file', 'attachments' => $files,
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonMissingPath('data.attachments');
        return Support::where('resort_id', $this->resortId)->latest('id')->firstOrFail();
    }

    private function agent(string $type = 'sub'): Admin
    {
        $role = DB::table('roles')->insertGetId(['name' => uniqid('sup'), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['view', 'edit', 'create'] as $p) {
            $mp = AdminModulePermission::where('module_id', config('settings.admin_modules.supports'))->where('permission_id', config("settings.permissions.$p"))->value('id');
            $mp && AdminRoleModulePermission::create(['role_id' => $role, 'module_permission_id' => $mp]);
        }
        return Admin::find(DB::table('admins')->insertGetId(['first_name' => 'Sue', 'last_name' => 'Port', 'email' => uniqid('s') . '@wisdom.test', 'password' => Hash::make('Sub#Pass1'),
            'status' => 'active', 'type' => $type, 'role_id' => $role, 'allow_login' => 1, 'two_factor_confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now()]));
    }

    private function console(Admin $admin): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        return $this->actingAs($admin, 'admin')->withHeader('Sec-Fetch-Site', 'same-origin');
    }

    private function link(string $side, Support $t, string $json, int $i = 0): string
    {
        return route($side . '.supports.file', [$t->id, TicketFiles::forView($json)[$i]['key']]);
    }

    public function test_a_ticket_file_is_encrypted_in_the_tickets_own_area_and_only_the_right_people_open_it()
    {
        $folderFiles = DB::table('child_file_management')->count();
        $ticket = $this->raise([$this->pdf()]);

        $stored = json_decode($ticket->attachments, true)[0];
        $this->assertSame(['Filename', 'path'], array_keys($stored));
        $this->assertStringStartsWith("DEMOTEST98/support/{$ticket->id}/", $stored['path']);
        $this->assertStringNotContainsString('secret text', StorageHelper::get($stored['path']));
        $this->assertSame($folderFiles, DB::table('child_file_management')->count(), 'nothing in the employee folder');

        $url = $this->link('resort', $ticket, $ticket->attachments);
        foreach (['employee', 'hr'] as $login) {
            $res = $this->as($login)->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertStringContainsString('secret text', $res->streamedContent());
        }
        $this->as('employee')->get(route('resort.supports.view', base64_encode($ticket->id)))->assertOk()->assertSee($url, false)->assertSee('shot.pdf');

        // Another employee, another organization, nobody signed in, a made-up key.
        $this->as('finance')->get($url)->assertNotFound();
        $other = ResortAdmin::where('resort_id', '!=', $this->resortId)->where('is_master_admin', 1)->where('status', 'active')->first();
        if ($other) {
            $this->flushSession();
            $this->app['auth']->forgetGuards();
            $this->assertNotSame(200, $this->actingAs($other, 'resort-admin')->get($url)->status());
        }
        Support::whereKey($ticket->id)->update(['resort_id' => DB::table('resorts')->where('id', '!=', $this->resortId)->value('id')]);
        $this->as('hr')->get($url)->assertNotFound();
        Support::whereKey($ticket->id)->update(['resort_id' => $this->resortId]);
        $this->as('employee')->get(route('resort.supports.file', [$ticket->id, str_repeat('0', 32)]))->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->assertNotSame(200, $this->get($url)->status());

        // Console: the assigned agent and a super admin, not another agent.
        $agent = $this->agent();
        $adminUrl = $this->link('admin', $ticket, $ticket->attachments);
        $this->console($agent)->get($adminUrl)->assertNotFound();
        Support::whereKey($ticket->id)->update(['assigned_to' => $agent->id]);
        $this->assertStringContainsString('secret text', $this->console($agent)->get($adminUrl)->assertOk()->streamedContent());
        $this->console($agent)->get(route('admin.supports.view', base64_encode($ticket->id)))->assertOk()->assertSee($adminUrl, false);
        $this->console($this->agent())->get($adminUrl)->assertNotFound();
        $this->console($this->agent('super'))->get($adminUrl)->assertOk();
    }

    public function test_reply_and_chat_files_open_on_both_sides_and_the_email_carries_the_replys_own_files()
    {
        $ticket = $this->raise([$this->pdf('first.pdf')]);
        $super = $this->agent('super');
        Support::whereKey($ticket->id)->update(['assigned_to' => $super->id]);

        $this->as('employee')->post(route('resort.support-email.reply'), ['ticket_id' => $ticket->id, 'subject' => 'Re', 'message' => 'more', 'attachments' => [$this->pdf('reply.pdf', 'reply text')]], ['Accept' => 'application/json'])
            ->assertOk()->assertJson(['success' => true]);
        $reply = SupportMessages::where('ticket_id', $ticket->id)->latest('id')->first();
        Mail::assertSent(SupportReplyEmail::class, function ($mail) {
            $mail->build();
            $this->assertCount(1, $mail->rawAttachments);
            $this->assertSame('reply.pdf', $mail->rawAttachments[0]['name']);
            $this->assertStringContainsString('reply text', $mail->rawAttachments[0]['data']);
            return true;
        });
        $this->assertStringContainsString('reply text', $this->console($super)->get($this->link('admin', $ticket, $reply->attachments))->assertOk()->streamedContent());
        $this->console($super)->getJson(route('admin.supports.fetchMessagesJson', base64_encode($ticket->id)))->assertOk()
            ->assertJsonPath('messages.1.attachments.0.name', 'reply.pdf')->assertJsonMissingPath('messages.1.attachments.0.path');

        $this->console($super)->post(route('support.email.reply'), ['ticket_id' => $ticket->id, 'body' => 'answer', 'attachment' => [$this->pdf('answer.pdf', 'answer text')]], ['Accept' => 'application/json'])->assertOk();
        $answer = SupportMessages::where('ticket_id', $ticket->id)->latest('id')->first();
        $this->assertStringContainsString('answer text', $this->as('employee')->get($this->link('resort', $ticket, $answer->attachments))->assertOk()->streamedContent());

        // Chat: several files fit the column, on both sides.
        $files = array_map(fn ($i) => $this->pdf("chat-file-with-a-long-name-$i.pdf", "chat $i"), range(1, 5));
        $sent = $this->as('employee')->post(route('support.chat.sendMessage'), ['support_id' => $ticket->id, 'attachments' => $files], ['Accept' => 'application/json'])->assertOk()->json('message.attachments');
        $this->assertCount(5, $sent);
        $this->assertStringContainsString('chat 5', $this->console($super)->get(route('admin.supports.file', [$ticket->id, $sent[4]['key']]))->assertOk()->streamedContent());
        $this->console($super)->get(route('admin.support.chat', base64_encode($ticket->id)))->assertOk()->assertSee($sent[4]['key']);
        $back = $this->console($super)->post(route('admin.chat.sendMessage'), ['support_id' => $ticket->id, 'message' => 'ok', 'attachments' => [$this->pdf('back.pdf', 'back text')]], ['Accept' => 'application/json'])->assertOk()->json('message.attachments.0');
        $this->assertStringContainsString('back text', $this->as('employee')->get(route('resort.supports.file', [$ticket->id, $back['key']]))->assertOk()->streamedContent());
        $this->as('employee')->get(route('support.chat.system', base64_encode($ticket->id)))->assertOk()->assertSee($back['key']);
        $this->as('employee')->getJson(route('support.chat.fetchMessage', base64_encode($ticket->id)))->assertOk()->assertJsonPath('1.attachment.0.name', 'back.pdf');
    }

    public function test_files_saved_in_the_old_shapes_still_open()
    {
        $ticket = $this->raise([]);
        $employee = $this->emp('employee');
        $up = Common::AWSEmployeeFileUpload($this->resortId, $this->pdf('old.pdf', 'old folder text'), $employee->Emp_id, null, true);
        StorageHelper::put('support_attachments/9/abc/old two.pdf', 'old path text');
        Storage::disk('public')->put('support_attachments/171_old3.html', '<script>old public</script>');
        $json = json_encode([['Filename' => 'old.pdf', 'Child_id' => $up['Chil_file_id']], 'support_attachments/9/abc/old two.pdf', 'support_attachments/171_old3.html']);
        Support::whereKey($ticket->id)->update(['attachments' => $json]);

        $this->as('employee')->get(route('resort.supports.view', base64_encode($ticket->id)))->assertOk()->assertSee('old two.pdf');
        foreach (['old folder text', 'old path text', 'old public'] as $i => $text) {
            $res = $this->as('employee')->get($this->link('resort', $ticket, $json, $i))->assertOk();
            $this->assertStringContainsString($text, $res->streamedContent());
        }
        // Not a type we show in the browser: downloaded, never run as a page.
        $res->assertHeader('Content-Type', 'application/octet-stream');
        $this->assertStringStartsWith('attachment', $res->headers->get('Content-Disposition'));
        // A list cut short by the old column does not break the page.
        $this->assertSame([], TicketFiles::forView('[{"Filename":"cut'));
    }

    public function test_large_empty_and_unknown_files_are_refused_and_nothing_is_saved()
    {
        $post = fn (UploadedFile $f) => $this->as('employee')->post(route('support.store'), [
            'category' => DB::table('support_categories')->where('status', 'active')->value('id'),
            'subject' => 'x', 'description' => 'x', 'attachments' => [$f]], ['Accept' => 'application/json']);
        $before = Support::count();
        $post(UploadedFile::fake()->create('big.pdf', 20481, 'application/pdf'))->assertStatus(422)->assertSee('up to 20 MB');
        $post(UploadedFile::fake()->create('empty.pdf', 0, 'application/pdf'))->assertStatus(422)->assertSee('is empty');
        $post(UploadedFile::fake()->create('page.html', 1, 'text/html'))->assertStatus(422);
        $this->assertSame($before, Support::count());
        $this->assertSame([], StorageHelper::allFiles('DEMOTEST98/support'));
    }
}

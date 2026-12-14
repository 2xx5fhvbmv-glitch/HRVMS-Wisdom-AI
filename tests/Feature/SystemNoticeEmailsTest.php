<?php

namespace Tests\Feature;

use App\Http\Controllers\Resorts\WisdomChatController;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Tests\Concerns\BuildsDemoOrganisation;
use Tests\TestCase;

/**
 * System notices (sign-in email changed, Wisdom AI 80% budget) go out on the shared
 * emails.commonEmail layout with every interpolated value escaped.
 * Mail::fake drops Mail::send('view', ...) calls, so mail goes to the in-memory
 * 'array' transport instead (nothing leaves the machine) and the rendered HTML is read back.
 */
class SystemNoticeEmailsTest extends TestCase
{
    use DatabaseTransactions, BuildsDemoOrganisation;

    private const XSS = '<script>alert(1)</script>';
    private array $rendered = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDemoOrganisation();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        // demo.enabled off: DemoMail would re-address demo-domain / demo-resort mail to the demo inbox.
        config(['mail.default' => 'array', 'demo.enabled' => false]);
        View::composer('emails.commonEmail', fn ($v) => $this->rendered[] = $v->getName());
    }

    private function sent(): array
    {
        return app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->all();
    }

    private function assertOnLayoutAndEscaped(string $to, string $subject): void
    {
        $messages = $this->sent();
        $this->assertCount(1, $messages);
        $mail = $messages[0]->getOriginalMessage();
        $this->assertSame($to, $mail->getTo()[0]->getAddress());
        $this->assertStringStartsWith($subject, $mail->getSubject());
        $this->assertSame(['emails.commonEmail'], $this->rendered);
        $html = (string) $mail->getHtmlBody();
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString(self::XSS, $html);
    }

    public function test_sign_in_email_change_notice_uses_shared_layout_and_escapes_the_actor_name()
    {
        $target = $this->emp('employee');
        $old = $target->resortAdmin->email;
        DB::table('resort_admins')->where('id', $this->emp('hr')->Admin_Parent_id)->update(['first_name' => self::XSS]);

        $this->as('hr');
        $this->postJson(route('employee.update.contacts'), ['employee_id' => $target->id, 'personal_phone' => '7771234', 'email' => 'employee.new@demo.thewisdom.ai'])
            ->assertOk()->assertJson(['success' => true]);

        $this->assertOnLayoutAndEscaped($old, 'Your sign-in email was changed');
        $this->assertStringContainsString('employee.new@demo.thewisdom.ai', (string) $this->sent()[0]->getOriginalMessage()->getHtmlBody());
    }

    public function test_wisdom_budget_warning_uses_shared_layout_and_escapes_the_resort_name()
    {
        config(['services.wisdom_ai.budget_alert_email' => 'owner@example.com']);
        DB::table('wisdom_usage')->where('resort_id', $this->resortId)->delete();
        DB::table('wisdom_usage')->insert(['resort_id' => $this->resortId, 'user_id' => $this->emp('hr')->Admin_Parent_id, 'tier' => 'full', 'ok' => true, 'prompt_tokens' => 1,
            'completion_tokens' => 1, 'cached_tokens' => 0, 'cost' => 0.9, 'tool_calls' => 0, 'duration_ms' => 1, 'created_at' => now()]);

        (new \ReflectionMethod(WisdomChatController::class, 'alertBudget'))
            ->invoke(app(WisdomChatController::class), ['resort_id' => $this->resortId, 'resort_name' => self::XSS], 1.0);

        $this->assertOnLayoutAndEscaped('owner@example.com', 'Wisdom AI budget 80% reached');
        $this->assertStringContainsString('90%', (string) $this->sent()[0]->getOriginalMessage()->getHtmlBody());
    }
}

<?php

namespace Tests\Feature;

use App\Mail\TicketReply;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Tests\TestCase;

/**
 * 管理员回复工单时的邮件通知。
 *
 * 这条链路的价值全在「不该因为发信失败而丢东西」上：答复已经落库，SMTP 挂了
 * 只该少一封信，不该让管理员看到 500 之后重发一遍（于是用户收到两条一样的
 * 回复，或者干脆以为没回成）。
 */
class TicketMailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // 「邮件已配置」是发信的前置条件；没配时系统必须安静地不发。
        Setting::put('mail_host', 'smtp.example.com');
        Setting::put('mail_from_address', 'noreply@example.com');
    }

    public function test_a_staff_reply_emails_the_ticket_owner(): void
    {
        Mail::fake();

        $owner = $this->member();
        $ticket = $this->ticket($owner, '节点连不上');
        $body = "已经换了一台机器。\n请重新导入订阅。";

        $this->actingAs($this->admin())
            ->post(route('admin.tickets.reply', $ticket), ['body' => $body])
            ->assertRedirect();

        Mail::assertSent(TicketReply::class, 1);
        Mail::assertSent(
            TicketReply::class,
            static fn (TicketReply $mail): bool => $mail->hasTo($owner->email)
                && $mail->ticket->is($ticket)
                // 换行必须原样保留，否则多行的排查步骤会挤成一坨。
                && $mail->replyBody === $body
                && str_contains($mail->url, '/tickets/'.$ticket->id),
        );
    }

    /**
     * `Mail::fake()` 不渲染模板，所以模板本身要单独验一次：换行要留住，正文里
     * 的 HTML 必须被转义——运维手写的正文同样可能粘进一段尖括号。
     */
    public function test_the_reply_body_is_escaped_and_keeps_its_line_breaks(): void
    {
        $ticket = $this->ticket($this->member(), '转义检查');

        $html = (new TicketReply(
            $ticket,
            "第一行\n第二行 <script>alert(1)</script>",
            'http://localhost/tickets/1',
        ))->render();

        $this->assertStringContainsString('第一行<br', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('查看工单', $html);
        $this->assertStringContainsString($ticket->subject, $html);
    }

    public function test_nothing_is_sent_when_smtp_is_not_configured(): void
    {
        Mail::fake();
        Setting::put('mail_host', '');
        Setting::put('mail_from_address', '');

        $this->actingAs($this->admin())
            ->post(route('admin.tickets.reply', $this->ticket($this->member(), '没配 SMTP')), ['body' => '收到。'])
            ->assertRedirect();

        Mail::assertNothingSent();
    }

    /** 用户自己补一句，不该给自己发信——通知只对「客服回我了」有意义。 */
    public function test_a_user_reply_does_not_email_anyone(): void
    {
        Mail::fake();

        $user = $this->member();
        $ticket = $this->ticket($user, '自己的追问');

        $this->actingAs($user)
            ->post(route('tickets.reply', $ticket), ['body' => '换了一台机器还是不行。'])
            ->assertRedirect();

        Mail::assertNothingSent();
    }

    /**
     * SMTP 挂掉时，答复仍然要落库、页面仍然要正常跳转。
     *
     * 不去连真的 SMTP（那要等 `MailSettings::apply()` 里 10 秒的 timeout，还不
     * 一定失败）；把 `smtp` 驱动换成「一 send 就抛」的假 transport，走的是完整
     * 的 `Mailer` → `Transport` 链路，只是立刻失败。
     */
    public function test_a_broken_mailer_never_loses_the_staff_reply(): void
    {
        Mail::extend('smtp', static fn (): TransportInterface => new class implements TransportInterface
        {
            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                throw new TransportException('SMTP 不可达。');
            }

            public function __toString(): string
            {
                return 'throwing';
            }
        });

        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.com']);

        $ticket = $this->ticket($this->member(), 'SMTP 挂了');

        $this->actingAs($this->admin())
            ->post(route('admin.tickets.reply', $ticket), ['body' => '答复必须保住。'])
            ->assertRedirect();

        $reply = TicketMessage::query()
            ->where('ticket_id', $ticket->id)
            ->orderByDesc('id')
            ->firstOrFail();

        $this->assertTrue($reply->is_staff);
        $this->assertSame('答复必须保住。', $reply->body);
    }

    /* ------------------------------------------------------------------ */
    /* 辅助 */
    /* ------------------------------------------------------------------ */

    private function ticket(User $user, string $subject): Ticket
    {
        $ticket = Ticket::create([
            'user_id' => $user->id,
            'subject' => $subject,
            'status' => 'open',
            'priority' => 'normal',
        ]);

        $ticket->messages()->create([
            'user_id' => $user->id,
            'is_staff' => false,
            'body' => '这是第一条消息。',
        ]);

        return $ticket;
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true, 'is_active' => true]);
    }

    private function member(): User
    {
        return User::factory()->create(['is_admin' => false, 'is_active' => true]);
    }
}

<?php

namespace App\Mail;

use App\Models\Ticket;
use App\Support\Branding;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

/**
 * 管理员回复工单之后，通知工单发起人「有人回你了」。
 *
 * 不实现 `ShouldQueue`：这个面板的 `QUEUE_CONNECTION=database` 但没有消费者
 * （`jobs` 表空转），排队的邮件会永远躺在表里。发信是同步的，超时由
 * `MailSettings::apply()` 里的 10 秒兜住。
 *
 * 回复正文原样带进邮件，而不是只发一句「去网站看」：工单大多是「连不上」这类
 * 需要照着步骤操作的问题，让人多点一次页面只会拖慢解决。
 */
final class TicketReply extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Ticket $ticket,
        public readonly string $replyBody,
        public readonly string $url,
    ) {}

    public function envelope(): Envelope
    {
        /*
         * 主题会被邮件客户端截断，而「工单回复」这四个字才是用户用来分辨这封信
         * 的第一眼信息，所以放在最前面；工单标题限 40 字，标题再长也不会把
         * 站点名挤掉。
         */
        return new Envelope(
            subject: '工单回复：'.Str::limit($this->ticket->subject, 40).' · '.Branding::name(),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.ticket-reply',
            with: [
                // 用户被删了也要能发出去：此时退回到一个中性称呼，而不是渲染成空白。
                'displayName' => $this->ticket->user?->displayName() ?? '用户',
                'subject' => $this->ticket->subject,
                'replyBody' => $this->replyBody,
                'url' => $this->url,
                'siteName' => Branding::name(),
            ],
        );
    }
}

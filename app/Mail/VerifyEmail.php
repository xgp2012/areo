<?php

namespace App\Mail;

use App\Models\User;
use App\Support\Branding;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * 注册验证邮件。
 *
 * 不实现 `ShouldQueue`：这个面板的 `QUEUE_CONNECTION=database` 但没有消费者
 * （`jobs` 表空转），排队的邮件会永远躺在表里。发信是同步的，超时由
 * `MailSettings::apply()` 里的 10 秒兜住。
 */
final class VerifyEmail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly User $user,
        public readonly string $url,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '验证你的邮箱 · '.Branding::name(),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.verify',
            with: [
                'displayName' => $this->user->displayName(),
                'url' => $this->url,
                'siteName' => Branding::name(),
            ],
        );
    }
}

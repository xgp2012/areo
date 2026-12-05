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
 * 重置密码邮件。
 *
 * 同样不实现 `ShouldQueue`：没有队列消费者，排队的信会永远躺在 `jobs` 表里。
 */
final class ResetPasswordMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly User $user,
        public readonly string $url,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '重置密码 · '.Branding::name(),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.reset',
            with: [
                'displayName' => $this->user->displayName(),
                'url' => $this->url,
                'siteName' => Branding::name(),
            ],
        );
    }
}

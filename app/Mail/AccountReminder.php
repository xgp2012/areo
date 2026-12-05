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
 * 面向用户的提醒：套餐快到期了 / 流量快用完了。
 *
 * 两种提醒共用一封信：它们的目的完全相同（回来续费或升级），差别只在措辞和
 * 一个已经格式化好的 `detail`。分成两个 Mailable 只会让模板重复一遍。
 */
final class AccountReminder extends Mailable
{
    use Queueable, SerializesModels;

    public const EXPIRING = 'expiring';

    public const QUOTA = 'quota';

    public function __construct(
        public readonly User $user,
        public readonly string $kind,
        public readonly string $detail,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: ($this->kind === self::EXPIRING ? '套餐即将到期 · ' : '流量即将用尽 · ').Branding::name(),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.account-reminder',
            with: [
                'displayName' => $this->user->displayName(),
                'kind' => $this->kind,
                'detail' => $this->detail,
                'siteName' => Branding::name(),
                'plansUrl' => url(route('plans', [], false)),
            ],
        );
    }
}

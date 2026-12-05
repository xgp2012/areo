<?php

namespace App\Support;

use App\Mail\VerifyEmail;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * 发验证邮件的唯一入口。
 *
 * 链接是**临时签名 URL**：`signed` 中间件校验过期时间与签名，所以邮件被转发
 * 给别人也用不了、48 小时后自动失效。URL 里还带一个 `sha1(email)`，改邮箱就
 * 让旧链接作废——这一层是多余的保险，签名已经够了，但成本几乎为零。
 */
final class EmailVerification
{
    public const TTL_HOURS = 48;

    /** 与 Laravel 自己的 MustVerifyEmail 保持同一套口径。 */
    public static function hash(User $user): string
    {
        return sha1((string) $user->email);
    }

    /**
     * 发一封验证邮件，返回是否真的发出去了。
     *
     * 任何失败都只返回 false：注册流程不能因为 SMTP 挂了而失败，账号已经建好，
     * 用户可以在登录页重新发。
     */
    public static function send(User $user): bool
    {
        if (! MailSettings::isConfigured() || $user->email_verified_at !== null) {
            return false;
        }

        $url = URL::temporarySignedRoute('verification.verify', now()->addHours(self::TTL_HOURS), [
            'id' => $user->id,
            'hash' => self::hash($user),
        ]);

        try {
            Mail::to((string) $user->email)->send(new VerifyEmail($user, $url));

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }
}

<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * SMTP 配置，存在 `settings` 表里。
 *
 * 为什么不放 `.env`：装完面板的人只有一个浏览器，没有终端。改邮件服务器不该
 * 需要登服务器改文件再 `config:cache`——后台填完就该生效，和「站点设置」一致。
 *
 * 密码用 `Crypt` 加密后入库（依赖 APP_KEY）。APP_KEY 换掉之后解不开，等价于
 * "没配密码"，而不是让整站 500。
 */
final class MailSettings
{
    public const ENCRYPTIONS = ['tls', 'ssl', 'none'];

    /**
     * 后台表单要的全部值。**不含明文密码**，只告诉页面"设过没有"。
     *
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        return [
            'host' => self::string('mail_host'),
            'port' => (int) (Setting::get('mail_port') ?? 587),
            'username' => self::string('mail_username'),
            'password_set' => self::password() !== null,
            'encryption' => self::encryption(),
            'from_address' => self::string('mail_from_address'),
            'from_name' => self::fromName(),
            'verification_required' => self::verificationRequired(),
            'configured' => self::isConfigured(),
        ];
    }

    /** 主机和发件地址都有了，才算配好——只有其中一个发不出信。 */
    public static function isConfigured(): bool
    {
        return self::string('mail_host') !== '' && self::string('mail_from_address') !== '';
    }

    /** 强制验证：既要打开开关，也要真的能发信，否则会把所有人锁在门外。 */
    public static function verificationRequired(): bool
    {
        return (bool) Setting::get('mail_verification_required', false) && self::isConfigured();
    }

    public static function encryption(): string
    {
        $value = self::string('mail_encryption');

        return in_array($value, self::ENCRYPTIONS, true) ? $value : 'tls';
    }

    public static function fromName(): string
    {
        $name = self::string('mail_from_name');

        return $name !== '' ? $name : Branding::name();
    }

    public static function password(): ?string
    {
        $stored = self::string('mail_password');

        if ($stored === '') {
            return null;
        }

        try {
            /*
             * 读的时候也 trim 一次：`setPassword()` 之前没做这件事，库里可能存着
             * 带尾随空格的授权码。不 trim 的话那个空格会被原样发给服务器，回一个
             * 535「认证失败」，而界面上密码显示"已设置"、看着完全正常。
             * 让已经存坏的值自动恢复，比要求运维重新填一遍更省事。
             */
            $plain = trim(Crypt::decryptString($stored));

            return $plain === '' ? null : $plain;
        } catch (Throwable) {
            // APP_KEY 变了或值被手改过：当作没设密码，别让整站挂掉。
            return null;
        }
    }

    /**
     * 传 null 或空串表示清空。
     *
     * **必须 trim**：授权码常从网页或短信里复制，尾部经常带一个空格或换行。
     * 那个字符会被原样加密、原样发出去，服务器回 535，而面板上看不出任何异常
     * ——这是真实踩过的坑，也是"怎么调都认证失败"最常见的原因。
     */
    public static function setPassword(?string $plain): void
    {
        $plain = $plain === null ? '' : trim($plain);

        Setting::put(
            'mail_password',
            $plain === '' ? '' : Crypt::encryptString($plain),
        );
    }

    /**
     * 把设置写进 config，让 `Mail` 门面立刻按它发信。
     *
     * 没配好就什么都不做：保持 `.env` 里 `MAIL_MAILER=log` 的行为，邮件进日志
     * 而不是让注册流程去连一个不存在的主机。
     */
    public static function apply(): void
    {
        // 先读两个键就够判断"配没配"：没配的面板每个请求只多两次缓存命中，
        // 而不是把六个键全读一遍。
        $host = self::string('mail_host');
        $from = self::string('mail_from_address');

        if ($host === '' || $from === '') {
            return;
        }

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => $host,
            'mail.mailers.smtp.port' => (int) (Setting::get('mail_port') ?? 587),
            'mail.mailers.smtp.username' => self::string('mail_username') ?: null,
            'mail.mailers.smtp.password' => self::password(),
            /*
             * Laravel 11 起用 `scheme` 而不是 `encryption`：
             *   ssl  → `smtps`，连上就是 TLS（通常 465）
             *   tls  → null，明文连接后由 STARTTLS 升级（通常 587）
             *   none → null，且端口一般是 25
             */
            'mail.mailers.smtp.scheme' => self::encryption() === 'ssl' ? 'smtps' : null,
            // 发信卡住时不能把注册请求一起拖死。
            'mail.mailers.smtp.timeout' => 10,
            'mail.from.address' => $from,
            'mail.from.name' => self::fromName(),
        ]);
    }

    private static function string(string $key): string
    {
        return trim((string) (Setting::get($key) ?? ''));
    }
}

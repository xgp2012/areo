<?php

namespace Tests\Feature;

use App\Mail\VerifyEmail;
use App\Models\Setting;
use App\Models\User;
use App\Support\EmailVerification;
use App\Support\MailSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * SMTP 设置与邮箱验证。
 *
 * 这组配置能决定「谁能登录」：开了强制验证又发不出信，等于把所有人锁在门外。
 * 所以每条用例都从后台表单/注册/登录三个入口去验证同一件事——配好的值真的
 * 生效了，而没配好时系统安静地退回原来的行为，不连一个不存在的主机。
 *
 * 任何可能发信的用例都先 `Mail::fake()`：测试机上没有 SMTP，跑一次真发信就是
 * 一次 10 秒超时（`MailSettings::apply()` 里设的 timeout）。
 */
class MailSettingsTest extends TestCase
{
    use RefreshDatabase;

    /* ------------------------------------------------------------------ */
    /* 访问控制 */
    /* ------------------------------------------------------------------ */

    public function test_a_guest_cannot_save_mail_settings(): void
    {
        // SMTP 密码能改，等于能劫持全站发信；未登录的人连提交入口都不该碰到。
        $this->post(route('admin.settings.mail'), $this->mailPayload())
            ->assertRedirect(route('login'));

        $this->assertNull(Setting::get('mail_host'));
    }

    public function test_a_non_admin_cannot_save_mail_settings(): void
    {
        // 普通会员同样能登录后台表单接口的话，就能把验证邮件指向自己的服务器。
        $this->actingAs($this->member())
            ->post(route('admin.settings.mail'), $this->mailPayload(['mail_host' => 'evil.test']))
            ->assertForbidden();

        $this->assertNull(Setting::get('mail_host'));
    }

    /* ------------------------------------------------------------------ */
    /* 后台表单 */
    /* ------------------------------------------------------------------ */

    public function test_an_admin_can_save_the_smtp_settings(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.settings.mail'), $this->mailPayload())
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('smtp.example.com', Setting::get('mail_host'));
        $this->assertSame('587', (string) Setting::get('mail_port'));
        $this->assertSame('tls', Setting::get('mail_encryption'));
        $this->assertSame('noreply@example.com', Setting::get('mail_from_address'));
        $this->assertSame('Aero 通知', Setting::get('mail_from_name'));
        $this->assertSame('1', (string) Setting::get('mail_verification_required'));

        // 后台表单读回来的值必须和存进去的一致：端口是数字，开关是布尔。
        $all = MailSettings::all();
        $this->assertSame(587, $all['port']);
        $this->assertSame('tls', $all['encryption']);
        $this->assertTrue($all['verification_required']);
        $this->assertTrue($all['configured']);
    }

    public function test_the_smtp_password_is_encrypted_at_rest(): void
    {
        /*
         * `settings` 表会被 `php artisan tinker`、数据库备份、甚至一张截图看到。
         * 明文密码躺在那里的代价，比每次发信多解一次密大得多。
         */
        $password = 'smtp-secret-42';

        $this->actingAs($this->admin())
            ->post(route('admin.settings.mail'), $this->mailPayload(['mail_password' => $password]))
            ->assertSessionHasNoErrors();

        $raw = (string) Setting::query()->whereKey('mail_password')->value('value');

        $this->assertNotSame('', $raw, '密码必须落库，否则下次发信就没有凭据了。');
        $this->assertNotSame($password, $raw);
        $this->assertStringNotContainsString($password, $raw);

        // 加密不等于丢掉：发信时仍然要能拿回原值。
        $this->assertSame($password, MailSettings::password());
    }

    public function test_an_empty_password_keeps_the_stored_one(): void
    {
        /*
         * 密码从不回显，所以「留空提交」只能解释成「不改」。否则运维只想把端口
         * 从 587 改成 465，一提交就把密码抹掉，下次注册发信直接失败。
         */
        $this->actingAs($this->admin())
            ->post(route('admin.settings.mail'), $this->mailPayload(['mail_password' => 'first-secret']))
            ->assertSessionHasNoErrors();

        $stored = (string) Setting::query()->whereKey('mail_password')->value('value');

        $this->actingAs($this->admin())
            ->post(route('admin.settings.mail'), $this->mailPayload([
                'mail_password' => '',
                'mail_port' => 465,
                'mail_encryption' => 'ssl',
            ]))
            ->assertSessionHasNoErrors();

        // 原密文一个字节都没动（`Crypt` 每次加密结果都不同，重加密必然不等）。
        $this->assertSame($stored, (string) Setting::query()->whereKey('mail_password')->value('value'));
        $this->assertSame('first-secret', MailSettings::password());

        // 但同一份表单里的其它字段照常更新，别把整次提交当成没发生。
        $this->assertSame('465', (string) Setting::get('mail_port'));
        $this->assertSame('ssl', Setting::get('mail_encryption'));
    }

    /* ------------------------------------------------------------------ */
    /* 密码里的隐形字符 */
    /* ------------------------------------------------------------------ */

    /**
     * 回归：授权码从网页或短信里复制时经常带一个尾随空格/换行。那个字符会被
     * 原样加密、原样发出去，服务器回 535「认证失败」，而界面上密码显示
     * "已设置"、看着完全正常——这是"怎么调都认证失败"最常见的形态。
     */
    public function test_a_password_with_surrounding_whitespace_is_trimmed(): void
    {
        MailSettings::setPassword("  secret-pass \n");

        $this->assertSame('secret-pass', MailSettings::password());
    }

    /** 修复之前存进去的值带空白，读的时候也要能自动恢复，不必让运维重填。 */
    public function test_a_password_stored_with_whitespace_is_trimmed_on_read(): void
    {
        Setting::put('mail_password', Crypt::encryptString('secret-pass '));

        $this->assertSame('secret-pass', MailSettings::password());
    }

    /** 全是空白等于没设：`password_set` 应该显示"未设置"，而不是拿空格去认证。 */
    public function test_an_all_whitespace_password_counts_as_not_set(): void
    {
        Setting::put('mail_password', Crypt::encryptString("  \n "));

        $this->assertNull(MailSettings::password());
    }

    /* ------------------------------------------------------------------ */
    /* 诊断命令 */
    /* ------------------------------------------------------------------ */

    /**
     * 连不上时要给出可读的结论并返回非零，而不是抛异常糊在页面上。
     * 端口 1 是保留端口，本机上必然被拒。
     */
    public function test_the_mail_test_command_reports_a_refused_connection(): void
    {
        MailSettings::setPassword('secret-pass');
        Setting::put('mail_host', '127.0.0.1');
        Setting::put('mail_port', '1');
        Setting::put('mail_username', 'user@example.com');
        Setting::put('mail_encryption', 'none');
        Setting::put('mail_from_address', 'user@example.com');

        $this->artisan('panel:mail-test', ['--check-only' => true])
            ->expectsOutputToContain('失败')
            ->assertExitCode(1);
    }

    public function test_the_mail_test_command_refuses_to_run_when_nothing_is_configured(): void
    {
        $this->artisan('panel:mail-test', ['--check-only' => true])
            ->expectsOutputToContain('还没配好')
            ->assertExitCode(1);
    }

    public function test_an_invalid_port_or_encryption_is_rejected_and_stores_nothing(): void
    {
        /*
         * 端口 0 和 70000 都是「填错了但看起来填了」的值，存进去之后 `apply()`
         * 会让每个注册请求连一个不可能存在的端口。加密方式则只允许三种，写进
         * 别的字符串会让连接方式变成未定义行为。
         */
        $admin = $this->admin();

        foreach ([0, 70000] as $port) {
            $this->actingAs($admin)
                ->post(route('admin.settings.mail'), $this->mailPayload(['mail_port' => $port]))
                ->assertSessionHasErrors('mail_port');
        }

        $this->actingAs($admin)
            ->post(route('admin.settings.mail'), $this->mailPayload(['mail_encryption' => 'plain']))
            ->assertSessionHasErrors('mail_encryption');

        // 被拒绝的提交一个字段都不能落库，否则半份配置会直接生效。
        $this->assertNull(Setting::get('mail_host'));
        $this->assertNull(Setting::get('mail_port'));
        $this->assertNull(Setting::get('mail_encryption'));
        $this->assertNull(Setting::get('mail_password'));
        $this->assertFalse(MailSettings::isConfigured());
    }

    /* ------------------------------------------------------------------ */
    /* 写进 config */
    /* ------------------------------------------------------------------ */

    public function test_apply_writes_the_smtp_configuration_only_when_configured(): void
    {
        /*
         * 没配好就什么都不做：保持 `.env` 里 `MAIL_MAILER=log` 的行为，邮件进
         * 日志而不是让注册流程去连一个不存在的主机。
         */
        $defaultMailer = config('mail.default');
        $defaultHost = config('mail.mailers.smtp.host');

        MailSettings::apply();

        $this->assertSame($defaultMailer, config('mail.default'));
        $this->assertSame($defaultHost, config('mail.mailers.smtp.host'));

        $this->configureSmtp(['mail_port' => '465', 'mail_encryption' => 'ssl']);
        MailSettings::setPassword('smtp-secret-42');

        MailSettings::apply();

        // 配好之后必须覆盖 `.env`，否则后台填的地址永远不会被用到。
        $this->assertSame('smtp', config('mail.default'));
        $this->assertSame('smtp.example.com', config('mail.mailers.smtp.host'));
        $this->assertSame(465, config('mail.mailers.smtp.port'));
        $this->assertSame('panel', config('mail.mailers.smtp.username'));
        $this->assertSame('smtp-secret-42', config('mail.mailers.smtp.password'));
        // Laravel 11 起 ssl 走 `smtps` 隐式 TLS，tls 交给 STARTTLS（scheme 为 null）。
        $this->assertSame('smtps', config('mail.mailers.smtp.scheme'));
        $this->assertSame('noreply@example.com', config('mail.from.address'));
        $this->assertSame('Aero 通知', config('mail.from.name'));
    }

    /* ------------------------------------------------------------------ */
    /* 注册 */
    /* ------------------------------------------------------------------ */

    public function test_registration_sends_a_verification_mail_and_logs_in_when_verification_is_off(): void
    {
        /*
         * 没开强制验证时，验证邮件只是一封「顺手发」的信：账号当场可用，
         * `email_verified_at` 仍然是 null，等用户哪天点链接再补上。
         */
        Mail::fake();
        $this->configureSmtp(['mail_verification_required' => '0']);

        $this->post(route('register.store'), $this->registrationPayload())
            ->assertRedirect(route('dashboard'));

        Mail::assertSent(VerifyEmail::class, fn (VerifyEmail $mail): bool => $mail->hasTo('pilot@example.com'));

        $user = User::query()->where('email', 'pilot@example.com')->firstOrFail();

        $this->assertAuthenticatedAs($user);
        $this->assertNull($user->email_verified_at);
    }

    public function test_registration_does_not_log_in_when_verification_is_required(): void
    {
        /*
         * 开了强制验证就必须先去点邮件里的链接：这里一旦登录，后面的登录校验
         * 就形同虚设——用户拿到 session 之后根本不用验证邮箱。
         */
        Mail::fake();
        $this->configureSmtp(['mail_verification_required' => '1']);

        $this->post(route('register.store'), $this->registrationPayload())
            ->assertRedirect(route('login'));

        $this->assertGuest();

        $user = User::query()->where('email', 'pilot@example.com')->firstOrFail();
        $this->assertNull($user->email_verified_at);

        // 账号建好了，信也必须发出去，否则用户永远进不来。
        Mail::assertSent(VerifyEmail::class, fn (VerifyEmail $mail): bool => $mail->hasTo('pilot@example.com'));
    }

    /* ------------------------------------------------------------------ */
    /* 登录 */
    /* ------------------------------------------------------------------ */

    public function test_login_is_refused_for_an_unverified_account_only_when_verification_is_required(): void
    {
        /*
         * 密码是对的，所以报错文案挂在 `email` 上而不是 `password`：用户要能看懂
         * 是「去验证邮箱」而不是「密码错了」，否则会一直重试密码。
         */
        $user = User::factory()->unverified()->create([
            'is_active' => true,
            'password' => 'secret-password',
        ]);

        $this->configureSmtp(['mail_verification_required' => '1']);

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'secret-password'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();

        // 关掉开关后同一个账号立刻能进：验证只是策略，不是账号状态。
        Setting::put('mail_verification_required', '0');

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'secret-password'])
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
    }

    /* ------------------------------------------------------------------ */
    /* 验证链接 */
    /* ------------------------------------------------------------------ */

    public function test_a_signed_verification_link_marks_the_account_verified_and_logs_it_in(): void
    {
        // 点开链接的人刚刚证明了邮箱归属，再让他输一遍密码是纯粹的摩擦。
        $user = User::factory()->unverified()->create(['is_active' => true]);

        $this->get($this->signedVerificationUrl($user))
            ->assertRedirect(route('dashboard'));

        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_tampered_verification_link_is_rejected(): void
    {
        /*
         * 签名是这条链接唯一的凭据。改一个字符就必须被拒——否则谁都能拿自己的
         * id + sha1(email) 去替别人「验证」，或者伪造一个不存在的邮箱归属。
         */
        $user = User::factory()->unverified()->create(['is_active' => true]);

        $response = $this->get($this->signedVerificationUrl($user).'x');

        $this->assertContains($response->getStatusCode(), [403, 404], '被改过的签名必须直接失败，而不是跳转。');

        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertGuest();
    }

    /* ------------------------------------------------------------------ */
    /* 重发 */
    /* ------------------------------------------------------------------ */

    public function test_resend_sends_nothing_for_an_unknown_address(): void
    {
        // 未知邮箱也要给出同一句提示，并且一封都不发：区分开就是账号探测器。
        Mail::fake();
        $this->configureSmtp();

        $this->from(route('login'))
            ->post(route('verification.resend'), ['email' => 'nobody@example.com'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('status');

        Mail::assertNothingSent();
    }

    public function test_resend_sends_one_mail_for_a_known_unverified_address(): void
    {
        Mail::fake();
        $this->configureSmtp();

        $user = User::factory()->unverified()->create(['is_active' => true]);

        $this->from(route('login'))
            ->post(route('verification.resend'), ['email' => 'nobody@example.com'])
            ->assertSessionHas('status');

        $unknownMessage = session('status');

        $this->from(route('login'))
            ->post(route('verification.resend'), ['email' => $user->email])
            ->assertSessionHas('status');

        // 两种情况的回话必须一字不差，否则前一个用例的「同一句话」就白写了。
        $this->assertSame($unknownMessage, session('status'));

        Mail::assertSent(VerifyEmail::class, 1);
        Mail::assertSent(VerifyEmail::class, fn (VerifyEmail $mail): bool => $mail->hasTo($user->email));
    }

    /* ------------------------------------------------------------------ */
    /* 测试邮件 */
    /* ------------------------------------------------------------------ */

    public function test_the_test_mail_endpoint_reports_an_error_when_smtp_is_not_configured(): void
    {
        // 没填主机/发件地址时不能假装成功，也不能去连一个空主机。
        Mail::fake();

        $this->actingAs($this->admin())
            ->post(route('admin.settings.mail.test'))
            ->assertRedirect()
            ->assertSessionHas('error')
            ->assertSessionMissing('success');

        Mail::assertNothingSent();
    }

    public function test_the_test_mail_endpoint_sends_to_the_admin_address(): void
    {
        /*
         * 这里不能用 `Mail::fake()`：`MailFake::raw()` 是空实现，什么都不记录，
         * 而测试邮件走的正是 `Mail::raw()`。所以把 smtp 驱动换成内存里的
         * `ArrayTransport`——同样不碰网络，但能读到真正构造出来的收件人。
         */
        $transport = new ArrayTransport;

        Mail::extend('smtp', static fn (array $config): ArrayTransport => $transport);

        $admin = $this->admin();
        $this->configureSmtp();

        $this->actingAs($admin)
            ->post(route('admin.settings.mail.test'))
            ->assertRedirect()
            ->assertSessionHas('success');

        $messages = $transport->messages();

        $this->assertCount(1, $messages);

        $email = $messages[0]->getOriginalMessage();

        $this->assertInstanceOf(Email::class, $email);
        // 收件人必须是当前管理员自己：这是唯一能证明「配置可用」的地址。
        $this->assertSame($admin->email, $email->getTo()[0]->getAddress());
    }

    /* ------------------------------------------------------------------ */
    /* 辅助 */
    /* ------------------------------------------------------------------ */

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true, 'is_active' => true]);
    }

    private function member(): User
    {
        return User::factory()->create(['is_admin' => false, 'is_active' => true]);
    }

    /**
     * 直接写 `settings` 表。
     *
     * 这些用例关心的是「配好之后」的行为，不必每次都走一遍后台表单——表单本身
     * 在上面几条用例里已经验证过了。
     *
     * @param  array<string, mixed>  $overrides
     */
    private function configureSmtp(array $overrides = []): void
    {
        $values = array_merge([
            'mail_host' => 'smtp.example.com',
            'mail_port' => '587',
            'mail_username' => 'panel',
            'mail_encryption' => 'tls',
            'mail_from_address' => 'noreply@example.com',
            'mail_from_name' => 'Aero 通知',
            'mail_verification_required' => '0',
        ], $overrides);

        foreach ($values as $key => $value) {
            Setting::put($key, $value);
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function mailPayload(array $overrides = []): array
    {
        return array_merge([
            'mail_host' => 'smtp.example.com',
            'mail_port' => 587,
            'mail_username' => 'panel',
            'mail_password' => 'smtp-secret-42',
            'mail_encryption' => 'tls',
            'mail_from_address' => 'noreply@example.com',
            'mail_from_name' => 'Aero 通知',
            'mail_verification_required' => '1',
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function registrationPayload(): array
    {
        return [
            'name' => 'Pilot',
            'email' => 'pilot@example.com',
            'password' => 'secret-password',
            'password_confirmation' => 'secret-password',
        ];
    }

    private function signedVerificationUrl(User $user): string
    {
        return URL::temporarySignedRoute('verification.verify', now()->addHours(EmailVerification::TTL_HOURS), [
            'id' => $user->id,
            'hash' => EmailVerification::hash($user),
        ]);
    }
}

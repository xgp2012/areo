<?php

namespace Tests\Feature;

use App\Mail\ResetPasswordMail;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * 密码找回。
 *
 * 令牌的过期、节流与一次性由 Laravel 的 `Password` broker 负责，所以这里测的
 * 是"面板接上它之后的行为"：不泄露邮箱是否存在、重置后旧会话被踢掉、
 * 未验证的账号重置完不再被强制验证挡住。
 */
class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private function member(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'is_active' => true,
            'email_verified_at' => now(),
        ], $attributes));
    }

    /* ------------------------------------------------------------------ */
    /* 申请 */
    /* ------------------------------------------------------------------ */

    public function test_a_guest_can_open_the_forgot_password_page(): void
    {
        $this->get(route('password.request'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/ForgotPassword')
                ->where('mailConfigured', false));
    }

    /** 没配 SMTP 时链接根本发不出去，页面必须明说，而不是让用户一直等。 */
    public function test_the_page_reports_whether_smtp_is_configured(): void
    {
        Setting::put('mail_host', 'smtp.example.com');
        Setting::put('mail_from_address', 'noreply@example.com');

        $this->get(route('password.request'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('mailConfigured', true));
    }

    /**
     * 未知邮箱和已知邮箱必须回同一句话：区分开就等于给了一个账号探测器，
     * 谁都能拿它枚举站内的注册邮箱。
     */
    public function test_an_unknown_address_gets_the_same_answer_and_nothing_is_sent(): void
    {
        Mail::fake();

        $this->post(route('password.email'), ['email' => 'nobody@example.com'])
            ->assertRedirect()
            ->assertSessionHas('status');

        Mail::assertNothingSent();
    }

    public function test_a_known_address_receives_the_reset_mail(): void
    {
        Mail::fake();
        $user = $this->member(['email' => 'member@example.com']);

        $this->post(route('password.email'), ['email' => $user->email])
            ->assertRedirect()
            ->assertSessionHas('status');

        Mail::assertSent(
            ResetPasswordMail::class,
            static fn (ResetPasswordMail $mail): bool => $mail->hasTo($user->email),
        );
    }

    /* ------------------------------------------------------------------ */
    /* 重置 */
    /* ------------------------------------------------------------------ */

    public function test_the_reset_link_lets_the_user_set_a_new_password(): void
    {
        $user = $this->member(['password' => 'old-password']);
        $token = Password::broker()->createToken($user);

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'brand-new-password',
            'password_confirmation' => 'brand-new-password',
        ])->assertRedirect(route('login'));

        $this->assertTrue(Hash::check('brand-new-password', (string) $user->fresh()->password));
    }

    /**
     * 密码可能已经泄露，所以改密码必须同时吊销旧会话和 remember-me 令牌，
     * 否则"改了个密码"只是让攻击者重新登录一次。
     */
    public function test_resetting_revokes_the_old_remember_token(): void
    {
        $user = $this->member([
            'password' => 'old-password',
            'remember_token' => 'stale-remember-token',
        ]);

        $token = Password::broker()->createToken($user);

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'brand-new-password',
            'password_confirmation' => 'brand-new-password',
        ])->assertRedirect(route('login'));

        $this->assertNotSame('stale-remember-token', $user->fresh()->remember_token);
    }

    /**
     * 开了「强制验证」之后，未验证的账号连登录都不行；而能重置密码本身就证明
     * 持有这个邮箱，所以顺手把它标记成已验证，否则用户重置完还是进不去。
     */
    public function test_resetting_also_verifies_an_unverified_account(): void
    {
        $user = $this->member(['email_verified_at' => null]);
        $token = Password::broker()->createToken($user);

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'brand-new-password',
            'password_confirmation' => 'brand-new-password',
        ])->assertRedirect(route('login'));

        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_an_invalid_token_is_rejected_and_the_password_stays(): void
    {
        $user = $this->member(['password' => 'old-password']);

        $this->post(route('password.update'), [
            'token' => 'not-a-real-token',
            'email' => $user->email,
            'password' => 'brand-new-password',
            'password_confirmation' => 'brand-new-password',
        ])->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('old-password', (string) $user->fresh()->password));
    }

    /** 令牌一次性：用过一次之后再提交必须失败。 */
    public function test_a_used_token_cannot_be_replayed(): void
    {
        $user = $this->member(['password' => 'old-password']);
        $token = Password::broker()->createToken($user);

        $payload = [
            'token' => $token,
            'email' => $user->email,
            'password' => 'first-new-password',
            'password_confirmation' => 'first-new-password',
        ];

        $this->post(route('password.update'), $payload)->assertRedirect(route('login'));

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'second-new-password',
            'password_confirmation' => 'second-new-password',
        ])->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('first-new-password', (string) $user->fresh()->password));
    }

    public function test_the_password_confirmation_must_match(): void
    {
        $user = $this->member();
        $token = Password::broker()->createToken($user);

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'brand-new-password',
            'password_confirmation' => 'something-else',
        ])->assertSessionHasErrors('password');
    }

    public function test_the_reset_page_carries_the_token_and_email(): void
    {
        $this->get(route('password.reset', ['token' => 'abc123', 'email' => 'member@example.com']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/ResetPassword')
                ->where('token', 'abc123')
                ->where('email', 'member@example.com'));
    }
}

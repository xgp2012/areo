<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\MailSettings;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * 忘记密码 → 邮件里的重置链接 → 设置新密码。
 *
 * 令牌的生成、过期（60 分钟）、节流（60 秒）和一次性都由 Laravel 的
 * `Password` broker 负责，不自己造一套——这类逻辑手写一次就是一次漏洞。
 * 邮件内容换成自己的模板，走的是 `User::sendPasswordResetNotification()`。
 */
final class PasswordResetController extends Controller
{
    public function request(): Response
    {
        return Inertia::render('Auth/ForgotPassword', [
            'status' => session('status'),
            // 没配 SMTP 时链接根本发不出去，页面上要明说，而不是让用户一直等。
            'mailConfigured' => MailSettings::isConfigured(),
        ]);
    }

    public function email(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:120'],
        ]);

        try {
            Password::sendResetLink(['email' => $data['email']]);
        } catch (Throwable $exception) {
            // SMTP 挂了不该变成 500：用户需要的是"稍后再试"，不是堆栈。
            report($exception);
        }

        /*
         * 无论邮箱是否存在都回同一句话。区分开就等于给了一个账号探测器，
         * 谁都能拿它枚举站内的注册邮箱。
         */
        return back()->with('status', '如果该邮箱已注册，重置密码的邮件已经发出，请查收。');
    }

    public function edit(Request $request, string $token): Response
    {
        return Inertia::render('Auth/ResetPassword', [
            'token' => $token,
            // 邮件链接里带着 email，预填到表单里，用户少输一次。
            'email' => (string) $request->query('email', ''),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email', 'max:120'],
            'password' => ['required', 'confirmed', PasswordRule::min(8)],
        ]);

        $status = Password::reset($data, function (User $user, string $password): void {
            $user->forceFill([
                'password' => $password,
                // 能重置说明持有这个邮箱：顺手把未验证的标记成已验证，否则开了
                // 「强制验证」之后，重置完密码照样登不进去。
                'email_verified_at' => $user->email_verified_at ?? now(),
            ])->save();

            // 密码可能已经泄露，改密码必须同时踢掉所有旧会话，否则等于没改。
            $user->revokeSessions();

            event(new PasswordReset($user));
        });

        if ($status === Password::PASSWORD_RESET) {
            return redirect()->route('login')->with('status', '密码已重置，请用新密码登录。');
        }

        return back()
            ->withInput($request->only('email'))
            ->withErrors([
                'email' => $status === Password::INVALID_TOKEN
                    ? '重置链接无效或已过期，请重新申请。'
                    : '无法重置密码，请重新申请。',
            ]);
    }
}

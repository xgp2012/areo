<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\EmailVerification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * 邮箱验证的落点：邮件里的链接，以及"没收到，再发一次"。
 *
 * 两条都不需要登录：验证链接是发给游客的，重发按钮出现在登录页上。
 */
final class EmailVerificationController extends Controller
{
    public function verify(Request $request, int $id, string $hash): RedirectResponse
    {
        $user = User::query()->find($id);

        // 签名由 `signed` 中间件校验；这里再核一次 hash，改邮箱后旧链接立刻作废。
        abort_if($user === null, 404);
        abort_unless(hash_equals(EmailVerification::hash($user), $hash), 403);

        if ($user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        // 点链接的人刚刚证明了邮箱归属，直接登录，不用再输一次密码。
        if (! Auth::check()) {
            Auth::login($user);
            $request->session()->regenerate();
        }

        return redirect()->route('dashboard')->with('success', '邮箱已验证，账户可以正常使用了。');
    }

    public function resend(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:120'],
        ]);

        $user = User::query()->where('email', $data['email'])->first();

        if ($user !== null) {
            EmailVerification::send($user);
        }

        /*
         * 无论邮箱是否存在都回同一句话：区分开就等于给了一个账号探测器，
         * 谁都能拿它枚举出站内有哪些注册邮箱。
         */
        return back()->with('status', '如果该邮箱已注册且尚未验证，验证邮件已经发出，请查收。');
    }
}

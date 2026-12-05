<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\MailSettings;
use App\Support\SiteStats;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class LoginController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Auth/Login', [
            'status' => session('status'),
            'stats' => SiteStats::summary(),
            // 只有开了强制验证才在页面上露出"重新发送"，否则是多余的干扰。
            'canResend' => MailSettings::verificationRequired(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            return back()->withErrors([
                'email' => '邮箱或密码不正确。',
            ])->onlyInput('email');
        }

        $request->session()->regenerate();

        /** @var User $user */
        $user = Auth::user();

        if (! $user->is_active) {
            Auth::logout();
            $request->session()->invalidate();

            return back()->withErrors(['email' => '该账户已被停用，请联系客服。']);
        }

        /*
         * 强制验证开着时，未验证的邮箱不能登录。密码是对的，所以这里给的是
         * "去验证"而不是"密码错误"——否则用户会一直重试密码。
         */
        if (MailSettings::verificationRequired() && $user->email_verified_at === null) {
            Auth::logout();
            $request->session()->invalidate();

            return back()
                ->withErrors(['email' => '邮箱尚未验证，请查收验证邮件后再登录。没收到可以点下面的「重新发送」。'])
                ->onlyInput('email');
        }

        $user->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ])->save();

        return redirect()->intended($user->is_admin ? route('admin.dashboard') : route('dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }
}

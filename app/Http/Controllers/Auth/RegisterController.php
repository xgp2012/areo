<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\User;
use App\Support\EmailVerification;
use App\Support\MailSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class RegisterController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Auth/Register', [
            'plans' => Plan::query()->active()->ordered()->get(['id', 'name', 'price', 'traffic_gb', 'duration_days']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:32'],
            'email' => ['required', 'string', 'email', 'max:120', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(8)],
            'invite_code' => ['nullable', 'string', 'max:12'],
        ]);

        $referrer = null;
        if (! empty($data['invite_code'])) {
            // Codes are generated uppercase; looking them up verbatim meant a
            // user typing "aero2024" silently got no referrer.
            $referrer = User::query()->where('invite_code', strtoupper($data['invite_code']))->first();
        }

        $user = DB::transaction(function () use ($data, $referrer) {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
                'referred_by' => $referrer?->id,
                'traffic_limit' => 0,
                'expired_at' => null,
            ]);

            return $user;
        });

        // 配了 SMTP 就发一封验证邮件。发不出去也不能让注册失败——账号已经建好，
        // 用户可以在登录页重新发一次。
        $sent = EmailVerification::send($user);

        /*
         * 开了「强制验证」就**不**在这里登录：用户要先点邮件里的链接。
         * 没开就照旧直接进控制台，验证邮件只是附带的一封欢迎信。
         */
        if (MailSettings::verificationRequired()) {
            return redirect()->route('login')->with(
                'status',
                $sent
                    ? '账户已创建，验证邮件已发出，请查收后登录。'
                    : '账户已创建，但验证邮件没发出去。请在登录页点「重新发送验证邮件」。',
            );
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('dashboard')->with('success', '账户已创建，选择一个套餐即可开始使用。');
    }
}

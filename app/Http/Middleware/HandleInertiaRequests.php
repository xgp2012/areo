<?php

namespace App\Http\Middleware;

use App\Support\Branding;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        $user = $request->user();

        return array_merge(parent::share($request), [
            'app' => [
                // 名称 / 标语 / 邮箱 / 图标 / 配色都走 Branding：Blade 外壳
                // 渲染 favicon 与内联 CSS 变量时读的是同一份值，不会两处不一致。
                'name' => Branding::name(),
                'tagline' => Branding::tagline(),
                'support_email' => Branding::supportEmail(),
                'icon' => Branding::iconUrl(),
                'theme' => Branding::theme(),
            ],
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->displayName(),
                    'email' => $user->email,
                    'is_admin' => (bool) $user->is_admin,
                    'balance' => number_format((float) $user->balance, 2),
                ] : null,
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                // The node install command is far too long for a toast; the
                // nodes screen renders it in a copyable block instead.
                'install_command' => fn () => $request->session()->get('install_command'),
                'install_expires_at' => fn () => $request->session()->get('install_expires_at'),
            ],
        ]);
    }
}

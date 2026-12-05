<?php

namespace App\Http\Middleware;

use App\Models\Setting;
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
                'name' => Setting::get('site_name', config('app.name')),
                'tagline' => Setting::get('site_tagline', '全球加速 · 一个面板管理所有节点'),
                'support_email' => Setting::get('support_email', 'support@aero.test'),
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

<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Rotates the token that addresses the subscription feed.
 *
 * `sub_token` is a bearer secret: whoever holds the URL gets the node list.
 * Until now there was no way to revoke one — a leaked link stayed valid for the
 * life of the account. Rotating it invalidates the old URL immediately; the
 * Shadowsocks password (`secret`) is deliberately left alone so the nodes a
 * client already imported keep working until it re-imports.
 */
class SubscriptionTokenController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $user = $request->user();

        $user->forceFill(['sub_token' => Str::random(32)])->save();

        // Not back(): if the previous page happened to be the old subscription
        // URL, that page is now a 404. The dashboard is where the button lives.
        return redirect()->route('dashboard')
            ->with('success', '订阅令牌已重置，旧订阅地址立即失效，请在客户端重新导入。');
    }
}

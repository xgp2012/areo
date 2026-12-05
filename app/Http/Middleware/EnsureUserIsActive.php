<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs out an account that has been disabled mid-session.
 *
 * `is_active` used to be checked in exactly two places: right after a login
 * attempt, and inside `User::canConnect()` for the subscription feed. Nothing
 * on the authenticated path looked at it, so disabling somebody — including an
 * administrator — only took effect the next time they logged in. With the
 * remember-me cookie (400 days) they could come back even after clearing their
 * session.
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || $user->is_active) {
            return $next($request);
        }

        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->withErrors([
            'email' => '该账户已被停用，请联系客服。',
        ]);
    }
}

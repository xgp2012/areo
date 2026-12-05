<?php

namespace App\Http\Middleware;

use App\Support\Installer;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends every visitor to the wizard while the panel has no install lock.
 *
 * This sits in the global stack, ahead of the `web` group, because a panel that
 * has not been installed yet has no APP_KEY (so encrypted cookies cannot be
 * decrypted) and no database (so the database session driver would fail).
 * Without this guard, a fresh upload would answer every request with a 500.
 */
class RedirectToInstaller
{
    public function __construct(private readonly Installer $installer) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->installer->isInstalled() || $this->shouldPassThrough($request)) {
            return $next($request);
        }

        /*
         * Node agents talk to `api/*` with no browser and no cookie jar, so a
         * 302 to /install was followed silently: the agent posted its traffic
         * report to the installer page and recorded nothing. Answer in the
         * language the caller speaks — JSON, and 503 (the service is not
         * ready) rather than a redirect or a 404 the agent might retry forever.
         */
        if ($request->is('api/*')) {
            return response()->json(['message' => '面板尚未安装完成'], 503);
        }

        return redirect()->route('install');
    }

    private function shouldPassThrough(Request $request): bool
    {
        return $request->is('install', 'install/*')
            || $request->is('up')
            || $request->is('build/*')
            || $request->is('favicon.ico', 'robots.txt', '*.css', '*.js', '*.woff', '*.woff2', '*.map');
    }
}

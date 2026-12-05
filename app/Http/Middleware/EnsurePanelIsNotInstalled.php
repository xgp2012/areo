<?php

namespace App\Http\Middleware;

use App\Support\Installer;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Closes the install wizard once the lock file exists.
 *
 * Returns 404 rather than 403 so an installed panel does not advertise that it
 * ships an installer at all.
 */
class EnsurePanelIsNotInstalled
{
    public function __construct(private readonly Installer $installer) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_if($this->installer->isInstalled(), 404);

        return $next($request);
    }
}

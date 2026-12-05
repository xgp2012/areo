<?php

namespace App\Http\Controllers;

use App\Models\NodeProvisionToken;
use App\Services\NodeInstallScript;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves the one-line node installer.
 *
 * Public by necessity: the server running `curl … | bash` has no session and
 * no cookie jar. The token in the URL is the credential — single use, two hour
 * lifetime — and an unknown or spent token is a plain 404 so the endpoint
 * cannot be used to discover which tokens exist.
 */
class NodeInstallController extends Controller
{
    public function __invoke(Request $request, string $token, NodeInstallScript $script): Response
    {
        $provision = NodeProvisionToken::query()->where('token', $token)->first();

        abort_if($provision === null || ! $provision->isUsable(), 404);

        return response($script->render($provision, $request->getSchemeAndHttpHost()), 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store, max-age=0',
        ]);
    }
}

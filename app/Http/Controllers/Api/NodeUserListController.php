<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Node;
use App\Services\NodeUserDirectory;
use App\Services\RealityDestChecker;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The account list a node should be running.
 *
 * The agent polls this every minute. The poll is also the heartbeat: it stamps
 * `nodes.last_seen_at`, which is what the admin screen reads to decide whether
 * a node is alive. A separate heartbeat endpoint would have to be kept in sync
 * with this one for no benefit.
 *
 * The response carries an ETag equal to the config revision. The agent echoes
 * it back as `If-None-Match`, so a node whose accounts have not changed gets a
 * bodyless 304 instead of re-downloading the whole client list every minute.
 */
class NodeUserListController extends Controller
{
    public function __invoke(Request $request, Node $node, NodeUserDirectory $directory): Response
    {
        if (! $node->is_active) {
            return response()->json(['message' => '节点已停用。'], 403);
        }

        $token = $request->bearerToken() ?? $request->input('token');

        if (! is_string($token) || ! $node->password || ! hash_equals($node->password, $token)) {
            return response()->json(['message' => '节点密钥无效。'], 401);
        }

        // Stamped before the 304 branch: a node that has nothing new to say is
        // still alive, and that is the whole point of the heartbeat.
        $node->forceFill(['last_seen_at' => now()])->save();

        /*
         * REALITY 伪装目标的探测搭这趟顺风车：节点每分钟都会来一次，所以面板
         * 不需要任何 cron 就有了定时器。`defer()` 让它在响应发出之后才跑——
         * 一次 TLS 握手要几百毫秒到几秒，绝不能挡在节点的轮询路径上。
         *
         * 放在 304 分支之前：稳态下节点拿到的都是 304，而那正是最常见的情形。
         * 测试里跳过，否则单测会真的去连目标站点。
         */
        if (! app()->runningUnitTests()) {
            defer(fn () => app(RealityDestChecker::class)->checkIfStale($node));
        }

        $payload = $directory->payload($node);
        $etag = '"'.$payload['revision'].'"';

        $headers = [
            'ETag' => $etag,
            'Cache-Control' => 'no-cache, private',
        ];

        if ($this->matches($request->header('If-None-Match'), $etag)) {
            return response('', 304, $headers);
        }

        return response()->json($payload, 200, $headers);
    }

    /**
     * Whether the client already holds this revision.
     *
     * Compares against the bare revision as well as the quoted tag: agents in
     * the field were shipped with the unquoted form, and a 304 is a cache hint
     * — being lenient here costs nothing and avoids re-downloading for them.
     */
    private function matches(?string $header, string $etag): bool
    {
        if ($header === null || $header === '') {
            return false;
        }

        $bare = trim($etag, '"');

        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);

            if ($candidate === $etag || $candidate === $bare) {
                return true;
            }
        }

        return false;
    }
}

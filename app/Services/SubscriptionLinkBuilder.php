<?php

namespace App\Services;

use App\Models\Node;
use App\Models\User;
use App\Support\NodeProtocol;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Builds the artefacts a client needs to connect: a base64 Shadowsocks
 * subscription payload plus the share links for every active node.
 */
class SubscriptionLinkBuilder
{
    /**
     * @return Collection<int, array{name:string,group:string,country_code:string,host:string,port:int,method:string,link:string,load:int,health:string}>
     */
    public function nodes(User $user): Collection
    {
        return $this->eligibleNodes($user)
            ->flatMap(fn (Node $node) => $this->endpoints($user, $node))
            ->values();
    }

    /**
     * 一个节点可能有多个监听端口：每个端口一条线路，客户端自己选能通的那条。
     *
     * 只有一个端口时名字保持原样（老订阅逐字节不变）；多端口时给名字加上
     * `:对外端口` 后缀，否则 Clash / sing-box 里会重名、后一条盖掉前一条。
     *
     * @return list<array<string, mixed>>
     */
    private function endpoints(User $user, Node $node): array
    {
        $multiple = $node->hasMultiplePorts();

        return array_map(fn (array $pair): array => [
            'id' => $node->id,
            'name' => $multiple ? $node->name.' :'.$pair['public'] : $node->name,
            'group' => $node->group,
            'country_code' => $node->country_code,
            'host' => $node->host,
            // 客户端连的是对外端口（NAT 映射后），不是节点上的监听端口。
            'port' => $pair['public'],
            'method' => $node->method,
            'plugin' => $node->plugin,
            // 客户端看到的是 ss:// 还是 vless://，取决于节点协议。
            'protocol' => $node->protocol,
            'scheme' => $node->linkScheme(),
            'load' => (int) $node->load,
            'health' => $node->health(),
            'link' => $this->link($user, $node, $pair['public'], $multiple ? $node->name.' :'.$pair['public'] : $node->name),
        ], $node->endpointPairs());
    }

    /**
     * The lines this account may use, as models.
     *
     * Public so the Clash / sing-box renderers build from exactly the same
     * eligibility rule instead of re-deriving it (two rules would drift, and
     * the difference would only show up as a customer missing a line).
     *
     * @return Collection<int, Node>
     */
    public function nodesFor(User $user): Collection
    {
        return $this->eligibleNodes($user);
    }

    /**
     * The lines this account may use.
     *
     * A plan scopes them; a plan with nothing assigned (or an account with no
     * current plan at all) falls back to every active node, so upgrading the
     * panel never leaves existing customers with an empty subscription.
     *
     * @return Collection<int, Node>
     */
    private function eligibleNodes(User $user): Collection
    {
        $query = Node::query()->active()->ordered();

        /*
         * 用满流量上限的节点不再发出去：`traffic_cap_gb = 0` 是不限量，
         * 别把它当成"已经超了"。判断放在 SQL 里，不加载整张节点表。
         */
        $query->where(function ($builder): void {
            $builder->where('traffic_cap_gb', 0)
                ->orWhereRaw('traffic_used_bytes < traffic_cap_gb * 1073741824');
        });

        $planNodes = $user->activePlan()?->nodes()->pluck('nodes.id') ?? collect();

        if ($planNodes->isNotEmpty()) {
            $query->whereIn('nodes.id', $planNodes->all());
        }

        return $query->get();
    }

    /**
     * The share URI for one line, in the scheme its protocol speaks.
     *
     * Shadowsocks keeps the `ss://base64url(method:secret)@host:port#name`
     * shape; VLESS nodes hand out `vless://uuid@host:port?…` instead, because a
     * REALITY client needs the public key, the short id and the SNI to make
     * its handshake look like a visit to that site.
     */
    public function link(User $user, Node $node, ?int $publicPort = null, ?string $displayName = null): string
    {
        return match ($node->protocol) {
            NodeProtocol::VLESS_REALITY => $this->vlessLink($user, $node, $publicPort, $displayName, [
                'encryption' => 'none',
                'security' => 'reality',
                'sni' => $node->primaryServerName(),
                // The TLS fingerprint a client should imitate; `chrome` is what
                // every GUI client defaults to and what REALITY is tuned for.
                'fp' => 'chrome',
                'pbk' => (string) $node->reality_public_key,
                'sid' => (string) $node->reality_short_id,
                'type' => 'tcp',
                'flow' => 'xtls-rprx-vision',
            ]),
            NodeProtocol::VLESS_WS => $this->vlessLink($user, $node, $publicPort, $displayName, [
                'encryption' => 'none',
                // No TLS on the node itself: whatever fronts it terminates TLS.
                'security' => 'none',
                'type' => 'ws',
                'path' => (string) ($node->ws_path ?: '/aero'),
            ]),
            default => $this->shadowsocksLink($user, $node, $publicPort, $displayName),
        };
    }

    private function shadowsocksLink(User $user, Node $node, ?int $publicPort = null, ?string $displayName = null): string
    {
        $credentials = base64_encode($node->method.':'.$user->secret);
        $credentials = rtrim(strtr($credentials, '+/', '-_'), '=');

        return sprintf(
            'ss://%s@%s:%d#%s',
            $credentials,
            $node->host,
            $publicPort ?? $node->publicPort(),
            rawurlencode($displayName ?? $node->name),
        );
    }

    /**
     * @param  array<string, string>  $params
     */
    private function vlessLink(User $user, Node $node, ?int $publicPort, ?string $displayName, array $params): string
    {
        return sprintf(
            'vless://%s@%s:%d?%s#%s',
            (string) $user->uuid,
            $node->host,
            $publicPort ?? $node->publicPort(),
            http_build_query($params, '', '&', PHP_QUERY_RFC3986),
            rawurlencode($displayName ?? (string) $node->name),
        );
    }

    /** Base64 encoded newline separated link list — what `curl`-style clients expect. */
    public function payload(User $user): string
    {
        $links = $this->nodes($user)->pluck('link')->implode("\n");

        return base64_encode($links);
    }

    public function url(User $user): string
    {
        return route('subscription.show', ['token' => $user->sub_token]);
    }

    /** Quick import string used by the dashboard "one-tap import" affordance. */
    public function qrPayload(User $user): string
    {
        return $this->url($user);
    }

    public function clientSnippet(User $user): string
    {
        return sprintf(
            'curl -fsSL %s -A "%s" | base64 -d',
            $this->url($user),
            'AeroPanel/'.Str::of(config('app.name'))->slug(),
        );
    }
}

<?php

namespace App\Services;

use App\Models\Node;
use App\Models\NodeProvisionToken;
use App\Models\User;
use App\Support\CountryNames;
use App\Support\NodeKernel;
use App\Support\NodeProtocol;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Issues and redeems the one-time credentials behind "install a node".
 *
 * The panel never asks the operator for the node's IP: the server that runs
 * the command knows its own address, so it reports it back and the node row is
 * created at that moment. Everything else (name, group, port, cipher) is
 * carried by the token so the installer has nothing to ask about.
 */
final class NodeProvisioner
{
    /**
     * How long a generated command stays valid.
     *
     * Long enough to paste it into a terminal and watch apt finish, short
     * enough that a leaked shell history entry is worthless by tomorrow.
     */
    public const TOKEN_TTL_MINUTES = 120;

    /**
     * 自动生成的节点名长这样：`节点 03`。
     *
     * 注册时只有这种名字才允许被国家名改写，运营者手动起过的名字不能被覆盖。
     */
    private const AUTO_NAME_PATTERN = '/^节点 \d+$/u';

    /**
     * The values the one-click button installs with.
     *
     * Nothing here is asked of the operator: the port is the first one no node
     * holds yet, so two quick installs cannot land on the same port and leave
     * one of them silently unbindable.
     *
     * REALITY starts at 443 rather than the shadowsocks base port: TLS on an
     * unusual port is itself a fingerprint, and 443 is what a client's SNI
     * camouflage looks like it belongs on. If something already holds 443 the
     * search simply continues upwards.
     *
     * @return array{name:string,group:string,country_code:string,port:int,method:string,protocol:string,reality_dest:?string,ws_path:?string}
     */
    public function quickDefaults(?string $protocol = null): array
    {
        $protocol = NodeProtocol::isKnown($protocol) ? $protocol : NodeProtocol::SHADOWSOCKS;

        $base = $protocol === NodeProtocol::VLESS_REALITY
            ? 443
            : (int) config('panel.node.port_base', 8388);

        $takenPorts = Node::query()->pluck('port')->map(fn (int|string|null $port): int => (int) $port)->all();
        $port = $base;

        // 65535 是硬上限：全部占满时不再往后找，交给运营者去手工腾一个端口。
        while ($port < 65535 && in_array($port, $takenPorts, true)) {
            $port++;
        }

        $takenNames = Node::query()->pluck('name')->all();
        $sequence = Node::query()->count() + 1;

        do {
            $name = '节点 '.str_pad((string) $sequence, 2, '0', STR_PAD_LEFT);
            $sequence++;
        } while (in_array($name, $takenNames, true));

        return [
            'name' => $name,
            'group' => (string) config('panel.node.default_group', '默认'),
            'country_code' => 'XX',
            'port' => $port,
            'method' => (string) config('panel.node.default_method', 'aes-256-gcm'),
            'protocol' => $protocol,
            'reality_dest' => $protocol === NodeProtocol::VLESS_REALITY
                ? (string) config('panel.node.reality_dest', 'www.microsoft.com:443')
                : null,
            'ws_path' => $protocol === NodeProtocol::VLESS_WS ? '/aero' : null,
            'kernel' => NodeKernel::normalize((string) config('panel.node.default_kernel', NodeKernel::XRAY)),
        ];
    }

    /**
     * @param  array{name:string,group:string,country_code:string,port:int,method:string,protocol?:string,reality_dest?:?string,ws_path?:?string}  $attributes
     */
    public function issue(array $attributes, ?User $creator = null): NodeProvisionToken
    {
        $protocol = NodeProtocol::isKnown($attributes['protocol'] ?? null)
            ? (string) $attributes['protocol']
            : NodeProtocol::SHADOWSOCKS;

        return NodeProvisionToken::create([
            'token' => Str::random(48),
            'name' => $attributes['name'],
            'group' => $attributes['group'],
            'country_code' => strtoupper($attributes['country_code']),
            'port' => (int) $attributes['port'],
            'method' => $attributes['method'],
            'protocol' => $protocol,
            'kernel' => NodeKernel::normalize($attributes['kernel'] ?? null),
            'reality_dest' => $attributes['reality_dest'] ?? null,
            'ws_path' => $attributes['ws_path'] ?? null,
            'created_by' => $creator?->id,
            'expires_at' => now()->addMinutes(self::TOKEN_TTL_MINUTES),
        ]);
    }

    /**
     * The one-liner an operator pastes into a fresh server's shell.
     *
     * The base URL comes from the request that asked for it, not from
     * `APP_URL`: an operator browsing the real domain must not receive a
     * command pointing at whatever `APP_URL` was left at, because the node
     * would fail to reach the panel and the token would burn.
     */
    public function command(NodeProvisionToken $token, string $baseUrl): string
    {
        $path = route('nodes.install', ['token' => $token->token], false);

        return 'curl -fsSL '.rtrim($baseUrl, '/').$path.' | bash';
    }

    /**
     * Create the node from a redeemed token.
     *
     * Returns null when the token is unknown, expired or already spent — all
     * three are the same answer to the caller, so a leaked URL cannot be used
     * to probe which tokens exist.
     *
     * `$country` is the installer's own guess, and it is only trusted when the
     * token still carries the placeholder `XX`: an operator who already named
     * the region must not have it overwritten by an egress-IP lookup.
     *
     * @return array{node: Node, report_token: string}|null
     */
    public function register(
        string $token,
        string $fallbackHost,
        ?string $reportedHost = null,
        ?string $country = null,
    ): ?array {
        return DB::transaction(function () use ($token, $fallbackHost, $reportedHost, $country) {
            $provision = NodeProvisionToken::query()
                ->where('token', $token)
                ->lockForUpdate()
                ->first();

            if ($provision === null || ! $provision->isUsable()) {
                return null;
            }

            $adopted = $this->adoptCountry($provision, $country);

            $node = Node::create([
                'name' => $provision->name,
                'group' => $provision->group,
                'country_code' => $adopted ?? $provision->country_code,
                'host' => $reportedHost ?: $fallbackHost,
                'port' => $provision->port,
                'method' => $provision->method,
                // 协议由令牌带过来；REALITY 的密钥对由 Node 的 creating 钩子生成。
                'protocol' => $provision->protocol ?: NodeProtocol::SHADOWSOCKS,
                // 内核同理：令牌没带（老令牌）就按 xray。
                'kernel' => NodeKernel::normalize($provision->kernel),
                'reality_dest' => $provision->reality_dest,
                'ws_path' => $provision->ws_path,
                'is_active' => true,
                'last_seen_at' => now(),
            ]);

            if ($adopted !== null) {
                $this->renameFromCountry($node, $adopted);
            }

            $provision->forceFill([
                'used_at' => now(),
                'node_id' => $node->id,
            ])->save();

            return ['node' => $node, 'report_token' => (string) $node->password];
        });
    }

    /**
     * The country code the installer is allowed to set, or null to keep the
     * token's own value.
     *
     * A malformed guess is dropped rather than rejected: the node is already
     * installed at this point, and a broken region label is not worth failing
     * the registration over.
     */
    private function adoptCountry(NodeProvisionToken $provision, ?string $reported): ?string
    {
        $code = $reported === null ? '' : strtoupper(trim($reported));

        if (preg_match('/^[A-Z]{2}$/', $code) !== 1) {
            return null;
        }

        return strtoupper((string) $provision->country_code) === 'XX' ? $code : null;
    }

    /**
     * Give an automatically named node a region-flavoured name.
     *
     * The sequence number is the node id, not the count of nodes: a node that
     * was deleted must not make two lines share "节点 03" in the UI.
     */
    private function renameFromCountry(Node $node, string $country): void
    {
        $name = CountryNames::zh($country);

        if ($name === null || preg_match(self::AUTO_NAME_PATTERN, (string) $node->name) !== 1) {
            return;
        }

        $node->forceFill([
            'name' => $name.' · '.str_pad((string) $node->id, 2, '0', STR_PAD_LEFT),
        ])->save();
    }
}

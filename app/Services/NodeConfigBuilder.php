<?php

namespace App\Services;

use App\Models\Node;
use App\Support\NodeKernel;
use App\Support\NodeProtocol;
use RuntimeException;

/**
 * 节点该跑的那份配置——按内核分发：Xray（默认，本类自己生成）或 sing-box
 * （交给 {@see SingBoxConfigBuilder}）。
 *
 * 生成逻辑放在面板而不是 shell agent 里，是为了能被单测覆盖：agent 只负责把
 * 拿到的东西落盘并重启服务。在节点上发现配置错一次，代价比在这里写错一次高
 * 得多，而 heredoc 里的 JSON 没法单测。
 *
 * `stats` + `policy.levels.0.statsUser*` are what make per-account counters
 * available; without them `statsquery` returns totals only and every account
 * on the node would report zero. The per-account key is the account `uuid` for
 * every protocol — shadowsocks uses it as `email`, VLESS as `email` too — so
 * the traffic report can bill the right row whichever inbound is in use.
 */
final class NodeConfigBuilder
{
    /** Loopback port the agent queries for counters. */
    private const API_PORT = 10085;

    /** REALITY's TLS-in-TLS mitigation; without it Vision clients fail. */
    private const REALITY_FLOW = 'xtls-rprx-vision';

    /**
     * sing-box 分支。给默认值是为了让单测能直接 `new NodeConfigBuilder`：
     * 容器会正常注入，测试里用不上就退化成懒加载。
     */
    public function __construct(private readonly ?SingBoxConfigBuilder $singBox = null) {}

    public function apiAddress(): string
    {
        return '127.0.0.1:'.self::API_PORT;
    }

    /**
     * @param  list<array{uuid:string,secret:string,email:string}>  $users
     * @param  bool  $incrementalUsers  打开时把 `HandlerService` 也暴露给 agent，
     *                                  它才能用 `xray api adu/rmu` 增量增删用户。
     *                                  由调用方从 config 读出来传进来：这个类保持
     *                                  无框架依赖，纯逻辑单测才能直接 new。
     * @return array<string, mixed>
     */
    public function build(Node $node, array $users, bool $incrementalUsers = false): array
    {
        // 换内核不改线协议：客户端拿到的 `vless://…` 完全一样，只是服务端实现换了。
        if (NodeKernel::normalize($node->kernel) === NodeKernel::SINGBOX) {
            return ($this->singBox ?? new SingBoxConfigBuilder)->build($node, $users);
        }

        return [
            'log' => ['loglevel' => 'warning'],
            // `(object)` so the key encodes as `{}` — an empty PHP array would
            // become `[]` and Xray rejects that.
            'stats' => (object) [],
            'api' => ['tag' => 'api', 'services' => $this->apiServices($incrementalUsers)],
            'policy' => [
                // `(object)` keeps "0" as an object key; a PHP int key would
                // encode as a list and Xray would see no policy level at all.
                'levels' => (object) ['0' => [
                    'statsUserUplink' => true,
                    'statsUserDownlink' => true,
                ]],
                'system' => [
                    'statsInboundUplink' => true,
                    'statsInboundDownlink' => true,
                ],
            ],
            'inbounds' => [
                $this->apiInbound(),
                ...$this->nodeInbounds($node, $users),
            ],
            'outbounds' => [
                ['protocol' => 'freedom', 'tag' => 'direct'],
            ],
        ];
    }

    /**
     * API 服务列表。
     *
     * `HandlerService` 是「运行时增删用户」（`xray api adu/rmu`）的前提。
     * 默认**不出现**：那个开关关着时 agent 走整份配置 + 重启，多开一个能改
     * 运行时状态的接口只是多一个面。
     *
     * @return list<string>
     */
    private function apiServices(bool $incrementalUsers): array
    {
        return $incrementalUsers
            ? ['HandlerService', 'StatsService']
            : ['StatsService'];
    }

    /** @return array<string, mixed> */
    private function apiInbound(): array
    {
        return [
            'tag' => 'api',
            'listen' => '127.0.0.1',
            'port' => self::API_PORT,
            'protocol' => 'dokodemo-door',
            'settings' => ['address' => '127.0.0.1'],
        ];
    }

    /**
     * 每个监听端口一个 inbound。
     *
     * 外网 443/80 常常不可用（服务商封禁）或 NAT 只映射了某个高位端口，所以
     * 一台节点可以同时听多个端口，订阅里每个端口一条线路，客户端哪条能通就用
     * 哪条。tag 必须唯一，附加端口带 `-<port>` 后缀；账户列表完全一样——
     * Xray 的按用户统计按 email 聚合，与 inbound 数量无关。
     *
     * @param  list<array{uuid:string,secret:string,email:string}>  $users
     * @return list<array<string, mixed>>
     */
    private function nodeInbounds(Node $node, array $users): array
    {
        $primary = (int) $node->port;
        $inbounds = [];

        foreach ($node->listeningPorts() as $port) {
            $inbound = $this->nodeInbound($node, $users);
            $inbound['port'] = $port;

            if ($port !== $primary) {
                $inbound['tag'] = $inbound['tag'].'-'.$port;
            }

            $inbounds[] = $inbound;
        }

        return $inbounds;
    }

    /**
     * @param  list<array{uuid:string,secret:string,email:string}>  $users
     * @return array<string, mixed>
     */
    private function nodeInbound(Node $node, array $users): array
    {
        return match ($node->protocol) {
            NodeProtocol::VLESS_REALITY => $this->vlessRealityInbound($node, $users),
            NodeProtocol::VLESS_WS => $this->vlessWsInbound($node, $users),
            default => $this->shadowsocksInbound($node, $users),
        };
    }

    /**
     * @param  list<array{uuid:string,secret:string,email:string}>  $users
     * @return array<string, mixed>
     */
    private function shadowsocksInbound(Node $node, array $users): array
    {
        return [
            'tag' => 'ss-in',
            'listen' => '0.0.0.0',
            'port' => (int) $node->port,
            'protocol' => 'shadowsocks',
            'settings' => [
                'method' => $node->method,
                'network' => 'tcp,udp',
                // The account uuid is the stats key, which is how the traffic
                // report finds the account to bill.
                'clients' => array_map(static fn (array $user): array => [
                    'password' => $user['secret'],
                    'email' => $user['uuid'],
                ], $users),
            ],
        ];
    }

    /**
     * VLESS + REALITY: a TLS 1.3 handshake borrowed from a real site.
     *
     * `serverNames` and `shortIds` must be JSON **arrays** — Xray rejects a
     * string there, and the failure only shows up on the node.
     *
     * @param  list<array{uuid:string,secret:string,email:string}>  $users
     * @return array<string, mixed>
     */
    private function vlessRealityInbound(Node $node, array $users): array
    {
        if (blank($node->reality_private_key) || blank($node->reality_public_key)) {
            /*
             * 密钥由 Node 的 creating / updating 钩子生成，正常路径下不可能为空。
             * 这里明确报错而不是"顺手生成并写库"：builder 是纯函数（有单测），
             * 一次 GET 轮询不该产生写入；而且悄悄换掉私钥会让已经发出去的订阅
             * 链接里那把 pbk 全部失效。
             */
            throw new RuntimeException(
                '节点 #'.$node->id.' 是 REALITY 协议但缺少密钥对，请保存一次该节点以重新生成。',
            );
        }

        return [
            'tag' => 'vless-in',
            'listen' => '0.0.0.0',
            'port' => (int) $node->port,
            'protocol' => 'vless',
            'settings' => [
                'decryption' => 'none',
                'clients' => array_map(static fn (array $user): array => [
                    'id' => $user['uuid'],
                    'email' => $user['uuid'],
                    'flow' => self::REALITY_FLOW,
                ], $users),
            ],
            'streamSettings' => [
                'network' => 'tcp',
                'security' => 'reality',
                'realitySettings' => [
                    'dest' => (string) $node->reality_dest,
                    'serverNames' => $node->serverNames(),
                    'privateKey' => (string) $node->reality_private_key,
                    'shortIds' => [(string) $node->reality_short_id],
                    // `show` false keeps the node from advertising what it is.
                    'show' => false,
                ],
            ],
        ];
    }

    /**
     * VLESS over WebSocket, for a node that sits behind a CDN or a reverse
     * proxy which terminates TLS. On its own the path is plain HTTP.
     *
     * @param  list<array{uuid:string,secret:string,email:string}>  $users
     * @return array<string, mixed>
     */
    private function vlessWsInbound(Node $node, array $users): array
    {
        $path = (string) ($node->ws_path ?: '/aero');

        return [
            'tag' => 'vless-in',
            'listen' => '0.0.0.0',
            'port' => (int) $node->port,
            'protocol' => 'vless',
            'settings' => [
                'decryption' => 'none',
                // No `flow`: Vision only applies to raw TCP + REALITY.
                'clients' => array_map(static fn (array $user): array => [
                    'id' => $user['uuid'],
                    'email' => $user['uuid'],
                ], $users),
            ],
            'streamSettings' => [
                'network' => 'ws',
                'security' => 'none',
                'wsSettings' => ['path' => $path],
            ],
        ];
    }
}

<?php

namespace App\Services;

use App\Models\Node;
use App\Support\NodeProtocol;
use RuntimeException;

/**
 * Builds the Xray configuration a node should run.
 *
 * Lives on the panel rather than in the shell agent so it can be tested: the
 * agent only writes the file it is handed and restarts the service. Getting
 * this wrong on a node is expensive to debug, and a shell heredoc cannot be
 * unit tested.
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
                $this->nodeInbound($node, $users),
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

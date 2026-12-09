<?php

namespace App\Services;

use App\Models\Node;
use App\Support\NodeProtocol;

/**
 * sing-box 内核的节点配置。
 *
 * 与 {@see NodeConfigBuilder}（Xray）的分工：同一个**线协议**，两个服务端实现。
 * 客户端完全无感——订阅里的 `vless://…` 一个字节都不用变，因为 REALITY 的握手
 * 是两个内核各自实现的同一套东西。
 *
 * 两个内核在面板侧的差别只有三处：
 *   1. 配置 schema（这里）；
 *   2. 校验命令（`sing-box check -c` vs `xray run -test -c`）；
 *   3. 按用户计量的读取方式（sing-box 是 gRPC，需要助手）。
 *
 * 统计键与 Xray 保持一致：`users[].name` 写成 uuid，于是
 * `user>>>uuid>>>traffic>>>uplink` 这条路径不变，agent 的解析逻辑不用改。
 */
final class SingBoxConfigBuilder
{
    /** 与 Xray 那边同一个端口：agent 的 `--server` 参数不用跟着内核变。 */
    private const API_PORT = 10085;

    private const DEFAULT_WS_PATH = '/aero';

    private const DEFAULT_METHOD = 'aes-256-gcm';

    /** REALITY 的 Vision 流控，只有裸 TCP 才有意义。 */
    private const REALITY_FLOW = 'xtls-rprx-vision';

    public function apiAddress(): string
    {
        return '127.0.0.1:'.self::API_PORT;
    }

    /**
     * @param  list<array{uuid:string,secret:string,email:string}>  $users
     * @return array<string, mixed>
     */
    public function build(Node $node, array $users): array
    {
        $inbounds = $this->nodeInbounds($node, $users);

        return [
            'log' => ['level' => 'warn', 'timestamp' => true],
            'inbounds' => $inbounds,
            'outbounds' => [
                ['type' => 'direct', 'tag' => 'direct'],
            ],
            'route' => ['final' => 'direct'],
            'experimental' => [
                'v2ray_api' => [
                    'listen' => '127.0.0.1',
                    'listen_port' => self::API_PORT,
                    'stats' => [
                        'enabled' => true,
                        // `name` 就是统计键，我们用 uuid，和 Xray 的 email 对齐。
                        'users' => array_map(static fn (array $user): string => $user['uuid'], $users),
                        // 每个监听端口的 tag 都要列上，否则只统计到其中一个。
                        'inbounds' => array_map(static fn (array $inbound): string => $inbound['tag'], $inbounds),
                    ],
                ],
            ],
        ];
    }

    /**
     * 每个监听端口一个 inbound（tag 唯一），账户列表完全一样。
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
            $inbound['listen_port'] = $port;

            if ($port !== $primary) {
                $inbound['tag'] = $inbound['tag'].'-'.$port;
            }

            $inbounds[] = $inbound;
        }

        return $inbounds;
    }

    /** @return array<string, mixed> */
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
    private function vlessRealityInbound(Node $node, array $users): array
    {
        [$server, $port] = self::destParts((string) $node->reality_dest);

        return [
            'type' => 'vless',
            'tag' => 'vless-in',
            'listen' => '0.0.0.0',
            'listen_port' => (int) $node->port,
            'users' => array_map(static fn (array $user): array => [
                // name 是统计键；uuid 才是凭据。
                'name' => $user['uuid'],
                'uuid' => $user['uuid'],
                'flow' => self::REALITY_FLOW,
            ], $users),
            'tls' => [
                'enabled' => true,
                'server_name' => $node->primaryServerName(),
                'reality' => [
                    'enabled' => true,
                    // 伪装目标的握手，REALITY 会把无法认证的流量原样转给它。
                    'handshake' => ['server' => $server, 'server_port' => $port],
                    'private_key' => (string) $node->reality_private_key,
                    'short_id' => [(string) $node->reality_short_id],
                ],
            ],
        ];
    }

    /**
     * @param  list<array{uuid:string,secret:string,email:string}>  $users
     * @return array<string, mixed>
     */
    private function vlessWsInbound(Node $node, array $users): array
    {
        return [
            'type' => 'vless',
            'tag' => 'vless-in',
            'listen' => '0.0.0.0',
            'listen_port' => (int) $node->port,
            'users' => array_map(static fn (array $user): array => [
                'name' => $user['uuid'],
                'uuid' => $user['uuid'],
            ], $users),
            // 没有 tls 块：TLS 由前置的 CDN / 反代终止。
            'transport' => [
                'type' => 'ws',
                'path' => (string) ($node->ws_path ?: self::DEFAULT_WS_PATH),
            ],
        ];
    }

    /**
     * @param  list<array{uuid:string,secret:string,email:string}>  $users
     * @return array<string, mixed>
     */
    private function shadowsocksInbound(Node $node, array $users): array
    {
        /*
         * 不写 inbound 级的 `password`：那是一个"没有匹配到用户"时的兜底口令，
         * 拿到它的人能连上但**不产生按用户统计**——等于给面板开了个后门。
         * 只用 users[] 里的 per-user 口令。
         */
        return [
            'type' => 'shadowsocks',
            'tag' => 'ss-in',
            'listen' => '0.0.0.0',
            'listen_port' => (int) $node->port,
            'method' => (string) ($node->method ?: self::DEFAULT_METHOD),
            'users' => array_map(static fn (array $user): array => [
                'name' => $user['uuid'],
                'password' => $user['secret'],
            ], $users),
        ];
    }

    /**
     * `host:port` → `[host, port]`。没写端口按 443。
     *
     * @return array{0:string, 1:int}
     */
    private static function destParts(string $dest): array
    {
        $dest = trim($dest);

        if ($dest === '') {
            return ['', 443];
        }

        if (preg_match('/^\[(.+)\]:(\d+)$/', $dest, $matches) === 1) {
            return [$matches[1], (int) $matches[2]];
        }

        $parts = explode(':', $dest);

        if (count($parts) === 2 && ctype_digit($parts[1])) {
            return [$parts[0], (int) $parts[1]];
        }

        return [$dest, 443];
    }
}

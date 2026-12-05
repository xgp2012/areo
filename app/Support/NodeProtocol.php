<?php

namespace App\Support;

/**
 * The transports a node can run.
 *
 * Kept in one place because three layers have to agree on the key: the config
 * builder decides which Xray inbound to emit, the subscription builder decides
 * which URI scheme to hand the client, and the admin form decides which extra
 * fields to show. A typo in any one of them produces a node that installs but
 * never connects.
 *
 * `shadowsocks` stays the default so existing nodes and clients keep working.
 */
final class NodeProtocol
{
    public const SHADOWSOCKS = 'shadowsocks';

    public const VLESS_REALITY = 'vless-reality';

    public const VLESS_WS = 'vless-ws';

    /** @return list<string> */
    public static function keys(): array
    {
        return [self::SHADOWSOCKS, self::VLESS_REALITY, self::VLESS_WS];
    }

    public static function isKnown(?string $key): bool
    {
        return in_array($key, self::keys(), true);
    }

    public static function isVless(?string $key): bool
    {
        return $key === self::VLESS_REALITY || $key === self::VLESS_WS;
    }

    public static function label(?string $key): string
    {
        return match ($key) {
            self::VLESS_REALITY => 'VLESS + REALITY',
            self::VLESS_WS => 'VLESS + WebSocket',
            default => 'Shadowsocks',
        };
    }

    /** The URI scheme a client will see in its subscription. */
    public static function linkScheme(?string $key): string
    {
        return self::isVless($key) ? 'vless' : 'ss';
    }

    /**
     * The choices the admin form renders.
     *
     * The hints state the trade-off instead of selling the protocol: an
     * operator who picks REALITY should know it costs UDP, and one who picks
     * WebSocket should know it is only encrypted by whatever sits in front.
     *
     * @return list<array{key:string, label:string, hint:string}>
     */
    public static function options(): array
    {
        return [
            [
                'key' => self::SHADOWSOCKS,
                'label' => 'Shadowsocks',
                'hint' => '兼容性最好，支持 UDP；没有 TLS 伪装，容易被指纹识别。',
            ],
            [
                'key' => self::VLESS_REALITY,
                'label' => 'VLESS + REALITY',
                'hint' => '借用真实站点的证书伪装，抗主动探测与 SNI 封锁；仅 TCP，不支持 UDP。',
            ],
            [
                'key' => self::VLESS_WS,
                'label' => 'VLESS + WebSocket',
                'hint' => '给 CDN / 反向代理前置用；直连时链路上没有 TLS，务必配合 HTTPS 前置。',
            ],
        ];
    }
}

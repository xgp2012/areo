<?php

namespace App\Support;

/**
 * 节点内核：跑在节点上的代理程序。
 *
 * 与 {@see NodeProtocol} 的区别：协议是**线协议**（客户端要认的），内核是
 * **服务端实现**（客户端看不见）。同一个协议两个内核都能跑，所以换内核不需要
 * 换客户端。
 */
final class NodeKernel
{
    public const XRAY = 'xray';

    public const SINGBOX = 'singbox';

    /** @var list<string> */
    public const KEYS = [self::XRAY, self::SINGBOX];

    public static function label(string $kernel): string
    {
        return match ($kernel) {
            self::SINGBOX => 'sing-box',
            default => 'Xray',
        };
    }

    /**
     * 后台下拉用。
     *
     * @return list<array{value:string,label:string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (string $kernel): array => ['value' => $kernel, 'label' => self::label($kernel)],
            self::KEYS,
        );
    }

    public static function isValid(?string $kernel): bool
    {
        return in_array($kernel, self::KEYS, true);
    }

    public static function normalize(?string $kernel): string
    {
        return self::isValid($kernel) ? (string) $kernel : self::XRAY;
    }

    /** 节点上的二进制路径。 */
    public static function binary(string $kernel): string
    {
        return $kernel === self::SINGBOX ? '/usr/local/bin/sing-box' : '/usr/local/bin/xray';
    }

    /** systemd 单元名（`systemctl restart <name>`）。 */
    public static function service(string $kernel): string
    {
        return $kernel === self::SINGBOX ? 'sing-box' : 'xray';
    }

    /** 配置文件的落盘路径。 */
    public static function configPath(string $kernel): string
    {
        return $kernel === self::SINGBOX
            ? '/usr/local/etc/sing-box/config.json'
            : '/usr/local/etc/xray/config.json';
    }

    /**
     * 校验命令（占位 `%s` 是配置文件路径）。
     *
     * Xray 是 `run -test`，sing-box 是独立的 `check` 子命令——两者都不启动服务。
     */
    public static function checkCommand(string $kernel): string
    {
        return $kernel === self::SINGBOX
            ? 'sing-box check -c %s'
            : 'xray run -test -c %s';
    }
}

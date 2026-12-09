<?php

namespace App\Services;

use App\Models\Node;
use App\Models\User;
use App\Support\NodeProtocol;

/**
 * 把订阅渲染成客户端能直接加载的整份配置：Clash / mihomo 的 YAML 与
 * sing-box 的 JSON。
 *
 * 不复用 `SubscriptionLinkBuilder::payload()` 的分享链接，是因为那串 `ss://` /
 * `vless://` 要客户端自己解析，而 Clash 与 sing-box 要的是结构化的
 * proxies / outbounds。面板直接给整份配置，客户端「导入订阅」那一步就只剩
 * 下载，少一处可能解析失败的地方。
 *
 * 节点资格一律走 `SubscriptionLinkBuilder::nodesFor()`：同一条规则写两遍迟早
 * 会漂移，而漂移的表现是「某个客户少了一条线路」，几乎没人会发现。
 *
 * 端口一律走 `Node::publicPort()`：NAT 后面外网端口由服务商指定，与 Xray 的
 * 监听端口不同，写成 `port` 会让客户端连到那个只在内网存在的端口上。
 */
final class SubscriptionFormats
{
    /** 分组名，两种格式共用；Clash 的 `MATCH` 与 sing-box 的 `route.final` 都指向它。 */
    private const GROUP = '节点选择';

    /** 节点没配 ws 路径时的兜底，与 NodeConfigBuilder 保持一致。 */
    private const DEFAULT_WS_PATH = '/aero';

    /** 节点没填 method 时的兜底，避免生成一份 cipher 为空的配置。 */
    private const DEFAULT_METHOD = 'aes-256-gcm';

    /**
     * 字符串标量一律走 json_encode：JSON 的字符串字面量同时是合法的 YAML
     * 双引号标量，所以名字里带 `"`、`:`、`#` 都不会破坏文档。
     *
     * 手写转义迟早会漏一个字符，而漏掉的那一次表现为「整份配置加载失败」——
     * 客户端只会说订阅坏了，没人能从这个现象反推出是节点名里的一个引号。
     * `JSON_INVALID_UTF8_SUBSTITUTE` 兜住脏库里的非法 UTF-8：否则 json_encode
     * 返回 false，标量会变成空字符串，同样是坏文档。
     */
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    public function __construct(private readonly SubscriptionLinkBuilder $builder) {}

    /* ------------------------------------------------------------------ */
    /* Clash / mihomo */
    /* ------------------------------------------------------------------ */

    /**
     * 一份完整的 Clash 配置：端口、proxies、选择组和规则都要有。
     *
     * 只给 proxies 列表的「配置」在 Clash 里是加载不了的，客户端会直接报
     * 配置错误，所以哪怕账号一条线路都没有，这里也输出可加载的骨架。
     */
    public function clash(User $user): string
    {
        $entries = $this->entries($user);

        $lines = [
            'port: 7890',
            'socks-port: 7891',
            'allow-lan: false',
            'mode: rule',
            'log-level: info',
        ];

        /*
         * 空列表必须写成 `proxies: []`：只留一个 `proxies:` 在 YAML 里是 null，
         * Clash 内核解析阶段就会退出。订阅过期的账号要的正是一份「没有线路
         * 但能加载」的配置。
         */
        if ($entries === []) {
            $lines[] = 'proxies: []';
        } else {
            $lines[] = 'proxies:';

            foreach ($entries as $entry) {
                array_push($lines, ...$this->clashProxy($user, $entry['tag'], $entry['node'], $entry['port']));
            }
        }

        $lines[] = 'proxy-groups:';
        $lines[] = '  - name: '.$this->scalar(self::GROUP);
        $lines[] = '    type: select';
        $lines[] = '    proxies:';

        foreach ($entries as $entry) {
            $lines[] = '      - '.$this->scalar($entry['tag']);
        }

        // DIRECT 永远留在组里：全选代理时至少还有一条能用的出口。
        $lines[] = '      - DIRECT';
        $lines[] = 'rules:';
        $lines[] = '  - MATCH,'.self::GROUP;

        return implode("\n", $lines)."\n";
    }

    /**
     * 一个 proxy 条目。`name` 已由 entries() 去重，这里只管协议字段。
     *
     * @return list<string>
     */
    private function clashProxy(User $user, string $tag, Node $node, int $port): array
    {
        $lines = ['  - name: '.$this->scalar($tag)];

        return array_merge($lines, match ($node->protocol) {
            NodeProtocol::VLESS_REALITY => $this->clashReality($user, $node, $port),
            NodeProtocol::VLESS_WS => $this->clashWebSocket($user, $node, $port),
            default => $this->clashShadowsocks($user, $node, $port),
        });
    }

    /** @return list<string> */
    private function clashShadowsocks(User $user, Node $node, int $port): array
    {
        return [
            '    type: ss',
            '    server: '.$this->scalar((string) $node->host),
            '    port: '.$port,
            '    cipher: '.$this->scalar((string) ($node->method ?: self::DEFAULT_METHOD)),
            '    password: '.$this->scalar((string) $user->secret),
            '    udp: true',
        ];
    }

    /**
     * REALITY：TLS 指纹要伪装成 chrome，SNI 取节点的第一个 serverName，
     * 公钥和 short id 必须与节点配置里的那把密钥对一致，否则握手直接失败。
     *
     * @return list<string>
     */
    private function clashReality(User $user, Node $node, int $port): array
    {
        return [
            '    type: vless',
            '    server: '.$this->scalar((string) $node->host),
            '    port: '.$port,
            '    uuid: '.$this->scalar((string) $user->uuid),
            '    network: tcp',
            '    tls: true',
            // REALITY 只跑 TCP，声明 udp 会让客户端发出必然失败的 UDP 包。
            '    udp: false',
            '    flow: xtls-rprx-vision',
            '    servername: '.$this->scalar($node->primaryServerName()),
            '    client-fingerprint: chrome',
            '    reality-opts:',
            '      public-key: '.$this->scalar((string) $node->reality_public_key),
            '      short-id: '.$this->scalar((string) $node->reality_short_id),
        ];
    }

    /**
     * WebSocket 节点本身不终止 TLS，所以没有 tls / reality-opts / flow：
     * 加上 tls 会让客户端对着明文端口发起 TLS 握手。
     *
     * @return list<string>
     */
    private function clashWebSocket(User $user, Node $node, int $port): array
    {
        return [
            '    type: vless',
            '    server: '.$this->scalar((string) $node->host),
            '    port: '.$port,
            '    uuid: '.$this->scalar((string) $user->uuid),
            '    network: ws',
            '    udp: false',
            '    ws-opts:',
            '      path: '.$this->scalar($this->wsPath($node)),
        ];
    }

    /* ------------------------------------------------------------------ */
    /* sing-box */
    /* ------------------------------------------------------------------ */

    /** 一份完整的 sing-box 配置：outbounds 里必须有一个 selector 和一个 direct。 */
    public function singbox(User $user): string
    {
        $entries = $this->entries($user);

        $outbounds = [];
        $tags = [];

        foreach ($entries as $entry) {
            $outbounds[] = $this->outbound($user, $entry['tag'], $entry['node'], $entry['port']);
            $tags[] = $entry['tag'];
        }

        $selector = [
            'type' => 'selector',
            'tag' => self::GROUP,
            'outbounds' => [...$tags, 'direct'],
        ];

        /*
         * 没有节点时不能写 `default`：它必须指向 outbounds 里存在的 tag，而这时
         * 列表里只有 direct。省略后 sing-box 自己会选第一个出口。
         */
        if ($tags !== []) {
            $selector['default'] = $tags[0];
        }

        $outbounds[] = $selector;
        $outbounds[] = ['type' => 'direct', 'tag' => 'direct'];

        return (string) json_encode([
            'log' => ['level' => 'info'],
            'outbounds' => $outbounds,
            'route' => ['final' => self::GROUP],
        ], self::JSON_FLAGS | JSON_PRETTY_PRINT)."\n";
    }

    /**
     * @return array<string, mixed>
     */
    private function outbound(User $user, string $tag, Node $node, int $port): array
    {
        return match ($node->protocol) {
            NodeProtocol::VLESS_REALITY => [
                'type' => 'vless',
                'tag' => $tag,
                'server' => (string) $node->host,
                'server_port' => $port,
                'uuid' => (string) $user->uuid,
                'flow' => 'xtls-rprx-vision',
                'tls' => [
                    'enabled' => true,
                    'server_name' => $node->primaryServerName(),
                    'utls' => ['enabled' => true, 'fingerprint' => 'chrome'],
                    'reality' => [
                        'enabled' => true,
                        'public_key' => (string) $node->reality_public_key,
                        'short_id' => (string) $node->reality_short_id,
                    ],
                ],
            ],
            NodeProtocol::VLESS_WS => [
                'type' => 'vless',
                'tag' => $tag,
                'server' => (string) $node->host,
                'server_port' => $port,
                'uuid' => (string) $user->uuid,
                // 没有 tls 块：TLS 由前置的 CDN / 反代终止。
                'transport' => ['type' => 'ws', 'path' => $this->wsPath($node)],
            ],
            default => [
                'type' => 'shadowsocks',
                'tag' => $tag,
                'server' => (string) $node->host,
                'server_port' => $port,
                'method' => (string) ($node->method ?: self::DEFAULT_METHOD),
                'password' => (string) $user->secret,
            ],
        };
    }

    /* ------------------------------------------------------------------ */
    /* 共用 */
    /* ------------------------------------------------------------------ */

    /**
     * 账号当前可用的节点，附带一个在整份文档里唯一的 tag。
     *
     * 重名在真实面板里很常见（同一台机器的两条线路），而 Clash 的 proxies 与
     * sing-box 的 outbounds 都靠 name / tag 互相引用：重名会让后一条盖掉前
     * 一条，选择组里于是只剩一个入口。所以重复的追加 ` #2`、` #3`。
     *
     * @return list<array{tag:string, node:Node}>
     */
    private function entries(User $user): array
    {
        /*
         * 订阅过期或流量用尽时按「没有节点」渲染，而不是让控制器回一段空
         * 字符串：客户端拿到的必须仍是一份能加载的配置，只是里面没有线路。
         * 守卫放在这里而不是只放控制器，是为了让任何一个未来的调用方都
         * 拿不到一份把节点送给已停机账号的配置。
         */
        if (! $user->canConnect()) {
            return [];
        }

        $used = [];
        $entries = [];

        foreach ($this->builder->nodesFor($user) as $node) {
            $base = trim((string) $node->name);

            if ($base === '') {
                $base = '节点 #'.$node->id;
            }

            $multiple = $node->hasMultiplePorts();

            foreach ($node->endpointPairs() as $pair) {
                // 多端口时名字带上对外端口：Clash / sing-box 靠 name 互相引用，
                // 重名会让后一条盖掉前一条，选择组里于是只剩一个入口。
                $tag = $multiple ? $base.' :'.$pair['public'] : $base;
                $suffix = 1;

                while (isset($used[$tag])) {
                    $suffix++;
                    $tag = $base.' #'.$suffix;
                }

                $used[$tag] = true;
                $entries[] = ['tag' => $tag, 'node' => $node, 'port' => $pair['public']];
            }
        }

        return $entries;
    }

    private function wsPath(Node $node): string
    {
        $path = (string) $node->ws_path;

        return $path !== '' ? $path : self::DEFAULT_WS_PATH;
    }

    /**
     * 一个 YAML 标量。字符串走 json_encode（JSON 字符串就是合法的 YAML
     * 双引号标量），数字和布尔保持裸写，免得 `"7890"` 这种端口变成字符串。
     */
    private function scalar(string|int|bool $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        return (string) json_encode($value, self::JSON_FLAGS);
    }
}

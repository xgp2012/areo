<?php

namespace App\Models;

use App\Support\NodeProtocol;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;
use RuntimeException;

class Node extends Model
{
    /** agent 每分钟轮询一次；三次没来就不再认为它活着。 */
    public const HEARTBEAT_MINUTES = 3;

    /** 握手超过这个数就算慢，后台按它分档。 */
    public const SLOW_LATENCY_MS = 300;

    public const KERNEL_RUNNING = 'running';

    public const KERNEL_STOPPED = 'stopped';

    /** agent 只允许报这两个值；别的一律当作"没报"。 */
    public const KERNEL_STATES = [self::KERNEL_RUNNING, self::KERNEL_STOPPED];

    protected $fillable = [
        'name',
        'group',
        'country_code',
        'host',
        'port',
        // NAT 映射时客户端该连的端口；留空表示与 `port` 相同。
        'public_port',
        // 附加监听端口：一个节点可以同时听多个端口（JSON 数组）。
        'extra_ports',
        'method',
        'protocol',
        // 服务端实现（xray / singbox）。客户端看不见，所以换内核不用换客户端。
        'kernel',
        'password',
        'plugin',
        'plugin_opts',
        'reality_private_key',
        'reality_public_key',
        'reality_short_id',
        'reality_dest',
        'reality_server_names',
        'ws_path',
        'rate',
        'load',
        'traffic_cap_gb',
        'traffic_used_bytes',
        // 面板到节点的一次 TCP 握手耗时，由 panel:check-latency 写入。
        'latency_ms',
        'latency_checked_at',
        'is_active',
        'last_seen_at',
        // agent 每轮上报的内核状态（systemctl is-active xray）。
        'kernel_state',
        'kernel_checked_at',
        'offline_notified_at',
        'sort',
    ];

    /**
     * The REALITY private key is the node's identity: anyone holding it can
     * impersonate the server. It never belongs in a JSON response, so it is
     * hidden from serialisation as well as from the admin props.
     */
    protected $hidden = ['reality_private_key'];

    protected $casts = [
        'is_active' => 'boolean',
        'port' => 'integer',
        'public_port' => 'integer',
        'extra_ports' => 'array',
        'rate' => 'integer',
        'load' => 'integer',
        'traffic_cap_gb' => 'integer',
        'traffic_used_bytes' => 'integer',
        'latency_ms' => 'integer',
        'latency_checked_at' => 'datetime',
        'sort' => 'integer',
        'last_seen_at' => 'datetime',
        'kernel_checked_at' => 'datetime',
        // 掉线告警标记：恢复后再掉线才会重新告警。
        'offline_notified_at' => 'datetime',
        // 伪装目标的探测结果，由 `panel:check-reality` 写入。
        'reality_checked_at' => 'datetime',
        'reality_dest_ok' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $node) {
            $node->password ??= Str::random(40);

            // Every creation path (admin form, one-click install, seeder) gets
            // a keypair here, so no node can exist in a half-configured state
            // that only fails once its first client tries to connect.
            $node->ensureRealityIdentity();
        });

        // 把一台已经存在的节点从 shadowsocks 改成 REALITY 时，它还没有密钥。
        static::updating(function (self $node) {
            if ($node->isReality()
                && (blank($node->reality_private_key) || blank($node->reality_public_key))) {
                $node->ensureRealityIdentity();
            }
        });
    }

    public function isReality(): bool
    {
        return $this->protocol === NodeProtocol::VLESS_REALITY;
    }

    public function isVless(): bool
    {
        return NodeProtocol::isVless($this->protocol);
    }

    /** The URI scheme this node's clients will see. */
    public function linkScheme(): string
    {
        return NodeProtocol::linkScheme($this->protocol);
    }

    /**
     * The SNI list REALITY may answer for.
     *
     * Stored comma-separated because the panel only ever shows it as text and
     * a JSON column would buy nothing but a cast.
     *
     * @return list<string>
     */
    public function serverNames(): array
    {
        $raw = (string) ($this->reality_server_names ?? '');

        $names = array_values(array_filter(
            array_map(static fn (string $name): string => trim($name), explode(',', $raw)),
            static fn (string $name): bool => $name !== '',
        ));

        if ($names !== []) {
            return $names;
        }

        $dest = (string) ($this->reality_dest ?: config('panel.node.reality_dest', 'www.microsoft.com:443'));

        return [$this->hostOf($dest)];
    }

    public function primaryServerName(): string
    {
        return $this->serverNames()[0] ?? (string) config('panel.node.reality_dest', 'www.microsoft.com:443');
    }

    /**
     * Generate the X25519 identity REALITY needs, if it does not have one.
     *
     * libsodium produces the same raw 32-byte scalar and public point that
     * `xray x25519` prints, so the panel can mint the pair itself — the node
     * never has to report it back, and the subscription link can carry `pbk`
     * the moment the node row exists.
     */
    public function ensureRealityIdentity(): void
    {
        if (! $this->isReality()) {
            return;
        }

        if (blank($this->reality_private_key) || blank($this->reality_public_key)) {
            [$private, $public] = self::generateRealityKeypair();

            $this->reality_private_key = $private;
            $this->reality_public_key = $public;
        }

        $this->reality_short_id ??= bin2hex(random_bytes(4));
        $this->reality_dest ??= (string) config('panel.node.reality_dest', 'www.microsoft.com:443');
        $this->reality_server_names ??= $this->hostOf((string) $this->reality_dest);
    }

    /**
     * Mint a fresh identity for this node.
     *
     * Every client of this node must re-import its subscription afterwards:
     * `pbk` changes, so the old links stop completing a handshake. That is the
     * point — it is how a leaked key gets revoked — but it is also why the
     * admin button asks for confirmation first.
     */
    public function rotateRealityIdentity(): void
    {
        if (! $this->isReality()) {
            return;
        }

        [$private, $public] = self::generateRealityKeypair();

        $this->forceFill([
            'reality_private_key' => $private,
            'reality_public_key' => $public,
            'reality_short_id' => bin2hex(random_bytes(4)),
            // 旧密钥探测出来的结论对新密钥没有意义。
            'reality_checked_at' => null,
            'reality_dest_ok' => null,
            'reality_dest_detail' => null,
        ])->save();
    }

    /**
     * @return array{0:string, 1:string} base64url private, base64url public
     */
    public static function generateRealityKeypair(): array
    {
        if (! function_exists('sodium_crypto_box_keypair')) {
            throw new RuntimeException('生成 REALITY 密钥需要 PHP 的 sodium 扩展（ext-sodium）。');
        }

        $pair = sodium_crypto_box_keypair();

        return [
            self::base64Url(sodium_crypto_box_secretkey($pair)),
            self::base64Url(sodium_crypto_box_publickey($pair)),
        ];
    }

    /** REALITY expects base64url without padding, not standard base64. */
    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** `www.microsoft.com:443` becomes `www.microsoft.com`. */
    private function hostOf(string $dest): string
    {
        $host = str_contains($dest, ':') ? substr($dest, 0, (int) strrpos($dest, ':')) : $dest;

        return trim($host) !== '' ? trim($host) : 'www.microsoft.com';
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Plans this line is sold with.
     *
     * Empty means "not assigned yet", and the subscription endpoint falls back
     * to every active node for such a node rather than hiding it from everyone.
     */
    public function plans(): BelongsToMany
    {
        return $this->belongsToMany(Plan::class, 'node_plan');
    }

    /**
     * Fresh enough to count as online.
     *
     * The agent polls its user list every 60 seconds, so three missed polls
     * (or one long outage) is the threshold before the panel stops believing
     * the node is alive.
     */
    public function isOnline(): bool
    {
        return $this->last_seen_at !== null && $this->last_seen_at->gt(now()->subMinutes(self::HEARTBEAT_MINUTES));
    }

    /**
     * 内核（Xray）在跑吗。
     *
     * 没报过（老 agent）或报告已过期时返回 true：这两种情况下"内核坏了"没有
     * 依据，而误报会让运维很快忽略这个徽标——比不报更糟。
     */
    public function kernelRunning(): bool
    {
        if ($this->kernel_state === null || $this->kernel_checked_at === null) {
            return true;
        }

        if ($this->kernel_checked_at->lt(now()->subMinutes(self::HEARTBEAT_MINUTES))) {
            return true;
        }

        return $this->kernel_state === self::KERNEL_RUNNING;
    }

    /**
     * 后台「状态」列的唯一口径。
     *
     * 这一列以前读的是 `load`（人工维护的 0–100），默认值 0 于是让每个节点都
     * 显示「健康」——运营者据此以为一切正常，而 agent 可能正守着一台没有内核
     * 的机器。现在只按可验证的事实推导：心跳、内核状态、握手耗时。
     *
     * @return 'offline'|'no_kernel'|'unreachable'|'unknown'|'slow'|'ok'
     */
    public function status(): string
    {
        if (! $this->isOnline()) {
            return 'offline';
        }

        if (! $this->kernelRunning()) {
            return 'no_kernel';
        }

        if ($this->latency_ms === null) {
            return $this->latency_checked_at === null ? 'unknown' : 'unreachable';
        }

        return $this->latency_ms >= self::SLOW_LATENCY_MS ? 'slow' : 'ok';
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort')->orderBy('id');
    }

    /**
     * 客户端该连的端口。
     *
     * `port` 是**监听**端口（写进 Xray 配置），这个方法返回**对外**端口（写进
     * 订阅链接、也做延迟探测的目标）。NAT 后面两者常常不同：外网端口由服务商
     * 指定，例如外网 30001 → 内网 8443。没填 `public_port` 时返回 `port`，
     * 所以没有 NAT 的节点行为完全不变。
     */
    public function publicPort(): int
    {
        $public = (int) ($this->public_port ?? 0);

        return $public > 0 ? $public : (int) $this->port;
    }

    /** 是否配了与监听端口不同的对外端口（NAT 映射）。 */
    public function hasMappedPort(): bool
    {
        return $this->publicPort() !== (int) $this->port;
    }

    /**
     * 附加监听端口（规范化后）。
     *
     * 只认 1–65535、去掉与主端口重复的、按端口去重。兼容两种写法：
     * 带外网端口的 `{"port":8443,"public":30002}`，以及裸数字 `8443`。
     *
     * @return list<array{port:int, public:?int}>
     */
    public function extraPortList(): array
    {
        $raw = $this->extra_ports;

        if (! is_array($raw)) {
            return [];
        }

        $list = [];

        foreach ($raw as $item) {
            $port = is_array($item) ? (int) ($item['port'] ?? 0) : (int) $item;

            if ($port < 1 || $port > 65535 || $port === (int) $this->port) {
                continue;
            }

            $public = is_array($item) && (int) ($item['public'] ?? 0) > 0
                ? (int) $item['public']
                : null;

            $list[$port] = ['port' => $port, 'public' => $public];
        }

        ksort($list);

        return array_values($list);
    }

    /**
     * 这个节点对外提供的全部端点：主端口在前，附加端口按端口号升序。
     *
     * `port` 是节点上的监听端口，`public` 是客户端该连的端口（NAT 时不同）。
     *
     * @return list<array{port:int, public:int}>
     */
    public function endpointPairs(): array
    {
        $pairs = [['port' => (int) $this->port, 'public' => $this->publicPort()]];

        foreach ($this->extraPortList() as $extra) {
            $pairs[] = ['port' => $extra['port'], 'public' => $extra['public'] ?? $extra['port']];
        }

        return $pairs;
    }

    /** @return list<int> */
    public function listeningPorts(): array
    {
        return array_map(static fn (array $pair): int => $pair['port'], $this->endpointPairs());
    }

    /** 订阅里是否需要给端口加后缀（只有一个端口时保持原样）。 */
    public function hasMultiplePorts(): bool
    {
        return count($this->endpointPairs()) > 1;
    }

    /** Colour-coded health used in the UI. */
    public function health(): string
    {
        return match (true) {
            $this->load >= 85 => 'critical',
            $this->load >= 60 => 'busy',
            default => 'healthy',
        };
    }

    /**
     * 节点是否已经用满流量上限。
     *
     * `traffic_cap_gb = 0` 表示不限量（默认），别把它当成"已经超了"。
     * 用冗余计数器判断，订阅接口才能在 O(1) 里决定要不要把这个节点发出去。
     */
    public function isOverCap(): bool
    {
        $capGb = (int) $this->traffic_cap_gb;

        if ($capGb <= 0) {
            return false;
        }

        return (int) $this->traffic_used_bytes >= $capGb * 1024 ** 3;
    }

    /** 已用上限的百分比；不限量时返回 0。 */
    public function trafficCapPercent(): float
    {
        $capGb = (int) $this->traffic_cap_gb;

        if ($capGb <= 0) {
            return 0.0;
        }

        return min(100, round((int) $this->traffic_used_bytes / ($capGb * 1024 ** 3) * 100, 1));
    }
}

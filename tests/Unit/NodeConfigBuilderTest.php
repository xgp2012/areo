<?php

namespace Tests\Unit;

use App\Models\Node;
use App\Services\NodeConfigBuilder;
use PHPUnit\Framework\TestCase;

/**
 * The config handed to a node is the one artefact a shell script cannot be
 * trusted to assemble, so its exact shape is pinned here.
 */
class NodeConfigBuilderTest extends TestCase
{
    private function node(array $attributes = []): Node
    {
        return new Node(array_merge([
            'name' => 'Tokyo',
            'port' => 8388,
            'method' => 'aes-256-gcm',
        ], $attributes));
    }

    public function test_shadowsocks_inbound_carries_one_client_per_account(): void
    {
        $config = (new NodeConfigBuilder)->build($this->node(), [
            ['uuid' => 'uuid-one', 'secret' => 'secret-one', 'email' => 'one@example.com'],
            ['uuid' => 'uuid-two', 'secret' => 'secret-two', 'email' => 'two@example.com'],
        ]);

        $inbound = collect($config['inbounds'])->firstWhere('tag', 'ss-in');

        $this->assertSame('shadowsocks', $inbound['protocol']);
        $this->assertSame(8388, $inbound['port']);
        $this->assertSame('aes-256-gcm', $inbound['settings']['method']);
        $this->assertSame([
            ['password' => 'secret-one', 'email' => 'uuid-one'],
            ['password' => 'secret-two', 'email' => 'uuid-two'],
        ], $inbound['settings']['clients']);
    }

    public function test_stats_and_per_account_counters_are_enabled(): void
    {
        $json = json_encode(
            (new NodeConfigBuilder)->build($this->node(), []),
            JSON_THROW_ON_ERROR,
        );

        /*
         * These two are the whole reason a node can report per-account usage.
         * An empty PHP array would encode as `[]` and an int key `0` as a list,
         * both of which Xray silently ignores — so assert the encoded text.
         */
        $this->assertStringContainsString('"stats":{}', $json);
        $this->assertStringContainsString('"levels":{"0":{"statsUserUplink":true,"statsUserDownlink":true}}', $json);
        $this->assertStringContainsString('"StatsService"', $json);
    }

    /**
     * 外网 443/80 不可用时，一台节点可以多听几个端口：每个端口一个 inbound，
     * tag 必须唯一，账户列表完全一样。
     */
    public function test_each_extra_port_gets_its_own_inbound(): void
    {
        $node = $this->node([
            'port' => 443,
            'extra_ports' => [['port' => 8443], ['port' => 2053, 'public' => 30003]],
        ]);

        $config = (new NodeConfigBuilder)->build($node, [
            ['uuid' => 'u1', 'secret' => 's1', 'email' => 'u1'],
        ]);

        $inbounds = array_values(array_filter(
            $config['inbounds'],
            static fn (array $inbound): bool => $inbound['tag'] !== 'api',
        ));

        $this->assertSame([443, 2053, 8443], array_column($inbounds, 'port'));
        $this->assertSame(['ss-in', 'ss-in-2053', 'ss-in-8443'], array_column($inbounds, 'tag'));

        // 每个 inbound 的账户列表必须一致，否则某些端口上少人。
        foreach ($inbounds as $inbound) {
            $this->assertSame('s1', $inbound['settings']['clients'][0]['password']);
        }
    }

    /**
     * `HandlerService` 只在调用方明确要求时才出现：它是运行时增删用户的前提，
     * 但多开一个能改运行时状态的接口就是多一个面，默认不给。
     */
    public function test_the_handler_service_is_exposed_only_when_asked_for(): void
    {
        $users = [['uuid' => 'uuid-one', 'secret' => 'secret-one', 'email' => 'one@example.com']];

        $off = (new NodeConfigBuilder)->build($this->node(), $users);
        $this->assertSame(['StatsService'], $off['api']['services']);

        $on = (new NodeConfigBuilder)->build($this->node(), $users, true);
        $this->assertSame(['HandlerService', 'StatsService'], $on['api']['services']);
    }

    public function test_the_stats_api_listens_on_loopback_only(): void
    {
        $config = (new NodeConfigBuilder)->build($this->node(), []);

        $api = collect($config['inbounds'])->firstWhere('tag', 'api');

        $this->assertSame('127.0.0.1', $api['listen']);
        $this->assertSame(10085, $api['port']);
        $this->assertSame('127.0.0.1:10085', (new NodeConfigBuilder)->apiAddress());
    }

    public function test_a_node_without_accounts_still_produces_a_valid_config(): void
    {
        $config = (new NodeConfigBuilder)->build($this->node(), []);

        $inbound = collect($config['inbounds'])->firstWhere('tag', 'ss-in');

        $this->assertSame([], $inbound['settings']['clients']);
        $this->assertCount(1, $config['outbounds']);
    }

    /**
     * 协议相关的字段（reality_* / ws_path）是面板生成的，用例不该被模型的
     * `$fillable` 白名单牵着走，所以这里直接 forceFill 造节点。
     */
    private function protocolNode(string $protocol, array $attributes = []): Node
    {
        return (new Node)->forceFill(array_merge([
            'name' => 'Tokyo',
            'port' => 443,
            'method' => 'aes-256-gcm',
            'protocol' => $protocol,
            'reality_dest' => 'www.microsoft.com:443',
            'reality_server_names' => 'www.microsoft.com,www.bing.com',
            // 一对完整的密钥：缺公钥时 build() 会回写数据库补一份，单元测试
            // 没有数据库连接，所以这里必须给全，模拟一行已经配好的节点。
            'reality_private_key' => 'reality-private-key',
            'reality_public_key' => 'reality-public-key',
            'reality_short_id' => 'abcd1234',
            'ws_path' => '/aero',
        ], $attributes));
    }

    public function test_vless_reality_inbound_carries_the_reality_stream_settings(): void
    {
        $config = (new NodeConfigBuilder)->build($this->protocolNode('vless-reality'), [
            ['uuid' => 'uuid-one', 'secret' => 'secret-one', 'email' => 'one@example.com'],
        ]);

        $inbound = collect($config['inbounds'])->firstWhere('tag', 'vless-in');

        $this->assertNotNull($inbound, 'vless-reality 必须产出 vless-in 入站');
        $this->assertSame('vless', $inbound['protocol']);
        $this->assertSame(443, $inbound['port']);
        $this->assertSame('none', $inbound['settings']['decryption']);

        $client = $inbound['settings']['clients'][0];
        $this->assertSame('uuid-one', $client['id']);
        $this->assertSame('uuid-one', $client['email']);
        // REALITY 只跑 TCP，客户端必须带 vision 流控，否则服务端会直接拒绝握手。
        $this->assertSame('xtls-rprx-vision', $client['flow']);

        $stream = $inbound['streamSettings'];
        $this->assertSame('tcp', $stream['network']);
        $this->assertSame('reality', $stream['security']);

        $reality = $stream['realitySettings'];
        $this->assertSame('www.microsoft.com:443', $reality['dest']);
        $this->assertSame('reality-private-key', $reality['privateKey']);
        $this->assertFalse($reality['show']);

        // serverNames 必须是 JSON 数组：写成逗号串 Xray 启动即报配置错误。
        $this->assertIsArray($reality['serverNames']);
        $this->assertSame(['www.microsoft.com', 'www.bing.com'], array_values($reality['serverNames']));

        // shortIds 同理，客户端只认数组里的第一个 id。
        $this->assertIsArray($reality['shortIds']);
        $this->assertSame(['abcd1234'], array_values($reality['shortIds']));
    }

    public function test_vless_websocket_inbound_carries_the_node_path(): void
    {
        $config = (new NodeConfigBuilder)->build($this->protocolNode('vless-ws'), [
            ['uuid' => 'uuid-one', 'secret' => 'secret-one', 'email' => 'one@example.com'],
        ]);

        $inbound = collect($config['inbounds'])->firstWhere('tag', 'vless-in');

        $this->assertNotNull($inbound, 'vless-ws 必须产出 vless-in 入站');
        $this->assertSame('vless', $inbound['protocol']);
        $this->assertSame('none', $inbound['settings']['decryption']);

        $client = $inbound['settings']['clients'][0];
        $this->assertSame('uuid-one', $client['id']);
        $this->assertSame('uuid-one', $client['email']);
        // WS 不走 REALITY，多一个 flow 字段客户端会握手失败。
        $this->assertArrayNotHasKey('flow', $client);

        $stream = $inbound['streamSettings'];
        $this->assertSame('ws', $stream['network']);
        $this->assertSame('none', $stream['security']);
        $this->assertSame('/aero', $stream['wsSettings']['path']);
    }

    public function test_an_empty_account_list_still_yields_a_valid_inbound_for_every_protocol(): void
    {
        foreach (['shadowsocks' => 'ss-in', 'vless-reality' => 'vless-in', 'vless-ws' => 'vless-in'] as $protocol => $tag) {
            $config = (new NodeConfigBuilder)->build($this->protocolNode($protocol), []);

            // 统计入站排第一是既有约定，三种协议都不能把它挤掉。
            $this->assertSame('api', $config['inbounds'][0]['tag']);

            $inbound = collect($config['inbounds'])->firstWhere('tag', $tag);

            $this->assertNotNull($inbound, $protocol.' 没有产出 '.$tag);
            $this->assertSame([], $inbound['settings']['clients']);

            // 没有账号也不能让 REALITY 的 serverNames 退化成字符串或 null。
            if ($protocol === 'vless-reality') {
                $this->assertIsArray($inbound['streamSettings']['realitySettings']['serverNames']);
            }

            // 空账号的配置同样要能交给 Xray 读取。
            $this->assertJson(json_encode($config, JSON_THROW_ON_ERROR), $protocol.' 的配置必须能序列化成 JSON');
        }
    }
}

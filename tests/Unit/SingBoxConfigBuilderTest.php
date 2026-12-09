<?php

namespace Tests\Unit;

use App\Models\Node;
use App\Services\SingBoxConfigBuilder;
use PHPUnit\Framework\TestCase;

/**
 * sing-box 的节点配置。
 *
 * 与 Xray 那份一样，这是"节点能不能起来"的唯一依据，所以按客户端会做的事来断言：
 * 结构逐字段、统计键与 Xray 对齐（`user>>>uuid>>>traffic>>>…`）。
 */
class SingBoxConfigBuilderTest extends TestCase
{
    private function node(array $attributes = []): Node
    {
        return new Node(array_merge([
            'name' => 'Tokyo',
            'port' => 8443,
            'method' => 'aes-256-gcm',
            'protocol' => 'shadowsocks',
            'kernel' => 'singbox',
        ], $attributes));
    }

    /** @return list<array{uuid:string,secret:string,email:string}> */
    private function users(): array
    {
        return [
            ['uuid' => 'uuid-one', 'secret' => 'secret-one', 'email' => 'one@example.com'],
            ['uuid' => 'uuid-two', 'secret' => 'secret-two', 'email' => 'two@example.com'],
        ];
    }

    public function test_shadowsocks_uses_one_password_per_account(): void
    {
        $config = (new SingBoxConfigBuilder)->build($this->node(), $this->users());
        $inbound = $config['inbounds'][0];

        $this->assertSame('shadowsocks', $inbound['type']);
        $this->assertSame('ss-in', $inbound['tag']);
        $this->assertSame(8443, $inbound['listen_port']);
        $this->assertSame('aes-256-gcm', $inbound['method']);

        // 每个账户一个口令；统计键是 name。
        $this->assertSame(
            [
                ['name' => 'uuid-one', 'password' => 'secret-one'],
                ['name' => 'uuid-two', 'password' => 'secret-two'],
            ],
            $inbound['users'],
        );

        // 不能有 inbound 级 password：那是"没匹配到用户"时的兜底口令，
        // 拿到它的人能连上但不产生按用户统计。
        $this->assertArrayNotHasKey('password', $inbound);
    }

    public function test_vless_reality_carries_the_handshake_and_the_vision_flow(): void
    {
        $node = $this->node([
            'protocol' => 'vless-reality',
            'reality_dest' => 'www.microsoft.com:443',
            'reality_server_names' => 'www.microsoft.com,www.bing.com',
            'reality_private_key' => 'PRIVATE-KEY',
            'reality_short_id' => 'abcd1234',
        ]);

        $config = (new SingBoxConfigBuilder)->build($node, $this->users());
        $inbound = $config['inbounds'][0];

        $this->assertSame('vless', $inbound['type']);
        $this->assertSame('vless-in', $inbound['tag']);
        $this->assertSame('uuid-one', $inbound['users'][0]['uuid']);
        $this->assertSame('xtls-rprx-vision', $inbound['users'][0]['flow']);

        $this->assertTrue($inbound['tls']['enabled']);
        // SNI 取第一个 serverName。
        $this->assertSame('www.microsoft.com', $inbound['tls']['server_name']);

        $reality = $inbound['tls']['reality'];
        $this->assertTrue($reality['enabled']);
        $this->assertSame(['server' => 'www.microsoft.com', 'server_port' => 443], $reality['handshake']);
        $this->assertSame('PRIVATE-KEY', $reality['private_key']);
        $this->assertSame(['abcd1234'], $reality['short_id']);
    }

    public function test_vless_websocket_has_a_transport_and_no_tls(): void
    {
        $node = $this->node(['protocol' => 'vless-ws', 'ws_path' => '/aero']);

        $inbound = (new SingBoxConfigBuilder)->build($node, $this->users())['inbounds'][0];

        $this->assertSame('vless', $inbound['type']);
        $this->assertSame(['type' => 'ws', 'path' => '/aero'], $inbound['transport']);
        // 没有 tls 块：TLS 由前置的 CDN / 反代终止。
        $this->assertArrayNotHasKey('tls', $inbound);
        $this->assertArrayNotHasKey('flow', $inbound['users'][0]);
    }

    public function test_the_stats_api_lists_every_account_on_loopback(): void
    {
        $config = (new SingBoxConfigBuilder)->build($this->node(), $this->users());
        $api = $config['experimental']['v2ray_api'];

        $this->assertSame('127.0.0.1', $api['listen']);
        $this->assertSame(10085, $api['listen_port']);

        // 统计键与 Xray 对齐：users[].name 就是 uuid。
        $this->assertSame(['uuid-one', 'uuid-two'], $api['stats']['users']);
        $this->assertSame(['ss-in'], $api['stats']['inbounds']);
    }

    public function test_a_node_without_accounts_still_produces_a_valid_config(): void
    {
        $config = (new SingBoxConfigBuilder)->build($this->node(), []);

        $this->assertSame([], $config['inbounds'][0]['users']);
        $this->assertSame([], $config['experimental']['v2ray_api']['stats']['users']);
        // 出口必须存在，否则 route.final 指向一个不存在的 tag。
        $this->assertSame('direct', $config['outbounds'][0]['tag']);
        $this->assertSame('direct', $config['route']['final']);
    }

    public function test_a_dest_without_a_port_defaults_to_443(): void
    {
        $node = $this->node([
            'protocol' => 'vless-reality',
            'reality_dest' => 'example.com',
            'reality_server_names' => 'example.com',
            'reality_private_key' => 'K',
            'reality_short_id' => 'abcd',
        ]);

        $inbound = (new SingBoxConfigBuilder)->build($node, [])['inbounds'][0];

        $this->assertSame(['server' => 'example.com', 'server_port' => 443], $inbound['tls']['reality']['handshake']);
    }

    /** 多端口：每个端口一个 inbound，统计声明要把所有 tag 都列上。 */
    public function test_each_extra_port_gets_its_own_inbound_and_stats_entry(): void
    {
        $node = $this->node([
            'port' => 443,
            'extra_ports' => [['port' => 8443, 'public' => 30002], ['port' => 2053]],
        ]);

        $config = (new SingBoxConfigBuilder)->build($node, [
            ['uuid' => 'u1', 'secret' => 's1', 'email' => 'u1'],
        ]);

        $this->assertSame([443, 2053, 8443], array_column($config['inbounds'], 'listen_port'));
        $this->assertSame(['ss-in', 'ss-in-2053', 'ss-in-8443'], array_column($config['inbounds'], 'tag'));

        // 少列一个 tag，那个端口上的流量就不进统计。
        $this->assertSame(
            ['ss-in', 'ss-in-2053', 'ss-in-8443'],
            $config['experimental']['v2ray_api']['stats']['inbounds'],
        );
    }
}

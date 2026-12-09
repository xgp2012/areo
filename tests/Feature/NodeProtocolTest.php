<?php

namespace Tests\Feature;

use App\Models\Node;
use App\Models\NodeProvisionToken;
use App\Models\User;
use App\Services\SubscriptionLinkBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 三种协议在面板侧的落点：订阅链接、后台建节点、一键安装。
 *
 * 同一个节点在两边的字段名完全不同（客户端要 pbk/sid，Xray 要 privateKey/
 * shortIds），任何一处写错都是「节点装好了却连不上」，所以按协议逐个钉住。
 */
class NodeProtocolTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true, 'is_active' => true]);
    }

    private function member(): User
    {
        return User::factory()->create([
            'is_active' => true,
            'traffic_limit' => 100 * 1024 ** 3,
            'traffic_used' => 0,
            'expired_at' => now()->addDays(10),
        ]);
    }

    /**
     * 直接 forceFill 造节点：REALITY 那几个字段由面板生成，用例只关心读取端，
     * 不该因为模型的 `$fillable` 漏了一项就变成假失败。
     *
     * @param  array<string, mixed>  $attributes
     */
    private function node(array $attributes = []): Node
    {
        $node = (new Node)->forceFill(array_merge([
            'name' => '香港 · 02',
            'group' => '亚太',
            'country_code' => 'HK',
            'host' => 'hk.example.com',
            'port' => 443,
            'method' => 'aes-256-gcm',
            'protocol' => 'shadowsocks',
            'password' => 'node-secret',
            'is_active' => true,
        ], $attributes));

        $node->save();

        return $node;
    }

    /**
     * 链接按 URI 拆开再断言，避免整串匹配把参数顺序也变成契约。
     *
     * @return array{scheme: string|null, user: string|null, host: string|null, port: int|null, query: array<string, string>, fragment: string|null}
     */
    private function parseLink(string $link): array
    {
        $parts = parse_url($link);

        $this->assertIsArray($parts, '分享链接必须能被客户端解析：'.$link);

        $query = [];
        parse_str($parts['query'] ?? '', $query);

        return [
            'scheme' => $parts['scheme'] ?? null,
            'user' => $parts['user'] ?? null,
            'host' => $parts['host'] ?? null,
            'port' => $parts['port'] ?? null,
            'query' => $query,
            'fragment' => $parts['fragment'] ?? null,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* 订阅链接 */
    /* ------------------------------------------------------------------ */

    public function test_shadowsocks_link_keeps_the_base64_credentials_form(): void
    {
        $user = $this->member();
        $node = $this->node(['port' => 8388]);

        $parts = $this->parseLink(app(SubscriptionLinkBuilder::class)->link($user, $node));

        $this->assertSame('ss', $parts['scheme']);
        $this->assertSame('hk.example.com', $parts['host']);
        $this->assertSame(8388, $parts['port']);

        // 名字进的是 URL 片段：中文和空格都必须转义过，客户端才能还原。
        $this->assertSame($node->name, urldecode((string) $parts['fragment']));

        $credentials = base64_decode(strtr((string) $parts['user'], '-_', '+/'));

        $this->assertSame($node->method.':'.$user->secret, $credentials);
    }

    public function test_reality_link_carries_the_public_key_short_id_and_sni(): void
    {
        $user = $this->member();
        $node = $this->node([
            'protocol' => 'vless-reality',
            'reality_dest' => 'www.microsoft.com:443',
            'reality_server_names' => 'www.microsoft.com,www.bing.com',
            'reality_private_key' => 'PRIVATE-KEY-SHOULD-NOT-LEAK',
            'reality_public_key' => 'PUBLICKEY123',
            'reality_short_id' => 'abcd1234',
        ]);

        $parts = $this->parseLink(app(SubscriptionLinkBuilder::class)->link($user, $node));

        $this->assertSame('vless', $parts['scheme']);
        $this->assertSame($user->uuid, $parts['user']);
        $this->assertSame('hk.example.com', $parts['host']);
        $this->assertSame(443, $parts['port']);

        $query = $parts['query'];

        $this->assertSame('none', $query['encryption']);
        $this->assertSame('reality', $query['security']);
        // 只有第一个 serverName 能当 SNI：逗号串整段塞进去客户端会握手失败。
        $this->assertSame('www.microsoft.com', $query['sni']);
        $this->assertSame('chrome', $query['fp']);
        // 客户端要的是公钥；私钥进了订阅等于把节点送人。
        $this->assertSame('PUBLICKEY123', $query['pbk']);
        $this->assertSame('abcd1234', $query['sid']);
        $this->assertSame('tcp', $query['type']);
        $this->assertSame('xtls-rprx-vision', $query['flow']);
    }

    public function test_websocket_link_carries_the_node_path(): void
    {
        $user = $this->member();
        $node = $this->node([
            'protocol' => 'vless-ws',
            'ws_path' => '/aero',
        ]);

        $parts = $this->parseLink(app(SubscriptionLinkBuilder::class)->link($user, $node));

        $this->assertSame('vless', $parts['scheme']);
        $this->assertSame($user->uuid, $parts['user']);
        $this->assertSame('hk.example.com', $parts['host']);

        $query = $parts['query'];

        $this->assertSame('none', $query['encryption']);
        $this->assertSame('none', $query['security']);
        $this->assertSame('ws', $query['type']);
        // parse_str 已经解过百分号编码，这里应当拿回原样的路径。
        $this->assertSame('/aero', $query['path']);
    }

    /* ------------------------------------------------------------------ */
    /* 后台建节点 */
    /* ------------------------------------------------------------------ */

    public function test_admin_can_create_a_reality_node_without_leaking_the_private_key(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.nodes.store'), [
            'name' => 'Reality',
            'group' => '亚太',
            'country_code' => 'HK',
            'host' => 'hk.example.com',
            'port' => 443,
            'method' => 'aes-256-gcm',
            'protocol' => 'vless-reality',
            'reality_dest' => 'www.microsoft.com:443',
            'reality_server_names' => 'www.microsoft.com',
            'is_active' => true,
        ])->assertRedirect();

        $node = Node::sole();

        $this->assertSame('vless-reality', $node->protocol);
        // 密钥由面板生成：节点还没上线，订阅链接就得能算出 pbk/sid。
        $this->assertNotEmpty($node->reality_public_key);
        $this->assertNotEmpty($node->reality_short_id);
        $this->assertNotEmpty($node->reality_private_key);

        $page = $this->actingAs($admin)->get(route('admin.nodes.index'))->assertOk();

        $page->assertInertia(fn ($inertia) => $inertia
            ->component('Admin/Nodes/Index')
            ->missing('nodes.0.reality_private_key'));

        // 私钥只该进节点自己的配置，后台页面里出现一次就算泄露。
        $this->assertStringNotContainsString($node->reality_private_key, $page->getContent());
    }

    /**
     * 附加端口：文本 `8443, 9000:30000` 解析成 JSON，清空即回落成单端口。
     */
    public function test_admin_can_save_and_clear_extra_ports(): void
    {
        $admin = $this->admin();

        $payload = [
            'name' => '多端口',
            'group' => '亚太',
            'country_code' => 'HK',
            'host' => 'multi.example.com',
            'port' => 443,
            'extra_ports' => '8443, 9000:30000',
            'method' => 'aes-256-gcm',
            'protocol' => 'shadowsocks',
            'is_active' => true,
        ];

        $this->actingAs($admin)->post(route('admin.nodes.store'), $payload)->assertRedirect();

        $node = Node::sole();

        $this->assertSame([['port' => 8443], ['port' => 9000, 'public' => 30000]], $node->extra_ports);
        $this->assertSame([443, 8443, 9000], $node->listeningPorts());
        $this->assertSame(
            [['port' => 443, 'public' => 443], ['port' => 8443, 'public' => 8443], ['port' => 9000, 'public' => 30000]],
            $node->endpointPairs(),
        );

        $this->actingAs($admin)
            ->put(route('admin.nodes.update', $node), [...$payload, 'extra_ports' => ''])
            ->assertRedirect();

        $this->assertNull($node->fresh()->extra_ports);
        $this->assertSame([443], $node->fresh()->listeningPorts());
    }

    /**
     * NAT 映射：外网端口由服务商指定，与节点上 Xray 的监听端口不同。
     * 后台要能存，也要能在清空后回落成监听端口。
     */
    public function test_admin_can_record_and_clear_a_nats_public_port(): void
    {
        $admin = $this->admin();

        $payload = [
            'name' => 'NAT',
            'group' => '亚太',
            'country_code' => 'HK',
            'host' => 'nat.example.com',
            'port' => 8443,
            'public_port' => 30001,
            'method' => 'aes-256-gcm',
            'protocol' => 'shadowsocks',
            'is_active' => true,
        ];

        $this->actingAs($admin)->post(route('admin.nodes.store'), $payload)->assertRedirect();

        $node = Node::sole();

        $this->assertSame(8443, $node->port);
        $this->assertSame(30001, $node->public_port);
        $this->assertSame(30001, $node->publicPort());
        $this->assertTrue($node->hasMappedPort());

        $this->actingAs($admin)
            ->put(route('admin.nodes.update', $node), [...$payload, 'public_port' => ''])
            ->assertRedirect();

        $fresh = $node->fresh();

        $this->assertNull($fresh->public_port);
        $this->assertSame(8443, $fresh->publicPort());
        $this->assertFalse($fresh->hasMappedPort());
    }

    public function test_admin_can_create_a_websocket_node_with_its_own_path(): void
    {
        $this->actingAs($this->admin())->post(route('admin.nodes.store'), [
            'name' => 'WS',
            'group' => '亚太',
            'country_code' => 'JP',
            'host' => 'jp.example.com',
            'port' => 8080,
            'method' => 'aes-256-gcm',
            'protocol' => 'vless-ws',
            'ws_path' => '/aero',
            'is_active' => true,
        ])->assertRedirect();

        $node = Node::sole();

        $this->assertSame('vless-ws', $node->protocol);
        // 路径要能被 CDN 前置规则匹配，所以原样保存，不补前导斜杠也不改写。
        $this->assertSame('/aero', $node->ws_path);
    }

    public function test_an_unknown_protocol_is_rejected(): void
    {
        $this->actingAs($this->admin())->post(route('admin.nodes.store'), [
            'name' => 'N',
            'group' => 'G',
            'country_code' => 'JP',
            'host' => 'h.example.com',
            'port' => 8388,
            'method' => 'aes-256-gcm',
            'protocol' => 'openvpn',
            'is_active' => true,
        ])->assertSessionHasErrors('protocol');

        // 校验失败不能留下半个节点：装不出来的行比没有行更难查。
        $this->assertSame(0, Node::count());
    }

    /* ------------------------------------------------------------------ */
    /* 一键安装 */
    /* ------------------------------------------------------------------ */

    public function test_one_click_install_carries_the_chosen_protocol_into_the_token(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.nodes.quick'), ['protocol' => 'vless-reality'])
            ->assertRedirect()
            ->assertSessionHas('install_command');

        $token = NodeProvisionToken::sole();

        $this->assertSame('vless-reality', $token->protocol);
        // 端口由面板挑，用例只确认它是能写进配置的整数，不锁具体值。
        $this->assertIsInt($token->port);
        // REALITY 的伪装站点有默认值，运营者不填也不能留空。
        $this->assertSame('www.microsoft.com:443', $token->reality_dest);

        $this->assertStringStartsWith('curl -fsSL ', (string) session('install_command'));
    }

    public function test_a_reality_node_never_ends_up_without_a_dest(): void
    {
        $response = $this->actingAs($this->admin())->post(route('admin.nodes.store'), [
            'name' => 'Reality',
            'group' => '亚太',
            'country_code' => 'HK',
            'host' => 'hk.example.com',
            'port' => 443,
            'method' => 'aes-256-gcm',
            'protocol' => 'vless-reality',
            'is_active' => true,
        ]);

        /*
         * 契约允许两种实现：必填拒绝，或者由面板补默认伪装站点。两种都算合格，
         * 不合格的是「静默存了一个空 dest」——那样的节点装得起来却握手不了。
         */
        if (Node::count() === 0) {
            $response->assertSessionHasErrors('reality_dest');

            $this->assertSame(0, Node::count());

            return;
        }

        $node = Node::sole();

        $this->assertSame('vless-reality', $node->protocol);
        $this->assertNotEmpty($node->reality_dest);
        $this->assertSame(
            config('panel.node.reality_dest') ?: 'www.microsoft.com:443',
            $node->reality_dest,
        );
    }
}

<?php

namespace Tests\Feature;

use App\Models\Node;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * 订阅的三种输出：默认的 base64 链接列表，以及 Clash / sing-box 的整份配置。
 *
 * 这些配置是「客户端导入后能不能起来」的唯一依据，所以用例按客户端会做
 * 的事来断言：YAML 逐字段、JSON 真的 json_decode 一遍，而不是整串比对
 * （整串比对会把字段顺序也变成契约）。
 */
class SubscriptionFormatsTest extends TestCase
{
    use RefreshDatabase;

    private function member(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'is_admin' => false,
            'is_active' => true,
            'traffic_limit' => 100 * 1024 ** 3,
            'traffic_used' => 0,
            'expired_at' => now()->addDays(10),
        ], $attributes));
    }

    /**
     * 直接 forceFill 造节点：REALITY 的密钥由面板生成，用例只关心读取端。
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

    private function realityNode(array $attributes = []): Node
    {
        return $this->node(array_merge([
            'name' => '香港 REALITY',
            'protocol' => 'vless-reality',
            'reality_dest' => 'www.microsoft.com:443',
            'reality_server_names' => 'www.microsoft.com,www.bing.com',
            'reality_private_key' => 'PRIVATE-KEY-SHOULD-NOT-LEAK',
            'reality_public_key' => 'PUBLICKEY123',
            'reality_short_id' => 'abcd1234',
        ], $attributes));
    }

    private function subscribe(User $user, string $target): TestResponse
    {
        return $this->get(route('subscription.show', $user->sub_token).'?target='.$target);
    }

    /* ------------------------------------------------------------------ */
    /* 默认格式 */
    /* ------------------------------------------------------------------ */

    public function test_default_target_still_returns_the_base64_link_list(): void
    {
        $user = $this->member();
        $this->node(['name' => 'Tokyo', 'host' => 'jp.example.com', 'port' => 8388]);

        $response = $this->get(route('subscription.show', $user->sub_token))->assertOk();

        $this->assertStringContainsString('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertNotNull($response->headers->get('Subscription-Userinfo'));

        // 老客户端的契约：整体 base64 之后是换行分隔的分享链接。
        $decoded = base64_decode($response->getContent());

        $this->assertStringContainsString('ss://', $decoded);
        $this->assertStringContainsString('jp.example.com:8388', $decoded);
    }

    /* ------------------------------------------------------------------ */
    /* Clash */
    /* ------------------------------------------------------------------ */

    public function test_clash_target_returns_a_full_config_with_one_proxy_per_node(): void
    {
        $user = $this->member();
        $this->node(['name' => '香港 · 01', 'port' => 8388]);
        $this->node(['name' => '日本 · 02', 'host' => 'jp.example.com', 'port' => 8389]);

        $response = $this->subscribe($user, 'clash')->assertOk();

        $this->assertStringContainsString('text/yaml', (string) $response->headers->get('Content-Type'));
        $this->assertNotNull($response->headers->get('Subscription-Userinfo'));
        $this->assertSame('12', $response->headers->get('Profile-Update-Interval'));

        $body = $response->getContent();

        // 不是「只有 proxies 的片段」：端口、选择组、规则都必须在。
        $this->assertStringContainsString('port: 7890', $body);
        $this->assertStringContainsString('mode: rule', $body);
        $this->assertStringContainsString('proxy-groups:', $body);
        $this->assertStringContainsString('rules:', $body);
        $this->assertStringContainsString('  - MATCH,节点选择', $body);

        // 每个可用节点一条，且协议字段是客户端认的写法。
        // 只数 `server:`：`- name:` 在选择组里也出现一次，数它会多算一条。
        $this->assertSame(2, substr_count($body, "\n    server: "));
        $this->assertSame(2, substr_count($body, '    type: ss'));
        $this->assertStringContainsString('cipher: "aes-256-gcm"', $body);
        $this->assertStringContainsString('password: "'.$user->secret.'"', $body);
        $this->assertStringContainsString('server: "hk.example.com"', $body);
        $this->assertStringContainsString('port: 8388', $body);
        $this->assertStringContainsString('udp: true', $body);
    }

    public function test_clash_reality_proxy_carries_the_reality_options(): void
    {
        $user = $this->member();
        $this->realityNode();

        $body = $this->subscribe($user, 'clash')->assertOk()->getContent();

        $this->assertStringContainsString('    type: vless', $body);
        $this->assertStringContainsString('uuid: "'.$user->uuid.'"', $body);
        $this->assertStringContainsString('network: tcp', $body);
        $this->assertStringContainsString('tls: true', $body);
        $this->assertStringContainsString('flow: xtls-rprx-vision', $body);
        // 只有第一个 serverName 能当 SNI。
        $this->assertStringContainsString('servername: "www.microsoft.com"', $body);
        $this->assertStringContainsString('reality-opts:', $body);
        $this->assertStringContainsString('public-key: "PUBLICKEY123"', $body);
        $this->assertStringContainsString('short-id: "abcd1234"', $body);
        $this->assertStringContainsString('client-fingerprint: chrome', $body);

        // 私钥进订阅等于把节点送人。
        $this->assertStringNotContainsString('PRIVATE-KEY-SHOULD-NOT-LEAK', $body);
    }

    public function test_clash_websocket_proxy_has_no_tls_block(): void
    {
        $user = $this->member();
        $this->node(['name' => 'WS', 'protocol' => 'vless-ws', 'ws_path' => '/aero']);

        $body = $this->subscribe($user, 'clash')->assertOk()->getContent();

        $this->assertStringContainsString('network: ws', $body);
        $this->assertStringContainsString('ws-opts:', $body);
        $this->assertStringContainsString('path: "/aero"', $body);
        // 节点本身不终止 TLS，声明 tls 只会让握手失败。
        $this->assertStringNotContainsString('tls: true', $body);
        $this->assertStringNotContainsString('reality-opts:', $body);
        $this->assertStringNotContainsString('flow:', $body);
    }

    public function test_a_node_name_with_quotes_and_colons_does_not_break_the_yaml(): void
    {
        $user = $this->member();
        $name = '香港 "01": 高级';
        $this->node(['name' => $name]);

        $body = $this->subscribe($user, 'clash')->assertOk()->getContent();

        // 名字必须原样、带引号地出现：JSON 字符串字面量就是合法的 YAML 标量。
        $this->assertStringContainsString(json_encode($name, JSON_UNESCAPED_UNICODE), $body);

        /*
         * 顶层 `proxies:` 只能出现一次。名字里的引号如果没转义，YAML 会把后面
         * 的字段当成新键，客户端看到的就是「proxies 重复定义」——注意
         * proxy-groups 里的 `proxies:` 是缩进的，所以只数行首那个。
         */
        $this->assertSame(1, substr_count("\n".$body, "\nproxies:"));
        $this->assertSame(1, substr_count($body, "\n    server: "));
    }

    /* ------------------------------------------------------------------ */
    /* sing-box */
    /* ------------------------------------------------------------------ */

    public function test_singbox_target_returns_a_decodable_config_with_a_selector(): void
    {
        $user = $this->member();
        $this->node(['name' => '香港 · 01', 'port' => 8388]);
        $this->realityNode(['name' => '香港 REALITY']);

        $response = $this->subscribe($user, 'singbox')->assertOk();

        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
        $this->assertNotNull($response->headers->get('Subscription-Userinfo'));
        $this->assertSame('12', $response->headers->get('Profile-Update-Interval'));

        $config = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('info', $config['log']['level']);
        $this->assertSame('节点选择', $config['route']['final']);

        // 两个节点 + selector + direct。
        $this->assertCount(4, $config['outbounds']);

        $outbounds = $config['outbounds'];

        $this->assertSame('shadowsocks', $outbounds[0]['type']);
        $this->assertSame('香港 · 01', $outbounds[0]['tag']);
        $this->assertSame('hk.example.com', $outbounds[0]['server']);
        $this->assertSame(8388, $outbounds[0]['server_port']);
        $this->assertSame('aes-256-gcm', $outbounds[0]['method']);
        $this->assertSame($user->secret, $outbounds[0]['password']);

        $this->assertSame('vless', $outbounds[1]['type']);
        $this->assertSame($user->uuid, $outbounds[1]['uuid']);
        $this->assertTrue($outbounds[1]['tls']['enabled']);
        $this->assertSame('www.microsoft.com', $outbounds[1]['tls']['server_name']);
        $this->assertTrue($outbounds[1]['tls']['reality']['enabled']);
        $this->assertSame('PUBLICKEY123', $outbounds[1]['tls']['reality']['public_key']);

        $selector = $outbounds[2];
        $this->assertSame('selector', $selector['type']);
        $this->assertSame(['香港 · 01', '香港 REALITY', 'direct'], $selector['outbounds']);
        $this->assertSame('香港 · 01', $selector['default']);

        $this->assertSame('direct', $outbounds[3]['type']);
        $this->assertSame('direct', $outbounds[3]['tag']);
    }

    public function test_singbox_websocket_outbound_uses_a_ws_transport(): void
    {
        $user = $this->member();
        $this->node(['name' => 'WS', 'protocol' => 'vless-ws', 'ws_path' => '/aero']);

        $config = json_decode($this->subscribe($user, 'singbox')->assertOk()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $outbound = $config['outbounds'][0];

        $this->assertSame('vless', $outbound['type']);
        $this->assertSame(['type' => 'ws', 'path' => '/aero'], $outbound['transport']);
        $this->assertArrayNotHasKey('tls', $outbound);
    }

    /* ------------------------------------------------------------------ */
    /* 停机账号 */
    /* ------------------------------------------------------------------ */

    public function test_a_lapsed_account_still_gets_a_loadable_empty_document(): void
    {
        $user = $this->member(['expired_at' => now()->subDay()]);
        $this->node(['name' => '香港 · 01']);

        $clash = $this->subscribe($user, 'clash')->assertOk();
        $body = $clash->getContent();

        // 不能是 500，也不能是半截 YAML：骨架齐全、只是没有线路。
        $this->assertStringContainsString('proxies: []', $body);
        $this->assertStringNotContainsString('    type: ss', $body);
        $this->assertStringContainsString('proxy-groups:', $body);
        $this->assertStringContainsString('      - DIRECT', $body);
        $this->assertStringContainsString('  - MATCH,节点选择', $body);
        $this->assertSame(1, substr_count("\n".$body, "\nproxies:"));
        $this->assertNotNull($clash->headers->get('Subscription-Userinfo'));

        $singbox = $this->subscribe($user, 'singbox')->assertOk();
        $config = json_decode($singbox->getContent(), true, 512, JSON_THROW_ON_ERROR);

        // selector 只剩 direct，且不能给一个指向不存在的 tag 的 default。
        $this->assertCount(2, $config['outbounds']);
        $this->assertSame('selector', $config['outbounds'][0]['type']);
        $this->assertSame(['direct'], $config['outbounds'][0]['outbounds']);
        $this->assertArrayNotHasKey('default', $config['outbounds'][0]);
        $this->assertSame('direct', $config['outbounds'][1]['tag']);
        $this->assertNotNull($singbox->headers->get('Subscription-Userinfo'));

        // 默认格式保持原样：200 + 空 base64。
        $this->assertSame('', base64_decode($this->get(route('subscription.show', $user->sub_token))->getContent()));
    }

    public function test_a_disabled_account_gets_no_nodes_in_either_format(): void
    {
        $user = $this->member(['is_active' => false]);
        $this->node(['name' => '香港 · 01']);

        $this->assertStringContainsString('proxies: []', $this->subscribe($user, 'clash')->assertOk()->getContent());

        $config = json_decode($this->subscribe($user, 'singbox')->assertOk()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(['direct'], $config['outbounds'][0]['outbounds']);
    }

    /* ------------------------------------------------------------------ */
    /* 未知 target */
    /* ------------------------------------------------------------------ */

    public function test_an_unknown_target_falls_back_to_the_base64_list(): void
    {
        $user = $this->member();
        $this->node(['name' => 'Tokyo', 'host' => 'jp.example.com', 'port' => 8388]);

        $response = $this->subscribe($user, 'junk')->assertOk();

        // 老客户端会带各种自己发明的参数，400 只会让它们一条节点都拿不到。
        $this->assertStringContainsString('text/plain', (string) $response->headers->get('Content-Type'));

        $decoded = base64_decode($response->getContent());

        $this->assertStringContainsString('ss://', $decoded);
        $this->assertStringContainsString('jp.example.com:8388', $decoded);
    }

    /* ------------------------------------------------------------------ */
    /* NAT：对外端口与监听端口不同 */
    /* ------------------------------------------------------------------ */

    /**
     * NAT 后面 `port` 只在内网可达。订阅里必须给**对外**端口，否则客户端
     * 连的是一个只在内网存在的端口，而且面板看不出原因。
     */
    public function test_a_nat_node_publishes_its_public_port_in_every_format(): void
    {
        $user = $this->member();
        $this->node(['name' => 'NAT 节点', 'host' => 'nat.example.com', 'port' => 8443, 'public_port' => 30001]);

        $clash = $this->subscribe($user, 'clash')->assertOk()->getContent();

        $this->assertStringContainsString('    port: 30001', $clash);
        $this->assertStringNotContainsString('    port: 8443', $clash);

        $config = json_decode($this->subscribe($user, 'singbox')->assertOk()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(30001, $config['outbounds'][0]['server_port']);

        $decoded = base64_decode($this->get(route('subscription.show', $user->sub_token))->getContent());

        $this->assertStringContainsString('nat.example.com:30001', $decoded);
        $this->assertStringNotContainsString('nat.example.com:8443', $decoded);
    }

    public function test_without_a_public_port_the_listen_port_is_published(): void
    {
        $user = $this->member();
        $this->node(['name' => '普通节点', 'host' => 'plain.example.com', 'port' => 8443]);

        $decoded = base64_decode($this->get(route('subscription.show', $user->sub_token))->getContent());

        $this->assertStringContainsString('plain.example.com:8443', $decoded);
        $this->assertStringContainsString('    port: 8443', $this->subscribe($user, 'clash')->getContent());
    }

    /* ------------------------------------------------------------------ */
    /* 多端口：外网 443/80 不可用时的退路 */
    /* ------------------------------------------------------------------ */

    /**
     * 一台节点多听几个端口，订阅里每个端口一条线路，客户端哪条能通就用哪条。
     * 名字必须能区分，否则 Clash / sing-box 里两条重名、后一条盖掉前一条。
     */
    public function test_a_multi_port_node_publishes_one_line_per_port(): void
    {
        $user = $this->member();
        $this->node([
            'name' => '多端口',
            'host' => 'multi.example.com',
            'port' => 443,
            'extra_ports' => [['port' => 8443, 'public' => 30002]],
        ]);

        $decoded = base64_decode($this->get(route('subscription.show', $user->sub_token))->getContent());

        $this->assertStringContainsString('multi.example.com:443', $decoded);
        $this->assertStringContainsString('multi.example.com:30002', $decoded);
        $this->assertStringContainsString(rawurlencode('多端口 :30002'), $decoded);

        $clash = $this->subscribe($user, 'clash')->getContent();

        $this->assertStringContainsString('    port: 443', $clash);
        $this->assertStringContainsString('    port: 30002', $clash);
        $this->assertStringContainsString('"多端口 :30002"', $clash);
    }

    /* ------------------------------------------------------------------ */
    /* 按 User-Agent 自动识别格式 */
    /* ------------------------------------------------------------------ */

    /**
     * 回归：Clash Verge / mihomo 导入订阅时**不带** target 参数，拿到 base64 的
     * URI 列表会直接报 "invalid type: string …, expected a YAML mapping"，
     * 用户看到的就是「导入订阅失败」。
     */
    public function test_a_clash_client_gets_yaml_without_asking_for_it(): void
    {
        $user = $this->member();
        $this->node(['name' => 'Tokyo', 'host' => 'jp.example.com', 'port' => 8388]);

        $response = $this->withHeader('User-Agent', 'clash-verge/v2.4.2')
            ->get(route('subscription.show', $user->sub_token))
            ->assertOk();

        $this->assertStringContainsString('text/yaml', (string) $response->headers->get('Content-Type'));

        $body = $response->getContent();

        $this->assertStringContainsString('proxies:', $body);
        $this->assertStringContainsString('    type: ss', $body);
        $this->assertStringContainsString('    server: "jp.example.com"', $body);
    }

    public function test_a_sing_box_client_gets_json_without_asking_for_it(): void
    {
        $user = $this->member();
        $this->node(['name' => 'Tokyo']);

        $response = $this->withHeader('User-Agent', 'SFA/1.11.0 (Sing-Box)')
            ->get(route('subscription.show', $user->sub_token))
            ->assertOk();

        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));

        $config = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        // 有节点时 outbounds 是「节点… → selector → direct」，所以按类型找而不是按下标。
        $types = array_column($config['outbounds'], 'type');

        $this->assertContains('shadowsocks', $types);
        $this->assertContains('selector', $types);
        $this->assertSame('节点选择', $config['route']['final']);
    }

    public function test_an_unrecognised_client_still_gets_the_base64_list(): void
    {
        $user = $this->member();
        $this->node(['name' => 'Tokyo', 'host' => 'jp.example.com', 'port' => 8388]);

        $response = $this->withHeader('User-Agent', 'v2rayN/6.42')
            ->get(route('subscription.show', $user->sub_token))
            ->assertOk();

        $this->assertStringContainsString('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('ss://', base64_decode($response->getContent()));
    }

    public function test_an_explicit_target_wins_over_the_user_agent(): void
    {
        $user = $this->member();
        $this->node(['name' => 'Tokyo']);

        $response = $this->withHeader('User-Agent', 'clash-verge/v2.4.2')
            ->get(route('subscription.show', $user->sub_token).'?target=singbox')
            ->assertOk();

        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
    }

    /**
     * 同一串 URL 现在按客户端返回不同格式，缓存必须按 User-Agent 分开，
     * 否则 CDN 会把 base64 列表喂给 Clash。
     */
    public function test_every_subscription_response_varies_on_the_user_agent(): void
    {
        $user = $this->member();
        $this->node(['name' => 'Tokyo']);

        foreach (['clash-verge/v2.4.2', 'SFA/1.11.0', 'v2rayN/6.42'] as $agent) {
            $response = $this->withHeader('User-Agent', $agent)
                ->get(route('subscription.show', $user->sub_token))
                ->assertOk();

            $this->assertStringContainsString(
                'User-Agent',
                (string) $response->headers->get('Vary'),
                '缺少 Vary: User-Agent，客户端是 '.$agent,
            );
        }
    }
}

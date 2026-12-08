<?php

namespace Tests\Feature;

use App\Models\Node;
use App\Models\NodeProvisionToken;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\NodeProvisioner;
use App\Support\CountryNames;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The "install a node from the admin screen" path: mint a command, fetch the
 * script, redeem the token, then keep the account list in step.
 */
class NodeProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true, 'is_active' => true]);
    }

    private function member(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'is_active' => true,
            'traffic_limit' => 100 * 1024 ** 3,
            'traffic_used' => 0,
            'expired_at' => now()->addDays(10),
        ], $attributes));
    }

    private function node(array $attributes = []): Node
    {
        return Node::create(array_merge([
            'name' => 'Tokyo',
            'group' => '亚太',
            'country_code' => 'JP',
            'host' => 'jp.example.com',
            'port' => 8388,
            'password' => 'node-secret',
            'is_active' => true,
        ], $attributes));
    }

    /** @param  array<string, mixed>  $overrides */
    private function issue(array $overrides = []): NodeProvisionToken
    {
        return app(NodeProvisioner::class)->issue(array_merge([
            'name' => '香港 · 02',
            'group' => '亚太',
            'country_code' => 'HK',
            'port' => 8388,
            'method' => 'aes-256-gcm',
        ], $overrides));
    }

    private function memberOnPlan(Plan $plan): User
    {
        $user = $this->member();

        Subscription::create([
            'order_no' => 'AP'.Str::upper(Str::random(10)),
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'plan_name' => $plan->name,
            'amount' => 0,
            'traffic_gb' => 100,
            'duration_days' => 30,
            'status' => 'paid',
            'paid_at' => now(),
            'starts_at' => now(),
            'expires_at' => now()->addDays(30),
        ]);

        return $user;
    }

    /* ------------------------------------------------------------------ */
    /* Minting the command */
    /* ------------------------------------------------------------------ */

    public function test_admin_gets_a_ready_to_paste_install_command(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('admin.nodes.provision'), [
                'name' => '香港 · 02',
                'group' => '亚太',
                'country_code' => 'hk',
                'port' => 8388,
                'method' => 'aes-256-gcm',
            ])
            ->assertRedirect()
            ->assertSessionHas('install_command');

        // Nothing is created up front: the node only exists once a server
        // redeems the token and reports its own address.
        $this->assertSame(0, Node::count());

        $token = NodeProvisionToken::sole();
        $this->assertSame('HK', $token->country_code);
        $this->assertSame(8388, $token->port);
        $this->assertNull($token->used_at);
        $this->assertTrue($token->expires_at->isFuture());

        $command = session('install_command');
        $this->assertStringContainsString(route('nodes.install', ['token' => $token->token]), $command);
        $this->assertStringStartsWith('curl -fsSL ', $command);
    }

    public function test_the_command_points_at_the_domain_the_admin_is_browsing(): void
    {
        $this->actingAs($this->admin())
            ->post('http://panel.example.com/admin/nodes/provision', [
                'name' => 'N', 'group' => 'G', 'country_code' => 'JP', 'port' => 8388, 'method' => 'aes-256-gcm',
            ])
            ->assertRedirect();

        /*
         * Not APP_URL: a panel deployed on a domain whose .env still says
         * http://127.0.0.1 would otherwise hand out a command the node can
         * never fetch, and the token would burn on the first attempt.
         */
        $this->assertStringStartsWith(
            'curl -fsSL http://panel.example.com/nodes/install/',
            (string) session('install_command'),
        );
    }

    public function test_the_served_script_refuses_a_plain_http_panel_before_registering(): void
    {
        $token = $this->issue();

        $script = $this->get(route('nodes.install', ['token' => $token->token]))->getContent();

        $guard = strpos($script, 'ALLOW_INSECURE');
        $register = strpos($script, '/api/nodes/register');

        $this->assertNotFalse($guard, 'the HTTPS guard must exist');
        $this->assertNotFalse($register);
        $this->assertLessThan(
            $register,
            $guard,
            'the HTTPS guard must run before the token is sent anywhere',
        );
    }

    public function test_the_script_uses_the_configured_kernel_mirror(): void
    {
        config([
            'panel.node.install_script' => 'https://mirror.example.com/xray-install.sh',
            'panel.node.download_base' => 'https://mirror.example.com/Xray-core',
        ]);

        $token = $this->issue();
        $script = $this->get(route('nodes.install', ['token' => $token->token]))->getContent();

        $this->assertStringContainsString('https://mirror.example.com/xray-install.sh', $script);
        $this->assertStringContainsString('https://mirror.example.com/Xray-core', $script);
        $this->assertStringNotContainsString('https://github.com/XTLS/Xray-install', $script);
    }

    /**
     * 回归：默认值曾经写成 "${XRAY_RELEASE_API:-'https://…'}"，而双引号里的单引号是
     * 字面字符，curl 收到的是 'https://…'，直接报
     * "URL rejected: Port number was not a decimal number between 0 and 65535" ——
     * 节点安装会整段卡在「安装 Xray」这一步。
     */
    public function test_the_kernel_urls_are_not_wrapped_in_literal_quotes(): void
    {
        $token = $this->issue();
        $script = $this->get(route('nodes.install', ['token' => $token->token]))->getContent();

        $this->assertStringNotContainsString(":-'", $script);
        $this->assertStringContainsString(
            'XRAY_RELEASE_API="${XRAY_RELEASE_API:-$XRAY_RELEASE_API_DEFAULT}"',
            $script,
        );
        $this->assertStringContainsString(
            "XRAY_RELEASE_API_DEFAULT='https://api.github.com/repos/XTLS/Xray-core/releases/latest'",
            $script,
        );
    }

    /**
     * 空脚本喂给 bash 会返回 0：下载失败曾被当成安装成功，最后报一个与真实原因
     * 无关的「无法确定 Xray 版本」。
     */
    public function test_a_failed_kernel_download_does_not_look_like_success(): void
    {
        $token = $this->issue();
        $script = $this->get(route('nodes.install', ['token' => $token->token]))->getContent();

        $this->assertStringNotContainsString('bash -c "$(curl', $script);
        $this->assertStringContainsString('install_xray_official', $script);
        $this->assertStringContainsString('[ ! -s "$script" ]', $script);
    }

    /**
     * 回归：agent 曾把新配置写成 `config.json.new`，而 Xray **按扩展名判断格式**
     * （`.new` 认不出来），`-test` 必然失败 —— 于是每一轮下发都被丢弃，
     * `config.json` 永远不出现，节点"在线"却一条线路都连不上。
     */
    public function test_the_agent_validates_a_json_suffixed_temp_file(): void
    {
        $token = $this->issue();
        $script = $this->get(route('nodes.install', ['token' => $token->token]))->getContent();

        $this->assertStringContainsString('tmp="${XRAY_CONFIG%.json}.new.json"', $script);
        $this->assertStringNotContainsString('tmp="${XRAY_CONFIG}.new"', $script);
    }

    public function test_the_agent_prints_the_kernel_error_when_a_config_is_rejected(): void
    {
        $token = $this->issue();
        $script = $this->get(route('nodes.install', ['token' => $token->token]))->getContent();

        // 把内核的 stderr 留着，别再只留一句"未通过校验"；命令按内核分派。
        $this->assertStringContainsString('kernel_check "$tmp" 2>&1', $script);
        $this->assertStringContainsString('timeout 20 "$KERNEL_BIN" run -test -c "$1" 2>&1', $script);
        $this->assertStringContainsString('timeout 20 "$KERNEL_BIN" check -c "$1" 2>&1', $script);
        $this->assertStringContainsString('tail -n 3 >&2', $script);
    }

    /**
     * 内核缺失时必须在**注册之前**停下：否则会得到一台「在线但没有内核」的
     * 节点——面板一切正常，客户端一条都连不上。
     */
    public function test_the_installer_refuses_to_register_without_a_kernel(): void
    {
        $token = $this->issue();
        $script = $this->get(route('nodes.install', ['token' => $token->token]))->getContent();

        $guard = strpos($script, '! "$KERNEL_BIN" version >/dev/null 2>&1');
        $register = strpos($script, '/api/nodes/register');

        $this->assertNotFalse($guard, '安装脚本缺少内核校验');
        $this->assertNotFalse($register);
        $this->assertLessThan($register, $guard, '内核校验必须排在注册之前');
    }

    /* ------------------------------------------------------------------ */
    /* 内核可选：sing-box */
    /* ------------------------------------------------------------------ */

    public function test_a_sing_box_node_gets_a_sing_box_config(): void
    {
        $node = $this->node([
            'kernel' => 'singbox',
            'protocol' => 'vless-reality',
            'reality_dest' => 'www.microsoft.com:443',
            'reality_server_names' => 'www.microsoft.com',
            'reality_private_key' => 'PRIVATE',
            'reality_short_id' => 'abcd1234',
        ]);

        $config = $this->getJson(route('api.nodes.users', $node), ['Authorization' => 'Bearer node-secret'])
            ->json('xray_config');

        $this->assertSame('vless', $config['inbounds'][0]['type']);
        $this->assertArrayHasKey('experimental', $config);
        // Xray 专属的键一个都不该出现：混在一起说明分发改错了。
        $this->assertArrayNotHasKey('policy', $config);
        $this->assertArrayNotHasKey('api', $config);
    }

    /**
     * sing-box 的 `v2ray_api` 是只读的统计接口，没有 HandlerService。
     * 面板必须把增量关掉，否则 agent 会拿着一个不存在的服务名去试。
     */
    public function test_incremental_updates_are_off_for_sing_box_even_when_the_flag_is_on(): void
    {
        config(['panel.node.incremental_users' => true]);

        $node = $this->node(['kernel' => 'singbox']);

        $payload = $this->getJson(route('api.nodes.users', $node), ['Authorization' => 'Bearer node-secret'])->json();

        $this->assertFalse($payload['incremental']);
        $this->assertNotContains('HandlerService', $payload['xray_config']['experimental'] ?? []);
    }

    public function test_the_install_command_carries_the_kernel(): void
    {
        $token = $this->issue(['kernel' => 'singbox']);
        $script = $this->get(route('nodes.install', ['token' => $token->token]))->getContent();

        $this->assertStringContainsString("NODE_KERNEL='singbox'", $script);
        $this->assertStringContainsString('install_singbox', $script);
        $this->assertStringContainsString("KERNEL_BIN='/usr/local/bin/sing-box'", $script);
        $this->assertStringContainsString("KERNEL_SERVICE='sing-box'", $script);
    }

    public function test_an_old_token_without_a_kernel_still_installs_xray(): void
    {
        $token = $this->issue();
        $script = $this->get(route('nodes.install', ['token' => $token->token]))->getContent();

        $this->assertStringContainsString("NODE_KERNEL='xray'", $script);
    }

    public function test_the_agent_sends_the_kernel_state_on_every_poll(): void
    {
        $token = $this->issue();
        $script = $this->get(route('nodes.install', ['token' => $token->token]))->getContent();

        $this->assertStringContainsString('systemctl is-active --quiet "$KERNEL_SERVICE" || kernel=stopped', $script);
        $this->assertStringContainsString('X-Kernel-State: ${kernel}', $script);
    }

    /* ------------------------------------------------------------------ */
    /* 增量增删用户（默认关）与按 IP 整形 */
    /* ------------------------------------------------------------------ */

    /**
     * `HandlerService` 是运行时增删用户的前提。默认**不出现**：开关关着时 agent
     * 走整份配置 + 重启，多开一个能改运行时状态的接口只是多一个面。
     */
    public function test_the_handler_service_is_only_exposed_when_incremental_updates_are_on(): void
    {
        $node = $this->node();
        $headers = ['Authorization' => 'Bearer node-secret'];

        config(['panel.node.incremental_users' => false]);
        $off = $this->getJson(route('api.nodes.users', $node), $headers)->json('xray_config.api.services');
        $this->assertSame(['StatsService'], $off);

        config(['panel.node.incremental_users' => true]);
        $on = $this->getJson(route('api.nodes.users', $node), $headers)->json('xray_config.api.services');
        $this->assertSame(['HandlerService', 'StatsService'], $on);
    }

    public function test_the_payload_carries_the_incremental_flag_and_the_ip_limits(): void
    {
        $node = $this->node();

        config([
            'panel.node.incremental_users' => true,
            'panel.node.limit_connections' => 20,
            'panel.node.limit_mbps' => 5,
        ]);

        $payload = $this->getJson(route('api.nodes.users', $node), ['Authorization' => 'Bearer node-secret'])->json();

        $this->assertTrue($payload['incremental']);
        $this->assertSame(['connections' => 20, 'mbps' => 5], $payload['limits']);
    }

    /** 只改上限也必须换 revision，否则节点永远拿 304、规则永远不会更新。 */
    public function test_changing_only_the_limits_changes_the_revision(): void
    {
        $node = $this->node();
        $headers = ['Authorization' => 'Bearer node-secret'];

        config(['panel.node.limit_connections' => 0]);
        $before = $this->getJson(route('api.nodes.users', $node), $headers)->json('revision');

        config(['panel.node.limit_connections' => 30]);
        $after = $this->getJson(route('api.nodes.users', $node), $headers)->json('revision');

        $this->assertNotSame($before, $after);
    }

    public function test_the_agent_has_a_gated_incremental_user_path(): void
    {
        $token = $this->issue();
        $script = $this->get(route('nodes.install', ['token' => $token->token]))->getContent();

        $this->assertStringContainsString('apply_users_incrementally', $script);
        $this->assertStringContainsString('users_only_changed', $script);
        $this->assertStringContainsString('[ "$incremental" = "true" ]', $script);
        // 增量失败必须回退，否则会静默丢用户。
        $this->assertStringContainsString('回退到整份配置 + 重启', $script);
    }

    public function test_the_agent_shapes_traffic_per_source_ip_in_its_own_table(): void
    {
        $token = $this->issue();
        $script = $this->get(route('nodes.install', ['token' => $token->token]))->getContent();

        $this->assertStringContainsString('LIMITS_TABLE=aero_limits', $script);
        $this->assertStringContainsString('ct count over', $script);
        $this->assertStringContainsString('limit rate over', $script);
        // 只作用于节点端口；失败要回退成不限制，绝不能把节点弄成不可用。
        $this->assertStringContainsString('tcp dport ${port}', $script);
        $this->assertStringContainsString('已回退为不限制', $script);
    }

    /* ------------------------------------------------------------------ */
    /* 稳定性：进程活着 ≠ 端口在听 */
    /* ------------------------------------------------------------------ */

    /**
     * 回归：agent 以前只看 `systemctl is-active`。配置写坏、端口被占时进程能
     * "活着"，端口却没人监听，节点静默变黑——今天那个 `.new` 扩展名问题就是
     * 这样藏了几天。
     */
    public function test_the_agent_verifies_the_port_is_really_listening(): void
    {
        $token = $this->issue();
        $script = $this->get(route('nodes.install', ['token' => $token->token]))->getContent();

        $this->assertStringContainsString('port_listening()', $script);
        $this->assertStringContainsString('! systemctl is-active --quiet "$KERNEL_SERVICE" || ! port_listening', $script);
        // 查不了（没有 ss、端口未知）时不能判成"坏了"，否则会误回滚好配置。
        $this->assertStringContainsString('command -v ss >/dev/null 2>&1 || return 0', $script);
    }

    public function test_the_kernel_config_test_is_time_boxed(): void
    {
        $token = $this->issue();
        $script = $this->get(route('nodes.install', ['token' => $token->token]))->getContent();

        $this->assertStringContainsString('timeout 20 "$KERNEL_BIN" run -test', $script);
        $this->assertStringContainsString('timeout 20 systemctl restart "$KERNEL_SERVICE"', $script);
    }

    /** 面板长时间不可达时 spool 会一直长；撑爆磁盘比丢一段流量严重得多。 */
    public function test_the_agent_caps_its_local_traffic_spool(): void
    {
        $token = $this->issue();
        $script = $this->get(route('nodes.install', ['token' => $token->token]))->getContent();

        $this->assertStringContainsString('spool_guard()', $script);
        $this->assertStringContainsString('tail -n 20000', $script);
        $this->assertStringContainsString('8 * 1024 * 1024', $script);
    }

    /** 崩溃循环要能被 systemd 拦住，别无限重启烧 CPU。 */
    public function test_both_units_survive_a_crash_loop(): void
    {
        $token = $this->issue();
        $script = $this->get(route('nodes.install', ['token' => $token->token]))->getContent();

        // 三个 unit：xray、sing-box（按内核二选一）、agent。
        $this->assertSame(3, substr_count($script, 'StartLimitBurst'));
        $this->assertSame(3, substr_count($script, 'StartLimitIntervalSec=300'));
    }

    /** 出问题时一条命令就能拿到全部事实，不必再人工拼检查。 */
    public function test_the_agent_ships_a_self_check_mode(): void
    {
        $token = $this->issue();
        $script = $this->get(route('nodes.install', ['token' => $token->token]))->getContent();

        $this->assertStringContainsString('self_check()', $script);
        $this->assertStringContainsString('--check|check) self_check', $script);
        $this->assertStringContainsString('配置校验：', $script);
        $this->assertStringContainsString('面板连通：HTTP', $script);
    }

    /* ------------------------------------------------------------------ */
    /* agent 自更新 */
    /* ------------------------------------------------------------------ */

    /**
     * 以前每改一次 agent 都要重装节点（新建节点行、重填端口、客户端重新导入）。
     * 现在面板把同一份脚本下发，agent 自己比对哈希替换。
     */
    public function test_the_agent_script_is_served_for_self_update(): void
    {
        $node = $this->node();

        $response = $this->get(route('api.nodes.agent', $node), ['Authorization' => 'Bearer node-secret'])
            ->assertOk();

        $body = $response->getContent();

        $this->assertStringStartsWith('#!/usr/bin/env bash', $body);
        $this->assertStringContainsString('self_update()', $body);
        $this->assertStringContainsString('bash -n', $body);
        $this->assertStringContainsString('text/x-shellscript', (string) $response->headers->get('Content-Type'));
    }

    public function test_the_agent_endpoint_requires_the_node_key(): void
    {
        $node = $this->node();

        $this->get(route('api.nodes.agent', $node))->assertUnauthorized();
        $this->get(route('api.nodes.agent', $node), ['Authorization' => 'Bearer wrong'])->assertUnauthorized();

        $this->get(route('api.nodes.agent', $this->node(['is_active' => false])), ['Authorization' => 'Bearer node-secret'])
            ->assertForbidden();
    }

    public function test_the_installer_embeds_the_same_agent_and_its_update_url(): void
    {
        $token = $this->issue();
        $script = $this->get(route('nodes.install', ['token' => $token->token]))->getContent();

        // agent.env 里要写自更新地址，否则节点永远不知道自己该去问谁要新版本。
        $this->assertStringContainsString("AGENT_URL='", $script);
        $this->assertStringContainsString('/api/nodes/${NODE_ID}/agent', $script);

        // 安装时写进节点的那份 agent，与自更新下发的那份是同一个来源。
        $this->assertStringContainsString('self_update()', $script);
        $this->assertStringNotContainsString('__AGENT_SCRIPT__', $script);

        /*
         * 逐字节一致（只差 heredoc 补的那个换行）：否则节点装完的脚本与 API
         * 下发的那份哈希不同，每个节点启动后都会白白自更新一次。
         */
        $this->assertStringContainsString(rtrim($this->agentScript(), "\n"), $script);
    }

    private function agentScript(): string
    {
        return (string) file_get_contents(resource_path('node/aero-node-agent.sh'));
    }

    public function test_a_non_admin_cannot_mint_an_install_command(): void
    {
        $this->actingAs($this->member())
            ->post(route('admin.nodes.provision'), [
                'name' => 'N', 'group' => 'G', 'country_code' => 'JP', 'port' => 8388, 'method' => 'aes-256-gcm',
            ])
            ->assertForbidden();

        $this->assertSame(0, NodeProvisionToken::count());
    }

    public function test_provision_rejects_a_bad_port(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.nodes.provision'), [
                'name' => 'N', 'group' => 'G', 'country_code' => 'JP', 'port' => 70000, 'method' => 'aes-256-gcm',
            ])
            ->assertSessionHasErrors('port');

        $this->assertSame(0, NodeProvisionToken::count());
    }

    /* ------------------------------------------------------------------ */
    /* Serving the script */
    /* ------------------------------------------------------------------ */

    public function test_install_script_embeds_the_token_and_the_register_url(): void
    {
        $token = $this->issue();

        $response = $this->get(route('nodes.install', ['token' => $token->token]));

        $response->assertOk();
        $this->assertStringContainsString('text/plain', (string) $response->headers->get('Content-Type'));

        $script = $response->getContent();

        $this->assertStringContainsString($token->token, $script);
        $this->assertStringContainsString('/api/nodes/register', $script);
        $this->assertStringContainsString("NODE_PORT='8388'", $script);
        $this->assertStringContainsString("NODE_METHOD='aes-256-gcm'", $script);
        $this->assertStringContainsString('aero-node-agent.sh', $script);
    }

    public function test_install_script_is_gone_for_an_unknown_token(): void
    {
        $this->get(route('nodes.install', ['token' => 'nope']))->assertNotFound();
    }

    public function test_install_script_is_gone_once_the_token_expires(): void
    {
        $token = $this->issue();
        $token->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->get(route('nodes.install', ['token' => $token->token]))->assertNotFound();
    }

    public function test_install_script_is_gone_once_the_token_is_spent(): void
    {
        $token = $this->issue();

        $this->postJson(route('api.nodes.register'), ['token' => $token->token])->assertCreated();

        $this->get(route('nodes.install', ['token' => $token->token]))->assertNotFound();
    }

    public function test_a_node_name_cannot_break_out_of_the_served_script(): void
    {
        $token = $this->issue(['name' => "evil'; rm -rf / #"]);

        $script = $this->get(route('nodes.install', ['token' => $token->token]))->getContent();

        /*
         * The name is operator input that ends up inside single quotes in a
         * script piped straight into bash, so any quote in it is stripped
         * rather than escaped. The payload may stay as text — it just has to
         * stay inside the quotes.
         */
        $this->assertStringContainsString("NODE_NAME='evil; rm -rf / #'", $script);
        $this->assertStringNotContainsString("evil'", $script);
    }

    /* ------------------------------------------------------------------ */
    /* Redeeming the token */
    /* ------------------------------------------------------------------ */

    public function test_registering_creates_the_node_and_returns_its_keys(): void
    {
        $token = $this->issue();

        $response = $this->postJson(route('api.nodes.register'), ['token' => $token->token])
            ->assertCreated()
            ->assertJsonPath('node.name', '香港 · 02')
            ->assertJsonPath('node.port', 8388)
            ->assertJsonPath('node.method', 'aes-256-gcm');

        $node = Node::sole();

        // The address is the caller's, not something an operator typed.
        $this->assertSame('127.0.0.1', $node->host);
        $this->assertTrue($node->is_active);
        $this->assertNotNull($node->last_seen_at);
        $this->assertSame($node->password, $response->json('report_token'));
        $this->assertStringContainsString('/api/nodes/'.$node->id.'/traffic', $response->json('report_url'));
        $this->assertStringContainsString('/api/nodes/'.$node->id.'/users', $response->json('users_url'));

        $this->assertNotNull($token->fresh()->used_at);
        $this->assertSame($node->id, $token->fresh()->node_id);
    }

    public function test_register_accepts_a_reported_host_for_nat_servers(): void
    {
        $token = $this->issue();

        $this->postJson(route('api.nodes.register'), [
            'token' => $token->token,
            'host' => 'hk2.example.com',
        ])->assertCreated();

        $this->assertSame('hk2.example.com', Node::sole()->host);
    }

    public function test_a_token_cannot_install_a_second_node(): void
    {
        $token = $this->issue();

        $this->postJson(route('api.nodes.register'), ['token' => $token->token])->assertCreated();

        $this->postJson(route('api.nodes.register'), ['token' => $token->token])->assertNotFound();

        $this->assertSame(1, Node::count());
    }

    public function test_register_rejects_an_expired_token(): void
    {
        $token = $this->issue();
        $token->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->postJson(route('api.nodes.register'), ['token' => $token->token])->assertNotFound();

        $this->assertSame(0, Node::count());
    }

    public function test_register_validates_the_payload(): void
    {
        $this->postJson(route('api.nodes.register'), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('token');
    }

    /* ------------------------------------------------------------------ */
    /* Account list */
    /* ------------------------------------------------------------------ */

    public function test_user_list_requires_the_node_key(): void
    {
        $node = $this->node();

        $this->getJson(route('api.nodes.users', $node))->assertUnauthorized();
        $this->getJson(route('api.nodes.users', $node), ['Authorization' => 'Bearer wrong'])->assertUnauthorized();
        $this->getJson(route('api.nodes.users', $node), ['Authorization' => 'Bearer node-secret'])->assertOk();
    }

    public function test_user_list_is_refused_for_a_disabled_node(): void
    {
        $node = $this->node(['is_active' => false]);

        $this->getJson(route('api.nodes.users', $node), ['Authorization' => 'Bearer node-secret'])
            ->assertForbidden();
    }

    public function test_user_list_marks_the_node_alive(): void
    {
        $node = $this->node(['last_seen_at' => null]);

        $this->assertFalse($node->isOnline());

        $this->getJson(route('api.nodes.users', $node), ['Authorization' => 'Bearer node-secret'])->assertOk();

        $this->assertTrue($node->fresh()->isOnline());
    }

    public function test_an_unchanged_directory_answers_304_and_still_counts_as_a_heartbeat(): void
    {
        $node = $this->node(['last_seen_at' => null]);
        $this->member();

        $first = $this->getJson(route('api.nodes.users', $node), ['Authorization' => 'Bearer node-secret'])
            ->assertOk();

        $etag = $first->headers->get('ETag');
        $this->assertNotNull($etag);

        $node->forceFill(['last_seen_at' => null])->save();

        $second = $this->getJson(route('api.nodes.users', $node), [
            'Authorization' => 'Bearer node-secret',
            'If-None-Match' => $etag,
        ]);

        $second->assertStatus(304);
        $this->assertSame('', $second->getContent());

        // A node with nothing new to say is still alive.
        $this->assertTrue($node->fresh()->isOnline());
    }

    /**
     * 回归：「在线」只看 agent 有没有轮询，内核崩了照样显示在线。agent 现在
     * 每轮把 `systemctl is-active xray` 的结果带上来，面板才分得清这两种情况。
     */
    public function test_the_agent_reports_whether_the_kernel_is_running(): void
    {
        $node = $this->node();

        $this->getJson(route('api.nodes.users', $node), [
            'Authorization' => 'Bearer node-secret',
            'X-Kernel-State' => 'stopped',
        ])->assertOk();

        $fresh = $node->fresh();

        $this->assertSame('stopped', $fresh->kernel_state);
        $this->assertNotNull($fresh->kernel_checked_at);
        $this->assertFalse($fresh->kernelRunning());
        $this->assertSame('no_kernel', $fresh->status());
    }

    public function test_an_unknown_kernel_state_is_ignored_instead_of_stored(): void
    {
        $node = $this->node();

        $this->getJson(route('api.nodes.users', $node), [
            'Authorization' => 'Bearer node-secret',
            'X-Kernel-State' => 'maybe',
        ])->assertOk();

        $this->assertNull($node->fresh()->kernel_state);
    }

    public function test_a_304_still_carries_the_kernel_state(): void
    {
        $node = $this->node();
        $this->member();

        $etag = $this->getJson(route('api.nodes.users', $node), ['Authorization' => 'Bearer node-secret'])
            ->headers->get('ETag');

        $this->getJson(route('api.nodes.users', $node), [
            'Authorization' => 'Bearer node-secret',
            'If-None-Match' => $etag,
            'X-Kernel-State' => 'stopped',
        ])->assertStatus(304);

        $this->assertSame('stopped', $node->fresh()->kernel_state);
    }

    public function test_the_etag_changes_when_the_directory_does(): void
    {
        $node = $this->node();
        $this->member();

        $etag = $this->getJson(route('api.nodes.users', $node), ['Authorization' => 'Bearer node-secret'])
            ->headers->get('ETag');

        $this->member();

        $this->getJson(route('api.nodes.users', $node), [
            'Authorization' => 'Bearer node-secret',
            'If-None-Match' => $etag,
        ])->assertOk();
    }

    public function test_the_nodes_screen_flags_an_address_clients_cannot_reach(): void
    {
        $this->node(['name' => 'Loopback', 'host' => '127.0.0.1', 'port' => 8388]);
        $this->node(['name' => 'Public', 'host' => '203.0.113.9', 'port' => 8389]);

        $this->actingAs($this->admin())
            ->get(route('admin.nodes.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('nodes.0.host_is_private', true)
                ->where('nodes.1.host_is_private', false));
    }

    public function test_user_list_carries_credentials_only_for_accounts_that_can_connect(): void
    {
        $node = $this->node();

        $good = $this->member();
        $expired = $this->member(['expired_at' => now()->subDay()]);
        $exhausted = $this->member(['traffic_used' => 100 * 1024 ** 3]);
        $suspended = $this->member(['is_active' => false]);

        $response = $this->getJson(route('api.nodes.users', $node), ['Authorization' => 'Bearer node-secret'])
            ->assertOk();

        $uuids = collect($response->json('users'))->pluck('uuid')->all();

        $this->assertSame(1, $response->json('accounts'));
        $this->assertSame([$good->uuid], $uuids);
        $this->assertNotContains($expired->uuid, $uuids);
        $this->assertNotContains($exhausted->uuid, $uuids);
        $this->assertNotContains($suspended->uuid, $uuids);

        // The password a client authenticates with lives in the config, not in
        // the plain account list.
        $clients = collect($response->json('xray_config.inbounds'))
            ->firstWhere('tag', 'ss-in')['settings']['clients'];

        $this->assertSame([['password' => $good->secret, 'email' => $good->uuid]], $clients);
    }

    public function test_a_plan_scoped_node_only_serves_its_own_customers(): void
    {
        $node = $this->node();

        $plan = Plan::create(['name' => '标准', 'slug' => 'standard', 'price' => 10, 'traffic_gb' => 100, 'duration_days' => 30]);
        $other = Plan::create(['name' => '其他', 'slug' => 'other', 'price' => 10, 'traffic_gb' => 100, 'duration_days' => 30]);

        $plan->nodes()->sync([$node->id]);

        $mine = $this->memberOnPlan($plan);
        $theirs = $this->memberOnPlan($other);
        $planless = $this->member();

        $response = $this->getJson(route('api.nodes.users', $node), ['Authorization' => 'Bearer node-secret'])
            ->assertOk();

        $uuids = collect($response->json('users'))->pluck('uuid')->all();

        $this->assertSame([$mine->uuid], $uuids);
        $this->assertNotContains($theirs->uuid, $uuids);
        $this->assertNotContains($planless->uuid, $uuids);
    }

    public function test_the_revision_changes_when_the_account_set_changes(): void
    {
        $node = $this->node();
        $first = $this->member();

        $before = $this->getJson(route('api.nodes.users', $node), ['Authorization' => 'Bearer node-secret'])
            ->assertOk()
            ->json('revision');

        // Same set again: the revision must be stable, or every poll would
        // trigger a needless Xray restart.
        $again = $this->getJson(route('api.nodes.users', $node), ['Authorization' => 'Bearer node-secret'])
            ->json('revision');

        $this->assertSame($before, $again);

        $this->member();

        $after = $this->getJson(route('api.nodes.users', $node), ['Authorization' => 'Bearer node-secret'])
            ->json('revision');

        $this->assertNotSame($before, $after);
        $this->assertNotNull($first->fresh());
    }

    public function test_a_node_with_no_plan_serves_every_connectable_account(): void
    {
        $node = $this->node();
        $one = $this->member();
        $two = $this->member();

        $uuids = collect(
            $this->getJson(route('api.nodes.users', $node), ['Authorization' => 'Bearer node-secret'])
                ->json('users')
        )->pluck('uuid')->sort()->values()->all();

        $this->assertSame(collect([$one->uuid, $two->uuid])->sort()->values()->all(), $uuids);
    }

    public function test_the_nodes_screen_reports_liveness(): void
    {
        $this->node(['last_seen_at' => now()]);

        $this->actingAs($this->admin())
            ->get(route('admin.nodes.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Nodes/Index')
                ->where('nodes.0.online', true));
    }

    /* ------------------------------------------------------------------ */
    /* 一键安装：一个字段都不填 */
    /* ------------------------------------------------------------------ */

    public function test_the_one_click_button_hands_out_a_command_without_creating_a_node(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.nodes.quick'))
            ->assertRedirect()
            ->assertSessionHas('install_command')
            ->assertSessionHas('install_expires_at')
            ->assertSessionHas('quick_node');

        $this->assertSame(0, Node::count());

        $token = NodeProvisionToken::sole();

        $this->assertSame('节点 01', $token->name);
        $this->assertSame('XX', $token->country_code);
        $this->assertSame(8388, $token->port);
        $this->assertSame(config('panel.node.default_method'), $token->method);

        $command = (string) session('install_command');
        $this->assertStringStartsWith('curl -fsSL ', $command);
        $this->assertStringContainsString(route('nodes.install', ['token' => $token->token]), $command);

        // 端口不在命令里，也不在表单里，所以只能由提示文案交代。
        $this->assertStringContainsString('8388', (string) session('success'));
        $this->assertSame(8388, session('quick_node')['port']);
    }

    public function test_quick_defaults_skip_a_port_another_node_already_uses(): void
    {
        $this->node(['port' => 8388]);

        $defaults = app(NodeProvisioner::class)->quickDefaults();

        $this->assertSame(8389, $defaults['port']);
        $this->assertSame('节点 02', $defaults['name']);
        $this->assertSame('XX', $defaults['country_code']);
        $this->assertSame(config('panel.node.default_group'), $defaults['group']);
    }

    public function test_quick_defaults_keep_counting_past_a_name_that_is_taken(): void
    {
        // 节点数只有 1，但 "节点 02" 已经被占，序号必须继续往后找。
        $this->node(['name' => '节点 02', 'port' => 8388]);

        $this->assertSame('节点 03', app(NodeProvisioner::class)->quickDefaults()['name']);
    }

    /* ------------------------------------------------------------------ */
    /* 安装时上报的国家 */
    /* ------------------------------------------------------------------ */

    public function test_a_reported_country_names_an_automatically_named_node(): void
    {
        $token = $this->issue(['name' => '节点 01', 'country_code' => 'XX']);

        $this->postJson(route('api.nodes.register'), ['token' => $token->token, 'country' => 'hk'])
            ->assertCreated()
            ->assertJsonPath('node.name', '香港 · 01');

        $this->assertSame('HK', Node::sole()->country_code);

        $this->assertSame('香港', CountryNames::zh('hk'));
        $this->assertNull(CountryNames::zh('ZZ'));
    }

    public function test_a_reported_country_does_not_overwrite_the_region_on_the_token(): void
    {
        $token = $this->issue();

        $this->postJson(route('api.nodes.register'), ['token' => $token->token, 'country' => 'JP'])
            ->assertCreated();

        $node = Node::sole();

        $this->assertSame('HK', $node->country_code);
        $this->assertSame('香港 · 02', $node->name);
    }

    public function test_a_reported_country_with_no_chinese_name_still_sets_the_code(): void
    {
        $token = $this->issue(['name' => '节点 01', 'country_code' => 'XX']);

        $this->postJson(route('api.nodes.register'), ['token' => $token->token, 'country' => 'ZZ'])
            ->assertCreated();

        $node = Node::sole();

        // 查不到中文名就只写代码：编一个假地区比显示 "ZZ" 更误导人。
        $this->assertSame('ZZ', $node->country_code);
        $this->assertSame('节点 01', $node->name);
    }

    public function test_registering_without_a_country_keeps_the_placeholder(): void
    {
        // 探测失败（没外网、接口超时）时脚本不会带 country，注册照常成功。
        $token = $this->issue(['name' => '节点 01', 'country_code' => 'XX']);

        $this->postJson(route('api.nodes.register'), ['token' => $token->token])->assertCreated();

        $node = Node::sole();

        $this->assertSame('XX', $node->country_code);
        $this->assertSame('节点 01', $node->name);
    }

    public function test_register_rejects_a_country_that_is_not_a_two_letter_code(): void
    {
        $token = $this->issue(['country_code' => 'XX']);

        foreach (['HKG', 'h1'] as $bad) {
            $this->postJson(route('api.nodes.register'), ['token' => $token->token, 'country' => $bad])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('country');
        }

        $this->assertSame(0, Node::count());
    }

    public function test_the_install_script_reports_the_country_it_detects(): void
    {
        $token = $this->issue();

        $script = $this->get(route('nodes.install', ['token' => $token->token]))->getContent();

        // 探测失败不能让安装中断：整行以 `|| true` 收尾，否则 set -e 会直接退出。
        $this->assertMatchesRegularExpression(
            '/COUNTRY=\$\(curl[^\n]*ipinfo\.io\/country[^\n]*\|\| true\)/',
            $script,
        );
        // 国家码由 jq 的条件表达式决定，不是拼字符串拼进去的。
        $this->assertStringContainsString('--arg country', $script);
        $this->assertStringContainsString('test("^[A-Z]{2}$")', $script);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Node;
use App\Models\User;
use App\Services\RealityDestChecker;
use App\Services\RealityProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * REALITY 密钥轮换与伪装目标探测。
 *
 * 两件事都只对 `vless-reality` 节点有意义，所以"别的协议上不该有效果"本身
 * 就是要守住的行为。
 */
class RealityDestTest extends TestCase
{
    use RefreshDatabase;

    /* ------------------------------------------------------------------ */
    /* 密钥轮换 */
    /* ------------------------------------------------------------------ */

    public function test_an_admin_can_rotate_a_reality_keypair(): void
    {
        $node = $this->realityNode();
        $oldPrivate = $node->reality_private_key;
        $oldPublic = $node->reality_public_key;
        $oldShortId = $node->reality_short_id;

        // 先写一份探测结果，轮换后必须被清掉：旧密钥的结论对新密钥没有意义。
        $node->forceFill([
            'reality_checked_at' => now(),
            'reality_dest_ok' => true,
            'reality_dest_detail' => 'TLSv1.3',
        ])->save();

        $this->actingAs($this->admin())
            ->post(route('admin.nodes.reality.rotate', $node))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $fresh = $node->fresh();

        $this->assertNotSame($oldPrivate, $fresh->reality_private_key);
        $this->assertNotSame($oldPublic, $fresh->reality_public_key);
        $this->assertNotSame($oldShortId, $fresh->reality_short_id);
        $this->assertNull($fresh->reality_checked_at);
        $this->assertNull($fresh->reality_dest_ok);
    }

    /**
     * 换密钥的代价是**所有**客户端都要重新导入订阅，所以后台按钮会先确认；
     * 服务端这边至少不能把 shadowsocks 节点也"轮换"成一把没人用的密钥。
     */
    public function test_rotating_a_node_that_is_not_reality_is_refused(): void
    {
        $node = Node::create([
            'name' => 'SS 节点', 'group' => '默认', 'country_code' => 'JP',
            'host' => 'ss.example.com', 'port' => 8388, 'method' => 'aes-256-gcm',
            'protocol' => 'shadowsocks',
        ]);

        $this->actingAs($this->admin())
            ->post(route('admin.nodes.reality.rotate', $node))
            ->assertSessionHasErrors('reality');

        $this->assertNull($node->fresh()->reality_private_key);
    }

    public function test_a_non_admin_cannot_rotate_reality_keys(): void
    {
        $node = $this->realityNode();
        $before = $node->reality_private_key;

        $this->actingAs($this->member())
            ->post(route('admin.nodes.reality.rotate', $node))
            ->assertForbidden();

        $this->assertSame($before, $node->fresh()->reality_private_key);
    }

    /* ------------------------------------------------------------------ */
    /* 伪装目标探测 */
    /* ------------------------------------------------------------------ */

    public function test_the_command_records_a_healthy_target(): void
    {
        $node = $this->realityNode();
        $this->fakeProbe(['ok' => true, 'protocol' => 'TLSv1.3', 'error' => null]);

        $this->artisan('panel:check-reality')->assertExitCode(0);

        $fresh = $node->fresh();
        $this->assertTrue($fresh->reality_dest_ok);
        $this->assertNotNull($fresh->reality_checked_at);
        $this->assertStringContainsString('TLSv1.3', (string) $fresh->reality_dest_detail);
    }

    /**
     * 异常时返回非零退出码，cron 才会把这件事报出来——静默的伪装失效最难发现。
     */
    public function test_the_command_reports_a_broken_target(): void
    {
        $node = $this->realityNode();
        $this->fakeProbe(['ok' => false, 'protocol' => null, 'error' => 'certificate expired']);

        $this->artisan('panel:check-reality')->assertExitCode(1);

        $fresh = $node->fresh();
        $this->assertFalse($fresh->reality_dest_ok);
        $this->assertStringContainsString('certificate expired', (string) $fresh->reality_dest_detail);
    }

    public function test_the_command_ignores_nodes_of_other_protocols(): void
    {
        $reality = $this->realityNode();
        $ss = Node::create([
            'name' => 'SS 节点', 'group' => '默认', 'country_code' => 'JP',
            'host' => 'ss.example.com', 'port' => 8388, 'method' => 'aes-256-gcm',
            'protocol' => 'shadowsocks',
        ]);

        $this->fakeProbe(['ok' => true, 'protocol' => 'TLSv1.3', 'error' => null]);

        $this->artisan('panel:check-reality')->assertExitCode(0);

        $this->assertNotNull($reality->fresh()->reality_checked_at);
        $this->assertNull($ss->fresh()->reality_checked_at);
    }

    public function test_the_nodes_page_exposes_the_probe_result(): void
    {
        $node = $this->realityNode();
        $node->forceFill([
            'reality_checked_at' => now(),
            'reality_dest_ok' => false,
            'reality_dest_detail' => '目标只协商到 TLSv1.2',
        ])->save();

        $this->actingAs($this->admin())
            ->get(route('admin.nodes.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('nodes.0.reality_dest_ok', false)
                ->where('nodes.0.reality_dest_detail', '目标只协商到 TLSv1.2')
                ->has('nodes.0.reality_checked_at')
                // 私钥永远不出现在 props 里。
                ->missing('nodes.0.reality_private_key'));
    }

    /* ------------------------------------------------------------------ */
    /* 探测的触发时机 */
    /* ------------------------------------------------------------------ */

    /**
     * 探测搭在节点心跳上，所以"多久探一次"这件事必须由面板自己控制——否则
     * 每个节点每分钟都会让面板去连一次目标站点。
     */
    public function test_a_fresh_result_is_not_probed_again(): void
    {
        $checker = app(RealityDestChecker::class);
        $node = $this->realityNode();

        $this->assertTrue($checker->isStale($node), '从没探测过的节点必须先探一次。');

        $node->forceFill(['reality_checked_at' => now()])->save();
        $this->assertFalse($checker->isStale($node->fresh()));

        $node->forceFill(['reality_checked_at' => now()->subHours(RealityDestChecker::STALE_AFTER_HOURS + 1)])->save();
        $this->assertTrue($checker->isStale($node->fresh()));
    }

    public function test_a_shadowsocks_node_is_never_probed(): void
    {
        $node = Node::create([
            'name' => 'SS 节点', 'group' => '默认', 'country_code' => 'JP',
            'host' => 'ss.example.com', 'port' => 8388, 'method' => 'aes-256-gcm',
            'protocol' => 'shadowsocks',
        ]);

        $checker = app(RealityDestChecker::class);

        $this->assertFalse($checker->isStale($node));
        $this->assertFalse($checker->check($node)['ok']);
        $this->assertNull($node->fresh()->reality_checked_at);
    }

    public function test_an_admin_can_probe_on_demand(): void
    {
        $node = $this->realityNode();
        $this->fakeProbe(['ok' => true, 'protocol' => 'TLSv1.3', 'error' => null]);

        $this->actingAs($this->admin())
            ->post(route('admin.nodes.reality.check', $node))
            ->assertRedirect()
            ->assertSessionHas('success');

        $fresh = $node->fresh();
        $this->assertTrue($fresh->reality_dest_ok);
        $this->assertNotNull($fresh->reality_checked_at);
    }

    public function test_a_broken_target_is_reported_back_to_the_admin(): void
    {
        $node = $this->realityNode();
        $this->fakeProbe(['ok' => false, 'protocol' => null, 'error' => '目标只协商到 TLSv1.2']);

        $this->actingAs($this->admin())
            ->post(route('admin.nodes.reality.check', $node))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertFalse($node->fresh()->reality_dest_ok);
    }

    /* ------------------------------------------------------------------ */
    /* 辅助 */
    /* ------------------------------------------------------------------ */

    private function realityNode(): Node
    {
        return Node::create([
            'name' => '香港 · 01', 'group' => '默认', 'country_code' => 'HK',
            'host' => 'hk.example.com', 'port' => 443, 'method' => 'aes-256-gcm',
            'protocol' => 'vless-reality',
            'reality_dest' => 'www.microsoft.com:443',
            'reality_server_names' => 'www.microsoft.com',
        ]);
    }

    /**
     * @param  array{ok:bool, protocol:?string, error:?string}  $answer
     */
    private function fakeProbe(array $answer): void
    {
        $this->app->instance(
            RealityProbe::class,
            new RealityProbe(1.0, static fn (): array => $answer),
        );
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true, 'is_active' => true]);
    }

    private function member(): User
    {
        return User::factory()->create(['is_admin' => false, 'is_active' => true]);
    }
}

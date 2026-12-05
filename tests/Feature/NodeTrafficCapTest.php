<?php

namespace Tests\Feature;

use App\Models\Node;
use App\Models\User;
use App\Services\NodeUserDirectory;
use App\Services\SubscriptionLinkBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * 节点流量上限。
 *
 * `traffic_cap_gb` 从第一版就在，但一直没人读——运营者以为设了上限就会停，
 * 实际照跑，月底账单照收。这里把它真正接上：超限的节点既不发订阅、也不下发账户。
 */
class NodeTrafficCapTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1024 ** 3;

    /* ------------------------------------------------------------------ */
    /* 计数器 */
    /* ------------------------------------------------------------------ */

    public function test_a_report_increments_the_node_counter(): void
    {
        $node = $this->node(['traffic_cap_gb' => 100]);
        $user = $this->member();

        $this->postJson(route('api.nodes.traffic', $node), [
            'users' => [['uuid' => $user->uuid, 'upload' => 1_000, 'download' => 2_000]],
        ], ['Authorization' => 'Bearer node-secret'])->assertOk();

        $this->assertSame(3_000, (int) $node->fresh()->traffic_used_bytes);
    }

    /** 重放不该把节点计数器也加上去，否则上限会被"重试"提前打满。 */
    public function test_a_duplicate_report_does_not_increment_the_counter(): void
    {
        $node = $this->node(['traffic_cap_gb' => 100]);
        $user = $this->member();

        $payload = [
            'report_id' => 'batch-1',
            'users' => [['uuid' => $user->uuid, 'upload' => 1_000, 'download' => 0]],
        ];

        $this->postJson(route('api.nodes.traffic', $node), $payload, ['Authorization' => 'Bearer node-secret'])->assertOk();
        $this->postJson(route('api.nodes.traffic', $node), $payload, ['Authorization' => 'Bearer node-secret'])
            ->assertOk()
            ->assertJsonPath('duplicate', true);

        $this->assertSame(1_000, (int) $node->fresh()->traffic_used_bytes);
    }

    /* ------------------------------------------------------------------ */
    /* 超限后的行为 */
    /* ------------------------------------------------------------------ */

    public function test_a_node_over_its_cap_is_not_offered_in_the_subscription(): void
    {
        $user = $this->member();

        $this->node(['name' => '正常节点', 'traffic_cap_gb' => 100, 'traffic_used_bytes' => 1 * self::GB]);
        $this->node(['name' => '超限节点', 'traffic_cap_gb' => 100, 'traffic_used_bytes' => 100 * self::GB]);

        $names = app(SubscriptionLinkBuilder::class)
            ->nodes($user)
            ->pluck('name')
            ->all();

        $this->assertContains('正常节点', $names);
        $this->assertNotContains('超限节点', $names);
    }

    /** 只从订阅里摘掉不够：已经连上的客户端不会自己断开，必须让节点拿到空账户表。 */
    public function test_a_node_over_its_cap_stops_receiving_accounts(): void
    {
        $user = $this->member();
        $node = $this->node(['traffic_cap_gb' => 10, 'traffic_used_bytes' => 11 * self::GB]);

        $payload = app(NodeUserDirectory::class)->payload($node);

        $this->assertSame(0, $payload['accounts']);
        $this->assertSame([], $payload['users']);
    }

    public function test_a_node_under_its_cap_still_receives_accounts(): void
    {
        $user = $this->member();
        $node = $this->node(['traffic_cap_gb' => 10, 'traffic_used_bytes' => 5 * self::GB]);

        $payload = app(NodeUserDirectory::class)->payload($node);

        $this->assertSame(1, $payload['accounts']);
        $this->assertSame($user->uuid, $payload['users'][0]['uuid']);
    }

    /** `traffic_cap_gb = 0` 是不限量，不能当成"已经超了"。 */
    public function test_a_node_without_a_cap_is_never_over(): void
    {
        $this->member();
        $node = $this->node(['traffic_cap_gb' => 0, 'traffic_used_bytes' => 999 * self::GB]);

        $this->assertFalse($node->isOverCap());
        $this->assertSame(0.0, $node->trafficCapPercent());
        $this->assertSame(1, app(NodeUserDirectory::class)->payload($node)['accounts']);
    }

    /* ------------------------------------------------------------------ */
    /* 后台可见 */
    /* ------------------------------------------------------------------ */

    public function test_the_admin_node_list_shows_usage_and_cap(): void
    {
        $this->node(['traffic_cap_gb' => 100, 'traffic_used_bytes' => 50 * self::GB]);

        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_active' => true]))
            ->get(route('admin.nodes.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('nodes.0.traffic_used_bytes', 50 * self::GB)
                ->where('nodes.0.traffic_cap_percent', 50)
                ->where('nodes.0.over_cap', false));
    }

    /* ------------------------------------------------------------------ */
    /* 辅助 */
    /* ------------------------------------------------------------------ */

    private function node(array $attributes = []): Node
    {
        return Node::create(array_merge([
            'name' => '东京 01',
            'group' => '默认',
            'country_code' => 'JP',
            'host' => 'jp.example.com',
            'port' => 8388,
            'method' => 'aes-256-gcm',
            'protocol' => 'shadowsocks',
            'password' => 'node-secret',
            'is_active' => true,
        ], $attributes));
    }

    private function member(): User
    {
        return User::factory()->create([
            'is_active' => true,
            'traffic_limit' => 100 * self::GB,
            'traffic_used' => 0,
            'expired_at' => now()->addDays(10),
        ]);
    }
}

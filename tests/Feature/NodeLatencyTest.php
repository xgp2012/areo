<?php

namespace Tests\Feature;

use App\Models\Node;
use App\Models\User;
use App\Services\NodeLatencyProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * 节点握手耗时（panel:check-latency）。
 *
 * 这里守的是"写库的语义"而不是网络：连不上时 `latency_ms` 是 null，但
 * `latency_checked_at` 必须照写——否则「测过但连不上」和「从没测过」在后台
 * 长得一模一样，运营者分不清是该去查机器还是该去点一下测速。
 */
class NodeLatencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_reachable_node_records_its_latency(): void
    {
        $node = $this->node();
        $this->fakeProbe(42);

        $this->artisan('panel:check-latency')->assertExitCode(0);

        $fresh = $node->fresh();
        $this->assertSame(42, $fresh->latency_ms);
        $this->assertNotNull($fresh->latency_checked_at);
    }

    public function test_an_unreachable_node_is_still_stamped_as_checked(): void
    {
        $node = $this->node();
        $this->fakeProbe(null);

        $this->artisan('panel:check-latency')->assertExitCode(0);

        $fresh = $node->fresh();
        $this->assertNull($fresh->latency_ms);
        $this->assertNotNull($fresh->latency_checked_at, '连不上也要落时间戳，才能和"从没测过"区分开。');
    }

    /** 停用的节点不占测速的额度：它本来就不该有客户在连。 */
    public function test_inactive_nodes_are_skipped(): void
    {
        $node = $this->node(['is_active' => false]);
        $this->fakeProbe(42);

        $this->artisan('panel:check-latency')->assertExitCode(0);

        $fresh = $node->fresh();
        $this->assertNull($fresh->latency_ms);
        $this->assertNull($fresh->latency_checked_at);
    }

    public function test_the_node_option_only_touches_that_node(): void
    {
        $target = $this->node(['name' => '香港 · 01']);
        $other = $this->node(['name' => '东京 · 01']);
        $this->fakeProbe(42);

        $this->artisan('panel:check-latency', ['--node' => $target->id])->assertExitCode(0);

        $this->assertSame(42, $target->fresh()->latency_ms);
        $this->assertNull($other->fresh()->latency_checked_at);
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $node = $this->node();
        $this->fakeProbe(42);

        $this->artisan('panel:check-latency', ['--dry-run' => true])->assertExitCode(0);

        $fresh = $node->fresh();
        $this->assertNull($fresh->latency_ms);
        $this->assertNull($fresh->latency_checked_at);
    }

    public function test_the_nodes_page_exposes_the_latency(): void
    {
        $node = $this->node();
        $node->forceFill([
            'latency_ms' => 42,
            'latency_checked_at' => now(),
        ])->save();

        $this->actingAs($this->admin())
            ->get(route('admin.nodes.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('nodes.0.latency_ms', 42)
                ->has('nodes.0.latency_checked_at'));
    }

    /* ------------------------------------------------------------------ */
    /* 辅助 */
    /* ------------------------------------------------------------------ */

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function node(array $attributes = []): Node
    {
        return Node::create(array_merge([
            'name' => '香港 · 01', 'group' => '默认', 'country_code' => 'HK',
            'host' => 'hk.example.com', 'port' => 443, 'method' => 'aes-256-gcm',
            'protocol' => 'shadowsocks',
        ], $attributes));
    }

    private function fakeProbe(?int $latency): void
    {
        $this->app->instance(
            NodeLatencyProbe::class,
            new NodeLatencyProbe(1.0, static fn (): ?int => $latency),
        );
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true, 'is_active' => true]);
    }
}

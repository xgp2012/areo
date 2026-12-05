<?php

namespace Tests\Feature;

use App\Models\Node;
use App\Models\TrafficLog;
use App\Models\TrafficReportReceipt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 上报幂等。
 *
 * 节点 agent 是「本地 spool + 失败重试」的：面板收下了这批数据但响应在路上
 * 丢了（超时、连接被重置），agent 会把同一批字节再发一次。没有幂等键，重试
 * 就是重复计费——用户白掉的流量，而且账面上看不出来。
 */
class TrafficIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    private function node(): Node
    {
        return Node::create([
            'name' => '东京 01', 'group' => '默认', 'country_code' => 'JP',
            'host' => 'jp.example.com', 'port' => 8388,
            'password' => 'node-secret', 'is_active' => true,
        ]);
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

    public function test_the_same_report_id_is_counted_only_once(): void
    {
        $node = $this->node();
        $user = $this->member();

        $payload = [
            'report_id' => 'batch-0001',
            'users' => [['uuid' => $user->uuid, 'upload' => 1_000, 'download' => 2_000]],
        ];

        $this->postJson(route('api.nodes.traffic', $node), $payload, ['Authorization' => 'Bearer node-secret'])
            ->assertOk()
            ->assertJsonPath('accepted', 1)
            ->assertJsonPath('bytes', 3_000);

        // 同一个 id 再来一次：agent 没收到第一次的响应，重试。
        $this->postJson(route('api.nodes.traffic', $node), $payload, ['Authorization' => 'Bearer node-secret'])
            ->assertOk()
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('accepted', 0)
            ->assertJsonPath('bytes', 0);

        $this->assertSame(3_000, (int) $user->fresh()->traffic_used);
        $this->assertSame(1, TrafficLog::query()->count());
    }

    public function test_different_report_ids_are_both_counted(): void
    {
        $node = $this->node();
        $user = $this->member();

        foreach (['batch-a', 'batch-b'] as $id) {
            $this->postJson(route('api.nodes.traffic', $node), [
                'report_id' => $id,
                'users' => [['uuid' => $user->uuid, 'upload' => 1_000, 'download' => 0]],
            ], ['Authorization' => 'Bearer node-secret'])->assertOk()->assertJsonPath('accepted', 1);
        }

        $this->assertSame(2_000, (int) $user->fresh()->traffic_used);
        $this->assertSame(2, TrafficLog::query()->count());
    }

    /** 老 agent 不带 report_id：仍然照常计量，只是没有重放保护。 */
    public function test_a_report_without_an_id_still_counts(): void
    {
        $node = $this->node();
        $user = $this->member();

        $this->postJson(route('api.nodes.traffic', $node), [
            'users' => [['uuid' => $user->uuid, 'upload' => 500, 'download' => 500]],
        ], ['Authorization' => 'Bearer node-secret'])
            ->assertOk()
            ->assertJsonPath('accepted', 1);

        $this->assertSame(1_000, (int) $user->fresh()->traffic_used);
        $this->assertSame(0, TrafficReportReceipt::query()->count());
    }

    /** 回执记下这批实际计了多少，排查"是重放还是新数据"时有用。 */
    public function test_the_receipt_records_what_was_counted(): void
    {
        $node = $this->node();
        $user = $this->member();

        $this->postJson(route('api.nodes.traffic', $node), [
            'report_id' => 'batch-meta',
            'users' => [['uuid' => $user->uuid, 'upload' => 400, 'download' => 600]],
        ], ['Authorization' => 'Bearer node-secret'])->assertOk();

        $receipt = TrafficReportReceipt::query()->firstOrFail();

        $this->assertSame('batch-meta', $receipt->report_id);
        $this->assertSame(1_000, $receipt->bytes);
        $this->assertSame(1, $receipt->accounts);
    }

    /**
     * 同一个 id 但内容不同：以第一次为准。agent 复用 id 说明它认为这是同一批，
     * 面板不该凭后来的内容改账。
     */
    public function test_a_replay_with_a_different_payload_is_ignored(): void
    {
        $node = $this->node();
        $user = $this->member();

        $this->postJson(route('api.nodes.traffic', $node), [
            'report_id' => 'batch-same',
            'users' => [['uuid' => $user->uuid, 'upload' => 1_000, 'download' => 0]],
        ], ['Authorization' => 'Bearer node-secret'])->assertOk();

        $this->postJson(route('api.nodes.traffic', $node), [
            'report_id' => 'batch-same',
            'users' => [['uuid' => $user->uuid, 'upload' => 9_999, 'download' => 9_999]],
        ], ['Authorization' => 'Bearer node-secret'])
            ->assertOk()
            ->assertJsonPath('duplicate', true);

        $this->assertSame(1_000, (int) $user->fresh()->traffic_used);
    }

    /** 两个节点各自用自己的 id 空间，互不影响。 */
    public function test_receipts_are_scoped_per_node(): void
    {
        $first = $this->node();
        $second = Node::create([
            'name' => '大阪 02', 'group' => '默认', 'country_code' => 'JP',
            'host' => 'os.example.com', 'port' => 8389,
            'password' => 'other-secret', 'is_active' => true,
        ]);
        $user = $this->member();

        $payload = [
            'report_id' => 'shared-id',
            'users' => [['uuid' => $user->uuid, 'upload' => 1_000, 'download' => 0]],
        ];

        $this->postJson(route('api.nodes.traffic', $first), $payload, ['Authorization' => 'Bearer node-secret'])
            ->assertOk()
            ->assertJsonPath('accepted', 1);

        $this->postJson(route('api.nodes.traffic', $second), $payload, ['Authorization' => 'Bearer other-secret'])
            ->assertOk()
            ->assertJsonPath('accepted', 1);

        $this->assertSame(2_000, (int) $user->fresh()->traffic_used);
    }
}

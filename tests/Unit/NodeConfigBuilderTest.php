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
}

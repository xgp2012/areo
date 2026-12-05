<?php

namespace Tests\Feature;

use App\Models\Node;
use App\Models\TrafficLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrafficReportTest extends TestCase
{
    use RefreshDatabase;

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

    private function member(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'is_active' => true,
            'traffic_limit' => 100 * 1024 ** 3,
            'traffic_used' => 0,
            'expired_at' => now()->addDays(10),
        ], $attributes));
    }

    public function test_node_can_report_traffic_and_totals_accumulate(): void
    {
        $node = $this->node();
        $user = $this->member();

        $this->postJson(route('api.nodes.traffic', $node), [
            'users' => [
                ['uuid' => $user->uuid, 'upload' => 1_000, 'download' => 9_000],
            ],
        ], ['Authorization' => 'Bearer node-secret'])
            ->assertOk()
            ->assertJson(['accepted' => 1, 'bytes' => 10_000, 'rejected' => 0]);

        $this->assertSame(10_000, $user->fresh()->traffic_used);
        $this->assertSame(1, TrafficLog::count());

        // A second report adds to the running total rather than replacing it.
        $this->postJson(route('api.nodes.traffic', $node), [
            'users' => [
                ['uuid' => $user->uuid, 'upload' => 500, 'download' => 500],
            ],
        ], ['Authorization' => 'Bearer node-secret'])->assertOk();

        $this->assertSame(11_000, $user->fresh()->traffic_used);
        $this->assertSame(2, TrafficLog::count());
    }

    public function test_report_rejects_a_bad_node_token(): void
    {
        $node = $this->node();
        $user = $this->member();

        $this->postJson(route('api.nodes.traffic', $node), [
            'users' => [['uuid' => $user->uuid, 'upload' => 1, 'download' => 1]],
        ], ['Authorization' => 'Bearer wrong'])->assertUnauthorized();

        $this->assertSame(0, $user->fresh()->traffic_used);
    }

    public function test_report_is_rejected_when_node_is_disabled(): void
    {
        $node = $this->node(['is_active' => false]);
        $user = $this->member();

        $this->postJson(route('api.nodes.traffic', $node), [
            'users' => [['uuid' => $user->uuid, 'upload' => 1, 'download' => 1]],
        ], ['Authorization' => 'Bearer node-secret'])->assertForbidden();

        $this->assertSame(0, $user->fresh()->traffic_used);
    }

    public function test_unknown_uuids_are_skipped_without_failing_the_batch(): void
    {
        $node = $this->node();
        $user = $this->member();

        $this->postJson(route('api.nodes.traffic', $node), [
            'users' => [
                ['uuid' => 'does-not-exist', 'upload' => 5, 'download' => 5],
                ['uuid' => $user->uuid, 'upload' => 100, 'download' => 100],
            ],
        ], ['Authorization' => 'Bearer node-secret'])
            ->assertOk()
            ->assertJson(['accepted' => 1, 'bytes' => 200, 'rejected' => 1]);

        $this->assertSame(200, $user->fresh()->traffic_used);
    }

    public function test_payload_is_validated(): void
    {
        $node = $this->node();

        $this->postJson(route('api.nodes.traffic', $node), ['users' => [['uuid' => 'x']]], [
            'Authorization' => 'Bearer node-secret',
        ])->assertUnprocessable()->assertJsonValidationErrors(['users.0.upload', 'users.0.download']);
    }

    /**
     * A node that repeats a uuid within one batch used to make `rejected`
     * negative, because `accepted` counted rows while the total counted
     * distinct uuids.
     */
    public function test_repeated_uuids_in_one_batch_do_not_make_rejected_negative(): void
    {
        $node = $this->node();
        $user = $this->member();

        $this->postJson(route('api.nodes.traffic', $node), [
            'users' => [
                ['uuid' => $user->uuid, 'upload' => 100, 'download' => 100],
                ['uuid' => $user->uuid, 'upload' => 100, 'download' => 100],
            ],
        ], ['Authorization' => 'Bearer node-secret'])
            ->assertOk()
            ->assertJson(['accepted' => 2, 'bytes' => 400, 'rejected' => 0]);

        $this->assertSame(400, $user->fresh()->traffic_used);
    }

    public function test_reported_traffic_shows_up_in_the_dashboard_series(): void
    {
        $node = $this->node();
        $user = $this->member();

        $this->postJson(route('api.nodes.traffic', $node), [
            'users' => [['uuid' => $user->uuid, 'upload' => 2_000, 'download' => 3_000]],
        ], ['Authorization' => 'Bearer node-secret'])->assertOk();

        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard')
                ->has('series', 30)
                ->where('series.29.total', 5_000));
    }

    /**
     * An unbounded batch bound one parameter per uuid: 20k of them took 33
     * seconds on a single-process server, and the route allows 120 per minute.
     */
    public function test_report_rejects_more_accounts_than_the_batch_limit(): void
    {
        $node = $this->node();

        $users = [];

        for ($i = 0; $i <= 1000; $i++) {
            $users[] = ['uuid' => 'unknown-'.$i, 'upload' => 1, 'download' => 1];
        }

        $this->postJson(route('api.nodes.traffic', $node), ['users' => $users], [
            'Authorization' => 'Bearer node-secret',
        ])->assertUnprocessable()->assertJsonValidationErrors(['users']);
    }

    /**
     * `upload + download` overflowed into a float and MySQL rejected the
     * increment, rolling back the whole batch — every other account in the same
     * report lost its usage too.
     */
    public function test_report_rejects_an_implausible_delta(): void
    {
        $node = $this->node();
        $user = $this->member();

        $this->postJson(route('api.nodes.traffic', $node), [
            'users' => [['uuid' => $user->uuid, 'upload' => 1024 ** 5, 'download' => 0]],
        ], ['Authorization' => 'Bearer node-secret'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['users.0.upload']);

        $this->assertSame(0, $user->fresh()->traffic_used);
        $this->assertSame(0, TrafficLog::count());
    }

    /** A one-terabyte delta is still accepted — the cap must not reject real traffic. */
    public function test_report_accepts_a_delta_at_the_cap(): void
    {
        $node = $this->node();
        $user = $this->member();

        $this->postJson(route('api.nodes.traffic', $node), [
            'users' => [['uuid' => $user->uuid, 'upload' => 1024 ** 4, 'download' => 0]],
        ], ['Authorization' => 'Bearer node-secret'])->assertOk();

        $this->assertSame(1024 ** 4, $user->fresh()->traffic_used);
    }
}

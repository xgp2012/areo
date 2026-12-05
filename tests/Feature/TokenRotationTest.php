<?php

namespace Tests\Feature;

use App\Models\Node;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Both of these values are bearer secrets: whoever holds them gets the node list
 * or can report traffic. Neither could be revoked before, so a leak was
 * permanent for the life of the account or node.
 */
class TokenRotationTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true, 'is_active' => true]);
    }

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

    private function node(): Node
    {
        return Node::create([
            'name' => 'Tokyo', 'group' => '亚太', 'country_code' => 'JP',
            'host' => 'jp.example.com', 'port' => 8388, 'password' => 'old-report-key',
            'is_active' => true,
        ]);
    }

    public function test_rotating_a_node_key_retires_the_old_one(): void
    {
        $node = $this->node();
        $payload = ['users' => [['uuid' => 'unknown', 'upload' => 1, 'download' => 1]]];

        $this->postJson(route('api.nodes.traffic', $node), $payload, [
            'Authorization' => 'Bearer old-report-key',
        ])->assertOk();

        $this->actingAs($this->admin())
            ->post(route('admin.nodes.rotate', $node))
            ->assertRedirect();

        $newKey = (string) $node->fresh()->password;

        $this->assertNotSame('old-report-key', $newKey);
        $this->assertSame(40, strlen($newKey));

        $this->postJson(route('api.nodes.traffic', $node), $payload, [
            'Authorization' => 'Bearer old-report-key',
        ])->assertUnauthorized();

        $this->postJson(route('api.nodes.traffic', $node), $payload, [
            'Authorization' => 'Bearer '.$newKey,
        ])->assertOk();
    }

    public function test_rotating_the_subscription_token_retires_the_old_url(): void
    {
        $user = $this->member();
        $old = (string) $user->sub_token;

        $this->get(route('subscription.show', $old))->assertOk();

        $this->actingAs($user)
            ->post(route('subscription.rotate'))
            ->assertRedirect(route('dashboard'));

        $new = (string) $user->fresh()->sub_token;

        $this->assertNotSame($old, $new);
        $this->assertSame(32, strlen($new));

        $this->get(route('subscription.show', $old))->assertNotFound();
        $this->get(route('subscription.show', $new))->assertOk();
    }

    public function test_a_member_cannot_rotate_somebody_elses_subscription_token(): void
    {
        $owner = $this->member();
        $other = $this->member();
        $before = (string) $owner->sub_token;

        // The route acts on the authenticated account only; there is no id in it.
        $this->actingAs($other)->post(route('subscription.rotate'))->assertRedirect();

        $this->assertSame($before, (string) $owner->fresh()->sub_token);
        $this->assertNotSame($before, (string) $other->fresh()->sub_token);
    }
}

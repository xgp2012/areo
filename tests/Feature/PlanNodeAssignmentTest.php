<?php

namespace Tests\Feature;

use App\Models\Node;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Which lines a customer actually receives: the plan decides, and an unscoped
 * plan falls back to every active node so upgrading never empties a
 * subscription.
 */
class PlanNodeAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private function member(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'is_active' => true,
            'traffic_limit' => 100 * 1024 ** 3,
            'traffic_used' => 0,
            'expired_at' => now()->addDays(10),
        ], $attributes));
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

    private function plan(string $slug): Plan
    {
        return Plan::create([
            'name' => Str::headline($slug),
            'slug' => $slug,
            'price' => 10,
            'traffic_gb' => 100,
            'duration_days' => 30,
        ]);
    }

    private function node(string $name, string $host, bool $active = true): Node
    {
        return Node::create([
            'name' => $name,
            'group' => '亚太',
            'country_code' => 'JP',
            'host' => $host,
            'port' => 8388,
            'is_active' => $active,
        ]);
    }

    private function payload(User $user): string
    {
        $response = $this->get(route('subscription.show', $user->sub_token));
        $response->assertOk();

        return base64_decode($response->getContent());
    }

    public function test_subscription_lists_only_the_nodes_its_plan_owns(): void
    {
        $plan = $this->plan('standard');
        $premium = $this->plan('premium');

        $shared = $this->node('Shared', 'shared.example.com');
        $premiumOnly = $this->node('Premium', 'premium.example.com');

        $plan->nodes()->sync([$shared->id]);
        $premium->nodes()->sync([$shared->id, $premiumOnly->id]);

        $standard = $this->memberOnPlan($plan);
        $vip = $this->memberOnPlan($premium);

        $standardPayload = $this->payload($standard);
        $this->assertStringContainsString('shared.example.com', $standardPayload);
        $this->assertStringNotContainsString('premium.example.com', $standardPayload);

        $premiumPayload = $this->payload($vip);
        $this->assertStringContainsString('shared.example.com', $premiumPayload);
        $this->assertStringContainsString('premium.example.com', $premiumPayload);
    }

    public function test_a_plan_with_no_nodes_falls_back_to_every_active_node(): void
    {
        $plan = $this->plan('legacy');

        $this->node('Tokyo', 'jp.example.com');
        $this->node('Frankfurt', 'de.example.com');
        $this->node('Retired', 'old.example.com', active: false);

        $payload = $this->payload($this->memberOnPlan($plan));

        $this->assertStringContainsString('jp.example.com', $payload);
        $this->assertStringContainsString('de.example.com', $payload);
        $this->assertStringNotContainsString('old.example.com', $payload);
    }

    public function test_an_account_without_a_plan_still_gets_every_active_node(): void
    {
        $this->node('Tokyo', 'jp.example.com');
        $this->node('Retired', 'old.example.com', active: false);

        $payload = $this->payload($this->member());

        $this->assertStringContainsString('jp.example.com', $payload);
        $this->assertStringNotContainsString('old.example.com', $payload);
    }

    public function test_a_plan_scoped_to_a_disabled_node_lists_nothing(): void
    {
        $plan = $this->plan('standard');
        $disabled = $this->node('Retired', 'old.example.com', active: false);

        $plan->nodes()->sync([$disabled->id]);

        $this->assertSame('', $this->payload($this->memberOnPlan($plan)));
    }

    public function test_admin_can_assign_and_clear_the_lines_of_a_plan(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $plan = $this->plan('standard');
        $one = $this->node('One', 'one.example.com');
        $two = $this->node('Two', 'two.example.com');

        $payload = [
            'name' => $plan->name,
            'slug' => $plan->slug,
            'price' => 10,
            'traffic_gb' => 100,
            'duration_days' => 30,
            'is_active' => true,
            'is_featured' => false,
            'node_ids' => [$one->id, $two->id],
        ];

        $this->actingAs($admin)->put(route('admin.plans.update', $plan), $payload)->assertRedirect();

        $this->assertEqualsCanonicalizing([$one->id, $two->id], $plan->nodes()->pluck('nodes.id')->all());

        // Clearing the selection restores the "everything active" behaviour.
        $payload['node_ids'] = [];

        $this->actingAs($admin)->put(route('admin.plans.update', $plan), $payload)->assertRedirect();

        $this->assertSame([], $plan->nodes()->pluck('nodes.id')->all());
    }

    public function test_admin_cannot_assign_a_node_that_does_not_exist(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $plan = $this->plan('standard');

        $this->actingAs($admin)->put(route('admin.plans.update', $plan), [
            'name' => $plan->name,
            'slug' => $plan->slug,
            'price' => 10,
            'traffic_gb' => 100,
            'duration_days' => 30,
            'is_active' => true,
            'is_featured' => false,
            'node_ids' => [9999],
        ])->assertSessionHasErrors('node_ids.0');
    }

    public function test_the_plans_screen_offers_the_nodes_to_pick_from(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $node = $this->node('Tokyo', 'jp.example.com');
        $plan = $this->plan('standard');
        $plan->nodes()->sync([$node->id]);

        $this->actingAs($admin)->get(route('admin.plans.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Plans/Index')
                ->where('plans.0.node_ids', [$node->id])
                ->where('nodes.0.name', 'Tokyo'));
    }
}

<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regressions for the admin user/plan forms.
 *
 * The console omits the fields the operator did not touch, so an update that
 * only disables an account must not rewrite the quota, the expiry or the
 * balance it was never sent.
 */
class AdminFormsTest extends TestCase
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
            'traffic_used' => 10 * 1024 ** 3,
            'expired_at' => now()->addDays(10),
        ], $attributes));
    }

    /* --------------------------------------------------------------------- */
    /* Partial updates */
    /* --------------------------------------------------------------------- */

    public function test_disabling_a_user_keeps_the_quota_and_expiry_it_was_not_sent(): void
    {
        // Arrange
        $admin = $this->admin();
        $member = $this->member(['balance' => 25.5]);
        $expiry = $member->expired_at->timestamp;

        // Act
        $this->actingAs($admin)->put(route('admin.users.update', $member), [
            'is_active' => false,
            'is_admin' => false,
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Assert
        $member->refresh();
        $this->assertFalse($member->is_active);
        $this->assertSame(100 * 1024 ** 3, $member->traffic_limit);
        $this->assertSame($expiry, $member->expired_at->timestamp);
        $this->assertSame('25.50', (string) $member->balance);
    }

    public function test_renaming_a_user_keeps_the_quota_and_expiry_it_was_not_sent(): void
    {
        // Arrange
        $admin = $this->admin();
        $member = $this->member();
        $expiry = $member->expired_at->timestamp;

        // Act
        $this->actingAs($admin)->put(route('admin.users.update', $member), [
            'nickname' => 'Captain',
            'is_active' => true,
            'is_admin' => false,
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Assert
        $member->refresh();
        $this->assertSame('Captain', $member->nickname);
        $this->assertSame(100 * 1024 ** 3, $member->traffic_limit);
        $this->assertSame($expiry, $member->expired_at->timestamp);
    }

    public function test_sending_the_quota_and_expiry_fields_still_updates_them(): void
    {
        // Arrange
        $admin = $this->admin();
        $member = $this->member(['balance' => 1]);
        $expiry = now()->addDays(30)->startOfSecond();

        // Act
        $this->actingAs($admin)->put(route('admin.users.update', $member), [
            'nickname' => 'Captain',
            'is_active' => true,
            'is_admin' => false,
            'traffic_limit_gb' => 50,
            'expired_at' => $expiry->format('Y-m-d H:i:s'),
            'balance' => 12.5,
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Assert
        $member->refresh();
        $this->assertSame(50 * 1024 ** 3, $member->traffic_limit);
        $this->assertSame($expiry->timestamp, $member->expired_at->timestamp);
        $this->assertSame('Captain', $member->nickname);
        $this->assertSame('12.50', (string) $member->balance);
    }

    public function test_an_explicitly_cleared_quota_is_written_as_zero(): void
    {
        // Arrange
        $admin = $this->admin();
        $member = $this->member();

        // Act
        $this->actingAs($admin)->put(route('admin.users.update', $member), [
            'is_active' => true,
            'is_admin' => false,
            'traffic_limit_gb' => 0,
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Assert
        $this->assertSame(0, $member->fresh()->traffic_limit);
    }

    /* --------------------------------------------------------------------- */
    /* Search */
    /* --------------------------------------------------------------------- */

    public function test_a_wildcard_search_does_not_match_every_user(): void
    {
        // Arrange
        $admin = $this->admin();
        $this->member(['name' => 'Alice', 'email' => 'alice@example.com']);
        $this->member(['name' => 'Bob', 'email' => 'bob@example.com']);

        // Act
        $response = $this->actingAs($admin)->get(route('admin.users.index', ['q' => '%']));

        // Assert
        $response->assertOk()
            ->assertInertia(fn ($page) => $page->has('users.data', 0));
    }

    public function test_a_wildcard_search_still_matches_a_literal_username(): void
    {
        // Arrange
        $admin = $this->admin();
        $this->member(['name' => 'Alice', 'email' => 'alice@example.com']);
        $this->member(['name' => 'Bob', 'email' => 'bob@example.com']);

        // Act
        $response = $this->actingAs($admin)->get(route('admin.users.index', ['q' => 'Alice']));

        // Assert
        $response->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('users.data', 1)
                ->where('users.data.0.email', 'alice@example.com'));
    }

    public function test_an_over_long_search_term_is_truncated(): void
    {
        // Arrange
        $admin = $this->admin();
        $this->member();

        // Act
        $response = $this->actingAs($admin)->get(route('admin.users.index', ['q' => str_repeat('a', 100)]));

        // Assert
        $response->assertOk()
            ->assertInertia(fn ($page) => $page->where('filters.q', str_repeat('a', 64)));
    }

    /** `?q[]=x` used to reach a string cast and turn the whole screen into a 500. */
    public function test_an_array_search_term_is_ignored_instead_of_crashing(): void
    {
        // Arrange
        $admin = $this->admin();
        $this->member();

        // Act
        $response = $this->actingAs($admin)->get('/admin/users?q[]=a');

        // Assert
        $response->assertOk()
            ->assertInertia(fn ($page) => $page->where('filters.q', ''));
    }

    /* --------------------------------------------------------------------- */
    /* Money ceilings */
    /* --------------------------------------------------------------------- */

    public function test_a_balance_above_the_column_limit_is_a_validation_error(): void
    {
        // Arrange
        $admin = $this->admin();
        $member = $this->member(['balance' => 5]);

        // Act
        $response = $this->actingAs($admin)->put(route('admin.users.update', $member), [
            'is_active' => true,
            'is_admin' => false,
            'balance' => 10000000000,
        ]);

        // Assert
        $response->assertSessionHasErrors('balance');
        $this->assertSame('5.00', (string) $member->fresh()->balance);
    }

    public function test_a_plan_price_above_the_column_limit_is_a_validation_error(): void
    {
        // Arrange
        $admin = $this->admin();

        // Act
        $response = $this->actingAs($admin)->post(route('admin.plans.store'), [
            'name' => 'Too Expensive',
            'slug' => 'too-expensive',
            'price' => 10000000000,
            'traffic_gb' => 10,
            'duration_days' => 30,
            'is_active' => true,
            'is_featured' => false,
        ]);

        // Assert
        $response->assertSessionHasErrors('price');
        $this->assertSame(0, Plan::count());
    }

    /* --------------------------------------------------------------------- */
    /* Active plan name */
    /* --------------------------------------------------------------------- */

    public function test_active_plan_name_is_null_once_the_only_paid_order_has_expired(): void
    {
        // Arrange
        $user = $this->member(['expired_at' => now()->subDay()]);
        $this->paidOrder($user, 'Cruise', now()->subDay());

        // Act
        $name = $user->activePlanName();

        // Assert
        $this->assertNull($name);
    }

    public function test_active_plan_name_returns_the_name_while_the_order_is_valid(): void
    {
        // Arrange
        $user = $this->member();
        $this->paidOrder($user, 'Cruise', now()->addDays(20));

        // Act
        $name = $user->activePlanName();

        // Assert
        $this->assertSame('Cruise', $name);
    }

    public function test_active_plan_name_skips_an_expired_newer_order(): void
    {
        // Arrange
        $user = $this->member();
        $this->paidOrder($user, 'Feather', now()->addDays(5));
        $this->paidOrder($user, 'Cruise', now()->subDay());

        // Act
        $name = $user->activePlanName();

        // Assert
        $this->assertSame('Feather', $name);
    }

    public function test_active_plan_name_keeps_a_historical_order_without_an_expiry(): void
    {
        // Arrange
        $user = $this->member();
        $this->paidOrder($user, 'Cruise', null);

        // Act
        $name = $user->activePlanName();

        // Assert
        $this->assertSame('Cruise', $name);
    }

    private function paidOrder(User $user, string $planName, ?\DateTimeInterface $expiresAt): Subscription
    {
        return Subscription::create([
            'order_no' => 'AP'.strtoupper($planName).random_int(1000, 9999),
            'user_id' => $user->id,
            'plan_name' => $planName,
            'amount' => 38,
            'traffic_gb' => 100,
            'duration_days' => 30,
            'status' => 'paid',
            'expires_at' => $expiresAt,
        ]);
    }
}

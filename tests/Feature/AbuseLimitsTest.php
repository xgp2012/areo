<?php

namespace Tests\Feature;

use App\Http\Controllers\PlanController;
use App\Models\Node;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\PlanActivation;
use App\Support\Format;
use App\Support\Installer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Abuse paths that were open: registration and order creation were unlimited,
 * the subscription feed was polled without a limit, the node API was redirected
 * to the installer, and two small latent failures in `Format` and `store()`.
 */
class AbuseLimitsTest extends TestCase
{
    use RefreshDatabase;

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

    private function paidPlan(): Plan
    {
        return Plan::create([
            'name' => 'Cruise', 'slug' => 'cruise', 'price' => 38,
            'traffic_gb' => 400, 'duration_days' => 30,
        ]);
    }

    /**
     * Registration was unthrottled: one script could create accounts as fast as
     * it could post the form.
     */
    public function test_registration_is_rate_limited(): void
    {
        // Arrange: three attempts from one address are allowed, the fourth is not.
        $payload = static fn (int $i): array => [
            'name' => "Tester {$i}",
            'email' => "tester{$i}@example.com",
            'password' => 'secret-password',
            'password_confirmation' => 'secret-password',
        ];

        // Act: register three accounts. Signing out in between keeps the `guest`
        // guard from answering the next attempt with a redirect of its own.
        foreach (range(1, 3) as $i) {
            $this->post('/register', $payload($i))->assertRedirect(route('dashboard'));
            $this->post('/logout');
        }

        // Assert: the first three were created.
        $this->assertSame(3, User::count());

        // Act: the fourth registration within the same minute.
        $response = $this->post('/register', $payload(4));

        // Assert: throttled before the account is created.
        $this->assertSame(429, $response->status());
        $this->assertSame(3, User::count());
    }

    /** Unlimited calls to the checkout endpoint stacked unlimited pending orders. */
    public function test_order_creation_is_rate_limited(): void
    {
        // Arrange
        $user = $this->member();
        $plan = $this->paidPlan();

        // Act: 20 orders are allowed within a minute.
        for ($attempt = 1; $attempt <= 20; $attempt++) {
            $this->actingAs($user)->post(route('plans.subscribe', $plan))->assertRedirect();
        }

        // Assert
        $this->assertSame(20, Subscription::count());

        // Act: the 21st attempt.
        $response = $this->actingAs($user)->post(route('plans.subscribe', $plan));

        // Assert: refused, and no order was created for it.
        $this->assertSame(429, $response->status());
        $this->assertSame(20, Subscription::count());
    }

    /** Every client polls the subscription feed, so it needs a limit of its own. */
    public function test_subscription_feed_is_rate_limited(): void
    {
        // Arrange
        $user = $this->member();
        Node::create(['name' => 'N', 'group' => 'G', 'country_code' => 'JP', 'host' => 'h', 'port' => 1]);
        $url = route('subscription.show', $user->sub_token);

        // Act: 60 polls within a minute are served.
        for ($poll = 1; $poll <= 60; $poll++) {
            $this->get($url)->assertOk();
        }

        // Act: the 61st.
        $response = $this->get($url);

        // Assert
        $this->assertSame(429, $response->status());
    }

    /**
     * Before installation the middleware redirected everything to /install. A
     * node agent followed that 302 silently and its traffic report was lost.
     */
    public function test_api_requests_before_installation_get_a_json_503(): void
    {
        // Arrange: a lock path that does not exist, i.e. "not installed yet".
        // TestCase::setUp() writes the real lock, so it has to be put back.
        $installedLock = config('panel.install_lock');
        $missingLock = storage_path('framework/testing/absent-'.Str::random(8).'.lock');

        config(['panel.install_lock' => $missingLock]);

        try {
            // Act: the agent posts without asking for JSON.
            $response = $this->post('/api/nodes/1/traffic', ['upload' => 1024, 'download' => 2048]);
        } finally {
            config(['panel.install_lock' => $installedLock]);
        }

        // Assert: 503 in the agent's own language, never a 302 to /install.
        $this->assertSame(503, $response->status());
        $this->assertFalse($response->isRedirect());
        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $response->assertJson(['message' => '面板尚未安装完成']);

        // The real lock is back in force.
        $this->assertTrue(app(Installer::class)->isInstalled());
    }

    /**
     * A value below one byte made `log($bytes, 1024)` negative, so the power was
     * -1 and `self::UNITS[-1]` raised "Undefined array key -1".
     */
    public function test_a_fraction_of_a_byte_is_rendered_without_an_error(): void
    {
        // Assert: clamped to the byte unit instead of throwing.
        $this->assertSame('0.5 B', Format::bytes(0.5));

        // Whole bytes are unchanged.
        $this->assertSame('512 B', Format::bytes(512));
    }

    /**
     * `order_no` is unique and built from a second-resolution timestamp plus six
     * random characters. A collision used to bubble out of the transaction as a
     * 500, and the customer lost the order.
     */
    public function test_a_colliding_order_number_is_regenerated(): void
    {
        // Arrange: the number the controller will draw first is already taken.
        $user = $this->member();
        $plan = $this->paidPlan();

        Subscription::create([
            'order_no' => 'APFORCEDCOLLISION', 'user_id' => $user->id, 'plan_id' => $plan->id,
            'plan_name' => $plan->name, 'amount' => 38, 'traffic_gb' => 400, 'duration_days' => 30,
            'status' => 'pending',
        ]);

        // A stand-in controller whose first draw is the taken number.
        $controller = new class(new PlanActivation) extends PlanController
        {
            public int $draws = 0;

            protected function newOrderNo(): string
            {
                return $this->draws++ === 0
                    ? 'APFORCEDCOLLISION'
                    : 'AP'.strtoupper(Str::random(12));
            }
        };

        $this->app->bind(PlanController::class, fn (): PlanController => $controller);

        // Act: the first insert collides, the retry uses a fresh number.
        $this->actingAs($user)->post(route('plans.subscribe', $plan))->assertRedirect();

        // Assert: the controller drew twice, i.e. the retry really ran.
        $this->assertSame(2, $controller->draws);
        $this->assertSame(2, Subscription::count());

        $order = Subscription::query()->where('order_no', '!=', 'APFORCEDCOLLISION')->firstOrFail();
        $this->assertSame($user->id, $order->user_id);
        $this->assertSame('pending', $order->status);
        $this->assertSame($plan->id, $order->plan_id);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\Node;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\TrafficLog;
use App\Models\User;
use App\Services\PlanActivation;
use App\Support\SiteStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PanelFlowTest extends TestCase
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

    public function test_login_page_shows_live_site_stats(): void
    {
        Node::create(['name' => 'N1', 'group' => '亚太', 'country_code' => 'JP', 'host' => 'h', 'port' => 1]);
        Node::create(['name' => 'N2', 'group' => '欧洲', 'country_code' => 'DE', 'host' => 'h2', 'port' => 2]);
        $this->member();

        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Auth/Login')
                ->where('stats.nodes_total', 2)
                ->where('stats.countries_total', 2)
                ->where('stats.total_users', 1));
    }

    public function test_home_page_renders_with_plans_and_nodes(): void
    {
        Plan::create(['name' => 'A', 'slug' => 'a', 'price' => 10, 'traffic_gb' => 10, 'duration_days' => 30]);
        Node::create(['name' => 'N1', 'group' => '亚太', 'country_code' => 'JP', 'host' => 'h', 'port' => 1]);

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Home')
                ->has('plans', 1)
                ->has('nodes', 1));
    }

    public function test_home_stats_reflect_the_database_not_hardcoded_values(): void
    {
        Node::create(['name' => 'N1', 'group' => '亚太', 'country_code' => 'JP', 'host' => 'h', 'port' => 1]);
        Node::create(['name' => 'N2', 'group' => '欧洲', 'country_code' => 'DE', 'host' => 'h2', 'port' => 2]);
        Node::create(['name' => 'N3 (off)', 'group' => '欧洲', 'country_code' => 'DE', 'host' => 'h3', 'port' => 3, 'is_active' => false]);

        $this->member();                       // active, entitled
        $this->member(['is_active' => false]); // disabled
        $this->member(['expired_at' => now()->subDay()]); // expired

        TrafficLog::create([
            'user_id' => User::query()->value('id'), 'upload' => 1_000, 'download' => 3_000,
            'recorded_on' => now()->toDateString(),
        ]);

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('stats.total_users', 3)
                ->where('stats.active_users', 2)
                ->where('stats.active_subscribers', 1)
                ->where('stats.nodes_total', 2)
                ->where('stats.countries_total', 2)
                ->where('stats.groups_total', 2)
                ->where('stats.traffic_total_raw', 4_000));
    }

    public function test_home_plan_card_shows_real_subscriber_count(): void
    {
        $plan = Plan::create(['name' => 'Cruise', 'slug' => 'cruise', 'price' => 38, 'traffic_gb' => 400, 'duration_days' => 30]);
        $other = Plan::create(['name' => 'Feather', 'slug' => 'feather', 'price' => 15, 'traffic_gb' => 100, 'duration_days' => 30]);
        $user = $this->member();

        foreach ([1, 2] as $i) {
            Subscription::create([
                'order_no' => "APPAID{$i}", 'user_id' => $user->id, 'plan_id' => $plan->id,
                'plan_name' => $plan->name, 'amount' => 38, 'traffic_gb' => 400,
                'duration_days' => 30, 'status' => 'paid',
            ]);
        }

        // A pending order must not count towards the shown figure.
        Subscription::create([
            'order_no' => 'APPEND', 'user_id' => $user->id, 'plan_id' => $plan->id,
            'plan_name' => $plan->name, 'amount' => 38, 'traffic_gb' => 400,
            'duration_days' => 30, 'status' => 'pending',
        ]);

        $this->get('/')->assertOk()->assertInertia(fn ($page) => $page
            ->where('plans.0.subscribers', 0)   // feather has none
            ->where('plans.1.subscribers', 2)); // cruise has two paid orders
    }

    public function test_user_can_register_and_is_redirected_to_dashboard(): void
    {
        $this->post('/register', [
            'name' => 'Tester',
            'email' => 'tester@example.com',
            'password' => 'secret-password',
            'password_confirmation' => 'secret-password',
        ])->assertRedirect(route('dashboard'));

        $user = User::whereEmail('tester@example.com')->first();

        $this->assertNotNull($user);
        $this->assertNotEmpty($user->uuid);
        $this->assertNotEmpty($user->sub_token);
        $this->assertAuthenticatedAs($user);
    }

    public function test_guest_cannot_reach_dashboard(): void
    {
        $this->get('/dashboard')->assertRedirect(route('login'));
    }

    public function test_disabled_account_cannot_log_in(): void
    {
        $user = $this->member(['is_active' => false, 'password' => 'secret-password']);

        $this->post('/login', ['email' => $user->email, 'password' => 'secret-password'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_member_can_purchase_a_plan_and_receive_traffic(): void
    {
        $user = $this->member(['traffic_limit' => 0, 'expired_at' => null]);
        $plan = Plan::create([
            'name' => 'Cruise', 'slug' => 'cruise', 'price' => 38,
            'traffic_gb' => 400, 'duration_days' => 30,
        ]);

        $this->actingAs($user)
            ->post(route('plans.subscribe', $plan))
            ->assertRedirect();

        $order = Subscription::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('pending', $order->status);

        $this->actingAs($user)
            ->post(route('plans.pay', $order), ['payment_method' => 'alipay'])
            ->assertRedirect(route('dashboard'));

        $user->refresh();
        $this->assertSame(400 * 1024 ** 3, $user->traffic_limit);
        $this->assertTrue($user->expired_at->isFuture());
        $this->assertSame('paid', $order->fresh()->status);
    }

    public function test_balance_payment_rejects_insufficient_funds(): void
    {
        $user = $this->member(['balance' => 1, 'traffic_limit' => 0, 'expired_at' => null]);
        $plan = Plan::create([
            'name' => 'Jet', 'slug' => 'jet', 'price' => 88,
            'traffic_gb' => 100, 'duration_days' => 30,
        ]);

        $this->actingAs($user)->post(route('plans.subscribe', $plan));

        $order = Subscription::where('user_id', $user->id)->firstOrFail();

        $this->actingAs($user)
            ->post(route('plans.pay', $order), ['payment_method' => 'balance'])
            ->assertStatus(422);
    }

    public function test_member_cannot_pay_someone_elses_order(): void
    {
        $owner = $this->member();
        $other = $this->member();
        $plan = Plan::create(['name' => 'P', 'slug' => 'p', 'price' => 5, 'traffic_gb' => 1, 'duration_days' => 1]);

        $order = Subscription::create([
            'order_no' => 'AP123', 'user_id' => $owner->id, 'plan_id' => $plan->id,
            'plan_name' => $plan->name, 'amount' => 5, 'traffic_gb' => 1, 'duration_days' => 1,
            'status' => 'pending',
        ]);

        $this->actingAs($other)->post(route('plans.pay', $order), ['payment_method' => 'alipay'])
            ->assertNotFound();
    }

    public function test_subscription_endpoint_returns_base64_node_list(): void
    {
        $user = $this->member();
        Node::create([
            'name' => 'Tokyo', 'group' => '亚太', 'country_code' => 'JP',
            'host' => 'jp.example.com', 'port' => 8388,
        ]);

        $response = $this->get(route('subscription.show', $user->sub_token));

        $response->assertOk();
        $this->assertStringContainsString('text/plain', $response->headers->get('Content-Type'));
        $this->assertNotNull($response->headers->get('Subscription-Userinfo'));

        $decoded = base64_decode($response->getContent());
        $this->assertStringContainsString('ss://', $decoded);
        $this->assertStringContainsString('jp.example.com:8388', $decoded);
    }

    public function test_expired_subscription_returns_empty_payload(): void
    {
        $user = $this->member(['expired_at' => now()->subDay()]);
        Node::create(['name' => 'N', 'group' => 'G', 'country_code' => 'JP', 'host' => 'h', 'port' => 1]);

        $response = $this->get(route('subscription.show', $user->sub_token));
        $this->assertSame('', base64_decode($response->getContent()));
    }

    public function test_subscription_endpoint_404s_for_unknown_token(): void
    {
        $this->get(route('subscription.show', 'nope'))->assertNotFound();
    }

    public function test_non_admin_cannot_reach_admin_area(): void
    {
        $this->actingAs($this->member())->get('/admin')->assertForbidden();
    }

    public function test_admin_can_view_and_update_a_user(): void
    {
        $admin = $this->admin();
        $member = $this->member();

        $this->actingAs($admin)->get('/admin/users')->assertOk();
        $this->actingAs($admin)->get(route('admin.users.show', $member))->assertOk();

        $this->actingAs($admin)->put(route('admin.users.update', $member), [
            'nickname' => 'Captain',
            'is_active' => false,
            'is_admin' => false,
            'traffic_limit_gb' => 50,
            'expired_at' => now()->addDays(5)->format('Y-m-d H:i:s'),
            'balance' => 12.5,
        ])->assertRedirect();

        $member->refresh();
        $this->assertSame('Captain', $member->nickname);
        $this->assertFalse($member->is_active);
        $this->assertSame(50 * 1024 ** 3, $member->traffic_limit);
    }

    public function test_admin_cannot_remove_own_admin_flag(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->put(route('admin.users.update', $admin), [
            'is_active' => true,
            'is_admin' => false,
        ])->assertSessionHasErrors('is_admin');

        $this->assertTrue($admin->fresh()->is_admin);
    }

    public function test_admin_can_crud_nodes(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.nodes.store'), [
            'name' => 'Osaka', 'group' => '亚太', 'country_code' => 'JP',
            'host' => 'osaka.test', 'port' => 443, 'method' => 'aes-256-gcm',
            'rate' => 100, 'load' => 20, 'traffic_cap_gb' => 0,
            'is_active' => true, 'sort' => 1,
        ])->assertRedirect();

        $node = Node::firstOrFail();
        $this->assertSame('Osaka', $node->name);

        $this->actingAs($admin)->put(route('admin.nodes.update', $node), [
            'name' => 'Osaka 2', 'group' => '亚太', 'country_code' => 'JP',
            'host' => 'osaka.test', 'port' => 8443, 'method' => 'aes-256-gcm',
            'rate' => 120, 'load' => 30, 'traffic_cap_gb' => 0,
            'is_active' => false, 'sort' => 2,
        ])->assertRedirect();

        $this->assertSame('Osaka 2', $node->fresh()->name);

        $this->actingAs($admin)->delete(route('admin.nodes.destroy', $node))->assertRedirect();
        $this->assertNull(Node::find($node->id));
    }

    public function test_admin_can_manage_announcements(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.announcements.store'), [
            'title' => 'Maintenance',
            'body' => 'Tonight 02:00.',
            'level' => 'warning',
            'is_pinned' => true,
            'is_published' => true,
        ])->assertRedirect();

        $this->assertSame(1, Announcement::count());

        $announcement = Announcement::firstOrFail();
        $this->assertNotNull($announcement->published_at);
    }

    public function test_admin_can_mark_order_paid(): void
    {
        $admin = $this->admin();
        $member = $this->member(['traffic_limit' => 0, 'expired_at' => null]);

        $order = Subscription::create([
            'order_no' => 'APX', 'user_id' => $member->id, 'plan_name' => 'Cruise',
            'amount' => 38, 'traffic_gb' => 200, 'duration_days' => 30, 'status' => 'pending',
        ]);

        $this->actingAs($admin)
            ->put(route('admin.orders.update', $order), ['status' => 'paid'])
            ->assertRedirect();

        $this->assertSame('paid', $order->fresh()->status);
        $this->assertSame(200 * 1024 ** 3, $member->fresh()->traffic_limit);
    }

    public function test_dashboard_exposes_account_state(): void
    {
        $user = $this->member();

        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard')
                ->where('account.can_connect', true)
                ->has('nodes')
                ->has('series', 30));
    }

    public function test_login_records_last_seen_metadata(): void
    {
        $user = $this->member(['password' => 'secret-password']);

        $this->post('/login', ['email' => $user->email, 'password' => 'secret-password'])
            ->assertRedirect(route('dashboard'));

        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_invited_count_includes_referrals_even_when_referrer_is_known(): void
    {
        $sponsor = $this->member(['invite_code' => 'SPONSOR1']);
        $this->member(['referred_by' => $sponsor->id]);
        $this->member(['referred_by' => $sponsor->id]);

        $this->actingAs($sponsor)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('account.invited_count', 2)
                ->where('account.invite_code', 'SPONSOR1'));
    }

    public function test_admin_user_index_does_not_scale_queries_with_page_size(): void
    {
        $admin = $this->admin();

        $measure = function () use ($admin): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($admin)->get('/admin/users')->assertOk();
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $baseline = $measure();

        foreach (range(1, 8) as $i) {
            $this->member(['email' => "member{$i}@example.com"]);
        }

        $this->assertLessThanOrEqual($baseline + 2, $measure());
    }

    /* --------------------------------------------------------------------- */
    /* Order fulfilment */
    /* --------------------------------------------------------------------- */

    /**
     * A free plan was created as "paid" and never fulfilled: the checkout page
     * said "套餐已生效" while the account still had no quota and no expiry.
     */
    public function test_a_free_plan_is_fulfilled_when_the_order_is_created(): void
    {
        $user = $this->member(['traffic_limit' => 0, 'traffic_used' => 0, 'expired_at' => null]);
        $plan = Plan::create([
            'name' => 'Trial', 'slug' => 'trial', 'price' => 0,
            'traffic_gb' => 20, 'duration_days' => 7,
        ]);

        $this->actingAs($user)->post(route('plans.subscribe', $plan))->assertRedirect();

        $order = Subscription::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('paid', $order->status);
        $this->assertNotNull($order->starts_at);

        $user->refresh();
        $this->assertSame(20 * 1024 ** 3, $user->traffic_limit);
        $this->assertSame(0, $user->traffic_used);
        $this->assertTrue($user->canConnect());
    }

    /**
     * Usage carried over while the quota was replaced, so buying a plan smaller
     * than what you had already used left you unable to connect — after paying.
     */
    public function test_buying_a_smaller_plan_resets_the_usage_meter(): void
    {
        $user = $this->member(['traffic_used' => 50 * 1024 ** 3]);
        $plan = Plan::create([
            'name' => 'Feather', 'slug' => 'feather', 'price' => 15,
            'traffic_gb' => 10, 'duration_days' => 30,
        ]);

        $this->actingAs($user)->post(route('plans.subscribe', $plan));
        $order = Subscription::where('user_id', $user->id)->firstOrFail();
        $this->actingAs($user)->post(route('plans.pay', $order), ['payment_method' => 'alipay']);

        $user->refresh();
        $this->assertSame(10 * 1024 ** 3, $user->traffic_limit);
        $this->assertSame(0, $user->traffic_used);
        $this->assertTrue($user->canConnect());
    }

    public function test_renewal_adds_the_new_period_to_the_time_left(): void
    {
        $user = $this->member(['expired_at' => now()->addDays(10)]);
        $plan = Plan::create([
            'name' => 'Cruise', 'slug' => 'cruise', 'price' => 38,
            'traffic_gb' => 400, 'duration_days' => 30,
        ]);

        $this->actingAs($user)->post(route('plans.subscribe', $plan));
        $order = Subscription::where('user_id', $user->id)->firstOrFail();
        $this->actingAs($user)->post(route('plans.pay', $order), ['payment_method' => 'alipay']);

        $this->assertSame(40, $user->fresh()->daysLeft());
    }

    public function test_a_cancelled_order_cannot_be_paid(): void
    {
        $user = $this->member(['traffic_limit' => 0, 'expired_at' => null]);
        $plan = Plan::create([
            'name' => 'Cruise', 'slug' => 'cruise', 'price' => 38,
            'traffic_gb' => 400, 'duration_days' => 30,
        ]);

        $this->actingAs($user)->post(route('plans.subscribe', $plan));
        $order = Subscription::where('user_id', $user->id)->firstOrFail();
        $order->update(['status' => 'cancelled']);

        $this->actingAs($user)
            ->post(route('plans.pay', $order), ['payment_method' => 'alipay'])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(0, $user->fresh()->traffic_limit);
    }

    /**
     * The balance was read into PHP, compared, then decremented — two requests
     * could both pass the comparison and both spend the same money.
     */
    public function test_balance_payment_cannot_overdraw_the_account(): void
    {
        $user = $this->member(['balance' => 50, 'traffic_limit' => 0, 'expired_at' => null]);

        $first = Plan::create(['name' => 'A', 'slug' => 'a', 'price' => 38, 'traffic_gb' => 10, 'duration_days' => 30]);
        $second = Plan::create(['name' => 'B', 'slug' => 'b', 'price' => 38, 'traffic_gb' => 10, 'duration_days' => 30]);

        $this->actingAs($user)->post(route('plans.subscribe', $first));
        $paid = Subscription::where('user_id', $user->id)->latest('id')->firstOrFail();
        $this->actingAs($user)->post(route('plans.pay', $paid), ['payment_method' => 'balance'])
            ->assertRedirect(route('dashboard'));

        $this->actingAs($user)->post(route('plans.subscribe', $second));
        $pending = Subscription::where('user_id', $user->id)->latest('id')->firstOrFail();

        $this->actingAs($user)->post(route('plans.pay', $pending), ['payment_method' => 'balance'])
            ->assertStatus(422);

        $this->assertSame('12.00', (string) $user->fresh()->balance);
        $this->assertSame('pending', $pending->fresh()->status);
    }

    /* --------------------------------------------------------------------- */
    /* Admin order + plan screens */
    /* --------------------------------------------------------------------- */

    /**
     * Marking an order paid used to reset the expiry to "now + duration",
     * silently deleting whatever time the account still had.
     */
    public function test_admin_marking_an_order_paid_keeps_the_remaining_time(): void
    {
        $admin = $this->admin();
        $member = $this->member(['expired_at' => now()->addDays(100), 'traffic_used' => 5 * 1024 ** 3]);

        $order = Subscription::create([
            'order_no' => 'APSTACK', 'user_id' => $member->id, 'plan_name' => 'Cruise',
            'amount' => 38, 'traffic_gb' => 200, 'duration_days' => 30, 'status' => 'pending',
        ]);

        $this->actingAs($admin)
            ->put(route('admin.orders.update', $order), ['status' => 'paid'])
            ->assertRedirect();

        $member->refresh();
        $this->assertSame(130, $member->daysLeft());
        $this->assertSame(200 * 1024 ** 3, $member->traffic_limit);
        $this->assertSame(0, $member->traffic_used);
    }

    public function test_marking_an_already_paid_order_paid_again_does_not_stack_a_period(): void
    {
        $admin = $this->admin();
        $member = $this->member(['expired_at' => now()->addDays(100)]);

        $order = Subscription::create([
            'order_no' => 'APONCE', 'user_id' => $member->id, 'plan_name' => 'Cruise',
            'amount' => 38, 'traffic_gb' => 200, 'duration_days' => 30, 'status' => 'pending',
        ]);

        $this->actingAs($admin)->put(route('admin.orders.update', $order), ['status' => 'paid']);
        $afterFirst = $member->fresh()->daysLeft();

        $this->actingAs($admin)->put(route('admin.orders.update', $order), ['status' => 'paid']);

        $this->assertSame(130, $afterFirst);
        $this->assertSame($afterFirst, $member->fresh()->daysLeft());
    }

    /** `plans.slug` is unique, so a duplicate used to be a 500 instead of an error. */
    public function test_creating_a_plan_with_a_duplicate_slug_is_a_validation_error(): void
    {
        $admin = $this->admin();
        Plan::create(['name' => 'Cruise', 'slug' => 'cruise', 'price' => 38, 'traffic_gb' => 400, 'duration_days' => 30]);

        $this->actingAs($admin)->post(route('admin.plans.store'), [
            'name' => 'Duplicate',
            'slug' => 'cruise',
            'price' => 10,
            'traffic_gb' => 10,
            'duration_days' => 30,
            'is_active' => true,
            'is_featured' => false,
        ])->assertSessionHasErrors('slug');

        $this->assertSame(1, Plan::count());
    }

    public function test_updating_a_plan_keeps_its_own_slug(): void
    {
        $admin = $this->admin();
        $plan = Plan::create(['name' => 'Cruise', 'slug' => 'cruise', 'price' => 38, 'traffic_gb' => 400, 'duration_days' => 30]);

        $this->actingAs($admin)->put(route('admin.plans.update', $plan), [
            'name' => 'Cruise 2',
            'slug' => 'cruise',
            'price' => 40,
            'traffic_gb' => 400,
            'duration_days' => 30,
            'is_active' => true,
            'is_featured' => false,
        ])->assertSessionHasNoErrors();

        $this->assertSame('Cruise 2', $plan->fresh()->name);
    }

    /* --------------------------------------------------------------------- */
    /* Authentication and public figures */
    /* --------------------------------------------------------------------- */

    public function test_login_is_rate_limited(): void
    {
        $this->member(['email' => 'victim@example.com', 'password' => 'secret-password']);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->post('/login', ['email' => 'victim@example.com', 'password' => 'wrong-'.$attempt])
                ->assertSessionHasErrors('email');
        }

        $this->post('/login', ['email' => 'victim@example.com', 'password' => 'wrong-6'])
            ->assertStatus(429);

        $this->assertGuest();
    }

    /**
     * The landing page advertised accounts that canConnect() says cannot
     * connect: `traffic_limit = 0` means "never bought a plan", not "unlimited".
     */
    public function test_connectable_accounts_require_a_quota(): void
    {
        $this->member(['traffic_limit' => 0, 'traffic_used' => 0, 'expired_at' => now()->addDays(5)]);
        $this->member(['traffic_limit' => 10 * 1024 ** 3, 'traffic_used' => 1 * 1024 ** 3, 'expired_at' => now()->addDays(5)]);

        $this->assertSame(1, SiteStats::activeSubscribers());

        $this->assertSame(
            User::query()->get()->filter(fn (User $user): bool => $user->canConnect())->count(),
            SiteStats::activeSubscribers(),
        );
    }

    public function test_registration_accepts_a_lowercase_invite_code(): void
    {
        $sponsor = $this->member(['invite_code' => 'AERO2024']);

        $this->post('/register', [
            'name' => 'Recruit',
            'email' => 'recruit@example.com',
            'password' => 'secret-password',
            'password_confirmation' => 'secret-password',
            'invite_code' => 'aero2024',
        ])->assertRedirect(route('dashboard'));

        $this->assertSame($sponsor->id, User::whereEmail('recruit@example.com')->value('referred_by'));
    }

    /** 200 GB used to render as "2 GB" on the console. */
    public function test_dashboard_shows_the_whole_quota(): void
    {
        $user = $this->member(['traffic_limit' => 200 * 1024 ** 3, 'traffic_used' => 46 * 1024 ** 3]);

        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('account.traffic_limit', '200 GB')
                ->where('account.traffic_used', '46 GB')
                ->where('account.traffic_remaining', '154 GB'));
    }

    /* --------------------------------------------------------------------- */
    /* Abuse paths */
    /* --------------------------------------------------------------------- */

    /**
     * A free plan is fulfilled the moment the order is created, so it could be
     * claimed over and over: every claim reset `traffic_used` and stacked
     * another period.
     */
    public function test_a_free_plan_can_only_be_claimed_once(): void
    {
        $user = $this->member(['traffic_limit' => 0, 'traffic_used' => 0, 'expired_at' => null]);
        $plan = Plan::create([
            'name' => 'Trial', 'slug' => 'trial', 'price' => 0,
            'traffic_gb' => 20, 'duration_days' => 7,
        ]);

        $this->actingAs($user)->post(route('plans.subscribe', $plan))->assertRedirect();

        $afterFirst = $user->fresh();
        $this->assertSame(20 * 1024 ** 3, $afterFirst->traffic_limit);
        $firstExpiry = $afterFirst->expired_at->timestamp;

        $this->actingAs($user)
            ->post(route('plans.subscribe', $plan))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(1, Subscription::where('user_id', $user->id)->count());
        $this->assertSame($firstExpiry, $user->fresh()->expired_at->timestamp);
    }

    /** The guard above must not stop a paying customer from renewing. */
    public function test_a_paid_plan_can_still_be_ordered_more_than_once(): void
    {
        $user = $this->member();
        $plan = Plan::create([
            'name' => 'Cruise', 'slug' => 'cruise', 'price' => 38,
            'traffic_gb' => 400, 'duration_days' => 30,
        ]);

        $this->actingAs($user)->post(route('plans.subscribe', $plan))->assertRedirect();
        $this->actingAs($user)->post(route('plans.subscribe', $plan))->assertRedirect();

        $this->assertSame(
            2,
            Subscription::where('user_id', $user->id)->where('plan_id', $plan->id)->count(),
        );
    }

    /**
     * Activation used to read the caller's model. Two orders settled in
     * parallel both saw the same expiry and each added its own period, so one
     * period was silently lost.
     */
    public function test_activation_uses_the_stored_expiry_even_from_a_stale_model(): void
    {
        $user = $this->member(['expired_at' => now()->addDays(10)]);
        $stale = User::query()->find($user->id);

        $order = Subscription::create([
            'order_no' => 'APSTALE', 'user_id' => $user->id, 'plan_name' => 'Cruise',
            'amount' => 38, 'traffic_gb' => 400, 'duration_days' => 30, 'status' => 'pending',
        ]);

        // Another order settles first and moves the expiry forward.
        $user->forceFill(['expired_at' => now()->addDays(40)])->save();

        app(PlanActivation::class)->activate($stale, $order);

        $this->assertSame(70, $user->fresh()->daysLeft());
    }

    /**
     * paid → pending → paid used to deliver a second period, because reverting
     * cleared `paid_at`, which was the only record that it had been delivered.
     */
    public function test_flipping_a_paid_order_does_not_grant_a_second_period(): void
    {
        $admin = $this->admin();
        $member = $this->member(['expired_at' => now()->addDays(100)]);

        $order = Subscription::create([
            'order_no' => 'APFLIP', 'user_id' => $member->id, 'plan_name' => 'Cruise',
            'amount' => 38, 'traffic_gb' => 200, 'duration_days' => 30, 'status' => 'pending',
        ]);

        $this->actingAs($admin)->put(route('admin.orders.update', $order), ['status' => 'paid']);
        $this->assertSame(130, $member->fresh()->daysLeft());

        $paidAt = $order->fresh()->paid_at;
        $this->assertNotNull($paidAt);

        $this->actingAs($admin)->put(route('admin.orders.update', $order), ['status' => 'pending']);
        $this->actingAs($admin)->put(route('admin.orders.update', $order), ['status' => 'paid']);

        $this->assertSame(130, $member->fresh()->daysLeft());
        // The audit trail survives a revert.
        $this->assertSame($paidAt->timestamp, $order->fresh()->paid_at->timestamp);
    }

    /* --------------------------------------------------------------------- */
    /* Session revocation */
    /* --------------------------------------------------------------------- */

    /** `is_active` used to be checked only at login, so a disabled account kept working. */
    public function test_a_disabled_account_is_signed_out_on_its_next_request(): void
    {
        $user = $this->member(['password' => 'secret-password']);

        $this->post('/login', ['email' => $user->email, 'password' => 'secret-password'])
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);

        $user->forceFill(['is_active' => false])->save();

        // Within one test the guards keep the instance they already resolved;
        // a real request re-reads it from the session.
        $this->app['auth']->forgetGuards();

        $this->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    /** A disabled administrator must lose the admin area on the next request. */
    public function test_a_disabled_admin_loses_the_admin_area(): void
    {
        $admin = $this->admin();

        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect(route('admin.dashboard'));

        $this->get('/admin/users')->assertOk();

        $admin->forceFill(['is_active' => false])->save();
        $this->app['auth']->forgetGuards();

        $this->get('/admin/users')->assertRedirect(route('login'));
    }

    public function test_disabling_an_account_rotates_its_remember_token(): void
    {
        $admin = $this->admin();
        $user = $this->member(['remember_token' => 'stale-remember-token']);

        $this->actingAs($admin)->put(route('admin.users.update', $user), [
            'nickname' => null,
            'is_active' => false,
            'is_admin' => false,
            'traffic_limit_gb' => 10,
            'expired_at' => now()->addDays(5)->format('Y-m-d H:i:s'),
            'balance' => 1,
        ])->assertRedirect();

        $this->assertNotSame('stale-remember-token', $user->fresh()->remember_token);
    }

    /** An array in `email` reached a string cast in the rate limiter and 500'd. */
    public function test_login_with_an_array_email_is_a_validation_error(): void
    {
        $this->post('/login', ['email' => ['a@b.test'], 'password' => 'x'])
            ->assertRedirect()
            ->assertSessionHasErrors('email');
    }

    /* --------------------------------------------------------------------- */
    /* Plan lookup */
    /* --------------------------------------------------------------------- */

    /**
     * The console read the newest paid order whatever its `expires_at` said, so
     * it kept advertising a plan the account had already lost — the same defect
     * `activePlanName()` was fixed for.
     */
    public function test_the_console_stops_naming_a_plan_that_has_run_out(): void
    {
        $user = $this->member(['expired_at' => now()->subDay()]);

        Subscription::create([
            'order_no' => 'APLAPSED', 'user_id' => $user->id, 'plan_name' => 'Cruise',
            'amount' => 38, 'traffic_gb' => 200, 'duration_days' => 30, 'status' => 'paid',
            'paid_at' => now()->subDays(40), 'expires_at' => now()->subDays(10),
        ]);

        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('account.plan', '未订阅'));
    }

    public function test_the_console_names_the_plan_that_is_still_running(): void
    {
        $user = $this->member();

        Subscription::create([
            'order_no' => 'APRUNNING', 'user_id' => $user->id, 'plan_name' => 'Cruise',
            'amount' => 38, 'traffic_gb' => 200, 'duration_days' => 30, 'status' => 'paid',
            'paid_at' => now()->subDays(5), 'expires_at' => now()->addDays(25),
        ]);

        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('account.plan', 'Cruise'));
    }

    /**
     * The admin list used to eager load every paid order of every account on
     * the page to keep the first one. `latestPaidSubscription` reads one row
     * per account, and must still pick the newest *paid* order.
     */
    public function test_the_admin_user_list_shows_the_newest_paid_plan(): void
    {
        $admin = $this->admin();
        $user = $this->member();

        foreach (['Older', 'Newer'] as $index => $name) {
            Subscription::create([
                'order_no' => 'AP'.$name, 'user_id' => $user->id, 'plan_name' => $name,
                'amount' => 10, 'traffic_gb' => 10, 'duration_days' => 30, 'status' => 'paid',
                'paid_at' => now()->subDays(2 - $index),
            ]);
        }

        // A newer order that was never paid must not win.
        Subscription::create([
            'order_no' => 'APCANCELLED', 'user_id' => $user->id, 'plan_name' => 'Cancelled',
            'amount' => 10, 'traffic_gb' => 10, 'duration_days' => 30, 'status' => 'cancelled',
        ]);

        $this->actingAs($admin)->get('/admin/users')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('users.data.0.plan', 'Newer'));
    }
}

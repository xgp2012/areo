<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\Subscription;
use App\Models\User;
use App\Services\PlanActivation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 退款与邀请返现——两头都是钱，所以两头都要能对账。
 *
 * 退款：钱退回余额，**不回收服务周期**（客户可能已经用掉一部分）。
 * 返现：只在 `PlanActivation` 里发，因为那是唯一的结算路径。
 */
class RefundAndReferralTest extends TestCase
{
    use RefreshDatabase;

    /* ------------------------------------------------------------------ */
    /* 退款 */
    /* ------------------------------------------------------------------ */

    public function test_an_admin_can_refund_a_paid_order(): void
    {
        $user = $this->member(['balance' => 10]);
        $order = $this->order($user, 38, 'paid');

        $this->actingAs($this->admin())
            ->post(route('admin.orders.refund', $order))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $fresh = $order->fresh();

        $this->assertSame('refunded', $fresh->status);
        $this->assertNotNull($fresh->refunded_at);
        $this->assertSame(38.0, (float) $fresh->refund_amount);
        $this->assertSame(48.0, (float) $user->fresh()->balance);
    }

    /** 点两次不能退两次钱。 */
    public function test_a_refund_cannot_be_repeated(): void
    {
        $user = $this->member(['balance' => 0]);
        $order = $this->order($user, 38, 'paid');
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.orders.refund', $order))->assertRedirect();
        $this->actingAs($admin)->post(route('admin.orders.refund', $order))->assertSessionHasErrors('refund');

        $this->assertSame(38.0, (float) $user->fresh()->balance);
    }

    public function test_a_pending_order_cannot_be_refunded(): void
    {
        $user = $this->member(['balance' => 0]);
        $order = $this->order($user, 38, 'pending');

        $this->actingAs($this->admin())
            ->post(route('admin.orders.refund', $order))
            ->assertSessionHasErrors('refund');

        $this->assertSame(0.0, (float) $user->fresh()->balance);
        $this->assertSame('pending', $order->fresh()->status);
    }

    /**
     * 退过款的订单不能再改状态：钱已经退了，改回 "paid" 会凭空多出一份服务，
     * 而余额不会自动扣回来。
     */
    public function test_a_refunded_order_cannot_be_marked_paid_again(): void
    {
        $user = $this->member(['balance' => 0]);
        $order = $this->order($user, 38, 'paid');
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.orders.refund', $order))->assertRedirect();
        $this->actingAs($admin)
            ->put(route('admin.orders.update', $order), ['status' => 'paid'])
            ->assertSessionHasErrors();

        $this->assertSame('refunded', $order->fresh()->status);
    }

    public function test_a_non_admin_cannot_refund(): void
    {
        $user = $this->member(['balance' => 0]);
        $order = $this->order($user, 38, 'paid');

        $this->actingAs($this->member())
            ->post(route('admin.orders.refund', $order))
            ->assertForbidden();

        $this->assertSame(0.0, (float) $user->fresh()->balance);
    }

    /** 退款之后这笔订单不再是"当前套餐"——状态已经不是 paid 了。 */
    public function test_a_refunded_order_is_no_longer_the_active_plan(): void
    {
        $user = $this->member();
        $order = $this->order($user, 38, 'paid');
        $order->forceFill(['starts_at' => now(), 'expires_at' => now()->addDays(30)])->save();

        $this->assertSame('Cruise', $user->fresh()->activePlanName());

        $this->actingAs($this->admin())->post(route('admin.orders.refund', $order))->assertRedirect();

        $this->assertNull($user->fresh()->activePlanName());
    }

    /* ------------------------------------------------------------------ */
    /* 邀请返现 */
    /* ------------------------------------------------------------------ */

    public function test_a_referrer_is_rewarded_when_their_invitee_pays(): void
    {
        Setting::put('referral_percent', '10');

        $referrer = $this->member(['balance' => 0]);
        $invitee = $this->member(['referred_by' => $referrer->id, 'balance' => 0]);
        $order = $this->order($invitee, 100, 'pending');

        app(PlanActivation::class)->activate($invitee, $order);

        $this->assertSame(10.0, (float) $referrer->fresh()->balance);
        $this->assertSame(10.0, (float) $order->fresh()->referral_reward);
        $this->assertNotNull($order->fresh()->referral_rewarded_at);
    }

    /** 同一张订单只发一次：后台点两次、或状态来回改都不能重复打钱。 */
    public function test_the_reward_is_not_paid_twice(): void
    {
        Setting::put('referral_percent', '10');

        $referrer = $this->member(['balance' => 0]);
        $invitee = $this->member(['referred_by' => $referrer->id, 'balance' => 0]);
        $order = $this->order($invitee, 100, 'pending');

        app(PlanActivation::class)->activate($invitee, $order);
        app(PlanActivation::class)->activate($invitee->fresh(), $order->fresh());

        $this->assertSame(10.0, (float) $referrer->fresh()->balance);
    }

    public function test_no_reward_when_the_percentage_is_zero(): void
    {
        Setting::put('referral_percent', '0');

        $referrer = $this->member(['balance' => 0]);
        $invitee = $this->member(['referred_by' => $referrer->id, 'balance' => 0]);

        app(PlanActivation::class)->activate($invitee, $this->order($invitee, 100, 'pending'));

        $this->assertSame(0.0, (float) $referrer->fresh()->balance);
    }

    /** 自己推荐自己不发：正常注册流程不会产生，但别赌。 */
    public function test_a_self_referral_pays_nothing(): void
    {
        Setting::put('referral_percent', '10');

        $user = $this->member(['balance' => 0]);
        $user->forceFill(['referred_by' => $user->id])->save();

        app(PlanActivation::class)->activate($user->fresh(), $this->order($user, 100, 'pending'));

        $this->assertSame(0.0, (float) $user->fresh()->balance);
    }

    public function test_an_account_without_a_referrer_pays_nothing(): void
    {
        Setting::put('referral_percent', '10');

        $user = $this->member(['balance' => 0, 'referred_by' => null]);

        app(PlanActivation::class)->activate($user, $this->order($user, 100, 'pending'));

        $this->assertSame(0.0, (float) $user->fresh()->balance);
    }

    /* ------------------------------------------------------------------ */
    /* 辅助 */
    /* ------------------------------------------------------------------ */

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

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true, 'is_active' => true]);
    }

    private function order(User $user, float $amount, string $status): Subscription
    {
        return Subscription::create([
            'order_no' => 'AP'.strtoupper(substr(md5((string) mt_rand()), 0, 10)),
            'user_id' => $user->id,
            'plan_name' => 'Cruise',
            'amount' => $amount,
            'traffic_gb' => 200,
            'duration_days' => 30,
            'status' => $status,
            'paid_at' => $status === 'paid' ? now() : null,
        ]);
    }
}

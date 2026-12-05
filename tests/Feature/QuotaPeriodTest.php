<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\PlanActivation;
use App\Support\QuotaPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 套餐配额按周期恢复。
 *
 * `users.traffic_reset_at` 一直是死字段：没有任何代码写它或读它。现在整条链路是
 * 下单时按 `plans.quota_reset_days` 算出下一次重置时刻，账户在订阅轮询或打开
 * 控制台时到点清零。
 */
class QuotaPeriodTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1024 ** 3;

    /* ------------------------------------------------------------------ */
    /* 下单时写入下次重置时刻 */
    /* ------------------------------------------------------------------ */

    public function test_activation_sets_the_next_reset_when_the_plan_has_a_period(): void
    {
        $plan = $this->plan(['quota_reset_days' => 30, 'duration_days' => 365]);
        // 没有剩余周期：新周期从"现在"开始算，断言才好写。
        $user = $this->member(['traffic_used' => 5 * self::GB, 'expired_at' => null]);

        $order = $this->order($user, $plan);
        app(PlanActivation::class)->activate($user, $order);

        $fresh = $user->fresh();

        $this->assertSame(30, (int) $fresh->quota_reset_days);
        $this->assertNotNull($fresh->traffic_reset_at);
        $this->assertTrue($fresh->traffic_reset_at->between(now()->addDays(29), now()->addDays(31)));
    }

    /** 有剩余周期时，重置点从"旧周期的结束"往后算，而不是从今天另起。 */
    public function test_the_reset_follows_the_stacked_period_start(): void
    {
        $plan = $this->plan(['quota_reset_days' => 30, 'duration_days' => 365]);
        $user = $this->member(['traffic_used' => 0, 'expired_at' => now()->addDays(10)]);

        app(PlanActivation::class)->activate($user, $this->order($user, $plan));

        $this->assertTrue(
            $user->fresh()->traffic_reset_at->between(now()->addDays(39), now()->addDays(41)),
            '续费时周期是叠上去的，重置点要跟着走。',
        );
    }

    public function test_activation_clears_the_reset_when_the_plan_has_no_period(): void
    {
        $plan = $this->plan(['quota_reset_days' => 0, 'duration_days' => 30]);
        $user = $this->member(['traffic_used' => 5 * self::GB]);

        app(PlanActivation::class)->activate($user, $this->order($user, $plan));

        $this->assertSame(0, (int) $user->fresh()->quota_reset_days);
        $this->assertNull($user->fresh()->traffic_reset_at);
    }

    /* ------------------------------------------------------------------ */
    /* 到点恢复 */
    /* ------------------------------------------------------------------ */

    public function test_a_due_account_gets_its_quota_back(): void
    {
        $user = $this->member([
            'traffic_used' => 100 * self::GB,
            'quota_reset_days' => 30,
            'traffic_reset_at' => now()->subHour(),
            'expired_at' => now()->addDays(300),
        ]);

        $this->assertTrue(QuotaPeriod::resetIfDue($user));
        $this->assertSame(0, (int) $user->fresh()->traffic_used);
        $this->assertTrue($user->fresh()->traffic_reset_at->isFuture());
    }

    public function test_a_future_reset_is_left_alone(): void
    {
        $user = $this->member([
            'traffic_used' => 100 * self::GB,
            'quota_reset_days' => 30,
            'traffic_reset_at' => now()->addDays(10),
            'expired_at' => now()->addDays(300),
        ]);

        $this->assertFalse(QuotaPeriod::resetIfDue($user));
        $this->assertSame(100 * self::GB, (int) $user->fresh()->traffic_used);
    }

    /** 账户都过期了，恢复额度也没意义。 */
    public function test_an_expired_account_is_not_reset(): void
    {
        $user = $this->member([
            'traffic_used' => 100 * self::GB,
            'quota_reset_days' => 30,
            'traffic_reset_at' => now()->subDay(),
            'expired_at' => now()->subDay(),
        ]);

        $this->assertFalse(QuotaPeriod::resetIfDue($user));
        $this->assertSame(100 * self::GB, (int) $user->fresh()->traffic_used);
    }

    /** 服务器停机很久：一次跨过好几个周期，重置时刻要推到未来而不是停在过去。 */
    public function test_missed_periods_advance_past_now(): void
    {
        $user = $this->member([
            'traffic_used' => 100 * self::GB,
            'quota_reset_days' => 30,
            'traffic_reset_at' => now()->subDays(95),
            'expired_at' => now()->addDays(300),
        ]);

        $this->assertTrue(QuotaPeriod::resetIfDue($user));

        $next = $user->fresh()->traffic_reset_at;
        $this->assertTrue($next->isFuture(), '重置时刻必须被推到未来。');
        $this->assertTrue($next->lessThanOrEqualTo(now()->addDays(30)), '下一次重置不该超过一个周期。');
    }

    /** 新周期要能重新发"流量将尽"提醒。 */
    public function test_the_quota_reminder_marker_is_cleared_on_reset(): void
    {
        $user = $this->member([
            'traffic_used' => 100 * self::GB,
            'quota_reset_days' => 30,
            'traffic_reset_at' => now()->subHour(),
            'quota_notified_at' => now()->subDays(2),
            'expired_at' => now()->addDays(300),
        ]);

        QuotaPeriod::resetIfDue($user);

        $this->assertNull($user->fresh()->quota_notified_at);
    }

    /* ------------------------------------------------------------------ */
    /* 触发点 */
    /* ------------------------------------------------------------------ */

    /**
     * 订阅接口是最可靠的触发点：客户端每 12 小时轮询一次，客户从不打开面板
     * 也会到点恢复。
     */
    public function test_the_subscription_endpoint_resets_a_due_account(): void
    {
        $user = $this->member([
            'traffic_used' => 100 * self::GB,
            'traffic_limit' => 100 * self::GB,
            'quota_reset_days' => 30,
            'traffic_reset_at' => now()->subHour(),
            'expired_at' => now()->addDays(300),
        ]);

        $this->assertFalse($user->canConnect(), '前提：账户当前是"流量已用尽"。');

        $this->get(route('subscription.show', ['token' => $user->sub_token]))->assertOk();

        $fresh = $user->fresh();
        $this->assertSame(0, (int) $fresh->traffic_used);
        $this->assertTrue($fresh->canConnect());
    }

    /* ------------------------------------------------------------------ */
    /* 辅助 */
    /* ------------------------------------------------------------------ */

    private function plan(array $attributes = []): Plan
    {
        return Plan::create(array_merge([
            'name' => 'Cruise',
            'slug' => 'cruise-'.uniqid(),
            'price' => 38,
            'traffic_gb' => 200,
            'duration_days' => 30,
            'quota_reset_days' => 0,
        ], $attributes));
    }

    private function order(User $user, Plan $plan): Subscription
    {
        return Subscription::create([
            'order_no' => 'AP'.strtoupper(substr(md5((string) mt_rand()), 0, 10)),
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'plan_name' => $plan->name,
            'amount' => $plan->price,
            'traffic_gb' => $plan->traffic_gb,
            'duration_days' => $plan->duration_days,
            'status' => 'pending',
        ]);
    }

    private function member(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'is_active' => true,
            'traffic_limit' => 100 * self::GB,
            'traffic_used' => 0,
            'expired_at' => now()->addDays(10),
        ], $attributes));
    }
}

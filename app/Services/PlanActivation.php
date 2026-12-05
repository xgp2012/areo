<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\Subscription;
use App\Models\User;

/**
 * Applies a settled order to the account it belongs to.
 *
 * There is exactly one implementation because three call sites can settle an
 * order — checkout, the simulated payment confirmation, and an administrator
 * marking it paid — and they used to disagree: checkout stacked the new period
 * on top of the time that was left, while the admin screen reset it to
 * "now + duration" and silently deleted the remaining days.
 */
final class PlanActivation
{
    /**
     * Grant the order's quota and period, stacking it on any time still left.
     *
     * `traffic_used` is reset because it measures consumption in the *current*
     * period. Carrying it over meant buying a smaller plan than what you had
     * already used left you with a zero balance and no ability to connect —
     * after paying. The historical usage is not lost: `traffic_logs` keeps it,
     * and that is what the dashboard series and SiteStats read.
     *
     * Must be called inside a transaction: the account row is re-read under a
     * lock. The caller's model may be stale — two orders settled in parallel
     * both read the same expiry and each added its own period, so one of them
     * was silently lost.
     */
    public function activate(User $user, Subscription $order): void
    {
        $account = User::query()->lockForUpdate()->find($user->id);

        if ($account === null) {
            return;
        }

        $start = $account->expired_at !== null && $account->expired_at->isFuture()
            ? $account->expired_at->copy()
            : now();

        $expiresAt = $start->copy()->addDays((int) $order->duration_days);

        /*
         * 配额重置周期来自套餐（`quota_reset_days`，0 = 不重置），下单时快照到
         * 账户上——重置时就不用再 join 一次套餐，也不会因为运营者改了套餐而
         * 影响已经卖出去的周期。
         */
        $resetDays = (int) ($order->plan?->quota_reset_days ?? 0);

        $order->update([
            'status' => 'paid',
            'paid_at' => $order->paid_at ?? now(),
            'starts_at' => $start,
            'expires_at' => $expiresAt,
        ]);

        $account->forceFill([
            'traffic_limit' => (int) $order->traffic_gb * 1024 ** 3,
            'traffic_used' => 0,
            'expired_at' => $expiresAt,
            /*
             * 新周期重新开始提醒。不清空的话，续费之后再也不会收到到期/流量
             * 提醒——这两个标记是"本期提醒过没有"，而本期已经换了。
             */
            'expiry_notified_at' => null,
            'quota_notified_at' => null,
            // 下一次配额恢复的时刻；0 表示这个套餐不恢复。
            'quota_reset_days' => $resetDays,
            'traffic_reset_at' => $resetDays > 0 ? $start->copy()->addDays($resetDays) : null,
        ])->save();

        // Keep the caller's instance in step with the row that was just written.
        $user->setRawAttributes($account->getAttributes(), true);

        $this->rewardReferrer($account, $order);
    }

    /**
     * 给推荐人返现。
     *
     * 只在这里发：`activate()` 是**唯一**的结算路径（结账、模拟支付、后台改单
     * 三条路都走它）。放在别处要么漏发，要么重复发。
     *
     * 幂等靠 `subscriptions.referral_rewarded_at`：一张订单只发一次。
     */
    private function rewardReferrer(User $account, Subscription $order): void
    {
        $percent = (float) Setting::get('referral_percent', 0);

        if ($percent <= 0 || $order->referral_rewarded_at !== null) {
            return;
        }

        $referrerId = $account->referred_by;

        // 自己推荐自己不发：注册时 referred_by 来自邀请码，正常不会发生，但别赌。
        if ($referrerId === null || (int) $referrerId === (int) $account->id) {
            return;
        }

        $reward = round((float) $order->amount * $percent / 100, 2);

        if ($reward <= 0) {
            return;
        }

        // 原子累加：两个被邀请人同时付款时，读改写会丢掉一笔。
        User::query()->whereKey($referrerId)->increment('balance', $reward);

        $order->forceFill([
            'referral_rewarded_at' => now(),
            'referral_reward' => $reward,
        ])->save();
    }
}

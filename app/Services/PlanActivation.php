<?php

namespace App\Services;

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
        ])->save();

        // Keep the caller's instance in step with the row that was just written.
        $user->setRawAttributes($account->getAttributes(), true);
    }
}

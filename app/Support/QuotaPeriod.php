<?php

namespace App\Support;

use App\Models\User;

/**
 * 按周期恢复配额。
 *
 * `users.traffic_reset_at` 从第一版就在，但从来没人写它或读它。现在整条链路是：
 * 下单时 `PlanActivation` 按 `plans.quota_reset_days` 算出下一次重置时刻；账户在
 * 订阅轮询或打开控制台时调这里的 `resetIfDue()`，到点就把本期已用清零。
 *
 * 为什么是"懒"重置而不是定时任务：客户端的订阅每 12 小时轮询一次，控制台又常开，
 * 这两个入口足以保证"到点就会恢复"。做成 cron 反而多一个"没配就没额度"的坑。
 */
final class QuotaPeriod
{
    /** 一次最多往前推这么多个周期，防止脏数据把循环拖死。 */
    private const MAX_PERIODS = 400;

    /**
     * 到点就恢复本期配额，返回是否真的重置了。
     */
    public static function resetIfDue(User $user): bool
    {
        $days = (int) $user->quota_reset_days;

        if ($days <= 0) {
            return false;
        }

        $due = $user->traffic_reset_at;

        if ($due === null || $due->isFuture()) {
            return false;
        }

        // 账户已经过期就不必恢复额度了——恢复也连不上。
        if ($user->expired_at === null || $user->expired_at->isPast()) {
            return false;
        }

        /*
         * 服务器可能停机很久，一次要跨过好几个周期。逐周期往前推而不是乘一次：
         * 乘法在"跨月边界"上会算错，而这里每个周期是固定天数，推几次都很便宜。
         */
        $next = $due->copy();
        $periods = 0;

        while ($next->isPast() && $periods < self::MAX_PERIODS) {
            $next->addDays($days);
            $periods++;
        }

        $user->forceFill([
            'traffic_used' => 0,
            'traffic_reset_at' => $next,
            // 新周期重新计提醒：不清空的话这个客户下个周期收不到"流量将尽"。
            'quota_notified_at' => null,
        ])->save();

        return true;
    }
}

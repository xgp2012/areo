<?php

namespace App\Console\Commands;

use App\Mail\AccountReminder;
use App\Models\User;
use App\Support\Format;
use App\Support\MailSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * 给即将到期 / 流量将尽的账户发提醒。
 *
 * 这是**直接影响续费率**的一封邮件：客户不会记得自己什么时候到期，但会在收到
 * 提醒的当天续费。所以它必须只发一次——每天发一封只会被标记成垃圾邮件。
 *
 * 只发一次的保证靠 `users.expiry_notified_at` / `quota_notified_at` 两个标记，
 * 而 `PlanActivation::activate()` 在续费时把它们清空，于是新周期会重新提醒。
 *
 * 没配 SMTP 时直接跳过：这是可选功能，不该让任务失败刷屏。
 */
final class NotifyExpiring extends Command
{
    protected $signature = 'panel:notify-expiring {--dry-run : 只统计，不发信也不写标记}';

    protected $description = '给即将到期或流量将尽的账户发提醒邮件';

    public function handle(): int
    {
        if (! MailSettings::isConfigured()) {
            $this->warn('未配置 SMTP，跳过（后台「站点设置 → 邮件」）。');

            return self::SUCCESS;
        }

        // 设置可能存在库里，发信前重新应用一次，别依赖上一个请求留下的 config。
        MailSettings::apply();

        $days = max(1, (int) config('panel.notify.expiring_days', 3));
        $percent = max(1, min(100, (int) config('panel.notify.quota_percent', 90)));
        $dryRun = (bool) $this->option('dry-run');

        $expiring = $this->remindExpiring($days, $dryRun);
        $quota = $this->remindQuota($percent, $dryRun);

        $this->line(sprintf(
            '到期提醒 %d 封，流量提醒 %d 封%s。',
            $expiring,
            $quota,
            $dryRun ? '（dry-run，未发送）' : '',
        ));

        return self::SUCCESS;
    }

    private function remindExpiring(int $days, bool $dryRun): int
    {
        $sent = 0;

        User::query()
            ->where('is_active', true)
            ->whereNotNull('expired_at')
            ->whereBetween('expired_at', [now(), now()->addDays($days)])
            ->whereNull('expiry_notified_at')
            ->orderBy('id')
            ->chunkById(200, function ($users) use (&$sent, $dryRun): void {
                foreach ($users as $user) {
                    if (! $this->deliver(
                        $user,
                        AccountReminder::EXPIRING,
                        '还有 '.max(0, $user->daysLeft()).' 天到期（'.Format::date($user->expired_at).'）',
                        $dryRun,
                    )) {
                        continue;
                    }

                    if (! $dryRun) {
                        $user->forceFill(['expiry_notified_at' => now()])->save();
                    }

                    $sent++;
                }
            });

        return $sent;
    }

    private function remindQuota(int $percent, bool $dryRun): int
    {
        $sent = 0;

        User::query()
            ->where('is_active', true)
            // traffic_limit = 0 是"没买过套餐"，不是"不限量"，绝不能提醒。
            ->where('traffic_limit', '>', 0)
            ->whereNotNull('expired_at')
            ->where('expired_at', '>', now())
            ->whereRaw('traffic_used >= traffic_limit * ?', [$percent / 100])
            ->whereNull('quota_notified_at')
            ->orderBy('id')
            ->chunkById(200, function ($users) use (&$sent, $dryRun): void {
                foreach ($users as $user) {
                    if (! $this->deliver(
                        $user,
                        AccountReminder::QUOTA,
                        '已用 '.number_format($user->trafficPercent(), 1).'%（剩余 '.Format::bytes($user->trafficRemaining()).'）',
                        $dryRun,
                    )) {
                        continue;
                    }

                    if (! $dryRun) {
                        $user->forceFill(['quota_notified_at' => now()])->save();
                    }

                    $sent++;
                }
            });

        return $sent;
    }

    /**
     * 发一封，返回是否真的发出去了。
     *
     * 发失败**不写标记**：SMTP 抖一下不该让这个用户永远收不到提醒，
     * 下一轮任务会重试。
     */
    private function deliver(User $user, string $kind, string $detail, bool $dryRun): bool
    {
        if ($dryRun) {
            return true;
        }

        try {
            Mail::to((string) $user->email)->send(new AccountReminder($user, $kind, $detail));

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }
}

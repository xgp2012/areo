<?php

namespace App\Console\Commands;

use App\Mail\NodeOfflineAlert;
use App\Models\Node;
use App\Models\User;
use App\Support\Branding;
use App\Support\MailSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * 节点掉线告警。
 *
 * 掉线是**静默**的：面板上那个小圆点变灰，没人会盯着看，但客户已经在群里问了。
 * 一封邮件是最低成本的兜底。
 *
 * 两个刻意的设计：
 *
 * 1. **一封邮件列出所有掉线节点**，不是每个节点一封。凌晨掉十个节点换来十封
 *    邮件，只会让运营者把告警关掉。
 * 2. **阈值比 `isOnline()` 宽**（默认 15 分钟 vs 3 分钟）：一次网络抖动不该
 *    变成一封告警。恢复后再次掉线才会重新告警（`offline_notified_at`）。
 */
final class AlertOfflineNodes extends Command
{
    protected $signature = 'panel:alert-offline {--dry-run : 只报告，不发信}';

    protected $description = '把掉线的节点汇总成一封邮件发给运营者';

    public function handle(): int
    {
        $minutes = max(1, (int) config('panel.node.offline_minutes', 15));
        $repeatHours = max(1, (int) config('panel.node.offline_repeat_hours', 6));
        $dryRun = (bool) $this->option('dry-run');

        $threshold = now()->subMinutes($minutes);

        $offline = Node::query()
            ->where('is_active', true)
            ->where(fn ($query) => $query
                ->whereNull('last_seen_at')
                ->orWhere('last_seen_at', '<', $threshold))
            ->where(fn ($query) => $query
                ->whereNull('offline_notified_at')
                ->orWhere('offline_notified_at', '<', now()->subHours($repeatHours)))
            ->orderBy('id')
            ->get();

        if ($offline->isEmpty()) {
            $this->info('没有需要告警的节点。');

            return self::SUCCESS;
        }

        if (! MailSettings::isConfigured()) {
            $this->warn(sprintf(
                '%d 个节点掉线，但未配置 SMTP，无法告警（后台「站点设置 → 邮件」）。',
                $offline->count(),
            ));

            return self::SUCCESS;
        }

        $recipient = $this->recipient();

        if ($recipient === null) {
            $this->warn('找不到告警收件人：请配 PANEL_ALERT_EMAIL、客服邮箱，或先建一个管理员。');

            return self::SUCCESS;
        }

        $nodes = $offline->map(static fn (Node $node): array => [
            'id' => (int) $node->id,
            'name' => (string) $node->name,
            'host' => (string) $node->host,
            'last_seen_at' => $node->last_seen_at?->toDateTimeString() ?? '从未上报',
        ])->all();

        if ($dryRun) {
            $this->line(sprintf('[dry-run] 会告警 %d 个节点 → %s', count($nodes), $recipient));

            return self::SUCCESS;
        }

        MailSettings::apply();

        try {
            Mail::to($recipient)->send(new NodeOfflineAlert($nodes, $minutes));
        } catch (Throwable $exception) {
            report($exception);
            $this->error('告警邮件发送失败：'.$exception->getMessage());

            // 失败不写标记：下一轮会重试，别让一次 SMTP 故障吞掉这次告警。
            return self::FAILURE;
        }

        Node::query()->whereKey($offline->modelKeys())->update(['offline_notified_at' => now()]);

        $this->warn(sprintf('已告警 %d 个节点 → %s', count($nodes), $recipient));

        return self::SUCCESS;
    }

    /**
     * 收件人优先级：显式配置 → 最早的管理员 → 客服邮箱。
     *
     * 告警必须落到一个真的有人看的地址上，所以最后才退到 `support@` 那种
     * 可能根本没人收的默认值。
     */
    private function recipient(): ?string
    {
        $configured = trim((string) config('panel.notify.alert_email', ''));

        if ($configured !== '') {
            return $configured;
        }

        $admin = User::query()->where('is_admin', true)->orderBy('id')->value('email');

        if (is_string($admin) && trim($admin) !== '') {
            return trim($admin);
        }

        $support = trim(Branding::supportEmail());

        return $support !== '' ? $support : null;
    }
}

<?php

namespace App\Services;

use App\Models\Node;
use Throwable;

/**
 * 什么时候该重新探测 REALITY 的伪装目标，以及探测完怎么写回去。
 *
 * 这里把"探测"和"多久探一次"分开，是因为它有两个触发点：
 *
 * 1. **节点轮询**（`GET /api/nodes/{node}/users`，每分钟一次）——借它当定时器，
 *    面板不需要任何 cron。探测放在响应之后执行（`defer`），不拖慢节点。
 * 2. **后台的「立即检测」按钮**——运维改完 `dest` 想马上知道结果。
 *
 * 同一个节点默认 6 小时才重探一次：一次握手要几百毫秒到几秒，每分钟都做既
 * 没必要，也会让目标站点觉得这台机器行为可疑。
 */
final class RealityDestChecker
{
    /** 探测结果的新鲜期，超过就重探。 */
    public const STALE_AFTER_HOURS = 6;

    public function __construct(private readonly RealityProbe $probe) {}

    /** 这个节点现在需要探测吗。 */
    public function isStale(Node $node): bool
    {
        if (! $node->isReality()) {
            return false;
        }

        return $node->reality_checked_at === null
            || $node->reality_checked_at->lt(now()->subHours(self::STALE_AFTER_HOURS));
    }

    /**
     * 立即探测并写回结果。
     *
     * @return array{ok:bool, detail:string}
     */
    public function check(Node $node): array
    {
        if (! $node->isReality()) {
            return ['ok' => false, 'detail' => '不是 REALITY 节点，没有伪装目标可探测。'];
        }

        $result = $this->probe->check((string) $node->reality_dest, $node->serverNames());

        $node->forceFill([
            'reality_checked_at' => now(),
            'reality_dest_ok' => $result['ok'],
            'reality_dest_detail' => mb_substr($result['detail'], 0, 190),
        ])->save();

        return $result;
    }

    /**
     * 只在结果过期时探测，任何失败都吞掉。
     *
     * 调用点是节点的心跳请求：伪装目标的探测结果坏了，也不该让节点拿不到
     * 账户列表——那会把一次"面板说节点离线"变成"整条线路掉线"。
     */
    public function checkIfStale(Node $node): void
    {
        if (! $this->isStale($node)) {
            return;
        }

        try {
            $this->check($node);
        } catch (Throwable) {
            // 探测失败本身不是错误：结果会在下一个周期重试。
        }
    }
}

<?php

namespace App\Console\Commands;

use App\Models\Node;
use App\Services\NodeLatencyProbe;
use Illuminate\Console\Command;

/**
 * 测量面板到各节点的 TCP 握手耗时，写回节点行。
 *
 * 为什么要测：节点"在线"只说明它的 agent 还在上报，不代表面板连得上它；反过来
 * 一个节点慢到 900 ms，客户早就开始抱怨了，而面板上只有一个绿色的点。握手耗时
 * 是这两件事之间最便宜的一个信号。
 *
 * 两个刻意的设计：
 *
 * 1. **连不上也写 `latency_checked_at`**：这样「测过但连不上」和「从没测过」在
 *    后台是两件事，不会因为 `latency_ms` 恰好是 null 就混在一起。
 * 2. **永远返回 SUCCESS**：一个节点连不上是数据，不是这条任务的失败。真让它
 *    非零退出，cron 每天都会报错，运营者很快就不再看了。
 */
final class CheckNodeLatency extends Command
{
    protected $signature = 'panel:check-latency {--node= : 只测指定节点 ID} {--dry-run : 只测量，不写库}';

    protected $description = '测量面板到节点的 TCP 握手耗时，写回节点列表';

    public function handle(NodeLatencyProbe $probe): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $query = Node::query()->where('is_active', true);

        if ($this->option('node') !== null) {
            $query->whereKey((int) $this->option('node'));
        }

        $nodes = $query->orderBy('id')->get();

        if ($nodes->isEmpty()) {
            $this->info('没有需要测速的节点。');

            return self::SUCCESS;
        }

        $reachable = 0;

        foreach ($nodes as $node) {
            $host = (string) $node->host;
            // 探的是**对外**端口：NAT 后面 `port` 只在内网可达，测它永远超时。
            $port = $node->publicPort();

            $latency = $probe->measure($host, $port);

            $line = sprintf('#%d %s %s:%d', $node->id, (string) $node->name, $host, $port);

            if ($node->hasMappedPort()) {
                $line .= sprintf('（内网监听 %d）', (int) $node->port);
            }

            if ($latency === null) {
                $this->warn($line.' — 连不上');
            } else {
                $reachable++;
                $this->line($line.sprintf(' — %d ms', $latency));
            }

            if ($dryRun) {
                continue;
            }

            // 失败也落时间戳：null 只说明"这次连不上"，时间戳才说明"这次测过"。
            $node->forceFill([
                'latency_ms' => $latency,
                'latency_checked_at' => now(),
            ])->save();
        }

        $this->newLine();
        $this->line(sprintf(
            '%s：%d 个节点，%d 个可达，%d 个连不上。',
            $dryRun ? '[dry-run] 未写库' : '测速完成',
            $nodes->count(),
            $reachable,
            $nodes->count() - $reachable,
        ));

        return self::SUCCESS;
    }
}

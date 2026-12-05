<?php

namespace App\Console\Commands;

use App\Models\Node;
use App\Services\RealityProbe;
use App\Support\NodeProtocol;
use Illuminate\Console\Command;

/**
 * 定期探测 REALITY 节点的伪装目标。
 *
 * 伪装失效是**静默**的：目标站点换证书、关掉 TLS 1.3、或者干脆下线，面板这边
 * 一点异常都没有，只有客户端连不上。这条命令把结果写回节点行，后台的「伪装目标」
 * 一栏就能看出来。
 *
 * 探测只做一次 TLS 握手，不发任何 HTTP 请求。
 */
final class CheckRealityDest extends Command
{
    protected $signature = 'panel:check-reality {--node= : 只检查指定的节点 ID}';

    protected $description = '探测 REALITY 节点的伪装目标（TLS 1.3 + 证书是否覆盖 serverNames）';

    public function handle(RealityProbe $probe): int
    {
        $query = Node::query()->where('protocol', NodeProtocol::VLESS_REALITY);

        if ($this->option('node') !== null) {
            $query->whereKey((int) $this->option('node'));
        }

        $nodes = $query->orderBy('id')->get();

        if ($nodes->isEmpty()) {
            $this->info('没有需要检查的 REALITY 节点。');

            return self::SUCCESS;
        }

        $failed = 0;

        foreach ($nodes as $node) {
            $result = $probe->check((string) $node->reality_dest, $node->serverNames());

            $node->forceFill([
                'reality_checked_at' => now(),
                'reality_dest_ok' => $result['ok'],
                'reality_dest_detail' => mb_substr($result['detail'], 0, 190),
            ])->save();

            $line = sprintf('#%d %s（%s）', $node->id, $node->name, (string) $node->reality_dest);

            if ($result['ok']) {
                $this->line($line.' — 正常：'.$result['detail']);

                continue;
            }

            $failed++;
            $this->warn($line.' — 异常：'.$result['detail']);
        }

        $this->newLine();
        $this->line(sprintf('检查完成：%d 个节点，%d 个异常。', $nodes->count(), $failed));

        // 异常时返回非零，cron 才会把这件事报出来——静默的伪装失效最难发现。
        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}

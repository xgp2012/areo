<?php

namespace Tests\Unit;

use App\Services\NodeLatencyProbe;
use PHPUnit\Framework\TestCase;

/**
 * 握手耗时的测量逻辑。
 *
 * 真实 socket 在单测里跑不了（要网络、要一台真的在监听的机器），所以连接部分
 * 留了可注入的闭包：这里验证的是"参数校验和返回值怎么传"，那才是会出错的地方——
 * 比如一个空主机名不该让面板白等三秒超时。
 */
class NodeLatencyProbeTest extends TestCase
{
    public function test_a_successful_connection_returns_the_measured_latency(): void
    {
        $probe = new NodeLatencyProbe(1.0, static fn (): ?int => 42);

        $this->assertSame(42, $probe->measure('hk.example.com', 443));
    }

    /** 连不上就是 null，不拿 0 或 -1 冒充：0 ms 会被当成"快到不正常"。 */
    public function test_a_failed_connection_returns_null(): void
    {
        $probe = new NodeLatencyProbe(1.0, static fn (): ?int => null);

        $this->assertNull($probe->measure('hk.example.com', 443));
    }

    public function test_an_empty_host_is_rejected_without_connecting(): void
    {
        $called = false;

        $probe = new NodeLatencyProbe(1.0, function () use (&$called): ?int {
            $called = true;

            return 42;
        });

        $this->assertNull($probe->measure('   ', 443));
        $this->assertFalse($called, '空主机名不该发起任何连接。');
    }

    public function test_an_out_of_range_port_is_rejected_without_connecting(): void
    {
        $seen = [];

        $probe = new NodeLatencyProbe(1.0, function (string $host, int $port) use (&$seen): ?int {
            $seen[] = [$host, $port];

            return 42;
        });

        $this->assertNull($probe->measure('hk.example.com', 0));
        $this->assertNull($probe->measure('hk.example.com', 65536));
        $this->assertSame([], $seen, '端口不在 1..65535 时不该发起任何连接。');
    }
}

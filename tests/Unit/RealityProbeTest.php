<?php

namespace Tests\Unit;

use App\Services\RealityProbe;
use PHPUnit\Framework\TestCase;

/**
 * 伪装目标的探测逻辑。
 *
 * 真正的 TLS 握手在单测里跑不了（要外网、要真实证书），所以探测器的连接部分
 * 留了一个可注入的闭包：这里验证的是"拿到握手结果之后怎么判定"，那才是会出错
 * 的地方——比如目标只支持 TLS 1.2 时必须判失败。
 */
class RealityProbeTest extends TestCase
{
    public function test_a_tls_13_target_is_healthy(): void
    {
        $probe = $this->probeWith(['ok' => true, 'protocol' => 'TLSv1.3', 'error' => null]);

        $result = $probe->check('www.microsoft.com:443', ['www.microsoft.com']);

        $this->assertTrue($result['ok']);
        $this->assertStringContainsString('TLSv1.3', $result['detail']);
        $this->assertStringContainsString('www.microsoft.com', $result['detail']);
    }

    /**
     * REALITY 需要 TLS 1.3 的握手特征；目标只支持 1.2 时，流量看起来就不再像
     * 一次现代的浏览器访问，等于伪装自己掉了档次。
     */
    public function test_a_target_that_only_speaks_tls_12_is_unhealthy(): void
    {
        $probe = $this->probeWith(['ok' => true, 'protocol' => 'TLSv1.2', 'error' => null]);

        $result = $probe->check('old.example.com:443', ['old.example.com']);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('TLS 1.3', $result['detail']);
    }

    public function test_a_failed_handshake_is_reported_with_its_reason(): void
    {
        $probe = $this->probeWith([
            'ok' => false,
            'protocol' => null,
            'error' => 'certificate verify failed',
        ]);

        $result = $probe->check('www.microsoft.com:443', ['www.microsoft.com']);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('certificate verify failed', $result['detail']);
    }

    /**
     * serverNames 里的每个名字都会被当成客户端 SNI 发出去，所以只要有一个证书
     * 不覆盖，那部分客户端的伪装就是坏的——不能因为另一个名字通了就算整体正常。
     */
    public function test_every_server_name_must_pass(): void
    {
        $probe = $this->probeWith([
            'ok' => false,
            'protocol' => null,
            'error' => '证书不匹配',
        ]);

        $result = $probe->check('www.microsoft.com:443', ['www.microsoft.com', 'example.org']);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('example.org', $result['detail']);
    }

    /** 目标没写端口时按 443 连，而不是把整串当成主机名。 */
    public function test_a_destination_without_a_port_defaults_to_443(): void
    {
        $seen = [];

        $probe = new RealityProbe(1.0, function (string $host, int $port, string $name) use (&$seen): array {
            $seen[] = [$host, $port, $name];

            return ['ok' => true, 'protocol' => 'TLSv1.3', 'error' => null];
        });

        $probe->check('www.microsoft.com', ['www.microsoft.com']);

        $this->assertSame([['www.microsoft.com', 443, 'www.microsoft.com']], $seen);
    }

    public function test_an_empty_destination_is_rejected_without_connecting(): void
    {
        $called = false;

        $probe = new RealityProbe(1.0, function () use (&$called): array {
            $called = true;

            return ['ok' => true, 'protocol' => 'TLSv1.3', 'error' => null];
        });

        $result = $probe->check('', []);

        $this->assertFalse($result['ok']);
        $this->assertFalse($called, '空目标不该发起任何连接。');
    }

    /**
     * @param  array{ok:bool, protocol:?string, error:?string}  $answer
     */
    private function probeWith(array $answer): RealityProbe
    {
        return new RealityProbe(1.0, static fn (): array => $answer);
    }
}

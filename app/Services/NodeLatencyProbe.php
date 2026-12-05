<?php

namespace App\Services;

use Closure;

/**
 * 测一次「面板 → 节点」的往返耗时。
 *
 * 为什么只测 TCP 握手、不发 HTTP 请求：节点上跑的是 xray，它根本没有 HTTP
 * 服务端口可以应答——面板连一个 `GET /` 都没处发。而握手成功已经回答了运营者
 * 真正关心的两件事：这台机器还活着，且面板到它的链路是通的。再多的探测既拿不到
 * 新信息，又要在节点上多开一个面，不划算。
 *
 * 真实 socket 藏在可注入的闭包后面，单测因此不需要网络。
 */
final class NodeLatencyProbe
{
    /**
     * @param  Closure(string, int):?int|null  $connector  测试缝：替换真实 socket，返回毫秒或 null
     */
    public function __construct(
        private readonly float $timeout = 3.0,
        private readonly ?Closure $connector = null,
    ) {}

    /** 返回毫秒数；连不上返回 null。 */
    public function measure(string $host, int $port): ?int
    {
        $host = trim($host);

        // 参数不合法就别浪费一次超时：这既不是"节点慢"，也不该被记成"连不上"。
        if ($host === '' || $port < 1 || $port > 65535) {
            return null;
        }

        if ($this->connector !== null) {
            return ($this->connector)($host, $port);
        }

        $errorNumber = 0;
        $errorString = '';

        $started = microtime(true);

        // 目标端口可能压根没在监听，PHP 会为此抛一堆 warning；失败由返回值表达。
        $socket = @stream_socket_client(
            sprintf('tcp://%s:%d', $host, $port),
            $errorNumber,
            $errorString,
            $this->timeout,
        );

        if ($socket === false) {
            return null;
        }

        $elapsed = microtime(true) - $started;

        // 立刻关掉：这里量的是建连，不是连接能撑多久；留着只会占节点的连接数。
        fclose($socket);

        return (int) round($elapsed * 1000);
    }
}

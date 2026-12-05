<?php

namespace App\Services;

use Closure;

/**
 * Checks whether a REALITY node's disguise target still holds up.
 *
 * REALITY answers a probe it cannot authenticate by proxying it to the real
 * site named in `dest`. That only looks innocent while the site is reachable,
 * speaks TLS 1.3 and presents a certificate covering the SNI we send. When any
 * of that stops being true the disguise quietly becomes a fingerprint, and the
 * panel has no way to notice on its own — which is why this probe exists.
 *
 * Deliberately a handshake and nothing else: no HTTP request, no payload, so a
 * probe costs the target one TLS connection and leaves no trace worth blocking.
 */
final class RealityProbe
{
    /**
     * @param  Closure(string, int, string):array{ok:bool, protocol:?string, error:?string}|null  $connector
     *                                                                                                        test seam: replaces the real socket, so the command can be tested without network
     */
    public function __construct(
        private readonly float $timeout = 5.0,
        private readonly ?Closure $connector = null,
    ) {}

    /**
     * @param  list<string>  $serverNames
     * @return array{ok:bool, detail:string}
     */
    public function check(string $dest, array $serverNames): array
    {
        [$host, $port] = $this->splitDest($dest);

        if ($host === '') {
            return ['ok' => false, 'detail' => '伪装目标为空，请填写 host:port。'];
        }

        $names = $serverNames === [] ? [$host] : $serverNames;
        $failures = [];

        // Every name has to pass: REALITY hands each one to the client as its
        // SNI, so a name the certificate does not cover is a broken disguise
        // even while the others work.
        foreach ($names as $name) {
            $result = $this->handshake($host, $port, $name);

            if (! $result['ok']) {
                $failures[] = $name.'：'.$result['error'];

                continue;
            }

            if (! str_contains((string) $result['protocol'], '1.3')) {
                $failures[] = $name.'：目标只协商到 '.$result['protocol'].'，REALITY 需要 TLS 1.3';

                continue;
            }

            return [
                'ok' => true,
                'detail' => sprintf('%s · 证书覆盖 %s', (string) $result['protocol'], $name),
            ];
        }

        return ['ok' => false, 'detail' => mb_substr(implode('；', $failures), 0, 180)];
    }

    /**
     * One TLS handshake against the target.
     *
     * `verify_peer_name` is what proves the certificate covers the SNI, so a
     * successful connection already means the disguise is plausible.
     *
     * @return array{ok:bool, protocol:?string, error:?string}
     */
    protected function handshake(string $host, int $port, string $serverName): array
    {
        if ($this->connector !== null) {
            return ($this->connector)($host, $port, $serverName);
        }

        $context = stream_context_create([
            'ssl' => [
                'peer_name' => $serverName,
                'SNI_enabled' => true,
                'verify_peer' => true,
                'verify_peer_name' => true,
                'capture_peer_cert' => true,
                // 只发 TLS 1.3 的 ClientHello：目标若只支持 1.2，握手直接失败，
                // 这正是我们要知道的答案。
                'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ],
        ]);

        $errorNumber = 0;
        $errorString = '';

        $socket = @stream_socket_client(
            sprintf('ssl://%s:%d', $host, $port),
            $errorNumber,
            $errorString,
            $this->timeout,
            STREAM_CLIENT_CONNECT,
            $context,
        );

        if ($socket === false) {
            return [
                'ok' => false,
                'protocol' => null,
                'error' => $errorString !== '' ? $errorString : '连接失败',
            ];
        }

        $meta = stream_get_meta_data($socket);
        fclose($socket);

        $protocol = $meta['crypto']['protocol'] ?? null;

        return [
            'ok' => $protocol !== null,
            'protocol' => is_string($protocol) ? $protocol : null,
            'error' => $protocol === null ? '未协商出 TLS' : null,
        ];
    }

    /** @return array{0:string, 1:int} */
    private function splitDest(string $dest): array
    {
        $dest = trim($dest);

        if ($dest === '') {
            return ['', 443];
        }

        if (! str_contains($dest, ':')) {
            return [$dest, 443];
        }

        $position = (int) strrpos($dest, ':');

        return [
            trim(substr($dest, 0, $position)),
            (int) substr($dest, $position + 1) ?: 443,
        ];
    }
}

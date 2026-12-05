<?php

namespace App\Services;

use App\Models\Node;

/**
 * Builds the Xray configuration a node should run.
 *
 * Lives on the panel rather than in the shell agent so it can be tested: the
 * agent only writes the file it is handed and restarts the service. Getting
 * this wrong on a node is expensive to debug, and a shell heredoc cannot be
 * unit tested.
 *
 * `stats` + `policy.levels.0.statsUser*` are what make per-account counters
 * available; without them `statsquery` returns totals only and every account
 * on the node would report zero.
 */
final class NodeConfigBuilder
{
    /** Loopback port the agent queries for counters. */
    private const API_PORT = 10085;

    public function apiAddress(): string
    {
        return '127.0.0.1:'.self::API_PORT;
    }

    /**
     * @param  list<array{uuid:string,secret:string,email:string}>  $users
     * @return array<string, mixed>
     */
    public function build(Node $node, array $users): array
    {
        return [
            'log' => ['loglevel' => 'warning'],
            // `(object)` so the key encodes as `{}` — an empty PHP array would
            // become `[]` and Xray rejects that.
            'stats' => (object) [],
            'api' => ['tag' => 'api', 'services' => ['StatsService']],
            'policy' => [
                // `(object)` keeps "0" as an object key; a PHP int key would
                // encode as a list and Xray would see no policy level at all.
                'levels' => (object) ['0' => [
                    'statsUserUplink' => true,
                    'statsUserDownlink' => true,
                ]],
                'system' => [
                    'statsInboundUplink' => true,
                    'statsInboundDownlink' => true,
                ],
            ],
            'inbounds' => [
                [
                    'tag' => 'api',
                    'listen' => '127.0.0.1',
                    'port' => self::API_PORT,
                    'protocol' => 'dokodemo-door',
                    'settings' => ['address' => '127.0.0.1'],
                ],
                [
                    'tag' => 'ss-in',
                    'listen' => '0.0.0.0',
                    'port' => (int) $node->port,
                    'protocol' => 'shadowsocks',
                    'settings' => [
                        'method' => $node->method,
                        'network' => 'tcp,udp',
                        // The account uuid is the stats key, which is how the
                        // traffic report finds the account to bill.
                        'clients' => array_map(static fn (array $user): array => [
                            'password' => $user['secret'],
                            'email' => $user['uuid'],
                        ], $users),
                    ],
                ],
            ],
            'outbounds' => [
                ['protocol' => 'freedom', 'tag' => 'direct'],
            ],
        ];
    }
}

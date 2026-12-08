<?php

namespace App\Services;

use App\Models\Node;
use App\Models\User;
use App\Support\NodeKernel;
use Illuminate\Support\Facades\DB;

/**
 * Everything a node needs to run: the account list, the Xray config it should
 * be running, and a revision the agent compares to decide whether a reload is
 * needed.
 *
 * Only accounts that can actually connect are handed out. Provisioning a
 * suspended or exhausted account would put it on the wire where the panel can
 * no longer stop it.
 */
final class NodeUserDirectory
{
    /** Keeps the `whereIn` below a sane number of bound parameters. */
    private const CHUNK = 500;

    public function __construct(private readonly NodeConfigBuilder $configBuilder) {}

    /**
     * @return array{
     *     revision:string,
     *     accounts:int,
     *     xray_api:string,
     *     incremental:bool,
     *     limits:array{connections:int,mbps:int},
     *     users:list<array{uuid:string,email:string}>,
     *     xray_config:array<string, mixed>
     * }
     */
    public function payload(Node $node): array
    {
        $users = $this->eligibleUsers($node);
        /*
         * 增量增删用户只有 Xray 有（`HandlerService`）。sing-box 的 `v2ray_api`
         * 是只读的统计接口，改用户只能整份配置 + 重启——所以这里直接关掉，
         * 别让 agent 拿着一个不存在的服务名去试。
         */
        $incremental = (bool) config('panel.node.incremental_users', false)
            && NodeKernel::normalize($node->kernel) === NodeKernel::XRAY;

        $config = $this->configBuilder->build($node, $users, $incremental);

        /*
         * 节点级、按源 IP 的整形上限（nftables），0 = 不限。
         *
         * 它不是 Xray 配置的一部分，却必须进 revision：否则只改这两个值时
         * 配置没变、节点永远拿 304，规则就永远不会更新。
         */
        $limits = [
            'connections' => max(0, (int) config('panel.node.limit_connections', 0)),
            'mbps' => max(0, (int) config('panel.node.limit_mbps', 0)),
        ];

        /*
         * The revision covers the whole config, not just the account list, so
         * changing a node's port or cipher also triggers a reload on the node.
         */
        $revision = sha1(json_encode([$config, $limits], JSON_THROW_ON_ERROR));

        return [
            'revision' => $revision,
            'accounts' => count($users),
            'xray_api' => $this->configBuilder->apiAddress(),
            // agent 用它决定要不要走 `xray api adu/rmu` 的增量路径（默认关）。
            'incremental' => $incremental,
            'limits' => $limits,
            // Kept for operators: "why is this account not on the node?" is
            // answered here without decoding the config.
            'users' => array_map(static fn (array $user): array => [
                'uuid' => $user['uuid'],
                'email' => $user['email'],
            ], $users),
            'xray_config' => $config,
        ];
    }

    /**
     * @return list<array{uuid:string,secret:string,email:string}>
     */
    private function eligibleUsers(Node $node): array
    {
        /*
         * 节点用满流量上限后不再下发任何账户：这是"停机"真正落地的地方。
         * 只从订阅链接里摘掉不够——已经连上的客户端不会自己断开，而节点拿到
         * 空账户列表并重载配置之后，它们就会被断开。
         */
        if ($node->isOverCap()) {
            return [];
        }

        $planIds = $node->plans()->pluck('plans.id')->all();

        $users = User::query()
            ->where('is_active', true)
            ->whereNotNull('expired_at')
            ->where('expired_at', '>', now())
            ->whereColumn('traffic_used', '<', 'traffic_limit')
            ->get(['id', 'uuid', 'secret', 'email']);

        if ($planIds !== []) {
            $planOf = $this->activePlanIds($users->pluck('id')->all());

            $users = $users->filter(
                fn (User $user) => in_array($planOf[$user->id] ?? null, $planIds, true),
            );
        }

        // Sorted so the revision only changes when the set does, not when the
        // database happens to return rows in a different order.
        return $users
            ->sortBy('uuid')
            ->values()
            ->map(fn (User $user): array => [
                'uuid' => (string) $user->uuid,
                'secret' => (string) $user->secret,
                'email' => (string) $user->email,
            ])
            ->all();
    }

    /**
     * Latest still-valid paid order per account, as `user id => plan id`.
     *
     * @param  list<int>  $userIds
     * @return array<int, int|null>
     */
    private function activePlanIds(array $userIds): array
    {
        $map = [];

        foreach (array_chunk($userIds, self::CHUNK) as $chunk) {
            $rows = DB::table('subscriptions')
                ->select('user_id', 'plan_id')
                ->whereIn('user_id', $chunk)
                ->where('status', 'paid')
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->orderByDesc('id')
                ->get();

            foreach ($rows as $row) {
                // Ordered newest first, so the first row seen is the current one.
                $map[$row->user_id] ??= $row->plan_id;
            }
        }

        return $map;
    }
}

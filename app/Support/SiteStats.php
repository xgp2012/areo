<?php

namespace App\Support;

use App\Models\Announcement;
use App\Models\Node;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\TrafficLog;
use App\Models\User;

/**
 * Single source of truth for public-facing figures.
 *
 * Every value here is computed from the database at request time: no hard-coded
 * marketing numbers, no cached "social proof". If the panel has no data, these
 * return honest zeros instead of inventing something.
 */
final class SiteStats
{
    /** @return array<string, mixed> */
    public static function summary(): array
    {
        $nodes = Node::query()->active()->get(['group', 'country_code', 'load']);

        $totalTraffic = (int) TrafficLog::query()
            ->selectRaw('COALESCE(SUM(upload + download), 0) as total')
            ->value('total');

        return [
            'total_users' => User::query()->count(),
            'active_users' => User::query()->where('is_active', true)->count(),
            'active_subscribers' => self::activeSubscribers(),
            'nodes_total' => $nodes->count(),
            'groups_total' => $nodes->pluck('group')->unique()->count(),
            'countries_total' => $nodes->pluck('country_code')->unique()->count(),
            'avg_load' => (int) round($nodes->avg('load') ?? 0),
            'traffic_total' => Format::bytes($totalTraffic),
            'traffic_total_raw' => $totalTraffic,
            'plans_total' => Plan::query()->active()->count(),
            'paid_orders' => Subscription::query()->where('status', 'paid')->count(),
            'announcements_total' => Announcement::query()->visible()->count(),
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    /**
     * Accounts that are currently entitled to connect.
     *
     * Mirrors User::canConnect() exactly: enabled, not expired, and with
     * traffic left. `traffic_limit = 0` is *not* "unlimited" here — it is the
     * state of an account that has never bought a plan, and canConnect() says
     * those cannot connect. Counting them made the landing page advertise
     * accounts that cannot actually connect.
     */
    public static function activeSubscribers(): int
    {
        return User::query()
            ->where('is_active', true)
            ->where('expired_at', '>', now())
            ->whereColumn('traffic_used', '<', 'traffic_limit')
            ->count();
    }
}

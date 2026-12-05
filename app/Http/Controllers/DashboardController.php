<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\Node;
use App\Models\TrafficLog;
use App\Models\User;
use App\Services\SubscriptionLinkBuilder;
use App\Support\Format;
use App\Support\QuotaPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request, SubscriptionLinkBuilder $builder): Response
    {
        $user = $request->user();

        // 配额到点就恢复：打开控制台时也该看到恢复后的额度，不必等客户端轮询。
        QuotaPeriod::resetIfDue($user);

        $nodes = $builder->nodes($user);

        // `recorded_on` holds a calendar date, so "today" is the operator's
        // local day rather than the UTC one.
        $today = now()->setTimezone(config('app.display_timezone'))->startOfDay();

        /*
         * One row per account × node × day, so the aggregate belongs in SQL.
         * The page used to hydrate every row of the last 30 days and sum it in
         * PHP; the totals it needs are the per-day sums and the two column
         * totals, all of which the database returns in a single row set.
         *
         * `DATE()` normalises both storages: MySQL keeps a DATE as `Y-m-d`,
         * SQLite keeps the `Y-m-d 00:00:00` string the `date` cast writes.
         */
        $logs = TrafficLog::query()
            ->where('user_id', $user->id)
            ->where('recorded_on', '>=', $today->copy()->subDays(29)->toDateString())
            ->selectRaw('DATE(recorded_on) as day, SUM(upload) as upload, SUM(download) as download')
            ->groupBy(DB::raw('DATE(recorded_on)'))
            ->get();

        // Several nodes report per user per day, so a day is the *sum* of its
        // rows — keying by date kept only the last one and undercounted.
        $byDay = $logs->mapWithKeys(
            fn ($row) => [$row->day => (int) $row->upload + (int) $row->download],
        );

        $series = collect(range(29, 0))->map(function (int $ago) use ($today, $byDay) {
            $date = $today->copy()->subDays($ago);

            return [
                'date' => $date->format('m-d'),
                'total' => $byDay->get($date->toDateString(), 0),
            ];
        });

        return Inertia::render('Dashboard', [
            'account' => [
                'name' => $user->displayName(),
                'email' => $user->email,
                'balance' => Format::money($user->balance),
                // Same window as the rest of the console: a plan the account has
                // already lost is not "current" any more.
                'plan' => $user->activePlanName() ?? '未订阅',
                'expires_at' => Format::date($user->expired_at),
                'days_left' => $user->daysLeft(),
                'traffic_used' => Format::bytes($user->traffic_used),
                'traffic_limit' => Format::bytes($user->traffic_limit),
                'traffic_percent' => $user->trafficPercent(),
                'traffic_remaining' => Format::bytes($user->trafficRemaining()),
                'can_connect' => $user->canConnect(),
                'uuid' => $user->uuid,
                'port' => $user->port,
                'method' => $user->method,
                'invite_code' => $user->invite_code,
                'referred_by' => $user->referrer?->displayName(),
                'invited_count' => User::query()->where('referred_by', $user->id)->count(),
            ],
            'subscriptionUrl' => $builder->url($user),
            'clientSnippet' => $builder->clientSnippet($user),
            'nodes' => $nodes,
            'series' => $series,
            'announcements' => Announcement::query()->visible()->ordered()->limit(4)->get(['id', 'title', 'body', 'level', 'published_at']),
            'usage' => [
                'upload' => Format::bytes((int) $logs->sum('upload')),
                'download' => Format::bytes((int) $logs->sum('download')),
                'nodes_online' => Node::query()->active()->count(),
            ],
        ]);
    }
}

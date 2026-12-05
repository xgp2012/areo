<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\Node;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Ticket;
use App\Models\TrafficLog;
use App\Models\User;
use App\Support\Format;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        // Calendar buckets ("today", "this month") belong to the operator's
        // timezone; anything compared against a stored timestamp is converted
        // back to UTC, because that is how every timestamp is written.
        $timezone = config('app.display_timezone');
        $today = now()->setTimezone($timezone)->startOfDay();
        $monthStart = $today->copy()->startOfMonth();

        $revenue = Subscription::query()->where('status', 'paid')->sum('amount');
        $monthRevenue = Subscription::query()
            ->where('status', 'paid')
            ->where('paid_at', '>=', $monthStart->copy()->setTimezone('UTC'))
            ->sum('amount');

        // The `date` cast is written as "Y-m-d 00:00:00", so match the whole
        // day instead of the bare date — the bare date never matches on SQLite.
        $trafficToday = TrafficLog::query()
            ->where('recorded_on', '>=', $today->toDateString())
            ->where('recorded_on', '<', $today->copy()->addDay()->toDateString())
            ->sum(DB::raw('upload + download'));

        $start = $today->copy()->subDays(13);

        /*
         * Summed in SQL, not in PHP. Every account × node × day is its own row,
         * so the old `get()` hydrated the whole 14-day traffic table — a few
         * thousand models on a 40-account panel and the dominant cost of this
         * page. `DATE()` normalises both storages of the column: MySQL keeps a
         * DATE as `Y-m-d`, SQLite keeps the `Y-m-d 00:00:00` string the `date`
         * cast writes.
         */
        $trafficByDay = TrafficLog::query()
            ->where('recorded_on', '>=', $start->toDateString())
            ->selectRaw('DATE(recorded_on) as day, SUM(upload + download) as total')
            ->groupBy(DB::raw('DATE(recorded_on)'))
            ->pluck('total', 'day');

        /*
         * Bucketed in PHP because the bucket boundary is the operator's local
         * midnight: shifting a UTC timestamp in SQL is either SQLite-only or
         * needs MySQL's timezone tables loaded.
         *
         * The rows are read with the query builder rather than through the
         * model, though. Two columns do not need Eloquent: hydrating ~240
         * Subscription models cost four times what the query itself did, and
         * the per-row Carbon conversion another three times on top of that.
         */
        $revenueByDay = DB::table('subscriptions')
            ->where('status', 'paid')
            ->where('paid_at', '>=', $start->copy()->setTimezone('UTC'))
            ->get(['paid_at', 'amount'])
            ->groupBy(fn ($row) => Carbon::parse($row->paid_at, 'UTC')->setTimezone($timezone)->toDateString())
            ->map(fn ($rows) => (float) $rows->sum('amount'));

        $series = collect(range(13, 0))->map(function (int $ago) use ($today, $trafficByDay, $revenueByDay) {
            $date = $today->copy()->subDays($ago);

            return [
                'date' => $date->format('m-d'),
                // The aggregate comes back as a numeric string from PDO; the
                // chart compares against integers.
                'traffic' => (int) $trafficByDay->get($date->toDateString(), 0),
                'revenue' => $revenueByDay->get($date->toDateString(), 0.0),
            ];
        });

        return Inertia::render('Admin/Dashboard', [
            'stats' => [
                'users' => User::query()->count(),
                'active_users' => User::query()->where('is_active', true)->where('expired_at', '>', now())->count(),
                'nodes' => Node::query()->count(),
                'nodes_online' => Node::query()->where('is_active', true)->count(),
                'plans' => Plan::query()->where('is_active', true)->count(),
                'revenue' => Format::money($revenue),
                'month_revenue' => Format::money($monthRevenue),
                'traffic_today' => Format::bytes((int) $trafficToday),
                'open_tickets' => Ticket::query()->where('status', 'open')->count(),
                'pending_orders' => Subscription::query()->where('status', 'pending')->count(),
            ],
            'series' => $series,
            'recentUsers' => User::query()->latest()->limit(6)->get(['id', 'name', 'email', 'created_at', 'is_active'])->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->displayName(),
                'email' => $u->email,
                'is_active' => $u->is_active,
                'created_at' => Format::dateTime($u->created_at),
            ]),
            'recentOrders' => Subscription::query()->with('user:id,name,nickname')->latest()->limit(6)->get()->map(fn (Subscription $s) => [
                'order_no' => $s->order_no,
                'user' => $s->user?->displayName() ?? '—',
                'plan_name' => $s->plan_name,
                'amount' => Format::money($s->amount),
                'status' => $s->status,
                'created_at' => Format::dateTime($s->created_at),
            ]),
            'nodes' => Node::query()->ordered()->get()->map(fn (Node $n) => [
                'id' => $n->id,
                'name' => $n->name,
                'group' => $n->group,
                'host' => $n->host,
                'port' => $n->port,
                'load' => $n->load,
                'is_active' => $n->is_active,
                'health' => $n->health(),
            ]),
            'announcements' => Announcement::query()->latest()->limit(5)->get(['id', 'title', 'level', 'is_published', 'created_at']),
        ]);
    }
}

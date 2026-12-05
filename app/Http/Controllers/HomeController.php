<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\Node;
use App\Models\Plan;
use App\Models\Subscription;
use App\Support\SiteStats;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

class HomeController extends Controller
{
    public function __invoke(): Response
    {
        return Inertia::render('Home', [
            'plans' => $this->plans(),
            'nodes' => Node::query()
                ->active()
                ->ordered()
                ->get(['id', 'name', 'group', 'country_code', 'load', 'rate']),
            'announcements' => Announcement::query()->visible()->ordered()->limit(3)->get(['id', 'title', 'body', 'level', 'published_at']),
            'stats' => SiteStats::summary(),
        ]);
    }

    /**
     * Active plans, each annotated with how many paid orders it actually has so
     * the landing page never claims popularity that the data does not support.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function plans()
    {
        $orderCounts = Subscription::query()
            ->where('status', 'paid')
            ->whereNotNull('plan_id')
            ->selectRaw('plan_id, COUNT(*) as total')
            ->groupBy('plan_id')
            ->pluck('total', 'plan_id');

        return Plan::query()->active()->ordered()->get()->map(fn (Plan $plan) => [
            'id' => $plan->id,
            'name' => $plan->name,
            'slug' => $plan->slug,
            'tagline' => $plan->tagline,
            'price' => (float) $plan->price,
            'traffic_gb' => $plan->traffic_gb,
            'duration_days' => $plan->duration_days,
            'device_limit' => $plan->device_limit,
            'speed_limit_mbps' => $plan->speed_limit_mbps,
            'is_featured' => (bool) $plan->is_featured,
            // Real sales figure, not a marketing label.
            'subscribers' => (int) ($orderCounts[$plan->id] ?? 0),
        ]);
    }
}

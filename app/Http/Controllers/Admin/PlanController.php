<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Node;
use App\Models\Plan;
use App\Support\Format;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PlanController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Admin/Plans/Index', [
            'plans' => Plan::query()->with('nodes:id,name,group')->ordered()->get()->map(fn (Plan $plan) => [
                'id' => $plan->id,
                'name' => $plan->name,
                'slug' => $plan->slug,
                'tagline' => $plan->tagline,
                'price' => (float) $plan->price,
                'price_label' => Format::money($plan->price),
                'traffic_gb' => $plan->traffic_gb,
                'duration_days' => $plan->duration_days,
                // 每 N 天恢复一次配额（0 = 不恢复），见 §10.15。
                'quota_reset_days' => $plan->quota_reset_days,
                'device_limit' => $plan->device_limit,
                'speed_limit_mbps' => $plan->speed_limit_mbps,
                'is_active' => $plan->is_active,
                'is_featured' => $plan->is_featured,
                'sort' => $plan->sort,
                'node_ids' => $plan->nodes->pluck('id')->values()->all(),
            ]),
            // Everything selectable, including disabled nodes: an operator may
            // scope a plan to a line they have not switched on yet.
            'nodes' => Node::query()->ordered()->get(['id', 'name', 'group', 'is_active'])->map(fn (Node $node) => [
                'id' => $node->id,
                'name' => $node->name,
                'group' => $node->group,
                'is_active' => $node->is_active,
            ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $nodeIds = $this->nodeIds($data);

        $plan = Plan::create($data);
        $plan->nodes()->sync($nodeIds);

        return back()->with('success', '套餐已创建。');
    }

    public function update(Request $request, Plan $plan): RedirectResponse
    {
        $data = $this->validated($request, $plan);
        $nodeIds = $this->nodeIds($data);

        $plan->update($data);
        $plan->nodes()->sync($nodeIds);

        return back()->with('success', '套餐已更新。');
    }

    public function destroy(Plan $plan): RedirectResponse
    {
        $plan->delete();

        return back()->with('success', '套餐已删除。');
    }

    /** Pull `node_ids` out of the payload so it never reaches Plan::create(). */
    private function nodeIds(array &$data): array
    {
        $ids = $data['node_ids'] ?? [];
        unset($data['node_ids']);

        return array_map('intval', $ids);
    }

    private function validated(Request $request, ?Plan $plan = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:64'],
            // `plans.slug` is a unique column: without this rule a duplicate
            // slug surfaced as a 500 instead of a field error.
            'slug' => ['required', 'string', 'max:64', 'alpha_dash', Rule::unique('plans', 'slug')->ignore($plan)],
            'tagline' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            // `plans.price` is decimal(10,2): without the ceiling MySQL
            // rejected the row with an out-of-range error (a 500) instead of
            // returning a field error.
            'price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'traffic_gb' => ['required', 'integer', 'min:1', 'max:1000000'],
            'duration_days' => ['required', 'integer', 'min:1', 'max:3650'],
            // 0 = 不恢复；上限一年，超过就是填错了。
            'quota_reset_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'device_limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'speed_limit_mbps' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'is_active' => ['required', 'boolean'],
            'is_featured' => ['required', 'boolean'],
            'sort' => ['nullable', 'integer', 'min:0'],
            // An empty list is meaningful: it means "not scoped", which the
            // subscription treats as every active node.
            'node_ids' => ['nullable', 'array'],
            'node_ids.*' => ['integer', 'exists:nodes,id'],
        ]);
    }
}

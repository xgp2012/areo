<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Plan extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'tagline',
        'description',
        'price',
        'traffic_gb',
        'duration_days',
        // 每 N 天恢复一次配额（0 = 不重置），见 §10.15。
        'quota_reset_days',
        'device_limit',
        'speed_limit_mbps',
        'is_active',
        'is_featured',
        'sort',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'traffic_gb' => 'integer',
        'duration_days' => 'integer',
        'quota_reset_days' => 'integer',
        'device_limit' => 'integer',
        'speed_limit_mbps' => 'integer',
        'is_active' => 'boolean',
        'is_featured' => 'boolean',
        'sort' => 'integer',
    ];

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        // Price alone is not a total order: plans that cost the same came back
        // in whatever order the engine felt like, so the list could shuffle
        // between requests.
        return $query->orderBy('price')->orderBy('sort')->orderBy('id');
    }

    /**
     * Lines this plan is allowed to use.
     *
     * An empty set is not "no access" — it means the plan was never scoped, so
     * the subscription falls back to every active node.
     */
    public function nodes(): BelongsToMany
    {
        return $this->belongsToMany(Node::class, 'node_plan');
    }
}

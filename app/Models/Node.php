<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

class Node extends Model
{
    protected $fillable = [
        'name',
        'group',
        'country_code',
        'host',
        'port',
        'method',
        'protocol',
        'password',
        'plugin',
        'plugin_opts',
        'rate',
        'load',
        'traffic_cap_gb',
        'is_active',
        'last_seen_at',
        'sort',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'port' => 'integer',
        'rate' => 'integer',
        'load' => 'integer',
        'traffic_cap_gb' => 'integer',
        'sort' => 'integer',
        'last_seen_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $node) {
            $node->password ??= Str::random(40);
        });
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Plans this line is sold with.
     *
     * Empty means "not assigned yet", and the subscription endpoint falls back
     * to every active node for such a node rather than hiding it from everyone.
     */
    public function plans(): BelongsToMany
    {
        return $this->belongsToMany(Plan::class, 'node_plan');
    }

    /**
     * Fresh enough to count as online.
     *
     * The agent polls its user list every 60 seconds, so three missed polls
     * (or one long outage) is the threshold before the panel stops believing
     * the node is alive.
     */
    public function isOnline(): bool
    {
        return $this->last_seen_at !== null && $this->last_seen_at->gt(now()->subMinutes(3));
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort')->orderBy('id');
    }

    /** Colour-coded health used in the UI. */
    public function health(): string
    {
        return match (true) {
            $this->load >= 85 => 'critical',
            $this->load >= 60 => 'busy',
            default => 'healthy',
        };
    }
}

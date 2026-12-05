<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A single-use credential for installing a node from the admin screen.
 *
 * The row carries the metadata the operator typed, so the node can create
 * itself on first contact instead of the operator transcribing an IP.
 */
class NodeProvisionToken extends Model
{
    protected $fillable = [
        'token',
        'name',
        'group',
        'country_code',
        'port',
        'method',
        'created_by',
        'node_id',
        'expires_at',
        'used_at',
    ];

    protected $hidden = [
        'token',
    ];

    protected $casts = [
        'port' => 'integer',
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
    ];

    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeUnused(Builder $query): Builder
    {
        return $query->whereNull('used_at');
    }

    /**
     * Whether this token can still install a node.
     *
     * Both halves matter: an unused token that expired hours ago would let a
     * leaked command from last week register a rogue node today.
     */
    public function isUsable(): bool
    {
        return $this->used_at === null && $this->expires_at->isFuture();
    }
}

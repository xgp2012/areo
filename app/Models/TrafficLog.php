<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrafficLog extends Model
{
    protected $fillable = [
        'user_id',
        'node_id',
        'upload',
        'download',
        'recorded_on',
    ];

    protected $casts = [
        'upload' => 'integer',
        'download' => 'integer',
        'recorded_on' => 'date',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }

    public function total(): int
    {
        return $this->upload + $this->download;
    }
}

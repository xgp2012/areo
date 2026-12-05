<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 一次上报的回执，用来识别重放。
 *
 * 只在带了 `report_id` 的上报里产生；老 agent 不带 id 时仍然照常计量
 * （向后兼容），只是没有重放保护。
 */
class TrafficReportReceipt extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'node_id',
        'report_id',
        'bytes',
        'accounts',
    ];

    protected $casts = [
        'bytes' => 'integer',
        'accounts' => 'integer',
        'created_at' => 'datetime',
    ];

    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }
}

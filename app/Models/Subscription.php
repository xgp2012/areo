<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Subscription extends Model
{
    protected $fillable = [
        'order_no',
        'user_id',
        'plan_id',
        'plan_name',
        'amount',
        'traffic_gb',
        'duration_days',
        'status',
        'payment_method',
        'paid_at',
        'refunded_at',
        'refund_amount',
        'referral_rewarded_at',
        'referral_reward',
        'starts_at',
        'expires_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'traffic_gb' => 'integer',
        'duration_days' => 'integer',
        'paid_at' => 'datetime',
        'refunded_at' => 'datetime',
        'refund_amount' => 'decimal:2',
        'referral_rewarded_at' => 'datetime',
        'referral_reward' => 'decimal:2',
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    /** Orders are addressed by their public order number in URLs. */
    public function getRouteKeyName(): string
    {
        return 'order_no';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function isPaid(): bool
    {
        return $this->status === 'paid';
    }

    public function isRefunded(): bool
    {
        return $this->refunded_at !== null;
    }

    /** 只有付过钱、且没退过的订单可以退款。 */
    public function isRefundable(): bool
    {
        return $this->status === 'paid' && ! $this->isRefunded() && (float) $this->amount > 0;
    }
}

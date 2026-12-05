<?php

namespace App\Models;

use App\Mail\ResetPasswordMail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'nickname',
        'email',
        'password',
        'is_admin',
        'is_active',
        'balance',
        'traffic_used',
        'traffic_limit',
        'traffic_reset_at',
        // 配额恢复周期（快照自套餐，0 = 不恢复），见 App\Support\QuotaPeriod。
        'quota_reset_days',
        'uuid',
        'port',
        'method',
        'protocol',
        'secret',
        'sub_token',
        'expired_at',
        'last_login_at',
        'last_login_ip',
        // 提醒标记：本期是否已经发过到期 / 流量提醒（续费时被 PlanActivation 清空）。
        'expiry_notified_at',
        'quota_notified_at',
        'invite_code',
        'referred_by',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'is_active' => 'boolean',
            'balance' => 'decimal:2',
            'traffic_used' => 'integer',
            'traffic_limit' => 'integer',
            'traffic_reset_at' => 'datetime',
            'quota_reset_days' => 'integer',
            'expired_at' => 'datetime',
            'last_login_at' => 'datetime',
            'expiry_notified_at' => 'datetime',
            'quota_notified_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $user) {
            $user->uuid ??= (string) Str::uuid();
            $user->secret ??= Str::random(32);
            $user->sub_token ??= Str::random(32);
            $user->invite_code ??= strtoupper(Str::random(8));
        });
    }

    /* --------------------------------------------------------------------- */
    /* Relations */
    /* --------------------------------------------------------------------- */

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class)->latest();
    }

    /**
     * The newest paid order, as a single row per account.
     *
     * The admin list only needs the plan name of the current order. Eager
     * loading `subscriptions` instead pulled every paid order of every account
     * on the page — fifteen accounts × their whole order history — to keep just
     * the first one and discard the rest.
     *
     * `ofMany` also means the aggregate runs in the database, so this stays one
     * row per account no matter how long the history gets.
     */
    public function latestPaidSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)->ofMany(
            ['id' => 'max'],
            fn ($query) => $query->where('status', 'paid'),
        );
    }

    public function trafficLogs(): HasMany
    {
        return $this->hasMany(TrafficLog::class)->latest();
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class)->latest();
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(self::class, 'referred_by');
    }

    /* --------------------------------------------------------------------- */
    /* Derived state */
    /* --------------------------------------------------------------------- */

    public function isExpired(): bool
    {
        return $this->expired_at === null || $this->expired_at->isPast();
    }

    public function trafficRemaining(): int
    {
        return max(0, $this->traffic_limit - $this->traffic_used);
    }

    public function trafficPercent(): float
    {
        if ($this->traffic_limit <= 0) {
            return 0.0;
        }

        return min(100, round($this->traffic_used / $this->traffic_limit * 100, 1));
    }

    public function daysLeft(): int
    {
        if ($this->expired_at === null) {
            return 0;
        }

        return max(0, (int) now()->startOfDay()->diffInDays($this->expired_at->copy()->startOfDay(), false));
    }

    /**
     * The plan the account currently holds, or null when it holds none.
     *
     * Only orders that have not run out count: the console used to name a plan
     * the account had already lost, because the newest paid order was read
     * whatever its `expires_at` said. A null `expires_at` marks a historical
     * order that was never given a period, so it still counts.
     */
    public function activePlanName(): ?string
    {
        return $this->subscriptions()
            ->where('status', 'paid')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest('id')
            ->value('plan_name');
    }

    public function displayName(): string
    {
        return $this->nickname ?: $this->name;
    }

    /**
     * The plan the account currently holds, or null when it holds none.
     *
     * Same window as activePlanName(): a paid order that has not run out.
     * Used to decide which lines the account may see and which ones its nodes
     * should provision.
     */
    public function activePlan(): ?Plan
    {
        $subscription = $this->subscriptions()
            ->where('status', 'paid')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest('id')
            ->first();

        return $subscription?->plan;
    }

    /** Entitlement check used by the subscription endpoint. */
    public function canConnect(): bool
    {
        return $this->is_active && ! $this->isExpired() && $this->trafficRemaining() > 0;
    }

    /**
     * 用面板自己的中文邮件，而不是 Laravel 自带的英文通知。
     *
     * 令牌仍然由 `Password` broker 生成与校验（过期、节流、一次性都是它的事），
     * 这里只换信封。
     */
    public function sendPasswordResetNotification($token): void
    {
        $url = url(route('password.reset', ['token' => $token, 'email' => $this->email], false));

        Mail::to((string) $this->email)->send(new ResetPasswordMail($this, $url));
    }

    /**
     * Kill every way back in: the stored sessions and the remember-me token.
     *
     * Used when an administrator disables an account or removes its admin flag.
     * `EnsureUserIsActive` already rejects the next request, but the remember-me
     * cookie stays valid for 400 days, so it has to be rotated too — otherwise
     * re-enabling the account resurrects every browser that still has it.
     */
    public function revokeSessions(): void
    {
        $this->forceFill(['remember_token' => Str::random(60)])->save();

        try {
            if (Schema::hasTable('sessions')) {
                DB::table('sessions')->where('user_id', $this->id)->delete();
            }
        } catch (Throwable) {
            // The sessions table only exists for the database driver; failing to
            // clear it must not break the admin screen.
        }
    }
}

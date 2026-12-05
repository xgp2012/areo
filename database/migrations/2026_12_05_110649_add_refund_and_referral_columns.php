<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 退款的审计列 + 邀请奖励的发放记录。
     *
     * 两件事都涉及钱，所以都要留痕：谁在什么时候退了/奖了多少。
     * `referral_rewarded_at` 同时是**幂等键**——一张订单只能发一次奖励，
     * 否则重复结算（后台点两次、或状态来回改）会重复打钱。
     */
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->timestamp('refunded_at')->nullable()->after('paid_at');
            $table->decimal('refund_amount', 10, 2)->default(0)->after('refunded_at');

            $table->timestamp('referral_rewarded_at')->nullable()->after('refund_amount');
            $table->decimal('referral_reward', 10, 2)->default(0)->after('referral_rewarded_at');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropColumn(['refunded_at', 'refund_amount', 'referral_rewarded_at', 'referral_reward']);
        });
    }
};

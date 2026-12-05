<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 「提醒过没有」的标记。
     *
     * 提醒类邮件最大的问题是重复：每天跑一次任务，同一个用户会被提醒 30 次，
     * 然后被标记成垃圾邮件。这里用时间戳记住"上次提醒是什么时候"，任务据此
     * 决定这一轮要不要再发。
     *
     * 用时间戳而不是布尔值：账号续费之后要能"重新开始提醒"，布尔值就得手工清，
     * 而时间戳只要比本轮周期早，自然就会再发一次。
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('expiry_notified_at')->nullable()->after('last_login_ip');
            $table->timestamp('quota_notified_at')->nullable()->after('expiry_notified_at');
        });

        Schema::table('nodes', function (Blueprint $table): void {
            // 节点掉线只在"刚掉线"时告警一次，恢复后再掉线才会再告警。
            $table->timestamp('offline_notified_at')->nullable()->after('last_seen_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['expiry_notified_at', 'quota_notified_at']);
        });

        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn('offline_notified_at');
        });
    }
};

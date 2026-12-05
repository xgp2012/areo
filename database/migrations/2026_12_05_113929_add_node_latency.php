<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 节点延迟。
     *
     * 面板一直只有 `load`（一个人工填的 0–100 数字）和 `last_seen_at`（心跳），
     * 没有真正的"这条线路有多快"。这里存一次 TCP 握手耗时，由
     * `panel:check-latency` 从**面板服务器**发起测量。
     *
     * 注意这是"面板到节点"的延迟，不是"客户到节点"的延迟——两者可能差很远，
     * 但前者至少能说明机器还活着、网络路径没断，而且不需要在节点上装东西。
     */
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->unsignedSmallInteger('latency_ms')->nullable()->after('traffic_used_bytes');
            $table->timestamp('latency_checked_at')->nullable()->after('latency_ms');
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn(['latency_ms', 'latency_checked_at']);
        });
    }
};

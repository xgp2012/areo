<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 节点上 Xray 到底在不在跑。
     *
     * 「在线」只看 agent 有没有来轮询，所以内核崩了、配置没写下去、443 被 nginx
     * 占着时，节点依然显示「在线」，而客户端一条都连不上——真实踩过这个坑：
     * agent 每分钟都来，`config.json` 却从未生成过。
     *
     * 由 agent 在每次轮询时用 `X-Kernel-State` 头带上 `systemctl is-active xray`
     * 的结果，与心跳在同一处落库。留空表示老 agent 没报过，别据此告警。
     */
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->string('kernel_state', 16)->nullable()->after('last_seen_at');
            $table->timestamp('kernel_checked_at')->nullable()->after('kernel_state');
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn(['kernel_state', 'kernel_checked_at']);
        });
    }
};

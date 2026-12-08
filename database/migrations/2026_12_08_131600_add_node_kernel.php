<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 节点跑哪个内核：`xray`（默认，历史行为）或 `singbox`。
     *
     * 为什么要可选：Xray 的 `xray api statsquery` 是 bash agent 能直接用的计量入口，
     * 而 sing-box 的 `v2ray_api` 是 gRPC（需要一个小助手），但它的配置 schema 更
     * 规整、协议面更宽。让运维按节点选，比全站押一个内核安全。
     *
     * 客户端**完全无感**：VLESS + REALITY 是线协议，两个内核都实现，订阅里的
     * `vless://…` 一个字节都不用变。
     */
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->string('kernel', 16)->default('xray')->after('protocol');
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn('kernel');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 节点的「对外端口」。
     *
     * `port` 一直是唯一端口，同时承担三件事：Xray 的监听端口、订阅里给客户端
     * 的端口、面板测延迟的目标端口。在 NAT 后面这三件事不可能同时成立——外网
     * 端口常常由服务商指定，与内网监听端口不同（例如外网 30001 → 内网 8443），
     * 于是订阅里的端口永远是错的，客户端连不上而面板看不出原因。
     *
     * 这里把两者分开：`port` 保持"监听端口"（写进 Xray 配置），新增的
     * `public_port` 是"对外端口"（写进订阅链接、做延迟探测）。留空表示两者相同，
     * 所以没有 NAT 的节点行为完全不变。
     */
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->unsignedSmallInteger('public_port')->nullable()->after('port');
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn('public_port');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 附加监听端口：让一台节点同时听多个端口。
     *
     * 起因是真实网络条件：外网 443/80 常常不可用（服务商封禁），NAT 也只把某个
     * 高位端口映射进来。只允许一个端口时，运营者只能赌"客户端能连上这一个"。
     * 多听几个端口、订阅里每个端口一条线路，客户端哪条能通就用哪条。
     *
     * 结构是 JSON 数组，每项 `{"port": 8443, "public": 30002}`：
     * `port` 是节点上的监听端口，`public` 是 NAT 的外网端口（省略表示与 `port` 相同）。
     * 主端口仍然在 `nodes.port` / `nodes.public_port` 上，历史数据零迁移。
     */
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->json('extra_ports')->nullable()->after('public_port');
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn('extra_ports');
        });
    }
};

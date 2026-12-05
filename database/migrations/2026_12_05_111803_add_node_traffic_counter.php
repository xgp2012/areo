<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 节点已用流量计数器。
     *
     * `nodes.traffic_cap_gb` 从第一版就在，但从来没人读它——运营者以为设了上限
     * 就会停机，实际上一直照跑。这里加一个**冗余计数器**，让"是否超限"能在
     * 每次订阅请求里 O(1) 判断。
     *
     * 为什么不每次 `SUM(traffic_logs)`：那是按 `node_id` 扫一张只会变大的流水表，
     * 而订阅接口是客户端每 12 小时轮询一次的高频路径。
     *
     * 存量数据在这里回填一次；之后由流量上报原子累加。
     */
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->unsignedBigInteger('traffic_used_bytes')->default(0)->after('traffic_cap_gb');
        });

        // 回填：已有的流水一次性汇总到计数器上。
        DB::table('nodes')->orderBy('id')->chunkById(200, function ($nodes): void {
            foreach ($nodes as $node) {
                $total = (int) DB::table('traffic_logs')
                    ->where('node_id', $node->id)
                    ->sum(DB::raw('upload + download'));

                if ($total > 0) {
                    DB::table('nodes')->where('id', $node->id)->update(['traffic_used_bytes' => $total]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn('traffic_used_bytes');
        });
    }
};

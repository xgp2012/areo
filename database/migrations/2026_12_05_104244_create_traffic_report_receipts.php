<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 上报回执：让一次上报可以被安全地重试。
     *
     * 节点 agent 是「本地 spool + 失败重试」的：面板收下了这批数据但响应在
     * 路上丢了（超时、连接被重置），agent 会把同一批字节再发一次。没有这张表，
     * 重试就是**重复计费**——用户白掉的流量。
     *
     * 唯一键是 `(node_id, report_id)`：同一个节点用同一个 id 只可能计一次。
     * 行会在 7 天后被清掉（见 TrafficReportController 里的概率清理）。
     */
    public function up(): void
    {
        Schema::create('traffic_report_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('node_id')->constrained()->cascadeOnDelete();
            $table->string('report_id', 64);
            // 这份回执实际记了多少，方便排查"到底是重放还是新数据"。
            $table->unsignedBigInteger('bytes')->default(0);
            $table->unsignedInteger('accounts')->default(0);
            $table->timestamp('created_at')->nullable();

            $table->unique(['node_id', 'report_id']);
            // 清理旧回执走这个索引。
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('traffic_report_receipts');
    }
};

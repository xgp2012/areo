<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 令牌也要带内核：安装脚本要据此决定下载哪个二进制、写哪个 unit。
     *
     * 与 `nodes.kernel` 同义：默认 `xray`，老令牌（升级前生成的）也按 xray 走。
     */
    public function up(): void
    {
        Schema::table('node_provision_tokens', function (Blueprint $table): void {
            $table->string('kernel', 16)->default('xray')->after('protocol');
        });
    }

    public function down(): void
    {
        Schema::table('node_provision_tokens', function (Blueprint $table): void {
            $table->dropColumn('kernel');
        });
    }
};

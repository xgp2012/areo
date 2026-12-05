<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 套餐的配额重置周期。
     *
     * `users.traffic_reset_at` 从第一版就在，但没有任何代码写它或读它——字段一直
     * 空转。这个迁移把整条链路补上：
     *
     *   plans.quota_reset_days  运营者按套餐设"每 N 天恢复一次配额"，0 = 不重置
     *   users.quota_reset_days  下单时快照到账户上，重置时不用再 join 套餐
     *
     * 典型用法是年付套餐按月给额度（`duration_days = 365` + `quota_reset_days = 30`）。
     * 月付套餐把两者设成一样即可——那样重置点正好落在到期时刻，等价于不重置。
     */
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->unsignedSmallInteger('quota_reset_days')->default(0)->after('duration_days');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->unsignedSmallInteger('quota_reset_days')->default(0)->after('traffic_reset_at');
        });
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->dropColumn('quota_reset_days');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('quota_reset_days');
        });
    }
};

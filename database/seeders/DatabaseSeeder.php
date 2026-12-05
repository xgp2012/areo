<?php

namespace Database\Seeders;

use App\Models\Announcement;
use App\Models\Node;
use App\Models\Plan;
use App\Models\Setting;
use App\Models\Subscription;
use App\Models\TrafficLog;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        Setting::put('site_name', 'Aero Panel');
        Setting::put('site_tagline', '全球加速网络 · 一块面板统筹所有节点');
        Setting::put('support_email', 'support@aero.test');

        $admin = User::query()->updateOrCreate(
            ['email' => 'admin@aero.test'],
            [
                'name' => 'Aero Admin',
                'nickname' => '控制台管理员',
                'password' => Hash::make('password'),
                'is_admin' => true,
                'is_active' => true,
                'traffic_limit' => 500 * 1024 ** 3,
                'traffic_used' => 84 * 1024 ** 3,
                'expired_at' => now()->addDays(180),
                'port' => '8388',
                'invite_code' => 'AERO2024',
            ]
        );

        User::query()->updateOrCreate(
            ['email' => 'user@aero.test'],
            [
                'name' => '林宇',
                'nickname' => 'Lin Yu',
                'password' => Hash::make('password'),
                'is_admin' => false,
                'is_active' => true,
                'balance' => 128.50,
                'traffic_limit' => 200 * 1024 ** 3,
                'traffic_used' => 46 * 1024 ** 3,
                'expired_at' => now()->addDays(23),
                'port' => '8389',
                'referred_by' => $admin->id,
            ]
        );

        $plans = [
            ['name' => '轻量 · Feather', 'slug' => 'feather', 'tagline' => '个人日常，够用就好', 'price' => 15, 'traffic_gb' => 100, 'duration_days' => 30, 'device_limit' => 3, 'speed_limit_mbps' => 200, 'is_featured' => false, 'sort' => 1],
            ['name' => '标准 · Cruise', 'slug' => 'cruise', 'tagline' => '最常见的选择', 'price' => 38, 'traffic_gb' => 400, 'duration_days' => 30, 'device_limit' => 5, 'speed_limit_mbps' => 500, 'is_featured' => true, 'sort' => 2],
            ['name' => '专业 · Jetstream', 'slug' => 'jetstream', 'tagline' => '4K 串流与大型团队', 'price' => 88, 'traffic_gb' => 1200, 'duration_days' => 30, 'device_limit' => 10, 'speed_limit_mbps' => 1000, 'is_featured' => false, 'sort' => 3],
            ['name' => '年付 · Orbit', 'slug' => 'orbit', 'tagline' => '一次付清，全年无忧', 'price' => 328, 'traffic_gb' => 4800, 'duration_days' => 365, 'device_limit' => 8, 'speed_limit_mbps' => 800, 'is_featured' => false, 'sort' => 4],
        ];

        foreach ($plans as $plan) {
            Plan::query()->updateOrCreate(['slug' => $plan['slug']], $plan + ['is_active' => true]);
        }

        $nodes = [
            ['name' => '东京 · 品川 01', 'group' => '亚太', 'country_code' => 'JP', 'host' => 'jp1.aero.test', 'port' => 44001, 'load' => 34, 'rate' => 120],
            ['name' => '大阪 · 难波 02', 'group' => '亚太', 'country_code' => 'JP', 'host' => 'jp2.aero.test', 'port' => 44002, 'load' => 62, 'rate' => 100],
            ['name' => '新加坡 · 樟宜 01', 'group' => '亚太', 'country_code' => 'SG', 'host' => 'sg1.aero.test', 'port' => 44003, 'load' => 21, 'rate' => 150],
            ['name' => '香港 · 葵涌 03', 'group' => '亚太', 'country_code' => 'HK', 'host' => 'hk1.aero.test', 'port' => 44004, 'load' => 88, 'rate' => 80],
            ['name' => '法兰克福 · 中心 01', 'group' => '欧洲', 'country_code' => 'DE', 'host' => 'de1.aero.test', 'port' => 44005, 'load' => 45, 'rate' => 100],
            ['name' => '洛杉矶 · 硅谷 02', 'group' => '北美', 'country_code' => 'US', 'host' => 'us1.aero.test', 'port' => 44006, 'load' => 52, 'rate' => 100],
        ];

        foreach ($nodes as $i => $node) {
            Node::query()->updateOrCreate(
                ['name' => $node['name']],
                $node + ['method' => 'aes-256-gcm', 'protocol' => 'shadowsocks', 'is_active' => true, 'sort' => $i + 1]
            );
        }

        // Nodes seeded before the report token existed have no secret yet.
        Node::query()->whereNull('password')->each(
            fn (Node $node) => $node->forceFill(['password' => Str::random(40)])->save()
        );

        Announcement::query()->updateOrCreate(
            ['title' => '日本大阪节点已完成 10Gbps 上行扩容'],
            [
                'body' => '大阪难波 02 节点于本周完成带宽扩容，晚高峰丢包率下降至 0.02%。订阅链接无需更换，客户端自动同步即可。',
                'level' => 'success',
                'is_pinned' => true,
                'is_published' => true,
                'published_at' => now()->subDays(2),
            ]
        );

        Announcement::query()->updateOrCreate(
            ['title' => '国庆期间客服响应时间调整'],
            [
                'body' => '10 月 1 日至 10 月 5 日，工单响应时间由 30 分钟调整为 2 小时，紧急线路问题请直接回复工单并标注「紧急」。',
                'level' => 'warning',
                'is_pinned' => false,
                'is_published' => true,
                'published_at' => now()->subDays(6),
            ]
        );

        // 30 days of plausible traffic history for the demo account.
        $user = User::query()->where('email', 'user@aero.test')->first();
        $nodeIds = Node::query()->pluck('id');

        $cruise = Plan::query()->where('slug', 'cruise')->first();

        if ($user && $cruise) {
            $backfill = 23;

            Subscription::query()->updateOrCreate(
                ['order_no' => 'AP20240101000001'],
                [
                    'user_id' => $user->id,
                    'plan_id' => $cruise->id,
                    'plan_name' => $cruise->name,
                    'amount' => $cruise->price,
                    'traffic_gb' => $cruise->traffic_gb,
                    'duration_days' => $cruise->duration_days,
                    'status' => 'paid',
                    'payment_method' => 'alipay',
                    'paid_at' => now()->subDays(7),
                    'starts_at' => now()->subDays(7),
                    'expires_at' => now()->addDays($backfill),
                ]
            );

            Subscription::query()->updateOrCreate(
                ['order_no' => 'AP20240101000002'],
                [
                    'user_id' => $user->id,
                    'plan_id' => $cruise->id,
                    'plan_name' => $cruise->name,
                    'amount' => $cruise->price,
                    'traffic_gb' => $cruise->traffic_gb,
                    'duration_days' => $cruise->duration_days,
                    'status' => 'pending',
                    'payment_method' => null,
                ]
            );
        }

        if ($user && $user->trafficLogs()->count() === 0 && $nodeIds->isNotEmpty()) {
            foreach (range(29, 0) as $ago) {
                $download = random_int(600_000_000, 4_200_000_000);
                TrafficLog::create([
                    'user_id' => $user->id,
                    'node_id' => $nodeIds->random(),
                    'upload' => (int) ($download * 0.18),
                    'download' => $download,
                    'recorded_on' => now()->subDays($ago)->toDateString(),
                ]);
            }
        }
    }
}

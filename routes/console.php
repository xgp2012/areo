<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * 商业运营的两条定时任务。**不配 cron 也不影响任何功能**——只是没有提醒和
 * 告警邮件（`panel:check-reality` 甚至不需要 cron，它搭在节点心跳上）。
 *
 * 宝塔里配一条就够：
 *   cd /www/wwwroot/sspanel && /www/server/php/84/bin/php artisan schedule:run >> /dev/null 2>&1
 * 执行周期「N 分钟 → 1 分钟」。
 */

// 到期与流量提醒：一天一次，早上九点。每天发会被当成垃圾邮件。
Schedule::command('panel:notify-expiring')->dailyAt('09:00')->withoutOverlapping();

// 掉线告警：15 分钟看一次。命令内部还有一层"同一节点 6 小时内只告警一次"。
Schedule::command('panel:alert-offline')->everyFifteenMinutes()->withoutOverlapping();

<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * 伪装目标失效是**静默**的：目标站点换证书、关掉 TLS 1.3、或者干脆下线，
 * 面板这边没有任何异常，只有客户端连不上。每小时探一次，结果写回节点行。
 *
 * 这条任务需要服务器配了 cron 才会真的跑（README「定时任务」一节），没配也
 * 不影响任何功能，只是「伪装目标」一栏会一直显示「未检测」。
 */
Schedule::command('panel:check-reality')->hourly()->withoutOverlapping();

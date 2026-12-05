<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * 这里**故意没有** Schedule::command('panel:check-reality')。
 *
 * REALITY 伪装目标的探测已经搭在节点的心跳上了：agent 每分钟来拉一次账户列表，
 * 面板在响应发出之后（defer）顺手探一次过期的目标。所以面板不需要 cron，
 * `panel:check-reality` 保留给"想按固定时间跑、或想立刻手动查一遍"的场合。
 *
 * 如果哪天真的要加调度任务，记得 README「定时任务」那节要同步改：
 * 现在的文案明确写着"不配 cron 也能跑"。
 */

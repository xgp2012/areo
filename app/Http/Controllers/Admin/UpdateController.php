<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\PanelUpdater;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * 后台的系统更新页。
 *
 * 更新站是独立部署的另一个站点，这里只做三件事：填它的地址、查有没有新版、
 * 点了更新就下载覆盖。每一步结果都用 flash 回传——升级失败的原因（校验和
 * 不符、备份写不进去、迁移报错）必须原样留在页面上，而不是变成一次 500
 * 让运维只知道"出错了"。
 */
final class UpdateController extends Controller
{
    public function index(PanelUpdater $updater): Response
    {
        // 刚点过"检查更新"就直接用 flash 的结果：再查一次会让页面刷新凭空
        // 多一次对外请求，也可能让运维看到和刚才不同的结论。
        $check = session('update_check');

        if (! is_array($check)) {
            $check = $updater->check();
        }

        $lastResult = session('update_result');

        return Inertia::render('Admin/Updates/Index', [
            'current' => $updater->currentVersion(),
            'configured' => (bool) ($check['configured'] ?? false),
            'manifest_url' => $updater->sourceUrl(),
            // .env 里的值只是默认值，页面上要能看出"我填的"和"环境给的"差别。
            'default_source' => (string) config('panel.update.manifest_url'),
            'check' => $check,
            'last_result' => is_array($lastResult) ? $lastResult : null,
            // 有备份才能回滚；顺带把站点是否卡在维护模式告诉页面——
            // 更新中途被打断时，那是唯一能让运维知道该执行 php artisan up 的地方。
            'latest_backup' => ($backup = $updater->latestBackup()) !== null ? basename($backup) : null,
            'maintenance' => app()->isDownForMaintenance(),
        ]);
    }

    /**
     * 保存更新站地址。
     *
     * 存进 settings 表而不是 .env：换更新站不该需要登服务器改文件再
     * config:cache，后台点一下就该生效。
     */
    public function saveSource(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'manifest_url' => ['nullable', 'string', 'max:500', 'url'],
        ]);

        $url = trim((string) ($data['manifest_url'] ?? ''));

        if ($url === '') {
            Setting::put('update_manifest_url', '');
        } else {
            Setting::put('update_manifest_url', $url);
        }

        return back()->with('success', $url === '' ? '已清空更新站地址。' : '更新站地址已保存。');
    }

    public function check(PanelUpdater $updater): RedirectResponse
    {
        return back()->with('update_check', $updater->check());
    }

    public function apply(Request $request, PanelUpdater $updater): RedirectResponse
    {
        $check = $updater->check();

        if (! $check['configured'] || ! $check['available'] || $check['manifest'] === null) {
            return back()->with('update_result', [
                'ok' => false,
                'logs' => [],
                'errors' => ['当前没有可用的更新。'],
            ]);
        }

        try {
            $archive = $updater->download($check['manifest']);
            $result = $updater->apply($archive, $check['manifest']);
        } catch (Throwable $exception) {
            // 下载失败（断网、校验和不符、磁盘写满）不该变成 500：页面需要
            // 拿到一句能看懂的中文原因。
            $result = ['ok' => false, 'logs' => [], 'errors' => ['更新失败：'.$exception->getMessage()]];
        }

        return back()->with('update_result', $result);
    }

    /**
     * 把最近一次备份的代码覆盖回去。
     *
     * 只回滚代码，不碰数据库：新版本建过的表和列会留着。这是"新版本起不来"
     * 的应急出口，不是"迁移写坏了数据"的解药。
     */
    public function rollback(PanelUpdater $updater): RedirectResponse
    {
        return back()->with('update_result', $updater->rollback());
    }
}

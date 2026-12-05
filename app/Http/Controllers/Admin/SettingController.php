<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Support\Branding;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * 站点设置：名称、标语、客服邮箱、配色风格与站点图标。
 *
 * 这些值存在 `settings` 表里（`Setting::get/put`，带缓存），所以改完立刻生效，
 * 不需要登服务器改 `.env` 再 `config:cache`。站点名称、图标与配色会同时进入
 * Blade 外壳（favicon、theme-color、内联 CSS 变量）和 Inertia 共享 props
 * （`app.name` / `app.icon` / `app.theme`），两边都读 `App\Support\Branding`。
 */
final class SettingController extends Controller
{
    /** 上传图标的扩展名白名单，按内容探测结果判定，不看客户端文件名。 */
    private const ICON_EXTENSIONS = ['png', 'jpg', 'jpeg', 'webp', 'ico'];

    public function index(): Response
    {
        return Inertia::render('Admin/Settings/Index', [
            'settings' => [
                'site_name' => Branding::name(),
                'site_tagline' => Branding::tagline(),
                'support_email' => Branding::supportEmail(),
                'theme_preset' => Branding::presetKey(),
                'brand_icon_url' => Branding::iconUrl() ?? '',
            ],
            'presets' => Branding::presets(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'site_name' => ['required', 'string', 'max:40'],
            'site_tagline' => ['nullable', 'string', 'max:80'],
            'support_email' => ['nullable', 'email', 'max:120'],
            // 白名单而不是「任意字符串」：配色是数据驱动的，存进一个不存在的
            // 键会让页面回落到默认色，而运维以为自己改成功了。
            'theme_preset' => ['required', 'string', Rule::in(array_keys((array) config('brand.presets')))],
        ]);

        Setting::put('site_name', $data['site_name']);
        Setting::put('site_tagline', (string) ($data['site_tagline'] ?? ''));
        Setting::put('support_email', (string) ($data['support_email'] ?? ''));
        Setting::put('theme_preset', $data['theme_preset']);

        return back()->with('success', '站点设置已保存。');
    }

    public function uploadIcon(Request $request): RedirectResponse
    {
        $request->validate([
            'icon' => ['required', 'file', 'mimes:png,jpg,jpeg,webp,ico', 'max:'.(int) config('brand.icon_max_kb', 512)],
        ]);

        $file = $request->file('icon');

        if ($file === null) {
            return back()->withErrors(['icon' => '没有收到文件，请重新选择。']);
        }

        /*
         * 扩展名取**内容探测**的结果，不取 `getClientOriginalExtension()`。
         * 后者由上传者控制：一张 PNG 命名为 `shell.php` 能通过 `mimes:png`
         * （规则看的是内容），如果按原文件名落盘，nginx 就会把它当 PHP 执行。
         */
        $extension = strtolower((string) $file->extension());

        if (! in_array($extension, self::ICON_EXTENSIONS, true)) {
            throw ValidationException::withMessages(['icon' => '图标格式不支持，请上传 PNG / JPG / WEBP / ICO。']);
        }

        if ($extension === 'jpeg') {
            $extension = 'jpg';
        }

        $directory = Branding::iconDirectory();

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            return back()->withErrors(['icon' => '无法创建图标目录，请检查 public/ 的写权限。']);
        }

        $name = 'icon-'.Str::random(12).'.'.$extension;

        // `move()` 而不是 `store()`：目标在 public/ 下，不走磁盘抽象，也就不需要
        // `storage:link` —— 安装器从不会创建那个符号链接。
        $file->move($directory, $name);

        // 只留一份：旧图标在新图标落盘之后再删，失败也不会把站点弄成无图标。
        $this->deleteCurrentIcon();

        Setting::put('brand_icon_url', Branding::iconUrlPrefix().$name);

        return back()->with('success', '站点图标已更新。');
    }

    public function destroyIcon(): RedirectResponse
    {
        $this->deleteCurrentIcon();
        Setting::put('brand_icon_url', '');

        return back()->with('success', '已恢复默认图标。');
    }

    /**
     * Remove the file the stored setting points at.
     *
     * Only a path inside our own upload directory is deleted, so a tampered
     * setting cannot be used to unlink an arbitrary file on the server.
     */
    private function deleteCurrentIcon(): void
    {
        $current = (string) (Setting::get('brand_icon_url') ?? '');
        $prefix = Branding::iconUrlPrefix();

        if (! str_starts_with($current, $prefix)) {
            return;
        }

        $file = Branding::iconDirectory().DIRECTORY_SEPARATOR.basename($current);

        if (is_file($file)) {
            @unlink($file);
        }
    }
}

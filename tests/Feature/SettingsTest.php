<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * 站点设置：站点名、副标题、支持邮箱、主题预设与站点图标。
 *
 * 这些值同时出现在后台表单和全站共享的 Inertia props（app.name / app.theme /
 * app.icon）里，所以每条用例都从"后台写进去"一路查到"首页读出来"，避免只
 * 验证表单回显、实际前台仍是旧值。
 */
class SettingsTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $existingIcons = [];

    private bool $brandDirectoryExisted = false;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * 图标落在真实的 public/brand 目录（不是 Storage 磁盘），所以先把目录
         * 现状记下来，tearDown 时只删测试自己新建的文件，仓库必须保持干净。
         */
        $this->brandDirectoryExisted = is_dir($this->brandDirectory());
        $this->existingIcons = $this->brandFiles();
    }

    protected function tearDown(): void
    {
        foreach ($this->brandFiles() as $file) {
            if (! in_array($file, $this->existingIcons, true)) {
                @unlink($file);
            }
        }

        // 目录本来不存在的话，清空后一并删掉，别留下空目录。
        if (! $this->brandDirectoryExisted && is_dir($this->brandDirectory()) && $this->brandFiles() === []) {
            @rmdir($this->brandDirectory());
        }

        parent::tearDown();
    }

    /* ------------------------------------------------------------------ */
    /* 访问控制 */
    /* ------------------------------------------------------------------ */

    public function test_a_guest_is_redirected_from_the_settings_screen(): void
    {
        // 设置页能改站点标识和主题，未登录的人连页面都不该看到。
        $this->get(route('admin.settings.index'))->assertRedirect(route('login'));
    }

    public function test_a_non_admin_cannot_open_the_settings_screen(): void
    {
        $this->actingAs($this->member())
            ->get(route('admin.settings.index'))
            ->assertForbidden();
    }

    /* ------------------------------------------------------------------ */
    /* 后台表单 */
    /* ------------------------------------------------------------------ */

    public function test_an_admin_sees_the_settings_page_with_the_presets(): void
    {
        Setting::put('site_name', 'Aero Nimbus');

        $this->actingAs($this->admin())
            ->get(route('admin.settings.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('settings.site_name', 'Aero Nimbus')
                // 表单要能填的键，缺一个前端就渲染不出完整表单。
                ->has('settings', fn (Assert $settings) => $settings
                    ->has('site_name')
                    ->has('site_tagline')
                    ->has('support_email')
                    ->has('theme_preset')
                    ->has('brand_icon_url')
                    // 邀请返现比例（0 = 关闭），和站点信息共用同一个保存按钮。
                    ->has('referral_percent'))
                ->has('presets', 4)
                // 顺序不做要求：预设表可能来自配置数组的顺序。
                ->where('presets', fn (Collection $presets): bool => $presets->pluck('key')->sort()->values()->all()
                    === ['console', 'ember', 'mono', 'ocean']
                    && $presets->every(fn (array $preset): bool => isset($preset['key'], $preset['label'], $preset['flare'], $preset['signal']))));
    }

    public function test_saving_the_text_fields_and_preset_persists_them(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.settings.update'), $this->payload())
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('Aero Nimbus', Setting::get('site_name'));
        $this->assertSame('安静地穿过网络', Setting::get('site_tagline'));
        $this->assertSame('help@example.com', Setting::get('support_email'));
        $this->assertSame('ocean', Setting::get('theme_preset'));
    }

    public function test_a_site_name_over_forty_characters_is_rejected_and_keeps_the_old_value(): void
    {
        /*
         * 站点名会铺满顶栏、页签标题和邮件抬头，超长会把布局顶破；被拒绝时
         * 旧值必须原样留着，否则一次手滑就把站点名清空了。
         */
        Setting::put('site_name', 'Aero Nimbus');

        $this->actingAs($this->admin())
            ->post(route('admin.settings.update'), $this->payload(['site_name' => str_repeat('a', 41)]))
            ->assertSessionHasErrors('site_name');

        $this->assertSame('Aero Nimbus', Setting::get('site_name'));
    }

    public function test_a_theme_preset_outside_the_allow_list_is_rejected(): void
    {
        // 预设只影响 CSS token；写进一个不存在的 key 会让整站失去颜色变量。
        $this->actingAs($this->admin())
            ->post(route('admin.settings.update'), $this->payload(['theme_preset' => 'neon']))
            ->assertSessionHasErrors('theme_preset');

        $this->assertNull(Setting::get('theme_preset'));
        // 整份表单被拒，不能只落一半字段。
        $this->assertNull(Setting::get('site_name'));
    }

    public function test_a_non_admin_cannot_save_the_settings(): void
    {
        Setting::put('site_name', 'Aero Nimbus');

        $this->actingAs($this->member())
            ->post(route('admin.settings.update'), $this->payload(['site_name' => 'Hijacked']))
            ->assertForbidden();

        $this->assertSame('Aero Nimbus', Setting::get('site_name'));
    }

    /* ------------------------------------------------------------------ */
    /* 站点图标 */
    /* ------------------------------------------------------------------ */

    public function test_an_uploaded_png_becomes_the_site_icon(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('admin.settings.icon'), ['icon' => UploadedFile::fake()->image('logo.png', 64, 64)])
            ->assertSessionHasNoErrors();

        $url = Setting::get('brand_icon_url');

        $this->assertIsString($url, '上传成功后 brand_icon_url 必须是相对 URL。');
        $this->assertStringStartsWith('/brand/', $url);

        // 浏览器直接按 public 路径取图标，文件必须真的落在 public/brand 下。
        $path = public_path(ltrim($url, '/'));
        $this->assertFileExists($path);

        $this->get('/')
            ->assertOk()
            ->assertSee('rel="icon"', false)
            ->assertSee($url, false)
            ->assertInertia(fn (Assert $page) => $page->where('app.icon', $url));
    }

    public function test_a_php_or_svg_upload_is_rejected(): void
    {
        /*
         * 上传目录在 public/ 下，任何人都能直接访问：一个 .php 文件就是远程
         * 执行，SVG 则能带脚本。两者都必须被挡在 mimes 规则之外。
         */
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('admin.settings.icon'), [
                'icon' => UploadedFile::fake()->create('shell.php', 8, 'application/x-php'),
            ])
            ->assertSessionHasErrors('icon');

        $this->actingAs($admin)
            ->post(route('admin.settings.icon'), [
                'icon' => UploadedFile::fake()->createWithContent(
                    'logo.svg',
                    '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
                ),
            ])
            ->assertSessionHasErrors('icon');

        $this->assertEmpty(Setting::get('brand_icon_url'));
        // 被拒绝的请求一个文件都不该留在 public/brand 里。
        $this->assertSame($this->existingIcons, $this->brandFiles());
    }

    public function test_deleting_the_icon_falls_back_to_the_built_in_mark(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('admin.settings.icon'), ['icon' => UploadedFile::fake()->image('logo.png', 64, 64)]);

        $url = Setting::get('brand_icon_url');
        $this->assertIsString($url, '前置条件：先上传一个图标，再验证删除。');

        $this->actingAs($admin)
            ->delete(route('admin.settings.icon.destroy'))
            ->assertSessionHasNoErrors();

        $this->assertEmpty(Setting::get('brand_icon_url'));

        // 删掉之后前台不能继续引用一个不存在的文件，要回落到内置图标。
        $this->get('/')
            ->assertOk()
            ->assertDontSee($url, false)
            ->assertSee('rel="icon"', false)
            ->assertInertia(fn (Assert $page) => $page->where('app.icon', null));
    }

    /* ------------------------------------------------------------------ */
    /* 前台读回 */
    /* ------------------------------------------------------------------ */

    public function test_the_saved_site_name_reaches_the_home_page(): void
    {
        // 后台填的站点名必须进 app.name，否则前台仍在显示配置里的旧名字。
        Setting::put('site_name', 'Aero Nimbus');

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('app.name', 'Aero Nimbus'));
    }

    /**
     * 配色预设最终要落成 Blade 外壳里的 CSS 变量与 theme-color，否则后台选了
     * 半天，前台仍是一套颜色。
     */
    public function test_the_theme_preset_reaches_the_html_shell(): void
    {
        Setting::put('theme_preset', 'ocean');

        $this->get('/')
            ->assertOk()
            // 内联块覆盖 @theme 里的同名令牌，值必须和预设一致。
            ->assertSee('--color-flare: '.config('brand.presets.ocean.flare'), false)
            ->assertSee('--color-signal: '.config('brand.presets.ocean.signal'), false)
            // 移动端浏览器用它给自己的地址栏上色。
            ->assertSee('name="theme-color" content="'.config('brand.presets.ocean.theme_color').'"', false);
    }

    /** 没有上传图标时，favicon 是内置机翼标（按当前主色着色），不是一个空链接。 */
    public function test_the_default_favicon_is_the_built_in_mark(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('rel="icon"', false)
            ->assertSee('data:image/svg+xml', false);
    }

    public function test_the_saved_theme_preset_reaches_the_shared_props(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.settings.update'), $this->payload(['theme_preset' => 'ocean']))
            ->assertSessionHasNoErrors();

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('app.theme.preset', 'ocean')
                ->where('app.theme.flare', config('brand.presets.ocean.flare'))
                ->where('app.theme.flare_deep', config('brand.presets.ocean.flare_deep'))
                ->where('app.theme.signal', config('brand.presets.ocean.signal')));

        /*
         * 数据库里可能留着旧版本写下的、已经不在预设表里的值。那种情况必须
         * 回落到默认主题，而不是整站没有颜色变量。
         */
        Setting::put('theme_preset', 'neon');

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('app.theme.preset', 'console')
                ->where('app.theme.flare', config('brand.presets.console.flare')));
    }

    /* ------------------------------------------------------------------ */
    /* 辅助 */
    /* ------------------------------------------------------------------ */

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true, 'is_active' => true]);
    }

    private function member(): User
    {
        return User::factory()->create(['is_admin' => false, 'is_active' => true]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'site_name' => 'Aero Nimbus',
            'site_tagline' => '安静地穿过网络',
            'support_email' => 'help@example.com',
            'theme_preset' => 'ocean',
        ], $overrides);
    }

    private function brandDirectory(): string
    {
        return public_path(config('brand.icon_path'));
    }

    /**
     * @return list<string>
     */
    private function brandFiles(): array
    {
        $files = array_filter(glob($this->brandDirectory().'/*') ?: [], 'is_file');

        sort($files);

        return array_values($files);
    }
}

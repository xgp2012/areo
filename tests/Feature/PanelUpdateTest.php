<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\PanelUpdater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/**
 * 系统更新：对外发布清单、版本比对、下载校验，以及拒绝覆盖暂存目录之外的归档。
 *
 * 更新会真的覆盖站点文件，所以测试只走"应该被拒绝"的分支，绝不在项目目录里
 * 跑完整的 apply()。
 */
class PanelUpdateTest extends TestCase
{
    use RefreshDatabase;

    private string $staging;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staging = (string) config('panel.update.staging');
        $this->removeDirectory($this->staging);
        $this->removeProbe();

        // 默认不配置清单地址，需要联网的用例自己打开。
        config(['panel.update.manifest_url' => '']);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->staging);
        $this->removeProbe();

        // 暂存目录之外的测试归档也一并清掉，别把垃圾留在 storage 里。
        if (is_file($this->outsideArchive())) {
            @unlink($this->outsideArchive());
        }

        parent::tearDown();
    }

    /* ------------------------------------------------------------------ */
    /* 更新源配置 */
    /* ------------------------------------------------------------------ */

    public function test_the_saved_source_wins_over_the_env_default(): void
    {
        config(['panel.update.manifest_url' => 'https://from-env.example.com/api/latest.json']);

        $updater = app(PanelUpdater::class);

        $this->assertSame('https://from-env.example.com/api/latest.json', $updater->sourceUrl());

        // 后台填的地址必须压过 .env：换更新站不该要求登服务器改文件。
        Setting::put('update_manifest_url', 'https://from-admin.example.com/api/latest.json');

        $this->assertSame('https://from-admin.example.com/api/latest.json', $updater->sourceUrl());
    }

    public function test_an_admin_can_save_and_clear_the_update_source(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('admin.updates.source'), ['manifest_url' => 'https://updates.example.com/api/latest.json'])
            ->assertRedirect();

        $this->assertSame('https://updates.example.com/api/latest.json', Setting::get('update_manifest_url'));

        $this->actingAs($admin)
            ->post(route('admin.updates.source'), ['manifest_url' => ''])
            ->assertRedirect();

        $this->assertSame('', Setting::get('update_manifest_url'));
    }

    public function test_the_saved_source_is_rejected_when_it_is_not_a_url(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.updates.source'), ['manifest_url' => 'not-a-url'])
            ->assertSessionHasErrors('manifest_url');

        $this->assertNull(Setting::get('update_manifest_url'));
    }

    public function test_check_uses_the_saved_source(): void
    {
        Setting::put('update_manifest_url', 'https://from-admin.example.com/api/latest.json');

        Http::fake([
            'https://from-admin.example.com/*' => Http::response(['version' => '9.9.9'], 200),
        ]);

        $result = app(PanelUpdater::class)->check();

        $this->assertTrue($result['configured']);
        $this->assertTrue($result['available']);

        Http::assertSent(fn ($request): bool => $request->url() === 'https://from-admin.example.com/api/latest.json');
    }

    /* ------------------------------------------------------------------ */
    /* 版本比对 */
    /* ------------------------------------------------------------------ */

    public function test_check_stays_silent_when_no_manifest_url_is_configured(): void
    {
        Http::fake();

        $result = app(PanelUpdater::class)->check();

        $this->assertFalse($result['configured']);
        $this->assertFalse($result['available']);
        $this->assertNull($result['error']);
        $this->assertNull($result['manifest']);
        $this->assertSame(config('panel.version'), $result['current']);

        // 没配置地址就一次请求都不该发出去。
        Http::assertNothingSent();
    }

    public function test_the_running_version_comes_from_the_version_file(): void
    {
        /*
         * 发布工作流只做一件事：把 tag 写进 VERSION。包里的版本号和更新站
         * 发布的清单都从这一行读，所以两者不可能对不上。这条断言守住这个前提。
         */
        $file = trim((string) @file_get_contents(base_path('VERSION')));

        $this->assertNotSame('', $file, '仓库根目录必须有 VERSION 文件');
        $this->assertMatchesRegularExpression('/^\d+(\.\d+){1,3}(-[0-9A-Za-z.]+)?$/', $file);

        if (getenv('PANEL_VERSION') === false) {
            $this->assertSame($file, config('panel.version'));
        }
    }

    public function test_a_newer_manifest_is_available(): void
    {
        $this->fakeManifest(['version' => '9.9.9', 'notes' => '新版本']);

        $result = app(PanelUpdater::class)->check();

        $this->assertTrue($result['configured']);
        $this->assertTrue($result['available']);
        $this->assertSame('9.9.9', $result['latest']);
        $this->assertSame('9.9.9', $result['manifest']['version']);
        $this->assertNull($result['error']);
    }

    public function test_the_same_version_is_not_offered_again(): void
    {
        $this->fakeManifest(['version' => config('panel.version')]);

        $result = app(PanelUpdater::class)->check();

        $this->assertTrue($result['configured']);
        $this->assertFalse($result['available']);
        $this->assertSame(config('panel.version'), $result['latest']);
        $this->assertNull($result['error']);
    }

    public function test_a_failing_manifest_endpoint_is_reported_not_swallowed(): void
    {
        $this->fakeManifest(['error' => 'boom'], 500);

        $result = app(PanelUpdater::class)->check();

        $this->assertTrue($result['configured']);
        $this->assertFalse($result['available']);
        $this->assertNull($result['latest']);
        $this->assertNotNull($result['error']);
        $this->assertNotSame('', trim((string) $result['error']));
    }

    public function test_a_manifest_without_a_version_is_an_error(): void
    {
        $this->fakeManifest(['notes' => '忘了写版本号']);

        $result = app(PanelUpdater::class)->check();

        $this->assertTrue($result['configured']);
        $this->assertFalse($result['available']);
        $this->assertNotNull($result['error']);
    }

    public function test_a_release_that_needs_a_newer_php_is_refused_before_downloading(): void
    {
        /*
         * 下载几十兆再覆盖文件，最后才发现新版本要求 PHP 8.5 —— 那台机器
         * 会直接白屏。清单里的 min_php 就是为了在下载之前挡住这种情况。
         */
        $this->fakeManifest(['version' => '9.9.9', 'min_php' => '99.0']);

        $result = app(PanelUpdater::class)->check();

        $this->assertTrue($result['configured']);
        $this->assertFalse($result['available']);
        $this->assertNotNull($result['error']);
        $this->assertStringContainsString('PHP', (string) $result['error']);
    }

    /* ------------------------------------------------------------------ */
    /* 下载与覆盖 */
    /* ------------------------------------------------------------------ */

    public function test_download_refuses_a_package_whose_checksum_does_not_match(): void
    {
        Http::fake([
            'https://updates.example.com/*' => Http::response('fake-archive-bytes', 200),
        ]);

        try {
            app(PanelUpdater::class)->download([
                'download_url' => 'https://updates.example.com/aero-panel.zip',
                'sha256' => str_repeat('0', 64),
            ]);

            $this->fail('校验和不符时必须抛出 RuntimeException。');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('SHA-256', $exception->getMessage());
        }

        // 校验不过的包要当场丢掉，不能留在暂存目录里等着被 apply() 捡走。
        $this->assertSame([], glob($this->staging.'/*') ?: []);
    }

    public function test_apply_refuses_an_archive_from_outside_the_staging_directory(): void
    {
        $probe = base_path('panel-update-probe.txt');
        file_put_contents($probe, 'original');

        // 暂存目录之外的一个合法 zip：里面的 probe 内容一旦被覆盖就说明目录
        // 穿越防守失效了。
        $archive = $this->outsideArchive();
        $this->zipWith($archive, [
            'artisan' => '<?php',
            'app/Console/Kernel.php' => '<?php',
            'panel-update-probe.txt' => 'changed',
        ]);

        $result = app(PanelUpdater::class)->apply($archive, ['version' => '9.9.9']);

        $this->assertFalse($result['ok']);
        $this->assertNotEmpty($result['errors']);
        $this->assertSame('original', file_get_contents($probe));

        // 连备份和解压都不该发生。
        $this->assertSame([], glob($this->staging.'/staging-*') ?: []);
        $this->assertSame([], glob($this->staging.'/backup-*') ?: []);
    }

    /* ------------------------------------------------------------------ */
    /* 后台页面 */
    /* ------------------------------------------------------------------ */

    public function test_the_admin_page_reports_the_running_version_without_a_manifest_url(): void
    {
        Http::fake();

        $this->actingAs($this->admin())
            ->get(route('admin.updates.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Updates/Index')
                ->where('current', config('panel.version'))
                ->where('configured', false)
                ->where('manifest_url', '')
                ->where('check.available', false)
                ->where('check.error', null)
                ->where('last_result', null));

        Http::assertNothingSent();
    }

    public function test_the_page_reuses_the_check_result_from_the_flash(): void
    {
        $this->fakeManifest(['version' => '9.9.9']);
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('admin.updates.check'))
            ->assertRedirect()
            ->assertSessionHas('update_check');

        $this->actingAs($admin)
            ->get(route('admin.updates.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('check.available', true)
                ->where('check.latest', '9.9.9'));

        // flash 里已有结果，页面不该再查一次。
        Http::assertSentCount(1);
    }

    public function test_apply_without_an_available_update_reports_a_reason(): void
    {
        Http::fake();

        $this->actingAs($this->admin())
            ->post(route('admin.updates.apply'))
            ->assertRedirect()
            ->assertSessionHas('update_result', fn ($result): bool => $result['ok'] === false
                && $result['logs'] === []
                && $result['errors'] === ['当前没有可用的更新。']);
    }

    public function test_a_non_admin_cannot_reach_the_update_screen(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false, 'is_active' => true]))
            ->get(route('admin.updates.index'))
            ->assertForbidden();
    }

    /* ------------------------------------------------------------------ */
    /* 辅助 */
    /* ------------------------------------------------------------------ */

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true, 'is_active' => true]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function fakeManifest(array $payload, int $status = 200): void
    {
        config(['panel.update.manifest_url' => 'https://updates.example.com/manifest.json']);

        Http::fake([
            'https://updates.example.com/*' => Http::response($payload, $status),
        ]);
    }

    /**
     * @param  array<string, string>  $files
     */
    private function zipWith(string $path, array $files): void
    {
        $zip = new ZipArchive;

        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);

        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        $zip->close();
    }

    /**
     * 用 storage/framework/testing 而不是临时目录：归档必须真实存在，
     * 才能证明拒绝的原因确实是"在暂存目录之外"，而不是"文件不存在"。
     */
    private function outsideArchive(): string
    {
        return storage_path('framework/testing/outside-update.zip');
    }

    private function removeProbe(): void
    {
        $probe = base_path('panel-update-probe.txt');

        if (is_file($probe)) {
            @unlink($probe);
        }
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($directory);
    }
}

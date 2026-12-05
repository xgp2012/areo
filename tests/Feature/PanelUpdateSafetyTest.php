<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PanelUpdater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;
use ZipArchive;

/**
 * 更新流程的安全闸门。
 *
 * 这里**只测拒绝路径**：真正的 apply() 会把整个仓库覆盖掉，测试里不能跑成功
 * 分支（那会把工作区写成发布包的内容）。成功路径靠真实更新验证。
 */
class PanelUpdateSafetyTest extends TestCase
{
    use RefreshDatabase;

    private string $staging = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->staging = storage_path('framework/testing/updates');
        $this->removeDirectory($this->staging);
        mkdir($this->staging, 0775, true);

        config(['panel.update.staging' => $this->staging]);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->staging);

        parent::tearDown();
    }

    /* ------------------------------------------------------------------ */
    /* 版本交叉校验 */
    /* ------------------------------------------------------------------ */

    /**
     * 清单说 1.0.7、包里写着 1.0.6，说明镜像或发布流程串了版本。装上去之后
     * 面板会一直认为自己是旧版，然后反复提示更新同一个版本。
     */
    public function test_a_package_whose_version_disagrees_with_the_manifest_is_refused(): void
    {
        $archive = $this->archiveWithVersion('1.0.6');

        $result = app(PanelUpdater::class)->apply($archive, [
            'version' => '1.0.7',
            'sha256' => hash_file('sha256', $archive),
        ]);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('版本不一致', implode(' ', $result['errors']));

        // 连备份都不该发生：校验在备份之前。
        $this->assertSame([], glob($this->staging.'/backup-*') ?: []);
    }

    /**
     * 版本一致时能过这一关：用一个必然失败的 SHA-256 兜住，报的必须是哈希
     * 而不是版本——这样测试永远走不到覆盖阶段。
     *
     * （这条曾经是"把归档挪到暂存目录之外"来证明版本过关，但那一步在版本
     * 校验之前，所以它其实什么都没证明。）
     */
    public function test_a_matching_version_passes_the_check(): void
    {
        $archive = $this->archiveWithVersion('1.0.7');

        $result = app(PanelUpdater::class)->apply($archive, [
            'version' => '1.0.7',
            'sha256' => str_repeat('0', 64),
        ]);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('SHA-256', implode(' ', $result['errors']));
        $this->assertStringNotContainsString('版本不一致', implode(' ', $result['errors']));
        $this->assertSame([], glob($this->staging.'/backup-*') ?: []);
    }

    /**
     * 包里没有 VERSION 时不做版本比对（老包、手工包）。
     *
     * **这条用例必须停在 SHA-256 上**：再往前走一步就会真的覆盖工作区。
     * 第一版写这里时用的是"只断言报错里没有版本不一致"，结果 apply() 一路跑到
     * 覆盖阶段，把测试 zip 里的 artisan 写进了仓库。
     */
    public function test_a_package_without_a_version_file_is_not_rejected_on_version(): void
    {
        $archive = $this->staging.'/no-version.zip';
        $this->zip($archive, ['artisan' => '<?php', 'app/Console/Kernel.php' => '<?php']);

        $result = app(PanelUpdater::class)->apply($archive, [
            'version' => '9.9.9',
            'sha256' => str_repeat('0', 64),
        ]);

        $errors = implode(' ', $result['errors']);

        $this->assertStringNotContainsString('版本不一致', $errors);
        $this->assertStringContainsString('SHA-256', $errors);
        $this->assertSame([], glob($this->staging.'/backup-*') ?: [], '校验阶段不该产生备份。');
    }

    /* ------------------------------------------------------------------ */
    /* 并发 */
    /* ------------------------------------------------------------------ */

    /**
     * 两个管理员同时点「立即更新」会互相踩：一个在覆盖文件，另一个也在覆盖。
     */
    public function test_a_second_update_cannot_start_while_one_is_running(): void
    {
        $archive = $this->archiveWithVersion('1.0.7');

        $lock = Cache::lock('panel:update', 60);
        $this->assertTrue($lock->get());

        try {
            $result = app(PanelUpdater::class)->apply($archive, ['version' => '1.0.7']);

            $this->assertFalse($result['ok']);
            $this->assertStringContainsString('另一个更新正在进行', implode(' ', $result['errors']));
        } finally {
            $lock->release();
        }
    }

    /* ------------------------------------------------------------------ */
    /* 回滚 */
    /* ------------------------------------------------------------------ */

    public function test_rollback_without_a_backup_is_refused(): void
    {
        $result = app(PanelUpdater::class)->rollback();

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('没有备份', implode(' ', $result['errors']));
    }

    public function test_the_newest_backup_is_the_one_rollback_would_use(): void
    {
        $older = $this->staging.'/backup-20260101-000000.zip';
        $newer = $this->staging.'/backup-20260102-000000.zip';

        $this->zip($older, ['artisan' => '<?php']);
        $this->zip($newer, ['artisan' => '<?php']);

        touch($older, time() - 3600);
        touch($newer, time());

        // 比 basename：Windows 上 glob 拼出来的分隔符和这里写的不一致。
        $this->assertSame(
            basename($newer),
            basename((string) app(PanelUpdater::class)->latestBackup()),
        );
    }

    /* ------------------------------------------------------------------ */
    /* 后台页面 */
    /* ------------------------------------------------------------------ */

    public function test_the_update_page_exposes_the_backup_and_maintenance_state(): void
    {
        $this->zip($this->staging.'/backup-20260102-000000.zip', ['artisan' => '<?php']);

        $this->actingAs(User::factory()->create(['is_admin' => true, 'is_active' => true]))
            ->get(route('admin.updates.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Updates/Index')
                ->where('latest_backup', 'backup-20260102-000000.zip')
                ->where('maintenance', false));
    }

    /* ------------------------------------------------------------------ */
    /* 辅助 */
    /* ------------------------------------------------------------------ */

    private function archiveWithVersion(string $version): string
    {
        $archive = $this->staging.'/package-'.$version.'.zip';

        $this->zip($archive, [
            'artisan' => '<?php',
            'app/Console/Kernel.php' => '<?php',
            'VERSION' => $version,
        ]);

        return $archive;
    }

    /**
     * @param  array<string, string>  $files
     */
    private function zip(string $path, array $files): void
    {
        $zip = new ZipArchive;

        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);

        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        $zip->close();
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($directory);
    }
}

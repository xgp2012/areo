<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 数据库备份。
 *
 * 备份的价值全在"能不能恢复"，所以这里守的是几件具体的事：文件真的写出来了、
 * 业务数据在文件里、不该进备份的表没进、旧文件按份数清理、演练不落盘。
 */
class BackupTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = storage_path('framework/testing/backups');

        // 上一次跑挂掉可能留下垃圾，先清干净，否则份数断言会被干扰。
        File::deleteDirectory($this->directory);
        File::ensureDirectoryExists($this->directory);

        config(['panel.backup.directory' => $this->directory]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_the_command_writes_a_backup_file(): void
    {
        $this->artisan('panel:backup')->assertExitCode(0);

        $files = $this->backups();

        $this->assertCount(1, $files);
        $this->assertMatchesRegularExpression('/^db-\d{8}-\d{6}\.sql(\.gz)?$/', basename($files[0]));
        $this->assertGreaterThan(0, filesize($files[0]));
    }

    public function test_the_dump_contains_the_users_table_and_seeded_data(): void
    {
        User::factory()->create(['email' => 'backup-probe@example.test']);

        $this->artisan('panel:backup')->assertExitCode(0);

        $dump = $this->readDump($this->backups()[0]);

        $this->assertStringContainsString('-- table: users', $dump);
        $this->assertStringContainsString('backup-probe@example.test', $dump);
    }

    /**
     * sessions 和 cache 可以随时重建，而且线上可能非常大：它们进了备份，
     * 每份文件就多几倍体积，却换不回任何恢复价值。
     */
    public function test_sessions_and_cache_are_not_in_the_dump(): void
    {
        $this->assertTrue(Schema::hasTable('sessions'), '前提：sessions 表确实存在，跳过才有意义。');
        $this->assertTrue(Schema::hasTable('cache'), '前提：cache 表确实存在，跳过才有意义。');

        $this->artisan('panel:backup')->assertExitCode(0);

        $dump = $this->readDump($this->backups()[0]);

        $this->assertStringNotContainsString('-- table: sessions', $dump);
        $this->assertStringNotContainsString('-- table: cache', $dump);
        $this->assertStringNotContainsString('INSERT INTO "sessions"', $dump);
        $this->assertStringNotContainsString('INSERT INTO "cache"', $dump);
    }

    public function test_old_backups_are_pruned_to_the_keep_limit(): void
    {
        // 三份"旧备份"：文件名和 mtime 都摆到过去，顺序不含糊。
        foreach ([3, 2, 1] as $daysAgo) {
            $path = $this->directory.DIRECTORY_SEPARATOR.'db-2024010'.$daysAgo.'-000000.sql.gz';
            file_put_contents($path, '-- old backup');
            touch($path, time() - 86400 * $daysAgo);
        }

        $this->assertCount(3, $this->backups());

        $this->artisan('panel:backup', ['--keep' => 2])->assertExitCode(0);

        $files = $this->backups();

        $this->assertCount(2, $files);
        // 最老的那份被删，次新的那份和刚生成的那份留下。
        $this->assertFileDoesNotExist($this->directory.DIRECTORY_SEPARATOR.'db-20240103-000000.sql.gz');
        $this->assertFileExists($this->directory.DIRECTORY_SEPARATOR.'db-20240101-000000.sql.gz');
    }

    public function test_dry_run_writes_nothing(): void
    {
        User::factory()->create();

        $this->artisan('panel:backup', ['--dry-run' => true])->assertExitCode(0);

        $this->assertSame([], $this->backups());
    }

    public function test_the_backup_is_gzip_compressed(): void
    {
        if (! function_exists('gzopen')) {
            $this->markTestSkipped('当前 PHP 没有 zlib，只能写不压缩的 .sql。');
        }

        $this->artisan('panel:backup')->assertExitCode(0);

        $path = $this->backups()[0];

        $this->assertStringEndsWith('.sql.gz', $path);
        $this->assertTrue(
            str_starts_with((string) file_get_contents($path), "\x1f\x8b"),
            '备份文件应该有 gzip 魔数，否则恢复脚本解不开。',
        );
    }

    /* ------------------------------------------------------------------ */
    /* 辅助 */
    /* ------------------------------------------------------------------ */

    /**
     * @return list<string>
     */
    private function backups(): array
    {
        return array_values(glob($this->directory.DIRECTORY_SEPARATOR.'db-*.sql*') ?: []);
    }

    private function readDump(string $path): string
    {
        $raw = (string) file_get_contents($path);

        if (! str_starts_with($raw, "\x1f\x8b")) {
            return $raw;
        }

        $decoded = gzdecode($raw);

        $this->assertIsString($decoded, '备份文件是 gzip，但解不开。');

        return (string) $decoded;
    }
}

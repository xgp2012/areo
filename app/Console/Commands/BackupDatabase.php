<?php

namespace App\Console\Commands;

use DateTimeInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * 把数据库导出成一份可以直接回放的 SQL 备份。
 *
 * 文档一直写着「更新前请手动备份数据库」，但真出事的时候手边往往没有那份备份。
 * 这条命令把备份变成一条能塞进 cron 的动作。
 *
 * 三条硬约束：
 *  - 逐行游标读取，绝不 get()：真实站点上的 traffic_logs 可能是几百万行，
 *    get() 会把它整个装进内存，备份进程先被 OOM 杀掉，备份自然是坏的。
 *  - 值一律走 PDO::quote()：手写转义在 MySQL 与 SQLite 上语义不同（反斜杠、
 *    NO_BACKSLASH_ESCAPES），一个引号就能让恢复出来的数据变形。
 *  - 半成品文件必须删掉：看起来有备份、恢复时才发现是断的，比没有备份更危险。
 */
final class BackupDatabase extends Command
{
    protected $signature = 'panel:backup {--keep=7 : 保留最近几份} {--dry-run : 只报告会导出什么}';

    protected $description = '把数据库导出成 SQL（有 zlib 时 gzip 压缩）备份文件，并清理旧备份';

    /**
     * 可以随时重建、或者体积与业务数据无关的表。
     *
     * cache / cache_locks 是缓存，删了最坏也就是冷启动慢一次；sessions 同理，
     * 而且线上可能有几十万行、单行 payload 几百 KB——塞进备份会让每份备份膨胀
     * 好几倍，却换不来任何恢复价值（用户重新登录一次即可）。
     *
     * @var list<string>
     */
    private const SKIP = ['cache', 'cache_locks', 'sessions'];

    /**
     * 单条 INSERT 里塞多少行。批量写能少几十万次 gzwrite 调用，又不至于让一条
     * 语句长到 MySQL 的 max_allowed_packet 装不下。
     */
    private const ROWS_PER_INSERT = 200;

    public function handle(): int
    {
        $connection = DB::connection();
        $tables = $this->tables();

        if ($tables === []) {
            $this->error('数据库里没有可备份的表，已中止。');

            return self::FAILURE;
        }

        if ((bool) $this->option('dry-run')) {
            return $this->dryRun($tables);
        }

        $directory = (string) config('panel.backup.directory', storage_path('app/backups'));

        if (! $this->ensureDirectory($directory)) {
            return self::FAILURE;
        }

        $gzip = function_exists('gzopen');
        $path = $directory.DIRECTORY_SEPARATOR.'db-'.now()->format('Ymd-His').($gzip ? '.sql.gz' : '.sql');

        $handle = $gzip ? @gzopen($path, 'wb') : @fopen($path, 'wb');

        if ($handle === false) {
            $this->error('无法写入备份文件：'.$path);

            return self::FAILURE;
        }

        $tableCount = 0;
        $rowCount = 0;
        $ok = true;

        try {
            $ok = $this->write($handle, $gzip, $this->header($tables));

            foreach ($tables as $table) {
                if (! $ok) {
                    break;
                }

                [$ok, $rows] = $this->dumpTable($connection, $handle, $gzip, $table);

                if ($ok) {
                    $tableCount++;
                    $rowCount += $rows;
                }
            }
        } catch (Throwable $e) {
            $ok = false;
            $this->error('导出中断：'.$e->getMessage());
        } finally {
            if ($gzip) {
                gzclose($handle);
            } else {
                fclose($handle);
            }
        }

        clearstatcache(true, $path);
        $size = is_file($path) ? (int) filesize($path) : 0;

        if (! $ok || $size === 0) {
            @unlink($path);
            $this->error('备份未完成，已删除半成品文件：'.$path);

            return self::FAILURE;
        }

        $keep = max(1, (int) ($this->option('keep') ?? config('panel.backup.keep', 7)));
        [$deleted, $kept] = $this->prune($directory, $keep);

        $this->info(sprintf(
            '已备份 %d 张表 / %d 行 → %s（%s）',
            $tableCount,
            $rowCount,
            $path,
            $this->humanSize($size),
        ));

        $this->line($deleted > 0
            ? sprintf('清理旧备份：删除 %d 份，保留 %d 份。', $deleted, $kept)
            : sprintf('清理旧备份：无需清理，保留 %d 份。', $kept));

        return self::SUCCESS;
    }

    /**
     * 需要导出的表名（已排除可重建的表）。
     *
     * 第二个参数传 false 是取不带库名前缀的表名：MySQL 上默认会返回 `db.users`，
     * 那样跳过名单、`-- table:` 注释和 getColumnListing() 全都对不上。
     *
     * @return list<string>
     */
    private function tables(): array
    {
        $tables = Schema::getTableListing(null, false);
        sort($tables);

        return array_values(array_filter(
            $tables,
            static fn (string $table): bool => ! in_array($table, self::SKIP, true),
        ));
    }

    /**
     * 只读演练：报出会导出哪些表、各多少行，一个字节都不写。
     *
     * @param  list<string>  $tables
     */
    private function dryRun(array $tables): int
    {
        $rows = 0;

        foreach ($tables as $table) {
            $count = (int) DB::table($table)->count();
            $rows += $count;
            $this->line(sprintf('%s — %d 行', $table, $count));
        }

        $this->newLine();
        $this->line(sprintf(
            '只读演练：将导出 %d 张表 / %d 行到 %s，未写入任何文件。',
            count($tables),
            $rows,
            (string) config('panel.backup.directory', storage_path('app/backups')),
        ));

        return self::SUCCESS;
    }

    /**
     * 导出一张表：一段 `-- table: name` 注释，加上分批的 INSERT。
     *
     * @param  resource  $handle
     * @return array{0: bool, 1: int} 是否成功、写出的行数
     */
    private function dumpTable(Connection $connection, mixed $handle, bool $gzip, string $table): array
    {
        $grammar = $connection->getQueryGrammar();
        $columns = $connection->getSchemaBuilder()->getColumnListing($table);

        if (! $this->write($handle, $gzip, '-- table: '.$table."\n")) {
            return [false, 0];
        }

        if ($columns === []) {
            return [true, 0];
        }

        $prefix = 'INSERT INTO '.$grammar->wrap($table).' ('.implode(', ', array_map(
            static fn (string $column): string => $grammar->wrap($column),
            $columns,
        )).') VALUES ';

        $rows = 0;
        $buffer = [];

        // cursor() 用 PDO 的逐行取数，内存占用与表大小无关；get() 会一次取完。
        foreach (DB::table($table)->cursor() as $record) {
            $values = [];

            foreach ($columns as $column) {
                $values[] = $this->literal($connection, $record->{$column} ?? null);
            }

            $buffer[] = '('.implode(', ', $values).')';
            $rows++;

            if (count($buffer) >= self::ROWS_PER_INSERT) {
                if (! $this->write($handle, $gzip, $prefix.implode(', ', $buffer).";\n")) {
                    return [false, $rows];
                }

                $buffer = [];
            }
        }

        if ($buffer !== [] && ! $this->write($handle, $gzip, $prefix.implode(', ', $buffer).";\n")) {
            return [false, $rows];
        }

        return [true, $rows];
    }

    /**
     * 把一个 PHP 值变成 SQL 字面量。
     *
     * 字符串一律交给 PDO::quote()：它按当前驱动、当前连接的字符集转义，手拼
     * 引号在含反斜杠或 NUL 字节的数据上必然出错，而备份写错是静默的。
     */
    private function literal(Connection $connection, mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            // NaN / INF 没有 SQL 字面量写法，写 NULL 至少恢复时不会炸。
            return is_finite($value) ? (string) $value : 'NULL';
        }

        if ($value instanceof DateTimeInterface) {
            return (string) $connection->getPdo()->quote($value->format('Y-m-d H:i:s'));
        }

        if (is_string($value)) {
            return (string) $connection->getPdo()->quote($value);
        }

        // 数组、二进制对象之类：PDO::quote 处理不了，退到 JSON，
        // 至少写出来的还是合法 SQL，而不是一句语法错误。
        return (string) $connection->getPdo()->quote((string) json_encode($value));
    }

    /**
     * @param  resource  $handle
     */
    private function write(mixed $handle, bool $gzip, string $data): bool
    {
        $written = $gzip ? gzwrite($handle, $data) : fwrite($handle, $data);

        // gzwrite/fwrite 写不完会返回小于 strlen 的字节数，那同样算失败：
        // 悄悄截断的备份和没有备份是一回事。
        return $written === strlen($data);
    }

    /**
     * 按修改时间保留最新的若干份，删掉其余的。
     *
     * @return array{0: int, 1: int} 删除份数、保留份数
     */
    private function prune(string $directory, int $keep): array
    {
        $files = array_values(array_filter(
            glob($directory.DIRECTORY_SEPARATOR.'db-*.sql*') ?: [],
            'is_file',
        ));

        usort($files, static function (string $left, string $right): int {
            $byTime = (@filemtime($right) ?: 0) <=> (@filemtime($left) ?: 0);

            // 同一秒内的文件靠文件名（含时间戳）兜底，保证排序稳定。
            return $byTime !== 0 ? $byTime : strcmp($right, $left);
        });

        $deleted = 0;

        foreach (array_slice($files, $keep) as $file) {
            if (@unlink($file)) {
                $deleted++;
            }
        }

        return [$deleted, min(count($files), $keep)];
    }

    private function ensureDirectory(string $directory): bool
    {
        if (is_dir($directory)) {
            return true;
        }

        if (! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            $this->error('无法创建备份目录：'.$directory);

            return false;
        }

        return true;
    }

    /**
     * @param  list<string>  $tables
     */
    private function header(array $tables): string
    {
        return implode("\n", [
            '-- sspanel 数据库备份',
            '-- 生成时间：'.now()->toDateTimeString(),
            '-- 连接：'.config('database.default'),
            '-- 表：'.implode(', ', $tables),
            '-- 本文件只含数据（INSERT）：恢复前请先执行 php artisan migrate 建好表结构。',
            '',
        ])."\n";
    }

    private function humanSize(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return sprintf('%.1f MB', $bytes / 1048576);
        }

        if ($bytes >= 1024) {
            return sprintf('%.1f KB', $bytes / 1024);
        }

        return $bytes.' B';
    }
}

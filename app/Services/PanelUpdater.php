<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * 面板作为"更新客户端"的全部动作：查版本、下载、备份、覆盖。
 *
 * 更新站是**独立部署的另一个站点**（仓库里的 `updates-site/`），面板只认它
 * 的清单地址，不承担分发职责。这样更新源可以放在任何一台便宜的小机器上，
 * 面板换机器、重装、迁移都不影响更新链。
 */
final class PanelUpdater
{
    /** 会被更新覆盖、因此更新前必须备份的目录。 */
    private const BACKUP_DIRECTORIES = ['app', 'config', 'routes', 'resources', 'database', 'public'];

    /**
     * 解压后绝不允许覆盖的路径。
     *
     * .env 是本机的密钥和数据库口令，storage/ 是运行期数据，node_modules/
     * 和 release/ 是构建产物：发布包里带着它们只会把一台正常的站点弄坏。
     */
    private const SKIPPED_PREFIXES = ['storage/', 'node_modules/', 'release/'];

    /** 同一时间只允许一个更新在跑。 */
    private const UPDATE_LOCK = 'panel:update';

    private const UPDATE_LOCK_SECONDS = 900;

    public function currentVersion(): string
    {
        return (string) config('panel.version');
    }

    /**
     * 更新源地址：后台填的优先，`.env` 里的只作为默认值。
     *
     * 后台可改是刻意的——换更新站不该需要登服务器改 .env 再 config:cache。
     */
    public function sourceUrl(): string
    {
        $saved = Setting::get('update_manifest_url');

        if (is_string($saved) && trim($saved) !== '') {
            return trim($saved);
        }

        return trim((string) config('panel.update.manifest_url'));
    }

    /**
     * 询问更新站有没有更新的版本。
     *
     * 没配置地址时一次网络请求都不发：自建面板没有义务向外报告自己的存在。
     *
     * @return array{configured:bool, current:string, latest:?string, available:bool, manifest:?array, error:?string}
     */
    public function check(): array
    {
        $url = $this->sourceUrl();

        $result = [
            'configured' => false,
            'current' => $this->currentVersion(),
            'latest' => null,
            'available' => false,
            'manifest' => null,
            'error' => null,
        ];

        if ($url === '') {
            return $result;
        }

        $result['configured'] = true;

        try {
            $response = Http::timeout((int) config('panel.update.timeout'))->acceptJson()->get($url);
        } catch (Throwable $exception) {
            $result['error'] = '无法连接更新站：'.$exception->getMessage();

            return $result;
        }

        if (! $response->successful()) {
            $result['error'] = '更新站返回异常状态码 '.$response->status().'。';

            return $result;
        }

        $payload = $response->json();

        if (! is_array($payload) || ! isset($payload['version']) || ! is_scalar($payload['version']) || trim((string) $payload['version']) === '') {
            $result['error'] = '更新清单格式不正确：缺少版本号。';

            return $result;
        }

        $latest = trim((string) $payload['version']);
        $result['latest'] = $latest;
        $result['manifest'] = $payload;

        /*
         * 上游要求的最低 PHP 版本先挡一道：让运维在下载几十兆之前就知道
         * 这台机器根本跑不了新版本，而不是覆盖完文件才发现语法错误。
         */
        $minPhp = trim((string) ($payload['min_php'] ?? ''));

        if ($minPhp !== '' && version_compare(PHP_VERSION, $minPhp, '<')) {
            $result['error'] = '新版本要求 PHP '.$minPhp.'，本机是 '.PHP_VERSION.'，已停止升级。';

            return $result;
        }

        // 只有严格更新才算可用：同版本重装会覆盖运维刚改过的文件，得不偿失。
        $result['available'] = version_compare($latest, $this->currentVersion(), '>');

        return $result;
    }

    /**
     * 把清单指向的归档下载到暂存目录，返回落地文件的绝对路径。
     *
     * 用 sink 流式写盘：发布包动辄几十兆，读进内存再写文件会在小内存的
     * 机器上直接 OOM。
     *
     * @param  array<string, mixed>  $manifest
     */
    public function download(array $manifest): string
    {
        $url = trim((string) ($manifest['download_url'] ?? ''));

        if ($url === '') {
            throw new RuntimeException('更新清单没有提供下载地址。');
        }

        $staging = $this->ensureStagingDirectory();
        $target = $staging.DIRECTORY_SEPARATOR.now()->format('Ymd-His').'-'.$this->fileNameFromUrl($url);

        try {
            /*
             * 下载不能用 check() 那个 8 秒超时：Guzzle 的 timeout 是**整个传输**
             * 的上限，9 MB 的包在 1 Mbps 的机器上要 80 秒，8 秒必然失败。这里给
             * 足时间，另配一个短的连接超时，避免连不上时干等。
             */
            $response = Http::connectTimeout(15)
                ->timeout(max(120, (int) config('panel.update.download_timeout', 600)))
                ->withOptions(['sink' => $target])
                ->get($url);
        } catch (Throwable $exception) {
            @unlink($target);

            throw new RuntimeException('下载更新包失败：'.$exception->getMessage(), 0, $exception);
        }

        if (! $response->successful()) {
            @unlink($target);

            throw new RuntimeException('下载更新包失败：服务器返回状态码 '.$response->status().'。');
        }

        /*
         * sink 只在真实请求里由 Guzzle 落盘；测试用的假响应不会写文件。
         * 这里补写一次，让校验和覆盖逻辑在测试里也走的是真实分支。
         */
        clearstatcache(true, $target);

        if (! is_file($target) || (int) @filesize($target) === 0) {
            if (@file_put_contents($target, $response->body()) === false) {
                throw new RuntimeException('无法写入更新包：'.$target);
            }
        }

        $expected = strtolower(trim((string) ($manifest['sha256'] ?? '')));

        if ($expected !== '') {
            $actual = @hash_file('sha256', $target);

            if (! is_string($actual) || ! hash_equals($expected, strtolower($actual))) {
                @unlink($target);

                throw new RuntimeException('更新包校验失败：SHA-256 与清单不一致，已丢弃下载的文件。');
            }
        }

        return (string) realpath($target);
    }

    /**
     * 备份现有代码后把归档覆盖到站点根目录，再跑迁移和清缓存。
     *
     * 顺序是有讲究的（见 §10.8），改之前先看清楚：
     *
     *   锁 → 校验归档 → 版本交叉校验 → 备份 → 进维护模式 → 覆盖 → 迁移 → 清缓存 → 退维护
     *
     * 维护模式夹住"覆盖 + 迁移"这一段：七千个文件的覆盖期间站点必然半新半旧，
     * 与其让访客撞 500，不如给一个 503 维护页。它一定在 `finally` 里退出——哪怕
     * 迁移失败，站点也得先能访问，运维才知道该修什么。
     *
     * @param  array<string, mixed>  $manifest
     * @return array{ok:bool, logs:list<string>, errors:list<string>}
     */
    public function apply(string $archive, array $manifest): array
    {
        /*
         * 覆盖一个含 vendor 的发布包要写近七千个文件，PHP 默认 30 秒的执行
         * 上限会把这次请求砍在中间——那正是最糟糕的结果：一半新一半旧。
         * 这里明确不设上限，超时由 web 服务器和运维自己盯。
         */
        @set_time_limit(0);

        $logs = [];
        $errors = [];
        $work = null;
        $maintenance = false;
        $lock = null;

        try {
            $lock = Cache::lock(self::UPDATE_LOCK, self::UPDATE_LOCK_SECONDS);

            if (! $lock->get()) {
                throw new RuntimeException('另一个更新正在进行中，请等它结束再试。');
            }

            $staging = $this->ensureStagingDirectory();
            $archivePath = realpath($archive);

            // 只认暂存目录里的文件：否则一个被篡改成 ../../.env 的路径就能
            // 让"更新"覆盖任意文件。
            if ($archivePath === false || ! $this->isInside($archivePath, $staging)) {
                throw new RuntimeException('更新包不在暂存目录内，已拒绝执行。');
            }

            $zip = new ZipArchive;

            if ($zip->open($archivePath) !== true) {
                throw new RuntimeException('更新包无法打开，可能不是有效的 zip 文件。');
            }

            $entries = $this->entries($zip);
            $archiveVersion = $this->entryContents($zip, 'VERSION');
            $zip->close();

            if (! in_array('artisan', $entries, true) || ! $this->hasAppDirectory($entries)) {
                throw new RuntimeException('更新包缺少 artisan 或 app/，不像是一个面板发布包。');
            }

            /*
             * 清单说 1.0.7、包里却写着 1.0.6，说明镜像或发布流程串了版本。
             * 装上去之后面板会一直认为自己是旧版，然后反复提示更新同一个版本。
             *
             * 放在 SHA-256 之前：版本不一致是更常见、也更容易看懂的错，而且
             * 不需要先把整个包哈希一遍。
             */
            $declared = trim((string) ($manifest['version'] ?? ''));

            if ($declared !== '' && $archiveVersion !== null && $archiveVersion !== $declared) {
                throw new RuntimeException(sprintf(
                    '更新包版本不一致：清单写 %s，包内 VERSION 是 %s，已中止。',
                    $declared,
                    $archiveVersion,
                ));
            }

            $expected = strtolower(trim((string) ($manifest['sha256'] ?? '')));

            if ($expected !== '') {
                $actual = @hash_file('sha256', $archivePath);

                if (! is_string($actual) || ! hash_equals($expected, strtolower($actual))) {
                    throw new RuntimeException('更新包校验失败：SHA-256 与清单不一致，未改动任何文件。');
                }
            }

            /*
             * 兜底：测试里永远不该真的覆盖工作区。能走到这一步，说明某条用例
             * 没在校验阶段停下——宁可让那条用例红，也不能把仓库写成发布包的内容。
             *
             * 这条不是洁癖：真的发生过一次，一条"只断言报错文案"的用例一路跑到
             * 覆盖阶段，把测试 zip 里的 artisan 写进了仓库。
             */
            if (app()->runningUnitTests()) {
                throw new RuntimeException('测试环境拒绝执行真实覆盖：请让用例在校验阶段停下。');
            }

            $backup = $this->backup($staging);
            $logs[] = '已备份现有代码：'.$backup;

            $work = $staging.DIRECTORY_SEPARATOR.'staging-'.now()->format('Ymd-His');

            if (! $this->extract($archivePath, $work)) {
                throw new RuntimeException('解压更新包失败。');
            }

            // 覆盖前一刻才进维护模式：前面的步骤都不影响线上。
            Artisan::call('down');
            $maintenance = true;
            $logs[] = '已进入维护模式，覆盖期间访客会看到 503。';

            $overlay = $this->overlay($work, base_path());
            $logs[] = sprintf(
                '已覆盖 %d 个文件（%d 个内容未变，已跳过）。',
                $overlay['copied'],
                $overlay['skipped'],
            );

            $pending = $this->pendingMigrations();

            if ($pending !== []) {
                $logs[] = '待执行迁移：'.implode('、', $pending);
            }

            $exitCode = Artisan::call('migrate', ['--force' => true]);
            $logs[] = trim(Artisan::output());

            if ($exitCode !== 0) {
                throw new RuntimeException(
                    '数据库迁移失败：代码已经是新版本，但表结构还是旧的。请按上面的输出修复后重跑 '
                    .'`php artisan migrate --force`，或用「回滚到上一版」把代码退回去。',
                );
            }

            Artisan::call('optimize:clear');
            $logs[] = trim(Artisan::output());
        } catch (Throwable $exception) {
            $errors[] = $exception->getMessage();
        } finally {
            if ($maintenance) {
                if (Artisan::call('up') === 0) {
                    $logs[] = '已退出维护模式。';
                } else {
                    $errors[] = '维护模式没能自动解除，请手动执行 php artisan up。';
                }
            }

            if ($work !== null) {
                $this->removeDirectory($work);
            }

            $lock?->release();
        }

        return ['ok' => $errors === [], 'logs' => $logs, 'errors' => $errors];
    }

    /**
     * 把最近一次备份覆盖回去。
     *
     * 只回滚**代码**：数据库结构不跟着退（新版本建过的表、加过的列都还在）。
     * 对"新版本起不来"这种事故够用，对"迁移写坏了数据"不管用——那种情况要靠
     * 数据库备份。
     *
     * @return array{ok:bool, logs:list<string>, errors:list<string>}
     */
    public function rollback(): array
    {
        @set_time_limit(0);

        $logs = [];
        $errors = [];
        $work = null;
        $maintenance = false;
        $lock = null;

        try {
            $lock = Cache::lock(self::UPDATE_LOCK, self::UPDATE_LOCK_SECONDS);

            if (! $lock->get()) {
                throw new RuntimeException('有更新正在进行，请等它结束再回滚。');
            }

            $backup = $this->latestBackup();

            if ($backup === null) {
                throw new RuntimeException('暂存目录里没有备份，无法回滚。');
            }

            $logs[] = '使用备份：'.basename($backup);

            $work = $this->ensureStagingDirectory().DIRECTORY_SEPARATOR.'rollback-'.now()->format('Ymd-His');

            if (! $this->extract($backup, $work)) {
                throw new RuntimeException('解压备份失败，代码未改动。');
            }

            Artisan::call('down');
            $maintenance = true;

            $overlay = $this->overlay($work, base_path());
            $logs[] = sprintf('已回滚 %d 个文件（%d 个内容未变，已跳过）。', $overlay['copied'], $overlay['skipped']);

            Artisan::call('optimize:clear');
            $logs[] = trim(Artisan::output());

            $logs[] = '代码已回到备份时的版本；数据库结构没有回退，新版本加过的表和列仍然存在。';
        } catch (Throwable $exception) {
            $errors[] = $exception->getMessage();
        } finally {
            if ($maintenance) {
                if (Artisan::call('up') === 0) {
                    $logs[] = '已退出维护模式。';
                } else {
                    $errors[] = '维护模式没能自动解除，请手动执行 php artisan up。';
                }
            }

            if ($work !== null) {
                $this->removeDirectory($work);
            }

            $lock?->release();
        }

        return ['ok' => $errors === [], 'logs' => $logs, 'errors' => $errors];
    }

    /** 最近一次备份的绝对路径，没有则 null。 */
    public function latestBackup(): ?string
    {
        $files = glob($this->ensureStagingDirectory().DIRECTORY_SEPARATOR.'backup-*.zip') ?: [];

        if ($files === []) {
            return null;
        }

        usort($files, static fn (string $a, string $b): int => (int) filemtime($b) <=> (int) filemtime($a));

        return $files[0];
    }

    /**
     * 读出归档里某个文本条目的内容（去掉 BOM 与空白）。
     *
     * Windows 的编辑器会给 `VERSION` 加 UTF-8 BOM，读出来是 `"\u{FEFF}1.0.7"`，
     * 那样版本比较永远不相等。
     */
    private function entryContents(ZipArchive $zip, string $name): ?string
    {
        $index = $zip->locateName($name);

        if ($index === false) {
            return null;
        }

        $raw = $zip->getFromIndex($index);

        if (! is_string($raw)) {
            return null;
        }

        $clean = trim((string) preg_replace('/^\xEF\xBB\xBF/', '', $raw));

        return $clean === '' ? null : $clean;
    }

    /**
     * 覆盖前先列出待执行的迁移，让运维在日志里看到"这次动了数据库的什么"。
     *
     * 只是预览：拿不到就算了，不能因为它失败就中止更新。
     *
     * @return list<string>
     */
    private function pendingMigrations(): array
    {
        try {
            $migrator = app('migrator');
            $files = $migrator->getMigrationFiles([database_path('migrations')]);
            $names = array_map(
                static fn (string $file): string => $migrator->getMigrationName($file),
                array_values($files),
            );

            return array_values(array_diff($names, $migrator->getRepository()->getRan()));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * 把即将被覆盖的目录打包，出错时运维还能手工回滚。
     */
    private function backup(string $staging): string
    {
        $path = $staging.DIRECTORY_SEPARATOR.'backup-'.now()->format('Ymd-His').'.zip';
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('无法创建备份归档 '.$path.'。');
        }

        try {
            foreach (self::BACKUP_DIRECTORIES as $directory) {
                $root = base_path($directory);

                if (! is_dir($root)) {
                    continue;
                }

                foreach ($this->files($root) as $file) {
                    $relative = $this->relativePath($file, base_path());

                    if ($zip->addFile($file, $relative) !== true) {
                        throw new RuntimeException('备份文件失败：'.$relative.'。');
                    }
                }
            }
        } catch (Throwable $exception) {
            $zip->close();
            @unlink($path);

            throw $exception instanceof RuntimeException
                ? $exception
                : new RuntimeException('备份失败：'.$exception->getMessage(), 0, $exception);
        }

        if ($zip->close() !== true) {
            @unlink($path);

            throw new RuntimeException('备份归档写入失败，已中止更新。');
        }

        return $path;
    }

    private function extract(string $archive, string $destination): bool
    {
        if (! is_dir($destination) && ! @mkdir($destination, 0775, true) && ! is_dir($destination)) {
            throw new RuntimeException('无法创建解压目录 '.$destination.'。');
        }

        $zip = new ZipArchive;

        if ($zip->open($archive) !== true) {
            return false;
        }

        $extracted = $zip->extractTo($destination);
        $zip->close();

        return $extracted;
    }

    /**
     * 把解压出来的文件逐个覆盖到站点根目录。
     *
     * 内容与目标相同的文件直接跳过：一次补丁更新里绝大多数文件（vendor、
     * 字体、没动过的源码）都是原样，写它们既慢又拉长了"半新半旧"的窗口。
     *
     * @return array{copied:int, skipped:int}
     */
    private function overlay(string $work, string $base): array
    {
        $copied = 0;
        $skipped = 0;

        foreach ($this->files($work) as $file) {
            $relative = $this->relativePath($file, $work);

            if ($this->isSkipped($relative)) {
                continue;
            }

            $target = rtrim($base, '\\/').DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);

            if ($this->sameContent($file, $target)) {
                $skipped++;

                continue;
            }

            $directory = dirname($target);

            if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
                throw new RuntimeException('无法创建目录 '.$directory.'。');
            }

            if (! @copy($file, $target)) {
                throw new RuntimeException('覆盖文件失败：'.$relative.'。');
            }

            $copied++;
        }

        return ['copied' => $copied, 'skipped' => $skipped];
    }

    /**
     * 两个文件内容是否一致。
     *
     * 先比大小：绝大多数不同的文件在这一步就能排除，省掉两次哈希。
     */
    private function sameContent(string $source, string $target): bool
    {
        if (! is_file($target)) {
            return false;
        }

        $sourceSize = @filesize($source);
        $targetSize = @filesize($target);

        if ($sourceSize === false || $targetSize === false || $sourceSize !== $targetSize) {
            return false;
        }

        $algorithm = in_array('xxh128', hash_algos(), true) ? 'xxh128' : 'md5';

        return @hash_file($algorithm, $source) === @hash_file($algorithm, $target);
    }

    private function isSkipped(string $relative): bool
    {
        // .env 系列（含 .env.example）一律不覆盖：里面的密钥属于这台服务器。
        if ($relative === '.env' || str_starts_with($relative, '.env.')) {
            return true;
        }

        foreach (self::SKIPPED_PREFIXES as $prefix) {
            if (str_starts_with($relative, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function entries(ZipArchive $zip): array
    {
        $entries = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);

            if (is_string($name)) {
                $entries[] = $name;
            }
        }

        return $entries;
    }

    /**
     * @param  list<string>  $entries
     */
    private function hasAppDirectory(array $entries): bool
    {
        foreach ($entries as $entry) {
            if ($entry === 'app' || str_starts_with($entry, 'app/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function files(string $directory): array
    {
        $files = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    private function relativePath(string $file, string $root): string
    {
        return str_replace('\\', '/', substr($file, strlen(rtrim($root, '\\/')) + 1));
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

    private function isInside(string $path, string $directory): bool
    {
        $path = $this->normalizePath($path);
        $directory = rtrim($this->normalizePath($directory), '/');

        return $path === $directory || str_starts_with($path, $directory.'/');
    }

    private function normalizePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        // Windows 路径不区分大小写，realpath 给出的大小写不一定和配置一致。
        return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
    }

    private function fileNameFromUrl(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $name = basename(str_replace('\\', '/', $path));

        if ($name === '' || $name === '.' || $name === '..') {
            return 'panel.zip';
        }

        return $name;
    }

    private function stagingDirectory(): string
    {
        $configured = trim((string) config('panel.update.staging'));

        return $configured === '' ? storage_path('app/updates') : $configured;
    }

    private function ensureStagingDirectory(): string
    {
        $directory = $this->stagingDirectory();

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException('无法创建更新暂存目录 '.$directory.'。');
        }

        return (string) realpath($directory);
    }
}

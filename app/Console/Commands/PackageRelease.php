<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Process\Process;
use Throwable;
use ZipArchive;

/**
 * Build an uploadable archive: application code, vendor and the Vite build.
 *
 * The point is that the target server needs neither Composer nor Node.js — the
 * archive already contains vendor/ and public/build, so the operator uploads,
 * unzips and opens /install in a browser.
 */
class PackageRelease extends Command
{
    protected $signature = 'panel:package
                            {--output= : 归档保存路径，默认为 release/aero-panel-{timestamp}.zip}
                            {--with-vendor : 包含 vendor 目录（无 Composer 的服务器必须包含）}
                            {--dev : 包含测试文件（默认排除）}';

    protected $description = '打包可直接上传的发布归档（含 public/build，可选含 vendor）';

    /**
     * Development packages that must never reach a release archive.
     *
     * laravel/boost is the dangerous one: its service provider is auto-discovered
     * and calls AgentDetector, which probes paths like /opt/.devin with a plain
     * file_exists(). Hosting panels run PHP with open_basedir, so every request
     * then dies with "file_exists(): open_basedir restriction in effect".
     */
    private const FORBIDDEN_VENDOR_PATHS = [
        'vendor/laravel/boost',
        'vendor/laravel/agent-detector',
        'vendor/phpunit',
        'vendor/laravel/pint',
        'vendor/fakerphp',
        'vendor/mockery',
        // Only collision is a dev dependency; nunomaduro/termwind is required
        // by the framework itself and must stay.
        'vendor/nunomaduro/collision',
    ];

    /** Temporary directory holding the production-only vendor, if built. */
    private ?string $vendorWorkspace = null;

    public function handle(): int
    {
        if (! is_file(public_path('build/manifest.json'))) {
            $this->error('public/build/manifest.json 不存在。请先在本地执行 npm run build，否则打包出来的站点没有样式。');

            return self::FAILURE;
        }

        if (! is_file(base_path('vendor/autoload.php'))) {
            $this->error('vendor/autoload.php 不存在，请先执行 composer install。');

            return self::FAILURE;
        }

        $output = $this->resolveOutputPath();

        if ($output === null) {
            return self::FAILURE;
        }

        $excludes = (array) config('panel.release.exclude', []);
        $withVendor = (bool) $this->option('with-vendor');
        $withDev = (bool) $this->option('dev');

        $archive = new ZipArchive;

        if ($archive->open($output, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            $this->error('无法创建归档 '.$output);

            return self::FAILURE;
        }

        $added = 0;
        $skipped = 0;

        try {
            $productionVendor = $withVendor ? $this->buildProductionVendor() : null;

            /*
             * Finder skips dotfiles by default, which would silently drop
             * .env.example (the installer needs it as a template) and
             * public/.htaccess (Apache needs it for pretty URLs). Walk the tree
             * ourselves instead of trusting the default ignore rules.
             */
            $files = Finder::create()
                ->files()
                ->in(base_path())
                ->ignoreDotFiles(false)
                ->ignoreVCS(true)
                ->filter(static fn (SplFileInfo $file): bool => $file->isFile());

            /** @var SplFileInfo $file */
            foreach ($files as $file) {
                $relative = str_replace('\\', '/', $file->getRelativePathname());

                // A production vendor is shipped separately, from its own tree.
                if (str_starts_with($relative, 'vendor/') && $productionVendor !== null) {
                    continue;
                }

                if (! $withVendor && str_starts_with($relative, 'vendor/')) {
                    continue;
                }

                /*
                 * The test suite is what --dev exists for, so it wins over the
                 * release exclude list; without the flag it is dropped either
                 * way (phpunit.xml is also listed in config/panel.php).
                 */
                $devFile = str_starts_with($relative, 'tests/') || $relative === 'phpunit.xml';

                if ($devFile && ! $withDev) {
                    continue;
                }

                if (! $devFile && $this->isExcluded($relative, $excludes)) {
                    $skipped++;

                    continue;
                }

                $archive->addFile($file->getPathname(), $relative);
                $added++;
            }

            if ($productionVendor !== null) {
                $added += $this->addVendorTree($archive, $productionVendor);
            }

            // Directories the target needs even when they are empty in git.
            foreach ([
                'storage/app/public',
                'storage/framework/cache/data',
                'storage/framework/sessions',
                'storage/framework/views',
                'storage/logs',
                'bootstrap/cache',
            ] as $directory) {
                $archive->addEmptyDir($directory);
            }
        } finally {
            $archive->close();
            $this->removeVendorWorkspace();
        }

        /*
         * Verification decides the exit code. A package that is missing the
         * installer, the Vite manifest or a working vendor/autoload.php — or
         * that carries laravel/boost into a production tree — must never be
         * reported as a successful build.
         */
        if (! $this->verifyArchive($output, $withVendor)) {
            $this->error('归档校验未通过，请勿上传：'.$output);

            return self::FAILURE;
        }

        $size = is_file($output) ? (int) filesize($output) : 0;

        $this->info('归档已生成：'.$output);
        $this->line(sprintf('  文件 %d 个，跳过排除项 %d 个，大小 %.1f MB', $added, $skipped, $size / 1048576));

        if (! $withVendor) {
            $this->warn('  未包含 vendor：目标服务器必须能执行 composer install --no-dev。');
        }

        $this->newLine();
        $this->line('目标服务器：解压到站点根目录 → 将网站运行目录指向 public → 浏览器打开 /install。');
        $this->line('服务器无需安装 Node.js，前端资源已在 public/build 中。');

        return self::SUCCESS;
    }

    /** @return int number of files added */
    private function addVendorTree(ZipArchive $archive, string $vendorRoot): int
    {
        $added = 0;

        $files = Finder::create()
            ->files()
            ->in($vendorRoot)
            ->ignoreDotFiles(false)
            ->ignoreVCS(true);

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            $relative = 'vendor/'.str_replace('\\', '/', $file->getRelativePathname());
            $archive->addFile($file->getPathname(), $relative);
            $added++;
        }

        return $added;
    }

    /**
     * Rebuild vendor from the lock file with `--no-dev`.
     *
     * Shipping the developer's own vendor would drag laravel/boost, phpunit and
     * faker onto the server: several thousand files that production never needs,
     * and at least one of them actively breaks under open_basedir.
     *
     * Returns the vendor directory of the temporary workspace, or null when
     * Composer cannot be run — the caller then falls back to the local vendor.
     */
    private function buildProductionVendor(): ?string
    {
        $composer = $this->composerCommand();

        if ($composer === null) {
            $this->warn('  未找到 composer，将直接打包本地 vendor（可能包含开发依赖）。');
            $this->warn('  建议先执行 composer install --no-dev 后再打包。');

            return null;
        }

        $workspace = sys_get_temp_dir().'/aero-package-'.bin2hex(random_bytes(4));

        if (! @mkdir($workspace, 0775, true) && ! is_dir($workspace)) {
            $this->warn('  无法创建临时目录，将直接打包本地 vendor。');

            return null;
        }

        foreach (['composer.json', 'composer.lock'] as $file) {
            if (! @copy(base_path($file), $workspace.'/'.$file)) {
                $this->warn('  无法复制 '.$file.'，将直接打包本地 vendor。');
                $this->removeDirectory($workspace);

                return null;
            }
        }

        $this->line('  正在生成仅含生产依赖的 vendor（composer install --no-dev）…');

        try {
            $process = Process::fromShellCommandline(
                $composer.' install --no-dev --no-scripts --no-interaction --prefer-dist 2>&1',
                $workspace,
                null,
                null,
                1800,
            );

            $process->run();
        } catch (Throwable $exception) {
            $this->warn('  composer 执行失败：'.$exception->getMessage());
            $this->removeDirectory($workspace);

            return null;
        }

        if (! $process->isSuccessful() || ! is_file($workspace.'/vendor/autoload.php')) {
            $this->warn('  composer install --no-dev 失败，将直接打包本地 vendor。');
            $this->removeDirectory($workspace);

            return null;
        }

        $this->vendorWorkspace = $workspace;

        return $workspace.'/vendor';
    }

    /** Locate a usable composer executable, or null. */
    private function composerCommand(): ?string
    {
        $candidates = [
            (string) getenv('COMPOSER_BINARY'),
            base_path('composer.phar'),
        ];

        foreach ($candidates as $candidate) {
            $candidate = trim($candidate);

            if ($candidate === '') {
                continue;
            }

            if (str_ends_with(strtolower($candidate), '.phar') && is_file($candidate)) {
                return escapeshellarg(PHP_BINARY).' '.escapeshellarg($candidate);
            }

            if (is_file($candidate)) {
                return escapeshellarg($candidate);
            }
        }

        // Fall back to whatever is on PATH.
        return 'composer';
    }

    private function removeVendorWorkspace(): void
    {
        if ($this->vendorWorkspace === null) {
            return;
        }

        $this->removeDirectory($this->vendorWorkspace);
        $this->vendorWorkspace = null;
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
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

    private function resolveOutputPath(): ?string
    {
        $option = trim((string) $this->option('output'));
        $output = $option === ''
            ? base_path('release/aero-panel-'.date('Ymd-His').'.zip')
            : (preg_match('/^[A-Za-z]:[\\\\\/]/', $option) === 1 || str_starts_with($option, '/')
                ? $option
                : base_path($option));

        $directory = dirname($output);

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            $this->error('无法创建目录 '.$directory);

            return null;
        }

        return $output;
    }

    /**
     * Fail loudly if the archive is missing something the target needs, rather
     * than letting the operator discover it on the server.
     *
     * Returns false when the archive must not be shipped. That is what makes
     * `panel:package` exit non-zero: it used to print a warning about a missing
     * vendor/autoload.php (or a bundled laravel/boost) and still report success,
     * so a broken archive looked exactly like a good one.
     *
     * @param  bool  $expectsVendor  vendor/autoload.php is only a critical file
     *                               when the archive is meant to carry vendor;
     *                               without --with-vendor the target runs
     *                               composer install itself.
     */
    public function verifyArchive(string $path, bool $expectsVendor = true): bool
    {
        $archive = new ZipArchive;

        if ($archive->open($path) !== true) {
            $this->error('无法重新打开归档做校验：'.$path);

            return false;
        }

        $names = [];

        for ($index = 0; $index < $archive->numFiles; $index++) {
            $names[] = (string) $archive->getNameIndex($index);
        }

        $archive->close();

        $required = [
            '.env.example',
            'artisan',
            'public/index.php',
            'public/build/manifest.json',
            'resources/views/installer.php',
            'routes/install.php',
        ];

        if ($expectsVendor) {
            $required[] = 'vendor/autoload.php';
        }

        $missing = array_values(array_diff($required, $names));
        $ok = true;

        if ($missing !== []) {
            $this->error('归档缺少关键文件：'.implode(', ', $missing));
            $ok = false;
        }

        foreach (['.env', 'database/database.sqlite', 'storage/app/install.lock', 'storage/app/installer.token'] as $forbidden) {
            if (in_array($forbidden, $names, true)) {
                $this->warn("  警告：归档包含 {$forbidden}，上传前请确认它应当存在。");
            }
        }

        foreach (self::FORBIDDEN_VENDOR_PATHS as $forbidden) {
            foreach ($names as $name) {
                if (str_starts_with($name, $forbidden.'/')) {
                    $this->error("归档包含开发依赖 {$forbidden}，在 open_basedir 环境下会导致 500。请用 --with-vendor 重新打包（会执行 composer install --no-dev）。");
                    $ok = false;

                    break;
                }
            }
        }

        return $ok;
    }

    /** @param list<string> $excludes */
    private function isExcluded(string $relative, array $excludes): bool
    {
        foreach ($excludes as $exclude) {
            $exclude = trim(str_replace('\\', '/', (string) $exclude), '/');

            if ($exclude === '') {
                continue;
            }

            if ($relative === $exclude || str_starts_with($relative, $exclude.'/')) {
                return true;
            }
        }

        return false;
    }
}

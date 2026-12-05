<?php

namespace App\Console\Commands;

use App\Support\Installer;
use Illuminate\Console\Command;

/**
 * Mark the panel as installed without running the web wizard.
 *
 * Needed when the database was migrated and provisioned some other way (an
 * existing deployment, a restored dump, local development against the demo
 * seeder). Without a lock the panel redirects every request to /install.
 */
class LockInstaller extends Command
{
    protected $signature = 'panel:lock-installer
                            {--email= : 管理员邮箱，仅写入锁文件用于追溯}';

    protected $description = '写入安装锁，关闭 /install（数据库已由其他方式准备好时使用）';

    public function handle(Installer $installer): int
    {
        $lock = $installer->lockPath();

        if (is_file($lock)) {
            $this->info('安装锁已存在：'.$lock);

            return self::SUCCESS;
        }

        $directory = dirname($lock);

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            $this->error('无法创建目录 '.$directory);

            return self::FAILURE;
        }

        $payload = [
            'installed_at' => now()->toIso8601String(),
            'admin_email' => (string) ($this->option('email') ?: 'unknown'),
            'app_url' => (string) config('app.url'),
            'php_version' => PHP_VERSION,
            'server' => Installer::serverFingerprint(),
            'source' => 'artisan panel:lock-installer',
        ];

        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($json === false || @file_put_contents($lock, $json, LOCK_EX) === false) {
            $this->error('无法写入 '.$lock);

            return self::FAILURE;
        }

        @chmod($lock, 0600);

        $this->info('安装锁已写入：'.$lock);
        $this->line('/install 现在会返回 404。如需重新开放：php artisan panel:unlock-installer');

        return self::SUCCESS;
    }
}

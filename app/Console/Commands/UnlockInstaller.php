<?php

namespace App\Console\Commands;

use App\Support\Installer;
use Illuminate\Console\Command;

/**
 * Re-open the web installer on an already installed panel.
 *
 * Deliberately a terminal-only command: an HTTP route that deletes the install
 * lock would let anyone re-run the installer against a live database.
 */
class UnlockInstaller extends Command
{
    protected $signature = 'panel:unlock-installer {--force : 不询问直接删除安装锁}';

    protected $description = '删除安装锁，使 /install 重新可用（需在服务器终端执行）';

    public function handle(Installer $installer): int
    {
        $lock = $installer->lockPath();

        if (! is_file($lock)) {
            $this->info('未检测到安装锁，/install 已经可用。');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('删除安装锁后，任何访问 /install 的人都能重装并覆盖数据库。确认继续？')) {
            $this->line('已取消。');

            return self::SUCCESS;
        }

        if (! @unlink($lock)) {
            $this->error('无法删除 '.$lock.'，请手动删除。');

            return self::FAILURE;
        }

        $this->info('安装锁已删除。');
        $this->warn('请在完成安装后重新访问 /install 生成新的锁，或手动恢复安装锁文件。');

        return self::SUCCESS;
    }
}

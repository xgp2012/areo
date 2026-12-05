<?php

namespace Tests;

use App\Support\Installer;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        /*
         * Until an install lock exists the panel redirects every request to
         * /install. The lock is written under storage/framework/testing so a
         * test run never touches the real storage/app/install.lock.
         *
         * The lock carries this machine's fingerprint, otherwise the installer
         * would (correctly) treat it as left over from another server and
         * reopen the wizard.
         */
        $lock = storage_path('framework/testing/install.lock');

        if (! is_dir(dirname($lock))) {
            mkdir(dirname($lock), 0775, true);
        }

        file_put_contents($lock, json_encode([
            'installed_at' => now()->toIso8601String(),
            'server' => Installer::serverFingerprint(),
        ]));

        config([
            'panel.install_lock' => $lock,
            'panel.env_path' => storage_path('framework/testing/.env'),
            'panel.install_token' => storage_path('framework/testing/installer.token'),
        ]);
    }
}

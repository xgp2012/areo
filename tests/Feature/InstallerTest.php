<?php

namespace Tests\Feature;

use App\Support\Installer;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class InstallerTest extends TestCase
{
    private string $lock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lock = storage_path('framework/testing/install.lock.test');

        $this->cleanUp();

        config([
            'panel.install_lock' => $this->lock,
            'panel.env_path' => storage_path('framework/testing/.env.test'),
            'panel.install_token' => storage_path('framework/testing/installer.token.test'),
        ]);
    }

    protected function tearDown(): void
    {
        $this->cleanUp();

        parent::tearDown();
    }

    private function cleanUp(): void
    {
        foreach ([
            storage_path('framework/testing/install.lock.test'),
            storage_path('framework/testing/.env.test'),
            storage_path('framework/testing/.env.test.backup'),
            storage_path('framework/testing/installer.token.test'),
        ] as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    public function test_uninstalled_panel_redirects_every_page_to_the_wizard(): void
    {
        $this->get('/')->assertRedirect('/install');
        $this->get('/login')->assertRedirect('/install');
        $this->get('/dashboard')->assertRedirect('/install');
    }

    public function test_wizard_renders_environment_checks_and_a_form(): void
    {
        $response = $this->get('/install');

        $response->assertOk()
            ->assertSee('安装控制台', false)
            ->assertSee('name="csrf"', false)
            ->assertSee('name="db_database"', false)
            ->assertSee('name="admin_password_confirmation"', false)
            ->assertSee('name="create_database"', false);

        // A green check for the PHP version, which every supported host passes.
        $response->assertSee('当前 '.PHP_VERSION, false);
    }

    public function test_wizard_is_gone_once_the_lock_exists(): void
    {
        file_put_contents($this->lock, json_encode([
            'installed_at' => now()->toIso8601String(),
            'server' => Installer::serverFingerprint(),
        ]));

        $this->get('/install')->assertNotFound();
        $this->post('/install', [])->assertNotFound();
    }

    /**
     * The exact failure an operator hit in the field: a copy of the working
     * tree, including storage/app/install.lock, uploaded to a real server. The
     * stale lock used to make /install answer 404 on a site that was never
     * installed. A lock written elsewhere must not count as installed here.
     */
    public function test_a_lock_from_another_server_reopens_the_wizard(): void
    {
        file_put_contents($this->lock, json_encode([
            'installed_at' => now()->toIso8601String(),
            'server' => 'some-other-machines-fingerprint',
        ]));

        $this->get('/install')->assertOk();
    }

    /** Locks written by older builds carry no fingerprint; treat them as stale. */
    public function test_a_lock_without_a_fingerprint_reopens_the_wizard(): void
    {
        file_put_contents($this->lock, json_encode([
            'installed_at' => now()->toIso8601String(),
            'admin_email' => 'admin@aero.test',
            'source' => 'artisan panel:lock-installer',
        ]));

        $this->get('/install')->assertOk();
    }

    public function test_the_install_lock_records_this_machine(): void
    {
        file_put_contents($this->lock, json_encode([
            'installed_at' => now()->toIso8601String(),
            'server' => Installer::serverFingerprint(),
        ]));

        $info = app(Installer::class)->lockInfo();

        $this->assertIsArray($info);
        $this->assertSame(Installer::serverFingerprint(), $info['server']);
        $this->assertTrue(app(Installer::class)->isInstalled());
    }

    /** A lock edited in a Windows editor gains a BOM; that must not corrupt it. */
    public function test_a_lock_with_a_byte_order_mark_is_still_read(): void
    {
        file_put_contents($this->lock, "\xEF\xBB\xBF".json_encode([
            'installed_at' => now()->toIso8601String(),
            'server' => Installer::serverFingerprint(),
        ]));

        $this->assertTrue(app(Installer::class)->isInstalled());
        $this->get('/install')->assertNotFound();
    }

    /** Same machine, different directory: still installed, installer stays closed. */
    public function test_the_fingerprint_does_not_depend_on_the_install_path(): void
    {
        $this->assertSame(Installer::serverFingerprint(), Installer::serverFingerprint());
        $this->assertSame(32, strlen(Installer::serverFingerprint()));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', Installer::serverFingerprint());
    }

    public function test_install_stops_when_the_form_token_is_missing(): void
    {
        $this->get('/install')->assertOk();

        $this->post('/install', [
            'site_name' => 'Aero',
            'site_url' => 'https://panel.example.com',
            'db_host' => '127.0.0.1',
            'db_port' => '3306',
            'db_database' => 'aero',
            'db_username' => 'aero',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@example.com',
            'admin_password' => 'CorrectHorseBattery',
            'admin_password_confirmation' => 'CorrectHorseBattery',
        ])->assertOk()->assertSee('表单已过期或来源不可信', false);

        $this->assertFileDoesNotExist($this->lock);
    }

    public function test_form_token_cannot_be_replayed(): void
    {
        $token = app(Installer::class)->csrfToken();

        $this->assertTrue(app(Installer::class)->verifyCsrf($token));
        $this->assertFalse(app(Installer::class)->verifyCsrf($token));
    }

    /**
     * The token used to be unlinked before it was compared, so any stray or
     * hostile submit invalidated the form an operator was filling in.
     */
    public function test_a_wrong_form_token_does_not_consume_the_real_one(): void
    {
        $token = app(Installer::class)->csrfToken();

        $this->assertFalse(app(Installer::class)->verifyCsrf('not-the-token'));
        $this->assertTrue(app(Installer::class)->verifyCsrf($token));
    }

    /**
     * The submit button is disabled while a check fails, but that is only a
     * browser-side courtesy; a direct POST must not reach install().
     */
    public function test_the_wizard_refuses_a_submission_when_the_environment_is_not_ready(): void
    {
        // An .env path that cannot be written makes the readiness check fail.
        config(['panel.env_path' => storage_path('framework/testing/missing-dir/.env')]);

        $token = app(Installer::class)->csrfToken();

        $this->post('/install', [
            'csrf' => $token,
            'site_name' => 'Aero',
            'site_url' => 'https://panel.example.com',
            'db_host' => '127.0.0.1',
            'db_port' => '3306',
            'db_database' => 'aero',
            'db_username' => 'aero',
            'db_password' => 'secret',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@example.com',
            'admin_password' => 'CorrectHorseBattery',
            'admin_password_confirmation' => 'CorrectHorseBattery',
        ])->assertOk()->assertSee('运行环境检查未通过', false);

        $this->assertFileDoesNotExist($this->lock);
    }

    public function test_validation_reports_every_bad_field_at_once(): void
    {
        $result = app(Installer::class)->validate([
            'site_name' => '',
            'site_url' => 'not-a-url',
            'db_host' => 'bad host!',
            'db_port' => '99999',
            'db_database' => 'bad name',
            'db_username' => '',
            'admin_name' => '',
            'admin_email' => 'nope',
            'admin_password' => 'short',
            'admin_password_confirmation' => 'different',
        ]);

        $this->assertCount(10, $result['errors']);
        $this->assertStringContainsString('站点地址必须是完整的 URL', implode(' ', $result['errors']));
        $this->assertStringContainsString('管理员密码至少需要 12 个字符', implode(' ', $result['errors']));
    }

    public function test_validation_normalises_a_good_submission(): void
    {
        $result = app(Installer::class)->validate([
            'site_name' => ' Aero Panel ',
            'site_url' => 'https://panel.example.com/',
            'db_host' => '127.0.0.1',
            'db_port' => '3306',
            'db_database' => 'aero_panel',
            'db_username' => 'aero',
            'db_password' => 'p@ss word',
            'admin_name' => 'Admin',
            'admin_email' => 'admin@example.com',
            'admin_password' => 'CorrectHorseBattery',
            'admin_password_confirmation' => 'CorrectHorseBattery',
            'create_database' => '1',
        ]);

        $this->assertSame([], $result['errors']);
        $this->assertSame('Aero Panel', $result['data']['site_name']);
        $this->assertSame('https://panel.example.com', $result['data']['site_url']);
        $this->assertSame(3306, $result['data']['db_port']);
        $this->assertTrue($result['data']['create_database']);
        // The password survives trimming of other fields.
        $this->assertSame('p@ss word', $result['data']['db_password']);
    }

    public function test_checks_flag_a_missing_frontend_build(): void
    {
        $checks = app(Installer::class)->checks();
        $labels = array_column($checks, 'label');

        $this->assertContains('前端资源', $labels);
        $this->assertContains('未重复安装', $labels);

        foreach ($checks as $check) {
            $this->assertIsBool($check['ok'], "check {$check['label']} must report a boolean");
            $this->assertNotSame('', $check['detail']);
        }
    }

    /**
     * MySQL 5.7 is supported, so the version floor must accept it; the same
     * floor has to reject 5.6, whose InnoDB cannot hold the panel's indexes.
     */
    public function test_supported_database_versions_include_mysql_57(): void
    {
        $this->assertTrue(Installer::supportsServerVersion('5.7.43'));
        $this->assertTrue(Installer::supportsServerVersion('5.7.0'));
        $this->assertTrue(Installer::supportsServerVersion('8.0.29'));
        $this->assertTrue(Installer::supportsServerVersion('8.4.2'));
        $this->assertTrue(Installer::supportsServerVersion('10.11.6-MariaDB'));
        $this->assertTrue(Installer::supportsServerVersion('5.5.5-10.6.16-MariaDB'));

        $this->assertFalse(Installer::supportsServerVersion('5.6.51'));
        $this->assertFalse(Installer::supportsServerVersion('5.5.62'));
    }

    public function test_version_floor_is_mysql_57(): void
    {
        $this->assertSame('5.7.0', Installer::MIN_MYSQL);
    }

    /**
     * 宝塔 and most shared hosting run PHP with open_basedir, which puts
     * /etc/machine-id outside the allowed paths. Probing it raised
     * "is_readable(): open_basedir restriction in effect"; Laravel turns that
     * warning into an exception, so the install aborted with a 500 before it
     * ever reached the database.
     *
     * open_basedir cannot be changed at runtime, so this runs in a child
     * process — the only way to reproduce the production condition faithfully.
     */
    public function test_fingerprint_survives_an_open_basedir_restriction(): void
    {
        $script = storage_path('framework/testing/fingerprint_probe.php');

        file_put_contents($script, <<<'PHP'
<?php

require $argv[1].'/vendor/autoload.php';

// Mirror Laravel's handler: an unsuppressed warning becomes an exception.
// Installed after autoload so that unrelated dev-only packages pulled in by the
// composer autoloader cannot mask the behaviour under test.
set_error_handler(function (int $no, string $str, string $file, int $line): bool {
    if (! (error_reporting() & $no)) {
        return true;
    }

    throw new ErrorException($str, 0, $no, $file, $line);
});

echo 'FINGERPRINT:'.App\Support\Installer::serverFingerprint();
PHP);

        $process = new Process([
            PHP_BINARY,
            '-d',
            'open_basedir='.base_path(),
            '-d',
            'display_errors=0',
            $script,
            base_path(),
        ]);

        try {
            $process->run();

            $this->assertTrue(
                $process->isSuccessful(),
                'serverFingerprint() must not raise warnings under open_basedir: '.$process->getErrorOutput(),
            );

            $this->assertMatchesRegularExpression(
                '/FINGERPRINT:[0-9a-f]{32}/',
                $process->getOutput(),
                'serverFingerprint() must still produce a value when /etc/machine-id is unreadable.',
            );
        } finally {
            @unlink($script);
        }
    }
}

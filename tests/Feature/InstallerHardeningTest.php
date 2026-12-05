<?php

namespace Tests\Feature;

use App\Console\Commands\PackageRelease;
use App\Support\Installer;
use Illuminate\Console\OutputStyle;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;
use ZipArchive;

/**
 * Regressions for the installer and the release packager.
 *
 * Each test here pins a defect that was reachable in production:
 *  - a stranger's page view rotated the operator's one-shot form token;
 *  - APP_URL came from a hidden field fed by the (spoofable) Host header;
 *  - an interrupted install left panel tables that a retry could never rebuild;
 *  - panel:package reported success for archives it had just rejected;
 *  - the release archive shipped development-only files.
 */
class InstallerHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const PANEL_MIGRATION = '2026_01_01_000000_create_panel_tables';

    /** Everything an archive must carry to be installable on a bare server. */
    private const CRITICAL_FILES = [
        '.env.example',
        'artisan',
        'public/index.php',
        'public/build/manifest.json',
        'resources/views/installer.php',
        'routes/install.php',
        'vendor/autoload.php',
    ];

    private string $lock;

    private string $token;

    /** @var list<string> */
    private array $tempArchives = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->lock = storage_path('framework/testing/install.lock.hardening');
        $this->token = storage_path('framework/testing/installer.token.hardening');

        $this->cleanUp();

        config([
            'panel.install_lock' => $this->lock,
            'panel.env_path' => storage_path('framework/testing/.env.hardening'),
            'panel.install_token' => $this->token,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempArchives as $archive) {
            if (is_file($archive)) {
                @unlink($archive);
            }
        }

        $this->tempArchives = [];

        $this->cleanUp();

        parent::tearDown();
    }

    private function cleanUp(): void
    {
        foreach ([
            storage_path('framework/testing/install.lock.hardening'),
            storage_path('framework/testing/.env.hardening'),
            storage_path('framework/testing/installer.token.hardening'),
        ] as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    /* --------------------------------------------------------------------- */
    /* Defect 1: a stranger's page view must not invalidate the operator form */
    /* --------------------------------------------------------------------- */

    public function test_page_views_do_not_rotate_an_existing_form_token(): void
    {
        $installer = app(Installer::class);

        $first = $installer->csrfToken();
        $this->assertNotSame('', $first);

        // Rendering the page again — by anyone, including a stranger who never
        // submits — must hand back the same token.
        $this->assertSame($first, $installer->csrfToken());

        $this->get('/install')->assertOk()->assertSee($first, false);

        $this->assertSame($first, $installer->csrfToken());

        // And the form the operator already has open is still valid.
        $this->assertTrue($installer->verifyCsrf($first));
    }

    public function test_an_empty_token_file_is_replaced_instead_of_returned(): void
    {
        file_put_contents($this->token, '');

        $token = app(Installer::class)->csrfToken();

        $this->assertNotSame('', $token);
        $this->assertSame($token, trim((string) file_get_contents($this->token)));
        $this->assertTrue(app(Installer::class)->verifyCsrf($token));
    }

    public function test_a_used_token_stays_single_use(): void
    {
        $installer = app(Installer::class);
        $token = $installer->csrfToken();

        $this->assertTrue($installer->verifyCsrf($token));
        $this->assertFileDoesNotExist($this->token);
        $this->assertFalse($installer->verifyCsrf($token));

        // A later page view mints a new token; the spent one never comes back.
        $fresh = $installer->csrfToken();

        $this->assertNotSame($token, $fresh);
        $this->assertNotSame('', $fresh);
        $this->assertTrue($installer->verifyCsrf($fresh));
    }

    /* --------------------------------------------------------------------- */
    /* Defect 2: site_url must be visible, not a hidden Host-derived field */
    /* --------------------------------------------------------------------- */

    public function test_the_installer_page_exposes_an_editable_site_url(): void
    {
        $response = $this->get('/install');

        $response->assertOk()
            ->assertSee('站点地址', false)
            ->assertSee('name="site_url"', false)
            ->assertSee('已按当前访问地址填好', false);

        $html = (string) $response->getContent();

        // Exactly one field, and it is a text input the operator can see and
        // correct: the guessed URL is only a pre-filled default.
        $this->assertSame(1, substr_count($html, 'name="site_url"'));
        $this->assertMatchesRegularExpression(
            '/<input id="site_url" name="site_url" type="text" value="https?:\/\/[^"]+"/',
            $html,
        );
        $this->assertStringNotContainsString('<input type="hidden" name="site_url"', $html);
    }

    /* --------------------------------------------------------------------- */
    /* Defect 3: a half-finished install must be recognised and rebuilt */
    /* --------------------------------------------------------------------- */

    public function test_a_half_finished_panel_schema_is_recognised_as_partial(): void
    {
        // The state a timed-out install leaves behind: the framework migrations
        // are recorded, create_panel_tables died halfway, so its tables exist
        // without the migration ever being recorded.
        $this->forgetPanelMigration();

        $this->assertTrue(Schema::hasTable('plans'), 'the interrupted run leaves its tables behind');
        $this->assertTrue($this->hasPartialSchema());
    }

    public function test_a_recorded_panel_migration_is_not_treated_as_partial(): void
    {
        $this->assertTrue(Schema::hasTable('plans'));
        $this->assertDatabaseHas('migrations', ['migration' => self::PANEL_MIGRATION]);
        $this->assertFalse($this->hasPartialSchema());
    }

    public function test_switching_to_the_installed_database_rebuilds_the_cache_store(): void
    {
        /*
         * Registering rate limiters in AppServiceProvider::boot() resolves the
         * cache manager, which builds the `database` store against whatever the
         * default connection is at boot — before installation that is the
         * sqlite fallback. If that store survived the switch to MySQL,
         * Setting::put() would delete its key from a SQLite file that a
         * packaged install does not ship, and the wizard would fail at the very
         * last step. Only reproducible from a real release, hence this guard.
         */
        $original = config('database.default');
        $before = app('cache')->store('database');

        try {
            $method = new ReflectionMethod(Installer::class, 'configureDatabase');
            $method->setAccessible(true);
            $method->invoke(app(Installer::class), [
                'db_host' => '127.0.0.1',
                'db_port' => 3306,
                'db_database' => 'panel',
                'db_username' => 'someone',
                'db_password' => 'secret',
            ]);

            $this->assertSame('mysql', config('cache.stores.database.connection'));
            $this->assertNotSame($before, app('cache')->store('database'));
        } finally {
            config([
                'database.default' => $original,
                'cache.stores.database.connection' => null,
            ]);

            app('cache')->forgetDriver('database');
        }
    }

    public function test_a_panel_table_without_a_migrations_table_is_still_partial(): void
    {
        /*
         * MySQL commits DDL implicitly, so dropping this table escapes the
         * transaction RefreshDatabase wraps the test in: the framework then
         * decides the schema changed, re-migrates before the next test, and
         * collides with the tables this test left behind. Snapshot and restore
         * the rows so the drop cannot leak into a sibling test.
         */
        $rows = DB::table('migrations')->get()->map(fn ($row) => (array) $row)->all();

        Schema::drop('migrations');

        try {
            $this->assertTrue(Schema::hasTable('plans'));
            $this->assertTrue($this->hasPartialSchema());
        } finally {
            Schema::create('migrations', function (Blueprint $table) {
                $table->increments('id');
                $table->string('migration');
                $table->integer('batch');
            });

            DB::table('migrations')->insert($rows);
        }
    }

    public function test_the_interrupted_install_is_dropped_and_re_migrated(): void
    {
        $this->forgetPanelMigration();
        $this->assertTrue($this->hasPartialSchema());

        $logs = $this->runMigrations();

        // Recovered: the tables were rebuilt instead of colliding with
        // "Table 'plans' already exists".
        $this->assertContains('检测到上次安装中断留下的半成品表，先清理后再重建', $logs);
        $this->assertTrue(Schema::hasTable('plans'));
        $this->assertTrue(Schema::hasTable('users'));
        $this->assertDatabaseHas('migrations', ['migration' => self::PANEL_MIGRATION]);
        $this->assertFalse($this->hasPartialSchema());
    }

    /* --------------------------------------------------------------------- */
    /* Defect 4: packaging must not report success when verification failed */
    /* --------------------------------------------------------------------- */

    public function test_packaging_fails_when_a_critical_file_is_missing(): void
    {
        $command = $this->packageCommand();

        $withoutInstaller = $this->makeArchive(array_values(array_diff(self::CRITICAL_FILES, ['resources/views/installer.php'])));
        $this->assertFalse($command->verifyArchive($withoutInstaller));

        $withoutVendor = $this->makeArchive(array_values(array_diff(self::CRITICAL_FILES, ['vendor/autoload.php'])));
        $this->assertFalse($command->verifyArchive($withoutVendor, true));
        // A package built without --with-vendor is still shippable: the target
        // server runs composer install itself.
        $this->assertTrue($command->verifyArchive($withoutVendor, false));
    }

    public function test_packaging_fails_when_a_development_dependency_is_shipped(): void
    {
        $archive = $this->makeArchive([
            ...self::CRITICAL_FILES,
            'vendor/laravel/boost/src/BoostServiceProvider.php',
        ]);

        $this->assertFalse($this->packageCommand()->verifyArchive($archive));
    }

    public function test_a_complete_archive_passes_verification(): void
    {
        $this->assertTrue($this->packageCommand()->verifyArchive($this->makeArchive(self::CRITICAL_FILES)));
    }

    public function test_the_command_reports_failure_through_its_exit_code(): void
    {
        // A directory can never become a zip, so the command must exit non-zero
        // instead of printing "归档已生成".
        $this->artisan('panel:package', ['--output' => storage_path('framework/testing')])
            ->assertExitCode(1);
    }

    /* --------------------------------------------------------------------- */
    /* Defect 5: the release must not ship development files */
    /* --------------------------------------------------------------------- */

    public function test_the_release_exclude_list_drops_development_files(): void
    {
        $exclude = (array) config('panel.release.exclude');

        foreach (['.mcp.json', 'boost.json', 'AGENTS.md', 'CLAUDE.md', 'docs', 'deploy', 'start.ps1', 'phpunit.xml'] as $entry) {
            $this->assertContains($entry, $exclude, "release.exclude must drop {$entry}");
        }

        // install.sh is the documented CLI install path, and the runtime needs
        // these trees; none of them may be excluded.
        foreach (['install.sh', 'public/build', 'vendor', 'resources', 'routes'] as $kept) {
            $this->assertNotContains($kept, $exclude, "release.exclude must keep {$kept}");
        }
    }

    /* --------------------------------------------------------------------- */
    /* Helpers */
    /* --------------------------------------------------------------------- */

    private function hasPartialSchema(): bool
    {
        $method = new ReflectionMethod(Installer::class, 'hasPartialSchema');
        $method->setAccessible(true);

        return (bool) $method->invoke(app(Installer::class));
    }

    /** @return list<string> */
    private function runMigrations(): array
    {
        $logs = [];

        $method = new ReflectionMethod(Installer::class, 'runMigrations');
        $method->setAccessible(true);
        $method->invokeArgs(app(Installer::class), [&$logs]);

        return $logs;
    }

    /** Leave the tables of create_panel_tables in place, but forget the record. */
    private function forgetPanelMigration(): void
    {
        DB::table('migrations')->where('migration', self::PANEL_MIGRATION)->delete();

        $this->assertGreaterThan(0, DB::table('migrations')->count(), 'the framework migrations stay recorded');
    }

    /**
     * A command that can be asked to verify an archive outside of Artisan.
     *
     * verifyArchive() reports through the console, which only exists once the
     * command runs; this attaches a silent output so the check itself can be
     * exercised without building a real package.
     */
    private function packageCommand(): PackageRelease
    {
        $command = app(PackageRelease::class);
        $command->setOutput(new OutputStyle(new ArrayInput([]), new NullOutput));

        return $command;
    }

    /** @param  list<string>  $entries */
    private function makeArchive(array $entries): string
    {
        $path = storage_path('framework/testing/release-'.bin2hex(random_bytes(4)).'.zip');

        $archive = new ZipArchive;
        $this->assertTrue($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'could not create the fixture archive');

        foreach ($entries as $entry) {
            $archive->addFromString($entry, 'placeholder');
        }

        $archive->close();

        $this->tempArchives[] = $path;

        return $path;
    }
}

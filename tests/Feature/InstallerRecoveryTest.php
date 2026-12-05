<?php

namespace Tests\Feature;

use App\Support\Installer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A wizard install can die mid-migrate: request timeout, PHP
 * max_execution_time, a dropped connection. The database is then half built
 * and — before this — could never be finished, because a retry hit
 * "Table 'plans' already exists" and the installer refused to run again.
 *
 * Recovery must be narrow: it may only rebuild a database that never finished
 * migrating, never one that already holds real data.
 */
class InstallerRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private string $lock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lock = storage_path('framework/testing/install.lock.recovery');

        if (is_file($this->lock)) {
            @unlink($this->lock);
        }

        config([
            'panel.install_lock' => $this->lock,
            'panel.env_path' => storage_path('framework/testing/.env.recovery'),
            'panel.install_token' => storage_path('framework/testing/installer.token.recovery'),
        ]);
    }

    protected function tearDown(): void
    {
        foreach ([$this->lock, storage_path('framework/testing/.env.recovery')] as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

    public function test_a_fully_migrated_database_is_not_treated_as_partial(): void
    {
        $this->assertGreaterThan(0, DB::table('migrations')->count());
        $this->assertFalse($this->hasPartialSchema());
    }

    public function test_leftover_tables_with_no_migration_records_are_partial(): void
    {
        // Exactly the state a timed-out install leaves: tables exist, but the
        // migrations table has no completed batch recorded.
        DB::table('migrations')->delete();

        $this->assertTrue($this->hasPartialSchema());
    }

    public function test_dropping_application_tables_leaves_nothing_behind(): void
    {
        $this->assertTrue(Schema::hasTable('users'));
        $this->assertTrue(Schema::hasTable('plans'));

        $this->dropApplicationTables();

        $this->assertFalse(Schema::hasTable('users'));
        $this->assertFalse(Schema::hasTable('plans'));
        $this->assertFalse(Schema::hasTable('subscriptions'));
        $this->assertFalse(Schema::hasTable('migrations'));

        // Nothing identifiable as this panel's schema survives, so the next
        // migrate starts from a genuinely empty database.
        $this->assertFalse($this->hasPartialSchema());
    }

    private function hasPartialSchema(): bool
    {
        $method = new \ReflectionMethod(Installer::class, 'hasPartialSchema');
        $method->setAccessible(true);

        return (bool) $method->invoke(app(Installer::class));
    }

    private function dropApplicationTables(): void
    {
        $method = new \ReflectionMethod(Installer::class, 'dropApplicationTables');
        $method->setAccessible(true);

        $method->invoke(app(Installer::class));
    }
}

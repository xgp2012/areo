<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Installer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The installer must survive being interrupted between "administrator created"
 * and "lock written" — otherwise an operator whose request timed out can never
 * finish, because the database is no longer empty.
 */
class InstallerResumeTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function payload(string $email, string $password): array
    {
        return [
            'site_name' => 'Resume Panel',
            'site_url' => 'https://panel.example.com',
            'db_host' => '127.0.0.1',
            'db_port' => 3306,
            'db_database' => 'aero_resume',
            'db_username' => 'aero',
            'db_password' => 'secret',
            'admin_name' => '运营者',
            'admin_email' => $email,
            'admin_password' => $password,
            'create_database' => false,
        ];
    }

    public function test_it_creates_the_first_administrator(): void
    {
        app(Installer::class)->createAdministrator($this->payload('owner@example.com', 'CorrectHorseBattery'));

        $admin = User::query()->where('email', 'owner@example.com')->firstOrFail();

        $this->assertTrue($admin->is_admin);
        $this->assertTrue($admin->is_active);
        $this->assertTrue(Hash::check('CorrectHorseBattery', $admin->password));
        $this->assertNotNull($admin->invite_code);
        $this->assertNotEmpty($admin->sub_token);
    }

    public function test_resuming_with_the_same_email_and_password_succeeds_without_duplicating(): void
    {
        $installer = app(Installer::class);
        $payload = $this->payload('owner@example.com', 'CorrectHorseBattery');

        $installer->createAdministrator($payload);
        $installer->createAdministrator($payload);

        $this->assertSame(1, User::query()->where('email', 'owner@example.com')->count());
    }

    public function test_resuming_with_a_different_password_is_refused(): void
    {
        $installer = app(Installer::class);

        $installer->createAdministrator($this->payload('owner@example.com', 'CorrectHorseBattery'));

        $this->expectExceptionMessage('密码不匹配');

        $installer->createAdministrator($this->payload('owner@example.com', 'AttackerPassword1'));
    }

    public function test_a_refused_resume_does_not_alter_the_existing_account(): void
    {
        $installer = app(Installer::class);

        $installer->createAdministrator($this->payload('owner@example.com', 'CorrectHorseBattery'));

        try {
            $installer->createAdministrator($this->payload('owner@example.com', 'AttackerPassword1'));
        } catch (\RuntimeException) {
            // expected
        }

        $admin = User::query()->where('email', 'owner@example.com')->firstOrFail();

        $this->assertSame('运营者', $admin->name);
        $this->assertTrue(Hash::check('CorrectHorseBattery', $admin->password));
    }

    public function test_a_non_admin_account_with_the_same_email_blocks_the_install(): void
    {
        User::factory()->create(['email' => 'member@example.com', 'is_admin' => false]);

        $this->expectExceptionMessage('非管理员账户');

        app(Installer::class)->createAdministrator($this->payload('member@example.com', 'CorrectHorseBattery'));
    }
}

<?php

namespace Tests\Feature;

use App\Mail\AccountReminder;
use App\Mail\NodeOfflineAlert;
use App\Models\Node;
use App\Models\Setting;
use App\Models\Subscription;
use App\Models\User;
use App\Services\PlanActivation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * 到期 / 流量提醒与掉线告警。
 *
 * 这些邮件直接对着续费率，所以"只发一次"和"该发的人一定收到"同样重要：
 * 重复发会被当成垃圾邮件，漏发就是客户默默流失。
 */
class NotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // 邮件"已配置"是这两个命令的前置条件。
        Setting::put('mail_host', 'smtp.example.com');
        Setting::put('mail_from_address', 'noreply@example.com');
    }

    /* ------------------------------------------------------------------ */
    /* 前置条件 */
    /* ------------------------------------------------------------------ */

    public function test_nothing_is_sent_when_smtp_is_not_configured(): void
    {
        Mail::fake();
        Setting::put('mail_host', '');
        Setting::put('mail_from_address', '');

        $this->member(['expired_at' => now()->addDay()]);

        $this->artisan('panel:notify-expiring')->assertExitCode(0);
        $this->artisan('panel:alert-offline')->assertExitCode(0);

        Mail::assertNothingSent();
    }

    /* ------------------------------------------------------------------ */
    /* 到期提醒 */
    /* ------------------------------------------------------------------ */

    public function test_an_expiring_account_gets_one_reminder(): void
    {
        Mail::fake();
        $user = $this->member(['expired_at' => now()->addDays(2)]);

        $this->artisan('panel:notify-expiring')->assertExitCode(0);

        Mail::assertSent(
            AccountReminder::class,
            static fn (AccountReminder $mail): bool => $mail->hasTo($user->email)
                && $mail->kind === AccountReminder::EXPIRING,
        );

        $this->assertNotNull($user->fresh()->expiry_notified_at);
    }

    /** 每天跑一次任务，同一个用户只能收到一封——否则就是垃圾邮件。 */
    public function test_the_reminder_is_not_repeated_on_the_next_run(): void
    {
        Mail::fake();
        $this->member(['expired_at' => now()->addDays(2)]);

        $this->artisan('panel:notify-expiring')->assertExitCode(0);
        $this->artisan('panel:notify-expiring')->assertExitCode(0);

        Mail::assertSentCount(1);
    }

    /**
     * 续费之后要能重新提醒。`PlanActivation` 会清空标记，否则这个客户从此
     * 再也收不到到期提醒。
     *
     * 续费本身把到期日推远到 30 天后，所以**当场不会**发提醒——必须把时间
     * 拨到新周期快结束的时候才该发。
     */
    public function test_a_renewed_account_can_be_reminded_again(): void
    {
        Mail::fake();
        $user = $this->member(['expired_at' => now()->addDays(2)]);
        $user->forceFill(['expiry_notified_at' => now()])->save();

        $order = Subscription::create([
            'order_no' => 'APRENEW', 'user_id' => $user->id, 'plan_name' => 'Cruise',
            'amount' => 38, 'traffic_gb' => 200, 'duration_days' => 30, 'status' => 'pending',
        ]);

        app(PlanActivation::class)->activate($user->fresh(), $order);

        $renewed = $user->fresh();
        $this->assertNull($renewed->expiry_notified_at, '续费必须清空提醒标记。');

        // 新周期里再跑一次：离到期还早，不该发。
        $this->artisan('panel:notify-expiring')->assertExitCode(0);
        Mail::assertNothingSent();

        // 拨到新周期结束前两天。
        $this->travelTo($renewed->expired_at->copy()->subDays(2));

        $this->artisan('panel:notify-expiring')->assertExitCode(0);

        Mail::assertSent(AccountReminder::class);
    }

    public function test_accounts_far_from_expiry_are_skipped(): void
    {
        Mail::fake();
        $this->member(['expired_at' => now()->addDays(30)]);

        $this->artisan('panel:notify-expiring')->assertExitCode(0);

        Mail::assertNothingSent();
    }

    public function test_disabled_and_expired_accounts_are_skipped(): void
    {
        Mail::fake();
        $this->member(['expired_at' => now()->addDays(2), 'is_active' => false]);
        $this->member(['expired_at' => now()->subDay()]);

        $this->artisan('panel:notify-expiring')->assertExitCode(0);

        Mail::assertNothingSent();
    }

    /* ------------------------------------------------------------------ */
    /* 流量提醒 */
    /* ------------------------------------------------------------------ */

    public function test_an_account_near_its_quota_gets_one_reminder(): void
    {
        Mail::fake();
        $limit = 100 * 1024 ** 3;
        $user = $this->member([
            'traffic_limit' => $limit,
            'traffic_used' => (int) ($limit * 0.95),
            'expired_at' => now()->addDays(20),
        ]);

        $this->artisan('panel:notify-expiring')->assertExitCode(0);

        Mail::assertSent(
            AccountReminder::class,
            static fn (AccountReminder $mail): bool => $mail->hasTo($user->email)
                && $mail->kind === AccountReminder::QUOTA,
        );

        $this->assertNotNull($user->fresh()->quota_notified_at);
    }

    /** `traffic_limit = 0` 是"没买过套餐"，不是"不限量"——提醒它毫无意义。 */
    public function test_an_account_without_a_plan_is_never_reminded_about_quota(): void
    {
        Mail::fake();
        $this->member(['traffic_limit' => 0, 'traffic_used' => 0, 'expired_at' => now()->addDays(20)]);

        $this->artisan('panel:notify-expiring')->assertExitCode(0);

        Mail::assertNothingSent();
    }

    public function test_an_account_well_under_its_quota_is_skipped(): void
    {
        Mail::fake();
        $limit = 100 * 1024 ** 3;
        $this->member([
            'traffic_limit' => $limit,
            'traffic_used' => (int) ($limit * 0.2),
            'expired_at' => now()->addDays(20),
        ]);

        $this->artisan('panel:notify-expiring')->assertExitCode(0);

        Mail::assertNothingSent();
    }

    /* ------------------------------------------------------------------ */
    /* 掉线告警 */
    /* ------------------------------------------------------------------ */

    public function test_offline_nodes_are_reported_in_a_single_mail(): void
    {
        Mail::fake();
        $admin = User::factory()->create(['is_admin' => true, 'is_active' => true]);

        $this->node('掉线的甲', now()->subHour());
        $this->node('掉线的乙', null);

        $this->artisan('panel:alert-offline')->assertExitCode(0);

        // 一封邮件列出两个节点，而不是两封。
        Mail::assertSentCount(1);
        Mail::assertSent(
            NodeOfflineAlert::class,
            static fn (NodeOfflineAlert $mail): bool => $mail->hasTo($admin->email)
                && count($mail->nodes) === 2,
        );
    }

    public function test_an_alert_is_not_repeated_within_the_window(): void
    {
        Mail::fake();
        User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $this->node('掉线的甲', now()->subHour());

        $this->artisan('panel:alert-offline')->assertExitCode(0);
        $this->artisan('panel:alert-offline')->assertExitCode(0);

        Mail::assertSentCount(1);
    }

    public function test_healthy_nodes_do_not_trigger_an_alert(): void
    {
        Mail::fake();
        User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $this->node('正常的节点', now()->subMinutes(1));

        $this->artisan('panel:alert-offline')->assertExitCode(0);

        Mail::assertNothingSent();
    }

    public function test_the_alert_goes_to_the_configured_address(): void
    {
        Mail::fake();
        config(['panel.notify.alert_email' => 'ops@example.com']);
        User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $this->node('掉线的甲', now()->subHour());

        $this->artisan('panel:alert-offline')->assertExitCode(0);

        Mail::assertSent(
            NodeOfflineAlert::class,
            static fn (NodeOfflineAlert $mail): bool => $mail->hasTo('ops@example.com'),
        );
    }

    public function test_inactive_nodes_are_not_alerted(): void
    {
        Mail::fake();
        User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $this->node('已停用', now()->subHour(), false);

        $this->artisan('panel:alert-offline')->assertExitCode(0);

        Mail::assertNothingSent();
    }

    /* ------------------------------------------------------------------ */
    /* 辅助 */
    /* ------------------------------------------------------------------ */

    private function member(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'is_admin' => false,
            'is_active' => true,
            'traffic_limit' => 100 * 1024 ** 3,
            'traffic_used' => 0,
            'expired_at' => now()->addDays(10),
        ], $attributes));
    }

    private function node(string $name, ?\DateTimeInterface $lastSeen, bool $active = true): Node
    {
        return Node::create([
            'name' => $name,
            'group' => '默认',
            'country_code' => 'JP',
            'host' => 'node.example.com',
            'port' => 8388,
            'method' => 'aes-256-gcm',
            'protocol' => 'shadowsocks',
            'is_active' => $active,
            'last_seen_at' => $lastSeen,
        ]);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Node;
use App\Models\Subscription;
use App\Models\TrafficLog;
use App\Models\User;
use App\Support\Format;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\TestCase;

class ReportingTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true, 'is_active' => true]);
    }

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

    private function node(array $attributes = []): Node
    {
        return Node::create(array_merge([
            'name' => 'Tokyo',
            'group' => '亚太',
            'country_code' => 'JP',
            'host' => 'jp.example.com',
            'port' => 8388,
            'password' => 'node-secret',
            'is_active' => true,
        ], $attributes));
    }

    /** The operator's calendar day, which is what `recorded_on` is bucketed by. */
    private function localDate(): string
    {
        return now()->setTimezone(config('app.display_timezone'))->toDateString();
    }

    private function log(User $user, int $upload, int $download, ?string $date = null): TrafficLog
    {
        return TrafficLog::create([
            'user_id' => $user->id,
            'upload' => $upload,
            'download' => $download,
            'recorded_on' => $date ?? $this->localDate(),
        ]);
    }

    /* --------------------------------------------------------------------- */
    /* The 30-day chart */
    /* --------------------------------------------------------------------- */

    /**
     * Several nodes report the same account on the same day. Keying the rows by
     * date kept only the last one, so three rows totalling 3000 rendered as
     * 1000 while the usage card on the same page summed them correctly.
     */
    public function test_a_day_sums_every_traffic_log_instead_of_keeping_the_last(): void
    {
        $user = $this->member();

        $this->log($user, 400, 600);
        $this->log($user, 500, 500);
        $this->log($user, 700, 300);

        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard')
                ->has('series', 30)
                ->where('series.29.total', 3_000));
    }

    public function test_the_usage_card_and_the_last_series_entry_agree(): void
    {
        $user = $this->member();

        $this->log($user, 2_000, 1_000);
        $this->log($user, 1_000, 2_000);

        $upload = (int) TrafficLog::query()->sum('upload');
        $download = (int) TrafficLog::query()->sum('download');

        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('usage.upload', Format::bytes($upload))
                ->where('usage.download', Format::bytes($download))
                ->where('series.29.total', $upload + $download));
    }

    public function test_a_member_without_logs_gets_thirty_empty_days(): void
    {
        $user = $this->member();

        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard')
                ->where('series', fn (Collection $series): bool => $series->count() === 30
                    && $series->every(fn (array $day): bool => $day['total'] === 0 && $day['date'] !== null)));
    }

    /* --------------------------------------------------------------------- */
    /* Calendar buckets */
    /* --------------------------------------------------------------------- */

    /**
     * `recorded_on` used to be the UTC date, so a report pushed between 00:00
     * and 08:00 local time was filed under the previous day — and then did not
     * appear in the chart's "today" bucket either.
     */
    public function test_recorded_on_is_written_in_the_display_timezone(): void
    {
        $node = $this->node();
        $user = $this->member();

        // 2026-12-01 20:00 UTC is 2026-12-02 04:00 in Asia/Shanghai.
        $this->travelTo(Carbon::parse('2026-12-01 20:00:00', 'UTC'));

        $this->postJson(route('api.nodes.traffic', $node), [
            'users' => [['uuid' => $user->uuid, 'upload' => 1_000, 'download' => 1_000]],
        ], ['Authorization' => 'Bearer node-secret'])->assertOk();

        $this->assertSame('2026-12-02', TrafficLog::firstOrFail()->recorded_on->toDateString());

        // The chart buckets by the same local day, so the row is today's.
        $this->actingAs($user)->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('series.29.total', 2_000));
    }

    /**
     * At 04:00 local time the UTC date — and early in the month the UTC month —
     * is still the previous one, so the admin dashboard reported yesterday's
     * traffic and dropped orders paid in the first eight hours of the local
     * month.
     */
    public function test_the_admin_dashboard_buckets_today_and_the_month_in_the_display_timezone(): void
    {
        $admin = $this->admin();
        $member = $this->member();

        // 2026-12-15 20:00 UTC is 2026-12-16 04:00 in Asia/Shanghai.
        $this->travelTo(Carbon::parse('2026-12-15 20:00:00', 'UTC'));

        $this->log($member, 3_000, 2_000, '2026-12-16');

        // Paid at 2026-12-01 04:00 local time, which is still 2026-11-30 in UTC.
        Subscription::create([
            'order_no' => 'APLOCAL',
            'user_id' => $member->id,
            'plan_name' => 'Cruise',
            'amount' => 38,
            'traffic_gb' => 200,
            'duration_days' => 30,
            'status' => 'paid',
            'paid_at' => Carbon::parse('2026-11-30 20:00:00', 'UTC'),
        ]);

        $this->actingAs($admin)->get('/admin')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Dashboard')
                ->where('stats.traffic_today', Format::bytes(5_000))
                ->where('stats.month_revenue', Format::money(38))
                ->where('series.13.traffic', 5_000));
    }
}

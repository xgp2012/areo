<?php

namespace Tests\Feature;

use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * 工单：用户只能看到自己的，管理员能看到全部。
 *
 * 授权是这里唯一真正危险的地方——越权读别人的工单返回 **404** 而不是 403，
 * 因为 403 等于告诉对方"这个 id 是存在的"。
 */
class TicketTest extends TestCase
{
    use RefreshDatabase;

    /* ------------------------------------------------------------------ */
    /* 用户端 */
    /* ------------------------------------------------------------------ */

    public function test_a_guest_is_redirected_from_the_ticket_list(): void
    {
        $this->get(route('tickets.index'))->assertRedirect(route('login'));
    }

    public function test_a_member_sees_only_their_own_tickets(): void
    {
        $owner = $this->member();
        $other = $this->member();

        $mine = $this->ticket($owner, '我的工单');
        $this->ticket($other, '别人的工单');

        $this->actingAs($owner)
            ->get(route('tickets.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Tickets/Index')
                ->has('tickets.data', 1)
                ->where('tickets.data.0.subject', $mine->subject));
    }

    public function test_a_member_can_open_a_ticket_with_a_first_message(): void
    {
        $user = $this->member();

        $this->actingAs($user)
            ->post(route('tickets.store'), [
                'subject' => '节点连不上',
                'body' => '今天早上开始一直超时。',
                'priority' => 'high',
            ])
            ->assertRedirect();

        $ticket = Ticket::query()->firstOrFail();

        $this->assertSame($user->id, $ticket->user_id);
        $this->assertSame('open', $ticket->status);
        $this->assertSame('high', $ticket->priority);
        // 首条消息必须一起写进去，否则工单详情是一片空白。
        $this->assertSame(1, $ticket->messages()->count());
        $this->assertFalse($ticket->messages()->first()->is_staff);
    }

    public function test_a_member_cannot_open_a_ticket_without_a_subject(): void
    {
        $this->actingAs($this->member())
            ->post(route('tickets.store'), ['subject' => '', 'body' => '内容'])
            ->assertSessionHasErrors('subject');

        $this->assertSame(0, Ticket::query()->count());
    }

    public function test_a_member_cannot_read_someone_elses_ticket(): void
    {
        $owner = $this->member();
        $intruder = $this->member();
        $ticket = $this->ticket($owner, '私有工单');

        // 404 而不是 403：403 会泄露"这个 id 存在"。
        $this->actingAs($intruder)
            ->get(route('tickets.show', $ticket))
            ->assertNotFound();
    }

    public function test_a_member_cannot_reply_to_someone_elses_ticket(): void
    {
        $ticket = $this->ticket($this->member(), '私有工单');

        $this->actingAs($this->member())
            ->post(route('tickets.reply', $ticket), ['body' => '插一句'])
            ->assertNotFound();

        $this->assertSame(1, $ticket->messages()->count());
    }

    public function test_a_member_can_reply_to_their_own_ticket(): void
    {
        $user = $this->member();
        $ticket = $this->ticket($user, '继续排查');

        $this->actingAs($user)
            ->post(route('tickets.reply', $ticket), ['body' => '换了节点还是一样。'])
            ->assertRedirect();

        $this->assertSame(2, $ticket->messages()->count());
    }

    /** 已关闭的工单被用户追问，说明问题没解决：自动重开，别让它沉底。 */
    public function test_replying_to_a_closed_ticket_reopens_it(): void
    {
        $user = $this->member();
        $ticket = $this->ticket($user, '已关闭的工单');
        $ticket->forceFill(['status' => 'closed', 'closed_at' => now()])->save();

        $this->actingAs($user)
            ->post(route('tickets.reply', $ticket), ['body' => '还没解决。'])
            ->assertRedirect();

        $fresh = $ticket->fresh();
        $this->assertSame('open', $fresh->status);
        $this->assertNull($fresh->closed_at);
    }

    public function test_a_member_can_close_their_own_ticket(): void
    {
        $user = $this->member();
        $ticket = $this->ticket($user, '可以关了');

        $this->actingAs($user)
            ->post(route('tickets.close', $ticket))
            ->assertRedirect();

        $this->assertSame('closed', $ticket->fresh()->status);
        $this->assertNotNull($ticket->fresh()->closed_at);
    }

    /* ------------------------------------------------------------------ */
    /* 后台 */
    /* ------------------------------------------------------------------ */

    public function test_an_admin_sees_every_ticket_and_can_reply_as_staff(): void
    {
        $admin = $this->admin();
        $this->ticket($this->member(), '来自甲');
        $this->ticket($this->member(), '来自乙');

        $this->actingAs($admin)
            ->get(route('admin.tickets.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Tickets/Index')
                ->has('tickets.data', 2)
                ->where('summary.total', 2));

        $ticket = Ticket::query()->firstOrFail();

        $this->actingAs($admin)
            ->post(route('admin.tickets.reply', $ticket), ['body' => '已经处理，请重试。'])
            ->assertRedirect();

        // 直接查表而不是走 `messages()`：那个关系自带 `orderBy('id')`，再叠
        // `latest()` 会得到两条互相矛盾的排序，取到的是最早那条。
        $reply = TicketMessage::query()
            ->where('ticket_id', $ticket->id)
            ->orderByDesc('id')
            ->firstOrFail();

        $this->assertTrue($reply->is_staff);
        $this->assertSame($admin->id, $reply->user_id);
    }

    /**
     * 回复**不**改状态：关闭是运维的显式动作，不该被一次回复顺手做掉。
     */
    public function test_an_admin_reply_does_not_change_the_status(): void
    {
        $admin = $this->admin();
        $ticket = $this->ticket($this->member(), '状态不变');

        $this->actingAs($admin)
            ->post(route('admin.tickets.reply', $ticket), ['body' => '收到。'])
            ->assertRedirect();

        $this->assertSame('open', $ticket->fresh()->status);
    }

    public function test_an_admin_can_close_and_reopen_a_ticket(): void
    {
        $admin = $this->admin();
        $ticket = $this->ticket($this->member(), '来回切');

        $this->actingAs($admin)
            ->put(route('admin.tickets.update', $ticket), ['status' => 'closed'])
            ->assertRedirect();

        $this->assertSame('closed', $ticket->fresh()->status);
        $this->assertNotNull($ticket->fresh()->closed_at);

        $this->actingAs($admin)
            ->put(route('admin.tickets.update', $ticket), ['status' => 'open'])
            ->assertRedirect();

        $this->assertSame('open', $ticket->fresh()->status);
        $this->assertNull($ticket->fresh()->closed_at);
    }

    public function test_a_non_admin_cannot_reach_the_admin_ticket_pages(): void
    {
        $member = $this->member();
        $ticket = $this->ticket($member, '普通用户');

        $this->actingAs($member)->get(route('admin.tickets.index'))->assertForbidden();
        $this->actingAs($member)->get(route('admin.tickets.show', $ticket))->assertForbidden();
        $this->actingAs($member)
            ->post(route('admin.tickets.reply', $ticket), ['body' => '冒充客服'])
            ->assertForbidden();
    }

    /* ------------------------------------------------------------------ */
    /* 辅助 */
    /* ------------------------------------------------------------------ */

    private function ticket(User $user, string $subject): Ticket
    {
        $ticket = Ticket::create([
            'user_id' => $user->id,
            'subject' => $subject,
            'status' => 'open',
            'priority' => 'normal',
        ]);

        $ticket->messages()->create([
            'user_id' => $user->id,
            'is_staff' => false,
            'body' => '这是第一条消息。',
        ]);

        return $ticket;
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true, 'is_active' => true]);
    }

    private function member(): User
    {
        return User::factory()->create(['is_admin' => false, 'is_active' => true]);
    }
}

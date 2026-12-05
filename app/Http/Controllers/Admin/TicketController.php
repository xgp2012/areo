<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\TicketReply;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Support\MailSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * 后台工单：列表、详情、回复、改状态。
 *
 * 管理员回复写进 `ticket_messages.is_staff = true`，用户端据此把气泡放到另一侧。
 * 回复**不**自动改状态：关闭是运维的显式动作，不该被一次回复顺手做掉。
 */
final class TicketController extends Controller
{
    public function index(Request $request): Response
    {
        $status = (string) $request->query('status', 'open');

        $tickets = Ticket::query()
            ->with('user:id,name,nickname,email')
            ->withCount('messages')
            ->when(in_array($status, ['open', 'closed'], true), fn ($query) => $query->where('status', $status))
            ->latest('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (Ticket $ticket): array => [
                'id' => $ticket->id,
                'subject' => $ticket->subject,
                'status' => $ticket->status,
                'priority' => $ticket->priority,
                'user' => $ticket->user?->displayName() ?? '已注销用户',
                'email' => $ticket->user?->email,
                'messages' => $ticket->messages_count,
                'created_at' => $ticket->created_at?->toDateTimeString(),
            ]);

        return Inertia::render('Admin/Tickets/Index', [
            'tickets' => $tickets,
            'filters' => ['status' => $status],
            'summary' => [
                'open' => Ticket::query()->where('status', 'open')->count(),
                'closed' => Ticket::query()->where('status', 'closed')->count(),
                'total' => Ticket::query()->count(),
            ],
        ]);
    }

    public function show(Ticket $ticket): Response
    {
        $ticket->load(['messages.user:id,name,nickname,is_admin', 'user:id,name,nickname,email']);

        return Inertia::render('Admin/Tickets/Show', [
            'ticket' => [
                'id' => $ticket->id,
                'subject' => $ticket->subject,
                'status' => $ticket->status,
                'priority' => $ticket->priority,
                'created_at' => $ticket->created_at?->toDateTimeString(),
                'closed_at' => $ticket->closed_at?->toDateTimeString(),
                'user' => [
                    'id' => $ticket->user?->id,
                    'name' => $ticket->user?->displayName() ?? '已注销用户',
                    'email' => $ticket->user?->email,
                ],
                'messages' => $ticket->messages->map(fn (TicketMessage $message): array => [
                    'id' => $message->id,
                    'body' => $message->body,
                    'is_staff' => $message->is_staff,
                    'author' => $message->user?->displayName() ?? '已注销用户',
                    'created_at' => $message->created_at?->toDateTimeString(),
                ])->all(),
            ],
        ]);
    }

    public function reply(Request $request, Ticket $ticket): RedirectResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'min:2', 'max:5000'],
        ]);

        DB::transaction(function () use ($request, $ticket, $data): void {
            $ticket->messages()->create([
                'user_id' => $request->user()->id,
                'is_staff' => true,
                'body' => $data['body'],
            ]);
        });

        /*
         * 邮件必须在事务**提交之后**发，而且整段吞掉异常：
         *  - 提交之前发，邮件可能先到、回复却因为回滚没落库，用户点进来是空的；
         *  - SMTP 挂了只该影响这一封信，不能把管理员刚写完的答复一起弄丢（消息
         *    已经存好了），也不该让他看到 500 之后再手忙脚乱地重发一遍。
         * 所以：失败只 `report()` 进日志，页面照常回「已回复」。
         */
        $owner = $ticket->user;

        if ($owner !== null && MailSettings::isConfigured()) {
            try {
                Mail::to((string) $owner->email)->send(new TicketReply(
                    $ticket,
                    $data['body'],
                    url(route('tickets.show', $ticket, false)),
                ));
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return back()->with('success', '已回复用户。');
    }

    public function update(Request $request, Ticket $ticket): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', 'string', 'in:open,closed'],
        ]);

        $ticket->forceFill([
            'status' => $data['status'],
            'closed_at' => $data['status'] === 'closed' ? ($ticket->closed_at ?? now()) : null,
        ])->save();

        return back()->with('success', $data['status'] === 'closed' ? '工单已关闭。' : '工单已重新打开。');
    }
}

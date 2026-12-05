<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Ticket;
use App\Models\TicketMessage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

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

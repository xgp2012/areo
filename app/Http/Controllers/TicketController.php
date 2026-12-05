<?php

namespace App\Http\Controllers;

use App\Models\Ticket;
use App\Models\TicketMessage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * 用户端工单：提、看、回、关。
 *
 * 授权只有一条规则：**只能看到自己的工单**。别人的工单不是 403 而是 404——
 * 403 会泄露"这个 id 存在"。
 */
final class TicketController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();

        $tickets = Ticket::query()
            ->where('user_id', $user->id)
            ->withCount('messages')
            ->latest('id')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Ticket $ticket): array => [
                'id' => $ticket->id,
                'subject' => $ticket->subject,
                'status' => $ticket->status,
                'priority' => $ticket->priority,
                'messages' => $ticket->messages_count,
                'created_at' => $ticket->created_at?->toDateTimeString(),
                'closed_at' => $ticket->closed_at?->toDateTimeString(),
            ]);

        return Inertia::render('Tickets/Index', [
            'tickets' => $tickets,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'min:2', 'max:5000'],
            'priority' => ['nullable', 'string', 'in:low,normal,high'],
        ]);

        $ticket = DB::transaction(function () use ($request, $data): Ticket {
            $ticket = Ticket::create([
                'user_id' => $request->user()->id,
                'subject' => $data['subject'],
                'status' => 'open',
                'priority' => $data['priority'] ?? 'normal',
            ]);

            $ticket->messages()->create([
                'user_id' => $request->user()->id,
                'is_staff' => false,
                'body' => $data['body'],
            ]);

            return $ticket;
        });

        return redirect()
            ->route('tickets.show', $ticket)
            ->with('success', '工单已提交，我们会尽快回复。');
    }

    public function show(Request $request, Ticket $ticket): Response
    {
        $this->authorizeOwner($request, $ticket);

        return Inertia::render('Tickets/Show', [
            'ticket' => $this->payload($ticket),
        ]);
    }

    public function reply(Request $request, Ticket $ticket): RedirectResponse
    {
        $this->authorizeOwner($request, $ticket);

        $data = $request->validate([
            'body' => ['required', 'string', 'min:2', 'max:5000'],
        ]);

        DB::transaction(function () use ($request, $ticket, $data): void {
            $ticket->messages()->create([
                'user_id' => $request->user()->id,
                'is_staff' => false,
                'body' => $data['body'],
            ]);

            // 已关闭的工单被用户追问，说明问题没解决：自动重开，而不是让工单
            // 永远停在"已关闭"里没人看。
            if ($ticket->status === 'closed') {
                $ticket->forceFill(['status' => 'open', 'closed_at' => null])->save();
            }
        });

        return back()->with('success', '已回复。');
    }

    public function close(Request $request, Ticket $ticket): RedirectResponse
    {
        $this->authorizeOwner($request, $ticket);

        if ($ticket->status !== 'closed') {
            $ticket->forceFill(['status' => 'closed', 'closed_at' => now()])->save();
        }

        return back()->with('success', '工单已关闭。');
    }

    private function authorizeOwner(Request $request, Ticket $ticket): void
    {
        abort_unless((int) $ticket->user_id === (int) $request->user()->id, 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Ticket $ticket): array
    {
        $ticket->load(['messages.user:id,name,nickname,is_admin']);

        return [
            'id' => $ticket->id,
            'subject' => $ticket->subject,
            'status' => $ticket->status,
            'priority' => $ticket->priority,
            'created_at' => $ticket->created_at?->toDateTimeString(),
            'closed_at' => $ticket->closed_at?->toDateTimeString(),
            'messages' => $ticket->messages->map(fn (TicketMessage $message): array => [
                'id' => $message->id,
                'body' => $message->body,
                'is_staff' => $message->is_staff,
                'author' => $message->user?->displayName() ?? '已注销用户',
                'created_at' => $message->created_at?->toDateTimeString(),
            ])->all(),
        ];
    }
}

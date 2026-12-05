<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Subscription;
use App\Services\PlanActivation;
use App\Support\Format;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class OrderController extends Controller
{
    public function __construct(private readonly PlanActivation $activation) {}

    public function index(Request $request): Response
    {
        $status = (string) $request->query('status', 'all');

        return Inertia::render('Admin/Orders/Index', [
            'orders' => Subscription::query()
                ->with('user:id,name,nickname,email')
                ->when(in_array($status, ['paid', 'pending', 'cancelled'], true), fn ($q) => $q->where('status', $status))
                ->latest()
                ->paginate(20)
                ->withQueryString()
                ->through(fn (Subscription $s) => [
                    'id' => $s->id,
                    'order_no' => $s->order_no,
                    'user' => $s->user?->displayName() ?? '—',
                    'email' => $s->user?->email,
                    'plan_name' => $s->plan_name,
                    'amount' => Format::money($s->amount),
                    'traffic_gb' => $s->traffic_gb,
                    'status' => $s->status,
                    'payment_method' => $s->payment_method,
                    'created_at' => Format::dateTime($s->created_at),
                    'paid_at' => Format::dateTime($s->paid_at),
                ]),
            'filters' => ['status' => $status],
            'summary' => [
                'paid_total' => Format::money(Subscription::query()->where('status', 'paid')->sum('amount')),
                'pending' => Subscription::query()->where('status', 'pending')->count(),
                'count' => Subscription::query()->count(),
            ],
        ]);
    }

    public function update(Request $request, Subscription $order): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', 'string', 'in:paid,pending,cancelled'],
        ]);

        DB::transaction(function () use ($data, $order): void {
            $locked = Subscription::query()->lockForUpdate()->find($order->id);

            if ($locked === null) {
                return;
            }

            /*
             * `starts_at` is written by PlanActivation and nothing else, so it
             * is the record of "this order has already been delivered". Status
             * alone is not enough: paid → pending → paid used to grant a second
             * period for the same order, because reverting cleared `paid_at`.
             */
            $alreadyDelivered = $locked->starts_at !== null;

            $locked->update([
                'status' => $data['status'],
                // Never clear `paid_at`: it is the audit trail of when money
                // was taken, and clearing it also broke month-revenue figures.
                'paid_at' => $data['status'] === 'paid' ? ($locked->paid_at ?? now()) : $locked->paid_at,
            ]);

            if (! $alreadyDelivered && $data['status'] === 'paid' && $locked->user !== null) {
                $this->activation->activate($locked->user, $locked);
            }
        });

        return back()->with('success', '订单状态已更新。');
    }
}

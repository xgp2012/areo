<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Subscription;
use App\Models\User;
use App\Services\PlanActivation;
use App\Support\Format;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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
                    // 退款按钮只在"付过、没退过、金额大于 0"时出现。
                    'refundable' => $s->isRefundable(),
                    'refunded_at' => $s->refunded_at?->toDateTimeString(),
                ]),
            'filters' => ['status' => $status],
            'summary' => $this->summary(),
        ]);
    }

    /**
     * The three headline figures in one round trip.
     *
     * They all read `subscriptions`, so they are computed with conditional
     * sums instead of three separate aggregates. `CASE WHEN` rather than a
     * boolean shorthand because SQLite has no boolean type to sum.
     *
     * @return array{paid_total: string, pending: int, count: int}
     */
    private function summary(): array
    {
        $row = Subscription::query()->selectRaw(
            "COUNT(*) as total,
             COALESCE(SUM(CASE WHEN status = 'paid' THEN amount ELSE 0 END), 0) as paid_amount,
             COALESCE(SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END), 0) as pending_count",
        )->first();

        return [
            'paid_total' => Format::money($row->paid_amount ?? 0),
            'pending' => (int) ($row->pending_count ?? 0),
            'count' => (int) ($row->total ?? 0),
        ];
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
             * 退过款的订单不能再改状态：钱已经退回余额了，把它改回 "paid"
             * 会凭空多出一份服务，而余额不会自动扣回来。
             */
            if ($locked->isRefunded()) {
                throw ValidationException::withMessages([
                    'status' => '已退款的订单不能再改状态。',
                ]);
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

    /**
     * 退款：把钱退回用户余额。
     *
     * 这个面板的支付是模拟的，没有真实网关可退，所以退的是**余额**——用户下次
     * 买套餐可以直接抵扣。
     *
     * **不回收已经发出的服务周期**：客户可能已经用掉一部分流量，硬回收等于
     * 按全额退款却只退一半服务。要停服请管理员自己停用账户（页面上有提示）。
     *
     * 只有"已支付、没退过、金额大于 0"的订单能退；重复提交会被 `isRefundable()`
     * 挡住，所以点两次不会退两次钱。
     */
    public function refund(Subscription $order): RedirectResponse
    {
        $amount = 0.0;
        $done = false;

        DB::transaction(function () use ($order, &$amount, &$done): void {
            $locked = Subscription::query()->lockForUpdate()->find($order->id);

            if ($locked === null || ! $locked->isRefundable()) {
                return;
            }

            $amount = (float) $locked->amount;
            $done = true;

            // 原子累加，不做"读出来加一遍再写回去"——并发退款会互相覆盖。
            User::query()->whereKey($locked->user_id)->increment('balance', $amount);

            $locked->forceFill([
                'status' => 'refunded',
                'refunded_at' => now(),
                'refund_amount' => $amount,
            ])->save();
        });

        if (! $done) {
            return back()->withErrors([
                'refund' => '这笔订单不能退款：未支付、已退过、或者金额为 0。',
            ]);
        }

        return back()->with(
            'success',
            '已把 '.Format::money($amount).' 退回该账户余额。服务周期没有回收——如需立即停服，请到用户页停用账户。',
        );
    }
}

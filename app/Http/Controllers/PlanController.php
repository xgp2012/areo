<?php

namespace App\Http\Controllers;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\PlanActivation;
use App\Support\Format;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class PlanController extends Controller
{
    public function __construct(private readonly PlanActivation $activation) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Plans', [
            'plans' => Plan::query()->active()->ordered()->get(),
            'currentPlan' => $user->activePlanName(),
            'orders' => $user->subscriptions()->limit(10)->get()->map(fn (Subscription $sub) => [
                'order_no' => $sub->order_no,
                'plan_name' => $sub->plan_name,
                'amount' => Format::money($sub->amount),
                'status' => $sub->status,
                'created_at' => Format::dateTime($sub->created_at),
                'expires_at' => Format::date($sub->expires_at),
            ]),
        ]);
    }

    /** Creates a pending order; payment is settled in `checkout`. */
    public function store(Request $request, Plan $plan): RedirectResponse
    {
        $user = $request->user();

        abort_unless($plan->is_active, 404);

        $alreadyClaimed = false;

        $order = DB::transaction(function () use ($user, $plan, &$alreadyClaimed) {
            $isFree = (float) $plan->price <= 0;

            // Lock the account: two concurrent claims of the same free plan
            // must not both pass the check below.
            $account = User::query()->lockForUpdate()->find($user->id);

            if ($account === null) {
                return null;
            }

            /*
             * A free plan is fulfilled the moment it is created, so without
             * this guard it could be claimed over and over: every claim reset
             * `traffic_used` to zero, stacked another period and overwrote the
             * quota. One free plan per account, once.
             */
            if ($isFree && Subscription::query()
                ->where('user_id', $account->id)
                ->where('plan_id', $plan->id)
                ->where('status', 'paid')
                ->exists()) {
                $alreadyClaimed = true;

                return null;
            }

            $order = $this->createOrder($account, $plan, $isFree);

            /*
             * A free plan has nothing to collect, so it is fulfilled here. It
             * used to be created as "paid" and left unfulfilled: the checkout
             * page then said "套餐已生效" while the account still had no quota
             * and no expiry, and `pay()` refuses to touch an already paid order.
             */
            if ($isFree) {
                $this->activation->activate($account, $order);
            }

            return $order;
        });

        if ($alreadyClaimed) {
            return back()->with('error', '该免费套餐每个账户只能领取一次。');
        }

        if (! $order instanceof Subscription) {
            return back()->with('error', '无法创建订单，请稍后重试。');
        }

        return redirect()->route('plans.checkout', $order);
    }

    /**
     * Insert the order, regenerating `order_no` when it collides.
     *
     * `order_no` is unique and built from a second-resolution timestamp plus
     * six random characters, so two orders placed in the same second can still
     * draw the same number. That used to bubble out of the transaction as a
     * 500 and the customer simply lost the order. A collision is cheap to
     * detect and cheap to retry, so it is retried a bounded number of times
     * and only rethrown when the draws keep colliding.
     */
    private function createOrder(User $account, Plan $plan, bool $isFree): Subscription
    {
        $attempts = 3;

        for ($attempt = 1; ; $attempt++) {
            try {
                return Subscription::create([
                    'order_no' => $this->newOrderNo(),
                    'user_id' => $account->id,
                    'plan_id' => $plan->id,
                    'plan_name' => $plan->name,
                    'amount' => $plan->price,
                    'traffic_gb' => $plan->traffic_gb,
                    'duration_days' => $plan->duration_days,
                    'status' => $isFree ? 'paid' : 'pending',
                    'payment_method' => $isFree ? 'free' : null,
                    'paid_at' => $isFree ? now() : null,
                ]);
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= $attempts) {
                    throw $exception;
                }
            }
        }
    }

    /** A fresh order number; separated so the retry above can be tested. */
    protected function newOrderNo(): string
    {
        // 6 random characters, not 4: `order_no` is unique, and a collision
        // inside the same second used to be a 500 on checkout.
        return 'AP'.now()->format('YmdHis').strtoupper(Str::random(6));
    }

    public function checkout(Request $request, Subscription $subscription): Response
    {
        abort_unless($subscription->user_id === $request->user()->id, 404);

        return Inertia::render('Plans/Checkout', [
            'order' => [
                'order_no' => $subscription->order_no,
                'plan_name' => $subscription->plan_name,
                'amount' => Format::money($subscription->amount),
                'raw_amount' => (float) $subscription->amount,
                'traffic_gb' => $subscription->traffic_gb,
                'duration_days' => $subscription->duration_days,
                'status' => $subscription->status,
            ],
        ]);
    }

    /** Simulated payment confirmation: applies the plan to the account. */
    public function pay(Request $request, Subscription $subscription): RedirectResponse
    {
        $user = $request->user();
        abort_unless($subscription->user_id === $user->id, 404);

        if ($subscription->status === 'paid') {
            return redirect()->route('dashboard')->with('success', '该订单已生效。');
        }

        // Only a pending order can be settled. Without this a cancelled order
        // could be paid — and delivered — which made the admin's cancel button
        // a no-op.
        if ($subscription->status !== 'pending') {
            return back()->with('error', '该订单已取消，请重新下单。');
        }

        $request->validate([
            'payment_method' => ['required', 'string', 'in:alipay,wechat,balance'],
        ]);

        $settled = DB::transaction(function () use ($subscription, $user, $request): bool {
            /*
             * Re-read under a row lock: the status check above happened outside
             * the transaction, so two concurrent confirms would both pass it
             * and deliver (and charge) twice.
             */
            $order = Subscription::query()->lockForUpdate()->find($subscription->id);

            if ($order === null || $order->status !== 'pending') {
                return false;
            }

            if ($request->input('payment_method') === 'balance') {
                /*
                 * Check and debit in one statement. Reading the balance into
                 * PHP first let two in-flight requests each see enough money
                 * and both spend it, driving the account negative.
                 */
                $debited = User::query()
                    ->whereKey($user->id)
                    ->where('balance', '>=', $order->amount)
                    ->decrement('balance', (float) $order->amount);

                abort_if($debited === 0, 422, '余额不足。');
            }

            $this->activation->activate($user->fresh() ?? $user, $order);

            return true;
        });

        if (! $settled) {
            return redirect()->route('dashboard')->with('success', '该订单已生效。');
        }

        return redirect()->route('dashboard')->with('success', '套餐已生效，订阅链接可以立即使用。');
    }
}

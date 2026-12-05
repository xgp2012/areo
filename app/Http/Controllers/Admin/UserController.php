<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Format;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    /** Longest search term the admin filter accepts; anything longer is truncated. */
    private const MAX_SEARCH_LENGTH = 64;

    public function index(Request $request): Response
    {
        $search = $this->searchTerm($request);

        $users = User::query()
            // One row per account instead of its entire paid-order history: the
            // list only shows the plan the account is on right now.
            ->with('latestPaidSubscription')
            ->when($search !== '', function ($query) use ($search) {
                $pattern = '%'.$this->escapeLike($search).'%';

                $query->where(function ($q) use ($pattern) {
                    $q->where('name', 'like', $pattern)
                        ->orWhere('email', 'like', $pattern)
                        ->orWhere('nickname', 'like', $pattern);
                });
            })
            ->when($request->query('status') === 'active', fn ($q) => $q->where('is_active', true))
            ->when($request->query('status') === 'disabled', fn ($q) => $q->where('is_active', false))
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->displayName(),
                'email' => $user->email,
                'is_admin' => $user->is_admin,
                'is_active' => $user->is_active,
                'plan' => $user->latestPaidSubscription?->plan_name ?? '未订阅',
                'traffic' => Format::bytes($user->traffic_used).' / '.Format::bytes($user->traffic_limit),
                'percent' => $user->trafficPercent(),
                'balance' => Format::money($user->balance),
                'expires_at' => Format::date($user->expired_at),
                'created_at' => Format::date($user->created_at),
            ]);

        return Inertia::render('Admin/Users/Index', [
            'users' => $users,
            'filters' => ['q' => $search, 'status' => $request->query('status', 'all')],
            'summary' => [
                'total' => User::query()->count(),
                'active' => User::query()->where('is_active', true)->count(),
                'admins' => User::query()->where('is_admin', true)->count(),
            ],
        ]);
    }

    public function show(User $user): Response
    {
        return Inertia::render('Admin/Users/Show', [
            'user' => [
                'id' => $user->id,
                'name' => $user->displayName(),
                'email' => $user->email,
                'is_admin' => $user->is_admin,
                'is_active' => $user->is_active,
                'uuid' => $user->uuid,
                'port' => $user->port,
                'method' => $user->method,
                'balance' => Format::money($user->balance),
                'traffic_used' => Format::bytes($user->traffic_used),
                'traffic_limit' => Format::bytes($user->traffic_limit),
                'percent' => $user->trafficPercent(),
                'expires_at' => Format::dateTime($user->expired_at),
                'last_login_at' => Format::dateTime($user->last_login_at),
                'last_login_ip' => $user->last_login_ip,
                'created_at' => Format::dateTime($user->created_at),
            ],
            'subscriptions' => $user->subscriptions()->limit(20)->get()->map(fn ($s) => [
                'order_no' => $s->order_no,
                'plan_name' => $s->plan_name,
                'amount' => Format::money($s->amount),
                'status' => $s->status,
                'created_at' => Format::dateTime($s->created_at),
            ]),
        ]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'nickname' => ['nullable', 'string', 'max:32'],
            'is_active' => ['required', 'boolean'],
            'is_admin' => ['required', 'boolean'],
            'traffic_limit_gb' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'expired_at' => ['nullable', 'date'],
            // `users.balance` is decimal(12,2): without the ceiling MySQL
            // rejected the row with an out-of-range error (a 500) instead of
            // returning a field error.
            'balance' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
        ]);

        if ($user->id === $request->user()->id && ! $data['is_admin']) {
            return back()->withErrors(['is_admin' => '不能撤销自己的管理员权限。']);
        }

        $user->update($this->submittedAttributes($request, $data));

        // Disabling or demoting must take effect immediately, not at the next
        // login: drop the stored sessions and rotate the remember-me token.
        if (! $user->is_active || ! $user->is_admin) {
            $user->revokeSessions();
        }

        return back()->with('success', '账户资料已更新。');
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        if ($user->id === $request->user()->id) {
            return back()->withErrors(['user' => '不能删除自己的账户。']);
        }

        $user->delete();

        return redirect()->route('admin.users.index')->with('success', '账户已删除。');
    }

    /**
     * Collect only the columns the request actually carries.
     *
     * The console leaves `traffic_limit_gb` and `balance` out of the payload
     * when the operator does not touch them, and disabling an account sends
     * neither quota nor expiry. Writing every column unconditionally reset the
     * quota to 0 and the expiry to null, so renaming a customer or disabling
     * them silently deleted the plan they had paid for.
     *
     * @param  array<string, mixed>  $data  the validated input
     * @return array<string, mixed>
     */
    private function submittedAttributes(Request $request, array $data): array
    {
        $attributes = [
            'is_active' => (bool) $data['is_active'],
            'is_admin' => (bool) $data['is_admin'],
        ];

        if ($request->has('nickname')) {
            $attributes['nickname'] = $data['nickname'] ?? null;
        }

        // A blank quota is "not provided", not "no quota": the operator has to
        // type 0 to wipe it.
        if ($request->has('traffic_limit_gb') && isset($data['traffic_limit_gb'])) {
            $attributes['traffic_limit'] = (int) $data['traffic_limit_gb'] * 1024 ** 3;
        }

        // An explicit null clears the expiry; an absent key leaves it alone.
        if ($request->has('expired_at')) {
            $attributes['expired_at'] = $data['expired_at'] ?? null;
        }

        // `users.balance` is NOT NULL, so a blank field must not overwrite it.
        if ($request->has('balance') && isset($data['balance'])) {
            $attributes['balance'] = $data['balance'];
        }

        return $attributes;
    }

    /**
     * Normalise the admin search term: trimmed, and capped so a pathological
     * query cannot turn into an unbounded `LIKE`.
     *
     * `q` may arrive as an array (`?q[]=x`); casting that to string raised
     * "Array to string conversion", which Laravel turns into a 500.
     */
    private function searchTerm(Request $request): string
    {
        $raw = $request->query('q', '');

        return mb_substr(trim(is_string($raw) ? $raw : ''), 0, self::MAX_SEARCH_LENGTH);
    }

    /**
     * Neutralise the `LIKE` metacharacters so an operator searching for `100%`
     * looks for a literal percent sign instead of matching every account.
     *
     * The term is still passed as a bound parameter; only the value changes.
     */
    private function escapeLike(string $term): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $term);
    }
}

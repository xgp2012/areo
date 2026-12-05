<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SubscriptionFormats;
use App\Services\SubscriptionLinkBuilder;
use App\Support\QuotaPeriod;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SubscriptionController extends Controller
{
    public function __invoke(
        Request $request,
        string $token,
        SubscriptionLinkBuilder $builder,
        SubscriptionFormats $formats,
    ): Response {
        $user = User::query()->where('sub_token', $token)->first();

        abort_if($user === null, 404);

        /*
         * 配额到点就恢复。放在订阅接口上是因为它是**最可靠**的触发点：客户端
         * 每 12 小时轮询一次，即使客户从不打开面板也会到点恢复。必须在下面
         * 判断 `canConnect()` 之前做，否则"刚用满"的账户会拿到空订阅。
         */
        QuotaPeriod::resetIfDue($user);

        $target = $request->query('target');
        $target = is_string($target) ? strtolower(trim($target)) : '';

        /*
         * 未知的 target 回落到默认的 base64 列表，而不是 400：老客户端会带上
         * 各种自己发明的参数，拒绝只会让它们一条节点都拿不到。
         *
         * 两种结构化格式都带上 Profile-Update-Interval，客户端靠它决定多久
         * 回来拉一次；默认格式的头部保持不变，老客户端解析过的东西不动。
         */
        return match ($target) {
            'clash' => response($formats->clash($user), 200, $this->headers($user) + [
                'Content-Type' => 'text/yaml; charset=utf-8',
                'Profile-Update-Interval' => '12',
            ]),
            'singbox' => response($formats->singbox($user), 200, $this->headers($user) + [
                'Content-Type' => 'application/json; charset=utf-8',
                'Profile-Update-Interval' => '12',
            ]),
            default => $this->plain($user, $builder),
        };
    }

    /** 默认订阅：base64 编码的分享链接列表，行为与加 target 之前完全一致。 */
    private function plain(User $user, SubscriptionLinkBuilder $builder): Response
    {
        if (! $user->canConnect()) {
            return response(base64_encode(''), 200, $this->headers($user) + [
                'Content-Type' => 'text/plain; charset=utf-8',
            ]);
        }

        return response($builder->payload($user), 200, $this->headers($user) + [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Profile-Update-Interval' => '12',
        ]);
    }

    /**
     * 三种格式共用的流量头。客户端拿它显示「已用 / 总量 / 到期」。
     *
     * @return array<string, string>
     */
    private function headers(User $user): array
    {
        return [
            'Subscription-Userinfo' => sprintf(
                'upload=0; download=%d; total=%d; expire=%d',
                $user->traffic_used,
                $user->traffic_limit,
                $user->expired_at?->timestamp ?? 0,
            ),
        ];
    }
}

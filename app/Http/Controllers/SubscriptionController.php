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
         * 没给（或给了不认识的）target 时按 User-Agent 猜一次。
         *
         * 这不是锦上添花：Clash Verge / mihomo 导入订阅时**不带** target 参数，
         * 拿到 base64 的 URI 列表会直接报
         * "invalid type: string …, expected a YAML mapping"，用户看到的就是
         * 「导入订阅失败」。猜不出来的客户端仍然拿默认的 base64 列表。
         */
        if (! in_array($target, ['clash', 'singbox'], true)) {
            $target = $this->targetFromUserAgent($request->userAgent());
        }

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

    /**
     * 按 User-Agent 判断客户端要哪种格式，认不出来就返回空串（走默认格式）。
     *
     * 只匹配各家真正会发的名字：`clash` 一个词就覆盖了 Clash Verge / Clash
     * Verge Rev / Clash for Windows / ClashX / FlClash / Clash Meta 这一整片；
     * `stash` 与 Clash 兼容同一份 YAML。sing-box 系客户端发的是 `SFA/1.11.0`
     * 这种短名，所以两种写法都要认。
     */
    private function targetFromUserAgent(?string $userAgent): string
    {
        $agent = strtolower((string) $userAgent);

        foreach (['clash', 'mihomo', 'stash'] as $needle) {
            if (str_contains($agent, $needle)) {
                return 'clash';
            }
        }

        foreach (['sing-box', 'sfa/', 'sfi/', 'sfm/', 'sft/'] as $needle) {
            if (str_contains($agent, $needle)) {
                return 'singbox';
            }
        }

        return '';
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
     * `Vary: User-Agent` 不是可选项：同一个地址现在会按客户端返回不同格式，
     * 中间只要有 CDN / 反向代理缓存，缺这个头就会把 base64 列表喂给 Clash，
     * 而现象是「有些人导入失败、有些人正常」——几乎无法归因。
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
            'Vary' => 'User-Agent',
        ];
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SubscriptionLinkBuilder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SubscriptionController extends Controller
{
    public function __invoke(Request $request, string $token, SubscriptionLinkBuilder $builder): Response
    {
        $user = User::query()->where('sub_token', $token)->first();

        abort_if($user === null, 404);

        if (! $user->canConnect()) {
            return response(base64_encode(''), 200, [
                'Content-Type' => 'text/plain; charset=utf-8',
                'Subscription-Userinfo' => sprintf(
                    'upload=0; download=%d; total=%d; expire=%d',
                    $user->traffic_used,
                    $user->traffic_limit,
                    $user->expired_at?->timestamp ?? 0,
                ),
            ]);
        }

        return response($builder->payload($user), 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Subscription-Userinfo' => sprintf(
                'upload=0; download=%d; total=%d; expire=%d',
                $user->traffic_used,
                $user->traffic_limit,
                $user->expired_at?->timestamp ?? 0,
            ),
            'Profile-Update-Interval' => '12',
        ]);
    }
}

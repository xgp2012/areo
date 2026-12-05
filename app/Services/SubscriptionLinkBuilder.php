<?php

namespace App\Services;

use App\Models\Node;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Builds the artefacts a client needs to connect: a base64 Shadowsocks
 * subscription payload plus the share links for every active node.
 */
class SubscriptionLinkBuilder
{
    /**
     * @return Collection<int, array{name:string,group:string,country_code:string,host:string,port:int,method:string,link:string,load:int,health:string}>
     */
    public function nodes(User $user): Collection
    {
        return $this->eligibleNodes($user)
            ->map(fn (Node $node) => [
                'id' => $node->id,
                'name' => $node->name,
                'group' => $node->group,
                'country_code' => $node->country_code,
                'host' => $node->host,
                'port' => $node->port,
                'method' => $node->method,
                'plugin' => $node->plugin,
                'load' => (int) $node->load,
                'health' => $node->health(),
                'link' => $this->link($user, $node),
            ]);
    }

    /**
     * The lines this account may use.
     *
     * A plan scopes them; a plan with nothing assigned (or an account with no
     * current plan at all) falls back to every active node, so upgrading the
     * panel never leaves existing customers with an empty subscription.
     *
     * @return Collection<int, Node>
     */
    private function eligibleNodes(User $user): Collection
    {
        $query = Node::query()->active()->ordered();

        $planNodes = $user->activePlan()?->nodes()->pluck('nodes.id') ?? collect();

        if ($planNodes->isNotEmpty()) {
            $query->whereIn('nodes.id', $planNodes->all());
        }

        return $query->get();
    }

    /** ss://base64(method:password)@host:port#name */
    public function link(User $user, Node $node): string
    {
        $credentials = base64_encode($node->method.':'.$user->secret);
        $credentials = rtrim(strtr($credentials, '+/', '-_'), '=');

        return sprintf(
            'ss://%s@%s:%d#%s',
            $credentials,
            $node->host,
            $node->port,
            rawurlencode($node->name),
        );
    }

    /** Base64 encoded newline separated link list — what `curl`-style clients expect. */
    public function payload(User $user): string
    {
        $links = $this->nodes($user)->pluck('link')->implode("\n");

        return base64_encode($links);
    }

    public function url(User $user): string
    {
        return route('subscription.show', ['token' => $user->sub_token]);
    }

    /** Quick import string used by the dashboard "one-tap import" affordance. */
    public function qrPayload(User $user): string
    {
        return $this->url($user);
    }

    public function clientSnippet(User $user): string
    {
        return sprintf(
            'curl -fsSL %s -A "%s" | base64 -d',
            $this->url($user),
            'AeroPanel/'.Str::of(config('app.name'))->slug(),
        );
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Node;
use App\Services\NodeProvisioner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class NodeController extends Controller
{
    public function __construct(private readonly NodeProvisioner $provisioner) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Admin/Nodes/Index', [
            'nodes' => Node::query()->ordered()->get()->map(fn (Node $node) => [
                'id' => $node->id,
                'name' => $node->name,
                'group' => $node->group,
                'country_code' => $node->country_code,
                'host' => $node->host,
                'port' => $node->port,
                'method' => $node->method,
                'rate' => $node->rate,
                'load' => $node->load,
                'health' => $node->health(),
                'traffic_cap_gb' => $node->traffic_cap_gb,
                'is_active' => $node->is_active,
                'sort' => $node->sort,
                // Liveness comes from the agent's minute-by-minute poll.
                'online' => $node->isOnline(),
                'last_seen_at' => $node->last_seen_at?->toIso8601String(),
                // A node behind a CDN or reverse proxy registers the proxy's
                // address, which silently breaks every subscription link it
                // appears in. Flagged so an operator notices before customers do.
                'host_is_private' => $this->isPrivateHost((string) $node->host),
                // Shown so an operator can copy it into the node agent config.
                'report_token' => $node->password,
                'report_url' => route('api.nodes.traffic', $node),
            ]),
            'groups' => Node::query()->distinct()->pluck('group'),
            /*
             * 一键安装挑了什么，得让运营者看得见：命令里只有令牌，看不出端口
             * 和加密方式。值放在 flash 里，只有紧随重定向的那一次请求读得到。
             */
            'quick_node' => $request->session()->get('quick_node'),
        ]);
    }

    /**
     * Mint a one-time install command for a server that is not a node yet.
     *
     * Nothing is created here: the node row appears when the server redeems
     * the token and reports its own address, which is the only way the panel
     * can learn an IP the operator did not have to type.
     */
    public function provision(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'group' => ['required', 'string', 'max:32'],
            'country_code' => ['required', 'string', 'size:2'],
            'port' => ['required', 'integer', 'min:1', 'max:65535'],
            'method' => ['required', 'string', 'max:32'],
        ]);

        $token = $this->provisioner->issue($data, $request->user());

        return back()
            ->with('success', '安装命令已生成，'.NodeProvisioner::TOKEN_TTL_MINUTES.' 分钟内有效。')
            ->with('install_command', $this->provisioner->command($token, $request->getSchemeAndHttpHost()))
            ->with('install_expires_at', $token->expires_at->toIso8601String());
    }

    /**
     * 一键安装：不填任何字段，直接给出命令。
     *
     * 端口、名称、加密方式都由面板挑好，国家码留成 XX 占位，等服务器注册时
     * 用它自己探测到的国家补上——运营者少一次输入，也少一次填错的机会。
     */
    public function quickProvision(Request $request): RedirectResponse
    {
        $token = $this->provisioner->issue($this->provisioner->quickDefaults(), $request->user());

        return back()
            ->with(
                'success',
                '安装命令已生成，自动分配端口 '.$token->port.'，'
                    .NodeProvisioner::TOKEN_TTL_MINUTES.' 分钟内有效。',
            )
            ->with('install_command', $this->provisioner->command($token, $request->getSchemeAndHttpHost()))
            ->with('install_expires_at', $token->expires_at->toIso8601String())
            ->with('quick_node', [
                'name' => $token->name,
                'port' => $token->port,
                'method' => $token->method,
            ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Node::create($this->validated($request));

        return back()->with('success', '节点已创建。');
    }

    /** True for loopback / RFC1918 / link-local, i.e. an address no client can reach. */
    private function isPrivateHost(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    public function update(Request $request, Node $node): RedirectResponse
    {
        $node->update($this->validated($request));

        return back()->with('success', '节点已更新。');
    }

    public function destroy(Node $node): RedirectResponse
    {
        $node->delete();

        return back()->with('success', '节点已删除。');
    }

    /**
     * Replace the node's report key.
     *
     * `nodes.password` is the bearer token its agent authenticates with, and the
     * edit form never accepted it, so a leaked key could not be revoked at all.
     */
    public function rotate(Node $node): RedirectResponse
    {
        $node->forceFill(['password' => Str::random(40)])->save();

        return back()->with('success', '节点密钥已重置，请把新密钥同步到节点脚本。');
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'group' => ['required', 'string', 'max:32'],
            'country_code' => ['required', 'string', 'size:2'],
            'host' => ['required', 'string', 'max:120'],
            'port' => ['required', 'integer', 'min:1', 'max:65535'],
            'method' => ['required', 'string', 'max:32'],
            'rate' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'load' => ['nullable', 'integer', 'min:0', 'max:100'],
            'traffic_cap_gb' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['required', 'boolean'],
            'sort' => ['nullable', 'integer', 'min:0'],
        ]);
    }
}

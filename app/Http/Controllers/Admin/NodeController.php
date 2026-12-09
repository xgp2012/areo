<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Node;
use App\Services\NodeProvisioner;
use App\Services\RealityDestChecker;
use App\Support\NodeKernel;
use App\Support\NodeProtocol;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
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
                // NAT 映射：客户端实际要连的端口。为空表示与 `port` 相同。
                'public_port' => $node->public_port,
                'public_port_effective' => $node->publicPort(),
                // 表单回填用（`8443, 9000:30000`）。
                'extra_ports' => $this->formatExtraPorts($node),
                // 客户端能用的全部端点：订阅里每个端口一条线路。
                'endpoints' => $node->endpointPairs(),
                'method' => $node->method,
                // 协议决定客户端拿到 ss:// 还是 vless://，也决定下面几个字段有没有值。
                'protocol' => $node->protocol,
                // 服务端实现（xray / singbox）：客户端看不见，换它不用换客户端。
                'kernel' => NodeKernel::normalize($node->kernel),
                'link_scheme' => $node->linkScheme(),
                'reality_public_key' => $node->reality_public_key,
                'reality_short_id' => $node->reality_short_id,
                'reality_dest' => $node->reality_dest,
                'reality_server_names' => $node->reality_server_names,
                // 私钥不出现在这里，也已被 Node::$hidden 挡住序列化。
                'ws_path' => $node->ws_path,
                // 伪装目标最近一次探测的结果（panel:check-reality 写入）。
                'reality_checked_at' => $node->reality_checked_at?->toIso8601String(),
                'reality_dest_ok' => $node->reality_dest_ok,
                'reality_dest_detail' => $node->reality_dest_detail,
                'rate' => $node->rate,
                'load' => $node->load,
                'health' => $node->health(),
                /*
                 * 「状态」列的唯一口径：按心跳 / 内核状态 / 握手耗时推导，
                 * 不再读 `load`（那是人工维护的数字，默认 0 会永远显示"健康"）。
                 */
                'status' => $node->status(),
                'kernel_state' => $node->kernel_state,
                'kernel_checked_at' => $node->kernel_checked_at?->toIso8601String(),
                'traffic_cap_gb' => $node->traffic_cap_gb,
                // 已用流量与是否超限：上限到了就不再下发订阅、节点也拿不到账户。
                'traffic_used_bytes' => $node->traffic_used_bytes,
                'traffic_cap_percent' => $node->trafficCapPercent(),
                'over_cap' => $node->isOverCap(),
                // 面板到节点的 TCP 握手耗时；null = 还没测过或连不上。
                'latency_ms' => $node->latency_ms,
                'latency_checked_at' => $node->latency_checked_at?->toIso8601String(),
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
            'protocols' => NodeProtocol::options(),
            'kernels' => NodeKernel::options(),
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
            'method' => ['nullable', 'string', 'max:32'],
            'protocol' => ['nullable', 'string', Rule::in(NodeProtocol::keys())],
            // 内核：留空按 xray（历史行为）。
            'kernel' => ['nullable', 'string', Rule::in(NodeKernel::KEYS)],
            'reality_dest' => ['nullable', 'string', 'max:120', 'required_if:protocol,'.NodeProtocol::VLESS_REALITY],
            'ws_path' => ['nullable', 'string', 'max:64', 'regex:/^\//', 'required_if:protocol,'.NodeProtocol::VLESS_WS],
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
     * 唯一可选的参数是协议：REALITY 的端口与伪装目标与 shadowsocks 不同，
     * 不能都按一个默认值发。
     */
    public function quickProvision(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'protocol' => ['nullable', 'string', Rule::in(NodeProtocol::keys())],
            // 内核：留空按 xray（历史行为）。
            'kernel' => ['nullable', 'string', Rule::in(NodeKernel::KEYS)],
        ]);

        $defaults = $this->provisioner->quickDefaults($data['protocol'] ?? null);
        $token = $this->provisioner->issue($defaults, $request->user());

        return back()
            ->with(
                'success',
                '安装命令已生成，自动分配端口 '.$token->port.'（'.NodeProtocol::label($token->protocol).'），'
                    .NodeProvisioner::TOKEN_TTL_MINUTES.' 分钟内有效。',
            )
            ->with('install_command', $this->provisioner->command($token, $request->getSchemeAndHttpHost()))
            ->with('install_expires_at', $token->expires_at->toIso8601String())
            ->with('quick_node', [
                'name' => $token->name,
                'port' => $token->port,
                'method' => $token->method,
                'protocol' => $token->protocol,
            ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        // 老表单不带协议，按默认值落库，不能因为缺字段就把节点建成半成品。
        $data['protocol'] ??= NodeProtocol::SHADOWSOCKS;
        $data['method'] ??= (string) config('panel.node.default_method', 'aes-256-gcm');

        Node::create($data);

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

    /**
     * 重新生成 REALITY 密钥对与 short id。
     *
     * 换掉之后该节点的所有客户端都必须重新导入订阅：`pbk` 变了，旧链接握手
     * 不会成功。这既是吊销泄露密钥的手段，也是它必须先确认一次的原因。
     */
    public function rotateReality(Node $node): RedirectResponse
    {
        if (! $node->isReality()) {
            return back()->withErrors(['reality' => '该节点不是 REALITY 协议，没有可轮换的密钥。']);
        }

        $node->rotateRealityIdentity();

        return back()->with('success', '已重新生成 REALITY 密钥与 short id，旧订阅链接立即失效，请让客户端重新导入。');
    }

    /**
     * 立即探测一次伪装目标。
     *
     * 平时这件事由节点心跳带着做（见 RealityDestChecker），这里给运维一个
     * "改完 dest 马上想知道结果"的入口。
     */
    public function checkReality(Node $node, RealityDestChecker $checker): RedirectResponse
    {
        if (! $node->isReality()) {
            return back()->withErrors(['reality' => '该节点不是 REALITY 协议，没有伪装目标可探测。']);
        }

        $result = $checker->check($node);

        if (! $result['ok']) {
            return back()->with('error', '伪装目标异常：'.$result['detail']);
        }

        return back()->with('success', '伪装目标正常：'.$result['detail']);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'group' => ['required', 'string', 'max:32'],
            'country_code' => ['required', 'string', 'size:2'],
            'host' => ['required', 'string', 'max:120'],
            'port' => ['required', 'integer', 'min:1', 'max:65535'],
            /*
             * NAT 映射：外网端口由服务商指定，与内网监听端口不同。留空表示
             * 两者相同（没有 NAT 的机器就是这种情况）。
             */
            'public_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            /*
             * 附加监听端口，文本形式：`8443, 9000:30000`（后者是 监听:对外）。
             * 外网 443/80 不可用或 NAT 只给了一个高位端口时，多听几个端口，
             * 订阅里每个端口一条线路，客户端哪条能通就用哪条。
             */
            'extra_ports' => ['nullable', 'string', 'max:255'],
            // 加密方式只对 shadowsocks 有意义；VLESS 节点留空即沿用列默认值。
            'method' => ['nullable', 'string', 'max:32'],
            'protocol' => ['nullable', 'string', Rule::in(NodeProtocol::keys())],
            // 内核：留空按 xray（历史行为）。
            'kernel' => ['nullable', 'string', Rule::in(NodeKernel::KEYS)],
            'reality_dest' => ['nullable', 'string', 'max:120', 'required_if:protocol,'.NodeProtocol::VLESS_REALITY],
            'reality_server_names' => ['nullable', 'string', 'max:255'],
            'ws_path' => ['nullable', 'string', 'max:64', 'regex:/^\//', 'required_if:protocol,'.NodeProtocol::VLESS_WS],
            'rate' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'load' => ['nullable', 'integer', 'min:0', 'max:100'],
            'traffic_cap_gb' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['required', 'boolean'],
            'sort' => ['nullable', 'integer', 'min:0'],
        ]);

        // 附加端口是文本输入，在这里解析成 JSON（`8443, 9000:30000`）。
        $data['extra_ports'] = $this->parseExtraPorts($request->input('extra_ports'));

        return $data;
    }

    /**
     * `8443, 9000:30000` → `[{"port":8443},{"port":9000,"public":30000}]`。
     *
     * 认中文逗号与空白分隔；非法项直接丢掉（运营者手抖打错一个数字，不该让
     * 整次保存失败）。空输入返回 null，表示"没有附加端口"。
     *
     * @return list<array{port:int, public?:int}>|null
     */
    private function parseExtraPorts(mixed $raw): ?array
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $list = [];

        foreach (preg_split('/[\s,，、]+/u', trim($raw)) ?: [] as $chunk) {
            if ($chunk === '') {
                continue;
            }

            $parts = explode(':', $chunk);
            $port = (int) ($parts[0] ?? 0);

            if ($port < 1 || $port > 65535) {
                continue;
            }

            $item = ['port' => $port];
            $public = (int) ($parts[1] ?? 0);

            if ($public >= 1 && $public <= 65535 && $public !== $port) {
                $item['public'] = $public;
            }

            $list[$port] = $item;
        }

        return $list === [] ? null : array_values($list);
    }

    /** 表单回填：把 JSON 再拼回 `8443, 9000:30000`。 */
    private function formatExtraPorts(Node $node): string
    {
        return implode(', ', array_map(
            static fn (array $pair): string => ($pair['public'] ?? null) !== null
                ? $pair['port'].':'.$pair['public']
                : (string) $pair['port'],
            $node->extraPortList(),
        ));
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Node;
use App\Services\NodeInstallScript;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 把 agent 脚本本体下发给节点，供它自更新。
 *
 * 以前每改一次 agent（修 bug、加检查）都得回面板重新生成安装命令、重装一遍
 * 节点：那会新建一个节点行，还要重填对外端口、让客户端重新导入。有了这个端点，
 * agent 每半小时比对一次哈希，不一样就自己换掉。
 *
 * 脚本里没有任何密钥（运行期配置在 `/etc/aero-node/agent.env`），所以它不是秘密；
 * 仍然要求节点密钥，是因为一个免鉴权的公网端点会变成免费分发器，也让"谁能读到
 * 这套节点代码"变得无从判断。
 */
class NodeAgentController extends Controller
{
    public function __invoke(Request $request, Node $node, NodeInstallScript $scripts): Response
    {
        if (! $node->is_active) {
            return response()->json(['message' => '节点已停用。'], 403);
        }

        $token = $request->bearerToken() ?? $request->input('token');

        if (! is_string($token) || ! $node->password || ! hash_equals($node->password, $token)) {
            return response()->json(['message' => '节点密钥无效。'], 401);
        }

        $script = $scripts->agentScript();

        return response($script, 200, [
            'Content-Type' => 'text/x-shellscript; charset=utf-8',
            // agent 自己算 sha256 比对；ETag 只是给中间的缓存用的。
            'ETag' => '"'.sha1($script).'"',
            'Cache-Control' => 'no-cache, private',
        ]);
    }
}

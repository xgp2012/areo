<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\NodeConfigBuilder;
use App\Services\NodeProvisioner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Turns an install token into a real node row.
 *
 * The node reports its own address here, which is why the operator never has
 * to type an IP: the server being installed knows where it is, and the panel
 * only ever sees the value that server sent.
 */
class NodeRegistrationController extends Controller
{
    public function __invoke(Request $request, NodeProvisioner $provisioner, NodeConfigBuilder $config): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'host' => ['nullable', 'string', 'max:120'],
            /*
             * 安装脚本按服务器出口 IP 猜的国家。非两位字母一律拒掉：把 "h1"
             * 这种垃圾存进 nodes.country_code，后台的地区列就废了。
             */
            'country' => ['nullable', 'string', 'size:2', 'alpha'],
        ]);

        $registered = $provisioner->register(
            $data['token'],
            (string) $request->ip(),
            $data['host'] ?? null,
            isset($data['country']) ? strtoupper($data['country']) : null,
        );

        if ($registered === null) {
            return response()->json(['message' => '安装令牌无效或已使用。'], 404);
        }

        $node = $registered['node'];

        return response()->json([
            'node' => [
                'id' => $node->id,
                'name' => $node->name,
                'host' => $node->host,
                'port' => $node->port,
                'method' => $node->method,
            ],
            'report_token' => $registered['report_token'],
            'report_url' => route('api.nodes.traffic', $node),
            'users_url' => route('api.nodes.users', $node),
            // The agent queries counters here; it comes from the same place
            // that builds the config, so the two cannot drift apart.
            'xray_api' => $config->apiAddress(),
        ], 201);
    }
}

<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>节点掉线告警</title>
</head>
<body style="margin:0;padding:0;background:#f4f6f8;font-family:-apple-system,'Segoe UI','Microsoft YaHei',sans-serif;color:#1f2a30;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f6f8;padding:32px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border:1px solid #e2e8ee;border-radius:12px;padding:32px;">
                    <tr>
                        <td>
                            <p style="margin:0 0 6px;font-size:13px;letter-spacing:.08em;text-transform:uppercase;color:#8b9aa6;">{{ $siteName }}</p>
                            <h1 style="margin:0 0 18px;font-size:22px;line-height:1.3;">{{ count($nodes) }} 个节点掉线</h1>

                            <p style="margin:0 0 18px;font-size:15px;line-height:1.7;">
                                下面这些节点已经超过 <strong>{{ $thresholdMinutes }} 分钟</strong>没有心跳。
                                节点上的 agent 每 60 秒会来拉一次账户列表，超过这个时间说明机器或进程已经不可用。
                            </p>

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #e2e8ee;border-radius:8px;font-size:14px;">
                                <tr style="background:#f7f9fb;">
                                    <th align="left" style="padding:10px 12px;border-bottom:1px solid #e2e8ee;">节点</th>
                                    <th align="left" style="padding:10px 12px;border-bottom:1px solid #e2e8ee;">地址</th>
                                    <th align="left" style="padding:10px 12px;border-bottom:1px solid #e2e8ee;">最后心跳</th>
                                </tr>
                                @foreach ($nodes as $node)
                                    <tr>
                                        <td style="padding:10px 12px;border-bottom:1px solid #f0f3f6;">#{{ $node['id'] }} {{ $node['name'] }}</td>
                                        <td style="padding:10px 12px;border-bottom:1px solid #f0f3f6;color:#5b6b77;">{{ $node['host'] }}</td>
                                        <td style="padding:10px 12px;border-bottom:1px solid #f0f3f6;color:#5b6b77;">{{ $node['last_seen_at'] }}</td>
                                    </tr>
                                @endforeach
                            </table>

                            <p style="margin:24px 0 0;">
                                <a href="{{ $nodesUrl }}"
                                   style="display:inline-block;background:#ff8a4c;color:#1f2a30;font-weight:700;text-decoration:none;padding:12px 22px;border-radius:8px;">
                                    打开节点管理
                                </a>
                            </p>

                            <p style="margin:18px 0 0;font-size:12px;line-height:1.7;color:#8b9aa6;">
                                排查顺序：<code>systemctl status aero-node</code> → <code>journalctl -u aero-node -n 50</code>
                                → <code>systemctl status xray</code>。节点恢复心跳后，下一次掉线才会再次告警。
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>

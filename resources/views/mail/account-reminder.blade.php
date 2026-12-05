<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $kind === 'expiring' ? '套餐即将到期' : '流量即将用尽' }}</title>
</head>
<body style="margin:0;padding:0;background:#f4f6f8;font-family:-apple-system,'Segoe UI','Microsoft YaHei',sans-serif;color:#1f2a30;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f6f8;padding:32px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#ffffff;border:1px solid #e2e8ee;border-radius:12px;padding:32px;">
                    <tr>
                        <td>
                            <p style="margin:0 0 6px;font-size:13px;letter-spacing:.08em;text-transform:uppercase;color:#8b9aa6;">{{ $siteName }}</p>
                            <h1 style="margin:0 0 18px;font-size:22px;line-height:1.3;">
                                {{ $kind === 'expiring' ? '你的套餐快到期了' : '你的流量快用完了' }}
                            </h1>

                            <p style="margin:0 0 14px;font-size:15px;line-height:1.7;">{{ $displayName }}，你好：</p>

                            <p style="margin:0 0 18px;font-size:15px;line-height:1.7;">
                                @if ($kind === 'expiring')
                                    当前套餐 <strong>{{ $detail }}</strong>。到期后订阅链接会停止工作，
                                    续费可以保留剩余天数并叠加新周期。
                                @else
                                    当前流量 <strong>{{ $detail }}</strong>。用尽后所有线路会停止转发，
                                    升级套餐可以立即恢复并重置本期用量。
                                @endif
                            </p>

                            <p style="margin:0 0 24px;">
                                <a href="{{ $plansUrl }}"
                                   style="display:inline-block;background:#ff8a4c;color:#1f2a30;font-weight:700;text-decoration:none;padding:12px 22px;border-radius:8px;">
                                    {{ $kind === 'expiring' ? '去续费' : '查看套餐' }}
                                </a>
                            </p>

                            <p style="margin:0;padding-top:18px;border-top:1px solid #e2e8ee;font-size:12px;line-height:1.7;color:#8b9aa6;">
                                不想再收到这类提醒？续费后本周期内不会重复发送。
                                这封邮件由系统自动发出，无需回复。
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>

<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>工单回复</title>
</head>
<body style="margin:0;padding:0;background:#f4f6f8;font-family:-apple-system,'Segoe UI','Microsoft YaHei',sans-serif;color:#1f2a30;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f6f8;padding:32px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#ffffff;border:1px solid #e2e8ee;border-radius:12px;padding:32px;">
                    <tr>
                        <td>
                            <p style="margin:0 0 6px;font-size:13px;letter-spacing:.08em;text-transform:uppercase;color:#8b9aa6;">{{ $siteName }}</p>
                            <h1 style="margin:0 0 18px;font-size:22px;line-height:1.3;">你的工单有新的回复</h1>

                            <p style="margin:0 0 14px;font-size:15px;line-height:1.7;">{{ $displayName }}，你好：</p>

                            <p style="margin:0 0 18px;font-size:15px;line-height:1.7;">
                                关于工单 <strong>{{ $subject }}</strong>，客服回复如下：
                            </p>

                            {{-- 正文是运维手写的纯文本：`e()` 先转义，`nl2br` 只负责还原换行。 --}}
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 24px;background:#f7f9fb;border-left:3px solid #ff8a4c;border-radius:6px;">
                                <tr>
                                    <td style="padding:16px 18px;font-size:15px;line-height:1.7;">{!! nl2br(e($replyBody)) !!}</td>
                                </tr>
                            </table>

                            <p style="margin:0 0 24px;">
                                <a href="{{ $url }}"
                                   style="display:inline-block;background:#ff8a4c;color:#1f2a30;font-weight:700;text-decoration:none;padding:12px 22px;border-radius:8px;">
                                    查看工单
                                </a>
                            </p>

                            <p style="margin:0 0 8px;font-size:13px;line-height:1.7;color:#5b6b77;">
                                按钮点不动就把下面这个地址复制到浏览器：
                            </p>
                            <p style="margin:0 0 24px;font-size:12px;line-height:1.6;word-break:break-all;color:#2f6fa8;">{{ $url }}</p>

                            <p style="margin:0;padding-top:18px;border-top:1px solid #e2e8ee;font-size:12px;line-height:1.7;color:#8b9aa6;">
                                这封邮件由 {{ $siteName }} 系统自动发出，直接回复不会送到客服。
                                还有问题请回到工单里继续追问。
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>

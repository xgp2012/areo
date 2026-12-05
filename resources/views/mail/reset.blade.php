<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>重置密码</title>
</head>
<body style="margin:0;padding:0;background:#f4f6f8;font-family:-apple-system,'Segoe UI','Microsoft YaHei',sans-serif;color:#1f2a30;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f6f8;padding:32px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#ffffff;border:1px solid #e2e8ee;border-radius:12px;padding:32px;">
                    <tr>
                        <td>
                            <p style="margin:0 0 6px;font-size:13px;letter-spacing:.08em;text-transform:uppercase;color:#8b9aa6;">{{ $siteName }}</p>
                            <h1 style="margin:0 0 18px;font-size:22px;line-height:1.3;">重置你的密码</h1>

                            <p style="margin:0 0 14px;font-size:15px;line-height:1.7;">{{ $displayName }}，你好：</p>

                            <p style="margin:0 0 22px;font-size:15px;line-height:1.7;">
                                我们收到了这个邮箱的密码重置请求。点击下面的按钮设置新密码，
                                链接 <strong>60 分钟</strong>内有效，且只能使用一次。
                            </p>

                            <p style="margin:0 0 24px;">
                                <a href="{{ $url }}"
                                   style="display:inline-block;background:#ff8a4c;color:#1f2a30;font-weight:700;text-decoration:none;padding:12px 22px;border-radius:8px;">
                                    设置新密码
                                </a>
                            </p>

                            <p style="margin:0 0 8px;font-size:13px;line-height:1.7;color:#5b6b77;">
                                按钮点不动就把下面这个地址复制到浏览器：
                            </p>
                            <p style="margin:0 0 24px;font-size:12px;line-height:1.6;word-break:break-all;color:#2f6fa8;">{{ $url }}</p>

                            <p style="margin:0;padding-top:18px;border-top:1px solid #e2e8ee;font-size:12px;line-height:1.7;color:#8b9aa6;">
                                不是你申请的？忽略这封邮件即可，密码不会改变。
                                如果反复收到，建议检查邮箱是否已泄露。
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>

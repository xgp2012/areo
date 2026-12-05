<?php
$e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$values = is_array($values ?? null) ? $values : [];
$checks = is_array($checks ?? null) ? $checks : [];
$errors = is_array($errors ?? null) ? $errors : [];
$logs = is_array($logs ?? null) ? $logs : [];
$installed = (bool) ($installed ?? false);
$success = (bool) ($success ?? false);
$canInstall = (bool) ($canInstall ?? false);
?><!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="dark">
    <title>安装控制台 · Aero</title>
    <style>
        :root{color-scheme:dark;--navy:#071426;--panel:#0d2037;--panel2:#102944;--line:#23415f;--muted:#9bb0c8;--text:#edf5ff;--orange:#ff9c43;--green:#62d6a2;--red:#ff7777;font-family:Inter,"Segoe UI","Microsoft YaHei",sans-serif}*{box-sizing:border-box}body{margin:0;min-height:100vh;color:var(--text);background:radial-gradient(ellipse at 15% 0%,#153457 0,transparent 42%),linear-gradient(145deg,#071426,#091a2d 58%,#0a1c30);font-size:15px;line-height:1.6}.shell{max-width:1180px;margin:auto;padding:34px 28px 48px}.topbar{display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid #29435e;padding:0 0 24px}.brand{display:flex;align-items:center;gap:13px}.brand-mark{display:grid;place-items:center;width:42px;height:42px;background:var(--orange);color:#14273a;font-weight:900;font-size:21px;clip-path:polygon(0 0,100% 0,100% 72%,72% 100%,0 100%)}.brand-name{font-weight:750;letter-spacing:.02em}.brand-sub{color:var(--muted);font-size:12px}.console-state{color:#c3d1df;font-size:13px;display:flex;align-items:center;gap:9px}.console-state:before{content:"";width:8px;height:8px;border-radius:50%;background:var(--orange);box-shadow:0 0 12px #ff9c4380}.intro{padding:39px 0 31px;max-width:720px}.intro h1{font-size:clamp(30px,4vw,46px);line-height:1.16;margin:0 0 13px;letter-spacing:-.035em}.intro p{color:#b7c7d8;margin:0;max-width:650px}.layout{display:grid;grid-template-columns:minmax(280px,.82fr) minmax(0,1.45fr);gap:20px;align-items:start}.panel{background:linear-gradient(160deg,rgba(16,41,68,.96),rgba(11,29,49,.98));border:1px solid var(--line);border-radius:9px;box-shadow:0 18px 45px #020b1680}.panel-head{padding:20px 22px 16px;border-bottom:1px solid #203b57}.panel-head h2{margin:0;font-size:18px}.panel-head p{margin:5px 0 0;color:var(--muted);font-size:13px}.checks{list-style:none;padding:0;margin:0}.checks li{padding:15px 22px;border-bottom:1px solid #1b344e;display:grid;grid-template-columns:22px 1fr;gap:10px}.checks li:last-child{border-bottom:0}.mark{font-weight:800;color:var(--green)}.mark.bad{color:var(--red)}.check-label{font-weight:650}.check-detail{font-size:13px;color:var(--muted);margin-top:2px;overflow-wrap:anywhere}.form-body{padding:21px 22px 24px}.errors{padding:13px 15px;margin:0 0 18px;border:1px solid #874949;background:#401f28;color:#ffd6d6;border-radius:6px}.errors ul{padding-left:20px;margin:0}.group-title{font-size:13px;color:#ffbd7d;font-weight:750;padding-bottom:10px;border-bottom:1px solid #29435e;margin:4px 0 16px}.fields{display:grid;grid-template-columns:1fr 1fr;gap:14px 15px}.field{min-width:0}.field.wide{grid-column:1/-1}label{display:block;font-size:13px;font-weight:650;margin:0 0 6px;color:#deebf7}.hint{font-size:12px;color:#9fb2c7;margin:5px 0 0}input[type=text],input[type=url],input[type=email],input[type=password],input[type=number]{width:100%;height:42px;border:1px solid #36536f;border-radius:5px;padding:0 12px;background:#08192b;color:var(--text);font:inherit;outline:none}input::placeholder{color:#7189a2}input:focus-visible{border-color:var(--orange);box-shadow:0 0 0 3px #ff9c4330}.section-gap{margin-top:23px}.checkbox-row{display:flex;align-items:flex-start;gap:10px;margin:20px 0 2px;color:#d9e5f0;font-size:13px}.checkbox-row input{accent-color:var(--orange);width:17px;height:17px;margin:2px 0 0}.warning{margin:19px 0 0;padding:13px 15px;border-left:3px solid var(--orange);background:#172b40;color:#c8d6e4;font-size:13px}.warning strong{color:#ffe0bd}.actions{margin-top:20px;display:flex;align-items:center;gap:13px;flex-wrap:wrap}.submit{border:0;border-radius:5px;padding:12px 20px;background:var(--orange);color:#17283a;font-weight:800;font-size:14px;cursor:pointer}.submit:hover:not(:disabled){background:#ffb064}.submit:disabled{opacity:.48;cursor:not-allowed}.action-note{font-size:12px;color:var(--muted)}button:focus-visible,a:focus-visible,input:focus-visible{outline:2px solid #ffd09c;outline-offset:3px}.locked,.result{max-width:760px;margin:34px auto;padding:30px}.status-icon{color:var(--green);font-size:27px;font-weight:800}.locked h1,.result h1{margin:8px 0;font-size:32px}.locked p,.result p{color:#c0cede}.login-link{display:inline-block;color:#17283a;background:var(--orange);text-decoration:none;font-weight:750;padding:10px 17px;border-radius:5px;margin-top:10px}.logs{background:#071523;border:1px solid #26415b;border-radius:5px;padding:14px 17px;list-style:none;color:#c4d3e1;font:13px/1.8 ui-monospace,Consolas,monospace;overflow-wrap:anywhere}.footer{margin-top:24px;padding-top:17px;border-top:1px solid #203a54;color:#8ea4ba;font-size:12px;text-align:center}@media(max-width:760px){.shell{padding:20px 16px 34px}.layout{grid-template-columns:1fr}.intro{padding:29px 0 22px}.topbar{padding-bottom:17px}.fields{grid-template-columns:1fr}.field.wide{grid-column:auto}.panel-head,.form-body{padding-left:17px;padding-right:17px}}@media(prefers-reduced-motion:reduce){*,*::before,*::after{scroll-behavior:auto!important;transition:none!important}}
    </style>
</head>
<body>
<div class="shell">
    <header class="topbar"><div class="brand"><div class="brand-mark" aria-hidden="true">A</div><div><div class="brand-name">Aero 控制台</div><div class="brand-sub">系统初始化向导</div></div></div><div class="console-state"><?= $installed ? '安装已锁定' : '安装环境' ?></div></header>
    <?php if ($installed) { ?>
        <main class="panel locked"><div class="status-icon" aria-hidden="true">✓</div><h1>系统已完成安装</h1><p>安装入口已锁定。请前往登录页面进入控制台。</p><a class="login-link" href="/login">前往登录</a></main>
    <?php } elseif ($success) { ?>
        <main class="panel result"><div class="status-icon" aria-hidden="true">✓</div><h1>安装成功</h1><p>初始化已完成。安装入口现已自动锁定，请使用刚创建的管理员账户登录。</p><?php if ($logs !== []) { ?><h2>安装记录</h2><ul class="logs"><?php foreach ($logs as $log) { ?><li><?= $e($log) ?></li><?php } ?></ul><?php } ?><a class="login-link" href="/login">前往登录</a></main>
    <?php } else { ?>
        <section class="intro"><h1>三步装好</h1><p>填数据库（宝塔里那个库）→ 填管理员账号 → 点安装。装完用这个邮箱登录就行。</p></section>
        <main class="layout">
            <section class="panel" aria-labelledby="checks-title"><div class="panel-head"><h2 id="checks-title">环境检查</h2><p>安装前确认运行环境符合要求</p></div><ul class="checks"><?php if ($checks === []) { ?><li><span class="mark">—</span><div><div class="check-label">尚无检查结果</div><div class="check-detail">请确认安装程序已执行环境检查。</div></div></li><?php } else { ?><?php foreach ($checks as $check) { ?><?php $check = is_array($check) ? $check : []; ?><li><span class="mark<?= ! empty($check['ok']) ? '' : ' bad' ?>" aria-label="<?= ! empty($check['ok']) ? '通过' : '未通过' ?>"><?= ! empty($check['ok']) ? '✓' : '!' ?></span><div><div class="check-label"><?= $e($check['label'] ?? '') ?></div><div class="check-detail"><?= $e($check['detail'] ?? '') ?></div></div></li><?php } ?><?php } ?></ul></section>
            <section class="panel" aria-labelledby="form-title"><div class="panel-head"><h2 id="form-title">填这几项就能装</h2><p>其他配置会自动处理</p></div><div class="form-body">
                <?php if ($errors !== []) { ?><div class="errors" role="alert"><ul><?php foreach ($errors as $error) { ?><li><?= $e($error) ?></li><?php } ?></ul></div><?php } ?>
                <form method="POST" action="" id="installer-form"><input type="hidden" name="csrf" value="<?= $e($csrf ?? '') ?>"><input type="hidden" name="site_name" value="<?= $e($values['site_name'] ?? 'Aero Panel') ?>"><input type="hidden" name="db_host" value="127.0.0.1"><input type="hidden" name="db_port" value="3306"><input type="hidden" name="create_database" value="1">
                    <div class="group-title">站点</div><div class="fields">
                        <div class="field wide"><label for="site_url">站点地址</label><input id="site_url" name="site_url" type="text" value="<?= $e($values['site_url'] ?? '') ?>" required autocomplete="url" spellcheck="false" placeholder="https://panel.example.com"><p class="hint">已按当前访问地址填好。它会写入 .env 的 APP_URL，如果与实际域名不符请在这里改掉。</p></div>
                    </div>
                    <div class="group-title section-gap">数据库</div><div class="fields">
                        <div class="field"><label for="db_database">数据库名</label><input id="db_database" name="db_database" type="text" value="<?= $e($values['db_database'] ?? '') ?>" required autocomplete="off" placeholder="宝塔里建的那个库名"><p class="hint">宝塔 → 数据库 里能看到。</p></div>
                        <div class="field"><label for="db_username">数据库用户名</label><input id="db_username" name="db_username" type="text" value="<?= $e($values['db_username'] ?? '') ?>" required autocomplete="username"><p class="hint">通常和库名相同。</p></div>
                        <div class="field wide"><label for="db_password">数据库密码</label><input id="db_password" name="db_password" type="password" autocomplete="new-password" placeholder="宝塔里那个库的密码"><p class="hint">密码不会回显，重新提交时请再填一次。</p></div>
                    </div>
                    <div class="group-title section-gap">管理员账户</div><div class="fields">
                        <div class="field"><label for="admin_email">登录邮箱</label><input id="admin_email" name="admin_email" type="email" value="<?= $e($values['admin_email'] ?? '') ?>" required autocomplete="email" placeholder="you@example.com"><p class="hint">以后用它登录后台。</p></div>
                        <div class="field"><label for="admin_name">你的名字</label><input id="admin_name" name="admin_name" type="text" value="<?= $e($values['admin_name'] ?? '') ?>" required autocomplete="name"><p class="hint">显示在后台左上角。</p></div>
                        <div class="field"><label for="admin_password">登录密码</label><input id="admin_password" name="admin_password" type="password" minlength="12" required autocomplete="new-password"><p class="hint">至少 12 个字符。</p></div>
                        <div class="field"><label for="admin_password_confirmation">再输一次密码</label><input id="admin_password_confirmation" name="admin_password_confirmation" type="password" minlength="12" required autocomplete="new-password"></div>
                    </div>
                    <div class="warning"><strong>就这些，点下面的按钮就行</strong><br>数据库主机、端口、密钥都会自动处理，装完入口自动关闭。站点地址请确认为正式域名。使用空数据库初始化，不会导入演示数据。</div>
                    <div class="actions"><button class="submit" type="submit"<?= $canInstall ? '' : ' disabled' ?>>开始安装</button><span class="action-note" id="submit-note"><?= $canInstall ? '大约需要 10 秒，请不要关闭页面。' : '请先修复未通过的环境检查。' ?></span></div>
                </form>
            </div></section>
        </main>
    <?php } ?>
    <footer class="footer">Aero · 安全初始化</footer>
</div>
<script>
(() => { const form = document.getElementById('installer-form'); if (!form) return; form.addEventListener('submit', () => { const button = form.querySelector('button[type="submit"]'); if (button && !button.disabled) { button.disabled = true; button.textContent = '正在建表…'; const note = document.getElementById('submit-note'); if (note) note.textContent = '正在创建数据表，请勿关闭此页面。'; } }); })();
</script>
</body>
</html>

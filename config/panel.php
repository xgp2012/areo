<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Installer Paths
    |--------------------------------------------------------------------------
    |
    | The web installer writes an APP_KEY-bearing .env, a one-shot form token
    | and an install lock. They are configurable so tests can run the wizard
    | against a throwaway directory instead of the real project root.
    |
    */

    'env_path' => base_path('.env'),

    'install_lock' => storage_path('app/install.lock'),

    'install_token' => storage_path('app/installer.token'),

    /*
    |--------------------------------------------------------------------------
    | Release Packaging
    |--------------------------------------------------------------------------
    |
    | Settings used by `php artisan panel:package`, which produces a zip that
    | can be uploaded to a server without Composer, Node.js or a terminal.
    |
    */

    'release' => [
        'directory' => base_path('release'),

        'exclude' => [
            '.git',
            '.github',
            '.idea',
            '.vscode',
            '.claude',
            '.env.backup',
            '.phpunit.result.cache',
            '.phpunit.cache',
            'node_modules',
            'release',
            '.env',
            // The developer's local SQLite database: demo accounts, hashed
            // passwords and session payloads have no business on a server.
            'database/database.sqlite',
            /*
             * Development-only files. None of them is read at runtime, and
             * several are actively harmful on a server: .mcp.json and boost.json
             * configure local agent tooling, AGENTS.md/CLAUDE.md and docs/ are
             * developer instructions, deploy/ and start.ps1 are local scripts,
             * and phpunit.xml describes a test environment that does not exist
             * there. install.sh is deliberately NOT excluded: README documents
             * it as the CLI install path.
             */
            '.mcp.json',
            'boost.json',
            'AGENTS.md',
            'CLAUDE.md',
            'docs',
            'deploy',
            'updates-site',
            'start.ps1',
            'phpunit.xml',
            'storage/logs',
            'storage/framework/cache/data',
            'storage/framework/sessions',
            'storage/framework/views',
            'storage/inertia-devtools',
            'storage/framework/testing',
            'storage/app/install.lock',
            'storage/app/installer.token',
            // 后台「站点设置」上传的站点图标：属于运营方的数据，不该跟着
            // 发布包发给所有人；更新只覆盖不删除，所以线上那份会留着。
            'public/brand',
            'bootstrap/cache/config.php',
            'bootstrap/cache/routes-v7.php',
            'bootstrap/cache/events.php',
            'bootstrap/cache/services.php',
            'bootstrap/cache/packages.php',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Node Provisioning
    |--------------------------------------------------------------------------
    |
    | Where the one-line installer fetches Xray from. GitHub is frequently
    | unreachable from mainland-China servers, so both steps can be pointed at
    | a mirror without editing the installer script itself. Leave the defaults
    | for the official sources.
    |
    | `install_script` is the URL of XTLS's install-release.sh, fetched and
    | piped into bash. `download_base` is the release download directory the
    | fallback path appends `/<tag>/Xray-linux-<arch>.zip` to.
    |
    */

    'node' => [
        'install_script' => env('PANEL_XRAY_INSTALL_SCRIPT', 'https://github.com/XTLS/Xray-install/raw/main/install-release.sh'),

        'download_base' => env('PANEL_XRAY_DOWNLOAD_BASE', 'https://github.com/XTLS/Xray-core/releases/download'),

        'release_api' => env('PANEL_XRAY_RELEASE_API', 'https://api.github.com/repos/XTLS/Xray-core/releases/latest'),

        /*
         * 节点内核。`xray` 是历史行为；`singbox` 走 sing-box 的配置与安装路径。
         * 客户端**看不见**内核：VLESS + REALITY 是线协议，两个实现都认。
         *
         * 注意：sing-box 的按用户计量是 gRPC（`v2ray_api`），需要 aero-node-stats
         * 助手；在那之前 sing-box 节点能跑但不计量（见 §10.4）。
         */
        'default_kernel' => env('PANEL_NODE_KERNEL', 'xray'),

        // sing-box 的下载源。版本留空表示取 releases/latest。
        'singbox_version' => env('PANEL_SINGBOX_VERSION', ''),

        'singbox_download_base' => env('PANEL_SINGBOX_DOWNLOAD_BASE', 'https://github.com/SagerNet/sing-box/releases/download'),

        'singbox_release_api' => env('PANEL_SINGBOX_RELEASE_API', 'https://api.github.com/repos/SagerNet/sing-box/releases/latest'),

        /*
         * Defaults for the one-click install button. The operator should not
         * have to answer a form to add a line: the panel picks the next free
         * port, the default cipher and a placeholder name, and the node fills
         * in its own address. Everything stays editable afterwards.
         */
        'default_group' => env('PANEL_NODE_GROUP', '默认'),

        'default_method' => env('PANEL_NODE_METHOD', 'aes-256-gcm'),

        'port_base' => (int) env('PANEL_NODE_PORT_BASE', 8388),

        /*
         * REALITY 的伪装目标（`host:port`）。
         *
         * 必须是一个真实存在、支持 TLS 1.3、证书覆盖 serverNames 的站点：
         * REALITY 会把没有正确公钥的探测流量原样代理过去，目标选错等于
         * 自己把"我不是这个站"写在握手里。换目标时记得同步 serverNames。
         */
        'reality_dest' => (string) env('PANEL_REALITY_DEST', 'www.microsoft.com:443'),

        /*
         * 增量增删用户（`xray api adu/rmu`），改配置不再重启内核。
         *
         * **默认关闭**，因为 CLI 的参数形状没法在面板侧验证：一旦猜错，表现是
         * "用户没被加上"——比重启 1 秒糟糕得多。开启后 agent 仍会在每次调用
         * 失败时回退到整份配置 + 重启，所以最坏情况等于没开。
         *
         * 打开之前请在一台节点上验一次：改一个账号的套餐，看
         * `journalctl -u aero-node` 里出现的是「增量应用」而不是「已应用新配置」。
         */
        'incremental_users' => (bool) env('PANEL_NODE_INCREMENTAL_USERS', false),

        /*
         * 按源 IP 的连接数与带宽上限（nftables），`0` = 不限。
         *
         * 这是**节点级、按 IP** 的近似，不是按账号：一个用户在 3 台设备上就有
         * 3 份额度。真正的按账号整形要在内核里做令牌桶（见文档 §14 的说明）。
         * 规则写在独立的 `inet aero_limits` 表里，只作用于节点监听端口，不碰
         * SSH；agent 每次下发都会重算，关掉这两个值即自动清空。
         */
        'limit_connections' => (int) env('PANEL_NODE_CONN_LIMIT', 0),

        'limit_mbps' => (int) env('PANEL_NODE_RATE_MBPS', 0),

        /*
         * 节点掉线多久算掉线、告警间隔。
         *
         * `agent` 每分钟轮询一次，`isOnline()` 用 3 分钟做在线判定；这里刻意
         * 用更长的阈值（默认 15 分钟），避免一次网络抖动就发一封告警邮件。
         */
        'offline_minutes' => (int) env('PANEL_NOTIFY_OFFLINE_MINUTES', 15),

        'offline_repeat_hours' => (int) env('PANEL_NOTIFY_OFFLINE_REPEAT_HOURS', 6),
    ],

    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    |
    | 套餐到期与流量将尽的提醒阈值。改这些不需要动代码，`panel:notify-expiring`
    | 每次运行都会重新读。
    |
    | `alert_email` 留空时，告警发给 `support_email`，再退到最早的那个管理员。
    |
    */

    'notify' => [
        'expiring_days' => (int) env('PANEL_NOTIFY_EXPIRING_DAYS', 3),

        'quota_percent' => (int) env('PANEL_NOTIFY_QUOTA_PERCENT', 90),

        'alert_email' => (string) env('PANEL_ALERT_EMAIL', ''),
    ],

    /*
    |--------------------------------------------------------------------------
    | Version & Updates
    |--------------------------------------------------------------------------
    |
    | `version` is the running release. It is read from the VERSION file at the
    | repository root so the release workflow only has to write one line from
    | the git tag — the packaged build then reports the same version the update
    | site publishes, with no chance of the two drifting apart.
    |
    | PANEL_VERSION still wins when set, for an operator who needs to override
    | it without touching files.
    |
    */

    'version' => env('PANEL_VERSION', trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) @file_get_contents(base_path('VERSION')))) ?: '1.0.0'),

    'update' => [
        // Empty means "not configured": the update page then only reports the
        // running version and never phones home. The admin screen can set this
        // at runtime (stored in `settings`), which is the normal path.
        'manifest_url' => env('PANEL_UPDATE_MANIFEST', ''),

        'timeout' => (int) env('PANEL_UPDATE_TIMEOUT', 8),

        // 下载整包的时限，与 check() 的 8 秒分开：慢机器上下 9 MB 要一分多钟。
        'download_timeout' => (int) env('PANEL_UPDATE_DOWNLOAD_TIMEOUT', 600),

        // Where downloads are staged before they are applied.
        'staging' => storage_path('app/updates'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Database Backup
    |--------------------------------------------------------------------------
    |
    | `panel:backup` 写出的文件放在 `directory`，`keep` 是保留份数（按修改时间
    | 留最新的几份）。目录别指到会被发布包覆盖的路径上，否则更新一次备份就没了。
    |
    */

    'backup' => [
        'directory' => storage_path('app/backups'),

        'keep' => (int) env('PANEL_BACKUP_KEEP', 7),
    ],

];

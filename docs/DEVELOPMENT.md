# 开发文档

面向**修改这份代码的人**。部署安装请看 [README.md](../README.md)，本文只讲代码怎么组织、
为什么这么组织、改哪里、怎么验证。

## 0. 从哪开始读

文档有两千多行，按你的目的挑：

| 你要做的事 | 先读 |
| --- | --- |
| 第一次接手，想搞清整体 | §3 技术栈 → §4 架构 → §5 数据模型 |
| 加一个后台页面 / 表单 | §8 前端（含 §8.4 新增页面清单）→ §13.1 代码风格 |
| 改业务流程（下单、发货、工单、退款） | §6 业务主线 → §10.11–§10.13 |
| 动节点、协议、安装脚本 | §10.3 节点接入 → §10.9 协议 → §10.14–§10.17 |
| 改更新 / 发版 / CI | §10.6–§10.8 → §12 打包发布 |
| 写测试 | §11.1 现状 → §11.4 写测试的约定 |
| 踩到怪问题 | §13.3 已经踩过的坑（60+ 条，先搜一下） |
| 想确认"某功能到底做没做" | §14 已知边界 —— **以这里为准，不要猜** |

## 1. 这份文档与 README 的分工

| 文档 | 读者 | 内容 |
| --- | --- | --- |
| `README.md` | 运维 / 站长 | 怎么装、怎么配宝塔、怎么排错、功能清单 |
| `docs/DEVELOPMENT.md`（本文） | 开发者 | 架构、数据模型、接口契约、测试、开发约定 |

一条硬规则贯穿全项目，改动前必须知道：

> **首页与登录页不允许出现预设或编造的数据。**
> 所有对外展示的指标由 `App\Support\SiteStats` 在每次请求时从数据库聚合，
> 没有数据就如实显示 `0`。任何"看起来更好看"的硬编码数字都是回归缺陷，
> 已有 `test_home_stats_reflect_the_database_not_hardcoded_values` 守住这条线。

---

## 2. 本地开发

### 2.1 环境要求

| 组件 | 版本 | 说明 |
| --- | --- | --- |
| PHP | **>= 8.3** | `composer.json` 里 `php: ^8.3`；安装器自身要求 `Installer::MIN_PHP = '8.3.0'` |
| 扩展 | 见下表 | 与 `Installer::REQUIRED_EXTENSIONS` 完全一致 |
| MySQL | **>= 5.7**（建议 8.0） | `Installer::MIN_MYSQL = '5.7.0'` |
| Node.js | >= 22.12 | 仅本地构建前端；**服务器不需要** |

本机（Windows）已装好的位置：

| 工具 | 路径 |
| --- | --- |
| PHP 8.4.13 | `D:\TZZ\tools\php84\php.exe` |
| Composer 2.11.3 | `D:\TZZ\tools\composer.phar` |
| MySQL 8.0.29 | `D:\TZZ\tools\mysql80\` → 127.0.0.1:3306 |
| MySQL 5.7.43 | `D:\TZZ\tools\mysql57\` → 127.0.0.1:3307，数据目录 `D:\TZZ\tools\mysql57-data` |

MySQL 账号：8.0 用 `sspanel/sspanel`（或 `root/root`）；5.7 的 `root` 无密码。

必需扩展（13 个，定义于 `app/Support/Installer.php`）：

```
ctype curl dom fileinfo filter hash mbstring openssl pcre session tokenizer xml pdo_mysql
```

### 2.2 首次拉起

```bash
composer install
cp .env.example .env          # Windows: Copy-Item .env.example .env
php artisan key:generate
# 在 .env 里填 DB_*，然后：
php artisan migrate --seed
npm install
npm run build                 # 或 npm run dev
php artisan serve
```

`composer run setup` 把上面这一串串起来了，可以用它。

Windows 上还有 `start.ps1`：它会检查 MySQL 是否在 3306 监听、没起就拉起，
然后启动 `artisan serve`。路径写死在脚本里，按需修改。

### 2.3 演示账户（仅 `--seed` 后存在）

| 账户 | 密码 | 角色 |
| --- | --- | --- |
| `admin@aero.test` | `password` | 管理员 |
| `user@aero.test` | `password` | 普通用户 |

邀请码 `AERO2024`。种子数据带 6 个节点、4 个套餐、2 条公告、30 天流量历史。

> 种子数据**只影响 `migrate --seed`**。网页安装程序不导入任何演示数据，
> 装完是空站，首页如实显示 0 —— 这是有意设计。

### 2.4 同时跑 MySQL 5.7 做兼容性验证

5.7 需要 `innodb_large_prefix=ON` + `innodb_default_row_format=dynamic`
（否则 `varchar(255)` 唯一索引撞 767 字节上限）。这两项都是 **GLOBAL 变量**：

```sql
SET GLOBAL innodb_large_prefix = ON;          -- SESSION 会报 1229
SET GLOBAL innodb_default_row_format = 'dynamic';
```

安装器不靠版本号猜这件事，而是**实测**（`supportsLongIndexes()`：建临时库 →
建 `email VARCHAR(255) UNIQUE` → 删库），因为同一个 5.7 版本可能带着不同的配置。

---

## 3. 技术栈

版本取自 `composer.json` / `package.json`，不是估计值。

**后端**

| 包 | 版本 |
| --- | --- |
| PHP | `^8.3` |
| laravel/framework | `^13.17` |
| inertiajs/inertia-laravel | `^3.8` |
| tightenco/ziggy | `^2.7` |
| laravel/tinker | `^3.0` |
| phpunit/phpunit | `^12.5.12` |
| laravel/pint | `^1.27` |

**前端**

| 包 | 版本 |
| --- | --- |
| vue | `^3.5.46` |
| @inertiajs/vue3 | `^3.11.0` |
| vite | `^8.0.0` |
| laravel-vite-plugin | `^3.1` |
| @vitejs/plugin-vue | `^6.0.11` |
| tailwindcss | `^4.0.0` |
| ziggy-js | `^2.7.0` |

**字体**（打包进 `public/build`，不依赖外网 CDN）：
`Inter Variable`（正文）、`Bricolage Grotesque Variable`（标题）、`IBM Plex Mono`（数据）。

---

## 4. 架构总览

### 4.1 请求生命周期

```
浏览器
  │
  ├─ 全局中间件（最外层）
  │    RedirectToInstaller ──── 没装 → 302 到 /install（api/* 改为 503 JSON）
  │         │                    已装 / 白名单 → 放行
  │         ↓
  ├─ web 组
  │    HandleInertiaRequests ── 共享 app / auth / flash 到所有页面
  │    AddLinkHeadersForPreloadedAssets
  │         ↓
  ├─ 路由级中间件（按组声明）
  │    auth → active → admin
  │         │     │       └─ 非管理员 403
  │         │     └─ 账户被停用 → 登出 + 302 /login
  │         └─ 未登录 → 302 /login
  │         ↓
  ├─ 控制器 → Inertia::render('Page', $props)
  │         ↓
  └─ resources/views/app.blade.php（只有一个 #app 空壳）
            ↓
       resources/js/app.js → createInertiaApp → Pages/*.vue
```

`/install` 走的是**另一条路**：它挂在 `install.guard` 中间件下，
**不在 `web` 组**（见 `bootstrap/app.php` 的 `then:` 回调）。原因见 §7。

### 4.2 为什么中间件顺序是这个顺序

`RedirectToInstaller` 被 `prepend` 到全局栈，排在 `web` 组之前。这不是洁癖：
未安装时既没有 `APP_KEY`（加密 Cookie 无法解密）也没有数据库
（`SESSION_DRIVER=database` 会直接炸），所以"未安装"的判定必须发生在
任何依赖加密或数据库的中间件之前，否则全新上传的站点对每个请求都返回 500。

`active`（`EnsureUserIsActive`）放在 `auth` 之后、`admin` 之前，而不是塞进 `web` 组：
它只在**已登录**的请求上有意义，且必须在授权判定之前跑 —— 否则一个被停用的管理员
会先通过 `admin` 的 403 检查逻辑、再被别的中间件拦下，错误码和提示都不对。
停用时它做的是 `Auth::logout()` + `session()->invalidate()` + 重定向，而不是返回 403，
这样浏览器里的会话被真正清掉，不会在下一个请求里继续带着旧 Cookie。

### 4.3 目录结构

```
app/
├── Console/Commands/              8 个命令，速查见 §12.3
│   ├── PackageRelease.php         panel:package          打发布包
│   ├── LockInstaller.php          panel:lock-installer
│   ├── UnlockInstaller.php        panel:unlock-installer
│   ├── CheckRealityDest.php       panel:check-reality    REALITY 伪装目标探测
│   ├── CheckNodeLatency.php       panel:check-latency    面板→节点 TCP 延迟
│   ├── NotifyExpiring.php         panel:notify-expiring  到期 / 流量提醒
│   ├── AlertOfflineNodes.php      panel:alert-offline    掉线汇总告警
│   └── BackupDatabase.php         panel:backup           数据库导出
├── Http/
│   ├── Controllers/
│   │   ├── Admin/                 后台（需 admin 中间件）：Dashboard / User / Node / Plan /
│   │   │                          Order / Announcement / Ticket / Setting / Update
│   │   ├── Api/                   TrafficReport / NodeUserList / NodeRegistration /
│   │   │                          NodeAgent（下发 agent 供自更新）
│   │   ├── Auth/                  Login / Register / PasswordReset
│   │   ├── HomeController         首页
│   │   ├── DashboardController    用户控制台
│   │   ├── PlanController         套餐 / 下单 / 支付
│   │   ├── TicketController       用户端工单
│   │   ├── SubscriptionController 订阅出口（base64 / clash / singbox）
│   │   ├── SubscriptionTokenController 重置订阅令牌
│   │   ├── EmailVerificationController 验证链接落点 + 重发
│   │   ├── NodeInstallController  节点安装脚本出口（令牌即凭据）
│   │   └── InstallController      安装向导
│   └── Middleware/
│       ├── RedirectToInstaller.php
│       ├── EnsurePanelIsNotInstalled.php
│       ├── EnsureUserIsActive.php      停用账户当场吊销会话
│       ├── EnsureUserIsAdmin.php
│       └── HandleInertiaRequests.php
├── Mail/                          5 个邮件（都不排队，见 §10.13 / §10.10）
│   ├── VerifyEmail.php            注册验证
│   ├── ResetPasswordMail.php      密码找回
│   ├── AccountReminder.php        到期 / 流量提醒
│   ├── NodeOfflineAlert.php       掉线告警（给运营者）
│   └── TicketReply.php            工单回复（给用户）
├── Models/                        11 个模型，见 §5
├── Services/
│   ├── SubscriptionLinkBuilder.php  订阅内容（含按套餐筛线路、超限节点过滤）
│   ├── SubscriptionFormats.php      Clash YAML / sing-box JSON
│   ├── PlanActivation.php           订单发货唯一实现（含邀请返现）
│   ├── NodeProvisioner.php          安装令牌的签发与兑换
│   ├── NodeInstallScript.php        节点安装脚本（bash 模板）
│   ├── NodeConfigBuilder.php        下发给节点的 Xray 配置（按协议分支）
│   ├── NodeUserDirectory.php        节点该跑哪些账户 + revision
│   ├── RealityProbe.php             伪装目标探测（TLS 1.3 + 证书）
│   ├── RealityDestChecker.php       什么时候探、探完怎么写回
│   ├── NodeLatencyProbe.php         面板→节点 TCP 握手计时
│   └── PanelUpdater.php             更新客户端：校验 / 备份 / 覆盖 / 迁移 / 回滚
└── Support/
    ├── Installer.php             安装器核心（~840 行）
    ├── EnvFile.php               .env 写入与转义
    ├── Format.php                字节 / 金额 / 日期格式化
    ├── Branding.php              站点名 / 标语 / 图标 / 配色预设的唯一来源
    ├── SiteStats.php             对外指标唯一来源
    ├── MailSettings.php          SMTP 配置（存 settings 表，密码加密）
    ├── EmailVerification.php     验证邮件的发送与签名链接
    ├── NodeProtocol.php          三种协议的键 / 标签 / URI scheme
    ├── QuotaPeriod.php           套餐配额按周期恢复
    └── CountryNames.php          国家码 → 中文名

resources/
├── css/app.css                   设计令牌 + 组件类（含配色预设的 CSS 变量）
├── js/
│   ├── app.js                    Inertia 入口
│   ├── Components/               BrandMark / FlashToast / MeterBar
│   ├── Layouts/                  SiteLayout（营销页）/ AppLayout（登录后，含 FlashToast）
│   └── Pages/
│       ├── Home / Dashboard / Plans / Plans/Checkout
│       ├── Tickets/              Index（列表 + 提交）/ Show（对话 + 追问）
│       ├── Auth/                 Login / Register / ForgotPassword / ResetPassword
│       └── Admin/                Dashboard / Users / Nodes / Plans / Orders /
│                                 Announcements / Tickets / Settings / Updates
├── node/aero-node-agent.sh       节点侧 agent：安装时写进节点，也由 API 下发做自更新
└── views/
    ├── app.blade.php             Inertia 外壳（favicon / theme-color / 配色变量）
    ├── installer.php             安装向导（独立，不用 Blade 继承）
    └── mail/                     5 套纯 HTML 邮件模板（表格布局）

routes/
├── web.php                       全部业务路由（含限流中间件）
├── api.php                       3 条：节点注册 / 账户下发 / 流量上报
├── install.php                   2 条，挂在 install.guard 下
└── console.php                   4 条调度：提醒 / 告警 / 延迟 / 备份（见 §10.13）

tests/
├── TestCase.php                  在 setUp 里写测试用安装锁（见 §11.2）
├── Unit/                         Format / EnvFile / NodeConfigBuilder / RealityProbe /
│                                 NodeLatencyProbe（纯逻辑，不启框架）
└── Feature/                      30 个类（+ Unit 6 个 = 36 个类）/ 432 个用例，见 §11.1

deploy/                           nginx.conf / rewrite.conf 示例
install.sh                        宝塔上的一次性准备脚本
start.ps1                         Windows 本地一键启动
VERSION                           版本号唯一来源，发版时由 tag 写入（见 §10.6）
updates-site/                     独立更新站：publish.php + 由 CI 生成的产物（见 §10.7）
.github/workflows/release.yml     tag → 测试 → 打包 → Pages → Release
.github/workflows/ci.yml          推 main → 测试 + 构建 + 产物完整性（见 §12.4）
config/inertia.php                页面目录的真实大小写（见 §13.3）
config/brand.php                  4 套配色预设
config/panel.php                  版本 / 更新 / 节点默认值 / 提醒阈值 / 备份
```

---

## 5. 数据模型

**19 张表** + Laravel 自己的 `migrations` 记录表（**14 个迁移文件**）。
`users` 在 `0001_01_01_*` 里，业务表在 `create_panel_tables` 里，
节点接入那几张表（`node_plan` / `node_provision_tokens` / `nodes.last_seen_at`）
在第二个业务迁移 `2026_02_01_000000_add_node_provisioning_tables` 里，
`subscriptions` 的两个查询索引在 `2026_12_05_064923_add_subscription_lookup_indexes` 里。

> 19 张 = `users` 1 张 + 业务表 11 张 + Laravel 自带的 7 张
> （`sessions` / `cache` / `cache_locks` / `jobs` / `job_batches` / `failed_jobs` /
> `password_reset_tokens`）。

### 5.1 关系图

```
users ──┬── subscriptions ──→ plans ──→ node_plan ──→ nodes
        ├── traffic_logs  ──→ nodes
        ├── tickets ──→ ticket_messages
        └── referred_by ──→ users（自引用，邀请人）

settings            独立键值表（key 为主键）
announcements       独立
node_provision_tokens  一次性安装令牌，兑换后写 used_at 并指向新建的 node
```

### 5.2 表说明

**`users`** — 一个账户同时是「登录用户」和「代理凭据载体」。

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `email` | varchar(255) UNIQUE | 登录名 |
| `nickname` / `name` | varchar | 展示名，`displayName()` 优先 `nickname` |
| `is_admin` / `is_active` | boolean | 后台权限 / 能否登录 |
| `balance` | decimal(12,2) | 余额，可用于 `balance` 支付 |
| `traffic_used` / `traffic_limit` | bigint | **字节**，不是 GB |
| `uuid` | varchar(36) UNIQUE | 客户端 / 上报匹配用 |
| `secret` | varchar(64) | Shadowsocks 密码 |
| `sub_token` | varchar(40) UNIQUE | 订阅链接令牌 |
| `invite_code` | varchar(12) UNIQUE | 邀请码 |
| `referred_by` | FK self, nullOnDelete | 邀请人 |
| `expired_at` | timestamp | **NULL 视为已过期**（见下） |

`User::booted()` 在创建时自动生成 `uuid` / `secret` / `sub_token` / `invite_code`，
所以新建用户不需要手动填这些。

> **注意 `isExpired()` 的语义**：`expired_at === null` 返回 `true`。
> 即「没有到期时间 = 已过期 = 不能连接」。新注册用户默认 `traffic_limit = 0`
> 且 `expired_at = null`，因此未购套餐前 `canConnect()` 为 `false`。这是有意的。

**`plans`** — 套餐模板。`traffic_gb` 是 GB 整数，下单时换算成字节。
`slug` 唯一，种子数据用它做 `updateOrCreate` 的锚点。

**`nodes`** — 线路。

| 字段 | 说明 |
| --- | --- |
| `group` | 分组（"亚太"/"欧洲"），首页按它筛选，已建索引 |
| `country_code` | 2 位，首页统计国家数用它去重 |
| `password` | **节点上报密钥**，不是用户密码；创建时自动生成 40 位随机串 |
| `load` | 0–100 的负载值，`health()` 据此分三档：>=85 拥塞 / >=60 繁忙 / 其它通畅 |
| `traffic_cap_gb` | 流量上限（GB），`0` = 不限量。**已真正生效**，见 §10.14 |
| `traffic_used_bytes` | 该节点累计已转发字节，由流量上报原子累加（冗余计数器，见 §10.14） |
| `rate` | 倍率（100 = 1.0x） |
| `port` | **监听**端口：写进 Xray 的 inbound，只在内网可达 |
| `public_port` | **对外**端口（NAT 映射）。留空 = 与 `port` 相同；订阅链接与延迟探测一律走 `Node::publicPort()`，见 §10.9 |
| `extra_ports` | **附加监听端口**（JSON 数组）。外网 443/80 不可用或 NAT 只给了一个高位端口时，让同一台节点多听几个端口；每项 `{"port":8443,"public":30002}`，见 §10.1 |
| `kernel_state` | agent 每轮上报的内核状态（`running` / `stopped`）。`kernelRunning()` 只在报告新鲜（3 分钟内）时相信它 |
| `kernel_checked_at` | 上一次收到内核状态的时间；过期就不据此告警 |
| `last_seen_at` | agent 每次拉账户列表时由面板写入；`isOnline()` = 3 分钟内有心跳 |
| `protocol` | `shadowsocks`（默认）/ `vless-reality` / `vless-ws`，决定生成哪个 inbound，见 §10.9 |
| `kernel` | `xray`（默认）/ `singbox`：**服务端实现**。客户端看不见它，换内核不用换客户端，见 §10.4 |
| `reality_*` | REALITY 的私钥 / 公钥 / short id / 伪装目标 / SNI 列表，由面板在创建时生成，见 §10.9 |
| `ws_path` | VLESS + WebSocket 的路径，默认 `/aero` |

`load` 是人工/外部写入的负载值，`last_seen_at` 才是**真实的存活信号**：后台「在线」
读的就是它，`load` 依旧是手工维护；**真实的延迟**由 `panel:check-latency` 单独测（见 §10.16）。

**`node_plan`** — 套餐与节点的多对多。空集表示"这个套餐没划线路"，订阅端回落到
全部启用节点，所以升级不会让老用户突然没有线路（见 §10.4）。

**`node_provision_tokens`** — 后台点「安装新节点」时生成的一次性令牌，带着名称/分组/
地区/端口/加密方式。`token` 48 位随机串，2 小时过期，兑换后写 `used_at` 与 `node_id`。
`isUsable()` = 未使用 **且** 未过期——只判一半会让上周泄露的命令今天还能装出一台节点。

**`subscriptions`** — 订单与订阅合一的表。`getRouteKeyName()` 返回 `order_no`，
所以 URL 里出现的是业务单号而不是自增 ID。`status` ∈ `pending|paid|cancelled|refunded`
（`refunded` 由后台退款写入，见 §10.12）。

**`traffic_logs`** — 按天、按节点的用量流水。`(user_id, recorded_on)` 有联合索引，
`recorded_on` 单独也有索引（控制台 30 天曲线要按日期扫）。

**`traffic_report_receipts`** — 上报回执，唯一键 `(node_id, report_id)`。它只为一件事
存在：让一次上报可以被安全地重试。节点是「本地 spool + 失败重试」的，面板收下了但
响应丢了就会重发同一批；没有这张表就是重复计费。回执保留 7 天后被概率清理，
见 §10.5。

> **`users.traffic_used` 与 `SUM(traffic_logs)` 会长期不等，这是设计而非缺陷。**
> `traffic_used` 是"本期已用"，买套餐时归零；`traffic_logs` 是永久流水，从不删改。
> 所以演示库里 `traffic_used` 是 46 GB 而流水合计 70.4 GB。要算"累计流量"用流水
> （`SiteStats` 就是这么做的），要判断"还能不能连"用 `traffic_used`。
> 另：`recorded_on` 用面板展示时区（`config('app.display_timezone')`，默认 `Asia/Shanghai`）
> 取日期，而这个改动之前写入的行是 UTC 日期，历史数据在切换当天会有一条错位。

**`announcements`** — `visible()` scope = 已发布 + `published_at` 为空或已到时间。

**`settings`** — `key` 是主键。读走 `Setting::get()`，内部 `Cache::rememberForever`；
写走 `Setting::put()` 并 `Cache::forget`。两个方法都 `try/catch` 兜底：
安装前表可能不存在，不能因此 500。

**`tickets` / `ticket_messages`** — 用户端与后台的工单都已接入（路由、控制器、页面齐全，
见 §10.11）。**没有**附件、客服分配、未读标记；用户追问不通知客服。后台仪表盘另外统计
`open` 数量。

### 5.3 修改表结构的规矩

- 改现有表 → `php artisan make:migration`，**不要**改已提交的迁移文件。
- 新增板块 → 加进 `create_panel_tables` 还是新迁移？新迁移。
- 新增表后**必须**同步 `Installer::APPLICATION_TABLES` **和**
  `Installer::PANEL_MIGRATION_TABLES`（见 §7.4），否则安装中断后的自动恢复会漏删
  这张表，或者把半成品库误判成装好的库。

### 5.4 时区：存储用 UTC，分桶用展示时区

这一条踩过坑，写清楚，别再混。

| 用途 | 用哪个时钟 | 说明 |
| --- | --- | --- |
| `timestamp` 列（`expired_at` / `paid_at` / `starts_at` …） | **UTC**（`config('app.timezone')`，别动它） | 改 `app.timezone` 会把库里所有已存时间戳整体平移 8 小时 —— 用户的到期日会凭空变长/变短 |
| "今天""本月""30 天窗口" | **展示时区** `config('app.display_timezone')`（`APP_DISPLAY_TIMEZONE`，默认 `Asia/Shanghai`） | 面板是给 +08:00 的运营看的；用 UTC 分桶会让"今日流量"在本地 00:00–08:00 显示成昨天 |
| `traffic_logs.recorded_on`（date 列） | 写入时按**展示时区**取日期 | 与上面同一口径，否则"今天"的流水查不到 |

写法固定成这个形状，不要手算偏移：

```php
$today = now()->setTimezone(config('app.display_timezone'))->startOfDay();
$since = $today->copy()->subDays(29);

// 拿它和 timestamp 列比较时再换回 UTC
$rows = Subscription::query()->where('paid_at', '>=', $today->copy()->setTimezone('UTC'))->get();
```

> **已知的历史错位**：`recorded_on` 改成展示时区之前写入的行带的是 UTC 日期，
> 所以切换当天的历史曲线会有一条错位。这是有意的取舍 —— 用一次性的历史错位，
> 换"以后每天的桶都是对的"，比整体平移所有时间戳安全得多。
>
> 另：MySQL 会话时区（`+08:00`）与 PHP 的 UTC 不一致，但本项目的日期值**全部由 PHP 生成**，
> 不用 `NOW()` / `CURDATE()` 之类，所以两边不一致不会造成读写矛盾。新增 SQL 时别引入
> `NOW()`，否则会踩回来。

---

## 6. 路由与控制器

### 6.1 路由一览（`routes/web.php`）

| Method | URI | Name | 中间件 |
| --- | --- | --- | --- |
| GET | `/` | `home` | — |
| GET | `/subscription/{token}` | `subscription.show` | `throttle:60,1`（`?target=clash\|singbox` 换格式） |
| GET | `/email/verify/{id}/{hash}` | `verification.verify` | `signed` + `throttle:12,1`（邮件里的验证链接） |
| POST | `/email/verification/resend` | `verification.resend` | `throttle:6,1`（登录页的重发按钮） |
| GET | `/forgot-password` | `password.request` | `guest` |
| POST | `/forgot-password` | `password.email` | `guest` + `throttle:6,1` |
| GET | `/reset-password/{token}` | `password.reset` | `guest` |
| POST | `/reset-password` | `password.update` | `guest` + `throttle:6,1` |
| GET | `/tickets` | `tickets.index` | `auth`,`active`（只看自己的） |
| POST | `/tickets` | `tickets.store` | `auth`,`active` + `throttle:10,1` |
| GET | `/tickets/{ticket}` | `tickets.show` | `auth`,`active`（别人的工单 404） |
| POST | `/tickets/{ticket}/messages` | `tickets.reply` | `auth`,`active` + `throttle:20,1` |
| POST | `/tickets/{ticket}/close` | `tickets.close` | `auth`,`active` |
| GET | `/nodes/install/{token}` | `nodes.install` | `throttle:30,1`（无鉴权，令牌即凭据） |
| GET/POST | `/login` | `login` / `login.store` | `guest`；POST 另加 `throttle:login` |
| GET/POST | `/register` | `register` / `register.store` | `guest`；POST 另加 `throttle:register` |
| POST | `/logout` | `logout` | `auth`,`active` |
| GET | `/dashboard` | `dashboard` | `auth`,`active` |
| GET | `/plans` | `plans` | `auth`,`active` |
| POST | `/plans/{plan}/subscribe` | `plans.subscribe` | `auth`,`active`,`throttle:20,1` |
| GET | `/orders/{subscription}` | `plans.checkout` | `auth`,`active` |
| POST | `/orders/{subscription}/pay` | `plans.pay` | `auth`,`active` |
| POST | `/subscription/rotate` | `subscription.rotate` | `auth`,`active` |
| GET | `/admin` | `admin.dashboard` | `auth`,`active`,`admin` |
| … | `/admin/{users,nodes,plans,announcements}` | `admin.*` | `auth`,`active`,`admin`（标准 CRUD，见 `routes/web.php`） |
| GET | `/admin/orders` | `admin.orders.index` | `auth`,`active`,`admin` |
| PUT | `/admin/orders/{order}` | `admin.orders.update` | `auth`,`active`,`admin`（改状态；已退款的拒绝） |
| POST | `/admin/orders/{order}/refund` | `admin.orders.refund` | `auth`,`active`,`admin`（退款到余额，见 §10.12） |
| POST | `/admin/nodes/quick` | `admin.nodes.quick` | `auth`,`active`,`admin`（一键安装，无需参数） |
| POST | `/admin/nodes/provision` | `admin.nodes.provision` | `auth`,`active`,`admin`（高级选项，带参数） |
| POST | `/admin/nodes/{node}/rotate` | `admin.nodes.rotate` | `auth`,`active`,`admin` |
| POST | `/admin/nodes/{node}/reality` | `admin.nodes.reality.rotate` | `auth`,`active`,`admin`（轮换 REALITY 密钥，客户端需重新导入） |
| POST | `/admin/nodes/{node}/reality/check` | `admin.nodes.reality.check` | `auth`,`active`,`admin`（立即探测伪装目标） |
| GET | `/admin/tickets` | `admin.tickets.index` | `auth`,`active`,`admin`（`?status=open\|closed`） |
| GET | `/admin/tickets/{ticket}` | `admin.tickets.show` | `auth`,`active`,`admin` |
| POST | `/admin/tickets/{ticket}/messages` | `admin.tickets.reply` | `auth`,`active`,`admin`（回复后给用户发邮件） |
| PUT | `/admin/tickets/{ticket}` | `admin.tickets.update` | `auth`,`active`,`admin`（关闭 / 重开） |
| GET | `/admin/updates` | `admin.updates.index` | `auth`,`active`,`admin` |
| POST | `/admin/updates/check` | `admin.updates.check` | `auth`,`active`,`admin` |
| POST | `/admin/updates/source` | `admin.updates.source` | `auth`,`active`,`admin`（保存更新站地址） |
| POST | `/admin/updates/apply` | `admin.updates.apply` | `auth`,`active`,`admin` |
| POST | `/admin/updates/rollback` | `admin.updates.rollback` | `auth`,`active`,`admin`（回滚代码，不动数据库） |
| GET | `/admin/settings` | `admin.settings.index` | `auth`,`active`,`admin` |
| POST | `/admin/settings` | `admin.settings.update` | `auth`,`active`,`admin` |
| POST | `/admin/settings/icon` | `admin.settings.icon` | `auth`,`active`,`admin`（上传站点图标） |
| DELETE | `/admin/settings/icon` | `admin.settings.icon.destroy` | `auth`,`active`,`admin`（恢复内置图标） |
| POST | `/admin/settings/mail` | `admin.settings.mail` | `auth`,`active`,`admin`（保存 SMTP） |
| POST | `/admin/settings/mail/test` | `admin.settings.mail.test` | `auth`,`active`,`admin`（发测试邮件） |

`routes/api.php` 四条（都不走 session）：

| Method | URI | Name | 限流 |
| --- | --- | --- | --- |
| POST | `/api/nodes/register` | `api.nodes.register` | `throttle:10,1` |
| GET | `/api/nodes/{node}/users` | `api.nodes.users` | `throttle:120,1` |
| POST | `/api/nodes/{node}/traffic` | `api.nodes.traffic` | `throttle:120,1` |
| GET | `/api/nodes/{node}/agent` | `api.nodes.agent` | `throttle:60,1`（agent 自更新，见 §10.4） |

`/up` 是 Laravel 健康检查；`/storage/{path}` 是本地磁盘直出。

### 6.2 下单 → 支付的状态流转

`PlanController::store()` 只建单；免费套餐当场发货：

```
POST /plans/{plan}/subscribe
  └─ 建 Subscription
       status = price > 0 ? 'pending' : 'paid'
       └─ 免费套餐：直接 paid + paid_at = now()，并立即 PlanActivation::activate()

GET /orders/{order_no}          确认页
POST /orders/{order_no}/pay     模拟支付（只接受 pending 单）
  └─ payment_method ∈ alipay | wechat | balance
       balance 用条件更新扣款（where balance >= amount + decrement），余额不足 422
       发货：PlanActivation::activate()
```

**发货只有一处实现**：`App\Services\PlanActivation::activate($user, $order)`。
结账、模拟支付、后台「标记为已支付」三条路径都调它，否则它们的语义一定会分叉
（后台那条曾经把 `expired_at` 重置成 `now() + duration`，静默删掉用户剩余天数）。

`activate()` 做三件事：`subscription` 置 paid 并写 `starts_at` / `expires_at`；
`user.traffic_limit = traffic_gb * 1024^3`；**`user.traffic_used` 归零**（用量是"本期"口径，
不清零会让买小套餐的用户付完钱仍然 `canConnect() === false`）。

**续费逻辑**：起点取 `max(now(), user.expired_at)`，所以未到期时续费是往后叠加，
不会把剩余天数清零。

**支付是模拟的**，不接任何网关。要接真实支付，只需替换 `pay()` 里
`payment_method === 'balance'` 之外的分支，发货逻辑可原样复用。

**安全边界**（都有测试）：

- `abort_unless($subscription->user_id === $request->user()->id, 404)` —— 不能付别人的单
- **只有 `pending` 能结算**：已 `paid` 直接跳转不重复发货；`cancelled` 回上一页并提示
  「该订单已取消，请重新下单」（结算页也会渲染成"已取消"面板，不给支付按钮）
- 余额不足返回 422；扣款是 `where balance >= amount` + `decrement` 的**单语句条件更新**，
  不是"先读再判再写"—— 后者在并发双击下会透支
- **免费套餐每个账户每个套餐只能领一次**：建单即发货，所以这条守卫必须在事务内、
  并且先 `lockForUpdate()` 锁住账户行，否则并发两次都能通过检查
- `order_no` 撞唯一索引时**有界重试**（3 次，只捕获唯一约束异常）。订单号是
  `AP` + 秒级时间 + 6 位随机，同一秒内仍有撞号概率；撞了以前是 500，顾客直接丢单

**订单状态机**（后台改单）：

```
pending ──→ paid      发货（写 starts_at / expires_at / paid_at）
pending ──→ cancelled
paid    ──→ pending   允许改回，但【不回收】已发的权益，也不清 paid_at
paid    ──→ cancelled
cancelled → 不能再变回 paid
```

`starts_at` 是"这一单已经发过货"的唯一标记（只有 `PlanActivation` 会写它）。
判定用 `starts_at !== null` 而不是 `status === 'paid'` —— 因为 `paid → pending → paid`
这条路以前会把 `paid_at` 抹掉，于是同一单被发了两次周期。

**关于 `paid_at`**：改状态时**不清空**它。它是"什么时候收到的钱"的审计记录，
清空会同时让后台的月度收入统计少算。

### 6.3 后台的自我保护

- `EnsureUserIsAdmin` → 非管理员 403，未登录 401
- 管理员**不能撤销自己的管理员权限**（`UserController::update`）
- 管理员**不能删除自己**（`UserController::destroy`）
- `admin.users.index` 用 `with(subscriptions)` 预加载，避免 N+1；
  有专门测试 `test_admin_user_index_does_not_scale_queries_with_page_size` 守着
- **停用或降权会当场吊销会话**：`User::revokeSessions()` 删掉 `sessions` 表里该用户的
  所有行并轮换 `remember_token`。只靠 `EnsureUserIsActive` 也能拦住下一个请求，但
  remember-me 的 Cookie 有 400 天寿命，不轮换 token 的话"先停用再启用"会把所有还留着
  旧 Cookie 的浏览器全部复活
- **改用户是部分更新**：只写请求里真的带了的字段。以前是全量写，于是"只想停用一个账户"
  会把它没提交的 `traffic_limit` 写成 0、`expired_at` 写成 null —— 客户配额和到期日凭空消失

### 6.4 限流与滥用防护

限流器定义在 `AppServiceProvider::configureRateLimiting()`，用命名限流器而不是裸
`throttle:5,1`，因为**键的选择比阈值更重要**。

| 名字 | 桶 | 用在哪 |
| --- | --- | --- |
| `login` | `login:{小写邮箱}\|{ip}` 5/分 + `login-ip:{ip}` 30/分 | `POST /login` |
| `register` | `register:{小写邮箱}\|{ip}` 3/分 + `register-ip:{ip}` 3/分 | `POST /register` |

其余直接写在路由上：

| 路由 | 限流 | 理由 |
| --- | --- | --- |
| `POST /plans/{plan}/subscribe` | `throttle:20,1` | 下单会建 pending 订单，不限可刷表 |
| `GET /subscription/{token}` | `throttle:60,1` | 每个客户端都会轮询，但要有上限 |
| `POST /api/nodes/{node}/traffic` | `throttle:120,1` | 节点上报 |

**为什么登录用两个桶**：只按 IP 会让同一个 NAT 下一个人手滑就锁住所有人；只按账号
则攻击者可以从任意位置锁死某个已知账号。两个桶叠起来，两边都不成立。

**取键前必须判类型**：`$request->input('email')` 可能是数组（`email[]=x`），
`(string)` 强转会抛 `Array to string conversion` → 未认证 500，而且崩在限流计数之前，
等于连限流都绕过了。同样的坑在后台搜索的 `q` 上出现过一次，两处都用
`is_string()` 守卫。

### 6.5 事务与行锁

凡是"读-判断-写"的路径都必须在事务里，并对**判断所依赖的那一行**加锁：

| 路径 | 锁的对象 | 防的是什么 |
| --- | --- | --- |
| `PlanController::store` | `users` 行（`lockForUpdate`） | 并发领取同一个免费套餐都能通过"已领过"检查 |
| `PlanController::pay` | `subscriptions` 行 → 再经 `PlanActivation` 锁 `users` 行 | 双击 / 并发结算，重复发货与重复扣款 |
| `Admin\OrderController::update` | `subscriptions` 行 → 再锁 `users` 行 | 并发"标记已支付"发两次周期 |
| `TrafficReportController` | 不需要显式锁 | 用的是 `increment()`，单语句原子 |

**加锁顺序固定为「订单 → 用户」**，不要反着来：`store()` 只锁用户、不锁订单，
`pay()` 与后台改单都先订单后用户，所以不存在环，不会死锁。新增路径请沿用这个顺序。

`lockForUpdate()` 只有在事务里才有意义（MySQL 自动提交模式下它读完就释放）。测试跑在
SQLite 上，`lockForUpdate` 是空操作，所以**并发行为在单测里验证不到** —— 单测能验证的是
"读的是库里的当前值而不是调用方手里的陈旧模型"（见
`test_activation_uses_the_stored_expiry_even_from_a_stale_model`）。

---

## 7. 安装器架构（本项目最特殊的部分）

`app/Support/Installer.php` + `InstallController` + `resources/views/installer.php`
`routes/install.php` + 两个中间件。这一块的设计约束和普通页面完全不同。

### 7.1 三条硬约束

1. **不能有 session / Cookie / 加密** —— 装之前没有 `APP_KEY`
2. **不能有数据库** —— 装之前连不上，`Setting::get()` 之类的代码不能碰
3. **不能用 Blade 继承 / 视图缓存** —— `storage/framework/views` 可能不可写

所以：路由挂在 `web` 组**之外**，视图是裸 PHP 模板 `installer.php`，
CSRF 用**文件令牌**（`Installer::csrfToken()` / `verifyCsrf()`，一次一用）。

令牌的两条规则，改动时别破坏：

1. **已存在且非空就原样返回，不要每次渲染都新铸。** 以前每次 GET 都覆盖，
   于是任何人（`/install` 装之前是公开的）打开一次页面，就能让运维正在填的表单
   在提交时报"表单已过期"。
2. **只有匹配时才删除。** 先删后比会让一次垃圾 POST 作废掉合法令牌；
   先比后删既保住了一次一用的语义，也挡住了这种作废。

### 7.2 安装流水线

`Installer::install()` 按顺序执行，任一步抛异常就停下并返回已产出的日志：

```
connect()                 连服务器 → 版本/索引能力探测 → (可选)建库 → 连目标库
assertDatabaseIsEmpty()   已有账户就拒绝，除非是"上次装到一半"的单管理员
writeEnv()                .env 存在则先备份成 .env.backup（只备份第一次，见下）
configureDatabase()       运行时改写 config，purge 连接
runMigrations()           含半成品自动恢复，见 7.4
createAdministrator()     含断点续装语义，见 7.5
writeSettings()           site_name / support_email
clearStaleCaches()        删 bootstrap/cache/config.php 与编译后的视图
writeLock()               写安装锁（含服务器指纹）
revokeInstallerToken()    删掉表单令牌
```

**顺序上有一处刻意安排**：`assertServerCanHostSchema()` 在 `CREATE DATABASE`
**之前**执行。这样服务器不满足条件时直接拒绝，不会留下一个建了一半的库。

**`.env.backup` 只写一次**：重试安装时 `.env` 已经是安装器自己写的那份，
再备份就会把运维**原始**的 `.env` 覆盖掉 —— 那是他们唯一的副本。

### 7.3 安装锁与服务器指纹

`storage/app/install.lock` 一旦存在，`/install` 返回 **404**（不是 403 ——
不对外承认自己带安装器）。

锁里记录 `server` 指纹：

```php
Installer::serverFingerprint()  // sha256(machine-id | hostname | OS family) 前 32 位
```

判定逻辑（`isInstalled()`）：

| 锁的状态 | 结果 | 理由 |
| --- | --- | --- |
| 不存在 | 未安装 | — |
| JSON 里的 `server` == 本机指纹 | **已安装** | 正常情况 |
| `server` 是别的指纹 | 未安装 | 整包传到新服务器 |
| 没有 `server` 字段 | 未安装 | 旧版本写的锁，无法证明是在本机装的 |
| 非空但 JSON 解析失败 | **已安装** | 有人手动创建的，宁可保守 |

指纹**故意不含目录路径** —— 同一台机器上换目录不该重开安装器。

> 这一条是为真实故障加的：开发机上的 `install.lock` 被打进自压缩包，
> 上传到服务器后 `/install` 一律 404。见 `InstallerTest` 里
> `test_a_lock_from_another_server_reopens_the_wizard` 等 4 个用例。

锁文件允许带 UTF-8 BOM（`lockInfo()` 会剥掉），因为运营可能用 Windows 编辑器打开它。

#### 指纹与 open_basedir（真实故障，勿回退）

`/etc/machine-id` 在站点目录**之外**，而宝塔和多数虚拟主机都用 `open_basedir`
把 PHP 的可见范围限制在站点目录内。于是：

```php
if (! is_readable('/etc/machine-id')) { ... }   // ✗ 线上直接 500
```

`is_readable()` 会抛 `open_basedir restriction in effect` 警告，
Laravel 把它转成 `ErrorException`，而这段代码在安装流程里 ——
整个安装当场中断，报错就是用户看到的那一行。

**规则：安装器里任何指向项目目录之外的探测，都必须加 `@`，且失败要视为正常结果。**

现在的实现用 `@file_get_contents()`（失败返回 `false`，不抛警告），
主机名走 `hostName()`，它额外处理了 `disable_functions` 把 `php_uname`
禁掉的情况（调用被禁用的函数抛的是 `Error`，不是返回 `false`）。
`open_basedir` 下读不到 machine-id 时，指纹退化为「主机名 + 操作系统家族」——
强度略降，但依然满足用途（区分不同服务器）。

守护用例：`test_fingerprint_survives_an_open_basedir_restriction`，
它用子进程加 `-d open_basedir=` 复现真实条件（`open_basedir` 是 `PHP_INI_SYSTEM`，
运行时改不了，只能开子进程）。

### 7.4 中断后的自动恢复

安装可能在 `migrate` 中途死掉（请求超时、`max_execution_time`、连接断）。
后果是表建了一半，`migrations` 里没记录，重试撞 `Table 'plans' already exists`，
运营就永久卡死。

`runMigrations()` 因此会在迁移前跑 `hasPartialSchema()` 检查：

```
migrations 表不存在                    → 只要有任何应用表存在，就算半成品
create_panel_tables 未记录但面板表存在  → 半成品（见下，这是最常见的一种）
migrations 已记录 create_panel_tables  → 正常运行，绝不清理
```

中间那条是补上的：最初的实现只在 `migrations` **计数为 0** 时判半成品，
而真实的半装态是"`0001_01_01_*` 已经记录、`create_panel_tables` 建到一半死掉"——
计数不为 0，于是判定为正常，重试直接撞 `Table 'plans' already exists`。
现在按**迁移名**判定：只要面板表存在而那条迁移没被记录，就按半成品处理。

判定为半成品后 `dropApplicationTables()` **按依赖倒序**删表 ——
子表在前、`users` 最后（它通过 `referred_by` 自引用）。

> **为什么按倒序而不是关外键检查**：`SET FOREIGN_KEY_CHECKS=0` 是 MySQL 专有，
> SQLite 要用 `PRAGMA`，而 `PRAGMA` 在事务里又无效。按依赖顺序删在任何数据库上
> 都成立，也不需要任何厂商语句，所以测试能在 SQLite 上覆盖真实的删除逻辑。

`APPLICATION_TABLES` **必须**随新表更新，否则恢复时会漏删，下次迁移照样撞表。

### 7.5 断点续装的语义

`createAdministrator()` 遇到已存在的同邮箱账户时：

| 情况 | 行为 |
| --- | --- |
| 邮箱被**非管理员**占用 | 报错，拒绝 |
| 邮箱已存在管理员，且**密码匹配** | 视为上一次装到一半，继续 |
| 邮箱已存在管理员，但密码不匹配 | 报错，账户不动 |

第三种是关键：`/install` 是公开的，纯"存在就跳过"会把它变成密码重置入口。
要求密码匹配才能续装，就不会泄露也不允许接管。

`assertDatabaseIsEmpty()` 配合这一点开了唯一的窄口：库里只有 1 个账户、
且邮箱等于本次提交的管理员邮箱时放行。多于 1 个仍然拒绝，避免覆盖线上数据。

### 7.6 修改安装器的检查清单

- [ ] 新增必需 PHP 扩展 → 同步 `REQUIRED_EXTENSIONS` 和 `install.sh` 里的 `REQUIRED_EXT`
- [ ] 新增数据表 → 同步 `APPLICATION_TABLES` **和** `hasPartialSchema()` 里那条迁移名
- [ ] 新增 `.env` 键 → 加进 `writeEnv()` 的 `$values`
- [ ] 改动校验规则 → 补 `InstallerTest` 用例
- [ ] 改动锁语义 → 补对应指纹用例
- [ ] 改动表单字段 → 字段要**可见可改**。`site_url` 曾经是隐藏域、值取自 `Host` 头，
      等于让请求头决定写进 `.env` 的 `APP_URL`，而运营在页面上既看不见也改不了
- [ ] 跑一遍 `php artisan panel:package --with-vendor` 后解压实测
      （安装器的 bug 只有在真实解压目录里才会暴露）

---

## 8. 前端架构

### 8.1 Inertia 约定

- 页面组件必须放在 `resources/js/Pages/`，路径 == `Inertia::render()` 的第一个参数
- 组件名和路径**大小写敏感**（`app.js` 用 `import.meta.glob` 精确查表，
  找不到直接抛错，不会静默白屏）
- 每个页面组件必须有**单个根元素**（Vue 要求，且有 lint 意义）
- 用 `<Link>` 而不是 `<a>` 做站内跳转，否则丢失 SPA 体验
- 用 Ziggy 的 `route()` 生成 URL，别手拼字符串

### 8.2 共享 props（`HandleInertiaRequests::share`）

所有页面都能拿到：

```js
app:   { name, tagline, support_email, icon, theme: { preset, flare, flare_deep, signal } }
auth:  { user: { id, name, email, is_admin, balance } | null }
flash: { success, error }                 // 由 FlashToast 消费
```

这些值全部来自 `App\Support\Branding`（它读 `settings` 表），后台「站点设置」改完
下一次请求就生效。`app.icon` 为空表示用内置机翼标；`app.theme` 是当前配色预设的
三个颜色，供前端画色块用。

**同一份值也进 Blade 外壳**（`resources/views/app.blade.php`）：`<link rel="icon">`、
`<meta name="theme-color">` 和一块内联 `:root { --color-flare: … }`。内联块必须排在
`@vite` 之后，否则会被打包样式盖回去 —— 同优先级按源码顺序生效。

### 8.3 布局

| 布局 | 用在哪 | 特征 |
| --- | --- | --- |
| `SiteLayout.vue` | Home / Login / Register | 营销页顶栏，未登录也能看 |
| `AppLayout.vue` | Dashboard / Plans / Admin/* | 带侧边栏与账户态的登录后外壳 |

**`FlashToast` 挂在 `AppLayout` 里，不要在每个页面各引一次。** 后台的保存 / 轮换 /
删除提示全走 flash，而它原来只在 `Dashboard.vue` 和 `Plans.vue` 里被引用——于是
所有后台页面的 `->with('success', …)` 都是**静默**的，点了按钮什么也不显示。新增页面
只要套 `AppLayout` 就自动有提示，别再加第二个（会弹两次）。

### 8.4 新增一个页面

1. 路由写进 `routes/web.php`，起个名字
2. 控制器 `return Inertia::render('Foo/Bar', [...])`
3. 建 `resources/js/Pages/Foo/Bar.vue`，`defineProps` 声明 props
4. `npm run build`（或保持 `npm run dev`）
5. 需要后台权限就套 `auth` + `admin` 中间件

### 8.5 前端构建

```bash
npm run dev      # HMR，改完即时生效
npm run build    # 产出 public/build/**（已提交进仓库）
```

`public/build` **是提交进 git 的**（`.gitignore` 里刻意去掉了 `/public/build`），
这样服务器上没有 Node 也能跑。改完前端**必须**重新 `npm run build` 并提交产物，
否则线上样式不变而本地正常 —— 这是最容易漏的一步。

---

## 9. 设计系统

定义在 `resources/css/app.css` 的 `@theme` 里（Tailwind v4 语法，不是 `tailwind.config.js`）。
主题：深色「航班运行控制台」。

### 9.1 色板

| 令牌 | 值 | 用途 |
| --- | --- | --- |
| `ink-950` | `#071215` | 页面底色 |
| `ink-900` | `#0b1a1e` | 平面区块 |
| `ink-850` | `#0e2126` | 卡片 |
| `ink-800` | `#10252b` | 卡片高亮 |
| `ink-700` / `ink-600` | `#17343c` / `#1f454f` | 边框、分隔 |
| `paper` | `#e8f1f2` | 主文字 |
| `muted` | `#8fa9b0` | 次要文字 |
| `faint` | `#64838b` | 弱化文字 |
| `flare` | `#ff8a4c` | **主操作色**（按钮、焦点环、进度条） |
| `flare-deep` | `#e2703a` | hover |
| `signal` | `#37d6a8` | 正常状态（薄荷绿） |
| `warn` | `#f5c451` | 警告 |
| `danger` | `#ff6b6b` | 错误 |
| `sky` | `#6fb6ff` | 信息 |

### 9.2 约定

- **数据一律用 `.mono` / `.tabular`** —— 等宽 + `tabular-nums`，数字才会对齐
- 面板容器用 `.panel` / `.panel-flat`，标题区用 `.panel-header` + `.panel-title`
- 圆角统一 `--radius-panel: 14px`
- 焦点环统一 `2px solid var(--color-flare)`
- 字体族走 CSS 变量：`--font-sans` / `--font-display` / `--font-mono`

Tailwind v4 的 `@source` 已声明扫描范围（含 `vendor` 里的分页视图和
`storage/framework/views`），新增目录记得加进去，否则类名会被摇掉。

### 9.3 配色预设

后台「站点设置」可以在 4 套预设之间切换（`config/brand.php` 的 `presets`）：
`console`（默认，墨蓝 + 暖橙）/ `ocean`（深海）/ `ember`（熔岩）/ `mono`（素白）。

预设**只换颜色令牌**，不动间距、圆角与字体，所以任何一套都不会把布局搞坏：

| 令牌 | 作用 |
| --- | --- |
| `--color-flare` / `--color-flare-deep` | 主操作色、焦点环、选中态 |
| `--color-signal` | 在线 / 已支付 / 正常状态 |
| `--color-ink-950` / `--color-ink-900` | 页面底色、面板底色 |
| `--glow-a` / `--glow-b` | `body` 上的两团径向光晕，由主色与状态色**推导**而来 |
| `--selection-bg` | 选中文字底色，同样推导 |

光晕与选中色是算出来的而不是配置的：只换主色会让旧配色的光晕留在新配色旁边。
新增一套预设 = 往 `config/brand.php` 里加一个条目，**不需要改 CSS**；
`Branding::presetKey()` 对库里存着但不存在的键回落到 `console`。

浏览器标签图标在没上传图标时由 `Branding::faviconUrl()` 生成一个**按当前主色着色**
的内联 SVG data URI —— 静态 favicon 会让 `ocean` 主题的站点在页签上仍然是橙色。

---

## 10. 对外接口契约

### 10.1 订阅链接

```
GET /subscription/{sub_token}
```

| 情况 | 响应 |
| --- | --- |
| token 不存在 | 404 |
| 账户不可用（停用 / 过期 / 流量用尽） | 200，body 是 `base64('')` |
| 正常 | 200，body 是 base64 编码的换行分隔 `ss://` 列表 |

响应头（两种情况都带）：

```
Content-Type: text/plain; charset=utf-8
Subscription-Userinfo: upload=0; download=<used>; total=<limit>; expire=<ts>
Profile-Update-Interval: 12          # 仅正常时
Vary: User-Agent                     # 格式按客户端变，缓存必须跟着分开
```

**不可用时返回 200 + 空 payload 而不是 4xx**，因为客户端把 4xx 当成"订阅失效"
会弹错误，而空列表是客户端能安静处理的。

#### 格式协商：`?target=` 优先，否则看 User-Agent

同一串地址返回三种格式，选择顺序是 **显式 `?target=` → User-Agent → 默认 Base64**：

| 客户端 | 判定依据 | 拿到 |
| --- | --- | --- |
| Clash Verge / mihomo / ClashX / FlClash / Stash | UA 含 `clash` / `mihomo` / `stash` | Clash YAML |
| sing-box 系（SFA / SFI / SFM / SFT） | UA 含 `sing-box` 或 `sfa/` `sfi/` `sfm/` `sft/` | sing-box JSON |
| v2rayN / v2rayNG / Shadowrocket / 其他 | 认不出来 | Base64 URI 列表 |

**为什么必须嗅 UA**：Clash Verge 导入远程订阅时**不带** `?target=clash`，拿到
Base64 列表会直接报 `invalid type: string …, expected a YAML mapping`，用户看到的
就是「导入订阅失败」——现象在客户端，原因在服务端少了这一步协商。这个 bug 有过
一次回归用例守着（`test_a_clash_client_gets_yaml_without_asking_for_it`）。

`Vary: User-Agent` 不是可选项：格式随 UA 变，中间只要有 CDN 或反向代理缓存，
缺它就会把 Base64 喂给 Clash，表现为「有人能导入、有人不能」，几乎无法归因。

`ss://` 链接格式（`SubscriptionLinkBuilder::link()`）：

```
ss://base64url(method:secret)@host:port#urlencode(node_name)
```

`base64url` = 标准 base64 把 `+/` 换成 `-_` 并去掉尾部 `=`。

#### 链接里的端口是「对外端口」，不是监听端口

`port` 是节点上 Xray 的**监听**端口，`public_port` 才是客户端该连的**对外**端口。
NAT 后面两者常常不同（外网 30001 → 内网 8443），写错的那一半在订阅里就是一个
永远连不上的端口，而面板看不出任何异常。

**一个节点可以有多个端口**（`nodes.extra_ports`）。起因是真实网络条件：外网
443/80 常常不可用，NAT 也只把某个高位端口映射进来。多听几个端口、订阅里每个
端口一条线路，客户端哪条能通就用哪条——这比"赌一个端口"稳得多。

| 位置 | 取端口的方式 |
| --- | --- |
| `Node::endpointPairs()` | `[{port: 监听, public: 对外}, …]`，主端口在前、附加端口按端口号升序 |
| `SubscriptionLinkBuilder` / `SubscriptionFormats` | 每个 pair 一条线路；多端口时名字带 ` :<对外端口>` 后缀（否则 Clash / sing-box 里重名会互相覆盖） |
| `NodeConfigBuilder` / `SingBoxConfigBuilder` | 每个监听端口一个 inbound，tag 加 `-<port>` 后缀；账户列表完全一样 |
| `panel:check-latency` 的探测目标 | 只探主端口（附加端口不重复探，避免告警噪音） |
| `NodeConfigBuilder` 的 inbound | **必须用监听端口**：它决定 Xray 监听哪个端口 |

只有一个端口时，订阅逐字节与之前一致——升级不会让现有客户端重新解析。

**令牌可以轮换**：`POST /subscription/rotate`（登录用户，只作用于自己）换掉 `sub_token`，
旧地址立刻 404。只换令牌、不动 `secret`，所以客户端里已导入的节点在重新同步前仍然可用 ——
这是有意的：`secret` 一换，所有客户端会同时断线。

**限流** `throttle:60,1`：客户端按 `Profile-Update-Interval` 轮询，正常频率远低于此，
但不能没有上限。

### 10.2 流量上报

```
POST /api/nodes/{node}/traffic
Authorization: Bearer <nodes.password>     （也接受 body 里的 token 字段）
Content-Type: application/json
throttle: 120 次/分钟
X-Node-Id / 节点模型绑定按 id
```

请求体：

```json
{
  "users": [
    { "uuid": "…", "upload": 12345, "download": 67890 }
  ]
}
```

`upload` / `download` 是**字节增量**（delta），不是累计值。

**上限**（都有测试）：

| 限制 | 值 | 超限 |
| --- | --- | --- |
| 单次上报的账户数 | 1000 | 422 `users` |
| 单账户单次的 `upload` / `download` | 1 TB | 422 `users.N.upload` / `.download` |

上限不是洁癖：没有它们时，一个 1.44 MB、2 万条 uuid 的 payload 会让服务端绑定 2 万个
参数、耗时 33 秒（单进程 `artisan serve` 下等于把整站拖死）；而
`upload + download` 超过 PHP 整数范围会溢出成 float，MySQL 报
`Out of range value for column 'traffic_used'` —— 500，并且**整批事务回滚**，
同一批里其它账户的用量一起丢失。节点收到 500 通常会原样重试，计量就此停摆。

uuid 查找按 500 一批分块（`chunk`），不要一次 `whereIn` 全部。

响应：

```json
{ "accepted": 2, "bytes": 80235, "rejected": 0, "report_id": "<uuid>" }
```

重放（同一个 `report_id` 再来一次）：

```json
{ "duplicate": true, "accepted": 0, "bytes": 0, "rejected": 0, "report_id": "<同一个 id>" }
```

#### 幂等：为什么必须有

节点 agent 是「本地 spool + 失败重试」的：面板**收下了**这批数据、写库成功，
但响应在路上丢了（超时、连接被重置），agent 会把同一批字节再发一次。没有幂等，
这就是**重复计费**——用户白掉的流量，而且账面上看不出来。

实现要点：

1. 回执表 `traffic_report_receipts`，唯一键 `(node_id, report_id)`。用
   `insertOrIgnore` 判断是否重放：返回 0 就说明这个 id 已经收过。
2. **回执和计量在同一个事务里**。先插回执再计量，事务失败时回执一起回滚——
   否则会留下一张"已收下"的回执，而这批数据其实没记进去，agent 重试时被当成
   重复而丢弃，流量**静默丢失**。
3. 回执只保留 **7 天**，由上报请求里的 1% 概率清理（每次上报都 DELETE 一次
   对高频节点是纯浪费）。
4. 老 agent 不带 `report_id` 时照常计量，只是没有重放保护——升级不需要停机。

节点侧：`report_id` 存在 spool 旁边（`${SPOOL_FILE}.report-id`），**只有上报成功
才删**；失败重试带的是同一个 id。

行为细节：

| 情况 | 结果 |
| --- | --- |
| 节点 `is_active = false` | 403 |
| token 不匹配 | 401（`hash_equals` 定时安全比较） |
| `uuid` 查不到对应用户 | 跳过，不算失败，计入 `rejected` |
| 某条增量合计为 0 | 跳过，不写流水 |
| 匹配成功 | 事务内 `increment('traffic_used')` + 插一条 `traffic_logs` |

`rejected` 的口径是 **`去重后的 uuid 数 - 实际计入的 uuid 数`**，不是逐行计数。
所以一个已知用户如果上报的 `upload + download` 为 0，也会被算进 `rejected` ——
它表示"这条记录没有产生流量"，不表示鉴权失败。别把它当错误率看。
（早期实现是「去重数 - 行数」，同一 uuid 出现两行时 `rejected` 会变成负数。）

后台节点列表会直接展示 `report_url` 和 `report_token`，方便贴进节点配置；
「重置」按钮会换一把 40 位新密钥（`POST /admin/nodes/{node}/rotate`），旧密钥立刻 401。

### 10.3 节点接入：一条命令装好一台服务器

后台「节点」页 → **安装新节点** → 填名称/分组/地区/端口/加密方式 → 拿到一条命令：

```bash
curl -fsSL https://你的面板/nodes/install/<token> | bash
```

**这条链路分三段，别混在一起看：**

```
① 面板生成令牌          POST /admin/nodes/provision
                        只写 node_provision_tokens，【不建节点】

② 节点服务器取脚本      GET /nodes/install/{token}
                        返回一段 bash（见 NodeInstallScript），token 内嵌在脚本里
                        令牌无效/过期/已用 → 404（不区分，避免探测）

③ 脚本自报地址并注册    POST /api/nodes/register  {token, host?, country?}
                        面板此刻才创建 node 行：host = 上报值或请求 IP
                        返回 report_token / report_url / users_url / xray_api
                        令牌当场作废（used_at + node_id）
```

**默认走一键安装，不填表**：后台主按钮是 `POST /admin/nodes/quick`，`NodeProvisioner::quickDefaults()`
自己挑参数——端口从 `config('panel.node.port_base')` 起找第一个没被占用的，加密方式取
`config('panel.node.default_method')`，名字是「节点 NN」，国家码先放 `XX`。运维只需要粘一条命令。

国家由**节点自己**报：安装脚本里 `curl ipinfo.io/country`（3 秒超时，失败静默跳过），
注册时若令牌还是 `XX` 就采纳，并把自动名改成「香港 · 03」这种可读名字
（`CountryNames::zh()` 映射，序号取节点 id，删过节点也不会重号）。
探测不到就保持「节点 NN」，后台随时可改——**没外网不能成为装不上节点的理由**。

要精细控制（指定端口/加密方式/分组）时才展开「高级选项」，走 `POST /admin/nodes/provision`。

**为什么不在第一步就建节点**：`nodes.host` 是必填列，而运营并不知道那台机器的公网 IP。
让服务器自己上报是唯一不用手抄 IP 的做法；`host` 允许被脚本覆盖（`NODE_HOST=…`），
因为 NAT 后面的机器看到的请求 IP 是出口地址。

**脚本装了什么**（`app/Services/NodeInstallScript.php`）：

| 组件 | 说明 |
| --- | --- |
| Xray | 先跑官方 `install-release.sh`，失败则按架构直接下 release zip（`XRAY_VERSION` 可覆盖） |
| `/usr/local/etc/xray/config.json` | **由 agent 写入**，内容来自面板下发的 `xray_config`（见 10.4） |
| `/usr/local/bin/aero-node-agent.sh` | 60 秒一轮：拉配置 → 变了就校验+重启 Xray → 采集流量 → 上报 |
| `/etc/aero-node/agent.env` | 运行期密钥，600 权限 |
| `aero-node.service` / `xray.service` | systemd 常驻 |

**令牌规则**（改动时别破坏）：

- 2 小时过期、一次性。`isUsable()` 同时判 `used_at` 与 `expires_at`。
- 兑换走事务 + `lockForUpdate()`，两个并发请求只能有一个建出节点。
- 面板把运营填的名称写进脚本的**单引号**里，所以 `singleQuoteSafe()` 直接删掉引号
  而不是转义——`curl … | bash` 里任何引号逃逸都是远程代码执行。

**四个生产向的细节**（都是踩过或差点踩的）：

| 细节 | 做法 | 不做会怎样 |
| --- | --- | --- |
| 面板必须 HTTPS | 脚本开头按 `PANEL_URL` 前缀判断，非 https 直接 `die`，除非显式 `ALLOW_INSECURE=1` | 安装令牌和上报密钥明文过网 |
| 内核下载源可换 | 三个源从 `config/panel.php` 的 `node.*` 注入脚本，运行时还能用同名环境变量覆盖 | GitHub 不通的服务器直接装不上 |
| 默认值不能写在 `:-` 后面再加引号 | 先落进 `XRAY_*_DEFAULT` 变量，再 `"${XRAY_RELEASE_API:-$XRAY_RELEASE_API_DEFAULT}"` | 双引号里那对单引号是**字面字符**，curl 收到带引号的 URL，报 `(3) URL rejected: Port number was not a decimal number`，安装卡在「安装 Xray」 |
| 官方脚本落盘再跑 | `curl -o 临时文件` → 判非空 → `bash 文件 @ install < /dev/null` | `bash -c "$(curl …)"` 在下载失败时拿到空串，而 `bash -c ""` 返回 **0**：失败被当成成功，回退分支也不走，最后报一个与真实原因无关的错 |
| 重启失败要回滚 | 重启前备份 `.bak`，`systemctl restart` 后 `sleep 2` 再看 `is-active`，没起来就还原 | 配置通过 `-test` 但绑定失败（端口被占）时节点静默变黑，面板只显示「离线」 |

**agent 不写配置逻辑**：面板下发的是**成品配置**（`NodeConfigBuilder` 生成、有单测），
agent 只负责 `jq '.xray_config' > tmp` → `xray run -test` → `mv` → `systemctl restart xray`。
配置校验失败就保留旧配置，节点不会因为一次坏下发而整台掉线。

> **临时文件必须叫 `*.json`**：Xray 按**扩展名**判断配置格式（启动日志里那行
> `Reading config: &{Name:… Format:json}` 就是它）。叫 `config.json.new` 时扩展名是
> `.new`，格式识别不出来，`-test` 必然失败——于是每一轮下发都被当成坏配置丢掉，
> `config.json` 永远不出现，节点「在线」但 443 上什么都没有。校验失败时还要把
> xray 的原话（stderr 末 3 行）打进日志，否则只剩一句「未通过校验」，没人能反推出原因。

#### 节点侧的稳定性措施（agent）

节点出问题的方式几乎都不是"进程挂了"，而是"进程还在、但什么也没干"。所以 agent
只信任**可验证的事实**，并且每次失败都要留下原因：

| 措施 | 做法 | 不做会怎样 |
| --- | --- | --- |
| 端口真的在听 | 重启后用 `ss -lntH "sport = :<port>"` 校验，不只看 `is-active` | 进程活着但没绑定端口：节点静默变黑，面板只有一句「离线」 |
| 校验与重启加 `timeout 20` | 卡住就放弃，下一轮再来 | 一条命令挂死整个轮询循环 |
| 起不来就回滚 | `.bak` 还原 → 重启 → 把 `journalctl -u xray` 末 5 行打进日志 | 坏配置锁死节点，且没人知道原因 |
| 环境文件要说人话 | 缺 `agent.env` 或键不全时明确报错退出 | 以前只抛 `unbound variable`，看不出是"没装完"还是"配置被删了" |
| spool 上限 8 MB | 超了只保留最近 20000 行并告警 | 面板长时间不可达时把节点磁盘写满 |
| 崩溃循环上限 | 两个 unit 都带 `StartLimitIntervalSec=300` + `StartLimitBurst` | 配置错导致无限重启，CPU 白烧 |
| 一条命令自检 | `aero-node-agent.sh --check` | 出问题时要人工拼五六条命令才能定位 |

`--check` 会打印：内核版本、两个服务状态、监听端口是否在听、配置文件大小、
revision、spool 用量、配置能否通过 `-test`、面板是否可达；有失败项时退出码非零。

> **查不了 ≠ 坏了**：`port_listening()` 在端口未知或没有 `ss` 时返回真。
> 否则一次"查不了"会让 agent 回滚一份其实没问题的配置。

> 为什么用 restart 而不是热加载：Xray 改 inbound 用户要走 `xray api adu/rmu`，
> 那是又一条要维护的路径；restart 只在 revision 变化时发生（通常几分钟一次），
> 换来的是"配置正确"这件事只在一个地方实现。

**安装完会打印面板记录的地址**：CDN / 反向代理后面节点会把自己上报成代理 IP，
这一行是唯一能当场发现的地方（后台同时会给内网地址打「内网地址」标记）。

### 10.4 账户下发：`GET /api/nodes/{node}/users`

agent 每分钟轮询一次，鉴权用节点自己的 `password`（bearer）。响应：

```json
{
  "revision": "<sha1(xray_config)>",
  "accounts": 12,
  "xray_api": "127.0.0.1:10085",
  "users": [{ "uuid": "…", "email": "…" }],
  "xray_config": { "…": "完整 Xray 配置，直接落盘" }
}
```

| 要点 | 说明 |
| --- | --- |
| `revision` | 覆盖**整个配置 + 整形上限**的哈希，所以改端口/加密方式/上限都会触发节点重载 |
| `incremental` | 面板开关 `panel.node.incremental_users`，默认 false；agent 据此决定要不要走 `adu/rmu` |
| `limits` | `{connections, mbps}`，0 = 不限；见下面的「按源 IP 整形」 |
| `accounts` | 只统计 `canConnect()` 的账户：停用、过期、流量用尽的一律不下发 |
| `xray_config` | `stats` + `policy.levels.0.statsUser*` 是**按用户计量**的前提，缺了就只有总量 |
| 心跳 | 每次轮询都写 `nodes.last_seen_at`，后台的「在线」读它（3 分钟窗口） |
| **内核状态** | agent 每次轮询带 `X-Kernel-State: running\|stopped`（来自 `systemctl is-active xray`），面板写 `nodes.kernel_state` / `kernel_checked_at`。别的一律当"没报" |
| 节点停用 | 403，agent 保留旧配置继续跑，但面板不再给它账户 |
| **ETag / 304** | 响应的 `ETag` 就是 `"revision"`；agent 回传 `If-None-Match`，没变化时拿 304 + 空 body。**304 分支里也写心跳**——没事可做的节点仍然是活的 |

> **为什么要有内核状态**：「在线」只说明 agent 还在轮询。内核崩了、配置没写下去、
> 443 被 nginx 占着时，节点依然显示"在线"，而客户端一条都连不上——真实踩过：
> agent 每分钟都来，`config.json` 却从未生成过。现在这个组合在后台是
> 「内核未运行」，一眼可见。
>
> 老 agent 不带这个头时不覆盖已有值，宁可少一个信号，也不要写一个假的 `running`
> 把真实故障盖掉；报告超过 3 分钟也当作"没有依据"，`kernelRunning()` 返回 true。
> 误报比不报更糟——运维会很快学会忽略这个徽标。

> 304 省的是带宽和 agent 的 CPU，**不是**面板的查询：面板仍会构建一次配置才能算出
> revision。用户量上到几万时，正确做法是把 `NodeUserDirectory::payload()` 的结果按
> 节点缓存几十秒（代价是最多延迟一个轮询周期），现在没做是刻意的取舍。

**账户是怎么筛的**（`NodeUserDirectory`）：

```
node 没挂任何套餐  → 全部可连接账户
node 挂了套餐      → 只下发"当前套餐包含这条线路"的账户
```

"当前套餐"取该用户最新一条 `status=paid` 且未过期的订单（与 `activePlanName()` 同口径），
没有套餐的账户不会被下发到**已划线路**的节点上——它本来也没有权益。

#### 增量增删用户（默认关闭）与按源 IP 整形

两个都靠同一次下发里的字段驱动，都不需要重装节点。

**增量增删用户**（`panel.node.incremental_users`，默认 **false**）：

```
agent 拿到 200 → 除 clients 外的配置完全一致？
                 ├─ 是 → xray api rmu/adu 逐个增删 → 写配置（不重启）
                 └─ 否 → 整份配置 + 重启（老路）
```

- 只有**账户集合**变了才走增量；改端口/协议/密钥/上限一律整份重启。
- 任何一次 `adu/rmu` 返回非零就**回退**到整份配置 + 重启，所以最坏情况等于没开。
- 打开时 `NodeConfigBuilder` 会把 `HandlerService` 加进 `api.services`（默认不加：
  多开一个能改运行时状态的接口就是多一个面）。
- **为什么默认关**：`xray api adu/rmu` 的参数形状没法在面板侧验证，猜错的表现是
  "用户没被加上"——比重启 1 秒糟糕得多。开启前请在一台节点上验一次，看
  `journalctl -u aero-node` 出现的是「增量应用用户变更」而不是「已应用新配置」。

**按源 IP 的连接数与带宽上限**（`panel.node.limit_connections` / `limit_mbps`）：

```
tcp dport <节点端口> meter cm_conn { ip saddr ct count over N } drop
tcp dport <节点端口> meter cm_rate { ip saddr limit rate over M mbytes/second } drop
```

- 规则写在独立的 `inet aero_limits` 表里，**只作用于节点监听端口**，不碰 SSH；
  两个值都为 0 时整表删除。
- 任何一步失败都回退成"不限制"并记日志，代理服务不受影响。
- 这是**节点级、按 IP** 的近似，不是按账号：同一个用户在 3 台设备上就有 3 份额度。
  真正的按账号整形要在内核里做令牌桶，见 §14 的「已知边界」。
- 上限变了也要换 `revision`（它进了哈希），否则节点永远拿 304、规则永远不更新。

#### 内核可选：xray 与 sing-box

`nodes.kernel` 决定节点跑哪个**服务端实现**（默认 `xray`）。客户端**完全无感**：
VLESS + REALITY 是线协议，两个内核各自实现同一套握手，订阅里的 `vless://…`
一个字节都不用变。

两个内核在面板侧只差三处：

| | Xray（默认） | sing-box |
| --- | --- | --- |
| 配置 schema | `inbounds[].settings.clients[]`、`api.services` | `inbounds[].users[]`、`tls.reality`、`experimental.v2ray_api` |
| 校验命令 | `xray run -test -c` | `sing-box check -c` |
| 计量读取 | `xray api statsquery`（CLI，bash 能直接解析） | `v2ray_api` 是 **gRPC**，bash 读不了 |
| 增量增删用户 | `HandlerService`（可开） | **没有**，只能整份配置 + 重启 |

sing-box 的配置由 {@see SingBoxConfigBuilder} 生成，两条不变量：

1. **`users[].name` 写成 uuid**。sing-box 的统计键是 `name`，Xray 那边是 `email`；
   两边都写成 uuid，agent 的 `user>>>uuid>>>traffic>>>uplink` 解析逻辑才不用分叉。
2. **Shadowsocks 不写 inbound 级 `password`**。那是"没匹配到用户"时的兜底口令，
   拿到它的人能连上但**不产生按用户统计**——等于给面板开了个后门。

> **计量的缺口（已知，待补）**：sing-box 的 `v2ray_api` 只提供 gRPC，bash agent
> 说不上去。所以现在 sing-box 节点**能跑但不计量**——agent 会在日志里记一次
> 「按用户计量需要 aero-node-stats 助手」然后跳过上报。
> 补法是加一个几十行的 Go 助手（读 gRPC、输出与 `statsquery` 同样的文本），
> CI 构建三架构、像 agent 一样从面板下发自更新。

#### agent 自更新：`GET /api/nodes/{node}/agent`

以前每改一次 agent（修 bug、加检查）都要回面板重新生成安装命令、重装一遍节点：
那会**新建一个节点行**，还要重填「对外端口」、让所有客户端重新导入。这条链路改成
面板下发脚本、节点自己换：

```
面板  GET /api/nodes/{node}/agent     ← 返回 resources/node/aero-node-agent.sh
节点  每 30 轮（约 30 分钟）拉一次，比对 sha256
      → 不同 → bash -n 校验 → 备份 .bak → 替换 → exit 0（systemd Restart=always 拉起）
```

**脚本只有一个来源**：`resources/node/aero-node-agent.sh` 既是安装时写进节点的那份，
也是这个端点下发的那份。它以前是 PHP nowdoc 里的一段字符串，抽出来之后可以用
`bash -n` 单独检查，也能在 CI 里验。

三条安全线，改的时候别拆：

1. **只有 HTTP 200 且哈希不同才动手**，其余情况（404、超时、面板挂了）一律当作"下次再说"。
2. **替换前 `bash -n`**：一个语法错的脚本会让 agent 再也起不来，而它是唯一能救节点的东西。
3. **先备份 `.bak`**，替换后 `exit 0` 交给 systemd 拉起——不要在函数里 `systemctl restart`
   自己，那会在旧进程还没退出时把新进程也一起杀掉。

> **heredoc 会补一个换行**：安装模板里 `__AGENT_SCRIPT__` 后面紧跟 `AGENT`，
> 所以 `render()` 用 `rtrim($script, "\n")` 去掉文件末尾的换行。不去掉的话，
> 装出来的脚本比 API 下发的那份多一个字节，哈希永远对不上——每个节点启动后都会
> 白白自更新一次。`NodeProvisioningTest` 里有一条逐字节比对的用例守着。

### 10.5 套餐划分线路

`plans` 与 `nodes` 是多对多（`node_plan`），后台套餐表单里的「可用线路」勾选框就是它。
订阅端（`SubscriptionLinkBuilder::eligibleNodes()`）按同一规则过滤：

```
用户当前套餐有勾选线路 → 只输出这些
套餐没勾选 / 用户没有套餐 → 输出全部启用节点（升级前的行为）
```

**空勾选不是"没有线路"**，是"没划线路"。这条回落是刻意的：升级后所有历史套餐都是空集，
如果按严格语义处理，全体老用户会在升级那一刻同时失去所有线路。

### 10.6 更新站：独立部署，面板只是客户端

**更新站不在面板里**。它是仓库里的 `updates-site/`，一个纯静态站点：`publish.php`
把包、清单、页面一次性生成出来，运行时不需要 PHP，因此也没有动态接口可攻击。

默认托管在 **GitHub Pages**（推 tag 自动发布，见 10.7），也可以手动发布到任何静态主机。

```
updates-site/
├── publish.php        发布工具（生成下面三样）
├── releases/          发布包 zip（CI 生成，不入库）
├── api/latest.json    ← 面板轮询的就是这个（静态文件）
├── releases.json      所有版本的数据（页面和清单都从它生成）
└── index.html         ← 更新站页面（静态生成）
```

**版本号只有一个来源**：仓库根的 `VERSION`。工作流把 tag 写进去，`config/panel.php`
从它读，`publish.php` 也用同一个数字。所以包和清单不可能对不上——这是刻意设计的，
否则「面板说自己是 1.0.0、清单说 1.0.1」会让面板永远认为自己已是最新。

> **`VERSION` 不能带 BOM。** Windows 的 `Out-File -Encoding utf8` 会写 UTF-8 BOM，
> 读出来是 `"\u{FEFF}1.0.1"`，`version_compare()` 会把整个版本号判成非法。
> 读取端已经用 `preg_replace('/^\xEF\xBB\xBF/', ...)` 兜底，`PanelUpdateTest`
> 里也有一条断言守着；写文件时仍然应该用 `[IO.File]::WriteAllText(..., UTF8Encoding($false))`。

面板侧只做客户端，三件事：

| 动作 | 实现 |
| --- | --- |
| 记住更新站地址 | `Setting::get('update_manifest_url')`，**后台可改**；`.env` 的 `PANEL_UPDATE_MANIFEST` 只作默认值 |
| 比对版本 | `PanelUpdater::check()`：`version_compare(latest, current, '>')`，**同版本不算更新** |
| 应用更新 | `download()` → `apply()`，见 10.8 |

清单格式（`api/latest.json`）：

```json
{
  "version": "1.1.0",
  "released_at": "2026-12-05T10:00:00+08:00",
  "notes": "新增：系统更新页",
  "download_url": "https://…/releases/aero-panel-1.1.0.zip",
  "sha256": "…",
  "min_php": "8.3",
  "panel": "Aero Panel"
}
```

| 要点 | 说明 |
| --- | --- |
| 地址存 settings | 换更新站不该要求登服务器改 `.env` 再 `config:cache` |
| `min_php` | 本机 PHP 太旧时**在下载前就停**：不然覆盖完才发现语法错误，站点直接白屏 |
| 无鉴权 | 更新站要能被一队面板轮询，加登录就没人能用 |
| `--notes-file` | Windows 控制台是 GBK，中文 `--notes` 会变乱码；`publish.php` 校验 UTF-8 并拒绝坏字节 |
| 下载超时 | `download()` 用 `panel.update.download_timeout`（默认 600 秒），**不能**沿用 `check()` 的 8 秒：Guzzle 的 timeout 是整个传输的上限，9 MB 的包在 1 Mbps 上要 80 秒 |

### 10.7 发布流水线（GitHub Actions）

`.github/workflows/release.yml`，推 `v*.*.*` tag 触发：

```
git tag v1.0.2 && git push origin v1.0.2
```

| 步骤 | 做什么 |
| --- | --- |
| 取代码 | `git clone`（**不是** `actions/checkout`，原因见下） |
| 解析版本号 | tag 去掉 `v` 前缀 → 写进 `VERSION`，非法格式直接失败 |
| 准备环境 | PHP 8.4（含 `pdo_sqlite`）+ Node 22 + `composer install` + `.env`/`APP_KEY` |
| 构建 | `npm ci && npm run build` |
| 测试 | `php artisan test --compact`，**挂了就不发版** |
| 打包 | `php artisan panel:package --with-vendor --output=release/aero-panel-<版本>.zip` |
| 生成更新站 | `php updates-site/publish.php`（更新说明取自两个 tag 之间的提交标题） |
| 部署 | `upload-pages-artifact` → 独立 job `deploy-pages` |
| 发 Release | 把同一个 zip 附到 GitHub Release |

**仓库需要的一次性设置**（少一个就会红）：

1. Settings → Pages → Source 选 **GitHub Actions**
2. Settings → Actions → General → Workflow permissions 选 **Read and write**（发 Release 用）
3. 环境 `github-pages` 的部署策略要允许 `v*` tag（默认只允许默认分支，tag 触发的 deploy 会 2 秒内失败、0 个 step）
4. 配了 Pages 自定义域名时，加仓库变量 `PAGES_BASE_URL=https://你的域名/仓库名`；没配则回退到 `https://<owner>.github.io/<repo>`

**三个必须知道的 CI 细节**（都是踩过的）：

| 现象 | 原因 | 做法 |
| --- | --- | --- |
| 第一步 `actions/checkout` 就失败 | 这个仓库是 **SHA-256 对象格式**，checkout 还不支持（且日志要 admin 才能看） | 用 runner 自带的 `git clone` + `git checkout <ref>`，git ≥ 2.29 能处理 SHA-256 |
| deploy 报 `No artifacts named "github-pages"` | 在**同一个 job** 里先 `upload-pages-artifact` 再 `deploy-pages`，artifact 还没对 deployment API 可见 | artifact 在 build 里上传，deploy 是独立 job（官方形态） |
| 更新站历史每次被清空 | `releases.json` 没进 `_site`，构建前那一步 `curl` 拿到 404，于是从空数组开始 | 组装 `_site` 时把 `releases.json` 一起带上 |

> 重跑 `gh run rerun` 用的是**原始 commit 里的工作流文件**。改了 workflow 之后想生效，
> 必须产生一次新 run（新 commit + 重新打 tag），光重跑旧 run 没用。

### 10.8 应用更新时的顺序（别调换）

`PanelUpdater::apply()` 的顺序是有讲究的：

```
0. Cache::lock('panel:update', 900)                ← 两个管理员同时点会互相踩
1. 归档必须在 staging 目录内（realpath 前缀比较）   ← 否则 ../ 就能覆盖任意文件
2. 必须含 artisan 与 app/                          ← 挡掉"随便一个 zip"
3. sha256 复核                                     ← 不符就中止，一个文件都不动
4. 清单版本 vs 包内 VERSION 交叉校验                ← 串版本会让面板永远"有新版本"
5. 备份 app/ config/ routes/ resources/ database/ public/
6. artisan down                                    ← 从这里开始访客看到 503
7. 解压到 staging/staging-<ts>/ 后逐文件覆盖        ← 跳过 .env*、storage/、node_modules/、release/
   内容相同的文件直接跳过                           ← 一次补丁里绝大多数文件都是原样
8. 列出待执行迁移（预览，失败不影响流程）
9. migrate --force → optimize:clear
10. artisan up（在 finally 里，失败也要退）         ← 迁移挂了站点也得先能访问
```

备份放在**覆盖之前**：反过来的话，第 7 步中途失败就没有可回滚的东西了。
`set_time_limit(0)` 是必须的——含 `vendor` 的包近七千个文件，30 秒的默认上限会把请求砍在中间，
留下一个一半新一半旧的站点。

**维护模式为什么夹在第 6–10 步之间**：覆盖期间站点必然半新半旧，与其让访客撞 500，
不如给一个正经的 503。它必须在 `finally` 里退出——迁移失败时运维更需要进得去后台。

**维护模式可能卡住**：请求如果被 PHP 强杀在 6 和 10 之间，`storage/framework/down`
会留下。后台更新页会显示一条横幅提醒（`maintenance` prop），修复方式是
`php artisan up`。重跑一次更新也会自动解除。

**内容相同的文件为什么跳过**：一次补丁更新里 vendor、字体、没动过的源码都是原样，
写它们既慢又拉长了"半新半旧"的窗口。比较顺序是**先比大小再比哈希**
（`xxh128`，不可用时退回 `md5`），所以绝大多数不同文件在第一步就被排除了。

**版本交叉校验**：清单说 1.0.7、包里写着 1.0.6 说明镜像或发布流程串了版本。
装上去之后 `config('panel.version')` 永远是旧的，面板会一直提示更新同一个版本。
包内没有 `VERSION` 时跳过这一项（兼容手工包）。

**迁移失败之后**：代码已经是新的、表结构还是旧的。`apply()` 返回明确的中文错误并
保留备份路径，运维要么修好再跑 `migrate --force`，要么用「回滚到上一版」把代码退回去。

### 10.8.1 回滚

`PanelUpdater::rollback()` 把 `staging/backup-<ts>.zip` 里**最近的一份**覆盖回去，
同样夹在维护模式里。它只回滚**代码**：

- 数据库结构不跟着退，新版本建过的表、加过的列都还在
- 覆盖是"只增不减"，新版本新增的文件不会被删掉

所以它能救"新版本起不来"，救不了"迁移写坏了数据"——后者只能靠数据库备份。

### 10.9 节点协议

`nodes.protocol` 决定面板生成哪个 inbound、客户端拿到哪种 URI。三种协议共用同一套
账户下发、流量计量与心跳：per-account 统计键始终是 `users.uuid`（shadowsocks 里当
`email`，VLESS 里既当 `id` 也当 `email`），所以 `traffic_logs` 的计量口径不随协议变。

| protocol | inbound | 传输 | 客户端 URI |
| --- | --- | --- | --- |
| `shadowsocks`（默认） | `ss-in`，`settings.method` + `password` | tcp + udp | `ss://base64url(method:secret)@host:port#name` |
| `vless-reality` | `vless-in`，`flow: xtls-rprx-vision` | **仅 tcp** | `vless://uuid@host:port?security=reality&sni=…&pbk=…&sid=…&flow=xtls-rprx-vision` |
| `vless-ws` | `vless-in`，无 flow | ws | `vless://uuid@host:port?security=none&type=ws&path=…` |

REALITY 的密钥对由**面板**生成（`Node::generateRealityKeypair()`，libsodium 的
X25519，base64url 无 padding，与 `xray x25519` 输出同格式），在 `Node` 的
`creating` / `updating` 钩子里落库。这样订阅链接在节点第一次轮询之前就能带上
`pbk`，节点端不需要回报任何密钥。

四条不变量，改动时别破坏：

1. **`serverNames` / `shortIds` 必须是 JSON 数组**。写成字符串 Xray 直接拒绝启动，
   而失败只发生在节点上（`xray run -test` 拦得住，但报错不会回到面板）。
2. **私钥不进 props、也不进序列化**：`Node::$hidden` 挡住了 `reality_private_key`，
   后台只展示公钥与 short id。拿到私钥的人可以冒充这台节点。
3. **`NodeConfigBuilder` 是纯函数**：缺密钥时抛异常，而不是顺手生成并写库 —— 一次
   GET 轮询不该产生写入，而且悄悄换掉私钥会让已发出的 `pbk` 全部失效。
4. **`reality_dest` 是必填**（`required_if:protocol,vless-reality`）。默认值只从
   `quickDefaults()` 与模型钩子进来，表单里必须显式给出。

REALITY 的端口：`quickDefaults('vless-reality')` 从 **443** 起找空闲端口，因为
"非常规端口上的 TLS"本身就是个特征。安装脚本用 `ss -lntH` 检查该端口是否已被占用
并给出警告（不阻断：占用方可能是可以腾走的 nginx）。

#### 伪装目标的健康探测

REALITY 会把无法认证的探测流量代理到 `dest` 那个真实站点。目标一旦换证书、关掉
TLS 1.3 或下线，伪装就**静默**失效——面板没有任何异常，只有客户端连不上。

**探测不需要 cron。** 节点 agent 每分钟都会来拉一次账户列表
（`GET /api/nodes/{node}/users`），面板在**响应发出之后**（`defer()`）顺手探一次
过期的目标。这比调度任务更好：没有外部依赖、每台节点自带节拍、离线节点自然不会被探。

`RealityDestChecker`（`app/Services/RealityDestChecker.php`）决定"该不该探"：

| 情况 | 行为 |
| --- | --- |
| `reality_checked_at` 为空 | 探 |
| 上次探测超过 `STALE_AFTER_HOURS`（6 小时） | 探 |
| 结果还新鲜 | 跳过 |
| 不是 REALITY 节点 | 永远不探 |

判定三件事并写回 `nodes.reality_checked_at` / `reality_dest_ok` / `reality_dest_detail`：

| 判定 | 依据 |
| --- | --- |
| 目标可达 | 握手成功 |
| 支持 TLS 1.3 | `crypto_method` 只发 1.3 的 ClientHello，协商不到就失败 |
| 证书覆盖 SNI | `verify_peer_name` 打开，连接成功即证明匹配 |

**每个 `serverNames` 都要过**：每个名字都会被当成客户端 SNI 发出去，一个不覆盖就是
那部分客户端的伪装坏了。探测只做握手，不发 HTTP 请求。

为什么用 `defer()` 而不是同步探：一次 TLS 握手要几百毫秒到几秒，放在节点的轮询
路径上会把"拉账户列表"拖慢成超时。测试里跳过（`app()->runningUnitTests()`），
否则单测会真的去连目标站点。

另外两个入口：

- **后台「立即检测」**：`POST /admin/nodes/{node}/reality/check`，改完 `dest` 马上验一次
- **命令**：`php artisan panel:check-reality`，给"想按固定时间跑"或"批量补探"的场合；
  **不配 cron 也完全不影响功能**

#### 密钥轮换

后台节点页的「重新生成密钥」走 `POST /admin/nodes/{node}/reality`
（`admin.nodes.reality.rotate`）。它会换掉私钥、公钥与 short id，并清空探测结果
（旧密钥的结论对新密钥没有意义）。**代价是该节点的所有客户端必须重新导入订阅**，
所以前端先 `window.confirm` 一次，服务端也拒绝对非 REALITY 节点执行。

#### 客户端格式

`GET /subscription/{token}?target=clash|singbox` 由
`app/Services/SubscriptionFormats.php` 生成完整配置：

| target | 形态 | Content-Type |
| --- | --- | --- |
| 无 | 按 User-Agent 猜；猜不出来给 Base64 URI 列表（原行为） | `text/plain` |
| `clash` | mihomo YAML：`proxies` + `proxy-groups` + `rules` | `text/yaml` |
| `singbox` | sing-box JSON：`outbounds` + `route.final` | `application/json` |

两条实现约束：

1. **YAML 标量一律走 `json_encode()`**（`JSON_UNESCAPED_UNICODE`）——JSON 字符串
   是合法的 YAML 双引号标量，所以节点名里有 `"`、`:`、`#` 都不会破坏文档，也不
   需要自己写转义。
2. **账户不可用时仍然返回合法文档**：Clash 只剩 `DIRECT`、sing-box 只剩 `direct`。
   客户端拿到坏 YAML 会直接报错，比"没有节点"更糟。

未知 `target` 不返回 4xx（老客户端可能带垃圾参数），而是转去按 User-Agent 猜；
两边都认不出来才回落到 Base64。协商规则见 §10.1。

### 10.10 邮件与注册验证

SMTP 配置存在 `settings` 表里（后台「站点设置 → 邮件」），**不写 `.env`**：装完面板
的人只有一个浏览器，没有终端。`AppServiceProvider::boot()` 每次启动调用
`MailSettings::apply()` 把值写进 `config('mail.*')`，`Mail` 门面立刻按它发信；
**没配就什么都不做**，保持 `.env` 里 `MAIL_MAILER=log` 的默认行为（邮件进日志）。

| 键 | 说明 |
| --- | --- |
| `mail_host` / `mail_port` | 服务器与端口 |
| `mail_username` / `mail_password` | 密码用 `Crypt` 加密入库；页面只知道"设过没有"，**留空提交 = 不改** |
| `mail_encryption` | `tls`（STARTTLS 587）/ `ssl`（隐式 TLS 465）/ `none`（25） |
| `mail_from_address` / `mail_from_name` | 发件人 |
| `mail_verification_required` | 强制验证开关 |

Laravel 11 起用 `scheme` 而不是 `encryption`：`ssl` → `smtps`，`tls` → `null`
（Symfony 在 587 上自动 STARTTLS）。写错这一处，表现是"连接超时"而不是"加密错误"。

#### 密码必须 trim：535 最常见的原因

`MailSettings::setPassword()` 会 `trim()` 之后再加密，`password()` 读出时也 trim 一次。
不这么做的话：授权码从网页或短信里复制时带一个尾随空格，那个字符会被**原样加密、
原样发出去**，服务器回 `535 5.7.8 Authentication failed`，而界面上密码显示
"已设置"、看着完全正常——运维只能一条条试，怎么调都不对。

读的时候也 trim 是为了让**已经存坏的值自动恢复**，不必让运维重新填一遍。

#### 排查：`php artisan panel:mail-test`

```
php artisan panel:mail-test                 # 检查到 AUTH，再发一封测试邮件给最早的管理员
php artisan panel:mail-test --check-only    # 只检查连通性与认证，不发信
php artisan panel:mail-test --to=a@b.com    # 指定收件人
```

它把一次发信拆成 `[连接] → [EHLO] → [STARTTLS] → [AUTH LOGIN] → [发信]`，每一步
打印服务器的**原文**，失败时退出码非零。`535` 后面直接给出四条核对项（授权码 /
服务未开 / 用户名不是完整邮箱 / 端口与加密方式不配套）——把"怎么调都不行"变成
"哪一步红"。

> 它是**只读探测**：`--check-only` 不投递任何邮件，可以放心在生产上跑。

**注册流程**：配了 SMTP 就发一封验证邮件；发不出去也不让注册失败——账号已经建好，
用户可以从登录页重发。开了「强制验证」则注册后**不登录**，跳到登录页提示查收邮件。

**验证链接**：`URL::temporarySignedRoute` + `signed` 中间件，48 小时有效、一次性。
URL 里另带 `sha1(email)`，改邮箱就让旧链接作废。点开即验证并直接登录。

**强制验证的边界**：`verificationRequired()` 要求开关打开**且** SMTP 已配置——否则
一次手滑会把全站用户（包括管理员自己）锁在门外。

> **打开开关前先想清楚**：开关关闭期间注册的用户 `email_verified_at` 都是 `null`，
> 一开就会全部登录失败。上线顺序应该是「先配 SMTP → 先发一轮验证 → 再开开关」，
> 或者干脆只给新站用。目前**没有**批量"标记为已验证"的后台入口，真要补救只能改库：
> `UPDATE users SET email_verified_at = NOW() WHERE email_verified_at IS NULL;`

**不排队**：`QUEUE_CONNECTION=database` 但没有消费者，所以 `VerifyEmail` 刻意**不**
实现 `ShouldQueue`，否则邮件会永远躺在 `jobs` 表里。发信超时由 smtp 的 10 秒兜住。

**重发**：`POST /email/verification/resend` 按 IP 限流 6/分，且对"邮箱不存在"与
"已发送"回同一句话——区分开就等于给了一个账号探测器。

#### 密码找回

`GET|POST /forgot-password` → 邮件里的 `GET /reset-password/{token}` →
`POST /reset-password`。

令牌的**过期（60 分钟）、节流（60 秒）、一次性**全部由 Laravel 的 `Password` broker
负责（`config/auth.php` 的 `passwords.users`），不自己实现——这类逻辑手写一次就是
一次漏洞。面板只做两件事：

1. 换信封：`User::sendPasswordResetNotification()` 发自己的中文 `ResetPasswordMail`，
   而不是 Laravel 自带的英文通知。
2. 重置成功后的副作用：`revokeSessions()` 吊销旧会话与 remember-me 令牌（密码泄露
   时这一步不能少），并把未验证的账号顺手标记为已验证——能重置就证明持有这个邮箱，
   否则开了强制验证的用户重置完还是登不进去。

**不泄露邮箱是否存在**：`POST /forgot-password` 无论邮箱在不在，都回同一句
"如果该邮箱已注册，邮件已发出"。

**没配 SMTP 时页面会明说**：`Auth/ForgotPassword` 拿到 `mailConfigured`，否则用户会
一直等一封永远不来的信。

### 10.11 工单

两张表早就建好了（`tickets` / `ticket_messages`），一直没界面。现在补齐：

| 路由 | 谁 | 说明 |
| --- | --- | --- |
| `GET /tickets` | 用户 | 自己的工单列表 + 提交表单 |
| `POST /tickets` | 用户 | 建单，**首条消息在同一个事务里写入** |
| `GET /tickets/{ticket}` | 用户 | 详情与对话 |
| `POST /tickets/{ticket}/messages` | 用户 | 追问 |
| `POST /tickets/{ticket}/close` | 用户 | 关闭 |
| `GET /admin/tickets` | 管理员 | 全部工单，按 `?status=open` / `?status=closed` 筛 |
| `GET /admin/tickets/{ticket}` | 管理员 | 详情 |
| `POST /admin/tickets/{ticket}/messages` | 管理员 | 以客服身份回复（`is_staff = true`） |
| `PUT /admin/tickets/{ticket}` | 管理员 | 关闭 / 重开 |

三条行为规则，改之前先看：

1. **越权返回 404，不是 403**。403 等于告诉对方"这个 id 存在"，工单内容是私密的。
2. **用户追问已关闭的工单会自动重开**（`status = open`，`closed_at = null`）。否则
   用户补充了信息，工单却永远沉在"已关闭"里没人看。
3. **管理员回复不改状态**。关闭是运维的显式动作，不该被一次回复顺手做掉——
   和规则 2 是两种不同的语义，别合并。

限流：建单 10 次/分、回复 20 次/分（按 IP），挡住刷屏式骚扰。

**客服回复会发邮件**（`App\Mail\TicketReply`）：只在配了 SMTP 时发，且包在
`try/catch` 里——邮件发不出去不能弄丢已经保存的回复。用户追问**不**发信：
那会变成"给自己发通知"，价值为负。

**没有做的事**：附件、客服分配、未读标记；用户追问不通知客服。

### 10.12 退款与邀请返现

两头都是钱，所以两头都留痕、都要防重复。

**退款**（`POST /admin/orders/{order}/refund`）：

- 钱退回**余额**——这个面板的支付是模拟的，没有真实网关可退
- 订单标记 `refunded`，写 `refunded_at` 与 `refund_amount`
- **不回收服务周期**：客户可能已经用掉一部分，硬回收等于按全额退款只退一半服务。
  要停服请管理员自己停用账户（页面上有这句提示）
- 幂等靠 `isRefundable()`（已支付 + 没退过 + 金额 > 0）：点两次不会退两次钱
- 已退款的订单**不能再改状态**：改回 `paid` 会凭空多出一份服务，而余额不会扣回来

**邀请返现**（`PlanActivation::rewardReferrer()`）：

- 只在 `activate()` 里发——它是**唯一**的结算路径（结账、模拟支付、后台改单都走它）
- 比例来自 `settings.referral_percent`（后台站点设置，0 = 关闭）
- 幂等靠 `subscriptions.referral_rewarded_at`：一张订单只发一次
- 自己推荐自己不发（正常注册流程不会产生，但不赌）
- 金额用 `increment` 原子累加：两个被邀请人同时付款时，读改写会丢掉一笔

**已知的不闭环**：订单退款时**不会扣回**已经发给邀请人的奖励。要扣回就得处理
"邀请人余额已经花掉"的情况（余额不能为负），成本和风险都不小，暂时留着并在这里
写明。

### 10.13 提醒与告警

两条可选的定时任务，都需要 cron（`routes/console.php` 里注册；同一文件里还排了
`panel:check-latency` 与 `panel:backup`，分别见 §10.16 / §10.17）：

| 命令 | 调度 | 收件人 |
| --- | --- | --- |
| `panel:notify-expiring` | 每天 09:00 | 用户本人 |
| `panel:alert-offline` | 每 15 分钟 | 运营者（`PANEL_ALERT_EMAIL` → 最早的管理员 → 客服邮箱） |

**「只发一次」是这里的核心难点。** 每天跑一次任务，同一个用户会被提醒 30 次，
然后被标记成垃圾邮件。保证方式：

- `users.expiry_notified_at` / `users.quota_notified_at` 两个标记，任务只挑
  **标记为空**的账户
- `PlanActivation::activate()` 在续费时把它们**清空**，于是新周期会重新提醒
- 发送失败**不写标记**：SMTP 抖一下不该让这个用户永远收不到提醒

**掉线告警**的两个刻意设计：

1. **一封邮件列出所有掉线节点**，不是每个节点一封。凌晨掉十个节点换来十封邮件，
   只会让运营者把告警关掉。
2. **阈值比 `isOnline()` 宽**（15 分钟 vs 3 分钟）：一次网络抖动不该变成一封告警。
   `nodes.offline_notified_at` 保证同一节点 6 小时内只告警一次，恢复后再掉线才重新计。

**没配 SMTP 时两条命令都只是警告并退出 0**：这是可选功能，不该让 cron 一直报错。

阈值全在 `config/panel.php` 的 `node.offline_*` 与 `notify.*`，可用 `PANEL_NOTIFY_*`
环境变量覆盖。两个命令都支持 `--dry-run`，先看统计再开真发。

### 10.14 节点流量上限与 agent 自停

**流量上限**（`nodes.traffic_cap_gb`）从第一版就在，但一直没人读——运营者以为设了
上限就会停机，实际照跑，月底账单照收。现在真正接上：

1. 上报时把这一批的字节**原子累加**到 `nodes.traffic_used_bytes`（同一事务里，
   重放不加）。
2. `Node::isOverCap()`：`cap > 0 && used >= cap * 1024^3`。`cap = 0` 是不限量，
   不能当成"已经超了"。
3. **订阅侧**：`SubscriptionLinkBuilder::eligibleNodes()` 用一条 SQL 把超限节点滤掉
   （`traffic_used_bytes < traffic_cap_gb * 1073741824`），不加载整张节点表。
4. **下发侧**：`NodeUserDirectory::eligibleUsers()` 对超限节点返回**空账户表**。

> 为什么第 4 条必须做：只从订阅里摘掉不够——已经连上的客户端不会自己断开。
> 节点拿到空账户表并重载配置之后，它们才会被真正踢下线。

为什么不每次 `SUM(traffic_logs)`：那是按 `node_id` 扫一张只会变大的流水表，而订阅
接口是客户端每 12 小时轮询一次的高频路径。冗余计数器让判断变成 O(1)，代价是
计数器与流水可能不同步（迁移里回填过一次；之后只增不改）。

**agent 自停**：节点被删或停用后，agent 会收到 401/403。连续 5 次（约 5 分钟）后
它自己 `systemctl disable --now aero-node` 并退出，日志里说明原因。继续无限重试只会
每分钟打一次 401，把面板日志刷满、也把本机 CPU 白烧。计数存在
`/etc/aero-node/auth-failures`，任何一次成功（200/304）都会清零。

### 10.15 套餐配额周期

`users.traffic_reset_at` 从第一版就在，但没有任何代码写它或读它。现在整条链路：

```
plans.quota_reset_days   运营者按套餐设"每 N 天恢复一次配额"，0 = 不恢复
        │ 下单
        ▼
users.quota_reset_days   快照到账户（改套餐不影响已卖出的周期）
users.traffic_reset_at   下一次恢复时刻 = 周期起点 + N 天
        │ 订阅轮询 / 打开控制台
        ▼
QuotaPeriod::resetIfDue()  traffic_used = 0，重置时刻往后推一个周期
```

**为什么懒触发而不是定时任务**：客户端的订阅每 12 小时轮询一次，控制台又常开，
这两个入口足以保证"到点就会恢复"。做成 cron 反而多一个"没配就没额度"的坑——而
额度恢复是**收了钱**的承诺，不能依赖运维记不记得配计划任务。

三条边界：

1. **`quota_reset_days = 0` 表示不恢复**。月付套餐填 0 就够了：到期重买本身就会
   把 `traffic_used` 清零，再叠一个 30 天的重置周期只会让重置点落在到期那一刻，
   等价于没做。
2. **账户已过期就不恢复**：恢复也连不上，白白多一笔写库。
3. **跨过多个周期时要推到未来**：服务器可能停机很久，逐周期往前推（上限 400 次），
   否则重置时刻会一直停在过去，每次轮询都重算一遍。

重置同时会清空 `quota_notified_at`——新周期要能重新发"流量将尽"提醒（见 §10.13）。

### 10.16 节点延迟

`nodes.latency_ms` / `latency_checked_at` 由 `panel:check-latency`（每 5 分钟）写入，
测的是**从面板服务器到节点 `host:port` 的一次 TCP 握手**耗时。

三个刻意的限制：

1. **只做握手，不发 HTTP 请求**：节点上没有 HTTP 端点，而握手已经足以证明"机器活着、
   路径通"。发请求还得在节点上加东西，收益为零。
2. **`latency_ms = null` 且 `latency_checked_at` 有值 = 测过但连不上**，与"从没测过"
   是两回事，后台分开显示。混成一个的话，一个刚加的节点会看起来像坏了。
3. **这是"面板到节点"的延迟**，不是"客户到节点"的。面板在国内、客户在海外时两者
   可能差一个数量级。它只能当健康信号，不能当测速。

探测代价可忽略（一次握手），但**别调更密**：目标是运营者自己的机器，探得太频繁
只会让 IDC 觉得这台机器行为可疑。

### 10.17 数据库备份

`panel:backup`（每天 03:00，`--keep=N` 默认 7）把整库导成
`storage/app/backups/db-<时间>.sql.gz`。

这是**唯一能救"迁移写坏数据"的东西**——更新流程自带的备份只覆盖代码，不含 MySQL。

实现上的四个要点：

1. **流式读取**：`DB::table($table)->cursor()`，绝不 `get()`。一张 `traffic_logs` 就能
   把内存吃干净。
2. **值用 `PDO::quote()` 转义**，标识符用 `$connection->getQueryGrammar()->wrap()`：
   手写拼接在遇到单引号、反斜杠、换行时一定会坏，而且坏得很安静。
3. **跳过 `cache` / `cache_locks` / `sessions`**：可重建，`sessions` 还特别大。
4. **只导数据不导 DDL**：表结构以 `database/migrations` 为准。所以恢复顺序是
   **先建空库 → 再灌数据**；往已经建好表的库里灌会撞 `migrations` 主键——这不是
   备份坏了，`migrations` 表本身也在备份里。

验证方式不是"文件存在"，而是：dump 一份带单引号邮箱、带双引号+反斜杠昵称、带换行
描述、带小数价格的库 → 清空 → 回放 → 逐字段比对一致。

---

## 11. 测试

### 11.1 现状

**432 个用例 / 2062 断言**，在 **SQLite** 上全绿（MySQL 8.0.29 上一轮 181 个用例全绿；此后新增的用例只跑过 SQLite）。

```bash
php artisan test --compact          # 全量
php artisan test --filter=InstallerTest
vendor/bin/phpunit tests/Feature/PanelFlowTest.php
```

| 文件 | 用例 | 覆盖 |
| --- | --- | --- |
| `Feature/PanelFlowTest.php` | 47 | 业务主线：注册、登录、下单、支付、续费、订阅、后台 CRUD、权限、限流、对外口径、免费套餐领取上限、订单二次发放、停用账户吊销会话、控制台套餐名的过期判定、后台用户列表取最新已付订单 |
| `Feature/NodeProvisioningTest.php` | 62 | 生成安装命令（按访问域名生成，不用 `APP_URL`）、令牌过期/复用/不可探测、脚本内容与引号逃逸、内核源默认值不得被单引号包住（`:-'` 负向断言）、下载失败不得伪装成成功、配置临时文件必须是 `*.json`（Xray 按扩展名判格式）、校验失败要打出 xray 原文、**内核缺失时拒绝注册**、agent 每轮带 `X-Kernel-State`、**重启后校验端口真的在听**、`-test`/重启加 timeout、spool 上限、两个 unit 的崩溃循环上限、`--check` 自检模式、`HandlerService` 只在开关打开时出现、payload 带 `incremental` 与 `limits`、只改上限也换 revision、增量路径受开关门控且失败回退、整形规则写在独立表且只打节点端口、HTTPS 守卫排在注册之前、内核镜像源可配、注册建节点、上报 IP 与 `NODE_HOST`、账户下发只含可连接账户、按套餐筛账户、revision 稳定性、ETag/304（304 仍算心跳与内核状态）、心跳、内核状态落库与非法值忽略、内网地址标记、节点页在线态、一键安装免参数、端口自动避让、上报国家改名、令牌自带国家码不被覆盖、非法国家码 |
| `Feature/PanelUpdateTest.php` | 17 | 更新源地址存 settings 且压过 `.env`、后台保存/清空/非法 URL、按保存的地址发请求、新版本判定、同版本不更新、上游 500、`min_php` 太新时拒绝、staging 外归档被拒、sha256 不符、非管理员 403、**版本号来自 `VERSION` 且不含 BOM** |
| `Feature/SettingsTest.php` | 14 | 站点设置：游客/非管理员拦截、五个键回显、保存落库、超长名称与非法配色被拒且不落半份、图标上传（PNG 生效、`.php` 与 SVG 被挡、删除后回落内置）、站点名与配色进共享 props、配色落进 Blade 外壳的 CSS 变量与 `theme-color`、默认 favicon 是内置机翼标 |
| `Feature/MailSettingsTest.php` | 21 | SMTP 保存与回显、密码加密入库、留空不改密码、端口/加密方式校验、`apply()` 只在配好时写 config、注册发信（强制验证关/开两种分支）、未验证不能登录、签名链接验证并登录、签名被改判 403、重发不泄露邮箱是否存在、测试邮件发送与未配置报错、**密码尾部空白在存/读两侧都被 trim**、全空白密码视为未设置、诊断命令对拒绝连接与未配置给出可读结论 |
| `Feature/PasswordResetTest.php` | 11 | 忘记密码页与 `mailConfigured` 提示、未知邮箱回同一句话且不发信、已知邮箱收到重置邮件、有效令牌改密码、重置吊销 remember-me、重置顺带验证未验证账号、无效令牌被拒、令牌不能重放、两次密码不一致、重置页带回 token 与 email |
| `Feature/TicketTest.php` | 13 | 游客跳登录、只能看到自己的工单、建单（含首条消息）、缺标题被拒、越权读/回复别人的工单 404、追问已关闭的工单自动重开、自己关闭、管理员看全部并回复（`is_staff`）、管理员回复不改状态、关闭/重开、非管理员 403 |
| `Feature/TrafficIdempotencyTest.php` | 6 | 同一个 `report_id` 只计一次、不同 id 各自计量、不带 id 仍计量、回执记下实际字节与账户数、同 id 不同 payload 以第一次为准、回执按节点隔离 |
| `Feature/NotificationTest.php` | 14 | 未配 SMTP 时两条命令都空跑、到期提醒只发一次、续费后能重新提醒（拨到新周期末尾才发）、远离到期与停用/已过期账户被跳过、流量 90% 提醒、`traffic_limit = 0` 不提醒、多个掉线节点合成一封邮件、6 小时内不重复告警、健康节点不告警、告警发到配置地址、停用节点不告警 |
| `Feature/RefundAndReferralTest.php` | 11 | 退款进余额并留痕、不能重复退、未支付不能退、退款后不能改回 paid、非管理员 403、退款后不再是当前套餐；邀请返现按比例进余额、同一订单只发一次、比例为 0 不发、自己推荐自己不返、无推荐人不返 |
| `Feature/NodeTrafficCapTest.php` | 7 | 上报累加节点计数器、重放不累加、超限节点不进订阅、超限节点拿到空账户表、未超限仍正常下发、`cap = 0` 不限量、后台展示已用与百分比 |
| `Feature/QuotaPeriodTest.php` | 9 | 下单按套餐写入重置时刻、无周期则清空、续费时重置点跟着叠加上去、到点清零、未到点不动、过期账户不重置、跨多个周期推到未来、重置清空提醒标记、订阅轮询触发重置 |
| `Feature/NodeLatencyTest.php` | 9 | 可达写延迟、连不上仍标记"测过"、停用节点跳过、`--node` 只测一个、`--dry-run` 不写库、后台暴露延迟、探测打的是 NAT 的对外端口、状态列按心跳/内核/握手推导（不再读 `load`）、内核报告过期不被采信 |
| `Feature/BackupTest.php` | 6 | 生成备份文件、dump 含 users 与种子数据、跳过 cache/sessions、`--keep=2` 只留两份、`--dry-run` 不写文件、gzip 压缩 |
| `Feature/TicketMailTest.php` | 5 | 客服回复发信给工单所有者、正文转义且保留换行、未配 SMTP 不发、用户回复不发、邮件炸了也不丢回复 |
| `Unit/NodeLatencyProbeTest.php` | 4 | 成功返回连接器值、失败返回 null、空主机不连接、端口越界不连接 |
| `Feature/InstallerTest.php` | 18 | 安装器校验、指纹、锁、CSRF、版本下限、环境未就绪拒绝提交 |
| `Feature/AdminFormsTest.php` | 14 | 后台改用户不清空未提交字段、搜索通配符与长度、金额上限、`activePlanName` 过期判定 |
| `Feature/InstallerHardeningTest.php` | 14 | 令牌不被陌生人覆盖、可见的 `site_url`、半装识别与重建、打包校验失败即非零退出、发布包排除表、切库后重建缓存驱动 |
| `Feature/TrafficReportTest.php` | 10 | 上报鉴权、累加、跳过未知 uuid、重复 uuid、批量与单值上限、异常粒度 |
| `Feature/AbuseLimitsTest.php` | 6 | 注册/下单/订阅轮询限流、未安装时 API 返回 503、亚字节格式化、订单号碰撞重试 |
| `Feature/PlanNodeAssignmentTest.php` | 7 | 订阅只输出套餐线路、空勾选回落全部、无套餐账户、只挂停用节点、后台勾选与清空、非法 node_id、套餐页可选项 |
| `Feature/ReportingTest.php` | 7 | 30 天曲线按天求和、曲线与合计一致、展示时区分桶、`recorded_on` 时区、空账户、收入曲线按本地日分桶、**图表不得逐行取流量**（只允许聚合查询） |
| `Feature/InstallerResumeTest.php` | 5 | 断点续装的三种分支 |
| `Unit/NodeConfigBuilderTest.php` | 9 | 每个账户一个 client、`stats`/`policy` 编码成对象而非数组、API 只听 127.0.0.1、空账户仍生成合法配置；REALITY 的 `realitySettings`（`serverNames`/`shortIds` 必须是数组）、WebSocket 的 `wsSettings.path`、空账户在三种协议下都合法、`HandlerService` 只在显式要求时出现 |
| `Unit/SingBoxConfigBuilderTest.php` | 7 | sing-box 的三种协议：SS 每账户一个口令且**没有** inbound 级兜底 password、REALITY 的 `tls.reality`（handshake/server_name/私钥/short_id）与 vision flow、WS 的 `transport` 且无 `tls`；`v2ray_api` 统计键 = uuid、只听 127.0.0.1；空账户仍是合法配置；`dest` 不带端口按 443 |
| `Feature/NodeProtocolTest.php` | 10 | 三种协议的订阅 URI（`ss://` 与 `vless://` 的 `pbk`/`sid`/`sni`/`flow`/`path`）、后台建 REALITY 节点且私钥不出现在 props、WebSocket 节点带自己的 path、非法协议被拒、一键安装把协议带进令牌、REALITY 节点必须有 `dest` |
| `Feature/SubscriptionFormatsTest.php` | 18 | Clash / sing-box 两种完整配置、REALITY 的 `reality-opts`、WebSocket 不带 `tls`、名字里含引号与冒号不破坏 YAML、账户不可用时仍返回合法空文档、未知 target 回落默认格式；按 User-Agent 自动给 Clash YAML / sing-box JSON、认不出来的客户端仍拿 Base64、显式 `?target=` 压过 UA、三种格式都带 `Vary: User-Agent` |
| `Feature/RealityDestTest.php` | 11 | 轮换密钥（公钥/私钥/short id 全变且探测结果被清空）、对非 REALITY 节点拒绝轮换、非管理员 403、探测命令写入正常/异常结果、异常时退出码非零、只检查 REALITY 节点、节点页暴露探测结果且不含私钥；结果新鲜时不重探、Shadowsocks 节点永不探、后台「立即检测」写入结果、目标异常时回显 error |
| `Feature/PanelUpdateSafetyTest.php` | 7 | 清单版本与包内 `VERSION` 不一致时拒绝（且不产生备份）、版本一致时能过这一关、包里没有 VERSION 时不比对、并发更新被锁拒绝、无备份时回滚被拒、`latestBackup()` 取最新一份、更新页暴露备份与维护模式状态 |
| `Unit/RealityProbeTest.php` | 6 | TLS 1.3 才算正常、只支持 1.2 判异常、握手失败带原因、每个 serverNames 都要过、无端口默认 443、空目标不发起连接 |
| `Feature/InstallerRecoveryTest.php` | 3 | 半成品库的识别与清理 |
| `Feature/TokenRotationTest.php` | 3 | 节点上报密钥轮换、订阅令牌轮换、不能重置他人令牌 |
| `Unit/FormatTest.php` | 15 | 3 个方法 + 数据提供用例：字节/容量格式化，含整百、整千等边界 |
| `Unit/EnvFileTest.php` | 4 | `.env` 转义（含 `$`、`"`、`\`、换行） |
| `Unit/ExampleTest.php` / `Feature/ExampleTest.php` | 各 1 | 框架自带 |

### 11.2 测试环境的锁

`tests/TestCase.php` 在 `setUp()` 里往 `storage/framework/testing/install.lock`
写一个**带本机指纹**的锁，并把 `panel.install_lock` / `panel.env_path` /
`panel.install_token` 指到 testing 目录。

**不写指纹会导致全部用例被重定向到 `/install`** —— 因为 `isInstalled()`
认不出这个锁是本机的。改 `TestCase` 时别把这行删了。

测试**永不触碰**真实的 `storage/app/install.lock`。

### 11.3 换数据库跑

SQLite 是 `phpunit.xml` 里的默认值。要验证 MySQL：

**Linux / macOS（bash）**

```bash
# MySQL 5.7
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3307 \
DB_DATABASE=aero57f DB_USERNAME=sspanel DB_PASSWORD=sspanel \
vendor/bin/phpunit
```

**Windows（PowerShell）** —— 本项目的主要开发环境是 Windows，
前缀写法要换成 `$env:`，且**必须在同一条命令里**：

```powershell
$env:DB_CONNECTION='mysql'; $env:DB_HOST='127.0.0.1'; $env:DB_PORT='3307'
$env:DB_DATABASE='aero57f'; $env:DB_USERNAME='sspanel'; $env:DB_PASSWORD='sspanel'
& D:\TZZ\tools\php84\php.exe vendor\bin\phpunit
```

> **陷阱**：`pwsh` 工具的每次调用都是**全新的进程**，环境变量不跨调用保留。
> 设完变量后另起一次调用再跑测试，它会悄悄落回 `.env` 里的 SQLite，
> 让你以为测的是 MySQL 其实不是。变量和命令必须写在同一次调用里。

`phpunit.xml` 里的 `<env>` 会被真实环境变量覆盖，所以上面两种写法都有效。
`RefreshDatabase` 会自己建表，库需要预先存在且有权限。

### 11.4 写测试的约定

- 用 `RefreshDatabase` 隔离；删表类用例**必须**用它，否则污染后续用例
- 优先测**行为与失败路径**，不要为了覆盖率造用例
- 权限边界一定要有对应用例（非管理员 403、不能付别人的单、不能删自己）
- 断言"数据不造假"这类约束时，直接断言 props 里的数值，不要断言 HTML
- **同一测试里多次请求要清 guard 缓存**：`$this->app['auth']->forgetGuards()`。
  一个测试内的多个请求共享同一个应用实例，`SessionGuard` 会把第一次解析出的 User
  缓存在内存里；不清理的话，"在库里停用账户 → 下一个请求应该被踢"这种用例会
  假通过（拿到的还是旧的 active 实例）。真实请求是独立进程，不会有这个缓存。
- **证明测试能抓住缺陷**：修完一处后，把修复临时改回去（或用 `edit` 把重试次数改成 1），
  确认对应用例确实变红，再改回来。只跑一遍绿是不够的 —— 断言写松了照样绿。
  改回来务必用 `edit` 而不是 `Get-Content | Set-Content`：后者在 Windows PowerShell 下
  按 ANSI 读写，会把文件里的中文写坏（本项目真的发生过）。
- **并发在 SQLite 上测不了**：`lockForUpdate()` 是空操作。能测的是"读的是库里的当前值
  而不是调用方手里的陈旧模型"，真正的并发行为要在 MySQL 上验证。
- **在用例里做 DDL（`Schema::drop` / `create`）必须自己收尾**：MySQL 的 DDL 会隐式提交，
  `RefreshDatabase` 的事务包不住它，框架发现 PDO 不在事务里就会把"已迁移"标记清掉，
  下一个用例于是重跑 `migrate:fresh`，撞上上一个用例留下的表。
  `InstallerHardeningTest` 里删 `migrations` 的那个用例就是按这个套路先快照、`finally` 里还原。
  这个坑只在 MySQL 上出现，SQLite 的 DDL 是事务性的，本地全绿也说明不了问题。
- 时间相关的用例用 `$this->travelTo()` 固定时刻，不要依赖真实时钟。
- **测试绝不能产生真实的破坏性副作用**。这条是血换来的：`PanelUpdateSafetyTest` 里
  有一条用例只断言"报错文案里没有某句话"，于是 `apply()` 没在拒绝处停下，一路跑到
  覆盖阶段，把测试 zip 里的 `artisan`（只有一行 `<?php`）和空 `app/Console/Kernel.php`
  写进了工作区，还被提交带了上去。

  两条硬规矩：
  1. 任何会写工作区的用例，必须让被测代码在**校验阶段**就失败（用错误的 sha256、
     暂存目录外的路径等），并断言"没有产生备份 / 没有写文件"。
  2. 生产代码里对这类操作加兜底：`PanelUpdater::apply()` 在覆盖前会
     `if (app()->runningUnitTests()) throw …`。宁可让那条用例变红，也不能让它把仓库写成
     发布包的内容。

---

## 12. 打包发布

```bash
php artisan panel:package                    # 不含 vendor
php artisan panel:package --with-vendor      # 含 vendor，目标机无需 Composer
php artisan panel:package --dev              # 连测试文件一起打
php artisan panel:package --output=/tmp/x.zip
```

产物落在 `release/`，约 **9 MB / 6900 个文件**（含生产 `vendor`）。

> 正式发版走 CI，用的是同一条命令（`--with-vendor --output=release/aero-panel-<版本>.zip`），
> 见 §10.7。本地打包仍然用于「改完安装器/前端后立刻解压实测」。
> `release/`、`updates-site/`、`.github/` 都不进发布包（`config/panel.php` 的 `release.exclude`）。

### 12.1 `--with-vendor` 只打生产依赖

`--with-vendor` 不会直接拷贝本机 `vendor` —— 它会在临时目录里用
`composer install --no-dev --no-scripts` 重新装一份，再打进包里。
找不到 composer 时退回拷贝本地 `vendor`，但会打印警告。

这不是为了省体积（虽然确实从 18 MB 降到 9 MB），而是因为**开发依赖会让线上 500**：

> **曾经的实例**：`laravel/boost` 的 `BoostServiceProvider` 是自动发现的，它调用
> `AgentDetector`，后者用没有 `@` 的 `file_exists('/opt/.devin')` 探测系统路径。
> 在 `open_basedir` 下这句话就是致命错误 —— 而且是在**每一个请求**的启动阶段。
>
> 该包已从 `require-dev` 里移除（见 §13.5），但**规则不变**：发布包只装生产依赖，
> 因为下一个"会自动发现、会在启动时探测系统路径"的开发依赖照样会踩同一个坑。

`PackageRelease::FORBIDDEN_VENDOR_PATHS` 列出这些包，`verifyArchive()`
打包后会逐个检查，**命中即判定打包失败**（`error()` + `return self::FAILURE`，
不再只是 warning —— 一条警告很容易在滚动的输出里被忽略）：

```
vendor/laravel/boost        vendor/laravel/agent-detector
vendor/phpunit              vendor/laravel/pint
vendor/fakerphp             vendor/mockery
vendor/nunomaduro/collision
```

`vendor/laravel/boost` 已经不在依赖里了，但它仍留在禁用清单上：这份清单是**防回归**
的，不是"当前装了什么的镜像"。

> `nunomaduro/termwind` **不能**排除：它是框架自己的生产依赖。
> 所以规则精确到 `nunomaduro/collision`，不是整个 `nunomaduro`。

**校验失败必须让命令失败。** `verifyArchive()` 返回 `bool`，`handle()` 在它为 `false` 时
返回非零退出码，且"归档已生成"这句成功文案只在校验通过后才打印 —— 以前缺
`vendor/autoload.php` 也照样打印成功、`exit 0`，运维上传后才发现装不了。

`vendor/autoload.php` 只在 `--with-vendor` 时算关键文件（`verifyArchive($path, $expectsVendor)`），
否则"不带 vendor、由目标机自己 composer install"这种文档里写明的模式会永远失败。

**排除规则**在 `config/panel.php` 的 `release.exclude`，其中这几条是安全底线，
不要删：

```
.env                          带的是本机数据库密码
.env.backup
database/database.sqlite      开发机的 SQLite 库：演示账户、密码哈希、会话记录
.phpunit.result.cache         测试缓存，曾漏进包里
storage/app/install.lock      会让目标机 /install 直接 404
storage/app/installer.token
storage/framework/testing     测试锁
storage/logs/*
bootstrap/cache/*.php         陈旧缓存会让新 .env 不生效
```

**只给开发用的东西也不该进包**（不是安全问题，是噪音与体积）：

```
.mcp.json  boost.json  AGENTS.md  CLAUDE.md      AI/工具链配置
docs/  deploy/                                  面向仓库读者，不是运行时依赖
start.ps1  phpunit.xml
```

刻意**保留**的：`install.sh`（README 把它作为命令行安装路径）、`public/build`、
`vendor`、`resources`、`routes`、`.env.example`。

> `--dev` 对 `tests/` 与 `phpunit.xml` 优先于排除表 —— 所以把 `phpunit.xml` 写进
> `release.exclude` 不会让 `--dev` 打不出测试文件。

打包器用 `Finder::ignoreDotFiles(false)`，否则 `.env.example` 会被漏掉 ——
安装器要靠它做 `.env` 模板。

**改完安装器/前端后必须重新打包并解压实测**，因为发布包里缺文件的问题在
源码目录里永远复现不出来。

### 12.2 环境变量速查（本地开发）

`phpunit.xml` 覆盖测试；`.env` 管本地；安装器**只写**下面这些键：

```
APP_NAME APP_ENV APP_KEY APP_DEBUG APP_URL APP_LOCALE LOG_LEVEL
DB_CONNECTION DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD
SESSION_DRIVER CACHE_STORE QUEUE_CONNECTION
```

其余键从 `.env.example` 原样保留。`EnvFile::render()` 只覆盖它认识的键，
并会补齐模板里没有的键。

### 12.3 命令速查

`php artisan list panel` 能列全。九个命令，四个需要 cron（见 §10.13）：

| 命令 | 做什么 | `--dry-run` | 需要 cron |
| --- | --- | --- | --- |
| `panel:package` | 打发布包（`--with-vendor` 只装生产依赖） | — | 否（发版时用） |
| `panel:lock-installer` / `panel:unlock-installer` | 关掉 / 恢复 `/install` | — | 否 |
| `panel:mail-test` | 逐步检查 SMTP（`--check-only` 不发信），见 §10.10 | — | 否（排查用） |
| `panel:check-reality` | 探 REALITY 伪装目标（会写库，无 `--dry-run`） | — | **否**（搭在节点心跳上） |
| `panel:check-latency` | 测面板→节点 TCP 延迟 | 有 | 是（每 5 分钟） |
| `panel:notify-expiring` | 到期 / 流量提醒 | 有 | 是（每天 09:00） |
| `panel:alert-offline` | 掉线汇总告警 | 有 | 是（每 15 分钟） |
| `panel:backup` | 导出数据库 `.sql.gz` | 有 | 是（每天 03:00） |

四个 `--dry-run` 的共同约定：**只统计、不写库、不发信**。上生产前先干跑一遍，
把阈值调对了再开。

### 12.4 主分支 CI

`.github/workflows/ci.yml`，推 `main` 触发（tag 走 `release.yml`，见 §10.7）：

```
git clone（不是 actions/checkout，仓库是 SHA-256 对象格式）
  → PHP 8.4 + Node 22
  → composer install → cp .env.example .env → key:generate
  → npm ci && npm run build
  → php artisan test --compact
  → 检查 public/build 完整性
```

**最后一步踩过一次坑**：第一版写的是"构建完 `git status public/build` 有没有变化"，
想挡住"改了 `.vue` 忘了 rebuild"。结果第一次跑就红了——Windows 和 Linux 上 Vite
的产物哈希不一样（模块 id 里带路径分隔符），逐字节比较在跨平台仓库里**必然误报**。

现在检查的是真正会炸的事故：**清单引用的文件是否存在**。清单指向不存在的文件会让
每个页面 500，而且这个判断不依赖平台。

---

## 13. 开发约定与真实踩过的坑

### 13.1 代码风格

```bash
vendor/bin/pint --format agent
```

- 控制结构**一律**带花括号，单行也要
- 方法必须有返回类型和参数类型
- 构造器用属性提升；没有依赖就不要写空构造器
- 优先 PHPDoc 而不是行内注释；行内注释只留给"为什么"

### 13.2 数据不造假的实现方式

`SiteStats::summary()` 是唯一的对外数字来源。要加一个新指标：

1. 加进 `SiteStats::summary()`，从数据库算
2. 在 `Home.vue` / `Login.vue` 的 props 里消费
3. 补一条"数据变则页面变"的测试

不要在前端写默认值兜底（`props.stats.total_users || 18432` 这种），
`|| 0` 才是对的。

### 13.3 已经踩过的坑

| 现象 | 原因 | 正确做法 |
| --- | --- | --- |
| `artisan serve` 在安装时"崩溃" | 安装器改 `.env`，serve 检测到变更自动重启 | 正常。测安装器用 `php -S 127.0.0.1:8057 -t public public/index.php` |
| 启动的服务连到了错误的库 | 环境变量**不跨 shell 调用**保留，落到 `.env` | 直接改 `.env`，或用 `-d` / 前缀同一条命令 |
| PowerShell 写的 JSON 解析失败 | `Set-Content -Encoding UTF8` 加 BOM | 用 `[IO.File]::WriteAllText(..., UTF8Encoding($false))`；代码侧已容忍 BOM |
| 5.7 上 `SET SESSION innodb_large_prefix` 报 1229 | 这是 GLOBAL 变量 | `SET GLOBAL`，或写进 `my.ini` |
| 5.7 上迁移报 1071 索引过长 | 767 vs 3072 字节 | 见 §2.4 |
| 全新上传的站点 `/install` 404 | 目录里带着开发机的 `install.lock` | 删掉它；已加指纹机制防止复发 |
| 安装超时后无法重试 | 半成品 schema | `hasPartialSchema()` 已自动清理，见 §7.4 |
| 安装报 `is_readable(): open_basedir restriction in effect` | 探测 `/etc/machine-id` 没加 `@` | 见 §7.3；任何出站探测都要 `@` |
| 线上每个请求都 `file_exists(): open_basedir` | 发布包带进了 `laravel/boost` | 用 `panel:package --with-vendor` 重打，见 §12.1 |
| 前端改了线上没变 | 忘了 `npm run build` | 构建产物是提交进仓库的 |
| `pint --dirty` 失败 | 没有 git 仓库时无 `--dirty` 语义 | 用 `vendor/bin/pint --format agent` |
| 打包时找不到 composer | `composer` 不在 PATH | 设 `COMPOSER_BINARY` 指向 `composer.phar` |
| 后台「节点」页整页空白，控制台无报错弹窗 | 上报面板的 `<tr v-if="reportingId === node.id">` 是 `v-for` 那一行的**兄弟**节点，`node` 越出作用域，首次渲染即 `TypeError`，组件整棵渲染失败 | 同一节点的多行必须用 `<template v-for="node in nodes" :key="node.id">` 包起来；改完用 `node -e` 跑一遍 `@vue/compiler-sfc` 的 `prefixIdentifiers` 编译，检查是否还有 `_ctx.<循环变量>` |
| 控制台显示"已用 46 GB / 共 2 GB，剩余 154 GB" | `Format::bytes()` 无条件 `rtrim(..., '0')`，把 100 GB 的整数位也啃掉了（`"100"` → `"1"`） | 只在小数位存在时才 trim；`Unit/FormatTest` 覆盖整百/整千 |
| 未登录也能打出 500：`email[]=x` | `(string) $request->input('email')` 对数组抛 `Array to string conversion`，且崩在限流计数之前 | 取键前 `is_string()` 判断；后台搜索的 `q` 是同一类坑 |
| 免费套餐能无限领 | 免费套餐建单即发货，但没有"每账户一次"约束：每次领都把 `traffic_used` 归零、把周期往后叠 | 事务内先 `lockForUpdate()` 锁账户，再查同套餐是否已有 paid 单 |
| 后台把订单改回 `pending` 再改 `paid`，周期发了两次 | 用 `status` 判断"是否已发货"，而回退会把 `paid_at` 抹掉 | 用 `starts_at !== null` 作为"已发货"标记，且不再清空 `paid_at` |
| 并发两笔订单只加了一个周期 | 发货读的是调用方手里的**陈旧** User 模型 | `PlanActivation::activate()` 在事务内 `lockForUpdate()` 重读，见 §6.5 |
| 30 天曲线比"合计"少一大截 | `keyBy(recorded_on)` 只留当天最后一条 | 按日 `groupBy` 求和，见 §5.4 |
| 本地 00:00–08:00 的"今日流量"是昨天的 | 日/月分桶用了 UTC | 分桶用 `config('app.display_timezone')`，存储仍 UTC，见 §5.4 |
| 发布包缺 `vendor/autoload.php` 但命令 `exit 0` | `verifyArchive()` 只 `warn()` | 校验失败要 `return self::FAILURE`，见 §12.1 |
| 陌生人打开一次 `/install` 就让运维的表单失效 | 每次渲染都重铸令牌 | 已存在非空令牌就原样返回，见 §7.1 |
| 节点装好但每个账户都报 0 流量 | Xray 配置里 `"stats": {}` 写成 `[]`、`policy.levels` 的 `"0"` 变成数组 | PHP 里用 `(object)` 转换，`Unit/NodeConfigBuilderTest` 断言编码后的文本，见 §10.4 |
| 节点脚本里 `apt-get` 卡住、后面的命令全没跑 | 脚本本身是从 stdin 喂进来的（`curl … \| bash`），交互式 apt 把剩余脚本吃掉了 | 所有包管理调用都 `< /dev/null`，见 §10.3 |
| 节点安装卡在「安装 Xray…」，两条 `curl: (3) URL rejected: Port number was not a decimal number between 0 and 65535` | 默认值写成 `${XRAY_RELEASE_API:-'https://…'}`，而**双引号里那对单引号是字面字符**，curl 收到的是 `'https://…'`（带引号），`'https` 被当协议、后半截被当非法端口 | 默认值先落进 `XRAY_*_DEFAULT` 再 `"${VAR:-$DEFAULT}"`；`NodeProvisioningTest` 里有 `:-'` 的负向断言守着 |
| 下载不到官方安装脚本，却报「无法确定 Xray 版本」 | `bash -c "$(curl …)"`：curl 失败时命令替换是空串，而 `bash -c ""` **返回 0**，于是失败被当成成功、回退分支也不触发 | 落盘 → 判 `[ -s "$script" ]` → `bash "$script" @ install < /dev/null`，见 §10.3 |
| Clash Verge 导入订阅报 `invalid type: string "dmxIc3M6Ly8…", expected a YAML mapping` | 客户端导入远程订阅时**不带** `?target=clash`，面板按默认给了 Base64 的 URI 列表，客户端却按 YAML 解析 | 订阅接口按 User-Agent 协商格式（clash/mihomo/stash → YAML，sing-box/SFA… → JSON），并加 `Vary: User-Agent`，见 §10.1 |
| 节点「在线」但 443 没监听、延迟永远测不了、客户端全超时；`journalctl -u aero-node` 每 64 秒一句「新配置未通过校验」 | agent 把新配置写成 `config.json.new`，而 **Xray 按扩展名判格式**，`.new` 认不出来 → `-test` 必然失败 → `config.json` 永远不出现 → Xray 从未启动 | 临时文件用 `${XRAY_CONFIG%.json}.new.json`；校验失败时把 xray 的 stderr 末 3 行打进日志，见 §10.4 |
| NAT 后面的节点：客户端全部超时、面板延迟测不了、订阅里的端口连不上 | `port` 同时被当成"监听端口"和"客户端要连的端口"，而 NAT 的外网端口由服务商指定（外网 30001 → 内网 8443） | 新增 `nodes.public_port`，订阅与延迟探测走 `Node::publicPort()`，inbound 仍用 `port`，见 §10.1 |
| 后台显示节点「健康」「在线」，客户端却全部超时、延迟永远测不了 | 「状态」列读的是人工 `load`（默认 0 → 永远"健康"），「在线」只说明 agent 还在轮询；内核崩了、配置没写下去时两者都正常 | 状态列改按心跳 / 内核 / 握手推导（`Node::status()`），agent 每轮上报 `X-Kernel-State`，见 §10.4 |
| `aero-node` 一起来就退出，日志里只有一句 `unbound variable` | agent 直接 `.` 一个不存在的 `agent.env`，`set -u` 在第一次用到 `$REPORT_TOKEN` 时报错，看不出是"没装完"还是"配置被删了" | 先判文件可读、再逐键校验，缺什么报什么，见 §10.4 的稳定性措施 |
| 进程在跑、`is-active` 正常，443 却没人监听 | agent 只查 `is-active`，而配置写坏/端口被占时进程能"活着" | 重启后用 `ss -lntH "sport = :<port>"` 校验端口，查不了时不判坏，见 §10.4 |
| 安装命令执行后报「令牌无效」，但后台显示还有 55 分钟 | 注册成功返回 **201**，脚本只匹配了 200 | `case "$CODE" in 200\|201)`，见 §10.3 |
| 节点上报偶发丢一段用量 | `statsquery -reset` 先清零再 POST，POST 失败即永久丢失 | 先落 TSV 缓冲（`spool.tsv`），POST 成功才清空，见 §10.3 |
| 发布包安装到最后一步报 `Database file at path […/database.sqlite] does not exist` | `AppServiceProvider::boot()` 里的 `RateLimiter::for()` 会解析 cache manager，构造 database 缓存驱动时默认连接还是 sqlite 兜底；安装器随后切到 MySQL，这个驱动仍绑着 sqlite，`Setting::put()` 的 `Cache::forget()` 就打到了不存在的 SQLite 文件 | `configureDatabase()` 把 `cache.stores.database.connection` 钉成 mysql 并 `Cache::forgetDriver('database')`。**源码目录里 `database.sqlite` 存在，这条 delete 会"成功"打在错的库上，所以永远复现不出来**——只有解压发布包实测才暴露 |
| CI 上所有 Inertia 断言报 `page component file [Home] does not exist` | Inertia 包默认找 `resources/js/pages`（**小写**），项目目录是 `Pages`。Windows 文件系统大小写不敏感所以本地全绿，Linux（CI 与生产）一个都找不到 | 加 `config/inertia.php` 显式写 `resource_path('js/Pages')`。**这是跨平台 bug，不是 CI 配置问题** |
| `VERSION` 明明是 `1.0.1`，测试却说版本号不合法 | `Out-File -Encoding utf8` 在 Windows PowerShell 下写的是**带 BOM** 的 UTF-8，读出来是 `"\u{FEFF}1.0.1"`，`version_compare()` 直接判非法 | 写文件用 `[IO.File]::WriteAllText(..., UTF8Encoding($false))`；读取端已 strip BOM，`PanelUpdateTest` 有断言守着 |
| 慢网络下更新必然失败（下载到一半超时） | `download()` 沿用了 `check()` 的 8 秒 timeout，而 Guzzle 的 timeout 是**整个传输**的上限 | 拆成 `connectTimeout(15)` + `panel.update.download_timeout`（默认 600 秒），见 §10.6 |
| Actions 第一步 `actions/checkout` 失败、日志还看不到 | 这个仓库是 **SHA-256 对象格式**，checkout 不支持；Actions 日志接口要求 admin | 用 runner 自带的 `git clone` + `git checkout <ref>`，见 §10.7 |
| deploy job 2 秒失败、0 个 step、没分配 runner | `github-pages` 环境的部署策略只允许默认分支，而发版是从 tag 触发的 | 给环境加一条 `v*` tag 的部署策略，见 §10.7 |
| deploy 报 `No artifacts named "github-pages" were found` | 在同一个 job 里先上传 Pages artifact 再部署，artifact 还没对 deployment API 可见 | artifact 在 build 上传、deploy 独立 job 部署，见 §10.7 |
| 更新站历史每次只剩最新一版 | `_site` 里没带 `releases.json`，构建前那一步 `curl` 拿到 404，于是从空数组开始 | 组装 `_site` 时一起带上 `releases.json`，见 §10.7 |
| 改了 workflow 重跑，行为却没变 | `gh run rerun` 用的是**原始 commit 里的**工作流文件 | 必须产生新 run（新 commit + 重新打 tag） |
| CI 第一次跑就红在 `public/build` 检查上 | 检查写的是"构建后 `git status` 有没有变化"，而 Windows 与 Linux 的 Vite 产物哈希不同（模块 id 带路径分隔符），逐字节比较在跨平台仓库里**必然误报** | 改成检查"清单引用的文件是否存在"，见 §12.4 |
| 一条测试把仓库里的 `artisan` 写成了 `<?php` | 那条用例只断言"报错里没有某句话"，`apply()` 没在拒绝处停下，一路跑到覆盖阶段，把测试 zip 的内容盖进了工作区 | 用例必须在校验阶段就失败（用错误的 sha256 兜住）；`apply()` 里加了"测试环境拒绝执行真实覆盖"的兜底，见 §11.4 |
| 断言"最后一条工单回复"拿到的是第一条 | `Ticket::messages()` 关系自带 `orderBy('id')`，再叠 `latest('id')` 就是两条互相矛盾的排序，先写的生效 | 直接查表 `TicketMessage::where(...)->orderByDesc('id')->first()` |
| `Mail::fake()` 之后 `assertSent` 断言不到测试邮件 | `SettingController::testMail()` 用的是 `Mail::raw()`，而 `MailFake::raw()` 是**记录不了任何东西的空实现** | 换成内存 transport（`Mail::extend('smtp', …)` + `ArrayTransport`）断言真实收件人，见 `MailSettingsTest` |
| 节点轮询的测试会真的去连外网 | 伪装目标探测挂在心跳上、用 `defer()` 在响应后执行，而测试框架会跑 terminate | `defer()` 外层加 `app()->runningUnitTests()` 判断，见 §10.9 |
| 备份的跳过名单在 MySQL 上不生效 | `Schema::getTableListing()` 默认返回 `db.users` 这种带库名的形式，跟 `cache` / `sessions` 比不相等 | 传 `(null, false)` 只要裸表名，见 §10.17 |

### 13.4 不要做的事

- ❌ 在首页/登录页写死数字
- ❌ 改已提交的迁移文件（用新迁移）
- ❌ 在安装器路径上依赖 session / Cookie / 数据库 / Blade 继承
- ❌ 对项目目录之外的路径做**未加 `@`** 的文件探测（open_basedir 会 500）
- ❌ 删 `release.exclude` 里的 `.env` / `database.sqlite` / `install.lock` 条目
- ❌ 新增数据表却忘了更新 `APPLICATION_TABLES`（以及 `hasPartialSchema()` 里的迁移名）
- ❌ 只改源码不重新打发布包就交付
- ❌ 改 `config('app.timezone')`（会把库里所有时间戳整体平移，见 §5.4）
- ❌ 在"读-判断-写"的路径上不加事务/行锁，或把锁顺序写成「用户 → 订单」（见 §6.5）
- ❌ 用 `status` 判断订单是否已发货（用 `starts_at`，见 §6.2）
- ❌ 对 `$request->input()` 直接 `(string)` 强转（可能是数组，见 §6.4）
- ❌ 新增会写数据的路由却不给限流（见 §6.4）
- ❌ 把运营输入直接拼进 `curl … | bash` 的脚本而不先删引号（见 §10.3）
- ❌ 在节点端（bash）里实现配置逻辑：配置由 `NodeConfigBuilder` 生成，agent 只搬运
- ❌ 依赖 Windows 的大小写宽容：`resources/js/Pages` 在 Linux 上是**敏感**的（见 §13.3）
- ❌ 让 `VERSION` 带上 BOM，或用 `Out-File -Encoding utf8` 写它（见 §10.6）
- ❌ 下载更新包沿用 `check()` 的 8 秒超时（见 §10.6）
- ❌ 在同一个 job 里上传 Pages artifact 又立刻部署（见 §10.7）
- ❌ 重新安装 / 升级 Laravel Boost（见 §13.5）

### 13.5 工具链：Boost 已移除

`laravel/boost` 曾经是 `require-dev` 里的依赖，它生成的东西一度是本仓库最大的 AI 误导源：

| 产物 | 问题 |
| --- | --- |
| `AGENTS.md` | Boost 的**引导占位文件**，要求任何 agent 在做任何事之前先 `composer require laravel/boost --dev` + `php artisan boost:install`——而 Boost 早就装了。照做等于在任务中途重写 `CLAUDE.md`、重建 `.claude/skills` |
| `.claude/skills/deploying-to-cloud/` | 本项目部署在宝塔 + GitHub Pages，从没用过 Laravel Cloud |
| `.claude/skills/infer-conventions/` | 依赖不存在的 `.ai/rules/` 与没接的 `record-rule` MCP 工具 |

**决定：把 Boost 从依赖里去掉**，`AGENTS.md` / `boost.json` / `.mcp.json` 一并删除，
`CLAUDE.md` 与剩下的 4 个 skill 改为**手工维护**。

现在的状态：

- `composer.json` 的 `require-dev` 没有 `laravel/boost`，`php artisan boost:*` 不存在
- **没有 Boost MCP 工具**（`search-docs` / `database-query` 等）。要查包版本用
  `composer show`，查表结构用 `php artisan db:table`，都写在 `CLAUDE.md` 开头的对照表里
- `PackageRelease::FORBIDDEN_VENDOR_PATHS` **仍然**包含 `vendor/laravel/boost`：
  那份清单是防回归用的，不是"当前依赖的镜像"

**不要做的事**：不要因为看到某个 skill 提到 `search-docs` 就去装 Boost；不要把
`.ai/rules/` 目录创建出来（那是 Boost 的可选功能，本仓库不用）。

---

## 14. 已知边界

诚实记录，避免误以为已支持：

| 项目 | 状态 |
| --- | --- |
| 支付 | **模拟**。点确认即置为已支付并发流量，未接任何网关 |
| 工单 | 已接入（用户端 + 后台）。客服回复会**发邮件给用户**；用户追问不通知客服。**没有**附件、客服分配、未读标记 |
| 密码找回 | 已接入（`Password` broker + 自己的中文邮件）；**没有**"当前密码确认"式的自助改密页面，改密码只能走邮件链接或后台改 |
| 邮件发送 | 同步发送，**没有队列重试**（`jobs` 表空转）。SMTP 挂掉就是这一封没发出去，用户得自己重发 |
| 节点延迟探测 | 已接入：`panel:check-latency` 每 5 分钟测一次「面板→节点」的 TCP 握手耗时，写 `nodes.latency_ms` / `latency_checked_at`（见 §10.16）。**没有** CPU / 连接数采集；`nodes.load` 仍是人工/外部写入的负载值 |
| 流量自动重置 | 已接入：按 `plans.quota_reset_days` 每 N 天恢复一次配额（0 = 不恢复），懒触发在订阅轮询与控制台，不需要 cron，见 §10.15 |
| 邀请奖励 | 已接入：被邀请人付款成功后，邀请人按订单金额的 `referral_percent` 返现到余额（0 = 关闭，在后台站点设置里改）。**不回收**：订单退款时不扣回已发的奖励 |
| 退单 / 退款 | 已接入：退到**余额**（没有真实网关），订单标记 `refunded` 并留 `refunded_at` / `refund_amount`。**不回收**已发出的周期与配额，要停服得手动停用账户 |
| MariaDB | 代码对 MariaDB 走"版本一律放行"分支，**但未实测** |
| PHP 8.5 | 未测试。已验证 8.4.13 |
| 多语言 | 界面固定中文，`APP_LOCALE=zh_CN`；未做 i18n 抽取 |
| 队列 | 表已建、`QUEUE_CONNECTION=database`，但**没有 Job 类** |
| 上报幂等 | 已实现：带 `report_id` 的重放不会重复计量，回执保留 7 天。老 agent 不带 id 时没有保护 |
| 上报的身份 | 节点密钥是共享 bearer token，**不区分**"哪个节点上报的"；节点被删后旧密钥立即失效 |
| 订阅令牌 | 可轮换，但**不能设置有效期**；`secret`（SS 密码）没有单独的轮换入口 |
| 纯账号维度限流 | **没有**。登录/注册的两个桶都含 IP，因此不存在"锁死某个账号"的攻击面，也意味着单一 IP 的分布式猜测只能被 IP 桶挡住 |
| 时区 | 存储 UTC、分桶用展示时区；切换前写入的 `recorded_on` 是 UTC 日期，历史有一天错位（见 §5.4） |
| SQLite 上的 `LIKE` 转义 | 后台搜索用 `\%` / `\_`，MySQL 语义正确；SQLite 无 `ESCAPE` 子句时 `\` 是普通字符，所以本地测"搜索 `%`"会偏严（生产是 MySQL，不受影响） |
| 发布包体积 | 约 9 MB，整包替换，没有增量更新 |
| 节点端操作系统 | **只支持 Linux + systemd**（apt / dnf / yum）。Alpine、无 systemd 的容器、Windows 都不支持 |
| 节点端内核 | **只有 Xray**。ss-libev / ss-rust 没有按用户统计，装上也报不出用量 |
| 节点端加密方式 | **仅 Shadowsocks 用到**。面板用 `users.secret`（32 位随机串）当密码，所以 **`2022-blake3-*` 系列会起不来**（Xray 要求 base64 密钥）。可用：`aes-256-gcm` / `aes-128-gcm` / `chacha20-ietf-poly1305` |
| 节点端协议 | `shadowsocks` / `vless-reality` / `vless-ws`，按节点选。**REALITY 与 WebSocket 都没有 UDP**，需要 UDP 的客户仍要走 Shadowsocks 节点 |
| REALITY 伪装目标 | 由运营者选，面板只给一个默认 `www.microsoft.com:443`。探测搭在节点心跳上（响应后 `defer`，每节点 6 小时一次），**不需要 cron**；但节点离线时不会被探，只能靠后台「立即检测」补。它**只告诉你坏了，不会自动换目标** |
| REALITY 端口 | 默认 443 且需独占。安装脚本只**警告**端口被占，不阻断；装完发现 Xray 起不来要靠 `journalctl -u xray` |
| REALITY 密钥轮换 | 后台有一键轮换，但**代价是整个节点的客户端都要重新导入订阅**；没有"双密钥过渡"机制（旧 `pbk` 不会在一段时间内继续可用） |
| 订阅格式 | Base64 URI 列表 / Clash YAML / sing-box JSON 三种。**没有** v2rayN 的 base64+`#remarks` 方言变体，也没有按套餐拆分多订阅 |
| 节点重载 | 变更时 `systemctl restart xray`，有 1 秒级中断；没有走 `xray api` 热增删用户。重启后会校验 `is-active`，没起来就回滚上一份配置 |
| 节点自报地址 | 取请求 IP，容器/NAT/CDN 后面可能上报私网地址；用 `NODE_HOST=…` 覆盖，后台会给内网地址打标记 |
| 节点端外网依赖 | 安装脚本要能访问 Xray 的下载源。GitHub 不通时用 `PANEL_XRAY_*`（见 `.env.example`）指向镜像，或用 `XRAY_VERSION` + `XRAY_DOWNLOAD_BASE` 环境变量覆盖 |
| 节点健康 | `last_seen_at` 心跳 + **掉线邮件告警**（`panel:alert-offline`）+ **TCP 延迟**（`panel:check-latency`，见 §10.16）。**没有** CPU / 连接数采集，也没有"节点负载过高"告警；延迟是"面板到节点"的，不是"客户到节点"的 |
| 内核 | `xray` / `singbox` 可选（`nodes.kernel`）。sing-box 节点**能跑但不计量**：它的 `v2ray_api` 是 gRPC，bash agent 读不了，需要 `aero-node-stats` 助手。sing-box 也不支持运行时增删用户（没有 HandlerService） |
| 套餐权益 | `device_limit` / `speed_limit_mbps` 仍是**只展示**：套餐级的差异化限速没有实现。节点侧现在支持**按源 IP** 的连接数/带宽上限（`panel.node.limit_connections` / `limit_mbps`，opt-in），那是对"设备数/限速"的近似，且全节点统一——一个用户在 3 台设备上就有 3 份额度。按账号的精确整形要在内核里做令牌桶 |
| 节点删除 | 删掉节点行后，agent 会收到 401/403；**连续 5 次（约 5 分钟）后自停并禁用自己**，不用再手动 `systemctl disable`。想彻底清理仍需上机删 `/etc/aero-node` |
| 一台机器多节点 | **不支持**：`/etc/aero-node`、`aero-node.service`、Xray 的 10085 端口都是单实例的 |
| 更新的回滚 | 后台有「回滚到上一版」（用最近一份备份），但**只回代码**：数据库结构不回退，新版本新增的文件也不会被删 |
| 更新的完整性 | 只校验 **SHA-256**（清单里给）。没有签名验证，所以更新源被拿下就等于能推任意代码——更新源必须是你自己的机器 |
| 更新的删除 | 覆盖是"只增不减"：新版本删掉的文件不会被清理，残留文件通常无害，但不要指望更新后目录和发布包完全一致 |
| 更新期间的可用性 | 覆盖与迁移期间进维护模式（访客看到 503）。**请求被强杀时可能卡在维护模式**，后台有横幅提示，修复靠 `php artisan up` |
| 更新的并发 | 已用 `Cache::lock` 串行化，第二个更新会被拒绝。锁依赖缓存驱动——`array` 驱动只在单进程内有效 |
| 更新站 | 是仓库里的独立目录 `updates-site/`，**不随面板发布包一起发**（面板是客户端，不需要它）。当前托管在 GitHub Pages（自定义域名），仓库一变公开，包也随即可被任何人下载 |
| 更新站的托管 | 绑在 GitHub 上：仓库/账号出问题，更新链就断。想摆脱这一点就把 `updates-site/` 整个目录传到自己的静态主机，只改后台里填的地址 |
| 仓库对象格式 | 当前仓库是 **SHA-256**（非默认），`actions/checkout` 不支持，工作流用 `git clone` 绕开。老版本 git（< 2.29）克隆不了这个仓库 |
| 版本号入口 | 只有 tag 一个入口：手动改 `VERSION` 会被工作流覆盖，改 `config/panel.php` 的默认值也没用（它以 `VERSION` 为准） |
| 更新站的历史 | `releases.json` 由每次构建从**线上站点**取回后合并。站点被清空或换域名，历史就从头开始 |
| 节点国家识别 | 靠节点自己 `curl ipinfo.io/country`（3 秒超时）。内网机或屏蔽了该域名的机器会保持 `XX`，需要手工改 |

未做的事不要写成"已支持"。目前真正的空缺，建议补齐顺序：
**真实支付网关 → 队列消费者 → 节点端限速 / 限设备 → MariaDB 实测**。
（节点延迟、配额周期、工单 UI、退款与邀请返现都已接入，见上表对应行。）

---

## 15. 相关文件索引

| 想改什么 | 去哪个文件 |
| --- | --- |
| 首页展示内容 | `app/Http/Controllers/HomeController.php` + `resources/js/Pages/Home.vue` |
| 对外数字口径 | `app/Support/SiteStats.php` |
| 套餐/下单/支付 | `app/Http/Controllers/PlanController.php` |
| 订单发货（权益与周期） | `app/Services/PlanActivation.php` |
| 订单状态机（后台改单） | `app/Http/Controllers/Admin/OrderController.php` |
| 订阅链接生成 | `app/Services/SubscriptionLinkBuilder.php` |
| 订阅接口响应 | `app/Http/Controllers/SubscriptionController.php` |
| 重置订阅令牌 | `app/Http/Controllers/SubscriptionTokenController.php` |
| 节点上报密钥轮换 | `app/Http/Controllers/Admin/NodeController.php`（`rotate()`） |
| 流量上报 | `app/Http/Controllers/Api/TrafficReportController.php` |
| 节点安装命令 / 令牌 | `app/Services/NodeProvisioner.php` + `Admin\NodeController::provision()` |
| 节点安装脚本（bash） | `app/Services/NodeInstallScript.php` |
| 节点下发的 Xray 配置 | `app/Services/NodeConfigBuilder.php` |
| 节点协议（可选值与提示文案） | `app/Support/NodeProtocol.php`，见 §10.9 |
| REALITY 伪装目标探测 | `app/Services/RealityProbe.php` + `app/Console/Commands/CheckRealityDest.php` |
| Clash / sing-box 订阅 | `app/Services/SubscriptionFormats.php` + `SubscriptionController` |
| 定时任务 | `routes/console.php`（排期 4 条：提醒 / 告警 / 延迟 / 备份）。`panel:check-reality` **不排期**——它搭在节点心跳上，见 §10.9 |
| 节点账户列表 | `app/Services/NodeUserDirectory.php` + `Api\NodeUserListController.php` |
| 套餐划线路 | `Admin\PlanController` + `resources/js/Pages/Admin/Plans/Index.vue` |
| 一键安装节点 | `NodeProvisioner::quickDefaults()` + `Admin\NodeController::quickProvision()` |
| 国家码 → 中文名 | `app/Support/CountryNames.php` |
| 更新逻辑（下载/备份/覆盖） | `app/Services/PanelUpdater.php` |
| 更新站（独立静态站） | `updates-site/publish.php` + CI 生成的 `api/latest.json`、`index.html` |
| 自动发版 | `.github/workflows/release.yml`（tag → 包 → Pages → Release） |
| 版本号 | 仓库根 `VERSION`，由工作流从 tag 写入 |
| 后台更新页 | `app/Http/Controllers/Admin/UpdateController.php` + `resources/js/Pages/Admin/Updates/Index.vue` |
| 站点设置（名称 / 标语 / 邮箱 / 配色 / 图标） | `Admin\SettingController.php` + `resources/js/Pages/Admin/Settings/Index.vue` |
| 品牌值与配色预设 | `app/Support/Branding.php` + `config/brand.php` |
| SMTP 配置（存在 settings 表） | `app/Support/MailSettings.php`，见 §10.10 |
| 验证邮件的发送与签名链接 | `app/Support/EmailVerification.php` + `app/Mail/VerifyEmail.php` |
| 验证链接落点 / 重发 | `app/Http/Controllers/EmailVerificationController.php` |
| 密码找回 | `Auth\PasswordResetController.php` + `app/Mail/ResetPasswordMail.php` |
| 工单（用户端 / 后台） | `TicketController.php` + `Admin\TicketController.php`，见 §10.11 |
| 到期 / 流量提醒 | `app/Console/Commands/NotifyExpiring.php` + `app/Mail/AccountReminder.php`，见 §10.13 |
| 掉线告警 | `app/Console/Commands/AlertOfflineNodes.php` + `app/Mail/NodeOfflineAlert.php`，见 §10.13 |
| 退款 / 邀请返现 | `Admin\OrderController::refund()` + `PlanActivation::rewardReferrer()`，见 §10.12 |
| 节点流量上限 | `Node::isOverCap()` + `SubscriptionLinkBuilder` + `NodeUserDirectory`，见 §10.14 |
| 套餐配额周期 | `plans.quota_reset_days` + `App\Support\QuotaPeriod`，见 §10.15 |
| 节点延迟 | `app/Services/NodeLatencyProbe.php` + `panel:check-latency`，见 §10.16 |
| 数据库备份 | `app/Console/Commands/BackupDatabase.php`，见 §10.17 |
| 定时调度 | `routes/console.php`（4 条排期任务，见 §12.3） |
| 版本号与更新源 | `config/panel.php` 的 `version` / `update`，见 §10.6 |
| Inertia 页面目录 | `config/inertia.php`（`resources/js/Pages` 的大小写，见 §13.3） |
| 发布流水线 | `.github/workflows/release.yml`，见 §10.7 |
| 安装流程 | `app/Support/Installer.php` |
| 安装页外观 | `resources/views/installer.php` |
| `.env` 写法 | `app/Support/EnvFile.php` |
| 路由与限流 | `routes/web.php` / `api.php` / `install.php` |
| 限流键与阈值 | `app/Providers/AppServiceProvider.php` |
| 中间件顺序 | `bootstrap/app.php` |
| 停用账户的会话吊销 | `app/Http/Middleware/EnsureUserIsActive.php` + `User::revokeSessions()` |
| 打包规则 | `config/panel.php` + `app/Console/Commands/PackageRelease.php` |
| 时区（展示 / 存储） | `config/app.php` 的 `display_timezone`，见 §5.4 |
| 配色与组件类 | `resources/css/app.css` |
| 表结构 | `database/migrations/` |
| 演示数据 | `database/seeders/DatabaseSeeder.php` |
| 测试环境 | `tests/TestCase.php` + `phpunit.xml` |
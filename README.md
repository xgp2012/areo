# Aero Panel

一个用 **PHP 8.4 + Laravel 13 + Inertia.js + Vue 3 + MySQL** 构建的机场 / 订阅面板，
参考 [SSPanel-UIM](https://github.com/Anankke/SSPanel-UIM) 的信息架构，但不做功能对标：
目标是先把「账户、套餐、下单、订阅链接、流量计量、节点与公告」这条主线跑通，做到可运行、可验证。

界面是一套深色「航班运行控制台」风格的设计系统：墨蓝底色、暖橙主操作色、薄荷绿状态色，
数据一律用等宽字体呈现，首页是出发航班牌式的节点看板。

---

## 三步装好（先看这里）

```text
① 上传发布包，解压到站点目录
② 宝塔 → 网站 → 设置 → 网站目录，运行目录选 public
③ 浏览器打开 http://你的域名/install，填 6 项，点「开始安装」
```

第 3 步要填的就这些：

| 填什么 | 从哪来 |
| --- | --- |
| 站点地址 | 预填成你当前访问的域名，一般不用改（装完写进 `APP_URL`） |
| 数据库名 | 宝塔 → 数据库 → 添加数据库，自己填的名字 |
| 数据库用户名 | 同上，默认和库名一样 |
| 数据库密码 | 同上 |
| 登录邮箱 | 你自己定，以后用它登录后台 |
| 你的名字 | 你自己定 |
| 登录密码 | 你自己定，至少 12 位，填两次 |

**不用改 `.env`，不用跑任何命令，不用装 Composer 和 Node.js。**

装完用那个邮箱登录，`/admin` 就是后台。安装入口会自动关闭。

### 打不开 `/install`？

先查这一个文件：

```
storage/app/install.lock
```

**存在就删掉它。** 这个文件表示「已经装过了」；如果你是压缩整个开发目录上传的，
里面会带着它，于是 `/install` 会返回 404。新版已能自动识别换机器上传的情况，
但删掉最省事——顺便也删掉 `.env`，那是你本机的配置。

其他情况的排查表见下面「安装方式」一节。

---

## 功能范围（当前已实现）

| 模块 | 能力 |
| --- | --- |
| 账户 | 注册（支持邀请码）、登录 / 登出、停用账户禁止登录、登录 IP 与时间记录 |
| 邮件 | 后台填 SMTP（主机 / 端口 / 账号 / 授权码 / 加密方式 / 发件人），存 `settings` 表，改完即时生效；一键发测试邮件。注册可发验证邮件，**可开关**「强制验证」（开启后未验证不能登录），登录页提供重发入口；**忘记密码**走同一套 SMTP，链接 60 分钟有效、一次性 |
| 提醒与告警 | 套餐快到期、流量快用尽时给用户发提醒（每周期只发一次，续费后重新计）；节点掉线时给运营者发一封汇总告警（同一节点 6 小时内不重复）。两条都是可选定时任务，阈值在 `.env` 里调 |
| 订阅 | 每个账户自带 `uuid` / `secret` / `sub_token`；订阅链接输出 Base64 节点列表与 `Subscription-Userinfo` 头 |
| 套餐 | 四档套餐展示、下单、三种支付方式（余额 / 支付宝 / 微信，均为**模拟支付**）；可设**配额恢复周期**（每 N 天把本期已用清零，年付按月给额度用），见「配额周期」 |
| 流量 | 按字节计量，已用 / 总量 / 剩余 / 百分比，30 天用量序列，超额与到期状态判断 |
| 上报 | 节点通过 `POST /api/nodes/{id}/traffic` 推送用量增量，累加到账户并写入日志 |
| 节点 | 分组、地区、负载、倍率、启用状态；订阅链接只输出启用节点。**NAT 映射**的机器可以单独填「对外端口」（例如外网 30001 → 内网 8443）；**外网 443/80 不可用**时可以填「附加端口」，同一台节点多听几个端口，订阅里每个端口一条线路，客户端哪条能通就用哪条 |
| 节点流量上限 | 每个节点可设流量上限（GB，`0` = 不限量）。**真正生效**：用满之后该节点不再出现在订阅里，节点也会拿到空账户表（已连上的客户端随之断开）。后台显示已用 / 上限 / 百分比 |
| 节点延迟 | 每 5 分钟从面板测一次到各节点的 TCP 握手耗时，后台按快慢分色显示；「测过但连不上」与「从没测过」分开显示。这是**面板到节点**的延迟，不是客户到节点的 |
| 节点状态 | 后台「状态」列按**可验证的事实**推导：心跳、内核是否在跑、握手是否可达。agent 每轮上报 `systemctl is-active xray`，所以「agent 活着但内核挂了」会显示「内核未运行」，而不是继续显示"健康" |
| 节点整形（可选） | 按**源 IP** 的连接数与带宽上限（nftables，`PANEL_NODE_CONN_LIMIT` / `PANEL_NODE_RATE_MBPS`，0 = 不限）。规则写在独立表里、只作用于节点端口，失败自动回退成不限制 |
| 备份 | `panel:backup` 每天导出一次数据库（`.sql.gz`，只含数据），保留最近 N 份；支持 `--dry-run` 与 `--keep=N` |
| 节点内核 | 按节点选 **Xray**（默认）或 **sing-box**。客户端**看不见内核**——VLESS + REALITY 是线协议，两个实现都认，订阅链接不用改。sing-box 节点的按用户计量还需 `aero-node-stats` 助手（见开发文档 §10.4） |
| 节点协议 | 按节点选择：**Shadowsocks**（默认，支持 UDP）、**VLESS + REALITY**（借真实站点证书伪装，抗主动探测与 SNI 封锁，仅 TCP）、**VLESS + WebSocket**（给 CDN / 反代前置用）。订阅链接按协议输出 `ss://` 或 `vless://` |
| 节点接入 | 后台点「安装新节点」拿到一条命令，粘到一台 Linux 服务器上执行，即自动装好代理内核（Xray）与上报服务、注册上线；后台可看在线状态（见 [开发文档 §10.3](docs/DEVELOPMENT.md)）。**agent 会自更新**：面板改进 agent 后，节点半小时内自己换掉，不用重装 |
| 一键安装 | 点一下直接出命令，**不用填任何字段**：端口自动挑空闲的、加密方式取全局默认、名字自动编号；节点上线后按出口 IP 自动识别国家并改名（如「香港 · 03」）。要精细控制时再展开「高级选项」 |
| 更新系统 | 后台填更新站地址（存 `settings`，不用改 `.env`），一键检查 → 下载 → 校验 SHA-256 → 备份 → 覆盖 → 迁移。更新站是**独立部署的静态站点**（`updates-site/`），可放在任何机器或 CDN 上 |
| 线路分配 | 套餐可勾选可用节点，用户订阅只输出其套餐包含的线路；没勾选则回落到全部启用节点 |
| 公告 | 分级（普通 / 重要 / 提醒）、置顶、发布状态、仅在有效期内展示 |
| 站点设置 | 后台改站点名称、标语、客服邮箱；4 套配色预设一键切换；上传站点图标（同时用作导航栏品牌标与浏览器标签图标，不上传则用内置机翼标）。全部存在 `settings` 表，改完即时生效，不用登服务器改 `.env` |
| 官网 | 首页与登录页的所有数字（账户数、线路数、地区数、累计流量、套餐订阅数、公告）都实时取自数据库，无写死的营销数字 |
| 工单 | 用户端：提交（标题 / 内容 / 优先级）、列表、详情、追问、关闭；**已关闭的工单被追问会自动重开**。后台：按状态筛选、查看全部、以客服身份回复、关闭 / 重开。越权访问别人的工单返回 404。**客服回复会给用户发邮件**（需配 SMTP） |
| 后台 | 仪表盘 KPI、用户增删改查、节点 CRUD、套餐 CRUD、订单状态流转、公告 CRUD |
| 安装 | 浏览器安装程序 `/install`：环境自检 → 建表 → 创建管理员 → 写锁，无需命令行 |

支付是**模拟**的：点确认即置为已支付并发流量，不接任何真实支付网关。

### 安装方式

三步，不需要命令行，也不需要改任何配置文件：

1. **上传** —— 把发布包解压到站点目录，网站运行目录指向 `public`。
2. **建库** —— 宝塔 → 数据库 → 添加数据库，字符集 `utf8mb4`。记下库名、用户名、密码。
3. **打开 `/install`** —— 填这三样 + 你的登录邮箱和密码，点「开始安装」。

装完用那个邮箱登录就是管理员。`.env`、`APP_KEY`、数据表、安装锁全部由安装程序
自己处理，你不用碰；站点地址会预填成你访问时用的域名，页面上可以改。

服务器**不需要 Node.js**：`public/build/` 是随代码提交的构建产物；
发布包还附带 `vendor/`，连 Composer 都不用装。

> **上传前请删掉这两个文件**（如果你是在开发机上压缩整个项目目录的话）：
> ```
> .env
> storage/app/install.lock
> ```
> 它们是你本机开发留下的。锁文件会让 `/install` 返回 404（程序认为已经装过了），
> `.env` 会被安装程序覆盖成 `.env.backup`。
>
> 新版安装锁已记录服务器指纹，**换一台机器上传会自动失效**，不再误判成已安装；
> 但删掉更干净，也避免带上你本机的数据库密码。

### 打开 `/install` 是 404？

**先做一个 10 秒的判断**：访问 `/up`（Laravel 健康检查，不需要数据库、不受安装锁影响）。

| `/up` 的结果 | 说明 | 去哪修 |
| --- | --- | --- |
| **200** | PHP 跑通了，程序在运行 | 是应用层 404 → 看下面「A 类」 |
| **404 / 502** | 请求根本没到 PHP | 是 nginx 层 → 看下面「B 类」 |

### A 类：`/up` 是 200，但 `/install` 是 404

| 现象 | 原因 | 处理 |
| --- | --- | --- |
| `storage/app/install.lock` 存在 | 程序认为已装过（常见于上传了整个开发目录） | 删掉该文件，刷新即可 |
| 访问的是 `/install/`（带斜杠） | 路由只匹配 `/install` | 去掉结尾斜杠 |
| 删了锁还是 404 | 可能被其他中间件拦住 | 看 `storage/logs/laravel.log` |

删锁的命令（宝塔终端，在站点根目录）：

```bash
rm -f storage/app/install.lock
```

> 新版安装锁已记录服务器指纹，换机器上传会自动失效。但如果你是压缩开发目录上传的，
> 删掉最干净 —— 顺便也删掉 `.env`，那是你本机的配置。

### B 类：`/up` 也是 404（nginx 没把请求交给 PHP）

这是**宝塔新建站点最常见的情况**。Laravel 的路由是"假的文件"，
nginx 默认会去找磁盘上的 `install` 文件，找不到就直接返回自己的 404，
PHP 根本没被执行。两个地方都要对：

**1. 运行目录必须是 `public`**

宝塔 → 网站 → 设置 → 网站目录 → **运行目录** 选 `public`。

> 如果这里选的是项目根目录，`/` 和 `/up` 都会 404，而且 `.env` 有被直接下载的风险。

**2. 伪静态规则必须加上**

宝塔 → 网站 → 设置 → **伪静态** → 下拉里选 `laravel5`，保存。

如果下拉里没有 `laravel5`，把这段直接粘进去保存：

```nginx
location / {
    try_files $uri $uri/ /index.php?$query_string;
}
```

关键就是 `try_files ... /index.php?$query_string` —— 没有它，
`/install`、`/up`、`/admin` 这类路由全部 404。

仓库里 [`deploy/rewrite.conf.example`](deploy/rewrite.conf.example) 和
[`deploy/nginx.conf.example`](deploy/nginx.conf.example) 是完整版，可以直接对照。

### 其他

| 现象 | 原因 | 处理 |
| --- | --- | --- |
| 500 而不是 404 | 缺 PHP 扩展或 `storage` 不可写 | 看 `storage/logs/laravel.log` |
| 页面能开，但按钮是灰的 | 环境检查有未通过项 | 页面左侧会写明是哪一项 |
| 改了伪静态还是 404 | 宝塔没重载 nginx | 宝塔 → 软件商店 → Nginx → 重载配置 |
| 报 `open_basedir restriction in effect` | 旧发布包探测了站点目录外的路径 | 换最新发布包；或关掉宝塔的「防跨站攻击」 |

> **关于 `open_basedir`**：宝塔默认开启「防跨站攻击(open_basedir)」，把 PHP 的可见范围
> 限制在站点目录内。这个面板**不需要**关掉它 —— 新版本已不再探测站点目录之外的路径。
> 如果你在旧版本上遇到 `is_readable(): open_basedir restriction in effect`，
> 换最新发布包即可，不用改 PHP 配置。

---

## 官网数据不造假

首页 / 登录页不含任何预设或编造的指标，所有展示值由 `App\Support\SiteStats` 在每次请求时
从数据库聚合得出，没有数据时如实显示 0：

| 展示项 | 真实来源 |
| --- | --- |
| 注册账户 / 可连接账户 | `users` 表计数；可连接 = 已启用 + 未到期 + 有剩余额度 |
| 线路数 / 区域数 / 国家数 | `nodes` 表中 `is_active = 1` 的记录去重统计 |
| 累计流量 | `traffic_logs` 的 `upload + download` 求和（即节点上报的真实用量） |
| 套餐「N 人订阅」 | 该套餐 `status = 'paid'` 的订单数，为 0 时不显示徽章 |
| 线路看板上的百分比 | `nodes.load`（面板记录值），不再伪造毫秒延迟 |
| 运行日志 | `announcements` 表，后台可编辑 |

相应地，原先种子数据里的 `stat_users=18432`、`stat_uptime=99.98`、`stat_bandwidth=3.4 PB`
这类营销数字已从 `settings` 移除，代码中也不再读取它们。

---

## 技术栈

- **PHP 8.3+**（本项目在 8.4.13 上开发验证）
- **Laravel 13.44** / Composer 2.11
- **Inertia.js 3** + **Vue 3.5**（`<script setup>`）+ **Vite 8**（构建需 **Node 22.12+**）
- **Tailwind CSS v4**（CSS-first `@theme` 令牌）
- **MySQL 5.7+ / 8.0+**（`utf8mb4_unicode_ci`；已在 5.7.43 与 8.0.29 上完整实测，见「数据库版本支持」）
- **Ziggy 2.7**（前后端共享命名路由）
- 字体：Inter Variable / Bricolage Grotesque / IBM Plex Mono（随包内置，无外网依赖）

> **要改代码请看 [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md)** —— 那份文档讲架构、数据模型、
> 接口契约、安装器设计取舍、测试与开发约定。本文只讲怎么装和怎么用。

---

## 宝塔面板部署教程（Linux）

> **关于本文档的可信度**：这套流程没有在真实的宝塔服务器上跑过全流程。
> 已经实际验证的部分是：`install.sh` 通过 `bash -n` 语法检查、教程列出的 PHP 扩展正好覆盖
> 应用的真实依赖（在 PHP 8.4 上确认无缺失）、版本判断逻辑、`config:cache` / `route:cache` /
> `view:cache` 三条命令在本项目上均成功、`migrate:status` 正常、`/up` 健康检查返回 200、
> 以及运行目录指向 `public` 时 `.env` 等敏感文件返回 404。
> 没有验证的部分是：宝塔面板的具体菜单路径、Nginx 伪静态在宝塔下的实际生效情况、证书申请。
> 这些地方如果和你看到的界面不一致，按等价操作处理即可。

命令统一假设站点目录为 `/www/wwwroot/sspanel`，域名以 `panel.example.com` 代替。

### 0. 准备清单

| 组件 | 版本要求 | 宝塔里在哪装 |
| --- | --- | --- |
| Nginx | 任意稳定版 | 软件商店 → Nginx |
| PHP | **8.3 或更高** | 软件商店 → PHP（推荐 8.3 / 8.4） |
| MySQL | **5.7+ 或 8.0+** | 软件商店 → MySQL |
| Composer | 2.x | 软件商店搜 Composer，或在 PHP 设置 → 安装扩展 |
| Node.js | **22.12 或更高** | 软件商店 → Node.js 版本管理器 |

> Vite 8 的 `engines` 明确要求 `^20.19.0 || >=22.12.0`。Node 18 会在 `npm run build` 阶段报错。
> 如果服务器只是运行站点、不打算在上面构建前端，可以**在本地构建好 `public/build` 再上传**，
> 这样服务器上不需要装 Node（见文末「方案 B」）。

### 1. 创建站点

宝塔 → 网站 → 添加站点：

- 域名：`panel.example.com`
- 根目录：`/www/wwwroot/sspanel`
- PHP 版本：选 8.3 或 8.4
- 数据库：勾选「MySQL」，字符集选 `utf8mb4`

创建完成后，宝塔会自动生成一个空的站点目录和一个数据库。记下数据库名、用户名、密码。

### 2. 上传代码

把项目文件上传到 `/www/wwwroot/sspanel`（Git 拉取或用宝塔文件管理器上传压缩包再解压）。

上传**不要**包含这些目录，它们应该在服务器上重新生成：

```
vendor/        # composer install 生成
node_modules/  # npm ci 生成
public/build/  # npm run build 生成
.env           # 由 .env.example 复制并填写
```

用 Git 部署的话，`.gitignore` 已经排除了这些路径。

### 3. 配置 PHP

宝塔 → 软件商店 → PHP 8.4 → 设置：

**3.1 安装扩展**（缺一不可）

```
fileinfo  mbstring  openssl  pdo_mysql  curl  dom  xml  tokenizer  ctype  filter  hash  session  pcre  zip  gd  intl
```

**3.2 解除函数禁用**

「禁用函数」里删掉这些（Laravel 需要）：

```
proc_open  proc_close  proc_get_status  putenv  pcntl_signal  symlink
```

**3.3 调整执行限制**

「配置修改」里建议：

```ini
max_execution_time = 300
memory_limit = 512M
upload_max_filesize = 20M
post_max_size = 20M
```

### 4. 配置数据库

宝塔 → 数据库，确认库已创建。也可以手动建：

```sql
CREATE DATABASE sspanel CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'sspanel'@'localhost' IDENTIFIED BY '换成强密码';
GRANT ALL PRIVILEGES ON sspanel.* TO 'sspanel'@'localhost';
FLUSH PRIVILEGES;
```

这里有个小坑：本地开发时如果你已经手动迁移过数据库（里面有演示数据），`/install` 会因为
「库里已有账户」而拒绝安装，但页面又因为缺安装锁而被重定向到 `/install`。
手动写一个安装锁即可：

```bash
php artisan panel:lock-installer --email=admin@aero.test
```

反过来，想重新开放安装页：`php artisan panel:unlock-installer --force`。

### 5. 配置 .env（可选）

> **用网页安装程序的话，这一步可以跳过。** `/install` 会自己写 `.env`、自己生成
> `APP_KEY`，你只需要在网页表单里填数据库信息。下面的手工做法适用于命令行安装。

在站点根目录复制模板：

```bash
cd /www/wwwroot/sspanel
cp .env.example .env
```

编辑 `.env`，至少改这几项：

```dotenv
APP_NAME="Aero Panel"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://panel.example.com
APP_KEY=              # 留空，下一步生成

APP_LOCALE=zh_CN

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=sspanel
DB_USERNAME=sspanel
DB_PASSWORD=换成强密码

SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=database
```

> ⚠️ `APP_DEBUG` 生产环境必须是 `false`，否则报错页会显示数据库密码等敏感信息。
> `APP_KEY` 不要留空、也不要和别人共用，下一步会用 `artisan key:generate` 生成。
>
> 安装程序写 `.env` 时会给值加双引号（`DB_PASSWORD="..."`），这样含空格、`#`、`$`
> 的密码也能被正确读回。手写 `.env` 遇到这些字符时同样要加引号。

### 6. 目录权限

宝塔的网站运行用户通常是 `www`：

```bash
cd /www/wwwroot/sspanel
chown -R www:www storage bootstrap/cache
chmod -R 775 storage bootstrap/cache
```

整个项目目录属主保持 `www`，但**不要**给 777——那会让同服务器其他站点可写你的代码。

### 7. 网页安装程序（推荐）

代码上传、运行目录设为 `/public` 之后，**剩下的安装工作全部在浏览器里完成**——不需要
`php artisan key:generate`、不需要 `migrate`、不需要 `tinker` 提权。

打开：

```
https://panel.example.com/install
```

页面分两块：

1. **环境检查**（自动，只读）
   PHP 版本、必需扩展、`vendor` 是否存在、`public/build` 是否存在、`storage` 与
   `bootstrap/cache` 是否可写、`.env` 是否可写、是否已经装过。
   有任何一项不通过，提交按钮就是禁用的，不会让你装到一半失败。
2. **表单**（7 个输入框）
   站点地址、数据库名、数据库用户名、数据库密码、登录邮箱、你的名字、登录密码
   （至少 12 位，两次输入）。

   站点地址会预填成你当前访问的域名，**可以改** —— 装完之后 `APP_URL` 就取这个值，
   所以先在域名下打开 `/install` 最省事。

   数据库主机、端口、站点名称、建库开关仍然以隐藏字段固定好
   （`127.0.0.1` / `3306` / 当前访问的域名 / 自动建库），不需要你填。

提交后安装程序会依次执行，并把每一步的真实结果打印在页面上：

```
数据库连接成功
写入 .env 配置文件
执行数据库迁移
  INFO  Running migrations.
  0001_01_01_000000_create_users_table ......... DONE
  2026_01_01_000000_create_panel_tables ........ DONE
创建管理员账户
写入站点基础配置
已写入安装锁，安装入口关闭
```

看到「安装成功」后，用刚才设置的管理员邮箱和密码登录 `/login`，`/admin` 就是后台。

> 如果提交时提示「数据库不存在，而且当前数据库账号没有建库权限」，说明宝塔给的站点账号
> 只对自己名下的库有权限。去宝塔 → 数据库里先手动建好同名库（字符集 `utf8mb4`），
> 再回来重新提交即可。这是宝塔默认行为，不是程序出错。

关于这个安装程序的几个设计选择，值得知道：

| 行为 | 原因 |
| --- | --- |
| 安装完成后 `/install` 返回 **404**（不是 403） | 不向外暴露"这个站有安装程序" |
| 目标库里只要已存在 1 个账户就**拒绝安装** | 防止公网上有人重装覆盖你的线上数据 |
| 不导入任何演示数据 | 站点从空白开始，首页数字真实为 0 |
| `.env` 由安装程序写入并自动生成 `APP_KEY` | 你不需要手改密码、也不需要跑 `key:generate` |
| 表单令牌一次性、存文件 | 安装时还没有 `APP_KEY` 和数据库，用不了加密 Cookie 和 session |
| 已存在的 `.env` 会先备份成 `.env.backup` | 重装时不会静默丢掉你原来的配置 |

> **安全提醒**：`/install` 在安装完成前是公开可访问的。建议安装时临时用宝塔的
> 「网站 → 访问限制」加上 IP 白名单，装完再关掉——虽然装完入口就 404 了，但装之前
> 谁先打开谁就能设置管理员。

重装（比如换数据库）需要在服务器终端删掉安装锁：

```bash
cd /www/wwwroot/sspanel
php artisan panel:unlock-installer --force
```

这个命令**故意只做成终端命令**：如果做成网页按钮，任何人点一下就能把你线上站点的
安装入口重新打开。

### 8. 生成发布包（服务器没有 Composer / Node 时用）

如果目标服务器不能装 Composer 或 Node，在本地打好包再上传，服务器只需要 PHP + MySQL：

```bash
# 本地（需要 Node 22.12+ 和 Composer）
npm ci && npm run build
php artisan panel:package --with-vendor
```

产物在 `release/aero-panel-<时间戳>.zip`，约 **9 MB / 6900 个文件**，内含：

- 全部应用代码
- `vendor/`（**只含生产依赖**：`--with-vendor` 会在临时目录里用 `composer install --no-dev` 重装一份，不会把 `laravel/boost` 这类开发依赖带进线上）
- `public/build/`（前端产物）
- `public/.htaccess`、`.env.example`

上传解压到 `/www/wwwroot/sspanel`，然后把运行目录设为 `/public`，直接打开 `/install`
即可。**服务器全程不需要 `composer install`，也不需要 Node.js。**

打包命令会自检归档内容，缺 `.env.example`、`artisan`、`public/build/manifest.json`
这类关键文件会直接报错，避免你上传后才发现装不了。

### 9. 传统方式（命令行安装）

不想用网页安装程序的话，`install.sh` 仍然可用：

```bash
cd /www/wwwroot/sspanel
bash install.sh
```

脚本会做这些事，并且**重复执行是安全的**（已存在的 `.env` 不会被覆盖）：

1. 校验 PHP 版本 ≥ 8.3 与必需扩展
2. 设置 `storage` / `bootstrap/cache` 权限
3. `vendor` 缺失时才执行 `composer install --no-dev --optimize-autoloader`
4. `public/build/manifest.json` 存在时**跳过** `npm ci && npm run build`
5. 提示你打开 `/install` 完成剩余步骤

前端的 Node 检测只在缺少 `public/build` 时才触发——发布包自带构建产物，所以走发布包
的服务器连 Node 都不用装。

完全手动也可以：

```bash
cd /www/wwwroot/sspanel
composer install --no-dev --prefer-dist --optimize-autoloader
php artisan key:generate --force
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
```

然后再用 `/register` + `tinker` 提权的方式创建管理员（见下文「手动创建管理员」）。

### 10. 网站目录与伪静态

**8.1 运行目录改为 public**

宝塔 → 网站 → 设置 → 网站目录 → 运行目录选 `/public`。

这一步必须做。否则 `.env`、`composer.json`、`storage/` 会暴露在公网，等于把数据库密码贴到网站上。

**8.2 伪静态**

宝塔 → 网站 → 设置 → 伪静态，下拉选 `laravel5`，或直接粘贴 [deploy/rewrite.conf.example](deploy/rewrite.conf.example) 的内容：

```nginx
location / {
    try_files $uri $uri/ /index.php?$query_string;
}
```

完整可参考的 server 块见 [deploy/nginx.conf.example](deploy/nginx.conf.example)。

### 11. HTTPS

宝塔 → 网站 → 设置 → SSL → Let's Encrypt，申请证书后开启「强制 HTTPS」。

然后确认 `.env` 的 `APP_URL` 是 `https://` 开头，并重新生成缓存：

```bash
php artisan config:cache
```

### 12. 手动创建管理员（网页安装程序的替代方案）

走网页安装程序的话，管理员在安装时就已经建好了，可以跳过这一节。

如果走的是命令行安装（没用 `/install`），管理员不是自动生成的。先访问
`https://panel.example.com/register` 注册一个账户，然后提权：

```bash
cd /www/wwwroot/sspanel
php artisan tinker --execute '\App\Models\User::where("email","你的邮箱")->update(["is_admin"=>true]);'
```

之后用该账户登录，访问 `/admin` 进入后台。

**可选：导入演示数据**（四档套餐、六个节点、两条公告、一个演示用户）

```bash
php artisan db:seed --force
```

> 演示数据会创建 `admin@aero.test` / `user@aero.test`（密码均为 `password`）。
> **正式环境不要执行**，或者执行后立刻改密码/删除。
> 网页安装程序**不会**执行这一步，装出来的站点是空的。

### 13. 验收清单

逐项确认，全部通过才算部署成功：

```bash
# 首页 200
curl -I https://panel.example.com/

# 健康检查 200（Laravel 自带）
curl -I https://panel.example.com/up

# 安装完成前 /install 应返回 200；完成后必须变成 404
curl -I https://panel.example.com/install

# 敏感文件必须 403/404
curl -I https://panel.example.com/.env
curl -I https://panel.example.com/composer.json
```

浏览器侧：

- [ ] `/install` 的环境检查全绿，提交后显示「安装成功」与完整日志
- [ ] 用安装时设置的管理员账户能登录 `/login` 并进入 `/admin`
- [ ] 安装完成后 `/install` 返回 404
- [ ] 首页不报错（新装站点所有数字都是 0，这是正确的）
- [ ] `/register` 能注册并跳转控制台
- [ ] 控制台能看到订阅链接，`/subscription/{token}` 返回 Base64 节点列表
- [ ] `/admin` 的用户/节点/套餐/公告页面都能打开
- [ ] 下单 → 支付（模拟）→ 流量到账

### 14. 定时任务

面板有两条**可选**的定时任务，都需要 cron：

| 命令 | 频率 | 作用 |
| --- | --- | --- |
| `panel:notify-expiring` | 每天 09:00 | 套餐快到期 / 流量快用尽时给用户发提醒邮件（直接影响续费率） |
| `panel:alert-offline` | 每 15 分钟 | 节点掉线时给运营者发一封汇总告警 |
| `panel:check-latency` | 每 5 分钟 | 测一次面板到各节点的 TCP 握手耗时，后台按快慢分色 |
| `panel:backup` | 每天 03:00 | 导出数据库（`.sql.gz`，只含数据），保留最近 7 份 |

**不配也不影响任何功能**，只是没有这两类邮件。伪装目标的探测不需要 cron——它搭在节点心跳上。

宝塔面板 → 计划任务 → 添加任务，一条就够：

| 字段 | 填什么 |
| --- | --- |
| 任务类型 | Shell 脚本 |
| 执行周期 | N 分钟 → **1 分钟** |
| 脚本内容 | 见下 |

```bash
cd /www/wwwroot/sspanel && /www/server/php/84/bin/php artisan schedule:run >> /dev/null 2>&1
```

**三个坑（都会让任务静默失败）：**

1. **必须写 PHP 绝对路径**。cron 的 `PATH` 里没有宝塔的 PHP，写 `php` 会报
   `php: command not found`，而输出被 `>> /dev/null` 吞掉，看起来像"跑了但没效果"。
2. **必须 `cd` 到站点根目录**，`artisan` 靠当前目录找 `bootstrap/app.php`。
3. 目录路径不要带结尾斜杠。

想验证：`php artisan panel:notify-expiring --dry-run`、`php artisan panel:alert-offline --dry-run`、
`php artisan panel:check-latency --dry-run`、`php artisan panel:backup --dry-run` 都只统计不写库/不发信，
先把阈值调对了再上。

阈值都在 `.env`（改完 `php artisan config:clear`）：

| 变量 | 默认 | 含义 |
| --- | --- | --- |
| `PANEL_NOTIFY_EXPIRING_DAYS` | 3 | 到期前几天开始提醒 |
| `PANEL_NOTIFY_QUOTA_PERCENT` | 90 | 流量用到百分之几开始提醒 |
| `PANEL_NOTIFY_OFFLINE_MINUTES` | 15 | 多久没心跳算掉线 |
| `PANEL_NOTIFY_OFFLINE_REPEAT_HOURS` | 6 | 同一节点多久内不重复告警 |
| `PANEL_ALERT_EMAIL` | 空 | 告警收件人；留空则发给最早的管理员，再退到客服邮箱 |

### 15. 常见问题

**报 500，页面空白**

看日志：`tail -n 100 storage/logs/laravel.log`。最常见是 `storage` 权限不对，或 `APP_KEY` 为空。

**打开任何页面都被跳到 `/install`**

这是设计行为：`storage/app/install.lock` 还不存在，说明面板没装完。去 `/install` 完成安装即可。
如果确认已经装过，检查 `storage/app/install.lock` 是不是被删了。

**`/install` 提示「数据库 `xxx` 中已有 N 个账户」**

安装程序拒绝覆盖已有数据。换一个空库，或清空 `users` 表再装。

**`/install` 提示「前端资源缺失」或「Composer 依赖缺失」**

用的是源码包而不是发布包。要么在本地跑 `npm run build` + `composer install` 后重新上传，
要么用 `php artisan panel:package --with-vendor` 生成完整发布包。

**装完想重装**

```bash
php artisan panel:unlock-installer --force
```

**报 `Vite manifest not found`**

`public/build` 不存在或没构建成功。用发布包上传，或在本地 `npm run build` 后上传 `public/build`。

**页面样式全丢、JS 不执行**

同样是指向 `public/build` 的静态资源 404。检查运行目录是否为 `/public`，以及 `public/build` 是否上传/构建。

**报 `SQLSTATE[HY000] [2002] Connection refused`**

MySQL 没启动，或 `.env` 的 `DB_HOST` 写成了公网 IP。宝塔里本机数据库填 `127.0.0.1`。

**报 `SQLSTATE[HY000] [1045] Access denied`**

`.env` 的库名/用户名/密码和宝塔数据库页里不一致。

**改了 `.env` 不生效**

生产环境用了 `config:cache`，改完必须重新生成：

```bash
php artisan config:cache
```

**后台 403「仅管理员可访问该页面」**

账户的 `is_admin` 还是 `false`。用网页安装程序建的账户不会有这个问题；手动注册的需要
按第 12 步提权，并重新登录（权限在会话里缓存）。

**`npm run build` 报 Node 版本不支持**

升级到 Node 22.12+：宝塔 Node 版本管理器里安装，或在站点目录 `nvm use 22`。

**订阅链接返回空内容**

账户已过期、被停用，或流量用尽——这是预期行为（`canConnect()` 为 false）。到后台检查账户状态。

### 不想在服务器上装 Node

见上文 [第 8 节：生成发布包](#8-生成发布包服务器没有-composer--node-时用)。一句话版本：
本地 `npm run build` 后把 `public/build/` 整个目录传上去即可，服务器只跑 PHP。

`public/build` 的产物文件名带内容 hash，浏览器会长期缓存。重新构建后文件名会变，
不需要手动清 CDN/浏览器缓存。

### 更新部署

```bash
cd /www/wwwroot/sspanel
php artisan down --render="errors::503"   # 维护模式（可选）
git pull                                   # 或重新上传代码
composer install --no-dev --prefer-dist --optimize-autoloader   # 依赖有变动时
php artisan migrate --force
php artisan optimize:clear
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan up
```

前端有改动时，在本地 `npm run build` 后把 `public/build/` 一起上传（服务器无需 Node）。

改了 `.env` 或路由后，务必重新执行 `config:cache` / `route:cache`，否则改动不生效。

---

## 上生产检查清单

按顺序过一遍，每一条都对应一个真实会出事的地方。

### 1. 域名与协议

| 检查 | 为什么 |
| --- | --- |
| `APP_URL` 改成**正式域名**（含 `https://`） | 订阅链接、`route()` 生成的所有地址都基于它 |
| 站点必须走 **HTTPS** | 订阅链接里带 `sub_token`，节点上报带密钥，明文等于公开 |
| 面板在 CDN / 反向代理后面时，节点安装后**核对「主机」列** | 节点会把自己上报成代理的 IP；后台会给内网地址打「内网地址」标记，装的时候用 `NODE_HOST=你的域名` 覆盖 |

### 2. `.env`

```dotenv
APP_ENV=production
APP_DEBUG=false            # true 会把数据库密码和堆栈吐给访客
APP_URL=https://你的域名
LOG_LEVEL=warning
```

改完执行 `php artisan config:cache`。**`config:cache` 之后 `env()` 只在 config 文件里有效**，改 `.env` 必须重新 cache。

### 3. 目录权限与产物

- `storage/`、`bootstrap/cache/` 需可写（`chown -R www:www`，目录 755、文件 644）
- `public/build/` 必须在（随仓库提交；改过前端要重新 `npm run build`）
- 站点运行目录指向 `public`，**不能**指向项目根
- `storage/app/install.lock` 必须存在（装完自动写）；不存在等于告诉全网「来装我」

### 4. 性能

```bash
php artisan config:cache && php artisan route:cache && php artisan view:cache
```

- 打开 **OPcache**（宝塔：PHP 设置 → 性能调整），生产环境不要开 `opcache.validate_timestamps` 的调试级校验
- `CACHE_STORE` 建议 `redis` 或 `file`，`database` 会在每次请求多打几次库
- 会话：`SESSION_DRIVER=redis` 或 `database` 都可以，`file` 在多机部署下会串号

### 5. 数据库与备份

- MySQL ≥ 5.7，字符集 `utf8mb4`
- 每日全量备份 `sspanel` 库，**并实际恢复一次**（没验证过的备份等于没有）
- `php artisan migrate --force` 是唯一的升级动作；不要手改表

### 6. 定时任务

**可选，但商业运营建议配**。伪装目标的探测不需要 cron（搭在节点心跳上）；而
**到期/流量提醒**与**掉线告警**两条任务需要 cron，不配只是收不到这两类邮件，
不影响任何功能。配法见「定时任务」一节。

```
* * * * * cd /www/wwwroot/sspanel && php artisan schedule:run >> /dev/null 2>&1
```

### 7. 上线后自检

```bash
curl -s -o /dev/null -w '%{http_code}\n' https://你的域名/up          # 200
curl -s -o /dev/null -w '%{http_code}\n' https://你的域名/login       # 200
curl -s -o /dev/null -w '%{http_code}\n' https://你的域名/admin       # 302（未登录）
curl -s -o /dev/null -w '%{http_code}\n' https://你的域名/nodes/install/x  # 404
```

最后用管理员登录，走一遍「安装新节点 → 套餐勾线路 → 普通用户订阅」。

### 8. 节点服务器

- 只支持 **Linux + systemd**（apt / dnf / yum）
- 需要能访问你的面板（HTTPS）与 Xray 的下载源；GitHub 不通时，在面板 `.env` 里把源指向镜像：

```dotenv
PANEL_XRAY_INSTALL_SCRIPT=https://你的镜像/install-release.sh
PANEL_XRAY_DOWNLOAD_BASE=https://你的镜像/Xray-core/releases/download
PANEL_XRAY_RELEASE_API=https://你的镜像/api/releases/latest
```

- 加密方式只用 `aes-256-gcm` / `aes-128-gcm` / `chacha20-ietf-poly1305`（`2022-blake3-*` 会因为面板用随机串当密码而起不来）
- 节点机器上 `systemctl status aero-node`、`journalctl -u aero-node -f` 是唯一需要看的东西
- **一条命令自检**：`/usr/local/bin/aero-node-agent.sh --check` —— 列出内核版本、两个服务状态、端口是否在听、配置文件、revision、流量缓冲、配置能否通过校验、面板是否可达。有失败项时退出码非零，适合写进监控

---

## 更新系统

更新站是**独立部署的静态站点**（仓库里的 [`updates-site/`](updates-site/)），面板只是它的客户端。默认由 **GitHub Actions 自动构建并托管在 GitHub Pages** 上；也可以手动发布到任何静态主机。

### 三样东西

| 是什么 | 在哪 |
| --- | --- |
| 当前版本号 | 仓库根的 `VERSION` 文件（发版时由 tag 写入），`.env` 的 `PANEL_VERSION` 可覆盖 |
| 更新站地址 | **后台「系统更新」页面里填**（存在 `settings` 表），`.env` 的 `PANEL_UPDATE_MANIFEST` 只作默认值 |
| 发布内容 | `updates-site/` 下的 `releases/*.zip`、`api/latest.json`、`index.html`（CI 生成，不入库） |

### 自动发版（推荐）

```bash
git tag v1.0.1
git push origin v1.0.1
```

`.github/workflows/release.yml` 会：跑测试 → 打发布包 → 生成更新站 → 部署 GitHub Pages → 附一份到 Release。

版本号从 tag 取并写进 `VERSION`，所以**包里的版本号和清单里的版本号不可能对不上**。

第一次要手动做三件事：

1. 仓库 → Settings → Pages → Source 选 **GitHub Actions**
2. Settings → Actions → General → Workflow permissions 选 **Read and write permissions**（发 Release 用）
3. 环境 `github-pages` 的部署策略里加一条允许 `v*` tag 的规则（默认只允许默认分支，tag 触发的部署会失败）

之后面板后台填清单地址即可：

- 普通仓库：`https://<用户名>.github.io/<仓库名>/api/latest.json`
- **配了 Pages 自定义域名**：先加仓库变量 `PAGES_BASE_URL=https://你的域名/仓库名`，再填 `https://你的域名/仓库名/api/latest.json`

> 本仓库现在就是后者：`https://www.947563.xyz/areo/api/latest.json`。

### 手动发布

```bash
cd updates-site
php publish.php \
  --file=../release/aero-panel-1.0.1.zip \
  --version=1.0.1 \
  --notes-file=说明.txt \
  --base-url=https://updates.example.com
```

生成 `releases/aero-panel-1.0.1.zip`、`api/latest.json`、`index.html`，把整个目录传上去就行。

> Windows 下中文更新说明别直接写在 `--notes` 里：控制台是 GBK，会变成乱码。
> 写进一个 UTF-8 文件用 `--notes-file=说明.txt` 传（脚本会校验编码并拒绝坏字节）。

### 在面板上更新

后台 →「系统更新」→ 更新站地址填清单地址 → 保存
→ 检查更新 →（有新版本）→ 立即更新

点下去之后依次发生：

```
比对版本 → 比对清单里的 min_php（本机太旧就停在这里，不下载）
        → 下载 → 校验 SHA-256（不符直接丢弃）
        → 清单版本 vs 包内 VERSION 交叉校验（串版本就中止）
        → 备份 app/ config/ routes/ resources/ database/ public/ 到 storage/app/updates/backup-<时间>.zip
        → 进维护模式（此后访客看到 503）
        → 解压 → 逐文件覆盖（跳过 .env*、storage/、node_modules/、release/；
                              内容没变的文件直接跳过）
        → 列出待执行迁移
        → php artisan migrate --force
        → php artisan optimize:clear
        → 退出维护模式
```

### 更新期间会看到什么

- 覆盖 + 迁移那几十秒，**访客拿到的是 503 维护页**，不是 500 错误页
- 只有一次更新能跑：第二个「立即更新」会被拒绝（避免两个管理员互相踩）
- 迁移失败时页面会明说「代码是新的、表结构是旧的」，并给出修复命令
- 如果请求被服务器强杀，站点可能**卡在维护模式**：后台会显示一条红色横幅，服务器上执行
  `php artisan up` 即可恢复

### 回滚

后台「系统更新」页底部有**回滚到上一版**：把最近一份备份的代码覆盖回去。

它只回滚**代码**——数据库结构不会跟着退（新版本建过的表、加过的列都还在），新版本
新增的文件也不会被删。所以它能救"新版本起不来"，救不了"迁移写坏了数据"。

### 三条注意事项

- **不要在低配机上边跑流量边更新**：包里有 `vendor`，近七千个文件；维护模式能挡住访客，
  但覆盖本身仍然要花时间
- **数据库备份现在是自动的**：`panel:backup` 每天凌晨 3 点导出一份 `.sql.gz` 到
  `storage/app/backups/`，默认保留 7 份（`--keep=N` 可改）。它只含数据、不含建表语句，
  恢复流程见「数据库备份」一节。更新流程自带的备份只覆盖代码，两者互补
- **迁移失败别急着重装**：先看页面上的迁移输出，能修就修；修不了用「回滚到上一版」把
  代码退回去，数据库那边按备份恢复

---

## 本地开发启动（Windows）

项目自带了便携版 PHP、Composer 与 MySQL，全部放在 `D:\TZZ\tools\` 下，无需系统级安装。

```powershell
# 1. 启动 MySQL（若未在运行）
Start-Process -FilePath 'D:\TZZ\tools\mysql80\bin\mysqld.exe' `
  -ArgumentList '--defaults-file=D:\TZZ\tools\mysql80\my.ini','--console' `
  -WindowStyle Hidden

# 2. 启动 Web 服务
cd D:\TZZ\sspanel
D:\TZZ\tools\php84\php.exe artisan serve --host=127.0.0.1 --port=8000
```

打开 <http://127.0.0.1:8000>。

### 在同一台机器上同时跑 MySQL 5.7（用于兼容性验证）

`D:\TZZ\tools\mysql57\` 是一份独立的 MySQL 5.7.43 便携实例，端口 **3307**，
数据目录 `D:\TZZ\tools\mysql57-data`，与 8.0 的 3306 互不干扰：

```powershell
Start-Process -FilePath 'D:\TZZ\tools\mysql57\bin\mysqld.exe' `
  -ArgumentList '--defaults-file=D:\TZZ\tools\mysql57\my.ini','--console' `
  -WindowStyle Hidden
```

把 `.env` 的 `DB_PORT` 改成 `3307` 即可切到 5.7 上验证。

> **坑**：`artisan serve` 检测到 `.env` 变化会**自动重启自己的进程**（输出
> `Environment modified. Restarting server...`），安装程序写 `.env` 时正好会触发。
> 这不影响真实部署（Nginx + PHP-FPM 不会重启），但在本地用 `artisan serve` 测安装向导时，
> 提交表单会表现为「连接被重置」。此时改用 `php -S` 直接跑，进程不会自杀：
>
> ```powershell
> D:\TZZ\tools\php84\php.exe -S 127.0.0.1:8057 -t public public/index.php
> ```

### 演示账户

| 角色 | 邮箱 | 密码 |
| --- | --- | --- |
| 管理员 | `admin@aero.test` | `password` |
| 普通用户（林宇，标准 · Cruise 套餐） | `user@aero.test` | `password` |

演示用户的邀请码是 `AERO2024`。

### 从零重建数据库

```powershell
cd D:\TZZ\sspanel
D:\TZZ\tools\php84\php.exe artisan migrate:fresh --seed
```

### 前端资源

```powershell
cd D:\TZZ\sspanel
npm run build      # 生产构建
npm run dev        # 开发热更新
```

---

## 配置

`.env` 中的关键项（生产环境把 `APP_ENV` 设为 `production`、`APP_DEBUG` 设为 `false`、
`APP_URL` 改成真实域名）：

```dotenv
APP_NAME="Aero Panel"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://panel.example.com
APP_LOCALE=zh_CN

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=sspanel
DB_USERNAME=sspanel
DB_PASSWORD=sspanel
```

> `.env.example` 里的 `APP_KEY` 刻意留空。部署时由 `php artisan key:generate` 生成，
> 每台服务器必须不同。共用同一个密钥会让两台服务器的会话与加密数据可以互相解密。

MySQL 侧的初始化（已执行过，重建环境时参考）：

```sql
CREATE DATABASE sspanel CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'sspanel'@'127.0.0.1' IDENTIFIED BY 'sspanel';
GRANT ALL PRIVILEGES ON sspanel.* TO 'sspanel'@'127.0.0.1';
FLUSH PRIVILEGES;
```

站点名称、标语、客服邮箱存于 `settings` 表，由 `App\Models\Setting` 带缓存读取，
后台修改后即时生效（`Setting::put()` 会清缓存）。

---

## 目录导览

```
app/
├── Console/Commands/         8 个命令：PackageRelease（panel:package）、LockInstaller、
│                             UnlockInstaller（panel:lock-installer / panel:unlock-installer）、
│                             CheckRealityDest、CheckNodeLatency、NotifyExpiring、
│                             AlertOfflineNodes、BackupDatabase
├── Http/
│   ├── Controllers/
│   │   ├── Auth/            LoginController, RegisterController, PasswordResetController
│   │   ├── Admin/           Dashboard, User, Node, Plan, Order, Announcement, Ticket,
│   │   │                    Setting, Update
│   │   ├── Api/             TrafficReport（流量上报）, NodeUserList（账户下发）,
│   │   │                    NodeRegistration（兑换安装令牌）, NodeAgent（下发 agent 供自更新）
│   │   ├── HomeController
│   │   ├── DashboardController
│   │   ├── TicketController             用户端工单
│   │   ├── EmailVerificationController  验证链接落点 + 重发
│   │   ├── InstallController            网页安装程序（独立于 Inertia）
│   │   ├── PlanController               套餐列表 / 下单 / 支付
│   │   ├── SubscriptionController       订阅链接输出（base64 / clash / singbox）
│   │   ├── SubscriptionTokenController  重置订阅令牌
│   │   └── NodeInstallController        节点安装脚本出口（令牌即凭据）
│   ├── Middleware/         HandleInertiaRequests, EnsureUserIsAdmin, EnsureUserIsActive,
│   │                       RedirectToInstaller, EnsurePanelIsNotInstalled
│   └── Mail/               注册验证 / 密码找回 / 到期提醒 / 掉线告警 / 工单回复
├── Models/                 User, Node, Plan, Subscription, TrafficLog, Announcement,
│                           Ticket, TicketMessage, Setting, NodeProvisionToken,
│                           TrafficReportReceipt
├── Services/               SubscriptionLinkBuilder, SubscriptionFormats, PlanActivation,
│                           NodeProvisioner, NodeInstallScript, NodeConfigBuilder,
│                           NodeUserDirectory, RealityProbe, RealityDestChecker,
│                           NodeLatencyProbe, PanelUpdater
└── Support/                Format（字节/金额/百分比/时间）, Installer, EnvFile,
                            SiteStats（对外数字的唯一来源）, Branding, MailSettings,
                            EmailVerification, NodeProtocol, QuotaPeriod, CountryNames

resources/
├── views/installer.php     安装页（纯 PHP 模板，不依赖 Blade 缓存与 Vite）
├── node/aero-node-agent.sh 节点侧 agent（安装时写入、也由 API 下发给节点自更新）
├── views/mail/             5 套纯 HTML 邮件模板
└── js/
    ├── Layouts/            SiteLayout（官网）, AppLayout（控制台 + 后台侧栏）
    ├── Components/         BrandMark, FlashToast, MeterBar
    └── Pages/
        ├── Home.vue        首页：航班牌、套餐、网络、日志、FAQ
        ├── Auth/           Login, Register, ForgotPassword, ResetPassword
        ├── Dashboard.vue   用户控制台
        ├── Plans.vue       套餐对比
        ├── Plans/Checkout.vue  下单与支付
        ├── Tickets/        Index（列表 + 提交）, Show（对话 + 追问）
        └── Admin/          Dashboard + Users/Nodes/Plans/Orders/Announcements/
                            Tickets/Settings/Updates
```

---

## 订阅链接

每个用户在注册时生成 `sub_token`，订阅地址形如：

```
http://127.0.0.1:8000/subscription/{sub_token}
```

返回内容是 Base64 编码的链接列表（每行一个 `ss://` 或 `vless://`，取决于节点协议），
并附带标准响应头：

```
Content-Type: text/plain; charset=utf-8
Subscription-Userinfo: upload=0; download=49392123904; total=214748364800; expire=1797850483
Profile-Update-Interval: 12
```

### 给 Clash / sing-box 用的格式

**直接把订阅地址粘进客户端就行**——面板会按客户端的 User-Agent 自动给它要的格式：

| 客户端 | 拿到 |
| --- | --- |
| Clash Verge / mihomo / ClashX / FlClash / Stash | 完整 Clash YAML（`proxies` / `proxy-groups` / `rules`） |
| sing-box（SFA / SFI / SFM / SFT） | 完整 sing-box JSON（`outbounds` / `route`） |
| v2rayN / v2rayNG / Shadowrocket / 其他 | Base64 的 URI 列表 |

想强制指定格式，就在地址后面加 `?target=`（它优先于 User-Agent）：

| 参数 | 返回 | Content-Type |
| --- | --- | --- |
| （不带） | 按 User-Agent 自动选，认不出来给 Base64 | 随格式 |
| `?target=clash` | 完整 Clash / mihomo YAML | `text/yaml` |
| `?target=singbox` | 完整 sing-box JSON | `application/json` |

> 如果客户端报 `invalid type: string …, expected a YAML mapping`，说明它拿到的是
> Base64 列表却按 YAML 解析——先确认面板是不是这一版（旧版只认 `?target=`），
> 临时办法是手动在地址后加 `?target=clash`。

三种格式都带 `Subscription-Userinfo`，客户端能统一显示已用流量。账户不可用时三种格式
都返回 200 加一个**仍然合法**的空配置（Clash 只有 DIRECT、sing-box 只有 direct）——
客户端拿到坏 YAML 会直接报错，这比"没有节点"更糟。

- 流量单位是字节；`total` 为 0 时表示不限量。
- 账户被停用、已到期、或流量耗尽时，`canConnect()` 为假，返回空订阅体。
- 单条链接格式：`ss://base64(method:secret)@host:port#节点名`。
- 链接里的节点来自 `nodes` 表中 `is_active = 1` 的记录。
- **令牌可以重置**：控制台「订阅地址」面板里有「重置令牌」，重置后旧地址立即 404，需要在客户端重新导入。
  只换 `sub_token`，不动 `secret`，所以已导入的节点在客户端重新同步前仍然可用。

---

## 流量上报

节点脚本把每个用户的用量推给面板，这是流量统计的数据来源：

```
POST /api/nodes/{node_id}/traffic
Authorization: Bearer {nodes.password}
Content-Type: application/json

{
  "users": [
    { "uuid": "账户 UUID", "upload": 1048576, "download": 8388608 }
  ]
}
```

- `upload` / `download` 是**增量**字节数，服务端累加到 `users.traffic_used`，
  并写入当天的 `traffic_logs`（`recorded_on` + `node_id`）。
- 鉴权用节点自身的 `password`（创建节点时自动生成 40 位随机串），不走用户会话。
  密钥在后台「节点 → 上报」面板里可见，可在那里复制 curl 示例，**也可以在那里点「重置」轮换**。
- 已知 UUID 才计入；未知 UUID 计入 `rejected` 而不报错，便于节点批量上报。
- 单次上报最多 **1000 条**记录，单账户单次增量最多 **1 TB**；超限返回 422，
  不会写库（上限是为了防一个坏 payload 把整批事务和整站拖垮）。
- 节点被停用返回 403；密钥错误返回 401；限流 120 次/分钟。
- **幂等**：请求可带 `report_id`（≤64 字符）。同一节点用同一个 id 重复上报时，
  第二次返回 `{"duplicate": true, "accepted": 0, "bytes": 0}` 且**不再计量**——
  节点是「本地 spool + 失败重试」的，面板收下了但响应丢了会重发同一批，
  没有这个键就是重复计费。老 agent 不带 id 仍然照常计量（向后兼容）。

响应示例：

```json
{ "accepted": 1, "bytes": 9437184, "rejected": 0, "report_id": "..." }
```

重放时：

```json
{ "duplicate": true, "accepted": 0, "bytes": 0, "rejected": 0, "report_id": "..." }
```

---

## 邮件（SMTP）

后台 →「站点设置」→「邮件（SMTP）」面板，填完点**保存邮件设置**，再点**发送测试邮件**
（发到当前登录管理员的邮箱）确认能收到。

| 填什么 | 说明 |
| --- | --- |
| SMTP 主机 | 服务商给的服务器名，如 `smtp.qq.com` |
| 端口 | 465（SSL）或 587（STARTTLS） |
| 加密方式 | 与端口配套：465 选 `ssl`，587 选 `tls`，25 选 `none` |
| 用户名 | 通常是完整邮箱地址 |
| 密码 / 授权码 | **多数邮箱要用「授权码」，不是登录密码** |
| 发件地址 | 必须和用户名一致，否则服务商会拒发 |
| 发件人名称 | 收件人看到的显示名 |

常见服务商（以服务商文档为准）：

| 服务商 | 主机 | 端口 | 加密 |
| --- | --- | --- | --- |
| QQ 邮箱 | `smtp.qq.com` | 465 | ssl |
| 163 邮箱 | `smtp.163.com` | 465 | ssl |
| 腾讯企业邮 | `smtp.exmail.qq.com` | 465 | ssl |
| 阿里云企业邮 | `smtp.qiye.aliyun.com` | 465 | ssl |
| Gmail | `smtp.gmail.com` | 587 | tls |

> **发不出去时先看这三条**：① 端口与加密方式没配对（465 配 `tls` 会一直超时）；
> ② 用的是登录密码而不是授权码；③ 发件地址和账号不是同一个邮箱，被服务商拒发。
> 具体错误会原样显示在页面上，不会只丢一个 500。

**报 `535` 认证失败、怎么调都不行时**，在服务器上跑一条命令就能定位：

```bash
php artisan panel:mail-test --check-only   # 只测连通与认证，不发信
```

它会按 `[连接] → [EHLO] → [STARTTLS] → [AUTH LOGIN]` 逐步打印服务器的原文，
哪一步红就是哪一环的问题。去掉 `--check-only` 会再真发一封测试邮件（默认发给
最早的管理员，可用 `--to=` 指定）。

> 还有一个看不见的坑：授权码从网页/短信复制时**尾部常带一个空格或换行**。
> 面板现在会在保存和读取时都 `trim()`，所以已经存坏的密码也会自动恢复——
> 升级到这个版本后不用重新填一遍。

### 忘记密码

登录页的「忘记密码？」→ 填注册邮箱 → 收信 → 点链接设置新密码。

- 链接 **60 分钟**有效、**一次性**（令牌由 Laravel 的密码代理管理）
- 重置成功会**踢掉该账号的所有旧会话**和 remember-me 令牌——密码泄露时这一步不能少
- 未验证的账号重置完会顺带标记为已验证（能重置就证明持有这个邮箱），
  否则开了「强制验证」之后重置完还是登不进
- 页面提示永远是"如果该邮箱已注册，邮件已发出"，**不区分邮箱是否存在**，
  否则这个接口就成了账号探测器

配好之后，**注册是否必须验证邮箱**由同一个面板的开关决定，默认关闭：

- 关闭：注册即用，同时会发一封验证邮件（点不点都不影响）
- 打开：注册后不登录，必须点邮件里的链接（48 小时有效）；登录页有「重新发送」
- 开关只在 SMTP 配置完整时生效，避免一次手滑把全站（包括你自己）锁在门外
- **打开前注意**：开关关闭期间注册的账号都没验证过，一开就全部登录失败

---

## 配额周期（年付按月给额度）

套餐里有个**配额恢复周期（天）**：填 30 就是"每 30 天把本期已用流量清零一次"。

- **月付套餐填 0 就行**：到期重买本身就会清零，再叠一个 30 天周期等于没做
- 典型用法是年付：`时长 365` + `恢复周期 30` + `流量 200`，客户每月有 200 GB
- 恢复是**懒触发**的：客户端轮询订阅、或客户打开控制台时到点就恢复，**不需要 cron**
- 账户过期后不再恢复（恢复也连不上）
- 恢复时会重新允许发一次「流量将尽」提醒

> 为什么要懒触发而不是定时任务：额度恢复是**收了钱**的承诺，不能依赖运维记不记得
> 配计划任务。订阅接口每 12 小时被客户端轮询一次，是最可靠的触发点。

---

## 数据库备份

`panel:backup` 每天凌晨 3 点跑（需要 cron，见「定时任务」），也可以手动执行：

```bash
php artisan panel:backup                 # 导出并保留最近 7 份
php artisan panel:backup --keep=30       # 保留 30 份
php artisan panel:backup --dry-run       # 只列出会导出哪些表、各多少行
```

产物在 `storage/app/backups/db-<时间>.sql.gz`。

**它是"数据备份"，不是"整库快照"**：

- 只导出 `INSERT`，**不含建表语句**——表结构以 `database/migrations` 为准
- 跳过 `cache` / `cache_locks` / `sessions`（可重建，`sessions` 还特别大）
- 用 `cursor()` 流式读取，不会把整张 `traffic_logs` 读进内存

### 怎么恢复

1. 新建一个**空库**（不要往已经建好表的库里灌，`migrations` 表会撞主键）
2. 解压并导入：`gunzip -c db-2026xxxx.sql.gz | mysql -u 用户 -p 库名`
3. 如果是从更早的版本恢复，确认 `storage/app/` 里的 `.env` 仍然指向这个库

> 恢复的正确顺序是「**先建空库 → 再灌数据**」。往已有数据的库里灌会失败，这不是
> 备份坏了——`migrations` 表记录了哪些迁移跑过，它自己也在备份里。

---

## 测试

```powershell
cd D:\TZZ\sspanel
D:\TZZ\tools\php84\php.exe artisan test
```

覆盖 432 个用例（2062 个断言）：首页渲染、首页统计随数据库变化、套餐订阅数取自真实已付订单、
注册、登录、登录页实时统计、停用拒登、停用账户当场吊销会话（含 remember-me）、
登录 / 注册 / 下单 / 订阅轮询限流、
下单支付、余额不足与透支、免费套餐发货与每账户一次领取上限、续费叠加剩余天数、
取消单不可支付、订单二次发放、订单号碰撞重试、越权支付、订阅端点（正常 / 过期 /
未知 token）、后台权限、用户 / 节点 / 公告 / 订单写操作（含改单不清零剩余天数、
只改状态不清空配额）、后台搜索通配符与超长词、金额列上限、
节点密钥与订阅令牌轮换、控制台数据契约、30 天曲线按天求和与展示时区分桶、登录元数据、
邀请计数、后台列表查询数上限、流量上报（累加 / 鉴权 / 停用节点 / 未知 UUID / 重复 UUID /
批量与单值上限 / 参数校验 / 仪表盘联动）、字节格式化边界（整百 GB 不再显示成 1 GB、亚字节不崩）、
安装程序（未装重定向 / 环境检查 / 锁后 404 / 缺少表单令牌 / 令牌不可重放 / 令牌不被陌生人覆盖 /
可见的站点地址 / 半装识别与重建 / 打包校验失败即非零退出 /
字段校验 / `.env` 转义往返 / 中断后续装 / 错误密码不能顶替管理员 / 数据库版本下限与 5.7 判定）。

测试默认跑在 SQLite 内存库上（见 `phpunit.xml`），不依赖 MySQL，因此不会污染开发数据。
**全量 432 个用例目前只在 SQLite 上跑过**；此前那批 50 个用例已在真实 MySQL 5.7.43
与 8.0.29 上跑通，见下一节。

---

## 数据库版本支持

支持 **MySQL 5.7 及以上**，以及 MariaDB。5.7 与 8.0 都用真实实例实测过，不是"理论上兼容"。

| 数据库 | 状态 | 实测内容 |
| --- | --- | --- |
| MySQL 8.0.29 | 已验证 | 4 个迁移、50 个用例、完整安装流程、登录后台 |
| MySQL 5.7.43 | 已验证 | 同上，全部通过 |
| MySQL 5.7.0–5.7.42 | 未逐一实测 | 代码下限是 5.7.0，且安装前会做索引能力探测；只要探测通过即可安装 |
| MariaDB 10.x / 11.x | 未实测 | 版本判定按 MariaDB 分支放行（其自身版本号为 10.x/11.x） |
| MySQL 5.6 及以下 | **不支持** | 安装程序会直接拒绝，并提示升级 |

### 5.7 上唯一需要留意的服务器配置

本面板有多个 `varchar(255)` 索引（`users.email` 是唯一索引）。在 utf8mb4 下这需要
**3072 字节**的索引上限：

- **MySQL 8.0** 默认满足，无需任何配置。
- **MySQL 5.7** 必须同时满足下面三项，否则第一条迁移就会失败并报
  `Specified key was too long; max key length is 767 bytes`：

```ini
[mysqld]
innodb_large_prefix=ON          # 5.7 默认已是 ON，但部分镜像会关掉
innodb_file_format=Barracuda
innodb_default_row_format=dynamic
```

宝塔软件商店安装的 MySQL 5.7 默认就是这个配置，通常不用改。如果你的 5.7 被改过，
安装程序会在**写 `.env` 之前**先探测一次（临时建一张带 `varchar(255)` 唯一索引的表再删掉），
探测不通过就直接给出中文修复提示，而不是让 `migrate` 跑到一半留下半个表结构。

> 实测过这一点：把 5.7 的 `innodb_large_prefix` 关掉后，安装程序按预期拒绝安装，
> 并提示修改 `my.cnf`；恢复配置后同一套流程立即通过。

---

## 设计系统

配色与排版定义在 `resources/css/app.css` 的 `@theme` 中：

| 令牌 | 值 | 用途 |
| --- | --- | --- |
| `ink-950 / 900 / 850 / 800 / 700 / 600` | 深墨蓝渐层 | 背景、面板、分隔线 |
| `paper` / `muted` / `faint` | 白 / 灰 / 暗灰 | 正文、次要文字、辅助信息 |
| `flare` | `#ff8a4c` | 主操作、强调、选中态 |
| `signal` | `#37d6a8` | 在线、正常、已支付 |
| `warn` / `danger` | 琥珀 / 红 | 待处理、异常 |

通用类：`.panel` `.panel-header` `.panel-body` `.label` `.data` `.stat-value` `.btn*`
`.input` `.select` `.field-label` `.badge*` `.table` `.meter*` `.rail-link` `.enter*`。

---

## 已知边界

- 支付是模拟的，没有对接真实网关，也没有回调验签。
- **退款退到余额，不回收服务周期**：后台订单页的「退款」把钱退回用户余额（这个面板
  的支付是模拟的，没有真实网关可退），订单标记为 `refunded`。已经发出的套餐周期与
  配额**不会**被回收——客户可能已经用掉一部分，硬回收等于按全额退款只退一半服务。
  要立即停服请到用户页停用账户。已退款的订单不能再改状态，避免凭空多出一份服务。
- 流量上报接口已实现，节点侧的采集由安装脚本自带的 `aero-node-agent.sh` 完成（见
  [开发文档 §10.3](docs/DEVELOPMENT.md)）。自己写 agent 时按下面的协议对接即可，
  但 spool 与 `report_id` 幂等要自己处理。
- 上报**有幂等**：带 `report_id` 的重放不会重复计量（回执保留 7 天）。
  单次上报限 1000 条、单账户单次限 1 TB，超限返回 422 且不写库。
- 工单没有附件、没有站内通知：**客服回复会发邮件给用户**，但用户追问不会通知客服，
  也没有"客服分配"和"未读标记"。
- **sing-box 内核的节点暂时不计量**：它的 `v2ray_api` 是 gRPC，bash agent 读不了，需要一个小助手（计划中）。在那之前 sing-box 节点能连、能下发，但面板上的「已用流量」不会涨。要计量请用 Xray 内核。\n- **NAT 后面的节点**要单独填「对外端口」：`端口` 是节点上 Xray 的监听端口（外网不可达），
  `对外端口` 才是客户端连的。填错的表现是"客户端全部超时、面板延迟测不了、而节点显示在线"。
  一个 NAT 映射只能对应一个端口，**一台机器仍然只能跑一个节点**。
- **延迟是"面板到节点"的，不是"客户到节点"的**：两者可能差很远（面板在国内、客户在
  海外时尤其明显）。它只能说明机器还活着、网络路径没断，不能当测速用。
- **套餐里的「设备数」与「限速」仍是展示**：`device_limit` / `speed_limit_mbps` 会印在
  套餐页上，但套餐级的差异化限速没有实现。节点侧现在支持**按源 IP** 的连接数与带宽
  上限（`PANEL_NODE_CONN_LIMIT` / `PANEL_NODE_RATE_MBPS`，0 = 不限，默认关）：它是对
  "设备数 / 限速"的近似，且**全节点统一**——同一个用户在 3 台设备上就有 3 份额度。
  按账号的精确整形要在内核里做令牌桶，面板这边不假装能管。
- 邮件：后台可配 SMTP，注册验证邮件与**密码找回**都走它。发信是同步的，没有队列
  重试——SMTP 挂了就是这封信没发出去，用户可以在登录页 / 忘记密码页重试。
- 邮件验证是**可选**的：默认关闭，注册后直接可用；打开后未验证不能登录。开关只在
  SMTP 配置完整时才生效（否则会把所有人锁在门外）。
- **打开「强制验证」会让已有账户登不上**：开关关闭期间注册的用户都没有验证过。
  建议顺序是「先配 SMTP → 先发一轮验证 → 再开开关」，或者只在新站启用。没有批量
  「标记为已验证」的按钮，补救要改库（`users.email_verified_at`）。
- 节点协议支持 Shadowsocks / VLESS + REALITY / VLESS + WebSocket。订阅有三种格式：
  Base64 URI 列表、Clash / mihomo YAML、sing-box JSON；**没有**做 v2rayN 那套
  base64 + `#remarks` 的方言变体（各家实现不一致，收益不大）。
- **REALITY 只走 TCP，没有 UDP**：游戏与 QUIC 会受影响，需要 UDP 的客户仍应用
  Shadowsocks 节点。REALITY 节点默认占 443，且必须独占（nginx 让开）。
- REALITY 的伪装目标（`dest`）需要真实可达、支持 TLS 1.3、证书覆盖 `serverNames`；
  选错会让握手自己暴露。`panel:check-reality` 每小时探一次并写回后台，但**它只
  告诉你目标坏了，不会自动换一个**。
- REALITY 密钥由面板用 libsodium 生成（与 `xray x25519` 同格式），后台可以一键
  轮换；**换密钥等于换节点**，已发出的订阅链接会全部失效，客户端必须重新导入。
- 未做队列消费者，`jobs` 表为空转。
- **安装程序只支持 MySQL/MariaDB**（`pdo_mysql`），SQLite / PostgreSQL 虽然 Laravel
  支持，但安装页只写了 MySQL 的连接测试与建库逻辑。
- 安装程序不会配置 Web 服务器（运行目录、伪静态、SSL 仍需在宝塔里手动设一次），
  也不会自动创建 MySQL 用户——它只用你给的那个账号，需要建库权限时得自己勾选并确认。
- 安装程序的「如果数据库尚不存在则创建」要求该 MySQL 账号有 `CREATE` 权限；
  宝塔默认建的站点账号只对自己的库有权限，这时请先在宝塔里建好空库。
- 数据库支持 MySQL 5.7+ 与 8.0+；**MySQL 5.6 及以下不支持**（5.6 的 InnoDB
  在此配置下放不下 utf8mb4 的 `varchar(255)` 唯一索引），安装程序会直接拒绝。
- **MariaDB 未实测**：代码路径按 MariaDB 分支放行，但没有在真实 MariaDB 上跑过迁移。
- 发布包体积约 9 MB（含 `vendor/` 与 `public/build/`），没有做增量更新，
  每次更新都是整包替换。

### 本次改动的验证范围

诚实说明：以下都是**实际跑过**的。

**MySQL 5.7 支持（本轮）**，用的是官方 `mysql-5.7.43-winx64.zip` 真实实例：

- 4 个迁移文件在 5.7.43 上 `migrate:fresh` 全部成功，17 张表建齐，
  `users.email` 等 `varchar(255)` 唯一索引均正常创建，行格式为 `Dynamic`。
- 同一套 **50 个用例 / 252 个断言**在 5.7.43 上跑通，且确认连接真的是 5.7
  （运行时读到 `version=5.7.43`、`sql_mode` 为 Laravel 对 <8.0.11 下发的
  `ONLY_FULL_GROUP_BY,...,NO_AUTO_CREATE_USER,...` 那一版），不是被 `.env` 悄悄指回 8.0。
- 网页安装程序在 5.7.43 上完整跑通：建库 → 4 个迁移 → 建管理员 → 写配置 → 写锁，
  成功后 `/install` 返回 404。
- 安装完成后首页显示的统计是**真实空值**（`total_users=1, nodes_total=0,
  traffic_total="0 B"`），确认没有预设数据。
- 登录 → `/admin`、`/admin/users`、`/admin/nodes`、`/admin/plans`、`/admin/orders`、
  `/admin/announcements`、`/dashboard` 全部 200；
  在 5.7 的 `ONLY_FULL_GROUP_BY` 下，仪表盘的 `SUM`/`GROUP BY` 聚合与 14 天
  趋势序列均正常返回。
- 订阅端点 `/subscription/{token}` 在 5.7 上返回 200、正确的
  `Subscription-Userinfo` 与 base64 节点列表。
- **反向验证**：把 5.7 的 `innodb_large_prefix` 关掉后，安装程序在写 `.env` **之前**
  就拒绝安装并给出中文修复提示；恢复配置后同一流程立即通过。这条路径有单元测试覆盖
  （`supportsServerVersion` 判定 5.5/5.6/5.7/8.0/8.4/MariaDB）。
- 回归确认：同样 50 个用例在 MySQL 8.0.29 上仍然全通过，新加的预检没有影响 8.0。

**此前已完成的安装程序部分**：

- 在隔离目录（`D:\TZZ\_installtest`）用真实 MySQL 8.0.29 完整安装成功：
  建库 → 迁移 4 个迁移文件 → 创建管理员 → 写锁，全部由 `/install` 的表单驱动。
- 安装后 `/install` 返回 404，`/`、`/login`、`/admin` 返回 200，
  用安装时设置的账户登录成功并进入后台。
- 后台仪表盘显示 `users=1, nodes=0, plans=0`，确认**没有导入任何演示数据**。
- 错误路径：密码错误 → `1045` 中文提示；库名被占用且已有账户 → 拒绝安装；
  10 个字段的校验错误一次性列出；缺少表单令牌 → 拒绝；令牌重放 → 拒绝。
- 解压 `panel:package` 产物到全新目录（`D:\TZZ\_ziptest`）后重复上述安装，
  同样成功；`public/build` 的 JS/CSS 均返回 200，全程没有 Node.js。

没有验证的部分：

- **没有在 MariaDB 上实测**。版本判定里 MariaDB 走的是放行分支，但没有跑过迁移。
- 没在真实的宝塔 + Nginx + PHP-FPM 环境里跑过（本地是 `php -S` 内置服务器），
  也没测过 HTTPS 下的安装、大流量迁移耗时、以及 Nginx `client_max_body_size`
  之类的限制对安装表单的影响（表单很小，理论上不触发）。
- 5.7 的验证是在 Windows 便携实例上做的，没有覆盖 Linux 下 5.7 的
  `innodb_file_format` / `large_prefix` 各种历史默认值组合；因此才加了运行时探测，
  而不是只靠版本号判断。


---

## 许可

MIT。
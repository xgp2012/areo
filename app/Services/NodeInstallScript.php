<?php

namespace App\Services;

use App\Models\NodeProvisionToken;
use App\Support\NodeProtocol;

/**
 * Renders the `curl … | bash` installer for a fresh node server.
 *
 * The script is deliberately dependency-light: bash, curl, jq, systemd and a
 * package manager. It installs Xray (official installer first, direct release
 * download as a fallback), registers the node with the panel, then drops an
 * agent that keeps the account list and the traffic counters in step.
 *
 * The agent carries no configuration logic of its own: the panel hands it a
 * finished Xray config, so what runs on the node is exactly what
 * {@see NodeConfigBuilder} produced and the tests covered.
 *
 * Everything that differs per node is substituted into the nowdoc below, so
 * the served script needs no arguments and no second request to find out what
 * it is supposed to install.
 */
final class NodeInstallScript
{
    public function render(NodeProvisionToken $token, string $panelUrl): string
    {
        return strtr($this->template(), [
            '__PANEL_URL__' => $this->singleQuoteSafe(rtrim($panelUrl, '/')),
            '__TOKEN__' => $this->singleQuoteSafe($token->token),
            '__NODE_NAME__' => $this->singleQuoteSafe($token->name),
            '__NODE_PORT__' => (string) $token->port,
            '__NODE_METHOD__' => $this->singleQuoteSafe($token->method),
            '__NODE_PROTOCOL__' => $this->singleQuoteSafe(NodeProtocol::label($token->protocol)),
            '__NODE_REALITY__' => $token->protocol === NodeProtocol::VLESS_REALITY ? '1' : '0',
            '__XRAY_INSTALL_SCRIPT__' => $this->singleQuoteSafe((string) config('panel.node.install_script')),
            '__XRAY_DOWNLOAD_BASE__' => $this->singleQuoteSafe((string) config('panel.node.download_base')),
            '__XRAY_RELEASE_API__' => $this->singleQuoteSafe((string) config('panel.node.release_api')),
        ]);
    }

    /** Values land inside single quotes, so a stray quote must not escape. */
    private function singleQuoteSafe(string $value): string
    {
        return str_replace(["'", "\n", "\r"], '', $value);
    }

    private function template(): string
    {
        return <<<'BASH'
#!/usr/bin/env bash
#
# Aero Panel node installer.
#
# Installs Xray, registers this server with the panel using a single-use token,
# and starts an agent that keeps the account list and traffic counters in sync.
# Safe to re-run, but the token is spent after the first successful register.
#
set -euo pipefail

PANEL_URL='__PANEL_URL__'
PROVISION_TOKEN='__TOKEN__'
NODE_NAME='__NODE_NAME__'
NODE_PORT='__NODE_PORT__'
NODE_METHOD='__NODE_METHOD__'
NODE_PROTOCOL='__NODE_PROTOCOL__'
NODE_IS_REALITY='__NODE_REALITY__'

# 加密方式只对 shadowsocks 有意义；VLESS 节点打印它是误导。
NODE_LABEL="$NODE_PROTOCOL"
[ "$NODE_IS_REALITY" = "1" ] || NODE_LABEL="$NODE_LABEL / $NODE_METHOD"

# Where the kernel comes from. Overridable so a mirror can be used without
# editing this file, because GitHub is not reachable from every server.
#
# 默认值必须先落进一个变量再引用：把默认值直接塞在 `:-` 后面、并用单引号包起来时，
# 双引号里那对单引号是**字面字符**（不会被当成引号去掉），于是 curl 收到的是
# 'https://…'（带引号），报 "URL rejected: Port number was not a decimal number
# between 0 and 65535"，整个节点安装会卡在「安装 Xray」这一步。
XRAY_INSTALL_SCRIPT_DEFAULT='__XRAY_INSTALL_SCRIPT__'
XRAY_DOWNLOAD_BASE_DEFAULT='__XRAY_DOWNLOAD_BASE__'
XRAY_RELEASE_API_DEFAULT='__XRAY_RELEASE_API__'

XRAY_INSTALL_SCRIPT="${XRAY_INSTALL_SCRIPT:-$XRAY_INSTALL_SCRIPT_DEFAULT}"
XRAY_DOWNLOAD_BASE="${XRAY_DOWNLOAD_BASE:-$XRAY_DOWNLOAD_BASE_DEFAULT}"
XRAY_RELEASE_API="${XRAY_RELEASE_API:-$XRAY_RELEASE_API_DEFAULT}"

AGENT_PATH=/usr/local/bin/aero-node-agent.sh
CONF_DIR=/etc/aero-node
XRAY_CONFIG=/usr/local/etc/xray/config.json

log() { printf '\033[36m[aero]\033[0m %s\n' "$*"; }
warn() { printf '\033[33m[aero]\033[0m %s\n' "$*" >&2; }
die() { printf '\033[31m[aero]\033[0m %s\n' "$*" >&2; exit 1; }

# --------------------------------------------------------------------------
# Preconditions
# --------------------------------------------------------------------------
[ "${EUID:-$(id -u)}" -eq 0 ] || die "请用 root 运行：curl … | sudo bash"
command -v systemctl >/dev/null 2>&1 || die "需要 systemd（本脚本按 systemd 管理服务）"
command -v curl >/dev/null 2>&1 || die "缺少 curl，请先安装：apt install -y curl"

# The install token is a bearer credential, and the agent keeps reporting over
# the same channel. Over plain HTTP both are readable by anything on the path.
case "$PANEL_URL" in
    https://*) ;;
    *)
        if [ "${ALLOW_INSECURE:-0}" != "1" ]; then
            die "面板地址不是 HTTPS（${PANEL_URL}）：安装令牌与上报密钥会明文过网。确需如此请用 ALLOW_INSECURE=1 重跑。"
        fi
        warn "面板地址不是 HTTPS，安装令牌与上报密钥可能被窃听。"
        ;;
esac

# REALITY 最不显眼的端口就是 443，而 443 常常已经给了 nginx 或别的服务。
# 这里只警告不阻断：占用方可能是可以腾走的，硬失败会让运营者以为装不上。
if [ "$NODE_IS_REALITY" = "1" ] && command -v ss >/dev/null 2>&1; then
    if ss -lntH "sport = :${NODE_PORT}" 2>/dev/null | grep -q .; then
        warn "端口 ${NODE_PORT} 已被占用：$(ss -lntH "sport = :${NODE_PORT}" 2>/dev/null | head -n1)"
        warn "REALITY 需要独占这个端口，否则 Xray 起不来、节点会一直显示离线。"
    fi
fi

# --------------------------------------------------------------------------
# Packages. Every call is fed /dev/null because this script itself arrives on
# stdin via `curl | bash`; an interactive apt would otherwise swallow the rest
# of the script.
# --------------------------------------------------------------------------
install_packages() {
    if command -v apt-get >/dev/null 2>&1; then
        DEBIAN_FRONTEND=noninteractive apt-get update -qq < /dev/null
        DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends "$@" < /dev/null
    elif command -v dnf >/dev/null 2>&1; then
        dnf install -y -q "$@" < /dev/null
    elif command -v yum >/dev/null 2>&1; then
        yum install -y -q "$@" < /dev/null
    else
        die "无法识别的包管理器，请手动安装：$*"
    fi
}

MISSING=""
for pkg in jq unzip; do
    command -v "$pkg" >/dev/null 2>&1 || MISSING="$MISSING $pkg"
done
if [ -n "$MISSING" ]; then
    log "安装依赖：$MISSING"
    install_packages $MISSING
fi

# --------------------------------------------------------------------------
# Xray
# --------------------------------------------------------------------------
# 官方安装脚本：先落盘，再执行。
#
# 两件事不能省：
#   1. 不能把 "$(curl …)" 直接喂给 bash —— 下载失败时命令替换是空串，而
#      `bash -c ""` 返回 0，于是"下载失败"被当成"安装成功"，流程一路走到
#      回退分支，最后报一个和真实原因无关的错（"无法确定 Xray 版本"）。
#   2. 必须 < /dev/null —— 本脚本自己就是从 stdin 喂进来的（curl … | bash），
#      安装脚本里的 apt 会抢走剩余的 stdin，后面的命令就全不执行了。
install_xray_official() {
    local script rc
    script=$(mktemp)

    if ! curl -fsSL --max-time 60 -o "$script" "$XRAY_INSTALL_SCRIPT"; then
        warn "下载官方安装脚本失败：${XRAY_INSTALL_SCRIPT}"
        rm -f "$script"
        return 1
    fi

    if [ ! -s "$script" ]; then
        warn "官方安装脚本内容为空：${XRAY_INSTALL_SCRIPT}"
        rm -f "$script"
        return 1
    fi

    rc=0
    bash "$script" @ install < /dev/null || rc=$?
    rm -f "$script"

    return "$rc"
}

install_xray_fallback() {
    local arch version tmp
    case "$(uname -m)" in
        x86_64|amd64) arch=64 ;;
        aarch64|arm64) arch=arm64-v8a ;;
        armv7l) arch=arm32-v7a ;;
        *) die "不支持的架构：$(uname -m)" ;;
    esac

    version="${XRAY_VERSION:-}"
    if [ -z "$version" ]; then
        version=$(curl -fsSL --max-time 20 "$XRAY_RELEASE_API" \
            | jq -r '.tag_name // empty' 2>/dev/null || true)
        [ -n "$version" ] || warn "无法从 ${XRAY_RELEASE_API} 取得最新版本号"
    fi
    [ -n "$version" ] || die "无法确定 Xray 版本，请设置 XRAY_VERSION 后重试"

    tmp=$(mktemp -d)
    curl -fsSL --max-time 180 -o "$tmp/xray.zip" \
        "${XRAY_DOWNLOAD_BASE}/${version}/Xray-linux-${arch}.zip" \
        || die "下载 Xray 失败，请检查服务器能否访问 ${XRAY_DOWNLOAD_BASE}"
    unzip -oq "$tmp/xray.zip" -d "$tmp/x" || die "解压 Xray 失败"
    install -m 0755 "$tmp/x/xray" /usr/local/bin/xray
    rm -rf "$tmp"

    mkdir -p "$(dirname "$XRAY_CONFIG")"
    cat > /etc/systemd/system/xray.service <<'UNIT'
[Unit]
Description=Xray Service
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
ExecStart=/usr/local/bin/xray run -config /usr/local/etc/xray/config.json
Restart=on-failure
RestartSec=5
LimitNOFILE=1048576

[Install]
WantedBy=multi-user.target
UNIT
    systemctl daemon-reload
}

if command -v xray >/dev/null 2>&1; then
    log "已检测到 Xray：$(xray version | head -n1)"
else
    log "安装 Xray…"
    if ! install_xray_official; then
        warn "官方安装脚本失败，改用直接下载"
        install_xray_fallback
    fi
    command -v xray >/dev/null 2>&1 || install_xray_fallback
fi

# 注册前硬校验内核真的在。没有这一步时，下载/安装"看起来成功"但二进制缺失，
# 脚本会继续注册，最后得到一台「在线但没有内核」的节点：面板显示一切正常，
# 客户端一条都连不上，而原因在几小时之后才会被发现。
if ! command -v xray >/dev/null 2>&1 || ! xray version >/dev/null 2>&1; then
    die "Xray 没有装上（找不到可用的 /usr/local/bin/xray）。已中止注册：先装好内核再重跑本命令，否则会得到一台「在线但连不上」的节点。"
fi
log "内核就绪：$(xray version | head -n1)"

# --------------------------------------------------------------------------
# Register with the panel
# --------------------------------------------------------------------------
log "向面板注册节点…"

# 服务器最清楚自己在哪：按出口 IP 猜一次国家，运营者就不必填表。
# 探测失败必须静默跳过——内网机、只连内网出口的机器很常见，不能因为没外网就装不上；
# 面板那边会保留 XX 占位码，之后在后台改即可。
COUNTRY=$(curl -fsS --max-time 3 https://ipinfo.io/country 2>/dev/null | tr -d '\n' | tr 'a-z' 'A-Z' || true)

# jq builds the body so a hostname containing a quote cannot break the JSON.
# 国家码用 jq 的条件表达式拼，不拼字符串：探测到的内容来自外部接口，只能当数据。
PAYLOAD=$(jq -n --arg token "$PROVISION_TOKEN" --arg host "${NODE_HOST:-}" --arg country "${COUNTRY:-}" \
    '{token: $token}
     + (if $host == "" then {} else {host: $host} end)
     + (if ($country | test("^[A-Z]{2}$")) then {country: $country} else {} end)')

BODY=$(mktemp)
CODE=$(curl -sS --max-time 30 -o "$BODY" -w '%{http_code}' \
    -X POST "${PANEL_URL}/api/nodes/register" \
    -H 'Content-Type: application/json' \
    -H 'Accept: application/json' \
    -d "$PAYLOAD" || true)

case "$CODE" in
    200|201) ;;
    404) die "安装令牌无效或已使用。请回到面板重新生成安装命令。" ;;
    429) die "请求过于频繁，请稍后再试。" ;;
    *)   die "面板返回 HTTP ${CODE}：$(cat "$BODY")" ;;
esac

RESPONSE=$(cat "$BODY")
rm -f "$BODY"

NODE_ID=$(printf '%s' "$RESPONSE" | jq -r '.node.id // empty')
NODE_HOST_REPORTED=$(printf '%s' "$RESPONSE" | jq -r '.node.host // empty')
REPORT_TOKEN=$(printf '%s' "$RESPONSE" | jq -r '.report_token // empty')
REPORT_URL=$(printf '%s' "$RESPONSE" | jq -r '.report_url // empty')
USERS_URL=$(printf '%s' "$RESPONSE" | jq -r '.users_url // empty')
XRAY_API=$(printf '%s' "$RESPONSE" | jq -r '.xray_api // empty')

[ -n "$NODE_ID" ] && [ -n "$REPORT_TOKEN" ] && [ -n "$REPORT_URL" ] && [ -n "$USERS_URL" ] \
    || die "面板响应缺少必要字段：$RESPONSE"

log "节点已注册：#${NODE_ID} ${NODE_NAME}（端口 ${NODE_PORT} / ${NODE_LABEL}）"
log "面板记录的地址：${NODE_HOST_REPORTED}"
log "地址不对（CDN / 反代后面很常见）时：用 NODE_HOST=你的域名 重跑，或直接在后台改该节点的「主机」。"

mkdir -p "$(dirname "$XRAY_CONFIG")" "$CONF_DIR"

# --------------------------------------------------------------------------
# Agent
# --------------------------------------------------------------------------
cat > "${CONF_DIR}/agent.env" <<ENV
PANEL_URL='${PANEL_URL}'
NODE_ID='${NODE_ID}'
REPORT_URL='${REPORT_URL}'
REPORT_TOKEN='${REPORT_TOKEN}'
USERS_URL='${USERS_URL}'
XRAY_API='${XRAY_API}'
SYNC_INTERVAL=60
ENV
chmod 600 "${CONF_DIR}/agent.env"

cat > "$AGENT_PATH" <<'AGENT'
#!/usr/bin/env bash
#
# Aero Panel node agent: applies the config the panel hands out and forwards
# per-account traffic deltas. Driven by /etc/aero-node/agent.env.
#
set -uo pipefail

# shellcheck disable=SC1091
. /etc/aero-node/agent.env

XRAY_CONFIG=/usr/local/etc/xray/config.json
REVISION_FILE=/etc/aero-node/users.revision
AUTH_FAIL_FILE=/etc/aero-node/auth-failures
SPOOL_FILE=/etc/aero-node/spool.tsv
SYNC_INTERVAL="${SYNC_INTERVAL:-60}"

log() { printf '[aero-agent] %s\n' "$*"; }

ensure_running() {
    if ! systemctl is-active --quiet xray; then
        log "Xray 未在运行，尝试启动"
        systemctl start xray || log "启动失败，下一轮重试"
    fi
}

# --------------------------------------------------------------------------
# Config. The poll doubles as a heartbeat: the panel stamps nodes.last_seen_at
# on every request, which is how "online" is decided.
#
# `If-None-Match` makes the steady state a 304 with no body; without it every
# node re-downloaded the whole client list once a minute.
# --------------------------------------------------------------------------
apply_config() {
    local revision body code tmp accounts test_output
    local -a headers=(-H "Authorization: Bearer ${REPORT_TOKEN}" -H 'Accept: application/json')

    # 内核状态跟着每次轮询一起上报：面板只有拿到它，才能区分「agent 活着」
    # 和「Xray 真的在跑」——否则内核崩了，节点照样显示"在线"。
    local kernel=running
    systemctl is-active --quiet xray || kernel=stopped
    headers+=(-H "X-Kernel-State: ${kernel}")

    revision=$(cat "$REVISION_FILE" 2>/dev/null || true)
    if [ -n "$revision" ]; then
        headers+=(-H "If-None-Match: \"${revision}\"")
    fi

    body=$(mktemp)
    code=$(curl -sS --max-time 20 -o "$body" -w '%{http_code}' "${headers[@]}" "${USERS_URL}" || echo 000)

    case "$code" in
        304)
            rm -f "$body"
            rm -f "$AUTH_FAIL_FILE"
            ensure_running
            return 0
            ;;
        200) rm -f "$AUTH_FAIL_FILE" ;;
        000)
            rm -f "$body"
            log "无法连接面板"
            ensure_running
            return 1
            ;;
        401|403)
            rm -f "$body"
            # 密钥失效通常意味着这个节点在面板上被删了或停用了。继续无限重试只会
            # 每分钟打一次 401，把面板日志刷满、也把本机 CPU 白烧。
            # 连续失败 5 次（约 5 分钟）就停掉自己，等人来处理。
            failures=$(cat "$AUTH_FAIL_FILE" 2>/dev/null || echo 0)
            failures=$((failures + 1))
            printf '%s' "$failures" > "$AUTH_FAIL_FILE"

            if [ "$failures" -ge 5 ]; then
                log "面板连续 ${failures} 次拒绝本节点（HTTP ${code}）：可能已在面板上被删除或停用。"
                log "agent 停止并禁用，重新安装请再执行一次面板给出的安装命令。"
                systemctl disable --now aero-node >/dev/null 2>&1 || true
                exit 0
            fi

            log "面板拒绝本节点（HTTP ${code}，第 ${failures}/5 次）"
            ensure_running
            return 1
            ;;
        *)
            rm -f "$body"
            log "拉取配置失败（HTTP ${code}）"
            ensure_running
            return 1
            ;;
    esac

    accounts=$(jq -r '.accounts // 0' < "$body" 2>/dev/null || echo '?')

    # 临时文件必须以 `.json` 结尾：**Xray 按扩展名判断配置格式**
    # （日志里那行 `Reading config: &{… Format:json}` 就是它）。叫
    # `config.json.new` 时扩展名是 `.new`，格式识别不出来，`-test` 直接失败，
    # 于是每一轮下发都被当成坏配置丢掉，`config.json` 永远不会出现，
    # Xray 也就永远起不来——节点"在线"但 443 上什么都没有。
    tmp="${XRAY_CONFIG%.json}.new.json"

    if ! jq '.xray_config' < "$body" > "$tmp" 2>/dev/null; then
        log "配置写出失败，保留旧配置"
        rm -f "$body" "$tmp"
        return 1
    fi
    rm -f "$body"

    if ! test_output=$(xray run -test -c "$tmp" 2>&1); then
        log "新配置未通过校验，保留旧配置"
        # 把 xray 的原话打出来。只说"未通过校验"等于让人去猜是哪个字段——
        # 上面那个扩展名问题就是因为这句话被吞掉，才查了这么久。
        printf '%s\n' "$test_output" | tail -n 3 >&2
        rm -f "$tmp"
        return 1
    fi

    chmod 600 "$tmp"
    [ -f "$XRAY_CONFIG" ] && cp -f "$XRAY_CONFIG" "${XRAY_CONFIG}.bak"

    mv "$tmp" "$XRAY_CONFIG"
    systemctl restart xray
    sleep 2

    # A config can pass `-test` and still fail to bind (port already taken, bad
    # path). Without this check the node goes dark and the panel only shows
    # "offline" with no reason attached.
    if ! systemctl is-active --quiet xray; then
        log "新配置启动失败，回滚到上一份"
        if [ -f "${XRAY_CONFIG}.bak" ]; then
            cp -f "${XRAY_CONFIG}.bak" "$XRAY_CONFIG"
            systemctl restart xray || log "回滚后仍未起来，请查 journalctl -u xray"
        fi
        return 1
    fi

    printf '%s' "$revision" > "$REVISION_FILE"
    log "已应用新配置（${accounts} 个账户）并重载 Xray"
}

# --------------------------------------------------------------------------
# Traffic. `statsquery -reset` zeroes the counters as it reads them, so every
# batch is appended to a spool first; a failed POST must not lose usage.
#
# The spool is TSV (uuid, direction, bytes) rather than JSON: appending and
# summing it needs nothing but awk, which is on every host this script targets.
# --------------------------------------------------------------------------
collect_traffic() {
    xray api statsquery --server="${XRAY_API}" -pattern 'user>>>' -reset 2>/dev/null \
        | awk '
            /name: / {
                line = $0
                sub(/^[^"]*"/, "", line)
                sub(/".*$/, "", line)
                name = line
                next
            }
            /value: / {
                line = $0
                sub(/^[^:]*:[[:space:]]*/, "", line)
                sub(/[^0-9].*$/, "", line)
                if (name != "" && line != "") {
                    n = split(name, part, ">>>")
                    if (n == 4 && part[1] == "user" && part[3] == "traffic") {
                        print part[2] "\t" part[4] "\t" line
                    }
                }
                name = ""
            }
        ' >> "$SPOOL_FILE" || return 0
}

flush_traffic() {
    local payload

    [ -s "$SPOOL_FILE" ] || return 0

    payload=$(awk -F'\t' '
        $2 == "uplink"   { up[$1]   += $3; seen[$1] = 1 }
        $2 == "downlink" { down[$1] += $3; seen[$1] = 1 }
        END {
            printf "["
            first = 1
            for (u in seen) {
                if (up[u] + down[u] <= 0) { continue }
                if (!first) { printf "," }
                printf "{\"uuid\":\"%s\",\"upload\":%d,\"download\":%d}", u, up[u], down[u]
                first = 0
            }
            printf "]"
        }
    ' "$SPOOL_FILE")

    if [ "$payload" = "[]" ]; then
        : > "$SPOOL_FILE"
        return 0
    fi

    # 幂等键：同一批数据重试时必须带同一个 id，否则面板会重复计费。
    # 存在 spool 旁边，只有上报成功才清掉——失败重试还是这个 id。
    REPORT_ID_FILE="${SPOOL_FILE}.report-id"

    if [ ! -s "$REPORT_ID_FILE" ]; then
        (cat /proc/sys/kernel/random/uuid 2>/dev/null || date +%s%N) > "$REPORT_ID_FILE"
    fi

    REPORT_ID=$(tr -d '[:space:]' < "$REPORT_ID_FILE")

    if curl -fsS --max-time 20 -X POST "${REPORT_URL}" \
            -H "Authorization: Bearer ${REPORT_TOKEN}" \
            -H 'Content-Type: application/json' \
            -d "{\"report_id\":\"${REPORT_ID}\",\"users\":${payload}}" >/dev/null; then
        : > "$SPOOL_FILE"
        rm -f "$REPORT_ID_FILE"
        return 0
    fi

    log "上报失败，数据留在本地待下轮重试"
    return 1
}

log "启动，面板 ${PANEL_URL}，节点 #${NODE_ID}"
while :; do
    apply_config || true
    collect_traffic || true
    flush_traffic || true
    sleep "$SYNC_INTERVAL"
done
AGENT

chmod 0755 "$AGENT_PATH"

cat > /etc/systemd/system/aero-node.service <<'UNIT'
[Unit]
Description=Aero Panel node agent
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
ExecStart=/usr/local/bin/aero-node-agent.sh
Restart=always
RestartSec=10
LimitNOFILE=1048576

[Install]
WantedBy=multi-user.target
UNIT

systemctl daemon-reload
systemctl enable xray >/dev/null 2>&1 || true
systemctl enable aero-node >/dev/null 2>&1 || true
systemctl restart aero-node

# --------------------------------------------------------------------------
log "安装完成。"
log "  节点：#${NODE_ID} ${NODE_NAME}"
log "  地址：${NODE_HOST_REPORTED}   端口：${NODE_PORT}（${NODE_LABEL}）"
log "  服务：systemctl status aero-node / journalctl -u aero-node -f"
log "  面板会在 1 分钟内把该节点标记为在线。"
BASH;
    }
}

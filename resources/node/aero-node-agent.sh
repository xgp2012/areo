#!/usr/bin/env bash
#
# Aero Panel node agent: applies the config the panel hands out and forwards
# per-account traffic deltas. Driven by /etc/aero-node/agent.env.
#
set -uo pipefail

# 运行期配置。文件缺失或键不全时给出明确原因并退出：以前这里直接 `.` 一个不存在的
# 文件，接着 `set -u` 会在第一次用到 `$REPORT_TOKEN` 时抛 "unbound variable"，
# 日志里看不出是"没装完"还是"配置被删了"。
ENV_FILE=/etc/aero-node/agent.env

if [ ! -r "$ENV_FILE" ]; then
    printf '[aero-agent] 缺少 %s：这台机器还没完成安装，请重新执行面板给出的安装命令\n' "$ENV_FILE" >&2
    exit 1
fi

# shellcheck disable=SC1091
. "$ENV_FILE"

for key in PANEL_URL NODE_ID REPORT_URL REPORT_TOKEN USERS_URL XRAY_API; do
    if [ -z "${!key:-}" ]; then
        printf '[aero-agent] %s 里缺少 %s，请重新执行面板给出的安装命令\n' "$ENV_FILE" "$key" >&2
        exit 1
    fi
done

# 内核：xray（默认）或 singbox。老 agent.env 没有这几项时按 xray 走。
NODE_KERNEL="${NODE_KERNEL:-xray}"
KERNEL_BIN="${KERNEL_BIN:-/usr/local/bin/xray}"
KERNEL_SERVICE="${KERNEL_SERVICE:-xray}"
XRAY_CONFIG="${KERNEL_CONFIG:-/usr/local/etc/xray/config.json}"
REVISION_FILE=/etc/aero-node/users.revision
AUTH_FAIL_FILE=/etc/aero-node/auth-failures
SPOOL_FILE=/etc/aero-node/spool.tsv
SYNC_INTERVAL="${SYNC_INTERVAL:-60}"

log() { printf '[aero-agent] %s\n' "$*"; }

# 校验一份配置。两个内核的命令不同，但都不启动服务。
kernel_check() {
    if [ "$NODE_KERNEL" = "singbox" ]; then
        timeout 20 "$KERNEL_BIN" check -c "$1" 2>&1
    else
        timeout 20 "$KERNEL_BIN" run -test -c "$1" 2>&1
    fi
}

# 读按用户的累计字节（读后清零）。
#
# Xray 的 CLI 直接给 `name: "user>>>uuid>>>traffic>>>uplink"` 这种文本，awk 就能解析；
# sing-box 的 `v2ray_api` 是 gRPC，bash 说不上去——需要 aero-node-stats 助手
# （见文档）。没有助手时这里返回非零，agent 记一次日志后跳过，不影响代理服务。
kernel_stats() {
    if [ "$NODE_KERNEL" = "singbox" ]; then
        if [ ! -f /etc/aero-node/.stats-helper-missing ]; then
            log "sing-box 内核：按用户计量需要 aero-node-stats 助手，暂不上报流量（见文档 §10.4）"
            touch /etc/aero-node/.stats-helper-missing 2>/dev/null || true
        fi

        return 1
    fi

    timeout 20 "$KERNEL_BIN" api statsquery --server="${XRAY_API}" -pattern 'user>>>' -reset
}

# 这个节点该监听的端口：以面板下发的配置为准，读不到才退回安装时记下的值。
node_port() {
    local port
    port=$(jq -r '(.inbounds[0].listen_port // .inbounds[0].port) // empty' "$XRAY_CONFIG" 2>/dev/null || true)
    [ -n "$port" ] || port=$(cat /etc/aero-node/port 2>/dev/null || true)
    printf '%s' "${port:-}"
}

# 进程活着不等于端口在听：配置写错、端口被占、绑定失败时 `is-active` 会骗人。
# 端口或 ss 都拿不到时返回真——不能把"查不了"当成"坏了"，否则会误回滚好配置。
port_listening() {
    local port
    port=$(node_port)
    [ -n "$port" ] || return 0
    command -v ss >/dev/null 2>&1 || return 0
    ss -lntH "sport = :${port}" 2>/dev/null | grep -q .
}

# 起不来的时候把 xray 自己的话捞出来，别让人去猜。
xray_journal_tail() {
    journalctl -u "$KERNEL_SERVICE" -n 5 --no-pager 2>/dev/null | sed 's/^/    /' >&2 || true
}

# spool 是本地缓冲：面板长时间不可达时它会一直长，撑爆磁盘比丢一段流量严重得多。
spool_guard() {
    local max=$((8 * 1024 * 1024))
    local size
    size=$(stat -c %s "$SPOOL_FILE" 2>/dev/null || echo 0)
    [ "$size" -gt "$max" ] || return 0
    log "流量缓冲已超过 8 MB（面板可能长时间不可达），只保留最近 20000 行"
    tail -n 20000 "$SPOOL_FILE" > "${SPOOL_FILE}.tmp" 2>/dev/null && mv -f "${SPOOL_FILE}.tmp" "$SPOOL_FILE"
}

ensure_running() {
    if systemctl is-active --quiet "$KERNEL_SERVICE" && port_listening; then
        return 0
    fi

    if systemctl is-active --quiet "$KERNEL_SERVICE"; then
        # 进程在、端口不在：典型是绑定失败（端口被占）或配置指向了别的端口。
        log "内核进程在跑但 $(node_port) 端口没在监听，重启一次"
    else
        log "Xray 未在运行，尝试启动"
    fi

    timeout 20 systemctl restart "$KERNEL_SERVICE" || log "重启命令失败或超时"
    sleep 2

    if systemctl is-active --quiet "$KERNEL_SERVICE" && port_listening; then
        return 0
    fi

    log "内核仍未就绪（服务 $(systemctl is-active "$KERNEL_SERVICE" 2>/dev/null || true)，端口 $(node_port) 未监听），最近的日志："
    xray_journal_tail
    return 1
}

# --------------------------------------------------------------------------
# 增量增删用户（`xray api adu/rmu`），为了加一个账号而不重启内核。
#
# **默认关闭**（面板侧 `panel.node.incremental_users`）：这两个子命令的参数形状
# 没法在面板侧验证，猜错的表现是"用户没被加上"——比重启 1 秒糟糕得多。任何一步
# 返回非零都会回退到整份配置 + 重启，所以最坏情况等于没开。
# --------------------------------------------------------------------------

# 除账户之外配置是否完全一致：改端口/协议/密钥必须走整份重启。
users_only_changed() {
    local old=$1 new=$2 a b

    [ -s "$old" ] || return 1

    a=$(jq -S 'del(.inbounds[0].settings.clients)' "$old" 2>/dev/null) || return 1
    b=$(jq -S 'del(.inbounds[0].settings.clients)' "$new" 2>/dev/null) || return 1

    [ "$a" = "$b" ]
}

apply_users_incrementally() {
    local old=$1 new=$2 tag proto adds removes email count i payload rc=0

    tag=$(jq -r '.inbounds[0].tag // empty' "$new" 2>/dev/null)
    proto=$(jq -r '.inbounds[0].protocol // empty' "$new" 2>/dev/null)

    [ -n "$tag" ] && [ -n "$proto" ] || return 1

    # 按 email 比对：两种协议的 clients 都带 email（面板写的是 uuid）。
    removes=$(jq -r --slurpfile new "$new" '
        ($new[0].inbounds[0].settings.clients // [] | map(.email)) as $want
        | .inbounds[0].settings.clients[]? | select(.email as $e | $want | index($e) | not) | .email
    ' "$old" 2>/dev/null) || return 1

    adds=$(jq -c --slurpfile old "$old" '
        ($old[0].inbounds[0].settings.clients // [] | map(.email)) as $have
        | [.inbounds[0].settings.clients[]? | select(.email as $e | $have | index($e) | not)]
    ' "$new" 2>/dev/null) || return 1

    for email in $removes; do
        xray api rmu --server="${XRAY_API}" \
            "{\"inboundTag\":\"${tag}\",\"email\":\"${email}\"}" >/dev/null 2>&1 || rc=1
    done

    count=$(printf '%s' "$adds" | jq 'length' 2>/dev/null || echo 0)
    i=0

    while [ "$i" -lt "$count" ]; do
        payload=$(printf '%s' "$adds" | jq -c --arg tag "$tag" --arg proto "$proto" --argjson i "$i" '
            .[$i] as $c
            | if $proto == "vless" then
                {inboundTag: $tag,
                 user: {email: $c.email, level: 0,
                        account: ({id: $c.id}
                                  + (if ($c.flow // "") == "" then {} else {flow: $c.flow} end))}}
              else
                {inboundTag: $tag,
                 user: {email: $c.email, level: 0, account: {password: $c.password}}}
              end
        ' 2>/dev/null) || { rc=1; break; }

        xray api adu --server="${XRAY_API}" "$payload" >/dev/null 2>&1 || rc=1
        i=$((i + 1))
    done

    [ "$rc" -eq 0 ] || log "增量增删用户失败，回退到整份配置 + 重启"

    return "$rc"
}

# --------------------------------------------------------------------------
# 按源 IP 的连接数与带宽上限（nftables）。
#
# 只作用于节点监听端口，规则写在独立的 `inet aero_limits` 表里——**绝不碰 SSH**，
# 两个值都为 0 时整表删除。任何一步失败都回退成"不限制"，代理服务不受影响。
#
# 这是**节点级、按 IP** 的近似：同一个用户在 3 台设备上就有 3 份额度。真正的按
# 账号整形得在内核里做令牌桶（见文档「已知边界」）。
# --------------------------------------------------------------------------
LIMITS_TABLE=aero_limits

apply_limits() {
    local conn=${1:-0} mbps=${2:-0} port rules

    command -v nft >/dev/null 2>&1 || return 0

    port=$(node_port)
    [ -n "$port" ] || return 0

    if [ "$conn" -le 0 ] && [ "$mbps" -le 0 ]; then
        if nft list table inet "$LIMITS_TABLE" >/dev/null 2>&1; then
            nft delete table inet "$LIMITS_TABLE" 2>/dev/null || true
            log "已清除流量整形规则"
        fi
        return 0
    fi

    rules=""
    if [ "$conn" -gt 0 ]; then
        rules="${rules}        tcp dport ${port} meter cm_conn { ip saddr ct count over ${conn} } drop
"
    fi
    if [ "$mbps" -gt 0 ]; then
        rules="${rules}        tcp dport ${port} meter cm_rate { ip saddr limit rate over ${mbps} mbytes/second } drop
"
    fi

    nft delete table inet "$LIMITS_TABLE" 2>/dev/null || true

    if {
        printf 'table inet %s {\n' "$LIMITS_TABLE"
        printf '    chain input {\n'
        printf '        type filter hook input priority -10; policy accept;\n'
        printf '%s' "$rules"
        printf '    }\n}\n'
    } | nft -f - >/dev/null 2>&1; then
        log "已应用流量整形：并发 ${conn} / 带宽 ${mbps} MB/s（按源 IP，端口 ${port}）"
        return 0
    fi

    log "nftables 规则应用失败（不影响代理服务），已回退为不限制"
    nft delete table inet "$LIMITS_TABLE" 2>/dev/null || true

    return 1
}

# --------------------------------------------------------------------------
# Config. The poll doubles as a heartbeat: the panel stamps nodes.last_seen_at
# on every request, which is how "online" is decided.
#
# `If-None-Match` makes the steady state a 304 with no body; without it every
# node re-downloaded the whole client list once a minute.
# --------------------------------------------------------------------------
apply_config() {
    local revision body code tmp accounts test_output incremental limit_conn limit_mbps
    local -a headers=(-H "Authorization: Bearer ${REPORT_TOKEN}" -H 'Accept: application/json')

    # 内核状态跟着每次轮询一起上报：面板只有拿到它，才能区分「agent 活着」
    # 和「Xray 真的在跑」——否则内核崩了，节点照样显示"在线"。
    local kernel=running
    systemctl is-active --quiet "$KERNEL_SERVICE" || kernel=stopped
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
    incremental=$(jq -r '.incremental // false' < "$body" 2>/dev/null || echo false)
    limit_conn=$(jq -r '.limits.connections // 0' < "$body" 2>/dev/null || echo 0)
    limit_mbps=$(jq -r '.limits.mbps // 0' < "$body" 2>/dev/null || echo 0)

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

    if ! test_output=$(kernel_check "$tmp" 2>&1); then
        log "新配置未通过校验，保留旧配置"
        # 把 xray 的原话打出来。只说"未通过校验"等于让人去猜是哪个字段——
        # 上面那个扩展名问题就是因为这句话被吞掉，才查了这么久。
        printf '%s\n' "$test_output" | tail -n 3 >&2
        rm -f "$tmp"
        return 1
    fi

    chmod 600 "$tmp"

    # 增量路径：只有账户变了、且面板打开了开关时，用 API 增删用户而不重启内核。
    # 任何一步失败都会落到下面的整份配置 + 重启，所以最坏情况等于没开这个开关。
    if [ "$incremental" = "true" ] && [ "$NODE_KERNEL" = "xray" ] && users_only_changed "$XRAY_CONFIG" "$tmp" \
        && apply_users_incrementally "$XRAY_CONFIG" "$tmp"; then
        mv -f "$tmp" "$XRAY_CONFIG"
        printf '%s' "$revision" > "$REVISION_FILE"
        apply_limits "$limit_conn" "$limit_mbps" || true
        log "已增量应用用户变更（${accounts} 个账户，未重启内核）"
        return 0
    fi

    [ -f "$XRAY_CONFIG" ] && cp -f "$XRAY_CONFIG" "${XRAY_CONFIG}.bak"

    mv "$tmp" "$XRAY_CONFIG"
    timeout 20 systemctl restart "$KERNEL_SERVICE" || true
    sleep 2

    # 配置能过 `-test` 仍然可能起不来：端口被占、路径写错、绑定失败。
    # 而且 `is-active` 只说进程在，不说端口在——两个都要查，否则节点会静默变黑，
    # 面板上只剩一句"离线"，没有任何原因可查。
    if ! systemctl is-active --quiet "$KERNEL_SERVICE" || ! port_listening; then
        log "新配置没有真正起来（服务 $(systemctl is-active "$KERNEL_SERVICE" 2>/dev/null || true)，端口 $(node_port) 未监听），回滚到上一份"
        xray_journal_tail
        if [ -f "${XRAY_CONFIG}.bak" ]; then
            cp -f "${XRAY_CONFIG}.bak" "$XRAY_CONFIG"
            timeout 20 systemctl restart "$KERNEL_SERVICE" || log "回滚后仍未起来，请查 journalctl -u $KERNEL_SERVICE"
        fi
        return 1
    fi

    printf '%s' "$revision" > "$REVISION_FILE"
    apply_limits "$limit_conn" "$limit_mbps" || true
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
    spool_guard

    kernel_stats 2>/dev/null \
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

# --------------------------------------------------------------------------
# 自检：`aero-node-agent.sh --check` 一次性回答"这台机器现在到底怎么了"。
# 出问题时不必再一条条敲命令——今天排查那个扩展名问题，就是靠人工拼这些检查。
# --------------------------------------------------------------------------
self_check() {
    local port rc=0 code lines bytes

    port=$(node_port)

    lines=0
    bytes=0
    if [ -f "$SPOOL_FILE" ]; then
        lines=$(wc -l < "$SPOOL_FILE" 2>/dev/null || echo 0)
        bytes=$(stat -c %s "$SPOOL_FILE" 2>/dev/null || echo 0)
    fi

    printf '\n[aero] 节点自检（%s）\n' "$(date '+%F %T')"
    printf '  内核版本：%s\n' "$("$KERNEL_BIN" version 2>/dev/null | head -n1 || echo '未安装')"
    printf '  内核服务（%s）：%s\n' "$KERNEL_SERVICE" "$(systemctl is-active "$KERNEL_SERVICE" 2>/dev/null || true)"
    printf '  agent 服务：%s\n' "$(systemctl is-active aero-node 2>/dev/null || true)"
    if [ -z "$port" ]; then
        printf '  监听端口：未知（还没有配置文件，也没记下端口）\n'
    else
        printf '  监听端口：%s → %s\n' "$port" "$(port_listening && echo 在监听 || echo '没在监听')"
    fi
    printf '  配置文件：%s\n' "$([ -s "$XRAY_CONFIG" ] && echo "$XRAY_CONFIG（$(stat -c %s "$XRAY_CONFIG") 字节）" || echo 不存在)"
    printf '  revision：%s\n' "$(cat "$REVISION_FILE" 2>/dev/null || echo '（还没成功应用过配置）')"
    printf '  流量缓冲：%s 行 / %s 字节\n' "$lines" "$bytes"

    if command -v nft >/dev/null 2>&1 && nft list table inet "$LIMITS_TABLE" >/dev/null 2>&1; then
        printf '  流量整形：%s 条规则（inet %s，按源 IP）\n' \
            "$(nft -j list table inet "$LIMITS_TABLE" 2>/dev/null | grep -c '"meter"' || true)" \
            "$LIMITS_TABLE"
    else
        printf '  流量整形：未启用\n'
    fi

    if [ -s "$XRAY_CONFIG" ]; then
        if kernel_check "$XRAY_CONFIG" >/dev/null 2>&1; then
            printf '  配置校验：通过\n'
        else
            printf '  配置校验：失败\n'
            rc=1
        fi
    else
        printf '  配置校验：无法校验（没有配置文件）\n'
        rc=1
    fi

    # curl 连不上时自己也会打印 000，别再 `|| echo 000` 叠成 "000000"。
    code=$(curl -sS -o /dev/null -w '%{http_code}' --max-time 10 \
        -H "Authorization: Bearer ${REPORT_TOKEN}" -H 'Accept: application/json' \
        "${USERS_URL}" 2>/dev/null || true)
    code=${code:-000}
    printf '  面板连通：HTTP %s\n' "$code"
    [ "$code" = "200" ] || [ "$code" = "304" ] || rc=1

    printf '\n'
    [ "$rc" -eq 0 ] && printf '[aero] 一切正常\n\n' || printf '[aero] 有问题，上面标失败的那几项就是原因\n\n'

    return "$rc"
}

case "${1:-}" in
    --check|check) self_check; exit $? ;;
esac

# --------------------------------------------------------------------------
# 自更新。面板把同一份 agent 脚本从 AGENT_URL 下发，节点比对哈希后自行替换。
#
# 为什么要有：以前每改一次 agent（修 bug、加检查）都得回面板重新生成安装命令、
# 重装一遍节点——那会新建一个节点行，还要重填对外端口、让客户端重新导入。
#
# 三条安全线：
#   1. 只有 HTTP 200 且哈希不同才动手，其余情况一律当作"下次再说"。
#   2. 替换前先 `bash -n`：一个语法错的脚本会让 agent 再也起不来。
#   3. 先备份成 .bak；替换后 exit 0，由 systemd（Restart=always）把它拉起来。
# --------------------------------------------------------------------------
self_update() {
    [ -n "${AGENT_URL:-}" ] || return 0

    local tmp code remote current

    tmp=$(mktemp)
    code=$(curl -sS --max-time 20 -o "$tmp" -w '%{http_code}' \
        -H "Authorization: Bearer ${REPORT_TOKEN}" -H 'Accept: text/plain' \
        "${AGENT_URL}" 2>/dev/null || true)

    if [ "${code:-000}" != "200" ]; then
        rm -f "$tmp"
        return 0
    fi

    remote=$(sha256sum "$tmp" 2>/dev/null | awk '{print $1}')
    current=$(sha256sum "$AGENT_PATH" 2>/dev/null | awk '{print $1}')

    if [ -z "$remote" ] || [ "$remote" = "$current" ]; then
        rm -f "$tmp"
        return 0
    fi

    if ! bash -n "$tmp" 2>/dev/null; then
        log "面板下发的新版 agent 语法有问题，保留当前版本"
        rm -f "$tmp"
        return 1
    fi

    cp -f "$AGENT_PATH" "${AGENT_PATH}.bak" 2>/dev/null || true
    chmod 0755 "$tmp"
    mv -f "$tmp" "$AGENT_PATH"

    log "agent 已更新（${current:0:12} → ${remote:0:12}），退出由 systemd 拉起新版本"

    # 退出码 0 + Restart=always：systemd 会在 RestartSec 之后用新脚本重启本服务。
    exit 0
}

# 每 30 轮（约 30 分钟）检查一次，启动时也查一次。
UPDATES_EVERY="${UPDATES_EVERY:-30}"
cycle=0

log "启动，面板 ${PANEL_URL}，节点 #${NODE_ID}"
while :; do
    if [ $((cycle % UPDATES_EVERY)) -eq 0 ]; then
        self_update || true
    fi

    apply_config || true
    collect_traffic || true
    flush_traffic || true

    cycle=$((cycle + 1))
    sleep "$SYNC_INTERVAL"
done

<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import MeterBar from '@/Components/MeterBar.vue';

const props = defineProps({
    account: { type: Object, required: true },
    subscriptionUrl: { type: String, default: '' },
    clientSnippet: { type: String, default: '' },
    nodes: { type: Array, default: () => [] },
    series: { type: Array, default: () => [] },
    announcements: { type: Array, default: () => [] },
    usage: { type: Object, default: () => ({}) },
});

const page = usePage();

const copied = ref('');

const copy = async (value, key) => {
    try {
        await navigator.clipboard.writeText(value);
        copied.value = key;
        setTimeout(() => (copied.value = ''), 1800);
    } catch {
        copied.value = '';
    }
};

/** The subscription URL is a bearer secret; a leak needs a way out. */
const rotateSubscription = () => {
    if (! confirm('重置订阅令牌？旧订阅地址会立即失效，所有客户端都需要重新导入。')) {
        return;
    }

    router.post(route('subscription.rotate'), {}, { preserveScroll: true });
};

/**
 * 面板会按客户端的 User-Agent 自动选格式，所以裸地址通常够用。这三个按钮是
 * 「我知道自己要什么」时的出口：地址后面加 `?target=` 就强制成对应格式。
 */
const formats = [
    { target: '', label: 'Base64', hint: 'v2rayN / Shadowrocket 等通用列表格式' },
    { target: 'clash', label: 'Clash', hint: 'Clash Verge / mihomo / Stash 的完整 YAML' },
    { target: 'singbox', label: 'sing-box', hint: 'sing-box 的完整 JSON' },
];

const subscriptionFor = (target) => {
    if (!props.subscriptionUrl) {
        return '';
    }

    if (!target) {
        return props.subscriptionUrl;
    }

    const joiner = props.subscriptionUrl.includes('?') ? '&' : '?';

    return `${props.subscriptionUrl}${joiner}target=${target}`;
};

// 30-day traffic sparkline: normalised to the busiest day, drawn as an area.
const spark = computed(() => {
    const values = props.series.map((p) => p.total);
    const max = Math.max(...values, 1);
    const width = 100;
    const height = 30;

    const points = values.map((value, index) => {
        const x = (index / Math.max(values.length - 1, 1)) * width;
        const y = height - (value / max) * height;

        return `${x.toFixed(2)},${y.toFixed(2)}`;
    });

    return {
        line: `M ${points.join(' L ')}`,
        area: `M 0,${height} L ${points.join(' L ')} L ${width},${height} Z`,
        peak: Math.round(max),
        peakLabel: props.series.length ? formatBytes(max) : '0 B',
    };
});

function formatBytes(bytes) {
    if (!bytes) return '0 B';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    const power = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1);
    const value = bytes / 1024 ** power;

    return `${value >= 10 ? value.toFixed(0) : value.toFixed(1)} ${units[power]}`;
}

const healthClass = (health) => {
    if (health === 'critical') return 'badge-danger';
    if (health === 'busy') return 'badge-warn';
    return 'badge-signal';
};

const healthLabel = (health) => {
    if (health === 'critical') return '拥塞';
    if (health === 'busy') return '繁忙';
    return '通畅';
};

const qrSrc = computed(() => {
    // A tiny inline SVG-free fallback: we show the URL itself as the
    // copyable artefact; QR generation is intentionally left to clients.
    return '';
});
</script>

<template>
    <Head title="概览" />

    <AppLayout>

        <header class="page-head enter">
            <div>
                <p class="label">客户控制台</p>
                <h1 class="page-title">{{ account.name }}，欢迎回来</h1>
                <p class="page-sub">
                    当前套餐 <strong>{{ account.plan }}</strong>
                    <template v-if="account.expires_at"> · 到期 {{ account.expires_at }}</template>
                    <template v-if="account.days_left > 0"> · 剩余 {{ account.days_left }} 天</template>
                </p>
            </div>

            <div class="head-actions">
                <Link :href="route('plans')" class="btn btn-ghost btn-sm">续费 / 升级</Link>
                <Link v-if="page.props.auth.user.is_admin" :href="route('admin.dashboard')" class="btn btn-primary btn-sm">
                    管理控制台
                </Link>
            </div>
        </header>

        <section v-if="!account.can_connect" class="notice enter enter-2">
            <div>
                <p class="notice-title">账户当前无法连接</p>
                <p class="notice-body">
                    {{ account.plan === '未订阅' ? '还没有生效的套餐，选择一个套餐即可开始使用。' : '流量已用尽或套餐已到期，续费后线路会立即恢复。' }}
                </p>
            </div>
            <Link :href="route('plans')" class="btn btn-primary btn-sm">选择套餐</Link>
        </section>

        <!-- ------------------------------------------------------------ -->
        <!-- Instrument row                                               -->
        <!-- ------------------------------------------------------------ -->
        <section class="stat-row enter enter-2">
            <article class="panel stat">
                <p class="label">已用流量</p>
                <p class="stat-value">{{ account.traffic_used }}</p>
                <div class="stat-foot">
                    <MeterBar :value="account.traffic_percent" tone="auto" />
                    <span class="stat-hint">共 {{ account.traffic_limit || '—' }}</span>
                </div>
            </article>

            <article class="panel stat">
                <p class="label">剩余流量</p>
                <p class="stat-value">{{ account.traffic_remaining }}</p>
                <p class="stat-hint">本期结束后自动重置</p>
            </article>

            <article class="panel stat">
                <p class="label">订阅有效期</p>
                <p class="stat-value">{{ account.days_left }}<span class="stat-unit">天</span></p>
                <p class="stat-hint">{{ account.expires_at || '尚未开通' }}</p>
            </article>

            <article class="panel stat">
                <p class="label">账户余额</p>
                <p class="stat-value">{{ account.balance }}</p>
                <p class="stat-hint">可用于续费与余额支付</p>
            </article>
        </section>

        <div class="grid-main">
            <!-- -------------------------------------------------------- -->
            <!-- Subscription                                               -->
            <!-- -------------------------------------------------------- -->
            <section class="panel enter enter-3">
                <div class="panel-header">
                    <h2 class="panel-title">订阅地址</h2>
                    <span class="badge" :class="account.can_connect ? 'badge-signal' : 'badge-warn'">
                        <i class="dot" />
                        {{ account.can_connect ? '可用' : '已暂停' }}
                    </span>
                </div>

                <div class="panel-body sub-body">
                    <p class="sub-note">
                        把这条地址粘贴进客户端即可：Clash / mihomo 与 sing-box 会按客户端类型自动拿到对应格式，
                        v2rayN、Shadowrocket 拿到 Base64 列表。节点变更后客户端下次同步生效，无需重新导入。
                    </p>

                    <div class="copy-row">
                        <code class="sub-url data">{{ subscriptionUrl }}</code>
                        <button type="button" class="btn btn-ghost btn-sm" @click="copy(subscriptionUrl, 'url')">
                            {{ copied === 'url' ? '已复制' : '复制' }}
                        </button>
                    </div>

                    <div class="format-row">
                        <span class="format-label">指定格式</span>
                        <button
                            v-for="format in formats"
                            :key="format.target || 'raw'"
                            type="button"
                            class="btn btn-quiet btn-sm"
                            :title="format.hint"
                            @click="copy(subscriptionFor(format.target), 'fmt-' + format.target)"
                        >
                            {{ copied === 'fmt-' + format.target ? '已复制' : format.label }}
                        </button>
                    </div>

                    <div class="copy-row copy-row-quiet">
                        <code class="sub-url data">{{ clientSnippet }}</code>
                        <button type="button" class="btn btn-quiet btn-sm" @click="copy(clientSnippet, 'cmd')">
                            {{ copied === 'cmd' ? '已复制' : '复制' }}
                        </button>
                    </div>

                    <p class="sub-note">
                        订阅地址泄露时可以重置令牌：旧地址立即失效，需要在客户端重新导入。
                        <button type="button" class="btn btn-quiet btn-sm" @click="rotateSubscription">重置令牌</button>
                    </p>

                    <dl class="conn-facts">
                        <div>
                            <dt class="label">UUID</dt>
                            <dd class="data">{{ account.uuid }}</dd>
                        </div>
                        <div>
                            <dt class="label">端口</dt>
                            <dd class="data">{{ account.port || '—' }}</dd>
                        </div>
                        <div>
                            <dt class="label">加密</dt>
                            <dd class="data">{{ account.method }}</dd>
                        </div>
                    </dl>
                </div>
            </section>

            <!-- -------------------------------------------------------- -->
            <!-- Traffic chart                                             -->
            <!-- -------------------------------------------------------- -->
            <section class="panel enter enter-3">
                <div class="panel-header">
                    <h2 class="panel-title">近 30 天流量</h2>
                    <span class="label">峰值 {{ spark.peakLabel }} / 日</span>
                </div>
                <div class="panel-body chart-body">
                    <svg class="spark" viewBox="0 0 100 30" preserveAspectRatio="none" role="img" aria-label="近 30 天每日流量趋势">
                        <defs>
                            <linearGradient id="spark-fill" x1="0" y1="0" x2="0" y2="1">
                                <stop offset="0%" stop-color="#37d6a8" stop-opacity="0.32" />
                                <stop offset="100%" stop-color="#37d6a8" stop-opacity="0" />
                            </linearGradient>
                        </defs>
                        <path :d="spark.area" fill="url(#spark-fill)" />
                        <path :d="spark.line" fill="none" stroke="#37d6a8" stroke-width="0.7" vector-effect="non-scaling-stroke" />
                    </svg>

                    <div class="chart-axis">
                        <span class="data">{{ series[0]?.date }}</span>
                        <span class="data">{{ series[series.length - 1]?.date }}</span>
                    </div>

                    <dl class="usage-row">
                        <div>
                            <dt class="label">上行</dt>
                            <dd class="data">{{ usage.upload }}</dd>
                        </div>
                        <div>
                            <dt class="label">下行</dt>
                            <dd class="data">{{ usage.download }}</dd>
                        </div>
                        <div>
                            <dt class="label">在线节点</dt>
                            <dd class="data">{{ usage.nodes_online }}</dd>
                        </div>
                    </dl>
                </div>
            </section>
        </div>

        <div class="grid-secondary">
            <!-- -------------------------------------------------------- -->
            <!-- Nodes                                                     -->
            <!-- -------------------------------------------------------- -->
            <section class="panel enter enter-4">
                <div class="panel-header">
                    <h2 class="panel-title">可用线路</h2>
                    <span class="label">{{ nodes.length }} 个</span>
                </div>
                <ul class="node-list">
                    <li v-for="node in nodes" :key="node.id" class="node-item">
                        <span class="node-code">{{ node.country_code }}</span>
                        <div class="node-ident">
                            <p class="node-name">{{ node.name }}</p>
                            <p class="node-group">{{ node.group }} · {{ node.host }}:{{ node.port }}</p>
                        </div>
                        <span class="badge" :class="healthClass(node.health)">{{ healthLabel(node.health) }}</span>
                        <button type="button" class="btn btn-quiet btn-sm" @click="copy(node.link, 'node-' + node.id)">
                            {{ copied === 'node-' + node.id ? '已复制' : '复制链接' }}
                        </button>
                    </li>
                    <li v-if="nodes.length === 0" class="node-empty">暂无可用线路，请稍后再试。</li>
                </ul>
            </section>

            <!-- -------------------------------------------------------- -->
            <!-- Announcements + invite                                    -->
            <!-- -------------------------------------------------------- -->
            <div class="side-stack">
                <section class="panel enter enter-4">
                    <div class="panel-header">
                        <h2 class="panel-title">公告</h2>
                    </div>
                    <ul class="ann-list">
                        <li v-for="item in announcements" :key="item.id" class="ann-item">
                            <span class="badge" :class="{
                                'badge-signal': item.level === 'success',
                                'badge-warn': item.level === 'warning',
                                'badge-danger': item.level === 'danger',
                            }">{{ { success: '完成', warning: '注意', danger: '故障', info: '通知' }[item.level] }}</span>
                            <p class="ann-title">{{ item.title }}</p>
                            <p class="ann-body">{{ item.body }}</p>
                        </li>
                        <li v-if="announcements.length === 0" class="ann-empty">暂无公告。</li>
                    </ul>
                </section>

                <section class="panel enter enter-4 invite">
                    <div class="panel-body">
                        <p class="label">邀请好友</p>
                        <p class="invite-code data">{{ account.invite_code }}</p>
                        <p class="invite-note">
                            好友注册时填写此码，双方各得 5 天有效期。
                            当前已邀请 {{ account.invited_count }} 人。
                        </p>
                        <button type="button" class="btn btn-ghost btn-sm" @click="copy(account.invite_code, 'invite')">
                            {{ copied === 'invite' ? '已复制' : '复制邀请码' }}
                        </button>
                    </div>
                </section>
            </div>
        </div>
    </AppLayout>
</template>

<style scoped>
/* ------------------------------- header ----------------------------- */
.page-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 1.5rem;
    flex-wrap: wrap;
    padding-bottom: 1.4rem;
    margin-bottom: 1.4rem;
    border-bottom: 1px solid var(--line);
}

.page-title {
    font-size: clamp(1.5rem, 2.4vw, 1.9rem);
    margin: 0.25rem 0 0.35rem;
    letter-spacing: -0.03em;
}

.page-sub {
    margin: 0;
    font-size: 0.875rem;
    color: var(--color-muted);
}

.page-sub strong {
    color: var(--color-paper);
    font-weight: 550;
}

.head-actions {
    display: flex;
    gap: 0.5rem;
}

/* ------------------------------- notice ----------------------------- */
.notice {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap;
    padding: 0.9rem 1.15rem;
    margin-bottom: 1.2rem;
    border-radius: var(--radius-panel);
    border: 1px solid rgba(245, 196, 81, 0.32);
    background: rgba(245, 196, 81, 0.07);
}

.notice-title {
    margin: 0 0 0.2rem;
    font-size: 0.875rem;
    font-weight: 600;
    color: var(--color-warn);
}

.notice-body {
    margin: 0;
    font-size: 0.8125rem;
    color: var(--color-muted);
}

/* -------------------------------- stats ----------------------------- */
.stat-row {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr));
    gap: 0.75rem;
    margin-bottom: 1.1rem;
}

.stat {
    padding: 0.95rem 1.05rem 1rem;
    display: flex;
    flex-direction: column;
    gap: 0.45rem;
}

.stat-foot {
    margin-top: auto;
}

.stat-hint {
    font-size: 0.75rem;
    color: var(--color-faint);
    margin: 0;
}

.stat-unit {
    font-size: 0.95rem;
    color: var(--color-muted);
    margin-left: 0.15rem;
}

/* -------------------------------- grids ----------------------------- */
.grid-main {
    display: grid;
    grid-template-columns: minmax(0, 1.15fr) minmax(0, 0.85fr);
    gap: 0.85rem;
    margin-bottom: 0.85rem;
}

.grid-secondary {
    display: grid;
    grid-template-columns: minmax(0, 1.35fr) minmax(0, 0.65fr);
    gap: 0.85rem;
    align-items: start;
}

.side-stack {
    display: flex;
    flex-direction: column;
    gap: 0.85rem;
}

/* ------------------------------ subscribe --------------------------- */
.sub-body {
    display: flex;
    flex-direction: column;
    gap: 0.7rem;
}

.sub-note {
    margin: 0;
    font-size: 0.8125rem;
    line-height: 1.6;
    color: var(--color-muted);
}

.copy-row {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    padding: 0.45rem 0.5rem 0.45rem 0.7rem;
    border-radius: 9px;
    border: 1px solid var(--line-strong);
    background: var(--color-ink-950);
}

.copy-row-quiet {
    border-color: var(--line);
    background: transparent;
}

.format-row {
    display: flex;
    align-items: center;
    gap: 0.4rem;
    flex-wrap: wrap;
}

.format-label {
    font-size: 0.75rem;
    color: var(--color-faint);
    margin-right: 0.1rem;
}

.sub-url {
    flex: 1;
    min-width: 0;
    overflow-x: auto;
    white-space: nowrap;
    font-size: 0.75rem;
    color: var(--color-signal);
    scrollbar-width: thin;
}

.copy-row-quiet .sub-url {
    color: var(--color-faint);
}

.conn-facts {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(7rem, 1fr));
    gap: 0.75rem;
    margin: 0.35rem 0 0;
    padding-top: 0.85rem;
    border-top: 1px solid var(--line);
}

.conn-facts div {
    display: flex;
    flex-direction: column;
    gap: 0.22rem;
    min-width: 0;
}

.conn-facts dd {
    margin: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    font-size: 0.75rem;
}

/* -------------------------------- chart ----------------------------- */
.chart-body {
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
}

.spark {
    width: 100%;
    height: 6.5rem;
    display: block;
}

.chart-axis {
    display: flex;
    justify-content: space-between;
    font-size: 0.6875rem;
    color: var(--color-faint);
}

.usage-row {
    display: flex;
    gap: 1.5rem;
    margin: 0.55rem 0 0;
    padding-top: 0.75rem;
    border-top: 1px solid var(--line);
}

.usage-row div {
    display: flex;
    flex-direction: column;
    gap: 0.2rem;
}

.usage-row dd {
    margin: 0;
    font-size: 0.8125rem;
}

/* -------------------------------- nodes ----------------------------- */
.node-list,
.ann-list {
    list-style: none;
    margin: 0;
    padding: 0.3rem 0;
}

.node-item {
    display: grid;
    grid-template-columns: 2rem minmax(0, 1fr) auto auto;
    align-items: center;
    gap: 0.7rem;
    padding: 0.55rem 1.15rem;
    border-bottom: 1px solid rgba(148, 190, 200, 0.07);
}

.node-item:last-child,
.ann-item:last-child {
    border-bottom: none;
}

.node-code {
    font-family: var(--font-mono);
    font-size: 0.625rem;
    color: var(--color-flare);
    border: 1px solid rgba(255, 138, 76, 0.24);
    border-radius: 4px;
    text-align: center;
    padding: 0.05rem 0;
}

.node-ident {
    min-width: 0;
}

.node-name {
    margin: 0;
    font-size: 0.875rem;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.node-group {
    margin: 0;
    font-size: 0.6875rem;
    color: var(--color-faint);
    font-family: var(--font-mono);
}

.node-empty,
.ann-empty {
    padding: 1.1rem 1.15rem;
    font-size: 0.8125rem;
    color: var(--color-faint);
}

/* ----------------------------- announcements ------------------------ */
.ann-item {
    padding: 0.8rem 1.15rem;
    border-bottom: 1px solid rgba(148, 190, 200, 0.07);
    display: flex;
    flex-direction: column;
    gap: 0.35rem;
    align-items: flex-start;
}

.ann-title {
    margin: 0.2rem 0 0;
    font-size: 0.875rem;
    font-weight: 550;
    line-height: 1.4;
}

.ann-body {
    margin: 0;
    font-size: 0.8125rem;
    line-height: 1.55;
    color: var(--color-muted);
    display: -webkit-box;
    -webkit-line-clamp: 3;
    line-clamp: 3;
    -webkit-box-orient: vertical;
    overflow: hidden;
}

/* -------------------------------- invite ---------------------------- */
.invite-code {
    margin: 0.35rem 0 0.5rem;
    font-size: 1.05rem;
    letter-spacing: 0.12em;
    color: var(--color-flare);
}

.invite-note {
    margin: 0 0 0.8rem;
    font-size: 0.8125rem;
    line-height: 1.55;
    color: var(--color-muted);
}

@media (max-width: 1100px) {
    .grid-main,
    .grid-secondary {
        grid-template-columns: minmax(0, 1fr);
    }
}

@media (max-width: 620px) {
    .node-item {
        grid-template-columns: 2rem minmax(0, 1fr) auto;
    }

    .node-item .btn {
        display: none;
    }
}
</style>

<script setup>
import { computed, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import SiteLayout from '@/Layouts/SiteLayout.vue';

const props = defineProps({
    plans: { type: Array, default: () => [] },
    nodes: { type: Array, default: () => [] },
    announcements: { type: Array, default: () => [] },
    stats: { type: Object, default: () => ({}) },
});

const activeGroup = ref('全部');

const groups = computed(() => ['全部', ...new Set(props.nodes.map((n) => n.group))]);

const visibleNodes = computed(() =>
    activeGroup.value === '全部' ? props.nodes : props.nodes.filter((n) => n.group === activeGroup.value)
);

// Load is the only live measurement the panel actually has per node. There is
// no latency probe, so the board shows load rather than an invented ping.
const statusOf = (node) => {
    if (node.load >= 85) return { label: '拥塞', cls: 'badge-danger' };
    if (node.load >= 60) return { label: '繁忙', cls: 'badge-warn' };
    return { label: '通畅', cls: 'badge-signal' };
};

const number = (value) => Number(value ?? 0).toLocaleString('en-US');

const faqs = computed(() => [
    {
        q: '订阅链接会经常变吗？',
        a: '不会。每位账户的订阅令牌在注册时生成并长期有效。节点增删、扩容、更换机房都只更新链接背后的内容，客户端下次自动同步即可，你不需要重新导入。',
    },
    {
        q: '流量是怎么计算的？',
        a: '上行与下行合并计入当月流量，按自然日结算并在控制台实时展示。这里的流量数字来自节点周期上报的实际用量，不是估算值。',
    },
    {
        q: '支持哪些客户端？',
        a: '任何支持 Shadowsocks 订阅的标准客户端都可以：Windows / macOS / Android / iOS 主流工具、路由器固件与 Clash 系客户端。控制台会给出可直接粘贴的订阅地址与一键导入命令。',
    },
    {
        q: '现在有多少条线路？',
        a: `当前在线 ${number(props.stats.nodes_total ?? props.nodes.length)} 条线路，分布在 ${number(props.stats.groups_total ?? 0)} 个区域、${number(props.stats.countries_total ?? 0)} 个国家或地区。节点由后台统一管理，新增或下线都会立即反映在订阅内容与本页。`,
    },
]);

const openFaq = ref(0);

// Digits only: the template already renders the "¥" glyph, so returning one
// here printed it twice. Cents are kept when the plan has them.
const currency = (value) => {
    const amount = Number(value);

    return Number.isInteger(amount) ? amount.toFixed(0) : amount.toFixed(2);
};
</script>

<template>
    <Head title="全球加速网络" />

    <SiteLayout>
        <!-- ---------------------------------------------------------- -->
        <!-- Hero: the departure board IS the hero, because this product -->
        <!-- is literally called an "airport" in its own vernacular.     -->
        <!-- ---------------------------------------------------------- -->
        <section class="hero">
            <div class="shell">
                <div class="hero-head">
                    <div class="hero-copy enter">
                        <h1 class="hero-title">
                            把每一段网络，
                            <span class="hero-title-em">飞成直线</span>
                        </h1>
                        <p class="hero-lede">
                            {{ number(stats.nodes_total ?? nodes.length) }} 条在线线路，覆盖
                            {{ number(stats.countries_total ?? 0) }} 个国家或地区。一条订阅令牌，
                            在手机、笔电与路由器之间同步全部线路。
                        </p>
                        <div class="hero-actions">
                            <Link :href="route('register')" class="btn btn-primary">创建账户</Link>
                            <a href="#network" class="btn btn-ghost">查看实时线路</a>
                        </div>
                        <dl class="hero-figures">
                            <div>
                                <dt class="label">注册账户</dt>
                                <dd class="hero-figure">{{ number(stats.total_users) }}</dd>
                            </div>
                            <div>
                                <dt class="label">可连接账户</dt>
                                <dd class="hero-figure">{{ number(stats.active_subscribers) }}</dd>
                            </div>
                            <div>
                                <dt class="label">累计流量</dt>
                                <dd class="hero-figure">{{ stats.traffic_total ?? '0 B' }}</dd>
                            </div>
                        </dl>
                    </div>

                    <div class="board enter enter-2" aria-label="线路实时状态">
                        <div class="board-head">
                            <span class="label">Departures · 实时线路</span>
                            <span class="board-live"><i class="dot" /> LIVE</span>
                        </div>

                        <div class="board-tabs" role="tablist" aria-label="按区域筛选">
                            <button
                                v-for="group in groups"
                                :key="group"
                                type="button"
                                role="tab"
                                :aria-selected="activeGroup === group"
                                class="board-tab"
                                :class="{ 'is-active': activeGroup === group }"
                                @click="activeGroup = group"
                            >
                                {{ group }}
                            </button>
                        </div>

                        <ul class="board-list">
                            <li v-for="node in visibleNodes" :key="node.id" class="board-row">
                                <span class="board-code">{{ node.country_code }}</span>
                                <span class="board-name">{{ node.name }}</span>
                                <span class="board-metric">
                                    <span class="data">{{ node.load }}</span>
                                    <span class="board-unit">%</span>
                                </span>
                                <span class="badge" :class="statusOf(node).cls">{{ statusOf(node).label }}</span>
                            </li>
                            <li v-if="visibleNodes.length === 0" class="board-row board-empty">
                                该区域暂无在线线路
                            </li>
                        </ul>

                        <p class="board-foot">
                            负载为面板记录的最新值，由节点探测写入。
                        </p>
                    </div>
                </div>
            </div>
        </section>

        <!-- ---------------------------------------------------------- -->
        <!-- Pricing                                                     -->
        <!-- ---------------------------------------------------------- -->
        <section id="pricing" class="section">
            <div class="shell">
                <div class="section-head">
                    <h2 class="section-title">按用量选，不按噱头选</h2>
                    <p class="section-lede">
                        所有在售套餐都可用全部线路。差别只在流量额度、并发设备数与限速。
                    </p>
                </div>

                <div class="plan-grid">
                    <article
                        v-for="plan in plans"
                        :key="plan.id"
                        class="plan"
                        :class="{ 'plan-featured': plan.is_featured }"
                    >
                        <div class="plan-top">
                            <h3 class="plan-name">{{ plan.name }}</h3>
                            <span v-if="plan.subscribers > 0" class="badge badge-flare">
                                {{ number(plan.subscribers) }} 人订阅
                            </span>
                        </div>
                        <p class="plan-tagline">{{ plan.tagline }}</p>

                        <p class="plan-price">
                            <span class="plan-currency">¥</span>{{ currency(plan.price) }}
                            <span class="plan-period">/ {{ plan.duration_days }} 天</span>
                        </p>

                        <ul class="plan-specs">
                            <li>
                                <span class="label">流量</span>
                                <span class="data">{{ plan.traffic_gb }} GB</span>
                            </li>
                            <li>
                                <span class="label">并发设备</span>
                                <span class="data">{{ plan.device_limit }} 台</span>
                            </li>
                            <li>
                                <span class="label">峰值速率</span>
                                <span class="data">{{ plan.speed_limit_mbps }} Mbps</span>
                            </li>
                        </ul>

                        <Link
                            :href="route('register')"
                            class="btn plan-cta"
                            :class="plan.is_featured ? 'btn-primary' : 'btn-ghost'"
                        >
                            选择 {{ plan.name.split(' · ')[0] }}
                        </Link>
                    </article>

                    <p v-if="plans.length === 0" class="plan-empty">
                        暂无在售套餐。
                    </p>
                </div>

                <p class="plan-note">
                    已有账户？
                    <Link :href="route('login')" class="link-inline">登录后直接下单</Link>
                </p>
            </div>
        </section>

        <!-- ---------------------------------------------------------- -->
        <!-- Network detail                                              -->
        <!-- ---------------------------------------------------------- -->
        <section id="network" class="section section-alt">
            <div class="shell network">
                <div class="network-copy">
                    <h2 class="section-title">线路状态，<br />面板上一目了然</h2>
                    <p class="section-lede">
                        每条线路的负载与倍率都由后台维护，这里显示的就是面板里的实际值，
                        不做修饰。
                    </p>
                    <ul class="network-points">
                        <li>
                            <span class="point-mark" />
                            <div>
                                <p class="point-title">负载实时可见</p>
                                <p class="point-body">面板记录的负载会同步到这里，点击上方标签可按区域筛选。</p>
                            </div>
                        </li>
                        <li>
                            <span class="point-mark" />
                            <div>
                                <p class="point-title">停用即下线</p>
                                <p class="point-body">后台把节点停用后，它不会出现在本页，也不在下发的订阅内容里。</p>
                            </div>
                        </li>
                        <li>
                            <span class="point-mark" />
                            <div>
                                <p class="point-title">单一订阅令牌</p>
                                <p class="point-body">换设备、换客户端都不需要重新配置。</p>
                            </div>
                        </li>
                    </ul>
                </div>

                <div class="panel network-panel">
                    <div class="panel-header">
                        <span class="panel-title">节点分布</span>
                        <span class="label">{{ nodes.length }} 个在线</span>
                    </div>
                    <ul class="node-table">
                        <li v-for="node in nodes" :key="node.id" class="node-row">
                            <span class="node-code">{{ node.country_code }}</span>
                            <div class="node-ident">
                                <p class="node-name">{{ node.name }}</p>
                                <p class="node-group">{{ node.group }}</p>
                            </div>
                            <div class="node-load">
                                <div class="meter" :class="{ 'meter-warn': node.load >= 60, 'meter-danger': node.load >= 85 }">
                                    <span :style="{ width: node.load + '%' }" />
                                </div>
                                <span class="data node-load-num">{{ node.load }}%</span>
                            </div>
                            <span class="node-rate data">×{{ (node.rate / 100).toFixed(2) }}</span>
                        </li>
                    </ul>
                </div>
            </div>
        </section>

        <!-- ---------------------------------------------------------- -->
        <!-- Notebook / announcements                                    -->
        <!-- ---------------------------------------------------------- -->
        <section v-if="announcements.length" class="section">
            <div class="shell">
                <div class="section-head">
                    <h2 class="section-title">运行日志</h2>
                    <p class="section-lede">扩容、维护与变更记录，改动都在这里公示。</p>
                </div>
                <div class="log-grid">
                    <article v-for="item in announcements" :key="item.id" class="log-item">
                        <div class="log-meta">
                            <span class="badge" :class="{
                                'badge-signal': item.level === 'success',
                                'badge-warn': item.level === 'warning',
                                'badge-danger': item.level === 'danger',
                            }">
                                {{ { success: '完成', warning: '注意', danger: '故障', info: '通知' }[item.level] }}
                            </span>
                            <time class="data log-time">{{ item.published_at?.slice(0, 10) }}</time>
                        </div>
                        <h3 class="log-title">{{ item.title }}</h3>
                        <p class="log-body">{{ item.body }}</p>
                    </article>
                </div>
            </div>
        </section>

        <!-- ---------------------------------------------------------- -->
        <!-- FAQ                                                         -->
        <!-- ---------------------------------------------------------- -->
        <section id="faq" class="section section-alt">
            <div class="shell faq">
                <div class="faq-head">
                    <h2 class="section-title">常见问题</h2>
                    <p class="section-lede">没找到答案？注册后在控制台提交工单。</p>
                </div>
                <div class="faq-list">
                    <div v-for="(item, index) in faqs" :key="item.q" class="faq-item">
                        <button
                            type="button"
                            class="faq-q"
                            :aria-expanded="openFaq === index"
                            @click="openFaq = openFaq === index ? -1 : index"
                        >
                            <span>{{ item.q }}</span>
                            <span class="faq-sign" aria-hidden="true">{{ openFaq === index ? '−' : '+' }}</span>
                        </button>
                        <p v-if="openFaq === index" class="faq-a">{{ item.a }}</p>
                    </div>
                </div>
            </div>
        </section>

        <section class="cta-band">
            <div class="shell cta-inner">
                <h2 class="cta-title">先跑一条线路，再决定要不要留下。</h2>
                <div class="cta-actions">
                    <Link :href="route('register')" class="btn btn-primary">创建账户</Link>
                    <Link :href="route('login')" class="btn btn-ghost">已有账户</Link>
                </div>
            </div>
        </section>

        <footer class="site-foot">
            <div class="shell site-foot-inner">
                <p class="muted">
                    © {{ new Date().getFullYear() }} Aero Panel ·
                    {{ number(stats.nodes_total ?? nodes.length) }} 条线路 ·
                    {{ number(stats.total_users) }} 个账户 ·
                    累计 {{ stats.traffic_total ?? '0 B' }}
                </p>
                <div class="foot-links">
                    <a href="#faq" class="foot-link">常见问题</a>
                    <a href="#pricing" class="foot-link">套餐</a>
                    <a href="#network" class="foot-link">线路</a>
                </div>
            </div>
        </footer>
    </SiteLayout>
</template>

<style scoped>
.shell {
    width: min(76rem, calc(100vw - 2.5rem));
    margin-inline: auto;
}

/* ------------------------------- hero ------------------------------- */
.hero {
    padding: clamp(3rem, 7vw, 5.5rem) 0 clamp(2.5rem, 5vw, 4rem);
}

.hero-head {
    display: grid;
    grid-template-columns: minmax(0, 1.02fr) minmax(0, 0.98fr);
    gap: clamp(2rem, 5vw, 4.5rem);
    align-items: start;
}

.hero-title {
    font-size: clamp(2.5rem, 5.4vw, 4.1rem);
    line-height: 0.98;
    letter-spacing: -0.035em;
    margin: 0 0 1.35rem;
    font-weight: 600;
}

.hero-title-em {
    display: block;
    color: var(--color-flare);
    font-style: normal;
}

.hero-lede {
    max-width: 32rem;
    font-size: 1.0625rem;
    line-height: 1.65;
    color: var(--color-muted);
    margin: 0 0 1.85rem;
}

.hero-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 0.6rem;
    margin-bottom: 2.6rem;
}

.hero-figures {
    display: flex;
    gap: clamp(1.5rem, 4vw, 3.25rem);
    margin: 0;
    padding-top: 1.4rem;
    border-top: 1px solid var(--line);
}

.hero-figures div {
    display: flex;
    flex-direction: column;
    gap: 0.35rem;
}

.hero-figures dt {
    order: 2;
}

.hero-figure {
    order: 1;
    margin: 0;
    font-family: var(--font-display);
    font-size: clamp(1.5rem, 2.4vw, 1.9rem);
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    letter-spacing: -0.03em;
}

.unit {
    font-size: 0.95rem;
    color: var(--color-muted);
    margin-left: 0.1rem;
}

/* --------------------------- departure board ------------------------ */
.board {
    background: linear-gradient(180deg, rgba(255, 255, 255, 0.03), transparent 55%), var(--color-ink-900);
    border: 1px solid var(--line-strong);
    border-radius: 16px;
    overflow: hidden;
    box-shadow: 0 30px 70px -40px rgba(0, 0, 0, 0.9);
}

.board-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0.85rem 1.1rem;
    border-bottom: 1px solid var(--line);
}

.board-live {
    display: inline-flex;
    align-items: center;
    gap: 0.4rem;
    font-family: var(--font-mono);
    font-size: 0.625rem;
    letter-spacing: 0.12em;
    color: var(--color-signal);
}

.board-tabs {
    display: flex;
    gap: 0.25rem;
    padding: 0.65rem 0.75rem 0.35rem;
}

.board-tab {
    border: none;
    background: transparent;
    color: var(--color-faint);
    font-size: 0.75rem;
    padding: 0.2rem 0.5rem;
    border-radius: 6px;
    cursor: pointer;
    transition: color 130ms ease, background-color 130ms ease;
}

.board-tab:hover {
    color: var(--color-paper);
}

.board-tab.is-active {
    color: var(--color-paper);
    background: var(--color-ink-700);
}

.board-list {
    list-style: none;
    margin: 0;
    padding: 0.35rem 0.75rem 0.75rem;
}

.board-row {
    display: grid;
    grid-template-columns: 2.1rem minmax(0, 1fr) 4.4rem auto;
    align-items: center;
    gap: 0.65rem;
    padding: 0.52rem 0.35rem;
    border-bottom: 1px solid rgba(148, 190, 200, 0.07);
    font-size: 0.8125rem;
}

.board-row:last-child {
    border-bottom: none;
}

.board-code {
    font-family: var(--font-mono);
    font-size: 0.6875rem;
    letter-spacing: 0.06em;
    color: var(--color-flare);
    border: 1px solid rgba(255, 138, 76, 0.25);
    border-radius: 4px;
    padding: 0.05rem 0;
    text-align: center;
}

.board-name {
    color: var(--color-paper);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.board-metric {
    text-align: right;
    color: var(--color-muted);
}

.board-unit {
    font-size: 0.625rem;
    color: var(--color-faint);
    margin-left: 0.15rem;
}

.board-empty {
    grid-template-columns: 1fr;
    color: var(--color-faint);
    font-size: 0.8125rem;
    padding: 1rem 0.35rem;
}

.board-foot {
    margin: 0;
    padding: 0.6rem 1.1rem 0.85rem;
    font-size: 0.6875rem;
    color: var(--color-faint);
    border-top: 1px solid var(--line);
}

/* ------------------------------ sections --------------------------- */
.section {
    padding: clamp(3.5rem, 7vw, 5.5rem) 0;
}

.section-alt {
    background: linear-gradient(180deg, rgba(255, 255, 255, 0.014), transparent);
}

.section-head {
    max-width: 40rem;
    margin-bottom: 2.5rem;
}

.section-title {
    font-size: clamp(1.75rem, 3.2vw, 2.5rem);
    line-height: 1.1;
    letter-spacing: -0.03em;
    margin: 0 0 0.85rem;
}

.section-lede {
    color: var(--color-muted);
    font-size: 1rem;
    line-height: 1.65;
    margin: 0;
}

/* ------------------------------- plans ----------------------------- */
.plan-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(15rem, 1fr));
    gap: 0.85rem;
}

.plan {
    display: flex;
    flex-direction: column;
    padding: 1.3rem 1.25rem 1.15rem;
    border: 1px solid var(--line);
    border-radius: var(--radius-panel);
    background: var(--color-ink-900);
}

.plan-featured {
    border-color: rgba(255, 138, 76, 0.42);
    background:
        linear-gradient(180deg, rgba(255, 138, 76, 0.07), transparent 60%),
        var(--color-ink-900);
}

.plan-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    margin-bottom: 0.3rem;
}

.plan-name {
    font-size: 1.0625rem;
    margin: 0;
}

.plan-tagline {
    margin: 0 0 1.15rem;
    font-size: 0.8125rem;
    color: var(--color-muted);
    min-height: 1.2rem;
}

.plan-price {
    font-family: var(--font-display);
    font-size: 2.35rem;
    font-weight: 600;
    letter-spacing: -0.035em;
    line-height: 1;
    margin: 0 0 1.25rem;
    font-variant-numeric: tabular-nums;
}

.plan-currency {
    font-size: 1.2rem;
    vertical-align: super;
    margin-right: 0.1rem;
    color: var(--color-muted);
}

.plan-period {
    font-family: var(--font-sans);
    font-size: 0.8125rem;
    font-weight: 400;
    letter-spacing: 0;
    color: var(--color-faint);
    margin-left: 0.15rem;
}

.plan-specs {
    list-style: none;
    margin: 0 0 1.35rem;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
    border-top: 1px solid var(--line);
    padding-top: 0.95rem;
}

.plan-specs li {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 1rem;
}

.plan-cta {
    margin-top: auto;
    width: 100%;
}

.plan-note {
    margin: 1.4rem 0 0;
    font-size: 0.8125rem;
    color: var(--color-faint);
}

.plan-empty {
    grid-column: 1 / -1;
    margin: 0;
    padding: 2rem 1rem;
    border: 1px dashed var(--line);
    border-radius: var(--radius-panel);
    text-align: center;
    font-size: 0.875rem;
    color: var(--color-muted);
}

.link-inline {
    color: var(--color-flare);
    text-decoration: underline;
    text-underline-offset: 3px;
    text-decoration-thickness: 1px;
}

/* ------------------------------ network ---------------------------- */
.network {
    display: grid;
    grid-template-columns: minmax(0, 0.95fr) minmax(0, 1.05fr);
    gap: clamp(2rem, 5vw, 4rem);
    align-items: start;
}

.network-points {
    list-style: none;
    margin: 2rem 0 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 1.3rem;
}

.network-points li {
    display: flex;
    gap: 0.85rem;
}

.point-mark {
    width: 7px;
    height: 7px;
    margin-top: 0.45rem;
    border-radius: 2px;
    background: var(--color-signal);
    flex-shrink: 0;
}

.point-title {
    margin: 0 0 0.2rem;
    font-size: 0.9375rem;
    font-weight: 550;
}

.point-body {
    margin: 0;
    font-size: 0.875rem;
    color: var(--color-muted);
    line-height: 1.55;
}

.node-table {
    list-style: none;
    margin: 0;
    padding: 0.35rem 0;
}

.node-row {
    display: grid;
    grid-template-columns: 2rem minmax(0, 1fr) minmax(5rem, 8rem) 2.6rem;
    align-items: center;
    gap: 0.75rem;
    padding: 0.62rem 1.25rem;
    border-bottom: 1px solid rgba(148, 190, 200, 0.07);
}

.node-row:last-child {
    border-bottom: none;
}

.node-code {
    font-family: var(--font-mono);
    font-size: 0.625rem;
    color: var(--color-faint);
    letter-spacing: 0.06em;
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
}

.node-load {
    display: flex;
    align-items: center;
    gap: 0.5rem;
}

.node-load .meter {
    flex: 1;
}

.node-load-num {
    font-size: 0.6875rem;
    color: var(--color-muted);
    min-width: 2.6ch;
    text-align: right;
}

.node-rate {
    font-size: 0.6875rem;
    color: var(--color-faint);
    text-align: right;
}

/* -------------------------------- log ------------------------------ */
.log-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(17rem, 1fr));
    gap: 0.85rem;
}

.log-item {
    padding: 1.1rem 1.2rem;
    border: 1px solid var(--line);
    border-left: 2px solid var(--color-ink-600);
    border-radius: 0 var(--radius-panel) var(--radius-panel) 0;
    background: var(--color-ink-900);
}

.log-meta {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    margin-bottom: 0.6rem;
}

.log-time {
    font-size: 0.6875rem;
    color: var(--color-faint);
}

.log-title {
    font-size: 0.9375rem;
    margin: 0 0 0.45rem;
    line-height: 1.35;
}

.log-body {
    margin: 0;
    font-size: 0.8125rem;
    line-height: 1.6;
    color: var(--color-muted);
}

/* -------------------------------- faq ------------------------------ */
.faq {
    display: grid;
    grid-template-columns: minmax(0, 0.7fr) minmax(0, 1.3fr);
    gap: clamp(2rem, 5vw, 4rem);
    align-items: start;
}

.faq-list {
    border-top: 1px solid var(--line);
}

.faq-item {
    border-bottom: 1px solid var(--line);
}

.faq-q {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    width: 100%;
    padding: 1.05rem 0;
    background: none;
    border: none;
    color: var(--color-paper);
    font-family: var(--font-display);
    font-size: 1rem;
    font-weight: 550;
    text-align: left;
    cursor: pointer;
}

.faq-sign {
    font-family: var(--font-mono);
    color: var(--color-flare);
    font-size: 1.05rem;
    line-height: 1;
}

.faq-a {
    margin: 0;
    padding: 0 0 1.15rem;
    max-width: 60ch;
    font-size: 0.9375rem;
    line-height: 1.7;
    color: var(--color-muted);
}

/* -------------------------------- cta ------------------------------ */
.cta-band {
    border-top: 1px solid var(--line);
    border-bottom: 1px solid var(--line);
    background: linear-gradient(180deg, rgba(255, 138, 76, 0.05), transparent 70%);
    padding: clamp(2.5rem, 5vw, 3.5rem) 0;
}

.cta-inner {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 2rem;
    flex-wrap: wrap;
}

.cta-title {
    font-size: clamp(1.4rem, 2.6vw, 2rem);
    margin: 0;
    letter-spacing: -0.03em;
    max-width: 34ch;
}

.cta-actions {
    display: flex;
    gap: 0.6rem;
}

/* ------------------------------- footer ---------------------------- */
.site-foot {
    padding: 1.75rem 0 2.5rem;
}

.site-foot-inner {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap;
    font-size: 0.8125rem;
}

.foot-links {
    display: flex;
    gap: 1.25rem;
}

.foot-link {
    color: var(--color-faint);
    transition: color 130ms ease;
}

.foot-link:hover {
    color: var(--color-paper);
}

/* ------------------------------ responsive ------------------------- */
@media (max-width: 960px) {
    .hero-head,
    .network,
    .faq {
        grid-template-columns: minmax(0, 1fr);
    }

    .hero-figures {
        margin-bottom: 0.5rem;
    }
}

@media (max-width: 560px) {
    .shell {
        width: calc(100vw - 1.75rem);
    }

    .hero-figures {
        flex-wrap: wrap;
        gap: 1.25rem;
    }

    .node-row {
        grid-template-columns: 1.8rem minmax(0, 1fr) 3.5rem;
    }

    .node-rate {
        display: none;
    }
}
</style>

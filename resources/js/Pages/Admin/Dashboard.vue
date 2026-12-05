<script setup>
import { computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import FlashToast from '@/Components/FlashToast.vue';

const props = defineProps({
    stats: { type: Object, default: () => ({}) },
    series: { type: Array, default: () => [] },
    recentUsers: { type: Array, default: () => [] },
    recentOrders: { type: Array, default: () => [] },
    nodes: { type: Array, default: () => [] },
    announcements: { type: Array, default: () => [] },
});

const trafficSpark = computed(() => {
    const values = props.series.map((p) => p.traffic);
    const max = Math.max(...values, 1);
    const width = 100;
    const height = 26;
    const points = values.map((value, index) => {
        const x = (index / Math.max(values.length - 1, 1)) * width;
        const y = height - (value / max) * height;
        return `${x.toFixed(2)},${y.toFixed(2)}`;
    });

    return {
        line: `M ${points.join(' L ')}`,
        area: `M 0,${height} L ${points.join(' L ')} L ${width},${height} Z`,
        max,
    };
});

const revenueSpark = computed(() => {
    const values = props.series.map((p) => p.revenue);
    const max = Math.max(...values, 1);
    const height = 26;
    const width = 100;
    const points = values.map((value, index) => {
        const x = (index / Math.max(values.length - 1, 1)) * width;
        const y = height - (value / max) * height;
        return `${x.toFixed(2)},${y.toFixed(2)}`;
    });

    return { line: `M ${points.join(' L ')}`, max };
});

const healthCls = (health) =>
    health === 'critical' ? 'badge-danger' : health === 'busy' ? 'badge-warn' : 'badge-signal';

const healthLabel = (health) =>
    health === 'critical' ? '拥塞' : health === 'busy' ? '繁忙' : '通畅';

const orderStatus = (status) => {
    if (status === 'paid') return { label: '已支付', cls: 'badge-signal' };
    if (status === 'pending') return { label: '待支付', cls: 'badge-warn' };
    return { label: '已取消', cls: '' };
};

const today = new Date().toLocaleDateString('zh-CN', { year: 'numeric', month: 'long', day: 'numeric' });
</script>

<template>
    <Head title="运营总览" />

    <AppLayout>
        <FlashToast />

        <header class="page-head enter">
            <div>
                <p class="label">运营总览 · {{ today }}</p>
                <h1 class="page-title">网络运行状况</h1>
            </div>
            <div class="head-actions">
                <Link :href="route('admin.nodes.index')" class="btn btn-ghost btn-sm">节点</Link>
                <Link :href="route('admin.users.index')" class="btn btn-primary btn-sm">用户</Link>
            </div>
        </header>

        <!-- KPI strip: one row of instrument readouts -->
        <section class="kpi enter enter-2">
            <article class="kpi-cell">
                <p class="label">用户</p>
                <p class="stat-value">{{ stats.users }}</p>
                <p class="kpi-foot"><span class="dot" style="color: var(--color-signal)" /> {{ stats.active_users }} 有效</p>
            </article>
            <article class="kpi-cell">
                <p class="label">今日流量</p>
                <p class="stat-value">{{ stats.traffic_today }}</p>
                <p class="kpi-foot">全节点合计</p>
            </article>
            <article class="kpi-cell">
                <p class="label">累计收入</p>
                <p class="stat-value">{{ stats.revenue }}</p>
                <p class="kpi-foot">本月 {{ stats.month_revenue }}</p>
            </article>
            <article class="kpi-cell">
                <p class="label">节点在线</p>
                <p class="stat-value">{{ stats.nodes_online }}<span class="kpi-unit">/{{ stats.nodes }}</span></p>
                <p class="kpi-foot">在售套餐 {{ stats.plans }}</p>
            </article>
            <article class="kpi-cell">
                <p class="label">待处理</p>
                <p class="stat-value">{{ stats.pending_orders }}</p>
                <p class="kpi-foot">工单 {{ stats.open_tickets }} 张</p>
            </article>
        </section>

        <div class="grid-charts">
            <section class="panel enter enter-3">
                <div class="panel-header">
                    <h2 class="panel-title">流量趋势</h2>
                    <span class="label">14 天</span>
                </div>
                <div class="panel-body chart">
                    <svg viewBox="0 0 100 26" preserveAspectRatio="none" class="spark" role="img" aria-label="近 14 天流量">
                        <defs>
                            <linearGradient id="t-fill" x1="0" y1="0" x2="0" y2="1">
                                <stop offset="0%" stop-color="#37d6a8" stop-opacity="0.3" />
                                <stop offset="100%" stop-color="#37d6a8" stop-opacity="0" />
                            </linearGradient>
                        </defs>
                        <path :d="trafficSpark.area" fill="url(#t-fill)" />
                        <path :d="trafficSpark.line" fill="none" stroke="#37d6a8" stroke-width="0.6" vector-effect="non-scaling-stroke" />
                    </svg>
                    <div class="chart-axis">
                        <span class="data">{{ series[0]?.date }}</span>
                        <span class="data">{{ series[series.length - 1]?.date }}</span>
                    </div>
                </div>
            </section>

            <section class="panel enter enter-3">
                <div class="panel-header">
                    <h2 class="panel-title">收入趋势</h2>
                    <span class="label">14 天</span>
                </div>
                <div class="panel-body chart">
                    <svg viewBox="0 0 100 26" preserveAspectRatio="none" class="spark" role="img" aria-label="近 14 天收入">
                        <path :d="revenueSpark.line" fill="none" stroke="#ff8a4c" stroke-width="0.6" vector-effect="non-scaling-stroke" />
                    </svg>
                    <div class="chart-axis">
                        <span class="data">{{ series[0]?.date }}</span>
                        <span class="data">{{ series[series.length - 1]?.date }}</span>
                    </div>
                </div>
            </section>
        </div>

        <div class="grid-tables">
            <section class="panel enter enter-4">
                <div class="panel-header">
                    <h2 class="panel-title">节点状态</h2>
                    <Link :href="route('admin.nodes.index')" class="btn btn-quiet btn-sm">全部</Link>
                </div>
                <table class="table">
                    <thead>
                        <tr>
                            <th>节点</th>
                            <th>地址</th>
                            <th>负载</th>
                            <th>状态</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="node in nodes" :key="node.id">
                            <td>
                                <span class="node-name">{{ node.name }}</span>
                                <span class="node-group">{{ node.group }}</span>
                            </td>
                            <td class="data muted">{{ node.host }}:{{ node.port }}</td>
                            <td class="load-cell">
                                <div class="meter" :class="{ 'meter-warn': node.load >= 60, 'meter-danger': node.load >= 85 }">
                                    <span :style="{ width: node.load + '%' }" />
                                </div>
                                <span class="data load-num">{{ node.load }}%</span>
                            </td>
                            <td><span class="badge" :class="healthCls(node.health)">{{ healthLabel(node.health) }}</span></td>
                        </tr>
                        <tr v-if="nodes.length === 0">
                            <td colspan="4" class="empty-cell">还没有配置节点。</td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <div class="side-stack">
                <section class="panel enter enter-4">
                    <div class="panel-header">
                        <h2 class="panel-title">新注册</h2>
                        <Link :href="route('admin.users.index')" class="btn btn-quiet btn-sm">全部</Link>
                    </div>
                    <ul class="mini-list">
                        <li v-for="user in recentUsers" :key="user.id" class="mini-item">
                            <span class="mini-avatar">{{ user.name.slice(0, 1) }}</span>
                            <div class="mini-ident">
                                <p class="mini-name">{{ user.name }}</p>
                                <p class="mini-meta">{{ user.email }}</p>
                            </div>
                            <span class="badge" :class="user.is_active ? 'badge-signal' : 'badge'">
                                {{ user.is_active ? '正常' : '停用' }}
                            </span>
                        </li>
                    </ul>
                </section>

                <section class="panel enter enter-4">
                    <div class="panel-header">
                        <h2 class="panel-title">最新订单</h2>
                        <Link :href="route('admin.orders.index')" class="btn btn-quiet btn-sm">全部</Link>
                    </div>
                    <ul class="mini-list">
                        <li v-for="order in recentOrders" :key="order.order_no" class="mini-item">
                            <div class="mini-ident">
                                <p class="mini-name">{{ order.plan_name }}</p>
                                <p class="mini-meta data">{{ order.order_no }}</p>
                            </div>
                            <span class="data order-amount">{{ order.amount }}</span>
                            <span class="badge" :class="orderStatus(order.status).cls">{{ orderStatus(order.status).label }}</span>
                        </li>
                    </ul>
                </section>
            </div>
        </div>
    </AppLayout>
</template>

<style scoped>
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
    margin: 0.25rem 0 0;
    letter-spacing: -0.03em;
}

.head-actions {
    display: flex;
    gap: 0.5rem;
}

/* --------------------------------- kpi ------------------------------ */
.kpi {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(9.5rem, 1fr));
    border: 1px solid var(--line);
    border-radius: var(--radius-panel);
    background: var(--color-ink-850);
    overflow: hidden;
    margin-bottom: 0.85rem;
}

.kpi-cell {
    padding: 0.95rem 1.1rem 1rem;
    border-right: 1px solid var(--line);
    display: flex;
    flex-direction: column;
    gap: 0.35rem;
}

.kpi-cell:last-child {
    border-right: none;
}

.kpi-unit {
    font-size: 0.9rem;
    color: var(--color-faint);
    margin-left: 0.1rem;
}

.kpi-foot {
    margin: 0;
    display: flex;
    align-items: center;
    gap: 0.4rem;
    font-size: 0.75rem;
    color: var(--color-faint);
}

/* -------------------------------- charts ---------------------------- */
.grid-charts {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 0.85rem;
    margin-bottom: 0.85rem;
}

.chart {
    display: flex;
    flex-direction: column;
    gap: 0.4rem;
}

.spark {
    width: 100%;
    height: 5.5rem;
    display: block;
}

.chart-axis {
    display: flex;
    justify-content: space-between;
    font-size: 0.6875rem;
    color: var(--color-faint);
}

/* -------------------------------- tables ---------------------------- */
.grid-tables {
    display: grid;
    grid-template-columns: minmax(0, 1.4fr) minmax(0, 0.6fr);
    gap: 0.85rem;
    align-items: start;
}

.side-stack {
    display: flex;
    flex-direction: column;
    gap: 0.85rem;
}

.node-name {
    display: block;
    font-size: 0.875rem;
}

.node-group {
    display: block;
    font-size: 0.6875rem;
    color: var(--color-faint);
}

.load-cell {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    min-width: 7rem;
}

.load-cell .meter {
    flex: 1;
}

.load-num {
    font-size: 0.6875rem;
    color: var(--color-muted);
    min-width: 2.8ch;
    text-align: right;
}

.empty-cell {
    padding: 1.5rem 0.9rem;
    text-align: center;
    font-size: 0.8125rem;
    color: var(--color-faint);
}

/* -------------------------------- minis ----------------------------- */
.mini-list {
    list-style: none;
    margin: 0;
    padding: 0.25rem 0;
}

.mini-item {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    padding: 0.55rem 1.1rem;
    border-bottom: 1px solid rgba(148, 190, 200, 0.07);
}

.mini-item:last-child {
    border-bottom: none;
}

.mini-avatar {
    display: grid;
    place-items: center;
    width: 1.6rem;
    height: 1.6rem;
    border-radius: 999px;
    border: 1px solid var(--line-strong);
    background: var(--color-ink-800);
    font-size: 0.6875rem;
    color: var(--color-flare);
    flex-shrink: 0;
}

.mini-ident {
    min-width: 0;
    flex: 1;
}

.mini-name {
    margin: 0;
    font-size: 0.8125rem;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.mini-meta {
    margin: 0;
    font-size: 0.6875rem;
    color: var(--color-faint);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.order-amount {
    font-size: 0.8125rem;
    color: var(--color-paper);
}

@media (max-width: 1100px) {
    .grid-charts,
    .grid-tables {
        grid-template-columns: minmax(0, 1fr);
    }
}
</style>

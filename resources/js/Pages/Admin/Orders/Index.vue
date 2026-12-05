<script setup>
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    orders: { type: Object, required: true },
    filters: { type: Object, default: () => ({ status: 'all' }) },
    summary: { type: Object, default: () => ({ paid_total: '¥0.00', pending: 0, count: 0 }) },
});

const STATUSES = [
    { value: 'all', label: '全部' },
    { value: 'paid', label: '已支付' },
    { value: 'pending', label: '待支付' },
    { value: 'cancelled', label: '已取消' },
];

const STATUS_BADGE = {
    paid: { label: '已支付', cls: 'badge badge-signal' },
    pending: { label: '待支付', cls: 'badge badge-warn' },
    cancelled: { label: '已取消', cls: 'badge' },
    /* 退款后状态会变成 refunded：不给它一个中文名就会露出英文原文。 */
    refunded: { label: '已退款', cls: 'badge' },
};

const badgeOf = (status) => STATUS_BADGE[status] ?? { label: status || '—', cls: 'badge' };

const currentStatus = () => props.filters.status ?? 'all';

const setStatus = (value) => {
    if (value === currentStatus()) {
        return;
    }

    router.get(
        route('admin.orders.index'),
        value === 'all' ? {} : { status: value },
        { preserveState: true, preserveScroll: true, replace: true }
    );
};

const updateStatus = (order, event) => {
    const status = event.target.value;

    if (status === order.status) {
        return;
    }

    router.put(route('admin.orders.update', order.id), { status }, {
        preserveScroll: true,
        preserveState: true,
        onError: () => {
            event.target.value = order.status;
        },
    });
};

/* 同一时刻只允许一笔退款在飞，按钮靠这个 id 禁用自己那一行。 */
const refundingId = ref(null);

/* 退款只把钱退回余额，服务周期不回收——这条差异必须写进确认框，不然容易点错。 */
const refund = (order) => {
    if (refundingId.value !== null) {
        return;
    }

    const ok = window.confirm(
        `确认给「${order.user}」的订单 ${order.order_no} 退款 ${order.amount}？`
        + '钱会直接退回该用户的余额，已经开通的服务周期不会回收。',
    );

    if (! ok) {
        return;
    }

    refundingId.value = order.id;
    router.post(route('admin.orders.refund', order.id), {}, {
        preserveScroll: true,
        onFinish: () => {
            refundingId.value = null;
        },
    });
};

const figure = (value) => (typeof value === 'number' ? value.toLocaleString('en-US') : value);
</script>

<template>
    <Head title="订单" />

    <AppLayout>
        <div class="page">
            <header class="page-head enter">
                <div>
                    <h1 class="page-title">订单</h1>
                    <p class="page-note">
                        全部订阅订单与支付状态。标记为已支付会把额度与到期时间写入对应用户账户。
                    </p>
                </div>

                <dl class="figures">
                    <div class="figure">
                        <dt class="label">已支付金额</dt>
                        <dd class="figure-value text-signal">{{ summary.paid_total }}</dd>
                    </div>
                    <div class="figure">
                        <dt class="label">待支付</dt>
                        <dd class="figure-value text-warn">{{ figure(summary.pending) }}</dd>
                    </div>
                    <div class="figure">
                        <dt class="label">订单总数</dt>
                        <dd class="figure-value">{{ figure(summary.count) }}</dd>
                    </div>
                </dl>
            </header>

            <section class="panel enter enter-2">
                <div class="seg-bar">
                    <div class="segments" role="group" aria-label="按订单状态筛选">
                        <button
                            v-for="item in STATUSES"
                            :key="item.value"
                            type="button"
                            class="segment"
                            :class="{ 'is-active': currentStatus() === item.value }"
                            :aria-pressed="currentStatus() === item.value"
                            @click="setStatus(item.value)"
                        >
                            {{ item.label }}
                        </button>
                    </div>

                    <span class="label">{{ orders.total }} 条记录</span>
                </div>

                <div class="table-scroll">
                    <table class="table">
                        <thead>
                            <tr>
                                <th scope="col">订单号</th>
                                <th scope="col">用户</th>
                                <th scope="col">套餐</th>
                                <th scope="col" class="num">金额</th>
                                <th scope="col" class="num">流量</th>
                                <th scope="col">支付方式</th>
                                <th scope="col">状态</th>
                                <th scope="col">下单时间</th>
                                <th scope="col">支付时间</th>
                                <th scope="col" class="num">操作</th>
                            </tr>
                        </thead>

                        <tbody>
                            <tr v-for="order in orders.data" :key="order.id">
                                <td class="data order-no">{{ order.order_no }}</td>

                                <td>
                                    <div class="ident">
                                        <span class="ident-name">{{ order.user }}</span>
                                        <span v-if="order.email" class="ident-mail">{{ order.email }}</span>
                                    </div>
                                </td>

                                <td class="cell-plan">{{ order.plan_name }}</td>

                                <td class="num data">{{ order.amount }}</td>
                                <td class="num data">{{ order.traffic_gb }} GB</td>

                                <td class="cell-pay">{{ order.payment_method || '—' }}</td>

                                <td>
                                    <div class="status-cell">
                                        <span :class="badgeOf(order.status).cls">{{ badgeOf(order.status).label }}</span>
                                        <span v-if="order.refunded_at && order.status !== 'refunded'" class="badge">
                                            已退款
                                        </span>
                                    </div>
                                </td>

                                <td class="data faint">{{ order.created_at }}</td>
                                <td class="data faint">{{ order.paid_at || '—' }}</td>

                                <td class="num">
                                    <div class="row-actions">
                                        <label :for="`order-status-${order.id}`" class="sr-only">
                                            修改订单 {{ order.order_no }} 的状态
                                        </label>
                                        <select
                                            :id="`order-status-${order.id}`"
                                            class="select status-select"
                                            :value="order.status"
                                            @change="updateStatus(order, $event)"
                                        >
                                            <option value="paid">已支付</option>
                                            <option value="pending">待支付</option>
                                            <option value="cancelled">已取消</option>
                                        </select>

                                        <span v-if="order.refunded_at" class="refund-mark">已退款</span>
                                        <button
                                            v-else-if="order.refundable === true"
                                            type="button"
                                            class="btn btn-danger btn-sm"
                                            :disabled="refundingId === order.id"
                                            @click="refund(order)"
                                        >
                                            {{ refundingId === order.id ? '退款中…' : '退款' }}
                                        </button>
                                    </div>
                                </td>
                            </tr>

                            <tr v-if="orders.data.length === 0">
                                <td colspan="10" class="empty">
                                    <p class="empty-text">当前状态下没有订单。</p>
                                    <button
                                        v-if="currentStatus() !== 'all'"
                                        type="button"
                                        class="btn btn-ghost btn-sm"
                                        @click="setStatus('all')"
                                    >
                                        查看全部订单
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <footer v-if="orders.last_page > 1" class="pager">
                    <p class="pager-meta">
                        第 {{ orders.current_page }} / {{ orders.last_page }} 页 · 共 {{ orders.total }} 条
                    </p>

                    <nav class="pager-links" aria-label="分页">
                        <template v-for="(link, index) in orders.links" :key="index">
                            <Link
                                v-if="link.url"
                                :href="link.url"
                                class="pager-btn"
                                :class="{ 'is-active': link.active }"
                                :aria-current="link.active ? 'page' : undefined"
                                preserve-scroll
                                v-html="link.label"
                            />
                            <span v-else class="pager-btn is-disabled" v-html="link.label" />
                        </template>
                    </nav>
                </footer>
            </section>
        </div>
    </AppLayout>
</template>

<style scoped>
.page {
    display: flex;
    flex-direction: column;
    gap: 1.25rem;
    max-width: 88rem;
}

.page-head {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 1.5rem;
    flex-wrap: wrap;
}

.page-title {
    font-size: 1.6rem;
    margin: 0 0 0.4rem;
    letter-spacing: -0.03em;
}

.page-note {
    margin: 0;
    max-width: 54ch;
    font-size: 0.875rem;
    line-height: 1.6;
    color: var(--color-muted);
}

/* ------------------------------ figures ---------------------------- */
.figures {
    display: flex;
    margin: 0;
    border: 1px solid var(--line);
    border-radius: 12px;
    background: var(--color-ink-900);
    overflow: hidden;
}

.figure {
    padding: 0.6rem 1rem 0.65rem;
    border-left: 1px solid var(--line);
    min-width: 6.8rem;
}

.figure:first-child {
    border-left: none;
}

.figure .label {
    display: block;
    margin-bottom: 0.3rem;
}

.figure-value {
    margin: 0;
    font-family: var(--font-display);
    font-size: 1.3rem;
    font-weight: 600;
    line-height: 1;
    letter-spacing: -0.03em;
    font-variant-numeric: tabular-nums;
}

/* ----------------------------- segments ---------------------------- */
.seg-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap;
    padding: 0.75rem 1.1rem;
    border-bottom: 1px solid var(--line);
}

.segments {
    display: inline-flex;
    padding: 2px;
    gap: 2px;
    border: 1px solid var(--line);
    border-radius: 9px;
    background: var(--color-ink-950);
}

.segment {
    border: none;
    background: transparent;
    color: var(--color-muted);
    font-size: 0.8125rem;
    padding: 0.32rem 0.7rem;
    border-radius: 7px;
    cursor: pointer;
    transition: background-color 130ms ease, color 130ms ease;
}

.segment:hover {
    color: var(--color-paper);
}

.segment.is-active {
    background: var(--color-ink-700);
    color: var(--color-paper);
    box-shadow: inset 0 0 0 1px var(--line-strong);
}

/* -------------------------------- table ---------------------------- */
.table-scroll {
    overflow-x: auto;
}

.order-no {
    font-size: 0.75rem;
    color: var(--color-muted);
    white-space: nowrap;
}

.ident {
    display: flex;
    flex-direction: column;
    gap: 0.1rem;
    min-width: 8.5rem;
}

.ident-name {
    font-size: 0.875rem;
    font-weight: 550;
}

.ident-mail {
    font-size: 0.6875rem;
    color: var(--color-faint);
}

.cell-plan {
    white-space: nowrap;
    font-size: 0.8125rem;
    color: var(--color-muted);
}

.cell-pay {
    white-space: nowrap;
    font-size: 0.8125rem;
    color: var(--color-muted);
}

.num {
    text-align: right;
}

.faint {
    color: var(--color-faint);
    white-space: nowrap;
}

.status-select {
    width: auto;
    min-width: 6.4rem;
    padding: 0.28rem 0.5rem;
    font-size: 0.8125rem;
    border-radius: 7px;
}

.status-cell {
    display: flex;
    align-items: center;
    gap: 0.35rem;
    flex-wrap: wrap;
}

/* 状态下拉和退款按钮挤在同一格里：靠右排，换行也不撑破表格。 */
.row-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 0.4rem;
    flex-wrap: wrap;
}

.refund-mark {
    font-size: 0.75rem;
    color: var(--color-faint);
    white-space: nowrap;
}

.empty {
    padding: 2.5rem 1rem;
    text-align: center;
}

.empty-text {
    margin: 0 0 0.85rem;
    color: var(--color-muted);
    font-size: 0.875rem;
}

.sr-only {
    position: absolute;
    width: 1px;
    height: 1px;
    padding: 0;
    margin: -1px;
    overflow: hidden;
    clip: rect(0, 0, 0, 0);
    white-space: nowrap;
    border: 0;
}

/* -------------------------------- pager ---------------------------- */
.pager {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap;
    padding: 0.75rem 1.1rem;
    border-top: 1px solid var(--line);
}

.pager-meta {
    margin: 0;
    font-size: 0.75rem;
    color: var(--color-faint);
    font-variant-numeric: tabular-nums;
}

.pager-links {
    display: flex;
    flex-wrap: wrap;
    gap: 0.25rem;
}

.pager-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 2rem;
    height: 1.9rem;
    padding-inline: 0.55rem;
    border: 1px solid var(--line);
    border-radius: 7px;
    font-size: 0.8125rem;
    color: var(--color-muted);
    transition: background-color 130ms ease, color 130ms ease, border-color 130ms ease;
}

.pager-btn:hover {
    background: var(--color-ink-800);
    color: var(--color-paper);
}

.pager-btn.is-active {
    border-color: rgba(255, 138, 76, 0.45);
    background: rgba(255, 138, 76, 0.08);
    color: var(--color-flare);
}

.pager-btn.is-disabled {
    opacity: 0.35;
    pointer-events: none;
}

@media (max-width: 720px) {
    .figures {
        width: 100%;
    }

    .figure {
        flex: 1;
    }
}
</style>

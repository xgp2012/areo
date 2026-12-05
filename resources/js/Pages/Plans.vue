<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import FlashToast from '@/Components/FlashToast.vue';

const props = defineProps({
    plans: { type: Array, default: () => [] },
    currentPlan: { type: String, default: null },
    orders: { type: Array, default: () => [] },
});

const page = usePage();

const subscribe = (plan) => {
    router.post(route('plans.subscribe', plan.id));
};

// Digits only — the template renders its own "¥" glyph. Cents are kept when
// the plan has them: toFixed(0) turned ¥38.50 into ¥39 while the checkout
// page showed the real amount.
const amountText = (value) => {
    const amount = Number(value);

    return Number.isInteger(amount) ? amount.toFixed(0) : amount.toFixed(2);
};

const statusMeta = (status) => {
    if (status === 'paid') return { label: '已生效', cls: 'badge-signal' };
    if (status === 'pending') return { label: '待支付', cls: 'badge-warn' };
    return { label: '已取消', cls: '' };
};
</script>

<template>
    <Head title="套餐与账单" />

    <AppLayout>
        <FlashToast />

        <header class="page-head enter">
            <div>
                <p class="label">套餐</p>
                <h1 class="page-title">选择一段航线</h1>
                <p class="page-sub">
                    所有套餐共享全部线路。当前套餐
                    <strong>{{ currentPlan || '未订阅' }}</strong>。
                </p>
            </div>
        </header>

        <section class="plan-grid enter enter-2">
            <article
                v-for="plan in plans"
                :key="plan.id"
                class="plan"
                :class="{ 'plan-featured': plan.is_featured, 'plan-current': plan.name === currentPlan }"
            >
                <div class="plan-top">
                    <h2 class="plan-name">{{ plan.name }}</h2>
                    <span v-if="plan.is_featured" class="badge badge-flare">推荐</span>
                    <span v-else-if="plan.name === currentPlan" class="badge badge-signal">当前</span>
                </div>
                <p class="plan-tagline">{{ plan.tagline }}</p>

                <p class="plan-price">
                    <span class="plan-currency">¥</span>{{ amountText(plan.price) }}
                    <span class="plan-period">/ {{ plan.duration_days }} 天</span>
                </p>

                <ul class="plan-specs">
                    <li><span class="label">流量</span><span class="data">{{ plan.traffic_gb }} GB</span></li>
                    <li><span class="label">并发设备</span><span class="data">{{ plan.device_limit }} 台</span></li>
                    <li><span class="label">峰值速率</span><span class="data">{{ plan.speed_limit_mbps }} Mbps</span></li>
                </ul>

                <button
                    type="button"
                    class="btn plan-cta"
                    :class="plan.is_featured ? 'btn-primary' : 'btn-ghost'"
                    @click="subscribe(plan)"
                >
                    {{ Number(plan.price) === 0 ? '立即开通' : plan.name === currentPlan ? '续费此套餐' : '购买此套餐' }}
                </button>
            </article>

            <p v-if="plans.length === 0" class="empty">暂无可购买的套餐。</p>
        </section>

        <section class="panel enter enter-3 orders">
            <div class="panel-header">
                <h2 class="panel-title">账单记录</h2>
                <span class="label">{{ orders.length }} 条</span>
            </div>

            <table class="table">
                <thead>
                    <tr>
                        <th>订单号</th>
                        <th>套餐</th>
                        <th>金额</th>
                        <th>状态</th>
                        <th>下单时间</th>
                        <th>到期</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="order in orders" :key="order.order_no">
                        <td class="data">{{ order.order_no }}</td>
                        <td>{{ order.plan_name }}</td>
                        <td class="data">{{ order.amount }}</td>
                        <td>
                            <span class="badge" :class="statusMeta(order.status).cls">
                                {{ statusMeta(order.status).label }}
                            </span>
                        </td>
                        <td class="data muted">{{ order.created_at }}</td>
                        <td class="data muted">{{ order.expires_at || '—' }}</td>
                        <td class="cell-action">
                            <Link
                                v-if="order.status === 'pending'"
                                :href="route('plans.checkout', { subscription: order.order_no })"
                                class="btn btn-ghost btn-sm"
                            >
                                去支付
                            </Link>
                        </td>
                    </tr>
                    <tr v-if="orders.length === 0">
                        <td colspan="7" class="empty-cell">还没有账单。选择上面的任意套餐即可开始。</td>
                    </tr>
                </tbody>
            </table>
        </section>
    </AppLayout>
</template>

<style scoped>
.page-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 1.5rem;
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

.plan-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(14.5rem, 1fr));
    gap: 0.8rem;
    margin-bottom: 1.6rem;
}

.plan {
    display: flex;
    flex-direction: column;
    padding: 1.15rem 1.15rem 1.05rem;
    border: 1px solid var(--line);
    border-radius: var(--radius-panel);
    background: var(--color-ink-850);
}

.plan-featured {
    border-color: rgba(255, 138, 76, 0.4);
    background:
        linear-gradient(180deg, rgba(255, 138, 76, 0.07), transparent 60%),
        var(--color-ink-850);
}

.plan-current {
    box-shadow: inset 0 0 0 1px rgba(55, 214, 168, 0.28);
}

.plan-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.5rem;
    margin-bottom: 0.25rem;
}

.plan-name {
    font-size: 1rem;
    margin: 0;
}

.plan-tagline {
    margin: 0 0 1rem;
    font-size: 0.8125rem;
    color: var(--color-muted);
    min-height: 1.2rem;
}

.plan-price {
    font-family: var(--font-display);
    font-size: 2.15rem;
    font-weight: 600;
    letter-spacing: -0.035em;
    line-height: 1;
    margin: 0 0 1.1rem;
}

.plan-currency {
    font-size: 1.1rem;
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
    margin: 0 0 1.15rem;
    padding: 0.9rem 0 0;
    border-top: 1px solid var(--line);
    display: flex;
    flex-direction: column;
    gap: 0.45rem;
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

.empty {
    font-size: 0.875rem;
    color: var(--color-faint);
}

/* ------------------------------- orders ----------------------------- */
.orders {
    overflow: hidden;
}

.cell-action {
    text-align: right;
    width: 1%;
    white-space: nowrap;
}

.empty-cell {
    padding: 1.6rem 0.9rem;
    text-align: center;
    font-size: 0.8125rem;
    color: var(--color-faint);
}
</style>

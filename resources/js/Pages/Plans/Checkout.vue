<script setup>
import { computed } from 'vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    order: { type: Object, required: true },
});

const page = usePage();

const form = useForm({
    payment_method: 'alipay',
});

const methods = [
    { value: 'alipay', label: '支付宝', note: '即时到账' },
    { value: 'wechat', label: '微信支付', note: '扫码支付' },
    { value: 'balance', label: '账户余额', note: `当前余额 ¥${page.props.auth.user?.balance ?? '0.00'}` },
];

const submit = () => {
    form.post(route('plans.pay', { subscription: props.order.order_no }));
};

const alreadyPaid = computed(() => props.order.status === 'paid');
const isCancelled = computed(() => props.order.status === 'cancelled');
const isFree = computed(() => Number(props.order.raw_amount) === 0);
</script>

<template>
    <Head title="订单结算" />

    <AppLayout>
        <header class="page-head enter">
            <div>
                <p class="label">结算</p>
                <h1 class="page-title">确认订单</h1>
                <p class="page-sub">订单号 <span class="data">{{ order.order_no }}</span></p>
            </div>
            <Link :href="route('plans')" class="btn btn-quiet btn-sm">返回套餐</Link>
        </header>

        <div class="checkout enter enter-2">
            <section class="panel">
                <div class="panel-header">
                    <h2 class="panel-title">订单内容</h2>
                </div>
                <div class="panel-body">
                    <dl class="order-lines">
                        <div>
                            <dt class="label">套餐</dt>
                            <dd>{{ order.plan_name }}</dd>
                        </div>
                        <div>
                            <dt class="label">流量</dt>
                            <dd class="data">{{ order.traffic_gb }} GB</dd>
                        </div>
                        <div>
                            <dt class="label">周期</dt>
                            <dd class="data">{{ order.duration_days }} 天</dd>
                        </div>
                    </dl>

                    <div class="total">
                        <span class="label">应付金额</span>
                        <span class="total-value">{{ order.amount }}</span>
                    </div>
                </div>
            </section>

            <section class="panel">
                <div class="panel-header">
                    <h2 class="panel-title">支付方式</h2>
                </div>
                <div class="panel-body">
                    <div v-if="alreadyPaid" class="paid-note">
                        <p class="paid-title">该订单已支付</p>
                        <p class="paid-body">套餐已生效，订阅地址可以立即使用。</p>
                        <Link :href="route('dashboard')" class="btn btn-primary btn-sm">回到控制台</Link>
                    </div>

                    <!-- A cancelled order cannot be settled, so it must not offer a pay button. -->
                    <div v-else-if="isCancelled" class="paid-note">
                        <p class="paid-title">该订单已取消</p>
                        <p class="paid-body">已取消的订单无法支付，请重新选择一个套餐。</p>
                        <Link :href="route('plans')" class="btn btn-primary btn-sm">重新选择套餐</Link>
                    </div>

                    <form v-else @submit.prevent="submit" class="pay-form">
                        <div v-if="isFree" class="free-note">
                            该套餐为免费套餐，确认后立即生效。
                        </div>

                        <fieldset v-else class="methods">
                            <legend class="label">选择支付渠道</legend>
                            <label v-for="method in methods" :key="method.value" class="method">
                                <input
                                    v-model="form.payment_method"
                                    type="radio"
                                    name="payment_method"
                                    :value="method.value"
                                    class="method-input"
                                />
                                <span class="method-body">
                                    <span class="method-label">{{ method.label }}</span>
                                    <span class="method-note">{{ method.note }}</span>
                                </span>
                            </label>
                        </fieldset>

                        <p v-if="form.errors.payment_method" class="field-error">{{ form.errors.payment_method }}</p>

                        <p class="pay-note">
                            这是演示环境的模拟收款：点击下方按钮即视为支付成功，不会产生真实扣款。
                        </p>

                        <button type="submit" class="btn btn-primary pay-submit" :disabled="form.processing">
                            {{ form.processing ? '正在处理…' : `确认支付 ${order.amount}` }}
                        </button>
                    </form>
                </div>
            </section>
        </div>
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

.checkout {
    display: grid;
    grid-template-columns: minmax(0, 0.85fr) minmax(0, 1.15fr);
    gap: 0.85rem;
    align-items: start;
    max-width: 62rem;
}

.order-lines {
    display: flex;
    flex-direction: column;
    gap: 0.7rem;
    margin: 0;
}

.order-lines div {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 1rem;
    padding-bottom: 0.7rem;
    border-bottom: 1px solid rgba(148, 190, 200, 0.07);
}

.order-lines div:last-child {
    border-bottom: none;
    padding-bottom: 0;
}

.order-lines dd {
    margin: 0;
    font-size: 0.9375rem;
}

.total {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    margin-top: 1.1rem;
    padding-top: 1rem;
    border-top: 1px solid var(--line-strong);
}

.total-value {
    font-family: var(--font-display);
    font-size: 1.9rem;
    font-weight: 600;
    letter-spacing: -0.03em;
    color: var(--color-flare);
}

.methods {
    border: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
}

.methods legend {
    margin-bottom: 0.6rem;
}

.method {
    display: flex;
    align-items: center;
    gap: 0.7rem;
    padding: 0.7rem 0.85rem;
    border: 1px solid var(--line-strong);
    border-radius: 9px;
    cursor: pointer;
    transition: border-color 130ms ease, background-color 130ms ease;
}

.method:hover {
    border-color: var(--color-ink-600);
}

.method:has(:checked) {
    border-color: var(--color-flare);
    background: rgba(255, 138, 76, 0.06);
}

.method-input {
    accent-color: var(--color-flare);
    width: 0.95rem;
    height: 0.95rem;
}

.method-body {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 1rem;
    flex: 1;
}

.method-label {
    font-size: 0.9375rem;
}

.method-note {
    font-size: 0.75rem;
    color: var(--color-faint);
}

.pay-form {
    display: flex;
    flex-direction: column;
    gap: 0.9rem;
}

.pay-note {
    margin: 0;
    font-size: 0.75rem;
    line-height: 1.6;
    color: var(--color-faint);
}

.pay-submit {
    width: 100%;
    padding-block: 0.7rem;
    margin-top: 0.2rem;
}

.free-note {
    padding: 0.75rem 0.9rem;
    border-radius: 9px;
    border: 1px solid rgba(55, 214, 168, 0.3);
    background: rgba(55, 214, 168, 0.07);
    font-size: 0.875rem;
    color: var(--color-signal);
}

.paid-note {
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
    align-items: flex-start;
}

.paid-title {
    margin: 0;
    font-size: 0.9375rem;
    font-weight: 600;
    color: var(--color-signal);
}

.paid-body {
    margin: 0;
    font-size: 0.875rem;
    color: var(--color-muted);
}

@media (max-width: 900px) {
    .checkout {
        grid-template-columns: minmax(0, 1fr);
    }
}
</style>

<script setup>
import { computed } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import MeterBar from '@/Components/MeterBar.vue';

const props = defineProps({
    user: { type: Object, required: true },
    subscriptions: { type: Array, default: () => [] },
});

/** "2026-01-31 18:00" -> "2026-01-31T18:00" for <input type="datetime-local"> */
const toDateTimeLocal = (value) => {
    if (!value) {
        return '';
    }

    return String(value).replace(' ', 'T').slice(0, 16);
};

/** Format::money() renders "¥1,234.00"; the input needs the bare number. */
const toAmount = (value) => {
    if (value === null || value === undefined) {
        return '';
    }

    const parsed = parseFloat(String(value).replace(/[^0-9.-]/g, ''));

    return Number.isFinite(parsed) ? parsed : '';
};

const form = useForm({
    // `user.name` is already the display name (nickname ?? name), so prefilling
    // it cannot blank out an existing nickname on submit.
    nickname: props.user.name ?? '',
    is_active: props.user.is_active ? '1' : '0',
    is_admin: props.user.is_admin ? '1' : '0',
    traffic_limit_gb: '',
    expired_at: toDateTimeLocal(props.user.expires_at),
    balance: toAmount(props.user.balance),
});

const submit = () => {
    // An empty `traffic_limit_gb` would be coerced to 0 by the controller and
    // wipe the quota, so omit the key entirely when the operator leaves it blank.
    form
        .transform((data) => {
            const payload = { ...data };

            if (payload.traffic_limit_gb === '' || payload.traffic_limit_gb === null) {
                delete payload.traffic_limit_gb;
            }

            if (payload.balance === '' || payload.balance === null) {
                delete payload.balance;
            }

            return payload;
        })
        .put(route('admin.users.update', props.user.id), {
            preserveScroll: true,
            onSuccess: () => {
                form.defaults({
                    nickname: form.nickname,
                    is_active: form.is_active,
                    is_admin: form.is_admin,
                    traffic_limit_gb: form.traffic_limit_gb,
                    expired_at: form.expired_at,
                    balance: form.balance,
                });
            },
        });
};

const destroy = () => {
    if (!confirm(`确认删除账户「${props.user.name}」？该操作不可撤销。`)) {
        return;
    }

    router.delete(route('admin.users.destroy', props.user.id));
};

const statusBadge = (status) => {
    if (status === 'paid') return { label: '已支付', cls: 'badge badge-signal' };
    if (status === 'cancelled') return { label: '已取消', cls: 'badge' };
    if (status === 'pending') return { label: '待支付', cls: 'badge badge-warn' };

    return { label: status || '—', cls: 'badge' };
};

const factRows = computed(() => [
    { label: '上次登录', value: props.user.last_login_at || '从未登录' },
    { label: '登录 IP', value: props.user.last_login_ip || '—' },
    { label: '注册时间', value: props.user.created_at || '—' },
    { label: '账户余额', value: props.user.balance || '—' },
]);
</script>

<template>
    <Head :title="`用户 · ${user.name}`" />

    <AppLayout>
        <div class="page">
            <header class="page-head enter">
                <div class="head-left">
                    <Link :href="route('admin.users.index')" class="back-link">← 返回用户列表</Link>
                    <h1 class="page-title">{{ user.name }}</h1>
                    <p class="page-note">
                        <span class="data">{{ user.email }}</span>
                        <span class="head-sep">·</span>
                        <span class="badge" :class="user.is_admin ? 'badge-flare' : ''">
                            {{ user.is_admin ? '管理员' : '普通用户' }}
                        </span>
                        <span class="badge" :class="user.is_active ? 'badge-signal' : ''">
                            {{ user.is_active ? '已启用' : '已停用' }}
                        </span>
                    </p>
                </div>

                <dl class="figures">
                    <div class="figure">
                        <dt class="label">已用流量</dt>
                        <dd class="figure-value">{{ user.traffic_used }}</dd>
                    </div>
                    <div class="figure">
                        <dt class="label">流量额度</dt>
                        <dd class="figure-value">{{ user.traffic_limit }}</dd>
                    </div>
                    <div class="figure">
                        <dt class="label">使用率</dt>
                        <dd class="figure-value">{{ user.percent }}%</dd>
                    </div>
                </dl>
            </header>

            <div class="columns enter enter-2">
                <!-- ------------------------- left: form --------------------- -->
                <div class="col-main">
                    <section class="panel">
                        <div class="panel-header">
                            <span class="panel-title">账户资料</span>
                            <span class="label">保存后立即生效</span>
                        </div>

                        <form class="panel-body form-body" @submit.prevent="submit">
                            <div class="grid">
                                <div class="field">
                                    <label for="user-nickname" class="field-label">昵称</label>
                                    <input
                                        id="user-nickname"
                                        v-model="form.nickname"
                                        type="text"
                                        class="input"
                                        maxlength="32"
                                        placeholder="留空则显示注册名"
                                        :aria-invalid="!!form.errors.nickname"
                                    />
                                    <p v-if="form.errors.nickname" class="field-error">{{ form.errors.nickname }}</p>
                                </div>

                                <div class="field">
                                    <label for="user-expired" class="field-label">到期时间</label>
                                    <input
                                        id="user-expired"
                                        v-model="form.expired_at"
                                        type="datetime-local"
                                        class="input"
                                        :aria-invalid="!!form.errors.expired_at"
                                    />
                                    <p v-if="form.errors.expired_at" class="field-error">{{ form.errors.expired_at }}</p>
                                </div>

                                <div class="field">
                                    <label for="user-traffic-limit" class="field-label">流量上限 (GB)</label>
                                    <input
                                        id="user-traffic-limit"
                                        v-model="form.traffic_limit_gb"
                                        type="number"
                                        min="0"
                                        step="1"
                                        class="input"
                                        placeholder="留空表示不调整"
                                        :aria-invalid="!!form.errors.traffic_limit_gb"
                                    />
                                    <p v-if="form.errors.traffic_limit_gb" class="field-error">
                                        {{ form.errors.traffic_limit_gb }}
                                    </p>
                                </div>

                                <div class="field">
                                    <label for="user-balance" class="field-label">余额</label>
                                    <input
                                        id="user-balance"
                                        v-model="form.balance"
                                        type="number"
                                        min="0"
                                        step="0.01"
                                        class="input"
                                        :aria-invalid="!!form.errors.balance"
                                    />
                                    <p v-if="form.errors.balance" class="field-error">{{ form.errors.balance }}</p>
                                </div>

                                <div class="field">
                                    <label for="user-status" class="field-label">账户状态</label>
                                    <select
                                        id="user-status"
                                        v-model="form.is_active"
                                        class="select"
                                        :aria-invalid="!!form.errors.is_active"
                                    >
                                        <option value="1">启用</option>
                                        <option value="0">停用</option>
                                    </select>
                                    <p v-if="form.errors.is_active" class="field-error">{{ form.errors.is_active }}</p>
                                </div>

                                <div class="field">
                                    <label for="user-role" class="field-label">角色</label>
                                    <select
                                        id="user-role"
                                        v-model="form.is_admin"
                                        class="select"
                                        :aria-invalid="!!form.errors.is_admin"
                                    >
                                        <option value="0">普通用户</option>
                                        <option value="1">管理员</option>
                                    </select>
                                    <p v-if="form.errors.is_admin" class="field-error">{{ form.errors.is_admin }}</p>
                                </div>
                            </div>

                            <p v-if="form.errors.user" class="field-error">{{ form.errors.user }}</p>

                            <div class="form-foot">
                                <button type="submit" class="btn btn-primary" :disabled="form.processing">
                                    {{ form.processing ? '保存中…' : '保存修改' }}
                                </button>
                                <button type="button" class="btn btn-danger" @click="destroy">删除账户</button>
                            </div>
                        </form>
                    </section>

                    <section class="panel subs-panel">
                        <div class="panel-header">
                            <span class="panel-title">订阅记录</span>
                            <span class="label">{{ subscriptions.length }} 条</span>
                        </div>

                        <div v-if="subscriptions.length" class="table-scroll">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th scope="col">订单号</th>
                                        <th scope="col">套餐</th>
                                        <th scope="col" class="num">金额</th>
                                        <th scope="col">状态</th>
                                        <th scope="col">创建时间</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="sub in subscriptions" :key="sub.order_no">
                                        <td class="data">{{ sub.order_no }}</td>
                                        <td>{{ sub.plan_name }}</td>
                                        <td class="num data">{{ sub.amount }}</td>
                                        <td>
                                            <span :class="statusBadge(sub.status).cls">
                                                {{ statusBadge(sub.status).label }}
                                            </span>
                                        </td>
                                        <td class="data faint">{{ sub.created_at }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <p v-else class="panel-body empty-text">该账户还没有任何订阅记录。</p>
                    </section>
                </div>

                <!-- ------------------------ right: sidebar ------------------- -->
                <aside class="col-side">
                    <section class="panel">
                        <div class="panel-header">
                            <span class="panel-title">连接信息</span>
                        </div>

                        <dl class="panel-body facts">
                            <div class="fact">
                                <dt class="label">UUID</dt>
                                <dd class="data fact-value">{{ user.uuid || '—' }}</dd>
                            </div>
                            <div class="fact">
                                <dt class="label">端口</dt>
                                <dd class="data fact-value">{{ user.port ?? '—' }}</dd>
                            </div>
                            <div class="fact">
                                <dt class="label">加密方式</dt>
                                <dd class="data fact-value">{{ user.method || '—' }}</dd>
                            </div>
                        </dl>
                    </section>

                    <section class="panel">
                        <div class="panel-header">
                            <span class="panel-title">账户事实</span>
                        </div>

                        <dl class="panel-body facts">
                            <div v-for="fact in factRows" :key="fact.label" class="fact">
                                <dt class="label">{{ fact.label }}</dt>
                                <dd class="data fact-value">{{ fact.value }}</dd>
                            </div>
                        </dl>
                    </section>

                    <section class="panel">
                        <div class="panel-header">
                            <span class="panel-title">流量使用</span>
                            <span class="label">{{ user.percent }}%</span>
                        </div>

                        <div class="panel-body">
                            <MeterBar :value="user.percent" tone="auto" showLabel label="流量使用率" />
                            <p class="meter-note">{{ user.traffic_used }} / {{ user.traffic_limit }}</p>
                        </div>
                    </section>
                </aside>
            </div>
        </div>
    </AppLayout>
</template>

<style scoped>
.page {
    display: flex;
    flex-direction: column;
    gap: 1.25rem;
    max-width: 82rem;
}

.page-head {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 1.5rem;
    flex-wrap: wrap;
}

.head-left {
    min-width: 0;
}

.back-link {
    display: inline-block;
    margin-bottom: 0.55rem;
    font-size: 0.8125rem;
    color: var(--color-muted);
    transition: color 130ms ease;
}

.back-link:hover {
    color: var(--color-flare);
}

.page-title {
    font-size: 1.6rem;
    margin: 0 0 0.4rem;
    letter-spacing: -0.03em;
}

.page-note {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 0.5rem;
    margin: 0;
    font-size: 0.8125rem;
    color: var(--color-muted);
}

.head-sep {
    color: var(--color-faint);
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
    min-width: 6.6rem;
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
    font-size: 1.25rem;
    font-weight: 600;
    line-height: 1;
    letter-spacing: -0.03em;
    font-variant-numeric: tabular-nums;
}

/* ------------------------------ columns ---------------------------- */
.columns {
    display: grid;
    grid-template-columns: minmax(0, 1.55fr) minmax(0, 1fr);
    gap: 1rem;
    align-items: start;
}

.col-main,
.col-side {
    display: flex;
    flex-direction: column;
    gap: 1rem;
    min-width: 0;
}

/* -------------------------------- form ----------------------------- */
.form-body {
    display: flex;
    flex-direction: column;
    gap: 1.1rem;
}

.grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 1rem;
}

.field {
    display: flex;
    flex-direction: column;
    min-width: 0;
}

.form-foot {
    display: flex;
    align-items: center;
    gap: 0.65rem;
    padding-top: 0.35rem;
    border-top: 1px solid var(--line);
    margin-top: 0.15rem;
}

.form-foot .btn-danger {
    margin-left: auto;
}

/* ------------------------------ sidebar ---------------------------- */
.facts {
    display: flex;
    flex-direction: column;
    gap: 0.85rem;
    margin: 0;
}

.fact {
    display: flex;
    flex-direction: column;
    gap: 0.22rem;
    min-width: 0;
}

.fact-value {
    margin: 0;
    font-size: 0.8125rem;
    color: var(--color-paper);
    overflow-wrap: anywhere;
}

.meter-note {
    margin: 0.6rem 0 0;
    font-size: 0.75rem;
    color: var(--color-faint);
    font-variant-numeric: tabular-nums;
}

/* ------------------------------ subs ------------------------------- */
.subs-panel .table-scroll {
    overflow-x: auto;
}

.num {
    text-align: right;
}

.faint {
    color: var(--color-faint);
}

.empty-text {
    margin: 0;
    color: var(--color-muted);
    font-size: 0.875rem;
}

@media (max-width: 960px) {
    .columns {
        grid-template-columns: minmax(0, 1fr);
    }
}

@media (max-width: 620px) {
    .grid {
        grid-template-columns: minmax(0, 1fr);
    }

    .figures {
        width: 100%;
    }

    .figure {
        flex: 1;
    }
}
</style>

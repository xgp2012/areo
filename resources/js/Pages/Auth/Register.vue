<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import BrandMark from '@/Components/BrandMark.vue';

defineProps({
    plans: { type: Array, default: () => [] },
});

const form = useForm({
    name: '',
    email: '',
    password: '',
    password_confirmation: '',
    invite_code: '',
});

const submit = () => {
    form.post(route('register.store'), {
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
};

// Cents are kept when the plan has them, matching the checkout page.
const amountText = (value) => {
    const amount = Number(value);

    return Number.isInteger(amount) ? amount.toFixed(0) : amount.toFixed(2);
};
</script>

<template>
    <Head title="创建账户" />

    <div class="auth-shell">
        <div class="auth-grid">
            <div class="auth-visual">
                <Link :href="route('home')" class="auth-brand">
                    <BrandMark :size="22" />
                    <span class="auth-brand-name">Aero Panel</span>
                </Link>

                <div class="auth-visual-body">
                    <p class="auth-kicker">第一步 / Step 01</p>
                    <h1 class="auth-title">先建账户，<br />再选航线。</h1>
                    <p class="auth-note">
                        注册后即可看到实时线路与订阅地址。套餐可以稍后再买，先确认线路质量。
                    </p>
                </div>

                <div class="auth-plans">
                    <p class="label">可随时切换的套餐</p>
                    <ul class="plan-list">
                        <li v-for="plan in plans" :key="plan.id">
                            <span class="plan-name">{{ plan.name }}</span>
                            <span class="data plan-meta">¥{{ amountText(plan.price) }} · {{ plan.traffic_gb }} GB</span>
                        </li>
                    </ul>
                </div>
            </div>

            <div class="auth-form-side">
                <div class="auth-form-wrap">
                    <h2 class="auth-form-title">创建账户</h2>
                    <p class="auth-form-sub">
                        已有账户？<Link :href="route('login')" class="auth-link">直接登录</Link>
                    </p>

                    <form class="auth-form" @submit.prevent="submit">
                        <div class="field">
                            <label for="name" class="field-label">昵称</label>
                            <input
                                id="name"
                                v-model="form.name"
                                type="text"
                                class="input"
                                autocomplete="nickname"
                                autofocus
                                required
                                :aria-invalid="!!form.errors.name"
                            />
                            <p v-if="form.errors.name" class="field-error">{{ form.errors.name }}</p>
                        </div>

                        <div class="field">
                            <label for="email" class="field-label">邮箱</label>
                            <input
                                id="email"
                                v-model="form.email"
                                type="email"
                                class="input"
                                autocomplete="email"
                                required
                                :aria-invalid="!!form.errors.email"
                            />
                            <p v-if="form.errors.email" class="field-error">{{ form.errors.email }}</p>
                        </div>

                        <div class="field-row">
                            <div class="field">
                                <label for="password" class="field-label">密码</label>
                                <input
                                    id="password"
                                    v-model="form.password"
                                    type="password"
                                    class="input"
                                    autocomplete="new-password"
                                    required
                                    :aria-invalid="!!form.errors.password"
                                />
                                <p v-if="form.errors.password" class="field-error">{{ form.errors.password }}</p>
                            </div>

                            <div class="field">
                                <label for="password_confirmation" class="field-label">确认密码</label>
                                <input
                                    id="password_confirmation"
                                    v-model="form.password_confirmation"
                                    type="password"
                                    class="input"
                                    autocomplete="new-password"
                                    required
                                />
                            </div>
                        </div>

                        <div class="field">
                            <label for="invite_code" class="field-label">
                                邀请码 <span class="optional">选填</span>
                            </label>
                            <input
                                id="invite_code"
                                v-model="form.invite_code"
                                type="text"
                                class="input"
                                autocomplete="off"
                                :aria-invalid="!!form.errors.invite_code"
                            />
                            <p v-if="form.errors.invite_code" class="field-error">{{ form.errors.invite_code }}</p>
                        </div>

                        <button type="submit" class="btn btn-primary auth-submit" :disabled="form.processing">
                            {{ form.processing ? '正在创建…' : '创建账户' }}
                        </button>

                        <p class="auth-terms">
                            点击创建即表示同意服务条款与可接受使用政策。我们不记录你的访问内容。
                        </p>
                    </form>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.auth-shell {
    min-height: 100vh;
    display: grid;
    place-items: center;
    padding: 1.25rem;
}

.auth-grid {
    display: grid;
    grid-template-columns: minmax(0, 0.92fr) minmax(0, 1.08fr);
    width: min(66rem, 100%);
    min-height: min(40rem, calc(100vh - 2.5rem));
    border: 1px solid var(--line);
    border-radius: 18px;
    overflow: hidden;
    background: var(--color-ink-900);
    box-shadow: 0 40px 100px -60px rgba(0, 0, 0, 0.9);
}

.auth-visual {
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 2rem;
    padding: 1.85rem 1.9rem;
    background:
        linear-gradient(155deg, rgba(55, 214, 168, 0.11), transparent 55%),
        linear-gradient(0deg, rgba(255, 138, 76, 0.06), transparent 60%),
        var(--color-ink-850);
    border-right: 1px solid var(--line);
    position: relative;
    overflow: hidden;
}

.auth-visual::after {
    content: '';
    position: absolute;
    inset: -30% -25% auto auto;
    width: 60%;
    height: 60%;
    background: radial-gradient(closest-side, rgba(55, 214, 168, 0.14), transparent);
    pointer-events: none;
}

.auth-brand {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
    position: relative;
    z-index: 1;
}

.auth-brand-name {
    font-family: var(--font-display);
    font-size: 1rem;
    font-weight: 600;
    letter-spacing: -0.02em;
}

.auth-visual-body {
    position: relative;
    z-index: 1;
}

.auth-kicker {
    font-family: var(--font-mono);
    font-size: 0.6875rem;
    letter-spacing: 0.16em;
    text-transform: uppercase;
    color: var(--color-signal);
    margin: 0 0 0.9rem;
}

.auth-title {
    font-size: clamp(2.2rem, 3.6vw, 3rem);
    line-height: 1.02;
    letter-spacing: -0.04em;
    margin: 0 0 1rem;
}

.auth-note {
    margin: 0;
    max-width: 24rem;
    font-size: 0.9375rem;
    line-height: 1.65;
    color: color-mix(in srgb, var(--color-paper) 72%, transparent);
}

.auth-plans {
    position: relative;
    z-index: 1;
    border-top: 1px solid var(--line-strong);
    padding-top: 1.1rem;
}

.plan-list {
    list-style: none;
    margin: 0.6rem 0 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 0.4rem;
}

.plan-list li {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 1rem;
    font-size: 0.8125rem;
}

.plan-name {
    color: color-mix(in srgb, var(--color-paper) 85%, transparent);
}

.plan-meta {
    font-size: 0.75rem;
    color: color-mix(in srgb, var(--color-paper) 55%, transparent);
}

.auth-form-side {
    display: grid;
    place-items: center;
    padding: 2.25rem 1.75rem;
    background: var(--color-ink-950);
}

.auth-form-wrap {
    width: min(25rem, 100%);
}

.auth-form-title {
    font-size: 1.5rem;
    margin: 0 0 0.4rem;
    letter-spacing: -0.025em;
}

.auth-form-sub {
    margin: 0 0 1.6rem;
    font-size: 0.875rem;
    color: var(--color-muted);
}

.auth-link {
    color: var(--color-flare);
    text-decoration: underline;
    text-underline-offset: 3px;
}

.auth-form {
    display: flex;
    flex-direction: column;
    gap: 1rem;
}

.field {
    display: flex;
    flex-direction: column;
    min-width: 0;
}

.field-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 0.75rem;
}

.optional {
    font-weight: 400;
    color: var(--color-faint);
    font-size: 0.75rem;
}

.auth-submit {
    margin-top: 0.4rem;
    width: 100%;
    padding-block: 0.65rem;
}

.auth-terms {
    margin: 0;
    font-size: 0.6875rem;
    line-height: 1.6;
    color: var(--color-faint);
}

@media (max-width: 900px) {
    .auth-grid {
        grid-template-columns: minmax(0, 1fr);
        min-height: 0;
    }

    .auth-visual {
        border-right: none;
        border-bottom: 1px solid var(--line);
        padding: 1.5rem;
        gap: 1.4rem;
    }

    .auth-plans {
        display: none;
    }

    .auth-form-side {
        padding: 1.75rem 1.4rem 2rem;
    }

    .field-row {
        grid-template-columns: 1fr;
    }
}
</style>

<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref, watch } from 'vue';
import BrandMark from '@/Components/BrandMark.vue';

defineProps({
    status: { type: String, default: null },
    stats: { type: Object, default: () => ({}) },
    canResend: { type: Boolean, default: false },
});

const form = useForm({
    email: '',
    password: '',
    remember: false,
});

const submit = () => {
    form.post(route('login.store'), {
        onFinish: () => form.reset('password'),
    });
};

/* 重发验证邮件：与登录表单完全独立，只是把登录框里的邮箱带过来当默认值。 */
const resendEmail = ref('');
const resendSending = ref(false);

watch(
    () => form.email,
    (value) => {
        if (value) {
            resendEmail.value = value;
        }
    },
    { immediate: true },
);

const resend = () => {
    resendSending.value = true;

    router.post(
        route('verification.resend'),
        { email: resendEmail.value },
        {
            preserveScroll: true,
            preserveState: true,
            onFinish: () => {
                resendSending.value = false;
            },
        },
    );
};
</script>

<template>
    <Head title="登录" />

    <div class="auth-shell">
        <div class="auth-grid">
            <!-- Left: the literal "gate" panel -->
            <div class="auth-visual">
                <Link :href="route('home')" class="auth-brand">
                    <BrandMark :size="22" />
                    <span class="auth-brand-name">Aero Panel</span>
                </Link>

                <div class="auth-visual-body">
                    <p class="auth-kicker">登机口 / Gate</p>
                    <h1 class="auth-title">继续你的<br />航线。</h1>
                    <p class="auth-note">
                        登录后可以看到实时流量、当前套餐与一条随时可用的订阅地址。
                    </p>
                </div>

                <ul class="auth-facts">
                    <li><span class="data">{{ stats.nodes_total ?? 0 }}</span> 条线路在线</li>
                    <li><span class="data">{{ stats.countries_total ?? 0 }}</span> 个国家或地区</li>
                    <li><span class="data">{{ Number(stats.total_users ?? 0).toLocaleString('en-US') }}</span> 个注册账户</li>
                </ul>
            </div>

            <!-- Right: form -->
            <div class="auth-form-side">
                <div class="auth-form-wrap">
                    <h2 class="auth-form-title">登录账户</h2>
                    <p class="auth-form-sub">
                        还没有账户？<Link :href="route('register')" class="auth-link">创建一个</Link>
                    </p>

                    <div v-if="status" class="auth-status">{{ status }}</div>

                    <form class="auth-form" @submit.prevent="submit">
                        <div class="field">
                            <label for="email" class="field-label">邮箱</label>
                            <input
                                id="email"
                                v-model="form.email"
                                type="email"
                                class="input"
                                autocomplete="username"
                                autofocus
                                required
                                :aria-invalid="!!form.errors.email"
                            />
                            <p v-if="form.errors.email" class="field-error">{{ form.errors.email }}</p>
                        </div>

                        <div class="field">
                            <label for="password" class="field-label">密码</label>
                            <input
                                id="password"
                                v-model="form.password"
                                type="password"
                                class="input"
                                autocomplete="current-password"
                                required
                                :aria-invalid="!!form.errors.password"
                            />
                            <p v-if="form.errors.password" class="field-error">{{ form.errors.password }}</p>
                        </div>

                        <p class="auth-forgot">
                            <Link :href="route('password.request')" class="auth-link">忘记密码？</Link>
                        </p>

                        <label class="check">
                            <input v-model="form.remember" type="checkbox" class="check-input" />
                            <span>保持登录状态</span>
                        </label>

                        <button type="submit" class="btn btn-primary auth-submit" :disabled="form.processing">
                            {{ form.processing ? '正在验证…' : '登录' }}
                        </button>
                    </form>

                    <div v-if="canResend" class="auth-resend">
                        <p class="auth-resend-note">邮箱还没验证？输入注册时用的邮箱，重新发一封验证邮件。</p>

                        <form class="auth-resend-form" @submit.prevent="resend">
                            <input
                                id="resend-email"
                                v-model="resendEmail"
                                type="email"
                                class="input"
                                autocomplete="username"
                                maxlength="120"
                                aria-label="注册时使用的邮箱"
                                placeholder="you@example.com"
                                required
                            />
                            <button type="submit" class="btn btn-ghost btn-sm auth-resend-btn" :disabled="resendSending">
                                {{ resendSending ? '发送中…' : '重新发送验证邮件' }}
                            </button>
                        </form>
                    </div>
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
    width: min(64rem, 100%);
    min-height: min(38rem, calc(100vh - 2.5rem));
    border: 1px solid var(--line);
    border-radius: 18px;
    overflow: hidden;
    background: var(--color-ink-900);
    box-shadow: 0 40px 100px -60px rgba(0, 0, 0, 0.9);
}

/* ------------------------------- visual ---------------------------- */
.auth-visual {
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    gap: 2rem;
    padding: 1.85rem 1.9rem;
    background:
        linear-gradient(155deg, rgba(255, 138, 76, 0.13), transparent 55%),
        linear-gradient(0deg, rgba(55, 214, 168, 0.06), transparent 60%),
        var(--color-ink-850);
    border-right: 1px solid var(--line);
    position: relative;
    overflow: hidden;
}

.auth-visual::after {
    content: '';
    position: absolute;
    inset: auto -20% -55% -20%;
    height: 70%;
    background: radial-gradient(closest-side, rgba(255, 138, 76, 0.16), transparent);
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
    color: var(--color-flare);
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

.auth-facts {
    list-style: none;
    margin: 0;
    padding: 1.1rem 0 0;
    border-top: 1px solid var(--line-strong);
    display: flex;
    flex-direction: column;
    gap: 0.45rem;
    font-size: 0.8125rem;
    color: color-mix(in srgb, var(--color-paper) 62%, transparent);
    position: relative;
    z-index: 1;
}

.auth-facts .data {
    color: var(--color-paper);
    margin-right: 0.35rem;
}

/* -------------------------------- form ----------------------------- */
.auth-form-side {
    display: grid;
    place-items: center;
    padding: 2.25rem 1.75rem;
    background: var(--color-ink-950);
}

.auth-form-wrap {
    width: min(23rem, 100%);
}

.auth-form-title {
    font-size: 1.5rem;
    margin: 0 0 0.4rem;
    letter-spacing: -0.025em;
}

.auth-form-sub {
    margin: 0 0 1.85rem;
    font-size: 0.875rem;
    color: var(--color-muted);
}

.auth-link {
    color: var(--color-flare);
    text-decoration: underline;
    text-underline-offset: 3px;
}

.auth-status {
    margin-bottom: 1rem;
    padding: 0.55rem 0.75rem;
    border-radius: 8px;
    border: 1px solid rgba(55, 214, 168, 0.3);
    background: rgba(55, 214, 168, 0.08);
    font-size: 0.8125rem;
    color: var(--color-signal);
}

.auth-form {
    display: flex;
    flex-direction: column;
    gap: 1.05rem;
}

.field {
    display: flex;
    flex-direction: column;
}

.check {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
    font-size: 0.8125rem;
    color: var(--color-muted);
    cursor: pointer;
}

.check-input {
    width: 0.95rem;
    height: 0.95rem;
    accent-color: var(--color-flare);
}

.auth-submit {
    margin-top: 0.35rem;
    width: 100%;
    padding-block: 0.65rem;
}

.auth-forgot {
    margin: -0.45rem 0 0;
    text-align: right;
    font-size: 0.8125rem;
}

/* ---------------------------- resend block -------------------------- */
.auth-resend {
    margin-top: 1.6rem;
    padding-top: 1.15rem;
    border-top: 1px solid var(--line);
}

.auth-resend-note {
    margin: 0 0 0.6rem;
    font-size: 0.8125rem;
    line-height: 1.6;
    color: var(--color-muted);
}

.auth-resend-form {
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
}

.auth-resend-btn {
    align-self: flex-start;
    color: var(--color-paper);
}

@media (max-width: 860px) {
    .auth-grid {
        grid-template-columns: minmax(0, 1fr);
        min-height: 0;
    }

    .auth-visual {
        border-right: none;
        border-bottom: 1px solid var(--line);
        padding: 1.5rem;
        gap: 1.5rem;
    }

    .auth-facts {
        display: none;
    }

    .auth-form-side {
        padding: 1.75rem 1.4rem 2rem;
    }
}
</style>

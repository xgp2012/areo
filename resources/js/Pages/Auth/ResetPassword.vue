<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import BrandMark from '@/Components/BrandMark.vue';

const props = defineProps({
    token: { type: String, default: '' },
    email: { type: String, default: '' },
});

const form = useForm({
    token: props.token,
    email: props.email,
    password: '',
    password_confirmation: '',
});

const submit = () => {
    form.post(route('password.update'), {
        onFinish: () => form.reset('password', 'password_confirmation'),
    });
};
</script>

<template>
    <Head title="重置密码" />

    <div class="auth-shell">
        <div class="auth-grid">
            <div class="auth-visual">
                <Link :href="route('home')" class="auth-brand">
                    <BrandMark :size="22" />
                    <span class="auth-brand-name">Aero Panel</span>
                </Link>

                <div class="auth-visual-body">
                    <p class="auth-kicker">新登机牌 / New pass</p>
                    <h1 class="auth-title">换一张<br />新登机牌。</h1>
                    <p class="auth-note">
                        设好新密码就能继续登机。旧的密码与旧的重置链接都会立刻失效，其他设备需要重新登录。
                    </p>
                </div>

                <ul class="auth-facts">
                    <li>至少 8 位，建议混用字母与数字</li>
                    <li>不要与其他站点复用同一个密码</li>
                </ul>
            </div>

            <div class="auth-form-side">
                <div class="auth-form-wrap">
                    <h2 class="auth-form-title">设置新密码</h2>
                    <p class="auth-form-sub">确认邮箱无误后，输入两次新密码。</p>

                    <form class="auth-form" @submit.prevent="submit">
                        <!-- 令牌随表单提交，但不给用户编辑 -->
                        <input v-model="form.token" type="hidden" name="token" />

                        <div class="field">
                            <label for="email" class="field-label">邮箱</label>
                            <input
                                id="email"
                                v-model="form.email"
                                type="email"
                                class="input"
                                autocomplete="email"
                                autofocus
                                required
                                :aria-invalid="!!form.errors.email"
                            />
                            <p v-if="form.errors.email" class="field-error">{{ form.errors.email }}</p>
                        </div>

                        <div class="field">
                            <label for="password" class="field-label">新密码</label>
                            <input
                                id="password"
                                v-model="form.password"
                                type="password"
                                class="input"
                                autocomplete="new-password"
                                minlength="8"
                                required
                                :aria-invalid="!!form.errors.password"
                            />
                            <p v-if="form.errors.password" class="field-error">{{ form.errors.password }}</p>
                        </div>

                        <div class="field">
                            <label for="password_confirmation" class="field-label">确认新密码</label>
                            <input
                                id="password_confirmation"
                                v-model="form.password_confirmation"
                                type="password"
                                class="input"
                                autocomplete="new-password"
                                minlength="8"
                                required
                            />
                        </div>

                        <p v-if="form.errors.token" class="field-error">{{ form.errors.token }}</p>

                        <button type="submit" class="btn btn-primary auth-submit" :disabled="form.processing">
                            {{ form.processing ? '保存中…' : '设置新密码' }}
                        </button>
                    </form>

                    <p class="auth-foot">
                        <Link :href="route('password.request')" class="auth-link">重新申请重置链接</Link>
                    </p>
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
        linear-gradient(155deg, rgba(55, 214, 168, 0.12), transparent 55%),
        linear-gradient(0deg, rgba(255, 138, 76, 0.07), transparent 60%),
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

.auth-facts {
    list-style: none;
    margin: 0;
    padding: 1.1rem 0 0;
    border-top: 1px solid var(--line-strong);
    display: flex;
    flex-direction: column;
    gap: 0.45rem;
    font-size: 0.8125rem;
    line-height: 1.5;
    color: color-mix(in srgb, var(--color-paper) 62%, transparent);
    position: relative;
    z-index: 1;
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

.auth-form {
    display: flex;
    flex-direction: column;
    gap: 1.05rem;
}

.field {
    display: flex;
    flex-direction: column;
}

.auth-submit {
    margin-top: 0.35rem;
    width: 100%;
    padding-block: 0.65rem;
}

.auth-foot {
    margin: 1.5rem 0 0;
    padding-top: 1.15rem;
    border-top: 1px solid var(--line);
    font-size: 0.8125rem;
    color: var(--color-muted);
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

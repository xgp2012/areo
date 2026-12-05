<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import BrandMark from '@/Components/BrandMark.vue';

const page = usePage();
const user = computed(() => page.props.auth?.user ?? null);
const brand = computed(() => page.props.app ?? { name: 'Aero Panel' });

const nav = [
    { label: '概览', route: 'home' },
    { label: '套餐', route: 'plans', auth: true },
    { label: '节点状态', route: 'home', hash: '#network' },
];
</script>

<template>
    <header class="site-head">
        <div class="shell site-head-inner">
            <Link :href="route('home')" class="brand">
                <BrandMark :size="24" />
                <span class="brand-name">{{ brand.name }}</span>
            </Link>

            <nav class="site-nav" aria-label="主导航">
                <Link :href="route('home')" class="nav-link">首页</Link>
                <a href="/#network" class="nav-link">网络</a>
                <a href="/#pricing" class="nav-link">定价</a>
                <a href="/#faq" class="nav-link">常见问题</a>
            </nav>

            <div class="site-actions">
                <template v-if="user">
                    <Link
                        :href="user.is_admin ? route('admin.dashboard') : route('dashboard')"
                        class="btn btn-primary btn-sm"
                    >
                        进入控制台
                    </Link>
                </template>
                <template v-else>
                    <Link :href="route('login')" class="btn btn-quiet btn-sm">登录</Link>
                    <Link :href="route('register')" class="btn btn-primary btn-sm">创建账户</Link>
                </template>
            </div>
        </div>
    </header>

    <slot />
</template>

<style scoped>
.site-head {
    position: sticky;
    top: 0;
    z-index: 40;
    backdrop-filter: blur(14px);
    background: color-mix(in srgb, var(--color-ink-950) 82%, transparent);
    border-bottom: 1px solid var(--line);
}

.shell {
    width: min(76rem, calc(100vw - 2.5rem));
    margin-inline: auto;
}

.site-head-inner {
    display: flex;
    align-items: center;
    gap: 1.75rem;
    height: 3.75rem;
}

.brand {
    display: inline-flex;
    align-items: center;
    gap: 0.55rem;
    margin-right: 0.25rem;
}

.brand-name {
    font-family: var(--font-display);
    font-size: 1.0625rem;
    font-weight: 600;
    letter-spacing: -0.02em;
}

.site-nav {
    display: flex;
    align-items: center;
    gap: 1.4rem;
    margin-right: auto;
}

.nav-link {
    font-size: 0.875rem;
    color: var(--color-muted);
    transition: color 130ms ease;
}

.nav-link:hover {
    color: var(--color-paper);
}

.site-actions {
    display: flex;
    align-items: center;
    gap: 0.4rem;
}

@media (max-width: 720px) {
    .site-nav {
        display: none;
    }

    .site-head-inner {
        justify-content: space-between;
    }
}
</style>

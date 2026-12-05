<script setup>
import { computed, ref } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import BrandMark from '@/Components/BrandMark.vue';
import FlashToast from '@/Components/FlashToast.vue';

const page = usePage();
const user = computed(() => page.props.auth?.user);
const brand = computed(() => page.props.app ?? { name: 'Aero Panel' });
const isAdminView = computed(() => page.url.startsWith('/admin'));

const mobileOpen = ref(false);

const panelNav = [
    { label: '概览', route: 'dashboard', match: '/dashboard' },
    { label: '套餐与账单', route: 'plans', match: '/plans' },
    { label: '工单', route: 'tickets.index', match: '/tickets' },
];

const adminNav = [
    { label: '总览', route: 'admin.dashboard', match: '/admin' },
    { label: '用户', route: 'admin.users.index', match: '/admin/users' },
    { label: '节点', route: 'admin.nodes.index', match: '/admin/nodes' },
    { label: '套餐', route: 'admin.plans.index', match: '/admin/plans' },
    { label: '订单', route: 'admin.orders.index', match: '/admin/orders' },
    { label: '工单', route: 'admin.tickets.index', match: '/admin/tickets' },
    { label: '公告', route: 'admin.announcements.index', match: '/admin/announcements' },
    { label: '站点设置', route: 'admin.settings.index', match: '/admin/settings' },
    { label: '系统更新', route: 'admin.updates.index', match: '/admin/updates' },
];

const isActive = (match) => {
    if (match === '/admin') {
        return page.url === '/admin' || page.url === '/admin/';
    }

    return page.url.startsWith(match);
};
</script>

<template>
    <div class="app-shell">
        <aside class="rail" :class="{ 'is-open': mobileOpen }">
            <div class="rail-head">
                <Link :href="route('home')" class="brand">
                    <BrandMark :size="22" />
                    <span class="brand-name">{{ brand.name }}</span>
                </Link>

                <span class="badge" :class="isAdminView ? 'badge-flare' : 'badge-signal'">
                    {{ isAdminView ? '管理控制台' : '客户控制台' }}
                </span>
            </div>

            <nav class="rail-nav" aria-label="控制台导航">
                <template v-if="!isAdminView">
                    <p class="rail-group">账户</p>
                    <Link
                        v-for="item in panelNav"
                        :key="item.route"
                        :href="route(item.route)"
                        class="rail-link"
                        :class="{ 'is-active': isActive(item.match) }"
                        @click="mobileOpen = false"
                    >
                        {{ item.label }}
                    </Link>

                    <template v-if="user?.is_admin">
                        <p class="rail-group">管理</p>
                        <Link
                            v-for="item in adminNav"
                            :key="item.route"
                            :href="route(item.route)"
                            class="rail-link"
                            :class="{ 'is-active': isActive(item.match) }"
                            @click="mobileOpen = false"
                        >
                            {{ item.label }}
                        </Link>
                    </template>
                </template>

                <template v-else>
                    <p class="rail-group">运营</p>
                    <Link
                        v-for="item in adminNav"
                        :key="item.route"
                        :href="route(item.route)"
                        class="rail-link"
                        :class="{ 'is-active': isActive(item.match) }"
                        @click="mobileOpen = false"
                    >
                        {{ item.label }}
                    </Link>

                    <p class="rail-group">我的</p>
                    <Link :href="route('dashboard')" class="rail-link" @click="mobileOpen = false">
                        用户视图
                    </Link>
                </template>
            </nav>

            <div class="rail-foot">
                <div class="identity">
                    <span class="avatar" aria-hidden="true">{{ (user?.name ?? '?').slice(0, 1) }}</span>
                    <div class="identity-text">
                        <p class="identity-name">{{ user?.name }}</p>
                        <p class="identity-mail">{{ user?.email }}</p>
                    </div>
                </div>
                <Link :href="route('logout')" method="post" as="button" class="btn btn-quiet btn-sm sign-out">
                    退出登录
                </Link>
            </div>
        </aside>

        <div class="rail-backdrop" v-if="mobileOpen" @click="mobileOpen = false" />

        <main class="app-main">
            <button class="rail-toggle" type="button" @click="mobileOpen = !mobileOpen" aria-label="打开导航">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                    <path d="M3 6h18M3 12h18M3 18h18" stroke-linecap="round" />
                </svg>
            </button>

            <slot />
        </main>

        <!-- 放在布局里，而不是每个页面各引一次：后台的保存 / 轮换 / 删除提示
             全走 flash，漏引的页面会静默什么都不显示。 -->
        <FlashToast />
    </div>
</template>

<style scoped>
.app-shell {
    display: grid;
    grid-template-columns: 15.5rem minmax(0, 1fr);
    min-height: 100vh;
}

/* ---------------- rail ---------------- */
.rail {
    display: flex;
    flex-direction: column;
    border-right: 1px solid var(--line);
    background: linear-gradient(180deg, var(--color-ink-900), var(--color-ink-950));
    padding: 1rem 0.85rem;
    position: sticky;
    top: 0;
    height: 100vh;
}

.rail-head {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 0.65rem;
    padding: 0.15rem 0.35rem 1rem;
    border-bottom: 1px solid var(--line);
}

.brand {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
}

.brand-name {
    font-family: var(--font-display);
    font-size: 1rem;
    font-weight: 600;
    letter-spacing: -0.02em;
}

.rail-nav {
    display: flex;
    flex-direction: column;
    gap: 0.12rem;
    padding-top: 0.85rem;
    overflow-y: auto;
    flex: 1;
}

.rail-group {
    margin: 0.85rem 0 0.35rem;
    padding-inline: 0.7rem;
    font-size: 0.6875rem;
    font-weight: 500;
    letter-spacing: 0.1em;
    text-transform: uppercase;
    color: var(--color-faint);
}

.rail-group:first-child {
    margin-top: 0;
}

.rail-foot {
    border-top: 1px solid var(--line);
    padding-top: 0.85rem;
    display: flex;
    flex-direction: column;
    gap: 0.55rem;
}

.identity {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    padding-inline: 0.35rem;
    min-width: 0;
}

.avatar {
    display: grid;
    place-items: center;
    width: 1.9rem;
    height: 1.9rem;
    border-radius: 999px;
    background: var(--color-ink-700);
    border: 1px solid var(--line-strong);
    font-family: var(--font-display);
    font-size: 0.8125rem;
    color: var(--color-flare);
    flex-shrink: 0;
}

.identity-text {
    min-width: 0;
}

.identity-name {
    font-size: 0.8125rem;
    font-weight: 550;
    margin: 0;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.identity-mail {
    font-size: 0.6875rem;
    color: var(--color-faint);
    margin: 0;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.sign-out {
    justify-content: flex-start;
    padding-inline: 0.5rem;
}

/* ---------------- main ---------------- */
.app-main {
    min-width: 0;
    padding: 1.75rem clamp(1rem, 3vw, 2.5rem) 3rem;
}

.rail-toggle {
    display: none;
    align-items: center;
    justify-content: center;
    width: 2.25rem;
    height: 2.25rem;
    border-radius: 8px;
    border: 1px solid var(--line-strong);
    background: var(--color-ink-850);
    color: var(--color-paper);
    margin-bottom: 1rem;
    cursor: pointer;
}

.rail-backdrop {
    display: none;
}

@media (max-width: 900px) {
    .app-shell {
        grid-template-columns: minmax(0, 1fr);
    }

    .rail {
        position: fixed;
        inset: 0 auto 0 0;
        width: 16rem;
        z-index: 50;
        transform: translateX(-100%);
        transition: transform 220ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    .rail.is-open {
        transform: none;
        box-shadow: 24px 0 60px rgba(0, 0, 0, 0.5);
    }

    .rail-backdrop {
        display: block;
        position: fixed;
        inset: 0;
        background: rgba(3, 10, 12, 0.6);
        z-index: 45;
    }

    .rail-toggle {
        display: inline-flex;
    }
}
</style>

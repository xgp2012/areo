<script setup>
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import MeterBar from '@/Components/MeterBar.vue';

const props = defineProps({
    users: { type: Object, required: true },
    filters: { type: Object, default: () => ({ q: '', status: 'all' }) },
    summary: { type: Object, default: () => ({ total: 0, active: 0, admins: 0 }) },
});

const search = ref(props.filters.q ?? '');
const status = ref(props.filters.status ?? 'all');

const queryParams = () => {
    const params = { status: status.value };
    const q = search.value.trim();

    if (q !== '') {
        params.q = q;
    }

    return params;
};

const applyFilters = () => {
    router.get(route('admin.users.index'), queryParams(), { preserveState: true, replace: true });
};

const clearFilters = () => {
    search.value = '';
    status.value = 'all';
    router.get(route('admin.users.index'), {}, { preserveState: true, replace: true });
};

const figure = (value) => Number(value ?? 0).toLocaleString('en-US');
</script>

<template>
    <Head title="用户" />

    <AppLayout>
        <div class="page">
            <header class="page-head enter">
                <div>
                    <h1 class="page-title">用户</h1>
                    <p class="page-note">
                        账户、订阅与流量额度的统一台账。停用后订阅立即失效，额度与到期时间可单独调整。
                    </p>
                </div>

                <dl class="figures">
                    <div class="figure">
                        <dt class="label">总账户</dt>
                        <dd class="figure-value">{{ figure(summary.total) }}</dd>
                    </div>
                    <div class="figure">
                        <dt class="label">已启用</dt>
                        <dd class="figure-value text-signal">{{ figure(summary.active) }}</dd>
                    </div>
                    <div class="figure">
                        <dt class="label">管理员</dt>
                        <dd class="figure-value text-flare">{{ figure(summary.admins) }}</dd>
                    </div>
                </dl>
            </header>

            <section class="panel enter enter-2">
                <form class="toolbar" role="search" @submit.prevent="applyFilters">
                    <div class="tool-field tool-search">
                        <label for="user-search" class="field-label">搜索账户</label>
                        <input
                            id="user-search"
                            v-model="search"
                            type="search"
                            class="input"
                            placeholder="姓名、邮箱或昵称"
                            autocomplete="off"
                        />
                    </div>

                    <div class="tool-field">
                        <label for="user-status" class="field-label">状态</label>
                        <select id="user-status" v-model="status" class="select" @change="applyFilters">
                            <option value="all">全部</option>
                            <option value="active">仅启用</option>
                            <option value="disabled">仅停用</option>
                        </select>
                    </div>

                    <div class="tool-actions">
                        <button type="submit" class="btn btn-primary">筛选</button>
                        <button type="button" class="btn btn-quiet" @click="clearFilters">重置</button>
                    </div>
                </form>

                <div class="panel-header table-head">
                    <span class="panel-title">账户清单</span>
                    <span class="label">{{ users.total }} 条记录</span>
                </div>

                <div class="table-scroll">
                    <table class="table">
                        <thead>
                            <tr>
                                <th scope="col">用户</th>
                                <th scope="col">状态</th>
                                <th scope="col">套餐</th>
                                <th scope="col">流量</th>
                                <th scope="col" class="num">余额</th>
                                <th scope="col">到期</th>
                                <th scope="col">注册时间</th>
                                <th scope="col" class="num">操作</th>
                            </tr>
                        </thead>

                        <tbody>
                            <tr v-for="user in users.data" :key="user.id">
                                <td>
                                    <div class="ident">
                                        <span class="ident-name">{{ user.name }}</span>
                                        <span class="ident-mail">{{ user.email }}</span>
                                    </div>
                                </td>

                                <td>
                                    <div class="badges">
                                        <span v-if="user.is_admin" class="badge badge-flare">管理员</span>
                                        <span v-if="user.is_active" class="badge badge-signal"><i class="dot" />正常</span>
                                        <span v-else class="badge">已停用</span>
                                    </div>
                                </td>

                                <td class="cell-plan">{{ user.plan }}</td>

                                <td class="cell-traffic">
                                    <span class="data traffic-text">{{ user.traffic }}</span>
                                    <MeterBar :value="user.percent" tone="auto" />
                                </td>

                                <td class="num data">{{ user.balance }}</td>

                                <td class="data">{{ user.expires_at || '—' }}</td>

                                <td class="data faint">{{ user.created_at }}</td>

                                <td class="num">
                                    <Link :href="route('admin.users.show', user.id)" class="btn btn-quiet btn-sm">
                                        查看
                                    </Link>
                                </td>
                            </tr>

                            <tr v-if="users.data.length === 0">
                                <td colspan="8" class="empty">
                                    <p class="empty-text">没有匹配当前筛选条件的账户。</p>
                                    <button type="button" class="btn btn-ghost btn-sm" @click="clearFilters">
                                        清除筛选
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <footer v-if="users.last_page > 1" class="pager">
                    <p class="pager-meta">
                        第 {{ users.current_page }} / {{ users.last_page }} 页 · 共 {{ users.total }} 条
                    </p>

                    <nav class="pager-links" aria-label="分页">
                        <template v-for="(link, index) in users.links" :key="index">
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
    max-width: 82rem;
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
    max-width: 52ch;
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
    min-width: 6.4rem;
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
    font-size: 1.4rem;
    font-weight: 600;
    line-height: 1;
    letter-spacing: -0.03em;
    font-variant-numeric: tabular-nums;
}

/* ------------------------------ toolbar ---------------------------- */
.toolbar {
    display: flex;
    align-items: flex-end;
    gap: 0.9rem;
    flex-wrap: wrap;
    padding: 1rem 1.1rem;
    border-bottom: 1px solid var(--line);
}

.tool-field {
    display: flex;
    flex-direction: column;
    min-width: 9rem;
}

.tool-search {
    flex: 1 1 16rem;
    max-width: 24rem;
}

.tool-actions {
    display: flex;
    gap: 0.4rem;
    margin-left: auto;
}

.table-head {
    padding-block: 0.8rem 0.75rem;
    border-bottom: 1px solid var(--line);
}

.table-scroll {
    overflow-x: auto;
}

/* -------------------------------- table ---------------------------- */
.ident {
    display: flex;
    flex-direction: column;
    gap: 0.1rem;
    min-width: 11rem;
}

.ident-name {
    font-size: 0.875rem;
    font-weight: 550;
}

.ident-mail {
    font-size: 0.75rem;
    color: var(--color-faint);
}

.badges {
    display: flex;
    flex-wrap: wrap;
    gap: 0.3rem;
}

.cell-plan {
    white-space: nowrap;
    color: var(--color-muted);
    font-size: 0.8125rem;
}

.cell-traffic {
    min-width: 11rem;
}

.traffic-text {
    display: block;
    font-size: 0.75rem;
    color: var(--color-muted);
    margin-bottom: 0.35rem;
    white-space: nowrap;
}

.num {
    text-align: right;
}

.faint {
    color: var(--color-faint);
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
    .tool-actions {
        margin-left: 0;
    }

    .figures {
        width: 100%;
    }

    .figure {
        flex: 1;
    }
}
</style>

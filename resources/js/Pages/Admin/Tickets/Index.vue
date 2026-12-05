<script setup>
import { computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    tickets: { type: Object, default: () => ({ data: [] }) },
    filters: { type: Object, default: () => ({ status: 'open' }) },
    summary: { type: Object, default: () => ({ open: 0, closed: 0, total: 0 }) },
});

const PRIORITY_LABEL = { low: '低', normal: '普通', high: '高' };

const priorityLabel = (value) => PRIORITY_LABEL[value] ?? '普通';

const currentStatus = () => props.filters?.status ?? 'open';

const tabs = computed(() => [
    { value: 'open', label: '进行中', count: props.summary?.open ?? 0 },
    { value: 'closed', label: '已关闭', count: props.summary?.closed ?? 0 },
    { value: 'all', label: '全部', count: props.summary?.total ?? 0 },
]);

const hrefOf = (value) => route('admin.tickets.index', value === 'all' ? {} : { status: value });

const figure = (value) => Number(value ?? 0).toLocaleString('en-US');
</script>

<template>
    <Head title="工单" />

    <AppLayout>
        <div class="page">
            <header class="page-head enter">
                <div>
                    <h1 class="page-title">工单</h1>
                    <p class="page-note">
                        用户提交的问题与客服往来记录。回复不会自动改状态，关闭是显式动作。
                    </p>
                </div>

                <dl class="figures">
                    <div class="figure">
                        <dt class="label">进行中</dt>
                        <dd class="figure-value text-signal">{{ figure(summary.open) }}</dd>
                    </div>
                    <div class="figure">
                        <dt class="label">已关闭</dt>
                        <dd class="figure-value">{{ figure(summary.closed) }}</dd>
                    </div>
                    <div class="figure">
                        <dt class="label">总数</dt>
                        <dd class="figure-value text-flare">{{ figure(summary.total) }}</dd>
                    </div>
                </dl>
            </header>

            <section class="panel enter enter-2">
                <div class="seg-bar">
                    <div class="segments" role="group" aria-label="按工单状态筛选">
                        <Link
                            v-for="tab in tabs"
                            :key="tab.value"
                            :href="hrefOf(tab.value)"
                            class="segment"
                            :class="{ 'is-active': currentStatus() === tab.value }"
                            :aria-current="currentStatus() === tab.value ? 'page' : undefined"
                            preserve-scroll
                        >
                            {{ tab.label }}
                            <span class="segment-count">{{ figure(tab.count) }}</span>
                        </Link>
                    </div>

                    <span class="label">{{ tickets.total ?? 0 }} 条记录</span>
                </div>

                <div class="table-scroll">
                    <table class="table">
                        <thead>
                            <tr>
                                <th scope="col">主题</th>
                                <th scope="col">用户</th>
                                <th scope="col">状态</th>
                                <th scope="col">优先级</th>
                                <th scope="col" class="num">消息数</th>
                                <th scope="col">提交时间</th>
                            </tr>
                        </thead>

                        <tbody>
                            <tr v-for="ticket in tickets.data" :key="ticket.id">
                                <td class="cell-subject">
                                    <Link :href="route('admin.tickets.show', ticket.id)" class="subject-link">
                                        {{ ticket.subject }}
                                    </Link>
                                </td>

                                <td>
                                    <div class="ident">
                                        <span class="ident-name">{{ ticket.user }}</span>
                                        <span v-if="ticket.email" class="ident-mail">{{ ticket.email }}</span>
                                    </div>
                                </td>

                                <td>
                                    <span :class="ticket.status === 'closed' ? 'badge' : 'badge badge-signal'">
                                        {{ ticket.status === 'closed' ? '已关闭' : '进行中' }}
                                    </span>
                                </td>

                                <td>
                                    <span class="cell-priority" :class="{ 'is-high': ticket.priority === 'high' }">
                                        {{ priorityLabel(ticket.priority) }}
                                    </span>
                                </td>

                                <td class="num data">{{ ticket.messages }}</td>

                                <td class="data faint">{{ ticket.created_at }}</td>
                            </tr>

                            <tr v-if="tickets.data.length === 0">
                                <td colspan="6" class="empty">
                                    <p class="empty-text">当前筛选条件下没有工单。</p>
                                    <Link
                                        v-if="currentStatus() !== 'all'"
                                        :href="hrefOf('all')"
                                        class="btn btn-ghost btn-sm"
                                        preserve-scroll
                                    >
                                        查看全部工单
                                    </Link>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <footer v-if="tickets.last_page > 1" class="pager">
                    <p class="pager-meta">
                        第 {{ tickets.current_page }} / {{ tickets.last_page }} 页 · 共 {{ tickets.total }} 条
                    </p>

                    <nav class="pager-links" aria-label="分页">
                        <template v-for="(link, index) in tickets.links" :key="index">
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
    font-size: 1.35rem;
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
    display: inline-flex;
    align-items: center;
    gap: 0.4rem;
    color: var(--color-muted);
    font-size: 0.8125rem;
    padding: 0.32rem 0.7rem;
    border-radius: 7px;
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

.segment-count {
    font-family: var(--font-mono);
    font-size: 0.6875rem;
    color: var(--color-faint);
    font-variant-numeric: tabular-nums;
}

.segment.is-active .segment-count {
    color: var(--color-flare);
}

/* -------------------------------- table ---------------------------- */
.table-scroll {
    overflow-x: auto;
}

.cell-subject {
    min-width: 16rem;
    max-width: 32rem;
}

.subject-link {
    display: inline-block;
    max-width: 100%;
    font-size: 0.875rem;
    font-weight: 550;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    transition: color 130ms ease;
}

.subject-link:hover {
    color: var(--color-flare);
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

.cell-priority {
    font-size: 0.8125rem;
    color: var(--color-muted);
    white-space: nowrap;
}

.cell-priority.is-high {
    color: var(--color-warn);
    font-weight: 550;
}

.num {
    text-align: right;
}

.faint {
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

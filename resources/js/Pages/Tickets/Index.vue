<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

defineProps({
    tickets: { type: Object, default: () => ({ data: [] }) },
});

const PRIORITY_LABEL = { low: '低', normal: '普通', high: '高' };

const priorityLabel = (value) => PRIORITY_LABEL[value] ?? '普通';

const form = useForm({
    subject: '',
    body: '',
    priority: 'normal',
});

const submit = () => {
    form.post(route('tickets.store'), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
};
</script>

<template>
    <Head title="工单" />

    <AppLayout>
        <div class="page">
            <header class="page-head enter">
                <div>
                    <h1 class="page-title">工单</h1>
                    <p class="page-note">
                        遇到线路、计费或账户问题就提交工单。关闭后再次回复会自动重新打开，不必新建一条。
                    </p>
                </div>
            </header>

            <section class="panel enter enter-2">
                <div class="panel-header">
                    <h2 class="panel-title">提交新工单</h2>
                    <span class="label">一般 24 小时内回复</span>
                </div>

                <form class="panel-body form-body" @submit.prevent="submit">
                    <div class="grid">
                        <div class="field">
                            <label for="ticket-subject" class="field-label">标题</label>
                            <input
                                id="ticket-subject"
                                v-model="form.subject"
                                type="text"
                                class="input"
                                maxlength="120"
                                placeholder="一句话说明问题，例如：东京线路连接超时"
                                autocomplete="off"
                                :aria-invalid="!!form.errors.subject"
                            />
                            <p v-if="form.errors.subject" class="field-error">{{ form.errors.subject }}</p>
                        </div>

                        <div class="field">
                            <label for="ticket-priority" class="field-label">优先级</label>
                            <select
                                id="ticket-priority"
                                v-model="form.priority"
                                class="select"
                                :aria-invalid="!!form.errors.priority"
                            >
                                <option value="low">低</option>
                                <option value="normal">普通</option>
                                <option value="high">高</option>
                            </select>
                            <p class="hint">影响处理顺序，不影响回复时限。</p>
                            <p v-if="form.errors.priority" class="field-error">{{ form.errors.priority }}</p>
                        </div>
                    </div>

                    <div class="field">
                        <label for="ticket-body" class="field-label">内容</label>
                        <textarea
                            id="ticket-body"
                            v-model="form.body"
                            class="textarea"
                            rows="6"
                            maxlength="5000"
                            placeholder="补充出现时间、所用客户端、报错原文，能省掉一轮来回确认。"
                            :aria-invalid="!!form.errors.body"
                        />
                        <p class="hint">最多 5000 字。</p>
                        <p v-if="form.errors.body" class="field-error">{{ form.errors.body }}</p>
                    </div>

                    <div class="form-foot">
                        <button type="submit" class="btn btn-primary" :disabled="form.processing">
                            {{ form.processing ? '提交中…' : '提交工单' }}
                        </button>
                    </div>
                </form>
            </section>

            <section class="panel enter enter-3">
                <div class="panel-header">
                    <h2 class="panel-title">我的工单</h2>
                    <span class="label">{{ tickets.total ?? 0 }} 条记录</span>
                </div>

                <ul class="ticket-list">
                    <li v-for="ticket in tickets.data" :key="ticket.id" class="ticket-row">
                        <div class="ticket-main">
                            <Link :href="route('tickets.show', ticket.id)" class="ticket-subject">
                                {{ ticket.subject }}
                            </Link>

                            <p class="ticket-meta">
                                <span>优先级 {{ priorityLabel(ticket.priority) }}</span>
                                <span class="meta-sep">·</span>
                                <span class="data">{{ ticket.messages }} 条消息</span>
                                <span class="meta-sep">·</span>
                                <span class="data">{{ ticket.created_at }}</span>
                                <template v-if="ticket.closed_at">
                                    <span class="meta-sep">·</span>
                                    <span class="data">关闭于 {{ ticket.closed_at }}</span>
                                </template>
                            </p>
                        </div>

                        <span :class="ticket.status === 'closed' ? 'badge' : 'badge badge-signal'">
                            {{ ticket.status === 'closed' ? '已关闭' : '进行中' }}
                        </span>

                        <Link :href="route('tickets.show', ticket.id)" class="btn btn-quiet btn-sm">
                            查看
                        </Link>
                    </li>

                    <li v-if="tickets.data.length === 0" class="empty">
                        <p class="empty-text">还没有工单。</p>
                        <p class="empty-hint">上面的表单提交后，客服的回复会出现在这里。</p>
                    </li>
                </ul>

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
    max-width: 62rem;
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

/* -------------------------------- form ----------------------------- */
.form-body {
    display: flex;
    flex-direction: column;
    gap: 1.1rem;
}

.grid {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 11rem;
    gap: 1rem;
}

.field {
    display: flex;
    flex-direction: column;
    min-width: 0;
}

.hint {
    margin: 0.35rem 0 0;
    font-size: 0.6875rem;
    color: var(--color-faint);
}

.form-foot {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    padding-top: 0.95rem;
    border-top: 1px solid var(--line);
}

/* ------------------------------- tickets --------------------------- */
.ticket-list {
    list-style: none;
    margin: 0;
    padding: 0.3rem 0;
}

.ticket-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto auto;
    align-items: center;
    gap: 0.9rem;
    padding: 0.75rem 1.25rem;
    border-bottom: 1px solid rgba(148, 190, 200, 0.07);
}

.ticket-row:last-child {
    border-bottom: none;
}

.ticket-main {
    min-width: 0;
}

.ticket-subject {
    display: inline-block;
    max-width: 100%;
    font-size: 0.9rem;
    font-weight: 550;
    color: var(--color-paper);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    transition: color 130ms ease;
}

.ticket-subject:hover {
    color: var(--color-flare);
}

.ticket-meta {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 0.4rem;
    margin: 0.2rem 0 0;
    font-size: 0.75rem;
    color: var(--color-faint);
}

.meta-sep {
    color: var(--color-ink-600);
}

/* -------------------------------- empty ---------------------------- */
.empty {
    padding: 2.5rem 1.25rem;
    text-align: center;
}

.empty-text {
    margin: 0 0 0.3rem;
    font-size: 0.875rem;
    color: var(--color-muted);
}

.empty-hint {
    margin: 0;
    font-size: 0.75rem;
    color: var(--color-faint);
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
    .grid {
        grid-template-columns: minmax(0, 1fr);
    }

    .ticket-row {
        grid-template-columns: minmax(0, 1fr) auto;
    }

    .ticket-row .btn {
        display: none;
    }
}
</style>

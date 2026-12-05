<script setup>
import { computed } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    ticket: { type: Object, default: () => ({ messages: [] }) },
});

const PRIORITY_LABEL = { low: '低', normal: '普通', high: '高' };

const priorityLabel = (value) => PRIORITY_LABEL[value] ?? '普通';

const messages = computed(() => props.ticket?.messages ?? []);
const isClosed = computed(() => props.ticket?.status === 'closed');

const form = useForm({ body: '' });

const submit = () => {
    form.post(route('admin.tickets.reply', props.ticket.id), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
};

const setStatus = (status) => {
    router.put(route('admin.tickets.update', props.ticket.id), { status }, { preserveScroll: true });
};
</script>

<template>
    <Head :title="`工单 · ${ticket.subject || ticket.id}`" />

    <AppLayout>
        <div class="page">
            <header class="page-head enter">
                <div class="head-left">
                    <Link :href="route('admin.tickets.index')" class="back-link">← 返回工单列表</Link>

                    <h1 class="page-title">{{ ticket.subject }}</h1>

                    <p class="page-note">
                        <span :class="isClosed ? 'badge' : 'badge badge-signal'">
                            {{ isClosed ? '已关闭' : '进行中' }}
                        </span>
                        <span class="user-name">{{ ticket.user?.name }}</span>
                        <span v-if="ticket.user?.email" class="data">{{ ticket.user.email }}</span>
                        <span class="head-sep">·</span>
                        <span class="data">{{ ticket.created_at }}</span>
                        <template v-if="ticket.closed_at">
                            <span class="head-sep">·</span>
                            <span class="data">关闭于 {{ ticket.closed_at }}</span>
                        </template>
                    </p>
                </div>

                <div class="head-actions">
                    <button
                        v-if="!isClosed"
                        type="button"
                        class="btn btn-ghost btn-sm"
                        @click="setStatus('closed')"
                    >
                        关闭工单
                    </button>
                    <button v-else type="button" class="btn btn-primary btn-sm" @click="setStatus('open')">
                        重新打开
                    </button>
                </div>
            </header>

            <div class="columns enter enter-2">
                <div class="col-main">
                    <section class="panel">
                        <div class="panel-header">
                            <h2 class="panel-title">对话</h2>
                            <span class="label">{{ messages.length }} 条消息</span>
                        </div>

                        <ul class="thread">
                            <li
                                v-for="message in messages"
                                :key="message.id"
                                class="message"
                                :class="{ 'is-staff': message.is_staff }"
                            >
                                <div class="message-head">
                                    <span class="message-author">{{ message.author }}</span>
                                    <span v-if="message.is_staff" class="badge badge-flare">客服</span>
                                    <span class="message-time data">{{ message.created_at }}</span>
                                </div>

                                <p class="message-body">{{ message.body }}</p>
                            </li>

                            <li v-if="messages.length === 0" class="empty">
                                <p class="empty-text">还没有消息。</p>
                            </li>
                        </ul>
                    </section>

                    <section class="panel">
                        <div class="panel-header">
                            <h2 class="panel-title">回复用户</h2>
                            <span class="label">回复不会自动改状态</span>
                        </div>

                        <form class="panel-body form-body" @submit.prevent="submit">
                            <div class="field">
                                <label for="admin-reply-body" class="field-label">回复内容</label>
                                <textarea
                                    id="admin-reply-body"
                                    v-model="form.body"
                                    class="textarea"
                                    rows="5"
                                    maxlength="5000"
                                    placeholder="回复会以客服身份显示在用户的工单里。"
                                    :aria-invalid="!!form.errors.body"
                                />
                                <p v-if="form.errors.body" class="field-error">{{ form.errors.body }}</p>
                            </div>

                            <div class="form-foot">
                                <button type="submit" class="btn btn-primary" :disabled="form.processing">
                                    {{ form.processing ? '发送中…' : '回复' }}
                                </button>
                            </div>
                        </form>
                    </section>
                </div>

                <aside class="col-side">
                    <section class="panel">
                        <div class="panel-header">
                            <span class="panel-title">工单信息</span>
                        </div>

                        <dl class="panel-body facts">
                            <div class="fact">
                                <dt class="label">提交用户</dt>
                                <dd class="fact-value">{{ ticket.user?.name }}</dd>
                                <dd class="fact-mail data">{{ ticket.user?.email || '—' }}</dd>
                            </div>
                            <div class="fact">
                                <dt class="label">优先级</dt>
                                <dd class="fact-value">{{ priorityLabel(ticket.priority) }}</dd>
                            </div>
                            <div class="fact">
                                <dt class="label">提交时间</dt>
                                <dd class="fact-value data">{{ ticket.created_at }}</dd>
                            </div>
                            <div class="fact">
                                <dt class="label">关闭时间</dt>
                                <dd class="fact-value data">{{ ticket.closed_at || '—' }}</dd>
                            </div>
                        </dl>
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
    max-width: 76rem;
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
    font-size: 1.5rem;
    margin: 0 0 0.5rem;
    letter-spacing: -0.03em;
    overflow-wrap: anywhere;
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

.user-name {
    font-weight: 550;
    color: var(--color-paper);
}

.head-sep {
    color: var(--color-faint);
}

.head-actions {
    display: flex;
    gap: 0.5rem;
}

/* ------------------------------ columns ---------------------------- */
.columns {
    display: grid;
    grid-template-columns: minmax(0, 1.6fr) minmax(0, 1fr);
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

/* -------------------------------- thread --------------------------- */
.thread {
    list-style: none;
    margin: 0;
    padding: 0.35rem 0;
}

.message {
    padding: 0.9rem 1.25rem;
    border-bottom: 1px solid rgba(148, 190, 200, 0.07);
    border-left: 2px solid transparent;
}

.message:last-child {
    border-bottom: none;
}

.message.is-staff {
    background: rgba(255, 138, 76, 0.05);
    border-left-color: rgba(255, 138, 76, 0.45);
}

.message-head {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    flex-wrap: wrap;
    margin-bottom: 0.45rem;
}

.message-author {
    font-size: 0.8125rem;
    font-weight: 600;
    color: var(--color-paper);
}

.message-time {
    margin-left: auto;
    font-size: 0.6875rem;
    color: var(--color-faint);
}

.message-body {
    margin: 0;
    font-size: 0.875rem;
    line-height: 1.7;
    color: var(--color-muted);
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.message.is-staff .message-body {
    color: var(--color-paper);
}

/* --------------------------------- form ---------------------------- */
.form-body {
    display: flex;
    flex-direction: column;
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
    gap: 0.6rem;
    padding-top: 0.95rem;
    border-top: 1px solid var(--line);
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

.fact-mail {
    margin: 0;
    font-size: 0.75rem;
    color: var(--color-faint);
    overflow-wrap: anywhere;
}

/* -------------------------------- empty ---------------------------- */
.empty {
    padding: 2.2rem 1.25rem;
    text-align: center;
}

.empty-text {
    margin: 0;
    font-size: 0.875rem;
    color: var(--color-muted);
}

@media (max-width: 960px) {
    .columns {
        grid-template-columns: minmax(0, 1fr);
    }
}
</style>

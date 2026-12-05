<script setup>
import { computed } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    ticket: { type: Object, default: () => ({ messages: [] }) },
});

const messages = computed(() => props.ticket?.messages ?? []);
const isClosed = computed(() => props.ticket?.status === 'closed');

const form = useForm({ body: '' });

const submit = () => {
    form.post(route('tickets.reply', props.ticket.id), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
};

const close = () => {
    router.post(route('tickets.close', props.ticket.id), {}, { preserveScroll: true });
};
</script>

<template>
    <Head :title="ticket.subject || '工单'" />

    <AppLayout>
        <div class="page">
            <header class="page-head enter">
                <div class="head-left">
                    <Link :href="route('tickets.index')" class="back-link">← 返回工单列表</Link>

                    <h1 class="page-title">{{ ticket.subject }}</h1>

                    <p class="page-note">
                        <span :class="isClosed ? 'badge' : 'badge badge-signal'">
                            {{ isClosed ? '已关闭' : '进行中' }}
                        </span>
                        <span class="data">{{ ticket.created_at }}</span>
                        <template v-if="ticket.closed_at">
                            <span class="head-sep">·</span>
                            <span class="data">关闭于 {{ ticket.closed_at }}</span>
                        </template>
                    </p>
                </div>
            </header>

            <section class="panel enter enter-2">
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

            <section class="panel enter enter-3">
                <div class="panel-header">
                    <h2 class="panel-title">回复工单</h2>
                    <span class="label">{{ isClosed ? '回复后重新打开' : '继续补充信息' }}</span>
                </div>

                <form class="panel-body form-body" @submit.prevent="submit">
                    <div class="field">
                        <label for="reply-body" class="field-label">回复内容</label>
                        <textarea
                            id="reply-body"
                            v-model="form.body"
                            class="textarea"
                            rows="5"
                            maxlength="5000"
                            placeholder="补充现象、时间或客户端信息。"
                            :aria-invalid="!!form.errors.body"
                        />
                        <p v-if="form.errors.body" class="field-error">{{ form.errors.body }}</p>
                    </div>

                    <p v-if="isClosed" class="notice">
                        工单已关闭，回复会自动重新打开，客服会重新看到这条工单。
                    </p>

                    <div class="form-foot">
                        <button type="submit" class="btn btn-primary" :disabled="form.processing">
                            {{ form.processing ? '发送中…' : '回复' }}
                        </button>

                        <button
                            v-if="!isClosed"
                            type="button"
                            class="btn btn-ghost close-btn"
                            @click="close"
                        >
                            关闭工单
                        </button>
                    </div>
                </form>
            </section>
        </div>
    </AppLayout>
</template>

<style scoped>
.page {
    display: flex;
    flex-direction: column;
    gap: 1.25rem;
    max-width: 56rem;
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

.head-sep {
    color: var(--color-faint);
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

.close-btn {
    margin-left: auto;
}

.notice {
    margin: 0;
    padding: 0.6rem 0.8rem;
    border-radius: 9px;
    border: 1px solid rgba(245, 196, 81, 0.28);
    background: rgba(245, 196, 81, 0.07);
    font-size: 0.8125rem;
    line-height: 1.55;
    color: var(--color-warn);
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
</style>

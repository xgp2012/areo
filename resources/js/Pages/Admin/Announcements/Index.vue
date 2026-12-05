<script setup>
import { computed, nextTick, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    announcements: { type: Array, default: () => [] },
});

const LEVELS = [
    { value: 'info', label: '通知', cls: 'level-info', badge: 'badge' },
    { value: 'success', label: '完成', cls: 'level-success', badge: 'badge badge-signal' },
    { value: 'warning', label: '注意', cls: 'level-warning', badge: 'badge badge-warn' },
    { value: 'danger', label: '故障', cls: 'level-danger', badge: 'badge badge-danger' },
];

const levelOf = (level) => LEVELS.find((item) => item.value === level) ?? LEVELS[0];

const blank = () => ({
    title: '',
    body: '',
    level: 'info',
    is_pinned: '0',
    is_published: '1',
});

const form = useForm(blank());

const panelOpen = ref(false);
const editingId = ref(null);
const isEdit = computed(() => editingId.value !== null);

const titleInput = ref(null);

const openCreate = () => {
    if (panelOpen.value && ! isEdit.value) {
        panelOpen.value = false;
        return;
    }

    editingId.value = null;
    form.clearErrors();
    Object.assign(form, blank());
    panelOpen.value = true;

    nextTick(() => titleInput.value?.focus());
};

const openEdit = (item) => {
    editingId.value = item.id;
    form.clearErrors();
    Object.assign(form, {
        title: item.title ?? '',
        body: item.body ?? '',
        level: item.level ?? 'info',
        is_pinned: item.is_pinned ? '1' : '0',
        is_published: item.is_published ? '1' : '0',
    });
    panelOpen.value = true;

    nextTick(() => titleInput.value?.focus());
};

const closePanel = () => {
    panelOpen.value = false;
    editingId.value = null;
    form.clearErrors();
};

const submit = () => {
    const options = {
        preserveScroll: true,
        onSuccess: () => closePanel(),
    };

    if (isEdit.value) {
        form.put(route('admin.announcements.update', editingId.value), options);
    } else {
        form.post(route('admin.announcements.store'), options);
    }
};

const destroy = (item) => {
    if (!confirm(`确认删除公告「${item.title}」？`)) {
        return;
    }

    router.delete(route('admin.announcements.destroy', item.id), { preserveScroll: true });
};

const publishedCount = computed(() => props.announcements.filter((a) => a.is_published).length);
</script>

<template>
    <Head title="公告" />

    <AppLayout>
        <div class="page">
            <header class="page-head enter">
                <div>
                    <h1 class="page-title">公告</h1>
                    <p class="page-note">
                        扩容、维护与故障说明。已发布的公告会出现在首页的运行日志里，按发布时间倒序排列。
                    </p>
                </div>

                <div class="head-actions">
                    <span class="label">{{ publishedCount }} / {{ announcements.length }} 条已发布</span>
                    <button type="button" class="btn btn-primary" @click="openCreate">
                        {{ panelOpen && ! isEdit ? '收起表单' : '新增公告' }}
                    </button>
                </div>
            </header>

            <section v-if="panelOpen" class="panel enter">
                <div class="panel-header">
                    <span class="panel-title">{{ isEdit ? '编辑公告' : '新增公告' }}</span>
                    <button type="button" class="btn btn-quiet btn-sm" @click="closePanel">取消</button>
                </div>

                <form class="panel-body form-body" @submit.prevent="submit">
                    <div class="field">
                        <label for="ann-title" class="field-label">标题</label>
                        <input
                            id="ann-title"
                            ref="titleInput"
                            v-model="form.title"
                            type="text"
                            class="input"
                            maxlength="120"
                            placeholder="香港节点扩容完成"
                            :aria-invalid="!!form.errors.title"
                        />
                        <p v-if="form.errors.title" class="field-error">{{ form.errors.title }}</p>
                    </div>

                    <div class="field">
                        <label for="ann-body" class="field-label">正文</label>
                        <textarea
                            id="ann-body"
                            v-model="form.body"
                            class="textarea"
                            rows="5"
                            maxlength="5000"
                            placeholder="说明变更内容、影响范围与时间窗口。"
                            :aria-invalid="!!form.errors.body"
                        />
                        <p v-if="form.errors.body" class="field-error">{{ form.errors.body }}</p>
                    </div>

                    <div class="grid">
                        <div class="field">
                            <label for="ann-level" class="field-label">级别</label>
                            <select
                                id="ann-level"
                                v-model="form.level"
                                class="select"
                                :aria-invalid="!!form.errors.level"
                            >
                                <option v-for="level in LEVELS" :key="level.value" :value="level.value">
                                    {{ level.label }}
                                </option>
                            </select>
                            <p v-if="form.errors.level" class="field-error">{{ form.errors.level }}</p>
                        </div>

                        <div class="field">
                            <label for="ann-pinned" class="field-label">置顶</label>
                            <select
                                id="ann-pinned"
                                v-model="form.is_pinned"
                                class="select"
                                :aria-invalid="!!form.errors.is_pinned"
                            >
                                <option value="0">不置顶</option>
                                <option value="1">置顶</option>
                            </select>
                            <p v-if="form.errors.is_pinned" class="field-error">{{ form.errors.is_pinned }}</p>
                        </div>

                        <div class="field">
                            <label for="ann-published" class="field-label">可见性</label>
                            <select
                                id="ann-published"
                                v-model="form.is_published"
                                class="select"
                                :aria-invalid="!!form.errors.is_published"
                            >
                                <option value="1">已发布</option>
                                <option value="0">草稿</option>
                            </select>
                            <p v-if="form.errors.is_published" class="field-error">{{ form.errors.is_published }}</p>
                        </div>
                    </div>

                    <div class="form-foot">
                        <button type="submit" class="btn btn-primary" :disabled="form.processing">
                            {{ form.processing ? '提交中…' : isEdit ? '保存公告' : '发布公告' }}
                        </button>
                        <button type="button" class="btn btn-ghost" @click="closePanel">取消</button>
                    </div>
                </form>
            </section>

            <!-- --------------------------- entries ------------------------- -->
            <div class="entries enter enter-2">
                <article
                    v-for="item in announcements"
                    :key="item.id"
                    class="entry"
                    :class="levelOf(item.level).cls"
                >
                    <div class="entry-head">
                        <div class="entry-meta">
                            <span :class="levelOf(item.level).badge">{{ levelOf(item.level).label }}</span>
                            <span v-if="item.is_pinned" class="badge badge-flare">置顶</span>
                            <span class="badge" :class="item.is_published ? 'badge-signal' : ''">
                                {{ item.is_published ? '已发布' : '草稿' }}
                            </span>
                            <time v-if="item.published_at" class="data entry-time">{{ item.published_at }}</time>
                            <time v-else class="data entry-time">未发布</time>
                        </div>

                        <div class="entry-actions">
                            <button type="button" class="btn btn-quiet btn-sm" @click="openEdit(item)">编辑</button>
                            <button
                                type="button"
                                class="btn btn-quiet btn-sm danger-text"
                                @click="destroy(item)"
                            >
                                删除
                            </button>
                        </div>
                    </div>

                    <h2 class="entry-title">{{ item.title }}</h2>
                    <p class="entry-body line-clamp-2">{{ item.body }}</p>
                </article>

                <div v-if="announcements.length === 0" class="panel empty-panel">
                    <p class="empty-text">还没有公告。发布第一条，首页的日志区会随之出现。</p>
                    <button type="button" class="btn btn-ghost btn-sm" @click="openCreate">新增公告</button>
                </div>
            </div>
        </div>
    </AppLayout>
</template>

<style scoped>
.page {
    display: flex;
    flex-direction: column;
    gap: 1.25rem;
    max-width: 64rem;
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
    max-width: 56ch;
    font-size: 0.875rem;
    line-height: 1.6;
    color: var(--color-muted);
}

.head-actions {
    display: flex;
    align-items: center;
    gap: 0.75rem;
}

/* -------------------------------- form ----------------------------- */
.form-body {
    display: flex;
    flex-direction: column;
    gap: 1.1rem;
}

.grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 0.95rem 1rem;
}

.field {
    display: flex;
    flex-direction: column;
    min-width: 0;
}

.form-foot {
    display: flex;
    gap: 0.6rem;
    padding-top: 0.95rem;
    border-top: 1px solid var(--line);
}

/* ------------------------------ entries ---------------------------- */
.entries {
    display: flex;
    flex-direction: column;
    gap: 0.7rem;
}

.entry {
    padding: 1rem 1.15rem 1.1rem;
    border: 1px solid var(--line);
    border-left: 2px solid var(--line-strong);
    border-radius: 0 12px 12px 0;
    background: var(--color-ink-900);
    transition: border-color 140ms ease, background-color 140ms ease;
}

.entry:hover {
    background: var(--color-ink-850);
}

.entry.level-info {
    border-left-color: var(--color-sky);
}

.entry.level-success {
    border-left-color: var(--color-signal);
}

.entry.level-warning {
    border-left-color: var(--color-warn);
}

.entry.level-danger {
    border-left-color: var(--color-danger);
}

.entry-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap;
    margin-bottom: 0.5rem;
}

.entry-meta {
    display: flex;
    align-items: center;
    gap: 0.4rem;
    flex-wrap: wrap;
}

.entry-time {
    font-size: 0.6875rem;
    color: var(--color-faint);
    margin-left: 0.15rem;
}

.entry-actions {
    display: inline-flex;
    gap: 0.1rem;
}

.entry-title {
    font-size: 1rem;
    margin: 0 0 0.35rem;
    line-height: 1.35;
}

.entry-body {
    margin: 0;
    font-size: 0.875rem;
    line-height: 1.65;
    color: var(--color-muted);
    white-space: pre-line;
}

.danger-text {
    color: var(--color-danger);
}

.danger-text:hover {
    background: rgba(255, 107, 107, 0.1);
}

.empty-panel {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 0.8rem;
    padding: 2rem 1.25rem;
}

.empty-text {
    margin: 0;
    color: var(--color-muted);
    font-size: 0.875rem;
}

@media (max-width: 720px) {
    .grid {
        grid-template-columns: minmax(0, 1fr);
    }
}
</style>

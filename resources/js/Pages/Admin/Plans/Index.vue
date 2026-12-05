<script setup>
import { computed, nextTick, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    plans: { type: Array, default: () => [] },
    nodes: { type: Array, default: () => [] },
});

const blank = () => ({
    name: '',
    slug: '',
    tagline: '',
    description: '',
    price: '',
    traffic_gb: 100,
    duration_days: 30,
    /* 0 是"不恢复"的合法值，所以只能用 ??，不能用 ||。 */
    quota_reset_days: 0,
    device_limit: 3,
    speed_limit_mbps: 0,
    is_active: '1',
    is_featured: '0',
    sort: 0,
    node_ids: [],
});

const form = useForm(blank());

const panelOpen = ref(false);
const editingId = ref(null);
const isEdit = computed(() => editingId.value !== null);

const nameInput = ref(null);

const openCreate = () => {
    if (panelOpen.value && ! isEdit.value) {
        panelOpen.value = false;
        return;
    }

    editingId.value = null;
    form.clearErrors();
    Object.assign(form, blank());
    panelOpen.value = true;

    nextTick(() => nameInput.value?.focus());
};

const openEdit = (plan) => {
    editingId.value = plan.id;
    form.clearErrors();
    Object.assign(form, {
        name: plan.name ?? '',
        slug: plan.slug ?? '',
        tagline: plan.tagline ?? '',
        description: '',
        price: plan.price ?? '',
        traffic_gb: plan.traffic_gb ?? 0,
        duration_days: plan.duration_days ?? 30,
        quota_reset_days: plan.quota_reset_days ?? 0,
        device_limit: plan.device_limit ?? 1,
        speed_limit_mbps: plan.speed_limit_mbps ?? 0,
        is_active: plan.is_active ? '1' : '0',
        is_featured: plan.is_featured ? '1' : '0',
        sort: plan.sort ?? 0,
        node_ids: [...(plan.node_ids ?? [])],
    });
    panelOpen.value = true;

    nextTick(() => nameInput.value?.focus());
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

    // The controller never exposes `description`, so an untouched (empty)
    // textarea must be omitted rather than sent as '' — otherwise editing a
    // plan would silently wipe its existing description.
    form.transform((data) => {
        const payload = { ...data };

        if (payload.description === '') {
            delete payload.description;
        }

        return payload;
    });

    if (isEdit.value) {
        form.put(route('admin.plans.update', editingId.value), options);
    } else {
        form.post(route('admin.plans.store'), options);
    }
};

const destroy = (plan) => {
    if (!confirm(`确认删除套餐「${plan.name}」？已有订阅记录会保留。`)) {
        return;
    }

    router.delete(route('admin.plans.destroy', plan.id), { preserveScroll: true });
};

const activeCount = computed(() => props.plans.filter((p) => p.is_active).length);

const slugify = () => {
    if (form.slug || ! form.name) {
        return;
    }

    form.slug = form.name
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
};

/* ------------------------------------------------------------------ */
/* Line assignment                                                     */
/* ------------------------------------------------------------------ */

const toggleNode = (id) => {
    const index = form.node_ids.indexOf(id);

    if (index === -1) {
        form.node_ids.push(id);
    } else {
        form.node_ids.splice(index, 1);
    }
};

/** An empty selection is not "no lines" — it means the plan is unscoped. */
const nodesLabel = (plan) =>
    plan.node_ids && plan.node_ids.length > 0 ? `${plan.node_ids.length} 条` : '全部启用';

const nodeName = (id) => props.nodes.find((node) => node.id === id)?.name ?? `#${id}`;
</script>

<template>
    <Head title="套餐" />

    <AppLayout>
        <div class="page">
            <header class="page-head enter">
                <div>
                    <h1 class="page-title">套餐</h1>
                    <p class="page-note">
                        上架中的套餐会出现在定价页与下单流程里。调整价格或额度只影响新订单，历史订阅不变。
                    </p>
                </div>

                <div class="head-actions">
                    <span class="label">{{ activeCount }} / {{ plans.length }} 个在售</span>
                    <button type="button" class="btn btn-primary" @click="openCreate">
                        {{ panelOpen && ! isEdit ? '收起表单' : '新增套餐' }}
                    </button>
                </div>
            </header>

            <section v-if="panelOpen" class="panel form-panel">
                <div class="panel-header">
                    <span class="panel-title">{{ isEdit ? `编辑套餐 · ${form.name || '未命名'}` : '新增套餐' }}</span>
                    <button type="button" class="btn btn-quiet btn-sm" @click="closePanel">取消</button>
                </div>

                <form class="panel-body form-body" @submit.prevent="submit">
                    <div class="grid">
                        <div class="field">
                            <label for="plan-name" class="field-label">名称</label>
                            <input
                                id="plan-name"
                                ref="nameInput"
                                v-model="form.name"
                                type="text"
                                class="input"
                                maxlength="64"
                                placeholder="标准 · 月付"
                                :aria-invalid="!!form.errors.name"
                                @blur="slugify"
                            />
                            <p v-if="form.errors.name" class="field-error">{{ form.errors.name }}</p>
                        </div>

                        <div class="field">
                            <label for="plan-slug" class="field-label">标识 (slug)</label>
                            <input
                                id="plan-slug"
                                v-model="form.slug"
                                type="text"
                                class="input mono-input"
                                maxlength="64"
                                placeholder="standard-monthly"
                                spellcheck="false"
                                :aria-invalid="!!form.errors.slug"
                            />
                            <p v-if="form.errors.slug" class="field-error">{{ form.errors.slug }}</p>
                        </div>

                        <div class="field">
                            <label for="plan-tagline" class="field-label">一句话卖点</label>
                            <input
                                id="plan-tagline"
                                v-model="form.tagline"
                                type="text"
                                class="input"
                                maxlength="120"
                                placeholder="日常浏览与办公的首选"
                                :aria-invalid="!!form.errors.tagline"
                            />
                            <p v-if="form.errors.tagline" class="field-error">{{ form.errors.tagline }}</p>
                        </div>

                        <div class="field">
                            <label for="plan-price" class="field-label">价格 (元)</label>
                            <input
                                id="plan-price"
                                v-model="form.price"
                                type="number"
                                min="0"
                                step="0.01"
                                class="input"
                                :aria-invalid="!!form.errors.price"
                            />
                            <p v-if="form.errors.price" class="field-error">{{ form.errors.price }}</p>
                        </div>

                        <div class="field">
                            <label for="plan-traffic" class="field-label">流量 (GB)</label>
                            <input
                                id="plan-traffic"
                                v-model="form.traffic_gb"
                                type="number"
                                min="1"
                                class="input"
                                :aria-invalid="!!form.errors.traffic_gb"
                            />
                            <p v-if="form.errors.traffic_gb" class="field-error">{{ form.errors.traffic_gb }}</p>
                        </div>

                        <div class="field">
                            <label for="plan-duration" class="field-label">周期 (天)</label>
                            <input
                                id="plan-duration"
                                v-model="form.duration_days"
                                type="number"
                                min="1"
                                max="3650"
                                class="input"
                                :aria-invalid="!!form.errors.duration_days"
                            />
                            <p v-if="form.errors.duration_days" class="field-error">{{ form.errors.duration_days }}</p>
                        </div>

                        <div class="field field-wide">
                            <label for="plan-quota-reset" class="field-label">配额恢复周期（天）</label>
                            <input
                                id="plan-quota-reset"
                                v-model="form.quota_reset_days"
                                type="number"
                                min="0"
                                max="365"
                                class="input"
                                placeholder="0"
                                :aria-invalid="!!form.errors.quota_reset_days"
                            />
                            <p class="hint quota-hint">
                                每 N 天把本期已用流量清零一次。0 = 不恢复。年付套餐按月给额度时填 30；月付套餐填 0（到期重买本身就会清零）。
                            </p>
                            <p v-if="form.errors.quota_reset_days" class="field-error">
                                {{ form.errors.quota_reset_days }}
                            </p>
                        </div>

                        <div class="field">
                            <label for="plan-devices" class="field-label">设备数</label>
                            <input
                                id="plan-devices"
                                v-model="form.device_limit"
                                type="number"
                                min="1"
                                max="100"
                                class="input"
                                :aria-invalid="!!form.errors.device_limit"
                            />
                            <p v-if="form.errors.device_limit" class="field-error">{{ form.errors.device_limit }}</p>
                        </div>

                        <div class="field">
                            <label for="plan-speed" class="field-label">限速 (Mbps)</label>
                            <input
                                id="plan-speed"
                                v-model="form.speed_limit_mbps"
                                type="number"
                                min="0"
                                class="input"
                                :aria-invalid="!!form.errors.speed_limit_mbps"
                            />
                            <p class="hint">0 表示不限速</p>
                            <p v-if="form.errors.speed_limit_mbps" class="field-error">
                                {{ form.errors.speed_limit_mbps }}
                            </p>
                        </div>

                        <div class="field">
                            <label for="plan-status" class="field-label">状态</label>
                            <select
                                id="plan-status"
                                v-model="form.is_active"
                                class="select"
                                :aria-invalid="!!form.errors.is_active"
                            >
                                <option value="1">在售</option>
                                <option value="0">下架</option>
                            </select>
                            <p v-if="form.errors.is_active" class="field-error">{{ form.errors.is_active }}</p>
                        </div>

                        <div class="field">
                            <label for="plan-featured" class="field-label">推荐位</label>
                            <select
                                id="plan-featured"
                                v-model="form.is_featured"
                                class="select"
                                :aria-invalid="!!form.errors.is_featured"
                            >
                                <option value="0">普通</option>
                                <option value="1">推荐</option>
                            </select>
                            <p v-if="form.errors.is_featured" class="field-error">{{ form.errors.is_featured }}</p>
                        </div>

                        <div class="field">
                            <label for="plan-sort" class="field-label">排序</label>
                            <input
                                id="plan-sort"
                                v-model="form.sort"
                                type="number"
                                min="0"
                                class="input"
                                :aria-invalid="!!form.errors.sort"
                            />
                            <p v-if="form.errors.sort" class="field-error">{{ form.errors.sort }}</p>
                        </div>

                        <div class="field field-wide">
                            <label for="plan-description" class="field-label">描述</label>
                            <textarea
                                id="plan-description"
                                v-model="form.description"
                                class="textarea"
                                rows="3"
                                maxlength="2000"
                                placeholder="套餐包含的线路、协议与支持范围。留空则保留原有描述。"
                                :aria-invalid="!!form.errors.description"
                            />
                            <p v-if="form.errors.description" class="field-error">{{ form.errors.description }}</p>
                        </div>

                        <div class="field field-full">
                            <span class="field-label">可用线路</span>
                            <p class="hint node-hint">
                                不勾选表示该套餐可以使用全部启用中的节点（升级前的行为）。
                                勾选后，这个套餐的用户只能拿到选中的线路，节点也只为这些用户下发账户。
                            </p>

                            <div v-if="nodes.length === 0" class="node-empty">
                                还没有任何节点，先去「节点」页安装一条。
                            </div>

                            <div v-else class="node-picker">
                                <label
                                    v-for="node in nodes"
                                    :key="node.id"
                                    class="node-option"
                                    :class="{ 'is-picked': form.node_ids.includes(node.id) }"
                                >
                                    <input
                                        type="checkbox"
                                        :checked="form.node_ids.includes(node.id)"
                                        @change="toggleNode(node.id)"
                                    />
                                    <span class="node-option-name">{{ node.name }}</span>
                                    <span class="node-option-group">{{ node.group }}</span>
                                    <span v-if="! node.is_active" class="badge">已停用</span>
                                </label>
                            </div>

                            <p v-if="form.errors.node_ids" class="field-error">{{ form.errors.node_ids }}</p>
                        </div>
                    </div>

                    <div class="form-foot">
                        <button type="submit" class="btn btn-primary" :disabled="form.processing">
                            {{ form.processing ? '提交中…' : isEdit ? '保存套餐' : '创建套餐' }}
                        </button>
                        <button type="button" class="btn btn-ghost" @click="closePanel">取消</button>
                    </div>
                </form>
            </section>

            <section class="panel enter enter-2">
                <div class="panel-header">
                    <span class="panel-title">套餐清单</span>
                    <span class="label">{{ plans.length }} 个套餐</span>
                </div>

                <div class="table-scroll">
                    <table class="table">
                        <thead>
                            <tr>
                                <th scope="col">套餐</th>
                                <th scope="col" class="num">价格</th>
                                <th scope="col" class="num">流量</th>
                                <th scope="col" class="num">周期</th>
                                <th scope="col" class="num">设备数</th>
                                <th scope="col" class="num">限速</th>
                                <th scope="col">线路</th>
                                <th scope="col">状态</th>
                                <th scope="col" class="num">操作</th>
                            </tr>
                        </thead>

                        <tbody>
                            <tr v-for="plan in plans" :key="plan.id">
                                <td>
                                    <div class="ident">
                                        <span class="ident-name">{{ plan.name }}</span>
                                        <span class="ident-sub">
                                            <span class="data">{{ plan.slug }}</span>
                                            <span v-if="plan.tagline" class="ident-tagline">{{ plan.tagline }}</span>
                                        </span>
                                    </div>
                                </td>

                                <td class="num data">{{ plan.price_label }}</td>
                                <td class="num data">{{ plan.traffic_gb }} GB</td>
                                <td class="num data">{{ plan.duration_days }} 天</td>
                                <td class="num data">{{ plan.device_limit }} 台</td>
                                <td class="num data">{{ plan.speed_limit_mbps ? plan.speed_limit_mbps + ' Mbps' : '不限' }}</td>

                                <td class="data node-cell" :title="plan.node_ids.map(nodeName).join('、')">
                                    {{ nodesLabel(plan) }}
                                </td>

                                <td>
                                    <div class="badges">
                                        <span class="badge" :class="plan.is_active ? 'badge-signal' : ''">
                                            {{ plan.is_active ? '在售' : '下架' }}
                                        </span>
                                        <span v-if="plan.is_featured" class="badge badge-flare">推荐</span>
                                    </div>
                                </td>

                                <td class="num">
                                    <div class="row-actions">
                                        <button type="button" class="btn btn-quiet btn-sm" @click="openEdit(plan)">
                                            编辑
                                        </button>
                                        <button type="button" class="btn btn-quiet btn-sm danger-text" @click="destroy(plan)">
                                            删除
                                        </button>
                                    </div>
                                </td>
                            </tr>

                            <tr v-if="plans.length === 0">
                                <td colspan="9" class="empty">
                                    <p class="empty-text">还没有任何套餐。创建一个，定价页才会展示。</p>
                                    <button type="button" class="btn btn-ghost btn-sm" @click="openCreate">新增套餐</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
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
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 0.95rem 1rem;
}

.field {
    display: flex;
    flex-direction: column;
    min-width: 0;
}

.field-wide {
    grid-column: span 2;
}

.field-full {
    grid-column: 1 / -1;
}

.node-hint {
    max-width: 76ch;
    line-height: 1.6;
}

/* 恢复周期的说明比一行长，按两列宽度排，读起来不挤。 */
.quota-hint {
    max-width: 46ch;
    line-height: 1.6;
}

.node-empty {
    margin-top: 0.5rem;
    padding: 0.85rem 0.95rem;
    border: 1px dashed var(--line-strong);
    border-radius: 9px;
    font-size: 0.8125rem;
    color: var(--color-muted);
}

.node-picker {
    display: flex;
    flex-wrap: wrap;
    gap: 0.5rem;
    margin-top: 0.6rem;
}

.node-option {
    display: inline-flex;
    align-items: center;
    gap: 0.45rem;
    padding: 0.4rem 0.7rem;
    border: 1px solid var(--line);
    border-radius: 9px;
    background: var(--color-ink-900);
    font-size: 0.8125rem;
    cursor: pointer;
    transition: border-color 0.15s ease, background 0.15s ease;
}

.node-option:hover {
    border-color: var(--line-strong);
}

.node-option.is-picked {
    border-color: rgba(255, 138, 76, 0.5);
    background: rgba(255, 138, 76, 0.08);
}

.node-option input {
    accent-color: var(--color-flare);
}

.node-option-name {
    color: var(--color-paper);
}

.node-option-group {
    font-size: 0.6875rem;
    color: var(--color-faint);
}

.node-cell {
    white-space: nowrap;
    font-size: 0.75rem;
    color: var(--color-muted);
}

.mono-input {
    font-family: var(--font-mono);
    font-size: 0.8125rem;
}

.hint {
    margin: 0.35rem 0 0;
    font-size: 0.6875rem;
    color: var(--color-faint);
}

.form-foot {
    display: flex;
    gap: 0.6rem;
    padding-top: 0.95rem;
    border-top: 1px solid var(--line);
}

/* -------------------------------- table ---------------------------- */
.table-scroll {
    overflow-x: auto;
}

.ident {
    display: flex;
    flex-direction: column;
    gap: 0.15rem;
    min-width: 12rem;
}

.ident-name {
    font-size: 0.875rem;
    font-weight: 550;
}

.ident-sub {
    display: flex;
    align-items: baseline;
    gap: 0.5rem;
    flex-wrap: wrap;
}

.ident-sub .data {
    font-size: 0.6875rem;
    color: var(--color-faint);
}

.ident-tagline {
    font-size: 0.6875rem;
    color: var(--color-muted);
}

.badges {
    display: flex;
    gap: 0.3rem;
    flex-wrap: wrap;
}

.num {
    text-align: right;
}

.row-actions {
    display: inline-flex;
    gap: 0.1rem;
}

.danger-text {
    color: var(--color-danger);
}

.danger-text:hover {
    background: rgba(255, 107, 107, 0.1);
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

@media (max-width: 1180px) {
    .grid {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
}

@media (max-width: 860px) {
    .grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .field-wide {
        grid-column: span 2;
    }
}

@media (max-width: 560px) {
    .grid {
        grid-template-columns: minmax(0, 1fr);
    }

    .field-wide {
        grid-column: span 1;
    }
}
</style>

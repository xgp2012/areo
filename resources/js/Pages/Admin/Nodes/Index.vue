<script setup>
import { computed, nextTick, ref } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import MeterBar from '@/Components/MeterBar.vue';

const props = defineProps({
    nodes: { type: Array, default: () => [] },
    groups: { type: Array, default: () => [] },
});

const METHODS = [
    'aes-256-gcm',
    'aes-128-gcm',
    'chacha20-ietf-poly1305',
    '2022-blake3-aes-128-gcm',
];

const HEALTH = {
    healthy: { label: '健康', cls: 'badge badge-signal' },
    busy: { label: '繁忙', cls: 'badge badge-warn' },
    critical: { label: '拥塞', cls: 'badge badge-danger' },
};

const healthOf = (health) => HEALTH[health] ?? { label: '未知', cls: 'badge' };

const blank = () => ({
    name: '',
    group: '',
    country_code: '',
    host: '',
    port: 8388,
    method: 'aes-256-gcm',
    rate: 100,
    load: 0,
    traffic_cap_gb: 0,
    is_active: '1',
    sort: 0,
});

const form = useForm(blank());

/** Keep an existing cipher selectable even if it predates this preset list. */
const methodOptions = computed(() => {
    const current = form.method;

    return current && ! METHODS.includes(current) ? [current, ...METHODS] : METHODS;
});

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
    form.is_active = '1';
    panelOpen.value = true;

    nextTick(() => nameInput.value?.focus());
};

const openEdit = (node) => {
    editingId.value = node.id;
    form.clearErrors();
    Object.assign(form, {
        name: node.name ?? '',
        group: node.group ?? '',
        country_code: node.country_code ?? '',
        host: node.host ?? '',
        port: node.port ?? 8388,
        method: METHODS.includes(node.method) ? node.method : (node.method || METHODS[0]),
        rate: node.rate ?? 100,
        load: node.load ?? 0,
        traffic_cap_gb: node.traffic_cap_gb ?? 0,
        is_active: node.is_active ? '1' : '0',
        sort: node.sort ?? 0,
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

    if (isEdit.value) {
        form.put(route('admin.nodes.update', editingId.value), options);
    } else {
        form.post(route('admin.nodes.store'), options);
    }
};

const destroy = (node) => {
    if (!confirm(`确认删除节点「${node.name}」？订阅内容会立即更新。`)) {
        return;
    }

    router.delete(route('admin.nodes.destroy', node.id), { preserveScroll: true });
};

const rateLabel = (rate) => `×${(Number(rate ?? 0) / 100).toFixed(2)}`;

const activeCount = computed(() => props.nodes.filter((n) => n.is_active).length);

/* Traffic reporting credentials are revealed on demand so the token is not
   rendered into the table for every node by default. */
const reportingId = ref(null);
const toggleReporting = (node) => {
    reportingId.value = reportingId.value === node.id ? null : node.id;
};
const copiedKey = ref('');
const copy = async (value, key) => {
    try {
        await navigator.clipboard.writeText(value);
        copiedKey.value = key;
        setTimeout(() => {
            if (copiedKey.value === key) {
                copiedKey.value = '';
            }
        }, 1600);
    } catch {
        copiedKey.value = '';
    }
};

/** The report key is a bearer secret; a leaked one needs a way out. */
const rotateKey = (node) => {
    if (! confirm(`重置「${node.name}」的上报密钥？节点脚本必须同步更新，否则上报会失败。`)) {
        return;
    }

    router.post(route('admin.nodes.rotate', node.id), {}, { preserveScroll: true });
};

/* ------------------------------------------------------------------ */
/* One-line install                                                    */
/* ------------------------------------------------------------------ */

const page = usePage();

/* The command arrives as flash data, so it survives exactly one redirect
   back to this page — which is all it needs to. */
const installCommand = computed(() => page.props.flash?.install_command ?? '');
const installExpiresAt = computed(() => page.props.flash?.install_expires_at ?? '');
const installExpiresLabel = computed(() => {
    if (! installExpiresAt.value) {
        return '';
    }

    const at = new Date(installExpiresAt.value);

    return Number.isNaN(at.getTime()) ? '' : at.toLocaleString();
});

const provisionOpen = ref(false);
const provisionForm = useForm({
    name: '',
    group: '',
    country_code: '',
    port: 8388,
    method: 'aes-256-gcm',
});

/* 一键安装：不填表，直接拿命令。字段由面板挑，注册时服务器再补自己的地址与国家。 */
const quickBusy = ref(false);
const quickNode = computed(() => page.props.quick_node ?? null);

const quickInstall = () => {
    if (quickBusy.value) {
        return;
    }

    quickBusy.value = true;
    router.post(route('admin.nodes.quick'), {}, {
        preserveScroll: true,
        onFinish: () => {
            quickBusy.value = false;
        },
    });
};

const toggleProvision = () => {
    provisionOpen.value = ! provisionOpen.value;
    provisionForm.clearErrors();

    if (provisionOpen.value) {
        nextTick(() => provisionNameInput.value?.focus());
    }
};

const provisionNameInput = ref(null);

const submitProvision = () => {
    provisionForm.post(route('admin.nodes.provision'), {
        preserveScroll: true,
        onSuccess: () => {
            provisionOpen.value = false;
            provisionForm.reset();
        },
    });
};

/** "在线" is derived from the agent's minute-by-minute poll. */
const seenLabel = (node) => {
    if (! node.last_seen_at) {
        return '从未连接';
    }

    const seconds = Math.max(0, Math.round((Date.now() - new Date(node.last_seen_at).getTime()) / 1000));

    if (seconds < 90) {
        return '刚刚';
    }

    if (seconds < 3600) {
        return `${Math.round(seconds / 60)} 分钟前`;
    }

    if (seconds < 86400) {
        return `${Math.round(seconds / 3600)} 小时前`;
    }

    return `${Math.round(seconds / 86400)} 天前`;
};
</script>

<template>
    <Head title="节点" />

    <AppLayout>
        <div class="page">
            <header class="page-head enter">
                <div>
                    <h1 class="page-title">节点</h1>
                    <p class="page-note">
                        线路台账与健康状态。负载取自最近一次探测，改动会随订阅下发到全部客户端。
                    </p>
                </div>

                <div class="head-actions">
                    <span class="label">{{ activeCount }} / {{ nodes.length }} 条在役</span>
                    <button type="button" class="btn btn-quiet" @click="openCreate">
                        {{ panelOpen && ! isEdit ? '收起表单' : '手动新增' }}
                    </button>
                    <button type="button" class="btn btn-ghost" @click="toggleProvision">
                        {{ provisionOpen ? '收起高级选项' : '高级选项' }}
                    </button>
                    <button
                        type="button"
                        class="btn btn-primary"
                        :disabled="quickBusy"
                        @click="quickInstall"
                    >
                        {{ quickBusy ? '生成中…' : '一键安装节点' }}
                    </button>
                </div>
            </header>

            <!-- --------------------- one-line install ---------------------- -->
            <section v-if="provisionOpen" class="panel form-panel">
                <div class="panel-header">
                    <span class="panel-title">高级选项</span>
                    <button type="button" class="btn btn-quiet btn-sm" @click="toggleProvision">取消</button>
                </div>

                <form class="panel-body form-body" @submit.prevent="submitProvision">
                    <p class="install-note">
                        一键安装已经替你选好了这些值，只有想自己指定名称、端口或加密方式时才需要填。
                        脚本会装好代理内核与上报服务，节点上线后自动出现在下面的清单里，
                        IP 与地区由服务器自己上报，不用你填。
                    </p>

                    <div class="grid">
                        <div class="field">
                            <label for="provision-name" class="field-label">名称</label>
                            <input
                                id="provision-name"
                                ref="provisionNameInput"
                                v-model="provisionForm.name"
                                type="text"
                                class="input"
                                maxlength="64"
                                placeholder="香港 · 02"
                                :aria-invalid="!!provisionForm.errors.name"
                            />
                            <p v-if="provisionForm.errors.name" class="field-error">{{ provisionForm.errors.name }}</p>
                        </div>

                        <div class="field">
                            <label for="provision-group" class="field-label">分组</label>
                            <input
                                id="provision-group"
                                v-model="provisionForm.group"
                                type="text"
                                class="input"
                                list="node-group-options"
                                maxlength="32"
                                placeholder="亚太"
                                :aria-invalid="!!provisionForm.errors.group"
                            />
                            <p v-if="provisionForm.errors.group" class="field-error">{{ provisionForm.errors.group }}</p>
                        </div>

                        <div class="field">
                            <label for="provision-country" class="field-label">地区代码</label>
                            <input
                                id="provision-country"
                                v-model="provisionForm.country_code"
                                type="text"
                                class="input code-input"
                                maxlength="2"
                                placeholder="HK"
                                autocapitalize="characters"
                                spellcheck="false"
                                :aria-invalid="!!provisionForm.errors.country_code"
                                @input="provisionForm.country_code = provisionForm.country_code.toUpperCase()"
                            />
                            <p v-if="provisionForm.errors.country_code" class="field-error">
                                {{ provisionForm.errors.country_code }}
                            </p>
                        </div>

                        <div class="field">
                            <label for="provision-port" class="field-label">端口</label>
                            <input
                                id="provision-port"
                                v-model="provisionForm.port"
                                type="number"
                                min="1"
                                max="65535"
                                class="input"
                                :aria-invalid="!!provisionForm.errors.port"
                            />
                            <p v-if="provisionForm.errors.port" class="field-error">{{ provisionForm.errors.port }}</p>
                        </div>

                        <div class="field">
                            <label for="provision-method" class="field-label">加密方式</label>
                            <select
                                id="provision-method"
                                v-model="provisionForm.method"
                                class="select"
                                :aria-invalid="!!provisionForm.errors.method"
                            >
                                <option v-for="method in METHODS" :key="method" :value="method">
                                    {{ method }}
                                </option>
                            </select>
                            <p v-if="provisionForm.errors.method" class="field-error">{{ provisionForm.errors.method }}</p>
                        </div>
                    </div>

                    <div class="form-foot">
                        <button type="submit" class="btn btn-primary" :disabled="provisionForm.processing">
                            {{ provisionForm.processing ? '生成中…' : '生成安装命令' }}
                        </button>
                        <button type="button" class="btn btn-ghost" @click="toggleProvision">取消</button>
                    </div>
                </form>
            </section>

            <!-- --------------------- the command itself -------------------- -->
            <section v-if="installCommand" class="panel install-panel enter">
                <div class="panel-header">
                    <span class="panel-title">在节点服务器上执行</span>
                    <button
                        type="button"
                        class="btn btn-quiet btn-sm"
                        @click="copy(installCommand, 'install')"
                    >
                        {{ copiedKey === 'install' ? '已复制' : '复制命令' }}
                    </button>
                </div>

                <div class="panel-body install-body">
                    <pre class="report-snippet install-snippet"><code>{{ installCommand }}</code></pre>
                    <p class="install-note">
                        以 root 执行。命令里带着一次性安装令牌，只能成功安装一台服务器；
                        有效期内可重复下载脚本，装成功后即作废。
                        <span v-if="installExpiresLabel">过期时间：{{ installExpiresLabel }}。</span>
                        服务器需要能访问面板与本项目之外的 GitHub。
                    </p>

                    <div v-if="quickNode" class="install-quick">
                        <p class="install-note">
                            面板已自动分配：端口 {{ quickNode.port }} / 加密方式 {{ quickNode.method }}。
                            节点名暂为「{{ quickNode.name }}」。
                        </p>
                        <p class="install-note">装好后可在下方表格里改名、改分组、改地区。</p>
                    </div>
                </div>
            </section>

            <!-- ------------------------ shared form panel ------------------ -->
            <section v-if="panelOpen" class="panel form-panel">
                <div class="panel-header">
                    <span class="panel-title">{{ isEdit ? `编辑节点 · ${form.name || '未命名'}` : '新增节点' }}</span>
                    <button type="button" class="btn btn-quiet btn-sm" @click="closePanel">取消</button>
                </div>

                <form class="panel-body form-body" @submit.prevent="submit">
                    <div class="grid">
                        <div class="field">
                            <label for="node-name" class="field-label">名称</label>
                            <input
                                id="node-name"
                                ref="nameInput"
                                v-model="form.name"
                                type="text"
                                class="input"
                                maxlength="64"
                                placeholder="香港 · 01"
                                :aria-invalid="!!form.errors.name"
                            />
                            <p v-if="form.errors.name" class="field-error">{{ form.errors.name }}</p>
                        </div>

                        <div class="field">
                            <label for="node-group" class="field-label">分组</label>
                            <input
                                id="node-group"
                                v-model="form.group"
                                type="text"
                                class="input"
                                list="node-group-options"
                                maxlength="32"
                                placeholder="亚太"
                                :aria-invalid="!!form.errors.group"
                            />
                            <datalist id="node-group-options">
                                <option v-for="group in groups" :key="group" :value="group" />
                            </datalist>
                            <p v-if="form.errors.group" class="field-error">{{ form.errors.group }}</p>
                        </div>

                        <div class="field">
                            <label for="node-country" class="field-label">地区代码</label>
                            <input
                                id="node-country"
                                v-model="form.country_code"
                                type="text"
                                class="input code-input"
                                maxlength="2"
                                placeholder="HK"
                                autocapitalize="characters"
                                spellcheck="false"
                                :aria-invalid="!!form.errors.country_code"
                                @input="form.country_code = form.country_code.toUpperCase()"
                            />
                            <p v-if="form.errors.country_code" class="field-error">
                                {{ form.errors.country_code }}
                            </p>
                        </div>

                        <div class="field">
                            <label for="node-host" class="field-label">主机</label>
                            <input
                                id="node-host"
                                v-model="form.host"
                                type="text"
                                class="input mono-input"
                                maxlength="120"
                                placeholder="hk1.example.com"
                                spellcheck="false"
                                :aria-invalid="!!form.errors.host"
                            />
                            <p v-if="form.errors.host" class="field-error">{{ form.errors.host }}</p>
                        </div>

                        <div class="field">
                            <label for="node-port" class="field-label">端口</label>
                            <input
                                id="node-port"
                                v-model="form.port"
                                type="number"
                                min="1"
                                max="65535"
                                class="input"
                                :aria-invalid="!!form.errors.port"
                            />
                            <p v-if="form.errors.port" class="field-error">{{ form.errors.port }}</p>
                        </div>

                        <div class="field">
                            <label for="node-method" class="field-label">加密方式</label>
                            <select
                                id="node-method"
                                v-model="form.method"
                                class="select"
                                :aria-invalid="!!form.errors.method"
                            >
                                <option v-for="method in methodOptions" :key="method" :value="method">
                                    {{ method }}
                                </option>
                            </select>
                            <p v-if="form.errors.method" class="field-error">{{ form.errors.method }}</p>
                        </div>

                        <div class="field">
                            <label for="node-rate" class="field-label">倍率</label>
                            <input
                                id="node-rate"
                                v-model="form.rate"
                                type="number"
                                min="1"
                                max="10000"
                                class="input"
                                :aria-invalid="!!form.errors.rate"
                            />
                            <p class="hint">100 = ×1.00，按 100 为基数</p>
                            <p v-if="form.errors.rate" class="field-error">{{ form.errors.rate }}</p>
                        </div>

                        <div class="field">
                            <label for="node-load" class="field-label">负载 (%)</label>
                            <input
                                id="node-load"
                                v-model="form.load"
                                type="number"
                                min="0"
                                max="100"
                                class="input"
                                :aria-invalid="!!form.errors.load"
                            />
                            <p v-if="form.errors.load" class="field-error">{{ form.errors.load }}</p>
                        </div>

                        <div class="field">
                            <label for="node-cap" class="field-label">流量上限 (GB)</label>
                            <input
                                id="node-cap"
                                v-model="form.traffic_cap_gb"
                                type="number"
                                min="0"
                                class="input"
                                :aria-invalid="!!form.errors.traffic_cap_gb"
                            />
                            <p v-if="form.errors.traffic_cap_gb" class="field-error">
                                {{ form.errors.traffic_cap_gb }}
                            </p>
                        </div>

                        <div class="field">
                            <label for="node-status" class="field-label">状态</label>
                            <select
                                id="node-status"
                                v-model="form.is_active"
                                class="select"
                                :aria-invalid="!!form.errors.is_active"
                            >
                                <option value="1">启用</option>
                                <option value="0">停用</option>
                            </select>
                            <p v-if="form.errors.is_active" class="field-error">{{ form.errors.is_active }}</p>
                        </div>

                        <div class="field">
                            <label for="node-sort" class="field-label">排序</label>
                            <input
                                id="node-sort"
                                v-model="form.sort"
                                type="number"
                                min="0"
                                class="input"
                                :aria-invalid="!!form.errors.sort"
                            />
                            <p v-if="form.errors.sort" class="field-error">{{ form.errors.sort }}</p>
                        </div>
                    </div>

                    <div class="form-foot">
                        <button type="submit" class="btn btn-primary" :disabled="form.processing">
                            {{ form.processing ? '提交中…' : isEdit ? '保存节点' : '创建节点' }}
                        </button>
                        <button type="button" class="btn btn-ghost" @click="closePanel">取消</button>
                    </div>
                </form>
            </section>

            <!-- ------------------------------ table ------------------------ -->
            <section class="panel enter enter-2">
                <div class="panel-header">
                    <span class="panel-title">线路清单</span>
                    <span class="label">{{ nodes.length }} 个节点</span>
                </div>

                <div class="table-scroll">
                    <table class="table">
                        <thead>
                            <tr>
                                <th scope="col">节点</th>
                                <th scope="col">分组</th>
                                <th scope="col">地区</th>
                                <th scope="col" class="load-col">负载</th>
                                <th scope="col" class="num">倍率</th>
                                <th scope="col">状态</th>
                                <th scope="col">在线</th>
                                <th scope="col" class="num">操作</th>
                            </tr>
                        </thead>

                        <tbody>
                            <template v-for="node in nodes" :key="node.id">
                                <tr :class="{ 'is-muted': ! node.is_active }">
                                    <td>
                                        <div class="ident">
                                            <span class="ident-name">{{ node.name }}</span>
                                            <span class="data ident-host">
                                                {{ node.host }}:{{ node.port }}
                                                <span
                                                    v-if="node.host_is_private"
                                                    class="badge badge-warn host-warn"
                                                    title="这是内网或回环地址，客户端连不上。CDN / 反向代理后面的节点会把自己上报成代理的地址，请手动改成公网域名或 IP。"
                                                >
                                                    内网地址
                                                </span>
                                            </span>
                                        </div>
                                    </td>

                                    <td class="cell-group">{{ node.group }}</td>

                                    <td>
                                        <span class="badge code-badge">{{ node.country_code }}</span>
                                    </td>

                                    <td class="load-col">
                                        <MeterBar :value="node.load" tone="auto" show-label :label="`${node.name} 负载`" />
                                    </td>

                                    <td class="num data">{{ rateLabel(node.rate) }}</td>

                                    <td>
                                        <span :class="healthOf(node.health).cls">{{ healthOf(node.health).label }}</span>
                                        <span v-if="! node.is_active" class="badge off-badge">已停用</span>
                                    </td>

                                    <td>
                                        <div class="ident">
                                            <span class="badge" :class="node.online ? 'badge-signal' : 'badge-muted'">
                                                {{ node.online ? '在线' : '离线' }}
                                            </span>
                                            <span class="ident-host">{{ seenLabel(node) }}</span>
                                        </div>
                                    </td>

                                    <td class="num">
                                        <div class="row-actions">
                                            <button
                                                type="button"
                                                class="btn btn-quiet btn-sm"
                                                :aria-expanded="reportingId === node.id"
                                                @click="toggleReporting(node)"
                                            >
                                                上报
                                            </button>
                                            <button type="button" class="btn btn-quiet btn-sm" @click="openEdit(node)">
                                                编辑
                                            </button>
                                            <button type="button" class="btn btn-quiet btn-sm danger-text" @click="destroy(node)">
                                                删除
                                            </button>
                                        </div>
                                    </td>
                                </tr>

                                <!-- The reporting panel belongs to this node, so it has to
                                     live inside the v-for scope: as a sibling of the row
                                     above, `node` was undefined and the whole page failed
                                     to render. -->
                                <tr v-if="reportingId === node.id" class="report-row">
                                    <td colspan="8">
                                        <div class="report">
                                            <p class="report-note">
                                                节点脚本用这里的地址与密钥上报流量，数值为字节增量。请在服务端妥善保管，泄露后请编辑节点以轮换。
                                            </p>

                                            <dl class="report-facts">
                                                <div class="report-fact">
                                                    <dt class="label">上报地址</dt>
                                                    <dd class="data report-value">{{ node.report_url }}</dd>
                                                    <button
                                                        type="button"
                                                        class="btn btn-quiet btn-sm"
                                                        @click="copy(node.report_url, `url-${node.id}`)"
                                                    >
                                                        {{ copiedKey === `url-${node.id}` ? '已复制' : '复制' }}
                                                    </button>
                                                </div>

                                                <div class="report-fact">
                                                    <dt class="label">节点密钥</dt>
                                                    <dd class="data report-value">{{ node.report_token || '未生成' }}</dd>
                                                    <button
                                                        type="button"
                                                        class="btn btn-quiet btn-sm"
                                                        @click="copy(node.report_token ?? '', `token-${node.id}`)"
                                                    >
                                                        {{ copiedKey === `token-${node.id}` ? '已复制' : '复制' }}
                                                    </button>
                                                    <button type="button" class="btn btn-quiet btn-sm" @click="rotateKey(node)">
                                                        重置
                                                    </button>
                                                </div>
                                            </dl>

                                            <pre class="report-snippet"><code>{{ `curl -X POST "${node.report_url}" \\
  -H "Authorization: Bearer ${node.report_token}" \\
  -H "Content-Type: application/json" \\
  -d '{"users":[{"uuid":"原账户UUID","upload":1048576,"download":8388608}]}'` }}</code></pre>
                                        </div>
                                    </td>
                                </tr>
                            </template>

                            <tr v-if="nodes.length === 0">
                                <td colspan="8" class="empty">
                                    <p class="empty-text">还没有任何节点。先创建一条线路，客户端才能订阅。</p>
                                    <button type="button" class="btn btn-ghost btn-sm" @click="openCreate">
                                        新增节点
                                    </button>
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
.install-panel {
    border-color: rgba(255, 138, 76, 0.3);
}

.install-body {
    display: flex;
    flex-direction: column;
    gap: 0.75rem;
}

.install-snippet {
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.install-note {
    margin: 0;
    max-width: 70ch;
    font-size: 0.8125rem;
    line-height: 1.65;
    color: var(--color-muted);
}

.install-quick {
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
    padding-top: 0.75rem;
    border-top: 1px dashed var(--line);
}

.report-row td {
    padding: 0;
    background: rgba(255, 138, 76, 0.03);
}

.report {
    display: flex;
    flex-direction: column;
    gap: 0.85rem;
    padding: 1.1rem 1.15rem 1.25rem;
    border-top: 1px dashed var(--line);
}

.report-note {
    margin: 0;
    max-width: 64ch;
    font-size: 0.8125rem;
    line-height: 1.65;
    color: var(--color-muted);
}

.report-facts {
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
    margin: 0;
}

.report-fact {
    display: flex;
    align-items: center;
    gap: 0.75rem;
    flex-wrap: wrap;
}

.report-fact dt {
    min-width: 4.5rem;
}

.report-value {
    flex: 1;
    min-width: 12rem;
    padding: 0.35rem 0.6rem;
    border: 1px solid var(--line);
    border-radius: 7px;
    background: var(--color-ink-900);
    font-size: 0.75rem;
    color: var(--color-paper);
    overflow-wrap: anywhere;
}

.report-snippet {
    margin: 0;
    padding: 0.85rem 0.95rem;
    border: 1px solid var(--line);
    border-radius: 9px;
    background: var(--color-ink-950);
    font-family: var(--font-mono, ui-monospace, monospace);
    font-size: 0.72rem;
    line-height: 1.7;
    color: var(--color-muted);
    overflow-x: auto;
    white-space: pre;
}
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
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 0.95rem 1rem;
}

.field {
    display: flex;
    flex-direction: column;
    min-width: 0;
}

.code-input {
    text-transform: uppercase;
    font-family: var(--font-mono);
    letter-spacing: 0.08em;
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
    gap: 0.12rem;
    min-width: 12rem;
}

.ident-name {
    font-size: 0.875rem;
    font-weight: 550;
    white-space: nowrap;
}

.ident-host {
    font-size: 0.6875rem;
    color: var(--color-faint);
    white-space: nowrap;
}

.host-warn {
    margin-left: 0.4rem;
}

.cell-group {
    white-space: nowrap;
    font-size: 0.8125rem;
    color: var(--color-muted);
}

.code-badge {
    font-family: var(--font-mono);
    letter-spacing: 0.08em;
}

.load-col {
    width: 12rem;
    min-width: 9rem;
}

.num {
    text-align: right;
}

.off-badge {
    margin-left: 0.3rem;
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

.is-muted .ident-name {
    color: var(--color-muted);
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
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 640px) {
    .grid {
        grid-template-columns: minmax(0, 1fr);
    }
}
</style>

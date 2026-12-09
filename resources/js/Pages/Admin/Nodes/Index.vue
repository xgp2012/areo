<script setup>
import { computed, nextTick, ref } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import MeterBar from '@/Components/MeterBar.vue';

/* 后端没传 protocols 时退回内置列表：三种协议的行为差异写在前端，缺了 props 也要能渲染。 */
const DEFAULT_PROTOCOLS = [
    {
        key: 'shadowsocks',
        label: 'Shadowsocks',
        hint: '兼容性最好；无 TLS 伪装，容易被指纹识别。',
    },
    {
        key: 'vless-reality',
        label: 'VLESS + REALITY',
        hint: '伪装成真实站点，抗主动探测；TCP only，不支持 UDP。',
    },
    {
        key: 'vless-ws',
        label: 'VLESS + WebSocket',
        hint: '用于 CDN / 反向代理前置；直连时无 TLS。',
    },
];

const props = defineProps({
    nodes: { type: Array, default: () => [] },
    groups: { type: Array, default: () => [] },
    /* 默认空数组：真正的兜底在 protocolOptions 里，defineProps 是提升的，引用不到本地常量。 */
    protocols: { type: Array, default: () => [] },
    kernels: { type: Array, default: () => [] },
});

const protocolOptions = computed(() =>
    props.protocols?.length ? props.protocols : DEFAULT_PROTOCOLS,
);

const protocolLabel = (key) =>
    protocolOptions.value.find((protocol) => protocol.key === key)?.label ?? key ?? '未知';

const protocolHint = (key) =>
    protocolOptions.value.find((protocol) => protocol.key === key)?.hint ?? '';

/** 徽章只借用全局 badge 变体，WebSocket 的蓝色调在 scoped 里补。 */
const PROTOCOL_BADGE = {
    'shadowsocks': 'badge',
    'vless-reality': 'badge badge-flare',
    'vless-ws': 'badge badge-ws',
};

const protocolBadge = (key) => PROTOCOL_BADGE[key] ?? 'badge';

const normalizeProtocol = (key) =>
    protocolOptions.value.some((protocol) => protocol.key === key) ? key : 'shadowsocks';

const METHODS = [
    'aes-256-gcm',
    'aes-128-gcm',
    'chacha20-ietf-poly1305',
    '2022-blake3-aes-128-gcm',
];

/**
 * 「状态」列：按面板能验证的事实推导（心跳 / 内核 / 握手耗时），
 * 不再用 `load`——那是人工填的数字，默认 0 会让每个节点都显示"健康"。
 */
const STATUS = {
    ok: { label: '正常', cls: 'badge badge-signal', hint: '心跳正常、内核在跑、握手可达' },
    slow: { label: '偏慢', cls: 'badge badge-warn', hint: '握手超过 300 ms' },
    unreachable: { label: '不可达', cls: 'badge badge-danger', hint: '心跳正常但面板连不上它的端口：检查安全组 / 防火墙 / 端口' },
    unknown: { label: '待测速', cls: 'badge', hint: '还没跑过 panel:check-latency' },
    no_kernel: { label: '内核未运行', cls: 'badge badge-danger', hint: 'agent 在轮询，但节点上的 Xray 没在跑：看 journalctl -u xray' },
    offline: { label: '离线', cls: 'badge badge-warn', hint: 'agent 超过 3 分钟没来轮询' },
};

const statusOf = (status) => STATUS[status] ?? { label: '未知', cls: 'badge', hint: '' };

const blank = () => ({
    name: '',
    group: '',
    country_code: '',
    host: '',
    port: 8388,
    // NAT 映射时客户端要连的端口；留空表示与 port 相同。
    public_port: '',
    extra_ports: '',
    protocol: 'shadowsocks',
    kernel: 'xray',
    method: 'aes-256-gcm',
    reality_dest: '',
    reality_server_names: '',
    ws_path: '',
    rate: 100,
    load: 0,
    traffic_cap_gb: 0,
    is_active: '1',
    sort: 0,
});

const form = useForm(blank());

const kernelOptions = computed(() =>
    (props.kernels ?? []).length
        ? props.kernels
        : [
              { value: 'xray', label: 'Xray' },
              { value: 'singbox', label: 'sing-box' },
          ],
);

const isShadowsocks = computed(() => form.protocol === 'shadowsocks');
const isReality = computed(() => form.protocol === 'vless-reality');
const isWebSocket = computed(() => form.protocol === 'vless-ws');

/** 只把当前协议用得上的字段交给后端，其余显式置 null，避免无关键位撞上校验规则。 */
const protocolFields = (data) => ({
    ...data,
    reality_dest: data.protocol === 'vless-reality' ? (data.reality_dest || null) : null,
    reality_server_names:
        data.protocol === 'vless-reality' ? (data.reality_server_names || null) : null,
    ws_path: data.protocol === 'vless-ws' ? (data.ws_path || null) : null,
});

/** Keep an existing cipher selectable even if it predates this preset list. */
const methodOptions = computed(() => {
    const current = form.method;

    return current && ! METHODS.includes(current) ? [current, ...METHODS] : METHODS;
});

const panelOpen = ref(false);
const editingId = ref(null);
const isEdit = computed(() => editingId.value !== null);

/* REALITY 的公钥与 short id 由服务端生成，只读展示；不进表单，免得被回写成新密钥。 */
const editingNode = ref(null);
const realityPublicKey = computed(() => editingNode.value?.reality_public_key ?? '');
const realityShortId = computed(() => editingNode.value?.reality_short_id ?? '');

const nameInput = ref(null);

const openCreate = () => {
    if (panelOpen.value && ! isEdit.value) {
        panelOpen.value = false;
        return;
    }

    editingId.value = null;
    editingNode.value = null;
    form.clearErrors();
    Object.assign(form, blank());
    form.is_active = '1';
    panelOpen.value = true;

    nextTick(() => nameInput.value?.focus());
};

const openEdit = (node) => {
    editingId.value = node.id;
    editingNode.value = node;
    form.clearErrors();
    Object.assign(form, {
        name: node.name ?? '',
        group: node.group ?? '',
        country_code: node.country_code ?? '',
        host: node.host ?? '',
        port: node.port ?? 8388,
        public_port: node.public_port ?? '',
        extra_ports: node.extra_ports ?? '',
        protocol: normalizeProtocol(node.protocol),
        kernel: node.kernel ?? 'xray',
        method: METHODS.includes(node.method) ? node.method : (node.method || METHODS[0]),
        reality_dest: node.reality_dest ?? '',
        reality_server_names: node.reality_server_names ?? '',
        ws_path: node.ws_path ?? '',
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
    editingNode.value = null;
    form.clearErrors();
};

const submit = () => {
    const options = {
        preserveScroll: true,
        onSuccess: () => closePanel(),
    };

    form.transform(protocolFields);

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

/* 流量口径：字节按 GB / TB 保留一位小数，整数不带 .0（100 GB 而不是 100.0 GB）。 */
const formatBytes = (bytes) => {
    const value = Math.max(0, Number(bytes) || 0);
    const [unit, size] = value >= 1024 ** 4 ? ['TB', 1024 ** 4] : ['GB', 1024 ** 3];

    return `${(value / size).toFixed(1).replace(/\.0$/, '')} ${unit}`;
};

/** traffic_cap_gb = 0 是不限量，此时后端恒给 0%，不能当"已用 0%"展示。 */
const capLimited = (node) => Number(node.traffic_cap_gb ?? 0) > 0;

const capPercent = (node) =>
    Math.min(100, Math.max(0, Math.round(Number(node.traffic_cap_percent ?? 0) || 0)));

const capUsedLabel = (node) => `已用 ${formatBytes(node.traffic_used_bytes)}`;

const capLimitLabel = (node) =>
    capLimited(node) ? formatBytes(Number(node.traffic_cap_gb) * 1024 ** 3) : '不限量';

/* 延迟口径：80 ms 以内算正常，200 ms 以内偏慢，再高就是红线。
   面板到节点的 TCP 握手耗时，探测时间由后端写入，前端只读。 */
const latencyTone = (ms) => {
    const value = Number(ms);

    if (value <= 80) {
        return 'lat-fast';
    }

    return value <= 200 ? 'lat-mid' : 'lat-slow';
};

/** 三态：有数字 = 测通了；null + 有检测时间 = 测过但连不上；两个都空 = 从没测过。 */
const latencyState = (node) => {
    if (node.latency_ms === null || node.latency_ms === undefined) {
        return node.latency_checked_at
            ? { cls: 'lat-slow', label: '连不上', ok: false }
            : { cls: 'lat-none', label: '未测', ok: false };
    }

    return {
        cls: latencyTone(node.latency_ms),
        label: `${Math.round(Number(node.latency_ms))} ms`,
        ok: true,
    };
};

/** 探测时间只做“多久之前”的粗读，绝对时刻对排查没有帮助。 */
const relativeTime = (iso) => {
    if (! iso) {
        return '';
    }

    const at = new Date(iso);

    if (Number.isNaN(at.getTime())) {
        return '';
    }

    const seconds = Math.max(0, Math.round((Date.now() - at.getTime()) / 1000));

    if (seconds < 60) {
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

/** 上报面板的一行延迟：测通时带上“多久之前”，连不上与未测只说结论。 */
const latencyReport = (node) => {
    const { label, ok } = latencyState(node);

    if (! ok) {
        return label;
    }

    const when = relativeTime(node.latency_checked_at);

    return when ? `${label}（${when}）` : label;
};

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
/* REALITY 伪装目标                                                    */
/* ------------------------------------------------------------------ */

/* 探测结果由后端探针写入，前端只展示；同一时刻只允许一个换钥请求在飞。 */
const realityBusyId = ref(null);

const formatTime = (value) => {
    if (! value) {
        return '';
    }

    const at = new Date(value);

    return Number.isNaN(at.getTime()) ? '' : at.toLocaleString();
};

/** 三态：true 正常 / false 异常 / null 从未探测。 */
const destState = (node) => {
    if (node.reality_dest_ok === true) {
        return { cls: 'badge badge-signal', label: '正常' };
    }

    if (node.reality_dest_ok === false) {
        return { cls: 'badge dest-bad', label: '异常' };
    }

    return { cls: 'badge', label: '未检测' };
};

/** 换钥会换掉公钥，客户端不重新导入订阅就会全部连不上，先挡一次确认。 */
const rotateReality = (node) => {
    if (realityBusyId.value !== null) {
        return;
    }

    const ok = window.confirm(
        `重新生成「${node.name}」的 REALITY 密钥？公钥与 Short ID 都会变，`
        + '所有客户端在重新导入订阅之前都会连接失败。',
    );

    if (! ok) {
        return;
    }

    realityBusyId.value = node.id;
    router.post(route('admin.nodes.reality.rotate', node.id), {}, {
        preserveScroll: true,
        onFinish: () => {
            realityBusyId.value = null;
        },
    });
};

/* 立即检测是只读探测：后端只把探测结果写回节点行，Inertia 重载 props 后徽章与时间自会刷新。
   用自己的 busy ref，免得和换钥按钮互相禁用。 */
const realityCheckId = ref(null);

const checkReality = (node) => {
    if (realityCheckId.value !== null) {
        return;
    }

    router.post(route('admin.nodes.reality.check', node.id), {}, {
        preserveScroll: true,
        onStart: () => {
            realityCheckId.value = node.id;
        },
        onFinish: () => {
            realityCheckId.value = null;
        },
    });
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
    protocol: 'shadowsocks',
    kernel: 'xray',
    method: 'aes-256-gcm',
    reality_dest: '',
    reality_server_names: '',
    ws_path: '',
});

const provisionIsShadowsocks = computed(() => provisionForm.protocol === 'shadowsocks');
const provisionIsReality = computed(() => provisionForm.protocol === 'vless-reality');
const provisionIsWebSocket = computed(() => provisionForm.protocol === 'vless-ws');

/* 一键安装：不填表，直接拿命令。字段由面板挑，注册时服务器再补自己的地址与国家。 */
const quickBusy = ref(false);
const quickProtocol = ref('shadowsocks');
const quickNode = computed(() => page.props.quick_node ?? null);

const quickInstall = () => {
    if (quickBusy.value) {
        return;
    }

    quickBusy.value = true;
    router.post(route('admin.nodes.quick'), { protocol: quickProtocol.value }, {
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
    provisionForm.transform(protocolFields).post(route('admin.nodes.provision'), {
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

                    <div class="quick-install">
                        <label for="quick-protocol" class="label">协议</label>
                        <select
                            id="quick-protocol"
                            v-model="quickProtocol"
                            class="select quick-select"
                            :title="protocolHint(quickProtocol)"
                        >
                            <option
                                v-for="protocol in protocolOptions"
                                :key="protocol.key"
                                :value="protocol.key"
                            >
                                {{ protocol.label }}
                            </option>
                        </select>
                        <button
                            type="button"
                            class="btn btn-primary"
                            :disabled="quickBusy"
                            @click="quickInstall"
                        >
                            {{ quickBusy ? '生成中…' : '一键安装节点' }}
                        </button>
                    </div>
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
                        一键安装已经替你选好了这些值，只有想自己指定名称、协议、端口或加密方式时才需要填。
                        脚本会装好代理内核与上报服务，节点上线后自动出现在下面的清单里，
                        IP 与地区由服务器自己上报，不用你填。
                    </p>

                    <div class="grid">
                        <div class="field">
                            <label for="provision-protocol" class="field-label">协议</label>
                            <select
                                id="provision-protocol"
                                v-model="provisionForm.protocol"
                                class="select"
                                :aria-invalid="!!provisionForm.errors.protocol"
                            >
                                <option
                                    v-for="protocol in protocolOptions"
                                    :key="protocol.key"
                                    :value="protocol.key"
                                >
                                    {{ protocol.label }}
                                </option>
                            </select>
                            <p v-if="protocolHint(provisionForm.protocol)" class="hint">
                                {{ protocolHint(provisionForm.protocol) }}
                            </p>
                            <p v-if="provisionForm.errors.protocol" class="field-error">
                                {{ provisionForm.errors.protocol }}
                            </p>
                        </div>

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

                        <div v-if="provisionIsShadowsocks" class="field">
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

                        <template v-if="provisionIsReality">
                            <div class="field">
                                <label for="provision-reality-dest" class="field-label">伪装目标</label>
                                <input
                                    id="provision-reality-dest"
                                    v-model="provisionForm.reality_dest"
                                    type="text"
                                    class="input mono-input"
                                    maxlength="120"
                                    placeholder="www.microsoft.com:443"
                                    spellcheck="false"
                                    :aria-invalid="!!provisionForm.errors.reality_dest"
                                />
                                <p class="hint">REALITY 握手转发的真实站点，要带端口。</p>
                                <p v-if="provisionForm.errors.reality_dest" class="field-error">
                                    {{ provisionForm.errors.reality_dest }}
                                </p>
                            </div>

                            <div class="field">
                                <label for="provision-reality-sni" class="field-label">serverNames</label>
                                <input
                                    id="provision-reality-sni"
                                    v-model="provisionForm.reality_server_names"
                                    type="text"
                                    class="input mono-input"
                                    maxlength="255"
                                    placeholder="www.microsoft.com"
                                    spellcheck="false"
                                    :aria-invalid="!!provisionForm.errors.reality_server_names"
                                />
                                <p class="hint">多个域名用英文逗号分隔，留空则沿用伪装目标。</p>
                                <p v-if="provisionForm.errors.reality_server_names" class="field-error">
                                    {{ provisionForm.errors.reality_server_names }}
                                </p>
                            </div>
                        </template>

                        <div v-if="provisionIsWebSocket" class="field">
                            <label for="provision-ws-path" class="field-label">WebSocket 路径</label>
                            <input
                                id="provision-ws-path"
                                v-model="provisionForm.ws_path"
                                type="text"
                                class="input mono-input"
                                maxlength="120"
                                placeholder="/aero"
                                pattern="/.*"
                                title="必须以 / 开头"
                                spellcheck="false"
                                :aria-invalid="!!provisionForm.errors.ws_path"
                            />
                            <p class="hint">必须以 / 开头，例如 /aero。</p>
                            <p v-if="provisionForm.errors.ws_path" class="field-error">
                                {{ provisionForm.errors.ws_path }}
                            </p>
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
                            面板已自动分配：协议 {{ protocolLabel(quickNode.protocol) }} / 端口 {{ quickNode.port }}<template
                                v-if="quickNode.protocol === 'shadowsocks' && quickNode.method"
                            > / 加密方式 {{ quickNode.method }}</template>。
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
                            <label for="node-protocol" class="field-label">协议</label>
                            <select
                                id="node-protocol"
                                v-model="form.protocol"
                                class="select"
                                :aria-invalid="!!form.errors.protocol"
                            >
                                <option
                                    v-for="protocol in protocolOptions"
                                    :key="protocol.key"
                                    :value="protocol.key"
                                >
                                    {{ protocol.label }}
                                </option>
                            </select>
                            <p v-if="protocolHint(form.protocol)" class="hint">
                                {{ protocolHint(form.protocol) }}
                            </p>
                            <p v-if="form.errors.protocol" class="field-error">{{ form.errors.protocol }}</p>
                        </div>

                        <div class="field">
                            <label for="node-kernel" class="field-label">内核</label>
                            <select
                                id="node-kernel"
                                v-model="form.kernel"
                                class="select"
                                :aria-invalid="!!form.errors.kernel"
                            >
                                <option
                                    v-for="kernel in kernelOptions"
                                    :key="kernel.value"
                                    :value="kernel.value"
                                >
                                    {{ kernel.label }}
                                </option>
                            </select>
                            <p class="field-hint">
                                服务端实现，客户端看不见——换它不用换客户端。sing-box 节点的按用户计量还需
                                aero-node-stats 助手，在那之前能跑但不计量。
                            </p>
                            <p v-if="form.errors.kernel" class="field-error">{{ form.errors.kernel }}</p>
                        </div>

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
                            <label for="node-public-port" class="field-label">对外端口</label>
                            <input
                                id="node-public-port"
                                v-model="form.public_port"
                                type="number"
                                min="1"
                                max="65535"
                                class="input"
                                placeholder="留空 = 与端口相同"
                                :aria-invalid="!!form.errors.public_port"
                            />
                            <p v-if="form.errors.public_port" class="field-error">{{ form.errors.public_port }}</p>
                            <p class="field-hint">
                                NAT 映射时填外网端口（例如外网 30001 → 内网 8443）。订阅链接与延迟探测都用它；
                                「端口」始终是节点上 Xray 的监听端口。
                            </p>
                        </div>

                        <div class="field">
                            <label for="node-extra-ports" class="field-label">附加端口</label>
                            <input
                                id="node-extra-ports"
                                v-model="form.extra_ports"
                                type="text"
                                class="input mono-input"
                                maxlength="255"
                                placeholder="8443, 9000:30000"
                                spellcheck="false"
                                :aria-invalid="!!form.errors.extra_ports"
                            />
                            <p v-if="form.errors.extra_ports" class="field-error">{{ form.errors.extra_ports }}</p>
                            <p class="field-hint">
                                外网 443/80 不可用、或 NAT 只给了某个高位端口时用：同一台节点多听几个端口，
                                订阅里每个端口一条线路，客户端哪条能通就用哪条。写法 `监听端口` 或 `监听端口:对外端口`，逗号分隔。
                            </p>
                        </div>

                        <div v-if="isShadowsocks" class="field">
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

                        <template v-if="isReality">
                            <div class="field">
                                <label for="node-reality-dest" class="field-label">伪装目标</label>
                                <input
                                    id="node-reality-dest"
                                    v-model="form.reality_dest"
                                    type="text"
                                    class="input mono-input"
                                    maxlength="120"
                                    placeholder="www.microsoft.com:443"
                                    spellcheck="false"
                                    :aria-invalid="!!form.errors.reality_dest"
                                />
                                <p class="hint">REALITY 握手转发的真实站点，要带端口。</p>
                                <p v-if="form.errors.reality_dest" class="field-error">
                                    {{ form.errors.reality_dest }}
                                </p>
                            </div>

                            <div class="field">
                                <label for="node-reality-sni" class="field-label">serverNames</label>
                                <input
                                    id="node-reality-sni"
                                    v-model="form.reality_server_names"
                                    type="text"
                                    class="input mono-input"
                                    maxlength="255"
                                    placeholder="www.microsoft.com"
                                    spellcheck="false"
                                    :aria-invalid="!!form.errors.reality_server_names"
                                />
                                <p class="hint">多个域名用英文逗号分隔，留空则沿用伪装目标。</p>
                                <p v-if="form.errors.reality_server_names" class="field-error">
                                    {{ form.errors.reality_server_names }}
                                </p>
                            </div>

                            <div v-if="isEdit" class="field field-wide">
                                <span class="field-label">客户端参数（只读）</span>
                                <div class="key-row">
                                    <span class="label key-name">公钥</span>
                                    <code class="data key-value" :class="{ 'is-empty': ! realityPublicKey }">
                                        {{ realityPublicKey || '未生成' }}
                                    </code>
                                    <button
                                        type="button"
                                        class="btn btn-quiet btn-sm"
                                        :disabled="! realityPublicKey"
                                        @click="copy(realityPublicKey, 'reality-public-key')"
                                    >
                                        {{ copiedKey === 'reality-public-key' ? '已复制' : '复制' }}
                                    </button>
                                </div>
                                <div class="key-row">
                                    <span class="label key-name">Short ID</span>
                                    <code class="data key-value" :class="{ 'is-empty': ! realityShortId }">
                                        {{ realityShortId || '未生成' }}
                                    </code>
                                    <button
                                        type="button"
                                        class="btn btn-quiet btn-sm"
                                        :disabled="! realityShortId"
                                        @click="copy(realityShortId, 'reality-short-id')"
                                    >
                                        {{ copiedKey === 'reality-short-id' ? '已复制' : '复制' }}
                                    </button>
                                </div>
                                <p class="hint">
                                    这两项由服务器生成，填进客户端配置即可；面板只保存公钥，私钥不出服务器。
                                </p>
                            </div>
                        </template>

                        <div v-if="isWebSocket" class="field">
                            <label for="node-ws-path" class="field-label">WebSocket 路径</label>
                            <input
                                id="node-ws-path"
                                v-model="form.ws_path"
                                type="text"
                                class="input mono-input"
                                maxlength="120"
                                placeholder="/aero"
                                pattern="/.*"
                                title="必须以 / 开头"
                                spellcheck="false"
                                :aria-invalid="!!form.errors.ws_path"
                            />
                            <p class="hint">必须以 / 开头，例如 /aero。</p>
                            <p v-if="form.errors.ws_path" class="field-error">{{ form.errors.ws_path }}</p>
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
                                <th scope="col" class="cap-col">流量</th>
                                <th scope="col" class="lat-col">延迟</th>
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
                                            <span class="ident-name">
                                                {{ node.name }}
                                                <span :class="protocolBadge(node.protocol)" class="protocol-badge">
                                                    {{ protocolLabel(node.protocol) }}
                                                </span>
                                            </span>
                                            <span class="data ident-host">
                                                {{ node.host }}:{{ node.public_port_effective }}
                                                <span
                                                    v-if="node.public_port"
                                                    class="badge badge-signal host-warn"
                                                    :title="`NAT 映射：客户端连 ${node.public_port}，节点上 Xray 监听 ${node.port}`"
                                                >
                                                    NAT {{ node.public_port }}→{{ node.port }}
                                                </span>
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

                                    <td class="cap-col">
                                        <div class="cap-cell" :class="{ 'cap-over': node.over_cap }">
                                            <span class="cap-line">
                                                {{ capUsedLabel(node) }} / {{ capLimitLabel(node) }}<template
                                                    v-if="capLimited(node)"
                                                > · {{ capPercent(node) }}%</template>
                                            </span>
                                            <div v-if="capLimited(node)" class="cap-meter">
                                                <MeterBar
                                                    :value="capPercent(node)"
                                                    tone="auto"
                                                    :label="`${node.name} 流量上限`"
                                                />
                                            </div>
                                            <span v-if="node.over_cap" class="badge cap-over-badge">已超限</span>
                                        </div>
                                    </td>

                                    <td class="lat-col">
                                        <span class="data lat-value" :class="latencyState(node).cls">
                                            {{ latencyState(node).label }}
                                        </span>
                                        <span
                                            v-if="relativeTime(node.latency_checked_at)"
                                            class="lat-when"
                                        >
                                            {{ relativeTime(node.latency_checked_at) }}
                                        </span>
                                    </td>

                                    <td>
                                        <span :class="statusOf(node.status).cls" :title="statusOf(node.status).hint">
                                            {{ statusOf(node.status).label }}
                                        </span>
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
                                    <td colspan="10">
                                        <div class="report">
                                            <p class="report-note">
                                                节点脚本用这里的地址与密钥上报流量，数值为字节增量。请在服务端妥善保管，泄露后请编辑节点以轮换。
                                            </p>

                                            <p class="report-scheme">
                                                <span class="label">订阅链接</span>
                                                <span class="data">{{ node.link_scheme ? `${node.link_scheme}://` : '未配置' }}</span>
                                                <span :class="protocolBadge(node.protocol)" class="protocol-badge">
                                                    {{ protocolLabel(node.protocol) }}
                                                </span>
                                            </p>

                                            <p class="cap-report" :class="{ 'cap-over': node.over_cap }">
                                                流量：{{ capUsedLabel(node) }} / <template v-if="capLimited(node)">上限
                                                {{ capLimitLabel(node) }}（{{ capPercent(node) }}%）</template><template v-else>不限量</template>
                                            </p>

                                            <p class="lat-report">
                                                延迟：<span class="data" :class="latencyState(node).cls">{{ latencyReport(node) }}</span>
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

                                            <!-- 伪装目标只对 REALITY 节点有意义：探测结果 + 换钥入口。 -->
                                            <div v-if="node.protocol === 'vless-reality'" class="reality-probe">
                                                <div class="probe-head">
                                                    <span class="label">伪装目标</span>
                                                    <code class="data probe-dest">{{ node.reality_dest || '未配置' }}</code>
                                                    <span :class="destState(node).cls">{{ destState(node).label }}</span>
                                                    <span class="probe-when">
                                                        {{ formatTime(node.reality_checked_at) || '从未检测' }}
                                                    </span>
                                                    <button
                                                        type="button"
                                                        class="btn btn-quiet btn-sm"
                                                        :disabled="realityCheckId === node.id"
                                                        @click="checkReality(node)"
                                                    >
                                                        {{ realityCheckId === node.id ? '检测中…' : '立即检测' }}
                                                    </button>
                                                    <button
                                                        type="button"
                                                        class="btn btn-quiet btn-sm"
                                                        :disabled="realityBusyId === node.id"
                                                        @click="rotateReality(node)"
                                                    >
                                                        {{ realityBusyId === node.id ? '生成中…' : '重新生成密钥' }}
                                                    </button>
                                                </div>

                                                <p v-if="node.reality_dest_detail" class="probe-detail">
                                                    {{ node.reality_dest_detail }}
                                                </p>

                                                <p class="hint">
                                                    探测由节点脚本定期回传，异常多半是目标站不可达或证书不匹配。
                                                    换钥后公钥与 Short ID 一起变化，客户端需要重新导入订阅。
                                                </p>
                                            </div>

                                            <pre class="report-snippet"><code>{{ `curl -X POST "${node.report_url}" \\
  -H "Authorization: Bearer ${node.report_token}" \\
  -H "Content-Type: application/json" \\
  -d '{"users":[{"uuid":"原账户UUID","upload":1048576,"download":8388608}]}'` }}</code></pre>
                                        </div>
                                    </td>
                                </tr>
                            </template>

                            <tr v-if="nodes.length === 0">
                                <td colspan="10" class="empty">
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

/* 订阅链接方案：只显示 ss:// / vless:// 这类前缀，完整链接由订阅接口生成。 */
.report-scheme {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    flex-wrap: wrap;
    margin: 0;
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

/* -------------------------- REALITY 伪装目标 ------------------------ */
.reality-probe {
    display: flex;
    flex-direction: column;
    gap: 0.4rem;
    padding-top: 0.85rem;
    border-top: 1px dashed var(--line);
}

.probe-head {
    display: flex;
    align-items: center;
    gap: 0.55rem;
    flex-wrap: wrap;
}

.probe-dest {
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

.probe-when {
    font-size: 0.6875rem;
    color: var(--color-faint);
    white-space: nowrap;
}

.probe-detail {
    margin: 0;
    max-width: 64ch;
    font-size: 0.75rem;
    line-height: 1.6;
    color: var(--color-muted);
    overflow-wrap: anywhere;
}

/* 全局徽章只有 signal / warn / danger 三种语气，这里补一个“异常”的 scoped 变体。 */
.dest-bad {
    color: var(--color-danger);
    border-color: rgba(255, 107, 107, 0.35);
    background: rgba(255, 107, 107, 0.1);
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
    justify-content: flex-end;
    gap: 0.75rem;
    flex-wrap: wrap;
}

/* 一键安装的协议下拉：挤在按钮左边，所以比表单里的 select 窄一些。 */
.quick-install {
    display: flex;
    align-items: center;
    gap: 0.45rem;
}

.quick-select {
    width: auto;
    min-width: 9.5rem;
    padding: 0.45rem 0.6rem;
    font-size: 0.8125rem;
}

/* 三种协议各用一个徽章色：REALITY 借全局 flare，WebSocket 走冷色区分。 */
.badge-ws {
    color: var(--color-sky);
    border-color: rgba(111, 182, 255, 0.35);
    background: rgba(111, 182, 255, 0.08);
}

.protocol-badge {
    margin-left: 0.35rem;
    font-family: var(--font-mono);
    letter-spacing: 0;
    vertical-align: 1px;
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
    line-height: 1.6;
    color: var(--color-faint);
}

/* REALITY 的公钥/short id 跨满整行，读起来像一段配置而不是输入框。 */
.field-wide {
    grid-column: 1 / -1;
}

.key-row {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    flex-wrap: wrap;
    margin-bottom: 0.35rem;
}

.key-name {
    min-width: 4.5rem;
}

.key-value {
    flex: 1;
    min-width: 12rem;
    padding: 0.35rem 0.6rem;
    border: 1px solid var(--line);
    border-radius: 7px;
    background: var(--color-ink-950);
    font-size: 0.75rem;
    color: var(--color-paper);
    overflow-wrap: anywhere;
    user-select: all;
}

.key-value.is-empty {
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

/* 流量上限：数字在上、进度条在下；超限时整格数字转红并补一枚徽章。 */
.cap-col {
    width: 13rem;
    min-width: 10.5rem;
}

.cap-cell {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 0.3rem;
}

.cap-line {
    font-size: 0.75rem;
    line-height: 1.4;
    color: var(--color-muted);
}

.cap-meter {
    align-self: stretch;
}

.cap-over .cap-line {
    color: var(--color-danger);
}

/* 全局徽章只有 signal / warn / danger，超限用 warn 的语气补一个 scoped 变体。 */
.cap-over-badge {
    color: var(--color-warn);
    border-color: rgba(245, 196, 81, 0.35);
    background: rgba(245, 196, 81, 0.08);
}

.cap-report {
    margin: 0;
    font-family: var(--font-mono);
    font-size: 0.75rem;
    color: var(--color-muted);
}

.cap-report.cap-over {
    color: var(--color-danger);
}

/* 延迟：数字按质量分三档，连不上走红，未测保持灰，读起来像仪表读数。 */
.lat-col {
    width: 7rem;
    min-width: 5.5rem;
    white-space: nowrap;
}

.lat-value {
    display: block;
}

.lat-when {
    display: block;
    font-size: 0.6875rem;
    color: var(--color-faint);
    white-space: nowrap;
}

.lat-fast {
    color: var(--color-paper);
}

.lat-mid {
    color: var(--color-warn);
}

.lat-slow {
    color: var(--color-danger);
}

.lat-none {
    color: var(--color-faint);
}

.lat-report {
    margin: 0;
    font-size: 0.75rem;
    line-height: 1.5;
    color: var(--color-muted);
}

.lat-report .data {
    font-size: 0.75rem;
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

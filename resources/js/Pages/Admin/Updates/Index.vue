<script setup>
import { computed, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    current: { type: String, default: '' },
    configured: { type: Boolean, default: false },
    manifest_url: { type: String, default: '' },
    default_source: { type: String, default: '' },
    check: {
        type: Object,
        default: () => ({
            configured: false,
            current: '',
            latest: null,
            available: false,
            manifest: null,
            error: null,
        }),
    },
    last_result: { type: Object, default: null },
    latest_backup: { type: String, default: null },
    maintenance: { type: Boolean, default: false },
});

const checking = ref(false);
const applying = ref(false);
const rollingBack = ref(false);

/* 更新站是独立部署的另一个站点，地址存在 settings 表里：换源不该要求登
   服务器改 .env 再 config:cache，所以这里直接可编辑。 */
const sourceForm = useForm({ manifest_url: props.manifest_url });

const saveSource = () => {
    sourceForm.post(route('admin.updates.source'), {
        preserveScroll: true,
        onSuccess: () => sourceForm.defaults(),
    });
};

/* 两个动作都是 POST + 回到本页，用 preserveScroll 避免操作完页面跳回顶部，
   日志在下方，跳走就看不见结果了。 */
const runCheck = () => {
    router.post(route('admin.updates.check'), {}, {
        preserveScroll: true,
        onStart: () => (checking.value = true),
        onFinish: () => (checking.value = false),
    });
};

const applyUpdate = () => {
    const target = props.check.latest ?? '最新版本';

    const message = [
        `确认更新到 ${target}？`,
        '',
        '更新会覆盖面板的程序文件，并执行数据库迁移。',
        '开始前会自动备份当前文件与数据库，出问题可以用备份回滚。',
        '过程中面板可能短暂不可用，请勿关闭本页。',
    ].join('\n');

    if (! confirm(message)) {
        return;
    }

    router.post(route('admin.updates.apply'), {}, {
        preserveScroll: true,
        onStart: () => (applying.value = true),
        onFinish: () => (applying.value = false),
    });
};

/* 备份可能还没生成过，空串也当“没有”，否则会显示一个空 chip。 */
const hasBackup = computed(
    () => typeof props.latest_backup === 'string' && props.latest_backup.trim() !== '',
);

/* 回滚只换代码：数据库迁移已经跑过，表和列都留着，所以在确认框里说清楚。 */
const rollback = () => {
    const message = [
        `确认回滚到 ${props.latest_backup}？`,
        '',
        '只回滚代码，不回退数据库；新版本加过的表和列会保留。',
        '回滚会覆盖当前程序文件，过程中面板可能短暂不可用，请勿关闭本页。',
    ].join('\n');

    if (! window.confirm(message)) {
        return;
    }

    router.post(route('admin.updates.rollback'), {}, {
        preserveScroll: true,
        onStart: () => (rollingBack.value = true),
        onFinish: () => (rollingBack.value = false),
    });
};

const statusBadge = computed(() => {
    if (! props.configured) {
        return { label: '未配置更新源', cls: 'badge-warn' };
    }

    if (props.check.error) {
        return { label: '检查失败', cls: 'badge-danger' };
    }

    if (props.check.available) {
        return { label: '有新版本', cls: 'badge-flare' };
    }

    return { label: '已是最新', cls: 'badge-signal' };
});

/* manifest 是后端透传的原始对象，只有 notes 是约定字段，其余按需展示。 */
const latestNotes = computed(() => {
    const notes = props.check.manifest?.notes;

    return typeof notes === 'string' && notes.trim() !== '' ? notes : null;
});

const logs = computed(() => props.last_result?.logs ?? []);
const errors = computed(() => props.last_result?.errors ?? []);

const formatTime = (value) => {
    if (! value) {
        return '';
    }

    const at = new Date(value);

    return Number.isNaN(at.getTime()) ? '' : at.toLocaleString('zh-CN');
};

const releasedLabel = computed(() => formatTime(props.check.manifest?.released_at));
</script>

<template>
    <AppLayout>
        <Head title="系统更新" />

        <div class="page">
            <!-- 更新中断会把站点停在维护模式：访客打不开，得先告诉管理员怎么恢复 -->
            <div v-if="maintenance" class="panel maintenance-banner" role="status">
                <p class="maintenance-title">站点正处于维护模式</p>
                <p class="maintenance-body">
                    访客现在打开站点会看到 503。如果上次更新中途中断，请在服务器上执行
                    <code class="banner-code">php artisan up</code>
                    恢复访问。
                </p>
            </div>

            <header class="page-head enter">
                <div>
                    <h1 class="page-title">系统更新</h1>
                    <p class="page-note">
                        比对更新源发布的清单，确认后覆盖程序文件并执行迁移。更新前会自动备份，失败时日志留在本页。
                    </p>
                </div>

                <div class="head-actions">
                    <span class="label">当前版本</span>
                    <span class="data mono current-version">{{ current }}</span>
                    <button
                        type="button"
                        class="btn btn-primary"
                        :disabled="checking || ! configured"
                        @click="runCheck"
                    >
                        {{ checking ? '检查中…' : '检查更新' }}
                    </button>
                </div>
            </header>

            <!-- --------------------------- 更新源 --------------------------- -->
            <section class="panel enter enter-2">
                <div class="panel-header">
                    <span class="panel-title">更新站地址</span>
                    <span class="badge" :class="configured ? 'badge-signal' : 'badge-warn'">
                        {{ configured ? '已配置' : '未配置' }}
                    </span>
                </div>

                <form class="panel-body source-body" @submit.prevent="saveSource">
                    <div class="field">
                        <label for="update-source" class="field-label">清单地址</label>
                        <input
                            id="update-source"
                            v-model="sourceForm.manifest_url"
                            type="url"
                            class="input mono-input"
                            placeholder="https://updates.example.com/api/latest.json"
                            spellcheck="false"
                            :aria-invalid="!!sourceForm.errors.manifest_url"
                        />
                        <p class="hint">
                            填独立部署的更新站清单地址（形如
                            <code class="code-inline">https://…/api/latest.json</code>）。
                            留空保存即可清除。
                            <template v-if="default_source">
                                未在后台填过时使用 <code class="code-inline">.env</code> 的
                                <code class="code-inline">PANEL_UPDATE_MANIFEST</code>：{{ default_source }}
                            </template>
                        </p>
                        <p v-if="sourceForm.errors.manifest_url" class="field-error">
                            {{ sourceForm.errors.manifest_url }}
                        </p>
                    </div>

                    <div class="form-foot">
                        <button type="submit" class="btn btn-primary" :disabled="sourceForm.processing">
                            {{ sourceForm.processing ? '保存中…' : '保存地址' }}
                        </button>
                    </div>
                </form>
            </section>

            <!-- --------------------------- 状态区 --------------------------- -->
            <section class="panel enter enter-2">
                <div class="panel-header">
                    <span class="panel-title">更新状态</span>
                    <span class="badge" :class="statusBadge.cls">{{ statusBadge.label }}</span>
                </div>

                <div class="panel-body status-body">
                    <dl class="facts">
                        <div class="fact">
                            <dt class="label">更新源</dt>
                            <dd class="data mono fact-value">{{ manifest_url || '未设置' }}</dd>
                        </div>
                        <div class="fact">
                            <dt class="label">当前版本</dt>
                            <dd class="data mono fact-value">{{ check.current || current }}</dd>
                        </div>
                        <div v-if="check.latest" class="fact">
                            <dt class="label">最新版本</dt>
                            <dd class="data mono fact-value is-flare">{{ check.latest }}</dd>
                        </div>
                        <div v-if="releasedLabel" class="fact">
                            <dt class="label">发布时间</dt>
                            <dd class="data mono fact-value">{{ releasedLabel }}</dd>
                        </div>
                    </dl>

                    <!-- 检查失败：错误信息原样给出，不翻译，方便对照上游返回 -->
                    <p v-if="check.error" class="alert alert-danger">
                        <span class="alert-title">检查更新失败</span>
                        <span class="alert-body">{{ check.error }}</span>
                    </p>

                    <template v-else-if="check.available">
                        <div class="update-block">
                            <div class="update-head">
                                <p class="update-version data mono">{{ check.latest }}</p>
                                <span class="badge badge-flare">可更新</span>
                            </div>

                            <div class="notes">
                                <p class="label">更新说明</p>
                                <p v-if="latestNotes" class="notes-body">{{ latestNotes }}</p>
                                <p v-else class="notes-body notes-empty">清单里没有写更新说明。</p>
                            </div>

                            <div class="update-actions">
                                <button
                                    type="button"
                                    class="btn btn-primary"
                                    :disabled="applying"
                                    @click="applyUpdate"
                                >
                                    {{ applying ? '更新中…' : '立即更新' }}
                                </button>
                                <span class="hint">
                                    会覆盖程序文件并执行迁移，开始前自动备份。
                                </span>
                            </div>
                        </div>
                    </template>

                    <!-- 没配置更新源时并没有真的比对过，说“已是最新”会误导 -->
                    <p v-else-if="! configured" class="status-idle">
                        未配置更新源，尚未检查过版本。
                    </p>

                    <p v-else class="status-ok">
                        <span class="dot status-dot" />
                        已是最新版本，当前运行的 {{ current }} 就是更新源上的最新发布。
                    </p>
                </div>
            </section>

            <!-- ---------------------------- 回滚 ---------------------------- -->
            <section class="panel enter enter-2">
                <div class="panel-header">
                    <span class="panel-title">回滚</span>
                    <span class="badge" :class="hasBackup ? 'badge-warn' : 'badge'">
                        {{ hasBackup ? '有可用备份' : '暂无备份' }}
                    </span>
                </div>

                <div class="panel-body rollback-body">
                    <p class="rollback-note">
                        回滚会把程序文件还原成最近一次备份的样子，只回滚代码，不回退数据库。
                    </p>

                    <template v-if="hasBackup">
                        <div class="backup-row">
                            <span class="label">最近备份</span>
                            <code class="backup-chip">{{ latest_backup }}</code>
                        </div>

                        <div class="rollback-actions">
                            <button
                                type="button"
                                class="btn btn-danger"
                                :disabled="rollingBack"
                                @click="rollback"
                            >
                                {{ rollingBack ? '回滚中…' : '回滚到上一版' }}
                            </button>
                            <span class="hint">数据库不回退，新版本建过的表和列会保留。</span>
                        </div>
                    </template>

                    <p v-else class="rollback-empty">
                        还没有可用的备份（每次更新前都会自动生成一份）
                    </p>
                </div>
            </section>

            <!-- ------------------------ 上次执行结果 ------------------------ -->
            <section v-if="last_result" class="panel enter enter-3">
                <div class="panel-header">
                    <span class="panel-title">上次执行结果</span>
                    <span class="badge" :class="last_result.ok ? 'badge-signal' : 'badge-danger'">
                        {{ last_result.ok ? '更新成功' : '更新失败' }}
                    </span>
                </div>

                <div class="panel-body result-body">
                    <pre
                        v-if="logs.length"
                        class="log"
                        :class="last_result.ok ? 'log-ok' : 'log-fail'"
                    ><code>{{ logs.join('\n') }}</code></pre>
                    <p v-else class="result-empty">这次执行没有输出日志。</p>

                    <div v-if="errors.length" class="result-errors">
                        <p class="label">错误</p>
                        <ul class="error-list">
                            <li v-for="(error, index) in errors" :key="index" class="error-line">{{ error }}</li>
                        </ul>
                    </div>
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
    max-width: 58ch;
    font-size: 0.875rem;
    line-height: 1.6;
    color: var(--color-muted);
}

.head-actions {
    display: flex;
    align-items: center;
    gap: 0.75rem;
}

.current-version {
    padding: 0.3rem 0.55rem;
    border: 1px solid var(--line);
    border-radius: 7px;
    background: var(--color-ink-900);
    color: var(--color-paper);
}

.code-inline {
    font-family: var(--font-mono);
    font-size: 0.8125rem;
    padding: 0.1rem 0.35rem;
    border: 1px solid var(--line);
    border-radius: 5px;
    background: var(--color-ink-950);
    color: var(--color-paper);
    white-space: nowrap;
}

/* --------------------------- 维护模式提示 --------------------------- */
.maintenance-banner {
    display: flex;
    flex-direction: column;
    gap: 0.35rem;
    padding: 0.9rem 1.05rem;
    border-color: rgba(245, 196, 81, 0.35);
    border-left: 2px solid var(--color-warn);
    border-radius: 0 var(--radius-panel) var(--radius-panel) 0;
    background: rgba(245, 196, 81, 0.08);
}

.maintenance-title {
    margin: 0;
    font-family: var(--font-display);
    font-size: 0.9375rem;
    font-weight: 600;
    letter-spacing: -0.01em;
    color: var(--color-warn);
}

.maintenance-body {
    margin: 0;
    max-width: 72ch;
    font-size: 0.8125rem;
    line-height: 1.7;
    color: var(--color-muted);
}

.banner-code {
    font-family: var(--font-mono);
    font-size: 0.75rem;
    padding: 0.08rem 0.35rem;
    border: 1px solid rgba(245, 196, 81, 0.3);
    border-radius: 5px;
    background: var(--color-ink-950);
    color: var(--color-warn);
    white-space: nowrap;
}

/* ----------------------------- 更新源 ------------------------------ */
.source-body {
    display: flex;
    flex-direction: column;
    gap: 0.9rem;
}

.form-foot {
    display: flex;
    gap: 0.6rem;
    padding-top: 0.9rem;
    border-top: 1px solid var(--line);
}

/* ----------------------------- 状态区 ------------------------------ */
.status-body {
    display: flex;
    flex-direction: column;
    gap: 1.15rem;
}

.facts {
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
    margin: 0;
}

.fact {
    display: flex;
    align-items: baseline;
    gap: 0.9rem;
    flex-wrap: wrap;
}

.fact dt {
    min-width: 4.5rem;
}

.fact-value {
    margin: 0;
    min-width: 12rem;
    color: var(--color-paper);
    overflow-wrap: anywhere;
}

.is-flare {
    color: var(--color-flare);
}

.alert {
    display: flex;
    flex-direction: column;
    gap: 0.25rem;
    margin: 0;
    padding: 0.75rem 0.9rem;
    border: 1px solid rgba(255, 107, 107, 0.35);
    border-left: 2px solid var(--color-danger);
    border-radius: 0 9px 9px 0;
    background: rgba(255, 107, 107, 0.07);
}

.alert-title {
    font-size: 0.8125rem;
    font-weight: 600;
    color: var(--color-danger);
}

.alert-body {
    font-family: var(--font-mono);
    font-size: 0.75rem;
    line-height: 1.65;
    color: var(--color-danger);
    overflow-wrap: anywhere;
    white-space: pre-wrap;
}

.update-block {
    display: flex;
    flex-direction: column;
    gap: 1rem;
    padding-top: 1.1rem;
    border-top: 1px solid var(--line);
}

.update-head {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    flex-wrap: wrap;
}

/* 版本号是数据不是标题，所以保留等宽字体，只放大字号 */
.update-version {
    margin: 0;
    font-family: var(--font-mono);
    font-size: 1.5rem;
    font-weight: 500;
    letter-spacing: -0.02em;
    color: var(--color-flare);
}

.notes {
    display: flex;
    flex-direction: column;
    gap: 0.45rem;
}

/* 说明来自 manifest 的多行文本，换行是作者意图，不能被折行吃掉。 */
.notes-body {
    margin: 0;
    max-width: 66ch;
    font-size: 0.875rem;
    line-height: 1.75;
    color: var(--color-muted);
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.notes-empty {
    color: var(--color-faint);
}

.update-actions {
    display: flex;
    align-items: center;
    gap: 0.75rem;
    flex-wrap: wrap;
}

.hint {
    font-size: 0.75rem;
    color: var(--color-faint);
}

.status-ok {
    display: flex;
    align-items: center;
    gap: 0.5rem;
    margin: 0;
    padding-top: 1.1rem;
    border-top: 1px solid var(--line);
    font-size: 0.875rem;
    color: var(--color-signal);
}

.status-dot {
    color: var(--color-signal);
}

.status-idle {
    margin: 0;
    padding-top: 1.1rem;
    border-top: 1px solid var(--line);
    font-size: 0.875rem;
    color: var(--color-faint);
}

/* ----------------------------- 回滚 -------------------------------- */
.rollback-body {
    display: flex;
    flex-direction: column;
    gap: 0.9rem;
}

.rollback-note {
    margin: 0;
    max-width: 66ch;
    font-size: 0.875rem;
    line-height: 1.7;
    color: var(--color-muted);
}

.backup-row {
    display: flex;
    align-items: baseline;
    gap: 0.9rem;
    flex-wrap: wrap;
}

.backup-chip {
    padding: 0.28rem 0.55rem;
    border: 1px solid var(--line-strong);
    border-radius: 7px;
    background: var(--color-ink-950);
    font-family: var(--font-mono);
    font-size: 0.75rem;
    color: var(--color-paper);
    overflow-wrap: anywhere;
}

.rollback-actions {
    display: flex;
    align-items: center;
    gap: 0.75rem;
    flex-wrap: wrap;
    padding-top: 0.9rem;
    border-top: 1px solid var(--line);
}

.rollback-empty {
    margin: 0;
    padding-top: 0.9rem;
    border-top: 1px solid var(--line);
    font-size: 0.875rem;
    color: var(--color-faint);
}

/* --------------------------- 执行结果 ------------------------------ */
.result-body {
    display: flex;
    flex-direction: column;
    gap: 0.9rem;
}

.log {
    margin: 0;
    max-height: 24rem;
    padding: 0.85rem 0.95rem;
    border: 1px solid var(--line);
    border-radius: 9px;
    background: var(--color-ink-950);
    font-family: var(--font-mono, ui-monospace, monospace);
    font-size: 0.75rem;
    line-height: 1.7;
    overflow: auto;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.log-ok {
    color: var(--color-muted);
}

.log-fail {
    color: var(--color-danger);
    border-color: rgba(255, 107, 107, 0.3);
}

.result-empty {
    margin: 0;
    font-size: 0.875rem;
    color: var(--color-faint);
}

.result-errors {
    display: flex;
    flex-direction: column;
    gap: 0.4rem;
}

.error-list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 0.35rem;
}

.error-line {
    padding: 0.5rem 0.75rem;
    border: 1px solid rgba(255, 107, 107, 0.3);
    border-left: 2px solid var(--color-danger);
    border-radius: 0 8px 8px 0;
    background: rgba(255, 107, 107, 0.07);
    font-family: var(--font-mono, ui-monospace, monospace);
    font-size: 0.75rem;
    line-height: 1.6;
    color: var(--color-danger);
    overflow-wrap: anywhere;
    white-space: pre-wrap;
}

@media (max-width: 720px) {
    .page-head {
        align-items: flex-start;
    }

    .head-actions {
        flex-wrap: wrap;
    }

    .fact {
        flex-direction: column;
        align-items: flex-start;
        gap: 0.2rem;
    }
}
</style>

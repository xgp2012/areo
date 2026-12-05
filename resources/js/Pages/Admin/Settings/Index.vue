<script setup>
import { computed, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import BrandMark from '@/Components/BrandMark.vue';

const props = defineProps({
    settings: {
        type: Object,
        default: () => ({
            site_name: '',
            site_tagline: '',
            support_email: '',
            theme_preset: 'console',
            brand_icon_url: '',
        }),
    },
    presets: { type: Array, default: () => [] },
});

/* 后端没传全时页面也要能渲染：缺字段一律回落到空串 / 默认配色。 */
const initial = {
    site_name: props.settings?.site_name ?? '',
    site_tagline: props.settings?.site_tagline ?? '',
    support_email: props.settings?.support_email ?? '',
    theme_preset: props.settings?.theme_preset || 'console',
    brand_icon_url: props.settings?.brand_icon_url ?? '',
};

/* 站点信息与配色风格共用这一份表单，所以只有一个保存按钮。 */
const form = useForm({
    site_name: initial.site_name,
    site_tagline: initial.site_tagline,
    support_email: initial.support_email,
    theme_preset: initial.theme_preset,
});

const save = () => {
    form.post(route('admin.settings.update'), { preserveScroll: true });
};

const brandIconUrl = computed(() => props.settings?.brand_icon_url ?? '');
const hasIcon = computed(() => brandIconUrl.value !== '');

const currentPresetLabel = computed(
    () => props.presets.find((preset) => preset.key === form.theme_preset)?.label ?? '',
);

/* 图标是独立的上传表单：文件走 multipart，和文字字段分开提交才不会互相拖累。 */
const iconForm = useForm({ icon: null });
const iconInput = ref(null);

const pickIcon = (event) => {
    iconForm.icon = event.target.files?.[0] ?? null;
    iconForm.clearErrors('icon');
};

const uploadIcon = () => {
    if (! iconForm.icon) {
        return;
    }

    iconForm.post(route('admin.settings.icon'), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            iconForm.reset();

            if (iconInput.value) {
                iconInput.value.value = '';
            }
        },
    });
};

const restoreIcon = () => {
    router.delete(route('admin.settings.icon.destroy'), { preserveScroll: true });
};
</script>

<template>
    <AppLayout>
        <Head title="站点设置" />

        <div class="page">
            <header class="page-head enter">
                <div>
                    <h1 class="page-title">站点设置</h1>
                    <p class="page-note">
                        站点名称、标语与客服邮箱会出现在登录页、邮件和页脚；配色风格决定控制台的主色调与强调色。
                    </p>
                </div>

                <div class="head-actions">
                    <span class="label">当前配色</span>
                    <span class="badge badge-flare">{{ currentPresetLabel || form.theme_preset }}</span>
                </div>
            </header>

            <!-- --------------------- 站点信息 + 配色 ---------------------- -->
            <form class="settings-form" @submit.prevent="save">
                <section class="panel enter enter-2">
                    <div class="panel-header">
                        <span class="panel-title">站点信息</span>
                        <span class="badge">展示用</span>
                    </div>

                    <div class="panel-body form-body">
                        <div class="field">
                            <label for="site-name" class="field-label">站点名称</label>
                            <input
                                id="site-name"
                                v-model="form.site_name"
                                type="text"
                                class="input"
                                maxlength="40"
                                required
                                placeholder="Aero Panel"
                                :aria-invalid="!!form.errors.site_name"
                            />
                            <p v-if="form.errors.site_name" class="field-error">{{ form.errors.site_name }}</p>
                        </div>

                        <div class="field">
                            <label for="site-tagline" class="field-label">标语</label>
                            <input
                                id="site-tagline"
                                v-model="form.site_tagline"
                                type="text"
                                class="input"
                                maxlength="80"
                                placeholder="留空则不显示标语"
                                :aria-invalid="!!form.errors.site_tagline"
                            />
                            <p v-if="form.errors.site_tagline" class="field-error">{{ form.errors.site_tagline }}</p>
                        </div>

                        <div class="field">
                            <label for="support-email" class="field-label">客服邮箱</label>
                            <input
                                id="support-email"
                                v-model="form.support_email"
                                type="email"
                                class="input mono-input"
                                placeholder="support@example.com"
                                spellcheck="false"
                                :aria-invalid="!!form.errors.support_email"
                            />
                            <p class="hint">工单与付款问题会引导用户发到这个地址，留空则不显示联系方式。</p>
                            <p v-if="form.errors.support_email" class="field-error">
                                {{ form.errors.support_email }}
                            </p>
                        </div>
                    </div>
                </section>

                <section class="panel enter enter-2">
                    <div class="panel-header">
                        <span class="panel-title">配色风格</span>
                        <span class="label">{{ presets.length }} 套预设</span>
                    </div>

                    <div class="panel-body">
                        <div v-if="presets.length" class="presets">
                            <label
                                v-for="preset in presets"
                                :key="preset.key"
                                class="preset"
                                :class="{ 'is-active': form.theme_preset === preset.key }"
                            >
                                <input
                                    v-model="form.theme_preset"
                                    type="radio"
                                    name="theme_preset"
                                    :value="preset.key"
                                    class="preset-input"
                                />

                                <span class="preset-body">
                                    <span class="preset-label">{{ preset.label }}</span>
                                    <span class="preset-key data">{{ preset.key }}</span>
                                    <span class="swatches" aria-hidden="true">
                                        <span class="swatch" :style="{ background: preset.flare }" />
                                        <span class="swatch" :style="{ background: preset.signal }" />
                                    </span>
                                </span>
                            </label>
                        </div>

                        <p v-else class="hint">没有可用的配色方案。</p>

                        <p v-if="form.errors.theme_preset" class="field-error">{{ form.errors.theme_preset }}</p>
                    </div>
                </section>

                <div class="form-foot panel-flat">
                    <p class="hint">两个面板一起保存。</p>
                    <button type="submit" class="btn btn-primary" :disabled="form.processing">
                        {{ form.processing ? '保存中…' : '保存设置' }}
                    </button>
                </div>
            </form>

            <!-- --------------------------- 站点图标 ------------------------ -->
            <section class="panel enter enter-3">
                <div class="panel-header">
                    <span class="panel-title">站点图标</span>
                    <span class="badge" :class="hasIcon ? 'badge-signal' : 'badge'">
                        {{ hasIcon ? '自定义图标' : '默认图标' }}
                    </span>
                </div>

                <div class="panel-body icon-body">
                    <div class="icon-row">
                        <div class="icon-preview">
                            <img
                                v-if="hasIcon"
                                :src="brandIconUrl"
                                alt="站点图标"
                                class="icon-img"
                            />
                            <BrandMark v-else :size="40" />
                        </div>

                        <div class="icon-text">
                            <p class="icon-title">
                                {{ hasIcon ? '当前使用自定义图标' : '正在使用内置图标' }}
                            </p>
                            <p class="hint">
                                <template v-if="hasIcon">
                                    图标会用在导航栏、登录页与浏览器标签上。上传新图会直接覆盖。
                                </template>
                                <template v-else>
                                    还没有上传图标，导航栏显示的是内置的机翼标记。上传一张方形图片即可替换。
                                </template>
                            </p>
                        </div>
                    </div>

                    <form class="icon-form" @submit.prevent="uploadIcon">
                        <div class="field icon-field">
                            <label for="brand-icon" class="field-label">上传新图标</label>
                            <input
                                id="brand-icon"
                                ref="iconInput"
                                type="file"
                                class="input file-input"
                                accept="image/png,image/jpeg,image/webp,image/x-icon"
                                :aria-invalid="!!iconForm.errors.icon"
                                @change="pickIcon"
                            />
                            <p class="hint">支持 PNG / JPG / WEBP / ICO，最大 512 KB，建议正方形。</p>
                            <p v-if="iconForm.errors.icon" class="field-error">{{ iconForm.errors.icon }}</p>
                        </div>

                        <div class="icon-actions">
                            <button
                                type="submit"
                                class="btn btn-primary"
                                :disabled="iconForm.processing || ! iconForm.icon"
                            >
                                {{ iconForm.processing ? '上传中…' : '上传图标' }}
                            </button>
                            <button
                                v-if="hasIcon"
                                type="button"
                                class="btn btn-ghost"
                                @click="restoreIcon"
                            >
                                恢复默认图标
                            </button>
                        </div>
                    </form>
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
    max-width: 56rem;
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
    gap: 0.6rem;
}

/* ----------------------------- 表单 ------------------------------- */
.settings-form {
    display: flex;
    flex-direction: column;
    gap: 1.25rem;
}

.form-body {
    display: flex;
    flex-direction: column;
    gap: 1.05rem;
}

.field {
    display: flex;
    flex-direction: column;
    min-width: 0;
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

.form-foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    flex-wrap: wrap;
    padding: 0.75rem 1rem;
}

.form-foot .hint {
    margin: 0;
}

/* --------------------------- 配色卡片 ------------------------------ */
.presets {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr));
    gap: 0.75rem;
}

.preset {
    position: relative;
    display: block;
    padding: 0.85rem 0.9rem;
    border: 1px solid var(--line-strong);
    border-radius: 10px;
    background: var(--color-ink-950);
    cursor: pointer;
    transition: border-color 140ms ease, background-color 140ms ease, box-shadow 140ms ease;
}

.preset:hover {
    border-color: var(--color-ink-600);
    background: var(--color-ink-900);
}

.preset.is-active {
    border-color: var(--color-flare);
    /* 跟着配色预设走：写死 console 的橙色会在其它主题下串色。 */
    background: color-mix(in srgb, var(--color-flare) 7%, transparent);
    box-shadow: inset 0 0 0 1px color-mix(in srgb, var(--color-flare) 28%, transparent);
}

.preset-input {
    position: absolute;
    width: 1px;
    height: 1px;
    margin: 0;
    opacity: 0;
    pointer-events: none;
}

.preset-input:focus-visible + .preset-body {
    outline: 2px solid var(--color-flare);
    outline-offset: 4px;
    border-radius: 4px;
}

.preset-body {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 0.3rem 0.5rem;
}

.preset-label {
    font-size: 0.875rem;
    font-weight: 550;
    color: var(--color-paper);
}

.preset.is-active .preset-label {
    color: var(--color-flare);
}

.preset-key {
    font-size: 0.625rem;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    color: var(--color-faint);
}

.swatches {
    display: inline-flex;
    gap: 0.25rem;
    margin-left: auto;
}

.swatch {
    width: 0.85rem;
    height: 0.85rem;
    border-radius: 4px;
    border: 1px solid rgba(0, 0, 0, 0.35);
    box-shadow: inset 0 0 0 1px rgba(255, 255, 255, 0.08);
}

/* ---------------------------- 站点图标 ----------------------------- */
.icon-body {
    display: flex;
    flex-direction: column;
    gap: 1.1rem;
}

.icon-row {
    display: flex;
    align-items: center;
    gap: 1rem;
}

.icon-preview {
    display: grid;
    place-items: center;
    width: 4.5rem;
    height: 4.5rem;
    flex-shrink: 0;
    border: 1px solid var(--line-strong);
    border-radius: 12px;
    background: var(--color-ink-950);
    overflow: hidden;
}

.icon-img {
    width: 100%;
    height: 100%;
    object-fit: contain;
}

.icon-text {
    min-width: 0;
}

.icon-title {
    margin: 0;
    font-size: 0.875rem;
    font-weight: 550;
    color: var(--color-paper);
}

.icon-form {
    display: flex;
    flex-direction: column;
    gap: 0.9rem;
    padding-top: 1rem;
    border-top: 1px solid var(--line);
}

.icon-field {
    max-width: 30rem;
}

.file-input {
    padding: 0.4rem 0.5rem;
    font-size: 0.8125rem;
    color: var(--color-muted);
}

.file-input::file-selector-button {
    margin-right: 0.6rem;
    padding: 0.3rem 0.65rem;
    border: 1px solid var(--line-strong);
    border-radius: 7px;
    background: var(--color-ink-800);
    color: var(--color-paper);
    font: inherit;
    font-size: 0.8125rem;
    cursor: pointer;
}

.icon-actions {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    flex-wrap: wrap;
}

@media (max-width: 640px) {
    .presets {
        grid-template-columns: minmax(0, 1fr);
    }

    .icon-row {
        align-items: flex-start;
    }
}
</style>

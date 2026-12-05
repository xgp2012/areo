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
            referral_percent: 0,
            theme_preset: 'console',
            brand_icon_url: '',
        }),
    },
    presets: { type: Array, default: () => [] },
    mail: {
        type: Object,
        default: () => ({
            host: '',
            port: 587,
            username: '',
            password_set: false,
            encryption: 'tls',
            from_address: '',
            from_name: '',
            verification_required: false,
            configured: false,
        }),
    },
});

/* 后端没传全时页面也要能渲染：缺字段一律回落到空串 / 默认配色。 */
const initial = {
    site_name: props.settings?.site_name ?? '',
    site_tagline: props.settings?.site_tagline ?? '',
    support_email: props.settings?.support_email ?? '',
    /* 0 是"关闭返现"的合法值，所以只能用 ??，不能用 ||。 */
    referral_percent: props.settings?.referral_percent ?? 0,
    theme_preset: props.settings?.theme_preset || 'console',
    brand_icon_url: props.settings?.brand_icon_url ?? '',
};

/* 站点信息与配色风格共用这一份表单，所以只有一个保存按钮。 */
const form = useForm({
    site_name: initial.site_name,
    site_tagline: initial.site_tagline,
    support_email: initial.support_email,
    referral_percent: initial.referral_percent,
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

/* 邮件是第三份独立表单：密码从不下发到页面，留空提交表示"保持原值"。 */
const mailForm = useForm({
    mail_host: props.mail?.host ?? '',
    mail_port: props.mail?.port ?? 587,
    mail_username: props.mail?.username ?? '',
    mail_password: '',
    mail_encryption: props.mail?.encryption || 'tls',
    mail_from_address: props.mail?.from_address ?? '',
    mail_from_name: props.mail?.from_name ?? '',
    mail_verification_required: !! props.mail?.verification_required,
});

const saveMail = () => {
    mailForm.post(route('admin.settings.mail'), {
        preserveScroll: true,
        onSuccess: () => {
            /* 提交成功后清掉输入框：保存后它就不是"待提交的新密码"了。 */
            mailForm.mail_password = '';
        },
    });
};

/* 测试邮件不带任何字段，后端会发到当前登录管理员自己的地址。 */
const mailTestForm = useForm({});

const sendTestMail = () => {
    mailTestForm.post(route('admin.settings.mail.test'), { preserveScroll: true });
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

                        <div class="field">
                            <label for="referral-percent" class="field-label">邀请返现比例</label>
                            <input
                                id="referral-percent"
                                v-model="form.referral_percent"
                                type="number"
                                class="input percent-input"
                                min="0"
                                max="100"
                                step="0.1"
                                inputmode="decimal"
                                :aria-invalid="!!form.errors.referral_percent"
                            />
                            <p class="hint">
                                被邀请人每次付款成功后，邀请人获得订单金额的这个百分比，直接进余额；
                                <code class="mono">0</code> 表示关闭；上限 100。
                            </p>
                            <p v-if="form.errors.referral_percent" class="field-error">
                                {{ form.errors.referral_percent }}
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

            <!-- ---------------------------- 邮件 SMTP -------------------- -->
            <section class="panel enter enter-4">
                <div class="panel-header">
                    <span class="panel-title">邮件（SMTP）</span>
                    <span class="badge" :class="mail?.configured ? 'badge-signal' : ''">
                        {{ mail?.configured ? '已配置' : '未配置' }}
                    </span>
                </div>

                <div class="panel-body mail-body">
                    <p class="hint mail-note">
                        注册验证、密码重置这类系统邮件都走这台服务器。主机与发件地址都填好之后才会真正接管发信，
                        之前仍然沿用 <code class="mono">.env</code> 里的邮件配置。
                    </p>

                    <form class="mail-form" @submit.prevent="saveMail">
                        <div class="mail-row mail-row-host">
                            <div class="field">
                                <label for="mail-host" class="field-label">SMTP 主机</label>
                                <input
                                    id="mail-host"
                                    v-model="mailForm.mail_host"
                                    type="text"
                                    class="input mono-input"
                                    maxlength="120"
                                    required
                                    placeholder="smtp.example.com"
                                    spellcheck="false"
                                    :aria-invalid="!!mailForm.errors.mail_host"
                                />
                                <p v-if="mailForm.errors.mail_host" class="field-error">
                                    {{ mailForm.errors.mail_host }}
                                </p>
                            </div>

                            <div class="field">
                                <label for="mail-port" class="field-label">端口</label>
                                <input
                                    id="mail-port"
                                    v-model="mailForm.mail_port"
                                    type="number"
                                    class="input mono-input"
                                    min="1"
                                    max="65535"
                                    inputmode="numeric"
                                    required
                                    placeholder="587"
                                    :aria-invalid="!!mailForm.errors.mail_port"
                                />
                                <p v-if="mailForm.errors.mail_port" class="field-error">
                                    {{ mailForm.errors.mail_port }}
                                </p>
                            </div>
                        </div>

                        <div class="mail-row">
                            <div class="field">
                                <label for="mail-encryption" class="field-label">加密方式</label>
                                <select
                                    id="mail-encryption"
                                    v-model="mailForm.mail_encryption"
                                    class="select"
                                    :aria-invalid="!!mailForm.errors.mail_encryption"
                                >
                                    <option value="tls">STARTTLS（587）</option>
                                    <option value="ssl">SSL / 隐式 TLS（465）</option>
                                    <option value="none">不加密（25）</option>
                                </select>
                                <p class="hint">要和端口对上：587 配 STARTTLS，465 配 SSL，25 一般是不加密。</p>
                                <p v-if="mailForm.errors.mail_encryption" class="field-error">
                                    {{ mailForm.errors.mail_encryption }}
                                </p>
                            </div>

                            <div class="field">
                                <label for="mail-username" class="field-label">用户名</label>
                                <input
                                    id="mail-username"
                                    v-model="mailForm.mail_username"
                                    type="text"
                                    class="input mono-input"
                                    maxlength="190"
                                    placeholder="留空则匿名登录"
                                    spellcheck="false"
                                    autocomplete="off"
                                    :aria-invalid="!!mailForm.errors.mail_username"
                                />
                                <p class="hint">多数服务商要求填完整邮箱地址，少数只填前缀。</p>
                                <p v-if="mailForm.errors.mail_username" class="field-error">
                                    {{ mailForm.errors.mail_username }}
                                </p>
                            </div>
                        </div>

                        <div class="field">
                            <label for="mail-password" class="field-label">密码 / 授权码</label>
                            <input
                                id="mail-password"
                                v-model="mailForm.mail_password"
                                type="password"
                                class="input"
                                maxlength="190"
                                autocomplete="new-password"
                                :placeholder="mail?.password_set ? '已设置，留空则不修改' : '邮箱授权码或登录密码'"
                                :aria-invalid="!!mailForm.errors.mail_password"
                            />
                            <p class="hint">
                                <template v-if="mail?.password_set">
                                    已加密保存。留空表示不修改，只有填入新值才会覆盖。
                                </template>
                                <template v-else>
                                    邮箱授权码或登录密码，加密后保存，页面上不会回显。
                                </template>
                            </p>
                            <p v-if="mailForm.errors.mail_password" class="field-error">
                                {{ mailForm.errors.mail_password }}
                            </p>
                        </div>

                        <div class="mail-row">
                            <div class="field">
                                <label for="mail-from-address" class="field-label">发件地址</label>
                                <input
                                    id="mail-from-address"
                                    v-model="mailForm.mail_from_address"
                                    type="email"
                                    class="input mono-input"
                                    maxlength="190"
                                    required
                                    placeholder="noreply@example.com"
                                    spellcheck="false"
                                    :aria-invalid="!!mailForm.errors.mail_from_address"
                                />
                                <p class="hint">收件人看到的发件人。通常要和上面登录的邮箱一致，否则容易被退信。</p>
                                <p v-if="mailForm.errors.mail_from_address" class="field-error">
                                    {{ mailForm.errors.mail_from_address }}
                                </p>
                            </div>

                            <div class="field">
                                <label for="mail-from-name" class="field-label">发件人名称</label>
                                <input
                                    id="mail-from-name"
                                    v-model="mailForm.mail_from_name"
                                    type="text"
                                    class="input"
                                    maxlength="80"
                                    placeholder="留空则用站点名称"
                                    :aria-invalid="!!mailForm.errors.mail_from_name"
                                />
                                <p class="hint">显示在发件地址前面，留空时用站点名称。</p>
                                <p v-if="mailForm.errors.mail_from_name" class="field-error">
                                    {{ mailForm.errors.mail_from_name }}
                                </p>
                            </div>
                        </div>

                        <div class="field">
                            <label class="check">
                                <input
                                    v-model="mailForm.mail_verification_required"
                                    type="checkbox"
                                    class="check-input"
                                />
                                <span>注册需要邮箱验证</span>
                            </label>
                            <p class="hint">
                                开启后，新注册用户必须点开验证邮件里的链接才能登录，没验证的账号会被挡在门外。
                                只有在 SMTP 配置完成（主机与发件地址都填好）时才会生效，否则开关会被忽略。
                            </p>
                            <p v-if="mailForm.errors.mail_verification_required" class="field-error">
                                {{ mailForm.errors.mail_verification_required }}
                            </p>
                        </div>

                        <div class="mail-foot">
                            <p class="hint">改完记得先发一封测试邮件，端口或授权码填错只有真发信时才看得出来。</p>
                            <button type="submit" class="btn btn-primary" :disabled="mailForm.processing">
                                {{ mailForm.processing ? '保存中…' : '保存邮件设置' }}
                            </button>
                        </div>
                    </form>

                    <form class="mail-test" @submit.prevent="sendTestMail">
                        <div class="mail-test-text">
                            <p class="mail-test-title">发送测试邮件</p>
                            <p class="hint">
                                会给当前登录管理员自己的邮箱发一封短信，用来确认这台 SMTP 真的能发出去。
                                发送前请先保存设置。
                            </p>
                        </div>
                        <button
                            type="submit"
                            class="btn btn-ghost"
                            :disabled="mailTestForm.processing"
                        >
                            {{ mailTestForm.processing ? '发送中…' : '发送测试邮件' }}
                        </button>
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

/* 百分比就三位数，铺满整行反而不好读。 */
.percent-input {
    max-width: 9rem;
    font-variant-numeric: tabular-nums;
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

/* ----------------------------- 邮件 SMTP --------------------------- */
.mail-body {
    display: flex;
    flex-direction: column;
    gap: 1.1rem;
}

.mail-note {
    margin: 0;
    max-width: 62ch;
}

.mail-form {
    display: flex;
    flex-direction: column;
    gap: 1.05rem;
}

.mail-row {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(13rem, 1fr));
    gap: 1.05rem 1rem;
}

/* 主机名比端口长得多，给它两倍宽度，端口那格就不会空得离谱。 */
.mail-row-host {
    grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);
}

.mail-form .hint {
    max-width: 46ch;
}

.mail-foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    flex-wrap: wrap;
    padding-top: 0.9rem;
    border-top: 1px solid var(--line);
}

.mail-foot .hint {
    margin: 0;
    max-width: 48ch;
}

.check {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;
    font-size: 0.8125rem;
    font-weight: 550;
    color: var(--color-paper);
    cursor: pointer;
}

.check-input {
    width: 0.95rem;
    height: 0.95rem;
    accent-color: var(--color-flare);
}

/* 测试邮件是独立表单：放在面板底部，不和"保存"混在一次提交里。 */
.mail-test {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
    flex-wrap: wrap;
    padding: 0.9rem 1rem;
    border: 1px solid var(--line);
    border-radius: 10px;
    background: var(--color-ink-900);
}

.mail-test-text {
    min-width: 0;
}

.mail-test-title {
    margin: 0;
    font-size: 0.8125rem;
    font-weight: 550;
    color: var(--color-paper);
}

.mail-test .hint {
    margin: 0.3rem 0 0;
    max-width: 52ch;
}

@media (max-width: 640px) {
    .presets {
        grid-template-columns: minmax(0, 1fr);
    }

    .icon-row {
        align-items: flex-start;
    }

    .mail-row,
    .mail-row-host {
        grid-template-columns: minmax(0, 1fr);
    }
}
</style>

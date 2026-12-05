<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

defineProps({
    size: { type: Number, default: 26 },
});

/*
 * 站点图标由后台「站点设置」上传。这里读共享 props，而不是让每个调用点传参：
 * 品牌标出现在营销页、控制台、登录页和后台侧栏，逐个传一定会漏掉某个。
 * 没上传时回落到内置的 SVG 航线标。
 */
const page = usePage();
const icon = computed(() => page.props.app?.icon || null);
</script>

<template>
    <span class="mark" :class="{ 'is-image': icon }" :style="{ '--size': size + 'px' }" aria-hidden="true">
        <img v-if="icon" :src="icon" alt="" />
        <svg v-else viewBox="0 0 32 32" fill="none" xmlns="http://www.w3.org/2000/svg">
            <path d="M3 21.5 15.4 4.5c.5-.7 1.6-.5 1.8.3l2.3 9.4 8.5 3.3c.9.3.9 1.6 0 1.9l-9.3 3.2-4.6 6.2c-.5.7-1.6.5-1.8-.3L10.6 18 4.3 22.9c-.8.6-1.9-.4-1.3-1.4Z" fill="currentColor" />
            <path d="M12.5 15.6 25 8.2" stroke="#071215" stroke-width="1.5" stroke-linecap="round" />
        </svg>
    </span>
</template>

<style scoped>
.mark {
    display: inline-flex;
    width: var(--size);
    height: var(--size);
    color: var(--color-flare);
    flex-shrink: 0;
}

.mark svg {
    width: 100%;
    height: 100%;
}

.mark.is-image {
    border-radius: 22%;
    overflow: hidden;
    background: var(--color-ink-800);
}

.mark img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
}
</style>

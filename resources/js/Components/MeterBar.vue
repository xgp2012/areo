<script setup>
import { computed } from 'vue';

const props = defineProps({
    value: { type: Number, default: 0 },
    tone: { type: String, default: 'signal' }, // signal | warn | danger | flare
    showLabel: { type: Boolean, default: false },
    label: { type: String, default: '' },
});

const clamped = computed(() => Math.min(100, Math.max(0, Number(props.value) || 0)));

const toneClass = computed(() => {
    if (props.tone === 'auto') {
        if (clamped.value >= 90) return 'meter meter-danger';
        if (clamped.value >= 70) return 'meter meter-warn';
        return 'meter';
    }

    return `meter meter-${props.tone}`;
});
</script>

<template>
    <div class="meter-wrap">
        <div
            :class="toneClass"
            role="progressbar"
            :aria-valuenow="clamped"
            aria-valuemin="0"
            aria-valuemax="100"
            :aria-label="label || '使用量'"
        >
            <span :style="{ width: clamped + '%' }" />
        </div>
        <span v-if="showLabel" class="meter-label">{{ clamped }}%</span>
    </div>
</template>

<style scoped>
.meter-wrap {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    width: 100%;
}

.meter-wrap > .meter {
    flex: 1;
}

.meter-label {
    font-family: var(--font-mono);
    font-size: 0.75rem;
    color: var(--color-muted);
    min-width: 3.2ch;
    text-align: right;
}
</style>

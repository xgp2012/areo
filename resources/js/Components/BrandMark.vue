<script setup>
defineProps({
    size: { type: Number, default: 26 },
});
</script>

<template>
    <span class="mark" :style="{ '--size': size + 'px' }" aria-hidden="true">
        <svg viewBox="0 0 32 32" fill="none" xmlns="http://www.w3.org/2000/svg">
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
</style>

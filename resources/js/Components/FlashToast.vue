<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

const page = usePage();

const flash = computed(() => page.props.flash ?? {});
</script>

<template>
    <div class="toast-stack" aria-live="polite" aria-atomic="true">
        <div v-if="flash.success" :key="flash.success" class="toast toast-ok">
            <span class="dot" />
            <p>{{ flash.success }}</p>
        </div>
        <div v-if="flash.error" :key="flash.error" class="toast toast-bad">
            <span class="dot" />
            <p>{{ flash.error }}</p>
        </div>
    </div>
</template>

<style scoped>
.toast-stack {
    position: fixed;
    bottom: 1.25rem;
    left: 50%;
    transform: translateX(-50%);
    z-index: 60;
    display: flex;
    flex-direction: column;
    gap: 0.5rem;
    width: min(30rem, calc(100vw - 2rem));
    pointer-events: none;
}

.toast {
    display: flex;
    align-items: flex-start;
    gap: 0.6rem;
    padding: 0.7rem 0.9rem;
    border-radius: 10px;
    font-size: 0.875rem;
    border: 1px solid var(--line-strong);
    background: var(--color-ink-800);
    box-shadow: 0 12px 32px rgba(0, 0, 0, 0.45);
    animation: pop 260ms cubic-bezier(0.22, 1, 0.36, 1) both;
}

.toast p {
    margin: 0;
}

.toast .dot {
    margin-top: 0.45rem;
}

.toast-ok {
    border-color: rgba(55, 214, 168, 0.35);
    color: var(--color-paper);
}

.toast-ok .dot {
    color: var(--color-signal);
}

.toast-bad {
    border-color: rgba(255, 107, 107, 0.35);
}

.toast-bad .dot {
    color: var(--color-danger);
}

@keyframes pop {
    from {
        opacity: 0;
        transform: translateY(8px);
    }
}
</style>

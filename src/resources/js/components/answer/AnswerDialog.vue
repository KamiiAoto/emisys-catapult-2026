<script setup>
// 開いた付箋と「使い方」の、共通の窓。外を押す・Esc・× で閉じる
import { onMounted, ref, useId } from 'vue';

defineProps({
    title: { type: String, required: true },
});
const emit = defineEmits(['before-close', 'close']);

const el = ref(null);
const titleEl = ref(null);
const titleId = useId();

function close() {
    if (el.value?.open) {
        emit('before-close');
        el.value.close();
    }
}
defineExpose({ close });

function closeOutside(event) {
    if (event.target !== el.value) {
        return;
    }
    const box = el.value.getBoundingClientRect();
    if (event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom) {
        close();
    }
}

onMounted(() => {
    el.value.showModal();
    titleEl.value.focus({ preventScroll: true });
});
</script>

<template>
    <dialog
        ref="el"
        :aria-labelledby="titleId"
        @cancel="emit('before-close')"
        @close="emit('close')"
        @click="closeOutside"
    >
        <button
            type="button"
            class="shut"
            aria-label="閉じる"
            @click="close"
        >
            ×
        </button>
        <h2
            :id="titleId"
            ref="titleEl"
            tabindex="-1"
        >
            {{ title }}
        </h2>
        <slot />
    </dialog>
</template>

<style scoped>
dialog {
    width: min(35rem, calc(100vw - 24px));
    max-height: calc(100dvh - 24px);
    margin: auto;
    padding: 44px 32px 28px;
    overflow: auto;
    overscroll-behavior: contain;
    color: var(--ink);
    box-shadow: 0 40px 50px -20px #000a;
}

dialog::backdrop {
    background: #14211fb3;
}

h2 {
    font-size: 1.375rem;
    font-weight: 900;
    line-height: 1.5;
    white-space: pre-line;
    overflow-wrap: anywhere;
}

h2:focus-visible {
    outline: 0;
}

.shut {
    position: absolute;
    inset: 0 0 auto auto;
    width: 48px;
    height: 48px;
    font-size: 1.75rem;
    line-height: 1;
}

@media (max-width: 860px) {
    dialog {
        padding: 44px 20px 22px;
    }
}
</style>

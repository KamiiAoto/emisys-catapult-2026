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

// outside：窓の外を押して閉じるときの、押した場所
function close(outside = null) {
    if (el.value?.open) {
        emit('before-close', outside);
        el.value.close();
    }
}
defineExpose({ close: () => close() });

// 開いた直後は、続けて押した 2 回目を受け付けない（付箋を 2 回押して開いたとき、窓の外や × に当たる）。キーで押したとき（detail が 0）は別。
// 開いてからキーを押していれば、その後に押したのは続けて押した 2 回目ではないので、すぐに受け付ける
const DOUBLE_MS = 500;
let shownAt = performance.now();
function onKeydown() {
    shownAt = -Infinity;
}
const isDoublePress = (event) => Boolean(event.detail) && performance.now() - shownAt < DOUBLE_MS;

function shut(event, outside) {
    if (!isDoublePress(event)) {
        close(outside);
    }
}

function isOutside(event) {
    if (event.target !== el.value) {
        return false;
    }
    const box = el.value.getBoundingClientRect();
    return event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom;
}

// 押し始めも外だったときだけ閉じる（欄の文字をなぞって選び、窓の外で離したときは閉じない）
let pressedOutside = false;
function closeOutside(event) {
    if (pressedOutside && isOutside(event)) {
        shut(event, { x: event.clientX, y: event.clientY });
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
        @cancel="emit('before-close', null)"
        @close="emit('close')"
        @pointerdown="pressedOutside = isOutside($event)"
        @click="closeOutside"
        @keydown.capture="onKeydown"
    >
        <button
            type="button"
            class="shut"
            aria-label="閉じる"
            @click="shut($event)"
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
    background: rgb(30 30 28 / 0.7);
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

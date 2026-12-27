<script setup>
// 束の上のテープ。押すと、そのまま束の名前を書ける。つかむと、束ごと動く
import { nextTick, ref } from 'vue';

const props = defineProps({
    groupId: { type: String, required: true },
    name: { type: String, required: true },
});
const emit = defineEmits(['rename']);

const buttonEl = ref(null);
const inputEl = ref(null);
const writing = ref(false);

async function write() {
    writing.value = true;
    await nextTick();
    inputEl.value.focus();
    inputEl.value.select();
}

// byKey：キーで書き終えた（続けてキーで動けるように、選んでいる所を残す）
function finish(keep, byKey = false) {
    if (!writing.value || !inputEl.value) {
        return;
    }
    const name = inputEl.value.value.trim();
    writing.value = false;
    if (keep) {
        emit('rename', name, byKey);
    }
}

// Enter で書き終え、Esc で元の名前に戻す。変換しているあいだの Enter・Esc は、変換のキー
async function onKeydown(event) {
    if (event.isComposing || !['Enter', 'Escape'].includes(event.key)) {
        return;
    }
    event.preventDefault();
    event.stopPropagation();
    finish(event.key === 'Enter', true);
    await nextTick();
    buttonEl.value?.focus({ preventScroll: true });
}
</script>

<template>
    <input
        v-if="writing"
        ref="inputEl"
        class="tape"
        type="text"
        maxlength="20"
        autocomplete="off"
        aria-label="束の名前"
        placeholder="名前"
        :value="props.name"
        @keydown="onKeydown"
        @blur="finish(true)"
    >
    <button
        v-else
        ref="buttonEl"
        type="button"
        class="tape"
        :class="{ empty: !name }"
        :aria-label="`束の名前 ${name}`"
        :data-grab="`group:${groupId}`"
        :data-tape="groupId"
        @click="write"
    >
        {{ name || '名前' }}
    </button>
</template>

<style scoped>
.tape {
    position: relative;
    z-index: 1;
    display: block;
    width: 100%;
    height: var(--tape);
    padding: 4px 14px;
    overflow: hidden;
    background: #fff;
    box-shadow: 0 2px 4px rgb(30 30 28 / 0.33);
    font: var(--hand);
    text-align: start;
    text-overflow: ellipsis;
    white-space: nowrap;
}

button.tape {
    scroll-margin: 110px 0 24px;
}

.empty,
.tape::placeholder {
    color: var(--color-gray-600);
    opacity: 1;
}
</style>

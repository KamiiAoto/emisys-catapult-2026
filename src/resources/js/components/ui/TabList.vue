<script setup>
// 画面の中を切り替えるタブ。中身（role="tabpanel"）は使う側で出し分ける。
// 例：
//   <TabList v-model="tab" name="kari" label="仮置きの中身" :tabs="[{ key: 'question', label: '質問' }, { key: 'history', label: '履歴', count: 3 }]" />
//   <div id="kari-panel-question" role="tabpanel" aria-labelledby="kari-tab-question">…</div>
// 左右の矢印・Home・End でも切り替えられる
import { nextTick, ref } from 'vue';

const props = defineProps({
    modelValue: { type: String, required: true },
    name: { type: String, required: true },
    label: { type: String, required: true },
    tabs: { type: Array, required: true },
});
const emit = defineEmits(['update:modelValue']);

const root = ref(null);

async function onKeydown(event) {
    const keys = props.tabs.map((tab) => tab.key);
    const at = keys.indexOf(props.modelValue);
    const to = { ArrowRight: at + 1, ArrowLeft: at - 1, Home: 0, End: keys.length - 1 }[event.key];
    // Alt+←（ブラウザの「戻る」）などは、そのまま通す
    if (to === undefined || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
        return;
    }
    event.preventDefault();
    const next = (to + keys.length) % keys.length;
    emit('update:modelValue', keys[next]);
    await nextTick();
    root.value.querySelectorAll('[role="tab"]')[next]?.focus();
}
</script>

<template>
    <div
        ref="root"
        role="tablist"
        :aria-label="label"
        class="flex overflow-x-auto overflow-y-hidden border-b border-gray-200 px-1 sm:px-2"
        @keydown="onKeydown"
    >
        <button
            v-for="tab in tabs"
            :id="`${name}-tab-${tab.key}`"
            :key="tab.key"
            type="button"
            role="tab"
            :aria-selected="tab.key === modelValue"
            :aria-controls="`${name}-panel-${tab.key}`"
            :tabindex="tab.key === modelValue ? 0 : -1"
            class="flex min-h-11 shrink-0 items-center gap-1.5 whitespace-nowrap border-b-2 px-3 text-sm font-medium focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-blue-600"
            :class="tab.key === modelValue ? 'border-primary text-gray-900' : 'border-transparent text-gray-500 hover:text-gray-900'"
            @click="emit('update:modelValue', tab.key)"
        >
            {{ tab.label }}
            <span
                v-if="tab.count"
                class="rounded-full bg-gray-100 px-1.5 text-xs tabular-nums text-gray-600"
            >{{ tab.count }}</span>
        </button>
    </div>
</template>

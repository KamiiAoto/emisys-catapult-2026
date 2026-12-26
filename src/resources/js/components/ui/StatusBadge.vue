<script setup>
// 状態のバッジ。言葉と色は constants/status.js から取る。
// 例：<StatusBadge kind="kari" value="answered" />  →「回答済み・未修正」
//     <StatusBadge kind="warning" value="marker_removed" />
// 表に無い値が来たときは、値をそのまま灰色で出す（値が増えても画面が壊れないように）。
import { computed } from 'vue';
import { STATUS_KINDS } from '../../constants/status';

const props = defineProps({
    kind: {
        type: String,
        required: true,
        validator: (v) => v in STATUS_KINDS,
    },
    value: { type: String, required: true },
});

const TONES = {
    gray: 'bg-gray-100 text-gray-800',
    blue: 'bg-blue-100 text-blue-800',
    amber: 'bg-amber-100 text-amber-900',
    green: 'bg-green-100 text-green-800',
    red: 'bg-red-100 text-red-800',
};

const item = computed(() => STATUS_KINDS[props.kind][props.value] ?? { label: props.value, tone: 'gray' });
</script>

<template>
    <span
        class="inline-flex items-center whitespace-nowrap rounded px-2 py-0.75 text-xs font-medium"
        :class="TONES[item.tone]"
    >
        {{ item.label }}
    </span>
</template>

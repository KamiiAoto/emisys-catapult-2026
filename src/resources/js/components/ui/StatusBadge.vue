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
    gray: 'bg-gray-100 text-gray-800 ring-gray-300',
    blue: 'bg-blue-50 text-blue-800 ring-blue-300',
    amber: 'bg-amber-50 text-amber-900 ring-amber-300',
    green: 'bg-green-50 text-green-800 ring-green-300',
    red: 'bg-red-50 text-red-800 ring-red-300',
};

const item = computed(() => STATUS_KINDS[props.kind][props.value] ?? { label: props.value, tone: 'gray' });
</script>

<template>
    <span
        class="inline-flex items-center whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset"
        :class="TONES[item.tone]"
    >
        {{ item.label }}
    </span>
</template>

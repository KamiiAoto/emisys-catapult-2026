<script setup>
// ⓘ のボタン。押すと、短い説明を吹き出しで出す（スマホでも開ける。もう一度押す・ほかの所を押す・Esc で閉じる）。
// 毎回読む必要は無いが、知りたい人がいる説明に使う。読まないと困る物は、ここに隠さず画面にそのまま書く。
// 例：<InfoTip label="AI に送る内容">仮置きの説明と、目印の下のコード 1 行だけを送ります。</InfoTip>
import { ref, useId } from 'vue';
import UiIcon from './UiIcon.vue';

defineProps({
    // 何の説明か（読み上げと、ボタンの名前に使う）
    label: { type: String, required: true },
});

const id = useId();
const button = ref(null);
const bubble = ref(null);

// ボタンのすぐ下に出す。画面の端からはみ出す時は、内側に寄せる
function place(event) {
    if (event.newState !== 'open') {
        return;
    }
    const rect = button.value.getBoundingClientRect();
    const left = Math.min(rect.left - 8, document.documentElement.clientWidth - bubble.value.offsetWidth - 12);
    bubble.value.style.left = `${Math.max(12, left) + window.scrollX}px`;
    bubble.value.style.top = `${rect.bottom + 6 + window.scrollY}px`;
}
</script>

<template>
    <button
        ref="button"
        type="button"
        :popovertarget="id"
        :aria-label="`${label}の説明`"
        class="-m-1.5 inline-flex shrink-0 items-center rounded-full p-1.5 text-gray-500 hover:text-gray-900 focus-visible:outline-2 focus-visible:outline-blue-600"
    >
        <UiIcon name="info" />
    </button>
    <span
        :id="id"
        ref="bubble"
        popover="auto"
        class="absolute inset-auto m-0 max-w-72 rounded-md bg-gray-900 px-3 py-2 text-left text-sm font-normal leading-relaxed text-white shadow-lg"
        @toggle="place"
    ><slot /></span>
</template>

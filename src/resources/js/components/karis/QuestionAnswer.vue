<script setup>
// お客様の回答の中身（選んだ選択肢・自由記述・回答した人と日時）。質問詳細（F5）と仮置き詳細（F4）の両方で使う。
// answer は、質問の API（7-5）の answer をそのまま渡す。書かれていない物は出さない（選択肢か自由記述のどちらかは必ずある＝8-2）
import { formatDateTime } from '../../utils/datetime';

defineProps({
    answer: { type: Object, required: true },
    // 選択肢の並びに ✓ が付いている画面では true（同じ答えを 2 回書かない）
    optionMarked: { type: Boolean, default: false },
});
</script>

<template>
    <div class="space-y-1.5">
        <p
            v-if="answer.option_label && !optionMarked"
            class="text-lg font-semibold leading-snug"
        >
            {{ answer.option_label }}. {{ answer.option_body }}
        </p>
        <p
            v-if="answer.body"
            class="whitespace-pre-line"
        >
            {{ answer.body }}
        </p>
        <p class="text-sm text-gray-600">
            {{ [answer.respondent_name, formatDateTime(answer.created_at)].filter(Boolean).join('・') }}
        </p>
    </div>
</template>

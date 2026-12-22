<script setup>
// お客様の回答の中身（選んだ選択肢・自由記述・回答した人）。質問詳細（F5）と仮置き詳細（F4）の両方で使う。
// answer は、質問の API（7-5）の answer をそのまま渡す。
defineProps({
    answer: { type: Object, required: true },
});
</script>

<template>
    <dl class="grid gap-x-4 gap-y-2 text-sm sm:grid-cols-[10rem_1fr]">
        <dt class="text-gray-500">
            選んだ選択肢
        </dt>
        <dd>
            {{ answer.option_label ? `${answer.option_label}. ${answer.option_body}` : '選んでいません' }}
        </dd>
        <dt class="text-gray-500">
            自由記述
        </dt>
        <dd class="whitespace-pre-line">
            {{ answer.body || '書いていません' }}
        </dd>
        <dt class="text-gray-500">
            回答した人
        </dt>
        <dd>{{ answer.respondent_name || '名前の記入なし' }}</dd>
    </dl>
</template>

<script setup>
// 質問詳細（F5 #18・API 仕様 7-5・7-6）。送った質問1つの状況を追う画面。
// - 出すもの：送った日・回答の期限・回答が来た日・質問文・選択肢・回答（選んだ選択肢と自由記述）・開発者のメモ
// - 質問は1往復で終わる（2026-12-07 の決定）ので、やりとりの履歴は出さない。
//   同じ仮置きのほかの質問へは、仮置き詳細（F4）から移る
// - 下書き（draft）を直す・送るのは仮置き詳細（F4）。この画面でできるのは、送った質問の取り下げ（7-6）だけ
import { computed, onUnmounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { api } from '../api/client';
import QuestionAnswer from '../components/karis/QuestionAnswer.vue';
import BackLink from '../components/ui/BackLink.vue';
import BaseButton from '../components/ui/BaseButton.vue';
import StatusBadge from '../components/ui/StatusBadge.vue';
import { useApiGet } from '../composables/useApiGet';
import { formatDateTime, isOlderThanDays } from '../utils/datetime';

const route = useRoute();
// 別の質問へ移ると、新しい質問が返るまで data は null（useApiGet）＝前の質問を出したまま取り下げられることはない
const { data, error, loading, startPut } = useApiGet(() => `/api/questions/${route.params.question}`);
const question = computed(() => data.value?.data ?? null);

const errorText = computed(() => {
    if (!error.value) {
        return '';
    }
    if (error.value.status === 404) {
        return 'この質問は見つかりません。';
    }
    if (error.value.status === 403) {
        return 'この質問は見られません（このプロジェクトのメンバーではありません）。';
    }
    return `読み込めませんでした：${error.value.message}`;
});

// 「終わり」（closed）は、回答が来たか・取り下げたかを answer で見分ける（API 仕様 2章）
const closedReason = computed(() => {
    if (question.value?.status !== 'closed') {
        return '';
    }
    return question.value.answer ? '回答あり' : '取り下げ';
});

// 送った質問の回答の期限が過ぎたか。過ぎると、お客様はリンクを開いても回答できない（8-1 の expired）。
// 状態は「回答待ち」のまま変わらないので、画面で知らせる。
// 開いたまま期限を過ぎたときも出すように、質問が変わったときのほかに、1 分ごとにも確かめる
const expired = ref(false);
function checkExpired() {
    expired.value = question.value?.status === 'sent' && isOlderThanDays(question.value.answer_url_expires_at, 0);
}
watch(question, checkExpired, { immediate: true });
const expiredTimer = setInterval(checkExpired, 60 * 1000);
onUnmounted(() => clearInterval(expiredTimer));

// 回答がまだ無いときに、回答の欄に出す文
const noAnswerText = computed(() => {
    const q = question.value;
    if (!q || q.answer) {
        return '';
    }
    if (q.status === 'draft') {
        return 'まだ送っていません。';
    }
    if (q.status === 'sent') {
        return expired.value
            ? '期限までに回答はありませんでした。お客様は、このリンクからはもう回答できません。'
            : 'まだ回答はありません。';
    }
    return '回答の前に取り下げました。';
});

const chosenLabel = computed(() => question.value?.answer?.option_label ?? '');

// 取り下げる（7-6）。送った質問（sent）だけ。取り下げると、回答用のリンクは使えなくなる
const closing = ref(false);
const closeError = ref('');
async function closeQuestion() {
    const ok = window.confirm(
        'この質問を取り下げますか？\nお客様は回答できなくなり、仮置きは「未質問」に戻ります。',
    );
    if (!ok) {
        return;
    }
    // 取り下げの返事が返る前に別の質問へ移ったら、その返事で今の画面を書き換えない（PR #74 のレビュー）
    const questionId = question.value.id;
    closing.value = true;
    closeError.value = '';
    try {
        const put = startPut();
        const res = await api.post(`/api/questions/${questionId}/close`);
        if (question.value?.id === questionId) {
            put(res);
        }
    } catch (e) {
        if (question.value?.id === questionId) {
            closeError.value =
                e.status === 409
                    ? '取り下げられませんでした。もう回答が来たか、取り下げ済みです。画面を読み直してください。'
                    : `取り下げられませんでした：${e.message}`;
        }
    } finally {
        if (question.value?.id === questionId) {
            closing.value = false;
        }
    }
}

// 別の質問へ移ったら、前の質問の取り下げの表示を消す
watch(() => route.params.question, () => {
    closing.value = false;
    closeError.value = '';
});
</script>

<template>
    <section class="space-y-6">
        <p
            v-if="loading && !question"
            class="text-sm text-gray-500"
        >
            読み込んでいます…
        </p>
        <p
            v-else-if="error"
            class="text-sm text-red-700"
            role="alert"
        >
            {{ errorText }}
        </p>

        <template v-else-if="question">
            <BackLink :to="{ name: 'karis.show', params: { kari: question.kari.id } }">
                仮置き {{ question.kari.code }} に戻る
            </BackLink>

            <header class="flex flex-wrap items-center gap-3">
                <h1 class="text-2xl font-semibold">
                    質問
                </h1>
                <StatusBadge
                    kind="question"
                    :value="question.status"
                />
                <span
                    v-if="closedReason"
                    class="text-sm text-gray-600"
                >
                    （{{ closedReason }}）
                </span>
                <BaseButton
                    v-if="question.status === 'sent'"
                    variant="danger"
                    class="ml-auto"
                    :loading="closing"
                    @click="closeQuestion"
                >
                    取り下げる
                </BaseButton>
            </header>
            <p
                v-if="closeError"
                class="text-sm text-red-700"
                role="alert"
            >
                {{ closeError }}
            </p>

            <div class="rounded bg-white p-4 ring-1 ring-gray-200">
                <p class="mb-1 text-xs text-gray-500">
                    仮置き
                </p>
                <p class="flex flex-wrap items-center gap-2">
                    <span class="font-mono font-semibold">{{ question.kari.code }}</span>
                    <StatusBadge
                        kind="kari"
                        :value="question.kari.status"
                    />
                </p>
                <p class="mt-1 text-sm text-gray-700">
                    {{ question.kari.description }}
                </p>
            </div>

            <p
                v-if="question.status === 'draft'"
                class="rounded bg-gray-100 px-4 py-3 text-sm text-gray-800"
            >
                下書きです。文を直す・お客様に送るのは、
                <RouterLink
                    :to="{ name: 'karis.show', params: { kari: question.kari.id } }"
                    class="text-blue-700 underline"
                >
                    仮置き詳細の画面
                </RouterLink>
                です。
            </p>

            <dl class="grid gap-4 rounded bg-white p-4 text-sm ring-1 ring-gray-200 sm:grid-cols-3">
                <div>
                    <dt class="text-xs text-gray-500">
                        送った日
                    </dt>
                    <dd class="mt-1">
                        <template v-if="question.sent_at">
                            {{ formatDateTime(question.sent_at) }}
                            <span class="text-gray-600">（{{ question.sent_by?.name }}）</span>
                        </template>
                        <template v-else>
                            まだ送っていません
                        </template>
                    </dd>
                </div>
                <div>
                    <dt class="text-xs text-gray-500">
                        回答の期限
                    </dt>
                    <dd class="mt-1">
                        {{ formatDateTime(question.answer_url_expires_at) }}
                        <span
                            v-if="expired"
                            class="ml-1 whitespace-nowrap rounded bg-amber-100 px-1.5 py-0.5 text-xs font-medium text-amber-900"
                        >
                            過ぎています
                        </span>
                    </dd>
                </div>
                <div>
                    <dt class="text-xs text-gray-500">
                        回答が来た日
                    </dt>
                    <dd class="mt-1">
                        {{ formatDateTime(question.answer?.created_at) }}
                    </dd>
                </div>
            </dl>

            <div class="space-y-4 rounded bg-white p-4 ring-1 ring-gray-200">
                <div>
                    <h2 class="text-base font-semibold">
                        {{ question.status === 'draft' ? 'お客様に送る文' : 'お客様に送った文' }}
                    </h2>
                    <p class="mt-2 whitespace-pre-line text-sm">
                        {{ question.body }}
                    </p>
                </div>
                <div>
                    <h3 class="text-sm font-semibold">
                        選択肢
                    </h3>
                    <ul
                        v-if="question.options.length"
                        class="mt-2 space-y-1 text-sm"
                    >
                        <li
                            v-for="option in question.options"
                            :key="option.id"
                            class="flex flex-wrap items-center gap-2 rounded px-2 py-1"
                            :class="option.label === chosenLabel ? 'bg-green-50 ring-1 ring-inset ring-green-300' : ''"
                        >
                            <span class="font-semibold">{{ option.label }}.</span>
                            <span>{{ option.body }}</span>
                            <span
                                v-if="option.label === chosenLabel"
                                class="text-xs font-medium text-green-800"
                            >
                                ✓ お客様が選んだ
                            </span>
                        </li>
                    </ul>
                    <p
                        v-else
                        class="mt-2 text-sm text-gray-600"
                    >
                        選択肢はありません（お客様は自由記述で答えます）。
                    </p>
                </div>
            </div>

            <div class="rounded bg-white p-4 ring-1 ring-gray-200">
                <h2 class="text-base font-semibold">
                    回答
                </h2>
                <p
                    v-if="noAnswerText"
                    class="mt-2 text-sm text-gray-600"
                >
                    {{ noAnswerText }}
                </p>
                <QuestionAnswer
                    v-else
                    class="mt-2"
                    :answer="question.answer"
                />
            </div>

            <div
                v-if="question.dev_note"
                class="rounded bg-white p-4 ring-1 ring-gray-200"
            >
                <h2 class="text-base font-semibold">
                    開発者のメモ
                </h2>
                <p class="text-xs text-gray-500">
                    お客様には見えません
                </p>
                <p class="mt-2 whitespace-pre-line text-sm">
                    {{ question.dev_note }}
                </p>
            </div>

            <details
                v-if="question.ai_body"
                class="rounded bg-white p-4 text-sm ring-1 ring-gray-200"
            >
                <summary class="cursor-pointer font-semibold">
                    AI の案と注意
                </summary>
                <p class="mt-3 text-xs text-gray-500">
                    AI が最初に作った文（お客様には見えません）
                </p>
                <p class="mt-1 whitespace-pre-line">
                    {{ question.ai_body }}
                </p>
                <template v-if="question.ai_warnings.length">
                    <p class="mt-3 text-xs text-gray-500">
                        AI が付けた注意
                    </p>
                    <ul class="mt-1 list-disc space-y-1 pl-5">
                        <li
                            v-for="warning in question.ai_warnings"
                            :key="warning"
                        >
                            {{ warning }}
                        </li>
                    </ul>
                </template>
            </details>

            <p class="text-xs text-gray-500">
                作った日：{{ formatDateTime(question.created_at) }}（{{ question.created_by?.name }}）
            </p>
        </template>
    </section>
</template>

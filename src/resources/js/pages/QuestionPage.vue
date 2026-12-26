<script setup>
// 質問詳細（F5 #18・API 仕様 7-5・7-6）。送った質問1つの状況を追う画面。
// - 左に、質問の文・選択肢・回答。右に、仮置き・回答ページに追加した日・回答の期限・開発者のメモ・AI からの注意
// - 回答待ちの間は、回答が来たかを数秒ごとに確かめ、届いたら画面に出す
// - 質問は1往復で終わる（2026-12-07 の決定）ので、やりとりの履歴は出さない。
//   同じ仮置きのほかの質問へは、仮置き詳細（F4）から移る
// - 下書き（draft）を直す・送るのは仮置き詳細（F4）。この画面でできるのは、送った質問の取り下げ（7-6）だけ
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { api } from '../api/client';
import QuestionAnswer from '../components/karis/QuestionAnswer.vue';
import BackLink from '../components/ui/BackLink.vue';
import BaseButton from '../components/ui/BaseButton.vue';
import StatusBadge from '../components/ui/StatusBadge.vue';
import UiIcon from '../components/ui/UiIcon.vue';
import { useAnswerCheck } from '../composables/useAnswerCheck';
import { useApiGet } from '../composables/useApiGet';
import { confirmDialog } from '../composables/useConfirm';
import { useExpired } from '../composables/useExpired';
import { questionStatus } from '../constants/status';
import { formatDateTime } from '../utils/datetime';
import { serverTrim } from '../utils/serverTrim';

const route = useRoute();
// 別の質問へ移ると、新しい質問が返るまで data は null（useApiGet）＝前の質問を出したまま取り下げられることはない
const { data, error, loading, reload, startPut } = useApiGet(() => `/api/questions/${route.params.question}`);
const question = computed(() => data.value?.data ?? null);

const errorText = computed(() => {
    if (!error.value) {
        return '';
    }
    if (error.value.status === 404) {
        return 'この質問は見つかりません。';
    }
    if (error.value.status === 403) {
        return 'このプロジェクトのメンバーだけが見られます。';
    }
    return `読み込めませんでした：${error.value.message}`;
});

// 終わった質問（closed）は、回答が来たか・取り下げたかで言葉を分ける（answer で見分ける＝API 仕様 2章）
const shownStatus = computed(() => questionStatus(question.value?.status, !!question.value?.answer));

// 送った質問の回答の期限が過ぎたか。過ぎると、お客様の回答ページに出なくなる（8-1）。
// 状態は「回答待ち」のまま変わらないので、画面で知らせる
const expired = useExpired(() => (question.value?.status === 'sent' ? question.value.answer_url_expires_at : null));

const chosenLabel = computed(() => question.value?.answer?.option_label ?? '');
// AI が最初に作った文は、直してから送ったときだけ出す
const aiBodyDiffers = computed(() => !!question.value?.ai_body && serverTrim(question.value.ai_body) !== serverTrim(question.value.body));

// 取り下げる（7-6）。送った質問（sent）だけ。取り下げると、お客様の回答ページから消える
const closing = ref(false);
const closeError = ref('');
async function closeQuestion() {
    const ok = await confirmDialog({
        title: 'この質問を取り下げますか？',
        text: 'お客様は回答できなくなり、仮置きは「未質問」に戻ります。',
        ok: '取り下げる',
        danger: true,
    });
    // 窓を出している間に回答が届いていたら、取り下げない（届いた回答は、もう画面に出ている）
    if (!ok || question.value?.status !== 'sent') {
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
                    ? '取り下げられませんでした。もう回答が来たか、取り下げ済みです。ページを再読み込みしてください。'
                    : `取り下げられませんでした：${e.message}`;
        }
    } finally {
        if (question.value?.id === questionId) {
            closing.value = false;
        }
    }
}

// 期限を過ぎると、下の確かめが止まる。タブが隠れている間やスリープの間に、回答と期限の両方が来ても
// 「回答がありませんでした」と出さないように、過ぎた時に 1 回だけ読み直す（開いた時にもう過ぎていた物は、読んだばかりなので読まない）
watch([() => question.value?.id, expired], ([id, now], [prevId]) => {
    if (now && id === prevId && !closing.value) {
        reload();
    }
});
// その読み直しに失敗したら、読めるまで 1 分ごとに試す（ほかのタブから戻った時は、すぐに）
useAnswerCheck(
    () => (expired.value && error.value && !closing.value ? `/api/questions/${question.value.id}` : ''),
    () => false, // つながったら、いつも読み直す
    reload,
    60 * 1000,
);

// 回答待ちの間は、回答が来たかを数秒ごとに確かめる。開いている間に届いたら、画面に知らせを出す
useAnswerCheck(
    () => (question.value?.status === 'sent' && !expired.value && !closing.value ? `/api/questions/${question.value.id}` : ''),
    (now) => now.status === 'sent',
    reload,
);
const answerArrived = ref(false);
watch(() => [question.value?.id, question.value?.status], ([id, now], [prevId, before]) => {
    answerArrived.value = id === prevId && before === 'sent' && now === 'closed' && !!question.value.answer;
    // 取り下げられなかった後に、回答や取り下げが画面に出たら、「ページを再読み込みしてください」は要らない
    if (now === 'closed') {
        closeError.value = '';
    }
});

// 別の質問へ移ったら、前の質問の取り下げの表示を消す
watch(() => route.params.question, () => {
    closing.value = false;
    closeError.value = '';
});
</script>


<template>
    <!-- 説明や質問に長い URL が入っても横にはみ出さず、日本語は文節で折る -->
    <section class="space-y-5 wrap-anywhere [word-break:auto-phrase]">
        <p
            v-if="loading && !question"
            class="text-sm text-gray-600"
        >
            読み込んでいます…
        </p>
        <p
            v-else-if="error && !question"
            class="text-sm text-red-700"
            role="alert"
        >
            {{ errorText }}
        </p>

        <template v-else-if="question">
            <BackLink :to="{ name: 'karis.show', params: { kari: question.kari.id } }">
                仮置き詳細
            </BackLink>

            <!-- 読み直しだけが失敗したとき。前に読んだ内容は出したままにする -->
            <p
                v-if="error"
                class="text-sm text-red-700"
                role="alert"
            >
                {{ errorText }} 前に読み込んだ内容を表示しています。
            </p>

            <header class="flex flex-wrap items-end justify-between gap-x-4 gap-y-3">
                <div>
                    <StatusBadge
                        kind="question"
                        :value="shownStatus"
                    />
                    <h1 class="mt-1.5 text-xl font-semibold leading-snug">
                        お客様への質問
                    </h1>
                </div>
                <BaseButton
                    v-if="question.status === 'sent'"
                    variant="secondary"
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

            <!-- この画面を開いている間に、回答が届いたとき -->
            <p
                v-if="answerArrived"
                class="flex items-center gap-2 rounded-md bg-green-50 px-4 py-3 text-sm font-medium text-green-900 ring-1 ring-green-300"
                role="status"
            >
                <UiIcon name="check" />
                お客様の回答が届きました
            </p>
            <p
                v-if="expired"
                class="flex gap-2 rounded-md bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-300"
                role="status"
            >
                <UiIcon
                    name="warning"
                    class="mt-0.5"
                />
                期限までに回答がありませんでした。取り下げると、もう一度質問を作れます。
            </p>

            <div class="grid items-start gap-x-6 gap-y-5 lg:grid-cols-[minmax(0,1fr)_20rem]">
                <div class="card min-w-0 space-y-4 p-4 sm:p-5">
                    <p class="whitespace-pre-line">
                        {{ question.body || '（未入力）' }}
                    </p>
                    <ul
                        v-if="question.options.length"
                        class="space-y-1 text-sm"
                        aria-label="選択肢"
                    >
                        <li
                            v-for="option in question.options"
                            :key="option.id"
                            class="flex items-center gap-2 rounded px-2 py-1.5"
                            :class="option.label === chosenLabel ? 'bg-green-50 font-medium ring-1 ring-inset ring-green-300' : ''"
                        >
                            <span class="w-4 shrink-0 text-gray-600">{{ option.label }}</span>
                            <span class="min-w-0">{{ option.body }}</span>
                            <span
                                v-if="option.label === chosenLabel"
                                class="inline-flex shrink-0 items-center gap-1 text-green-800"
                            >
                                <UiIcon name="check" />
                                <span class="sr-only">お客様が選んだ答え</span>
                            </span>
                        </li>
                    </ul>
                    <section
                        v-if="question.answer"
                        aria-labelledby="question-answer"
                        class="border-t border-gray-200 pt-4"
                    >
                        <h2
                            id="question-answer"
                            class="mb-1.5 text-sm font-semibold"
                        >
                            回答
                        </h2>
                        <QuestionAnswer
                            :answer="question.answer"
                            :option-marked="question.options.some((option) => option.label === chosenLabel)"
                        />
                    </section>
                </div>

                <div class="space-y-4 text-sm">
                    <dl class="space-y-4 [&_dt]:mb-1 [&_dt]:font-semibold">
                        <div>
                            <dt>仮置き</dt>
                            <dd>
                                <RouterLink
                                    :to="{ name: 'karis.show', params: { kari: question.kari.id } }"
                                    class="text-blue-700 hover:underline"
                                >
                                    {{ question.kari.description || '（説明なし）' }}
                                </RouterLink>
                                <p
                                    v-if="question.status === 'draft'"
                                    class="mt-1 text-gray-600"
                                >
                                    下書きは、仮置き詳細で直せます。
                                </p>
                            </dd>
                        </div>
                        <div>
                            <dt>{{ question.sent_at ? '追加' : '作成' }}</dt>
                            <dd>
                                {{ question.sent_at ? formatDateTime(question.sent_at) : formatDateTime(question.created_at) }}・{{ (question.sent_at ? question.sent_by : question.created_by)?.name }}
                            </dd>
                        </div>
                        <div v-if="question.status === 'sent'">
                            <dt>回答の期限</dt>
                            <dd>{{ formatDateTime(question.answer_url_expires_at) }}</dd>
                        </div>
                        <div v-if="question.dev_note">
                            <dt>開発者のメモ</dt>
                            <dd class="whitespace-pre-line">
                                {{ question.dev_note }}
                            </dd>
                        </div>
                        <div v-if="question.ai_warnings.length">
                            <dt>AI からの注意</dt>
                            <dd>
                                <p
                                    v-for="warning in question.ai_warnings"
                                    :key="warning"
                                >
                                    {{ warning }}
                                </p>
                            </dd>
                        </div>
                    </dl>
                    <details v-if="aiBodyDiffers">
                        <summary class="cursor-pointer text-gray-700">
                            AI が最初に作った文
                        </summary>
                        <p class="mt-1.5 whitespace-pre-line">
                            {{ question.ai_body }}
                        </p>
                    </details>
                </div>
            </div>
        </template>
    </section>
</template>

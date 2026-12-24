<script setup>
// お客様の回答フォーム（F6 #19・API 仕様 8章）。お客様はログインしないで、プロジェクトに 1 つのリンク（/answer/{token}）から開く。
// - 答えられる質問を 1 つずつ順に出す。答えたら、残りの質問へ進める（#231。付箋の形にするのは #233）
// - 出すもの：やさしい質問文・選択肢・自由記述の欄・名前の欄・回答の期限
//   仮置きの理由やほかの候補は出さない（AI が質問文と選択肢に入れてある＝2026-12-08 の決定）
// - 「その他」は選択肢にせず、自由記述の欄をいつも置く（PR #56 のコメント）
// - 選択肢か自由記述の、どちらか1つは要る（8-2）。1 つの質問に答えられるのは 1 回だけ
// - 無いリンク（404）と、答えられなくなった質問（410）は、理由（reason）ごとに文を出す
import { computed, onUnmounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { api } from '../api/client';
import BaseButton from '../components/ui/BaseButton.vue';
import { useApiGet } from '../composables/useApiGet';
import { formatDateTime } from '../utils/datetime';

const route = useRoute();
const answerPath = computed(() => `/api/answer/${route.params.token}`);
const { data, error, loading, reload } = useApiGet(answerPath);
const page = computed(() => data.value?.data ?? null);

// 今出している質問と、済んだ質問（答えた・答えられなくなった）の ID。
// 一覧は送った後と次へ進むときに読み直す（開いた後に届いた質問を出し、ほかの人が答えた質問を出さないため）。
// 読み直しても、今出している質問は変えない
const question = ref(null);
const doneIds = ref([]);
const others = computed(() => (page.value?.questions ?? [])
    .filter((q) => q.id !== question.value?.id && !doneIds.value.includes(q.id)));

// 答えられなくなった質問の見出しと文（8-2 の表）
const GONE_TEXTS = {
    expired: {
        title: '回答の期限が過ぎています',
        body: 'お手数ですが、質問を送った開発者にご連絡ください。',
    },
    answered: {
        title: 'この質問には、すでに回答をいただいています',
        body: 'ご回答ありがとうございました。内容を変えたいときは、開発者にご連絡ください。',
    },
    closed: {
        title: 'この質問は取り下げられました',
        body: '開発者が質問を取り下げたため、ご回答は要りません。',
    },
};

// 送ったときに 410 になったら、その理由で画面を切り替える
const sendGone = ref(null);

function goneTextOf(e) {
    if (!e) {
        return null;
    }
    if (e.status === 404) {
        return {
            title: 'このページは見つかりません',
            body: '届いたメールやメッセージのリンクを、もう一度お確かめください。',
        };
    }
    if (e.status === 410) {
        return GONE_TEXTS[e.body?.reason] ?? { title: 'このリンクは使えなくなりました', body: '質問を送った開発者にご連絡ください。' };
    }
    return {
        title: '読み込めませんでした',
        body: '時間をおいて、もう一度このページを開いてください。',
    };
}

// 読み直しだけが失敗したときは、前に読んだ中身を出したままにする
const goneText = computed(() => goneTextOf(sendGone.value ?? (page.value ? null : error.value)));

// 書いている間に使えなくなったとき（期限が過ぎた・取り下げられた・ほかの人が先に答えた）は、画面の入力を下に残して写せるようにする。
// 次の質問へ進んだ後も残す（kept）。
// 送った返事が届かずにもう一度押したとき（1 回目は受け付け済み）も 410 になるので、「送れていません」とは書かない
const unsent = computed(() => {
    if (!sendGone.value || (optionId.value === null && !body.value.trim())) {
        return null;
    }
    const option = question.value?.options.find((o) => o.id === optionId.value);
    return {
        id: question.value.id,
        question: question.value.body,
        option: option ? `${option.label}. ${option.body}` : '',
        body: body.value.trim(),
        name: name.value.trim(),
    };
});
const kept = ref([]);
const notes = computed(() => (unsent.value ? [unsent.value, ...kept.value] : kept.value));

// 入力
const optionId = ref(null);
const body = ref('');
const name = ref('');
const formError = ref('');
const fieldErrors = ref({});
const sending = ref(false);

// 選び直した・書き足したら、前に出した注意の文は消す
watch([optionId, body], () => {
    formError.value = '';
});

// 受け付けた内容（送れた後に出す）。8-2 の返事（サーバが保存した中身）から作る（PR #75 のレビュー）
const sent = ref(null);

function clearOption() {
    optionId.value = null;
}

function clearForm() {
    optionId.value = null;
    body.value = '';
    formError.value = '';
    fieldErrors.value = {};
    sent.value = null;
    sendGone.value = null;
    sending.value = false;
}

// 「次の質問へ」を続けて 2 回押したとき、2 回目が次の質問の選択肢に当たらないように、出した直後は押せなくする
const JUST_SHOWN_MS = 600;
const justShown = ref(false);
let justShownTimer = null;
onUnmounted(() => clearTimeout(justShownTimer));

// リンクを開いた回。待つ間に別のリンクへ移ったら（戻ってきたときも）、前の回の返事を画面に入れないため
let visit = 0;

function firstOpenQuestion() {
    return page.value?.questions.find((q) => !doneIds.value.includes(q.id)) ?? null;
}

// 次の質問へ進む。お名前は同じ人が続けて答えるので残す
async function next() {
    const mine = visit;
    await reload();
    if (visit !== mine) {
        return;
    }
    if (unsent.value) {
        kept.value.unshift(unsent.value);
    }
    clearForm();
    question.value = firstOpenQuestion();
    justShown.value = true;
    clearTimeout(justShownTimer);
    justShownTimer = setTimeout(() => {
        justShown.value = false;
    }, JUST_SHOWN_MS);
    window.scrollTo(0, 0);
}

// 別のリンクを開いたら、前のリンクの入力・送った結果を消す（同じ画面の部品のまま URL だけ変わることがある）
watch(() => route.params.token, () => {
    visit += 1;
    clearForm();
    name.value = '';
    question.value = null;
    doneIds.value = [];
    kept.value = [];
});

// リンクを開いて、はじめて一覧が届いたら、先頭の質問を出す
watch(page, (now, before) => {
    if (now && !before) {
        question.value = firstOpenQuestion();
    }
});

async function submit() {
    // 送っている間は、もう一度送らない（入力欄とボタンも押せなくしてある）
    if (sending.value) {
        return;
    }
    formError.value = '';
    fieldErrors.value = {};
    const text = body.value.trim();
    if (optionId.value === null && !text) {
        formError.value = '選択肢から選ぶか、下の欄に書いてください。';
        return;
    }
    const payload = {};
    if (optionId.value !== null) {
        payload.question_option_id = optionId.value;
    }
    if (text) {
        payload.body = text;
    }
    if (name.value.trim()) {
        payload.respondent_name = name.value.trim();
    }
    // 返事が返る前に別のリンクへ移ったら、その返事を今の画面に入れない
    const mine = visit;
    const id = question.value.id;
    sending.value = true;
    try {
        const res = await api.post(`${answerPath.value}/questions/${id}`, payload);
        if (visit !== mine) {
            return;
        }
        sent.value = {
            optionLabel: res.data.option_label,
            optionBody: res.data.option_body,
            body: res.data.body,
            name: res.data.respondent_name,
        };
        doneIds.value.push(id);
        reload();
        window.scrollTo(0, 0);
    } catch (e) {
        if (visit !== mine) {
            return;
        }
        if (e.status === 410 || e.status === 404) {
            sendGone.value = e;
            if (e.status === 410) {
                doneIds.value.push(id);
                reload();
            }
            window.scrollTo(0, 0);
        } else if (e.status === 422) {
            fieldErrors.value = e.body?.errors ?? {};
            formError.value = '入力を確かめてください。';
        } else {
            formError.value = '送れませんでした。時間をおいて、もう一度「回答を送る」を押してください。';
        }
    } finally {
        if (visit === mine) {
            sending.value = false;
        }
    }
}

const inputClass = 'mt-1 block w-full rounded border-0 px-3 py-2 ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600';
</script>

<template>
    <section class="space-y-6">
        <p
            v-if="loading && !page"
            class="text-sm text-gray-500"
        >
            読み込んでいます…
        </p>

        <template v-else-if="goneText">
            <div
                class="space-y-2 rounded bg-white p-6 ring-1 ring-gray-200"
                role="alert"
            >
                <h1 class="text-xl font-semibold">
                    {{ goneText.title }}
                </h1>
                <p class="text-gray-700">
                    {{ goneText.body }}
                </p>
            </div>
            <BaseButton
                v-if="sendGone?.status === 410 && others.length"
                :loading="loading"
                @click="next"
            >
                次の質問へ（残り {{ others.length }} 件）
            </BaseButton>
        </template>

        <div
            v-else-if="sent"
            class="space-y-4 rounded bg-white p-6 ring-1 ring-gray-200"
            role="status"
        >
            <h1 class="text-xl font-semibold">
                ご回答ありがとうございました
            </h1>
            <p class="text-gray-700">
                次の内容で受け付けました。{{ loading || others.length ? '' : 'このページは閉じてかまいません。' }}
            </p>
            <dl class="grid gap-x-4 gap-y-2 sm:grid-cols-[8rem_1fr]">
                <dt class="text-sm text-gray-500">
                    選んだもの
                </dt>
                <dd>{{ sent.optionLabel ? `${sent.optionLabel}. ${sent.optionBody}` : '選んでいません' }}</dd>
                <dt class="text-sm text-gray-500">
                    書いた内容
                </dt>
                <dd class="whitespace-pre-line">
                    {{ sent.body || '書いていません' }}
                </dd>
                <dt class="text-sm text-gray-500">
                    お名前
                </dt>
                <dd>{{ sent.name || '書いていません' }}</dd>
            </dl>
            <BaseButton
                v-if="others.length"
                :loading="loading"
                @click="next"
            >
                次の質問へ（残り {{ others.length }} 件）
            </BaseButton>
        </div>

        <div
            v-else-if="page && !question"
            class="rounded bg-white p-6 ring-1 ring-gray-200"
        >
            <h1 class="text-xl font-semibold">
                今は質問がありません
            </h1>
        </div>

        <template v-else-if="page">
            <header class="space-y-1">
                <p class="text-sm text-gray-600">
                    「{{ page.project_name }}」を作っている開発者からの質問です
                </p>
                <h1 class="text-xl font-semibold">
                    ご回答のお願い
                </h1>
                <p class="text-sm text-gray-600">
                    回答の期限：{{ formatDateTime(question.expires_at) }} まで
                </p>
            </header>

            <p class="whitespace-pre-line rounded bg-white p-4 text-base leading-relaxed ring-1 ring-gray-200">
                {{ question.body }}
            </p>

            <form
                class="space-y-6 rounded bg-white p-4 ring-1 ring-gray-200"
                novalidate
                :inert="justShown"
                @submit.prevent="submit"
            >
                <fieldset v-if="question.options.length">
                    <legend class="font-semibold">
                        あてはまるものを選んでください
                    </legend>
                    <div class="mt-2 space-y-2">
                        <label
                            v-for="option in question.options"
                            :key="option.id"
                            class="flex cursor-pointer items-start gap-3 rounded px-3 py-2 ring-1 ring-inset"
                            :class="optionId === option.id ? 'bg-blue-50 ring-blue-400' : 'ring-gray-200 hover:bg-gray-50'"
                        >
                            <input
                                v-model="optionId"
                                type="radio"
                                name="option"
                                :value="option.id"
                                class="mt-1"
                                :disabled="sending"
                            >
                            <span>
                                <span class="font-semibold">{{ option.label }}.</span>
                                {{ option.body }}
                            </span>
                        </label>
                    </div>
                    <button
                        v-if="optionId !== null"
                        type="button"
                        class="mt-2 text-sm text-blue-700 underline hover:text-blue-900 disabled:cursor-not-allowed disabled:opacity-50"
                        :disabled="sending"
                        @click="clearOption"
                    >
                        選んだものを外す
                    </button>
                    <p
                        v-if="fieldErrors.question_option_id"
                        class="mt-1 text-sm text-red-700"
                    >
                        {{ fieldErrors.question_option_id[0] }}
                    </p>
                </fieldset>

                <div>
                    <label
                        for="answer-body"
                        class="block font-semibold"
                    >
                        {{ question.options.length ? 'ほかに伝えたいこと' : 'ご回答' }}
                    </label>
                    <p
                        v-if="question.options.length"
                        class="text-sm text-gray-600"
                    >
                        選択肢に合うものが無いときや、補足があるときは、ここに書いてください。
                    </p>
                    <textarea
                        id="answer-body"
                        v-model="body"
                        rows="4"
                        :class="inputClass"
                        :disabled="sending"
                        :aria-invalid="fieldErrors.body ? 'true' : undefined"
                    />
                    <p
                        v-if="fieldErrors.body"
                        class="mt-1 text-sm text-red-700"
                    >
                        {{ fieldErrors.body[0] }}
                    </p>
                </div>

                <div>
                    <label
                        for="answer-name"
                        class="block font-semibold"
                    >
                        お名前（書かなくてもかまいません）
                    </label>
                    <input
                        id="answer-name"
                        v-model="name"
                        type="text"
                        autocomplete="name"
                        :class="inputClass"
                        :disabled="sending"
                        :aria-invalid="fieldErrors.respondent_name ? 'true' : undefined"
                    >
                    <p
                        v-if="fieldErrors.respondent_name"
                        class="mt-1 text-sm text-red-700"
                    >
                        {{ fieldErrors.respondent_name[0] }}
                    </p>
                </div>

                <p
                    v-if="formError"
                    class="text-sm text-red-700"
                    role="alert"
                >
                    {{ formError }}
                </p>
                <div>
                    <BaseButton
                        type="submit"
                        :loading="sending"
                    >
                        回答を送る
                    </BaseButton>
                    <p class="mt-2 text-xs text-gray-500">
                        送った後は、このページから直せません。
                    </p>
                </div>
            </form>
        </template>

        <!-- 送ろうとした質問に答えられなくなったとき、書いた内容を残す。次の質問へ進んでも消さない -->
        <div
            v-for="note in notes"
            :key="note.id"
            class="space-y-3 rounded bg-white p-6 ring-1 ring-gray-200"
        >
            <h2 class="font-semibold">
                この画面に書いた内容
            </h2>
            <p class="text-sm text-gray-600">
                このページを閉じると消えます。開発者に伝えたいときは、写してお使いください。
            </p>
            <p class="whitespace-pre-line break-words text-sm text-gray-600">
                質問：{{ note.question }}
            </p>
            <p v-if="note.option">
                {{ note.option }}
            </p>
            <p
                v-if="note.body"
                class="whitespace-pre-line break-words"
            >
                {{ note.body }}
            </p>
            <p
                v-if="note.name"
                class="break-words"
            >
                お名前：{{ note.name }}
            </p>
        </div>
    </section>
</template>

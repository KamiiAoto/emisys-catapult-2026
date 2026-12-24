<script setup>
// お客様の回答フォーム（F6 #19・API 仕様 8章）。お客様はログインしないで、送られたリンク（/answer/{token}）から開く。
// - 出すもの：やさしい質問文・選択肢・自由記述の欄・名前の欄・回答の期限
//   仮置きの理由やほかの候補は出さない（AI が質問文と選択肢に入れてある＝2026-12-08 の決定）
// - 「その他」は選択肢にせず、自由記述の欄をいつも置く（PR #56 のコメント）
// - 選択肢か自由記述の、どちらか1つは要る（8-2）。回答したら、このリンクは使えなくなる（2026-12-07 の決定）
// - 使えないリンク（404・410）は、理由（reason）ごとに文を出す
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { api } from '../api/client';
import BaseButton from '../components/ui/BaseButton.vue';
import { useApiGet } from '../composables/useApiGet';
import { formatDateTime } from '../utils/datetime';

const route = useRoute();
const answerPath = computed(() => `/api/answer/${route.params.token}`);
const { data, error, loading } = useApiGet(answerPath);
const page = computed(() => data.value?.data ?? null);

// 使えないリンクのときの見出しと文（8-1 の表）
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

const goneText = computed(() => goneTextOf(sendGone.value ?? error.value));

// 書いている間に使えなくなったとき（期限が過ぎた・取り下げられた・ほかの人が先に答えた）は、画面の入力を下に残して写せるようにする。
// 送った返事が届かずにもう一度押したとき（1 回目は受け付け済み）も 410 になるので、「送れていません」とは書かない
const unsent = computed(() => {
    if (!sendGone.value) {
        return null;
    }
    const option = page.value?.question.options.find((o) => o.id === optionId.value);
    return { option: option ? `${option.label}. ${option.body}` : '', body: body.value.trim(), name: name.value.trim() };
});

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

// 別のリンクを開いたら、前のリンクの入力・送った結果を消す（同じ画面の部品のまま URL だけ変わることがある）
watch(() => route.params.token, () => {
    optionId.value = null;
    body.value = '';
    name.value = '';
    formError.value = '';
    fieldErrors.value = {};
    sent.value = null;
    sendGone.value = null;
    sending.value = false;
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
    const token = route.params.token;
    sending.value = true;
    try {
        const res = await api.post(`/api/answer/${token}`, payload);
        if (route.params.token !== token) {
            return;
        }
        sent.value = {
            optionLabel: res.data.option_label,
            optionBody: res.data.option_body,
            body: res.data.body,
            name: res.data.respondent_name,
        };
        window.scrollTo(0, 0);
    } catch (e) {
        if (route.params.token !== token) {
            return;
        }
        if (e.status === 410 || e.status === 404) {
            sendGone.value = e;
            window.scrollTo(0, 0);
        } else if (e.status === 422) {
            fieldErrors.value = e.body?.errors ?? {};
            formError.value = '入力を確かめてください。';
        } else {
            formError.value = '送れませんでした。時間をおいて、もう一度「回答を送る」を押してください。';
        }
    } finally {
        if (route.params.token === token) {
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
            <div
                v-if="unsent"
                class="space-y-3 rounded bg-white p-6 ring-1 ring-gray-200"
            >
                <h2 class="font-semibold">
                    この画面に書いた内容
                </h2>
                <p class="text-sm text-gray-600">
                    このページを閉じると消えます。開発者に伝えたいときは、写してお使いください。
                </p>
                <p v-if="unsent.option">
                    {{ unsent.option }}
                </p>
                <p
                    v-if="unsent.body"
                    class="whitespace-pre-line break-words"
                >
                    {{ unsent.body }}
                </p>
                <p
                    v-if="unsent.name"
                    class="break-words"
                >
                    お名前：{{ unsent.name }}
                </p>
            </div>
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
                次の内容で受け付けました。このページは閉じてかまいません。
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
                    回答の期限：{{ formatDateTime(page.expires_at) }} まで
                </p>
            </header>

            <p class="whitespace-pre-line rounded bg-white p-4 text-base leading-relaxed ring-1 ring-gray-200">
                {{ page.question.body }}
            </p>

            <form
                class="space-y-6 rounded bg-white p-4 ring-1 ring-gray-200"
                novalidate
                @submit.prevent="submit"
            >
                <fieldset v-if="page.question.options.length">
                    <legend class="font-semibold">
                        あてはまるものを選んでください
                    </legend>
                    <div class="mt-2 space-y-2">
                        <label
                            v-for="option in page.question.options"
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
                        {{ page.question.options.length ? 'ほかに伝えたいこと' : 'ご回答' }}
                    </label>
                    <p
                        v-if="page.question.options.length"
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
    </section>
</template>

<script setup>
// 質問の下書きを書く・直す・送る欄（仮置き詳細 F4 の中で使う・API 仕様 7-2〜7-4）。
// - question が null なら、新しく手で書く（7-2）。下書きがあれば、それを直す（7-3）
// - 「お客様に送る」は、直した所があれば先に保存してから送る（7-4）。送ると回答用のリンクが返る
// - AI の案（ai_body）と注意（ai_warnings）は、送る前に読めるように出す。仮置きの情報が変わった（ai_stale）ときは知らせる
// 親に知らせること：saved（保存した下書き）・sent（7-4 の返事）・regenerate（AI で作り直したい）・cancel（新しく書くのをやめた）
//   saved と sent の 2 つ目は、送り始めたときの仮置きの ID（親が、今も同じ仮置きを出しているかを確かめる）
// - 保存・送る・AI で作っている間は、入力欄も触れないようにする（返事で書きかけが消えないように）
import { computed, reactive, ref, watch } from 'vue';
import { api } from '../../api/client';
import BaseButton from '../ui/BaseButton.vue';

const props = defineProps({
    kariId: { type: Number, required: true },
    // 下書き（7-5 の形）。null なら新しく書く
    question: { type: Object, default: null },
    // 親が AI で作り直している間は、ボタンを押せないようにする
    busy: { type: Boolean, default: false },
});

const emit = defineEmits(['saved', 'sent', 'regenerate', 'cancel']);

// 入力欄。選択肢は、並べた順にサーバが A・B・C… を振る（7-2）
const form = reactive({ body: '', dev_note: '', options: [] });
let nextKey = 0;

function toForm(question) {
    form.body = question?.body ?? '';
    form.dev_note = question?.dev_note ?? '';
    form.options = (question?.options ?? []).map((option) => ({ key: nextKey++, body: option.body }));
}

// 文・選択肢・メモが同じか
function sameContent(a, b) {
    return a.body === b.body
        && a.dev_note === b.dev_note
        && JSON.stringify(a.options.map((o) => o.body)) === JSON.stringify(b.options.map((o) => o.body));
}

// 別の下書きになったとき・保存や AI の作り直しで中身が変わったときは、入力欄をその中身にする。
// 同じ下書きを読み直しただけ（文・選択肢・メモがサーバで変わっていない）なら、書きかけの入力は残す。
// 例：仮置きの理由を保存すると、親が下書きを読み直し、ai_stale（AI の案が古いか）だけが変わる（PR #73 のレビュー）
watch(() => props.question, (next, prev) => {
    if (next && prev && next.id === prev.id && sameContent(next, prev)) {
        return;
    }
    toForm(next);
}, { immediate: true });

const LABELS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

function addOption() {
    form.options.push({ key: nextKey++, body: '' });
}

function removeOption(index) {
    form.options.splice(index, 1);
}

// 送る中身。空の選択肢は送らない
function payload() {
    return {
        body: form.body.trim(),
        dev_note: form.dev_note.trim(),
        options: form.options.map((option) => ({ body: option.body.trim() })).filter((option) => option.body),
    };
}

// 保存した下書きと違うか（新しく書くときは、いつも「違う」）
const changed = computed(() => {
    if (!props.question) {
        return true;
    }
    const now = payload();
    return now.body !== props.question.body
        || now.dev_note !== props.question.dev_note
        || JSON.stringify(now.options.map((o) => o.body)) !== JSON.stringify(props.question.options.map((o) => o.body));
});

const saving = ref(false);
const sending = ref(false);
const message = ref('');
const errorText = ref('');
const fieldErrors = ref({});

function showError(e, action) {
    if (e.status === 422 && e.body?.errors) {
        fieldErrors.value = e.body.errors;
        return;
    }
    if (e.status === 409) {
        errorText.value = `${action}できませんでした。もう送ってあるか、ほかの人が下書きを作りました。画面を読み直してください。`;
        return;
    }
    errorText.value = `${action}できませんでした：${e.message}`;
}

// 保存する。新しければ作り（7-2）、あれば直した所だけ送る（7-3）。保存した下書きを返す
async function save() {
    const body = payload();
    if (props.question) {
        const res = await api.patch(`/api/questions/${props.question.id}`, body);
        return res.data;
    }
    const res = await api.post(`/api/karis/${props.kariId}/questions`, body);
    return res.data;
}

function checkBody() {
    fieldErrors.value = {};
    errorText.value = '';
    message.value = '';
    if (!form.body.trim()) {
        fieldErrors.value = { body: ['お客様に送る文を入れてください。'] };
        return false;
    }
    return true;
}

async function saveDraft() {
    if (!checkBody()) {
        return;
    }
    // 親は、この仮置きを今も出しているときだけ受け取る（保存の途中で別の仮置きへ移ったとき）
    const kariId = props.kariId;
    saving.value = true;
    try {
        const saved = await save();
        message.value = '✓ 下書きを保存しました（まだ送っていません）。';
        emit('saved', saved, kariId);
    } catch (e) {
        showError(e, '保存');
    } finally {
        saving.value = false;
    }
}

async function send() {
    if (!checkBody()) {
        return;
    }
    const ok = window.confirm(
        'この質問をお客様に送りますか？\n送ると回答用のリンクが出ます。送った後は、文を直せません。',
    );
    if (!ok) {
        return;
    }
    const kariId = props.kariId;
    sending.value = true;
    try {
        let question = props.question;
        if (changed.value) {
            question = await save();
            emit('saved', question, kariId);
        }
        const res = await api.post(`/api/questions/${question.id}/send`);
        emit('sent', res.data, kariId);
    } catch (e) {
        showError(e, '送ることが');
    } finally {
        sending.value = false;
    }
}

const locked = computed(() => saving.value || sending.value || props.busy);

const inputClass = 'mt-1 block w-full rounded border-0 px-3 py-2 text-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600';
</script>

<template>
    <form
        class="space-y-4"
        novalidate
        @submit.prevent="saveDraft"
    >
        <div
            v-if="question?.ai_stale"
            class="rounded bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-300"
            role="status"
        >
            <p>
                ⚠ AI が案を作った後で、仮置きの情報（理由・ほかの候補など）が変わりました。
                AI で作り直すか、このまま直して使うかを選んでください。
            </p>
            <BaseButton
                variant="secondary"
                class="mt-2"
                :disabled="locked"
                @click="emit('regenerate')"
            >
                AI で作り直す
            </BaseButton>
        </div>

        <div>
            <label
                for="question-body"
                class="block text-sm font-medium"
            >
                お客様に送る文（必ず入れる）
            </label>
            <textarea
                id="question-body"
                v-model="form.body"
                rows="4"
                :class="inputClass"
                :disabled="locked"
                :aria-invalid="fieldErrors.body ? 'true' : undefined"
            />
            <p
                v-if="fieldErrors.body"
                class="mt-1 text-sm text-red-700"
            >
                {{ fieldErrors.body[0] }}
            </p>
        </div>

        <fieldset>
            <legend class="text-sm font-medium">
                選択肢（なくてもよい）
            </legend>
            <p class="text-xs text-gray-500">
                お客様の回答フォームには、選択肢のほかに、いつも自由に書ける欄が出ます。「その他」は入れなくてよいです。
            </p>
            <ol class="mt-2 space-y-2">
                <li
                    v-for="(option, index) in form.options"
                    :key="option.key"
                    class="flex items-center gap-2"
                >
                    <label
                        :for="`option-${option.key}`"
                        class="w-6 shrink-0 text-sm font-semibold"
                    >
                        {{ LABELS[index] }}.
                    </label>
                    <input
                        :id="`option-${option.key}`"
                        v-model="option.body"
                        type="text"
                        class="block w-full rounded border-0 px-3 py-2 text-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600"
                        :disabled="locked"
                    >
                    <BaseButton
                        variant="secondary"
                        class="shrink-0 whitespace-nowrap"
                        :aria-label="`選択肢 ${LABELS[index]} を外す`"
                        :disabled="locked"
                        @click="removeOption(index)"
                    >
                        外す
                    </BaseButton>
                </li>
            </ol>
            <p
                v-if="fieldErrors.options"
                class="mt-1 text-sm text-red-700"
            >
                {{ fieldErrors.options[0] }}
            </p>
            <BaseButton
                variant="secondary"
                class="mt-2"
                :disabled="locked || form.options.length >= LABELS.length"
                @click="addOption"
            >
                選択肢を足す
            </BaseButton>
        </fieldset>

        <div>
            <label
                for="question-dev-note"
                class="block text-sm font-medium"
            >
                開発者のメモ（なくてもよい・お客様には見えません）
            </label>
            <textarea
                id="question-dev-note"
                v-model="form.dev_note"
                rows="2"
                :class="inputClass"
                :disabled="locked"
            />
        </div>

        <details
            v-if="question?.ai_body"
            class="rounded bg-gray-50 p-3 text-sm ring-1 ring-gray-200"
        >
            <summary class="cursor-pointer font-medium">
                AI の案と注意
            </summary>
            <p class="mt-2 text-xs text-gray-500">
                AI が作った文（お客様には見えません）
            </p>
            <p class="mt-1 whitespace-pre-line">
                {{ question.ai_body }}
            </p>
            <template v-if="question.ai_warnings.length">
                <p class="mt-3 text-xs text-gray-500">
                    AI が付けた注意（送る前に読んでください）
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

        <p
            v-if="message"
            class="text-sm text-green-800"
            role="status"
        >
            {{ message }}
        </p>
        <p
            v-if="errorText"
            class="text-sm text-red-700"
            role="alert"
        >
            {{ errorText }}
        </p>

        <div class="flex flex-wrap items-center gap-2">
            <BaseButton
                :loading="sending"
                :disabled="locked"
                @click="send"
            >
                お客様に送る
            </BaseButton>
            <BaseButton
                type="submit"
                variant="secondary"
                :loading="saving"
                :disabled="locked || !changed"
            >
                下書きを保存
            </BaseButton>
            <BaseButton
                v-if="question && !question.ai_stale"
                variant="secondary"
                :disabled="locked"
                @click="emit('regenerate')"
            >
                AI で作り直す
            </BaseButton>
            <BaseButton
                v-if="!question"
                variant="secondary"
                :disabled="locked"
                @click="emit('cancel')"
            >
                やめる
            </BaseButton>
        </div>
    </form>
</template>

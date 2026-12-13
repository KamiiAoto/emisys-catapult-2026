<script setup>
// 質問の下書きを書く・直す・送る欄（仮置き詳細 F4 の中で使う・API 仕様 7-2〜7-4）。
// - question が null なら、新しく手で書く（7-2）。下書きがあれば、それを直す（7-3）
// - 「お客様に送る」は、直した所があれば先に保存してから送る（7-4）。送ると回答用のリンクが返る
// - AI の案（ai_body）と注意（ai_warnings）は、送る前に読めるように出す。仮置きの情報が変わった（ai_stale）ときは知らせる
// 親に知らせること：saved（保存した下書き）・sent（7-4 の返事）・send-failed（送る前に保存したが、送れなかった。保存した下書きを渡す）・regenerate（AI で作り直したい）・cancel（新しく書くのをやめた）
// - 保存・送る・AI で作っている間は、入力欄も触れないようにする（返事で書きかけが消えないように）
// - 送っている途中に、ほかの画面（別の仮置きも）へ移ろうとしたら・タブを閉じようとしたら確かめる（回答用のリンクは、送った時の返事にしか無い）
// - 保存中・送っている間の印は、仮置きごとに部品の外に持つ（composables/useKariPending.js・PR #73 のレビュー 1）
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { onBeforeRouteLeave, onBeforeRouteUpdate } from 'vue-router';
import { api } from '../../api/client';
import { useKariPending, withKariPending } from '../../composables/useKariPending';
import BaseButton from '../ui/BaseButton.vue';

const props = defineProps({
    kariId: { type: Number, required: true },
    // 下書き（7-5 の形）。null なら新しく書く
    question: { type: Object, default: null },
    // 親（KariDetail）の印。この欄が出した頼みを、親が「自分の頼み」と見分けるのに使う
    owner: { type: Symbol, required: true },
    // 親が AI で作った・作り直した回数。変わったら、入力欄を AI の案（question）に置き換える
    aiRevision: { type: Number, default: 0 },
    // 親が AI で作り直している間は、ボタンを押せないようにする
    busy: { type: Boolean, default: false },
});

const emit = defineEmits(['saved', 'sent', 'send-failed', 'regenerate', 'cancel']);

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

// 別の下書きになったとき・保存で中身が変わったときは、入力欄をその中身にする。
// 同じ下書きを読み直しただけ（文・選択肢・メモがサーバで変わっていない）なら、書きかけの入力は残す。
// 例：仮置きの理由を保存すると、親が下書きを読み直し、ai_stale（AI の案が古いか）だけが変わる（PR #73 のレビュー）
// AI で作り直したとき（aiRevision が変わる）は、前と同じ案が返っても、お客様に送る文と選択肢を案に置き換える（PR #73 のレビュー C）。
// 開発者のメモはサーバでも残る（7-1）ので、保存していない書きかけのメモも入力欄に残す（PR #73 のレビュー E）
watch([() => props.question, () => props.aiRevision], ([next, revision], [prev, prevRevision] = []) => {
    if (next && prevRevision !== undefined && revision !== prevRevision) {
        const devNote = form.dev_note;
        toForm(next);
        form.dev_note = devNote;
        return;
    }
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

const pending = useKariPending(props.kariId);
const saving = computed(() => !!pending.draftSaving);
const sending = computed(() => !!pending.sending);
// この画面で送っているか（前の画面から送った物は、この画面ではリンクを出せない）
const sendingHere = computed(() => pending.sending === props.owner);
const message = ref('');
const errorText = ref('');
const fieldErrors = ref({});

// 入力欄の下に出せる 422 の項目。選択肢の中身（options.0.body など）は、選択肢の欄の下に出す
function fieldOf(name) {
    if (name === 'body') {
        return 'body';
    }
    return name === 'options' || name.startsWith('options.') ? 'options' : null;
}

function showError(e, action) {
    if (e.status === 422 && e.body?.errors) {
        // 欄の下に出せない名前（dev_note など）は、上のエラーの欄に出す（何も出ない、を無くす＝PR #73 のレビュー 2）
        const byField = {};
        const others = [];
        for (const [name, messages] of Object.entries(e.body.errors)) {
            const field = fieldOf(name);
            if (field) {
                byField[field] = [...(byField[field] ?? []), ...messages];
            } else {
                others.push(...messages);
            }
        }
        fieldErrors.value = byField;
        if (others.length || !Object.keys(byField).length) {
            errorText.value = `${action}できませんでした：${others.length ? others.join(' ') : e.message}`;
        }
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
    if (locked.value || !checkBody()) {
        return;
    }
    await withKariPending(pending, 'draftSaving', props.owner, async () => {
        try {
            const saved = await save();
            message.value = '✓ 下書きを保存しました（まだ送っていません）。';
            emit('saved', saved);
        } catch (e) {
            showError(e, '保存');
        }
    });
}

async function send() {
    if (locked.value || !checkBody()) {
        return;
    }
    const ok = window.confirm(
        'この質問をお客様に送りますか？\n送ると回答用のリンクが出ます。送った後は、文を直せません。',
    );
    if (!ok) {
        return;
    }
    await withKariPending(pending, 'sending', props.owner, async () => {
        // 送る前に保存した下書き（保存しなかったときは null）
        let saved = null;
        try {
            let question = props.question;
            if (changed.value) {
                question = await save();
                saved = question;
                emit('saved', question);
            }
            const res = await api.post(`/api/questions/${question.id}/send`);
            emit('sent', res.data);
        } catch (e) {
            showError(e, '送ることが');
            // 送る前に保存してから送れなかったときは、保存した下書きを渡して、親に読み直してもらう。
            // 親は送る途中の保存の後に読み直さない（送った後に読み直すため）ので、このままだと保存の返事のまま残る。
            // 保存を待つ間に理由を保存していると、保存の返事は「AI の案が古い」（ai_stale）を知らない（PR #73 の任意の指摘）
            if (saved) {
                emit('send-failed', saved);
            }
        }
    });
}

const locked = computed(() => saving.value || sending.value || props.busy);

// 送っている途中に、ほかの画面へ移ろうとしたら確かめる。移っても送信は進むが、
// 回答用のリンクは送った時の返事にしか無いので、見られなくなる（PR #73 のレビュー G）
function confirmLeave() {
    if (!sendingHere.value) {
        return true;
    }
    return window.confirm(
        'お客様に送っている途中です。\n今ほかの画面へ移ると、回答用のリンクが見られなくなります（後から出し直すことはできません）。移りますか？',
    );
}
onBeforeRouteUpdate(confirmLeave);
onBeforeRouteLeave(confirmLeave);

// タブを閉じる・ページを読み直すときも、ブラウザに確かめてもらう（PR #73 のレビュー 5）。
// ブラウザが出す確認の文は決まっていて、こちらの文は出せない
function onBeforeUnload(event) {
    if (sendingHere.value) {
        event.preventDefault();
        event.returnValue = '';
    }
}
onMounted(() => window.addEventListener('beforeunload', onBeforeUnload));
onBeforeUnmount(() => window.removeEventListener('beforeunload', onBeforeUnload));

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
                今の情報に案が合っているかを確かめて、AI で作り直すか、このまま直して使うかを選んでください。
                理由とほかの候補は AI に送らないので、作り直しても案には入りません。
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

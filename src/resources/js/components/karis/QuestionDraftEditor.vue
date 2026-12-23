<script setup>
// 質問の下書きを書く・直す・送る欄（仮置き詳細 F4 の中で使う・API 仕様 7-2〜7-4）。
// - question が null なら、新しく手で書く（7-2）。下書きがあれば、それを直す（7-3）
// - 「お客様に送る」は、直した所があれば先に保存してから送る（7-4）。送ると回答用のリンクが返る
// - AI の案（ai_body）と注意（ai_warnings）は、送る前に読めるように出す。仮置きの情報が変わった（ai_stale）ときは知らせる
// 親に知らせること：saved（保存した下書き）・sent（7-4 の返事）・send-failed（送る前に保存したが、送れなかった。保存した下書きを渡す）・regenerate（AI で作り直したい）・cancel（新しく書くのをやめた）
// - 保存・送る・AI で作っている間は、入力欄も触れないようにする（返事で書きかけが消えないように）
// - 送っている途中に、ほかの画面（別の仮置きも）へ移ろうとしたら・タブを閉じようとしたら確かめる（回答用のリンクは、送った時の返事にしか無い）
// - 保存中・送っている間の印は、仮置きごとに部品の外に持つ（composables/useKariPending.js・PR #73 のレビュー 1）
// - 7-3・7-4 には、画面が見ていた下書きの draft_version を送る。ほかの人が直していたら 409（draft_changed）になる（A2 #32・PR #115）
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
    // 親が AI で作り直している間は、「AI で作り直す」のボタンに「作っています」を出す
    generating: { type: Boolean, default: false },
});

const emit = defineEmits(['saved', 'sent', 'send-failed', 'regenerate', 'cancel']);

// 入力欄。選択肢は、並べた順にサーバが A・B・C… を振る（7-2）
const form = reactive({ body: '', dev_note: '', options: [] });
const decisionEdit = reactive({ subject: '', decision_item: '', unit: '', scope: '' });
let nextKey = 0;

function toForm(question) {
    form.body = question?.body ?? '';
    form.dev_note = question?.dev_note ?? '';
    form.options = (question?.options ?? []).map((option) => ({ key: nextKey++, body: option.body }));
    const ds = question?.decision_spec;
    decisionEdit.subject = ds?.subject ?? '';
    decisionEdit.decision_item = ds?.decision_item ?? '';
    decisionEdit.unit = ds?.unit ?? '';
    decisionEdit.scope = Array.isArray(ds?.scope) ? ds.scope.join(', ') : '';
}

const sourceMeta = computed(() => {
    const src = props.question?.generation_source ?? 'manual';
    if (src === 'decision_direct_template') {
        return { label: '直接生成（AI不使用・利用枠0）', cls: 'bg-teal-50 text-teal-900 ring-teal-300' };
    }
    if (src === 'ai_v3_1') {
        return { label: `AI生成（v3.1・${props.question?.generation_provider || 'external'}）`, cls: 'bg-indigo-50 text-indigo-900 ring-indigo-300' };
    }
    if (src === 'ai_v2' || src === 'ai_v1') {
        return { label: `AI生成（${src}・${props.question?.generation_provider || 'external'}）`, cls: 'bg-indigo-50 text-indigo-900 ring-indigo-300' };
    }
    return { label: '手書き下書き', cls: 'bg-gray-100 text-gray-800 ring-gray-300' };
});

function emitRegenerateWithDecision() {
    const scope = decisionEdit.scope
        .split(/[,、]/)
        .map((s) => s.trim())
        .filter(Boolean);
    emit('regenerate', {
        subject: decisionEdit.subject.trim(),
        decision_item: decisionEdit.decision_item.trim(),
        unit: decisionEdit.unit.trim(),
        scope,
    });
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
    if (e.status === 409 && e.body?.reason === 'ai_stale') {
        // 送る前の確かめ（下の send）が抜けたときの守り（7-4）。親が下書きを読み直すので、もう一度押すと確かめが出る
        errorText.value = '送っていません。仮置きの情報が変わり、AI の案が古くなっていました。もう一度「お客様に送る」を押すと、古い案のまま送るかを確かめます。';
        return;
    }
    if (e.status === 409 && e.body?.reason === 'draft_changed') {
        errorText.value = '送っていません。送る前に、下書きか仮置きの情報が変わりました。今の中身を出したので、確かめてからもう一度送ってください。';
        return;
    }
    if (e.status === 409) {
        errorText.value = `${action}できませんでした。もう送ってあるか、ほかの人が下書きを作りました。画面を読み直してください。`;
        return;
    }
    errorText.value = `${action}できませんでした：${e.message}`;
}

// 保存する。新しければ作り（7-2）、あれば直した所だけ送る（7-3）。保存した下書きを返す。
// 7-3 には、画面が見ていた下書きの draft_version を送る（ほかの人の直しを、黙って上書きしないため）。
// version を渡すのは、ほかの人が直した下書きを見たうえで、書きかけの入力で上書きするときだけ。
// 保存できたら、入力欄を保存した中身（返事）にする（#147）。サーバは前後の見えない文字（ゼロ幅の空白など）も取り除いて入れるので、
// 押す前の入力のまま残すと「下書きを保存」が押せるままになる（中身が前と同じだと、上の watch は入力欄を書き換えない）。
// 保存している間は入力欄を触れないので、置き換えても書きかけの入力は消えない
async function save(version = props.question?.draft_version) {
    const body = payload();
    const res = props.question
        ? await api.patch(`/api/questions/${props.question.id}`, { ...body, draft_version: version })
        : await api.post(`/api/karis/${props.kariId}/questions`, body);
    toForm(res.data);
    return res.data;
}

// 7-3 が 409（draft_changed）のとき＝ほかの人が下書きを直していた。書きかけの入力は消さずに残し、今の下書き（7-5）も見せる。
// どちらを残すかは開発者が選ぶ（今の下書きに切り替える／書きかけの入力で上書きする）
const latest = ref(null);
function isDraftChanged(e) {
    return e.status === 409 && e.body?.reason === 'draft_changed';
}
async function showLatest() {
    errorText.value = 'ほかの人が下書きを直しました。書きかけの入力は残しています。下の「今の下書き」と比べて、どちらを残すか選んでください。';
    try {
        const res = await api.get(`/api/questions/${props.question.id}`);
        latest.value = res.data.status === 'draft' ? res.data : null;
        if (!latest.value) {
            errorText.value = 'この質問は、もう送られていました。画面を読み直してください。';
        }
    } catch (e) {
        latest.value = null;
        errorText.value = `ほかの人が下書きを直しましたが、今の下書きを読めませんでした：${e.message}`;
    }
}
// 今の下書きに切り替える（書きかけの入力は消える）。親が下書きを置き換え、入力欄もその中身にする。
// 中身が前と同じ（AI の案の下書きで、仮置きの情報だけが変わって 409 になったときなど）だと、上の watch は入力欄を書き換えないので、ここで置き換える（#147）
function useLatest() {
    const question = latest.value;
    latest.value = null;
    errorText.value = '';
    toForm(question);
    emit('saved', question);
}
// 書きかけの入力で上書きする。見せた「今の下書き」の draft_version で 7-3 を送る（その後にまた直されていれば、また 409）
async function overwriteLatest() {
    if (locked.value || !checkBody()) {
        return;
    }
    const version = latest.value?.draft_version;
    await withKariPending(pending, 'draftSaving', props.owner, async () => {
        try {
            const saved = await save(version);
            latest.value = null;
            message.value = '✓ 書きかけの入力で上書きしました（まだ送っていません）。';
            emit('saved', saved);
        } catch (e) {
            if (isDraftChanged(e)) {
                await showLatest();
            } else {
                showError(e, '保存');
            }
        }
    });
}
// 別の下書きになったら、前の下書きの「今の下書き」は消す
watch(() => props.question?.id, () => {
    latest.value = null;
});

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
            latest.value = null;
            message.value = '✓ 下書きを保存しました（まだ送っていません）。';
            emit('saved', saved);
        } catch (e) {
            if (isDraftChanged(e)) {
                await showLatest();
            } else {
                showError(e, '保存');
            }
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
        let question = props.question;
        try {
            if (changed.value) {
                try {
                    question = await save();
                } catch (e) {
                    // 保存の 409（draft_changed）は、下書きの保存と同じく、書きかけの入力を残して今の下書きを見せる（7-3）
                    if (isDraftChanged(e)) {
                        await showLatest();
                        return;
                    }
                    throw e;
                }
                saved = question;
                latest.value = null;
                emit('saved', question);
            }
            // AI の案が古いときは、送る前に確かめる（7-4）。送るなら accept_stale を true にする
            let acceptStale = false;
            if (question.ai_stale) {
                acceptStale = window.confirm(
                    '仮置きの情報が変わりました。古い案のまま送りますか？\n作り直すときは「キャンセル」を押して、「AI で作り直す」を押してください。',
                );
                if (!acceptStale) {
                    message.value = '送っていません。';
                    if (saved) {
                        emit('send-failed', saved);
                    }
                    return;
                }
            }
            // 送るのは、保存の返事（保存しなかったときは見ていた下書き）の draft_version（7-4）
            const res = await api.post(`/api/questions/${question.id}/send`, {
                draft_version: question.draft_version,
                ...(acceptStale ? { accept_stale: true } : {}),
            });
            emit('sent', res.data);
        } catch (e) {
            showError(e, '送ることが');
            // 送る前に保存してから送れなかったときは、保存した下書きを渡して、親に読み直してもらう。
            // 親は送る途中の保存の後に読み直さない（送った後に読み直すため）ので、このままだと保存の返事のまま残る。
            // 保存を待つ間に理由を保存していると、保存の返事は「AI の案が古い」（ai_stale）を知らない（PR #73 の任意の指摘）。
            // 下書きか仮置きの情報が変わっていた（409 の draft_changed・ai_stale）ときも、保存していなくても今の中身を読み直す（7-4）
            const conflict = e.status === 409 && ['draft_changed', 'ai_stale'].includes(e.body?.reason);
            if (saved || conflict) {
                emit('send-failed', saved ?? question);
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
            v-if="question"
            class="flex flex-wrap items-center gap-2 text-xs"
        >
            <span
                class="rounded px-2 py-0.5 font-semibold ring-1"
                :class="sourceMeta.cls"
            >
                出典: {{ sourceMeta.label }}
            </span>
            <span
                v-if="question.external_ai_called === false"
                class="text-gray-600"
            >
                外部AI呼出し: なし
            </span>
        </div>

        <div
            v-if="question?.decision_spec"
            class="space-y-2 rounded bg-teal-50/70 p-3 text-xs ring-1 ring-teal-200"
        >
            <p class="font-semibold text-teal-950">
                決定事項（開発者確認・修正可）
            </p>
            <div class="grid gap-2 sm:grid-cols-2">
                <label class="block">
                    <span class="font-medium text-gray-700">質問対象</span>
                    <input
                        v-model="decisionEdit.subject"
                        type="text"
                        class="mt-0.5 block w-full rounded border-0 bg-white px-2 py-1 text-xs ring-1 ring-inset ring-teal-300"
                        :disabled="locked"
                    >
                </label>
                <label class="block">
                    <span class="font-medium text-gray-700">決める値・条件</span>
                    <input
                        v-model="decisionEdit.decision_item"
                        type="text"
                        class="mt-0.5 block w-full rounded border-0 bg-white px-2 py-1 text-xs ring-1 ring-inset ring-teal-300"
                        :disabled="locked"
                    >
                </label>
                <label class="block">
                    <span class="font-medium text-gray-700">単位</span>
                    <input
                        v-model="decisionEdit.unit"
                        type="text"
                        class="mt-0.5 block w-full rounded border-0 bg-white px-2 py-1 text-xs ring-1 ring-inset ring-teal-300"
                        :disabled="locked"
                    >
                </label>
                <label class="block">
                    <span class="font-medium text-gray-700">対象範囲（カンマ区切り）</span>
                    <input
                        v-model="decisionEdit.scope"
                        type="text"
                        class="mt-0.5 block w-full rounded border-0 bg-white px-2 py-1 text-xs ring-1 ring-inset ring-teal-300"
                        :disabled="locked"
                    >
                </label>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <span class="text-[11px] text-gray-600">
                    反映先（非送信）: <code>{{ question.decision_spec.internal_binding?.file }}:{{ question.decision_spec.internal_binding?.start_line }}</code>
                </span>
                <BaseButton
                    variant="secondary"
                    :loading="generating"
                    :disabled="locked"
                    @click="emitRegenerateWithDecision"
                >
                    決定事項を反映して再生成
                </BaseButton>
            </div>
        </div>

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
                :loading="generating"
                :disabled="locked"
                @click="emit('regenerate')"
            >
                {{ generating ? 'AI が作っています…' : 'AI で作り直す' }}
            </BaseButton>
        </div>

        <!-- ほかの人が直した、今の下書き（7-3 の 409）。書きかけの入力は下の欄に残っている -->
        <div
            v-if="latest"
            class="rounded bg-blue-50 p-3 text-sm text-blue-950 ring-1 ring-blue-300"
            role="status"
            data-testid="latest-draft"
        >
            <p class="font-semibold">
                今の下書き（ほかの人が直した中身）
            </p>
            <p class="mt-1 whitespace-pre-wrap">
                {{ latest.body || '（文は空です）' }}
            </p>
            <ul
                v-if="latest.options.length"
                class="mt-1 list-inside list-disc"
            >
                <li
                    v-for="option in latest.options"
                    :key="option.id"
                >
                    {{ option.label }}. {{ option.body }}
                </li>
            </ul>
            <div class="mt-2 flex flex-wrap gap-2">
                <BaseButton
                    variant="secondary"
                    :disabled="locked"
                    @click="useLatest"
                >
                    今の下書きに切り替える（書きかけの入力は消える）
                </BaseButton>
                <BaseButton
                    variant="secondary"
                    :disabled="locked"
                    @click="overwriteLatest"
                >
                    書きかけの入力で上書きする
                </BaseButton>
            </div>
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
                :loading="generating"
                :disabled="locked"
                @click="emit('regenerate')"
            >
                {{ generating ? 'AI が作っています…' : 'AI で作り直す' }}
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

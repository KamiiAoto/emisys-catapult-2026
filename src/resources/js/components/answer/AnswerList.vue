<script setup>
// 回答ページの中身（#287）。質問を期限ごとにまとめ、行を押すとその場で開いて答える。答えた分は、下のバーからまとめて送る。
// 出すのは質問文・選択肢・期限だけ。仮置きの理由やほかの候補は出さない（AI が質問文と選択肢に入れてある＝2026-12-08 の決定）
import { computed, nextTick, reactive, ref, watch } from 'vue';
import { isDead, isUnknown, stateOf, useAnswers } from '../../composables/useAnswers';
import BaseButton from '../ui/BaseButton.vue';
import UiIcon from '../ui/UiIcon.vue';
import AnswerQuestion from './AnswerQuestion.vue';

const props = defineProps({
    token: { type: String, required: true },
});

const { data, error, questions, ready, sending, draftsKept, write, send } = useAnswers(props.token);
const linkDead = computed(() => error.value?.status === 404);

const DAY_MS = 24 * 60 * 60 * 1000;
// まとまりを決める時刻。一覧を読むたびに進めるが、質問を開いている間は進めない
// （答えている質問が別のまとまりへ動くと、欄が作り直されて、書いている途中の文字が消える）
const now = ref(Date.now());
const GROUPS = [
    { key: 'dead', label: '回答できなくなった質問' },
    { key: 'soon', label: '期限が 3 日以内' },
    { key: 'week', label: '期限が 1 週間以内' },
    { key: 'later', label: '期限が 1 週間以上先' },
    { key: 'done', label: '回答済み' },
];
const isOpen = (question) => ['todo', 'draft'].includes(stateOf(question));
function groupOf(question) {
    if (!isOpen(question)) {
        return stateOf(question) === 'done' ? 'done' : 'dead';
    }
    const left = new Date(question.expiresAt) - now.value;
    if (left <= 3 * DAY_MS) {
        return 'soon';
    }
    return left <= 7 * DAY_MS ? 'week' : 'later';
}

const filter = ref('all');
const openedId = ref(null);
watch(data, () => {
    if (openedId.value === null) {
        now.value = Date.now();
    }
});
const matches = (question, value) => value === 'all' || (stateOf(question) === 'answered' ? 'done' : stateOf(question)) === value;
const count = (value) => questions.value.filter((q) => matches(q, value)).length;
const filters = computed(() => [
    { value: 'all', label: 'すべて', count: count('all') },
    { value: 'todo', label: '未回答', count: count('todo') },
    { value: 'draft', label: '未送信', count: count('draft') },
    { value: 'done', label: '回答済み', count: count('done') },
]);
// 開いている質問は、答えて状態が変わっても、閉じるまで出しておく
const shown = computed(() => questions.value.filter((q) => matches(q, filter.value) || q.id === openedId.value));
const groups = computed(() => GROUPS
    .map((group) => ({
        ...group,
        questions: shown.value.filter((q) => groupOf(q) === group.key).sort((a, b) => new Date(a.expiresAt) - new Date(b.expiresAt)),
    }))
    .filter((group) => group.questions.length));
const answerable = computed(() => questions.value.filter(isOpen));

const EMPTY_TEXT = {
    todo: '未回答の質問はありません。',
    draft: '未送信の回答はありません。',
    done: '回答済みの質問はまだありません。',
};

function setFilter(value) {
    filter.value = value;
    openedId.value = null;
    if (value === 'done') {
        folded.delete('done');
    }
}

// 閉じているまとまり
const folded = reactive(new Set(['done']));
function onFold(key, event) {
    folded[event.target.open ? 'delete' : 'add'](key);
}

const name = ref('');
// 前に送ろうとした質問。結果の文は、いつも今の状態から作る（後から回答済みと分かったら、文も変わる）
const tried = ref([]);
const failures = computed(() => tried.value.filter((q) => q.err));
// 送れたときは上に、送れなかった物があるときは下のバーに出す
const failed = computed(() => failures.value.length > 0);
const message = computed(() => {
    const ok = tried.value.filter((q) => q.sent).length;
    const unknown = failures.value.filter(isUnknown).length;
    const refused = failures.value.length - unknown;
    if (ok && !failed.value && !answerable.value.length) {
        return '回答を送信しました。ご協力ありがとうございました。';
    }
    return [
        ok && `${ok} 件の回答を送信しました。`,
        refused && `${refused} 件は送信できませんでした。`,
        unknown && `${unknown} 件は送信できたか確認できませんでした。`,
    ].filter(Boolean).join('');
});
const askingId = ref(null);
const rootEl = ref(null);
const messageEl = ref(null);
const barEl = ref(null);
const PEEK_PX = 120;
const SECOND_PRESS_MS = 700;
const SAME_PLACE_PX = 24;
// 送り終えてからこの間は、何も書かずに押した「送信」を、続けて押した 2 回目とみる
const AFTER_SEND_MS = 1200;
let sentAt = -Infinity;

const rowEl = (id) => document.getElementById(`answer-row-${id}`);

// 開いた欄が下のバーに隠れていたら、見える所まで画面を動かす。
// 欄が長いときは、押した行が画面の上に来るまで。行だけで画面が埋まるときは、欄の始まりが見えるまで
function showPanel(row) {
    const bar = barEl.value?.getBoundingClientRect().top ?? window.innerHeight;
    const hidden = row.closest('li').getBoundingClientRect().bottom - bar;
    if (hidden > 0) {
        const { top, bottom } = row.getBoundingClientRect();
        window.scrollBy(0, Math.min(hidden, Math.max(0, top, bottom + PEEK_PX - bar)));
    }
}

// 行や送信のボタンを押すと画面が動くので、続けて押した 2 回目が選択肢に当たり、答えが変わることがある。同じ所なら受け付けない。
// 指で押したときは、2 回目でも detail が 1 になるブラウザがあるので、時間と場所で見分ける（キーボードでは detail が 0）
let pressed = null;
function notePress(event) {
    pressed = event.detail ? { x: event.clientX, y: event.clientY, at: performance.now() } : null;
}
function stopSecondPress(event) {
    if (pressed && event.target.closest('fieldset')
        && performance.now() - pressed.at < SECOND_PRESS_MS
        && Math.hypot(event.clientX - pressed.x, event.clientY - pressed.y) < SAME_PLACE_PX) {
        event.preventDefault();
        event.stopPropagation();
    }
}

// 行を開く・閉じる。続けて押した 2 回目（detail が 2 以上）は受け付けない（開いてすぐ閉じてしまうため）
async function toggle({ id }, event) {
    if (event.detail > 1) {
        return;
    }
    notePress(event);
    const ids = groups.value.flatMap((group) => (folded.has(group.key) ? [] : group.questions.map((q) => q.id)));
    const top = rowEl(id).getBoundingClientRect().top;
    openedId.value = openedId.value === id ? null : id;
    askingId.value = null;
    await nextTick();
    const row = rowEl(id);
    if (row) {
        // 上にあった質問が閉じて縮んだ分、画面を動かして、押した行を同じ所に保つ
        window.scrollBy(0, row.getBoundingClientRect().top - top);
        if (openedId.value === id) {
            showPanel(row);
        }
        return;
    }
    // 絞り込みに合わなくなって行が消えたら、隣の行（無ければ絞り込みのボタン）へ移す
    const index = ids.indexOf(id);
    const near = [...ids.slice(index + 1), ...ids.slice(0, index).reverse()].map(rowEl).find(Boolean);
    (near ?? rootEl.value.querySelector('[aria-pressed=true]')).focus({ preventScroll: true });
}

function onWrite(question, change) {
    if (failed.value) {
        tried.value = [];
    }
    write(question, change);
}

// 質問が答えられなくなったら（ほかの人が答えた・期限切れなど）、理由が隠れないように、絞り込みを外してまとまりを開く。
// 開いていた質問なら、別のまとまりへ動くので、その行へ移る
watch(() => questions.value.filter(isDead), async (now, before) => {
    const added = now.filter((q) => !before.includes(q));
    if (!added.length) {
        return;
    }
    filter.value = 'all';
    added.forEach((q) => folded.delete(groupOf(q)));
    if (!sending.value && added.some((q) => q.id === openedId.value)) {
        await nextTick();
        rowEl(openedId.value)?.focus();
    }
});

// 読み直して、開いている質問の回答が届いていたと分かったとき：閉じた「回答済み」へ移って見えなくならないように、まとまりを開いて、その行へ移る。
// 送信中に届いた物と区別するため、変わったその場で見る（sync）
watch([openedId, () => questions.value.some((q) => q.id === openedId.value && q.sent)], async ([id, sent], [before]) => {
    if (!sent || id !== before || sending.value) {
        return;
    }
    filter.value = 'all';
    folded.delete('done');
    await nextTick();
    rowEl(id)?.focus();
}, { flush: 'sync' });

// Enter を押したままにしても、行の開け閉めや送信をくり返さない
function stopRepeat(event) {
    if (event.repeat && event.key === 'Enter' && event.target.closest('button, summary')) {
        event.preventDefault();
    }
}

// 何も答えずに「送信」を押したとき：最初の質問を、注意の文と一緒に開く
async function ask() {
    filter.value = 'all';
    await nextTick();
    const group = groups.value.find((g) => g.questions.some(isOpen));
    const { id } = group.questions[0];
    folded.delete(group.key);
    openedId.value = id;
    askingId.value = id;
    await nextTick();
    document.querySelector(`#answer-panel-${id} :is(input, textarea)`).focus();
}

// 続けて押した 2 回目は受け付けない（1 回目で送り終わると、答えていない質問を開いて注意の文を出してしまうため）
async function submit(event) {
    if (sending.value || event.detail > 1 || (!ready.value.length && performance.now() - sentAt < AFTER_SEND_MS)) {
        return;
    }
    notePress(event);
    tried.value = [];
    if (!ready.value.length) {
        await ask();
        return;
    }
    const list = await send(name.value);
    // 送っている間に別のリンクへ移ったら、この画面はもう無い
    if (!rootEl.value) {
        return;
    }
    sentAt = performance.now();
    tried.value = list;
    filter.value = 'all';
    openedId.value = null;
    if (failed.value) {
        failures.value.forEach((q) => folded.delete(groupOf(q)));
        await nextTick();
        rowEl(failures.value[0].id).focus();
        return;
    }
    await nextTick();
    window.scrollTo(0, 0);
    messageEl.value.focus({ preventScroll: true });
}
</script>

<template>
    <!-- 質問に長い URL が入っても横にはみ出さず、日本語は文節で折る -->
    <section
        ref="rootEl"
        class="wrap-anywhere [word-break:auto-phrase]"
        @keydown.capture="stopRepeat"
        @click.capture="stopSecondPress"
    >
        <p
            v-if="!data && !error"
            class="text-sm text-gray-600"
        >
            読み込んでいます…
        </p>

        <div
            v-else-if="!data"
            role="alert"
        >
            <h1 class="text-xl font-semibold">
                {{ linkDead ? 'ページが見つかりません' : 'ページを読み込めませんでした' }}
            </h1>
            <p class="mt-2">
                {{ linkDead ? 'リンクが正しいか確認してください。開けない場合は、開発担当者にお問い合わせください。' : '時間をおいて、もう一度お試しください。' }}
            </p>
        </div>

        <div
            v-else
            class="space-y-5"
        >
            <h1 class="text-xl font-semibold leading-snug">
                {{ data.data.project_name }}
            </h1>

            <p
                v-show="message && !failed"
                ref="messageEl"
                class="flex items-center gap-2 rounded-md bg-green-50 px-4 py-3 text-sm font-medium text-green-900 outline-none ring-1 ring-green-300"
                role="status"
                tabindex="-1"
            >
                <UiIcon name="check" />
                {{ failed ? '' : message }}
            </p>
            <!-- 答えられる質問が残っていないと下のバーが無いので、送れなかったことをここに出す -->
            <p
                v-if="failed && message && !answerable.length"
                class="rounded-md bg-red-50 px-4 py-3 text-sm text-red-900 ring-1 ring-red-300"
                role="alert"
            >
                {{ message }}
            </p>
            <p
                v-if="linkDead"
                class="rounded-md bg-red-50 px-4 py-3 text-sm text-red-900 ring-1 ring-red-300"
                role="alert"
            >
                このリンクは使用できなくなりました。開発担当者にお問い合わせください。
            </p>
            <p
                v-if="!draftsKept"
                class="rounded-md bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-300"
                role="status"
            >
                このブラウザでは、入力した内容を保存できません。ページを閉じる前に送信してください。
            </p>

            <p
                v-if="!questions.length"
                class="card px-4 py-10 text-center text-sm"
            >
                現在、回答が必要な質問はありません。
            </p>
            <template v-else>
                <div
                    class="flex flex-wrap gap-1.5"
                    role="group"
                    aria-label="状態で絞り込む"
                >
                    <button
                        v-for="item in filters"
                        :key="item.value"
                        type="button"
                        :aria-pressed="filter === item.value"
                        class="inline-flex cursor-pointer items-center gap-1.5 rounded px-3 py-1.5 text-sm ring-1 ring-inset focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600"
                        :class="filter === item.value ? 'bg-primary text-white ring-primary' : 'bg-white text-gray-700 ring-gray-300 hover:bg-gray-100'"
                        @click="setFilter(item.value)"
                    >
                        {{ item.label }}
                        <span class="text-xs tabular-nums opacity-70">{{ item.count }}</span>
                    </button>
                </div>

                <p
                    v-if="!groups.length"
                    class="card px-4 py-10 text-center text-sm"
                >
                    {{ EMPTY_TEXT[filter] }}
                </p>
                <details
                    v-for="group in groups"
                    :key="group.key"
                    class="group card overflow-hidden"
                    :open="!folded.has(group.key)"
                    @toggle="onFold(group.key, $event)"
                >
                    <summary class="flex min-h-11 cursor-pointer list-none items-center gap-2 px-4 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-blue-600 [&::-webkit-details-marker]:hidden">
                        <UiIcon
                            name="back"
                            class="rotate-180 group-open:-rotate-90"
                        />
                        <h2 class="text-sm font-semibold">
                            {{ group.label }}
                        </h2>
                        <span class="rounded-full bg-gray-100 px-1.5 text-xs tabular-nums text-gray-600">{{ group.questions.length }}</span>
                    </summary>
                    <ul class="divide-y divide-gray-100 border-t border-gray-100">
                        <AnswerQuestion
                            v-for="question in group.questions"
                            :key="question.id"
                            :question="question"
                            :opened="openedId === question.id"
                            :soon="group.key === 'soon'"
                            :asking="askingId === question.id"
                            :disabled="sending"
                            @toggle="toggle(question, $event)"
                            @write="onWrite(question, $event)"
                        />
                    </ul>
                </details>

                <div
                    v-if="answerable.length"
                    ref="barEl"
                    data-bottom-bar
                    class="card sticky bottom-0 z-10 flex flex-wrap items-center gap-2 px-4 py-3 max-lg:-mx-4 max-lg:rounded-none"
                >
                    <p
                        v-if="failed && message"
                        class="basis-full text-sm text-red-700"
                        role="alert"
                    >
                        {{ message }}
                    </p>
                    <input
                        v-model="name"
                        type="text"
                        autocomplete="name"
                        maxlength="255"
                        aria-label="お名前（任意）"
                        placeholder="お名前（任意）"
                        class="block min-w-0 flex-1 rounded border-0 px-3 py-2 ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600"
                        :disabled="sending"
                    >
                    <BaseButton
                        :loading="sending"
                        @click="submit"
                    >
                        {{ sending ? '送信中…' : ready.length ? `${ready.length} 件を送信` : '送信' }}
                    </BaseButton>
                </div>
            </template>
        </div>
    </section>
</template>

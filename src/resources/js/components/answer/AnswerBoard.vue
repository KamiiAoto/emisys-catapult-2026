<script setup>
// 付箋のボード（#233）。質問が黄色い付箋、お客様の答えがピンクの付箋になる。
// 付箋を押すと開き、選ぶと閉じる。右上のフォルダに集めて、まとめて送る。
// 出すのは質問文・選択肢・期限だけ。仮置きの理由やほかの候補は出さない（AI が質問文と選択肢に入れてある＝2026-12-08 の決定）
import { computed, nextTick, onMounted, onUnmounted, ref } from 'vue';
import { answerText, hasAnswer, isDead, useAnswerBoard } from '../../composables/useAnswerBoard';
import { formatDeadline } from '../../utils/datetime';
import { arrowKey, shortcutKey } from '../../utils/shortcutKey';
import AnswerFolder from './AnswerFolder.vue';
import AnswerHelp from './AnswerHelp.vue';
import AnswerNoteDialog from './AnswerNoteDialog.vue';

const props = defineProps({
    token: { type: String, required: true },
});

const {
    data, error, notes, wall, box, ready, sent, answered, blank, sending, draftsKept, write, put, takeOut, gather, send,
} = useAnswerBoard(props.token);

const projectName = computed(() => data.value?.data.project_name ?? '');
const linkDead = computed(() => error.value?.status === 404);

// 期限は質問ごと。全部同じなら上に 1 つだけ、違えば付箋ごとに出す
const deadlines = computed(() => [...new Set(notes.value.filter((n) => !n.sent && !isDead(n)).map((n) => formatDeadline(n.expiresAt)))]);

const TAGS = { expired: '期限切れ', answered: '回答済み', arrived: '回答済み', closed: '取り下げ', link: '送信不可' };

const name = ref('');
const message = ref('');
const folderOpen = ref(false);
const opened = ref(null);
// 何も答えずに「送信」を押したとき：最初の空の付箋を、注意の文と一緒に開く。答えたら、そのままフォルダに入れる
const asking = ref(false);

const wallEl = ref(null);
const messageEl = ref(null);
const folderEl = ref(null);
const helpEl = ref(null);
const noteEl = (id) => wallEl.value?.querySelector(`[data-note="${id}"]`);

const calm = window.matchMedia('(prefers-reduced-motion: reduce)');
// 付箋が壁とフォルダの間を動いて見えるように、画面の変化をつなぐ。使えないブラウザでは、すぐに変わる
async function move(change) {
    const update = async () => {
        change();
        await nextTick();
    };
    if (!document.startViewTransition || calm.matches) {
        await update();
        return;
    }
    await document.startViewTransition(update).updateCallbackDone;
}

// 押した物が消えたり動いたりした直後は、同じ所を続けて押した 2 回目を受け付けない（下にあった、別の付箋に当たる）。
// 離れた所なら、次の付箋を選んだとみなして、すぐに受け付ける。キーで押したとき（detail が 0）は別
const JUST_MOVED_MS = 500;
const SAME_PLACE_PX = 48;
let pressed = { x: 0, y: 0 };
let moved = { at: -Infinity, x: 0, y: 0 };
function rememberPress(event) {
    pressed = { x: event.clientX, y: event.clientY };
}
function justMoved() {
    moved = { at: performance.now(), ...pressed };
}
const isDoublePress = (event) => Boolean(event?.detail)
    && performance.now() - moved.at < JUST_MOVED_MS
    && Math.hypot(event.clientX - moved.x, event.clientY - moved.y) < SAME_PLACE_PX;

function open(note, event) {
    if (isDoublePress(event)) {
        return;
    }
    lastId = note.id;
    opened.value = note;
}

// 最後に選んだ付箋。余白を押すなどして、どの付箋も選んでいないときに、キーを押したらここへ戻る
let lastId = null;

// from：選んだ選択肢（書いただけなら書いた欄）があった場所。そこから付箋へ、答えが飛んで貼られる。
// onward：閉じるのを待たずに押された次のキー（向き、または folder）か、次に押された場所（x・y）。閉じた後に続けて動く
async function close(from, onward) {
    const note = opened.value;
    const toFolder = asking.value && hasAnswer(note) && !isDead(note);
    opened.value = null;
    asking.value = false;
    justMoved();
    if (toFolder) {
        put(note);
    }
    await nextTick();
    if (note.boxed) {
        folderEl.value.focus();
        return;
    }
    const el = noteEl(note.id);
    el?.focus({ preventScroll: true });
    const answer = el?.querySelector('[data-answer]');
    if (from && answer && !calm.matches) {
        const to = answer.getBoundingClientRect();
        answer.animate(
            [{ translate: `${from.left - to.left}px ${from.top - to.top}px` }, { translate: '0 0' }],
            { duration: 300, easing: 'cubic-bezier(.3,.7,.3,1)' },
        );
    }
    if (onward?.x !== undefined) {
        document.elementFromPoint(onward.x, onward.y)?.closest('button')?.click();
    } else if (onward === 'folder') {
        openFolder();
    } else if (onward && el) {
        noteToward(el, onward)?.focus();
    }
}

async function toggleFolder() {
    if (sending.value) {
        return;
    }
    if (folderOpen.value) {
        folderOpen.value = false;
        return;
    }
    await openFolder();
}

// 答えた付箋を集めて、フォルダを開く（もう開いていれば、集めるだけ）
async function openFolder() {
    message.value = '';
    await move(() => {
        gather();
        folderOpen.value = true;
    });
    folderEl.value?.focusSend();
}

async function backToWall(note, event) {
    if (isDoublePress(event)) {
        return;
    }
    justMoved();
    await move(() => takeOut(note));
    noteEl(note.id)?.focus({ preventScroll: true });
}

async function submit() {
    if (sending.value) {
        return;
    }
    if (!ready.value.length) {
        if (answered.value.length) {
            await move(gather);
        } else if (blank.value.length) {
            asking.value = true;
            opened.value = blank.value[0];
        }
        return;
    }
    message.value = '';
    const { ok, arrived, ng } = await send(name.value);
    const left = answered.value.length;
    message.value = !ng.length && !arrived && !wall.value.length
        ? '回答を送信しました。ご協力ありがとうございました。'
        : [
            ok && `${ok} 件の回答を送信しました。`,
            arrived && `${arrived} 件の回答は届いています。`,
            ng.length && `${ng.length} 件は送信できませんでした。`,
            left && `未送信の回答が ${left} 件あります。`,
        ].filter(Boolean).join('');
    if (ng.length) {
        await nextTick();
        folderEl.value?.focusNote(ng[0].id);
        return;
    }
    folderOpen.value = false;
    justMoved();
    await nextTick();
    window.scrollTo(0, 0);
    messageEl.value?.focus({ preventScroll: true });
}

// 矢印キー（h・j・k・l も同じ）で付箋を移る。左右は隣、上下は、上か下の段でいちばん近い付箋
function noteToward(from, key) {
    const all = [...wallEl.value.querySelectorAll('[data-note]')];
    const index = all.indexOf(from);
    if (key === 'ArrowLeft' || key === 'ArrowRight') {
        return all[index + (key === 'ArrowRight' ? 1 : -1)];
    }
    const center = (el) => {
        const box = el.getBoundingClientRect();
        return { x: box.left + box.width / 2, y: box.top + box.height / 2 };
    };
    const at = center(from);
    const sign = key === 'ArrowDown' ? 1 : -1;
    // 付箋は少し傾いていて、同じ段でも高さが数 px ずれる。それより離れた物だけを別の段とみなす
    const far = (el) => (center(el).y - at.y) * sign;
    const distance = (el) => far(el) * 10 + Math.abs(center(el).x - at.x);
    return all.filter((el) => far(el) > 40).sort((a, b) => distance(a) - distance(b))[0];
}

// ショートカットキー。開いた付箋の中のキーは AnswerNoteDialog、フォルダの中の上下は AnswerFolder が受ける。
// Ctrl（Mac は ⌘）+ Enter は「次へ進む」：書き終える → フォルダを開く → 送る。1 回ごとに止まるので、見る前に送られない
function onKeydown(event) {
    if (event.defaultPrevented || event.isComposing || !data.value || document.querySelector('dialog[open]')) {
        return;
    }
    const mod = event.ctrlKey || event.metaKey;
    if (event.key === 'Enter' && mod) {
        event.preventDefault();
        if (!event.repeat && notes.value.length) {
            (folderOpen.value ? submit : toggleFolder)();
        }
        return;
    }
    if (mod || event.altKey || event.target.closest('input, textarea')) {
        return;
    }
    if (shortcutKey(event) === '?') {
        event.preventDefault();
        helpEl.value.show();
        return;
    }
    const arrow = arrowKey(event);
    if (!arrow || (!wall.value.length && !folderOpen.value)) {
        return;
    }
    event.preventDefault();
    const from = event.target.closest('[data-note]');
    if (from) {
        noteToward(from, arrow)?.focus();
    } else if (folderOpen.value) {
        folderEl.value.focusSend();
    } else {
        (noteEl(lastId) ?? wallEl.value.querySelector('[data-note]')).focus();
    }
}

// Enter を押したままにすると、開いた先のボタン（「3 件を送信」など）まで続けて押してしまうので、2 回目からは止める
function stopRepeat(event) {
    if (event.repeat && ['Enter', ' '].includes(event.key) && event.target.closest('button, summary')) {
        event.preventDefault();
    }
}

onMounted(() => {
    document.addEventListener('keydown', onKeydown);
    document.addEventListener('pointerdown', rememberPress, true);
});
onUnmounted(() => {
    document.removeEventListener('keydown', onKeydown);
    document.removeEventListener('pointerdown', rememberPress, true);
});
</script>

<template>
    <div
        class="board"
        @keydown.capture="stopRepeat"
    >
        <p
            v-if="!data && !error"
            class="page"
        >
            読み込み中…
        </p>

        <div
            v-else-if="!data"
            class="page"
            role="alert"
        >
            <h1>{{ linkDead ? 'ページが見つかりません' : 'ページを読み込めませんでした' }}</h1>
            <p>{{ linkDead ? 'リンクが正しいか確認してください。開けない場合は、開発担当者にお問い合わせください。' : '時間をおいて、もう一度お試しください。' }}</p>
        </div>

        <template v-else>
            <AnswerFolder
                v-if="notes.length"
                ref="folderEl"
                v-model:name="name"
                :open="folderOpen"
                :box="box"
                :ready="ready.length"
                :can-send="ready.length + answered.length + blank.length > 0"
                :calling="answered.length > 0 && !ready.length"
                :sent="sent"
                :sending="sending"
                :message="folderOpen ? message : ''"
                @toggle="toggleFolder"
                @close="folderOpen = false"
                @send="submit"
                @back="backToWall"
                @view="open"
            />

            <div class="page">
                <header :class="{ beside: notes.length }">
                    <h1>{{ projectName }}</h1>
                    <p v-if="deadlines.length === 1">
                        回答期限：{{ deadlines[0] }}
                    </p>
                </header>

                <p
                    v-show="message && !folderOpen"
                    ref="messageEl"
                    class="message"
                    role="status"
                    tabindex="-1"
                >
                    {{ folderOpen ? '' : message }}
                </p>
                <p
                    v-if="linkDead"
                    class="message"
                    role="alert"
                >
                    このリンクは使用できなくなりました。開発担当者にお問い合わせください。
                </p>
                <p
                    v-if="!draftsKept"
                    class="message"
                    role="status"
                >
                    このブラウザでは、入力した内容を保存できません。ページを閉じる前に送信してください。
                </p>
                <p v-if="!notes.length">
                    現在、回答が必要な質問はありません。
                </p>

                <h2
                    v-if="wall.length"
                    class="sr-only"
                >
                    質問 {{ wall.length }} 件
                </h2>
                <ol
                    ref="wallEl"
                    class="wall"
                    @focusin="lastId = Number($event.target.dataset.note)"
                >
                    <li
                        v-for="note in wall"
                        :key="note.id"
                        class="note"
                        :class="{ dead: isDead(note) }"
                        :style="{ viewTransitionName: `note-${note.id}` }"
                    >
                        <button
                            type="button"
                            :data-note="note.id"
                            aria-haspopup="dialog"
                            @click="open(note, $event)"
                        >
                            <span
                                v-if="isDead(note)"
                                class="tag"
                            >{{ TAGS[note.err] }}</span>
                            <span class="question">{{ notes.indexOf(note) + 1 }}．{{ note.question }}</span>
                            <span
                                v-if="deadlines.length > 1 && !isDead(note)"
                                class="until"
                            >回答期限：{{ formatDeadline(note.expiresAt) }}</span>
                            <span
                                v-if="hasAnswer(note)"
                                class="answer"
                                data-answer
                            ><span>{{ answerText(note) }}</span></span>
                        </button>
                    </li>
                </ol>
            </div>

            <AnswerHelp ref="helpEl" />
            <AnswerNoteDialog
                v-if="opened"
                :key="opened.id"
                :note="opened"
                :asking="asking"
                @write="write(opened, $event)"
                @close="close"
            />
        </template>
    </div>
</template>

<style scoped>
/* 色はここだけに書く。中の部品（フォルダ・開いた付箋・使い方）も、この変数を使う。
   ほかの画面とそろうように app.css の色を使う。付箋の黄色とピンクだけは app.css に無いので、鮮やかさを抑えた値をここで決める */
.board {
    --wall: var(--color-gray-100);
    --ink: var(--color-gray-900);
    --note: oklch(91% 0.1 96);
    --answer: oklch(87% 0.055 0);
    --dead: var(--color-gray-200);
    --folder: var(--color-primary);
    --red: var(--color-red-700);
    --hand: 600 1.1875rem/1.5 'Klee One', 'Hiragino Maru Gothic ProN', 'BIZ UDPGothic', cursive;

    min-height: 100vh;
    min-height: 100dvh;
    overflow-x: clip;
    background: var(--wall);
    color: var(--ink);
    font-weight: 500;
    line-height: 1.7;
}

/* :where：中の部品が、それぞれの色や「枠なし」で上書きできるように弱くする */
:where(.board) :deep(:focus-visible) {
    outline: 3px solid var(--ink);
    outline-offset: 3px;
}

.board :deep(button:not(:disabled)) {
    cursor: pointer;
}

.page {
    max-width: 1240px;
    margin: auto;
    padding: 28px 28px 96px;
}

header {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: end;
    gap: 4px 32px;
    min-height: 66px;
    margin-bottom: 20px;
}

/* 右上のフォルダと重ならないように空ける */
header.beside {
    padding-inline-end: 8.5rem;
}

h1 {
    font-size: 1.75rem;
    font-weight: 900;
    line-height: 1.35;
    overflow-wrap: anywhere;
}

.message {
    margin-bottom: 20px;
    padding: 14px 20px;
    background: #fff;
    font-size: 1.125rem;
    font-weight: 700;
}

.wall {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(min(100%, 13.5rem), 1fr));
    gap: 22px;
}

.note {
    position: relative;
    display: flex;
    min-height: 14rem;
    background: var(--note);
    box-shadow: 0 1px 0 #0002, 0 14px 14px -10px rgb(30 30 28 / 0.5);
}

.note:hover {
    box-shadow: 0 1px 0 #0002, 0 20px 18px -10px rgb(30 30 28 / 0.6);
}

.note:nth-child(5n + 1) { rotate: -1.2deg; }
.note:nth-child(5n + 2) { rotate: 0.9deg; }
.note:nth-child(5n + 4) { rotate: 1.5deg; }
.note:nth-child(5n) { rotate: -0.6deg; }

.note::before {
    content: '';
    position: absolute;
    inset: 0 0 auto;
    height: 26px;
    background: #00000012;
    pointer-events: none;
}

.note.dead {
    background: var(--dead);
}

.note button {
    /* キーで移ったとき、右上のフォルダの下に隠れない位置まで動かす */
    scroll-margin: 110px 0 24px;
    display: flex;
    flex: 1;
    flex-direction: column;
    gap: 6px;
    min-width: 0;
    padding: 36px 14px 12px;
    font-weight: 700;
    line-height: 1.5;
    text-align: start;
    overflow-wrap: anywhere;
}

.note button:focus-visible {
    outline-offset: -4px;
}

.question,
.answer span {
    display: -webkit-box;
    overflow: hidden;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 5;
    white-space: pre-line;
}

.until {
    font-size: 0.8125rem;
}

.tag {
    align-self: start;
    padding: 0 8px;
    background: #fff;
    font-size: 0.875rem;
}

.answer {
    z-index: 1;
    margin: auto -2px 4px 10px;
    padding: 8px 10px;
    background: var(--answer);
    box-shadow: 0 1px 0 #0002, 0 7px 8px -5px rgb(30 30 28 / 0.56);
    font: var(--hand);
    rotate: 1.4deg;
}

.answer span {
    -webkit-line-clamp: 3;
}

@media (max-width: 860px) {
    .page {
        padding: 20px 16px 88px;
    }

    header.beside {
        padding-inline-end: 7rem;
    }

    h1 {
        font-size: 1.5rem;
    }

    .wall {
        grid-template-columns: repeat(auto-fill, minmax(min(100%, 10rem), 1fr));
        gap: 14px;
    }

    .note {
        min-height: 13.25rem;
    }

    .note button {
        padding-inline: 10px;
        font-size: 0.9375rem;
    }
}
</style>

<script setup>
// 付箋のボード（#233）。質問が黄色い付箋、お客様の答えがピンクの付箋になる。
// 付箋を押すと開き、選ぶと閉じる。右上のフォルダに集めて、まとめて送る。
// 付箋は好きな位置へ動かせて、重ねると束になる（#234。置き場所は useAnswerLayout、つかむ操作は useNoteDrag）
// 出すのは質問文・選択肢・期限だけ。仮置きの理由やほかの候補は出さない（AI が質問文と選択肢に入れてある＝2026-12-08 の決定）
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { hasAnswer, isDead, useAnswerBoard } from '../../composables/useAnswerBoard';
import { useAnswerLayout } from '../../composables/useAnswerLayout';
import { useNoteDrag } from '../../composables/useNoteDrag';
import { formatDeadline } from '../../utils/datetime';
import { arrowKey, shortcutKey } from '../../utils/shortcutKey';
import AnswerFolder from './AnswerFolder.vue';
import AnswerHelp from './AnswerHelp.vue';
import AnswerNote from './AnswerNote.vue';
import AnswerNoteDialog from './AnswerNoteDialog.vue';
import AnswerTape from './AnswerTape.vue';

const props = defineProps({
    token: { type: String, required: true },
});

const {
    data, error, notes, wall, box, ready, sent, answered, blank, sending, draftsKept, write, put, takeOut, gather, send,
} = useAnswerBoard(props.token);
const { size, items, places, height, padNotes, resize, moveTo, join, rename, deal, justRefilled, hold, putBack } = useAnswerLayout(notes, wall);

const projectName = computed(() => data.value?.data.project_name ?? '');
const linkDead = computed(() => error.value?.status === 404);

// 期限は質問ごと。全部同じなら上に 1 つだけ、違えば付箋ごとに出す
const deadlines = computed(() => [...new Set(notes.value.filter((n) => !n.sent && !isDead(n)).map((n) => formatDeadline(n.expiresAt)))]);

// ボードに残っている付箋の数（まだ並べていない分も入れる）
const left = computed(() => items.value.reduce((sum, item) => sum + item.notes.length, padNotes.value.length));
const deadlineOf = (note) => (deadlines.value.length > 1 ? formatDeadline(note.expiresAt) : '');
const numberOf = (note) => notes.value.indexOf(note) + 1;

// 付箋は、少しずつ傾けて貼る。束は、名前を読みやすいように傾けない
const TILTS = [-1.2, 0.9, 0, 1.5, -0.6];
function placeStyle(item) {
    const { x, y, z } = places.value.get(item.key);
    return { left: `${x}px`, top: `${y}px`, zIndex: z, rotate: item.isGroup ? undefined : `${TILTS[(numberOf(item.notes[0]) - 1) % 5]}deg` };
}

const name = ref('');
const message = ref('');
const folderOpen = ref(false);
const opened = ref(null);
// 何も答えずに「送信」を押したとき：最初の空の付箋を、注意の文と一緒に開く。答えたら、そのままフォルダに入れる
const asking = ref(false);

const boardEl = ref(null);
const wallEl = ref(null);
const fieldEl = ref(null);
const messageEl = ref(null);
const folderEl = ref(null);
const helpEl = ref(null);
const noteEl = (id) => wallEl.value?.querySelector(`[data-note="${id}"]`);

// ボードの幅が変わったら、並べ方を決め直す
const observer = new ResizeObserver(([entry]) => requestAnimationFrame(() => resize(entry.target)));
watch(wallEl, (el) => {
    observer.disconnect();
    if (el) {
        resize(el);
        observer.observe(el);
    }
});
onUnmounted(() => observer.disconnect());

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
    // フォルダに入れると、残りの付箋が動いて別の物が来ることがあるので、押された物は先に調べる
    const isPress = onward?.x !== undefined;
    const next = isPress ? document.elementFromPoint(onward.x, onward.y)?.closest('button') : null;
    opened.value = null;
    asking.value = false;
    justMoved();
    if (toFolder) {
        hold();
        put(note);
    }
    await nextTick();
    const el = noteEl(note.id);
    if (note.boxed) {
        folderEl.value.focus();
    } else {
        el?.focus({ preventScroll: true });
    }
    const answer = el?.querySelector('[data-answer]');
    if (from && answer && !calm.matches) {
        const to = answer.getBoundingClientRect();
        answer.animate(
            [{ translate: `${from.left - to.left}px ${from.top - to.top}px` }, { translate: '0 0' }],
            { duration: 300, easing: 'cubic-bezier(.3,.7,.3,1)' },
        );
    }
    if (next) {
        // 束の残りが 1 枚になると、付箋の要素は作り直されるので、番号で探し直す
        const id = next.dataset.note;
        (id ? noteEl(id) : next)?.click();
    } else if (onward === 'folder') {
        openFolder();
    } else if (onward && !isPress && el) {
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

// 答えた付箋を集めて、フォルダを開く（もう開いていれば、集めるだけ）。送っている間は、フォルダの中身を変えない
async function openFolder() {
    if (sending.value) {
        return;
    }
    message.value = '';
    await move(() => {
        collect();
        folderOpen.value = true;
    });
    folderEl.value?.focusSend();
}

function collect() {
    hold();
    gather();
}

// 答えが無い付箋を送ろうとしたとき：注意の文と一緒に開く
function ask(note) {
    deal([note.id]);
    asking.value = true;
    opened.value = note;
}

// 付箋・束の名前・残りの束のどれでも、続けて押した 2 回目は受け付けない
function guard(event) {
    if (isDoublePress(event)) {
        event.preventDefault();
        event.stopPropagation();
    }
}

// 残りから次の付箋を並べる。最後の 1 枚が無くなって、自動で並んだ直後に押したときは、もう一度は並べず、並んだ付箋を見せる
async function dealMore() {
    const id = justRefilled(JUST_MOVED_MS) ?? padNotes.value[0].id;
    justMoved();
    if (padNotes.value[0]?.id === id) {
        await move(() => deal());
    }
    const el = noteEl(id);
    el?.focus({ preventScroll: true });
    el?.scrollIntoView({ block: 'nearest' });
}

// 1 枚だけの束の名前を消すと、束がただの付箋に戻る。キーで消したときは、その付箋を選んだままにする
async function renameGroup({ group, notes: [first] }, value, byKey) {
    rename(group.id, value);
    await nextTick();
    if (byKey && !wallEl.value.querySelector(`[data-tape="${group.id}"]`)) {
        noteEl(first.id)?.focus({ preventScroll: true });
    }
}

// つかんだ物を離したとき。フォルダの上なら中へ入れ、ほかの付箋の上なら束にし、それ以外は、その場所に置く
const { dragging, over } = useNoteDrag(boardEl, ({ key, to, onto, left, top }) => {
    const id = key === 'pad' ? padNotes.value[0]?.id : Number(key.slice('note:'.length));
    if (to === 'folder') {
        const group = items.value.find((item) => item.key === key && item.isGroup);
        putAll(group ? group.notes : wall.value.filter((n) => n.id === id));
        return;
    }
    const target = key === 'pad' ? `note:${id}` : key;
    if (onto) {
        join(target, onto);
        return;
    }
    const box = fieldEl.value.getBoundingClientRect();
    moveTo(target, left - box.left, top - box.top);
});

function putAll(list) {
    // 送っている間は、フォルダの中身を変えない
    if (sending.value) {
        return;
    }
    const alive = list.filter((n) => !isDead(n));
    const ready = alive.filter(hasAnswer);
    message.value = '';
    if (ready.length) {
        hold();
        ready.forEach(put);
    } else if (alive.length) {
        ask(alive[0]);
    }
}

// Shift + 矢印で、選んでいる付箋か束を動かす。Shift + Enter で、重なっている物と束にする
const STEP_PX = 24;
const STEPS = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] };
async function moveByKey(event) {
    const handle = event.target.closest('[data-grab]');
    const item = event.target.closest('[data-item]');
    const step = STEPS[event.key];
    if (!handle || !item || !(step || event.key === 'Enter')) {
        return;
    }
    event.preventDefault();
    const key = handle.dataset.grab;
    const at = places.value.get(key) ?? places.value.get(item.dataset.item);
    if (!at) {
        return;
    }
    let now = key;
    if (step) {
        moveTo(key, at.x + step[0] * STEP_PX, at.y + step[1] * STEP_PX);
    } else {
        const onto = overlapping(key);
        if (!onto || event.repeat) {
            return;
        }
        now = join(key, onto);
    }
    await nextTick();
    const [kind, id] = now.split(':');
    const el = wallEl.value.querySelector(kind === 'note' ? `[data-note="${id}"]` : `[data-tape="${id}"]`);
    el?.focus({ preventScroll: true });
    el?.scrollIntoView({ block: 'nearest' });
}

// いちばん大きく重なっている物
function overlapping(key) {
    const all = [...wallEl.value.querySelectorAll('[data-item]')];
    const own = all.find((el) => el.dataset.item === key)?.getBoundingClientRect();
    if (!own) {
        return '';
    }
    const area = (el) => {
        const box = el.getBoundingClientRect();
        return Math.max(0, Math.min(own.right, box.right) - Math.max(own.left, box.left))
            * Math.max(0, Math.min(own.bottom, box.bottom) - Math.max(own.top, box.top));
    };
    // 付箋の傾きで、隣の角がわずかに触れているだけの物は数えない
    const [top] = all.filter((el) => el.dataset.item !== key && area(el) > own.width * STEP_PX / 2).sort((a, b) => area(b) - area(a));
    return top?.dataset.item ?? '';
}

async function backToWall(note, event) {
    if (isDoublePress(event)) {
        return;
    }
    justMoved();
    await move(() => {
        hold();
        takeOut(note);
        putBack(note.id);
    });
    noteEl(note.id)?.focus({ preventScroll: true });
}

async function submit() {
    if (sending.value) {
        return;
    }
    if (!ready.value.length) {
        if (answered.value.length) {
            await move(collect);
        } else if (blank.value.length) {
            ask(blank.value[0]);
        }
        return;
    }
    message.value = '';
    const { ok, arrived, ng } = await send(name.value);
    const unsent = answered.value.length;
    message.value = !ng.length && !arrived && !left.value
        ? '回答を送信しました。ご協力ありがとうございました。'
        : [
            ok && `${ok} 件の回答を送信しました。`,
            arrived && `${arrived} 件の回答は届いています。`,
            ng.length && `${ng.length} 件は送信できませんでした。`,
            unsent && `未送信の回答が ${unsent} 件あります。`,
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

// 矢印キー（h・j・k・l も同じ）で、付箋・束の名前・残りの付箋を移る。
// 左右は、見た目の順（上の段から、左から右）で隣へ。細かく重ねても、左右だけで必ず全部に行ける。上下は、いちばん近い物へ
const STOPS = '[data-note], [data-tape], [data-pad]';
function noteToward(from, key) {
    const all = [...wallEl.value.querySelectorAll(STOPS)].map((el) => {
        const box = el.getBoundingClientRect();
        return { el, x: box.left + box.width / 2, y: box.top + box.height / 2 };
    });
    const at = all.find(({ el }) => el === from);
    const sign = ['ArrowDown', 'ArrowRight'].includes(key) ? 1 : -1;
    if (key === 'ArrowLeft' || key === 'ArrowRight') {
        const order = [];
        let row = [];
        for (const stop of all.sort((a, b) => a.y - b.y)) {
            if (row.length && stop.y - row[0].y > size.value.h / 2) {
                order.push(...row.sort((a, b) => a.x - b.x));
                row = [];
            }
            row.push(stop);
        }
        order.push(...row.sort((a, b) => a.x - b.x));
        return order[order.indexOf(at) + sign]?.el;
    }
    // 付箋は少し傾いていて、同じ段でも高さが数 px ずれる。それより離れた物だけを別の段とみなす
    const far = (stop) => (stop.y - at.y) * sign;
    const distance = (stop) => far(stop) * 10 + Math.abs(stop.x - at.x);
    return all.filter((stop) => far(stop) > size.value.level).sort((a, b) => distance(a) - distance(b))[0]?.el;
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
    if (event.shiftKey && (event.key === 'Enter' || STEPS[event.key])) {
        moveByKey(event);
        return;
    }
    if (shortcutKey(event) === '?') {
        event.preventDefault();
        helpEl.value.show();
        return;
    }
    const arrow = arrowKey(event);
    if (!arrow || (!left.value && !folderOpen.value)) {
        return;
    }
    event.preventDefault();
    const from = event.target.closest(STOPS);
    if (from) {
        noteToward(from, arrow)?.focus();
    } else if (folderOpen.value) {
        folderEl.value.focusSend();
    } else {
        (noteEl(lastId) ?? wallEl.value.querySelector(STOPS)).focus();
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
        ref="boardEl"
        class="board"
        data-drop="wall"
        :style="{ '--w': `${size.w}px`, '--h': `${size.h}px`, '--tape': `${size.tape}px`, '--strip': `${size.strip}px` }"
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
                :over="over === 'folder'"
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
                    v-if="left"
                    class="sr-only"
                >
                    質問 {{ left }} 件
                </h2>
                <div
                    ref="wallEl"
                    class="wall"
                    @click.capture="guard"
                    @focusin="lastId = Number($event.target.dataset.note) || lastId"
                >
                    <button
                        v-if="padNotes.length"
                        type="button"
                        class="pad"
                        :class="{ lifted: dragging === 'pad' }"
                        data-pad
                        data-grab="pad"
                        data-item="pad"
                        @click="dealMore"
                    >
                        <span class="question">{{ numberOf(padNotes[0]) }}．{{ padNotes[0].question }}</span>
                        <b>残り {{ padNotes.length }} 件</b>
                    </button>
                    <ol
                        ref="fieldEl"
                        class="field"
                        :style="{ height: `${height}px` }"
                    >
                        <template
                            v-for="item in items"
                            :key="item.key"
                        >
                            <li
                                v-if="item.isGroup"
                                class="group"
                                :class="{ lifted: dragging === item.key, join: over === item.key }"
                                :style="placeStyle(item)"
                                :data-item="item.key"
                            >
                                <AnswerTape
                                    :group-id="item.group.id"
                                    :name="item.group.name"
                                    @rename="(...args) => renameGroup(item, ...args)"
                                />
                                <ol>
                                    <AnswerNote
                                        v-for="(note, index) in item.notes"
                                        :key="note.id"
                                        :note="note"
                                        :number="numberOf(note)"
                                        :until="deadlineOf(note)"
                                        :covered="index < item.notes.length - 1"
                                        :class="{ lifted: dragging === `note:${note.id}` }"
                                        @open="open"
                                    />
                                </ol>
                            </li>
                            <AnswerNote
                                v-else
                                :note="item.notes[0]"
                                :number="numberOf(item.notes[0])"
                                :until="deadlineOf(item.notes[0])"
                                :class="{ lifted: dragging === item.key, join: over === item.key }"
                                :style="placeStyle(item)"
                                :data-item="item.key"
                                @open="open"
                            />
                        </template>
                    </ol>
                </div>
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
    /* 付箋の重なりの順を、ボードの中に閉じる（フォルダや「？」の上に出さない） */
    isolation: isolate;
}

/* いちばん下の付箋より下にも置けるように、空きを残す */
.field {
    position: relative;
    box-sizing: content-box;
    padding-bottom: 6rem;
}

.field > * {
    position: absolute;
}

.group {
    width: var(--w);
}

.wall :deep([data-grab]) {
    user-select: none;
    -webkit-user-select: none;
    -webkit-touch-callout: none;
}

.lifted {
    opacity: 0.3;
}

.join {
    outline: 5px solid #fff;
    outline-offset: 3px;
}

/* つかんで運んでいる付箋の写し（useNoteDrag が足す） */
.ghost {
    position: fixed;
    inset: 0 auto auto 0;
    z-index: 30;
    margin: 0;
    rotate: 4deg !important;
    pointer-events: none;
}

/* まだ並べていない付箋 */
.pad {
    display: flex;
    flex-direction: column;
    gap: 6px;
    width: var(--w);
    margin-bottom: 34px;
    padding: 12px 14px;
    background: var(--note);
    box-shadow: 0 3px 0 var(--note), 0 4px 0 #0003, 0 8px 0 var(--note), 0 9px 0 #0003, 0 13px 0 var(--note), 0 26px 16px -8px rgb(30 30 28 / 0.5);
    font-weight: 700;
    line-height: 1.5;
    text-align: start;
    overflow-wrap: anywhere;
}

.pad .question {
    display: -webkit-box;
    overflow: hidden;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 2;
}

.pad b {
    align-self: start;
    padding: 0 8px;
    background: #fff;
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
}
</style>

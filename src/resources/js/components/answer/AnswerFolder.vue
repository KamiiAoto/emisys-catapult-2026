<script setup>
// 右上のフォルダ。押すと、答えた付箋を集めて中が開き、「3 件を送信」のボタンが出る（送るまでは送られない）
import { onMounted, onUnmounted, ref } from 'vue';
import { answerText, isDead, whyText } from '../../composables/useAnswerBoard';
import { arrowKey } from '../../utils/shortcutKey';

const props = defineProps({
    open: { type: Boolean, required: true },
    box: { type: Array, required: true },
    ready: { type: Number, required: true },
    canSend: { type: Boolean, required: true },
    // 答えた付箋が壁にあるのに、まだ集めていない。フォルダの色で知らせる
    calling: { type: Boolean, required: true },
    sent: { type: Array, required: true },
    sending: { type: Boolean, required: true },
    message: { type: String, required: true },
    // 付箋を、この上まで運んできている
    over: { type: Boolean, required: true },
});
const name = defineModel('name', { type: String, required: true });
const emit = defineEmits(['toggle', 'close', 'send', 'back', 'view']);

const rootEl = ref(null);
const buttonEl = ref(null);
const sendEl = ref(null);

function focusNote(id) {
    const el = rootEl.value?.querySelector(`[data-boxed="${id}"]`);
    el?.focus({ preventScroll: true });
    el?.scrollIntoView({ block: 'nearest' });
}
defineExpose({
    focus: () => buttonEl.value?.focus({ preventScroll: true }),
    focusSend: () => (sendEl.value ?? buttonEl.value)?.focus({ preventScroll: true }),
    focusNote,
});

// 続けて 2 回押したときの 2 回目（detail が 2 以上）は受け付けない。開いてすぐ閉じる・失敗した直後に送り直すのを防ぐ
function once(event, action) {
    if (event.detail < 2 && !props.sending) {
        emit(action);
    }
}

function press(note, event) {
    if (!props.sending) {
        emit(isDead(note) ? 'view' : 'back', note, event);
    }
}

// 中の付箋・お名前・「送信」を、上下のキー（k・j も同じ）で移る（Safari の標準の設定では、Tab がボタンに止まらない）。
// お名前の欄の「下」は、ブラウザの入力候補を開くキーなので使わない
function onArrow(event) {
    const arrow = arrowKey(event);
    if (!['ArrowUp', 'ArrowDown'].includes(arrow) || (arrow === 'ArrowDown' && event.target.matches('input'))) {
        return;
    }
    // k・j ではお名前の欄を飛ばす（止まると、続けて押した k が名前に入ってしまう）
    const letter = !event.key.startsWith('Arrow');
    const stops = [...event.currentTarget.querySelectorAll(letter ? '[data-boxed], .go' : '[data-boxed], input, .go')];
    const index = stops.indexOf(event.target);
    if (index >= 0) {
        event.preventDefault();
        stops[index + (arrow === 'ArrowDown' ? 1 : -1)]?.focus();
    }
}

// フォルダの外を押すか、Esc で閉じる。開いた付箋・使い方の窓を操作しているときは閉じない
// 付箋が動いて見えるあいだ（View Transitions）は、どこを押しても html に当たるので、外を押したとみなさない
function onPointerdown(event) {
    if (event.target === document.documentElement) {
        return;
    }
    if (props.open && !props.sending && !rootEl.value.contains(event.target) && !event.target.closest('dialog')) {
        emit('close');
    }
}
function onKeydown(event) {
    // お名前を変換しているあいだの Esc は、変換をやめるキー
    if (event.isComposing) {
        return;
    }
    if (event.key === 'Escape' && props.open && !props.sending && !document.querySelector('dialog[open]')) {
        emit('close');
        buttonEl.value.focus();
    }
}
onMounted(() => {
    document.addEventListener('pointerdown', onPointerdown);
    document.addEventListener('keydown', onKeydown);
});
onUnmounted(() => {
    document.removeEventListener('pointerdown', onPointerdown);
    document.removeEventListener('keydown', onKeydown);
});
</script>

<template>
    <div class="stick">
        <div
            ref="rootEl"
            class="corner"
            data-drop="folder"
        >
            <button
                ref="buttonEl"
                type="button"
                class="folder"
                :class="{ full: ready, calling, over }"
                :aria-expanded="open"
                aria-controls="answer-folder"
                aria-keyshortcuts="Control+Enter Meta+Enter"
                @click="once($event, 'toggle')"
            >
                送信<b v-if="ready">{{ ready }}</b>
            </button>

            <section
                v-show="open"
                id="answer-folder"
                class="inside"
                aria-label="送信する回答"
                @keydown="onArrow"
            >
                <p
                    class="message"
                    role="status"
                >
                    {{ message }}
                </p>
                <ol
                    v-if="box.length"
                    class="pile"
                >
                    <li
                        v-for="note in box"
                        :key="note.id"
                        :style="{ viewTransitionName: `note-${note.id}` }"
                    >
                        <button
                            type="button"
                            :data-boxed="note.id"
                            @click="press(note, $event)"
                        >
                            <span class="sr-only">{{ isDead(note) ? '開く' : '付箋を元の場所に戻す' }}</span>
                            <span
                                v-if="note.err"
                                class="why"
                            >{{ whyText(note) }}</span>
                            <span class="question">{{ note.question }}</span>
                            <span class="answer">{{ answerText(note) }}</span>
                        </button>
                    </li>
                </ol>
                <div
                    v-else-if="canSend"
                    class="slot"
                />

                <form
                    v-if="canSend"
                    @submit.prevent
                >
                    <label>
                        お名前（任意）
                        <input
                            v-model="name"
                            type="text"
                            autocomplete="name"
                            maxlength="255"
                            :readonly="sending"
                        >
                    </label>
                    <button
                        ref="sendEl"
                        type="button"
                        class="go"
                        :aria-disabled="sending"
                        @click="once($event, 'send')"
                    >
                        {{ sending ? '送信中…' : ready ? `${ready} 件を送信` : '送信' }}
                    </button>
                </form>

                <div
                    v-if="sent.length"
                    class="sent"
                >
                    <h3>送信済み</h3>
                    <ol>
                        <li
                            v-for="note in sent"
                            :key="note.id"
                        >
                            {{ note.question }}
                            <p class="answer">
                                {{ note.sent }}
                            </p>
                        </li>
                    </ol>
                </div>
            </section>
        </div>
    </div>
</template>

<style scoped>
.stick {
    position: sticky;
    top: 0;
    z-index: 20;
    max-width: 1240px;
    height: 0;
    margin: auto;
}

.corner {
    position: absolute;
    top: 26px;
    right: 28px;
}

.folder {
    position: relative;
    display: block;
    min-width: 108px;
    min-height: 66px;
    margin-inline-start: auto;
    padding: 4px 12px;
    background: var(--folder);
    color: #fff;
    font-size: 1.125rem;
    font-weight: 900;
    box-shadow: 0 10px 14px -6px rgb(30 30 28 / 0.6);
}

.folder::before {
    content: '';
    position: absolute;
    top: -10px;
    left: 0;
    width: 44px;
    height: 11px;
    background: var(--folder);
}

/* 中の付箋が、上から少し見える */
.folder.full::after {
    content: '';
    position: absolute;
    top: -9px;
    right: 8px;
    left: 52px;
    height: 9px;
    background: var(--note);
}

.folder.calling {
    outline: 3px dashed var(--note);
    outline-offset: -7px;
}

.folder.over {
    outline: 6px solid var(--note);
    scale: 1.12;
}

.folder b {
    display: inline-block;
    min-width: 1.625rem;
    margin-inline-start: 6px;
    padding: 0 6px;
    background: var(--note);
    color: var(--ink);
    font-size: 1rem;
    line-height: 1.625;
}

.inside {
    position: absolute;
    top: calc(100% + 10px);
    right: 0;
    display: flex;
    flex-direction: column;
    gap: 16px;
    width: min(22.5rem, calc(100vw - 32px));
    max-height: calc(100dvh - 100% - 48px);
    padding: 20px;
    overflow: auto;
    overscroll-behavior: contain;
    /* キーで移った付箋が、下に留まる「送信」に隠れないようにする */
    scroll-padding-bottom: 96px;
    background: var(--folder);
    color: #fff;
    box-shadow: 0 30px 40px -12px #000a;
}

.inside :focus-visible {
    outline-color: #fff;
}

.message {
    padding: 10px 14px;
    background: #fff;
    color: var(--ink);
    font-weight: 700;
}

.message:empty {
    display: none;
}

.pile {
    display: grid;
    gap: 2px;
}

.pile li {
    min-width: 0;
    background: var(--note);
    color: var(--ink);
}

.pile li:nth-child(odd) { margin-inline-end: 6px; }
.pile li:nth-child(even) { margin-inline-start: 6px; }

.pile button {
    display: block;
    width: 100%;
    min-height: 56px;
    padding: 6px 12px 8px;
    text-align: start;
}

.pile button:focus-visible {
    outline-color: var(--ink);
    outline-offset: -4px;
}

.pile span:not(.sr-only) {
    display: block;
    overflow: hidden;
    text-overflow: ellipsis;
}

.pile .question {
    font-size: 0.8125rem;
    white-space: nowrap;
}

.why {
    color: var(--red);
    font-size: 0.9375rem;
    font-weight: 900;
}

.answer {
    margin-top: 2px;
    padding: 2px 10px;
    background: var(--answer);
    color: var(--ink);
    font: var(--hand);
    white-space: pre-line;
    overflow-wrap: anywhere;
}

.pile .answer:not(.sr-only) {
    display: -webkit-box;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 3;
}

.slot {
    flex: none;
    width: 132px;
    height: 88px;
    margin: 14px auto;
    border: 3px dashed var(--color-gray-300);
    rotate: -2deg;
}

/* 中の「送信」を、form の高さに縛られずにフォルダの下端へ留める */
form {
    display: contents;
}

input {
    display: block;
    width: 100%;
    min-height: 44px;
    margin-top: 4px;
    padding: 4px 12px;
    background: #fff;
    color: var(--ink);
}

/* 付箋が多くても、いつも見えるように下に留める。影は、後ろを通る付箋を隠すための縁 */
.go {
    position: sticky;
    bottom: -4px;
    flex: none;
    min-height: 56px;
    padding: 6px 20px;
    background: var(--note);
    color: var(--ink);
    font-size: 1.1875rem;
    font-weight: 900;
    box-shadow: 0 0 0 16px var(--folder);
}

.go:hover {
    background: #fff;
}

.sent {
    padding-top: 14px;
    border-top: 1px solid #ffffff66;
    font-size: 0.9375rem;
    overflow-wrap: anywhere;
}

.sent h3 {
    font-weight: 900;
}

.sent li {
    padding: 6px 0;
}

@media (max-width: 860px) {
    .corner {
        top: 22px;
        right: 16px;
    }

    .folder {
        min-width: 92px;
        min-height: 58px;
        font-size: 1rem;
    }
}
</style>

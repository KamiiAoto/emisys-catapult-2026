<script setup>
// 開いた付箋。選択肢を選ぶと自動で閉じる。欄に書いているときは閉じない
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { answerText, hasAnswer, isDead, whyText } from '../../composables/useAnswerBoard';
import { formatDeadline } from '../../utils/datetime';
import { arrowKey, shortcutKey } from '../../utils/shortcutKey';
import AnswerDialog from './AnswerDialog.vue';

const props = defineProps({
    note: { type: Object, required: true },
    asking: { type: Boolean, default: false },
});
const emit = defineEmits(['write', 'close']);

const field = computed(() => (props.note.options.length ? 'その他・補足' : 'ご回答'));

const dialogEl = ref(null);
const formEl = ref(null);
const textEl = ref(null);
const warning = ref('');

// 開いた直後と選んだ直後は、続けて押した 2 回目を受け付けない（付箋を 2 回押して開いたとき、下の選択肢に当たる）
const DOUBLE_MS = 400;
const CLOSE_MS = 380;
const shownAt = performance.now();
let chosenAt = -Infinity;
let closing = null;
function stay() {
    clearTimeout(closing);
    closing = null;
}
onBeforeUnmount(stay);
function closeSoon() {
    stay();
    closing = setTimeout(() => dialogEl.value?.close(), CLOSE_MS);
}

function choose(option, event) {
    const now = performance.now();
    if (event.detail && now - shownAt < DOUBLE_MS) {
        return;
    }
    const again = now - chosenAt < DOUBLE_MS;
    chosenAt = now;
    if (props.note.optionId === option.id) {
        if (again) {
            closeSoon();
            return;
        }
        // もう一度押すと外れる。ほかに答えが無いときは外さず閉じる（押し間違いで答えを消さないため）
        if (props.note.body.trim()) {
            emit('write', { optionId: null });
            return;
        }
    }
    emit('write', { optionId: option.id });
    warning.value = '';
    closeSoon();
}

// 1〜9 で選択肢を選び、上下（k・j も同じ）で移る。Ctrl（Mac は ⌘）+ Enter で書き終える
// 選んでから閉じるまでの間に押したキーは捨てず、すぐに閉じて、閉じた後の動き（onward）にする
let onward = '';
function closeAndGo(event, next) {
    event.preventDefault();
    onward = next;
    dialogEl.value.close();
}

function onKeydown(event) {
    if (event.isComposing || isDead(props.note)) {
        return;
    }
    if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
        event.preventDefault();
        if (!event.repeat) {
            closeAndGo(event, closing ? 'folder' : '');
        }
        return;
    }
    if (event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) {
        return;
    }
    const arrow = arrowKey(event);
    if (closing && arrow) {
        closeAndGo(event, arrow);
        return;
    }
    const typing = event.target === textEl.value;
    const buttons = [...formEl.value.querySelectorAll('.options button')];
    const number = shortcutKey(event);
    if (!typing && /^[1-9]$/.test(number) && buttons[number - 1]) {
        event.preventDefault();
        if (!event.repeat) {
            buttons[number - 1].focus();
            choose(props.note.options[number - 1], event);
        }
        return;
    }
    // 書いている欄の中では、先頭で「上」を押したときだけ選択肢へ戻る
    const leaving = !typing || (arrow === 'ArrowUp' && textEl.value.selectionEnd === 0);
    if (['ArrowUp', 'ArrowDown'].includes(arrow) && leaving) {
        const stops = [...buttons, textEl.value];
        const index = stops.indexOf(event.target);
        const next = index < 0 ? stops[0] : stops[index + (arrow === 'ArrowDown' ? 1 : -1)];
        event.preventDefault();
        next?.focus();
    }
}

function grow() {
    const el = textEl.value;
    if (el) {
        el.style.height = 'auto';
        el.style.height = `${el.scrollHeight + 2}px`;
    }
}

function onInput(event) {
    warning.value = '';
    emit('write', { body: event.target.value });
    grow();
}

// 選んだ選択肢（書いただけなら書いた欄）の場所。閉じた後では分からないので、閉じる前に取っておく
let place = null;
function remember() {
    const from = formEl.value?.querySelector('[aria-pressed=true]') ?? (hasAnswer(props.note) ? textEl.value : null);
    place = from?.getBoundingClientRect() ?? null;
}

onMounted(async () => {
    await nextTick();
    grow();
    if (props.asking) {
        warning.value = props.note.options.length ? `選択肢を選ぶか、「${field.value}」に入力してください。` : `「${field.value}」に入力してください。`;
        formEl.value.querySelector('button, textarea').focus();
    }
});
</script>

<template>
    <AnswerDialog
        ref="dialogEl"
        class="note-dialog"
        :title="note.question"
        @before-close="remember"
        @close="emit('close', place, onward)"
        @pointerdown="stay"
        @keydown="onKeydown"
        @scroll="stay"
    >
        <template v-if="isDead(note)">
            <p
                class="warning"
                role="alert"
            >
                {{ whyText(note) }}
            </p>
            <p
                v-if="hasAnswer(note)"
                class="written"
            >
                {{ answerText(note) }}
            </p>
        </template>
        <template v-else>
            <p class="until">
                回答期限：{{ formatDeadline(note.expiresAt) }}
            </p>
            <div
                ref="formEl"
                :class="{ bad: warning }"
            >
                <p
                    class="warning"
                    role="alert"
                >
                    {{ warning }}
                </p>
                <div
                    v-if="note.options.length"
                    class="options"
                    role="group"
                    aria-label="選択肢"
                >
                    <button
                        v-for="(option, index) in note.options"
                        :key="option.id"
                        type="button"
                        :aria-pressed="note.optionId === option.id"
                        :aria-keyshortcuts="index < 9 ? String(index + 1) : undefined"
                        @click="choose(option, $event)"
                    >
                        {{ option.body }}
                    </button>
                </div>
                <div class="text">
                    <textarea
                        ref="textEl"
                        rows="1"
                        maxlength="10000"
                        autocomplete="off"
                        :aria-label="field"
                        :placeholder="field"
                        :value="note.body"
                        @input="onInput"
                        @focus="stay"
                    />
                </div>
            </div>
        </template>
    </AnswerDialog>
</template>

<style scoped>
.note-dialog {
    background: var(--note);
}

.until {
    margin-top: 4px;
    font-size: 0.875rem;
}

.warning {
    margin-top: 14px;
    color: var(--red);
    font-weight: 900;
}

.warning:empty {
    display: none;
}

.bad .options,
.bad .text {
    outline: 3px solid var(--red);
    outline-offset: 5px;
}

.options {
    display: grid;
    gap: 12px;
    margin-top: 18px;
}

.options button,
.text,
.written {
    background: var(--answer);
    box-shadow: 0 1px 0 #0002, 0 9px 9px -7px #14211f99;
    font: var(--hand);
    overflow-wrap: anywhere;
}

.options button {
    min-height: 52px;
    padding: 8px 16px;
    text-align: start;
    transition: translate 0.15s, rotate 0.15s;
}

.options button:nth-child(odd) { margin-inline-end: 10px; }
.options button:nth-child(even) { margin-inline-start: 10px; }
.options [aria-pressed='false']:hover { translate: 0 -3px; }

.options [aria-pressed='true'] {
    outline: 3px solid var(--ink);
    rotate: -1.2deg;
}

.options [aria-pressed='true']:focus-visible {
    outline-width: 5px;
}

.text {
    margin-top: 20px;
    padding: 6px 14px 12px;
}

.text textarea {
    display: block;
    width: 100%;
    padding: 6px 2px;
    overflow: hidden;
    resize: none;
    border-bottom: 2px solid var(--ink);
    font: inherit;
}

.text textarea::placeholder {
    color: #6b3a48;
    opacity: 1;
}

.written {
    margin-top: 14px;
    padding: 10px 14px;
    white-space: pre-line;
}
</style>

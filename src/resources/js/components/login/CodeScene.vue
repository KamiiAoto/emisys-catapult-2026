<script setup>
// ログイン画面と「ページが見つかりません」の、画面いっぱいの絵（#257）。左にコード、右に slot の中身（スマホでは上下）。
// 仮置きのコメントに質問の付箋が貼られ、答えが付いて、コードが直るまでを 1 回だけ見せる。状態も付箋で表す。
// - idle   … 上の流れ
// - busy   … 付箋が紙飛行機になり、ログインのボタンの右上で旋回する（GitHub へ移るのを待つ間）
// - failed … 紙飛行機がボタンの右上で旋回してから落ちる
// - lost   … 付箋がはがれて、下に落ちる
// 絵は飾りなので、読み上げには出さない。「動きを減らす」設定では、動かさずに最後の形だけを出す。
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue';
import { flyPaperPlane, whereIsPlane } from './paperPlane';

const props = defineProps({
    state: {
        type: String,
        default: 'idle',
        validator: (v) => ['idle', 'busy', 'failed', 'lost'].includes(v),
    },
    // 紙飛行機が向かうボタンと、失敗の知らせ（その上で旋回する）
    goal: { type: Object, default: null },
    alert: { type: Object, default: null },
});

const MARKER = '// KARI(Q-001): ひとまず 30 分';
// 目印の行の前と後ろ。[色のクラス, 文字] の並び
const BEFORE = [
    [['key', 'class'], ['', ' ReservationRules']],
    [['', '{']],
    [],
];
const AFTER = [
    [],
    [['', '    '], ['key', 'public function'], ['', ' errors()']],
    [['', '    {']],
    [['', '        $errors = [];']],
    [],
    [['', '        '], ['key', 'return'], ['', ' $errors;']],
    [['', '    }']],
    [['', '}']],
];
const FIRST_LINE = 9;
/** 目印の行から離れるほど薄くする（初めて見る人が、コードの多さに驚かないように） */
const dim = (distance) => ({ opacity: Math.max(0.12, 0.42 - 0.07 * distance) });

const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

// 0＝仮置きだけ、1＝質問が貼られた、2＝答えが付いた、3＝コードが直った（目印の行が消える）
const step = ref(props.state === 'failed' || (props.state === 'idle' && !still) ? 0 : 3);
const typed = ref(MARKER);
const typing = ref(false);
const lineAfterMarker = computed(() => FIRST_LINE + BEFORE.length + (step.value === 3 ? 0 : 1));

let timers = [];
const later = (ms, action) => timers.push(setTimeout(action, ms));
function stopStory() {
    timers.forEach(clearTimeout);
    timers = [];
    typed.value = MARKER;
    typing.value = false;
}
function playStory() {
    typed.value = '';
    typing.value = true;
    const start = 1100; // 画面のフェードインを待つ
    const chars = [...MARKER];
    chars.forEach((char, i) => later(start + i * 65, () => {
        typed.value += char;
    }));
    const end = start + chars.length * 65;
    later(end + 500, () => {
        typing.value = false;
    });
    [700, 2000, 3300].forEach((ms, i) => later(end + ms, () => {
        step.value = i + 1;
    }));
}

const root = useTemplateRef('root');
const code = useTemplateRef('code');
const note = useTemplateRef('note');
const layer = useTemplateRef('layer');
const side = useTemplateRef('side');

let land = null; // 飛んでいる紙飛行機を消す
let tookOffAt = 0;
let takeoff = null; // 失敗の後にもう一度押したとき、紙飛行機がいた所
const matches = (query) => window.matchMedia(query).matches;
/** isResize：画面の大きさが変わったとき。道だけを作り直して、続きから動かす */
function fly(isResize = false) {
    land?.();
    land = null;
    if (!['busy', 'failed'].includes(props.state) || !props.goal) {
        return;
    }
    if (!isResize) {
        tookOffAt = performance.now();
    }
    land = flyPaperPlane({
        layer: layer.value,
        code: code.value,
        note: note.value,
        goal: props.goal,
        alert: props.alert,
        failed: props.state === 'failed',
        takeoff,
        stacked: matches('(max-width: 559px), (max-width: 760px) and (min-height: 561px)'), // 下の @media とそろえる
        compact: matches('(max-width: 860px)'),
        still,
        elapsed: isResize ? performance.now() - tookOffAt : 0,
    });
}

watch(() => props.state, async (state, before) => {
    stopStory();
    const isRetry = state === 'busy' && before === 'failed';
    takeoff = isRetry ? whereIsPlane(layer.value, tookOffAt) : null;
    step.value = state === 'failed' || isRetry ? 0 : 3;
    await nextTick(); // ボタンと知らせの位置が決まってから測る
    if (root.value) {
        fly();
    }
});

// 字体が後から読み込まれて、ボタンの位置が変わることもある
const resizes = new ResizeObserver(() => fly(true));
onMounted(async () => {
    if (props.state === 'idle' && !still) {
        playStory();
    }
    await nextTick(); // goal は、親の画面が付いた後に届く
    if (!root.value) {
        return;
    }
    fly();
    resizes.observe(root.value);
    resizes.observe(side.value);
});
onBeforeUnmount(() => {
    stopStory();
    resizes.disconnect();
    land?.();
});
</script>

<template>
    <div
        ref="root"
        class="scene"
        :class="[state, `step-${step}`]"
    >
        <div
            ref="code"
            class="code"
            aria-hidden="true"
        >
            <template v-if="state === 'lost'">
                <div
                    v-for="n in 13"
                    :key="n"
                    class="line"
                >
                    <i v-text="n === 5 ? FIRST_LINE + 4 : '~'" />
                    <span
                        class="quiet"
                        v-text="n === 5 ? '// 404' : ''"
                    />
                </div>
                <div class="note fallen">
                    予約できる時間は、何分刻みにしますか？
                </div>
            </template>
            <template v-else>
                <div
                    v-for="(tokens, i) in BEFORE"
                    :key="`before-${i}`"
                    class="line"
                    :style="dim(BEFORE.length - i)"
                >
                    <i v-text="FIRST_LINE + i" />
                    <span><span
                        v-for="([color, text], j) in tokens"
                        :key="j"
                        :class="color"
                        v-text="text"
                    /></span>
                </div>
                <div class="line marker">
                    <i v-text="FIRST_LINE + BEFORE.length" />
                    <span
                        :class="{ typing }"
                        v-text="`    ${typed}`"
                    />
                </div>
                <div class="line target">
                    <i v-text="lineAfterMarker" />
                    <span><span
                        class="key"
                        v-text="'    public const'"
                    /><span v-text="' SLOT_MINUTES = '" /><span
                        class="value"
                        v-text="step === 3 ? 15 : 30"
                    />;</span>
                    <div
                        ref="note"
                        class="note asked"
                    >
                        予約できる時間は、何分刻みにしますか？
                        <div class="answer">
                            15 分刻み
                        </div>
                    </div>
                </div>
                <div
                    v-for="(tokens, i) in AFTER"
                    :key="`after-${i}`"
                    class="line"
                    :class="{ extra: i >= 4 }"
                    :style="dim(i + 1)"
                >
                    <i v-text="lineAfterMarker + 1 + i" />
                    <span><span
                        v-for="([color, text], j) in tokens"
                        :key="j"
                        :class="color"
                        v-text="text"
                    /></span>
                </div>
            </template>
        </div>

        <div class="side">
            <div ref="side">
                <slot />
            </div>
        </div>

        <!-- 点は paperPlane.js が svg に足す。右の文字とボタンよりは奥 -->
        <div
            ref="layer"
            class="flight"
            aria-hidden="true"
        >
            <svg />
            <div
                data-plane
                class="plane"
            >
                <svg viewBox="0 0 120 92">
                    <path
                        fill="oklch(93% .09 96)"
                        d="M118 6 4 42l40 14z"
                    />
                    <path
                        fill="oklch(74% .09 92)"
                        d="M118 6 44 56l10 32z"
                    />
                    <path
                        fill="oklch(64% .08 90)"
                        d="M118 6 54 88l12-24z"
                    />
                    <path
                        fill="oklch(89% .1 96)"
                        d="M118 6 66 64l32 14z"
                    />
                </svg>
            </div>
        </div>
    </div>
</template>

<style scoped>
/* 色は app.css のものを使う。付箋の黄色とピンクは、回答ページ（AnswerBoard.vue）と同じ値 */
.scene {
    --note: oklch(91% 0.1 96);
    --answer: oklch(87% 0.055 0);
    --ease: cubic-bezier(0.2, 0.8, 0.2, 1);

    position: relative;
    display: grid;
    grid-template-columns: minmax(0, 1.45fr) minmax(320px, 1fr);
    min-height: 100vh;
    min-height: 100dvh;
    overflow: clip;
    animation: open 0.9s ease-out both;
}

@keyframes open {
    from { opacity: 0; }
}

.side {
    position: relative;
    z-index: 2;
    display: grid;
    grid-template-columns: minmax(0, 340px);
    place-content: center;
    padding: 24px;
}

/* コード */
.code {
    container-type: size;
    position: relative;
    display: flex;
    flex-direction: column;
    justify-content: center;
    overflow: hidden;
    background: var(--color-primary);
    color: oklch(88% 0.005 95);
    font: 500 clamp(17px, 2vw, 30px) / 2 var(--font-mono);
}

.line {
    position: relative;
    display: grid;
    flex: none;
    grid-template-columns: 3.6em 1fr;
    height: 2em;
    white-space: pre;
}

.line i {
    padding-right: 1.4em;
    color: oklch(58% 0.006 260);
    font-style: normal;
    text-align: right;
}

.key { color: var(--color-blue-300); }
.quiet { color: oklch(68% 0.006 95); }

.marker {
    overflow: hidden;
    background: oklch(80% 0.11 82 / 0.17);
    color: var(--color-amber-300);
    transition: height 0.7s var(--ease), opacity 0.4s;
}

.step-3 .marker {
    height: 0;
    opacity: 0;
}

.typing::after {
    content: '';
    display: inline-block;
    width: 0.55em;
    height: 1.15em;
    margin-left: 0.1em;
    background: currentColor;
    vertical-align: -0.2em;
}

.target { z-index: 1; }

.value {
    border-radius: 3px;
    color: oklch(84% 0.09 82);
    transition: background 0.5s, color 0.5s, box-shadow 0.5s;
}

.step-3 .value {
    background: var(--color-green-300);
    box-shadow: 0 0 0 0.12em var(--color-green-300);
    color: var(--color-primary-hover);
}

/* 付箋 */
.note {
    position: absolute;
    top: calc(100% + 0.9em);
    left: min(24em, 52%);
    width: min(15.5em, 44%);
    padding: 2em 1em 1.1em;
    background: var(--note);
    box-shadow: 0 1px 0 #0002, 0 14px 14px -10px rgb(30 30 28 / 0.5);
    color: var(--color-gray-900);
    font: 600 clamp(15px, 1.4vw, 20px) / 1.55 var(--font-sans);
    rotate: -2deg;
    white-space: normal;
}

.note::before {
    content: '';
    position: absolute;
    inset: 0 0 auto;
    height: 20px;
    background: #00000012;
}

.answer {
    margin: 1.1em -0.9em 0 1em;
    padding: 0.5em 0.9em;
    background: var(--answer);
    box-shadow: 0 1px 0 #0002, 0 7px 8px -5px rgb(30 30 28 / 0.56);
    font-size: 1.15em;
    rotate: 1.6deg;
}

.asked,
.answer {
    opacity: 0;
    transform: translateY(-22px) scale(1.08);
    transition: opacity 0.25s, transform 0.55s var(--ease);
}

.step-1 .asked,
.step-2 .asked,
.step-3 .asked,
.step-2 .answer,
.step-3 .answer {
    opacity: 1;
    transform: none;
}

/* 移動中：付箋が紙飛行機に折られる */
.busy.step-3 .asked {
    animation: fold 0.55s cubic-bezier(0.5, 0, 0.8, 0.4) both;
}

@keyframes fold {
    40% {
        opacity: 1;
        transform: scale(0.8, 0.62) rotate(3deg);
    }
    100% {
        opacity: 0;
        transform: scale(0.4, 0.12) rotate(-14deg);
    }
}

/* ページが見つからない：付箋がはがれて落ちる */
.fallen {
    --drop: calc(-50cqh);

    top: auto;
    bottom: -1.6em;
    left: 38%;
    rotate: -13deg;
    transform-origin: 50% 0;
    animation: fall 1.5s 0.9s both;
}

@keyframes fall {
    0% {
        rotate: -2deg;
        transform: translateY(var(--drop));
        animation-timing-function: ease-in-out;
    }
    22% {
        rotate: 9deg;
        transform: translateY(var(--drop));
        animation-timing-function: cubic-bezier(0.5, 0, 0.9, 0.6);
    }
    55% {
        rotate: -16deg;
        transform: translate(26px, calc(var(--drop) / 2));
        animation-timing-function: cubic-bezier(0.3, 0.2, 0.8, 0.8);
    }
    88% {
        rotate: -9deg;
        transform: translate(-8px, 0);
        animation-timing-function: ease-out;
    }
}

/* 紙飛行機 */
.flight {
    position: absolute;
    z-index: 1;
    inset: 0;
    overflow: hidden;
    pointer-events: none;
}

.flight > svg {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
}

.flight :deep(circle) {
    fill: oklch(76% 0.11 88);
    opacity: 0;
}

.failed .flight :deep(circle) {
    fill: oklch(64% 0.16 25);
}

.plane {
    position: absolute;
    top: 0;
    left: 0;
    width: 100px;
    margin: -38px 0 0 -50px;
    visibility: hidden;
}

.plane svg {
    width: 100%;
    overflow: visible;
    transform: rotate(34deg); /* 絵の先は右上を向いている。右向きを 0 度にする */
}

/* スマホ：コードが上、ログインが下。条件は script の stacked とそろえる */
@media (max-width: 559px), (max-width: 760px) and (min-height: 561px) {
    .scene {
        grid-template-columns: minmax(0, 1fr);
        /* 低い画面ではコードのほうを縮めて、ボタンが画面の下に隠れないようにする */
        grid-template-rows: minmax(160px, 1fr) auto;
    }

    .code {
        /* 一番長い行（35 文字＋行番号）が必ず収まる大きさ */
        font-size: min(16px, 3.95vw);
    }

    .side { padding: 28px 24px 32px; }
}

/* 横向きのスマホ：縦に並べるとボタンが隠れるので、左右のまま小さくする */
@media (min-width: 560px) and (max-width: 760px) and (max-height: 560px) {
    .scene { grid-template-columns: 54vw minmax(0, 1fr); }
    .code { font-size: 2.05vw; }
    .side { padding: 12px 20px; }
}

@media (max-width: 760px) {
    .line { grid-template-columns: 2.6em 1fr; }
    .line i { padding-right: 0.9em; }

    .note {
        right: 26px;
        left: auto;
        width: 210px;
        font-size: 14px;
    }
}

/* 低い画面：行の途中で切れないように、下の薄い行を出さない */
@container (max-height: 440px) {
    .extra { display: none; }
    .line:first-child { margin-top: -1em; }
}

@media (prefers-reduced-motion: reduce) {
    .scene,
    .fallen,
    .busy.step-3 .asked {
        animation: none;
    }

    .marker,
    .value,
    .asked,
    .answer {
        transition: none;
    }
}
</style>

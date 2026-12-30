<script setup>
// ログイン画面と「ページが見つかりません」の、画面いっぱいの絵（#257・#289）。左にコード、右に slot の中身（スマホでは上下）。
// 仮置きのコメントに質問のカードが出て、答えが選ばれて、コードが直るまでを 1 回だけ見せる。
// 絵は飾りなので、読み上げには出さない。「動きを減らす」設定では、動かさずに最後の形だけを出す。
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import UiIcon from '../ui/UiIcon.vue';

const props = defineProps({
    // false の間（GitHub へ移動中・ログインに失敗したとき）は、動かさずに最後の形だけを出す
    playing: { type: Boolean, default: true },
    // ページが見つからないとき。「// 404」の行だけを出す
    lost: { type: Boolean, default: false },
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

const OPTIONS = ['10 分刻み', '15 分刻み', '30 分刻み（今の仮の形）'];
const CHOSEN = 1;

const plays = props.playing && !props.lost && !window.matchMedia('(prefers-reduced-motion: reduce)').matches;

// 0＝仮置きだけ、1＝質問が出た、2＝答えが選ばれた、3＝コードが直った（目印の行が消える）
const step = ref(plays ? 0 : 3);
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

onMounted(() => {
    if (plays) {
        playStory();
    }
});
watch(() => props.playing, () => {
    stopStory();
    step.value = 3;
});
onBeforeUnmount(stopStory);
</script>

<template>
    <div
        class="scene"
        :class="[`step-${step}`, { still: !playing }]"
    >
        <div
            class="code"
            aria-hidden="true"
        >
            <template v-if="lost">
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
                    <div class="question">
                        <div class="head">
                            <div class="top">
                                <span>お客様への質問</span>
                                <span
                                    class="badge"
                                    v-text="step >= 2 ? '回答済み' : '未回答'"
                                />
                            </div>
                            <p>予約できる時間は、何分刻みにしますか？</p>
                        </div>
                        <ul>
                            <li
                                v-for="(option, i) in OPTIONS"
                                :key="option"
                                :class="{ chosen: i === CHOSEN && step >= 2 }"
                            >
                                {{ option }}
                                <UiIcon
                                    v-if="i === CHOSEN && step >= 2"
                                    name="check"
                                />
                            </li>
                        </ul>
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
            <div>
                <slot />
            </div>
        </div>
    </div>
</template>

<style scoped>
/* 色は app.css のものを使う */
.scene {
    --ease: cubic-bezier(0.2, 0.8, 0.2, 1);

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

/* 質問のカード。見た目は、お客様の回答ページにそろえる */
.question {
    position: absolute;
    top: calc(100% + 0.9em);
    left: min(24em, 52%);
    width: min(17.5em, 44%);
    overflow: hidden;
    border-radius: 6px;
    background: white;
    box-shadow: 0 12px 28px -8px rgb(0 0 0 / 0.55);
    color: var(--color-gray-900);
    font: 500 clamp(14px, 1.35vw, 19px) / 1.55 var(--font-sans);
    opacity: 0;
    transform: translateY(12px);
    transition: opacity 0.3s, transform 0.55s var(--ease);
    white-space: normal;
}

.step-1 .question,
.step-2 .question,
.step-3 .question {
    opacity: 1;
    transform: none;
}

.head {
    padding: 0.8em 1em;
    border-bottom: 1px solid var(--color-gray-200);
    font-weight: 600;
}

.top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 0.4em;
    color: var(--color-gray-600);
    font-size: 0.85em;
    font-weight: 500;
    white-space: nowrap;
}

.badge {
    padding: 0.1em 0.6em;
    border-radius: 4px;
    background: var(--color-gray-100);
    color: var(--color-gray-800);
    transition: background 0.3s, color 0.3s;
}

.step-2 .badge,
.step-3 .badge {
    background: var(--color-green-100);
    color: var(--color-green-800);
}

.question ul { padding: 0.5em; }

.question li {
    display: flex;
    align-items: center;
    gap: 0.5em;
    padding: 0.25em 0.6em;
    border-radius: 4px;
    transition: background 0.3s, box-shadow 0.3s;
}

.question .chosen {
    background: var(--color-green-50);
    box-shadow: inset 0 0 0 1px var(--color-green-300);
    font-weight: 600;
}

/* スマホ：コードが上、ログインが下 */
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

    .question {
        right: 16px;
        left: auto;
        width: 230px;
        font-size: 14px;
    }
}

/* 低い画面：行の途中やカードの下が切れないように、下の薄い行と最後の選択肢を出さない */
@container (max-height: 440px) {
    .extra,
    .question li:last-child {
        display: none;
    }

    .question { font-size: 12px; }
    .line:first-child { margin-top: -1em; }
}

/* それでもカードが収まらない高さ（小さいスマホで、失敗の知らせが出たときなど）では、コードだけを見せる */
@container (max-height: 295px) {
    .question { display: none; }
}

/* 途中で止めたときは、残りの動きを見せずに、すぐ最後の形にする */
.still :is(.marker, .value, .question, .question *) { transition: none; }

@media (prefers-reduced-motion: reduce) {
    .scene { animation: none; }

    .marker,
    .value,
    .question,
    .question * {
        transition: none;
    }
}
</style>
